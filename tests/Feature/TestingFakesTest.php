<?php

use ESolution\GoSend\Events\GoSendStatusUpdated;
use ESolution\GoSend\Exceptions\GoSendException;
use ESolution\GoSend\Facades\GoSend;
use ESolution\GoSend\Models\GoSendDelivery;
use ESolution\GoSend\Testing\GoSendFake;
use ESolution\GoSend\Testing\GoSendWebhook;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function fakeBooking(string $storeOrderId = 'INV-1'): array
{
    return ['paymentType' => 3, 'shipment_method' => 'Instant', 'routes' => [[
        'originLatLong' => '-6.1,106.8', 'destinationLatLong' => '-6.2,106.9', 'item' => 'Box', 'storeOrderId' => $storeOrderId,
    ]]];
}

it('runs booking, status, cancel and price through the real client', function () {
    $fake = GoSendFake::fake();

    $delivery = GoSend::createBooking(fakeBooking());
    expect($delivery->order_no)->toStartWith('GK-11-')
        ->and($delivery->store_order_id)->toBe('INV-1')
        ->and($delivery->booking_type)->toBe('Instant');

    expect(GoSend::getStatusByStoreOrderId('INV-1'))->toMatchArray(['orderNo' => $delivery->order_no, 'status' => 'confirmed']);
    expect($delivery->fresh()->driver_name)->toBe('Budi Santoso');

    GoSend::cancelBooking($delivery->order_no);
    expect($delivery->fresh()->status)->toBe('cancelled');

    expect(GoSend::estimatePrice('-6.1,106.8', '-6.2,106.9'))->toHaveKeys(['Instant', 'SameDay']);

    $fake->assertBookingCreated(fn (array $p) => $p['routes'][0]['storeOrderId'] === 'INV-1')
        ->assertStatusChecked('INV-1')
        ->assertBookingCancelled($delivery->order_no)
        ->assertPriceEstimated(fn (array $q) => $q['origin'] === '-6.1,106.8')
        ->assertSentCount(4);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Client-ID', 'test-client') && $r->hasHeader('Pass-Key', 'test-key'));
});

it('merges overrides into the success body', function () {
    GoSendFake::fake(['status' => ['status' => 'delivered', 'receiverName' => 'Sari']]);
    $delivery = GoSendDelivery::factory()->create();

    GoSend::getStatusByOrderNo($delivery->order_no);

    expect($delivery->fresh())->status->toBe('delivered')->receiver_name->toBe('Sari');
});

it('fails the next booking with an HTTP error and does not retry it', function () {
    $fake = GoSendFake::fake()->failNext('booking', 422);

    expect(fn () => GoSend::createBooking(fakeBooking()))->toThrow(GoSendException::class);

    $fake->assertSentCount(1, 'booking');
    expect(GoSendDelivery::count())->toBe(0);

    // the queued failure is consumed: the next call succeeds
    expect(GoSend::createBooking(fakeBooking('INV-2'))->order_no)->toStartWith('GK-11-');
});

it('throws a queued exception (connection failure)', function () {
    GoSendFake::fake()->failNext('cancel', new ConnectionException('timeout'));

    expect(fn () => GoSend::cancelBooking('GK-11-1'))->toThrow(ConnectionException::class);
});

it('rejects unknown operations and asserts nothing was sent', function () {
    $fake = GoSendFake::fake();
    expect(fn () => $fake->failNext('refund'))->toThrow(InvalidArgumentException::class);
    $fake->assertNothingSent();
});

it('leaves non-GoSend hosts to the app', function () {
    Http::fake(['example.test/*' => Http::response(['app' => true])]);
    GoSendFake::fake();

    expect(Http::get('https://example.test/x')->json('app'))->toBeTrue();
    expect(GoSend::estimatePrice('a', 'b'))->toHaveKey('Instant');
});

it('builds authenticated webhooks the controller accepts', function () {
    Event::fake([GoSendStatusUpdated::class]);
    $fake = GoSendFake::fake();
    $delivery = GoSendDelivery::factory()->create();

    expect(config('gosend.webhook.token'))->toStartWith('gosend-test-')->and($fake->webhookToken())->toBe(config('gosend.webhook.token'));

    $req = GoSendWebhook::delivered($delivery)->toRequest();
    expect($req)->method->toBe('POST')->uri->toBe('/gosend/webhook')
        ->and($req['headers']['Authorization'])->toBe($fake->webhookToken());

    GoSendWebhook::driverFound($delivery)->at(now()->subMinute())->send($this)->assertOk();
    GoSendWebhook::delivered($delivery)->send($this)->assertOk();

    expect($delivery->fresh())->status->toBe('delivered')->receiver_name->toBe('Andi');
    Event::assertDispatchedTimes(GoSendStatusUpdated::class, 2);
});

it('builds rejected webhooks for wrong or missing tokens and stale events', function () {
    Event::fake([GoSendStatusUpdated::class]);
    GoSendFake::fake();
    $delivery = GoSendDelivery::factory()->delivered()->create();

    GoSendWebhook::cancelled($delivery)->withToken('wrong')->send($this)->assertUnauthorized();
    GoSendWebhook::cancelled($delivery)->withoutToken()->send($this)->assertUnauthorized();
    GoSendWebhook::pickedUp($delivery)->at(now()->subHour())->send($this)->assertOk(); // stale: ignored

    expect($delivery->fresh()->status)->toBe('delivered');
    Event::assertNotDispatched(GoSendStatusUpdated::class);
});

it('surfaces a status failure despite GET retries, then recovers', function () {
    $fake = GoSendFake::fake()->failNext('status', 503);

    expect(fn () => GoSend::getStatusByOrderNo('GK-11-1'))->toThrow(GoSendException::class);
    $fake->assertSentCount((int) config('gosend.http.retries'), 'status');

    expect(GoSend::getStatusByOrderNo('GK-11-1'))->toMatchArray(['status' => 'confirmed']);
});

it('matches status ids exactly as the client encodes them', function () {
    $fake = GoSendFake::fake();

    expect(GoSend::getStatusByStoreOrderId('INV 1/A+B'))->toMatchArray(['storeOrderId' => 'INV 1/A+B']);
    $fake->assertStatusChecked('INV 1/A+B');
});

it('refuses to run outside tests', function () {
    $this->app['env'] = 'production';

    try {
        expect(fn () => GoSendFake::fake())->toThrow(LogicException::class, 'GoSendFake can only be used in tests.');
    } finally {
        $this->app['env'] = 'testing'; // teardown migrations would prompt for confirmation in production
    }
});
