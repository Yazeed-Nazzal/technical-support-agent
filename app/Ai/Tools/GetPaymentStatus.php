<?php

namespace App\Ai\Tools;

use App\Models\Payment;
use App\Models\User;
use App\Services\AgentRunBudget;
use App\Services\PaymentService;
use App\Traits\ToolResponseTrait;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetPaymentStatus implements Tool
{
    use ToolResponseTrait;

    /** Bind the trusted user and service responsible for authorized payment lookups. */
    public function __construct(private readonly User $user, private readonly PaymentService $payments, private readonly ?AgentRunBudget $budget = null) {}

    /** Describe the payment history lookup available for the current user's orders. */
    public function description(): string
    {
        return 'Get the overall payment status and all payment attempt statuses for an order owned by the current user using its numeric order ID. Attempts are returned oldest first. An empty attempts list means no payment attempts exist. Returns order not found when the order is unavailable to this user.';
    }

    /** Return payment attempt statuses without exposing another user's payment information. */
    public function handle(Request $request): string
    {
        if ($this->budget?->allowsTool() === false) {
            return $this->errorResponse('AGENT_LIMIT_REACHED', 'The support chat execution budget was reached.');
        }

        $request->validate(['order_id' => ['required', 'integer', 'min:1']]);

        try {
            $attempts = $this->payments->getAttemptsForUser($this->user, $request->integer('order_id'));
        } catch (ModelNotFoundException) {
            return $this->errorResponse('ORDER_NOT_FOUND', 'Order not found.');
        }

        return $this->successResponse([
            'order_id' => $request->integer('order_id'),
            'status' => $this->payments->status($attempts),
            'attempts' => $attempts->map(fn (Payment $payment): array => ['status' => $payment->status])->values()->all(),
        ]);
    }

    /**
     * Accept an order ID while keeping user identity controlled by the application.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['order_id' => $schema->integer()->min(1)->required()];
    }
}
