<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import {
    mySupportTickets,
    mySupportTicketsShow,
    supportTickets,
    supportTicketsShow,
} from '@/routes';
import type { Ticket, TicketPage, TicketFilters } from '@/types/tickets';
import StatusBadge from './StatusBadge.vue';
import SupportIcon from './SupportIcon.vue';

const props = defineProps<{
    employee: boolean;
    tickets: TicketPage;
    selectedTicket: Ticket | null;
    filters: TicketFilters;
}>();
const search = ref(props.filters.search);
const filter = ref(props.filters.status);
watch(
    () => props.filters,
    (filters) => {
        search.value = filters.search;
        filter.value = filters.status;
    },
);
const labels: Record<string, string> = {
    open: 'Open',
    in_progress: 'In progress',
    resolved: 'Resolved',
    closed: 'Closed',
    low: 'Low',
    medium: 'Medium',
    high: 'High',
    critical: 'Critical',
    payment_issue: 'Payment issue',
    enrollment_issue: 'Enrollment issue',
    order_issue: 'Order issue',
    other: 'Other',
};
const statusTones = {
    open: 'info',
    in_progress: 'warning',
    resolved: 'success',
    closed: 'success',
} as const;
const priorityTones = {
    low: 'info',
    medium: 'warning',
    high: 'danger',
    critical: 'danger',
} as const;

/** Format database records for presentation without changing their stored status. */
function present(ticket: Ticket) {
    return {
        ...ticket,
        status: labels[ticket.status],
        category: labels[ticket.category],
        priority: labels[ticket.priority],
        tone: statusTones[ticket.status],
        priorityTone: priorityTones[ticket.priority],
        date: ticket.created_at
            ? new Intl.DateTimeFormat(undefined, {
                  dateStyle: 'medium',
              }).format(new Date(ticket.created_at))
            : '—',
        assignee: ticket.assignee ?? 'Unassigned',
        order: ticket.order ?? 'No associated order',
    };
}
const visibleTickets = computed(() => props.tickets.data.map(present));
const selected = computed(() =>
    props.selectedTicket ? present(props.selectedTicket) : null,
);
const indexRoute = computed(() =>
    props.employee ? supportTickets : mySupportTickets,
);
const query = computed(() => ({
    search: props.filters.search || undefined,
    status: props.filters.status || undefined,
    page: props.tickets.current_page,
}));

/** Fetch filtered database results, resetting pagination for a new search. */
function applyFilters(): void {
    router.get(
        indexRoute.value({
            query: {
                search: search.value || undefined,
                status: filter.value || undefined,
            },
        }),
        {},
        { preserveState: true, preserveScroll: true },
    );
}

/** Use the role-specific detail endpoint, retaining the current list filters. */
function ticketRoute(id: number) {
    return props.employee
        ? supportTicketsShow(id, { query: query.value })
        : mySupportTicketsShow(id, { query: query.value });
}
</script>

