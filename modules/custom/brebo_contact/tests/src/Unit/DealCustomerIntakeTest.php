<?php

declare(strict_types=1);

namespace Drupal\Tests\brebo_contact\Unit;

use Drupal\brebo_contact\Controller\DealCustomerIntakeController;
use Drupal\brebo_contact\Service\DealCustomerIntakeClient;
use Drupal\brebo_contact\Service\DealCustomerMailboxChallenge;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as RemoteResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require_once dirname(__DIR__, 3) . '/src/Service/DealCustomerMailboxChallenge.php';
require_once dirname(__DIR__, 3) . '/src/Service/DealCustomerIntakeClient.php';
require_once dirname(__DIR__, 3) . '/src/Controller/DealCustomerIntakeController.php';

final class DealCustomerIntakeTest extends TestCase {

  private const HOST = 'dev-platform.example.invalid';
  private const SECRET = 'synthetic-only-customer-intake-test-secret';
  private const EMAIL = 'customer@example.invalid';

  private function settings(bool $enabled = TRUE, bool $mail = TRUE): void {
    new Settings([
      'brebo_deal_customer_portal_test_host' => self::HOST,
      'brebo_deal_customer_portal_secret' => self::SECRET,
      'brebo_deal_customer_portal_enabled' => $enabled,
      'brebo_deal_customer_portal_mail_enabled' => $mail,
      'brebo_deal_customer_portal_test_recipient' => self::EMAIL,
    ]);
  }

  public function testMailboxChallengeExpiresAndIsConsumed(): void {
    $token = str_repeat('a', 64);
    $issued = DealCustomerMailboxChallenge::issue($token, self::EMAIL, 1000, self::SECRET, TRUE);
    $state = $issued['state'];
    self::assertArrayNotHasKey('code', $state);
    self::assertNotSame($issued['code'], $state['digest']);
    self::assertSame(['invitation_token' => $token, 'verified_email' => self::EMAIL], DealCustomerMailboxChallenge::verify($state, $issued['code'], 1001, self::SECRET));
    self::assertSame([], $state);
    self::assertNull(DealCustomerMailboxChallenge::verify($state, $issued['code'], 1002, self::SECRET));

    $issued = DealCustomerMailboxChallenge::issue($token, self::EMAIL, 1000, self::SECRET, TRUE);
    $state = $issued['state'];
    self::assertNull(DealCustomerMailboxChallenge::verify($state, $issued['code'], 1600, self::SECRET));
    self::assertSame([], $state);
    $state = $issued['state'];
    for ($i = 0; $i < 5; $i++) {
      self::assertNull(DealCustomerMailboxChallenge::verify($state, 'invalid', 1001, self::SECRET));
    }
    self::assertSame([], $state);

    $issued = DealCustomerMailboxChallenge::issue($token, self::EMAIL, 1000, self::SECRET, FALSE);
    $state = $issued['state'];
    self::assertNull(DealCustomerMailboxChallenge::verify($state, $issued['code'], 1001, self::SECRET));
  }

  private function request(Session $session, string $method = 'GET', array $post = [], string $host = self::HOST, string $path = '/aanvraag/aanvullen', array $server = []): Request {
    $request = Request::create('https://' . $host . $path, $method, $post, [], [], $server);
    $request->setSession($session);
    return $request;
  }

