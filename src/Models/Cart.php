<?php

declare(strict_types=1);

namespace Blax\Shop\Models;

use Blax\Shop\Contracts\Cartable;
use Blax\Shop\Enums\CartStatus;
use Blax\Shop\Enums\PriceType;
use Blax\Shop\Enums\PricingStrategy;
use Blax\Shop\Enums\ProductType;
use Blax\Shop\Enums\PurchaseStatus;
use Blax\Shop\Enums\RecurringInterval;
use Blax\Shop\Events\CartCreated;
use Blax\Shop\Exceptions\CartableInterfaceException;
use Blax\Shop\Exceptions\CartAlreadyConvertedException;
use Blax\Shop\Exceptions\CartDatesRequiredException;
use Blax\Shop\Exceptions\CartEmptyException;
use Blax\Shop\Exceptions\CartItemMissingInformationException;
use Blax\Shop\Exceptions\ExceedsMaxPerCartException;
use Blax\Shop\Exceptions\ExceedsMaxPerUserException;
use Blax\Shop\Exceptions\HasNoPriceException;
use Blax\Shop\Exceptions\InvalidDateRangeException;
use Blax\Shop\Exceptions\MixedCheckoutModeException;
use Blax\Shop\Exceptions\NotEnoughAvailableInTimespanException;
use Blax\Shop\Exceptions\NotEnoughStockException;
use Blax\Shop\Exceptions\PriceCalculationException;
use Blax\Shop\Exceptions\ProductHasNoPriceException;
use Blax\Shop\Services\CartService;
use Blax\Shop\Traits\ChecksIfBooking;
use Blax\Shop\Traits\HasBookingPriceCalculation;
use Blax\Shop\Traits\HoldsStock;
use Blax\Workkit\Traits\HasExpiration;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Stripe;
use Workbench\App\Models\User;

class Cart extends Model
{
    use ChecksIfBooking, HasBookingPriceCalculation, HasExpiration, HasFactory, HasUuids, HoldsStock;

    protected $fillable = [
        'session_id',
        'customer_type',
        'customer_id',
        'currency',
        'status',
        'last_activity_at',
        'expires_at',
        'converted_at',
        'meta',
        'from',
        'until',
    ];

    protected $casts = [
        'status' => CartStatus::class,
        'expires_at' => 'datetime',
        'converted_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'meta' => 'object',
        'from' => 'datetime',
        'until' => 'datetime',
    ];

    protected $appends = [
        'is_full_booking',
        'is_ready_to_checkout',
    ];

    protected $dispatchesEvents = [
        'created' => CartCreated::class,
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('shop.tables.carts', 'carts');
    }

    protected static function booted()
    {
        // Auto-update last_activity_at on creation
        static::creating(function ($cart) {
            if (empty($cart->last_activity_at)) {
                $cart->last_activity_at = now();
            }
        });

        static::deleting(function ($cart) {
            $cart->items()->delete();
        });
    }

    /**
     * Touch the cart's last activity timestamp.
     * Call this whenever there's activity on the cart.
     */
    public function touchActivity(): self
    {
        $this->last_activity_at = now();
        $this->saveQuietly(); // Don't trigger events

        return $this;
    }

    /**
     * Check if the cart has expired.
     * Checks both explicit expires_at and activity-based expiration.
     */
    public function isExpired(): bool
    {
        // Check if status is explicitly expired
        if ($this->status === CartStatus::EXPIRED) {
            return true;
        }

        // Check if explicitly expired via expires_at column
        if ($this->expires_at && $this->expires_at->lt(now())) {
            return true;
        }

        // Check activity-based expiration
        $expirationMinutes = config('shop.cart.expiration_minutes', 60);
        $lastActivity = $this->last_activity_at ?? $this->updated_at;

        return $lastActivity && $lastActivity->lt(now()->subMinutes($expirationMinutes));
    }

