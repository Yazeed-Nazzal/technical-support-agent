<?php

namespace App\Http\Controllers;

use App\Ai\Agents\TechnicalSupportAgent;
use App\Ai\Tools\CreateSupportTicket;
use App\Models\User;
use App\Services\ChatReply;
use App\Services\TicketApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Ai\Models\ConversationMessage;

class HomeController extends Controller
{
    /** Send staff to the unresolved queue and students to their chat workspace. */
    public function index(Request $request): Response|RedirectResponse
    {
        if (in_array($request->user()->role, ['support_agent', 'admin'], true)) {
            return redirect()->route('support-tickets');
        }

        return Inertia::render('Welcome', ['view' => 'chat', 'chatMessages' => $this->chatHistory($request->user())]);
    }

    /**
     * Restore only visible text messages from this student's latest conversation with this agent.
     *
     * @return list<array{role: string, content: string}>
     */
    private function chatHistory(User $user): array
    {
        $agent = TechnicalSupportAgent::make(user: $user)->continueLastConversation($user);

        $conversationId = $agent->currentConversation();
        if ($conversationId === null) {
            return [];
        }

        return array_values(ConversationMessage::query()->where('conversation_id', $conversationId)
            ->where('participant_type', $user->getMorphClass())->where('participant_id', $user->id)
            ->where('agent', TechnicalSupportAgent::class)->whereIn('role', ['user', 'assistant'])
            ->latest('id')->limit(100)->get()->reverse()
            ->map($this->studentMessage(...))
            ->filter(fn (array $message): bool => filled($message['content']))->all());
    }

    /**
     * Show final text only, replacing ticket preparation turns with the public approval prompt.
     *
     * @return array{role: string, content: string}
     */
    private function studentMessage(ConversationMessage $message): array
    {
        $preparedTicket = collect($message->tool_calls)->contains('name', class_basename(CreateSupportTicket::class));

        return [
            'role' => $message->role,
            'content' => $preparedTicket ? TicketApprovalService::STUDENT_PROMPT : ($message->role === 'assistant' ? ChatReply::fromStored($message->content ?? '')['message'] : ($message->content ?? '')),
        ];
    }
}
