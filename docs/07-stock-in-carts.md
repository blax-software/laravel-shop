# Stock in carts

By default a cart is a wish list: two people can put the last piece into their carts, and
the shop finds out at checkout. With reservations on, what is in a cart is kept for it.

```php
// config/shop.php
'cart' => [
    'reservation' => [
        'enabled' => env('SHOP_CART_RESERVATION', false),
        'minutes' => 30,           // after the last change of the cart
        'checkout_minutes' => 30,  // how long Stripe's payment page stays open (30 or more)
        'grace_minutes' => 10,     // kept a bit longer, for a payment made in the last second
    ],
],
```

It needs the migration `2026_12_29_000001_add_stock_reservations_and_option_stock`. If your
app sets `shop.run_migrations` to `false`, copy it into your own migrations first.

It covers products with `manage_stock` that are sold by the piece. Bookings, loans and pools
keep their own claims, and products without managed stock stay unlimited.

## What happens

| Moment | Effect |
| --- | --- |
| Add to cart, change a quantity | Refused with `NotEnoughStockException` when the cart would hold more than is free. Otherwise the whole cart is kept for `minutes` from now. |
| Remove a line, delete the cart | Its pieces are free at once. |
| The time runs out | The pieces are free for others. The line stays in the cart and is kept again with the next change if they are still there. |
| `checkoutSession()` | Everything is kept until the payment page closes, plus `grace_minutes`. Throws when a line is gone. |
| The cart changes while a payment page is open | That page is closed at Stripe, so nobody pays for the old content. |
| Paid | The pieces leave the stock, once per purchase however often Stripe sends the event. |
| A delayed payment (bank debit) fails | The pieces come back. |
| Paid, but a piece is missing | An internal note on the order says how many. |

A hold is the time in `cart_items.reserved_until`. Nothing has to run to end it, and
`product_stocks` only holds pieces that really moved.

Whoever changes a cart locks its products first, always in the same order. If you open a
transaction around `addToCart()` yourself, read nothing in it before the call, or MySQL
answers from a snapshot taken before the lock.

## Numbers

```php
$product->stockOf();              // pieces there are
$product->heldInCarts();          // pieces in carts right now
$product->freeStock();            // what a buyer can still get
$product->freeStock(for: $cart);  // what this cart may hold in total

// Many products in four queries at most:
$levels = StockLevels::for($products);
$levels->free($product);
```

All of them answer `PHP_INT_MAX` for unmanaged stock (`heldInCarts()` answers 0).

## Options with their own numbers

A product with several prices (A4, A5) shares one number until a stock movement names a price:

```php
$product->adjustStock(StockType::INCREASE, 4, priceId: $a4->id);
$product->freeStock($a4->id);
```

From then on every option is counted on its own. Movements without a price still show in
`stockOf()`, but belong to no option and can't be bought, so move old numbers to an option
when you switch.

## On the wire

Cart lines carry `max_quantity` (null = no limit; lower than `quantity` = gone meanwhile) and
`reserved_until`, the cart carries the earliest `reserved_until` of its lines.

`cart.add` answers with this error when there isn't enough:

```json
{ "message": "…", "code": "not_enough_stock", "available": 3, "in_cart": 2, "held_by_others": 1 }
```

`held_by_others` above 0 means that more may become free again.