    /**
     * Scope to get active (non-expired, non-converted) carts.
     */
    public function scopeActive($query)
    {
        return $query->whereNull('converted_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Check if the cart should be deleted (unused for more than the configured time).
     */
    public function shouldBeDeleted(): bool
    {
        // Never delete converted carts
        if ($this->converted_at || $this->status === CartStatus::CONVERTED) {
            return false;
        }

        $deletionHours = config('shop.cart.deletion_hours', 24);
        $lastActivity = $this->last_activity_at ?? $this->updated_at;

        return $lastActivity && $lastActivity->lt(now()->subHours($deletionHours));
    }

    /**
     * Mark the cart as expired.
     */
    public function markAsExpired(): self
    {
        $this->status = CartStatus::EXPIRED;
        $this->save();

        return $this;
    }

    /**
     * Mark the cart as abandoned.
     */
    public function markAsAbandoned(): self
    {
        $this->status = CartStatus::ABANDONED;
        $this->save();

        return $this;
    }

    /**
     * Scope to get carts that should expire (inactive for more than configured time).
     */
    public function scopeShouldExpire($query)
    {
        $expirationMinutes = config('shop.cart.expiration_minutes', 60);

        return $query->where('status', CartStatus::ACTIVE->value)
            ->where(function ($q) use ($expirationMinutes) {
                $q->where('last_activity_at', '<', now()->subMinutes($expirationMinutes))
                    ->orWhere(function ($q2) use ($expirationMinutes) {
                        $q2->whereNull('last_activity_at')
                            ->where('updated_at', '<', now()->subMinutes($expirationMinutes));
                    });
            });
    }

    /**
     * Scope to get carts that should be deleted (unused for more than configured time).
     */
    public function scopeShouldDelete($query)
    {
        $deletionHours = config('shop.cart.deletion_hours', 24);

        return $query->where('status', '!=', CartStatus::CONVERTED->value)
            ->whereNull('converted_at')
            ->where(function ($q) use ($deletionHours) {
                $q->where('last_activity_at', '<', now()->subHours($deletionHours))
                    ->orWhere(function ($q2) use ($deletionHours) {
                        $q2->whereNull('last_activity_at')
                            ->where('updated_at', '<', now()->subHours($deletionHours));
                    });
            });
    }

    /**
     * Scope to get carts with expired status.
     */
    public function scopeWithExpiredStatus($query)
    {
        return $query->where('status', CartStatus::EXPIRED->value);
    }

    public function customer(): MorphTo
    {
        return $this->morphTo();
    }

    // Alias for backward compatibility
    public function user()
    {
        return $this->customer();
    }

    public function items(): HasMany
    {
        return $this->hasMany(config('shop.models.cart_item'), 'cart_id');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(config('shop.models.product_purchase', ProductPurchase::class), 'cart_id');
    }

    /**
     * Get the order created from this cart (if converted).
     */
    public function order()
    {
        return $this->hasOne(config('shop.models.order', Order::class), 'cart_id');
    }

    public function getTotal(): float
    {
        // SQL SUM of an integer column comes back as a numeric string under
        // mysql's PDO driver — cast to honor the declared float return type.
        return (float) $this->items()->sum('subtotal');
    }

    public function getTotalItems(): int
    {
        return $this->items->sum('quantity');
    }

    /**
     * Check if all cart items are booking products
     */
    public function getIsFullBookingAttribute(): bool
    {
        if ($this->items->isEmpty()) {
            return false;
        }

        return $this->items->every(fn ($item) => $item->is_booking);
    }

    /**
     * Check if the cart contains at least one booking item
     */
    public function isBooking(): bool
    {
        if ($this->items->isEmpty()) {
            return false;
        }

        return $this->items->contains(fn ($item) => $item->is_booking);
    }

    /**
     * Get count of booking items in the cart
     */
    public function bookingItems(): int
    {
        return $this->items->filter(fn ($item) => $item->is_booking)->count();
    }

    /**
     * Get array of stripe_price_id from each cart item's price.
     * Returns array with nulls for items without stripe_price_id.
     *
     * @return array<string|null>
     */
    public function stripePriceIds(): array
    {
        // Eager load priceModel to avoid N+1 queries
        // Note: price() relationship conflicts with price column, so we use explicit loading
        $items = $this->items()->get();

        // Batch load all price IDs
        $priceIds = $items->pluck('price_id')->filter()->unique()->values()->toArray();

        if (empty($priceIds)) {
            return array_fill(0, $items->count(), null);
        }

        $prices = ProductPrice::whereIn('id', $priceIds)->pluck('stripe_price_id', 'id');

        return $items->map(function ($item) use ($prices) {
            return $item->price_id ? ($prices[$item->price_id] ?? null) : null;
        })->toArray();
    }

    /**
     * Check if cart is ready for checkout.
     *
     * Returns true if all cart items are ready for checkout.
     */
    public function getIsReadyToCheckoutAttribute(): bool
    {
        if ($this->items->isEmpty()) {
            return false;
        }

        return $this->items->every(fn ($item) => $item->is_ready_to_checkout);
    }

    /**
     * Get all cart items that require adjustments before checkout.
     *
     * This method checks all cart items and returns a collection of items
     * that need additional information (like booking dates) before checkout.
     *
     * Example usage:
     * ```php
     * $incompleteItems = $cart->getItemsRequiringAdjustments();
     *
     * if ($incompleteItems->isNotEmpty()) {
     *     foreach ($incompleteItems as $item) {
     *         $adjustments = $item->requiredAdjustments();
     *         // Display what's needed: ['from' => 'datetime', 'until' => 'datetime']
     *     }
     * }
     * ```
     *
     * @return Collection Collection of CartItem models requiring adjustments
     */
    public function getItemsRequiringAdjustments()
    {
        return $this->items->filter(function ($item) {
            return ! empty($item->requiredAdjustments());
        });
    }

    /**
     * Check if cart is ready for checkout.
     *
     * Returns true if all cart items have all required information set.
     * For booking products and pools with booking items, this means dates must be set.
     *
     * @return bool True if ready for checkout, false if any items need adjustments
     */
    public function isReadyForCheckout(): bool
    {
        return $this->getItemsRequiringAdjustments()->isEmpty();
    }

    /**
     * Set the default date range for the cart.
     * Items without specific dates will use these as fallback.
     *
     * @param  \DateTimeInterface|string  $from  Start date (DateTimeInterface or parsable string)
     * @param  \DateTimeInterface|string  $until  End date (DateTimeInterface or parsable string)
     * @param  bool  $validateAvailability  Whether to validate product availability for the timespan
     * @return $this
     *
     * @throws InvalidDateRangeException
     * @throws NotEnoughAvailableInTimespanException
     */
    public function setDates(
        \DateTimeInterface|string|int|float|null $from,
        \DateTimeInterface|string|int|float|null $until,
        bool $validateAvailability = true,
        bool $overwrite_item_dates = true
    ): self {
        // Parse string dates using Carbon
        if ($from !== null && (is_string($from) || is_numeric($from))) {
            $from = Carbon::parse($from);
        }
        if ($until !== null && (is_string($until) || is_numeric($until))) {
            $until = Carbon::parse($until);
        }

        // Always update cart dates with provided values
        $updateData = [];
        if ($from !== null) {
            $updateData['from'] = $from;
        }
        if ($until !== null) {
            $updateData['until'] = $until;
        }

        if (! empty($updateData)) {
            $this->update($updateData);
            $this->refresh();
        }

        // Get the current dates (may include one from database if only one was updated)
        $effectiveFrom = $from ?? $this->from;
        $effectiveUntil = $until ?? $this->until;

        // Only calculate/validate if BOTH dates are set
        if ($effectiveFrom && $effectiveUntil) {
            // For calculations, swap if dates are backwards
            $calcFrom = $effectiveFrom;
            $calcUntil = $effectiveUntil;
            if ($effectiveFrom > $effectiveUntil) {
                $calcFrom = $effectiveUntil;
                $calcUntil = $effectiveFrom;
            }

            if ($validateAvailability) {
                // Validate against the correctly ordered dates
                $this->validateDateAvailability($calcFrom, $calcUntil, $overwrite_item_dates);
            }

            // Update cart items with correctly ordered dates
            $this->applyDatesToItems(
                $validateAvailability,
                $overwrite_item_dates,
                $calcFrom,
                $calcUntil
            );
        }

        return $this->fresh();
    }

    /**
     * Set the 'from' date for the cart.
     *
     * @param  \DateTimeInterface|string  $from  Start date (DateTimeInterface or parsable string)
     * @param  bool  $validateAvailability  Whether to validate product availability for the timespan
     * @return $this
     *
     * @throws NotEnoughAvailableInTimespanException
     */
    public function setFromDate(
        \DateTimeInterface|string|int|float $from,
        bool $validateAvailability = true
    ): self {
        // Parse string dates using Carbon
        if (is_string($from) || is_numeric($from)) {
            $from = Carbon::parse($from);
        }

        // Always update the from date
        $this->update(['from' => $from]);
        $this->refresh();

        // Only calculate if both dates are set
        if ($this->until) {
            // For calculations, swap if dates are backwards
            $calcFrom = $from;
            $calcUntil = $this->until;
            if ($from > $this->until) {
                $calcFrom = $this->until;
                $calcUntil = $from;
            }

            if ($validateAvailability) {
                $this->validateDateAvailability($calcFrom, $calcUntil);
            }

            // Update cart items with new dates and recalculate prices
            $this->applyDatesToItems(
                $validateAvailability,
                true,
                $calcFrom,
                $calcUntil
            );
        }

        return $this->fresh();
    }

    /**
     * Set the 'until' date for the cart.
     *
     * @param  \DateTimeInterface|string  $until  End date (DateTimeInterface or parsable string)
     * @param  bool  $validateAvailability  Whether to validate product availability for the timespan
     * @return $this
     *
     * @throws NotEnoughAvailableInTimespanException
     */
    public function setUntilDate(\DateTimeInterface|string|int|float $until, bool $validateAvailability = true): self
    {
        // Parse string dates using Carbon
        if (is_string($until) || is_numeric($until)) {
            $until = Carbon::parse($until);
        }

        // Always update the until date
        $this->update(['until' => $until]);
        $this->refresh();

        // Only calculate if both dates are set
        if ($this->from) {
            // For calculations, swap if dates are backwards
            $calcFrom = $this->from;
            $calcUntil = $until;
            if ($this->from > $until) {
                $calcFrom = $until;
                $calcUntil = $this->from;
            }

            if ($validateAvailability) {
                $this->validateDateAvailability($calcFrom, $calcUntil);
            }

            // Update cart items with new dates and recalculate prices
            $this->applyDatesToItems(
                $validateAvailability,
                true,
                $calcFrom,
                $calcUntil
            );
        }

        return $this->fresh();
    }

    /**
     * Apply cart dates to all items that don't have their own dates set.
     *
     * @param  bool  $validateAvailability  Whether to validate product availability for the timespan
     * @param  bool  $overwrite  If true, overwrites existing item dates. If false, only sets null fields.
     * @param  \DateTimeInterface|null  $from  Optional from date (uses cart's from if not provided)
     * @param  \DateTimeInterface|null  $until  Optional until date (uses cart's until if not provided)
     * @return $this
     *
     * @throws NotEnoughAvailableInTimespanException
     */
    public function applyDatesToItems(
        bool $validateAvailability = true,
        bool $overwrite = false,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null
    ): self {
        // Use provided dates or fall back to cart dates
        $fromDate = $from ?? $this->from;
        $untilDate = $until ?? $this->until;

        if (! $fromDate || ! $untilDate) {
            return $this;
        }

        // First, reallocate pool items if pricing strategy suggests better allocation with new dates
        $this->reallocatePoolItems($fromDate, $untilDate, $overwrite);

        // Refresh items relationship to get updated meta values
        $this->load('items');

        // Track pool products to validate total allocation across all cart items
        $poolValidation = [];

        foreach ($this->items as $item) {
            // Only apply to booking items
            if ($item->is_booking) {
                // Determine which dates to apply based on overwrite setting
                $shouldApplyFrom = $overwrite || ! $item->from;
                $shouldApplyUntil = $overwrite || ! $item->until;

                if (! $shouldApplyFrom && ! $shouldApplyUntil) {
                    continue;
                }

                $itemFrom = $shouldApplyFrom ? $fromDate : $item->from;
                $itemUntil = $shouldApplyUntil ? $untilDate : $item->until;

                if ($validateAvailability) {
                    $product = $item->purchasable;

                    // For pool products, check if allocated by reallocatePoolItems
                    if ($product instanceof Product && $product->isPool()) {
                        $allocatedSingleItemId = $item->product_id;

                        // If this item was NOT allocated (no single assigned), skip updateDates
                        // to preserve the null price set by reallocatePoolItems
                        if (empty($allocatedSingleItemId)) {
                            // Just update the dates without recalculating price
                            $item->update([
                                'from' => $itemFrom,
                                'until' => $itemUntil,
                            ]);

                            continue;
                        }

                        $poolKey = $product->id.'|'.$itemFrom->format('Y-m-d H:i:s').'|'.$itemUntil->format('Y-m-d H:i:s');

                        if (! isset($poolValidation[$poolKey])) {
                            $poolValidation[$poolKey] = [
                                'product' => $product,
                                'from' => $itemFrom,
                                'until' => $itemUntil,
                                'requested' => 0,
                                'allocated' => 0,
                            ];
                        }

                        $poolValidation[$poolKey]['requested'] += $item->quantity;
                        $poolValidation[$poolKey]['allocated'] += $item->quantity;
                    } elseif ($product && ! $product->isAvailableForBooking($itemFrom, $itemUntil, $item->quantity)) {
                        // Non-pool booking item is not available - mark as unavailable
                        // Don't throw exception - let user adjust dates freely
                        $item->update([
                            'from' => $itemFrom,
                            'until' => $itemUntil,
                            'price' => null,
                            'subtotal' => null,
                            'unit_amount' => null,
                        ]);

                        // Skip updateDates() since we already set the dates with null price
                        continue;
                    }
                }

                $item->updateDates($itemFrom, $itemUntil);
            }
        }

        // Pool validation is now handled by reallocatePoolItems() which marks
        // unallocated items with null price instead of throwing exceptions.
        // This allows users to freely adjust dates without exceptions.
        // Validation happens at checkout time via isReadyForCheckout().

        return $this->fresh();
    }

    /**
     * Reallocate pool items to optimize pricing when dates change.
     *
     * When dates change, check if better-priced single items become available
     * according to the pool's pricing strategy (LOWEST, HIGHEST, etc.)
     *
     * @param  \DateTimeInterface  $from  New start date
     * @param  \DateTimeInterface  $until  New end date
     * @param  bool  $overwrite  Whether to apply to all items or only those without dates
     */
    protected function reallocatePoolItems(\DateTimeInterface $from, \DateTimeInterface $until, bool $overwrite = true): void
    {
        // Group cart items by pool product
        $poolItems = $this->items()->get()
            ->filter(function ($item) {
                $product = $item->purchasable;

                return $product instanceof Product && $product->isPool();
            })
            ->groupBy('purchasable_id');

        foreach ($poolItems as $poolId => $items) {
            $poolProduct = $items->first()->purchasable;

            if (! $poolProduct) {
                continue;
            }

            // Get all available single items for the new dates with their prices
            $strategy = $poolProduct->getPricingStrategy();
            // Eager load stocks relationship to ensure fresh data
            $singleItems = $poolProduct->singleProducts()->with('stocks')->get();

            if ($singleItems->isEmpty()) {
                continue;
            }

            // Build list of available singles with their prices for new dates
            $singlesWithPrices = [];
            foreach ($singleItems as $single) {
                // Get available stock at the booking start date
                // This already accounts for claims via the DECREASE entries they create
                $effectiveAvailable = $single->getAvailableStock($from);

                if ($effectiveAvailable > 0) {
                    $priceModel = $single->defaultPrice()->first();
                    $price = $priceModel?->getCurrentPrice($single->isOnSale());

                    // Fallback to pool price if single has no price
                    if ($price === null && $poolProduct->hasPrice()) {
                        $priceModel = $poolProduct->defaultPrice()->first();
                        $price = $priceModel?->getCurrentPrice($poolProduct->isOnSale());
                    }

                    if ($price !== null) {
                        $singlesWithPrices[] = [
                            'single' => $single,
                            'price' => $price,
                            'price_id' => $priceModel?->id,
                            'currency' => $priceModel?->currency,
                            'available' => $effectiveAvailable,
                        ];
                    }
                }
            }

            if (empty($singlesWithPrices)) {
                // No singles available for this period - mark ALL pool items as unavailable
                foreach ($items as $cartItem) {
                    // Only update if we should overwrite or item has no dates yet
                    if (! $overwrite && $cartItem->from && $cartItem->until) {
                        continue;
                    }

                    // Clear allocation and set price to null to indicate unavailable
                    $cartItem->update([
                        'product_id' => null,
                        'price' => null,
                        'subtotal' => null,
                        'unit_amount' => null,
                    ]);
                }

                continue;
            }

            // Sort by pricing strategy
            usort($singlesWithPrices, function ($a, $b) use ($strategy) {
                return match ($strategy) {
                    PricingStrategy::LOWEST => $a['price'] <=> $b['price'],
                    PricingStrategy::HIGHEST => $b['price'] <=> $a['price'],
                    PricingStrategy::AVERAGE => 0,
                };
            });

            // Reallocate cart items to optimal singles
            // Track usage per single to properly allocate considering quantities
            // If a single can't accommodate a cart item's full quantity, split the cart item
            $singleUsage = []; // single_id => quantity used

            // Use singlesWithPrices directly as our ordered list
            $orderedSingles = $singlesWithPrices;

            foreach ($items as $cartItem) {
                // Only reallocate if we should overwrite or item has no dates yet
                if (! $overwrite && $cartItem->from && $cartItem->until) {
                    continue;
                }

                $neededQty = $cartItem->quantity;
                $allocated = false;

                // Try to find a single that can accommodate the full quantity
                foreach ($orderedSingles as $singleInfo) {
                    $single = $singleInfo['single'];
                    $usedFromSingle = $singleUsage[$single->id] ?? 0;
                    $remainingFromSingle = $singleInfo['available'] - $usedFromSingle;

                    if ($remainingFromSingle >= $neededQty) {
                        // This single can accommodate the cart item's full quantity
                        // Update product_id to track the allocated single item
                        $updates = ['product_id' => $single->id];
                        if ($singleInfo['price_id'] && $singleInfo['price_id'] !== $cartItem->price_id) {
                            $updates['price_id'] = $singleInfo['price_id'];
                        }
                        if ($singleInfo['currency']) {
                            $updates['currency'] = $singleInfo['currency'];
                        }
                        $cartItem->update($updates);

                        // Track usage
                        $singleUsage[$single->id] = $usedFromSingle + $neededQty;
                        $allocated = true;
                        break;
                    }
                }

                if (! $allocated) {
                    // No single can accommodate the full quantity
                    // Try to split: use as much as possible from the first available single,
                    // then create new cart items for the rest
                    $remainingQty = $neededQty;
                    $firstAllocation = true;

                    foreach ($orderedSingles as $singleInfo) {
                        if ($remainingQty <= 0) {
                            break;
                        }

                        $single = $singleInfo['single'];
                        $usedFromSingle = $singleUsage[$single->id] ?? 0;
                        $availableFromSingle = $singleInfo['available'] - $usedFromSingle;

                        if ($availableFromSingle <= 0) {
                            continue;
                        }

                        $qtyToAllocate = min($remainingQty, $availableFromSingle);

                        if ($firstAllocation) {
                            // Update the original cart item with reduced quantity
                            // Also update subtotal to match the new quantity
                            $newSubtotal = $cartItem->price * $qtyToAllocate;
                            $updates = [
                                'quantity' => $qtyToAllocate,
                                'subtotal' => $newSubtotal,
                                'product_id' => $single->id,
                            ];
                            if ($singleInfo['price_id'] && $singleInfo['price_id'] !== $cartItem->price_id) {
                                $updates['price_id'] = $singleInfo['price_id'];
                            }
                            if ($singleInfo['currency']) {
                                $updates['currency'] = $singleInfo['currency'];
                            }
                            $cartItem->update($updates);
                            $cartItem->refresh(); // Ensure model reflects database state

                            $firstAllocation = false;
                        } else {
                            // Create a new cart item for the additional quantity
                            // Use the price info from singleInfo (already calculated with pool fallback)
                            $singlePrice = $singleInfo['price'];
                            $priceId = $singleInfo['price_id'];
                            $currency = $singleInfo['currency'];

                            $days = $this->calculateBookingDays($from, $until);
                            $pricePerUnit = (int) round($singlePrice * $days);

                            $newCartItem = $this->items()->create([
                                'purchasable_id' => $cartItem->purchasable_id,
                                'purchasable_type' => $cartItem->purchasable_type,
                                'product_id' => $single->id,
                                'price_id' => $priceId,
                                'quantity' => $qtyToAllocate,
                                'currency' => $currency,
                                'price' => $pricePerUnit,
                                'regular_price' => $pricePerUnit,
                                'unit_amount' => (int) round($singlePrice),
                                'subtotal' => $pricePerUnit * $qtyToAllocate,
                                'parameters' => $cartItem->parameters,
                                'from' => $from,
                                'until' => $until,
                            ]);
                        }

                        $singleUsage[$single->id] = $usedFromSingle + $qtyToAllocate;
                        $remainingQty -= $qtyToAllocate;
                        $allocated = true;
                    }

                    // If we still have remaining quantity that couldn't be allocated
                    if ($remainingQty > 0) {
                        if ($firstAllocation) {
                            // Couldn't allocate anything - mark as unavailable
                            $cartItem->update([
                                'product_id' => null,
                                'price' => null,
                                'subtotal' => null,
                                'unit_amount' => null,
                            ]);
                        } else {
                            // Partial allocation - the cart item was already updated with what we could allocate
                            // The remaining quantity is lost (over-capacity)
                        }
                    }
                }
            }
        }
    }

    /**
     * Validate that all booking items in the cart are available for the given timespan.
     *
     * @param  \DateTimeInterface  $from  Start date
     * @param  \DateTimeInterface  $until  End date
     *
     * @throws NotEnoughAvailableInTimespanException
     */
    /**
     * Mark booking items as unavailable if they cannot be booked for the given dates.
     * Instead of throwing exceptions, this marks items with null price.
     *
     * @param  \DateTimeInterface  $from  Start date
     * @param  \DateTimeInterface  $until  End date
     * @param  bool  $useProvidedDates  Whether to use provided dates or item's own dates
     */
    protected function validateDateAvailability(\DateTimeInterface $from, \DateTimeInterface $until, bool $useProvidedDates = false): void
    {
        foreach ($this->items as $item) {
            if (! $item->is_booking) {
                continue;
            }

            $product = $item->purchasable;
            if (! $product) {
                continue;
            }

            // Skip pool products - they are handled by reallocatePoolItems()
            if ($product->type === ProductType::POOL) {
                continue;
            }

            // Use provided dates when validating date overwrites, otherwise use item's specific dates
            $checkFrom = $useProvidedDates ? $from : ($item->from ?? $from);
            $checkUntil = $useProvidedDates ? $until : ($item->until ?? $until);

            if (! $product->isAvailableForBooking($checkFrom, $checkUntil, $item->quantity)) {
                // Mark item as unavailable instead of throwing exception
                // This allows users to freely adjust dates
                $item->update([
                    'price' => null,
                    'subtotal' => null,
                    'unit_amount' => null,
                ]);
            }
        }
    }

    /**
     * Scope to find abandoned carts
     * Carts that are active but haven't been updated recently
     */
    public function scopeAbandoned($query, $inactiveMinutes = 60)
    {
        return $query->where('status', CartStatus::ACTIVE)
            ->where('last_activity_at', '<', now()->subMinutes($inactiveMinutes));
    }

    public function getUnpaidAmount(): float
    {
        $paidAmount = $this->purchases()
            ->whereColumn('total_amount', '!=', 'amount_paid')
            ->sum('total_amount');

        return max(0, $this->getTotal() - $paidAmount);
    }

    public function getPaidAmount(): float
    {
        return $this->purchases()
            ->whereColumn('total_amount', '!=', 'amount_paid')
            ->sum('total_amount');
    }

    public function isConverted(): bool
    {
        return ! is_null($this->converted_at);
    }

    public function scopeForUser($query, $userOrId)
    {
        if (is_object($userOrId)) {
            return $query->where('customer_id', $userOrId->id)
                ->where('customer_type', get_class($userOrId));
        }

        // If just an ID is passed, try to determine the user model class
        $userModel = config('auth.providers.users.model', User::class);

        return $query->where('customer_id', $userOrId)
            ->where('customer_type', $userModel);
    }

    public function scopeUnpaid($query)
    {
        return $query->whereDoesntHave('purchases', function ($q) {
            $q->whereColumn('total_amount', '!=', 'amount_paid');
        });
    }

    /**
     * Store the cart ID in the session for retrieval across requests
     */
    public static function setSession(Cart $cart): void
    {
        session([CartService::CART_SESSION_KEY => $cart->id]);
    }

    /**
     * Add an item to the cart or increase quantity if it already exists.
     *
     * @param  Model&Cartable  $cartable  The item to add to cart
     * @param  int  $quantity  The quantity to add
     * @param  array<string, mixed>  $parameters  Additional parameters for the cart item
     * @param  \DateTimeInterface|null  $from  Optional start date for bookings
     * @param  \DateTimeInterface|null  $until  Optional end date for bookings
     *
     * @throws \Exception If the item doesn't implement Cartable interface
     * @throws NotEnoughStockException With `shop.cart.reservation` on: more than is free, see {@see HoldsStock}
     */
    public function addToCart(
        Model $cartable,
        int $quantity = 1,
        array $parameters = [],
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null
    ): CartItem {
        $add = fn () => $this->addLine($cartable, $quantity, $parameters, $from, $until);

        return static::holdsStock() ? $this->addingStock($cartable, $quantity, $add)->refresh() : $add();
    }

    /** The adding itself, see {@see self::addToCart()}. */
    protected function addLine(
        Model $cartable,
        int $quantity,
        array $parameters,
        ?\DateTimeInterface $from,
        ?\DateTimeInterface $until
    ): CartItem {
        // $cartable must implement Cartable
        if (! $cartable instanceof Cartable) {
            throw new CartableInterfaceException;
        }

        // Defaults for cartables that aren't Product / ProductPrice (e.g. an app
        // model using IsSimplePurchasable). Pool + booking are Product-specific
        // features; non-Product cartables flow through the simple path.
        $is_pool = false;
        $is_booking = false;

        if ($cartable instanceof Product) {
            $is_pool = $cartable->isPool();
            $is_booking = $cartable->isBooking();
        } elseif (
            $cartable instanceof ProductPrice
            && $cartable->purchasable instanceof Product
        ) {
            $is_pool = $cartable->purchasable->isPool();
            $is_booking = $cartable->purchasable->isBooking();
        }

        // Price options (shop.cart.prices_as_options): a ProductPrice of a plain Product is
        // stored as that Product with the chosen price_id, so the cart, the checkout line and
        // the invoice show the product (and the option), not just the price row.
        $itemPurchasable = $cartable;
        $optionPrice = null;
        if (
            config('shop.cart.prices_as_options', false)
            && $cartable instanceof ProductPrice
            && $cartable->purchasable instanceof Product
            && ! $is_pool
            && ! $is_booking
        ) {
            $optionPrice = $cartable;
            $itemPurchasable = $cartable->purchasable;
        }

        if ($is_booking) {
            // Extract dates from parameters if not provided directly
            if (! $from && isset($parameters['from'])) {
                $from = is_string($parameters['from']) ? Carbon::parse($parameters['from']) : $parameters['from'];
            }
            if (! $until && isset($parameters['until'])) {
                $until = is_string($parameters['until']) ? Carbon::parse($parameters['until']) : $parameters['until'];
            }

            // Fallback to cart dates if no dates provided
            if (! $from && $this->from) {
                $from = $this->from;
            }
            if (! $until && $this->until) {
                $until = $this->until;
            }
        }

        // Enforce per-cart and per-user purchase caps before any pool
        // recursion / stock validation kicks in. Cheaper to fail early, and
        // the recursive pool path repeats one-unit calls — without an early
        // bail the cap message would only surface once the recursion hit the
        // (more expensive) stock check.
        $this->enforcePurchaseLimits($cartable, $quantity);

        // For pool products with quantity > 1, add them one at a time to get progressive pricing
        if ($is_pool && $quantity > 1) {
            // Validate availability if dates are provided
            if ($from && $until) {
                $available = $cartable->getPoolMaxQuantity($from, $until);

                // Subtract items already in cart for the same period
                $itemsInCart = $this->items()
                    ->where('purchasable_id', $cartable->getKey())
                    ->where('purchasable_type', get_class($cartable))
                    ->get()
                    ->filter(function ($item) use ($from, $until) {
                        // Only count items with overlapping dates
                        if (! $item->from || ! $item->until) {
                            return false;
                        }

                        // Check for overlap: item overlaps if it doesn't end before period starts or start after period ends
                        return ! ($item->until < $from || $item->from > $until);
                    })
                    ->sum('quantity');

                $availableForThisRequest = $available === PHP_INT_MAX ? PHP_INT_MAX : max(0, $available - $itemsInCart);

                if ($availableForThisRequest !== PHP_INT_MAX && $quantity > $availableForThisRequest) {
                    throw new NotEnoughStockException(
                        "Pool product '{$cartable->name}' has only {$availableForThisRequest} items available for the requested period. Requested: {$quantity}"
                    );
                }
            } else {
                // When dates are not provided, validate against total pool capacity (not current availability)
                // This allows adding items even if currently claimed - dates will be validated later
                $totalCapacity = $cartable->getPoolTotalCapacity(); // Total capacity ignoring claims

                // Subtract items already in cart
                $itemsInCart = $this->items()
                    ->where('purchasable_id', $cartable->getKey())
                    ->where('purchasable_type', get_class($cartable))
                    ->sum('quantity');

                $availableForThisRequest = $totalCapacity === PHP_INT_MAX
                    ? PHP_INT_MAX
                    : max(0, $totalCapacity - $itemsInCart);

                if ($availableForThisRequest !== PHP_INT_MAX && $quantity > $availableForThisRequest) {
                    throw new NotEnoughStockException(
                        "Pool product '{$cartable->name}' has only {$availableForThisRequest} items available. Requested: {$quantity}"
                    );
                }
            }

            // Add items one at a time for progressive pricing
            $lastCartItem = null;
            for ($i = 0; $i < $quantity; $i++) {
                $lastCartItem = $this->addToCart($cartable, 1, $parameters, $from, $until);
            }

            return $lastCartItem;
        }

        // Validate Product-specific requirements
        if ($cartable instanceof Product) {
            // Validate pricing before adding to cart
            $cartable->validatePricing(throwExceptions: true);

            // Validate dates if both are provided
            if ($from && $until) {
                // Validate from is before until
                if ($from >= $until) {
                    throw new InvalidDateRangeException("The 'from' date must be before the 'until' date. Got from: {$from->format('Y-m-d H:i:s')}, until: {$until->format('Y-m-d H:i:s')}");
                }

                // For booking products (non-pool), validate against total stock capacity
                // Date-based validation will happen at checkout
                if (
                    $is_booking
                    && ! $is_pool
                    && $cartable->manage_stock
                ) {
                    $totalStock = $cartable->getAvailableStock();
                    $itemsInCart = $this->items()
                        ->where('purchasable_id', $cartable->getKey())
                        ->where('purchasable_type', get_class($cartable))
                        ->sum('quantity');

                    $availableForThisRequest = max(0, $totalStock - $itemsInCart);

                    if ($quantity > $availableForThisRequest) {
                        throw new NotEnoughStockException(
                            "Product '{$cartable->name}' has only {$availableForThisRequest} items available. Requested: {$quantity}"
                        );
                    }
                }

                // Check pool product availability against total capacity (NOT date-restricted)
                // Date-based validation will happen at checkout, allowing users to add items
                // and then adjust dates to find available periods
                if ($is_pool) {
                    $totalCapacity = $cartable->getPoolTotalCapacity(); // Total capacity ignoring claims

                    // Subtract items already in cart for this pool
                    $itemsInCart = $this->items()
                        ->where('purchasable_id', $cartable->getKey())
                        ->where('purchasable_type', get_class($cartable))
                        ->sum('quantity');

                    $availableForThisRequest = $totalCapacity === PHP_INT_MAX ? PHP_INT_MAX : max(0, $totalCapacity - $itemsInCart);

                    // Only prevent adding if it exceeds total pool capacity
                    if ($availableForThisRequest !== PHP_INT_MAX && $quantity > $availableForThisRequest) {
                        throw new NotEnoughStockException(
                            "Pool product '{$cartable->name}' has only {$availableForThisRequest} items available. Requested: {$quantity}"
                        );
                    }
                }
            } elseif ($from || $until) {
                // If only one date is provided, it's an error
                throw new CartDatesRequiredException;
            } else {
                // When adding pool items without dates, validate against total pool capacity
                // This allows adding items even if currently claimed - date-based validation happens later
                if ($is_pool) {
                    $totalCapacity = $cartable->getPoolTotalCapacity(); // Total capacity ignoring claims

                    // Subtract items already in cart (without dates or with any dates)
                    $itemsInCart = $this->items()
                        ->where('purchasable_id', $cartable->getKey())
                        ->where('purchasable_type', get_class($cartable))
                        ->sum('quantity');

                    $availableForThisRequest = $totalCapacity === PHP_INT_MAX ? PHP_INT_MAX : max(0, $totalCapacity - $itemsInCart);

                    if ($availableForThisRequest !== PHP_INT_MAX && $quantity > $availableForThisRequest) {
                        throw new NotEnoughStockException(
                            "Pool product '{$cartable->name}' has only {$availableForThisRequest} items available. Requested: {$quantity}"
                        );
                    }
                }
                // Items may be claimed now but available in the future
                // Full date-based validation will happen when dates are set via setDates() or at checkout
            }
        }

        // For pool products, calculate current quantity in cart once to ensure consistency
        // Force fresh query to get latest cart state (important for recursive calls)
        $currentQuantityInCart = null;
        $poolSingleItem = null;
        $poolPriceId = null;

        if ($is_pool) {
            $this->unsetRelation('items'); // Clear cached relationship
            $currentQuantityInCart = $this->items()
                ->where('purchasable_id', $cartable->getKey())
                ->where('purchasable_type', get_class($cartable))
                ->sum('quantity');

            // Pre-calculate pool pricing info for use in merge logic
            $poolItemData = $cartable->getNextAvailablePoolItemWithPrice($this, null, $from, $until);
            if ($poolItemData) {
                $poolSingleItem = $poolItemData['item'];
                $poolPriceId = $poolItemData['price_id'];
            }
        }

        // Check if item already exists in cart with same parameters, dates, AND price
        $existingItem = $this->items()
            ->where('purchasable_id', $itemPurchasable->getKey())
            ->where('purchasable_type', get_class($itemPurchasable))
            ->when($optionPrice, fn ($q) => $q->where('price_id', $optionPrice->getKey()))
            ->get()
            ->first(function ($item) use ($parameters, $from, $until, $cartable, $poolPriceId, $is_pool) {
                $existingParams = is_array($item->parameters)
                    ? $item->parameters
                    : (array) $item->parameters;

                // Sort both arrays to ensure consistent comparison
                ksort($existingParams);
                ksort($parameters);

                // Check parameters match
                $paramsMatch = $existingParams === $parameters;

                // Check dates match (important for bookings)
                $datesMatch = true;
                if ($from || $until) {
                    $datesMatch = (
                        ($item->from?->format('Y-m-d H:i:s') === $from?->format('Y-m-d H:i:s')) &&
                        ($item->until?->format('Y-m-d H:i:s') === $until?->format('Y-m-d H:i:s'))
                    );
                }

                // For pool products, check if we should merge with existing items
                // Pool items can ONLY merge if they are from the SAME single item
                // This is critical because different single items have their own stock limits
                // even if they happen to share the same price (e.g., via pool fallback price)
                $priceMatch = true;
                if ($is_pool) {
                    // Calculate expected price for this item
                    $poolItemData = $cartable->getNextAvailablePoolItemWithPrice($this, null, $from, $until);
                    $expectedPrice = $poolItemData['price'] ?? null;
                    $expectedSingleItemId = $poolItemData['item']?->id ?? null;

                    // Get the allocated single item ID from the cart item's product_id column
                    $existingAllocatedItemId = $item->product_id;

                    // Only merge if:
                    // 1. price_id matches (same price source)
                    // 2. actual price amount matches
                    // 3. allocated single item matches (CRITICAL: same single item being used)
                    $priceMatch = $poolPriceId && $item->price_id === $poolPriceId &&
                        $expectedPrice !== null && $item->unit_amount === (int) round($expectedPrice) &&
                        $expectedSingleItemId !== null && $existingAllocatedItemId === $expectedSingleItemId;
                }

                return $paramsMatch && $datesMatch && $priceMatch;
            });

        // Calculate price per day (base price)
        // For pool products, get price based on how many items are already in cart
        if ($is_pool) {
            // Use smarter pricing that considers which price tiers are used
            $poolItemData = $cartable->getNextAvailablePoolItemWithPrice($this, null, $from, $until);

            if ($poolItemData) {
                $pricePerDay = $poolItemData['price'];
                $poolSingleItem = $poolItemData['item'];
                $poolPriceId = $poolItemData['price_id'];
            } else {
                $pricePerDay = null;
            }

            // Get regular price (non-sale) for comparison
            $regularPoolItemData = $cartable->getNextAvailablePoolItemWithPrice($this, false, $from, $until);
            $regularPricePerDay = $regularPoolItemData['price'] ?? $pricePerDay;

            // If no price found from pool items, try the pool's direct price as fallback
            if ($pricePerDay === null && $cartable->hasPrice()) {
                $priceModel = $cartable->defaultPrice()->first();
                $pricePerDay = $priceModel?->getCurrentPrice($cartable->isOnSale());
                $regularPricePerDay = $priceModel?->getCurrentPrice(false) ?? $pricePerDay;
                $poolPriceId = $priceModel?->id;

                // Still try to find a single item for allocation even with pool's direct price
                // This ensures product_id is always set for pool items
                if (! $poolSingleItem) {
                    $singleItems = $cartable->singleProducts;
                    foreach ($singleItems as $single) {
                        // Find first single with available capacity
                        $available = $single->manage_stock ? $single->getAvailableStock() : PHP_INT_MAX;
                        if ($available > 0) {
                            // Check how many are already in cart for this single
                            $inCart = $this->items()
                                ->where('purchasable_id', $cartable->getKey())
                                ->where('purchasable_type', get_class($cartable))
                                ->where('product_id', $single->id)
                                ->sum('quantity');

                            if ($available === PHP_INT_MAX || $inCart < $available) {
                                $poolSingleItem = $single;
                                break;
                            }
                        }
                    }
                }
            }
        } else {
            $pricePerDay = $cartable->getCurrentPrice();
            $regularPricePerDay = $cartable->getCurrentPrice(false) ?? $pricePerDay;
        }

        // Ensure prices are not null
        if ($pricePerDay === null) {
            if ($is_pool) {
                // For pool products, throw specific error when neither pool nor single items have prices
                throw HasNoPriceException::poolProductNoPriceAndNoSingleItemPrices($cartable->name);
            }
            throw new ProductHasNoPriceException($cartable->name);
        }

        // Calculate days if booking dates provided
        $days = 1;
        if ($from && $until) {
            $days = $this->calculateBookingDays($from, $until);
        }

        // Calculate price per unit for the entire period and round to nearest cent for consistency
        if ($is_booking) {
            // For bookings, price scales with days
            $pricePerUnit = (int) round($pricePerDay * $days);
            $regularPricePerUnit = (int) round($regularPricePerDay * $days);
        } else {
            // For non-bookings, price is per unit regardless of days
            $pricePerUnit = (int) round($pricePerDay);
            $regularPricePerUnit = (int) round($regularPricePerDay);
        }

        // Defensive check - ensure pricePerUnit is not null
        if ($pricePerUnit === null) {
            throw new PriceCalculationException($cartable->name, $pricePerDay, $days);
        }

        // Store the base unit_amount (price for 1 quantity, 1 day) in cents
        $unitAmount = (int) round($pricePerDay);

        // Calculate total price
        $totalPrice = $pricePerUnit * $quantity;

        if ($existingItem) {
            // Update quantity and subtotal
            $newQuantity = $existingItem->quantity + $quantity;
            $existingItem->update([
                'quantity' => $newQuantity,
                'subtotal' => $pricePerUnit * $newQuantity,
            ]);

            return $existingItem->fresh();
        }

        // Determine price_id and currency for the cart item
        $priceId = null;
        $currency = null;
        if ($cartable instanceof Product) {
            // For pool products, use the single item's price_id and currency
            if ($is_pool && $poolPriceId) {
                $priceId = $poolPriceId;
                // Get currency from poolItemData if available
                $poolItemData = $cartable->getNextAvailablePoolItemWithPrice($this, null, $from, $until);
                $currency = $poolItemData['currency'] ?? null;
            } else {
                // Get the default price for the product
                $defaultPrice = $cartable->defaultPrice()->first();
                $priceId = $defaultPrice?->id;
                $currency = $defaultPrice?->currency;
            }
        } elseif ($cartable instanceof ProductPrice) {
            // If adding a ProductPrice directly, use its ID and currency
            $priceId = $cartable->id;
            $currency = $cartable->currency;
        }

        // Create new cart item
        $cartItem = $this->items()->create([
            'purchasable_id' => $itemPurchasable->getKey(),
            'purchasable_type' => get_class($itemPurchasable),
            'product_id' => ($cartable instanceof Product && $cartable->isPool() && $poolSingleItem) ? $poolSingleItem->id : null,
            'price_id' => $priceId,
            'quantity' => $quantity,
            'currency' => $currency,
            'price' => $pricePerUnit,  // Price per unit for the period
            'regular_price' => $regularPricePerUnit,
            'unit_amount' => $unitAmount,  // Base price for 1 quantity, 1 day (in cents)
            'subtotal' => $totalPrice,  // Total for all units
            'parameters' => $parameters,
            'from' => ($is_booking) ? $from : null,
            'until' => ($is_booking) ? $until : null,
        ]);

        // Touch activity timestamp
        $this->touchActivity();

        return $cartItem;
    }

    /**
     * Enforce the `max_per_cart` and `max_per_user` caps declared on the
     * product (if any) before the item is actually added.
     *
     * `max_per_cart` counts every quantity of this product already living in
     * the cart, regardless of dates / parameters / which single-item a pool
     * allocation picked. It's a flat "you can have at most N of this thing
     * in your cart" rule — the simplest mental model for shop admins.
     *
     * `max_per_user` is summed across the customer's already-placed
     * {@see ProductPurchase} rows (any status except CART/FAILED — pending
     * and unpaid still count, otherwise a customer could spam an unpaid
     * order to bypass the cap) PLUS what's currently in the cart. Guest
     * carts (`customer_id = null`) are not subject to the per-user cap,
     * because there is no identity to count against.
     *
     * Both caps are skipped silently when the cartable is not a Product
     * instance — non-Product cartables (e.g. host-app models using
     * IsSimplePurchasable) do not own these columns.
     *
     * @throws ExceedsMaxPerCartException
     * @throws ExceedsMaxPerUserException
     */
    protected function enforcePurchaseLimits(Model $cartable, int $quantity): void
    {
        // Only Product owns these columns. ProductPrice etc. inherit caps
        // from the underlying product, so resolve through .purchasable when
        // a price was passed directly.
        $product = match (true) {
            $cartable instanceof Product => $cartable,
            $cartable instanceof ProductPrice && $cartable->purchasable instanceof Product => $cartable->purchasable,
            default => null,
        };

        if (! $product) {
            return;
        }

        $maxPerCart = $product->max_per_cart;
        $maxPerUser = $product->max_per_user;

        if ($maxPerCart === null && $maxPerUser === null) {
            return;
        }

        // Count what's already in this cart for the same product. Pool
        // products may be split across multiple cart_items (different
        // single-item allocations / price tiers), so we sum by
        // purchasable_id + purchasable_type rather than by cart_item.id.
        $alreadyInCart = (int) $this->items()
            ->where('purchasable_id', $product->getKey())
            ->where('purchasable_type', get_class($product))
            ->sum('quantity');

        if ($maxPerCart !== null && ($alreadyInCart + $quantity) > $maxPerCart) {
            throw ExceedsMaxPerCartException::forProduct(
                (string) $product->name,
                $maxPerCart,
                $alreadyInCart,
                $quantity
            );
        }

        if ($maxPerUser !== null && $this->customer_id && $this->customer_type) {
            // PENDING / UNPAID still count — only carts (not yet committed)
            // and explicitly failed payments are excluded. This prevents the
            // common bypass of "place 10 unpaid orders to dodge the cap."
            $alreadyPurchased = (int) ProductPurchase::query()
                ->where('purchaser_id', $this->customer_id)
                ->where('purchaser_type', $this->customer_type)
                ->where('purchasable_id', $product->getKey())
                ->where('purchasable_type', get_class($product))
                ->whereNotIn('status', [
                    PurchaseStatus::CART->value,
                    PurchaseStatus::FAILED->value,
                ])
                ->sum('quantity');

            if (($alreadyPurchased + $alreadyInCart + $quantity) > $maxPerUser) {
                throw ExceedsMaxPerUserException::forProduct(
                    (string) $product->name,
                    $maxPerUser,
                    $alreadyPurchased,
                    $alreadyInCart,
                    $quantity
                );
            }
        }
    }

    public function removeFromCart(
        Model $cartable,
        int $quantity = 1,
        array $parameters = []
    ): CartItem|true {
        $this->closeOpenCheckout();

        return tap($this->removeLine($cartable, $quantity, $parameters), fn () => $this->holdStock());
    }

    /**
     * Set a line to a quantity. With `shop.cart.reservation` on only as far as there are pieces.
     *
     * @throws NotEnoughStockException
     */
    public function setLineQuantity(CartItem $item, int $quantity): CartItem
    {
        if (! static::holdsStock() || ! $item->purchasable) {
            return tap($item)->update(['quantity' => $quantity]);
        }

        // Counted from the line as it is under the lock, not as it was when the request came in.
        return $this->addingStock(
            $item->price()->first() ?? $item->purchasable,
            fn () => $quantity - (int) $this->items()->whereKey($item->getKey())->value('quantity'),
            fn () => tap($item->refresh())->update(['quantity' => $quantity]),
        )->refresh();
    }

    /** The removing itself, see {@see self::removeFromCart()}. */
    protected function removeLine(Model $cartable, int $quantity, array $parameters): CartItem|true
    {
        // If a CartItem is passed directly, handle it
        if ($cartable instanceof CartItem) {
            $item = $cartable;

            if ($item->quantity > $quantity) {
                // Decrease quantity
                $newQuantity = $item->quantity - $quantity;
                $item->update([
                    'quantity' => $newQuantity,
                    'subtotal' => $item->price * $newQuantity,
                ]);
            } else {
                // Remove item from cart
                $item->delete();
            }

            return $item;
        }

        // Otherwise, find the cart item by purchasable
        $items = $this->items()
            ->where('purchasable_id', $cartable->getKey())
            ->where('purchasable_type', get_class($cartable))
            ->get()
            ->filter(function ($item) use ($parameters) {
                $existingParams = is_array($item->parameters)
                    ? $item->parameters
                    : (array) $item->parameters;
                ksort($existingParams);
                ksort($parameters);

                return $existingParams === $parameters;
            });

        if ($items->isEmpty()) {
            return true;
        }

        // For pool products with multiple cart items at different prices,
        // remove from the highest-priced item first (LIFO behavior)
        $item = $items->sortByDesc('price')->first();

        if ($item) {
            if ($item->quantity > $quantity) {
                // Decrease quantity
                $newQuantity = $item->quantity - $quantity;
                $item->update([
                    'quantity' => $newQuantity,
                    'subtotal' => $item->price * $newQuantity,
                ]);
            } else {
                // Remove item from cart
                $item->delete();
            }
        }

        // Touch activity timestamp
        $this->touchActivity();

        return $item ?? true;
    }

    /**
     * Get calendar availability for all items in the cart.
     *
     * This method aggregates availability across all cart items and returns
     * the minimum availability for each date. This is useful for booking systems
     * where you need to know when ALL items in a cart can be booked together.
     *
     * For each date, it calculates the minimum number of complete cart "sets"
     * that could be fulfilled. A set is fulfilled when all items have at least
     * one unit available.
     *
     * Returns associative array with keys:
     *  - 'max_available' => Shows the peak available "sets" in the date range
     *  - 'min_available' => Shows the lowest available "sets" in the date range
     *  - 'dates' => An array of dates with their respective min/max availability
     *  - 'items' => Individual item availability data (for debugging)
     *
     * @param  \DateTimeInterface|null  $from  Start date of the range (optional, defaults to today)
     * @param  \DateTimeInterface|null  $until  End date of the range (optional, defaults to 30 days)
     * @return array Associative array with 'max_available', 'min_available', 'dates', and 'items'
     */
    public function calendarAvailability(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null
    ): array {
        $fromDate = Carbon::parse($from ?? now())->startOfDay();
        $untilDate = Carbon::parse($until ?? $fromDate->copy()->addDays(30))->endOfDay();

        // Load items with their purchasable products
        if (! $this->relationLoaded('items')) {
            $this->load('items.purchasable');
        }

        $items = $this->items;

        if ($items->isEmpty()) {
            return [
                'max_available' => PHP_INT_MAX,
                'min_available' => PHP_INT_MAX,
                'dates' => [],
                'items' => [],
            ];
        }

        // Collect availability data for each unique product in the cart
        $productAvailabilities = [];
        $itemDetails = [];

        // Group items by product to handle multiple quantities of the same product
        $productQuantities = [];
        foreach ($items as $item) {
            $product = $item->purchasable;
            if (! $product) {
                continue;
            }

            $productKey = get_class($product).'|'.$product->id;
            if (! isset($productQuantities[$productKey])) {
                $productQuantities[$productKey] = [
                    'product' => $product,
                    'quantity' => 0,
                ];
            }
            $productQuantities[$productKey]['quantity'] += $item->quantity;
        }

        // Get calendar availability for each unique product
        foreach ($productQuantities as $productKey => $data) {
            $product = $data['product'];
            $requiredQuantity = $data['quantity'];

            // Check if product has the calendarAvailability method (uses HasStocks trait)
            if (method_exists($product, 'calendarAvailability')) {
                $availability = $product->calendarAvailability($from, $until);
                $productAvailabilities[$productKey] = [
                    'availability' => $availability,
                    'required_quantity' => $requiredQuantity,
                ];
                $itemDetails[$productKey] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name ?? 'Unknown',
                    'required_quantity' => $requiredQuantity,
                    'availability' => $availability,
                ];
            } else {
                // Product doesn't have stock management - treat as unlimited
                $productAvailabilities[$productKey] = [
                    'availability' => [
                        'max_available' => PHP_INT_MAX,
                        'min_available' => PHP_INT_MAX,
                        'dates' => [],
                    ],
                    'required_quantity' => $requiredQuantity,
                ];
                $itemDetails[$productKey] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name ?? 'Unknown',
                    'required_quantity' => $requiredQuantity,
                    'availability' => [
                        'max_available' => PHP_INT_MAX,
                        'min_available' => PHP_INT_MAX,
                        'dates' => [],
                    ],
                ];
            }
        }

        // If no products have availability data, return unlimited
        if (empty($productAvailabilities)) {
            return [
                'max_available' => PHP_INT_MAX,
                'min_available' => PHP_INT_MAX,
                'dates' => [],
                'items' => $itemDetails,
            ];
        }

        // Build the combined calendar
        $dates = [];
        $globalMin = PHP_INT_MAX;
        $globalMax = PHP_INT_MIN;

        $currentDate = $fromDate->copy();
        while ($currentDate->lte($untilDate)) {
            $dateKey = $currentDate->toDateString();
            $dayMin = PHP_INT_MAX;
            $dayMax = PHP_INT_MAX;

            foreach ($productAvailabilities as $productKey => $data) {
                $availability = $data['availability'];
                $requiredQuantity = $data['required_quantity'];

                // Get the availability for this date
                if (isset($availability['dates'][$dateKey])) {
                    $productDayData = $availability['dates'][$dateKey];
                    $productDayMin = $productDayData['min'] ?? 0;
                    $productDayMax = $productDayData['max'] ?? 0;
                } else {
                    // No specific date data - use overall availability
                    $productDayMin = $availability['min_available'] ?? 0;
                    $productDayMax = $availability['max_available'] ?? 0;
                }

                // Calculate how many "sets" of the required quantity are available
                if ($productDayMin === PHP_INT_MAX) {
                    $setsMin = PHP_INT_MAX;
                } else {
                    $setsMin = $requiredQuantity > 0 ? intdiv($productDayMin, $requiredQuantity) : PHP_INT_MAX;
                }

                if ($productDayMax === PHP_INT_MAX) {
                    $setsMax = PHP_INT_MAX;
                } else {
                    $setsMax = $requiredQuantity > 0 ? intdiv($productDayMax, $requiredQuantity) : PHP_INT_MAX;
                }

                // The cart availability is limited by the product with the least availability
                $dayMin = min($dayMin, $setsMin);
                $dayMax = min($dayMax, $setsMax);
            }

            // Handle PHP_INT_MAX edge case
            if ($dayMin === PHP_INT_MAX) {
                $dayMin = PHP_INT_MAX;
            }
            if ($dayMax === PHP_INT_MAX) {
                $dayMax = PHP_INT_MAX;
            }

            $dates[$dateKey] = [
                'min' => $dayMin,
                'max' => $dayMax,
            ];

            if ($dayMin !== PHP_INT_MAX) {
                $globalMin = min($globalMin, $dayMin);
            }
            if ($dayMax !== PHP_INT_MAX && $dayMax !== PHP_INT_MIN) {
                $globalMax = max($globalMax, $dayMax);
            } elseif ($dayMax === PHP_INT_MAX && $globalMax === PHP_INT_MIN) {
                // All products have unlimited availability
                $globalMax = PHP_INT_MAX;
            }

            $currentDate->addDay();
        }

        return [
            'max_available' => $globalMax === PHP_INT_MIN ? 0 : $globalMax,
            'min_available' => $globalMin === PHP_INT_MAX ? PHP_INT_MAX : $globalMin,
            'dates' => $dates,
            'items' => $itemDetails,
        ];
    }

