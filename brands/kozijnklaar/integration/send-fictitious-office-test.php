#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CLI-only, fictitious test intake sender. NEVER place under public/.
 * Requires an explicitly configured HTTPS Office-test endpoint and secret.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$endpoint = getenv('KOZIJNKLAAR_OFFICE_TEST_ENDPOINT');
$secret = getenv('KOZIJNKLAAR_OFFICE_TEST_SECRET');
if (!is_string($endpoint) || !is_string($secret) || strlen($secret) < 32) {
    fwrite(STDERR, "Missing test endpoint or secret (minimum 32 bytes).\n");
    exit(2);
}
$url = parse_url($endpoint);
if (!is_array($url) || ($url['scheme'] ?? '') !== 'https'
    || ($url['host'] ?? '') !== 'office-test.brebobv.nl'
    || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
    || isset($url['query']) || isset($url['port'])
    || ($url['path'] ?? '') === '' || !str_starts_with($url['path'], '/office-test/')) {
    fwrite(STDERR, "Only the exact Office-test HTTPS host and /office-test/ route are allowed.\n");
    exit(2);
}
$fixture = [
    'source' => 'kozijnklaar',
    'request_id' => 'KK-FICTIEF-' . bin2hex(random_bytes(12)),
    'disciplines' => ['levering_montage'],
    'kozijnklaar_details' => [
        'version' => 'kozijnklaar-intake-v1',
        'designs' => [[
            'id' => 1, 'product' => 'kozijn', 'width_mm' => 1500,
            'height_mm' => 1400, 'material' => 'Kunststof', 'layout' => 'two',
            'color' => 'antraciet', 'quantity' => 2, 'location' => 'Woonkamer',
        ]],
        'benefit' => [
            'version' => 'klikvoordeel-demo-v1',
            'answers' => [
                'dimensions' => 'yes', 'photos' => 'unknown', 'combined' => null,
                'flexible' => 'no', 'clear' => 'yes',
            ],
        ],
        'situation' => 'Bestaande woning',
        'notes' => 'Fictieve CLI-test; geen persoonsgegevens',
    ],
];
$raw = json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$source = 'kozijnklaar';
$timestamp = (string) time();
$nonce = bin2hex(random_bytes(32));
$signature = 'sha256=' . hash_hmac('sha256', "$source\n$timestamp\n$nonce\n$raw", $secret);
$curl = curl_init($endpoint);
if ($curl === false) {
    fwrite(STDERR, "Could not initialize HTTP transport.\n");
    exit(3);
}
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $raw,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-Office-Intake-Source: ' . $source,
        'X-Office-Intake-Timestamp: ' . $timestamp,
        'X-Office-Intake-Nonce: ' . $nonce,
        'X-Office-Intake-Signature: ' . $signature,
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);
$response = curl_exec($curl);
$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
$error = curl_error($curl);
curl_close($curl);
if ($response === false) {
    fwrite(STDERR, "Transport error: " . $error . "\n");
    exit(3);
}
$data = json_decode($response, true);
if ($status !== 202 || !is_array($data) || !isset($data['request_id'])) {
    fwrite(STDERR, "Office-test rejected fictitious intake (HTTP $status).\n");
    exit(4);
}
echo json_encode(['status' => 'accepted', 'http_status' => $status,
    'office_request_id' => $data['request_id'], 'source_request_id' => $fixture['request_id']],
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
