<?php

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\TrainingDatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;

/** Verify fixed training records remain stable across repeated seed runs. */
it('seeds the complete training dataset without duplicating fixed records', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);
    $ids = Order::orderBy('order_number')->pluck('id')->all();

    $this->seed(TrainingDatabaseSeeder::class);

    foreach (['users' => 8, 'courses' => 10, 'orders' => 15, 'order_items' => 18, 'payments' => 18, 'enrollments' => 11, 'support_tickets' => 10] as $table => $count) {
        $this->assertDatabaseCount($table, $count);
    }
    expect(Order::orderBy('order_number')->pluck('id')->all())->toBe($ids);
    expect(Hash::check('StudentSupport-Dev-Only-2026!', User::where('email', 'student1@example.test')->firstOrFail()->password))->toBeTrue();
    expect(User::where('email', 'student5@example.test')->firstOrFail()->orders()->count())->toBe(0);
});

/** Exercise payment attempts and enrollment presence through the model relationships. */
it('preserves the intended diagnostic order scenarios', function (string $number, array $payments, array $enrollments): void {
    $this->seed(TrainingDatabaseSeeder::class);

    $order = Order::with(['payments', 'items.course', 'user.enrollments'])->where('order_number', $number)->firstOrFail();

    expect($order->payments->sortBy('created_at')->pluck('status')->values()->all())->toBe($payments);
    expect($order->items->sortBy('course_id')->map(fn (OrderItem $item): ?string => $order->user->enrollments->firstWhere('course_id', $item->course_id)?->status)->values()->all())->toBe($enrollments);
})->with([
    'successful purchase' => ['ORD-101', ['paid'], ['active']],
    'missing enrollment' => ['ORD-102', ['paid'], [null]],
    'failed payment' => ['ORD-103', ['failed'], [null]],
    'pending payment' => ['ORD-104', ['pending'], [null]],
    'inactive enrollment' => ['ORD-105', ['paid'], ['inactive']],
    'refund inconsistency' => ['ORD-106', ['refunded'], ['active']],
    'other student' => ['ORD-107', ['paid'], ['active']],
    'successful retry' => ['ORD-108', ['failed', 'paid'], ['active']],
    'failed retries' => ['ORD-109', ['failed', 'failed', 'failed'], [null]],
    'partial enrollment' => ['ORD-110', ['paid'], ['active', null]],
]);

/** Check accounting snapshots and nullable support relationships in the fixed fixtures. */
it('keeps financial snapshots and support relationships consistent', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);

    $orders = Order::with(['items', 'payments', 'user'])->get();

    foreach ($orders as $order) {
        expect((float) $order->total_amount)->toBe($order->items->sum(fn (OrderItem $item): float => (float) $item->unit_price));
        foreach ($order->payments as $payment) {
            expect($payment->amount)->toBe($order->total_amount);
            expect($payment->paid_at !== null)->toBe(in_array($payment->status, ['paid', 'refunded'], true));
        }
    }
    expect($orders->firstWhere('order_number', 'ORD-107')->user->email)->toBe('student2@example.test');
    $this->assertDatabaseHas('support_tickets', ['ticket_number' => 'TKT-110', 'order_id' => null, 'assigned_to' => null]);
    expect(SupportTicket::where('status', 'resolved')->whereNotNull('resolved_at')->exists())->toBeTrue();
});

/** Ensure duplicate ownership pairs are rejected by the database rather than model logic. */
it('rejects duplicate relationship pairs', function (string $model): void {
    $record = $model::factory()->create();

    expect(fn () => $model::factory()->create($record->only($model === Enrollment::class ? ['user_id', 'course_id'] : ['order_id', 'course_id'])))->toThrow(QueryException::class);
})->with([Enrollment::class, OrderItem::class]);

/** Persist nullable transaction references and optional ticket links using the factories. */
it('supports independent factories and optional relationships', function (): void {
    $order = Order::factory()->create(['total_amount' => '123.45']);

    $payments = Payment::factory()->count(2)->for($order)->create();
    $ticket = SupportTicket::factory()->create();

    expect($payments->pluck('amount')->all())->toBe(['123.45', '123.45']);
    expect($ticket->order)->toBeNull();
    expect($ticket->assignedEmployee)->toBeNull();
    expect(Course::factory()->create()->is_active)->toBeTrue();
});

/** Refuse to install known development login credentials outside development environments. */
it('refuses training credentials in production', function (): void {
    app()->instance('env', 'production');

    expect(fn () => $this->seed(TrainingDatabaseSeeder::class))->toThrow(LogicException::class);

    $this->assertDatabaseCount('users', 0);
});

/** Verify foreign keys reject dangling references on a persisted support ticket. */
it('rejects a ticket linked to a nonexistent order', function (): void {
    expect(fn () => SupportTicket::factory()->create(['order_id' => 999999]))->toThrow(QueryException::class);
});

/** Ensure stable external identifiers and transaction references remain unique. */
it('rejects duplicate fixed record identifiers', function (string $model, string $column): void {
    $attributes = $model === Payment::class ? ['transaction_reference' => 'DEV-UNIQUE-REFERENCE'] : [];
    $record = $model::factory()->create($attributes);

    expect(fn () => $model::factory()->create([$column => $record->getAttribute($column)]))->toThrow(QueryException::class);
})->with([
    'order number' => [Order::class, 'order_number'],
    'ticket number' => [SupportTicket::class, 'ticket_number'],
    'transaction reference' => [Payment::class, 'transaction_reference'],
]);

/** Preserve ticket history while removing an order and its dependent financial records. */
it('clears optional ticket order links when deleting an order', function (): void {
    $item = OrderItem::factory()->create();
    $payment = Payment::factory()->for($item->order)->create();
    $ticket = SupportTicket::factory()->for($item->order)->create();

    $item->order->delete();

    $this->assertModelMissing($item);
    $this->assertModelMissing($payment);
    $this->assertModelExists($ticket);
    expect($ticket->fresh()->order_id)->toBeNull();
});
