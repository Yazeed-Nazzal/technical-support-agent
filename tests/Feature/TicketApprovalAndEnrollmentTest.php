<?php

use App\Ai\Tools\CheckEnrollment;
use App\Models\ChatRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TicketApprovalService;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;

/** Require the owner to approve the original server-stored payload and replay safely. */
it('creates a ticket only after the owner explicitly approves the frozen preview', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $order = Order::factory()->for($owner)->create();
    $key = prepareTicketApproval($owner, $order->id);

    $this->assertDatabaseCount('support_tickets', 0);
    $this->actingAs($other)->postJson(route('chat-store'), ['request_id' => $key, 'decision' => 'approve'])->assertNotFound();
    $this->assertDatabaseCount('support_tickets', 0);
    $payload = ['request_id' => $key, 'decision' => 'approve', 'subject' => 'Changed', 'order_id' => 99999];
    $number = $this->actingAs($owner)->postJson(route('chat-store'), $payload)->assertOk()->json('data.ticket_number');
    $this->postJson(route('chat-store'), $payload)->assertOk()->assertJsonPath('data.ticket_number', $number);

    $this->assertDatabaseCount('support_tickets', 1);
    $this->assertDatabaseHas('support_tickets', ['user_id' => $owner->id, 'order_id' => $order->id, 'subject' => 'Original subject', 'ticket_number' => $number]);
});

/** Reject expired and declined previews before writing a ticket. */
it('blocks approval after expiry or rejection', function (bool $expired): void {
    $owner = User::factory()->create();
    $key = prepareTicketApproval($owner);
    $this->actingAs($owner);
    if ($expired) {
        $this->travel(16)->minutes();
    } else {
        $this->postJson(route('chat-store'), ['request_id' => $key, 'decision' => 'reject'])->assertOk();
    }

    $this->postJson(route('chat-store'), ['request_id' => $key, 'decision' => 'approve'])->assertConflict();
    $this->assertDatabaseCount('support_tickets', 0);
})->with([true, false]);

/** Exercise order scope, course membership and student-specific enrollment status. */
it('checks only enrollments for courses on the students own order', function (): void {
    $owner = User::factory()->create();
    $order = Order::factory()->for($owner)->create();
    $other = Order::factory()->create();
    $active = Course::factory()->create();
    $missing = Course::factory()->create();
    $unrelated = Course::factory()->create();
    OrderItem::factory()->for($order)->for($active)->create();
    OrderItem::factory()->for($order)->for($missing)->create();
    Enrollment::factory()->for($owner)->for($active)->create(['status' => 'active']);
    Enrollment::factory()->for($other->user)->for($missing)->create(['status' => 'active']);
    $tool = new CheckEnrollment($owner, new OrderService);

    expect(json_decode($tool->handle(new Request(['order_id' => $order->id, 'course_id' => $active->id])), true)['data']['status'])->toBe('active');
    expect(json_decode($tool->handle(new Request(['order_id' => $order->id, 'course_id' => $missing->id])), true)['data']['status'])->toBe('missing');
    expect(json_decode($tool->handle(new Request(['order_id' => $order->id, 'course_id' => $unrelated->id])), true)['error_code'])->toBe('COURSE_NOT_IN_ORDER');
    expect(json_decode($tool->handle(new Request(['order_id' => $other->id, 'course_id' => $active->id])), true)['error_code'])->toBe('ORDER_NOT_FOUND');
});

/** Prepare a preview tied to a completed chat request in the isolated test database. */
function prepareTicketApproval(User $owner, ?int $orderId = null): string
{
    $key = (string) Str::uuid7();
    ChatRequest::create(['user_id' => $owner->id, 'request_id' => $key, 'message_hash' => hash('sha256', 'test'), 'reply' => 'Preview']);
    app(TicketApprovalService::class)->propose($owner, $key, $orderId, ['subject' => 'Original subject', 'description' => 'Original description', 'category' => 'other', 'priority' => 'low']);

    return $key;
}
