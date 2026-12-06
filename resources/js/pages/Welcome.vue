<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ChatPanel from '@/components/ChatPanel.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import SupportIcon from '@/components/SupportIcon.vue';
import TicketPanel from '@/components/TicketPanel.vue';
import { logout, workspace, mySupportTickets, supportTickets } from '@/routes';
import { show as evaluationPlayground } from '@/routes/evaluation-playground';
import type { Ticket, TicketPage, TicketFilters } from '@/types/tickets';

withDefaults(
    defineProps<{
        view: 'chat' | 'tickets' | 'team';
        chatMessages?: { role: 'user' | 'assistant'; content: string }[];
        tickets?: TicketPage;
        selectedTicket?: Ticket | null;
        filters?: TicketFilters;
    }>(),
    { selectedTicket: null },
);
const user = computed(() => usePage().props.auth.user);
const canUseEvaluationPlayground = computed(
    () => usePage().props.canUseEvaluationPlayground,
);
const role = computed(() =>
    user.value.role === 'student' ? 'student' : 'employee',
);
const initials = computed(() =>
    user.value.name
        .split(' ')
        .map((part) => part[0])
        .slice(0, 2)
        .join(''),
);
</script>

<template>
    <div class="min-h-screen bg-canvas text-ink">
        <Head title="Learning Support" />
        <a
            href="#main-content"
            class="sr-only z-50 rounded-lg bg-surface p-3 text-brand focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
            >Skip to content</a
        >
        <header class="border-b border-line bg-surface">
            <div
                class="mx-auto flex max-w-[1440px] flex-wrap items-center justify-between gap-4 px-5 py-4 sm:px-8 lg:px-10"
            >
                <div class="flex items-center gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-brand text-surface"
                        ><SupportIcon name="book" :size="22"
                    /></span>
                    <div>
                        <p class="text-base font-semibold tracking-tight">
                            Learnwell<span class="font-normal text-subtle">
                                / Support</span
                            >
                        </p>
                        <p class="mt-0.5 text-xs text-subtle">
                            Here for your next step.
                        </p>
                    </div>
                </div>
                <Link :href="logout()" as="button" class="button-secondary"
                    ><SupportIcon name="logout" :size="16" />Sign out</Link
                >
            </div>
        </header>
        <main
            id="main-content"
            class="mx-auto max-w-[1440px] px-5 py-8 sm:px-8 lg:px-10 lg:py-10"
        >
            <div
                class="grid gap-8 lg:grid-cols-[210px_minmax(0,1fr)] lg:gap-10"
            >
                <aside class="flex flex-col gap-6 lg:min-h-[740px]">
                    <div
                        class="flex items-center gap-3 rounded-xl border border-line bg-surface p-3"
                    >
                        <span
                            class="flex size-9 items-center justify-center rounded-full bg-brand/10 text-xs font-semibold text-brand"
                            >{{ initials }}</span
                        >
                        <div>
                            <p class="text-sm font-semibold">
                                {{ user.name }}
                            </p>
                            <p class="text-xs text-subtle">
                                {{
                                    role === 'employee'
                                        ? 'Support team'
                                        : 'Student workspace'
                                }}
                            </p>
                        </div>
                    </div>
                    <nav
                        aria-label="Workspace"
                        class="flex flex-wrap gap-2 lg:flex-col"
                    >
                        <p class="eyebrow mb-2 hidden px-3 lg:block">
                            Workspace
                        </p>
                        <Link
                            v-if="role === 'student'"
                            class="flex items-center gap-3 rounded-lg px-3 py-3 text-sm font-medium transition-colors"
                            :class="
                                view === 'chat'
                                    ? 'bg-brand/10 text-brand'
                                    : 'text-subtle hover:bg-muted hover:text-ink'
                            "
                            :aria-current="view === 'chat' ? 'page' : undefined"
                            :href="workspace()"
                        >
                            <SupportIcon name="chat" :size="19" />Agent
                            chat</Link
                        ><Link
                            v-if="role === 'student'"
                            class="flex items-center gap-3 rounded-lg px-3 py-3 text-sm font-medium transition-colors"
                            :class="
                                view === 'tickets'
                                    ? 'bg-brand/10 text-brand'
                                    : 'text-subtle hover:bg-muted hover:text-ink'
                            "
                            :aria-current="
                                view === 'tickets' ? 'page' : undefined
                            "
                            :href="mySupportTickets()"
                        >
                            <SupportIcon name="ticket" :size="19" />My support
                            tickets</Link
                        ><Link
                            v-if="role === 'employee'"
                            class="flex items-center gap-3 rounded-lg bg-brand/10 px-3 py-3 text-sm font-medium text-brand"
                            aria-current="page"
                            :href="supportTickets()"
                        >
                            <SupportIcon name="ticket" :size="19" />Team tickets
                        </Link>
                        <Link
                            v-if="canUseEvaluationPlayground"
                            :href="evaluationPlayground()"
                            class="flex items-center gap-3 rounded-lg px-3 py-3 text-sm font-medium text-subtle transition-colors hover:bg-muted hover:text-ink"
                        >
                            <SupportIcon name="spark" :size="19" />
                            Evaluation playground
                        </Link>
                    </nav>
                    <div
                        class="mt-auto hidden rounded-xl border border-line p-4 lg:block"
                    >
                        <SupportIcon name="shield" class="mb-3 text-brand" />
                        <p class="text-sm font-medium">Support, with care.</p>
                        <p class="mt-2 text-xs leading-5 text-subtle">
                            A dedicated space to get help and keep your learning
                            on track.
                        </p>
                    </div>
                </aside>
                <div class="min-w-0">
                    <div
                        class="mb-7 flex flex-wrap items-start justify-between gap-4"
                    >
                        <div>
                            <p class="eyebrow mb-2">
                                {{
                                    role === 'employee'
                                        ? 'Support workspace'
                                        : 'Student support'
                                }}
                            </p>
                            <h1 class="text-3xl font-semibold tracking-tight">
                                {{
                                    view === 'chat'
                                        ? 'A little help goes a long way.'
                                        : view === 'team'
                                          ? 'Let’s get things resolved.'
                                          : 'Your support, in one place.'
                                }}
                            </h1>
                            <p class="mt-3 text-sm leading-6 text-subtle">
                                {{
                                    view === 'chat'
                                        ? 'Questions about your learning? You’re in the right place.'
                                        : view === 'team'
                                          ? 'Review open requests and help students take their next step.'
                                          : 'Track your requests and see the latest updates from our team.'
                                }}
                            </p>
                        </div>
                        <StatusBadge label="Your workspace" tone="info" />
                    </div>
                    <div
                        v-if="view === 'chat'"
                        class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_240px]"
                    >
                        <ChatPanel
                            :name="user.name"
                            :initial-messages="chatMessages"
                        />
                        <aside class="space-y-5">
                            <section class="panel p-5">
                                <p class="eyebrow">How we can help</p>
                                <h2 class="mt-3 text-base font-semibold">
                                    Less friction.<br />More learning.
                                </h2>
                                <div class="mt-6 space-y-6">
                                    <div
                                        v-for="item in [
                                            {
                                                icon: 'book',
                                                title: 'Course access',
                                                text: 'Find your way back to learning.',
                                            },
                                            {
                                                icon: 'check',
                                                title: 'Orders & payments',
                                                text: 'Make sense of your purchases.',
                                            },
                                            {
                                                icon: 'ticket',
                                                title: 'A human touch',
                                                text: 'Follow up with our support team.',
                                            },
                                        ]"
                                        :key="item.title"
                                        class="flex gap-3"
                                    >
                                        <SupportIcon
                                            :name="item.icon"
                                            :size="18"
                                            class="mt-0.5 text-brand"
                                        />
                                        <div>
                                            <h3 class="text-sm font-medium">
                                                {{ item.title }}
                                            </h3>
                                            <p
                                                class="mt-1 text-xs leading-5 text-subtle"
                                            >
                                                {{ item.text }}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </section>
                            <section
                                class="rounded-xl border border-brand/15 bg-brand/5 p-5"
                            >
                                <p class="text-sm font-medium">
                                    Already have a ticket?
                                </p>
                                <p class="mt-2 text-xs leading-5 text-subtle">
                                    Your latest support updates are just a click
                                    away.
                                </p>
                                <Link
                                    class="mt-4 flex items-center gap-2 text-xs font-semibold text-brand hover:text-brand-hover"
                                    :href="mySupportTickets()"
                                >
                                    View my tickets
                                    <SupportIcon name="arrow" :size="15" />
                                </Link>
                            </section>
                        </aside>
                    </div>
                    <TicketPanel
                        v-else
                        :tickets="tickets!"
                        :filters="filters!"
                        :selected-ticket="selectedTicket"
                        :employee="role === 'employee'"
                    />
                    <footer
                        class="mt-7 flex flex-wrap justify-between gap-2 text-xs text-subtle"
                    >
                        <p>Learnwell Support · A better learning experience.</p>
                        <p>Student support workspace</p>
                    </footer>
                </div>
            </div>
        </main>
    </div>
</template>
