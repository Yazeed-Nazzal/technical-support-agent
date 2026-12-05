<?php

namespace App\Services;

use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use RuntimeException;

class AgentRunBudget
{
    private const int MAX_TOOL_CALLS = 8;

    private readonly int $deadline;

    private int $toolCalls = 0;

    /** Start a monotonic 30-second budget for one chat turn. */
    public function __construct()
    {
        $this->deadline = hrtime(true) + 30_000_000_000;
    }

    /** Give each provider request only the whole seconds remaining in this turn. */
    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $remaining = intdiv($this->deadline - hrtime(true), 1_000_000_000);
        if ($remaining < 1) {
            throw new RuntimeException('The support chat time budget expired.');
        }

        return $next(new PendingStep(...[...get_object_vars($step), 'timeout' => min($step->timeout ?? $remaining, $remaining)]));
    }

    /** Reserve one execution across all tools in the turn before reading or writing data. */
    public function allowsTool(): bool
    {
        if (hrtime(true) >= $this->deadline || $this->toolCalls >= self::MAX_TOOL_CALLS) {
            return false;
        }

        $this->toolCalls++;

        return true;
    }
}
