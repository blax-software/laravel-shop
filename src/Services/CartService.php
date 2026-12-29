<?php

declare(strict_types=1);

namespace Blax\Shop\Services;

use Blax\Shop\Models\Cart;
use Blax\Shop\Models\CartItem;
use Blax\Shop\Contracts\Cartable;
use Blax\Shop\Enums\ProductType;
use Blax\Shop\Exceptions\HasNoDefaultPriceException;
use Blax\Shop\Exceptions\HasNoPriceException;
use Blax\Shop\Exceptions\InvalidBookingConfigurationException;
use Blax\Shop\Exceptions\InvalidPoolConfigurationException;
use Blax\Shop\Exceptions\NotPurchasable;
use Blax\Shop\Models\Product;
use Blax\Shop\Traits\HasBookingPriceCalculation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;

class CartService
{
    use HasBookingPriceCalculation;
    /**
     * Session key for storing the current cart ID
     */
    public const CART_SESSION_KEY = 'blax_shop_cart_id';

    /**
     * Get current cart from session, or fall back to authenticated user's cart
     * Throws exception if no cart found in session and no user is authenticated
     *
     * @return Cart
     * @throws \Exception
     */
    public function current(): Cart
    {
        // Try to get cart from session first
        $cartId = session(self::CART_SESSION_KEY);
        if ($cartId) {
            $cart = Cart::find($cartId);
            if ($cart && !$cart->isExpired() && !$cart->isConverted()) {
                // If user is authenticated and session cart is a guest cart, clear it
                if (Auth::check() && !$cart->customer_id) {
                    session()->forget(self::CART_SESSION_KEY);
                } else {
                    return $cart;
                }
            } else {
                // Clear expired or converted cart from session
                session()->forget(self::CART_SESSION_KEY);
            }
        }

        // Fall back to authenticated user's cart
        $user = Auth::user();

        if (!$user) {
            return self::guest();
        }

        $cart = $user->currentCart();

        // Store the cart ID in session for future requests
        session([self::CART_SESSION_KEY => $cart->id]);

        return $cart;
    }

    /**
     * Get or create a guest cart by session ID
     * If no session ID provided, uses session()->getId()
     * Stores the cart ID in the session for future requests
     *
     * @param string|null $sessionId
     * @return Cart
     */
    public function guest(?string $sessionId = null): Cart
    {
        $sessionId = $sessionId ?? session(CartService::CART_SESSION_KEY) ?? session()->getId();

        $cart = Cart::firstOrCreate([
            'session_id' => $sessionId,
            'customer_id' => null,
            'customer_type' => null,
        ]);

        // A cart that became an order keeps its row but lets go of the session
        // (session_id is unique), so the guest shops on with an empty cart.
        if ($cart->isConverted()) {
            $cart->update(['session_id' => 'converted_'.$cart->getKey()]);

            $cart = Cart::create([
                'session_id' => $sessionId,
                'customer_id' => null,
                'customer_type' => null,
            ]);
        }

        // Store cart ID in session
        Cart::setSession($cart);

        return $cart;
    }

    /**
     * Get cart for specific user
     * Stores the cart ID in the session for future requests
     *
     * @param Authenticatable $user
     * @return Cart
     */
    public function forUser(Authenticatable $user): Cart
    {
        if (!method_exists($user, 'currentCart')) {
            throw new \Exception('User model must have shopping capabilities');
        }

        $cart = $user->currentCart();
        // Store cart ID in session
        Cart::setSession($cart);

        return $cart;
    }

