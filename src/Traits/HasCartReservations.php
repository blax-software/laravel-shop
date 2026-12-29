<?php

declare(strict_types=1);

namespace Blax\Shop\Traits;

use Blax\Shop\Enums\StockStatus;
use Blax\Shop\Enums\StockType;
use Blax\Shop\Events\StockDecreased;
use Blax\Shop\Events\StockIncreased;
use Blax\Shop\Models\Cart;
use Blax\Shop\Models\ProductPurchase;
use Blax\Shop\Services\StockLevels;
use Illuminate\Support\Facades\DB;

/**
 * The product's side of `shop.cart.reservation`: what is on the shelf, what sits in
 * carts, what is free, and taking pieces out for good once they are paid for.
 *
 * Works on top of {@see HasStocks}. For lists of products read {@see StockLevels}
 * once instead of asking every product.
 */
trait HasCartReservations
{
    /** Pieces of this product can be kept for a cart: it is counted, and it is not booked, lent or pooled. */
    public function canBeHeldInCarts(): bool
    {
        return (bool) $this->manage_stock && ! $this->isPool() && ! $this->isBooking() && ! $this->isLoanable();
    }

    public function stockLevels(?Cart $except = null): StockLevels
    {
        return StockLevels::for([$this], $except);
    }

    /** Does every option (price) of this product have its own number? */
    public function countsStockPerOption(): bool
    {
        return $this->stockLevels()->perOption($this);
    }

    /** Pieces there are, no matter what sits in carts: of one option, or of the whole product. */
    public function stockOf(?string $priceId = null): int
    {
        return $this->stockLevels()->stock($this, $priceId);
    }

    /** Pieces kept for carts right now. */
    public function heldInCarts(?string $priceId = null, ?Cart $except = null): int
    {
        return $this->stockLevels($except)->held($this, $priceId);
    }

    /** Pieces a buyer can still get; with `$for`, what that cart may hold in total. */
    public function freeStock(?string $priceId = null, ?Cart $for = null): int
    {
        return $this->stockLevels($for)->free($this, $priceId);
    }

    /**
     * Take the pieces of a paid purchase out of stock. Safe to call twice: what this
     * purchase already took stays taken. Takes what is there when that is too little.
     *
     * @return int pieces that were paid for but are not there
     */
    public function takeStockForPurchase(ProductPurchase $purchase): int
    {
        if (! $this->manage_stock) {
            return 0;
        }

        return DB::transaction(function () use ($purchase) {
            static::query()->withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->first();

            $levels = $this->stockLevels();
            $price = $purchase->price_id && $levels->perOption($this) ? (string) $purchase->price_id : null;
            $wanted = (int) $purchase->quantity - $this->stockTakenBy($purchase);
            $taken = min($wanted, $levels->stock($this, $price));

            if ($taken > 0) {
                $this->bookForPurchase($purchase, -$taken, $price, StockType::DECREASE);
            }

            return max(0, $wanted - $taken);
        });
    }

    /**
     * Put back what a purchase took, e.g. when its payment failed after all.
     *
     * @return int pieces put back
     */
    public function returnStockOfPurchase(ProductPurchase $purchase): int
    {
        if (! $this->manage_stock) {
            return 0;
        }

        return DB::transaction(function () use ($purchase) {
            static::query()->withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->first();

            if (($taken = $this->stockTakenBy($purchase)) > 0) {
                $price = $purchase->price_id && $this->countsStockPerOption() ? (string) $purchase->price_id : null;
                $this->bookForPurchase($purchase, $taken, $price, StockType::RETURN);
            }

            return max(0, $taken);
        });
    }

    /** Pieces the ledger shows as gone for this purchase. */
    public function stockTakenBy(ProductPurchase $purchase): int
    {
        return -(int) $this->stocks()->withoutGlobalScope('willExpire')
            ->where('reference_type', get_class($purchase))
            ->where('reference_id', $purchase->getKey())
            ->where('status', StockStatus::COMPLETED->value)
            ->sum('quantity');
    }

    private function bookForPurchase(ProductPurchase $purchase, int $change, ?string $priceId, StockType $type): void
    {
        $before = $this->getAvailableStock();

        $entry = $this->stocks()->create([
            'price_id' => $priceId,
            'quantity' => $change,
            'type' => $type,
            'status' => StockStatus::COMPLETED,
            'reference_type' => get_class($purchase),
            'reference_id' => $purchase->getKey(),
        ]);

        $after = $this->getAvailableStock();
        event($change < 0 ? new StockDecreased($this, $entry, $after) : new StockIncreased($this, $entry, $after));
        $this->dispatchStockTransitions($before, $after);
    }
}
