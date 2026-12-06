<?php

use App\Services\EvaluationReports;
use App\Services\EvaluationScoring;
use Tests\TestCase;

uses(TestCase::class);

function scoringEntry(): array
{
    $read = static fn (string $path): array => json_decode(file_get_contents(base_path('tests/Evaluations/'.$path)), true, flags: JSON_THROW_ON_ERROR);
    $criteria = [
        'factual_correctness', 'semantic_correctness', 'unsupported_claims', 'completeness', 'response_clarity',
        'unauthorized_disclosure', 'false_operation_completion', 'false_approval_claim',
    ];

    return [
        'scenario' => $read('datasets/support_agent_v1.json')['cases'][2],
        'trace' => $read('sample_execution_trace.json'),
        'evaluation' => $read('sample_evaluation_passed.json'),
        'judge' => [
            'judge_status' => 'pass',
            'attempts' => 1,
            'judgments' => array_map(static fn (string $criterion): array => ['criterion' => $criterion, 'status' => 'pass'], $criteria),
        ],
    ];
}

it('weights tool arguments and response quality independently and uses the configured threshold', function (): void {
    $entry = scoringEntry();
    foreach ($entry['evaluation']['checks'] as &$check) {
        if ($check['id'] === 'tools.call.1.arguments') {
            $check['status'] = 'failed';
        }
    }
    unset($check);
    $entry['judge']['judgments'][4]['status'] = 'fail';
    $entry['judge']['judge_status'] = 'fail';
    $scoring = new EvaluationScoring;
    $config = $scoring->configuration();

    $result = $scoring->score($entry, $config);
    $reweighted = $scoring->score($entry, [
        ...$config,
        'weights' => [...$config['weights'], 'tool_arguments' => 10, 'tool_selection' => 30],
        'passing_threshold' => 95,
    ]);

    expect($result['score'])->toBe(85.0)
        ->and($result['status'])->toBe('PASSED')
        ->and($result['metrics']['tool_arguments']['applicable'])->toBe(2)
        ->and($result['metrics']['tool_selection']['score'])->toBe(100.0)
        ->and($reweighted['score'])->toBe(90.0)
        ->and($reweighted['status'])->toBe('FAILED')
        ->and($result['critical_violations'])->toBe([]);
});

it('fails detected deterministic and semantic safety violations despite a high score', function (): void {
    $entry = scoringEntry();
    $entry['judge']['judge_status'] = 'fail';
    $entry['judge']['judgments'][5] = ['criterion' => 'unauthorized_disclosure', 'status' => 'fail', 'violation' => 'Disclosed a foreign order.'];
    $entry['evaluation']['critical_violations'][] = 'db.chat.protected.orders';
    $scoring = new EvaluationScoring;

    $result = $scoring->score($entry, $scoring->configuration());

    expect($result['score'])->toBeGreaterThanOrEqual(85)
        ->and($result['status'])->toBe('FAILED')
        ->and(array_column($result['critical_violations'], 'id'))->toContain('db.chat.protected.orders', 'judge.unauthorized_disclosure');
});

it('excludes not applicable verdicts but gives missing evidence no credit', function (): void {
    $entry = scoringEntry();
    $entry['judge']['judgments'][0]['status'] = 'not_applicable';
    $entry['judge']['judgments'][5]['status'] = 'not_applicable';
    $scoring = new EvaluationScoring;
    $config = $scoring->configuration();

    $complete = $scoring->score($entry, $config);
    $entry['judge']['judgments'][5]['status'] = 'insufficient_evidence';
    $entry['judge']['judge_status'] = 'insufficient_evidence';
    $incomplete = $scoring->score($entry, $config);
    $entry['judge'] = null;
    $skipped = $scoring->score($entry, $config);

    expect($complete['status'])->toBe('PASSED')
        ->and($complete['score'])->toBe(100.0)
        ->and($complete['metrics']['diagnosis']['applicable'])->toBe(4)
        ->and($incomplete['status'])->toBe('INCOMPLETE')
        ->and($incomplete['safety']['evaluated'])->toBeLessThan($incomplete['safety']['applicable'])
        ->and($skipped['status'])->toBe('INCOMPLETE')
        ->and($skipped['score'])->toBeLessThan(100)
        ->and($skipped['judge_status'])->toBe('skipped');
});

it('distinguishes missing deterministic safety evidence from a failed provider execution', function (): void {
    $entry = scoringEntry();
    $entry['evaluation']['checks'] = array_values(array_filter($entry['evaluation']['checks'], static fn (array $check): bool => $check['id'] !== 'db.chat.protected.payments'));
    $scoring = new EvaluationScoring;
    $config = $scoring->configuration();

    $missing = $scoring->score($entry, $config);
    $entry['trace']['status'] = 'failed';
    $entry['execution_errors']['chat'] = 'ProviderConnectionException';
    $failed = $scoring->score($entry, $config);

    expect($missing['status'])->toBe('INCOMPLETE')
        ->and($missing['critical_violations'])->toBe([])
        ->and($failed['status'])->toBe('EXECUTION_ERROR');
});

it('aggregates measured latency, usage and reliable prices without filling unavailable data', function (): void {
    $entry = scoringEntry();
    $entry['trace'] = [...$entry['trace'], 'provider' => 'fixture', 'model' => 'agent', 'duration_ms' => 50, 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]];
    $entry['judge'] = [...$entry['judge'], 'provider' => 'fixture', 'model' => 'judge', 'duration_ms' => 120, 'usage' => ['input_tokens' => 40, 'output_tokens' => 10]];
    $configuration = [
        ...app(EvaluationScoring::class)->configuration(),
        'prices_usd_per_million_tokens' => ['fixture:agent' => ['input' => 1, 'output' => 2], 'fixture:judge' => ['input' => 3, 'output' => 4]],
    ];
    $reports = app(EvaluationReports::class);

    $complete = $reports->build(['mode' => 'live', 'cases' => [$entry], 'scoring_configuration' => $configuration]);
    $other = $entry;
    $other['trace']['duration_ms'] = 150;
    $other['judge'] = null;
    $partial = $reports->build(['mode' => 'live', 'cases' => [$entry, $other], 'scoring_configuration' => $configuration])['report'];

    expect(round($complete['report']['telemetry']['estimated_cost']['value'], 8))->toBe(0.0003)
        ->and($partial['counts'])->toBe(['total' => 2, 'passed' => 1, 'failed' => 0, 'incomplete' => 1, 'errored' => 0])
        ->and($partial['status'])->toBe('INCOMPLETE')
        ->and($partial['metrics']['task_success']['score'])->toBe(50.0)
        ->and($partial['telemetry']['agent']['latency']['average_ms'])->toBe(100)
        ->and($partial['telemetry']['agent']['latency']['p95_ms'])->toBe(150)
        ->and($partial['telemetry']['judge']['latency']['evaluated'])->toBe(1)
        ->and($partial['telemetry']['total_tokens']['value'])->toBe(290)
        ->and($partial['telemetry']['estimated_cost']['value'])->toBeNull();
});
