<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two columns for shops that count their stock while people shop
 * (`shop.cart.reservation`):
 *
 *   - `cart_items.reserved_until`: until when the pieces of this cart line are kept
 *     for its cart. NULL = not kept. A hold ends by itself, nothing has to clean up.
 *   - `product_stocks.price_id`: the option (price) a stock movement belongs to, for
 *     products sold in several options with their own numbers (A4, A5). NULL = the
 *     movement counts for the product as a whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        $items = config('shop.tables.cart_items', 'cart_items');
        $stocks = config('shop.tables.product_stocks', 'product_stocks');

        if (Schema::hasTable($items) && ! Schema::hasColumn($items, 'reserved_until')) {
            Schema::table($items, function (Blueprint $t) {
                $t->timestamp('reserved_until')->nullable()->index();
            });
        }

        if (Schema::hasTable($stocks) && ! Schema::hasColumn($stocks, 'price_id')) {
            Schema::table($stocks, function (Blueprint $t) {
                $t->uuid('price_id')->nullable()->after('product_id')->index();
            });
        }
    }

    public function down(): void
    {
        $items = config('shop.tables.cart_items', 'cart_items');
        $stocks = config('shop.tables.product_stocks', 'product_stocks');

        if (Schema::hasTable($items) && Schema::hasColumn($items, 'reserved_until')) {
            Schema::table($items, function (Blueprint $t) {
                $t->dropIndex(['reserved_until']);
                $t->dropColumn('reserved_until');
            });
        }

        if (Schema::hasTable($stocks) && Schema::hasColumn($stocks, 'price_id')) {
            Schema::table($stocks, function (Blueprint $t) {
                $t->dropIndex(['price_id']);
                $t->dropColumn('price_id');
            });
        }
    }
};
