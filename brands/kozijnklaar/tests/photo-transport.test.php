<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/integration/OfficeTestTransport.php';
function rejects(callable $fn):void {
    try { $fn(); } catch (InvalidArgumentException $expected) { return; }
    throw new RuntimeException('invalid_input_accepted');
}
$endpoint='https://office-test.brebobv.nl/office-test/api/intake/v1/receive';
$a=str_repeat('a',32); $b=str_repeat('b',32);
rejects(fn()=>new OfficeTestTransport('https://office.brebobv.nl/office-test/api/intake/v1/receive',$a,$b));
rejects(fn()=>new OfficeTestTransport($endpoint.'?x=1',$a,$b));
rejects(fn()=>new OfficeTestTransport($endpoint,$a,$a));
rejects(fn()=>new OfficeTestTransport($endpoint,'short',$b));
$t=new OfficeTestTransport($endpoint,$a,$b);
$fixture=['source'=>'kozijnklaar','request_id'=>'KK-FICTIEF-TEST',
    'kozijnklaar_details'=>['benefit'=>['answers'=>['photos'=>'yes']]]];
rejects(fn()=>$t->send(array_replace($fixture,['request_id'=>'KK-LIVE-1']),[]));
rejects(fn()=>$t->send($fixture,array_fill(0,11,'fake')));
rejects(fn()=>$t->send($fixture,['not a photo']));
rejects(fn()=>$t->send($fixture,[str_repeat('x',10*1024*1024+1)]));
$no=$fixture; $no['kozijnklaar_details']['benefit']['answers']['photos']='no';
rejects(fn()=>$t->send($no,['fake']));
$raw='{"version":"kozijnklaar-photo-v1","request_id":"KK-FICTIEF-TEST","image_base64":"abc"}';
$nonce=str_repeat('f',64); $timestamp='1793836800';
$headers=OfficeTestTransport::signedHeaders('kozijnklaar-photo',$raw,$b,$timestamp,$nonce);
$expected='X-Office-Intake-Signature: sha256='.hash_hmac('sha256','kozijnklaar-photo'."\n".$timestamp."\n".$nonce."\n".$raw,$b);
if (!in_array($expected,$headers,true) || !in_array('X-Office-Intake-Source: kozijnklaar-photo',$headers,true)
    || !in_array('X-Office-Intake-Nonce: '.$nonce,$headers,true)) throw new RuntimeException('photo_signature_mismatch');
echo "Photo transport validation and signature OK (offline)\n";
