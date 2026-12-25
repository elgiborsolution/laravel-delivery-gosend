<?php

use ESolution\GoSend\Contracts\GoSendClientInterface;
use ESolution\GoSend\Exceptions\GoSendException;
use ESolution\GoSend\Models\GoSendDelivery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function bookingPayload(): array
{
    return [
        'paymentType' => 3,
        'shipment_method' => 'Instant',
        'routes' => [[
            'originLatLong' => '-6.1,106.8',
            'destinationLatLong' => '-6.2,106.9',
            'item' => 'Test Item',
            'storeOrderId' => 'AWBfromPartner',
        ]],
    ];
}

it('creates a booking and persists the delivery', function () {
    Http::fake(['*' => Http::response([
        'id' => 170563, 'orderNo' => 'GK-11-170563', 'bookingType' => 'Instant', 'storeOrderId' => 'AWBfromPartner',
    ])]);

    $delivery = app(GoSendClientInterface::class)->createBooking(bookingPayload());

    expect($delivery)->toBeInstanceOf(GoSendDelivery::class);
    $this->assertDatabaseHas('gosend_deliveries', ['order_no' => 'GK-11-170563', 'store_order_id' => 'AWBfromPartner']);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Client-ID', 'test-client') && $r->hasHeader('Pass-Key', 'test-key'));
});

it('does not retry a failed booking (non-idempotent)', function () {
    Http::fake(['*' => Http::sequence()
        ->push(['message' => 'upstream'], 500)
        ->push(['orderNo' => 'GK-1', 'storeOrderId' => 'X'], 200)]);

    expect(fn () => app(GoSendClientInterface::class)->createBooking(bookingPayload()))
        ->toThrow(GoSendException::class);

    Http::assertSentCount(1);
});

it('does not retry a failed cancel (non-idempotent)', function () {
    Http::fake(['*' => Http::sequence()->push([], 500)->push([], 200)]);

    expect(fn () => app(GoSendClientInterface::class)->cancelBooking('GK-1'))
        ->toThrow(GoSendException::class);

    Http::assertSentCount(1);
});

it('retries idempotent GET status calls', function () {
    Http::fake(['*' => Http::sequence()->push([], 500)->push(['orderNo' => 'GK-1', 'status' => 'delivered'], 200)]);

    expect(app(GoSendClientInterface::class)->getStatusByOrderNo('GK-1'))->toMatchArray(['status' => 'delivered']);
    Http::assertSentCount(2);
});

it('does not overwrite an unrelated delivery when the response lacks storeOrderId', function () {
    $existing = GoSendDelivery::create(['order_no' => 'GK-OLD', 'store_order_id' => null]);
    Http::fake(['*' => Http::response(['orderNo' => 'GK-NEW'])]);

    app(GoSendClientInterface::class)->createBooking(bookingPayload());

    expect($existing->fresh()->order_no)->toBe('GK-OLD')
        ->and(GoSendDelivery::count())->toBe(2);
});
