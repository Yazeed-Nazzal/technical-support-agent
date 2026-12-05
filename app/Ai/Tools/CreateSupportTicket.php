<?php

namespace App\Ai\Tools;

use App\Models\User;
use App\Services\AgentRunBudget;
use App\Services\TicketApprovalService;
use App\Traits\ToolResponseTrait;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class CreateSupportTicket implements Tool
{
    use ToolResponseTrait;

    /** Bind the authenticated student and the service that creates their tickets. */
    public function __construct(private readonly User $user, private readonly TicketApprovalService $tickets, private readonly ?string $requestId = null, private readonly ?AgentRunBudget $budget = null) {}

    /** Explain which issue details the agent must extract before creating a ticket. */
    public function description(): string
    {
        return 'Prepare a ticket preview for the current student to approve. This tool does not create the ticket. Extract the category, priority, concise subject, and full issue description from the conversation, including relevant symptoms, student-reported facts, verified tool findings, and troubleshooting already tried. Ask for missing details rather than inventing facts. Supply a numeric order ID if known, otherwise null. Unknown or unowned orders are saved as null. User identity and ticket workflow fields are set by the application.';
    }

    /** Validate extracted details and prepare a preview for explicit student approval. */
    public function handle(Request $request): string
    {
        if ($this->budget?->allowsTool() === false) {
            return $this->errorResponse('AGENT_LIMIT_REACHED', 'The support chat execution budget was reached.');
        }

        $request->validate([
            'order_id' => ['nullable', 'integer', 'min:1'],
            'category' => ['required', 'string', 'in:payment_issue,enrollment_issue,order_issue,other'],
            'priority' => ['required', 'string', 'in:low,medium,high,critical'],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
        ]);
        if ($this->requestId === null) {
            return $this->errorResponse('CHAT_REQUIRED', 'A student chat request is required to prepare a ticket.');
        }

        $this->tickets->propose($this->user, $this->requestId, $request->filled('order_id') ? $request->integer('order_id') : null, [
            'category' => $request->string('category')->toString(), 'priority' => $request->string('priority')->toString(),
            'subject' => $request->string('subject')->trim()->toString(), 'description' => $request->string('description')->trim()->toString(),
        ]);

        return $this->successResponse(['status' => 'approval_required']);
    }

    /**
     * Expose only issue details; identity, assignment, status and resolution are not AI arguments.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->nullable()->description('Numeric order ID if known; otherwise null.')->required(),
            'category' => $schema->string()->enum(['payment_issue', 'enrollment_issue', 'order_issue', 'other'])->required(),
            'priority' => $schema->string()->enum(['low', 'medium', 'high', 'critical'])->description('Assess from the reported impact: low for minor questions, medium for ordinary issues, high for blocked learning or payments, critical for an urgent widespread outage.')->required(),
            'subject' => $schema->string()->min(1)->max(255)->description('A concise issue title, at most 255 characters.')->required(),
            'description' => $schema->string()->min(1)->max(10000)->description('Up to 10000 characters summarizing reported symptoms, expected behavior, relevant course/order/payment details, verified findings and steps already tried. Use student-facing language. Clearly distinguish reported claims from verified facts. Omit tool names, internal arguments and implementation details.')->required(),
        ];
    }
}
