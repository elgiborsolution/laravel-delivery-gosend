<?php

namespace ESolution\GoSend\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use ESolution\GoSend\Jobs\ProcessWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class WebhookController extends Controller
{
    /**
     * Receive a GoSend booking status callback.
     *
     * The token header (`gosend.webhook.token_header`, default `Authorization`) must equal `gosend.webhook.token`
     * (timing-safe; 401 when it differs or no token is configured). The payload is queued for `ProcessWebhook`,
     * which updates the matching `gosend_deliveries` row (looked up by `booking_id`, else `entity_id`), ignores
     * stale or duplicate events and fires `GoSendStatusUpdated`. Unknown orders are ignored.
     */
    #[BodyParameter('booking_id', 'GoSend order number (matched against `order_no`).', type: 'string', example: 'GK-11-117385')]
    #[BodyParameter('entity_id', 'Fallback order number when `booking_id` is absent.', type: 'string')]
    #[BodyParameter('type', 'Event type, e.g. `DRIVER_NOT_FOUND`.', type: 'string')]
    #[BodyParameter('event_date', 'Event time in Unix milliseconds; older events than the stored one are ignored.', type: 'int')]
    #[BodyParameter('status', 'Booking status, e.g. `no_driver`.', type: 'string')]
    #[BodyParameter('booking_status', 'Fallback status when `status` is absent.', type: 'string')]
    #[BodyParameter('booking_type', 'e.g. `instant`.', type: 'string')]
    #[BodyParameter('driver_name', type: 'string')]
    #[BodyParameter('driver_phone', type: 'string')]
    #[BodyParameter('driver_phone2', type: 'string')]
    #[BodyParameter('driver_phone3', type: 'string')]
    #[BodyParameter('receiver_name', type: 'string')]
    #[BodyParameter('live_tracking_url', type: 'string')]
    #[BodyParameter('total_distance_in_kms', type: 'float')]
    #[BodyParameter('price', type: 'float')]
    public function handle(Request $request): JsonResponse
    {
        $tokenHeader = config('gosend.webhook.token_header', 'X-Callback-Token');
        $expectedToken = config('gosend.webhook.token');

        $receivedToken = (string) $request->header($tokenHeader, '');

        if (! is_string($expectedToken) || $expectedToken === '' || ! hash_equals($expectedToken, $receivedToken)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $payload = $request->all();

        ProcessWebhook::dispatch($payload);

        return response()->json(['message' => 'ok']);
    }
}
