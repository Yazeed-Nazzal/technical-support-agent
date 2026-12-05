<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Durable replay record for one student-submitted message; null reply means a retry may resume work.
 *
 * @property string $message_hash
 * @property string|null $reply
 * @property array{category:string,priority:string,subject:string,description:string,order_id:int|null}|null $ticket_proposal
 * @property Carbon|null $ticket_expires_at
 * @property string|null $ticket_decision
 * @property string|null $approved_ticket_number
 */
#[Fillable(['user_id', 'request_id', 'message_hash', 'reply'])]
class ChatRequest extends Model
{
    /** Decode the stored preview and its expiration. */
    protected function casts(): array
    {
        return ['ticket_proposal' => 'array', 'ticket_expires_at' => 'datetime'];
    }

    /**
     * Identify the student who owns this request key and its saved reply.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
