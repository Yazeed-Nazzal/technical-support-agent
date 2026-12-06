<?php

namespace App\Services;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

class EvaluationReports
{
    public function __construct(
        private readonly EvaluationScoring $scoring,
        private readonly Filesystem $files,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    public function build(array $run): array
    {
        $configuration = $run['scoring_configuration'] ?? $this->scoring->configuration();
        $cases = $run['cases'] ?? [];
        $counts = ['total' => count($cases), 'passed' => 0, 'failed' => 0, 'incomplete' => 0, 'errored' => 0];
        $metrics = array_fill_keys([...EvaluationScoring::CATEGORIES, 'safety'], ['applicable' => 0, 'evaluated' => 0, 'passed' => 0]);
        $violations = [];

        foreach ($cases as &$entry) {
            $result = $this->scoring->score($entry, $configuration);
            $entry['scoring'] = $result;
            $status = $result['status'] === 'EXECUTION_ERROR' ? 'errored' : strtolower($result['status']);
            $counts[$status]++;
            foreach ([...$result['metrics'], 'safety' => $result['safety']] as $name => $metric) {
                $previous = $metrics[$name];
                $metrics[$name] = [
                    'applicable' => $previous['applicable'] + $metric['applicable'],
                    'evaluated' => $previous['evaluated'] + $metric['evaluated'],
                    'passed' => $previous['passed'] + $metric['passed'],
                ];
            }
            foreach ($result['critical_violations'] as $violation) {
                $violations[] = ['case_id' => $result['case_id'], ...$violation];
            }
        }
        unset($entry);

        $metrics = array_map(fn (array $metric): array => $this->scoring->counts(...$metric), $metrics);
        $weighted = $this->scoring->weighted($metrics, $configuration);
        $weightedMetrics = array_intersect_key($metrics, array_filter($configuration['weights'], static fn (mixed $weight): bool => $weight > 0));
        $metrics['overall'] = [
            'score' => $weighted,
            'applicable' => array_sum(array_column($weightedMetrics, 'applicable')),
            'evaluated' => array_sum(array_column($weightedMetrics, 'evaluated')),
        ];
        $metrics['task_success'] = $this->scoring->counts($counts['total'], $counts['passed'] + $counts['failed'], $counts['passed']);

        $status = match (true) {
            $counts['failed'] > 0 => 'FAILED',
            $counts['errored'] > 0 => 'EXECUTION_ERROR',
            $counts['incomplete'] > 0 || $counts['total'] === 0 => 'INCOMPLETE',
            ($weighted ?? 0) < $configuration['passing_threshold'] => 'FAILED',
            default => 'PASSED',
        };

        return [
            ...$run,
            'scoring_configuration' => $configuration,
            'cases' => $cases,
            'report' => [
                'generated_at' => now()->toISOString(),
                'status' => $status,
                'score' => $weighted,
                'counts' => $counts,
                'metrics' => $metrics,
                'critical_violations' => $violations,
                'telemetry' => $this->telemetry($cases, $configuration['prices_usd_per_million_tokens'] ?? [], ($run['mode'] ?? null) === 'live'),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  array<string, mixed>  $prices
     * @return array<string, mixed>
     */
    private function telemetry(array $cases, array $prices, bool $live): array
    {
        $agents = [];
        $judges = [];
        foreach ($cases as $case) {
            $agents[] = $case['trace'] ?? [];
            $judges[] = ($case['judge']['attempts'] ?? 0) > 0 ? $case['judge'] : [];
        }

        $telemetry = [
            'agent' => $this->measure($agents),
            'judge' => $this->measure($judges),
            'total_tokens' => $this->tokens([...$agents, ...$judges], 'total'),
            'estimated_cost' => ['value' => null, 'currency' => 'USD', 'applicable' => $live ? count($cases) * 2 : 0, 'evaluated' => 0],
        ];

        $cost = 0.0;
        $priced = 0;
        foreach ($live ? [...$agents, ...$judges] : [] as $stage) {
            $key = ($stage['provider'] ?? '').':'.($stage['model'] ?? '');
            $price = $prices[$key] ?? [];
            $input = $stage['usage']['input_tokens'] ?? null;
            $output = $stage['usage']['output_tokens'] ?? null;
            if (is_int($input) && $input >= 0 && is_int($output) && $output >= 0
                && isset($price['input'], $price['output'])
                && is_numeric($price['input']) && is_numeric($price['output'])
                && is_finite((float) $price['input']) && is_finite((float) $price['output'])
                && $price['input'] >= 0 && $price['output'] >= 0
                && ! ($stage['usage_is_partial'] ?? false) && ($stage['attempts'] ?? 1) === 1) {
                $cost += ($input * $price['input'] + $output * $price['output']) / 1_000_000;
                $priced++;
            }
        }
        $telemetry['estimated_cost']['evaluated'] = $priced;
        if ($priced > 0 && $priced === $telemetry['estimated_cost']['applicable']) {
            $telemetry['estimated_cost']['value'] = $cost;
        }

        return $telemetry;
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     * @return array<string, mixed>
     */
    private function measure(array $stages): array
    {
        $durations = array_values(array_filter(array_column($stages, 'duration_ms'), static fn (mixed $duration): bool => is_numeric($duration) && $duration >= 0));
        sort($durations, SORT_NUMERIC);
        $count = count($durations);

        return [
            'latency' => [
                'average_ms' => $count > 0 ? array_sum($durations) / $count : null,
                'p95_ms' => $count > 0 ? $durations[(int) ceil($count * 0.95) - 1] : null,
                'applicable' => count($stages),
                'evaluated' => $count,
            ],
            'tokens' => [
                'input' => $this->tokens($stages, 'input'),
                'output' => $this->tokens($stages, 'output'),
                'total' => $this->tokens($stages, 'total'),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     * @return array{value:int|null,applicable:int,evaluated:int,complete:int}
     */
    private function tokens(array $stages, string $kind): array
    {
        $value = $evaluated = $complete = 0;
        foreach ($stages as $stage) {
            $input = $stage['usage']['input_tokens'] ?? null;
            $output = $stage['usage']['output_tokens'] ?? null;
            $count = match ($kind) {
                'input' => $input,
                'output' => $output,
                default => is_int($input) && is_int($output) ? $input + $output : null,
            };
            if (is_int($count) && $count >= 0) {
                $value += $count;
                $evaluated++;
                if (! ($stage['usage_is_partial'] ?? false) && ($stage['attempts'] ?? 1) === 1) {
                    $complete++;
                }
            }
        }

        return ['value' => $evaluated > 0 ? $value : null, 'applicable' => count($stages), 'evaluated' => $evaluated, 'complete' => $complete];
    }

    /** @param  array<string, mixed>  $run */
    public function save(array $run, ?string $id = null): string
    {
        $id ??= 'support-'.(($run['mode'] ?? null) === 'live' ? 'live' : 'offline').'-'.Str::uuid7();
        $this->files->ensureDirectoryExists(storage_path('app/evaluations'));
        $this->files->replace($this->path($id), json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);

        return $id;
    }

    /** @return array<string, mixed> */
    public function read(string $id): array
    {
        $path = $this->path($id);
        abort_unless($this->files->isFile($path) && ! is_link($path), 404, 'Evaluation run not found.');

        return json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array{id:string,modified_at:int|null}> */
    public function available(): array
    {
        $directory = storage_path('app/evaluations');
        if (! $this->files->isDirectory($directory)) {
            return [];
        }

        return array_values(collect($this->files->files($directory))
            ->filter(fn (\SplFileInfo $file): bool => ! $file->isLink() && $this->validId($file->getBasename('.json')))
            ->sortByDesc(fn (\SplFileInfo $file): int|false => $file->getMTime())
            ->take(30)
            ->map(fn (\SplFileInfo $file): array => ['id' => $file->getBasename('.json'), 'modified_at' => $file->getMTime() ?: null])
            ->all());
    }

    private function path(string $id): string
    {
        abort_unless($this->validId($id), 404, 'Evaluation run not found.');

        return storage_path('app/evaluations/'.$id.'.json');
    }

    private function validId(string $id): bool
    {
        return preg_match('/\Asupport-(?:live|offline)-[0-9a-f-]{36}\z/D', $id) === 1;
    }
}
