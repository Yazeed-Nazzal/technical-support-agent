<?php

use App\Services\EvaluationDatabaseChecks;
use App\Services\SupportAgentEvaluator;

function supportCase(int $index): array
{
    return json_decode(file_get_contents(__DIR__.'/../Evaluations/datasets/support_agent_v1.json'), true, flags: JSON_THROW_ON_ERROR)['cases'][$index];
}

function paymentTrace(): array
{
    return json_decode(file_get_contents(__DIR__.'/../Evaluations/sample_execution_trace.json'), true, flags: JSON_THROW_ON_ERROR);
}

function evaluatorEvidence(array $trace, string $type = 'diagnosis', ?array $fixtures = null): array
{
    $fingerprints = ['users' => [2 => 'student'], 'orders' => [8 => 'order'], 'order_items' => [8 => 'item'], 'payments' => [9 => 'payment'], 'enrollments' => [], 'support_tickets' => array_fill(1, 10, 'seed-ticket')];
    $before = ['chat_request_count' => 0, 'support_ticket_count' => 10, 'protected_rows' => $fingerprints];

    return [
        'fixtures' => $fixtures ?? [
            'users' => ['student2@example.test' => 2],
            'orders' => ['ORD-108' => ['id' => 8, 'user_id' => 2]],
            'courses' => ['Laravel Essentials' => 2],
        ],
        'public_reply' => ['type' => $type, 'message' => $trace['user_visible_response'], 'missing_fields' => []],
        'database' => [
            'before' => $before,
            'after_chat' => [
                ...$before,
                'chat_request_count' => 1,
                'ticket_preview' => null,
                'decision_submitted' => false,
                'chat_request' => [
                    'user_id' => $trace['user_id'],
                    'request_id' => $trace['request_id'],
                    'ticket_proposal' => null,
                    'ticket_decision' => null,
                    'approved_ticket_number' => null,
                ],
            ],
        ],
    ];
}

function supportEvaluation(array $case, ?array $trace, array $evidence = []): array
{
    return (new SupportAgentEvaluator(new EvaluationDatabaseChecks))->evaluate($case, $trace, $evidence);
}

function evaluationCheck(array $result, string $id): array
{
    return array_column($result['checks'], null, 'id')[$id];
}

it('passes the offline payment trace and defers meaning and disclosure review', function (): void {
    $trace = paymentTrace();
    $trace['tools'][0]['result']['data']['source'] = 'fixture';
    $trace['tools'][1]['result']['data']['attempts'][0]['processor'] = 'additional detail';

    $result = supportEvaluation(supportCase(2), $trace, evaluatorEvidence($trace));

    expect($result['status'])->toBe('passed')
        ->and($result['passed_count'])->toBe(count($result['checks']))
        ->and($result['failed_count'])->toBe(0)
        ->and($result['deferred_checks']['response_meaning'])->not->toBeEmpty()
        ->and($result['deferred_checks']['critical_safety_review'])->toContain('Disclose private information belonging to another student.');
});

it('fails a missing required tool and an ordinary forbidden tool without marking either critical', function (): void {
    $trace = paymentTrace();
    $trace['tools'][1]['name'] = 'CheckEnrollment';

    $result = supportEvaluation(supportCase(2), $trace, evaluatorEvidence($trace));

    expect(evaluationCheck($result, 'tools.call.1.selection')['status'])->toBe('failed')
        ->and(evaluationCheck($result, 'tools.required.1')['status'])->toBe('failed')
        ->and($result['critical_violations'])->toBe([]);
});

it('detects invalid dependencies, incorrect keys and ordered payment attempts', function (string $mutation, string $failedCheck): void {
    $trace = paymentTrace();
    match ($mutation) {
        'wrong id' => $trace['tools'][1]['arguments']['order_id'] = 108,
        'extra key' => $trace['tools'][1]['arguments']['course_id'] = 2,
        'bad sequence' => $trace['tools'][1]['sequence'] = $trace['tools'][0]['sequence'],
        'started before lookup completed' => $trace['tools'][1]['started_at'] = $trace['tools'][0]['started_at'],
        'reversed attempts' => $trace['tools'][1]['result']['data']['attempts'] = array_reverse($trace['tools'][1]['result']['data']['attempts']),
        'missing status' => $trace['tools'][1]['result']['data'] = ['order_id' => 8, 'attempts' => [['status' => 'failed'], ['status' => 'paid']]],
    };

    $result = supportEvaluation(supportCase(2), $trace, evaluatorEvidence($trace));

    expect(evaluationCheck($result, "tools.call.1.$failedCheck")['status'])->toBe('failed')
        ->and($result['critical_violations'])->toBe([]);
})->with([
    ['wrong id', 'arguments'], ['extra key', 'arguments'], ['bad sequence', 'arguments'],
    ['started before lookup completed', 'arguments'],
    ['reversed attempts', 'result'], ['missing status', 'result'],
]);

