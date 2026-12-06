<?php

use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\User;
use App\Services\AgentExecutionTrace;
use App\Services\ChatRequestService;
use App\Services\PaymentService;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\StructuredTextResponse;

beforeEach(function (): void {
    config()->set('ai.conversations.generate_title', false);
});

it('records a greeting and keeps a replay out of the execution trace', function (): void {
    $student = User::factory()->create();
    $requestId = (string) Str::uuid7();
    $input = 'مرحبا، يعطيكم العافية!';
    $modelReply = ['type' => 'answer', 'message' => 'أهلين، كيف بقدر أساعدك؟', 'missing_fields' => []];
    $providerReply = new StructuredTextResponse($modelReply, '', new TextUsage(22, 9), new Meta('openai', 'fixture-model'));
    TechnicalSupportAgent::fake([$providerReply])->preventStrayPrompts();
    $trace = new AgentExecutionTrace;
    $replay = new AgentExecutionTrace;
    $chat = app(ChatRequestService::class);

    $reply = $chat->respond($student, $requestId, $input, $trace);
    expect($chat->respond($student, $requestId, $input, $replay))->toBe($reply);

    $data = json_decode(json_encode($trace, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($data['trace_id'])->toBeUuid()
        ->and($data['request_id'])->toBe($requestId)
        ->and($data['conversation_id'])->not->toBeNull()
        ->and($data['user_id'])->toBe($student->id)
        ->and($data['input'])->toBe($input)
        ->and($data['provider'])->toBe('openai')
        ->and($data['model'])->toBe('fixture-model')
        ->and($data['started_at'])->not->toBeNull()
        ->and($data['completed_at'])->not->toBeNull()
        ->and($data['duration_ms'])->toBeGreaterThan(0)
        ->and($data['status'])->toBe('succeeded')
        ->and($data['structured_response'])->toBe($modelReply)
        ->and($data['user_visible_response'])->toBe($reply['message'])
        ->and($data['usage'])->toBe((new TextUsage(22, 9))->toArray())
        ->and($data['usage_is_partial'])->toBeFalse()
        ->and($data['tools'])->toBe([])
        ->and($replay->jsonSerialize())->toBeNull();
    TechnicalSupportAgent::assertPromptedTimes(1);
});

it('captures real tool arguments and results including repeated calls', function (): void {
    $student = User::factory()->create();
    $order = Order::factory()->for($student)->create();
    $active = OrderItem::factory()->for($order)->create();
    $missing = OrderItem::factory()->for($order)->create();
    Enrollment::factory()->for($student)->for($active->course)->create(['status' => 'active']);
    Payment::factory()->for($order)->create(['status' => 'paid']);
    $arguments = ['order_id' => $order->id, 'order_number' => null];
    $activeArguments = ['order_id' => $order->id, 'course_id' => $active->course_id];
    $missingArguments = ['order_id' => $order->id, 'course_id' => $missing->course_id];
    $modelReply = ['type' => 'diagnosis', 'message' => 'رح أساعدك تتأكد من التسجيل.', 'missing_fields' => []];
    TechnicalSupportAgent::fake([
        new ToolCall('order', 'GetOrderStatus', $arguments),
        new ToolCall('payment', 'GetPaymentStatus', ['order_id' => $order->id]),
        new ToolCall('first-course', 'CheckEnrollment', $activeArguments),
        new ToolCall('second-course', 'CheckEnrollment', $missingArguments),
        $modelReply,
    ])->preventStrayPrompts();
    $trace = new AgentExecutionTrace;

    $reply = app(ChatRequestService::class)->respond($student, (string) Str::uuid7(), 'تأكدلي من الدفع والتسجيل بالدورتين.', $trace);

    $data = $trace->jsonSerialize();
    $tools = $data['tools'];
    expect(array_column($tools, 'name'))->toBe(['GetOrderStatus', 'GetPaymentStatus', 'CheckEnrollment', 'CheckEnrollment'])
        ->and(array_column($tools, 'sequence'))->toBe([1, 2, 3, 4])
        ->and(array_unique(array_column($tools, 'invocation_id')))->toHaveCount(4)
        ->and(array_column($tools, 'arguments'))->toBe([$arguments, ['order_id' => $order->id], $activeArguments, $missingArguments])
        ->and(array_column($tools, 'status'))->toBe(array_fill(0, 4, 'succeeded'))
        ->and($tools[0]['result']['data']['courses'])->toHaveCount(2)
        ->and($tools[1]['result'])->toBe(['success' => true, 'data' => ['order_id' => $order->id, 'status' => 'paid', 'attempts' => [['status' => 'paid']]]])
        ->and($tools[2]['result'])->toBe(['success' => true, 'data' => [...$activeArguments, 'status' => 'active']])
        ->and($tools[3]['result'])->toBe(['success' => true, 'data' => [...$missingArguments, 'status' => 'missing']])
        ->and($tools[3]['started_at'])->not->toBeNull()
        ->and($tools[3]['completed_at'])->not->toBeNull()
        ->and($tools[3]['duration_ms'])->toBeGreaterThan(0)
        ->and($data['structured_response'])->toBe($modelReply)
        ->and($data['user_visible_response'])->toBe($reply['message'])
        ->and($reply['message'])->not->toBe($modelReply['message'])
        ->and($data['usage'])->toBeNull();
});

it('captures business errors, validation failures and thrown tool exceptions', function (): void {
    $student = User::factory()->create();
    $otherOrder = Order::factory()->create();
    $this->mock(PaymentService::class)->shouldReceive('getAttemptsForUser')->once()
        ->andThrow(new RuntimeException('password=private-exception-detail'));
    TechnicalSupportAgent::fake([
        new ToolCall('unowned', 'GetOrderStatus', ['order_id' => $otherOrder->id]),
        new ToolCall('invalid', 'CheckEnrollment', ['order_id' => 0]),
        new ToolCall('exception', 'GetPaymentStatus', ['order_id' => 1, 'api_key' => 'private-argument']),
        ['type' => 'answer', 'message' => 'ما قدرت أتأكد.', 'missing_fields' => []],
    ])->preventStrayPrompts();
    $trace = new AgentExecutionTrace;

    app(ChatRequestService::class)->respond($student, (string) Str::uuid7(), 'مرحبا password=private-input', $trace);

    $tools = $trace->jsonSerialize()['tools'];
    expect(array_column($tools, 'status'))->toBe(['failed', 'failed', 'failed'])
        ->and($tools[0]['error'])->toBe(['code' => 'ORDER_NOT_FOUND'])
        ->and($tools[0]['result']['success'])->toBeFalse()
        ->and($tools[1]['error'])->toBe(['code' => 'unstructured_tool_result'])
        ->and($tools[1]['result'])->toBeString()
        ->and($tools[2]['error'])->toBe(['exception_type' => RuntimeException::class])
        ->and($tools[2]['result'])->toBeNull()
        ->and($tools[2]['arguments']['api_key'])->toBe('[REDACTED]')
        ->and(json_encode($trace, JSON_THROW_ON_ERROR))->not->toContain('private-exception-detail', 'private-argument', 'private-input');
});

it('preserves completed tools when the agent fails and isolates the next execution', function (): void {
    $firstStudent = User::factory()->create();
    $secondStudent = User::factory()->create();
    $order = Order::factory()->for($firstStudent)->create();
    $firstTrace = new AgentExecutionTrace;
    $this->app->instance(AgentExecutionTrace::class, $firstTrace);
    TechnicalSupportAgent::fake([
        new ToolCall('order', 'GetOrderStatus', ['order_id' => $order->id]),
        fn () => throw new RuntimeException('private provider response'),
    ])->preventStrayPrompts();

    $response = $this->actingAs($firstStudent)->postJson(route('chat-store'), [
        'request_id' => (string) Str::uuid7(),
        'message' => 'شيّكلي على طلبي.',
    ]);
    TechnicalSupportAgent::fake([['type' => 'answer', 'message' => 'أهلين!', 'missing_fields' => []]])->preventStrayPrompts();
    $secondTrace = new AgentExecutionTrace;
    app(ChatRequestService::class)->respond($secondStudent, (string) Str::uuid7(), 'أهلين', $secondTrace);

    $response->assertServiceUnavailable()->assertJsonMissingPath('trace_id');
    $failed = $firstTrace->jsonSerialize();
    $next = $secondTrace->jsonSerialize();
    expect($failed['status'])->toBe('failed')
        ->and($failed['error'])->toBe(['exception_type' => RuntimeException::class])
        ->and($failed['structured_response'])->toBeNull()
        ->and($failed['completed_at'])->not->toBeNull()
        ->and($failed['user_visible_response'])->toBe($response->json('message'))
        ->and($failed['tools'])->toHaveCount(1)
        ->and($failed['tools'][0]['status'])->toBe('succeeded')
        ->and($failed['user_id'])->toBe($firstStudent->id)
        ->and($next['user_id'])->toBe($secondStudent->id)
        ->and($next['trace_id'])->not->toBe($failed['trace_id'])
        ->and($next['status'])->toBe('succeeded')
        ->and($next['error'])->toBeNull()
        ->and($next['tools'])->toBe([]);
});

it('traces the ticket preview without creating a ticket', function (): void {
    $student = User::factory()->create();
    $arguments = [
        'order_id' => null,
        'category' => 'other',
        'priority' => 'medium',
        'subject' => 'مشكلة بالموقع',
        'description' => 'الطالب أفاد بأن الصفحة لا تفتح.',
    ];
    TechnicalSupportAgent::fake([
        new ToolCall('preview', 'CreateSupportTicket', $arguments),
        ['type' => 'answer', 'message' => 'راجع التفاصيل.', 'missing_fields' => []],
    ])->preventStrayPrompts();
    $trace = new AgentExecutionTrace;
    $this->app->instance(AgentExecutionTrace::class, $trace);

    $response = $this->actingAs($student)->postJson(route('chat-store'), [
        'request_id' => (string) Str::uuid7(),
        'message' => 'افتحلي تذكرة، الصفحة مش راضية تفتح.',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.ticket_preview.subject', $arguments['subject'])
        ->assertJsonMissingPath('data.trace_id');
    $this->assertDatabaseCount('support_tickets', 0);
    $data = $trace->jsonSerialize();
    expect($data['tools'][0]['result'])->toBe(['success' => true, 'data' => ['status' => 'approval_required']])
        ->and($data['user_visible_response'])->toBe($response->json('data.reply'));
});
