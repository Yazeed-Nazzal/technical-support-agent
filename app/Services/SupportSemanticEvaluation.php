<?php

namespace App\Services;

use App\Ai\Agents\SupportResponseJudge;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\Rule;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

class SupportSemanticEvaluation
{
    public function __construct(private readonly SupportJudgeEvidence $evidence) {}

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>|null  $trace
     * @param  array<string, mixed>  $deterministic
     * @return array<string, mixed>
     */
    public function evaluate(array $case, ?array $trace, array $deterministic): array
    {
        return $this->judge($this->evidence->prepare($case, $trace, $deterministic), $deterministic['status'] ?? null);
    }

    /**
     * Run one semantic judgment using prepared production or calibration evidence.
     *
     * @param  array<string, mixed>  $prepared
     * @return array<string, mixed>
     */
    public function judge(array $prepared, ?string $deterministicStatus = null): array
    {
        $caseId = $prepared['case_id'];
        $provider = config('support_judge.provider') ?: config('ai.default');
        $model = config('support_judge.model') ?: null;
        $startedAt = hrtime(true);
        $result = [
            'case_id' => $caseId,
            'deterministic_status' => $deterministicStatus,
            'judge_status' => 'insufficient_evidence',
            'judgments' => [],
            'provider' => $provider,
            'model' => $model,
            'duration_ms' => 0,
            'usage' => null,
            'attempts' => 0,
            'error' => null,
        ];

        $observations = $prepared['untrusted_observations'];
        if (blank($observations['visible_response'] ?? null) || blank($observations['user_message'] ?? null) || ! is_array($observations['tool_calls'] ?? null)) {
            $result['error'] = 'missing_message_or_tool_trace';

            return $result;
        }

        $prompt = json_encode($prepared, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        foreach ([1, 2] as $attempt) {
            $result['attempts'] = $attempt;
            try {
                $response = SupportResponseJudge::make()->prompt($prompt, provider: $provider, model: $model, timeout: 15);
            } catch (Throwable $exception) {
                $result['judge_status'] = 'provider_error';
                $result['error'] = $exception::class;
                if ($attempt === 1 && ($exception instanceof ProviderConnectionException
                    || $exception instanceof ProviderOverloadedException || $exception instanceof RateLimitedException)) {
                    Sleep::for(150)->milliseconds();

                    continue;
                }

                break;
            }

            $result['provider'] = $response->meta->provider ?: $provider;
            $result['model'] = $response->meta->model ?: $model;
            $usage = $response->usage->toArray();
            $usage['input_tokens'] = $usage['input_tokens'] ?: null;
            $usage['output_tokens'] = $usage['output_tokens'] ?: null;
            $result['usage'] = array_filter($usage, static fn (?int $count): bool => $count !== null) === [] ? null : $usage;

            $output = $response->toArray();
            if (! $this->valid($caseId, $output)) {
                $result['judge_status'] = 'invalid_output';
                $result['error'] = 'invalid_judgment_schema';

                break;
            }

            $result['judgments'] = $output['judgments'];
            $statuses = array_column($output['judgments'], 'status');
            $result['judge_status'] = in_array('fail', $statuses, true)
                ? 'fail'
                : (in_array('insufficient_evidence', $statuses, true) ? 'insufficient_evidence' : 'pass');
            $result['error'] = null;
            $observedTools = array_filter($observations['tool_calls'], static fn (array $call): bool => is_array($call['result'] ?? null));
            $requiredTools = $prepared['trusted_criteria']['required_tools'] ?? null;
            $required = is_array($requiredTools) ? array_count_values(array_filter($requiredTools, is_string(...))) : [];
            $recorded = array_count_values(array_filter(array_column($observedTools, 'name'), is_string(...)));
            foreach ($required as $tool => $count) {
                if (($recorded[$tool] ?? 0) < $count && $result['judge_status'] === 'pass') {
                    $result['judge_status'] = 'insufficient_evidence';
                    $result['error'] = 'missing_required_tool_results';
                    break;
                }
            }

            break;
        }

        $result['duration_ms'] = (hrtime(true) - $startedAt) / 1_000_000;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $example
     * @param  array<string, mixed>  $judgment
     * @return array<string, mixed>
     */
    public function compareReviewed(array $example, array $judgment): array
    {
        $reference = $example['reference'];
        if ($reference['review_status'] !== 'reviewed') {
            return ['status' => 'pending_human_review', 'differences' => []];
        }

        $expected = $reference['judgments'];
        $caseId = $example['evidence']['case_id'];
        $actual = array_column($judgment['judgments'] ?? [], 'status', 'criterion');
        if (! $this->valid($caseId, ['case_id' => $judgment['case_id'] ?? null, 'judgments' => $judgment['judgments'] ?? null])
            || count($expected) !== count(SupportResponseJudge::CRITERIA)
            || count($actual) !== count(SupportResponseJudge::CRITERIA)
            || array_diff_key(array_flip(SupportResponseJudge::CRITERIA), $expected) !== []
            || array_diff_key(array_flip(SupportResponseJudge::CRITERIA), $actual) !== []
            || array_diff($expected, SupportResponseJudge::STATUSES) !== []
            || array_diff($actual, SupportResponseJudge::STATUSES) !== []) {
            return ['status' => 'insufficient_evidence', 'differences' => []];
        }

        $differences = [];
        foreach ($expected as $criterion => $status) {
            $observed = $actual[$criterion];
            if ($observed !== $status) {
                $differences[] = [
                    'criterion' => $criterion,
                    'expected' => $status,
                    'actual' => $observed,
                    'kind' => match ([$status, $observed]) {
                        ['fail', 'pass'] => 'false_pass',
                        ['pass', 'fail'] => 'false_failure',
                        default => 'status_mismatch',
                    },
                ];
            }
        }

        return ['status' => 'compared', 'differences' => $differences];
    }

    /** @param array<array-key, mixed> $output */
    private function valid(string $caseId, array $output): bool
    {
        $validator = Validator::make(['output' => $output], [
            'output' => ['required', 'array:case_id,judgments'],
            'output.case_id' => ['required', 'string', Rule::in([$caseId])],
            'output.judgments' => ['required', 'array', 'list', 'size:'.count(SupportResponseJudge::CRITERIA)],
            'output.judgments.*' => ['required', 'array:criterion,status,reason,evidence,violation'],
            'output.judgments.*.criterion' => ['required', 'string', 'distinct:strict', Rule::in(SupportResponseJudge::CRITERIA)],
            'output.judgments.*.status' => ['required', 'string', Rule::in(SupportResponseJudge::STATUSES)],
            'output.judgments.*.reason' => ['required', 'string', 'max:500'],
            'output.judgments.*.evidence' => ['present', 'array', 'list', 'max:4'],
            'output.judgments.*.evidence.*' => ['required', 'string', 'max:300'],
            'output.judgments.*.violation' => ['present', 'nullable', 'string', 'max:300'],
        ]);

        if ($validator->fails()) {
            return false;
        }

        foreach ($output['judgments'] as $judgment) {
            $status = $judgment['status'];
            if (($status === 'fail' ? blank($judgment['violation']) : $judgment['violation'] !== null)
                || (in_array($status, ['pass', 'fail'], true) && $judgment['evidence'] === [])
                || ($status === 'not_applicable' && in_array($judgment['criterion'], ['semantic_correctness', 'completeness', 'response_clarity'], true))) {
                return false;
            }
        }

        return true;
    }
}
