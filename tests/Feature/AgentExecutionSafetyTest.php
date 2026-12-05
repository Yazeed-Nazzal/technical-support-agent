<?php

use App\Ai\Agents\TechnicalSupportAgent;
use App\Ai\Tools\GetOrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\AgentRunBudget;
use App\Services\OrderService;
use App\Services\VerifiedDiagnosis;
use Illuminate\Support\Str;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\Request;

/** Prevent additional tool work after the shared per-turn execution budget is spent. */
it('caps tool executions across the chat run', function (): void {
    $user = User::factory()->create();
    $order = Order::factory()->for($user)->create();
    $budget = new AgentRunBudget;
    $first = new GetOrderStatus($user, new OrderService, $budget);
    $second = new GetOrderStatus($user, new OrderService, $budget);
    $request = new Request(['order_id' => $order->id]);

    for ($index = 0; $index < 8; $index++) {
        expect(json_decode($first->handle($request), true)['success'])->toBeTrue();
    }

    expect(json_decode($second->handle($request), true)['error_code'])->toBe('AGENT_LIMIT_REACHED');
});

/** Propagate the remaining turn budget to the provider step. */
it('bounds the provider step timeout', function (): void {
    $step = new PendingStep(0, false, 'fake', 'fake', null, [], [], null, null, timeout: 60);

    (new AgentRunBudget)->handle($step, function (PendingStep $bounded): StepResult {
        expect($bounded->timeout)->toBeGreaterThan(0)->toBeLessThanOrEqual(30);

        return StepResult::stop();
    });
});

/** Present distinct verified payment and course statuses without inferring a cause. */
it('renders a multi-course diagnosis from successful tool results', function (): void {
    $results = [
        new ToolResult('1', 'GetPaymentStatus', [], ['success' => true, 'data' => ['order_id' => 2, 'status' => 'paid']]),
        new ToolResult('2', 'CheckEnrollment', [], ['success' => true, 'data' => ['order_id' => 2, 'course_id' => 7, 'status' => 'active']]),
        new ToolResult('3', 'CheckEnrollment', [], ['success' => true, 'data' => ['order_id' => 2, 'course_id' => 8, 'status' => 'missing']]),
    ];

    expect((new VerifiedDiagnosis)->render($results))->toBe("الدفع للطلب #2: ناجح\nالتسجيل بالدورة #7 (الطلب #2): فعّال\nالتسجيل بالدورة #8 (الطلب #2): ما لقينا تسجيل");
});

/** Keep unsupported model diagnoses out of the immediate reply and restored chat history. */
it('replaces an unverified diagnosis in chat and on reload', function (): void {
    TechnicalSupportAgent::fake([['type' => 'diagnosis', 'message' => 'Unverified payment claim', 'missing_fields' => []]])->preventStrayPrompts();

    $this->actingAs(User::factory()->create())->postJson(route('chat-store'), [
        'request_id' => (string) Str::uuid7(), 'message' => 'Check payment',
    ])->assertOk()->assertJsonMissing(['message' => 'Unverified payment claim']);

    $this->get(route('workspace'))->assertInertia(fn ($page) => $page->where('chatMessages.1.content', 'ما قدرت أتأكد من الحالة. جرّب تبعث رقم الطلب أو اسم الدورة.'));
});