  private function csrf(string $html): string {
    self::assertSame(1, preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $m));
    return $m[1];
  }

  private function controller(array $responses, array &$history, MailManagerInterface $mail): DealCustomerIntakeController {
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($history));
    $flood = $this->createMock(FloodInterface::class);
    $flood->method('isAllowed')->willReturn(TRUE);
    return new DealCustomerIntakeController(new DealCustomerIntakeClient(new Client(['handler' => $handler])), $flood, $mail);
  }

  public function testPrivateQuestionnaireJourneyWithNoRealTransport(): void {
    $this->settings();
    $token = str_repeat('a', 64);
    $officeSession = str_repeat('b', 64);
    $question = ['label' => 'Duurzaamheid onderzoeken?', 'type' => 'choice', 'options' => ['unknown' => 'Nog onbekend', 'yes' => 'Ja', 'no' => 'Nee'], 'file_requested' => FALSE];
    $follow = ['label' => 'Energiegegevens beschikbaar?', 'type' => 'choice', 'options' => ['unknown' => 'Nog onbekend', 'yes' => 'Ja', 'no' => 'Nee'], 'file_requested' => TRUE];
    $initial = ['questions' => ['q_mjop_sustainability' => $question], 'answers' => [], 'revision' => 0, 'submitted' => FALSE, 'uploads_available' => FALSE];
    $withFollow = ['questions' => ['q_mjop_sustainability' => $question, 'q_energy_docs' => $follow], 'answers' => ['q_mjop_sustainability' => 'yes'], 'revision' => 1, 'submitted' => FALSE, 'uploads_available' => FALSE];
    $saved = $withFollow;
    $saved['revision'] = 2;
    $saved['answers']['q_energy_docs'] = 'no';
    $submitted = $saved;
    $submitted['submitted'] = TRUE;
    $responses = array_map(static fn(array $p): RemoteResponse => new RemoteResponse(200, ['Content-Type' => 'application/json'], json_encode($p, JSON_THROW_ON_ERROR)), [
      ['eligible' => TRUE], ['session' => $officeSession, 'intake' => $initial], $initial, $withFollow, $saved, $submitted,
    ]);
    $mail = $this->createMock(MailManagerInterface::class);
    $code = '';
    $mail->expects(self::once())->method('mail')->willReturnCallback(static function ($module, $key, $to, $language, $params) use (&$code): array {
      self::assertSame(self::EMAIL, $to);
      self::assertSame('deal_customer_verification', $key);
      self::assertSame(1, preg_match('/\b[0-9]{8}\b/', $params['body'], $m));
      $code = $m[0];
      return ['result' => TRUE];
    });
    $history = [];
    $controller = $this->controller($responses, $history, $mail);
    $session = new Session(new MockArraySessionStorage());
    $first = $controller->page($this->request($session));
    self::assertSame(200, $first->getStatusCode());
    self::assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
    self::assertSame('no-referrer', $first->headers->get('Referrer-Policy'));
    self::assertStringContainsString('history.replaceState', $first->getContent());
    $csrf = $this->csrf($first->getContent());
    self::assertSame(403, $controller->page($this->request($session, 'POST', ['action' => 'begin', 'csrf' => 'wrong']))->getStatusCode());
    self::assertSame(403, $controller->page($this->request($session, 'POST', ['action' => 'begin', 'csrf' => $csrf], self::HOST, '/aanvraag/aanvullen', ['HTTP_ORIGIN' => 'https://other.invalid']))->getStatusCode());
    $check = $controller->page($this->request($session, 'POST', ['action' => 'begin', 'csrf' => $csrf, 'invitation' => $token, 'email' => self::EMAIL]));
    self::assertStringContainsString('Bevestig uw e-mailadres', $check->getContent());
    self::assertNotSame('', $code);
    self::assertStringNotContainsString($code, $check->getContent());
    $view = $controller->page($this->request($session, 'POST', ['action' => 'verify', 'csrf' => $csrf, 'code' => $code]));
    self::assertStringContainsString('Duurzaamheid onderzoeken?', $view->getContent());
    self::assertStringNotContainsString($officeSession, $view->getContent());
    self::assertStringNotContainsString($token, $view->getContent());
    $csrf = $this->csrf($view->getContent());
    $more = $controller->page($this->request($session, 'POST', ['action' => 'submit', 'csrf' => $csrf, 'revision' => '0', 'answers' => ['q_mjop_sustainability' => 'yes']]));
    self::assertStringContainsString('Energiegegevens beschikbaar?', $more->getContent());
    self::assertStringContainsString('aanvullende vragen geopend', $more->getContent());
    self::assertCount(4, $history);
    $done = $controller->page($this->request($session, 'POST', ['action' => 'submit', 'csrf' => $csrf, 'revision' => '1', 'answers' => ['q_mjop_sustainability' => 'yes', 'q_energy_docs' => 'no']]));
    self::assertStringContainsString('Bedankt voor uw aanvullingen', $done->getContent());
    self::assertCount(6, $history);
    foreach ($history as $entry) {
      $request = $entry['request'];
      self::assertSame('https://office-test.brebobv.nl/office-test/api/customer-intake/v1/request', (string) $request->getUri());
      self::assertSame('', $request->getHeaderLine('Cookie'));
      $signature = 'sha256=' . hash_hmac('sha256', "deal_customer_portal\n" . $request->getHeaderLine('X-Office-Intake-Timestamp') . "\n" . $request->getHeaderLine('X-Office-Intake-Nonce') . "\n" . (string) $request->getBody(), self::SECRET);
      self::assertSame($signature, $request->getHeaderLine('X-Office-Intake-Signature'));
    }
    self::assertCount(6, array_unique(array_map(static fn(array $e): string => $e['request']->getHeaderLine('X-Office-Intake-Nonce'), $history)));
  }

  public function testDisabledAndWrongHostDoNotSendOrCallOffice(): void {
    $this->settings(FALSE);
    $history = [];
    $mail = $this->createMock(MailManagerInterface::class);
    $mail->expects(self::never())->method('mail');
    $controller = $this->controller([], $history, $mail);
    $session = new Session(new MockArraySessionStorage());
    self::assertSame(404, $controller->page($this->request($session))->getStatusCode());
    $this->settings(TRUE, FALSE);
    self::assertSame(404, $controller->page($this->request($session, 'GET', [], 'brebobv.nl'))->getStatusCode());
    self::assertSame(404, $controller->page($this->request($session, 'GET', [], self::HOST, '/aanvraag/aanvullen?token=bad'))->getStatusCode());
    $csrf = $this->csrf($controller->page($this->request($session))->getContent());
    $check = $controller->page($this->request($session, 'POST', ['action' => 'begin', 'csrf' => $csrf, 'invitation' => str_repeat('a', 64), 'email' => self::EMAIL]));
    self::assertStringContainsString('Als uw uitnodiging en e-mailadres overeenkomen', $check->getContent());
    self::assertSame([], $history);
  }

}
