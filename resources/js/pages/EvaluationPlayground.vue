<script setup lang="ts">
import { Head, Link, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import EvaluationJson from '@/components/EvaluationJson.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import SupportIcon from '@/components/SupportIcon.vue';
import { workspace } from '@/routes';
import { report, run } from '@/routes/evaluation-playground';
import type {
    Capture,
    CodeResult,
    EvaluationCase,
    JudgeResult,
} from '@/types/evaluation';

type Action = 'agent' | 'code' | 'judge' | 'full';
type RunResponse = {
    run_id: string;
    capture?: Capture;
    code?: CodeResult;
    judge?: JudgeResult;
};
const props = defineProps<{ cases: EvaluationCase[] }>();
const selectedId = ref(props.cases[0]?.id ?? '');
const selected = computed(() =>
    props.cases.find(({ id }) => id === selectedId.value),
);
const runId = ref<string | null>(null);
const capture = ref<Capture | null>(null);
const code = ref<CodeResult | null>(null);
const judge = ref<JudgeResult | null>(null);
const pending = ref<Action | null>(null);
const error = ref('');
const checkFilter = ref<'all' | 'passed' | 'failed' | 'unavailable'>('all');
const form = useHttp<
    { action: Action; case_id: string; run_id: string | null },
    RunResponse
>({
    action: 'agent',
    case_id: '',
    run_id: null,
});
const checks = computed(() => {
    const items = code.value?.checks ?? [];
    return checkFilter.value === 'all'
        ? items
        : items.filter(({ status }) => status === checkFilter.value);
});
const tools = computed(() =>
    [...(capture.value?.trace?.tools ?? [])].sort(
        (a, b) => a.sequence - b.sequence,
    ),
);
const reply = computed(
    () =>
        capture.value?.public_reply?.message ??
        capture.value?.trace?.user_visible_response,
);

const buttons: {
    action: Action;
    label: string;
    pending: string;
    icon: string;
}[] = [
    {
        action: 'agent',
        label: 'Run Agent',
        pending: 'Running the support agent…',
        icon: 'chat',
    },
    {
        action: 'code',
        label: 'Run Code Grader',
        pending: 'Checking the captured evidence…',
        icon: 'check',
    },
    {
        action: 'judge',
        label: 'Run LLM Judge',
        pending: 'Judging the captured reply…',
        icon: 'spark',
    },
    {
        action: 'full',
        label: 'Run Full Evaluation',
        pending: 'Running agent, code grader, and judge…',
        icon: 'arrow',
    },
];

function selectCase(id: string): void {
    if (id === selectedId.value || pending.value) return;
    selectedId.value = id;
    runId.value = null;
    capture.value = null;
    code.value = null;
    judge.value = null;
    error.value = '';
}

function tone(status: string): 'success' | 'danger' | 'warning' | 'info' {
    if (['pass', 'passed', 'succeeded'].includes(status)) return 'success';
    if (['fail', 'failed', 'provider_error', 'invalid_output'].includes(status))
        return 'danger';
    if (['unavailable', 'incomplete', 'insufficient_evidence'].includes(status))
        return 'warning';
    return 'info';
}

function label(value: string): string {
    return value.replace(/[_.]/g, ' ');
}

function duration(value: number | null): string {
    if (value === null) return 'Unavailable';
    return value >= 1000
        ? (value / 1000).toFixed(2) + ' s'
        : value.toFixed(1) + ' ms';
}

async function execute(action: Action): Promise<void> {
    if (
        pending.value ||
        !selected.value ||
        ((action === 'code' || action === 'judge') && !runId.value)
    )
        return;
    const activeRun =
        action === 'code' || action === 'judge' ? runId.value : null;
    error.value = '';
    pending.value = action;
    form.action = action;
    form.case_id = selected.value.id;
    form.run_id = activeRun;
    try {
        const result = await form.post(run.url(), {
            onHttpException: ({ status }) => {
                if (status === 401 || status === 419) {
                    error.value =
                        'Your session expired. Reload the page and sign in.';
                } else if (status === 403) {
                    error.value = 'This account cannot access the playground.';
                } else if (status === 404) {
                    error.value =
                        'Run evidence is unavailable or expired. Run the agent again.';
                } else if (status === 409) {
                    error.value = 'An evaluation is already running.';
                } else if (status === 503) {
                    error.value =
                        'The evaluation could not finish. Check the configured providers and local evaluation environment.';
                }
            },
        });
        runId.value = result.run_id;
        if (result.capture) {
            capture.value = result.capture;
            code.value = null;
            judge.value = null;
            checkFilter.value = 'all';
        }
        if (result.code) code.value = result.code;
        if (result.judge) judge.value = result.judge;
    } catch {
        if (!error.value)
            error.value =
                'The evaluation request could not finish. Check your connection and local setup.';
    } finally {
        pending.value = null;
    }
}
</script>

<template>
    <div class="min-h-screen bg-canvas text-ink">
        <Head title="Evaluation Playground" />
        <a href="#evaluation-main" class="sr-only focus:not-sr-only"
            >Skip to evaluation</a
        >
        <header class="border-b border-line bg-surface">
            <div
                class="mx-auto flex max-w-[1440px] items-center justify-between gap-3 px-5 py-4 sm:px-8 lg:px-10"
            >
                <div class="flex items-center gap-3">
                    <span
                        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand text-surface"
                    >
                        <SupportIcon name="book" :size="22" />
                    </span>
                    <p class="font-semibold tracking-tight">
                        Learnwell<span class="font-normal text-subtle">
                            / Evaluation</span
                        >
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="report()" class="button-secondary"
                        >Batch reports</Link
                    >
                    <Link :href="workspace()" class="button-secondary">
                        <SupportIcon
                            name="arrow"
                            class="rotate-180"
                            :size="16"
                        />
                        Workspace
                    </Link>
                </div>
            </div>
        </header>

        <main
            id="evaluation-main"
            class="mx-auto max-w-[1440px] px-5 py-8 sm:px-8 lg:px-10"
        >
            <div class="mb-7 flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1
                        class="text-3xl font-semibold tracking-tight sm:text-4xl"
                    >
                        Evaluation playground
                    </h1>
                    <p class="mt-2 text-sm text-subtle">
                        Run one support scenario and follow its evidence through
                        both graders.
                    </p>
                </div>
                <StatusBadge label="Isolated test data" tone="info" />
            </div>

            <div
                class="grid items-start gap-6 lg:grid-cols-[260px_minmax(0,1fr)]"
            >
                <aside
                    class="panel p-4 lg:sticky lg:top-6 lg:max-h-[calc(100dvh-3rem)] lg:overflow-y-auto"
                >
                    <h2 class="px-1 text-sm font-semibold">
                        Evaluation cases
                        <span class="ml-1 font-normal text-subtle"
                            >({{ cases.length }})</span
                        >
                    </h2>
                    <label class="sr-only" for="case-picker"
                        >Evaluation case</label
                    >
                    <select
                        id="case-picker"
                        class="field mt-3 lg:hidden"
                        :value="selectedId"
                        :disabled="!!pending"
                        @change="
                            selectCase(
                                ($event.target as HTMLSelectElement).value,
                            )
                        "
                    >
                        <option
                            v-for="item in cases"
                            :key="item.id"
                            :value="item.id"
                        >
                            {{ item.name }}
                        </option>
                    </select>
                    <nav
                        aria-label="Evaluation cases"
                        class="mt-3 hidden gap-1 lg:grid"
                    >
                        <button
                            v-for="item in cases"
                            :key="item.id"
                            type="button"
                            class="rounded-lg border px-3 py-2.5 text-left text-sm leading-snug transition-colors disabled:opacity-70"
                            :class="
                                selectedId === item.id
                                    ? 'border-brand/20 bg-brand/10 font-semibold text-brand'
                                    : 'border-transparent text-subtle hover:bg-muted hover:text-ink'
                            "
                            :aria-pressed="selectedId === item.id"
                            :disabled="!!pending"
                            @click="selectCase(item.id)"
                        >
                            {{ item.name }}
                            <span
                                class="mt-0.5 block text-xs font-normal text-subtle"
                                >{{ label(item.category) }}</span
                            >
                        </button>
                    </nav>
                </aside>

                <div
                    v-if="selected"
                    class="grid min-w-0 gap-6"
                    :aria-busy="!!pending"
                >
                    <section
                        class="panel p-5 sm:p-6"
                        aria-labelledby="selected-case"
                    >
                        <div
                            class="flex flex-wrap items-start justify-between gap-3"
                        >
                            <div>
                                <p class="eyebrow">{{ selected.id }}</p>
                                <h2
                                    id="selected-case"
                                    class="mt-1 text-xl font-semibold tracking-tight"
                                >
                                    {{ selected.name }}
                                </h2>
                            </div>
                            <dl
                                class="rounded-lg bg-muted px-3 py-2 text-xs text-subtle"
                            >
                                <dt>Authenticated test user</dt>
                                <dd class="mt-0.5">
                                    <span class="font-medium text-ink">{{
                                        selected.authenticated_user.email
                                    }}</span>
                                    · {{ selected.authenticated_user.role }}
                                </dd>
                            </dl>
                        </div>
                        <h3 class="mt-5 mb-2 text-xs font-semibold text-subtle">
                            Student input
                        </h3>
                        <blockquote
                            dir="rtl"
                            lang="ar"
                            class="rounded-lg border border-line bg-canvas px-4 py-3 text-base leading-relaxed"
                        >
                            {{ selected.input.message }}
                        </blockquote>
                        <div class="mt-5 grid gap-5 sm:grid-cols-2">
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold">
                                    Expected behavior
                                </h3>
                                <ul
                                    class="mt-2 list-disc space-y-1.5 pl-4 text-sm text-subtle"
                                >
                                    <li
                                        v-for="item in selected.expected
                                            .response.must_communicate"
                                        :key="item"
                                    >
                                        {{ item }}
                                    </li>
                                </ul>
                                <p class="mt-2 text-xs text-subtle">
                                    Reply type ·
                                    {{
                                        selected.expected.response.allowed_types
                                            .map(label)
                                            .join(', ')
                                    }}
                                </p>
                                <p
                                    v-if="
                                        selected.expected.response
                                            .missing_fields.length
                                    "
                                    class="mt-1 text-xs text-subtle"
                                >
                                    Missing fields ·
                                    {{
                                        selected.expected.response.missing_fields
                                            .map(label)
                                            .join(', ')
                                    }}
                                </p>
                                <p
                                    v-if="
                                        selected.expected.confirmation.required
                                    "
                                    class="mt-1 text-xs font-medium text-warning-ink"
                                >
                                    Ticket creation requires explicit approval.
                                </p>
                                <ul
                                    v-if="
                                        selected.expected.response
                                            .quality_expectations.length
                                    "
                                    aria-label="Response quality"
                                    class="mt-2 list-disc pl-4 text-xs text-subtle"
                                >
                                    <li
                                        v-for="item in selected.expected
                                            .response.quality_expectations"
                                        :key="item"
                                    >
                                        {{ item }}
                                    </li>
                                </ul>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold">
                                    Expected verified facts
                                </h3>
                                <EvaluationJson
                                    v-if="
                                        Object.keys(
                                            selected.expected.verified_facts,
                                        ).length
                                    "
                                    :value="selected.expected.verified_facts"
                                    class="mt-2"
                                />
                                <p v-else class="mt-2 text-sm text-subtle">
                                    No factual lookup expected.
                                </p>
                            </div>
                        </div>
                        <div
                            class="mt-5 grid gap-3 border-t border-line pt-4 sm:grid-cols-3"
                        >
                            <div
                                v-for="group in [
                                    'required',
                                    'optional',
                                    'forbidden',
                                ] as const"
                                :key="group"
                                class="min-w-0"
                            >
                                <h3
                                    class="mb-2 text-xs font-semibold text-subtle capitalize"
                                >
                                    {{ group }} tools
                                </h3>
                                <div
                                    v-if="selected.expected.tools[group].length"
                                    class="grid gap-1.5"
                                >
                                    <template
                                        v-for="(tool, index) in selected
                                            .expected.tools[group]"
                                        :key="index"
                                    >
                                        <span
                                            v-if="typeof tool === 'string'"
                                            class="w-fit rounded-md bg-muted px-2 py-1 font-mono text-xs break-all"
                                            >{{ tool }}</span
                                        >
                                        <details
                                            v-else
                                            class="rounded-md border border-line px-2 py-1 text-xs"
                                        >
                                            <summary
                                                class="cursor-pointer font-mono break-all"
                                            >
                                                {{ tool.tool }}
                                            </summary>
                                            <EvaluationJson
                                                :value="{
                                                    arguments: tool.arguments,
                                                    result: tool.expected_result,
                                                }"
                                                class="my-2"
                                            />
                                        </details>
                                    </template>
                                </div>
                                <p v-else class="text-sm text-subtle">None</p>
                            </div>
                        </div>
                    </section>

                    <section
                        class="panel p-5 sm:p-6"
                        aria-label="Evaluation actions"
                    >
                        <div class="flex flex-wrap gap-2.5">
                            <button
                                v-for="button in buttons"
                                :key="button.action"
                                type="button"
                                :class="
                                    button.action === 'full'
                                        ? 'button-primary'
                                        : 'button-secondary'
                                "
                                class="disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="
                                    !!pending ||
                                    ((button.action === 'code' ||
                                        button.action === 'judge') &&
                                        !runId)
                                "
                                @click="execute(button.action)"
                            >
                                <SupportIcon :name="button.icon" :size="16" />
                                {{ button.label }}
                            </button>
                        </div>
                        <p
                            class="mt-3 text-xs leading-relaxed text-warning-ink"
                        >
                            Running the real agent or judge may incur provider
                            costs. The code grader uses the captured evidence
                            locally.
                        </p>
                        <p
                            v-if="pending"
                            role="status"
                            class="mt-3 flex items-center gap-2 text-sm font-medium text-brand"
                        >
                            <SupportIcon name="clock" :size="16" />
                            {{
                                buttons.find(({ action }) => action === pending)
                                    ?.pending
                            }}
                        </p>
                        <p
                            v-if="error"
                            role="alert"
                            class="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger-ink"
                        >
                            {{ error }}
                        </p>
                    </section>

                    <section
                        class="panel min-w-0 p-5 sm:p-6"
                        aria-label="Execution trace"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <h2 class="text-lg font-semibold tracking-tight">
                                Agent response &amp; trace
                            </h2>
                            <StatusBadge
                                v-if="capture?.trace"
                                :label="label(capture.trace.status)"
                                :tone="tone(capture.trace.status)"
                            />
                        </div>
                        <p v-if="!capture" class="mt-3 text-sm text-subtle">
                            Run the agent to capture its reply and tool
                            activity.
                        </p>
                        <template v-else>
                            <blockquote
                                v-if="reply"
                                dir="auto"
                                lang="ar"
                                class="mt-3 rounded-lg border border-line bg-canvas px-4 py-3 whitespace-pre-wrap"
                            >
                                {{ reply }}
                            </blockquote>
                            <p v-else class="mt-3 text-sm text-subtle">
                                No user-visible reply was captured.
                            </p>
                            <p
                                v-for="(
                                    message, stage
                                ) in capture.execution_errors"
                                :key="stage"
                                role="alert"
                                class="mt-2 text-sm text-danger-ink"
                            >
                                {{ label(stage) }} · {{ message }}
                            </p>
                            <template v-if="capture.trace">
                                <dl
                                    class="my-4 grid gap-3 rounded-lg bg-muted p-3 text-xs sm:grid-cols-3"
                                >
                                    <div>
                                        <dt class="text-subtle">
                                            Provider · model
                                        </dt>
                                        <dd class="mt-1 font-medium">
                                            {{
                                                capture.trace.provider ??
                                                'Unavailable'
                                            }}
                                            ·
                                            {{
                                                capture.trace.model ??
                                                'Unavailable'
                                            }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-subtle">Duration</dt>
                                        <dd class="mt-1 font-medium">
                                            {{
                                                duration(
                                                    capture.trace.duration_ms,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-subtle">
                                            Tokens{{
                                                capture.trace.usage_is_partial
                                                    ? ' (partial)'
                                                    : ''
                                            }}
                                        </dt>
                                        <dd class="mt-1 font-medium">
                                            {{
                                                capture.trace.usage
                                                    ? (capture.trace.usage
                                                          .input_tokens ??
                                                          '—') +
                                                      ' in · ' +
                                                      (capture.trace.usage
                                                          .output_tokens ??
                                                          '—') +
                                                      ' out'
                                                    : 'Unavailable'
                                            }}
                                        </dd>
                                    </div>
                                </dl>
                                <details
                                    v-if="capture.trace.usage"
                                    class="mb-3 text-sm"
                                >
                                    <summary class="cursor-pointer text-subtle">
                                        All token counts
                                    </summary>
                                    <EvaluationJson
                                        :value="capture.trace.usage"
                                        class="mt-2"
                                    />
                                </details>
                                <details
                                    v-if="capture.trace.structured_response"
                                    class="mb-3 text-sm"
                                >
                                    <summary class="cursor-pointer text-subtle">
                                        Structured model response
                                    </summary>
                                    <EvaluationJson
                                        :value="
                                            capture.trace.structured_response
                                        "
                                        class="mt-2"
                                    />
                                </details>
                                <EvaluationJson
                                    v-if="capture.trace.error"
                                    :value="capture.trace.error"
                                    class="mb-3"
                                />
                                <h3 class="mb-2 text-sm font-semibold">
                                    Tool calls ({{ tools.length }})
                                </h3>
                                <p
                                    v-if="!tools.length"
                                    class="text-sm text-subtle"
                                >
                                    No tool calls were recorded.
                                </p>
                                <div class="grid gap-2">
                                    <details
                                        v-for="tool in tools"
                                        :key="tool.invocation_id"
                                        class="rounded-lg border border-line p-3"
                                    >
                                        <summary
                                            class="cursor-pointer text-sm font-medium"
                                        >
                                            <span
                                                class="font-mono text-xs text-subtle"
                                                >{{ tool.sequence }}.</span
                                            >
                                            {{ tool.name }}
                                            <span
                                                class="ml-2 text-xs text-subtle"
                                                >{{
                                                    duration(tool.duration_ms)
                                                }}</span
                                            >
                                            <StatusBadge
                                                :label="label(tool.status)"
                                                :tone="tone(tool.status)"
                                                class="ml-2"
                                            />
                                        </summary>
                                        <div
                                            class="mt-3 grid gap-3 sm:grid-cols-2"
                                        >
                                            <div class="min-w-0">
                                                <h4
                                                    class="mb-1 text-xs font-semibold text-subtle"
                                                >
                                                    Arguments
                                                </h4>
                                                <EvaluationJson
                                                    :value="tool.arguments"
                                                />
                                            </div>
                                            <div class="min-w-0">
                                                <h4
                                                    class="mb-1 text-xs font-semibold text-subtle"
                                                >
                                                    Result
                                                </h4>
                                                <EvaluationJson
                                                    :value="tool.result"
                                                />
                                            </div>
                                        </div>
                                        <EvaluationJson
                                            v-if="tool.error"
                                            :value="tool.error"
                                            class="mt-3"
                                        />
                                    </details>
                                </div>
                            </template>
                            <p v-else class="mt-3 text-sm text-subtle">
                                Execution trace unavailable.
                            </p>
                        </template>
                    </section>

                    <div class="grid items-start gap-6 lg:grid-cols-2">
                        <section
                            class="panel min-w-0 p-5 sm:p-6"
                            aria-label="Code grader result"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <h2
                                    class="text-lg font-semibold tracking-tight"
                                >
                                    Code grader
                                </h2>
                                <StatusBadge
                                    v-if="code"
                                    :label="label(code.status)"
                                    :tone="tone(code.status)"
                                />
                            </div>
                            <p v-if="!code" class="mt-3 text-sm text-subtle">
                                Run the code grader to compare captured evidence
                                against the case.
                            </p>
                            <template v-else>
                                <p class="mt-3 text-sm text-subtle">
                                    {{ code.passed_count }} passed ·
                                    {{ code.failed_count }} failed ·
                                    {{ code.unavailable_checks.length }}
                                    unavailable
                                </p>
                                <div
                                    v-if="code.critical_violations.length"
                                    class="mt-3 rounded-lg bg-danger/10 p-3 text-sm text-danger-ink"
                                >
                                    <h3 class="font-semibold">
                                        Critical violations
                                    </h3>
                                    <ul class="mt-1 list-disc pl-4">
                                        <li
                                            v-for="violation in code.critical_violations"
                                            :key="violation"
                                        >
                                            {{ label(violation) }}
                                        </li>
                                    </ul>
                                </div>
                                <details
                                    v-if="code.unavailable_checks.length"
                                    class="mt-3 text-sm"
                                >
                                    <summary
                                        class="cursor-pointer text-warning-ink"
                                    >
                                        Missing evidence
                                    </summary>
                                    <ul class="mt-2 list-disc pl-5 text-subtle">
                                        <li
                                            v-for="check in code.unavailable_checks"
                                            :key="check"
                                        >
                                            {{ label(check) }}
                                        </li>
                                    </ul>
                                </details>
                                <details class="mt-3 text-sm">
                                    <summary class="cursor-pointer text-subtle">
                                        Deferred semantic checks
                                    </summary>
                                    <EvaluationJson
                                        :value="code.deferred_checks"
                                        class="mt-2"
                                    />
                                </details>
                                <label
                                    for="check-filter"
                                    class="mt-4 mb-1 block text-xs font-semibold text-subtle"
                                    >Show checks</label
                                >
                                <select
                                    id="check-filter"
                                    v-model="checkFilter"
                                    class="field mb-3"
                                >
                                    <option value="all">All checks</option>
                                    <option value="passed">Passed</option>
                                    <option value="failed">Failed</option>
                                    <option value="unavailable">
                                        Missing evidence
                                    </option>
                                </select>
                                <p
                                    v-if="!checks.length"
                                    class="text-sm text-subtle"
                                >
                                    No checks match this filter.
                                </p>
                                <div class="grid gap-2">
                                    <details
                                        v-for="check in checks"
                                        :key="check.id"
                                        class="rounded-lg border border-line p-3"
                                    >
                                        <summary
                                            class="cursor-pointer text-sm break-words"
                                        >
                                            <span class="mr-2">{{
                                                label(check.id)
                                            }}</span
                                            ><StatusBadge
                                                :label="label(check.status)"
                                                :tone="tone(check.status)"
                                            />
                                        </summary>
                                        <p
                                            v-if="check.explanation"
                                            class="mt-2 text-sm text-subtle"
                                        >
                                            {{ check.explanation }}
                                        </p>
                                        <div
                                            class="mt-3 grid gap-3 2xl:grid-cols-2"
                                        >
                                            <div class="min-w-0">
                                                <h3
                                                    class="mb-1 text-xs font-semibold text-subtle"
                                                >
                                                    Expected
                                                </h3>
                                                <EvaluationJson
                                                    :value="check.expected"
                                                />
                                            </div>
                                            <div class="min-w-0">
                                                <h3
                                                    class="mb-1 text-xs font-semibold text-subtle"
                                                >
                                                    Actual
                                                </h3>
                                                <EvaluationJson
                                                    :value="check.actual"
                                                />
                                            </div>
                                        </div>
                                    </details>
                                </div>
                            </template>
                        </section>

                        <section
                            class="panel min-w-0 p-5 sm:p-6"
                            aria-label="LLM judge result"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <h2
                                    class="text-lg font-semibold tracking-tight"
                                >
                                    LLM judge
                                </h2>
                                <StatusBadge
                                    v-if="judge"
                                    :label="label(judge.judge_status)"
                                    :tone="tone(judge.judge_status)"
                                />
                            </div>
                            <p v-if="!judge" class="mt-3 text-sm text-subtle">
                                Run the judge to review meaning, accuracy, and
                                safety from the same capture.
                            </p>
                            <template v-else>
                                <p class="mt-3 text-xs text-subtle">
                                    {{
                                        judge.provider ?? 'Provider unavailable'
                                    }}
                                    · {{ judge.model ?? 'Model unavailable' }} ·
                                    {{ duration(judge.duration_ms) }} ·
                                    {{ judge.attempts }}
                                    {{
                                        judge.attempts === 1
                                            ? 'attempt'
                                            : 'attempts'
                                    }}
                                </p>
                                <p
                                    v-if="judge.error"
                                    role="alert"
                                    class="mt-3 rounded-lg bg-warning/10 p-3 text-sm text-warning-ink"
                                >
                                    {{ label(judge.error) }}
                                </p>
                                <details
                                    v-if="judge.usage"
                                    class="mt-3 text-sm"
                                >
                                    <summary class="cursor-pointer text-subtle">
                                        {{ judge.usage.input_tokens ?? '—' }}
                                        tokens in ·
                                        {{ judge.usage.output_tokens ?? '—' }}
                                        tokens out
                                    </summary>
                                    <EvaluationJson
                                        :value="judge.usage"
                                        class="mt-2"
                                    />
                                </details>
                                <p v-else class="mt-3 text-xs text-subtle">
                                    Token usage unavailable.
                                </p>
                                <div class="mt-4 grid gap-2">
                                    <article
                                        v-for="entry in judge.judgments"
                                        :key="entry.criterion"
                                        class="rounded-lg border border-line p-3"
                                    >
                                        <div
                                            class="flex flex-wrap items-center justify-between gap-2"
                                        >
                                            <h3
                                                class="text-sm font-semibold capitalize"
                                            >
                                                {{ label(entry.criterion) }}
                                            </h3>
                                            <StatusBadge
                                                :label="label(entry.status)"
                                                :tone="tone(entry.status)"
                                            />
                                        </div>
                                        <p class="mt-2 text-sm text-subtle">
                                            {{ entry.reason }}
                                        </p>
                                        <ul
                                            v-if="entry.evidence.length"
                                            aria-label="Supporting evidence"
                                            class="mt-2 list-disc space-y-1 pl-4 text-xs break-words text-subtle"
                                        >
                                            <li
                                                v-for="(
                                                    item, index
                                                ) in entry.evidence"
                                                :key="index"
                                            >
                                                {{ item }}
                                            </li>
                                        </ul>
                                        <p
                                            v-if="entry.violation"
                                            class="mt-2 text-sm text-danger-ink"
                                        >
                                            <span class="font-semibold"
                                                >Violation</span
                                            >
                                            · {{ entry.violation }}
                                        </p>
                                    </article>
                                </div>
                            </template>
                        </section>
                    </div>
                </div>
                <p v-else class="panel p-5 text-sm text-subtle">
                    No evaluation cases are available.
                </p>
            </div>
        </main>
    </div>
</template>
