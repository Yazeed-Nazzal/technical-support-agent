<?php

namespace App\Http\Controllers;

use App\Services\EvaluationReports;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EvaluationReportController extends Controller
{
    public function show(EvaluationReports $reports, ?string $run = null): Response
    {
        Gate::authorize('use-evaluation-playground');
        $runs = $reports->available();
        $run ??= $runs[0]['id'] ?? null;
        $saved = $run === null ? null : $reports->read($run);

        return Inertia::render('EvaluationReport', [
            'runs' => $runs,
            'selectedRun' => $run,
            'run' => $saved === null ? null : (isset($saved['report']) ? $saved : $reports->build($saved)),
        ]);
    }
}
