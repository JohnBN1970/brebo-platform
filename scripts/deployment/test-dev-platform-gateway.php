<?php
declare(strict_types=1);
require __DIR__.'/dev-platform-gateway.php';

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function denied(callable $fn,string $label): void {
    try {$fn();} catch (DomainException) {return;}
    throw new RuntimeException('Unexpectedly allowed: '.$label);
}
$sha=str_repeat('a',40);
$host='dev-platform.example.invalid';
$home='/home/brebo_dev';
$user='brebo_dev';
$checkout=$home.'/domains/'.$host.'/public_html/platform';
$config=[
    'site_host'=>$host,'checkout'=>$checkout,
    'database'=>'brebo_dev_db','database_user'=>'brebo_dev_user',
    'public_files'=>$checkout.'/sites/default/files',
    'private_files'=>$home.'/private/platform',
    'isolated_database_grants_verified'=>true,'test_transports_verified'=>true,
    'deploy_enabled'=>false,
];
check(DevPlatformGateway::request("plan $sha $host\n")===['plan',$sha,$host],'valid read-only request');
check(DevPlatformGateway::request("deploy $sha $host\n")===['deploy',$sha,$host],'valid deploy request');
foreach ([
    "deploy $sha brebobv.nl","deploy $sha www.brebobv.nl","deploy $sha office.brebobv.nl",
    "deploy $sha dev-platform..invalid","deploy $sha dev-platform.-invalid",
    "deploy $sha $host\nother","deploy ../main $host","deploy $sha $host;id",
    "force $sha $host","deploy $sha $host ","deploy ".str_repeat('A',40)." $host",
] as $input) denied(fn()=>DevPlatformGateway::request($input),'request '.$input);
check(DevPlatformGateway::config($config,$home,$user,$host)['public_root']===$home.'/domains/'.$host.'/public_html','valid isolated configuration');
$overrides=[
    ['site_host'=>'brebobv.nl'], ['checkout'=>'/home/u213420663/domains/brebobv.nl/public_html/platform'],
    ['checkout'=>$checkout.'/../platform'], ['database'=>'u213420663_dev'], ['database'=>'brebo_production'],
    ['database_user'=>'production'], ['private_files'=>$checkout.'/sites/default/private'],
    ['private_files'=>$home.'/private/../domains/brebobv.nl/public_html'],
    ['public_files'=>$home.'/domains/brebobv.nl/public_html/files'],
    ['public_files'=>$checkout.'/sites/default/../files'],
    ['isolated_database_grants_verified'=>false],['test_transports_verified'=>false],
];
foreach ($overrides as $bad) denied(fn()=>DevPlatformGateway::config(array_replace($config,$bad),$home,$user,$host),'config '.json_encode($bad));
denied(fn()=>DevPlatformGateway::config($config,'/home/u213420663','u213420663',$host),'production account');
denied(fn()=>DevPlatformGateway::config($config,'/root','root',$host),'root');
denied(fn()=>DevPlatformGateway::config($config,'/home/other',$user,$host),'mismatched home');
check(DevPlatformGateway::config(array_replace($config,['public_root'=>'/production']),$home,$user,$host)['public_root']===$home.'/domains/'.$host.'/public_html','cannot override resolved public root');
$source=file_get_contents(__DIR__.'/dev-platform-gateway.php');
check(is_string($source),'source');
$plan=strpos($source,"if (\$mode==='plan')");
$fetch=strpos($source,"self::git(['fetch'");
$settings=strpos($source,'self::layout($cfg);');
$merge=strpos($source,"self::git(['merge','--ff-only'");
check($settings!==false&&$plan!==false&&$fetch!==false&&$merge!==false&&$settings<$plan&&$plan<$fetch&&$fetch<$merge,'identity and read-only plan precede mutation');
check(str_contains($source,'SITE_CONFIG_CHANGE_REQUIRES_REVIEW')&&str_contains($source,'SERVER_DEV_DEPLOY_DISABLED'),'server-side activation and site config gate');
check(!preg_match("/\\['(?:updatedb|config:import|en|sql:query)'/",$source),'no automatic schema, module or config mutation');
echo "DEV_PLATFORM_GATEWAY_CONTRACT=PASS\n";
