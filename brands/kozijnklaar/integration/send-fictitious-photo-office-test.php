#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 2 || $argv[1] !== '--send-fictitious-photo') {
    fwrite(STDERR,"Explicit --send-fictitious-photo required; no customer data.\n");
    exit(2);
}
require_once __DIR__.'/OfficeTestTransport.php';
try {
    $transport = new OfficeTestTransport(
        (string)getenv('KOZIJNKLAAR_OFFICE_TEST_ENDPOINT'),
        (string)getenv('KOZIJNKLAAR_OFFICE_TEST_SECRET'),
        (string)getenv('KOZIJNKLAAR_OFFICE_TEST_PHOTO_SECRET')
    );
    // An optional stable fixture identity makes a partial delivery safely retryable.
    $id = getenv('KOZIJNKLAAR_FICTITIOUS_REQUEST_ID') ?: 'KK-FICTIEF-'.bin2hex(random_bytes(12));
    $intake = [
        'source'=>'kozijnklaar','request_id'=>$id,'disciplines'=>['levering_montage'],
        'kozijnklaar_details'=>[
            'version'=>'kozijnklaar-intake-v1',
            'designs'=>[['id'=>1,'product'=>'kozijn','width_mm'=>1500,'height_mm'=>1400,
                'material'=>'Kunststof','layout'=>'two','color'=>'antraciet','quantity'=>2,'location'=>'Test']],
            'benefit'=>['version'=>'klikvoordeel-demo-v1','answers'=>[
                'dimensions'=>'yes','photos'=>'yes','combined'=>null,'flexible'=>'no','clear'=>'yes']],
            'situation'=>'Bestaande woning','notes'=>'Fictieve fotoketenproef; geen persoonsgegevens',
        ],
    ];
    // Synthetic one-pixel image, never read customer files.
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=',true);
    if ($image === false) throw new RuntimeException('fixture_invalid');
    fwrite(STDERR,"Fictitious request ID: ".$id."\n");
    $receipt = $transport->send($intake,[$image]);
    echo json_encode(['status'=>'accepted']+$receipt,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    // No raw payload, response, secret or customer data in error output.
    fwrite(STDERR,"Office-test photo chain failed (".get_class($e)."). Retry only with the same fixture request ID after checking the cause.\n");
    exit(3);
}
