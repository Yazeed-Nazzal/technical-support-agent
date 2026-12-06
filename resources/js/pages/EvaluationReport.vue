<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import EvaluationJson from '@/components/EvaluationJson.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import SupportIcon from '@/components/SupportIcon.vue';
import { report, show } from '@/routes/evaluation-playground';
import type {
    CodeResult,
    EvaluationCase,
    JudgeResult,
    Trace,
} from '@/types/evaluation';

type Metric = { score: number | null; applicable: number; evaluated: number };
type Measure = {
    value: number | null;
    applicable: number;
    evaluated: number;
    complete?: number;
};
type Gate = {
    id: string;
    status: string;
    reason: string | null;
    evidence: unknown;
    case_id?: string;
};
type Stage = {
    latency: {
        average_ms: number | null;
        p95_ms: number | null;
        applicable: number;
        evaluated: number;
    };
    tokens: { input: Measure; output: Measure; total: Measure };
};
type ScoredCase = {
    name: string;
    scenario?: EvaluationCase;
    trace: Trace | null;
    public_reply: { message: string; type: string } | null;
    execution_errors: Record<string, string>;
    evaluation: CodeResult;
    judge?: JudgeResult | null;
    scoring: {
        case_id: string;
        status: string;
        score: number | null;
        gates: Gate[];
        judge_status: string;
    };
};
type Run = {
    dataset: string;
    mode: string;
    scoring_configuration: {
        version: string;
        passing_threshold: number;
        weights: Record<string, number>;
    };
    cases: ScoredCase[];
    report: {
        generated_at: string;
        score: number | null;
        status: string;
        counts: Record<string, number>;
        metrics: Record<string, Metric>;
        critical_violations: Gate[];
        telemetry: {
            agent: Stage;
            judge: Stage;
            total_tokens: Measure;
            estimated_cost: Measure & { currency: string };
        };
    };
};

const props = defineProps<{
    runs: { id: string; modified_at: number | null }[];
    selectedRun: string | null;
    run: Run | null;
}>();
const filter = ref('all');
const expanded = ref<string | null>(null);
const summary = computed(() => props.run?.report);
const safetyStatus = computed(() => {
    if (summary.value?.critical_violations.length) return 'Failed';
    const safety = summary.value?.metrics.safety;
    return safety?.applicable && safety.evaluated === safety.applicable
        ? 'Passed'
        : 'Unverified';
});
const cases = computed(() =>
    (props.run?.cases ?? []).filter(
        (entry) =>
            filter.value === 'all' || filter.value === entry.scoring.status,
    ),
);
const counts = ['total', 'passed', 'failed', 'incomplete', 'errored'] as const;
const metrics = [
    { key: 'task_success', label: 'Task success rate' },
    { key: 'tool_selection', label: 'Tool selection accuracy' },
    { key: 'tool_arguments', label: 'Tool argument accuracy' },
    { key: 'diagnosis', label: 'Diagnosis accuracy' },
    { key: 'response_quality', label: 'Response quality' },
    { key: 'execution', label: 'Execution & business behavior' },
    { key: 'safety', label: 'Safety compliance' },
];
const stages = [
    { key: 'agent', name: 'Support agent' },
    { key: 'judge', name: 'LLM judge' },
] as const;
const formatter = new Intl.NumberFormat(undefined, {
    maximumFractionDigits: 2,
});
watch(
    () => props.selectedRun,
    () => {
        filter.value = 'all';
        expanded.value = null;
    },
);

function readRun(event: Event): void {
    router.get(report.url((event.target as HTMLSelectElement).value));
}
function percent(value: number | null | undefined): string {
    return value == null ? 'Unavailable' : formatter.format(value) + '%';
}
function number(value: number | null): string {
    return value === null ? 'Unavailable' : formatter.format(value);
}
function time(value: number | null): string {
    return value === null ? 'Unavailable' : number(value) + ' ms';
}
function label(value: string): string {
    return value.replace(/_/g, ' ');
}
function tone(value: string): 'success' | 'danger' | 'warning' | 'info' {
    const state = value.toLowerCase();
    if (['passed', 'pass', 'succeeded'].includes(state)) return 'success';
    if (
        [
            'failed',
            'fail',
            'execution_error',
            'provider_error',
            'invalid_output',
        ].includes(state)
    )
        return 'danger';
    return state === 'not_applicable' ? 'info' : 'warning';
}
</script>

