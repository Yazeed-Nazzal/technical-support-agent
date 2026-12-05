<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

class OrderService
{
    /**
     * Retrieve an owned order and its courses using exactly one ID or order number.
     *
     * @throws InvalidArgumentException When neither or both identifiers are supplied, or an identifier is invalid.
     * @throws ModelNotFoundException When the order is missing or belongs to another user.
     */
    public function findForUser(User $user, ?int $orderId = null, ?string $orderNumber = null): Order
    {
        if (($orderId === null) === ($orderNumber === null)) {
            throw new InvalidArgumentException('Supply exactly one order ID or order number.');
        }
        if ($orderId !== null && $orderId < 1) {
            throw new InvalidArgumentException('The order ID must be a positive integer.');
        }

        if ($orderNumber !== null && trim($orderNumber) === '') {
            throw new InvalidArgumentException('The order number must not be empty.');
        }

        $query = $user->orders()->with('items.course');

        return $orderId !== null ? $query->findOrFail($orderId) : $query->where('order_number', trim($orderNumber))->firstOrFail();
    }
}
