<?php

namespace App\Services;

use App\Models\ChatRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TicketApprovalService
{
    public const string STUDENT_PROMPT = 'راجع تفاصيل التذكرة. إذا كل شي صحيح، اضغط على زر الموافقة.';

    /** Use the existing ticket service for ownership checks and durable creation. */
    public function __construct(private readonly SupportTicketService $tickets) {}

    /**
     * Freeze the first proposal for the authenticated student's originating chat turn.
     *
     * @param  array{category:string,priority:string,subject:string,description:string}  $details
     */
    public function propose(User $user, string $requestId, ?int $orderId, array $details): void
    {
        $proposal = [...$details, 'order_id' => $this->tickets->ownedOrderId($user, $orderId)];
        ChatRequest::where('user_id', $user->id)->where('request_id', $requestId)
            ->whereNull('ticket_proposal')->update([
                'ticket_proposal' => json_encode($proposal, JSON_THROW_ON_ERROR),
                'ticket_expires_at' => now()->addMinutes(15),
            ]);
    }

    /**
     * Return only an undecided and unexpired preview for this student.
     *
     * @return array{category:string,priority:string,subject:string,description:string,order_id:int|null}|null
     */
    public function preview(User $user, string $requestId): ?array
    {
        $request = ChatRequest::where('user_id', $user->id)->where('request_id', $requestId)
            ->whereNull('ticket_decision')->where('ticket_expires_at', '>', now())->first();

        return $request?->ticket_proposal;
    }

    /** Apply a student's decision atomically, replaying the result of the same decision. */
    public function decide(User $user, string $requestId, string $decision): ?string
    {
        return DB::transaction(function () use ($user, $requestId, $decision): ?string {
            $request = ChatRequest::where('user_id', $user->id)->where('request_id', $requestId)
                ->whereNotNull('ticket_proposal')->lockForUpdate()->firstOrFail();
            if ($request->ticket_decision === $decision) {
                return $request->approved_ticket_number;
            }
            if ($request->ticket_decision !== null || $request->ticket_expires_at?->isPast() !== false || $request->reply === null) {
                throw new ConflictHttpException('This ticket preview is no longer available for approval.');
            }

            $proposal = $request->ticket_proposal;
            $number = $decision === 'approve'
                ? $this->tickets->createForUser($user, $proposal['order_id'], $proposal, 'chat:'.$requestId)->ticket_number
                : null;
            $request->forceFill(['ticket_decision' => $decision, 'approved_ticket_number' => $number])->save();

            return $number;
        });
    }
}
