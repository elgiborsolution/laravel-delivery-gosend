<?php

namespace ESolution\GoSend\Database\Factories;

use ESolution\GoSend\Models\GoSendDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A booked delivery as GoSendHttpClient::createBooking() stores it. No Faker needed (works without dev deps).
 *
 * @extends Factory<GoSendDelivery>
 */
class GoSendDeliveryFactory extends Factory
{
    protected $model = GoSendDelivery::class;

    public function definition(): array
    {
        $id = random_int(100000, 999999);
        $storeOrderId = 'ORDER-'.Str::upper(Str::random(10));

        return [
            'store_order_id' => $storeOrderId,
            'order_no' => 'GK-11-'.$id,
            'booking_type' => 'Instant',
            'status' => null,
            'raw_request' => ['paymentType' => 3, 'shipment_method' => 'Instant', 'routes' => [['storeOrderId' => $storeOrderId]]],
            'raw_response' => ['id' => $id, 'orderNo' => 'GK-11-'.$id, 'bookingType' => 'Instant', 'storeOrderId' => $storeOrderId],
        ];
    }

    public function status(string $status): static
    {
        return $this->state(['status' => $status]);
    }

    public function delivered(): static
    {
        return $this->state([
            'status' => 'delivered',
            'driver_name' => 'Budi Santoso',
            'driver_phone' => '081234567890',
            'receiver_name' => 'Andi',
            'price' => 25000,
            'last_event_type' => 'COMPLETED',
            'last_event_at' => now()->startOfSecond(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->status('cancelled');
    }
}
