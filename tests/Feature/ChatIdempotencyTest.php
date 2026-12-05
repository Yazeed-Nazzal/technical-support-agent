<?php

use App\Ai\Agents\TechnicalSupportAgent;
use App\Ai\Tools\CreateSupportTicket;
use App\Models\ChatRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\ChatReply;
use App\Services\OrderService;
use App\Services\SupportTicketService;
use App\Services\TicketApprovalService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;

/** Keep the fake response sequence focused on chat turns rather than generated titles. */
beforeEach(function (): void {
    config()->set('ai.conversations.generate_title', false);
});

/** Replay a completed message without another AI invocation or conversation turn. */
it('replays completed requests for the same student', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'Saved reply', 'missing_fields' => []]])->preventStrayPrompts();
    $user = User::factory()->create();
    $payload = ['request_id' => (string) Str::uuid7(), 'message' => 'Help me'];
    $this->actingAs($user)->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.reply', 'Saved reply');

    $this->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.reply', 'Saved reply');

    TechnicalSupportAgent::assertPromptedTimes(1);
    $this->assertDatabaseCount('chat_requests', 1);
    $this->assertDatabaseCount('agent_conversation_messages', 2);
});

/** Reject changed content under an already-used key rather than returning an unrelated answer. */
it('rejects reuse of a request id with a different message', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'Saved reply', 'missing_fields' => []]])->preventStrayPrompts();
    $user = User::factory()->create();
    $key = (string) Str::uuid7();
    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => $key, 'message' => 'First question'])->assertOk();

    $this->postJson(route('chat-store'), ['request_id' => $key, 'message' => 'Different question'])->assertConflict();

    TechnicalSupportAgent::assertPromptedTimes(1);
});

/** Treat the same browser key as independent work for different authenticated students. */
it('scopes saved replies to the authenticated student', function (): void {
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'First private reply', 'missing_fields' => []], ['type' => 'answer', 'message' => 'Second private reply', 'missing_fields' => []]])->preventStrayPrompts();
    $first = User::factory()->create();
    $second = User::factory()->create();
    $payload = ['request_id' => (string) Str::uuid7(), 'message' => 'Hello'];
    $this->actingAs($first)->postJson(route('chat-store'), $payload)->assertOk();

    $this->actingAs($second)->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.reply', 'Second private reply');

    TechnicalSupportAgent::assertPromptedTimes(2);
    $this->assertDatabaseCount('chat_requests', 2);
});

/** Return a retryable conflict when another process holds the same request lock. */
it('rejects overlapping execution for the same request key', function (): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();
    $user = User::factory()->create();
    $key = (string) Str::uuid7();
    $lock = Cache::lock('support-chat:'.$user->id.':'.$key, 600);
    $lock->get();

    try {
        $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => $key, 'message' => 'Hello'])->assertConflict();
    } finally {
        $lock->release();
    }

    TechnicalSupportAgent::assertNeverPrompted();
    $this->assertDatabaseCount('chat_requests', 0);
});

/** Return the original ticket even if the model repeats the call with rewritten details and a new tool-call ID. */
it('creates only one ticket per trusted chat request', function (): void {
    $user = User::factory()->create();
    $key = (string) Str::uuid7();
    ChatRequest::create(['user_id' => $user->id, 'request_id' => $key, 'message_hash' => hash('sha256', 'test'), 'reply' => 'Preview']);
    $approval = new TicketApprovalService(new SupportTicketService(new OrderService));
    $tool = new CreateSupportTicket($user, $approval, $key);
    $args = ['category' => 'other', 'priority' => 'medium', 'subject' => 'Help needed', 'description' => 'My course does not open.'];
    $first = $tool->handle(new Request($args, toolCallId: 'call_one'));

    $second = $tool->handle(new Request([...$args, 'subject' => 'Reworded issue'], toolCallId: 'call_two'));

    expect($second)->toBe($first);
    $this->assertDatabaseCount('support_tickets', 0);
    $number = $approval->decide($user, $key, 'approve');
    expect($approval->decide($user, $key, 'approve'))->toBe($number);
    $this->assertDatabaseCount('support_tickets', 1);
    $this->assertDatabaseHas('support_tickets', ['user_id' => $user->id, 'subject' => 'Help needed']);
});

