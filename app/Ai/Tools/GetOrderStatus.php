<?php

namespace App\Ai\Tools;

use App\Models\OrderItem;
use App\Models\User;
use App\Services\AgentRunBudget;
use App\Services\OrderService;
use App\Traits\ToolResponseTrait;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class GetOrderStatus implements Tool
{
    use ToolResponseTrait;

    /** Bind the trusted user and the service used for ownership-scoped order lookups. */
    public function __construct(private readonly User $user, private readonly OrderService $orders, private readonly ?AgentRunBudget $budget = null) {}

    /** Describe the ownership-scoped order lookup available to the agent. */
    public function description(): string
    {
        return 'Get an order status and its courses for the current user using either the numeric order ID or the order number (for example ORD-108). Supply exactly one identifier and leave the other null. Returns order not found when the order is unavailable to this user.';
    }

    /** Return the owned order as JSON, without disclosing orders owned by other users. */
    public function handle(Request $request): string
    {
        if ($this->budget?->allowsTool() === false) {
            return $this->errorResponse('AGENT_LIMIT_REACHED', 'The support chat execution budget was reached.');
        }

        $request->validate([
            'order_id' => ['nullable', 'required_without:order_number', 'prohibits:order_number', 'integer', 'min:1'],
            'order_number' => ['nullable', 'required_without:order_id', 'prohibits:order_id', 'string', 'max:255'],
        ]);

        try {
            $order = $this->orders->findForUser(
                $this->user,
                $request->filled('order_id') ? $request->integer('order_id') : null,
                $request->filled('order_number') ? $request->string('order_number')->trim()->toString() : null,
            );
        } catch (ModelNotFoundException) {
            return $this->errorResponse('ORDER_NOT_FOUND', 'Order not found.');
        }

        return $this->successResponse([
            'order_id' => $order->id,
            'status' => $order->status,
            'courses' => $order->items->map(fn (OrderItem $item): array => [
                'course_id' => $item->course->id,
                'title' => $item->course->title,
            ])->values()->all(),
        ]);
    }

    /**
     * Accept exactly one order identifier while keeping user identity application-controlled.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->nullable()->description('Numeric order ID, or null when using order_number. Supply exactly one identifier.')->required(),
            'order_number' => $schema->string()->min(1)->max(255)->nullable()->description('Order number such as ORD-108, or null when using order_id. Supply exactly one identifier.')->required(),
        ];
    }
}
