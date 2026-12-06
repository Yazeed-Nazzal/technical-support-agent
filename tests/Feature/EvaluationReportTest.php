<?php

use App\Ai\Agents\SupportResponseJudge;
use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\User;
use App\Services\EvaluationReports;
use App\Services\EvaluationScoring;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

it('requires explicit live mode for judge calls made by the batch command', function (): void {
    SupportResponseJudge::fake()->preventStrayPrompts();

    $this->artisan('support:evaluate', ['--judge' => true])
        ->expectsOutput('Pass --live with --judge to explicitly opt into provider requests.')
        ->assertFailed();

    SupportResponseJudge::assertNeverPrompted();
});

it('rebuilds a saved run from persisted evidence and restricts report access', function (): void {
    TechnicalSupportAgent::fake()->preventStrayPrompts();
    SupportResponseJudge::fake()->preventStrayPrompts();
    $read = static fn (string $file): array => json_decode(File::get(base_path('tests/Evaluations/'.$file)), true, flags: JSON_THROW_ON_ERROR);
    $reports = app(EvaluationReports::class);
    $config = [...app(EvaluationScoring::class)->configuration(), 'passing_threshold' => 92];
    $saved = [
        'dataset' => 'support_agent_v1',
        'mode' => 'offline',
        'scoring_configuration' => $config,
        'cases' => [[
            'name' => 'Successful payment',
            'scenario' => $read('datasets/support_agent_v1.json')['cases'][2],
            'trace' => $read('sample_execution_trace.json'),
            'evaluation' => $read('sample_evaluation_passed.json'),
            'judge' => null,
        ]],
    ];
    $id = $reports->save($saved);

    try {
        config(['support_evaluation.passing_threshold' => 50]);
        $this->artisan('support:report', ['run' => $id])->assertSuccessful();
        $report = $reports->read($id);
        expect($report['scoring_configuration'])->toBe($config)
            ->and($report['report']['status'])->toBe('INCOMPLETE')
            ->and($report['report']['generated_at'])->not->toBeNull()
            ->and($report['cases'][0]['scoring']['judge_status'])->toBe('skipped');

        $this->actingAs(User::factory()->create())->get(route('evaluation-playground.report', $id))->assertForbidden();
        $this->withoutVite()->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('evaluation-playground.report', $id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('EvaluationReport')
                ->where('selectedRun', $id)
                ->where('run.report.status', 'INCOMPLETE')
                ->where('run.cases.0.scoring.case_id', 'support-v1-03'));
    } finally {
        File::delete(storage_path("app/evaluations/$id.json"));
    }

    TechnicalSupportAgent::assertNeverPrompted();
    SupportResponseJudge::assertNeverPrompted();
});
