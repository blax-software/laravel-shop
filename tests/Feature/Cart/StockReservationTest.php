<?php

namespace Blax\Shop\Tests\Feature\Cart;

use Blax\Shop\Enums\OrderStatus;
use Blax\Shop\Enums\StockType;
use Blax\Shop\Exceptions\NotEnoughStockException;
use Blax\Shop\Http\Controllers\StripeWebhookController;
use Blax\Shop\Http\Resources\CartResource;
use Blax\Shop\Models\Cart;
use Blax\Shop\Models\Product;
use Blax\Shop\Models\ProductPrice;
use Blax\Shop\Services\StockLevels;
use Blax\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Workbench\App\Models\User;

/** What is in a cart is kept for it (`shop.cart.reservation`). */
class StockReservationTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string, 2: array}> calls to Stripe: method, path, params */
    public array $stripe = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shop.cart.reservation.enabled' => true,
            'shop.cart.prices_as_options' => true,
            'shop.stripe.enabled' => true,
            'services.stripe.secret' => 'sk_test_fake',
        ]);

        ApiRequestor::setHttpClient(new class($this) implements ClientInterface
        {
            public function __construct(private StockReservationTest $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = parse_url($absUrl, PHP_URL_PATH);
                $this->test->stripe[] = [$method, $path, $params];
                $id = str_ends_with($path, '/expire') ? explode('/', $path)[4] : 'cs_test_'.count($this->test->stripe);

                return [json_encode(['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/'.$id]), 200, []];
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    private function product(?int $stock, array $options = []): Product
    {
        $product = Product::factory()->create(['name' => 'Bill Sticker', 'manage_stock' => $stock !== null]);
        $names = $options ? array_keys($options) : ['Default'];

        foreach ($names as $i => $name) {
            $price = ProductPrice::factory()->create([
                'purchasable_id' => $product->id, 'purchasable_type' => Product::class,
                'name' => $name, 'unit_amount' => 300, 'currency' => 'EUR', 'is_default' => $i === 0, 'active' => true,
            ]);

            if ($options) {
                $product->adjustStock(StockType::INCREASE, $options[$name], priceId: $price->id);
            }
        }

        if ($stock && ! $options) {
            $product->increaseStock($stock);
        }

        return $product->fresh();
    }

    private function price(Product $product, string $name): ProductPrice
    {
        return $product->prices()->where('name', $name)->firstOrFail();
    }

    private function refusal(callable $add): NotEnoughStockException
    {
        try {
            $add();
        } catch (NotEnoughStockException $e) {
            return $e;
        }

        $this->fail('Should have been refused.');
    }

    private function pay(Cart $cart, string $status = 'paid'): void
    {
        app(StripeWebhookController::class)->completeCheckoutSession(\Stripe\Checkout\Session::constructFrom([
            'id' => 'cs_test_paid', 'payment_intent' => 'pi_'.$cart->id, 'payment_status' => $status,
            'client_reference_id' => $cart->id, 'metadata' => ['cart_id' => $cart->id],
            'amount_total' => (int) $cart->items()->sum('subtotal'), 'currency' => 'eur',
        ]));
    }

    #[Test]
    public function a_cart_never_holds_more_than_there_is()
    {
        $product = $this->product(3);
        $cart = Cart::factory()->create();

        $cart->addToCart($product, 2);
        $e = $this->refusal(fn () => $cart->addToCart($product, 2));

        $this->assertSame([3, 2, 0], [$e->available, $e->inCart, $e->heldByOthers]);
        $this->assertSame(2, (int) $cart->items()->sum('quantity'));

        $cart->addToCart($product, 1);
        $this->assertSame(0, $product->freeStock());
        $this->assertSame(3, $product->getAvailableStock(), 'still on the shelf');
    }

    #[Test]
    public function what_sits_in_a_cart_is_gone_for_others_until_the_hold_ends()
    {
        $product = $this->product(1);
        [$first, $second] = [Cart::factory()->create(), Cart::factory()->create()];

        $first->addToCart($product);
        $e = $this->refusal(fn () => $second->addToCart($product));
        $this->assertSame([0, 0, 1], [$e->available, $e->inCart, $e->heldByOthers]);

        $this->travel(29)->minutes();
        $this->refusal(fn () => $second->addToCart($product));

        $this->travel(2)->minutes();
        $second->addToCart($product);
        $this->assertSame(1, $second->items()->count());

        // The first cart still shows its line, but can't pay for it any more.
        $line = $first->linesWithLimits()->first();
        $this->assertSame([1, 0], [$line->quantity, $line->maxQuantity]);
        $this->assertFalse($first->validateForCheckout(throws: false));
        $this->refusal(fn () => $first->checkoutSession());
        $this->assertSame([], $this->stripe);
    }

    #[Test]
    public function a_change_renews_the_whole_cart_and_removing_frees_at_once()
    {
        [$a, $b] = [$this->product(1), $this->product(5)];
        $cart = Cart::factory()->create();
        $cart->addToCart($a);

        $this->travel(20)->minutes();
        $cart->addToCart($b, 2);
        $this->travel(20)->minutes();
        $this->assertSame(0, $a->freeStock(), 'renewed 20 minutes ago');

        $cart->removeFromCart($cart->items()->where('purchasable_id', $a->id)->first());
        $this->assertSame(1, $a->freeStock());

        $this->travel(20)->minutes();
        $this->assertSame(3, $b->freeStock(), 'removing renewed the rest');

        $cart->delete();
        $this->assertSame(5, $b->freeStock());
    }

    #[Test]
    public function an_expired_hold_comes_back_with_the_next_change_if_nobody_took_it()
    {
        [$a, $b] = [$this->product(1), $this->product(1)];
        $cart = Cart::factory()->create();
        $cart->addToCart($a);

        $this->travel(2)->hours();
        $this->assertSame(1, $a->freeStock());

        $cart->addToCart($b);
        $this->assertSame(0, $a->freeStock());
    }

    #[Test]
    public function options_have_their_own_numbers()
    {
        $print = $this->product(0, ['A4' => 2, 'A5' => 1]);
        [$a4, $a5] = [$this->price($print, 'A4'), $this->price($print, 'A5')];
        [$first, $second] = [Cart::factory()->create(), Cart::factory()->create()];

        $this->assertTrue($print->countsStockPerOption());
        $this->assertSame([3, 2, 1], [$print->getAvailableStock(), $print->stockOf($a4->id), $print->stockOf($a5->id)]);

        $first->addToCart($a5);
        $this->refusal(fn () => $second->addToCart($a5));
        $second->addToCart($a4, 2);

        $this->assertSame([0, 0, 0], [$print->freeStock(), $print->freeStock($a4->id), $print->freeStock($a5->id)]);
        $this->assertSame([2, 1], [$print->heldInCarts($a4->id), $print->heldInCarts($a5->id)]);

        // Payment takes the piece from the option that was bought.
        $first->checkoutSession(['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no']);
        $this->pay($first->fresh());
        $this->assertSame([2, 0], [$print->stockOf($a4->id), $print->stockOf($a5->id)]);
        $this->assertSame([2, 0], [$print->heldInCarts($a4->id), $print->heldInCarts($a5->id)]);
    }

    #[Test]
    public function options_without_their_own_numbers_share_one()
    {
        $shirt = $this->product(2, []);
        $large = ProductPrice::factory()->create([
            'purchasable_id' => $shirt->id, 'purchasable_type' => Product::class, 'name' => 'Large',
            'unit_amount' => 300, 'currency' => 'EUR', 'is_default' => false, 'active' => true,
        ]);
        $cart = Cart::factory()->create();

        $cart->addToCart($shirt);
        $cart->addToCart($large);
        $this->refusal(fn () => $cart->addToCart($large));

        $this->assertSame([1, 1], $cart->linesWithLimits()->pluck('maxQuantity')->all());
    }

    #[Test]
    public function the_payment_page_keeps_the_pieces_as_long_as_it_is_open()
    {
        $product = $this->product(1);
        [$cart, $other] = [Cart::factory()->create(), Cart::factory()->create()];
        $cart->addToCart($product);

        $cart->checkoutSession(['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no']);

        $expires = end($this->stripe)[2]['expires_at'];
        $this->assertEqualsWithDelta(now()->addMinutes(31)->getTimestamp(), $expires, 2);

        $this->travel(39)->minutes();
        $this->refusal(fn () => $other->addToCart($product));
        $this->travel(2)->minutes();
        $other->addToCart($product);
    }

    #[Test]
    public function changing_the_cart_closes_the_old_payment_page()
    {
        $product = $this->product(5);
        $cart = Cart::factory()->create();
        $cart->addToCart($product, 2);
        $urls = ['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no'];

        $first = $cart->checkoutSession($urls)->id;
        $cart->removeFromCart($cart->items()->first());
        $this->assertSame("/v1/checkout/sessions/{$first}/expire", end($this->stripe)[1]);
        $this->assertObjectNotHasProperty('stripe_session_id', $cart->fresh()->meta);

        // Paying again closes the page before it, too.
        $second = $cart->checkoutSession($urls)->id;
        $cart->checkoutSession($urls);
        $this->assertSame("/v1/checkout/sessions/{$second}/expire", $this->stripe[count($this->stripe) - 2][1]);
    }

    #[Test]
    public function a_paid_cart_takes_its_pieces_once()
    {
        $product = $this->product(3);
        $cart = Cart::factory()->create();
        $cart->addToCart($product, 2);
        $cart->checkoutSession(['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no']);

        $this->pay($cart->fresh());
        $this->pay($cart->fresh());

        $this->assertSame([1, 0, 1], [$product->getAvailableStock(), $product->heldInCarts(), $product->freeStock()]);
        $purchase = $cart->purchases()->first();
        $this->assertSame(2, $product->stockTakenBy($purchase));
        $this->assertSame(0, $product->takeStockForPurchase($purchase), 'taking again takes nothing');
        $this->assertSame(1, $product->getAvailableStock());
        $this->assertFalse($cart->fresh()->order->notes()->where('content', 'like', 'Not enough stock%')->exists());
    }

    #[Test]
    public function a_bank_payment_that_fails_later_gives_the_pieces_back()
    {
        $product = $this->product(2);
        $cart = Cart::factory()->create();
        $cart->addToCart($product, 2);
        $cart->checkoutSession(['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no']);

        $this->pay($cart->fresh(), 'unpaid');
        $this->assertSame(0, $product->getAvailableStock());

        $failed = new \ReflectionMethod(StripeWebhookController::class, 'handleCheckoutSessionFailed');
        $session = (object) ['id' => 'cs_test_paid', 'metadata' => (object) ['cart_id' => $cart->id], 'client_reference_id' => $cart->id];
        $failed->invoke(app(StripeWebhookController::class), $session);
        $failed->invoke(app(StripeWebhookController::class), $session);

        $this->assertSame(2, $product->getAvailableStock());
        $this->assertSame(OrderStatus::FAILED, $cart->fresh()->order->status);
    }

    #[Test]
    public function paid_but_missing_pieces_are_noted_on_the_order()
    {
        $product = $this->product(2);
        $cart = Cart::factory()->create();
        $cart->addToCart($product, 2);
        $cart->checkoutSession(['success_url' => 'https://shop.test/ok', 'cancel_url' => 'https://shop.test/no']);

        // Somebody counts again while the buyer pays.
        $product->adjustStock(StockType::DECREASE, 1);
        $this->pay($cart->fresh());

        $this->assertSame(0, $product->getAvailableStock());
        $note = $cart->fresh()->order->notes()->where('content', 'like', 'Not enough stock%')->first();
        $this->assertSame('Not enough stock: 1 of 2 x Bill Sticker missing.', $note?->content);
        $this->assertFalse((bool) $note->is_customer_note);
    }

    #[Test]
    public function the_cart_payload_tells_limits_and_time()
    {
        [$counted, $endless] = [$this->product(3), $this->product(null)];
        $cart = Cart::factory()->create();
        $cart->addToCart($counted, 2);
        $cart->addToCart($endless, 50);

        $payload = CartResource::make($cart->fresh())->resolve();
        $lines = collect($payload['items']->resolve())->keyBy('quantity');

        $this->assertSame([3, null], [$lines[2]['max_quantity'], $lines[50]['max_quantity']]);
        $this->assertNotNull($lines[2]['reserved_until']);
        $this->assertNull($lines[50]['reserved_until']);
        $this->assertSame($lines[2]['reserved_until'], $payload['reserved_until']);
    }

    #[Test]
    public function setting_a_quantity_follows_the_same_rule()
    {
        $product = $this->product(3);
        $user = User::factory()->create();
        $line = $user->addToCart($product, 1);

        $this->assertSame(3, $product->getAvailableStock(), 'no claim in the ledger');
        $this->assertSame(3, $user->updateCartQuantity($line, 3)->quantity);
        $this->refusal(fn () => $user->updateCartQuantity($line->fresh(), 4));

        // Fewer is always fine, even when the pieces are gone meanwhile.
        $product->adjustStock(StockType::DECREASE, 3);
        $this->assertSame(1, \Blax\Shop\Facades\Cart::update($line->fresh(), 1)->quantity);
    }

    #[Test]
    public function a_quantity_is_judged_by_the_line_as_it_is_now()
    {
        $product = $this->product(3);
        $cart = Cart::factory()->create();
        $stale = $cart->addToCart($product, 1);

        // Two taps at once: the second one still carries the line from before the first.
        $cart->setLineQuantity($stale->fresh(), 3);
        $this->assertSame(2, $cart->setLineQuantity($stale, 2)->quantity);

        $before = $cart->items()->first();
        $cart->setLineQuantity($before->fresh(), 1);
        Cart::factory()->create()->addToCart($product, 2);
        $this->refusal(fn () => $cart->setLineQuantity($before, 2));
        $this->assertSame([1, 300], [$cart->items()->first()->quantity, $cart->items()->first()->subtotal]);
    }

    #[Test]
    public function signing_in_keeps_what_the_guest_had()
    {
        $product = $this->product(3);
        $user = User::factory()->create();
        $user->addToCart($product, 1);
        $guest = Cart::factory()->create(['session_id' => 'guest-1', 'customer_id' => null, 'customer_type' => null]);
        $guest->addToCart($product, 2);

        $cart = \Blax\Shop\Facades\Cart::mergeGuestIntoUser($guest, $user);

        $this->assertSame(3, (int) $cart->items()->sum('quantity'));
        $this->assertSame([3, 0], [$product->heldInCarts(), $product->freeStock()]);
        $this->assertSame(3, $product->freeStock(for: $cart));
    }

    #[Test]
    public function buying_without_stripe_follows_the_same_rule()
    {
        $print = $this->product(0, ['A4' => 2, 'A5' => 1]);
        [$a4, $a5] = [$this->price($print, 'A4'), $this->price($print, 'A5')];
        $user = User::factory()->create();

        Cart::factory()->create()->addToCart($a4);
        $this->refusal(fn () => $user->purchase($a4, 2));

        $user->addToCart($a5);
        $user->currentCart()->checkout();
        $this->assertSame([2, 0], [$print->stockOf($a4->id), $print->stockOf($a5->id)]);
        $this->assertSame([1, 0], [$print->freeStock($a4->id), $print->freeStock($a5->id)]);
    }

    #[Test]
    public function many_products_are_counted_together_and_like_the_ledger()
    {
        $products = collect([$this->product(4), $this->product(0), $this->product(null), $this->product(0, ['A4' => 2, 'A5' => 0])]);
        $products[0]->claimStock(1, until: now()->addDay());
        $products[0]->claimStock(1, from: now()->addDay(), until: now()->addDays(2));
        Cart::factory()->create()->addToCart($products[0]);

        \DB::enableQueryLog();
        $levels = StockLevels::for($products);
        $this->assertLessThanOrEqual(4, count(\DB::getQueryLog()));

        foreach ($products as $product) {
            $this->assertSame($product->getAvailableStock(), $levels->stock($product));
        }
        $this->assertSame([2, 0, PHP_INT_MAX, 2], $products->map(fn ($p) => $levels->free($p))->all());
    }

    #[Test]
    public function switched_off_nothing_changes()
    {
        config(['shop.cart.reservation.enabled' => false]);
        $product = $this->product(1);
        [$first, $second] = [Cart::factory()->create(), Cart::factory()->create()];

        $first->addToCart($product, 5);
        $second->addToCart($product);

        $this->assertNull($first->items()->first()->reserved_until);
        $this->assertNull($first->linesWithLimits()->first()->maxQuantity);
        $this->assertSame(1, $product->freeStock());
        $this->expectExceptionMessage("has only 1 items in stock. Requested: 5");
        $first->validateForCheckout();
    }
}
