<?php

namespace App\Ai\Tools;

use App\Models\User;
use App\Services\AgentRunBudget;
use App\Services\OrderService;
use App\Traits\ToolResponseTrait;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class CheckEnrollment implements Tool
{
    use ToolResponseTrait;

    /** Bind the trusted student for order and enrollment lookups. */
    public function __construct(private readonly User $user, private readonly OrderService $orders, private readonly ?AgentRunBudget $budget = null) {}

    /** Explain the identifiers required to check enrollment for a purchased course. */
    public function description(): string
    {
        return 'Check enrollment for a course included in an order owned by the current student. Use the numeric order and course IDs from GetOrderStatus.';
    }

    /** Check ownership and course membership before looking up the student's enrollment. */
    public function handle(Request $request): string
    {
        if ($this->budget?->allowsTool() === false) {
            return $this->errorResponse('AGENT_LIMIT_REACHED', 'The support chat execution budget was reached.');
        }

        $request->validate(['order_id' => 'required|integer|min:1', 'course_id' => 'required|integer|min:1']);
        try {
            $order = $this->orders->findForUser($this->user, $request->integer('order_id'));
        } catch (ModelNotFoundException) {
            return $this->errorResponse('ORDER_NOT_FOUND', 'Order not found.');
        }

        $courseId = $request->integer('course_id');
        if (! $order->items->contains('course_id', $courseId)) {
            return $this->errorResponse('COURSE_NOT_IN_ORDER', 'Course is not included in this order.');
        }
        $enrollment = $this->user->enrollments()->where('course_id', $courseId)->first();

        return $this->successResponse(['order_id' => $order->id, 'course_id' => $courseId, 'status' => $enrollment->status ?? 'missing']);
    }

    /** Require numeric IDs for the order and one of its courses. */
    public function schema(JsonSchema $schema): array
    {
        return ['order_id' => $schema->integer()->min(1)->required(), 'course_id' => $schema->integer()->min(1)->required()];
    }
}
