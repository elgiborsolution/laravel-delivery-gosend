<?php

namespace ESolution\GoSend\Testing;

use DateTimeInterface;
use ESolution\GoSend\Models\GoSendDelivery;

/**
 * Builds GoSend booking-event callbacks authenticated exactly as WebhookController checks them
 * (config('gosend.webhook.token') in the config('gosend.webhook.token_header') header).
 *
 *   GoSendWebhook::delivered($delivery)->send($this)->assertOk();
 */
class GoSendWebhook
{
    protected ?string $token = null;

    protected bool $withoutToken = false;

    public function __construct(protected array $payload)
    {
    }

    /** Any event; $orderNo is the GK- number (stored as order_no). */
    public static function event(GoSendDelivery|string $delivery, string $type, string $status, array $extra = []): static
    {
        $orderNo = $delivery instanceof GoSendDelivery ? $delivery->order_no : $delivery;

        return new static(array_merge([
            '@type' => 'booking_event',
            'entity_id' => $orderNo,
            'type' => $type,
            'event_date' => now()->getTimestampMs(),
            'booking_id' => $orderNo,
            'status' => $status,
            'booking_status' => $status,
            'booking_type' => 'instant',
            'driver_name' => '',
            'driver_phone' => '',
            'driver_phone2' => '',
            'driver_phone3' => '',
            'receiver_name' => '',
            'total_distance_in_kms' => 5.48,
            'price' => 25000.0,
            'live_tracking_url' => 'https://gofood.link/a/test',
        ], $extra));
    }

    public static function confirmed(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'CONFIRMED', 'confirmed', $extra);
    }

    public static function driverFound(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'DRIVER_FOUND', 'allocated',
            $extra + ['driver_name' => 'Budi Santoso', 'driver_phone' => '081234567890']);
    }

    public static function pickedUp(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'PICKED_UP', 'picked',
            $extra + ['driver_name' => 'Budi Santoso', 'driver_phone' => '081234567890']);
    }

    public static function delivered(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'COMPLETED', 'delivered',
            $extra + ['driver_name' => 'Budi Santoso', 'driver_phone' => '081234567890', 'receiver_name' => 'Andi']);
    }

    public static function cancelled(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'CANCELLED', 'cancelled', $extra);
    }

    public static function noDriver(GoSendDelivery|string $delivery, array $extra = []): static
    {
        return static::event($delivery, 'DRIVER_NOT_FOUND', 'no_driver', $extra);
    }

    /** Set event_date (stale/out-of-order tests). */
    public function at(DateTimeInterface|int $eventDate): static
    {
        $this->payload['event_date'] = $eventDate instanceof DateTimeInterface
            ? (int) $eventDate->format('Uv')
            : $eventDate;

        return $this;
    }

    public function with(array $fields): static
    {
        $this->payload = array_merge($this->payload, $fields);

        return $this;
    }

    /** Send a specific (e.g. wrong) token instead of the configured one. */
    public function withToken(string $token): static
    {
        $this->token = $token;

        return $this;
    }

    public function withoutToken(): static
    {
        $this->withoutToken = true;

        return $this;
    }

    public function payload(): array
    {
        return $this->payload;
    }

    /** @return array{method:string, uri:string, body:array, headers:array<string,string>} */
    public function toRequest(): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if (! $this->withoutToken) {
            $headers[(string) config('gosend.webhook.token_header', 'Authorization')] = $this->token ?? (string) config('gosend.webhook.token');
        }

        return [
            'method' => 'POST',
            'uri' => route(config('gosend.webhook.route_name', 'gosend.webhook'), [], false),
            'body' => $this->payload,
            'headers' => $headers,
        ];
    }

    /**
     * Post through a Laravel/Testbench TestCase (anything with postJson()).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    public function send(object $testCase)
    {
        ['uri' => $uri, 'body' => $body, 'headers' => $headers] = $this->toRequest();

        return $testCase->postJson($uri, $body, $headers);
    }
}