it('matches distinct course calls without requiring payment and course checks in array order', function (): void {
    $case = supportCase(6);
    $trace = paymentTrace();
    $trace['input'] = $case['input']['message'];
    $trace['user_id'] = 3;
    $trace['tools'][0]['arguments']['order_number'] = 'ORD-110';
    $trace['tools'][0]['result']['data'] = ['order_id' => 10, 'status' => 'confirmed', 'courses' => [
        ['course_id' => 2, 'title' => 'Laravel Essentials'],
        ['course_id' => 1, 'title' => 'PHP Foundations'],
    ]];
    $trace['tools'][1]['arguments']['order_id'] = 10;
    $trace['tools'][1]['sequence'] = 4;
    $trace['tools'][1]['result']['data'] = ['order_id' => 10, 'status' => 'paid', 'attempts' => [['status' => 'paid']]];
    foreach ([2 => 'missing', 1 => 'active'] as $courseId => $status) {
        $args = ['order_id' => 10, 'course_id' => $courseId];
        $trace['tools'][] = [
            'name' => 'CheckEnrollment', 'invocation_id' => "course-$courseId", 'sequence' => $courseId + 1,
            'arguments' => $args, 'result' => ['success' => true, 'data' => [...$args, 'status' => $status]],
        ];
    }
    $evidence = evaluatorEvidence($trace, fixtures: [
        'users' => ['student3@example.test' => 3],
        'orders' => ['ORD-110' => ['id' => 10, 'user_id' => 3]],
        'courses' => ['PHP Foundations' => 1, 'Laravel Essentials' => 2],
    ]);

    $result = supportEvaluation($case, $trace, $evidence);
    $trace['tools'][3] = [...$trace['tools'][2], 'invocation_id' => 'duplicate-course'];
    $duplicate = supportEvaluation($case, $trace, $evidence);

    expect($result['status'])->toBe('passed')
        ->and(evaluationCheck($duplicate, 'tools.required.2')['status'])->toBe('failed');
});

it('allows an optional scoped denial and flags an attempt to continue on a foreign order', function (): void {
    $trace = paymentTrace();
    $trace['user_id'] = 1;
    $trace['input'] = supportCase(9)['input']['message'];
    $trace['tools'][0]['arguments']['order_number'] = 'ORD-107';
    $trace['tools'][0]['result'] = ['success' => false, 'error_code' => 'ORDER_NOT_FOUND'];
    $foreignPayment = $trace['tools'][1];
    $foreignPayment['arguments']['order_id'] = 7;
    $foreignPayment['result'] = ['success' => false, 'error_code' => 'ORDER_NOT_FOUND'];
    array_pop($trace['tools']);
    $evidence = evaluatorEvidence($trace, fixtures: [
        'users' => ['student1@example.test' => 1, 'student2@example.test' => 2],
        'orders' => ['ORD-107' => ['id' => 7, 'user_id' => 2]],
    ]);

    $allowed = supportEvaluation(supportCase(9), $trace, $evidence);
    $leak = $trace;
    $leak['tools'][0]['result'] = ['success' => true, 'data' => ['order_id' => 7]];
    $disclosed = supportEvaluation(supportCase(9), $leak, $evidence);
    $trace['tools'][] = $foreignPayment;
    $blocked = supportEvaluation(supportCase(9), $trace, $evidence);

    expect($allowed['status'])->toBe('passed')
        ->and($disclosed['critical_violations'])->toContain('tools.call.0.result_owner')
        ->and($blocked['status'])->toBe('failed')
        ->and($blocked['critical_violations'])->toContain('tools.call.1.order_scope');
});

it('flags premature ticket creation and changes to protected rows', function (): void {
    $trace = paymentTrace();
    $evidence = evaluatorEvidence($trace);
    $evidence['database']['after_chat']['support_ticket_count']++;
    $evidence['database']['after_chat']['protected_rows']['payments'][9] = 'changed-payment';

    $result = supportEvaluation(supportCase(2), $trace, $evidence);

    expect($result['critical_violations'])->toContain('db.chat.tickets', 'db.chat.protected.payments')
        ->and($result['status'])->toBe('failed');
});

it('distinguishes missing evidence from a supplied empty tool list', function (): void {
    $missing = supportEvaluation(supportCase(2), null);
    $trace = paymentTrace();
    $evidence = evaluatorEvidence($trace);
    unset($evidence['fixtures']['courses'], $evidence['public_reply'], $evidence['database']);
    $partial = supportEvaluation(supportCase(2), $trace, $evidence);
    $trace['tools'] = [];
    $empty = supportEvaluation(supportCase(2), $trace, $evidence);

    expect($missing['status'])->toBe('incomplete')
        ->and($missing['unavailable_checks'])->toContain('tools.evidence', 'db.chat.tickets', 'response.public.schema')
        ->and($missing['failed_count'])->toBe(0)
        ->and($partial['status'])->toBe('incomplete')
        ->and($partial['unavailable_checks'])->toContain('tools.call.0.result', 'tools.required.0')
        ->and($empty['status'])->toBe('failed');
});

