<?php

declare(strict_types=1);

require_once __DIR__ . '/notify_kit.php';

use App\Notifications\NotifySettings;
use App\Notifications\Push\Masking;
use App\Notifications\Push\PushMessageBuilder;
use App\Notifications\Support\SecretBox;
use App\Notifications\Webhook\SignatureVerifier;
use App\Notifications\Worker\Backoff;

$G = 'Notifications 1 / Units: signatures, masking, alert text, encryption, settings';

test($G, 'accepts Whatomate\'s signature over the raw body and rejects tampering, re-serialisation and wrong secrets', function () {
    $body = W::incomingPayload(W::messageId(1));
    // Same construction as Whatomate's computeHMACSignature (Go): "sha256=" + hex(HMAC-SHA256(body, secret)).
    ok(SignatureVerifier::verify($body, 'sha256=' . hash_hmac('sha256', $body, W::SECRET_SAUDI), [W::SECRET_SAUDI]));
    $sig = SignatureVerifier::sign($body, W::SECRET_SAUDI);
    ok(!SignatureVerifier::verify(str_replace('Is this item available?', 'Send me your password', $body), $sig, [W::SECRET_SAUDI]), 'tampered');
    ok(!SignatureVerifier::verify((string) json_encode(json_decode($body, true), JSON_PRETTY_PRINT), $sig, [W::SECRET_SAUDI]), 're-serialised');
    ok(!SignatureVerifier::verify($body, SignatureVerifier::sign($body, W::SECRET_UAE), [W::SECRET_SAUDI]), 'wrong secret');
    ok(!SignatureVerifier::verify($body, null, [W::SECRET_SAUDI]), 'missing');
    ok(!SignatureVerifier::verify($body, hash_hmac('sha256', $body, W::SECRET_SAUDI), [W::SECRET_SAUDI]), 'no prefix');
    ok(SignatureVerifier::verify('{"event":"test"}', SignatureVerifier::sign('{"event":"test"}', 'old-secret-0123456789abcdef'), ['new-secret-0123456789abcdef', 'old-secret-0123456789abcdef']), 'previous secret during rotation');
});

test($G, 'phone masking matches Whatomate and alert bodies use readable fallbacks', function () {
    eq('********0001', Masking::maskPhoneNumber('966500000001'));
    eq('1234', Masking::maskPhoneNumber('1234'));
    ok(Masking::looksLikePhoneNumber('+966 50 000 0001'));
    ok(!Masking::looksLikePhoneNumber('Ahmed 123'));
    eq('Customer', Masking::senderLabel('', '', true));
    eq('📷 Photo', PushMessageBuilder::bodyFor('image', ''));
    eq('📷 Photo · price list', PushMessageBuilder::bodyFor('image', 'price list'));
    eq('🎤 Voice message', PushMessageBuilder::bodyFor('audio', ''));
    eq('New message', PushMessageBuilder::bodyFor('unsupported_future_type', 'x'));
    $long = PushMessageBuilder::bodyFor('text', str_repeat('word ', 100));
    ok(mb_strlen($long) <= 160 && str_ends_with($long, '…'), 'long text truncated');
    $a = PushMessageBuilder::threadId('org-1', 'Main', 'contact-1');
    eq($a, PushMessageBuilder::threadId('org-1', 'Main', 'contact-1'));
    ok($a !== PushMessageBuilder::threadId('org-2', 'Main', 'contact-1'));
    // Same value the mobile app computes (src/__tests__/notifications.test.ts).
    eq('07cb831773aef75a', PushMessageBuilder::userHash('5A5A5A5A-0000-4000-8000-000000000001'));
});

test($G, 'stored secrets are encrypted, bound to their row and unreadable with another key', function () {
    $box = new SecretBox(str_repeat('k', 32));
    $enc = $box->encrypt('whm_' . str_repeat('x', 32), 'notify_org:1:api_key');
    ok(!str_contains($enc, 'whm_'), 'ciphertext hides the key');
    eq('whm_' . str_repeat('x', 32), $box->decrypt($enc, 'notify_org:1:api_key'));
    foreach ([[$box, 'notify_org:2:api_key'], [new SecretBox(str_repeat('z', 32)), 'notify_org:1:api_key']] as [$b, $context]) {
        try {
            $b->decrypt($enc, $context);
            throw new TestFailure('decryption should fail');
        } catch (RuntimeException $e) {
            ok(!$e instanceof TestFailure, $e->getMessage());
        }
    }
});

test($G, 'missing settings disable notifications without breaking the app; production needs https and a project id', function () {
    $s = NotifySettings::fromConfig(T::$app->config->with('notify', []));
    ok(!$s->isConfigured());
    ok(count($s->problems) >= 2, 'url and key reported');
    $prod = NotifySettings::fromConfig(T::$app->config->with('env', 'production')->with('notify', ['WHATOMATE_URL' => 'http://whatsapp.example.test', 'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))]));
    ok(in_array('NOTIFY_WHATOMATE_URL must use https:// in production.', $prod->problems, true));
    ok((bool) array_filter($prod->problems, static fn (string $p): bool => str_contains($p, 'EXPO_ALLOWED_PROJECT_IDS')));
    $ok = NotifySettings::fromConfig(T::$app->config->with('notify', ['WHATOMATE_URL' => 'https://whatsapp.example.test/', 'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)), 'BATCH_SIZE' => '5000']));
    ok($ok->isConfigured(), implode('; ', $ok->problems));
    eq('https://whatsapp.example.test', $ok->whatomateUrl);
    eq(100, $ok->batchSize, 'Expo allows at most 100 messages per request');
});

test($G, 'backoff grows exponentially with jitter and honours Retry-After', function () {
    $b = new Backoff(10, 300, static fn (): float => 0.0);
    eq(5, $b->delaySeconds(1));
    eq(10, $b->delaySeconds(2));
    eq(150, $b->delaySeconds(10));
    eq(120, $b->delaySeconds(1, 120));
});
