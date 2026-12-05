<?php

use App\Ai\Agents\TechnicalSupportAgent;
use App\Ai\Tools\CheckEnrollment;
use App\Ai\Tools\CreateSupportTicket;
use App\Ai\Tools\GetOrderStatus;
use App\Ai\Tools\GetPaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\TicketApprovalService;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Tools\Request;

/** Keep title generation out of tests that target student-facing chat turns. */
beforeEach(function (): void {
    config()->set('ai.conversations.generate_title', false);
});

/** Expose exactly the implemented tools and bind them to the trusted student identity. */
it('registers the support tools with the authenticated student', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    Payment::factory()->for($order)->create(['status' => 'paid']);
    $other = Order::factory()->create();

    $tools = TechnicalSupportAgent::make(user: $user)->tools();

    expect($tools)->toHaveCount(4);
    expect($tools[0])->toBeInstanceOf(GetOrderStatus::class);
    expect($tools[1])->toBeInstanceOf(GetPaymentStatus::class);
    expect($tools[2])->toBeInstanceOf(CheckEnrollment::class);
    expect($tools[3])->toBeInstanceOf(CreateSupportTicket::class);
    foreach (array_slice($tools, 0, 2) as $tool) {
        expect(json_decode($tool->handle(new Request(['order_id' => $order->id])), true, flags: JSON_THROW_ON_ERROR)['success'])->toBeTrue();
        expect(json_decode($tool->handle(new Request(['order_id' => $other->id])), true, flags: JSON_THROW_ON_ERROR)['error_code'])->toBe('ORDER_NOT_FOUND');
    }
});

/** Send chat prompts through the actual agent integration with provider calls faked. */
it('returns the agents response and persists the conversation for the student', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'مرحباً، كيف يمكنني مساعدتك؟', 'missing_fields' => []]])->preventStrayPrompts();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Check my payment'])->assertOk()->assertJsonPath('data.reply', 'مرحباً، كيف يمكنني مساعدتك؟');

    TechnicalSupportAgent::assertPrompted('Check my payment');
    $this->assertDatabaseHas('agent_conversations', ['participant_id' => $user->id, 'participant_type' => $user->getMorphClass()]);
    $this->get(route('workspace'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('chatMessages', 2)->where('chatMessages.0.role', 'user')->where('chatMessages.1.content', 'مرحباً، كيف يمكنني مساعدتك؟'));
});

/** Continue the same student's prior chat instead of starting a disconnected turn. */
it('continues the students latest conversation', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'First answer', 'missing_fields' => []], ['type' => 'answer', 'message' => 'Second answer', 'missing_fields' => []]])->preventStrayPrompts();
    $user = User::factory()->create();
    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'First question'])->assertOk();

    $this->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Follow up'])->assertOk()->assertJsonPath('data.reply', 'Second answer');

    TechnicalSupportAgent::assertPromptedTimes(2);
    $this->assertDatabaseCount('agent_conversations', 1);
    $this->get(route('workspace'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('chatMessages', 4));
});

/** Ignore browser-supplied identities and never continue another student's conversation. */
it('isolates chat history and tool identity between students', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'Private response', 'missing_fields' => []], ['type' => 'answer', 'message' => 'Other response', 'missing_fields' => []]])->preventStrayPrompts();
    $first = User::factory()->create();
    $second = User::factory()->create();
    $this->actingAs($first)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Private question'])->assertOk();
    $conversationId = TechnicalSupportAgent::make(user: $first)->continueLastConversation($first)->currentConversation();

    $this->actingAs($second)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Hello', 'user_id' => $first->id, 'conversation_id' => $conversationId])->assertOk();

    TechnicalSupportAgent::assertPromptedTimes(2);
    $this->assertDatabaseCount('agent_conversations', 2);
    $this->get(route('workspace'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('chatMessages', 2)->where('chatMessages.0.content', 'Hello')->where('chatMessages.1.content', 'Other response'));
});

