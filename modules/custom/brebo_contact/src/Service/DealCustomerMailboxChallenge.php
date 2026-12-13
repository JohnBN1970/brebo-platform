<?php

declare(strict_types=1);

namespace Drupal\brebo_contact\Service;

/** Short-lived, session-bound mailbox proof. Persist no plaintext verification code. */
final class DealCustomerMailboxChallenge {

  private const TTL = 600;
  private const MAX_ATTEMPTS = 5;

  public static function issue(string $token, string $email, int $now, string $secret, bool $eligible): array {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !filter_var($email, FILTER_VALIDATE_EMAIL)
      || strlen($email) > 254 || strlen($secret) < 32 || $now < 1) {
      throw new \DomainException('invalid_mailbox_challenge');
    }
    $code = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(32));
    return [
      'code' => $code,
      'state' => [
        'token' => $token,
        'email' => $email,
        'salt' => $salt,
        'digest' => self::digest($code, $salt, $token, $email, $secret),
        'expires_at' => $now + self::TTL,
        'attempts' => 0,
        'eligible' => $eligible,
      ],
    ];
  }

  /** Increment every attempt, consume a successful proof before gateway exchange. */
  public static function verify(array &$state, string $code, int $now, string $secret): ?array {
    if (!isset($state['expires_at'], $state['attempts'], $state['token'], $state['email'], $state['salt'], $state['digest'])
      || (int) $state['expires_at'] <= $now || (int) $state['attempts'] >= self::MAX_ATTEMPTS
      || strlen($secret) < 32) {
      $state = [];
      return NULL;
    }
    $state['attempts']++;
    if (!preg_match('/^[0-9]{8}$/D', $code)
      || !hash_equals($state['digest'], self::digest($code, $state['salt'], $state['token'], $state['email'], $secret))
      || ($state['eligible'] ?? FALSE) !== TRUE) {
      if ($state['attempts'] >= self::MAX_ATTEMPTS) {
        $state = [];
      }
      return NULL;
    }
    $proof = ['invitation_token' => $state['token'], 'verified_email' => $state['email']];
    $state = [];
    return $proof;
  }

  private static function digest(string $code, string $salt, string $token, string $email, string $secret): string {
    return hash_hmac('sha256', "mailbox-challenge-v1\n" . $salt . "\n" . $token . "\n" . strtolower($email) . "\n" . $code, $secret);
  }
}
