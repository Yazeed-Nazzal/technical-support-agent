<?php

use App\Ai\Tools\CreateSupportTicket;
use App\Models\ChatRequest;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SupportTicketService;
use App\Services\TicketApprovalService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;

/** Create a real categorized ticket through the tool registered on the student support agent. */
it('creates a categorized ticket with an owned order and trusted workflow fields', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    $tool = approvedTicketTestTool($user);

    $result = json_decode($tool->handle(new Request([
        'order_id' => $order->id, 'category' => 'payment_issue', 'priority' => 'high',
        'subject' => 'Payment succeeded but course is unavailable',
        'description' => 'Student reports missing Laravel course access. Payment tool verified a paid attempt. Refreshing did not restore access.',
        'user_id' => 999999, 'assigned_to' => 999999, 'status' => 'resolved', 'source' => 'support_staff', 'resolution_notes' => 'Forged resolution',
    ])), true, flags: JSON_THROW_ON_ERROR);

    $this->assertDatabaseCount('support_tickets', 1);
    $this->assertDatabaseHas('support_tickets', [
        'id' => $result['data']['ticket_id'], 'ticket_number' => $result['data']['ticket_number'],
        'user_id' => $user->id, 'order_id' => $order->id, 'category' => 'payment_issue', 'priority' => 'high',
        'subject' => 'Payment succeeded but course is unavailable',
        'description' => 'Student reports missing Laravel course access. Payment tool verified a paid attempt. Refreshing did not restore access.',
        'status' => 'open', 'source' => 'ai_agent', 'assigned_to' => null, 'resolved_at' => null, 'resolution_notes' => null,
    ]);
    expect($result['success'])->toBeTrue();
    expect($result['data']['order_id'])->toBe($order->id);
    expect($result['data']['ticket_number'])->toStartWith('TKT-');
});

/** Report an issue even when an order cannot be found, without storing the invalid foreign key. */
it('creates an unlinked ticket when the reported order does not exist', function (): void {
    $user = User::factory()->create();
    $tool = approvedTicketTestTool($user);

    $result = json_decode($tool->handle(new Request(['order_id' => 999999, 'category' => 'order_issue', 'priority' => 'medium', 'subject' => 'Cannot find order', 'description' => 'Student reports an order that could not be verified.'])), true, flags: JSON_THROW_ON_ERROR);

    expect($result['data']['order_id'])->toBeNull();
    $this->assertDatabaseHas('support_tickets', ['user_id' => $user->id, 'order_id' => null, 'status' => 'open']);
});

/** Never attach another student's order or change ticket ownership based on AI-supplied identity. */
it('creates an unlinked ticket when another student owns the reported order', function (): void {
    $user = User::factory()->create();
    $other = Order::factory()->create();
    $tool = approvedTicketTestTool($user);

    $result = json_decode($tool->handle(new Request(['order_id' => $other->id, 'user_id' => $other->user_id, 'category' => 'order_issue', 'priority' => 'medium', 'subject' => 'Order lookup failed', 'description' => 'The reported order is unavailable to this student.'])), true, flags: JSON_THROW_ON_ERROR);

    expect($result['data']['order_id'])->toBeNull();
    $this->assertDatabaseHas('support_tickets', ['id' => $result['data']['ticket_id'], 'user_id' => $user->id, 'order_id' => null]);
    expect(SupportTicket::where('user_id', $other->user_id)->exists())->toBeFalse();
});

/** Create a ticket without requiring any order reference. */
it('accepts omitted or null order ids', function (array $orderArguments): void {
    $user = User::factory()->create();
    $tool = approvedTicketTestTool($user);

    $response = $tool->handle(new Request([...$orderArguments, 'category' => 'other', 'priority' => 'low', 'subject' => 'Platform question', 'description' => 'Where can I find my account settings?']));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR)['success'])->toBeTrue();
    $this->assertDatabaseHas('support_tickets', ['user_id' => $user->id, 'order_id' => null]);
})->with(['omitted' => [[]], 'null' => [['order_id' => null]]]);

/** Keep distinct ticket identifiers while preserving each supported classification. */
it('supports all category and priority values with unique ticket numbers', function (): void {
    $user = User::factory()->create();

    foreach (['payment_issue' => 'low', 'enrollment_issue' => 'medium', 'order_issue' => 'high', 'other' => 'critical'] as $category => $priority) {
        $tool = approvedTicketTestTool($user);
        $tool->handle(new Request(['category' => $category, 'priority' => $priority, 'subject' => 'Issue summary', 'description' => 'Details reported by the student.']));
        $this->assertDatabaseHas('support_tickets', ['user_id' => $user->id, 'category' => $category, 'priority' => $priority]);
    }

    $this->assertDatabaseCount('support_tickets', 4);
    expect(SupportTicket::distinct()->count('ticket_number'))->toBe(4);
});

/** Reject incomplete extracted details instead of writing a partial ticket. */
it('rejects missing mandatory ticket information', function (): void {
    $tool = approvedTicketTestTool(User::factory()->create());

    expect(fn () => $tool->handle(new Request([])))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('support_tickets', 0);
});

/** Reject invalid classifications, invalid order syntax and values exceeding storage limits. */
it('validates extracted ticket fields before creating records', function (array $override): void {
    $tool = approvedTicketTestTool(User::factory()->create());
    $arguments = array_replace(['category' => 'other', 'priority' => 'medium', 'subject' => 'Support needed', 'description' => 'Student issue details.'], $override);

    expect(fn () => $tool->handle(new Request($arguments)))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('support_tickets', 0);
})->with([
    'unknown category' => [['category' => 'billing']], 'unknown priority' => [['priority' => 'urgent']],
    'empty title' => [['subject' => '   ']], 'long title' => [['subject' => str_repeat('a', 256)]],
    'empty description' => [['description' => '']], 'long description' => [['description' => str_repeat('a', 10001)]],
    'order number instead of id' => [['order_id' => 'ORD-108']], 'nonpositive order' => [['order_id' => 0]],
]);

/** Exercise the real preview/approval sequence for persisted ticket assertions. */
function approvedTicketTestTool(User $user): object
{
    $key = (string) Str::uuid7();
    ChatRequest::create(['user_id' => $user->id, 'request_id' => $key, 'message_hash' => hash('sha256', 'test'), 'reply' => 'Preview']);
    $approval = new TicketApprovalService(new SupportTicketService(new OrderService));

    return new class($user, $approval, $key)
    {
        /** Bind the isolated test's student and chat request. */
        public function __construct(private User $user, private TicketApprovalService $approval, private string $key) {}

        /** Assert staging alone writes no ticket, then simulate explicit student approval. */
        public function handle(Request $request): string
        {
            $count = SupportTicket::count();
            (new CreateSupportTicket($this->user, $this->approval, $this->key))->handle($request);
            expect(SupportTicket::count())->toBe($count);
            $number = $this->approval->decide($this->user, $this->key, 'approve');
            $ticket = SupportTicket::where('ticket_number', $number)->firstOrFail();

            return json_encode(['success' => true, 'data' => ['ticket_id' => $ticket->id, 'ticket_number' => $number, 'order_id' => $ticket->order_id]], JSON_THROW_ON_ERROR);
        }
    };
}