/** Require authentication before any provider invocation. */
it('rejects unauthenticated chat messages', function (): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();

    $this->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Hello'])->assertUnauthorized();

    TechnicalSupportAgent::assertNeverPrompted();
});

/** Reserve the student chat endpoint for student accounts. */
it('rejects staff chat submissions', function (string $role): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Hello'])->assertForbidden();

    TechnicalSupportAgent::assertNeverPrompted();
})->with(['support_agent', 'admin']);

/** Reject missing, empty or oversized chat content without making an AI call. */
it('validates chat messages before prompting', function (mixed $message): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => $message])->assertUnprocessable()->assertJsonValidationErrors('message');

    TechnicalSupportAgent::assertNeverPrompted();
})->with(['empty' => [''], 'spaces' => ['   '], 'missing' => [null], 'array' => [[]], 'long' => [str_repeat('a', 2001)]]);

/** Hide provider exception details while returning a recoverable error to the chat UI. */
it('returns a safe error when the provider fails', function (): void {
    TechnicalSupportAgent::fake(function (string $prompt): string {
        throw new RuntimeException('Private provider configuration details');
    });
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => (string) Str::uuid7(), 'message' => 'Hello'])->assertServiceUnavailable()->assertExactJson(['status' => false, 'message' => 'Support assistant is temporarily unavailable. Please try again.']);

    TechnicalSupportAgent::assertPrompted('Hello');
});

/** Keep tool names and internal approval narration out of restored chat history. */
it('shows a public approval prompt when restoring a ticket preparation turn', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'Internal CreateSupportTicket description', 'missing_fields' => []]])->preventStrayPrompts();
    $user = User::factory()->create();
    $this->actingAs($user)->postJson(route('chat-store'), [
        'request_id' => (string) Str::uuid7(),
        'message' => 'Please open a ticket',
    ])->assertOk();
    $turn = ConversationMessage::where('role', 'assistant')->sole();
    $turn->update(['steps' => [['content' => 'Internal action details', 'tool_calls' => [['name' => 'CreateSupportTicket']]]]]);

    $this->get(route('workspace'))->assertInertia(fn (Assert $page) => $page
        ->has('chatMessages', 2)
        ->where('chatMessages.1.content', TicketApprovalService::STUDENT_PROMPT));
});

/** Replay a validated clarification while preserving its machine-readable missing fields. */
it('returns and replays structured clarification replies', function (): void {
    $reply = ['type' => 'needs_information', 'message' => 'شو رقم الطلب؟', 'missing_fields' => ['order_reference']];
    TechnicalSupportAgent::fake([$reply])->preventStrayPrompts();
    $payload = ['request_id' => (string) Str::uuid7(), 'message' => 'Check my order'];
    $this->actingAs(User::factory()->create())->postJson(route('chat-store'), $payload)
        ->assertOk()->assertJsonPath('data.assistant_reply', $reply);

    $this->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.assistant_reply', $reply);
    TechnicalSupportAgent::assertPromptedTimes(1);
});

/** Reject malformed output and reserve ticket creation state for the backend. */
it('falls back when the model supplies invalid reply data', function (array $modelReply): void {
    TechnicalSupportAgent::fake([$modelReply])->preventStrayPrompts();

    $this->actingAs(User::factory()->create())->postJson(route('chat-store'), [
        'request_id' => (string) Str::uuid7(), 'message' => 'Help me',
    ])->assertOk()
        ->assertJsonPath('data.assistant_reply.type', 'answer')
        ->assertJsonPath('data.assistant_reply.message', 'ما قدرت أجهّز رد واضح. ممكن تعيد صياغة سؤالك؟')
        ->assertJsonPath('data.ticket_preview', null);

    $this->assertDatabaseCount('support_tickets', 0);
})->with([
    'unsupported state' => [['type' => 'ticket_created', 'message' => 'Ticket created', 'missing_fields' => []]],
    'empty clarification' => [['type' => 'needs_information', 'message' => 'Need info', 'missing_fields' => []]],
    'unknown field' => [['type' => 'needs_information', 'message' => 'Need info', 'missing_fields' => ['password']]],
]);