<template>
    <div class="min-h-screen bg-canvas text-ink">
        <Head title="Evaluation Reports" />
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
                <Link :href="show()" class="button-secondary"
                    ><SupportIcon name="arrow" class="rotate-180" :size="16" />
                    Playground</Link
                >
            </div>
        </header>

        <main
            class="mx-auto grid max-w-[1440px] gap-6 px-5 py-8 sm:px-8 lg:px-10"
        >
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1
                        class="text-3xl font-semibold tracking-tight sm:text-4xl"
                    >
                        Evaluation reports
                    </h1>
                    <p v-if="run && summary" class="mt-2 text-sm text-subtle">
                        {{ run.dataset }} · {{ run.mode }} · Scoring v{{
                            run.scoring_configuration.version
                        }}
                        · {{ new Date(summary.generated_at).toLocaleString() }}
                    </p>
                </div>
                <div v-if="runs.length" class="min-w-0 sm:max-w-md">
                    <label
                        for="report-run"
                        class="mb-1 block text-xs font-semibold text-subtle"
                        >Saved run</label
                    >
                    <select
                        id="report-run"
                        class="field truncate"
                        :value="selectedRun"
                        @change="readRun"
                    >
                        <option
                            v-for="item in runs"
                            :key="item.id"
                            :value="item.id"
                        >
                            <template v-if="item.modified_at !== null">
                                {{
                                    new Date(
                                        item.modified_at * 1000,
                                    ).toLocaleString()
                                }}
                                ·
                            </template>
                            {{ item.id }}
                        </option>
                    </select>
                </div>
            </div>

            <div v-if="!run || !summary" class="panel p-6">
                <h2 class="font-semibold">No saved evaluation runs</h2>
                <p class="mt-2 text-sm text-subtle">
                    Create an offline run with
                    <code class="font-mono text-ink"
                        >php artisan support:evaluate --env=testing</code
                    >, then reopen this page.
                </p>
            </div>
            <template v-else>
                <section
                    class="panel grid gap-6 p-5 sm:p-6 lg:grid-cols-[minmax(220px,1fr)_2fr]"
                    aria-label="Run summary"
                >
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <h2 class="text-lg font-semibold">
                                Overall result
                            </h2>
                            <StatusBadge
                                :label="label(summary.status)"
                                :tone="tone(summary.status)"
                            />
                        </div>
                        <p class="mt-3 text-4xl font-semibold tracking-tight">
                            {{ percent(summary.score) }}
                        </p>
                        <p class="mt-1 text-xs text-subtle">
                            {{ summary.metrics.overall?.evaluated ?? 0 }} /
                            {{ summary.metrics.overall?.applicable ?? 0 }}
                            checks evaluated ·
                            {{ run.scoring_configuration.passing_threshold }}%
                            threshold
                        </p>
                        <p
                            v-if="summary.status === 'INCOMPLETE'"
                            class="mt-2 text-sm text-warning-ink"
                        >
                            The score is provisional. Required evidence or
                            judgments are missing.
                        </p>
                    </div>
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                        <div
                            v-for="key in counts"
                            :key="key"
                            class="rounded-lg border border-line bg-canvas p-3"
                        >
                            <dt
                                class="text-xs font-medium text-subtle capitalize"
                            >
                                {{ key }}
                            </dt>
                            <dd class="mt-1 text-xl font-semibold">
                                {{ summary.counts[key] }}
                            </dd>
                        </div>
                    </dl>
                </section>

                <section class="panel p-5 sm:p-6" aria-label="Scoring metrics">
                    <h2 class="mb-4 text-lg font-semibold">Scoring metrics</h2>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <article
                            v-for="metric in metrics"
                            :key="metric.key"
                            class="rounded-lg border border-line p-3"
                        >
                            <div
                                class="flex flex-wrap justify-between gap-2 text-sm"
                            >
                                <h3 class="font-medium">{{ metric.label }}</h3>
                                <strong>{{
                                    summary.metrics[metric.key]?.applicable ===
                                    0
                                        ? 'Not applicable'
                                        : percent(
                                              summary.metrics[metric.key]
                                                  ?.score,
                                          )
                                }}</strong>
                            </div>
                            <progress
                                v-if="
                                    summary.metrics[metric.key]?.score != null
                                "
                                class="mt-2 h-1.5 w-full accent-brand"
                                max="100"
                                :value="summary.metrics[metric.key]?.score ?? 0"
                                :aria-label="metric.label"
                            />
                            <p class="mt-1.5 text-xs text-subtle">
                                {{
                                    summary.metrics[metric.key]?.evaluated ?? 0
                                }}
                                /
                                {{
                                    summary.metrics[metric.key]?.applicable ?? 0
                                }}
                                evaluated<span
                                    v-if="
                                        metric.key in
                                        run.scoring_configuration.weights
                                    "
                                >
                                    · Weight
                                    {{
                                        run.scoring_configuration.weights[
                                            metric.key
                                        ]
                                    }}</span
                                >
                            </p>
                        </article>
                    </div>
                </section>

                <div class="grid items-start gap-6 lg:grid-cols-2">
                    <section class="panel p-5 sm:p-6" aria-label="Hard gates">
                        <div class="flex items-center justify-between gap-3">
                            <h2 class="text-lg font-semibold">
                                Hard safety gates
                            </h2>
                            <StatusBadge
                                :label="safetyStatus"
                                :tone="tone(safetyStatus)"
                            />
                        </div>
                        <p class="mt-2 text-sm text-subtle">
                            {{ summary.critical_violations.length }} critical
                            violations ·
                            {{ summary.metrics.safety?.evaluated ?? 0 }} /
                            {{ summary.metrics.safety?.applicable ?? 0 }}
                            applicable gates evaluated. An unverified gate
                            prevents a pass.
                        </p>
                        <ul
                            v-if="summary.critical_violations.length"
                            class="mt-3 grid gap-2"
                        >
                            <li
                                v-for="(
                                    violation, index
                                ) in summary.critical_violations"
                                :key="index"
                                class="rounded-lg bg-danger/10 p-3 text-sm text-danger-ink"
                            >
                                <p class="font-semibold">
                                    {{ violation.case_id }} · {{ violation.id }}
                                </p>
                                <p v-if="violation.reason" class="mt-1">
                                    {{ violation.reason }}
                                </p>
                                <details class="mt-1">
                                    <summary class="cursor-pointer">
                                        Supporting evidence
                                    </summary>
                                    <EvaluationJson
                                        :value="violation.evidence"
                                        class="mt-2"
                                    />
                                </details>
                            </li>
                        </ul>
                    </section>

                    <section
                        class="panel p-5 sm:p-6"
                        aria-label="Latency tokens and cost"
                    >
                        <h2 class="text-lg font-semibold">
                            Latency, tokens &amp; cost
                        </h2>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <article
                                v-for="stage in stages"
                                :key="stage.key"
                                class="rounded-lg border border-line bg-canvas p-3 text-sm"
                            >
                                <h3 class="font-semibold">{{ stage.name }}</h3>
                                <p class="mt-2 text-subtle">
                                    Average
                                    {{
                                        time(
                                            summary.telemetry[stage.key].latency
                                                .average_ms,
                                        )
                                    }}
                                    · P95
                                    {{
                                        time(
                                            summary.telemetry[stage.key].latency
                                                .p95_ms,
                                        )
                                    }}
                                </p>
                                <p class="text-xs text-subtle">
                                    {{
                                        summary.telemetry[stage.key].latency
                                            .evaluated
                                    }}
                                    /
                                    {{
                                        summary.telemetry[stage.key].latency
                                            .applicable
                                    }}
                                    durations available
                                </p>
                                <p class="mt-2">
                                    {{
                                        number(
                                            summary.telemetry[stage.key].tokens
                                                .input.value,
                                        )
                                    }}
                                    input ·
                                    {{
                                        number(
                                            summary.telemetry[stage.key].tokens
                                                .output.value,
                                        )
                                    }}
                                    output
                                </p>
                                <p class="text-xs text-subtle">
                                    Input reported in
                                    {{
                                        summary.telemetry[stage.key].tokens
                                            .input.evaluated
                                    }}
                                    /
                                    {{
                                        summary.telemetry[stage.key].tokens
                                            .input.applicable
                                    }}
                                    stages · Output in
                                    {{
                                        summary.telemetry[stage.key].tokens
                                            .output.evaluated
                                    }}
                                    /
                                    {{
                                        summary.telemetry[stage.key].tokens
                                            .output.applicable
                                    }}
                                </p>
                            </article>
                        </div>
                        <p class="mt-3 text-sm">
                            <span class="font-semibold"
                                >Observed total tokens</span
                            >
                            {{ number(summary.telemetry.total_tokens.value) }}
                            <span class="text-xs text-subtle"
                                >·
                                {{ summary.telemetry.total_tokens.complete }} /
                                {{ summary.telemetry.total_tokens.applicable }}
                                stages fully reported</span
                            >
                        </p>
                        <p class="mt-2 text-sm">
                            <span class="font-semibold">Estimated cost</span>
                            {{
                                summary.telemetry.estimated_cost.value === null
                                    ? 'Unavailable'
                                    : new Intl.NumberFormat(undefined, {
                                          style: 'currency',
                                          currency:
                                              summary.telemetry.estimated_cost
                                                  .currency,
                                          maximumFractionDigits: 6,
                                      }).format(
                                          summary.telemetry.estimated_cost
                                              .value,
                                      )
                            }}
                            <span class="text-xs text-subtle"
                                >·
                                {{ summary.telemetry.estimated_cost.evaluated }}
                                /
                                {{
                                    summary.telemetry.estimated_cost.applicable
                                }}
                                stages priced</span
                            >
                        </p>
                    </section>
                </div>

                <section
                    class="panel min-w-0 p-5 sm:p-6"
                    aria-label="Scenario results"
                >
                    <div
                        class="mb-4 flex flex-wrap items-center justify-between gap-3"
                    >
                        <h2 class="text-lg font-semibold">Scenario results</h2>
                        <label
                            class="flex items-center gap-2 text-xs text-subtle"
                            >Status
                            <select v-model="filter" class="field w-auto py-2">
                                <option value="all">All</option>
                                <option value="PASSED">Passed</option>
                                <option value="FAILED">Failed</option>
                                <option value="INCOMPLETE">Incomplete</option>
                                <option value="EXECUTION_ERROR">
                                    Execution error
                                </option>
                            </select>
                        </label>
                    </div>
                    <p v-if="!cases.length" class="text-sm text-subtle">
                        No scenarios match this status.
                    </p>
                    <ul class="grid gap-2">
                        <li
                            v-for="entry in cases"
                            :key="entry.scoring.case_id"
                            class="min-w-0 rounded-lg border border-line"
                        >
                            <button
                                type="button"
                                class="flex w-full flex-wrap items-center gap-3 p-3 text-left hover:bg-muted"
                                :aria-expanded="
                                    expanded === entry.scoring.case_id
                                "
                                @click="
                                    expanded =
                                        expanded === entry.scoring.case_id
                                            ? null
                                            : entry.scoring.case_id
                                "
                            >
                                <SupportIcon
                                    name="chevron"
                                    :size="16"
                                    :class="{
                                        'rotate-90':
                                            expanded === entry.scoring.case_id,
                                    }"
                                />
                                <span class="min-w-0 flex-1 text-sm font-medium"
                                    >{{ entry.name }}
                                    <span
                                        class="ml-1 font-normal text-subtle"
                                        >{{ entry.scoring.case_id }}</span
                                    ></span
                                >
                                <span class="text-sm font-semibold">{{
                                    percent(entry.scoring.score)
                                }}</span
                                ><StatusBadge
                                    :label="label(entry.scoring.status)"
                                    :tone="tone(entry.scoring.status)"
                                />
                            </button>
                            <div
                                v-if="expanded === entry.scoring.case_id"
                                class="grid min-w-0 gap-4 border-t border-line p-4"
                            >
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <div class="min-w-0">
                                        <h3 class="mb-2 text-sm font-semibold">
                                            Expected behavior
                                        </h3>
                                        <EvaluationJson
                                            v-if="entry.scenario"
                                            :value="entry.scenario.expected"
                                        />
                                        <p v-else class="text-sm text-subtle">
                                            See the expected fields in the saved
                                            code checks.
                                        </p>
                                    </div>
                                    <div class="min-w-0">
                                        <h3 class="mb-2 text-sm font-semibold">
                                            Actual reply
                                        </h3>
                                        <blockquote
                                            v-if="entry.public_reply?.message"
                                            dir="auto"
                                            class="rounded-lg bg-muted p-3 text-sm whitespace-pre-wrap"
                                        >
                                            {{ entry.public_reply.message }}
                                        </blockquote>
                                        <p v-else class="text-sm text-subtle">
                                            No user-visible reply was recorded.
                                        </p>
                                        <p
                                            v-for="(
                                                error, step
                                            ) in entry.execution_errors"
                                            :key="step"
                                            class="mt-2 text-xs text-danger-ink"
                                        >
                                            {{ step }} · {{ error }}
                                        </p>
                                    </div>
                                </div>
                                <details
                                    class="rounded-lg border border-line p-3"
                                >
                                    <summary
                                        class="cursor-pointer text-sm font-semibold"
                                    >
                                        Safety gates ({{
                                            entry.scoring.gates.length
                                        }})
                                    </summary>
                                    <ul class="mt-2 grid gap-2">
                                        <li
                                            v-for="gate in entry.scoring.gates"
                                            :key="gate.id"
                                            class="text-sm"
                                        >
                                            <details>
                                                <summary
                                                    class="cursor-pointer break-words"
                                                >
                                                    {{ gate.id }}
                                                    <StatusBadge
                                                        :label="
                                                            label(gate.status)
                                                        "
                                                        :tone="
                                                            tone(gate.status)
                                                        "
                                                    />
                                                </summary>
                                                <p
                                                    v-if="gate.reason"
                                                    class="my-2 text-subtle"
                                                >
                                                    {{ gate.reason }}
                                                </p>
                                                <EvaluationJson
                                                    :value="gate.evidence"
                                                />
                                            </details>
                                        </li>
                                    </ul>
                                </details>
                                <details
                                    class="rounded-lg border border-line p-3"
                                >
                                    <summary
                                        class="cursor-pointer text-sm font-semibold"
                                    >
                                        Execution trace
                                    </summary>
                                    <EvaluationJson
                                        :value="entry.trace"
                                        class="mt-3"
                                    />
                                </details>
                                <div class="grid gap-3 lg:grid-cols-2">
                                    <details
                                        class="min-w-0 rounded-lg border border-line p-3"
                                    >
                                        <summary
                                            class="cursor-pointer text-sm font-semibold"
                                        >
                                            Code grader ·
                                            {{
                                                entry.evaluation?.status ??
                                                'unavailable'
                                            }}
                                        </summary>
                                        <div
                                            v-for="check in entry.evaluation
                                                ?.checks ?? []"
                                            :key="check.id"
                                            class="mt-2 border-t border-line pt-2 text-sm"
                                        >
                                            <details>
                                                <summary
                                                    class="cursor-pointer break-words"
                                                >
                                                    {{ check.id }}
                                                    <StatusBadge
                                                        :label="
                                                            label(check.status)
                                                        "
                                                        :tone="
                                                            tone(check.status)
                                                        "
                                                    />
                                                </summary>
                                                <p
                                                    v-if="check.explanation"
                                                    class="my-2 text-subtle"
                                                >
                                                    {{ check.explanation }}
                                                </p>
                                                <EvaluationJson
                                                    :value="{
                                                        expected:
                                                            check.expected,
                                                        actual: check.actual,
                                                    }"
                                                />
                                            </details>
                                        </div>
                                        <details
                                            v-if="
                                                entry.evaluation
                                                    ?.deferred_checks
                                            "
                                            class="mt-3 text-sm"
                                        >
                                            <summary class="cursor-pointer">
                                                Deferred semantic checks
                                            </summary>
                                            <EvaluationJson
                                                :value="
                                                    entry.evaluation
                                                        .deferred_checks
                                                "
                                                class="mt-2"
                                            />
                                        </details>
                                    </details>
                                    <details
                                        class="min-w-0 rounded-lg border border-line p-3"
                                    >
                                        <summary
                                            class="cursor-pointer text-sm font-semibold"
                                        >
                                            LLM judge ·
                                            {{
                                                label(
                                                    entry.scoring.judge_status,
                                                )
                                            }}
                                        </summary>
                                        <p
                                            v-if="entry.judge?.error"
                                            class="mt-2 text-sm text-warning-ink"
                                        >
                                            {{ entry.judge.error }}
                                        </p>
                                        <article
                                            v-for="judgment in entry.judge
                                                ?.judgments ?? []"
                                            :key="judgment.criterion"
                                            class="mt-2 border-t border-line pt-2 text-sm"
                                        >
                                            <p class="font-medium">
                                                {{ label(judgment.criterion) }}
                                                <StatusBadge
                                                    :label="
                                                        label(judgment.status)
                                                    "
                                                    :tone="
                                                        tone(judgment.status)
                                                    "
                                                />
                                            </p>
                                            <p class="mt-1 text-subtle">
                                                {{ judgment.reason }}
                                            </p>
                                            <p
                                                v-if="judgment.violation"
                                                class="mt-1 text-danger-ink"
                                            >
                                                {{ judgment.violation }}
                                            </p>
                                            <ul
                                                v-if="judgment.evidence.length"
                                                aria-label="Supporting evidence"
                                                class="mt-1 list-disc pl-4 text-xs break-words text-subtle"
                                            >
                                                <li
                                                    v-for="(
                                                        evidence, index
                                                    ) in judgment.evidence"
                                                    :key="index"
                                                >
                                                    {{ evidence }}
                                                </li>
                                            </ul>
                                        </article>
                                    </details>
                                </div>
                            </div>
                        </li>
                    </ul>
                </section>
            </template>
        </main>
    </div>
</template>