    /**
     * Customer-facing checkout-calendar payload for the cart.
     *
     * Wraps {@see self::calendarAvailability()} and adds everything the
     * order-overview / date-picker UIs need in a single shot, so the
     * frontend doesn't have to re-derive it from raw per-day maps:
     *
     *  - `dates`: visible-window-only `iso => bool` bookable flag, which
     *    drives the calendar's per-day dots.
     *  - `items[]`: one entry per cart_item with duration-aware
     *    suggestions and a visible-window-scoped `dates_unavailable` list:
     *      - `available_for_selected` — every day of cart.from..cart.until
     *        has enough stock for this item's required quantity.
     *      - `closest_before` — END date of the latest duration-fitting
     *        bookable window strictly before cart.from. Reads naturally
     *        as "bookable UNTIL X".
     *      - `closest_after` — START date of the earliest duration-fitting
     *        bookable window strictly after cart.from. Walks from
     *        cart.from+1 (not cart.until+1) so a selection that overlaps
     *        a short outage still surfaces the FIRST recovery date,
     *        not "the next free duration past your chosen end".
     *      - `ever_available` — at least one day in the wide search window
     *        has stock for this item. Distinguishes "temporary date
     *        conflict" from "permanently sold out".
     *      - `dates_unavailable[]` — ISO dates within the visible window
     *        where this single item is blocked. The frontend unions these
     *        across items to paint red dots / hover tooltips.
     *      - `dates_partial[]` — ISO dates within the visible window where
     *        the day STARTS or ENDS with enough stock for this item but
     *        drops below the required quantity at some point inside the
     *        day (e.g. someone booked from 16:00 → the morning is still
     *        bookable). Drives the orange "partially available" dot on
     *        the checkout calendar.
     *      - `partial_windows[iso]` — list of `{from: 'HH:MM', until: 'HH:MM'}`
     *        windows on each partial day during which stock is sufficient
     *        for this item. Lets the cart line render copy like "Bookable
     *        only from 06:00–16:00" so the customer understands which
     *        slice of the day still works.
     *
     * Performance: `$searchDays` bounds the closest-date search to a few
     * months each side of the visible window. The default of 90 keeps the
     * underlying per-product stock scan cheap; raise it for sparse
     * calendars where bookings cluster far from the customer's selection.
     *
     * @return array{
     *     dates: array<string, bool>,
     *     items: list<array{
     *         cart_item_id: int|string,
     *         product_id: int|string,
     *         product_name: string,
     *         required_quantity: int,
     *         available_for_selected: bool,
     *         closest_before: ?string,
     *         closest_after: ?string,
     *         ever_available: bool,
     *         dates_unavailable: list<string>,
     *         dates_partial: list<string>,
     *         partial_windows: array<string, list<array{from: string, until: string}>>,
     *     }>,
     * }
     */
    public function calendarAvailabilityHints(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null,
        int $searchDays = 90,
    ): array {
        $visibleStart = Carbon::parse($from ?? now())->startOfDay();
        $visibleEnd = Carbon::parse($until ?? $visibleStart->copy()->addDays(30))->endOfDay();
        $searchStart = $visibleStart->copy()->subDays($searchDays)->startOfDay();
        $searchEnd = $visibleEnd->copy()->addDays($searchDays)->endOfDay();

        // One pass over the WIDE range — the inner calendarAvailability()
        // already groups duplicate products and aggregates per-day, so we
        // don't re-pay that cost per cart_item.
        $availability = $this->calendarAvailability($searchStart, $searchEnd);

        $visibleStartIso = $visibleStart->toDateString();
        $visibleEndIso = $visibleEnd->toDateString();

        $dates = [];
        foreach (($availability['dates'] ?? []) as $iso => $row) {
            if ($iso < $visibleStartIso || $iso > $visibleEndIso) {
                continue;
            }
            $dates[$iso] = ($row['max'] ?? 0) >= 1;
        }

        $selectedFromIso = $this->from ? Carbon::parse($this->from)->toDateString() : null;
        $selectedUntilIso = $this->until ? Carbon::parse($this->until)->toDateString() : null;
        $durationDays = 1;
        if ($selectedFromIso && $selectedUntilIso) {
            $durationDays = max(
                1,
                Carbon::parse($selectedFromIso)->startOfDay()
                    ->diffInDays(Carbon::parse($selectedUntilIso)->startOfDay()) + 1
            );
        }

        // Items relation is guaranteed loaded by calendarAvailability().
        $items = [];
        foreach (($availability['items'] ?? []) as $itemBlock) {
            $required = (int) ($itemBlock['required_quantity'] ?? 1);
            $dayRows = $itemBlock['availability']['dates'] ?? [];
            // Parallel intraday-transitions map — present only for days
            // where stock dips during the day (the underlying
            // calendarAvailability() omits the key for uniform days).
            $transitionsByDay = $itemBlock['availability']['transitions'] ?? [];

            $cartItemIds = $this->items
                ->where('purchasable_id', $itemBlock['product_id'])
                ->pluck('id')
                ->all();

            $isAvailableOn = fn (string $iso): bool => isset($dayRows[$iso]) && ($dayRows[$iso]['max'] ?? 0) >= $required;

            $availableForSelected = $selectedFromIso && $selectedUntilIso;
            if ($availableForSelected) {
                $cursor = Carbon::parse($selectedFromIso);
                $end = Carbon::parse($selectedUntilIso);
                while ($cursor->lte($end)) {
                    if (! $isAvailableOn($cursor->toDateString())) {
                        $availableForSelected = false;
                        break;
                    }
                    $cursor->addDay();
                }
            }

            $windowFitsAt = function (string $startIso) use (&$isAvailableOn, $durationDays, $searchEnd): bool {
                $cursor = Carbon::parse($startIso);
                for ($i = 0; $i < $durationDays; $i++) {
                    if ($cursor->gt($searchEnd)) {
                        return false;
                    }
                    if (! $isAvailableOn($cursor->toDateString())) {
                        return false;
                    }
                    $cursor->addDay();
                }

                return true;
            };

            $closestBefore = null;
            $closestAfter = null;
            if ($selectedFromIso) {
                // closest_before: latest END strictly before cart.from
                // with a duration window ending on it ("bookable UNTIL X").
                $candidateEnd = Carbon::parse($selectedFromIso)->subDay();
                while ($candidateEnd->gte($searchStart)) {
                    $start = $candidateEnd->copy()->subDays($durationDays - 1);
                    if ($start->gte($searchStart) && $windowFitsAt($start->toDateString())) {
                        $closestBefore = $candidateEnd->toDateString();
                        break;
                    }
                    $candidateEnd->subDay();
                }

                // closest_after: earliest START strictly after cart.from
                // — walking from cart.from+1 (NOT cart.until+1) so a
                // selection overlapping a short outage surfaces the
                // FIRST recovery date even when it sits inside the
                // user's chosen range. windowFitsAt skips over blocked
                // middle days for free.
                $earliestStart = Carbon::parse($selectedFromIso)->addDay();
                while ($earliestStart->lte($searchEnd)) {
                    if ($windowFitsAt($earliestStart->toDateString())) {
                        $closestAfter = $earliestStart->toDateString();
                        break;
                    }
                    $earliestStart->addDay();
                }
            }

            $everAvailable = false;
            foreach ($dayRows as $row) {
                if (($row['max'] ?? 0) >= $required) {
                    $everAvailable = true;
                    break;
                }
            }

            $datesUnavailable = [];
            $datesPartial = [];
            $partialWindows = [];
            foreach ($dayRows as $iso => $row) {
                if ($iso < $visibleStartIso || $iso > $visibleEndIso) {
                    continue;
                }
                $max = $row['max'] ?? 0;
                $min = $row['min'] ?? 0;
                if ($max < $required) {
                    // Day NEVER reaches required stock — fully blocked.
                    $datesUnavailable[] = $iso;
                } elseif ($min < $required) {
                    // Day has at least one moment with enough stock and at
                    // least one moment without — partial availability. We
                    // derive bookable windows from the per-day transitions
                    // when the underlying calendarAvailability exposed them
                    // (only present on partial days, by design).
                    $datesPartial[] = $iso;
                    $transitions = $transitionsByDay[$iso] ?? [];
                    if (! empty($transitions)) {
                        $windows = [];
                        $windowFrom = null;
                        foreach ($transitions as $t) {
                            $available = (int) ($t['available'] ?? 0);
                            $time = (string) ($t['time'] ?? '00:00');
                            $isOk = $available >= $required;
                            if ($isOk && $windowFrom === null) {
                                $windowFrom = $time;
                            } elseif (! $isOk && $windowFrom !== null) {
                                // Skip zero-length windows that show up when
                                // two transitions land on the same minute.
                                if ($windowFrom !== $time) {
                                    $windows[] = ['from' => $windowFrom, 'until' => $time];
                                }
                                $windowFrom = null;
                            }
                        }
                        if ($windowFrom !== null) {
                            // Open window runs to end-of-day.
                            $windows[] = ['from' => $windowFrom, 'until' => '23:59'];
                        }
                        if (! empty($windows)) {
                            $partialWindows[$iso] = $windows;
                        }
                    }
                }
            }

            foreach ($cartItemIds as $cartItemId) {
                $items[] = [
                    'cart_item_id' => $cartItemId,
                    'product_id' => $itemBlock['product_id'],
                    'product_name' => $itemBlock['product_name'],
                    'required_quantity' => $required,
                    'available_for_selected' => $availableForSelected,
                    'closest_before' => $closestBefore,
                    'closest_after' => $closestAfter,
                    'ever_available' => $everAvailable,
                    'dates_unavailable' => $datesUnavailable,
                    'dates_partial' => $datesPartial,
                    'partial_windows' => $partialWindows,
                ];
            }
        }

        return [
            'dates' => empty($dates) ? [] : $dates,
            'items' => $items,
        ];
    }