    /**
     * Merge a guest cart into a user's current cart at login.
     *
     * laravel-shop had `shop.cart.merge_on_login` in config but no code ever
     * honoured it: `current()` merely *forgets* a guest session cart when a user
     * authenticates, it never moves the items over. This closes that gap.
     *
     * Items are RE-PARENTED (their cart_id is repointed) rather than re-added,
     * which preserves each line's already-claimed stock, resolved price and
     * booking dates instead of re-running add-to-cart side effects (and the
     * stock claim) a second time. The emptied guest cart is detached from its
     * session so it can't be re-adopted.
     *
     * Guarded: a cart that is the user's own cart, already owned by a customer,
     * or already converted, is returned untouched.
     *
     * @param Cart            $guestCart Guest cart to drain.
     * @param Authenticatable $user      User to receive the items (needs HasCart).
     * @return Cart The user's current cart.
     */
    public function mergeGuestIntoUser(Cart $guestCart, Authenticatable $user): Cart
    {
        if (!method_exists($user, 'currentCart')) {
            throw new \InvalidArgumentException('User model must have shopping capabilities (use the HasCart / HasShoppingCapabilities trait).');
        }

        $userCart = $user->currentCart();

        // Nothing to do: same cart, or the source isn't a drainable guest cart.
        if ($guestCart->is($userCart) || $guestCart->customer_id || $guestCart->isConverted()) {
            return $userCart;
        }

        // Both carts change: a payment page that is still open would charge for the old content.
        $guestCart->closeOpenCheckout();

        $moved = $guestCart->items()->update(['cart_id' => $userCart->getKey()]);

        if ($moved > 0) {
            $userCart->touchActivity();
            $userCart->closeOpenCheckout();
            $userCart->holdStock();
        }

        // Detach the emptied guest cart so adopt()/guest() can't resurrect it.
        $guestCart->update(['session_id' => 'merged_' . $guestCart->getKey()]);

        return $userCart->fresh();
    }

    /**
     * Find cart by ID
     *
     * @param string $cartId
     * @return Cart|null
     */
    public function find(string $cartId): ?Cart
    {
        return Cart::find($cartId);
    }

    /**
     * Resolve the guest cart for a connection, optionally adopting a cart the
     * client already holds an id for, and re-bind it to this connection so the
     * cart "follows" the socket across reconnects.
     *
     * This is the server-side counterpart to a stateless client (e.g. a
     * WebSocket connection) that persists its cart id locally and re-sends it
     * on every message: pass that id as $cartId and the connection's stable id
     * (socket id / session id) as $sessionId.
     *
     *  - Unknown / missing id, or a cart already converted to an order → a fresh
     *    guest cart bound to $sessionId.
     *  - A guest cart bound to a different session → re-bound to $sessionId
     *    (and any stale guest cart already on $sessionId is removed first, so a
     *    connection never accumulates orphan guest carts).
     *  - A cart already owned by a customer is never stolen — it is returned as-is.
     *
     * @param string|null $cartId    Cart id the client claims to hold, if any.
     * @param string      $sessionId Stable connection identifier to bind to.
     * @return Cart
     */
    public function adopt(?string $cartId, string $sessionId): Cart
    {
        /** @var class-string<Cart> $cartModel */
        $cartModel = config('shop.models.cart', Cart::class);

        $cart = ($cartId !== null && $cartId !== '')
            ? $cartModel::find($cartId)
            : null;

        // Unknown id, or a cart that's already an order: start fresh.
        if (! $cart || $cart->isConverted()) {
            return $this->guest($sessionId);
        }

        // Re-bind a guest cart to this connection. Never steal a customer's cart.
        if (! $cart->customer_id && $cart->session_id !== $sessionId) {
            // Another message of the same connection can open a guest cart between the
            // delete and the update (session_id is unique): clear that one too and go again.
            retry(3, function () use ($cartModel, $cart, $sessionId) {
                $cartModel::query()
                    ->where('session_id', $sessionId)
                    ->whereNull('customer_id')
                    ->whereKeyNot($cart->getKey())
                    ->delete();

                $cart->update(['session_id' => $sessionId]);
            }, 20, fn (\Throwable $e) => $e instanceof UniqueConstraintViolationException);
        }

        return $cart;
    }

