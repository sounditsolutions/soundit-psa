<?php

namespace Tests\Feature\Invoices;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Models\Asset;
use App\Models\BackupStorageTier;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Sku;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * peem3qD2 PR1: line-level volume pricing (pricing_mode). Design note D,
 * T-A2..T-A7, with the "Users Gold" worked figures (note A5). Every assertion
 * is exact money. The tier list is the contract table "1: $144, 2+: $96,
 * 5+: $80, 10+: $64" stored as cumulative bounds; fictional figures.
 */
class VolumePricingModeTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private const USERS_GOLD = [
        ['up_to' => 1, 'unit_price' => 144.00],
        ['up_to' => 4, 'unit_price' => 96.00],
        ['up_to' => 9, 'unit_price' => 80.00],
        ['up_to' => null, 'unit_price' => 64.00],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function contract(?Client $client = null): Contract
    {
        return Contract::create([
            'client_id' => ($client ?? Client::factory()->create())->id,
            'name' => 'Managed Services',
            'type' => 'managed',
            'status' => 'active',
            'billing_source' => 'psa',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'start_date' => '2026-01-01',
        ]);
    }

    private function profile(?Contract $contract = null): RecurringInvoiceProfile
    {
        return RecurringInvoiceProfile::create([
            'contract_id' => ($contract ?? $this->contract())->id,
            'name' => 'Users Gold profile',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2026-08-01',
        ]);
    }

    /** A Fixed "Users Gold" line; $mode null leaves the column to its migration default. */
    private function usersGoldLine(RecurringInvoiceProfile $profile, int $qty, ?string $mode): RecurringInvoiceProfileLine
    {
        $attributes = [
            'profile_id' => $profile->id,
            'description' => 'Users Gold',
            'unit_price' => 144.00,
            'pricing_tiers' => self::USERS_GOLD,
            'quantity_type' => 'fixed',
            'fixed_quantity' => $qty,
            'is_taxable' => true,
            'sort_order' => 0,
        ];
        if ($mode !== null) {
            $attributes['pricing_mode'] = $mode;
        }

        return RecurringInvoiceProfileLine::create($attributes);
    }

    /** @return array<int, array{description: string, quantity: float, unit_price: float, amount: float}> */
    private function rows(Invoice $invoice): array
    {
        return $invoice->lines()->orderBy('sort_order')->get()->map(fn ($l) => [
            'description' => $l->description,
            'quantity' => (float) $l->quantity,
            'unit_price' => (float) $l->unit_price,
            'amount' => (float) $l->amount,
        ])->all();
    }

    // ── T-A2: generateInvoice, volume vs graduated, exact rows ──

    public function test_volume_line_generates_one_plain_row_at_the_covering_rate(): void
    {
        $profile = $this->profile();
        $this->usersGoldLine($profile, 4, 'volume');

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        // Charlie Q3 "plain": "Users Gold", 4 x 96.00, no band label.
        $this->assertSame([
            ['description' => 'Users Gold', 'quantity' => 4.0, 'unit_price' => 96.0, 'amount' => 384.0],
        ], $this->rows($invoice));
        $this->assertSame(384.00, round((float) $invoice->subtotal, 2));
        $this->assertSame(384.00, round((float) $invoice->total, 2));

        // The staff-only audit text names the model, the tier count and the rate.
        $source = $invoice->lines->first()->quantity_source;
        $this->assertSame('[volume: 4 tiers, $96.00/unit]', $source);
        $this->assertStringNotContainsString('graduated', $source);
    }

    public function test_the_same_line_in_graduated_mode_generates_the_band_rows(): void
    {
        $profile = $this->profile();
        $this->usersGoldLine($profile, 4, 'graduated');

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => "Users Gold (1\u{2013}1 units @ \$144.00)", 'quantity' => 1.0, 'unit_price' => 144.0, 'amount' => 144.0],
            ['description' => "Users Gold (2\u{2013}4 units @ \$96.00)", 'quantity' => 3.0, 'unit_price' => 96.0, 'amount' => 288.0],
        ], $this->rows($invoice));
        $this->assertSame(432.00, round((float) $invoice->subtotal, 2));
        $this->assertSame('[graduated: 4 bands]', $invoice->lines->first()->quantity_source);
    }

    /** The A5 table through the full invoice path, both modes, plus the cliff. */
    public function test_users_gold_totals_through_generate_match_the_note(): void
    {
        $expected = [
            1 => [144.00, 144.00],
            4 => [384.00, 432.00],
            5 => [400.00, 512.00],
            9 => [720.00, 832.00],
            10 => [640.00, 896.00],
        ];

        foreach ($expected as $qty => [$volume, $graduated]) {
            foreach (['volume' => $volume, 'graduated' => $graduated] as $mode => $total) {
                $profile = $this->profile();
                $this->usersGoldLine($profile, $qty, $mode);
                $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];
                $this->assertSame($total, round((float) $invoice->subtotal, 2), "{$mode} q={$qty}");
                foreach ($invoice->lines as $line) {
                    $this->assertSame(round((float) $line->quantity * (float) $line->unit_price, 2), (float) $line->amount);
                }
            }
        }
    }

    // ── T-A3: preview equals generate for a volume line ──

    public function test_preview_equals_generate_row_for_row_on_a_volume_line(): void
    {
        $profile = $this->profile();
        $this->usersGoldLine($profile, 9, 'volume');

        $preview = app(BillingService::class)->previewInvoice($profile->fresh());
        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $previewRows = array_map(fn ($l) => [
            'description' => $l['description'],
            'quantity' => (float) $l['quantity'],
            'unit_price' => (float) $l['unit_price'],
            'amount' => (float) $l['amount'],
        ], $preview['lines']);

        $this->assertSame([
            ['description' => 'Users Gold', 'quantity' => 9.0, 'unit_price' => 80.0, 'amount' => 720.0],
        ], $previewRows);
        $this->assertSame($previewRows, $this->rows($invoice));
        $this->assertSame(720.00, round((float) $preview['subtotal'], 2));
        $this->assertSame($preview['lines'][0]['quantity_source'], $invoice->lines->first()->quantity_source);
    }

    // ── T-A4: volume mode on a backup line whose SKU has a card ──

    public function test_line_volume_tiers_beat_the_skus_card_and_the_override_is_announced(): void
    {
        $sku = Sku::create([
            'name' => 'Cloud Backup Storage', 'sku_code' => 'BKP-GB-VOL',
            'unit_price' => '0.00', 'unit_cost' => '0.00',
            'default_quantity_type' => QuantityType::PerBackupStorageGb,
            'is_taxable' => true, 'is_active' => true,
        ]);
        foreach ([[100, '1.00'], [500, '0.80'], [null, '0.60']] as $i => [$upTo, $price]) {
            BackupStorageTier::create(['sku_id' => $sku->id, 'up_to_gb' => $upTo, 'unit_price' => $price, 'sort_order' => $i]);
        }
        $client = Client::factory()->create();
        Asset::factory()->create(['client_id' => $client->id, 'backup_cloud_bytes' => 300 * self::GB]);
        $profile = $this->profile($this->contract($client));
        // The line's own volume card: 300 GB falls in "up to 400" at 0.50.
        // The SKU card would bill 300 x 0.80 = 240; line graduated would be
        // 200 x 0.70 + 100 x 0.50 = 190. Volume on the line: 300 x 0.50 = 150.
        RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id, 'sku_id' => $sku->id, 'description' => 'Cloud backup storage',
            'unit_price' => '9.99',
            'pricing_tiers' => [['up_to' => 200, 'unit_price' => 0.70], ['up_to' => 400, 'unit_price' => 0.50], ['up_to' => null, 'unit_price' => 0.40]],
            'pricing_mode' => 'volume',
            'quantity_type' => QuantityType::PerBackupStorageGb, 'is_taxable' => true, 'sort_order' => 0,
        ]);

        Log::spy();
        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => 'Cloud backup storage', 'quantity' => 300.0, 'unit_price' => 0.5, 'amount' => 150.0],
        ], $this->rows($invoice));
        $source = $invoice->lines->first()->quantity_source;
        $this->assertStringContainsString('[volume: 3 tiers, $0.50/unit]', $source);
        $this->assertStringNotContainsString('volume tier rate', $source);
        Log::shouldHaveReceived('info')->withArgs(
            fn ($message, $context = []) => str_contains($message, 'overriding') && ($context['mode'] ?? null) === 'volume'
        )->once();
    }

    // ── T-A5: golden, a tiered line with no explicit mode bills today's rows ──

    public function test_a_tiered_line_with_no_explicit_mode_bills_exactly_todays_graduated_rows(): void
    {
        $profile = $this->profile();
        $line = $this->usersGoldLine($profile, 10, null);

        // The migration default, read back from the database itself.
        $this->assertSame('graduated', DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->value('pricing_mode'));
        $this->assertSame(PricingMode::Graduated, $line->fresh()->pricingMode());

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => "Users Gold (1\u{2013}1 units @ \$144.00)", 'quantity' => 1.0, 'unit_price' => 144.0, 'amount' => 144.0],
            ['description' => "Users Gold (2\u{2013}4 units @ \$96.00)", 'quantity' => 3.0, 'unit_price' => 96.0, 'amount' => 288.0],
            ['description' => "Users Gold (5\u{2013}9 units @ \$80.00)", 'quantity' => 5.0, 'unit_price' => 80.0, 'amount' => 400.0],
            ['description' => "Users Gold (10\u{2013}10 units @ \$64.00)", 'quantity' => 1.0, 'unit_price' => 64.0, 'amount' => 64.0],
        ], $this->rows($invoice));
        $this->assertSame(896.00, round((float) $invoice->subtotal, 2));
        $this->assertSame('[graduated: 4 bands]', $invoice->lines->first()->quantity_source);
    }

    /**
     * The contract_lines default is graduated too. A contract line written
     * without naming the mode (as every pre-existing row is) reads back
     * graduated, so no existing contract line shows as volume drift.
     */
    public function test_a_contract_line_with_no_explicit_mode_defaults_to_graduated(): void
    {
        $contract = $this->contract();
        $id = DB::table('contract_lines')->insertGetId([
            'contract_id' => $contract->id,
            'version' => 1,
            'source' => 'profile',
            'description' => 'Users Gold',
            'quantity_type' => 'fixed',
            'fixed_quantity' => 10,
            'unit_price' => 144.00,
            'pricing_tiers' => json_encode(self::USERS_GOLD),
            'is_taxable' => true,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('graduated', DB::table('contract_lines')->where('id', $id)->value('pricing_mode'));
        $this->assertSame(PricingMode::Graduated, \App\Models\ContractLine::findOrFail($id)->pricing_mode);
    }

    /**
     * A volume rate with cents bills round(quantity x rate, 2): 4 x 96.37 is
     * 385.48 (rounding the rate to one decimal first would give 385.60).
     */
    public function test_a_volume_line_at_a_cent_rate_bills_quantity_times_the_exact_rate(): void
    {
        $profile = $this->profile();
        RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id,
            'description' => 'Users Silver',
            'unit_price' => 120.00,
            'pricing_tiers' => [
                ['up_to' => 1, 'unit_price' => 120.00],
                ['up_to' => 4, 'unit_price' => 96.37],
                ['up_to' => null, 'unit_price' => 80.33],
            ],
            'pricing_mode' => 'volume',
            'quantity_type' => 'fixed',
            'fixed_quantity' => 4,
            'is_taxable' => true,
            'sort_order' => 0,
        ]);

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => 'Users Silver', 'quantity' => 4.0, 'unit_price' => 96.37, 'amount' => 385.48],
        ], $this->rows($invoice));
        $this->assertSame(385.48, round((float) $invoice->subtotal, 2));
    }

    /**
     * A Fixed line with no SKU and no tiers bills flat even when its mode is
     * volume: one row at its own unit price, no audit text.
     */
    public function test_an_untiered_fixed_line_without_a_sku_is_flat_even_in_volume_mode(): void
    {
        $profile = $this->profile();
        RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id, 'description' => 'Flat service', 'unit_price' => 50,
            'pricing_mode' => 'volume', 'quantity_type' => 'fixed', 'fixed_quantity' => 3,
            'is_taxable' => true, 'sort_order' => 0,
        ]);

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => 'Flat service', 'quantity' => 3.0, 'unit_price' => 50.0, 'amount' => 150.0],
        ], $this->rows($invoice));
        $this->assertNull($invoice->lines->first()->quantity_source);
    }

    /**
     * "Untiered ignores the mode" does not mean "untiered is flat": an untiered
     * Backup Storage (GB) line still bills by its SKU's volume rate card, in
     * either mode. 300 GB on a 100@1.00 / 500@0.80 / unbounded@0.60 card is
     * 300 x 0.80 = 240, not 300 x the line's 9.99.
     */
    public function test_an_untiered_backup_line_bills_by_the_skus_card_whatever_its_mode(): void
    {
        $sku = Sku::create([
            'name' => 'Cloud Backup Storage', 'sku_code' => 'BKP-GB-UNT',
            'unit_price' => '0.00', 'unit_cost' => '0.00',
            'default_quantity_type' => QuantityType::PerBackupStorageGb,
            'is_taxable' => true, 'is_active' => true,
        ]);
        foreach ([[100, '1.00'], [500, '0.80'], [null, '0.60']] as $i => [$upTo, $price]) {
            BackupStorageTier::create(['sku_id' => $sku->id, 'up_to_gb' => $upTo, 'unit_price' => $price, 'sort_order' => $i]);
        }
        $client = Client::factory()->create();
        Asset::factory()->create(['client_id' => $client->id, 'backup_cloud_bytes' => 300 * self::GB]);

        foreach (['volume', 'graduated'] as $mode) {
            $profile = $this->profile($this->contract($client));
            RecurringInvoiceProfileLine::create([
                'profile_id' => $profile->id, 'sku_id' => $sku->id, 'description' => 'Cloud backup storage',
                'unit_price' => '9.99', 'pricing_mode' => $mode,
                'quantity_type' => QuantityType::PerBackupStorageGb, 'is_taxable' => true, 'sort_order' => 0,
            ]);

            $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

            $this->assertSame([
                ['description' => 'Cloud backup storage', 'quantity' => 300.0, 'unit_price' => 0.8, 'amount' => 240.0],
            ], $this->rows($invoice), "mode {$mode}");
        }
    }

    public function test_a_zero_quantity_volume_line_emits_one_zero_row(): void
    {
        $profile = $this->profile();
        $this->usersGoldLine($profile, 0, 'volume');
        $profile->update(['skip_zero_invoices' => false]);

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => 'Users Gold', 'quantity' => 0.0, 'unit_price' => 144.0, 'amount' => 0.0],
        ], $this->rows($invoice));
    }

    // ── T-A6: Overage line in volume mode ──

    public function test_an_overage_line_in_volume_mode_prices_its_counted_quantity_by_volume(): void
    {
        $client = Client::factory()->create();
        $usageType = LicenseType::create(['name' => 'Users usage', 'vendor' => 'test', 'vendor_sku_id' => 'usage', 'default_unit_cost' => 0, 'is_active' => true]);
        $baseType = LicenseType::create(['name' => 'Users base', 'vendor' => 'test', 'vendor_sku_id' => 'base', 'default_unit_cost' => 0, 'is_active' => true]);
        License::create(['license_type_id' => $usageType->id, 'client_id' => $client->id, 'quantity' => 15, 'status' => 'active', 'synced_at' => now()->subHour()]);
        License::create(['license_type_id' => $baseType->id, 'client_id' => $client->id, 'quantity' => 1, 'status' => 'active', 'synced_at' => now()->subHour()]);
        $profile = $this->profile($this->contract($client));
        // usage 15 - included (1 base x 5) = 10 overage units.
        RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id, 'description' => 'Users Gold overage', 'unit_price' => 144,
            'pricing_tiers' => self::USERS_GOLD, 'pricing_mode' => 'volume',
            'quantity_type' => 'overage', 'usage_license_type_id' => $usageType->id, 'base_license_type_id' => $baseType->id,
            'included_per_base_unit' => 5, 'overage_divisor' => 1, 'is_taxable' => true, 'sort_order' => 0,
        ]);

        $invoice = app(BillingService::class)->generateInvoice($profile->fresh())['invoice'];

        $this->assertSame([
            ['description' => 'Users Gold overage', 'quantity' => 10.0, 'unit_price' => 64.0, 'amount' => 640.0],
        ], $this->rows($invoice));

        // QBO payload shape is the ordinary one: one line, Amount = Qty x UnitPrice.
        $build = new \ReflectionMethod(\App\Services\Qbo\QboSyncService::class, 'buildQboInvoice');
        $payload = $build->invoke(app(\App\Services\Qbo\QboSyncService::class), $invoice->fresh(['lines', 'client']));
        $this->assertCount(1, $payload['Line']);
        $this->assertSame(640.0, $payload['Line'][0]['Amount']);
        $this->assertSame(10.0, $payload['Line'][0]['SalesItemLineDetail']['Qty']);
        $this->assertSame(64.0, $payload['Line'][0]['SalesItemLineDetail']['UnitPrice']);
        $this->assertSame('Users Gold overage', $payload['Line'][0]['Description']);
    }
}