    /**
     * Validate cart for checkout without converting it
     *
     * Checks:
     * 1. Cart is not already converted
     * 2. Cart is not empty
     * 3. All items have required information
     * 4. Stock is available for all items (for booking/pool products with dates)
     *
     * @throws \Exception
     */
    public function validateForCheckout(bool $throws = true): bool
    {
        // Check if cart is already converted
        if ($this->isConverted()) {
            if ($throws) {
                throw new CartAlreadyConvertedException;
            } else {
                return false;
            }
        }

        $items = $this->items()
            ->with('purchasable')
            ->get();

        if ($items->isEmpty()) {
            if ($throws) {
                throw new CartEmptyException;
            } else {
                return false;
            }
        }

        // Validate that all items have required information before checkout
        foreach ($items as $item) {
            $adjustments = $item->requiredAdjustments();
            if (! empty($adjustments)) {
                $product = $item->purchasable;
                $productName = $product ? $product->name : 'Unknown Product';
                $missingFields = implode(', ', array_keys($adjustments));

                if ($throws) {
                    throw new CartItemMissingInformationException($productName, $missingFields);
                } else {
                    return false;
                }
            }
        }

        // Validate stock availability for all items
        foreach ($items as $item) {
            $product = $item->purchasable;

            if (! ($product instanceof Product)) {
                continue;
            }

            // Use effective dates (item-specific or cart fallback)
            $from = $item->getEffectiveFromDate();
            $until = $item->getEffectiveUntilDate();

            // For pool products, check pool availability
            if ($product->isPool()) {
                if ($from && $until) {
                    // Get available quantity considering existing cart items and pending purchases
                    $available = $product->getPoolMaxQuantity($from, $until);

                    // Calculate how much of this cart's items are already counted
                    // We need to check if there's still enough stock for what's in this cart
                    $cartItemsForPool = $items->filter(
                        fn ($i) => $i->purchasable_id === $product->id &&
                            $i->purchasable_type === get_class($product)
                    );
                    $totalInCart = $cartItemsForPool->sum('quantity');

                    if ($available !== PHP_INT_MAX && $totalInCart > $available) {
                        if ($throws) {
                            throw new NotEnoughStockException(
                                "Pool product '{$product->name}' has only {$available} items available for the period ".
                                    "{$from->format('Y-m-d')} to {$until->format('Y-m-d')}. Cart has: {$totalInCart}"
                            );
                        } else {
                            return false;
                        }
                    }
                } else {
                    // Without dates, check general pool availability
                    $available = $product->getPoolMaxQuantity();
                    $totalInCart = $items->filter(
                        fn ($i) => $i->purchasable_id === $product->id &&
                            $i->purchasable_type === get_class($product)
                    )->sum('quantity');

                    if ($available !== PHP_INT_MAX && $totalInCart > $available) {
                        if ($throws) {
                            throw new NotEnoughStockException(
                                "Pool product '{$product->name}' has only {$available} items available. Cart has: {$totalInCart}"
                            );
                        } else {
                            return false;
                        }
                    }
                }
            } elseif ($product->isBooking() && $product->manage_stock) {
                // For booking products with managed stock
                if ($from && $until) {
                    if (! $product->isAvailableForBooking($from, $until, $item->quantity)) {
                        if ($throws) {
                            throw new NotEnoughStockException(
                                "Booking product '{$product->name}' is not available for the period ".
                                    "{$from->format('Y-m-d')} to {$until->format('Y-m-d')}. Requested: {$item->quantity}"
                            );
                        } else {
                            return false;
                        }
                    }
                }
            } elseif ($product->manage_stock && ! static::holdsStock()) {
                // For regular products with managed stock (held ones are checked below, all lines together)
                $available = $product->getAvailableStock();
                if ($item->quantity > $available) {
                    if ($throws) {
                        throw new NotEnoughStockException(
                            "Product '{$product->name}' has only {$available} items in stock. Requested: {$item->quantity}"
                        );
                    } else {
                        return false;
                    }
                }
            }
        }

        // With shop.cart.reservation on: what other carts keep is not available to this one.
        $short = static::holdsStock() ? $this->linesWithLimits()->first(fn (CartItem $line) => $line->maxQuantity !== null && $line->quantity > $line->maxQuantity) : null;

        if ($short) {
            if ($throws) {
                throw new NotEnoughStockException("Product '{$short->purchasable->name}' has only {$short->maxQuantity} items in stock. Requested: {$short->quantity}");
            }

            return false;
        }

        return true;
    }

