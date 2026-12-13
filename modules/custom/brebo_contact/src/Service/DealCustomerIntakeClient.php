<?php

declare(strict_types=1);

namespace Drupal\brebo_contact\Service;

use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;

/** Dedicated signed server client; browsers never receive Office session credentials. */
final class DealCustomerIntakeClient {

  private const ENDPOINT = 'https://office-test.brebobv.nl/office-test/api/customer-intake/v1/request';
  private const SOURCE = 'deal_customer_portal';

  public function __construct(private readonly ClientInterface $httpClient) {}

  public function request(array $payload): array {
    $secret = (string) Settings::get('brebo_deal_customer_portal_secret', getenv('BREBO_DEAL_CUSTOMER_PORTAL_SECRET') ?: '');
    if (strlen($secret) < 32) {
      throw new \RuntimeException('customer_intake_unavailable');
    }
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($body) > 65536) {
      throw new \RuntimeException('customer_intake_unavailable');
    }
    $timestamp = (string) time();
    $nonce = bin2hex(random_bytes(32));
    $signature = 'sha256=' . hash_hmac('sha256', self::SOURCE . "\n" . $timestamp . "\n" . $nonce . "\n" . $body, $secret);
    try {
      $response = $this->httpClient->request('POST', self::ENDPOINT, [
        'headers' => [
          'Accept' => 'application/json',
          'Content-Type' => 'application/json',
          'X-Office-Intake-Timestamp' => $timestamp,
          'X-Office-Intake-Nonce' => $nonce,
          'X-Office-Intake-Signature' => $signature,
        ],
        'body' => $body,
        'allow_redirects' => FALSE,
        'cookies' => FALSE,
        'verify' => TRUE,
        'http_errors' => FALSE,
        'connect_timeout' => 5.0,
        'timeout' => 15.0,
      ]);
      if ($response->getStatusCode() === 409) {
        throw new \DomainException('customer_draft_conflict');
      }
      if ($response->getStatusCode() !== 200) {
        throw new \RuntimeException('customer_intake_unavailable');
      }
      $data = $response->getBody()->read(131073);
      if (strlen($data) > 131072 || !$response->getBody()->eof()) {
        throw new \RuntimeException('customer_intake_unavailable');
      }
      $decoded = json_decode($data, TRUE, 32, JSON_THROW_ON_ERROR);
      if (!is_array($decoded)) {
        throw new \RuntimeException('customer_intake_unavailable');
      }
      return $decoded;
    }
    catch (\DomainException $e) {
      if ($e->getMessage() === 'customer_draft_conflict') {
        throw new \DomainException('customer_draft_conflict');
      }
      throw new \RuntimeException('customer_intake_unavailable');
    }
    catch (\Throwable) {
      // Do not retain Guzzle exception chains: they may contain the request body.
      throw new \RuntimeException('customer_intake_unavailable');
    }
  }
}
