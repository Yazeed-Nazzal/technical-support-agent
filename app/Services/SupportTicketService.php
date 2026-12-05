<?php

namespace App\Services;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

class SupportTicketService
{
    /** Reuse the order service to attach only orders owned by the reporting student. */
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Create an open AI-reported ticket, keeping user identity and workflow fields server-controlled.
     *
     * @param  array{category: string, priority: string, subject: string, description: string}  $details  Validated details extracted by the agent.
     */
    public function createForUser(User $user, ?int $orderId, array $details, ?string $idempotencyKey = null): SupportTicket
    {
        $key = $idempotencyKey !== null ? hash('sha256', $idempotencyKey) : null;
        $existing = $key !== null ? SupportTicket::where('user_id', $user->id)->where('idempotency_key', $key)->first() : null;
        if ($existing !== null) {
            return $existing;
        }
        $attributes = [
            'idempotency_key' => $key,
            'ticket_number' => 'TKT-'.Str::uuid7(),
            'user_id' => $user->id,
            'order_id' => $this->ownedOrderId($user, $orderId),
            'category' => $details['category'], 'priority' => $details['priority'],
            'subject' => $details['subject'], 'description' => $details['description'],
            'status' => 'open', 'source' => 'ai_agent', 'assigned_to' => null,
            'resolution_notes' => null, 'resolved_at' => null,
        ];

        return $key === null ? SupportTicket::create($attributes) : SupportTicket::firstOrCreate(['user_id' => $user->id, 'idempotency_key' => $key], $attributes);
    }

    /** Resolve an owned order, or leave the ticket unlinked when no owned order can be found. */
    public function ownedOrderId(User $user, ?int $orderId): ?int
    {
        if ($orderId === null) {
            return null;
        }

        try {
            return $this->orders->findForUser($user, $orderId)->id;
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