    /**
     * Convert this cart into purchases (atomic checkout).
     *
     * This method performs an in-database checkout and is intended to be safe against
     * concurrent requests. It does not take payment; it turns each cart item into a
     * purchase and (where applicable) claims stock for the booked timespan.
     *
     * Step-by-step:
     * 1) Start a database transaction so the entire checkout is atomic.
     * 2) Lock the cart row (`lockForUpdate`) to prevent concurrent checkouts of the same cart.
     * 3) Validate the cart via `validateForCheckout()`:
     *    - cart is not already converted
     *    - cart is not empty
     *    - all items have required information (e.g. booking dates)
     *    - stock is available for each item (including booking/pool checks when dates exist)
     * 4) Load cart items with their `purchasable` models.
     * 5) For each cart item:
     *    a) Resolve the purchasable product and lock it (when supported) to reduce stock race conditions.
     *    b) Determine quantity.
     *    c) Resolve booking dates:
     *       - Prefer the cart-item `from`/`until` columns.
     *       - Fallback to legacy `$item->parameters['from'|'until']` for BOOKING/POOL items.
     *       - Parse string dates into Carbon instances.
     *    d) If the product is a pool:
     *       - If the pool contains booking single items, a timespan is required.
     *       - When a timespan exists and booking singles are used, claim stock:
     *         - Use a pre-allocated single item from the `product_id` column when present.
     *         - Otherwise call the pool stock claiming logic (`claimPoolStock`).
     *         - Persist claimed single-item IDs into cart item meta (`claimed_single_items`).
     *    e) If the product is a non-pool booking product, require a timespan.
     *    f) Create a purchase via `$this->customer->purchase(...)` using the product's first price,
     *       passing quantity and booking dates.
     *    g) Link the purchase back to the cart (`cart_id`) and link the cart item to the purchase (`purchase_id`).
     * 6) Mark the cart as converted by setting `converted_at`.
     * 7) Commit the transaction and return the updated cart instance.
     *
     * Side effects:
     * - Creates one purchase record per cart item.
     * - Claims stock for booking/pool items when dates are provided and required.
     * - Updates cart items with `purchase_id` and the cart with `converted_at`.
     *
     * @return static The converted cart (fresh state within the transaction scope).
     *
     * @throws CartAlreadyConvertedException
     * @throws CartEmptyException
     * @throws CartItemMissingInformationException
     * @throws NotEnoughStockException
     * @throws \Throwable For any other unexpected failures during checkout/stock claiming.
     */
    public function checkout(): static
    {
        $checkout = function () {
            // Lock the cart to prevent concurrent checkouts
            $this->lockForUpdate();

            // Validate cart before proceeding
            $this->validateForCheckout();

            // The pieces leave the stock below, so they are no longer kept as well.
            if (static::holdsStock()) {
                $this->items()->update(['reserved_until' => null]);
            }

            $items = $this->items()
                ->with('purchasable')
                ->get();

            // Create ProductPurchase for each cart item
            foreach ($items as $item) {
                $product = $item->purchasable;

                // Lock the product to prevent race conditions on stock
                if ($product instanceof Product && method_exists($product, 'lockForUpdate')) {
                    $product = $product->lockForUpdate()->find($product->id);
                }

                $quantity = $item->quantity;

                // Get booking dates from cart item directly (preferred) or from parameters (legacy)
                $from = $item->from;
                $until = $item->until;

                if (! $from || ! $until) {
                    if (($product->type === ProductType::BOOKING || $product->type === ProductType::POOL) && $item->parameters) {
                        $params = is_array($item->parameters) ? $item->parameters : (array) $item->parameters;
                        $from = $params['from'] ?? null;
                        $until = $params['until'] ?? null;

                        // Convert to Carbon instances if they're strings
                        if ($from && is_string($from)) {
                            $from = Carbon::parse($from);
                        }
                        if ($until && is_string($until)) {
                            $until = Carbon::parse($until);
                        }
                    }
                }

                // Handle pool products with booking single items
                if ($product instanceof Product && $product->isPool()) {
                    // Check if pool with booking items requires timespan
                    if ($product->hasBookingSingleItems() && (! $from || ! $until)) {
                        throw new \Exception("Pool product '{$product->name}' with booking items requires a timespan (from/until dates).");
                    }

                    // If pool has timespan and has booking single items, claim stock from single items
                    if ($from && $until && $product->hasBookingSingleItems()) {
                        try {
                            // Check if we have pre-allocated single items from product_id column
                            $allocatedSingleId = $item->product_id;

                            if ($allocatedSingleId) {
                                // Use the pre-allocated single item from product_id
                                $singleItem = $item->product;
                                if (! $singleItem) {
                                    throw new \Exception("Allocated single item not found: {$allocatedSingleId}");
                                }

                                // Claim stock for this specific item
                                $singleItem->claimStock($quantity, $this, $from, $until, "Checkout from cart {$this->id}");
                                $claimedItems = [$singleItem];
                            } else {
                                // No pre-allocation, use standard pool claiming logic
                                $claimedItems = $product->claimPoolStock(
                                    $quantity,
                                    $this,
                                    $from,
                                    $until,
                                    "Checkout from cart {$this->id}"
                                );
                            }

                            // Store claimed items info in purchase meta
                            $item->updateMetaKey('claimed_single_items', array_map(fn ($i) => $i->id, $claimedItems));
                            $item->save();
                        } catch (\Exception $e) {
                            throw new \Exception("Failed to checkout pool product '{$product->name}': ".$e->getMessage());
                        }
                    }
                }

                // Validate booking products have required dates
                if ($product instanceof Product && $product->isBooking() && ! $product->isPool() && (! $from || ! $until)) {
                    throw new \Exception("Booking product '{$product->name}' requires a timespan (from/until dates).");
                }

                $purchase = $this->customer->purchase(
                    (static::holdsStock() ? $item->price()->first() : null) ?? $product->prices()->first(),
                    $quantity,
                    null,
                    $from,
                    $until
                );

                $purchase->update([
                    'cart_id' => $item->cart_id,
                ]);

                // Remove item from cart
                $item->update([
                    'purchase_id' => $purchase->id,
                ]);
            }

            $this->update([
                'converted_at' => now(),
                'status' => CartStatus::CONVERTED,
            ]);

            // Create an Order from this converted cart — via the configured
            // class so a host subclass (shop.models.order) is what gets built.
            $orderModel = config('shop.models.order', Order::class);
            $order = $orderModel::createFromCart($this);

            return $this;
        };

        return static::holdsStock() ? $this->withStockLocked(null, $checkout, attempts: 1) : DB::transaction($checkout);
    }

