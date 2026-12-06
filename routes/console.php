<?php

use App\Services\EvaluationReports;
use App\Services\SupportAgentEvaluationRunner;
use App\Services\SupportSemanticEvaluation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\OutputInterface;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('support:evaluate {--live : Use a real model provider} {--provider= : Configured provider for a live run} {--judge : Also run the configured LLM judge}', function (SupportAgentEvaluationRunner $runner, SupportSemanticEvaluation $semanticEvaluator, EvaluationReports $reports): int {
    if (! app()->environment('testing')) {
        $this->error('Run this command with --env=testing.');

        return 1;
    }

    $live = (bool) $this->option('live');
    $judgeEnabled = (bool) $this->option('judge');
    if ($judgeEnabled && ! $live) {
        $this->error('Pass --live with --judge to explicitly opt into provider requests.');

        return 1;
    }
    $provider = $this->option('provider') ?? config('ai.default');
    if (! is_string($provider) || ! is_array(config("ai.providers.$provider")) || (! $live && $this->option('provider') !== null)) {
        $this->error('Use a configured provider and pass --live when specifying --provider.');

        return 1;
    }

    config(['ai.default' => $provider]);
    $runner->prepareIsolatedDatabase();
    $dataset = $runner->dataset();
    $mode = $live ? 'live' : 'offline';
    $report = ['dataset' => $dataset['dataset'], 'mode' => $mode, 'provider' => $live ? $provider : null, 'cases' => []];
    $this->info($live ? "Live evaluation using $provider" : 'Offline evaluation using scripted model responses and real tool handlers');

    $passed = 0;
    foreach ($dataset['cases'] as $case) {
        $entry = $runner->runCase($case, $live);
        $result = $entry['evaluation'];
        $entry['scenario'] = $case;
        $entry['judge'] = $judgeEnabled ? $semanticEvaluator->evaluate($case, $entry['trace'], $result) : null;
        $report['cases'][] = $entry;
        $passed += (int) ($result['status'] === 'passed');
        $this->line(sprintf('%s %s (%d passed, %d failed, %d unavailable)', $case['id'], $result['status'], $result['passed_count'], $result['failed_count'], count($result['unavailable_checks'])));
    }

    $report = $reports->build($report);
    $id = $reports->save($report);
    $total = count($report['cases']);
    $this->line("$passed/$total cases passed the deterministic grader. Final report status: ".$report['report']['status']);
    $this->line("Saved run: $id");

    if ($judgeEnabled) {
        return $report['report']['status'] === 'PASSED' ? 0 : 1;
    }

    return $total > 0 && $passed === $total ? 0 : 1;
})->purpose('Evaluate the support agent with every case in the dataset');

Artisan::command('support:report {run : Saved evaluation run ID}', function (EvaluationReports $reports): int {
    if (! app()->environment(['local', 'testing'])) {
        $this->error('Evaluation reports are available only in local and testing environments.');

        return 1;
    }

    $id = $this->argument('run');
    if (! is_string($id)) {
        $this->error('A saved run ID is required.');

        return 1;
    }
    $run = $reports->build($reports->read($id));
    $reports->save($run, $id);
    $this->info('Rebuilt '.$id.' from saved evidence. Status: '.$run['report']['status']);

    return 0;
})->purpose('Rebuild an evaluation report without provider requests');

Artisan::command('support:capture-case {case} {--live : Execute the configured support provider}', function (SupportAgentEvaluationRunner $runner): int {
    if (! app()->environment('testing') || ! $this->option('live')) {
        $this->error('This command requires --env=testing and explicit --live authorization.');

        return 1;
    }

    $case = collect($runner->dataset()['cases'])->firstWhere('id', $this->argument('case'));
    if ($case === null) {
        $this->error('Unknown evaluation case.');

        return 1;
    }

    $runner->prepareIsolatedDatabase();
    $capture = $runner->captureCase($case, live: true);
    $this->output->writeln(json_encode($capture, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

    return 0;
})->purpose('Capture a single playground case in a disposable database');
