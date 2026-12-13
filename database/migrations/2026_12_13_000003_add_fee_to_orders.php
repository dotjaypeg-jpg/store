<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payment-processing fee on an order, in cents of the charge currency, as the
 * gateway reports it (e.g. a Stripe balance transaction). It is reported to Studio
 * alongside the sale (see Order::studioSale) so a co-owner split can settle on net
 * profit, which deducts shipping, print cost and this fee. Guarded by hasColumn so
 * the migration is safe to re-run or apply to a site that already has it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'fee_cents')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->integer('fee_cents')->nullable()->after('total');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'fee_cents')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('fee_cents');
        });
    }
};
