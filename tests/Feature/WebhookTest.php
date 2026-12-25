<?php

use ESolution\GoSend\Events\GoSendStatusUpdated;
use ESolution\GoSend\Models\GoSendDelivery;
use Illuminate\Support\Facades\Event;

function webhook(array $overrides = []): array
{
    return array_merge([
        'type' => 'DRIVER_FOUND',
        'event_date' => 1648542933000,
        'booking_id' => 'GK-11-1',
        'status' => 'confirmed',
    ], $overrides);
}

beforeEach(function () {
    Event::fake([GoSendStatusUpdated::class]);
    GoSendDelivery::create(['order_no' => 'GK-11-1', 'store_order_id' => 'S1']);
});

it('rejects a missing or wrong token without side effects', function (?string $token) {
    $headers = $token === null ? [] : ['Authorization' => $token];

    $this->postJson('/gosend/webhook', webhook(), $headers)->assertUnauthorized();

    expect(GoSendDelivery::first()->status)->toBeNull();
    Event::assertNotDispatched(GoSendStatusUpdated::class);
})->with([null, 'wrong-token', 'secret-token-x', '']);

it('rejects every request when no token is configured', function () {
    config(['gosend.webhook.token' => null]);

    $this->postJson('/gosend/webhook', webhook(), ['Authorization' => ''])->assertUnauthorized();
    Event::assertNotDispatched(GoSendStatusUpdated::class);
});

it('accepts a valid token and updates the delivery', function () {
    $this->postJson('/gosend/webhook', webhook(), ['Authorization' => 'secret-token'])->assertOk();

    expect(GoSendDelivery::first()->status)->toBe('confirmed');
    Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
});

it('ignores replayed and out-of-order callbacks', function () {
    $h = ['Authorization' => 'secret-token'];
    $this->postJson('/gosend/webhook', webhook(['type' => 'COMPLETED', 'status' => 'delivered', 'event_date' => 1648542999000]), $h)->assertOk();
    // replay of the same event
    $this->postJson('/gosend/webhook', webhook(['type' => 'COMPLETED', 'status' => 'delivered', 'event_date' => 1648542999000]), $h)->assertOk();
    // older event arriving late
    $this->postJson('/gosend/webhook', webhook(['type' => 'DRIVER_FOUND', 'status' => 'confirmed', 'event_date' => 1648542933000]), $h)->assertOk();

    expect(GoSendDelivery::first()->status)->toBe('delivered');
    Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
});

it('treats a callback without event_date as oldest and never overrides a newer status', function () {
    $h = ['Authorization' => 'secret-token'];
    $this->postJson('/gosend/webhook', webhook(['type' => 'COMPLETED', 'status' => 'delivered', 'event_date' => 1648542999000]), $h)->assertOk();

    $undated = webhook(['type' => 'DRIVER_FOUND', 'status' => 'confirmed']);
    unset($undated['event_date']);
    $this->postJson('/gosend/webhook', $undated, $h)->assertOk();

    expect(GoSendDelivery::first()->status)->toBe('delivered');
    Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
});
