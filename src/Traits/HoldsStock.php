<?php

declare(strict_types=1);

namespace Blax\Shop\Traits;

use Blax\Shop\Exceptions\NotEnoughStockException;
use Blax\Shop\Models\CartItem;
use Blax\Shop\Models\Product;
use Blax\Shop\Models\ProductPrice;
use Blax\Shop\Services\StockLevels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Stripe;

/**
 * The cart's side of `shop.cart.reservation`: what is in a cart is kept for it.
 *
 * A hold is the cart line itself with a time on it (`cart_items.reserved_until`). It
 * ends when the time is up, the line goes, the cart is deleted or becomes an order, so
 * there is nothing to release and the stock ledger only shows pieces that really moved.
 *
 * Every change of the cart renews its holds. A line whose hold ran out stays in the
 * cart; it is held again with the next change or at checkout if the pieces are still
 * free, and checkout refuses it otherwise.
 *
 * Two carts can't get the same piece: whoever changes a cart locks its products first
 * (always in the same order), counts, and writes while holding the lock.
 */
trait HoldsStock
{
    public static function holdsStock(): bool
    {
        return (bool) config('shop.cart.reservation.enabled', false);
    }

    /**
     * Keep the pieces of all lines for this cart, as far as they are still free.
     *
     * @param  int|null  $minutes  how long, default `shop.cart.reservation.minutes`
     * @param  bool  $strict  throw when a line can't be kept
     *
     * @throws NotEnoughStockException
     */
    public function holdStock(?int $minutes = null, bool $strict = false): void
    {
        if (! static::holdsStock() || $this->isConverted()) {
            return;
        }

        $this->withStockLocked(null, fn (StockLevels $levels) => $this->writeHolds($levels, $minutes, $strict));
    }

    /**
     * The lines with `purchasable` loaded and {@see CartItem::$maxQuantity} filled in.
     *
     * @return Collection<int, CartItem>
     */
    public function linesWithLimits(): Collection
    {
        $lines = $this->items()->with('purchasable')->get();

        if (! static::holdsStock()) {
            return $lines;
        }

        $levels = StockLevels::for($lines->map->heldProduct()->filter()->unique->getKey(), $this);

        foreach ($this->byStock($lines, $levels) as $group) {
            $spare = $group['free'] - $group['wanted'];
            $group['lines']->each(fn (CartItem $line) => $line->maxQuantity = max(0, $line->quantity + $spare));
        }

        return $lines;
    }

    /**
     * Run a change that puts `$adding` more pieces into the cart, but only if they are
     * free, and keep the whole cart afterwards.
     *
     * @param  int|\Closure(): int  $adding  a closure is asked while the lock is held
     *
     * @throws NotEnoughStockException
     */
    protected function addingStock(Model $cartable, int|\Closure $adding, callable $change): mixed
    {
        [$product, $priceId] = $this->stockOfCartable($cartable);

        $this->closeOpenCheckout();

        if (! $product) {
            return tap($change(), fn () => $this->holdStock());
        }

        return $this->withStockLocked($product, function (StockLevels $levels) use ($product, $priceId, $adding, $change) {
            $adding = value($adding);
            $inCart = $this->byStock($this->items()->with('purchasable')->get(), $levels)
                ->first(fn ($group) => $group['product']->is($product) && $group['price'] === ($levels->perOption($product) ? $priceId : null))['wanted'] ?? 0;
            $free = $levels->free($product, $priceId);

            if ($adding > 0 && $inCart + $adding > $free) {
                throw NotEnoughStockException::forCart($product->name, $free, $inCart, $levels->held($product, $priceId));
            }

            return tap($change(), fn () => $this->writeHolds($levels));
        });
    }

    /**
     * Lock the products of this cart (and one more), count them and work with the numbers.
     * The lock comes first in the transaction, so the counts already see what the last cart
     * wrote: read nothing before it when you open a transaction around this yourself.
     *
     * @param  callable(StockLevels): mixed  $work
     */
    public function withStockLocked(?Product $also, callable $work, int $attempts = 3): mixed
    {
        $products = $this->items()->with('purchasable')->get()
            ->map->heldProduct()->push($also)->filter()->unique->getKey();

        return DB::transaction(function () use ($products, $work) {
            if ($products->isNotEmpty()) {
                config('shop.models.product', Product::class)::query()->withoutGlobalScopes()
                    ->whereKey($products->map->getKey()->all())->orderBy($products->first()->getKeyName())
                    ->lockForUpdate()->get();
            }

            return $work(StockLevels::for($products, $this));
        }, $attempts);
    }

    private function writeHolds(StockLevels $levels, ?int $minutes = null, bool $strict = false): void
    {
        $until = now()->addMinutes($minutes ?? (int) config('shop.cart.reservation.minutes', 30));

        foreach ($this->byStock($this->items()->with('purchasable')->get(), $levels) as $group) {
            $fits = $group['wanted'] <= $group['free'];

            if (! $fits && $strict) {
                throw NotEnoughStockException::forCart(
                    $group['product']->name, $group['free'], $group['wanted'], $levels->held($group['product'], $group['price']),
                );
            }

            $this->items()->whereKey($group['lines']->modelKeys())->update(['reserved_until' => $fits ? $until : null]);
        }
    }

    /**
     * Lines that draw on the same pieces: one group per product, or per option when the
     * product counts them separately. A line another request added since the products were
     * locked isn't counted here: that request keeps it itself.
     *
     * @return Collection<string, array{product: Product, price: ?string, lines: Collection, wanted: int, free: int}>
     */
    private function byStock(Collection $lines, StockLevels $levels): Collection
    {
        return $lines->filter(fn (CartItem $line) => ($product = $line->heldProduct()) && $levels->covers($product))
            ->groupBy(fn (CartItem $line) => $line->heldProduct()->getKey().'|'.($levels->perOption($line->heldProduct()) ? $line->price_id : ''))
            ->map(function (Collection $lines) use ($levels) {
                $product = $lines->first()->heldProduct();
                $price = $levels->perOption($product) ? $lines->first()->price_id : null;

                return [
                    'product' => $product,
                    'price' => $price,
                    'lines' => $lines,
                    'wanted' => (int) $lines->sum('quantity'),
                    'free' => $levels->free($product, $price),
                ];
            });
    }

    /** @return array{0: ?Product, 1: ?string} the product to hold and the price it is bought at */
    private function stockOfCartable(Model $cartable): array
    {
        $product = $cartable instanceof ProductPrice ? $cartable->purchasable : $cartable;

        if (! $product instanceof Product || ! $product->canBeHeldInCarts()) {
            return [null, null];
        }

        return [$product, $cartable instanceof ProductPrice ? $cartable->getKey() : $product->defaultPrice()->first()?->getKey()];
    }

    /**
     * The cart changes while a payment page for its old content is still open: close that
     * page, or somebody could pay there for pieces that are no longer kept.
     */
    public function closeOpenCheckout(): void
    {
        $id = data_get($this->meta, 'stripe_session_id');

        if (! static::holdsStock() || ! $id || ! config('shop.stripe.enabled')) {
            return;
        }

        try {
            Stripe::setApiKey(config('services.stripe.secret'));
            Session::constructFrom(['id' => $id])->expire();
        } catch (\Throwable $e) {
            // Already paid, expired or closed: nothing left to close.
            Log::info('Stripe checkout session not closed', ['cart_id' => $this->getKey(), 'session_id' => $id, 'reason' => $e->getMessage()]);
        }

        $meta = (array) $this->meta;
        unset($meta['stripe_session_id']);
        $this->update(['meta' => (object) $meta]);
    }
}
