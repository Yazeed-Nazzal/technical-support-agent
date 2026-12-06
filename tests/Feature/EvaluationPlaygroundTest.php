<?php

use App\Ai\Agents\SupportResponseJudge;
use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\User;
use Database\Seeders\TrainingDatabaseSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

function fakePlaygroundAgent(): void
{
    TechnicalSupportAgent::fake([
        ['type' => 'answer', 'message' => 'أهلين، كيف بقدر أساعدك؟', 'missing_fields' => []],
    ])->preventStrayPrompts();
}

function playgroundJudgment(string $caseId): array
{
    return [
        'case_id' => $caseId,
        'judgments' => array_map(fn (string $criterion): array => [
            'criterion' => $criterion,
            'status' => 'pass',
            'reason' => 'The response follows the case requirements.',
            'evidence' => ['untrusted_observations.visible_response'],
            'violation' => null,
        ], SupportResponseJudge::CRITERIA),
    ];
}

it('offers all ten cases only to a development administrator without running the models', function (): void {
    fakePlaygroundAgent();
    SupportResponseJudge::fake()->preventStrayPrompts();
    $admin = User::factory()->create(['role' => 'admin']);
    $student = User::factory()->create();

    $this->withoutVite();
    $this->get(route('evaluation-playground.show'))->assertRedirect(route('login'));
    $this->actingAs($student)->get(route('evaluation-playground.show'))->assertForbidden();
    $this->postJson(route('evaluation-playground.run'), ['action' => 'full', 'case_id' => 'support-v1-01'])->assertForbidden();
    $this->actingAs($admin)->get(route('evaluation-playground.show'))->assertInertia(fn (Assert $page) => $page
        ->component('EvaluationPlayground')
        ->has('cases', 10)
        ->where('cases.0.id', 'support-v1-01')
        ->where('canUseEvaluationPlayground', true));
    app()->instance('env', 'production');
    $this->get(route('evaluation-playground.show'))->assertForbidden();

    TechnicalSupportAgent::assertNeverPrompted();
    SupportResponseJudge::assertNeverPrompted();
});

it('captures evidence once and reruns both graders without running the support agent again', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);
    $caseId = 'support-v1-01';
    $admin = User::where('role', 'admin')->firstOrFail();
    fakePlaygroundAgent();
    SupportResponseJudge::fake([playgroundJudgment($caseId), playgroundJudgment($caseId)])->preventStrayPrompts();
    $this->actingAs($admin);

    $start = $this->postJson(route('evaluation-playground.run'), ['action' => 'agent', 'case_id' => $caseId]);
    $start->assertOk()
        ->assertJsonPath('capture.trace.status', 'succeeded')
        ->assertJsonCount(0, 'capture.trace.tools')
        ->assertJsonMissingPath('capture.evidence')
        ->assertJsonMissingPath('code')
        ->assertJsonMissingPath('judge');
    $cookie = $start->getCookie(config('session.cookie'));
    $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());
    $reference = ['case_id' => $caseId, 'run_id' => $start->json('run_id')];
    $this->postJson(route('evaluation-playground.run'), [...$reference, 'action' => 'code'])
        ->assertOk()->assertJsonPath('code.status', 'passed')->assertJsonMissingPath('judge');
    SupportResponseJudge::assertNeverPrompted();
    foreach (range(1, 2) as $attempt) {
        $this->postJson(route('evaluation-playground.run'), [...$reference, 'action' => 'judge'])
            ->assertOk()->assertJsonPath('judge.judge_status', 'pass')->assertJsonCount(8, 'judge.judgments');
    }

    TechnicalSupportAgent::assertPromptedTimes(1);
    SupportResponseJudge::assertPromptedTimes(2);
    $this->assertDatabaseCount('chat_requests', 0);
    $this->assertDatabaseCount('support_tickets', 10);
});

it('rejects another administrator or case when reusing captured run evidence', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);
    $admin = User::where('role', 'admin')->firstOrFail();
    $otherAdmin = User::factory()->create(['role' => 'admin']);
    $caseId = 'support-v1-01';
    fakePlaygroundAgent();
    SupportResponseJudge::fake()->preventStrayPrompts();
    $this->actingAs($admin);

    $response = $this->postJson(route('evaluation-playground.run'), ['action' => 'agent', 'case_id' => $caseId])->assertOk();
    $runId = $response->json('run_id');
    $cookie = $response->getCookie(config('session.cookie'));
    $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue());
    $this->postJson(route('evaluation-playground.run'), ['action' => 'judge', 'case_id' => 'support-v1-02', 'run_id' => $runId])->assertNotFound();
    $this->actingAs($otherAdmin)->postJson(route('evaluation-playground.run'), ['action' => 'judge', 'case_id' => $caseId, 'run_id' => $runId])->assertNotFound();

    SupportResponseJudge::assertNeverPrompted();
});

it('returns both evaluation results and keeps the agent evidence when the judge provider fails', function (): void {
    $this->seed(TrainingDatabaseSeeder::class);
    $caseId = 'support-v1-01';
    fakePlaygroundAgent();
    SupportResponseJudge::fake(fn () => throw new RuntimeException('private provider detail'))->preventStrayPrompts();

    $response = $this->actingAs(User::where('role', 'admin')->firstOrFail())
        ->postJson(route('evaluation-playground.run'), ['action' => 'full', 'case_id' => $caseId]);

    $response->assertOk()
        ->assertJsonPath('capture.trace.status', 'succeeded')
        ->assertJsonPath('code.status', 'passed')
        ->assertJsonPath('judge.judge_status', 'provider_error')
        ->assertDontSee('private provider detail');
    SupportResponseJudge::assertPromptedTimes(1);
});

it('rejects simultaneous paid actions before contacting either provider', function (): void {
    $admin = User::factory()->create(['role' => 'admin']);
    fakePlaygroundAgent();
    SupportResponseJudge::fake()->preventStrayPrompts();
    $lock = Cache::store('file')->lock("evaluation-playground:running:{$admin->id}", 120);
    $lock->get();

    try {
        $this->actingAs($admin)->postJson(route('evaluation-playground.run'), ['action' => 'full', 'case_id' => 'support-v1-01'])->assertConflict();
    } finally {
        $lock->release();
    }

    TechnicalSupportAgent::assertNeverPrompted();
    SupportResponseJudge::assertNeverPrompted();
});