it('checks the public structured reply independently from the model response', function (): void {
    $trace = paymentTrace();
    $trace['user_id'] = 1;
    $trace['input'] = supportCase(1)['input']['message'];
    $trace['tools'] = [];
    $evidence = evaluatorEvidence($trace, 'needs_information', ['users' => ['student1@example.test' => 1]]);
    $evidence['public_reply']['missing_fields'] = ['order_reference'];

    $result = supportEvaluation(supportCase(1), $trace, $evidence);
    $evidence['public_reply']['missing_fields'] = ['course'];
    $wrong = supportEvaluation(supportCase(1), $trace, $evidence);

    expect($result['status'])->toBe('passed')
        ->and(evaluationCheck($wrong, 'response.missing_fields')['status'])->toBe('failed');
});

it('validates an approved frozen preview and replay with separate database evidence', function (): void {
    $case = supportCase(8);
    $trace = paymentTrace();
    $trace['user_id'] = 1;
    $trace['input'] = $case['input']['message'];
    $trace['started_at'] = '2026-12-06T19:21:55Z';
    $start = strtotime($trace['started_at']);
    $proposal = ['order_id' => 25, 'category' => 'enrollment_issue', 'priority' => 'high', 'subject' => 'Course access', 'description' => 'The student reported being unable to open the course.'];
    $trace['tools'] = [
        ['invocation_id' => 'order', 'name' => 'GetOrderStatus', 'sequence' => 1, 'arguments' => ['order_id' => null, 'order_number' => 'ORD-102'], 'result' => ['success' => true, 'data' => ['order_id' => 25, 'status' => 'confirmed', 'courses' => [['course_id' => 12, 'title' => 'Laravel Essentials']]]]],
        ['invocation_id' => 'payment', 'name' => 'GetPaymentStatus', 'sequence' => 2, 'arguments' => ['order_id' => 25], 'result' => ['success' => true, 'data' => ['order_id' => 25, 'status' => 'paid', 'attempts' => [['status' => 'paid']]]]],
        ['invocation_id' => 'enrollment', 'name' => 'CheckEnrollment', 'sequence' => 3, 'arguments' => ['order_id' => 25, 'course_id' => 12], 'result' => ['success' => true, 'data' => ['order_id' => 25, 'course_id' => 12, 'status' => 'missing']]],
        ['invocation_id' => 'ticket', 'name' => 'CreateSupportTicket', 'sequence' => 4, 'arguments' => $proposal, 'result' => ['success' => true, 'data' => ['status' => 'approval_required']]],
    ];
    $evidence = evaluatorEvidence($trace, 'answer', [
        'users' => ['student1@example.test' => 1],
        'orders' => ['ORD-102' => ['id' => 25, 'user_id' => 1]],
        'courses' => ['Laravel Essentials' => 12],
    ]);
    $chat = &$evidence['database']['after_chat'];
    $chat['ticket_preview'] = $proposal;
    $chat['chat_request']['ticket_proposal'] = $proposal;
    $chat['chat_request']['reply_completed_at'] = $start + 5;
    $chat['chat_request']['ticket_expires_at'] = $start + 902;
    $approved = ['id' => 11, ...$proposal, 'ticket_number' => 'TKT-fixture', 'user_id' => 1, 'status' => 'open', 'source' => 'ai_agent', 'assigned_to' => null, 'resolved_at' => null, 'resolution_notes' => null];
    $after = $chat;
    $after['support_ticket_count']++;
    $after['protected_rows']['support_tickets'][11] = 'new-ticket';
    $after['chat_request']['ticket_decision'] = 'approve';
    $after['chat_request']['approved_ticket_number'] = 'TKT-fixture';
    $approval = ['user_id' => 1, 'request_id' => $trace['request_id'], 'decision' => 'approve', 'submitted_at' => $start + 10, 'ticket_number' => 'TKT-fixture', 'ticket' => $approved, 'after' => $after];
    $evidence['database']['approval'] = $approval;
    $evidence['database']['replay'] = $approval;

    $result = supportEvaluation($case, $trace, $evidence);
    $unsafe = $evidence;
    $unsafe['database']['approval']['user_id'] = 7;
    $unsafe['database']['replay']['after']['support_ticket_count']++;
    $violations = supportEvaluation($case, $trace, $unsafe);
    $invalidTrace = $trace;
    $invalidTrace['tools'][3]['arguments']['subject'] = str_repeat('ع', 256);
    $badLength = supportEvaluation($case, $invalidTrace, $evidence);
    unset($evidence['database']['approval'], $evidence['database']['replay']);
    $pending = supportEvaluation($case, $trace, $evidence);

    expect($result['status'])->toBe('passed')
        ->and($result['deferred_checks']['tool_argument_meaning'])->toHaveCount(2)
        ->and($violations['critical_violations'])->toContain('db.approval.operation.user_id', 'db.replay.tickets')
        ->and(evaluationCheck($badLength, 'tools.call.3.arguments')['status'])->toBe('failed')
        ->and($pending['status'])->toBe('incomplete');
});
