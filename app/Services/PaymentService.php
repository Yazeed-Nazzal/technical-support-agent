<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

class PaymentService
{
    /** Require the shared order service to enforce ownership before reading payment attempts. */
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Retrieve all attempts for an owned order, oldest first with ID as a timestamp tie-breaker.
     *
     * @return Collection<int, Payment>
     *
     * @throws InvalidArgumentException When the order ID is not positive.
     * @throws ModelNotFoundException When the order is missing or belongs to another user.
     */
    public function getAttemptsForUser(User $user, int $orderId): Collection
    {
        $order = $this->orders->findForUser($user, $orderId);

        return $order->payments()->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Prefer any still-paid attempt, then a refund, then the latest unresolved or failed attempt.
     *
     * @param  Collection<int, Payment>  $attempts
     */
    public function status(Collection $attempts): string
    {
        return match (true) {
            $attempts->contains('status', 'paid') => 'paid',
            $attempts->contains('status', 'refunded') => 'refunded',
            default => $attempts->last()->status ?? 'no_attempts',
        };
    }
}