/** Reuse stable provider call IDs when invoking the tool outside an HTTP chat request. */
it('rejects provider tool calls without a chat request context', function (): void {
    $user = User::factory()->create();
    $tool = new CreateSupportTicket($user, new TicketApprovalService(new SupportTicketService(new OrderService)));
    $request = new Request(['category' => 'other', 'priority' => 'medium', 'subject' => 'Help', 'description' => 'Please check my course.'], toolCallId: 'call_stable');
    $first = $tool->handle($request);

    $second = $tool->handle($request);

    expect($second)->toBe($first)->toContain('CHAT_REQUIRED');
    $this->assertDatabaseCount('support_tickets', 0);
});

/** Allow deliberate new requests and separate students to create their own tickets. */
it('does not merge tickets from distinct operations or students', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $service = new SupportTicketService(new OrderService);
    $details = ['category' => 'other', 'priority' => 'medium', 'subject' => 'Help', 'description' => 'Issue details'];
    $service->createForUser($first, null, $details, 'request-one');

    $service->createForUser($first, null, $details, 'request-two');
    $service->createForUser($second, null, $details, 'request-one');

    $this->assertDatabaseCount('support_tickets', 3);
});

/** Enforce ticket deduplication in the database even when application checks are bypassed. */
it('rejects duplicate ticket operation keys at the database boundary', function (): void {
    $user = User::factory()->create();
    $service = new SupportTicketService(new OrderService);
    $ticket = $service->createForUser($user, null, ['category' => 'other', 'priority' => 'medium', 'subject' => 'Help', 'description' => 'Issue details'], 'one-key');

    expect(fn () => SupportTicket::factory()->create(['user_id' => $user->id, 'idempotency_key' => $ticket->idempotency_key]))->toThrow(QueryException::class);
});

/** Retain the ticket across a failure after the write, even when an agent retry emits another tool call. */
it('preserves a single proposal across a provider retry', function (): void {
    $failed = false;
    $user = User::factory()->create();
    $key = (string) Str::uuid7();
    TechnicalSupportAgent::fake(function (string $prompt) use (&$failed, $user, $key): array {
        $tool = collect(TechnicalSupportAgent::make(user: $user, requestId: $key)->tools())->first(fn ($tool): bool => $tool instanceof CreateSupportTicket);
        $tool->handle(new Request(['category' => 'other', 'priority' => 'medium', 'subject' => 'Course access', 'description' => 'Course access failed.']));
        if (! $failed) {
            $failed = true;
            throw new RuntimeException('Provider disconnected after ticket creation.');
        }

        return ['type' => 'answer', 'message' => 'Your ticket is ready.', 'missing_fields' => []];
    });
    $payload = ['request_id' => $key, 'message' => 'Create a ticket please'];
    $this->actingAs($user)->postJson(route('chat-store'), $payload)->assertServiceUnavailable();
    $this->assertDatabaseCount('support_tickets', 0);

    $this->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.reply', TicketApprovalService::STUDENT_PROMPT);

    TechnicalSupportAgent::assertPromptedTimes(2);
    $this->assertDatabaseCount('support_tickets', 0);
    expect(ChatReply::fromStored(ChatRequest::firstOrFail()->reply)['message'])->toBe(TicketApprovalService::STUDENT_PROMPT);
});

/** Do not accept replay keys that clients cannot safely reuse. */
it('requires a valid request uuid', function (mixed $key): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('chat-store'), ['request_id' => $key, 'message' => 'Hello'])->assertUnprocessable()->assertJsonValidationErrors('request_id');

    TechnicalSupportAgent::assertNeverPrompted();
})->with(['missing' => [null], 'invalid' => ['not-a-uuid']]);
