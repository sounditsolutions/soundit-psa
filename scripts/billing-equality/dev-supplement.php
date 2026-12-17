<?php

/**
 * Billing equality harness, dev-data supplement (card peem3qD2, PR3).
 *
 * The demo dataset (DevDataSeeder) has no Per Reseller License Type line, no
 * contract-scoped licence assignments, no vendor-held licence rows and no
 * tiered licence line, so an equality run on it alone could not speak for
 * those paths. This adds synthetic rows that exercise each of them, through
 * plain inserts that work on the schema BEFORE and AFTER the licence-type set
 * migration (it never touches the set table).
 *
 * Run once, after DevDataSeeder and BEFORE the first snapshot:
 *   php scripts/billing-equality/dev-supplement.php
 *
 * Refuses unless APP_ENV is local and the database name contains "_dev", the
 * same guard as DevDataSeeder. Synthetic names only.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = (string) config('database.connections.'.config('database.default').'.database');
if (config('app.env') !== 'local' || ! str_contains($db, '_dev')) {
    fwrite(STDERR, "Refusing: APP_ENV must be local and the database name must contain _dev (got {$db}).\n");
    exit(2);
}
if (DB::table('clients')->where('name', 'Harness Reseller Parent')->exists()) {
    fwrite(STDERR, "Already applied.\n");
    exit(0);
}

$now = now()->format('Y-m-d H:i:s');
$ts = ['created_at' => $now, 'updated_at' => $now];

DB::transaction(function () use ($ts) {
    $type = fn (string $name) => DB::table('license_types')->insertGetId(['name' => $name, 'vendor' => 'harness', 'vendor_sku_id' => strtolower(str_replace(' ', '-', $name)), 'is_active' => true] + $ts);
    $typeA = $type('Harness Seat A');
    $typeB = $type('Harness Seat B');
    $typeBase = $type('Harness Base');

    $client = fn (string $name, ?int $reseller = null) => DB::table('clients')->insertGetId(['name' => $name, 'stage' => 'active', 'is_active' => true, 'reseller_id' => $reseller] + $ts);
    $parent = $client('Harness Reseller Parent');
    $childOne = $client('Harness Child One', $parent);
    $childTwo = $client('Harness Child Two', $parent);

    $license = function (int $clientId, int $typeId, int $qty, ?string $vendorStatus, string $ref, ?string $synced) use ($ts) {
        return DB::table('licenses')->insertGetId([
            'license_type_id' => $typeId, 'client_id' => $clientId, 'vendor_ref' => $ref, 'quantity' => $qty,
            'status' => 'active', 'vendor_status' => $vendorStatus, 'synced_at' => $synced,
        ] + $ts);
    };
    // Reseller children: billable, vendor-held (excluded), a second type.
    $license($childOne, $typeA, 11, null, 'h-c1-a', '2026-12-01 00:00:00');
    $license($childOne, $typeA, 4, 'Suspended', 'h-c1-a-held', '2026-12-01 00:00:00');
    $license($childTwo, $typeA, 6, 'Active', 'h-c2-a', '2026-12-19 00:00:00');
    $license($childTwo, $typeB, 9, null, 'h-c2-b', '2026-12-19 00:00:00');

    // Contract-scoped client: assigned rows count, an unassigned row does not.
    $scopedClient = $client('Harness Scoped Client');
    $a1 = $license($scopedClient, $typeA, 7, null, 'h-s-a1', '2026-12-19 00:00:00');
    $license($scopedClient, $typeA, 50, null, 'h-s-a2-unassigned', '2026-12-19 00:00:00');
    $heldBase = $license($scopedClient, $typeBase, 3, 'Pending', 'h-s-base-held', '2026-12-19 00:00:00');
    $usage = $license($scopedClient, $typeB, 40, null, 'h-s-usage', '2026-12-10 00:00:00');

    $contract = fn (int $clientId, string $name) => DB::table('contracts')->insertGetId([
        'client_id' => $clientId, 'name' => $name, 'type' => 'managed', 'status' => 'active', 'billing_source' => 'psa',
        'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30, 'start_date' => '2026-01-01',
    ] + $ts);
    $resellerContract = $contract($parent, 'Harness Reseller Agreement');
    $scopedContract = $contract($scopedClient, 'Harness Scoped Agreement');
    foreach ([$a1, $heldBase, $usage] as $lid) {
        DB::table('contract_license')->insert(['contract_id' => $scopedContract, 'license_id' => $lid, 'assigned_at' => '2026-12-01 00:00:00', 'assignment_source' => 'manual']);
    }

    $profile = fn (int $contractId, string $name) => DB::table('recurring_invoice_profiles')->insertGetId([
        'contract_id' => $contractId, 'name' => $name, 'is_active' => true, 'billing_period' => 'monthly', 'billing_day' => 1,
        'payment_terms_days' => 30, 'next_run_date' => '2027-01-01',
    ] + $ts);
    $line = fn (int $profileId, array $attrs, int $sort) => DB::table('recurring_invoice_profile_lines')->insert($attrs + [
        'profile_id' => $profileId, 'unit_price' => 10.00, 'fixed_quantity' => 0, 'is_taxable' => true, 'sort_order' => $sort,
    ] + $ts);

    $rp = $profile($resellerContract, 'Harness Reseller Monthly');
    $line($rp, ['description' => 'Harness reseller seats', 'quantity_type' => 'per_reseller_license_type', 'license_type_id' => $typeA], 0);
    $line($rp, ['description' => 'Harness reseller seats B', 'quantity_type' => 'per_reseller_license_type', 'license_type_id' => $typeB], 1);

    $sp = $profile($scopedContract, 'Harness Scoped Monthly');
    $line($sp, ['description' => 'Harness scoped seats', 'quantity_type' => 'per_license_type', 'license_type_id' => $typeA,
        'pricing_tiers' => json_encode([['up_to' => 5, 'unit_price' => 12.0], ['up_to' => null, 'unit_price' => 9.0]]), 'unit_price' => 12.00], 0);
    $line($sp, ['description' => 'Harness overage', 'quantity_type' => 'overage', 'usage_license_type_id' => $typeB, 'base_license_type_id' => $typeBase,
        'included_per_base_unit' => 4, 'overage_divisor' => 3], 1);
    $line($sp, ['description' => 'Harness overage no base', 'quantity_type' => 'overage', 'usage_license_type_id' => $typeB,
        'included_per_base_unit' => 10, 'overage_divisor' => 1], 2);
    $line($sp, ['description' => 'Harness empty licence line', 'quantity_type' => 'per_license_type'], 3);
});

fwrite(STDOUT, "Supplement applied.\n");
