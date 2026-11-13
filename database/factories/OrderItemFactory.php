<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OrderItem> */
class OrderItemFactory extends Factory
{
    /**
     * Provide a development fixture with valid related records.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['order_id' => Order::factory(), 'course_id' => Course::factory()->state(['price' => '99.00']), 'unit_price' => '99.00'];
    }
}