<template>
    <section class="space-y-5" aria-label="Support tickets">
        <div
            class="panel flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h2 class="font-semibold">
                    {{
                        employee
                            ? 'Unresolved tickets'
                            : 'Your support requests'
                    }}
                </h2>
                <p class="mt-1 text-sm text-subtle">
                    {{
                        employee
                            ? 'Keep an eye on what needs a human touch.'
                            : 'Follow the progress of your conversations with our team.'
                    }}
                </p>
            </div>
            <span
                class="w-fit rounded-lg bg-muted px-3 py-2 text-xs font-medium text-subtle"
                >{{ tickets.total }} tickets</span
            >
        </div>
        <div class="panel overflow-hidden">
            <form
                @submit.prevent="applyFilters"
                class="flex flex-col gap-3 border-b border-line p-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="relative sm:w-80">
                    <SupportIcon
                        name="search"
                        :size="17"
                        class="absolute top-3.5 left-3 text-subtle"
                    /><label for="ticket-search" class="sr-only"
                        >Search tickets</label
                    ><input
                        id="ticket-search"
                        v-model="search"
                        class="field py-3 pl-10"
                        placeholder="Search by ticket or subject…"
                        type="search"
                    />
                </div>
                <div>
                    <label for="ticket-status" class="sr-only"
                        >Filter by status</label
                    ><select
                        id="ticket-status"
                        v-model="filter"
                        class="field"
                        @change="applyFilters"
                    >
                        <option value="">All statuses</option>
                        <option value="open">Open</option>
                        <option value="in_progress">In progress</option>
                        <option v-if="!employee" value="resolved">
                            Resolved
                        </option>
                        <option v-if="!employee" value="closed">Closed</option>
                    </select>
                </div>
                <button class="button-secondary" type="submit">Search</button>
            </form>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-left text-sm">
                    <caption class="sr-only">
                        {{
                            employee
                                ? 'Unresolved support tickets'
                                : 'Your support tickets'
                        }}
                    </caption>
                    <thead class="bg-canvas text-xs text-subtle">
                        <tr>
                            <th scope="col" class="px-5 py-3 font-medium">
                                Ticket
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Status
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                Priority
                            </th>
                            <th scope="col" class="px-4 py-3 font-medium">
                                {{ employee ? 'Assigned to' : 'Created' }}
                            </th>
                            <th scope="col" class="px-4 py-3">
                                <span class="sr-only">Details</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr
                            v-for="ticket in visibleTickets"
                            :key="ticket.number"
                            class="transition-colors hover:bg-canvas"
                        >
                            <td class="px-5 py-5">
                                <p class="mb-1 text-xs text-subtle">
                                    {{ ticket.number
                                    }}<span v-if="employee">
                                        · {{ ticket.student }}</span
                                    >
                                </p>
                                <Link
                                    class="text-left font-medium hover:text-brand"
                                    :href="ticketRoute(ticket.id)"
                                    preserve-scroll
                                >
                                    {{ ticket.subject }}
                                </Link>
                                <p class="mt-1 text-xs text-subtle">
                                    {{ ticket.category }}
                                </p>
                            </td>
                            <td class="px-4 py-5">
                                <StatusBadge
                                    :label="ticket.status"
                                    :tone="ticket.tone"
                                />
                            </td>
                            <td class="px-4 py-5">
                                <StatusBadge
                                    :label="ticket.priority"
                                    :tone="ticket.priorityTone"
                                />
                            </td>
                            <td class="px-4 py-5 text-xs text-subtle">
                                {{ employee ? ticket.assignee : ticket.date }}
                            </td>
                            <td class="px-4 py-5">
                                <Link
                                    class="rounded-lg p-2 text-subtle hover:bg-muted hover:text-brand"
                                    :aria-label="`View ${ticket.number}`"
                                    :href="ticketRoute(ticket.id)"
                                    preserve-scroll
                                >
                                    <SupportIcon name="chevron" :size="16" />
                                </Link>
                            </td>
                        </tr>
                        <tr v-if="!visibleTickets.length">
                            <td
                                colspan="5"
                                class="px-5 py-16 text-center text-subtle"
                            >
                                No tickets match your search.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-5 py-4 text-xs text-subtle"
            >
                <p>
                    Page {{ tickets.current_page }} of {{ tickets.last_page }} ·
                    {{ tickets.total }} tickets
                </p>
                <div class="flex gap-3">
                    <Link
                        v-if="tickets.current_page > 1"
                        :href="
                            indexRoute({
                                query: {
                                    ...query,
                                    page: tickets.current_page - 1,
                                },
                            })
                        "
                        class="button-secondary"
                        preserve-scroll
                        >Previous</Link
                    ><Link
                        v-if="tickets.current_page < tickets.last_page"
                        :href="
                            indexRoute({
                                query: {
                                    ...query,
                                    page: tickets.current_page + 1,
                                },
                            })
                        "
                        class="button-secondary"
                        preserve-scroll
                        >Next</Link
                    >
                </div>
            </div>
        </div>
        <section
            v-if="selected"
            class="panel scroll-mt-6 p-6"
            aria-label="Selected ticket details"
        >
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="eyebrow">
                        {{ selected.number }} · Ticket details
                    </p>
                    <h3 class="mt-2 text-lg font-semibold">
                        {{ selected.subject }}
                    </h3>
                </div>
                <Link
                    class="rounded-lg p-2 text-subtle hover:bg-muted"
                    aria-label="Close ticket details"
                    :href="indexRoute({ query })"
                    preserve-scroll
                >
                    <SupportIcon name="close" />
                </Link>
            </div>
            <div class="mt-4 flex flex-wrap gap-2">
                <StatusBadge
                    :label="selected.status"
                    :tone="selected.tone"
                /><StatusBadge
                    :label="`${selected.priority} priority`"
                    :tone="selected.priorityTone"
                />
            </div>
            <p class="mt-5 text-sm leading-7 text-subtle">
                {{ selected.description }}
            </p>
            <dl
                class="mt-5 grid gap-4 border-t border-line pt-5 text-sm sm:grid-cols-3"
            >
                <div>
                    <dt class="text-subtle">Order</dt>
                    <dd class="mt-1 font-medium">{{ selected.order }}</dd>
                </div>
                <div>
                    <dt class="text-subtle">Assigned to</dt>
                    <dd class="mt-1 font-medium">{{ selected.assignee }}</dd>
                </div>
                <div>
                    <dt class="text-subtle">Created</dt>
                    <dd class="mt-1 font-medium">{{ selected.date }}</dd>
                </div>
            </dl>
            <p
                v-if="
                    selected.status === 'Resolved' ||
                    selected.status === 'Closed'
                "
                class="mt-5 rounded-lg bg-success/10 p-4 text-sm text-success-ink"
            >
                {{
                    selected.resolution_notes ||
                    'This ticket has been marked as resolved.'
                }}
            </p>
        </section>
    </section>
</template>
