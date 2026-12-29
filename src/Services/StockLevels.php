<?php

declare(strict_types=1);

namespace Blax\Shop\Services;

use Blax\Shop\Enums\StockStatus;
use Blax\Shop\Enums\StockType;
use Blax\Shop\Models\Cart;
use Blax\Shop\Models\CartItem;
use Blax\Shop\Models\Product;
use Blax\Shop\Models\ProductPrice;
use Blax\Shop\Models\ProductStock;
use Illuminate\Support\Collection;

/**
 * How many pieces of some products there are, how many of them sit in carts, and
 * how many are free, read in a handful of queries for any number of products.
 *
 * "Stock" is what {@see \Blax\Shop\Traits\HasStocks::getAvailableStock()} counts: the
 * ledger, without looking at carts. "Held" are the pieces kept for carts
 * (`cart_items.reserved_until`, see `shop.cart.reservation`), zero when that is off.
 *
 * A product counts per option as soon as one of its movements names a price
 * (`product_stocks.price_id`). Then every option has its own number, and movements
 * without a price belong to no option: they show in the product's stock, nobody can
 * buy them. Any other product has one number that all its prices share.
 */
final class StockLevels
{
    /** @var array<string, true> products with managed stock */
    private array $managed = [];

    /** @var array<string, array<string, int>> product id => price id ('' = none) => pieces */
    private array $stock = [];

    /** @var array<string, array<string, int>> the same for pieces in carts */
    private array $held = [];

    /**
     * @param  iterable<Product>  $products
     * @param  Cart|null  $except  leave this cart's own holds out: what is free for it
     */
    public static function for(iterable $products, ?Cart $except = null): self
    {
        $levels = new self;
        $managed = Collection::make($products)->filter(fn ($p) => $p->manage_stock);
        $levels->managed = $managed->mapWithKeys(fn ($p) => [(string) $p->getKey() => true])->all();

        if ($ids = array_map(strval(...), array_keys($levels->managed))) {
            $levels->readStock($ids);

            if (config('shop.cart.reservation.enabled', false)) {
                $levels->readHeld($ids, $except);
            }
        }

        return $levels;
    }

    /** Was this product counted here (it is managed and was among the products asked for)? */
    public function covers(Product|string $product): bool
    {
        return isset($this->managed[$this->id($product)]);
    }

    /** Does every option have its own number? */
    public function perOption(Product|string $product): bool
    {
        return array_filter(array_keys($this->stock[$this->id($product)] ?? []), fn ($price) => (string) $price !== '') !== [];
    }

    /** Pieces there are: of one option, or of the product as a whole. PHP_INT_MAX when stock isn't managed. */
    public function stock(Product|string $product, ?string $priceId = null): int
    {
        return $this->count($this->stock, $product, $priceId);
    }

    /** Pieces kept for carts right now. */
    public function held(Product|string $product, ?string $priceId = null): int
    {
        return isset($this->managed[$this->id($product)]) ? $this->count($this->held, $product, $priceId) : 0;
    }

    /** Pieces somebody can still put into a cart. Without a price the sum over all options. */
    public function free(Product|string $product, ?string $priceId = null): int
    {
        $id = $this->id($product);

        if (! isset($this->managed[$id])) {
            return PHP_INT_MAX;
        }

        if ($priceId === null && $this->perOption($id)) {
            $prices = array_filter(array_keys($this->stock[$id]), fn ($price) => (string) $price !== '');

            return array_sum(array_map(fn ($price) => $this->free($id, (string) $price), $prices));
        }

        return max(0, $this->stock($id, $priceId) - $this->held($id, $priceId));
    }

    /** @param array<string, array<string, int>> $numbers */
    private function count(array $numbers, Product|string $product, ?string $priceId): int
    {
        $id = $this->id($product);

        if (! isset($this->managed[$id])) {
            return PHP_INT_MAX;
        }

        $own = $numbers[$id] ?? [];

        return max(0, $priceId !== null && $this->perOption($id) ? ($own[$priceId] ?? 0) : array_sum($own));
    }

    private function id(Product|string $product): string
    {
        return $product instanceof Product ? (string) $product->getKey() : $product;
    }

    /**
     * The ledger, grouped by option; the same two sums as HasStocks::getAvailableStock().
     *
     * @param  list<string>  $ids
     */
    private function readStock(array $ids): void
    {
        $model = config('shop.models.product_stock', ProductStock::class);
        $sums = fn () => $model::query()->withoutGlobalScope('willExpire')
            ->whereIn('product_id', $ids)
            ->select(['product_id', 'price_id'])->selectRaw('SUM(quantity) AS pieces')
            ->groupBy('product_id', 'price_id');

        $booked = $sums()
            ->where('status', StockStatus::COMPLETED->value)
            ->whereNotIn('type', StockType::claimTypeValues())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));

        $idleClaims = $sums()
            ->where('status', StockStatus::PENDING->value)
            ->whereIn('type', StockType::claimTypeValues())
            ->where(fn ($q) => $q
                ->where('claimed_from', '>', now())
                ->orWhere(fn ($q) => $q->where('type', StockType::CLAIMED->value)->where('expires_at', '<=', now())));

        foreach ([$booked, $idleClaims] as $query) {
            foreach ($query->toBase()->get() as $row) {
                $this->add($this->stock, (string) $row->product_id, $row->price_id, (int) $row->pieces);
            }
        }
    }

    /**
     * Lines with a running hold in carts that did not become an order.
     *
     * @param  list<string>  $ids
     */
    private function readHeld(array $ids, ?Cart $except): void
    {
        $item = config('shop.models.cart_item', CartItem::class);

        // Without shop.cart.prices_as_options a line can hold the price itself.
        $priceOf = config('shop.models.product_price', ProductPrice::class)::query()
            ->whereIn('purchasable_id', $ids)->pluck('purchasable_id', 'id')->all();

        $rows = $item::query()
            ->whereIn('purchasable_id', [...$ids, ...array_map(strval(...), array_keys($priceOf))])
            ->where('reserved_until', '>', now())
            ->when($except, fn ($q) => $q->where('cart_id', '!=', $except->getKey()))
            ->whereHas('cart', fn ($q) => $q->whereNull('converted_at'))
            ->select(['purchasable_id', 'price_id'])->selectRaw('SUM(quantity) AS pieces')
            ->groupBy('purchasable_id', 'price_id')
            ->toBase()->get();

        foreach ($rows as $row) {
            $this->add($this->held, (string) ($priceOf[$row->purchasable_id] ?? $row->purchasable_id), $row->price_id, (int) $row->pieces);
        }
    }

    /** @param array<string, array<string, int>> $numbers */
    private function add(array &$numbers, string $product, mixed $price, int $pieces): void
    {
        $numbers[$product][(string) $price] = ($numbers[$product][(string) $price] ?? 0) + $pieces;
    }
}
