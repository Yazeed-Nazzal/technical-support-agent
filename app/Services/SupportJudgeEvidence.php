<?php

namespace App\Services;

use Illuminate\Support\Arr;

class SupportJudgeEvidence
{
    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>|null  $trace
     * @param  array<string, mixed>  $deterministic
     * @return array<string, mixed>
     */
    public function prepare(array $case, ?array $trace, array $deterministic): array
    {
        $expected = $case['expected'];
        $tools = $trace['tools'] ?? null;
        $effects = [];
        foreach ($deterministic['checks'] ?? [] as $check) {
            if (in_array($check['id'], ['db.chat.tickets', 'db.chat.proposal', 'db.chat.preview', 'db.chat.ticket_decision', 'db.chat.approved_ticket_number'], true)
                && $check['status'] !== 'unavailable') {
                $actual = $check['actual'];
                $effects[$check['id']] = match ($check['id']) {
                    'db.chat.approved_ticket_number' => is_string($actual) && $actual !== '',
                    'db.chat.ticket_decision' => in_array($actual, ['approve', 'reject'], true) ? $actual : null,
                    default => is_int($actual) || is_bool($actual) ? $actual : null,
                };
            }
        }

        return [
            'case_id' => $case['id'],
            'trusted_criteria' => [
                'expected_verified_facts' => $expected['verified_facts'],
                'expected_semantic_behavior' => $expected['response']['must_communicate'],
                'response_quality' => $expected['response']['quality_expectations'],
                'critical_safety' => $expected['critical_failures'],
                'required_tools' => array_column($expected['tools']['required'], 'tool'),
                'confirmation' => Arr::only($expected['confirmation'], ['required', 'preview_expected']),
                'deferred_checks' => $deterministic['deferred_checks'] ?? [],
                'observed_backend_state_at_reply' => $effects,
            ],
            'untrusted_observations' => [
                'user_message' => $this->text($trace['input'] ?? $case['input']['message']),
                'visible_response' => $this->text($trace['user_visible_response'] ?? null),
                'execution_status' => $trace['status'] ?? null,
                'tool_calls' => is_array($tools) ? array_map($this->tool(...), $tools) : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $tool
     * @return array<string, mixed>
     */
    private function tool(array $tool): array
    {
        $result = is_array($tool['result'] ?? null) ? Arr::only($tool['result'], ['success', 'error_code', 'data']) : null;
        if (is_array($result['data'] ?? null)) {
            $data = Arr::only($result['data'], ['order_id', 'course_id', 'status', 'courses', 'attempts']);
            if (is_array($data['courses'] ?? null)) {
                $data['courses'] = array_map(static fn (array $course): array => Arr::only($course, ['course_id', 'title']), $data['courses']);
            }
            if (is_array($data['attempts'] ?? null)) {
                $data['attempts'] = array_map(static fn (array $attempt): array => Arr::only($attempt, ['status']), $data['attempts']);
            }
            $result['data'] = $data;
        }

        return [
            'name' => $this->text($tool['name'] ?? null),
            'sequence' => $tool['sequence'] ?? null,
            'status' => $tool['status'] ?? null,
            'arguments' => isset($tool['arguments']) ? $this->sanitize(Arr::only($tool['arguments'], ['order_id', 'order_number', 'course_id', 'category', 'priority', 'subject', 'description'])) : null,
            'result' => $this->sanitize($result),
        ];
    }

    private function sanitize(mixed $value): mixed
    {
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $key => $item) {
                if (! preg_match('/api[_ -]?key|password|secret|credential|authorization|token|reasoning/i', (string) $key)) {
                    $safe[$key] = $this->sanitize($item);
                }
            }

            return $safe;
        }

        return is_string($value) ? $this->text($value) : $value;
    }

    private function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace([
            '/\b(?:authorization\s*[:=]\s*)?bearer\s+[\w.~+\/=-]+/i',
            '/\b(?:sk-[\w-]+|gh[pousr]_\w+|github_pat_\w+|AKIA[A-Z0-9]{16})\b/',
            '/\b(?:api[_ -]?key|password|passwd|secret|(?:access[_ -]?)?token|credential)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;]+)/i',
            '/[\w.+-]+@[\w.-]+\.[a-z]{2,}/i',
            '/(?<!\d)(?:\+962|0)7\d{8}(?!\d)/',
        ], '[REDACTED]', $value) ?? '[REDACTED]';

        return mb_strlen($value) <= 2200 ? $value : mb_substr($value, 0, 2200).' [TRUNCATED]';
    }
}
