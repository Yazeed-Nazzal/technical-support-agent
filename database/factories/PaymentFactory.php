<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    /**
     * Provide a development fixture with valid related records.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['order_id' => Order::factory(), 'amount' => fn (array $attributes): string => Order::whereKey($attributes['order_id'])->firstOrFail()->total_amount, 'status' => 'pending', 'payment_method' => 'card', 'transaction_reference' => null, 'paid_at' => null];
    }
}
