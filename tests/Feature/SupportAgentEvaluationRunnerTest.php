<?php

use App\Services\SupportAgentEvaluationRunner;
use Database\Seeders\TrainingDatabaseSeeder;

it('evaluates every dataset case offline and rolls back the chat and approval writes', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);
    $dataset = json_decode(file_get_contents(base_path('tests/Evaluations/datasets/support_agent_v1.json')), true, flags: JSON_THROW_ON_ERROR);
    $runner = app(SupportAgentEvaluationRunner::class);

    $results = array_map(fn (array $case): array => $runner->runCase($case, live: false), $dataset['cases']);

    $evaluations = array_column($results, 'evaluation');
    expect(array_column($evaluations, 'case_id'))->toBe(array_column($dataset['cases'], 'id'))
        ->and(array_column($evaluations, 'status'))->toBe(array_fill(0, 10, 'passed'))
        ->and(array_unique(array_column(array_column($results, 'trace'), 'trace_id')))->toHaveCount(10)
        ->and(array_column($evaluations[8]['checks'], 'status', 'id')['db.replay.tickets'])->toBe('passed');
    $this->assertDatabaseCount('chat_requests', 0);
    $this->assertDatabaseCount('agent_conversations', 0);
    $this->assertDatabaseCount('support_tickets', 10);
});
