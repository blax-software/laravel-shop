<?php

namespace Blax\Shop\Tests\Unit;

use Blax\Shop\Enums\OrderStatus;
use Blax\Shop\Events\OrderPaid;
use Blax\Shop\Models\Order;
use Blax\Shop\Models\OrderNote;
use Blax\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;

/**
 * Two processes (webhook, queue job, admin) can hold their own copy of the same
 * order. recordPayment() and recordRefund() must add to what is stored, not to
 * the copy's stale counters, and a stale copy must not announce "paid" again.
 */
class OrderConcurrentPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function pendingOrder(int $total = 10000): Order
    {
        return Order::factory()->pending()->create([
            'amount_total' => $total,
            'amount_paid' => 0,
        ]);
    }

    #[Test]
    public function payments_through_stale_copies_add_up(): void
    {
        $order = $this->pendingOrder(10000);
        $first = Order::find($order->id);
        $second = Order::find($order->id);

        $first->recordPayment(4000, 'tx_a');
        $second->recordPayment(6000, 'tx_b');

        $order->refresh();
        $this->assertSame(10000, $order->amount_paid);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(OrderStatus::PROCESSING, $order->status);
        $this->assertSame(10000, $second->amount_paid);

        // Each copy logs its own amount, not the difference to its stale counter.
        $notes = $order->notes()->where('type', OrderNote::TYPE_PAYMENT)->pluck('content')->sort()->values();
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('40.00', $notes[0]);
        $this->assertStringContainsString('60.00', $notes[1]);
    }

    #[Test]
    public function a_stale_copy_does_not_dispatch_order_paid_twice(): void
    {
        $order = $this->pendingOrder(10000);
        $stale = Order::find($order->id);

        Event::fake([OrderPaid::class]);

        $order->recordPayment(10000, 'tx_full');
        $stale->recordPayment(500, 'tx_extra');

        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertSame(10500, $order->fresh()->amount_paid);
    }

    #[Test]
    public function refunds_through_stale_copies_add_up(): void
    {
        $order = Order::factory()->paid()->create([
            'amount_total' => 10000,
            'amount_paid' => 10000,
        ]);
        $first = Order::find($order->id);
        $second = Order::find($order->id);

        $first->recordRefund(3000);
        $second->recordRefund(2000);

        $order->refresh();
        $this->assertSame(5000, $order->amount_refunded);
        $this->assertNotSame(OrderStatus::REFUNDED, $order->status);
    }

    #[Test]
    public function a_refund_through_a_stale_copy_sees_the_stored_payments(): void
    {
        $order = $this->pendingOrder(10000);
        $stale = Order::find($order->id);

        $order->recordPayment(10000, 'tx_full');
        $stale->recordRefund(4000);

        $order->refresh();
        $this->assertSame(10000, $order->amount_paid);
        $this->assertSame(4000, $order->amount_refunded);
        $this->assertNotSame(OrderStatus::REFUNDED, $order->status);
    }

    #[Test]
    public function a_counter_the_caller_changed_on_purpose_is_kept(): void
    {
        $order = $this->pendingOrder(10000);

        $order->amount_paid = 2000; // set by the caller, not yet saved
        $order->recordPayment(3000);

        $this->assertSame(5000, $order->fresh()->amount_paid);
    }
}
