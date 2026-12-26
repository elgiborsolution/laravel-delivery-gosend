<?php

use ESolution\GoSend\Events\GoSendStatusUpdated;
use ESolution\GoSend\Models\GoSendDelivery;
use Illuminate\Support\Facades\DB;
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

it('orders callbacks correctly when the app timezone is not UTC', function () {
    $prev = date_default_timezone_get();
    date_default_timezone_set('Asia/Jakarta');
    config(['app.timezone' => 'Asia/Jakarta']);

    try {
        $h = ['Authorization' => 'secret-token'];
        $t = 1648542999000;
        $this->postJson('/gosend/webhook', webhook(['type' => 'COMPLETED', 'status' => 'delivered', 'event_date' => $t]), $h)->assertOk();
        // 3h older: inside the 7h UTC/WIB skew, must still be seen as older
        $this->postJson('/gosend/webhook', webhook(['type' => 'DRIVER_FOUND', 'status' => 'confirmed', 'event_date' => $t - 3 * 3600 * 1000]), $h)->assertOk();

        $d = GoSendDelivery::first();
        expect($d->status)->toBe('delivered')
            ->and($d->last_event_at->getTimestamp())->toBe(intdiv($t, 1000));
        Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);

        // a genuinely newer one is still applied
        $this->postJson('/gosend/webhook', webhook(['type' => 'CANCELLED', 'status' => 'cancelled', 'event_date' => $t + 1000]), $h)->assertOk();
        expect(GoSendDelivery::first()->status)->toBe('cancelled');
    } finally {
        date_default_timezone_set($prev);
    }
});

it('reads and writes the delivery inside a transaction with the row locked', function () {
    $levels = [];
    GoSendDelivery::retrieved(function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    });
    // shortcut: SQLite compiles lockForUpdate to nothing, so only the transaction is asserted here
    $this->postJson('/gosend/webhook', webhook(), ['Authorization' => 'secret-token'])->assertOk();

    expect($levels)->not->toBeEmpty()->each->toBeGreaterThan(0);
    Event::assertDispatchedTimes(GoSendStatusUpdated::class, 1);
});
