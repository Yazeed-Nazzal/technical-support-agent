<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class EvaluationPlayground
{
    public function __construct(
        private readonly SupportAgentEvaluator $code,
        private readonly SupportSemanticEvaluation $judge,
        private readonly SupportAgentEvaluationRunner $runner,
    ) {}

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    public function capture(array $case): array
    {
        $original = config()->getMany([
            'database.default',
            'database.connections.support_evaluation',
            'cache.default',
            'ai.conversations.generate_title',
        ]);
        DB::purge('support_evaluation');

        try {
            $this->runner->prepareIsolatedDatabase();

            return $this->runner->captureCase($case, live: true);
        } finally {
            DB::purge('support_evaluation');
            config($original);
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $capture
     * @return array<string, mixed>
     */
    public function grade(array $case, array $capture): array
    {
        return $this->code->evaluate($case, $capture['trace'], $capture['evidence']);
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $capture
     * @param  array<string, mixed>  $code
     * @return array<string, mixed>
     */
    public function judge(array $case, array $capture, array $code): array
    {
        return $this->judge->evaluate($case, $capture['trace'], $code);
    }
}
