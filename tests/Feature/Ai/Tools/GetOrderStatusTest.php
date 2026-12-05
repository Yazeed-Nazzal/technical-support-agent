<?php

use App\Ai\Tools\GetOrderStatus;
use App\Models\Course;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;

/** Return exactly the requested fields for every course belonging to an owned order. */
it('returns the owned order status and courses', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create(['status' => 'completed']);
    $math = Course::factory()->create(['title' => 'Mathematics']);
    $physics = Course::factory()->create(['title' => 'Physics']);
    OrderItem::factory()->for($order)->for($math)->create();
    OrderItem::factory()->for($order)->for($physics)->create();

    $response = (new GetOrderStatus($user, new OrderService))->handle(new Request(['order_id' => $order->id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => true,
        'data' => [
            'order_id' => $order->id, 'status' => 'completed',
            'courses' => [
                ['course_id' => $math->id, 'title' => 'Mathematics'],
                ['course_id' => $physics->id, 'title' => 'Physics'],
            ],
        ],
    ]);
});

/** Never expose an order that does not belong to the supplied user. */
it('refuses another users order', function (): void {
    $user = User::factory()->create();
    $otherOrder = Order::factory()->create();

    $response = (new GetOrderStatus($user, new OrderService))->handle(new Request(['order_id' => $otherOrder->id, 'user_id' => $otherOrder->user_id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe(['success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.']);
});

/** Give the same unavailable result for unknown IDs as for unauthorized orders. */
it('returns order not found for an unknown order', function (): void {
    $user = User::factory()->create();

    $response = (new GetOrderStatus($user, new OrderService))->handle(new Request(['order_id' => 999999]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe(['success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.']);
});

/** Preserve the JSON list shape when an order has no course items. */
it('returns an empty course list for an order without items', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create(['status' => 'pending']);

    $response = (new GetOrderStatus($user, new OrderService))->handle(new Request(['order_id' => $order->id]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe(['success' => true, 'data' => ['order_id' => $order->id, 'status' => 'pending', 'courses' => []]]);
});

/** Reject nonpositive identifiers supplied by the calling agent. */
it('rejects an invalid order id', function (int $orderId): void {
    $user = User::factory()->create();

    expect(fn () => (new GetOrderStatus($user, new OrderService))->handle(new Request(['order_id' => $orderId])))->toThrow(ValidationException::class);
})->with(['zero' => [0], 'negative' => [-1]]);

/** Resolve a human-facing order number to the real owned order and course details. */
it('finds an owned order by order number', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create(['order_number' => 'ORD-108', 'status' => 'completed']);
    $course = Course::factory()->create(['title' => 'Mathematics']);
    OrderItem::factory()->for($order)->for($course)->create();
    $tool = new GetOrderStatus($user, new OrderService);

    $response = $tool->handle(new Request(['order_id' => null, 'order_number' => 'ORD-108']));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'success' => true, 'data' => ['order_id' => $order->id, 'status' => 'completed', 'courses' => [['course_id' => $course->id, 'title' => 'Mathematics']]],
    ]);
});

/** Never treat a matching order number as permission to read another student's order. */
it('hides another users order when looking up its number', function (): void {
    $user = User::factory()->create();
    Order::factory()->create(['order_number' => 'ORD-PRIVATE']);
    $tool = new GetOrderStatus($user, new OrderService);

    $response = $tool->handle(new Request(['order_number' => 'ORD-PRIVATE']));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe(['success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.']);
});

/** Preserve the shared unavailable result when no order matches the supplied number. */
it('returns order not found for an unknown order number', function (): void {
    $tool = new GetOrderStatus(User::factory()->create(), new OrderService);

    $response = $tool->handle(new Request(['order_number' => 'ORD-UNKNOWN']));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR))->toBe(['success' => false, 'error_code' => 'ORDER_NOT_FOUND', 'message' => 'Order not found.']);
});

/** Accept explicit null for the unused schema field while retaining ID lookup behavior. */
it('accepts an id with a null order number', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    $tool = new GetOrderStatus($user, new OrderService);

    $response = $tool->handle(new Request(['order_id' => $order->id, 'order_number' => null]));

    expect(json_decode($response, true, flags: JSON_THROW_ON_ERROR)['data']['order_id'])->toBe($order->id);
});

/** Require an unambiguous, valid identifier rather than silently preferring one field. */
it('rejects missing ambiguous or invalid order identifiers', function (array $arguments): void {
    $tool = new GetOrderStatus(User::factory()->create(), new OrderService);

    expect(fn () => $tool->handle(new Request($arguments)))->toThrow(ValidationException::class);
})->with([
    'missing both' => [[]], 'null both' => [['order_id' => null, 'order_number' => null]],
    'both supplied' => [['order_id' => 1, 'order_number' => 'ORD-108']],
    'blank number' => [['order_number' => '   ']], 'array number' => [['order_number' => []]],
    'long number' => [['order_number' => str_repeat('a', 256)]],
]);
