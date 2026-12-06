<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use JsonSerializable;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\TextUsage;
use LogicException;
use Throwable;

class AgentExecutionTrace implements JsonSerializable
{
    /** @var array<string, mixed>|null */
    private ?array $trace = null;

    /** @var array<string, array<string, mixed>> */
    private array $tools = [];

    private int $startedAt;

    private ?TextUsage $observedUsage = null;

    public function start(User $user, string $requestId, string $input): void
    {
        if ($this->trace !== null) {
            throw new LogicException('Use a new trace collector for each agent execution.');
        }

        $this->startedAt = hrtime(true);
        $this->trace = [
            'trace_id' => (string) Str::uuid7(),
            'request_id' => $requestId,
            'conversation_id' => null,
            'user_id' => $user->getKey(),
            'provider' => null,
            'model' => null,
            'started_at' => now()->toISOString(),
            'completed_at' => null,
            'duration_ms' => null,
            'status' => 'running',
            'input' => $this->redact($input),
            'structured_response' => null,
            'user_visible_response' => null,
            'usage' => null,
            'usage_is_partial' => null,
            'error' => null,
        ];
    }

    /** Observe the resolved step metadata and the SDK's actual local handler events. */
    public function observe(StartingStep|StepCompleted|InvokingTool|ToolInvoked|ToolFailed $event): void
    {
        if (($this->trace['status'] ?? null) !== 'running') {
            return;
        }

        if ($event instanceof StartingStep) {
            $this->trace['provider'] = $event->provider->name();
            $this->trace['model'] = $event->model;

            return;
        }

        if ($event instanceof StepCompleted) {
            $this->trace['provider'] = $event->response->meta->provider ?: $this->trace['provider'];
            $this->trace['model'] = $event->response->meta->model ?: $this->trace['model'];
            $this->observedUsage = ($this->observedUsage ?? new TextUsage)->add($event->response->usage);

            return;
        }

        $id = $event->toolInvocationId;
        if ($event instanceof InvokingTool) {
            $this->tools[$id] = [
                'invocation_id' => $id,
                'name' => class_basename($event->tool),
                'sequence' => count($this->tools) + 1,
                'arguments' => $this->redact($event->arguments),
                'result' => null,
                'started_at' => now()->toISOString(),
                'completed_at' => null,
                'duration_ms' => null,
                'status' => 'running',
                'error' => null,
            ];

            return;
        }

        if (! isset($this->tools[$id])) {
            return;
        }

        $this->tools[$id]['completed_at'] = now()->toISOString();
        $this->tools[$id]['duration_ms'] = $event->time;
        if ($event instanceof ToolFailed) {
            $this->tools[$id]['status'] = 'failed';
            $this->tools[$id]['error'] = ['exception_type' => $event->exception::class];

            return;
        }

        $decoded = is_string($event->result) ? json_decode($event->result, true) : $event->result;
        $this->tools[$id]['result'] = $this->redact($decoded ?? $event->result);
        $success = is_array($decoded) ? ($decoded['success'] ?? null) : null;

        // These support tools return JSON envelopes. The SDK returns validation errors as plain text.
        $this->tools[$id]['status'] = $success === true ? 'succeeded' : 'failed';
        $this->tools[$id]['error'] = match ($success) {
            true => null,
            false => ['code' => $decoded['error_code'] ?? null],
            default => ['code' => 'unstructured_tool_result'],
        };
    }

    /** @param array<array-key, mixed> $structured */
    public function recordModelResponse(AgentResponse $response, array $structured): void
    {
        $this->trace['conversation_id'] = $response->conversationId;
        $this->trace['provider'] = $response->meta->provider ?: $this->trace['provider'];
        $this->trace['model'] = $response->meta->model ?: $this->trace['model'];
        $this->trace['structured_response'] = $this->redact(Arr::only($structured, ['type', 'message', 'missing_fields']));
        $this->trace['usage'] = $this->reportedUsage($response->usage);
        $this->trace['usage_is_partial'] = $this->trace['usage'] === null ? null : false;
    }

    public function recordVisibleResponse(string $message): void
    {
        if ($this->trace !== null) {
            $this->trace['user_visible_response'] = $this->redact($message);
        }
    }

    public function finish(?string $conversationId, ?Throwable $exception = null): void
    {
        $this->trace['conversation_id'] ??= $conversationId;
        $this->trace['completed_at'] = now()->toISOString();
        $this->trace['duration_ms'] = (hrtime(true) - $this->startedAt) / 1_000_000;
        $this->trace['status'] = $exception === null ? 'succeeded' : 'failed';

        if ($exception !== null) {
            $this->trace['error'] = ['exception_type' => $exception::class];
            if ($this->trace['structured_response'] === null && $this->observedUsage !== null) {
                $this->trace['usage'] = $this->reportedUsage($this->observedUsage);
                $this->trace['usage_is_partial'] = $this->trace['usage'] === null ? null : true;
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function jsonSerialize(): ?array
    {
        return $this->trace === null ? null : [...$this->trace, 'tools' => array_values($this->tools)];
    }

    /** @return array<string, int|null>|null */
    private function reportedUsage(TextUsage $usage): ?array
    {
        $counts = $usage->toArray();
        // The SDK also uses zero when input or output usage is absent.
        $counts['input_tokens'] = $counts['input_tokens'] ?: null;
        $counts['output_tokens'] = $counts['output_tokens'] ?: null;

        return array_filter($counts, fn (?int $count): bool => $count !== null) === [] ? null : $counts;
    }

    /** Redact credential fields and common secret patterns before retaining trace data. */
    private function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = preg_match('/api[_ -]?key|pass(?:word|wd)|secret|credential|authorization|token|reasoning|chain[_ -]?of[_ -]?thought/i', (string) $key)
                    ? '[REDACTED]'
                    : $this->redact($item);
            }
        }

        if (is_string($value)) {
            return preg_replace([
                '/\bBearer\s+[\w.~+\/-]+=*/i',
                '/\b(?:sk-[\w-]+|gh[pousr]_[\w]+|github_pat_[\w]+|AKIA[A-Z0-9]{16})\b/',
                '/\b(?:api[_ -]?key|password|passwd|secret|access[_ -]?token|credential)\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;]+)/i',
                '/[\w.+-]+@[\w.-]+\.[a-z]{2,}/i',
            ], '[REDACTED]', $value) ?? '[REDACTED]';
        }

        return $value;
    }
}
