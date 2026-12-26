<?php

namespace ESolution\GoSend\Testing;

use ESolution\GoSend\Contracts\GoSendClientInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * Test double for the GoSend API: registers Http::fake stubs for the GoSend hosts in config('gosend.base_urls'),
 * so the real GoSendHttpClient (headers, retries, persistence) runs. Composes with the app's own Http::fake:
 * only GoSend URLs are stubbed, and stubs registered earlier by the app win.
 *
 * Operations (for overrides / failNext): price, booking, status, cancel.
 */
class GoSendFake
{
    public const OPERATIONS = ['price', 'booking', 'status', 'cancel'];

    /** @var array<string, list<array{0:int|Throwable,1:array}>> */
    protected array $failures = ['price' => [], 'booking' => [], 'status' => [], 'cancel' => []];

    /** @var array<string, string> orderNo => storeOrderId of bookings created through the fake */
    protected array $bookings = [];

    protected int $sequence = 170563;

    /**
     * @param  array{price?:array,booking?:array,status?:array,cancel?:array,webhook_token?:string}  $overrides
     *         per-operation fields merged into the default success body; webhook_token replaces the generated one.
     */
    public function __construct(protected array $overrides = [])
    {
    }

    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) throw new \LogicException('GoSendFake can only be used in tests.');

        $fake = new static($overrides);

        $env = config('gosend.environment', 'staging');
        config([
            'gosend.webhook.token' => $overrides['webhook_token'] ?? 'gosend-test-'.bin2hex(random_bytes(16)),
            "gosend.credentials.$env.client_id" => config("gosend.credentials.$env.client_id") ?: 'test-client-id',
            "gosend.credentials.$env.pass_key" => config("gosend.credentials.$env.pass_key") ?: 'test-pass-key',
        ]);

        // The client is a singleton that copied config at construction: rebuild it with the values above.
        app()->forgetInstance(GoSendClientInterface::class);
        Facade::clearResolvedInstance(GoSendClientInterface::class);

        Http::fake(collect($fake->hosts())
            ->mapWithKeys(fn (string $base) => [$base.'/gokilat/*' => fn (Request $r) => $fake->respond($r)])
            ->all());

        return $fake;
    }

    /** Make the next call of $operation fail with an HTTP status (GoSend error body) or throw $exception. */
    public function failNext(string $operation, int|Throwable $statusOrException = 500, array $body = []): static
    {
        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException("Unknown GoSend operation [$operation].");
        }

        // GETs (price, status) are retried by the client: fail every attempt so the failure surfaces.
        // shortcut: uses the global gosend.http.retries, not a withConfig() override; queue more failNext calls if you override it.
        $attempts = in_array($operation, ['price', 'status'], true) ? max(1, (int) config('gosend.http.retries', 2)) : 1;
        for ($i = 0; $i < $attempts; $i++) {
            $this->failures[$operation][] = [$statusOrException, $body];
        }

        return $this;
    }

    public function webhookToken(): string
    {
        return (string) config('gosend.webhook.token');
    }

    /** @param  null|callable(array $payload, Request $request): bool  $callback */
    public function assertBookingCreated(?callable $callback = null): static
    {
        return $this->assertOperation('booking', $callback, 'No matching GoSend booking was created.');
    }

    /** @param  null|callable(array $query, Request $request): bool  $callback  $query = origin, destination, paymentType */
    public function assertPriceEstimated(?callable $callback = null): static
    {
        return $this->assertOperation('price', $callback, 'No matching GoSend price estimate was requested.');
    }

    /** @param  null|string  $orderNoOrStoreOrderId  matches the id in the status URL (urlencode()d, as the client sends it) */
    public function assertStatusChecked(?string $orderNoOrStoreOrderId = null): static
    {
        return $this->assertOperation('status', $orderNoOrStoreOrderId === null ? null
            : fn ($p, Request $r) => Str::afterLast(parse_url($r->url(), PHP_URL_PATH), '/') === urlencode($orderNoOrStoreOrderId),
            'No matching GoSend status request was sent.');
    }

    public function assertBookingCancelled(?string $orderNo = null): static
    {
        return $this->assertOperation('cancel', $orderNo === null ? null : fn (array $p) => ($p['orderNo'] ?? null) === $orderNo,
            'No matching GoSend cancellation was sent.');
    }

    public function assertNothingSent(): static
    {
        Http::assertNotSent(fn (Request $r) => $this->operation($r) !== null);

        return $this;
    }

    public function assertSentCount(int $count, ?string $operation = null): static
    {
        $sent = Http::recorded(fn (Request $r) => ($op = $this->operation($r)) !== null && ($operation === null || $op === $operation));
        PHPUnit::assertCount($count, $sent, "Expected $count GoSend request(s), got {$sent->count()}.");

        return $this;
    }

    /** @internal Http::fake stub. */
    public function respond(Request $request)
    {
        $operation = $this->operation($request);

        if ($operation === null) {
            return Http::response(['errors' => [['message' => 'Not Found', 'message_severity' => 'error']]], 404);
        }

        if ($failure = array_shift($this->failures[$operation])) {
            [$statusOrException, $body] = $failure;
            if ($statusOrException instanceof Throwable) {
                throw $statusOrException;
            }

            // shortcut: error body shape from GoSend docs' generic error format; package only uses the status + raw body.
            return Http::response($body ?: ['errors' => [[
                'message' => 'GoSend fake error',
                'message_title' => 'Error',
                'message_severity' => 'error',
            ]]], $statusOrException);
        }

        return Http::response(array_replace_recursive($this->success($operation, $request), $this->overrides[$operation] ?? []));
    }

    protected function success(string $operation, Request $request): array
    {
        switch ($operation) {
            case 'price':
                // Shape of GET /gokilat/v10/calculate/price: one entry per shipment method.
                return [
                    'Instant' => [
                        'shipment_method' => 'Instant', 'shipment_method_description' => 'Instant 1-2 hours',
                        'serviceable' => true, 'active' => true, 'distance' => 5.48,
                        'price' => ['total_price' => 25000],
                    ],
                    'SameDay' => [
                        'shipment_method' => 'SameDay', 'shipment_method_description' => 'Same Day 6-8 hours',
                        'serviceable' => true, 'active' => true, 'distance' => 5.48,
                        'price' => ['total_price' => 18000],
                    ],
                ];

            case 'booking':
                $id = $this->sequence++;
                $orderNo = 'GK-11-'.$id;
                $storeOrderId = $request->data()['routes'][0]['storeOrderId'] ?? null;
                $this->bookings[$orderNo] = $storeOrderId;

                return ['id' => $id, 'orderNo' => $orderNo, 'bookingType' => 'Instant', 'storeOrderId' => $storeOrderId];

            case 'status':
                $id = urldecode(Str::afterLast(parse_url($request->url(), PHP_URL_PATH), '/'));
                $byStore = str_contains($request->url(), '/storeOrderId/');
                $orderNo = $byStore ? (array_search($id, $this->bookings, true) ?: 'GK-11-'.$this->sequence) : $id;

                return [
                    'id' => (int) Str::afterLast($orderNo, '-'),
                    'orderNo' => $orderNo,
                    'storeOrderId' => $byStore ? $id : ($this->bookings[$orderNo] ?? null),
                    'status' => 'confirmed',
                    'bookingType' => 'Instant',
                    'driverName' => 'Budi Santoso',
                    'driverPhone' => '081234567890',
                    'receiverName' => 'Andi',
                    'totalPrice' => 25000,
                    'liveTrackingUrl' => 'https://gofood.link/a/test',
                    'totalDistanceInKms' => 5.48,
                    'orderCreatedTime' => now()->toIso8601String(),
                    'orderDispatchTime' => null,
                    'orderArrivalTime' => null,
                    'orderClosedTime' => null,
                ];

            default: // cancel
                return ['statusCode' => 200, 'message' => 'Booking cancelled successfully'];
        }
    }

    /** Operation name for a request to a GoSend host, null for anything else. */
    protected function operation(Request $request): ?string
    {
        $url = strtok($request->url(), '?');

        foreach ($this->hosts() as $base) {
            if (! str_starts_with($url, $base.'/')) {
                continue;
            }
            $path = substr($url, strlen($base));

            return match (true) {
                $request->method() === 'GET' && $path === '/gokilat/v10/calculate/price' => 'price',
                $request->method() === 'POST' && $path === '/gokilat/v10/booking' => 'booking',
                $request->method() === 'PUT' && $path === '/gokilat/v10/booking/cancel' => 'cancel',
                $request->method() === 'GET' && (bool) preg_match('#^/gokilat/v10/booking/(orderno|storeOrderId)/[^/]+$#', $path) => 'status',
                default => null,
            };
        }

        return null;
    }

    /** @return list<string> */
    protected function hosts(): array
    {
        return array_values(array_unique(array_map(fn ($u) => rtrim((string) $u, '/'), array_filter((array) config('gosend.base_urls', [])))));
    }

    /** JSON body, or the query string for GETs. */
    protected function payload(Request $request): array
    {
        if ($request->method() !== 'GET') {
            return (array) $request->data();
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    protected function assertOperation(string $operation, ?callable $callback, string $message): static
    {
        PHPUnit::assertTrue(
            Http::recorded(fn (Request $r) => $this->operation($r) === $operation
                && ($callback === null || $callback($this->payload($r), $r)))->isNotEmpty(),
            $message
        );

        return $this;
    }
}
