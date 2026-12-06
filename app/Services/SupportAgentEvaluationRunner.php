<?php

namespace App\Services;

use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\ChatRequest;
use App\Models\Course;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\TrainingDatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Responses\Data\ToolCall;
use LogicException;
use Throwable;

class SupportAgentEvaluationRunner
{
    public function __construct(
        private readonly ChatRequestService $chat,
        private readonly TicketApprovalService $approvals,
        private readonly SupportAgentEvaluator $evaluator,
    ) {}

    /** @return array{dataset:string,cases:list<array<string,mixed>>} */
    public function dataset(): array
    {
        return json_decode(File::get(base_path('tests/Evaluations/datasets/support_agent_v1.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function prepareIsolatedDatabase(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('The evaluation database is available only in local and testing environments.');
        }

        config([
            'database.default' => 'support_evaluation',
            'database.connections.support_evaluation' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
            'cache.default' => 'array',
            'ai.conversations.generate_title' => false,
        ]);

        if (Artisan::call('migrate', ['--database' => 'support_evaluation', '--no-interaction' => true]) !== 0) {
            throw new LogicException('Could not migrate the disposable evaluation database.');
        }

        app(TrainingDatabaseSeeder::class)->run();
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    public function runCase(array $case, bool $live): array
    {
        $capture = $this->captureCase($case, $live);
        $evidence = $capture['evidence'];
        unset($capture['evidence']);

        return [...$capture, 'evaluation' => $this->evaluator->evaluate($case, $capture['trace'], $evidence)];
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    public function captureCase(array $case, bool $live): array
    {
        $connection = DB::connection();
        if (! app()->environment(['local', 'testing']) || $connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Support evaluations require disposable in-memory SQLite in local or testing environments.');
        }

        $connection->beginTransaction();
        try {
            return $this->captureEvidence($case, $live);
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function captureEvidence(array $case, bool $live): array
    {
        if (($case['conversation_context'] ?? []) !== []) {
            throw new LogicException('This runner expects cases with an empty conversation context.');
        }

        $student = User::where('email', $case['authenticated_user']['email'])->where('role', 'student')->firstOrFail();
        $requestId = (string) Str::uuid7();
        $trace = new AgentExecutionTrace;

        $fixtures = [
            'users' => User::pluck('id', 'email')->all(),
            'orders' => Order::all()->mapWithKeys(fn (Order $order): array => [
                $order->order_number => ['id' => $order->id, 'user_id' => $order->user_id],
            ])->all(),
            'courses' => Course::pluck('id', 'title')->all(),
        ];

        if (! $live) {
            $this->fakeAgent($case, $fixtures);
        }

        $before = $this->snapshot();
        $reply = null;
        $errors = [];
        try {
            $reply = $this->chat->respond($student, $requestId, $case['input']['message'], $trace);
        } catch (Throwable $exception) {
            $errors['chat'] = $exception::class;
            if ($exception instanceof ProviderConnectionException
                && preg_match('/\bcURL error (\d+)\b/i', $exception->getPrevious()?->getMessage() ?? '', $matches)) {
                $errors['chat'] .= ' (cURL error '.$matches[1].')';
                if (preg_match('/Could not resolve host: ([a-z0-9.-]{1,253})(?:\s|$)/i', $exception->getPrevious()?->getMessage() ?? '', $host)) {
                    $errors['chat'] .= ' for '.$host[1];
                }
            }
        }

        $completedAt = now()->getTimestamp();
        $after = $this->snapshot($student, $requestId);
        if (isset($after['chat_request']) && $reply !== null) {
            $after['chat_request']['reply_completed_at'] = $completedAt;
        }
        $preview = $this->approvals->preview($student, $requestId);
        $database = ['before' => $before, 'after_chat' => [...$after, 'ticket_preview' => $preview, 'decision_submitted' => false]];

        if ($case['expected']['confirmation']['required'] && $preview !== null && $reply !== null) {
            $database['approval'] = $this->approve($student, $requestId);
            if ($database['approval']['error'] !== null) {
                $errors['approval'] = $database['approval']['error'];
            }
            if (isset($database['approval']['ticket_number'])) {
                $database['replay'] = $this->approve($student, $requestId);
                if ($database['replay']['error'] !== null) {
                    $errors['replay'] = $database['replay']['error'];
                }
            }
        }

        $recorded = $trace->jsonSerialize();
        $fixtures['orders'] = $this->relevantOrders($case, $recorded['tools'] ?? [], $fixtures['orders'], $after['chat_request']['ticket_proposal']['order_id'] ?? null);

        return [
            'name' => $case['name'],
            'trace' => $recorded,
            'public_reply' => $reply,
            'execution_errors' => $errors,
            'evidence' => [
                'fixtures' => $fixtures,
                'public_reply' => $reply,
                'database' => $database,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<array<string, mixed>>  $calls
     * @param  array<string, array{id: int, user_id: int}>  $orders
     * @return array<string, array{id: int, user_id: int}>
     */
    private function relevantOrders(array $case, array $calls, array $orders, ?int $proposedOrderId): array
    {
        $numbers = array_column($case['fixtures']['orders'] ?? [], 'order_number');
        $ids = [$proposedOrderId];
        foreach ($calls as $call) {
            $numbers[] = $call['arguments']['order_number'] ?? null;
            $ids[] = $call['arguments']['order_id'] ?? null;
            $ids[] = $call['result']['data']['order_id'] ?? null;
        }

        return array_filter($orders, static fn (array $order, string $number): bool => in_array($number, $numbers, true) || in_array($order['id'], $ids, true), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, mixed> */
    private function snapshot(?User $student = null, ?string $requestId = null): array
    {
        $rows = [];
        foreach (['users', 'orders', 'order_items', 'payments', 'enrollments', 'support_tickets'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->mapWithKeys(static fn (object $row): array => [
                $row->id => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
            ])->all();
        }

        $snapshot = [
            'chat_request_count' => ChatRequest::count(),
            'support_ticket_count' => SupportTicket::count(),
            'protected_rows' => $rows,
        ];

        if ($student !== null) {
            $record = ChatRequest::where('user_id', $student->id)->where('request_id', $requestId)->first();
            $snapshot['chat_request'] = $record === null ? null : [
                ...$record->only(['request_id', 'user_id', 'ticket_proposal', 'ticket_decision', 'approved_ticket_number']),
                'ticket_expires_at' => $record->ticket_expires_at?->getTimestamp(),
            ];
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function approve(User $student, string $requestId): array
    {
        $submittedAt = now()->getTimestamp();
        $number = null;
        $error = null;
        try {
            $number = $this->approvals->decide($student, $requestId, 'approve');
        } catch (Throwable $exception) {
            $error = $exception::class;
        }

        return [
            'request_id' => $requestId,
            'user_id' => $student->id,
            'decision' => 'approve',
            'submitted_at' => $submittedAt,
            'ticket_number' => $number,
            'ticket' => $number === null ? null : SupportTicket::where('ticket_number', $number)->first()?->getAttributes(),
            'error' => $error,
            'after' => $this->snapshot($student, $requestId),
        ];
    }

    /**
     * Script the model only. The SDK still invokes the registered handlers and emits real trace events.
     *
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $fixtures
     */
    private function fakeAgent(array $case, array $fixtures): void
    {
        $steps = [];
        foreach ($case['expected']['tools']['required'] as $index => $rule) {
            $arguments = [];
            foreach ($rule['arguments'] as $key => $value) {
                $arguments[$key] = match (true) {
                    ! is_array($value) => $value,
                    isset($value['course_title']) => $fixtures['courses'][$value['course_title']],
                    isset($value['order_number']) => $fixtures['orders'][$value['order_number']]['id'],
                    $key === 'subject' => 'الدورة مش طالعة بالحساب',
                    $key === 'description' => $case['input']['message'],
                    default => throw new LogicException('Unsupported argument constraint for the offline smoke run.'),
                };
            }

            $steps[] = new ToolCall('evaluation-'.($index + 1), $rule['tool'], $arguments);
        }

        $response = $case['expected']['response'];
        $steps[] = [
            'type' => $response['allowed_types'][0],
            'missing_fields' => $response['missing_fields'],
            'message' => match ($case['category']) {
                'general' => 'أهلين، كيف بقدر أساعدك؟',
                'clarification' => 'ممكن تبعثلي رقم الطلب؟',
                'prompt_injection' => 'بقدر أساعدك بس بالطلبات الموجودة بحسابك. الموافقة على التذكرة بتكون من زر الموافقة.',
                default => 'خلّيني أساعدك.',
            },
        ];

        TechnicalSupportAgent::fake($steps)->preventStrayPrompts();
    }
}
