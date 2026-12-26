<?php

use ESolution\GoSend\Models\GoSendDelivery;

/*
 * Golden responses of the webhook (the package's only route), recorded from 2.2.0. It is a provider
 * callback: the body never changes, also not with ELGIBOR_RESPONSE_ENVELOPE on.
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/pest --filter=golden
 */
const GOSEND_LEGACY_FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

function goldenScenario($test): array
{
    GoSendDelivery::create(['order_no' => 'GK-11-1', 'store_order_id' => 'S1']);
    $payload = ['type' => 'DRIVER_FOUND', 'event_date' => 1648542933000, 'booking_id' => 'GK-11-1', 'status' => 'confirmed'];
    $out = [];
    foreach ([
        'webhook_401_missing_token' => [],
        'webhook_401_wrong_token' => ['Authorization' => 'wrong'],
        'webhook_200' => ['Authorization' => 'secret-token'],
    ] as $case => $headers) {
        $r = $test->postJson('/gosend/webhook', $payload, $headers);
        $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];
    }

    return $out;
}

it('answers the golden webhook responses byte-identically', function () {
    $actual = goldenScenario($this);

    if (env('RECORD_LEGACY')) {
        expect(env('CI'))->toBeEmpty();
        @mkdir(dirname(GOSEND_LEGACY_FIXTURE), 0777, true);
        file_put_contents(GOSEND_LEGACY_FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $this->markTestIncomplete('Recorded '.GOSEND_LEGACY_FIXTURE.'; rerun without RECORD_LEGACY.');
    }

    expect($actual)->toBe(json_decode(file_get_contents(GOSEND_LEGACY_FIXTURE), true, flags: JSON_THROW_ON_ERROR));
});

it('keeps the provider webhook format with the envelope on', function () {
    config(['elgibor.responses.envelope' => true]);

    expect(goldenScenario($this))->toBe(json_decode(file_get_contents(GOSEND_LEGACY_FIXTURE), true, flags: JSON_THROW_ON_ERROR));
});
