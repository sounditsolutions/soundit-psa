<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a line's own pricing_tiers turn a quantity into money: 'graduated'
 * (each band bills at its own rate, the only model before this column) or
 * 'volume' (the whole quantity bills at the rate of the one tier that covers
 * it). See App\Enums\PricingMode and BillingService::priceLineSegments().
 *
 * Additive. The default is 'graduated' and nothing is backfilled, so every
 * existing tiered line bills exactly what it billed before, and an untiered
 * line ignores the mode. contract_lines carries the same column so a change
 * of mode shows as contract drift.
 *
 * Rollback: down() drops both columns, and every line prices graduated again.
 * Check for lines set to 'volume' before rolling back: they would bill the
 * graduated total instead, which can be higher or lower than the volume
 * total depending on the tier rates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_invoice_profile_lines', function (Blueprint $table) {
            $table->string('pricing_mode', 16)->default('graduated')->after('pricing_tiers');
        });

        Schema::table('contract_lines', function (Blueprint $table) {
            $table->string('pricing_mode', 16)->default('graduated')->after('pricing_tiers');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_invoice_profile_lines', function (Blueprint $table) {
            $table->dropColumn('pricing_mode');
        });

        Schema::table('contract_lines', function (Blueprint $table) {
            $table->dropColumn('pricing_mode');
        });
    }
};
