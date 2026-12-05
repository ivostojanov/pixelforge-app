<?php

use App\Pixelforge\InvalidWebhookSignature;
use App\Pixelforge\WebhookSignature;

beforeEach(function () {
    $this->secret = 'whsec_unit';
    $this->verifier = new WebhookSignature($this->secret, toleranceSeconds: 300);
    $this->body = '{"id":"evt_1","type":"generation.succeeded","data":{"object":{"id":"gen_1"}}}';
    $this->now = 1_762_265_009;
});

it('accepts a valid signature over "t.rawbody"', function () {
    $header = 't=' . $this->now . ',v1=' . hash_hmac('sha256', $this->now . '.' . $this->body, $this->secret);

    $this->verifier->verify($this->body, $header, now: $this->now);
})->throwsNoExceptions();

it('accepts timestamps up to the tolerance', function () {
    $header = WebhookSignature::header($this->body, $this->now - 300, $this->secret);

    $this->verifier->verify($this->body, $header, now: $this->now);
})->throwsNoExceptions();

it('rejects timestamps older than 300 seconds', function () {
    $header = WebhookSignature::header($this->body, $this->now - 301, $this->secret);

    $this->verifier->verify($this->body, $header, now: $this->now);
})->throws(InvalidWebhookSignature::class, 'outside the allowed window');

it('rejects a body that was changed after signing, even by whitespace', function () {
    $header = WebhookSignature::header($this->body, $this->now, $this->secret);
    $reencoded = json_encode(json_decode($this->body, true), JSON_PRETTY_PRINT);

    $this->verifier->verify($reencoded, $header, now: $this->now);
})->throws(InvalidWebhookSignature::class, 'does not match');

it('rejects a signature made with another secret', function () {
    $header = WebhookSignature::header($this->body, $this->now, 'whsec_other');

    $this->verifier->verify($this->body, $header, now: $this->now);
})->throws(InvalidWebhookSignature::class, 'does not match');

it('rejects a signature for another timestamp', function () {
    $signature = WebhookSignature::sign($this->body, $this->now - 10, $this->secret);

    $this->verifier->verify($this->body, "t={$this->now},v1={$signature}", now: $this->now);
})->throws(InvalidWebhookSignature::class, 'does not match');

it('rejects missing or malformed headers', function (?string $header) {
    $this->verifier->verify($this->body, $header, now: $this->now);
})->throws(InvalidWebhookSignature::class)->with([
    null,
    '',
    'v1=abc',
    't=abc,v1=def',
    't=1762265009',
    'garbage',
]);

it('accepts any one of several v1 signatures (secret rotation)', function () {
    $valid = WebhookSignature::sign($this->body, $this->now, $this->secret);

    $this->verifier->verify($this->body, "t={$this->now},v1=deadbeef,v1={$valid}", now: $this->now);
})->throwsNoExceptions();

it('refuses everything when no secret is configured', function () {
    $verifier = new WebhookSignature('');
    $verifier->verify($this->body, WebhookSignature::header($this->body, $this->now, ''), now: $this->now);
})->throws(InvalidWebhookSignature::class, 'No webhook signing secret');
