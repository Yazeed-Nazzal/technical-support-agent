<?php

use App\Models\Order;
use App\Models\SupportTicket;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/** Show only the signed-in student's records, including resolved and closed history. */
it('loads the students own tickets from the database', function (): void {
    $student = User::factory()->create();
    $own = SupportTicket::factory()->for($student)->create(['status' => 'closed']);
    SupportTicket::factory()->create();

    $this->actingAs($student)->get(route('my-support-tickets'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Welcome')->where('view', 'tickets')->where('tickets.total', 1)->where('tickets.data.0.id', $own->id)->where('tickets.data.0.status', 'closed')->missing('tickets.data.0.user.password'));
});

/** Return 404 for cross-student details, preventing disclosure of another student's ticket. */
it('hides tickets owned by another student', function (): void {
    $student = User::factory()->create();
    $other = SupportTicket::factory()->create();

    $this->actingAs($student)->get(route('my-support-tickets-show', $other->id))->assertNotFound();
});

/** Load actual descriptions, optional associations and resolution notes in ticket details. */
it('shows owned ticket details with nullable order and employee', function (): void {
    $student = User::factory()->create();
    $ticket = SupportTicket::factory()->for($student)->create(['description' => 'Please check my access.', 'status' => 'resolved', 'resolution_notes' => 'Access restored.', 'resolved_at' => '2026-11-03 12:00:00']);

    $this->actingAs($student)->get(route('my-support-tickets-show', $ticket->id))->assertOk()->assertInertia(fn (Assert $page) => $page->where('selectedTicket.id', $ticket->id)->where('selectedTicket.description', 'Please check my access.')->where('selectedTicket.order', null)->where('selectedTicket.assignee', null)->where('selectedTicket.resolution_notes', 'Access restored.')->where('selectedTicket.resolved_at', '2026-11-03T12:00:00+00:00'));
});

/** Include all students' unresolved tickets, including unassigned tickets, for staff. */
it('loads only unresolved tickets into the employee queue', function (string $role): void {
    $staff = User::factory()->create(['role' => $role]);
    $open = SupportTicket::factory()->create(['status' => 'open']);
    $progress = SupportTicket::factory()->create(['status' => 'in_progress']);
    SupportTicket::factory()->create(['status' => 'resolved']);
    SupportTicket::factory()->create(['status' => 'closed']);

    $this->actingAs($staff)->get(route('support-tickets'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('view', 'team')->where('tickets.total', 2)->where('tickets.data.0.id', $progress->id)->where('tickets.data.1.id', $open->id));
})->with(['support_agent', 'admin']);

/** Enforce role boundaries even when a user manually enters the other workspace URL. */
it('rejects access to the wrong role workspace', function (string $role, string $route): void {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get(route($route, str_ends_with($route, '-show') ? ['ticket' => 1] : []))->assertForbidden();
})->with([
    ['student', 'support-tickets'], ['student', 'support-tickets-show'],
    ['support_agent', 'my-support-tickets'], ['support_agent', 'my-support-tickets-show'],
]);

/** Apply list filters on the server without escaping the student's ownership boundary. */
it('filters tickets by search and status inside the ownership scope', function (): void {
    $student = User::factory()->create();
    $match = SupportTicket::factory()->for($student)->create(['subject' => 'Payment review', 'status' => 'open']);
    SupportTicket::factory()->for($student)->create(['subject' => 'Payment review', 'status' => 'closed']);
    SupportTicket::factory()->create(['subject' => 'Payment review', 'status' => 'open']);

    $this->actingAs($student)->get(route('my-support-tickets', ['search' => 'Payment', 'status' => 'open']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('tickets.total', 1)->where('tickets.data.0.id', $match->id)->where('filters.search', 'Payment')->where('filters.status', 'open'));
});

/** Bound database responses to ten records and support subsequent pages. */
it('paginates tickets without losing records', function (): void {
    $student = User::factory()->create();
    SupportTicket::factory()->count(12)->for($student)->create();

    $this->actingAs($student)->get(route('my-support-tickets', ['page' => 2]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('tickets.total', 12)->where('tickets.current_page', 2)->has('tickets.data', 2));
});

/** Reject unsupported staff queue filters. */
it('rejects resolved status filters for the unresolved queue', function (): void {
    $staff = User::factory()->create(['role' => 'support_agent']);

    $this->actingAs($staff)->get(route('support-tickets', ['status' => 'resolved']))->assertSessionHasErrors('status');
});

/** Include only presentation fields from related order and assignee records. */
it('loads ticket order and employee names from related records', function (): void {
    $student = User::factory()->create();
    $employee = User::factory()->create(['role' => 'support_agent', 'name' => 'Sara']);
    $order = Order::factory()->for($student)->create(['order_number' => 'ORD-TEST']);
    $ticket = SupportTicket::factory()->for($student)->for($order)->create(['assigned_to' => $employee->id]);

    $this->actingAs($student)->get(route('my-support-tickets-show', $ticket->id))->assertOk()->assertInertia(fn (Assert $page) => $page->where('selectedTicket.order', 'ORD-TEST')->where('selectedTicket.assignee', 'Sara')->missing('selectedTicket.password'));
});
