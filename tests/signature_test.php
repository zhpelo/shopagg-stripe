<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/StripeSignature.php';

use Shopagg\Stripe\StripeSignature;

$secret = 'whsec_test_secret_123456';
$payload = '{"id":"evt_1","type":"checkout.session.completed","data":{"object":{"id":"cs_test_1","payment_status":"paid","payment_intent":"pi_1","metadata":{"order_number":"SO20261214ABC"}}}}';
$now = 1765700000;
$sig = hash_hmac('sha256', $now . '.' . $payload, $secret);
$header = "t={$now},v1={$sig}";

// 1. Valid signature passes
StripeSignature::verify($payload, $header, $secret, 300, $now + 10);

// 2. Tampered payload fails
$caughtTamper = false;
try {
    StripeSignature::verify($payload . ' ', $header, $secret, 300, $now + 10);
} catch (\InvalidArgumentException) {
    $caughtTamper = true;
}
assert($caughtTamper, 'Tampered payload must fail');

// 3. Replay outside tolerance fails
$caughtReplay = false;
try {
    StripeSignature::verify($payload, $header, $secret, 300, $now + 305);
} catch (\InvalidArgumentException) {
    $caughtReplay = true;
}
assert($caughtReplay, 'Expired timestamp must fail');

// 4. Missing header fails
$caughtMissing = false;
try {
    StripeSignature::verify($payload, '', $secret, 300, $now);
} catch (\InvalidArgumentException) {
    $caughtMissing = true;
}
assert($caughtMissing, 'Missing signature header must fail');

echo "PASS shopagg-stripe signature tests\n";