    /**
     * Add item to current cart (from session or authenticated user)
     * For guests without session, use guest() first: Cart::guest()->add($product)
     *
     * @param Model&Cartable $product
     * @param int $quantity
     * @param array $parameters
     * @return CartItem
     * @throws HasNoPriceException
     * @throws HasNoDefaultPriceException
     */
    public function add(Model $product, int $quantity = 1, array $parameters = []): CartItem
    {
        $cart = $this->current();

        // Validate pricing before adding to cart
        if ($product instanceof Product) {
            $product->validatePricing(throwExceptions: true);
        }

        return $cart->addToCart($product, $quantity, $parameters);
    }

    /**
     * Remove item from current cart (from session or authenticated user)
     * For guests without session, use guest() first: Cart::guest()->remove($product)
     *
     * @param Model&Cartable $product
     * @param int $quantity
     * @param array $parameters
     * @return CartItem|true
     */
    public function remove(Model $product, int $quantity = 1, array $parameters = [])
    {
        $cart = $this->current();
        return $cart->removeFromCart($product, $quantity, $parameters);
    }

    /**
     * Update cart item quantity
     *
     * @param CartItem $cartItem
     * @param int $quantity
     * @return CartItem
     */
    public function update(CartItem $cartItem, int $quantity): CartItem
    {
        $cart = $cartItem->cart;
        $product = $cartItem->purchasable;

        if (Cart::holdsStock()) {
            return $cart->setLineQuantity($cartItem, $quantity);
        }

        if ($product && method_exists($product, 'getCurrentPrice')) {
            // Update quantity and subtotal
            $cartItem->update([
                'quantity' => $quantity,
                'subtotal' => $product->getCurrentPrice() * $quantity,
            ]);
        }

        return $cartItem->fresh();
    }

    /**
     * Clear all items from a cart
     * If no cart provided, clears current user's cart
     *
     * @param Cart|null $cart
     * @return int
     * @throws \Exception
     */
    public function clear(?Cart $cart = null): int
    {
        if (!$cart) {
            $user = auth()->user();

            if (!$user) {
                throw new \Exception('No authenticated user found. Provide a cart or use guest() for guest carts.');
            }

            $cart = $user->currentCart();
        }

        return $cart->items()->delete();
    }

    /**
     * Checkout a cart
     * If no cart provided, checkouts current user's cart
     *
     * @param Cart|null $cart
     * @return \Illuminate\Support\Collection
     * @throws \Exception
     */
    public function checkout(?Cart $cart = null)
    {
        if (!$cart) {
            $user = auth()->user();

            if (!$user) {
                throw new \Exception('Cannot checkout guest cart. Guest carts must be converted to orders manually.');
            }

            return $user->checkoutCart();
        }

        return $cart->checkout();
    }

    /**
     * Create (or reuse) a Stripe Checkout Session for a cart and return its
     * hosted-payment URL. Facade passthrough to Cart::checkoutSessionLink() so
     * callers can drive Stripe checkout straight off the facade without reaching
     * into the model — the shape a WS/HTTP controller wants (`{ redirect: url }`).
     *
     * Unlike checkout(), this works for GUEST carts (Stripe collects the buyer),
     * so no authenticated user is required.
     *
     * @param Cart|null   $cart    Cart to check out; defaults to current().
     * @param array       $options Extra Stripe Checkout Session options.
     * @param string|null $url     Return/success base URL.
     * @return string|null|false URL string, null if Stripe disabled / no session, false on error.
     */
    public function checkoutSessionLink(?Cart $cart = null, array $options = [], ?string $url = null): string|null|false
    {
        $cart = $cart ?? $this->current();

        return $cart->checkoutSessionLink($options, $url);
    }

    /**
     * Get total for a cart
     * If no cart provided, gets current user's cart total
     *
     * @param Cart|null $cart
     * @return float
     * @throws \Exception
     */
    public function total(?Cart $cart = null): float
    {
        if (!$cart) {
            return $this->current()->getTotal();
        }

        return $cart->getTotal();
    }

    /**
     * Get item count for a cart
     * If no cart provided, gets current user's cart item count
     *
     * @param Cart|null $cart
     * @return int
     * @throws \Exception
     */
    public function itemCount(?Cart $cart = null): int
    {
        if (!$cart) {
            return $this->current()->getTotalItems();
        }

        return $cart->getTotalItems();
    }