    /** Whether the purchasable is sold in more than one price, i.e. the buyer picked an option. */
    protected function sellsInOptions(mixed $purchasable): bool
    {
        if (! is_object($purchasable) || ! method_exists($purchasable, 'prices')) {
            return false;
        }

        return $purchasable->prices()->count() > 1;
    }

    /**
     * Resolve the Stripe `recurring` descriptor for a price, or null when the
     * price is one-time. Tolerates both the package's enum-cast model and a
     * host-app price model that stores `type`/`interval` as plain strings, so
     * it keeps working when `shop.models.product_price` is overridden.
     *
     * Stripe has no native "quarter" interval, so a quarterly cadence is
     * expressed as a 3-month interval.
     *
     * @param  mixed  $price  A ProductPrice (package or host) or null.
     * @return array{interval: string, interval_count: int}|null
     */
    protected function stripeRecurringFor($price): ?array
    {
        if (! $price) {
            return null;
        }

        $type = $price->type instanceof PriceType
            ? $price->type->value
            : (string) $price->type;

        if ($type !== PriceType::RECURRING->value) {
            return null;
        }

        $interval = $price->interval instanceof RecurringInterval
            ? $price->interval->value
            : (is_string($price->interval) ? $price->interval : null);

        if ($interval === null || $interval === '') {
            return null;
        }

        $count = (int) ($price->interval_count ?? 1);
        if ($count < 1) {
            $count = 1;
        }

        if ($interval === RecurringInterval::QUARTER->value) {
            return ['interval' => 'month', 'interval_count' => 3 * $count];
        }

        return ['interval' => $interval, 'interval_count' => $count];
    }

