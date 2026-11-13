<?php

namespace App\Http\Resources;

use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupportTicket */
class SupportTicketResource extends JsonResource
{
    /**
     * Expose ticket presentation fields without serializing related user credentials.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'number' => $this->ticket_number, 'subject' => $this->subject,
            'category' => $this->category, 'status' => $this->status, 'priority' => $this->priority,
            'student' => $this->user->name, 'assignee' => $this->assignedEmployee?->name,
            'created_at' => $this->created_at?->toIso8601String(), 'order' => $this->order?->order_number,
            'description' => $this->description, 'resolution_notes' => $this->resolution_notes,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