    /**
     * Get items for a cart
     * If no cart provided, gets current user's cart items
     *
     * @param Cart|null $cart
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws \Exception
     */
    public function items(?Cart $cart = null)
    {
        if (!$cart) {
            return $this->current()->items()->get();
        }

        return $cart->items()->get();
    }

    /**
     * Check if cart is empty
     * If no cart provided, checks current user's cart
     *
     * @param Cart|null $cart
     * @return bool
     * @throws \Exception
     */
    public function isEmpty(?Cart $cart = null): bool
    {
        if (!$cart) {
            return $this->current()->items->isEmpty();
        }

        return $cart->items->isEmpty();
    }

    /**
     * Check if cart is expired
     *
     * @param Cart $cart
     * @return bool
     */
    public function isExpired(?Cart $cart = null): bool
    {
        if (!$cart) {
            return $this->current()->isExpired();
        }

        return $cart->isExpired();
    }

    /**
     * Check if cart is converted
     *
     * @param Cart|null $cart
     * @return bool
     */
    public function isConverted(?Cart $cart = null): bool
    {
        if (!$cart) {
            return $this->current()->isConverted();
        }

        return $cart->isConverted();
    }

    /**
     * Get unpaid amount in cart
     *
     * @param Cart|null $cart
     * @return float
     * @throws \Exception
     */
    public function unpaidAmount(?Cart $cart = null): float
    {
        if (!$cart) {
            return $this->current()->getUnpaidAmount();
        }

        return $cart->getUnpaidAmount();
    }

    /**
     * Get paid amount in cart
     *
     * @param Cart|null $cart
     * @return float
     * @throws \Exception
     */
    public function paidAmount(?Cart $cart = null): float
    {
        if (!$cart) {
            return $this->current()->getPaidAmount();
        }

        return $cart->getPaidAmount();
    }

    /**
     * Validate cart items for booking products
     * Checks if all booking products have valid timespans and stock availability
     *
     * @param Cart|null $cart
     * @return array Array of validation errors
     * @throws \Exception
     */
    public function validateBookings(?Cart $cart = null): array
    {
        if (!$cart) {
            $cart = $this->current();
        }

        $errors = [];

        foreach ($cart->items as $item) {
            $product = $item->purchasable;

            if (!$product instanceof Product) {
                continue;
            }

            // Check if booking product has timespan
            if ($product->isBooking() && !$product->isPool() && (!$item->from || !$item->until)) {
                $errors[] = "Booking product '{$product->name}' requires a timespan (from/until dates).";
                continue;
            }

            // Check if pool product with booking items has timespan
            if ($product->isPool() && $product->hasBookingSingleItems()) {
                // If pool has a timespan, validate it
                if ($item->from && $item->until) {
                    // Check if quantity is available for the timespan
                    $maxQuantity = $product->getPoolMaxQuantity($item->from, $item->until);
                    if ($item->quantity > $maxQuantity) {
                        $errors[] = "Only {$maxQuantity} '{$product->name}' available for the selected period. You requested {$item->quantity}.";
                    }
                } else {
                    // Check if individual single items have timespans in meta
                    $meta = $item->getMeta();
                    $hasIndividualTimespans = $meta->individual_timespans ?? false;

                    if (!$hasIndividualTimespans) {
                        $errors[] = "Pool product '{$product->name}' with booking items requires either a timespan or individual timespans for each item.";
                    }
                }
            }

            // Validate stock availability for booking period
            if ($product->isBooking() && !$product->isPool() && $item->from && $item->until) {
                if (!$product->isAvailableForBooking($item->from, $item->until, $item->quantity)) {
                    $errors[] = "'{$product->name}' is not available for the selected period (insufficient stock).";
                }
            }
        }

        return $errors;
    }

    /**
     * Check if cart has valid bookings
     *
     * @param Cart|null $cart
     * @return bool
     * @throws \Exception
     */
    public function hasValidBookings(?Cart $cart = null): bool
    {
        return empty($this->validateBookings($cart));
    }

