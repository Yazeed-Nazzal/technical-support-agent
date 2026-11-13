<?php

namespace App\Http\Controllers;

use App\Http\Requests\ViewSupportTicketRequest;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

class SupportTicketController extends Controller
{
    /** Show a paginated list within the authenticated account's ticket scope. */
    public function index(ViewSupportTicketRequest $request): Response
    {
        return $this->renderWorkspace($request);
    }

    /** Resolve details inside the visible scope, returning 404 for another student's ticket. */
    public function show(ViewSupportTicketRequest $request, int $ticket): Response
    {
        $selected = $this->visibleTickets($request)->findOrFail($ticket);

        return $this->renderWorkspace($request, $selected);
    }

    /**
     * Apply ownership to student reads; staff may inspect tickets across students.
     *
     * @return Builder<SupportTicket>
     */
    private function visibleTickets(ViewSupportTicketRequest $request): Builder
    {
        $query = SupportTicket::with(['user:id,name', 'assignedEmployee:id,name', 'order:id,order_number']);
        if (! $request->routeIs('support-tickets*')) {
            $query->where('user_id', $request->user()->id);
        }

        return $query;
    }

    /**
     * Apply validated search and status filters, excluding resolved and closed staff requests.
     *
     * @return Builder<SupportTicket>
     */
    private function filteredTickets(ViewSupportTicketRequest $request): Builder
    {
        $query = $this->visibleTickets($request);
        if ($request->routeIs('support-tickets*')) {
            $query->whereIn('status', ['open', 'in_progress']);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->validated('status'));
        }
        if ($request->filled('search')) {
            $search = '%'.$request->validated('search').'%';
            $query->where(function (Builder $query) use ($search): void {
                $query->where('ticket_number', 'like', $search)->orWhere('subject', 'like', $search);
            });
        }

        return $query;
    }

    /** Render a list and optional detail using the same authorized server-side scope. */
    private function renderWorkspace(ViewSupportTicketRequest $request, ?SupportTicket $selected = null): Response
    {
        $tickets = $this->filteredTickets($request)->latest('created_at')->orderByDesc('id')->paginate(10)->withQueryString();

        return Inertia::render('Welcome', [
            'view' => $request->routeIs('support-tickets*') ? 'team' : 'tickets',
            'tickets' => $tickets->through(fn (SupportTicket $ticket): array => (new SupportTicketResource($ticket))->resolve($request)),
            'selectedTicket' => $selected ? (new SupportTicketResource($selected))->resolve($request) : null,
            'filters' => ['search' => $request->validated('search') ?? '', 'status' => $request->validated('status') ?? ''],
        ]);
    }
}
