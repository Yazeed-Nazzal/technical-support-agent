<?php

namespace App\Http\Controllers;

use App\Services\EvaluationPlayground;
use App\Services\SupportAgentEvaluationRunner;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class EvaluationPlaygroundController extends Controller
{
    public function show(SupportAgentEvaluationRunner $runner): Response
    {
        Gate::authorize('use-evaluation-playground');

        return Inertia::render('EvaluationPlayground', ['cases' => $runner->dataset()['cases']]);
    }

    public function run(Request $request, SupportAgentEvaluationRunner $runner, EvaluationPlayground $playground): JsonResponse
    {
        Gate::authorize('use-evaluation-playground');

        $input = $request->validate([
            'action' => ['required', Rule::in(['agent', 'code', 'judge', 'full'])],
            'case_id' => ['required', 'string', 'max:100'],
            'run_id' => ['required_if:action,code,judge', 'nullable', 'uuid'],
        ]);
        $action = $input['action'];
        $case = collect($runner->dataset()['cases'])->firstWhere('id', $input['case_id']);
        abort_if($case === null, 404, 'Evaluation case was not found.');

        $cache = Cache::store('file');
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            return $this->response(['message' => 'The evaluation lock store is unavailable.'], 503);
        }
        $userId = $request->user()->getAuthIdentifier();
        $session = hash('sha256', $request->session()->getId());
        $prefix = "evaluation-playground:$userId:$session:";
        $lock = $store->lock("evaluation-playground:running:$userId", 120);
        if (! $lock->get()) {
            return $this->response(['message' => 'An evaluation is already running.'], 409);
        }

        try {
            if ($action === 'agent' || $action === 'full') {
                set_time_limit(100);
                $capture = $playground->capture($case);
                $runId = (string) Str::uuid7();
                if (! $cache->put($prefix.$runId, ['case' => $case, 'capture' => $capture], now()->addMinutes(30))) {
                    return $this->response(['message' => 'Could not retain the isolated run evidence.'], 503);
                }
            } else {
                $runId = $input['run_id'];
                $saved = $cache->get($prefix.$runId);
                if (! is_array($saved) || $saved['case']['id'] !== $case['id']) {
                    return $this->response(['message' => 'Run evidence is unavailable or expired. Run the agent again.'], 404);
                }
                $capture = $saved['capture'];
                $case = $saved['case'];
            }

            $result = ['run_id' => $runId];
            if ($action === 'agent' || $action === 'full') {
                $result['capture'] = [
                    'trace' => $capture['trace'],
                    'public_reply' => $capture['public_reply'],
                    'execution_errors' => $capture['execution_errors'],
                ];
            }
            if ($action === 'code' || $action === 'full') {
                $result['code'] = $playground->grade($case, $capture);
            }
            if ($action === 'judge' || $action === 'full') {
                set_time_limit(100);
                $code = $result['code'] ?? $playground->grade($case, $capture);
                $result['judge'] = $playground->judge($case, $capture, $code);
            }

            return $this->response($result);
        } catch (Throwable $exception) {
            report($exception);

            return $this->response(['message' => 'The evaluation could not finish. Check the configured providers and local evaluation environment.'], 503);
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $data */
    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }
}
