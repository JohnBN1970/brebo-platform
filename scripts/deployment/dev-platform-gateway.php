<?php
declare(strict_types=1);

/**
 * Restricted SSH entry point for the separately provisioned dev-platform.
 * Install a reviewed copy outside the checkout; never use the production SSH account.
 * Reads one request from stdin. No credentials in stdout, stderr or argv.
 */
final class DevPlatformGateway
{
    private const PRODUCTION_USER = 'u213420663';
    private const ORIGINS = [
        'https://github.com/JohnBN1970/brebo-platform.git',
        'https://github.com/JohnBN1970/brebo-platform',
        'git@github.com:JohnBN1970/brebo-platform.git',
        'ssh://git@github.com/JohnBN1970/brebo-platform.git',
    ];

    public static function request(string $input): array
    {
        if (!preg_match('/\A(plan|deploy) ([a-f0-9]{40}) (dev-platform\.[a-z0-9.-]+)\n?\z/D', $input, $m)
            || !self::host($m[3])) {
            throw new DomainException('INVALID_REQUEST');
        }
        return [$m[1], $m[2], $m[3]];
    }

    private static function host(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('/\Adev-platform(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/D', $host) === 1;
    }

    public static function config(array $cfg, string $home, string $user, string $host): array
    {
        if ($user === self::PRODUCTION_USER || $user === 'root'
            || !preg_match('/\A[a-z_][a-z0-9_-]*\z/D', $user) || $home !== '/home/'.$user
            || !self::host($host) || ($cfg['site_host'] ?? null) !== $host
            || ($cfg['isolated_database_grants_verified'] ?? false) !== true
            || ($cfg['test_transports_verified'] ?? false) !== true) {
            throw new DomainException('TEST_IDENTITY_UNVERIFIED');
        }
        $root = $home.'/domains/'.$host.'/public_html';
        $checkout = $cfg['checkout'] ?? '';
        if (!in_array($checkout, [$root, $root.'/platform'], true)) {
            throw new DomainException('TEST_CHECKOUT_UNVERIFIED');
        }
        foreach (['database', 'database_user'] as $key) {
            $value = $cfg[$key] ?? null;
            if (!is_string($value) || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $value)
                || !preg_match('/(?:^|_)(?:dev|test)(?:_|$)/i', $value)
                || str_starts_with($value, self::PRODUCTION_USER)) {
                throw new DomainException('TEST_DATABASE_IDENTITY_UNVERIFIED');
            }
        }
        $public = $cfg['public_files'] ?? '';
        $private = $cfg['private_files'] ?? '';
        if (!is_string($public) || !is_string($private)
            || !str_starts_with($public, $checkout.'/sites/default/')
            || !str_starts_with($private, $home.'/') || str_starts_with($private, $root.'/') || $private === $root) {
            throw new DomainException('TEST_STORAGE_UNVERIFIED');
        }
        foreach ([$public, $private] as $path) {
            if (preg_match('~(?:^|/)\.\.?(?:/|$)~', $path) || str_contains($path, "\0")) {
                throw new DomainException('TEST_STORAGE_UNVERIFIED');
            }
        }
        return $cfg + ['public_root' => $root];
    }

    private static function requireTrue(bool $ok, string $code): void
    {
        if (!$ok) throw new DomainException($code);
    }

    private static function exactFile(string $path): bool
    {
        return is_file($path) && !is_link($path) && realpath($path) === $path;
    }

    private static function directory(string $path): bool
    {
        return is_dir($path) && !is_link($path) && realpath($path) === $path;
    }

    /** Bounded output, no remote tool errors or secrets echoed to Actions. */
    private static function run(array $command, string $cwd, string $code, int $max = 65536): string
    {
        $output = tmpfile();
        self::requireTrue(is_resource($output), 'TEMP_OUTPUT_UNAVAILABLE');
        try {
            $process = proc_open($command, [0=>['file','/dev/null','r'],1=>$output,2=>['file','/dev/null','w']], $pipes, $cwd);
            self::requireTrue(is_resource($process), $code);
            $status = proc_close($process);
            rewind($output);
            $text = stream_get_contents($output, $max+1);
            self::requireTrue($status===0 && is_string($text) && strlen($text)<=$max, $code);
            return trim($text);
        } finally {
            fclose($output);
        }
    }

    private static function git(array $args, string $checkout, string $code): string
    {
        return self::run(array_merge(['git','-c','core.hooksPath=/dev/null','-c','credential.interactive=never'], $args), $checkout, $code);
    }

    /** Inspect local Drupal settings before any database connection or checkout mutation. */
    private static function settings(array $cfg): void
    {
        $checkout=$cfg['checkout'];
        foreach (['sites/default/settings.php','sites/default/settings.local.php','autoload.php'] as $file) {
            self::requireTrue(self::exactFile($checkout.'/'.$file),'DRUPAL_SETTINGS_UNVERIFIED');
        }
        self::requireTrue((fileperms($checkout.'/sites/default/settings.local.php')&0077)===0,'LOCAL_SETTINGS_NOT_PRIVATE');
        self::requireTrue(self::git(['ls-files','--','sites/default/settings.local.php'],$checkout,'LOCAL_SETTINGS_TRACKING_CHECK_FAILED')==='','LOCAL_SETTINGS_TRACKED');
        self::requireTrue(!file_exists($checkout.'/sites/sites.php'),'MULTISITE_REQUIRES_MANUAL_REVIEW');
        $probe= <<<'PHP'
try {
    $root=$argv[1];
    $loader=require $root.'/autoload.php';
    \Drupal\Core\Site\Settings::initialize($root,'sites/default',$loader);
    $all=\Drupal\Core\Database\Database::getAllConnectionInfo();
    if (array_keys($all)!==['default']||array_keys($all['default'])!==['default']) exit(2);
    $db=$all['default']['default'];
    $settings=\Drupal\Core\Site\Settings::getAll();
    if (($db['database']??null)!==$argv[2]||($db['username']??null)!==$argv[3]
        ||($db['driver']??null)!=='mysql'||!in_array($db['host']??null,['localhost','127.0.0.1'],true)
        ||($settings['brebo_dev_platform_deploy_guard']??null)!==true) exit(3);
    $public=$settings['file_public_path']??'sites/default/files';
    if (!is_string($public)||str_starts_with($public,'/')||realpath($root.'/'.$public)!==$argv[4]
        ||realpath($settings['file_private_path']??'')!==$argv[5]) exit(4);
    if (($settings['trusted_host_patterns']??null)!==['^'.preg_quote($argv[6],'/').'$']) exit(5);
    echo 'DEV_SETTINGS_ISOLATED=YES';
} catch (\Throwable) {exit(6);}
PHP;
        $output=self::run([PHP_BINARY,'-d','display_errors=0','-r',$probe,$checkout,$cfg['database'],$cfg['database_user'],$cfg['public_files'],$cfg['private_files'],$cfg['site_host']],$checkout,'DRUPAL_SETTINGS_ISOLATION_FAILED');
        self::requireTrue($output==='DEV_SETTINGS_ISOLATED=YES','DRUPAL_SETTINGS_ISOLATION_FAILED');
    }

    private static function layout(array $cfg): void
    {
        $root=$cfg['public_root'];$checkout=$cfg['checkout'];
        foreach ([$root,$checkout,$checkout.'/.git',$cfg['public_files'],$cfg['private_files']] as $path) {
            self::requireTrue(self::directory($path),'TEST_LAYOUT_UNVERIFIED');
        }
        self::requireTrue(self::exactFile($root.'/index.php'),'TEST_FRONT_CONTROLLER_MISSING');
        if ($root!==$checkout) {
            foreach (['core','modules','profiles','sites','themes'] as $dir) {
                self::requireTrue(is_link($root.'/'.$dir)&&realpath($root.'/'.$dir)===$checkout.'/'.$dir,'TEST_PUBLIC_LINK_UNVERIFIED');
            }
        }
        self::requireTrue(!is_writable('/home/'.self::PRODUCTION_USER.'/domains/brebobv.nl/public_html')
            &&!is_writable('/home/'.self::PRODUCTION_USER.'/domains/brebobv.nl/public_html/platform'),'PRODUCTION_PATH_WRITABLE');
        self::requireTrue(in_array(self::git(['remote','get-url','origin'],$checkout,'ORIGIN_UNAVAILABLE'),self::ORIGINS,true),'UNEXPECTED_ORIGIN');
        self::requireTrue(self::git(['branch','--show-current'],$checkout,'BRANCH_UNAVAILABLE')==='develop','WRONG_TEST_BRANCH');
        self::requireTrue(self::git(['status','--porcelain','--untracked-files=normal'],$checkout,'WORKTREE_CHECK_FAILED')==='','TEST_WORKTREE_NOT_CLEAN');
        self::settings($cfg);
    }

    private static function runtime(array $cfg): void
    {
        $checkout=$cfg['checkout'];
        $drush=$checkout.'/vendor/drush/drush/drush.php';
        self::requireTrue(self::exactFile($drush),'DRUSH_MISSING');
        $args=[PHP_BINARY,$drush,'--root='.$checkout,'--uri=https://'.$cfg['site_host'],'--no-ansi'];
        // Settings were validated before this first actual DB connection.
        $probe='if (\Drupal::getContainer()->getParameter("site.path")!=="sites/default" || \Drupal::database()->query("SELECT DATABASE()")->fetchField()!=='.var_export($cfg['database'],true).') {throw new \RuntimeException("wrong dev database");} echo "DEV_DB_OK";';
        self::requireTrue(self::run(array_merge($args,['php:eval',$probe]),$checkout,'DRUPAL_DB_BOOTSTRAP_FAILED')==='DEV_DB_OK','DRUPAL_DB_BOOTSTRAP_FAILED');
        // No updatedb, module installation, configuration import or data seeding.
        self::run(array_merge($args,['cache:rebuild']),$checkout,'DEV_CACHE_REBUILD_FAILED');
        $url='https://'.$cfg['site_host'].'/';
        self::requireTrue(self::run(['curl','--proto','=https','--max-time','20','--silent','--show-error','--output','/dev/null','--write-out','%{http_code}',$url],$checkout,'DEV_HTTP_FAILED')==='200','DEV_HTTP_FAILED');
        $asset='themes/custom/brebo_theme/logo.svg';
        $assetUrl=$url.$asset.'?v='.self::git(['rev-parse','HEAD'],$checkout,'DEPLOYED_SHA_UNAVAILABLE');
        $local=file_get_contents($checkout.'/'.$asset);
        $remote=self::run(['curl','--proto','=https','--fail','--max-time','20','--silent','--show-error',$assetUrl],$checkout,'DEV_PUBLIC_ASSET_FAILED',1048576);
        self::requireTrue(is_string($local)&&hash_equals(hash('sha256',trim($local)),hash('sha256',$remote)),'DEV_PUBLIC_ASSET_MISMATCH');
    }

    public static function main(): void
    {
        self::requireTrue(PHP_SAPI==='cli' && function_exists('posix_geteuid') && posix_geteuid()!==0,'DEDICATED_DEV_ACCOUNT_REQUIRED');
        $identity=posix_getpwuid(posix_geteuid());
        self::requireTrue(is_array($identity),'DEV_ACCOUNT_UNAVAILABLE');
        $home=$identity['dir'];$user=$identity['name'];
        self::requireTrue(self::directory($home),'DEV_HOME_UNVERIFIED');
        $installed=$home.'/.local/libexec/brebo-dev-platform-gateway.php';
        self::requireTrue(__FILE__===$installed&&self::exactFile($installed)&&(fileperms($installed)&0022)===0,'REVIEWED_GATEWAY_INSTALL_REQUIRED');
        [$mode,$sha,$host]=self::request((string)stream_get_contents(STDIN,512));
        $configPath=$home.'/.config/brebo/dev-platform-deploy.json';
        self::requireTrue(self::exactFile($configPath)&&fileowner($configPath)===posix_geteuid()&&(fileperms($configPath)&0077)===0,'PRIVATE_DEV_CONFIG_REQUIRED');
        $raw=file_get_contents($configPath);
        self::requireTrue(is_string($raw)&&strlen($raw)<=16384,'PRIVATE_DEV_CONFIG_INVALID');
        $config=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        self::requireTrue(is_array($config),'PRIVATE_DEV_CONFIG_INVALID');
        $cfg=self::config($config,$home,$user,$host);
        $cfg['public_root']=$home.'/domains/'.$host.'/public_html';
        putenv('GIT_TERMINAL_PROMPT=0');
        putenv('GIT_OPTIONAL_LOCKS=0');
        self::layout($cfg);
        $checkout=$cfg['checkout'];
        $tip=self::git(['ls-remote','--exit-code','origin','refs/heads/develop'],$checkout,'REMOTE_TEST_TIP_UNAVAILABLE');
        self::requireTrue($tip===$sha."\trefs/heads/develop",'REQUESTED_SHA_NOT_CURRENT_DEVELOP');
        if ($mode==='plan') {
            echo "DEV_PLATFORM_PLAN_OK=$sha\n";return;
        }
        self::requireTrue(($cfg['deploy_enabled']??false)===true,'SERVER_DEV_DEPLOY_DISABLED');
        $lockPath=$home.'/.config/brebo/dev-platform-deploy.lock';
        self::requireTrue(!is_link($lockPath),'DEV_DEPLOY_LOCK_UNSAFE');
        $lock=fopen($lockPath,'c');
        self::requireTrue(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'DEV_DEPLOY_BUSY');
        try {
            self::layout($cfg);
            self::git(['fetch','--no-tags','origin','+refs/heads/develop:refs/remotes/origin/develop'],$checkout,'DEV_FETCH_FAILED');
            self::requireTrue(self::git(['rev-parse','refs/remotes/origin/develop'],$checkout,'FETCHED_SHA_UNAVAILABLE')===$sha,'REQUESTED_SHA_SUPERSEDED');
            $old=self::git(['rev-parse','HEAD'],$checkout,'CURRENT_SHA_UNAVAILABLE');
            self::git(['merge-base','--is-ancestor',$old,$sha],$checkout,'NON_FAST_FORWARD_REQUIRES_REVIEW');
            self::git(['diff','--quiet',$old,$sha,'--','sites'], $checkout,'SITE_CONFIG_CHANGE_REQUIRES_REVIEW');
            self::git(['merge','--ff-only','--no-edit',$sha],$checkout,'DEV_FAST_FORWARD_FAILED');
            self::requireTrue(self::git(['rev-parse','HEAD'],$checkout,'DEPLOYED_SHA_UNAVAILABLE')===$sha,'DEPLOYED_SHA_MISMATCH');
            self::layout($cfg);
            self::runtime($cfg);
            echo "DEV_PLATFORM_DEPLOY_OK=$sha\n";
        } finally {
            flock($lock,LOCK_UN);fclose($lock);
        }
    }
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    try { DevPlatformGateway::main(); }
    catch (Throwable $e) {
        $code=$e instanceof DomainException&&preg_match('/\A[A-Z_]+\z/D',$e->getMessage())?$e->getMessage():'UNVERIFIED_FAILURE';
        fwrite(STDERR,"DEV_PLATFORM_BLOCKED=$code\n");exit(2);
    }
}
