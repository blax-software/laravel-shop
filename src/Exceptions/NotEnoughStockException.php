<?php

declare(strict_types=1);

namespace Blax\Shop\Exceptions;

use Exception;

/**
 * Thrown when a stock-consuming operation cannot proceed because the
 * available quantity is below the requested amount.
 *
 * Raised from {@see \Blax\Shop\Traits\HasStocks::decreaseStock()},
 * {@see \Blax\Shop\Traits\HasStocks::adjustStock()}, and
 * {@see \Blax\Shop\Models\ProductStock::claim()}.
 *
 * The message defaults to a generic phrase so the exception can be raised
 * with no arguments from helper paths; pass a richer message at the call
 * site when the calling context can describe the product, requested
 * quantity, or surrounding operation.
 */
class NotEnoughStockException extends Exception
{
    /** The most this cart can have of it; null when the thrower didn't say. */
    public ?int $available = null;

    /** What the cart already has of it. */
    public ?int $inCart = null;

    /** Pieces other carts keep right now: they may become free again. */
    public ?int $heldByOthers = null;

    public function __construct(
        string $message = 'Not enough stock available for the requested operation.',
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** A cart wants more than it can have, with the numbers a storefront needs to say so. */
    public static function forCart(string $product, int $available, int $inCart, int $heldByOthers): self
    {
        $e = new self("Only {$available} of '{$product}' available for this cart, {$inCart} in it, {$heldByOthers} in other carts.");
        $e->available = $available;
        $e->inCart = $inCart;
        $e->heldByOthers = $heldByOthers;

        return $e;
    }
}
