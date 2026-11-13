<?php

namespace Database\Factories;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupportTicket> */
class SupportTicketFactory extends Factory
{
    /**
     * Provide a development fixture with valid related records.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['ticket_number' => 'TKT-'.fake()->unique()->uuid(), 'user_id' => User::factory(), 'order_id' => null, 'assigned_to' => null, 'category' => 'other', 'priority' => 'medium', 'status' => 'open', 'subject' => fake()->sentence(), 'description' => fake()->paragraph(), 'source' => 'customer', 'resolution_notes' => null, 'resolved_at' => null];
    }
}
