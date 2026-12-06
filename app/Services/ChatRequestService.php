<?php

namespace App\Services;

use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\ChatRequest;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Models\ConversationMessage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class ChatRequestService
{
    /**
     * Serialize matching requests and replay their saved replies.
     *
     * @return array{type:string,message:string,missing_fields:list<string>}
     */
    public function respond(User $user, string $requestId, string $message, ?AgentExecutionTrace $trace = null): array
    {
        $requestId = strtolower($requestId);
        $lock = Cache::lock('support-chat:'.$user->id.':'.$requestId, 600);
        if (! $lock->get()) {
            throw new ConflictHttpException('This message is still being processed. Retry with the same request ID.');
        }

        try {
            return $this->respondOnce($user, $requestId, $message, $trace ?? new AgentExecutionTrace);
        } finally {
            $lock->release();
        }
    }

    /**
     * Replay a finished reply or resume an unfinished request with the same message.
     *
     * @return array{type:string,message:string,missing_fields:list<string>}
     */
    private function respondOnce(User $user, string $requestId, string $message, AgentExecutionTrace $trace): array
    {
        $record = ChatRequest::firstOrCreate(['user_id' => $user->id, 'request_id' => $requestId], ['message_hash' => hash('sha256', $message)]);
        if ($record->message_hash !== hash('sha256', $message)) {
            throw new ConflictHttpException('This request ID was already used for a different message.');
        }
        if ($record->reply !== null) {
            return $record->ticket_proposal === null ? ChatReply::fromStored($record->reply) : ChatReply::answer(TicketApprovalService::STUDENT_PROMPT);
        }

        $trace->start($user, $requestId, $message);
        $agent = null;
        try {
            $agent = TechnicalSupportAgent::make(user: $user, requestId: $requestId, budget: new AgentRunBudget, executionTrace: $trace);
            $reply = $this->execute($agent, $record, $user, $message, $trace);
        } catch (Throwable $exception) {
            $trace->finish($agent?->currentConversation(), $exception);

            throw $exception;
        }

        $trace->recordVisibleResponse($reply['message']);
        $trace->finish($agent->currentConversation());

        return $reply;
    }

    /** @return array{type:string,message:string,missing_fields:list<string>} */
    private function execute(TechnicalSupportAgent $agent, ChatRequest $record, User $user, string $message, AgentExecutionTrace $trace): array
    {
        $response = $agent->continueLastConversation($user)->prompt($message, timeout: 30);
        $structured = $response->toArray();
        $trace->recordModelResponse($response, $structured);
        $record->refresh();
        $reply = $record->ticket_proposal === null ? ChatReply::fromModel($structured) : ChatReply::answer(TicketApprovalService::STUDENT_PROMPT);
        if ($record->ticket_proposal === null) {
            $verified = (new VerifiedDiagnosis)->render($response->toolResults);
            if ($verified !== null) {
                $reply = [...ChatReply::answer($verified), 'type' => 'diagnosis'];
            } elseif ($reply['type'] === 'diagnosis') {
                $reply = ChatReply::answer('ما قدرت أتأكد من الحالة. جرّب تبعث رقم الطلب أو اسم الدورة.');
            }
        }
        if ($response->assistantMessageId !== null) {
            ConversationMessage::whereKey($response->assistantMessageId)->update(['content' => $reply['message']]);
        }
        $record->reply = json_encode($reply, JSON_THROW_ON_ERROR);
        $record->save();

        return $reply;
    }
}
