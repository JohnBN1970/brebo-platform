<?php

declare(strict_types=1);

namespace Drupal\brebo_contact\Controller;

use Drupal\brebo_contact\Service\DealCustomerIntakeClient;
use Drupal\brebo_contact\Service\DealCustomerMailboxChallenge;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Test-only customer presentation. Office remains the authoritative data source. */
final class DealCustomerIntakeController extends ControllerBase {

  private const PATH = '/aanvraag/aanvullen';
  private const SESSION = 'brebo_deal_customer_portal_v1';

  public function __construct(
    private readonly DealCustomerIntakeClient $office,
    private readonly FloodInterface $flood,
    private readonly MailManagerInterface $mail,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      new DealCustomerIntakeClient($container->get('http_client')),
      $container->get('flood'),
      $container->get('plugin.manager.mail'),
    );
  }

  public function page(Request $request): Response {
    $host = (string) Settings::get('brebo_deal_customer_portal_test_host', getenv('BREBO_DEAL_CUSTOMER_PORTAL_TEST_HOST') ?: '');
    $secret = (string) Settings::get('brebo_deal_customer_portal_secret', getenv('BREBO_DEAL_CUSTOMER_PORTAL_SECRET') ?: '');
    $enabled = Settings::get('brebo_deal_customer_portal_enabled', FALSE) === TRUE;
    // Explicit isolated environment, no query tokens, no production fallback.
    if (!$enabled || strlen($secret) < 32 || !$request->isSecure()
      || !preg_match('/^dev-platform\.[a-z0-9.-]+$/D', $host)
      || $request->getHost() !== $host || $request->getPort() !== 443
      || $request->getQueryString() !== NULL || !$request->hasSession()
      || !in_array($request->getMethod(), ['GET', 'POST'], TRUE)) {
      return $this->response('<h1>Pagina niet beschikbaar</h1>', 404);
    }
    $session = $request->getSession();
    $state = $session->get(self::SESSION, []);
    if (!is_array($state)) {
      $state = [];
    }
    $state['csrf'] ??= bin2hex(random_bytes(32));
    $notice = '';
    $view = NULL;
    if ($request->isMethod('POST')) {
      // Only a form submitted from the current browser session can trigger an action.
      $posted = $request->request->all();
      if (!is_string($posted['csrf'] ?? NULL) || !hash_equals($state['csrf'], $posted['csrf'])
        || ($request->headers->has('Origin') && $request->headers->get('Origin') !== 'https://' . $host)
        || ($request->headers->has('Sec-Fetch-Site') && !in_array($request->headers->get('Sec-Fetch-Site'), ['same-origin', 'none'], TRUE))
        || (int) $request->server->get('CONTENT_LENGTH', 0) > 65536) {
        return $this->response('<h1>Verzoek niet toegestaan</h1>', 403);
      }
      $action = $posted['action'] ?? '';
      try {
        if ($action === 'reset') {
          $state = ['csrf' => bin2hex(random_bytes(32))];
        }
        elseif ($action === 'begin' && !isset($state['office_session'])) {
          $state = ['csrf' => $state['csrf']];
          $token = is_string($posted['invitation'] ?? NULL) ? trim($posted['invitation']) : '';
          $email = is_string($posted['email'] ?? NULL) ? trim($posted['email']) : '';
          $this->limit('begin_ip', $request->getClientIp() ?? 'unknown', 12, 3600);
          if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new \DomainException('invalid_invitation');
          }
          $this->limit('begin_invite', $token, 4, 3600);
          $this->limit('begin_email', strtolower($email), 4, 3600);
          $eligible = FALSE;
          // Never send to arbitrary addresses: the test recipient must be explicitly allowlisted.
          $testRecipient = (string) Settings::get('brebo_deal_customer_portal_test_recipient', '');
          if (Settings::get('brebo_deal_customer_portal_mail_enabled', FALSE) === TRUE
            && filter_var($testRecipient, FILTER_VALIDATE_EMAIL)
            && hash_equals(strtolower($testRecipient), strtolower($email))) {
            try {
              $check = $this->office->request(['action' => 'recipient_check', 'invitation_token' => $token, 'email' => $email]);
              $eligible = ($check['eligible'] ?? FALSE) === TRUE;
            }
            catch (\Throwable) {
              // No indication whether the address or invitation exists.
            }
          }
          $issued = DealCustomerMailboxChallenge::issue($token, $email, time(), $secret, $eligible);
          if ($eligible) {
            try {
              $mail = $this->mail->mail('brebo_contact', 'deal_customer_verification', $email, 'nl', [
                'subject' => 'Uw beveiligingscode voor BREBO',
                'body' => "Beste heer/mevrouw,\n\nMet de volgende code bevestigt u uw e-mailadres voor uw persoonlijke aanvraagomgeving bij BREBO:\n\n" . $issued['code'] . "\n\nDe code is tien minuten geldig. Deel deze niet met anderen. Hebt u geen code aangevraagd? Dan kunt u dit bericht negeren.\n\nMet vriendelijke groet,\nBREBO Bouw en Advies",
              ], NULL, TRUE);
              $issued['state']['eligible'] = ($mail['result'] ?? FALSE) === TRUE;
            }
            catch (\Throwable) {
              $issued['state']['eligible'] = FALSE;
            }
          }
          $state['challenge'] = $issued['state'];
          unset($issued);
          $notice = 'Als uw uitnodiging en e-mailadres overeenkomen, ontvangt u een beveiligingscode.';
        }
        elseif ($action === 'verify' && isset($state['challenge']) && !isset($state['office_session'])) {
          $this->limit('verify_ip', $request->getClientIp() ?? 'unknown', 30, 600);
          $code = is_string($posted['code'] ?? NULL) ? trim($posted['code']) : '';
          $proof = DealCustomerMailboxChallenge::verify($state['challenge'], $code, time(), $secret);
          // Persist attempt consumption before any remote request.
          $session->set(self::SESSION, $state);
          if ($proof === NULL) {
            $notice = 'Deze code is niet geldig of verlopen. Controleer uw code of vraag een nieuwe aan.';
          }
          else {
            $result = $this->office->request(['action' => 'exchange'] + $proof);
            if (!is_string($result['session'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $result['session'])) {
              throw new \RuntimeException('customer_intake_unavailable');
            }
            $session->migrate(TRUE);
            $state = ['csrf' => bin2hex(random_bytes(32)), 'office_session' => $result['session']];
            $notice = 'Uw e-mailadres is bevestigd. U kunt uw aanvraag aanvullen.';
          }
        }
        elseif (in_array($action, ['save', 'submit'], TRUE) && isset($state['office_session'])) {
          $this->limit('answer_ip', $request->getClientIp() ?? 'unknown', 120, 600);
          $revision = filter_var($posted['revision'] ?? NULL, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
          $answers = $posted['answers'] ?? [];
          if ($revision === FALSE || !is_array($answers) || count($answers) > 64) {
            throw new \DomainException('invalid_customer_answers');
          }
          foreach ($answers as $key => $value) {
            if (!is_string($key) || !preg_match('/^q_[a-z0-9_]{1,60}$/D', $key) || !is_string($value) || strlen($value) > 2000) {
              throw new \DomainException('invalid_customer_answers');
            }
          }
          if (array_key_exists('q_mjop_sustainability', $answers) && $answers['q_mjop_sustainability'] !== 'yes') {
            unset($answers['q_energy_docs'], $answers['q_mjop_subsidy']);
          }
          $view = $this->office->request(['action' => 'save', 'session' => $state['office_session'], 'revision' => $revision, 'answers' => $answers]);
          $notice = 'Uw antwoorden zijn opgeslagen.';
          if ($action === 'submit') {
            if (array_diff_key($view['questions'] ?? [], $answers) !== []) {
              $notice = 'Uw antwoorden zijn opgeslagen. Er zijn aanvullende vragen geopend. Bekijk deze voordat u indient.';
            }
            else {
              $view = $this->office->request(['action' => 'submit', 'session' => $state['office_session'], 'revision' => $view['revision']]);
              $notice = 'Hartelijk dank. Uw aanvullingen zijn ingediend bij BREBO.';
            }
          }
        }
        else {
          throw new \DomainException('invalid_customer_action');
        }
      }
      catch (\Throwable) {
        // Do not display or log remote response bodies, personal data or secrets.
        $notice = 'Het verzoek kon niet worden afgerond. Probeer het opnieuw of neem contact op met BREBO.';
      }
      $session->set(self::SESSION, $state);
    }
    if ($view === NULL && isset($state['office_session'])) {
      try {
        $view = $this->office->request(['action' => 'view', 'session' => $state['office_session']]);
      }
      catch (\Throwable) {
        $notice = 'Uw persoonlijke aanvraag is tijdelijk niet beschikbaar of de uitnodiging is verlopen. Neem zo nodig contact op met BREBO.';
      }
    }
    $session->set(self::SESSION, $state);
    return $this->renderPage($state, $view, $notice);
  }

  private function limit(string $event, string $value, int $count, int $window): void {
    $event = 'brebo_deal_customer.' . $event;
    $key = hash('sha256', $value);
    if (!$this->flood->isAllowed($event, $count, $window, $key)) {
      throw new \DomainException('customer_intake_rate_limited');
    }
    $this->flood->register($event, $window, $key);
  }

  private function renderPage(array $state, ?array $view, string $notice): Response {
    $h = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $csrf = '<input type="hidden" name="csrf" value="' . $h($state['csrf']) . '">';
    $form = '<form method="post" action="' . self::PATH . '">' . $csrf;
    $reset = $form . '<button class="secondary" name="action" value="reset">Afsluiten (na afsluiten is mogelijk een nieuwe uitnodiging nodig)</button></form>';
    $body = '<div class="brand">BREBO <span>BOUW EN ADVIES</span></div><p class="eyebrow">PERSOONLIJKE AANVRAAG</p><h1>Uw aanvraag aanvullen</h1>';
    if ($notice !== '') {
      $body .= '<p role="status" class="notice">' . $h($notice) . '</p>';
    }
    if (isset($state['office_session'])) {
      if ($view === NULL) {
        return $this->response($body . '<p>Uw gegevens zijn niet beschikbaar.</p>' . $reset);
      }
      if (($view['submitted'] ?? FALSE) === TRUE) {
        return $this->response($body . '<h2>Bedankt voor uw aanvullingen</h2><p>BREBO beoordeelt uw antwoorden en neemt indien nodig contact met u op.</p>' . $reset);
      }
      $body .= '<p>Beantwoord de vragen die op uw aanvraag van toepassing zijn. U kunt tussentijds opslaan en later in deze browser verdergaan.</p>';
      $body .= $form . '<input type="hidden" name="revision" value="' . $h($view['revision'] ?? '') . '">';
      foreach (($view['questions'] ?? []) as $key => $question) {
        if (!is_string($key) || !preg_match('/^q_[a-z0-9_]{1,60}$/D', $key) || !is_array($question)) {
          continue;
        }
        $value = $view['answers'][$key] ?? '';
        $body .= '<fieldset><legend>' . $h($question['label'] ?? '') . '</legend>';
        if (($question['type'] ?? '') === 'choice') {
          $body .= '<div class="choices">';
          foreach (($question['options'] ?? []) as $option => $label) {
            $checked = ($value === $option || ($value === '' && $option === 'unknown')) ? ' checked' : '';
            $body .= '<label><input type="radio" name="answers[' . $h($key) . ']" value="' . $h($option) . '"' . $checked . '> ' . $h($label) . '</label>';
          }
          $body .= '</div>';
        }
        else {
          $body .= '<label class="sr">Uw antwoord<textarea name="answers[' . $h($key) . ']" maxlength="2000" rows="3">' . $h($value) . '</textarea></label>';
        }
        if (($question['file_requested'] ?? FALSE) === TRUE) {
          $body .= '<p class="hint">Documenten uploaden is in deze testversie nog niet beschikbaar. Geef aan of u het document heeft.</p>';
        }
        if ($key === 'q_mjop_sustainability') {
          $body .= '<p class="hint">Sla uw antwoord op om eventuele vervolgvragen te openen.</p>';
        }
        $body .= '</fieldset>';
      }
      $body .= '<div class="actions"><button name="action" value="save">Opslaan en verder</button><button name="action" value="submit" class="secondary">Opslaan en indienen</button></div></form>' . $reset;
      return $this->response($body);
    }
    if (!empty($state['challenge'])) {
      return $this->response($body . '<h2>Bevestig uw e-mailadres</h2><p>Vul de code uit uw e-mail in. De code is tien minuten geldig.</p>' . $form . '<label>Beveiligingscode<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{8}" maxlength="8" required></label><button name="action" value="verify">Verifiëren</button></form>' . $reset);
    }
    $body .= '<h2>Open uw persoonlijke uitnodiging</h2><p>Vul het e-mailadres in waarop u de uitnodiging heeft ontvangen. Voor uw veiligheid sturen we een extra beveiligingscode.</p>';
    $body .= $form . '<label id="invitation-label">Uitnodigingscode<input id="invitation" type="password" name="invitation" autocomplete="off" minlength="64" maxlength="64" required></label><label>E-mailadres<input type="email" name="email" maxlength="254" autocomplete="email" required></label><button name="action" value="begin">Stuur beveiligingscode</button></form>';
    return $this->response($body, 200, TRUE);
  }

  private function response(string $body, int $status = 200, bool $readFragment = FALSE): Response {
    $nonce = base64_encode(random_bytes(24));
    // Remove the invitation fragment from browser history; never place it in a query or HTTP path.
    $script = $readFragment ? '<script nonce="' . $nonce . '">(()=>{const m=location.hash.match(/^#uitnodiging=([a-f0-9]{64})$/);if(location.hash)history.replaceState(null,"",location.pathname);if(m){document.getElementById("invitation").value=m[1];document.getElementById("invitation-label").hidden=true;}})();</script>' : '';
    $html = '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>Uw aanvraag | BREBO</title><style nonce="' . $nonce . '">*{box-sizing:border-box}body{margin:0;background:#f4f6f7;color:#172d39;font:16px/1.6 system-ui,sans-serif}main{max-width:760px;margin:32px auto;padding:32px;background:#fff;border:1px solid #dfe5e8;border-radius:16px}.brand{font-size:23px;font-weight:800;letter-spacing:1px;border-bottom:1px solid #dfe5e8;padding-bottom:18px}.brand span,.eyebrow{font-size:11px;font-weight:700;letter-spacing:1.5px;color:#52636d}.eyebrow{margin-top:24px}h1{font-size:clamp(28px,5vw,39px);line-height:1.15;margin:0 0 16px}h2{font-size:22px}label,legend{font-weight:600}label{display:block;margin:12px 0}input:not([type=radio]),textarea{display:block;width:100%;margin-top:6px;padding:12px;border:1px solid #8596a0;border-radius:8px;font:inherit;background:#fff;color:inherit}fieldset{min-width:0;border:1px solid #dfe5e8;border-radius:10px;padding:14px 18px;margin:20px 0}legend{padding:0 5px}.choices{display:flex;flex-wrap:wrap;gap:8px 20px}.choices label{font-weight:400;margin:4px 0}.hint{font-size:14px;color:#52636d}.notice{padding:12px 16px;background:#edf3f5;border-left:3px solid #176a7c}button{font:600 16px system-ui;padding:12px 18px;border:1px solid #176a7c;background:#176a7c;color:#fff;border-radius:8px;cursor:pointer;margin:8px 6px 8px 0}button.secondary{color:#176a7c;background:white}.actions{display:flex;flex-wrap:wrap;gap:6px}button:focus-visible,input:focus-visible,textarea:focus-visible{outline:3px solid #db9a27;outline-offset:2px}[hidden]{display:none!important}@media(max-width:600px){main{margin:12px;padding:20px}.actions button{width:100%}}</style></head><body><main>' . $body . '</main>' . $script . '</body></html>';
    return new Response($html, $status, [
      'Content-Type' => 'text/html; charset=UTF-8',
      'Cache-Control' => 'no-store, private, max-age=0',
      'Referrer-Policy' => 'no-referrer',
      'X-Robots-Tag' => 'noindex, nofollow, noarchive',
      'X-Content-Type-Options' => 'nosniff',
      'X-Frame-Options' => 'DENY',
      'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce . "'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
    ]);
  }
}
