<?php

namespace App\Services;

use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\ChatRequest;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ChatRequestService
{
    /** Serialize matching requests across sessions, while keeping completed results in the database. */
    public function respond(User $user, string $requestId, string $message): string
    {
        $requestId = strtolower($requestId);
        $reply = Cache::lock('support-chat:'.$user->id.':'.$requestId, 600)
            ->get(fn (): string => $this->respondOnce($user, $requestId, $message));
        if (! is_string($reply)) {
            throw new ConflictHttpException('This message is still being processed. Retry with the same request ID.');
        }

        return $reply;
    }

    /** Replay finished work, reject key reuse with changed input, or retry an unfinished request. */
    private function respondOnce(User $user, string $requestId, string $message): string
    {
        $record = ChatRequest::firstOrCreate(['user_id' => $user->id, 'request_id' => $requestId], ['message_hash' => hash('sha256', $message)]);
        if ($record->message_hash !== hash('sha256', $message)) {
            throw new ConflictHttpException('This request ID was already used for a different message.');
        }
        if ($record->reply !== null) {
            return $record->ticket_proposal === null ? $record->reply : TicketApprovalService::STUDENT_PROMPT;
        }

        $response = TechnicalSupportAgent::make(user: $user, requestId: $requestId)
            ->continueLastConversation($user)->prompt($message, timeout: 60);
        $record->refresh();
        $record->reply = $record->ticket_proposal === null ? $response->text : TicketApprovalService::STUDENT_PROMPT;
        $record->save();

        return $record->reply;
    }
}