    /**
     * Clear the cart from session (unlink cart from session)
     * This does not delete the cart, just removes it from the session
     *
     * @return void
     */
    public function clearSession(): void
    {
        session()->forget(self::CART_SESSION_KEY);
    }

    /**
     * Add a booking product to cart with timespan
     *
     * @param Model&Cartable $product
     * @param int $quantity
     * @param \DateTimeInterface $from
     * @param \DateTimeInterface $until
     * @param array $parameters
     * @return CartItem
     * @throws HasNoPriceException
     * @throws HasNoDefaultPriceException
     * @throws InvalidBookingConfigurationException
     * @throws InvalidPoolConfigurationException
     * @throws NotPurchasable
     */
    public function addBooking(
        Model $product,
        int $quantity,
        \DateTimeInterface $from,
        \DateTimeInterface $until,
        array $parameters = []
    ): CartItem {
        $user = auth()->user();

        if (!$user) {
            throw new \Exception('No authenticated user found. Use guest() for guest carts.');
        }

        // Validate timespan
        if ($from >= $until) {
            throw InvalidBookingConfigurationException::invalidTimespan($from, $until);
        }

        if ($from->lessThan(now())) {
            throw InvalidBookingConfigurationException::invalidTimespan($from, $until);
        }

        // Validate the product type and configuration
        if ($product instanceof Product) {
            if (!$product->isBooking() && !$product->isPool()) {
                throw new \Exception(
                    "Product '{$product->name}' is not a booking or pool type.\n\n" .
                        "For booking products:\n" .
                        Product::getBookingSetupInstructions() . "\n\n" .
                        "For pool products:\n" .
                        Product::getPoolSetupInstructions()
                );
            }

            // Validate pricing before adding to cart
            $product->validatePricing(throwExceptions: true);

            // Validate booking product configuration (but not for pools)
            if ($product->isBooking() && !$product->isPool()) {
                $product->validateBookingConfiguration();
            }

            // Validate pool product configuration
            if ($product->isPool()) {
                $product->validatePoolConfiguration();
            }
        }        // Check availability
        if ($product instanceof Product && $product->isBooking() && !$product->isPool()) {
            if (!$product->isAvailableForBooking($from, $until, $quantity)) {
                $available = $product->getAvailableStock();
                throw InvalidBookingConfigurationException::notAvailableForPeriod(
                    $product->name,
                    $from,
                    $until,
                    $quantity,
                    $available
                );
            }
        }

        // Check pool product availability
        if ($product instanceof Product && $product->isPool()) {
            $maxQuantity = $product->getPoolMaxQuantity($from, $until);
            if ($quantity > $maxQuantity) {
                throw InvalidPoolConfigurationException::notEnoughAvailableItems(
                    $product->name,
                    $from,
                    $until,
                    $quantity,
                    $maxQuantity
                );
            }
        }

        // Add to cart with timespan
        $cart = $user->currentCart();

        $pricePerDay = $product->getCurrentPrice();

        // Calculate price based on days for booking products
        if ($product instanceof Product && ($product->isBooking() || $product->isPool())) {
            $days = $this->calculateBookingDays($from, $until);
            $pricePerUnit = (int) round($pricePerDay * $days);  // Price for one unit for the entire period
            $totalPrice = $pricePerUnit * $quantity;  // Total for all units
        } else {
            $pricePerUnit = $pricePerDay;
            $totalPrice = $pricePerDay * $quantity;
        }

        $cartItem = $cart->items()->create([
            'purchasable_id' => $product->id,
            'purchasable_type' => get_class($product),
            'quantity' => $quantity,
            'price' => $pricePerUnit,  // Price per unit for the period
            'subtotal' => $totalPrice,  // Total for all units
            'regular_price' => $pricePerDay,
            'parameters' => $parameters,
            'from' => $from,
            'until' => $until,
        ]);

        return $cartItem;
    }
}