    /**
     * A product's text for its Stripe line: translated when the checkout names a locale,
     * the plain column otherwise (and when there is no translation).
     */
    protected function lineItemText(mixed $named, string $key, ?string $locale): ?string
    {
        $text = $locale !== null && method_exists($named, 'getLocalized') ? $named->getLocalized($key, $locale) : null;

        return is_string($text) && $text !== '' ? $text : ($named->{$key} ?? null);
    }

    /**
     * Create a Stripe Checkout Session for this cart
     *
     * This method:
     * - Validates the cart (doesn't convert it)
     * - Creates ProductPurchase records for each cart item (with PENDING status)
     * - Uses a synced Stripe Price for recurring lines (and dynamic price_data
     *   otherwise), so subscription and one-off carts both check out
     * - Picks `subscription` mode when the cart carries any recurring price,
     *   `payment` mode otherwise; mixing the two throws MixedCheckoutModeException
     * - Creates line items with descriptions including booking dates
     * - Returns the Stripe checkout session
     *
     * @param  array  $options  Optional session parameters (success_url, cancel_url, etc.). `locale` names and
     *                          describes the lines in that language, from the product's translations.
     * @param  string|null  $url  Optional fullPath URL for success and cancel URLs
     * @return mixed Stripe\Checkout\Session instance
     *
     * @throws \Exception
     */
    public function checkoutSession(array $options = [], ?string $url = null)
    {
        if (! config('shop.stripe.enabled')) {
            throw new \Exception('Stripe is not enabled');
        }

        // Ensure Stripe is initialized
        Stripe::setApiKey(config('services.stripe.secret'));

        // Validate cart before proceeding (doesn't convert it)
        $this->validateForCheckout();

        // Keep the pieces for as long as somebody can pay on Stripe's page, plus the time a
        // payment made in the last second needs to arrive (shop.cart.reservation).
        $payMinutes = max(30, (int) config('shop.cart.reservation.checkout_minutes', 30));
        $this->closeOpenCheckout();
        $this->holdStock($payMinutes + (int) config('shop.cart.reservation.grace_minutes', 10), strict: true);

        // Create ProductPurchase records for each cart item. A buyer who left an
        // earlier session (cancel, back button) may have changed the cart since:
        // pending purchases follow the lines as they are now, and the ones whose
        // line is gone are dropped, so the order paid for is the cart on screen.
        DB::transaction(function () {
            $this->unsetRelation('items');
            $linked = $this->items->pluck('purchase_id')->filter()->all();

            ProductPurchase::query()
                ->where('cart_id', $this->id)
                ->where('status', PurchaseStatus::PENDING)
                ->whereNotIn('id', $linked)
                ->delete();

            foreach ($this->items as $item) {
                $existing = $item->purchase_id ? ProductPurchase::find($item->purchase_id) : null;

                if ($existing && $existing->status === PurchaseStatus::PENDING) {
                    $existing->update([
                        'price_id' => $item->price_id,
                        'quantity' => $item->quantity,
                        'amount' => $item->subtotal,
                        'from' => $item->from,
                        'until' => $item->until,
                        'meta' => $item->meta,
                    ]);

                    continue;
                }

                // Skip if purchase already exists (and is past pending)
                if ($existing) {
                    continue;
                }

                $product = $item->purchasable;
                $from = $item->from;
                $until = $item->until;

                // Create purchase record with PENDING status
                $purchase = ProductPurchase::create([
                    'cart_id' => $this->id,
                    'price_id' => $item->price_id,
                    'purchasable_id' => $product->id,
                    'purchasable_type' => get_class($product),
                    'purchaser_id' => $this->customer_id,
                    'purchaser_type' => $this->customer_type,
                    'quantity' => $item->quantity,
                    'amount' => $item->subtotal,
                    'amount_paid' => 0,
                    'status' => PurchaseStatus::PENDING,
                    'from' => $from,
                    'until' => $until,
                    'meta' => $item->meta,
                ]);

                // Link purchase to cart item
                $item->update(['purchase_id' => $purchase->id]);
            }
        });

        $lineItems = [];
        // Track the kinds of pricing present so we can pick the session mode.
        // Stripe sessions are single-mode, so a cart may not mix the two.
        $hasRecurring = false;
        $hasOneTime = false;

        foreach ($this->items as $item) {
            $product = $item->purchasable;
            $priceModel = $item->price()->first()
                ?? ($product instanceof ProductPrice ? $product : null);

            // A line added by price id holds the price itself: name it after its product.
            $named = $product instanceof ProductPrice ? ($product->purchasable ?? $product) : $product;

            // Get product name (use short_description if available, otherwise name)
            $productName = $this->lineItemText($named, 'name', $options['locale'] ?? null) ?? 'Product ['.$named->id.']';

            // Optionally name the chosen option ("Flat Art – A4"), so a product sold in
            // several prices shows the buyer which one they pay for (shop.stripe.line_item_price_name).
            // A product with a single price has no option to name ("… – Default").
            $priceName = trim((string) ($priceModel?->name ?? ''));
            if ($priceName !== '' && config('shop.stripe.line_item_price_name', false) && $this->sellsInOptions($named)) {
                $productName .= ' – '.$priceName;
            }
            $description = $this->lineItemText($named, 'short_description', $options['locale'] ?? null);

            // Build description with booking dates if available
            if ($item->from && $item->until) {
                $fromFormatted = $item->from->format('M j, Y H:i');
                $untilFormatted = $item->until->format('M j, Y H:i');
                $description .= " from {$fromFormatted} to {$untilFormatted}";
            }

            // Price is already stored in cents, Stripe expects smallest currency unit
            $unitAmountCents = (int) $item->price;

            // Stripe wants lowercase ISO-4217 currency codes. Resolve from
            // the cart item's price relation first (the source of truth for
            // the line being charged), then the cart's own currency column,
            // then the package default — never assume the cart row has one.
            $lineCurrency = strtolower(
                $priceModel?->currency
                    ?? $this->currency
                    ?? config('shop.currency', 'usd')
            );

            // Recurring? Resolve the Stripe `recurring` descriptor for this line
            // (null for one-time prices). Quarterly has no native Stripe interval,
            // so it's expressed as a 3-month cadence.
            $recurring = $this->stripeRecurringFor($priceModel);

            if ($recurring !== null) {
                $hasRecurring = true;

                // Prefer a synced Stripe Price for recurring lines — it's the
                // canonical record Stripe already knows (name, tax behaviour,
                // metadata). Fall back to dynamic price_data + recurring block
                // when no stripe_price_id is on file.
                if (! empty($priceModel?->stripe_price_id)) {
                    $lineItems[] = [
                        'price' => $priceModel->stripe_price_id,
                        'quantity' => $item->quantity,
                    ];

                    continue;
                }

                $lineItems[] = [
                    'price_data' => [
                        'currency' => $lineCurrency,
                        'product_data' => [
                            'name' => $productName,
                            ...($description ? ['description' => $description] : []),
                        ],
                        'unit_amount' => $unitAmountCents,
                        'recurring' => $recurring,
                    ],
                    'quantity' => $item->quantity,
                ];

                continue;
            }

            $hasOneTime = true;

            // Build line item using price_data for dynamic pricing
            $lineItem = [
                'price_data' => [
                    'currency' => $lineCurrency,
                    'product_data' => [
                        'name' => $productName,
                        ...($description ? ['description' => $description] : []),
                    ],
                    'unit_amount' => $unitAmountCents,
                ],
                'quantity' => $item->quantity,
            ];

            $lineItems[] = $lineItem;
        }

        // A cart can't be both a subscription and a one-off in one Stripe
        // session — surface that explicitly rather than letting Stripe reject
        // it with an opaque error.
        if ($hasRecurring && $hasOneTime) {
            throw new MixedCheckoutModeException;
        }

        $mode = $hasRecurring ? 'subscription' : 'payment';

        $success_url = $url ?? $options['success_url'] ?? route('shop.stripe.success');
        $cancel_url = $url ?? $options['cancel_url'] ?? route('shop.stripe.cancel');

        $success_url = (strpos($success_url, '?'))
            ? $success_url.'&session_id={CHECKOUT_SESSION_ID}&cart_id='.$this->id
            : $success_url.'?session_id={CHECKOUT_SESSION_ID}&cart_id='.$this->id;

        $cancel_url = (strpos($cancel_url, '?'))
            ? $cancel_url.'&cart_id='.$this->id
            : $cancel_url.'?cart_id='.$this->id;

        // Prepare session parameters. payment_method_types comes from
        // shop.stripe.checkout.payment_method_types (['card'] unless configured;
        // null leaves it out so the Dashboard's payment methods apply).
        $methodTypes = $this->checkoutPaymentMethodTypes();
        $sessionParams = [
            ...($methodTypes !== null ? ['payment_method_types' => $methodTypes] : []),
            'currency' => strtolower($this->currency ?? config('shop.currency', 'usd')),
            'line_items' => $lineItems,
            'mode' => $mode,
            'success_url' => $success_url,
            'cancel_url' => $cancel_url,
            'client_reference_id' => $this->id,
            'metadata' => array_merge([
                'cart_id' => $this->id,
            ], $options['metadata'] ?? []),
        ];

        // Stripe closes the page when the hold ends. It wants at least 30 minutes, counted on
        // its own clock, hence the extra minute.
        if (static::holdsStock()) {
            $sessionParams['expires_at'] = now()->addMinutes($payMinutes + 1)->getTimestamp();
        }

        if ($adaptivePricing = $this->checkoutAdaptivePricing()) {
            $sessionParams['adaptive_pricing'] = $adaptivePricing;
        }

        // Propagate the cart id onto the subscription itself so invoice/
        // subscription webhooks can map back to this cart, not just the
        // originating checkout session.
        if ($mode === 'subscription') {
            $sessionParams['subscription_data'] = [
                'metadata' => array_merge([
                    'cart_id' => $this->id,
                ], $options['subscription_metadata'] ?? []),
            ];
        }

        // Add customer email if available
        if ($this->customer) {
            if (method_exists($this->customer, 'email')) {
                $sessionParams['customer_email'] = $this->customer->email;
            } elseif (isset($this->customer->email)) {
                $sessionParams['customer_email'] = $this->customer->email;
            }
        }

        // Allow custom session parameters
        if (isset($options['session_params'])) {
            $sessionParams = array_merge($sessionParams, $options['session_params']);
        }

        try {
            $session = Session::create($sessionParams);

            // Store session ID in cart meta
            $meta = $this->meta ?? (object) [];
            if (is_array($meta)) {
                $meta = (object) $meta;
            }
            $meta->stripe_session_id = $session->id;
            $this->update(['meta' => $meta]);

            Log::info('Stripe checkout session created', [
                'cart_id' => $this->id,
                'session_id' => $session->id,
            ]);

            return $session;
        } catch (\Exception $e) {
            Log::error('Stripe checkout session creation failed', [
                'cart_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            // Nobody is paying: back to the normal time.
            $this->holdStock();

            throw $e;
        }
    }

    /**
     * The `payment_method_types` sent to Stripe Checkout, from
     * `shop.stripe.checkout.payment_method_types`. A config without the key
     * keeps the historic ['card']; null or [] returns null (leave the key out,
     * so the payment methods enabled in the Stripe Dashboard apply). A
     * comma-separated string is accepted too.
     *
     * @return list<string>|null
     */
    protected function checkoutPaymentMethodTypes(): ?array
    {
        if (! config()->has('shop.stripe.checkout.payment_method_types')) {
            return ['card'];
        }

        $types = config('shop.stripe.checkout.payment_method_types');

        if (is_string($types)) {
            $types = explode(',', $types);
        }

        if (! is_array($types)) {
            return null;
        }

        $types = array_values(array_unique(array_filter(
            array_map(static fn ($type) => trim((string) $type), $types),
            static fn (string $type) => $type !== '',
        )));

        return $types === [] ? null : $types;
    }

    /**
     * The `adaptive_pricing` block for Stripe Checkout, from
     * `shop.stripe.checkout.adaptive_pricing`: null (the default) leaves it
     * out, true/false sends ['enabled' => bool].
     *
     * @return array{enabled: bool}|null
     */
    protected function checkoutAdaptivePricing(): ?array
    {
        $enabled = config('shop.stripe.checkout.adaptive_pricing');

        if ($enabled === null || $enabled === '') {
            return null;
        }

        $enabled = is_bool($enabled)
            ? $enabled
            : filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $enabled === null ? null : ['enabled' => $enabled];
    }

    /**
     * Get the checkout session link for this cart.
     *
     * This method returns:
     * - string: The checkout session URL if a session exists and is valid
     * - null: If no session exists or Stripe is not enabled
     * - false: If an error occurred while retrieving the session
     */
    public function checkoutSessionLink(array $option = [], ?string $url = null): string|null|false
    {
        // Validate cart - throw exceptions if validation fails
        // This ensures users know what's wrong instead of silently returning null
        $this->validateForCheckout();

        $checkoutSession = $this->checkoutSession($option, $url);

        if ($checkoutSession) {
            if (
                isset($checkoutSession->url)
                && ! empty($checkoutSession->url)
            ) {
                return $checkoutSession->url;
            }

            return false;
        }

        return null;
    }
}
