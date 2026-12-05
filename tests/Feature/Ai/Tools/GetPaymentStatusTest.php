<?php

use App\Ai\Tools\GetPaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;

/** Return only payment statuses, ordered by attempt time rather than insertion order. */
it('returns payment attempts in chronological order for an owned order', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    Payment::factory()->for($order)->create(['status' => 'paid', 'created_at' => '2026-11-01 10:02:00']);
    Payment::factory()->for($order)->create(['status' => 'failed', 'created_at' => '2026-11-01 10:01:00']);
    Payment::factory()->create(['status' => 'refunded']);
    $tool = new GetPaymentStatus($user, new PaymentService(new OrderService));

    $response = $tool->handle(new Request(['order_id' => $order->id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => true,
        'data' => ['order_id' => $order->id, 'status' => 'paid', 'attempts' => [['status' => 'failed'], ['status' => 'paid']]],
    ]);
});

/** Preserve stable retry order when attempts share a timestamp. */
it('orders simultaneous attempts by id without dropping duplicate statuses', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    foreach (['failed', 'failed', 'pending', 'refunded'] as $status) {
        Payment::factory()->for($order)->create(['status' => $status, 'created_at' => '2026-11-01 10:00:00']);
    }
    $tool = new GetPaymentStatus($user, new PaymentService(new OrderService));

    $response = $tool->handle(new Request(['order_id' => $order->id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR)['data']['attempts'])->toBe([
        ['status' => 'failed'], ['status' => 'failed'], ['status' => 'pending'], ['status' => 'refunded'],
    ]);
});

/** Refuse another user's payment history even when the model supplies a different identity. */
it('returns order not found for another users order', function (): void {
    $user = User::factory()->create();
    $payment = Payment::factory()->create();
    $tool = new GetPaymentStatus($user, new PaymentService(new OrderService));

    $response = $tool->handle(new Request(['order_id' => $payment->order_id, 'user_id' => $payment->order->user_id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.',
    ]);
});

/** Treat a nonexistent order identically to an order outside the user's ownership scope. */
it('returns order not found for an unknown order', function (): void {
    $tool = new GetPaymentStatus(User::factory()->create(), new PaymentService(new OrderService));

    $response = $tool->handle(new Request(['order_id' => 999999]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.',
    ]);
});

/** Distinguish a valid order with no attempts from an inaccessible order. */
it('returns an empty attempts list for an owned order without payments', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    $tool = new GetPaymentStatus($user, new PaymentService(new OrderService));

    $response = $tool->handle(new Request(['order_id' => $order->id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => true, 'data' => ['order_id' => $order->id, 'status' => 'no_attempts', 'attempts' => []],
    ]);
});

/** Reject malformed arguments before reading order or payment data. */
it('rejects invalid order arguments', function (array $arguments): void {
    $tool = new GetPaymentStatus(User::factory()->create(), new PaymentService(new OrderService));

    expect(fn () => $tool->handle(new Request($arguments)))->toThrow(ValidationException::class);
})->with([
    'missing' => [[]], 'zero' => [['order_id' => 0]], 'negative' => [['order_id' => -1]],
    'order number' => [['order_id' => 'ORD-108']], 'fraction' => [['order_id' => 1.5]],
]);

/** Keep unsettled retries from overriding a paid or refunded transaction. */
it('reports a deterministic order payment outcome', function (array $statuses, string $expected): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    foreach ($statuses as $status) {
        Payment::factory()->for($order)->create(['status' => $status]);
    }

    $tool = new GetPaymentStatus($user, new PaymentService(new OrderService));
    $reply = json_decode($tool->handle(new Request(['order_id' => $order->id])), true);

    expect($reply['data']['status'])->toBe($expected);
})->with([
    'later retry failed' => [['paid', 'failed'], 'paid'],
    'refunded' => [['refunded', 'failed'], 'refunded'],
    'repaid after refund' => [['refunded', 'paid'], 'paid'],
    'pending retry' => [['failed', 'pending'], 'pending'],
    'failed only' => [['failed'], 'failed'],
]);
