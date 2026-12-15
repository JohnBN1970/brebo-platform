<?php
declare(strict_types=1);

/** Server-side Office-test transport. Never deploy into the static public webroot. */
final class OfficeTestTransport
{
    private const ENDPOINT = 'https://office-test.brebobv.nl/office-test/api/intake/v1/receive';

    public function __construct(
        private readonly string $endpoint,
        private readonly string $intakeSecret,
        private readonly string $photoSecret
    ) {
        if ($endpoint !== self::ENDPOINT || strlen($intakeSecret) < 32
            || strlen($photoSecret) < 32 || hash_equals($intakeSecret, $photoSecret)) {
            throw new InvalidArgumentException('invalid_test_transport_configuration');
        }
    }

    /** @return array{source_request_id:string,office_request_id:int,document_ids:list<int>} */
    public function send(array $intake, array $photos): array
    {
        $requestId = $intake['request_id'] ?? null;
        if (($intake['source'] ?? null) !== 'kozijnklaar'
            || !is_string($requestId) || !preg_match('/^KK-FICTIEF-[A-Za-z0-9_-]{1,70}$/D', $requestId)
            || !array_is_list($photos) || count($photos) > 10
            || ($photos !== [] && ($intake['kozijnklaar_details']['benefit']['answers']['photos'] ?? null) !== 'yes')) {
            throw new InvalidArgumentException('invalid_test_intake');
        }
        // Validate every image before the first network call.
        $images = [];
        foreach ($photos as $bytes) {
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024) {
                throw new InvalidArgumentException('invalid_photo_size');
            }
            $info = @getimagesizefromstring($bytes);
            if ($info === false || !in_array($info['mime'] ?? '', ['image/jpeg','image/png','image/webp'], true)
                || $info[0] * $info[1] > 40000000) {
                throw new InvalidArgumentException('unsupported_photo');
            }
            $images[hash('sha256', $bytes)] = $bytes;
        }
        $parent = $this->post('kozijnklaar', $intake, $this->intakeSecret, 49152);
        if (!is_int($parent['request_id'] ?? null) || $parent['request_id'] < 1) {
            throw new RuntimeException('invalid_intake_receipt');
        }
        $documents = [];
        foreach ($images as $bytes) {
            $receipt = $this->post('kozijnklaar-photo', [
                'version'=>'kozijnklaar-photo-v1',
                'request_id'=>$requestId,
                'image_base64'=>base64_encode($bytes),
            ], $this->photoSecret, 14000000);
            if (($receipt['request_id'] ?? null) !== $requestId
                || !is_int($receipt['document_id'] ?? null) || $receipt['document_id'] < 1) {
                throw new RuntimeException('invalid_photo_receipt');
            }
            $documents[] = $receipt['document_id'];
        }
        return ['source_request_id'=>$requestId,'office_request_id'=>$parent['request_id'],'document_ids'=>$documents];
    }

    public static function signedHeaders(string $source, string $raw, string $secret, string $timestamp, string $nonce): array
    {
        return [
            'Content-Type: application/json',
            'X-Office-Intake-Source: '.$source,
            'X-Office-Intake-Timestamp: '.$timestamp,
            'X-Office-Intake-Nonce: '.$nonce,
            'X-Office-Intake-Signature: sha256='.hash_hmac('sha256', "$source\n$timestamp\n$nonce\n$raw", $secret),
        ];
    }

    private function post(string $source, array $payload, string $secret, int $maxBytes): array
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($raw) > $maxBytes) throw new InvalidArgumentException('signed_payload_too_large');
        $curl = curl_init($this->endpoint);
        if ($curl === false) throw new RuntimeException('transport_unavailable');
        $response = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$raw,
                CURLOPT_HTTPHEADER=>self::signedHeaders($source,$raw,$secret,(string)time(),bin2hex(random_bytes(32))),
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>30,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$response):int {
                    if (strlen($response)+strlen($chunk)>16384) return 0;
                    $response.=$chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($curl);
            $status = (int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        } finally {
            curl_close($curl);
        }
        if ($ok === false || $status !== 202) throw new RuntimeException('office_test_transport_failed_http_'.$status);
        $receipt = json_decode($response,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($receipt)) throw new RuntimeException('invalid_office_receipt');
        return $receipt;
    }
}
