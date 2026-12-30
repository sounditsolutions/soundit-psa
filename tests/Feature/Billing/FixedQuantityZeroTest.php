<?php

namespace Tests\Feature\Billing;

use App\Enums\QuantityType;
use App\Models\BackupStorageTier;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Sku;
use App\Models\User;
use App\Services\BillingService;
use App\Services\Qbo\QboClient;
use App\Services\Qbo\QboSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A Fixed line stored at quantity 0 bills 0. It used to be clamped to 1
 * (max(1, ...)), so a line an operator had set to 0 billed one unit.
 *
 * Ruled behaviour:
 *  - a stored 0 resolves to 0; a missing value (null) still means 1;
 *  - the 0 line stays on the invoice as a row: quantity 0, amount 0, cost 0,
 *    no prepaid time;
 *  - a 0 line never counts as "something to bill", so skip_zero_invoices
 *    alone decides whether an all-zero profile produces an invoice;
 *  - the profile form holds a Fixed line to whole numbers (0 and 3 yes,
 *    0.5 no); a line of any other type is not held to them, so an old
 *    fraction in its hidden Qty field still saves.
 */
class FixedQuantityZeroTest extends TestCase
{
    use RefreshDatabase;

    private function contract(): Contract
    {
        $client = Client::factory()->create(['qbo_customer_id' => 'QBO-CUST-Z']);

        return Contract::create([
            'client_id' => $client->id,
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

    private function profile(?bool $skipZero = null): RecurringInvoiceProfile
    {
        return RecurringInvoiceProfile::create([
            'contract_id' => $this->contract()->id,
            'name' => 'Monthly',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2026-08-01',
            'skip_zero_invoices' => $skipZero,
        ]);
    }

    private function prepaidSku(): Sku
    {
        return Sku::create([
            'name' => 'Prepaid block',
            'sku_code' => 'PRE-'.fake()->unique()->numerify('###'),
            'unit_price' => '40.00',
            'unit_cost' => '5.00',
            'prepaid_time_minutes' => 60,
            'default_quantity_type' => QuantityType::Fixed,
            'is_taxable' => true,
            'is_active' => true,
        ]);
    }

    private function fixedLine(RecurringInvoiceProfile $profile, ?float $qty, float $price, int $sort, array $extra = []): RecurringInvoiceProfileLine
    {
        return RecurringInvoiceProfileLine::create(array_merge([
            'profile_id' => $profile->id,
            'description' => "Fixed line {$sort}",
            'unit_price' => $price,
            'quantity_type' => 'fixed',
            'fixed_quantity' => $qty,
            'is_taxable' => true,
            'sort_order' => $sort,
        ], $extra));
    }

    private function generate(RecurringInvoiceProfile $profile): array
    {
        return app(BillingService::class)->generateInvoice($profile->fresh());
    }

    // ── resolveQuantity ──

    public function test_a_stored_zero_resolves_to_zero_and_null_to_one(): void
    {
        $billing = app(BillingService::class);
        $client = Client::factory()->create();

        $this->assertSame(0, $billing->resolveQuantity(QuantityType::Fixed, $client, 0.0));
        $this->assertSame(1, $billing->resolveQuantity(QuantityType::Fixed, $client, null));
        $this->assertSame(3, $billing->resolveQuantity(QuantityType::Fixed, $client, 3.0));
    }

    public function test_a_stored_negative_quantity_bills_zero_not_a_credit(): void
    {
        // The form refuses a negative (min:0), but the column is a signed
        // decimal. The 0 floor keeps such a row from billing a negative
        // quantity, which would turn the line into a credit.
        $billing = app(BillingService::class);
        $client = Client::factory()->create();

        $this->assertSame(0, $billing->resolveQuantity(QuantityType::Fixed, $client, -2.0));

        $profile = $this->profile(skipZero: false);
        $this->fixedLine($profile, -2, 50, 0);
        $this->fixedLine($profile, 1, 30, 1);

        $invoice = $this->generate($profile)['invoice'];
        $lines = $invoice->lines()->orderBy('sort_order')->get();

        $this->assertSame(0.0, (float) $lines[0]->quantity);
        $this->assertSame(0.0, (float) $lines[0]->amount);
        $this->assertSame(30.0, round((float) $invoice->subtotal, 2));
    }

    public function test_a_stored_fraction_is_rounded_down(): void
    {
        // Ruled behaviour: the int cast rounds a stored fraction down, so a
        // fraction below 1 bills 0. The form no longer accepts one on a Fixed
        // line.
        $billing = app(BillingService::class);
        $client = Client::factory()->create();

        $this->assertSame(0, $billing->resolveQuantity(QuantityType::Fixed, $client, 0.5));
        $this->assertSame(2, $billing->resolveQuantity(QuantityType::Fixed, $client, 2.5));

        $profile = $this->profile(skipZero: false);
        $this->fixedLine($profile, 0.5, 50, 0);
        $this->fixedLine($profile, 2.5, 30, 1);

        $invoice = $this->generate($profile)['invoice'];
        $lines = $invoice->lines()->orderBy('sort_order')->get();

        $this->assertSame(0.0, (float) $lines[0]->quantity);
        $this->assertSame(0.0, (float) $lines[0]->amount);
        $this->assertSame(2.0, (float) $lines[1]->quantity);
        $this->assertSame(60.0, round((float) $invoice->subtotal, 2));
    }

    // ── generateInvoice ──

    public function test_one_zero_line_among_billed_lines_is_a_zero_row_and_leaves_totals_alone(): void
    {
        $sku = $this->prepaidSku();
        $profile = $this->profile();
        $this->fixedLine($profile, 2, 50, 0);
        $this->fixedLine($profile, 0, 40, 1, ['sku_id' => $sku->id]);
        $this->fixedLine($profile, 1, 30, 2);

        $result = $this->generate($profile);

        $this->assertSame('created', $result['status']);
        /** @var Invoice $invoice */
        $invoice = $result['invoice'];
        $lines = $invoice->lines()->orderBy('sort_order')->get();

        // The 0 line is present, in place, as a row at 0.
        $this->assertCount(3, $lines);
        $zero = $lines[1];
        $this->assertSame('Fixed line 1', $zero->description);
        $this->assertSame(0.0, (float) $zero->quantity);
        $this->assertSame(0.0, (float) $zero->amount);
        $this->assertSame(0.0, (float) $zero->cost_amount);
        $this->assertNull($zero->prepaid_time_minutes);

        // Totals are the two billed lines only: 2 x 50 + 1 x 30.
        $this->assertSame(130.0, round((float) $invoice->subtotal, 2));
        $this->assertSame(130.0, round((float) $invoice->total, 2));
        $this->assertSame(0.0, round((float) $invoice->total_cost, 2));
    }

    public function test_all_zero_lines_with_skip_on_are_skipped(): void
    {
        $profile = $this->profile(skipZero: true);
        $this->fixedLine($profile, 0, 50, 0);
        $this->fixedLine($profile, 0, 30, 1);

        $result = $this->generate($profile);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('nothing_to_bill', $result['reason']);
        $this->assertSame(0, Invoice::count());
        $this->assertTrue(app(BillingService::class)->previewInvoice($profile->fresh())['would_skip']);
    }

    public function test_all_zero_lines_with_skip_off_make_an_invoice_of_zero_rows(): void
    {
        $profile = $this->profile(skipZero: false);
        $this->fixedLine($profile, 0, 50, 0);
        $this->fixedLine($profile, 0, 30, 1);

        $result = $this->generate($profile);

        $this->assertSame('created', $result['status']);
        $invoice = $result['invoice'];
        $this->assertCount(2, $invoice->lines);
        foreach ($invoice->lines as $line) {
            $this->assertSame(0.0, (float) $line->quantity);
            $this->assertSame(0.0, (float) $line->amount);
        }
        $this->assertSame(0.0, round((float) $invoice->total, 2));
    }

    public function test_a_zero_line_does_not_rescue_an_otherwise_empty_profile_from_skip(): void
    {
        // Skip on, one 0 Fixed line and one per-workstation line with no
        // workstations: nothing to bill, so the invoice is skipped. Before the
        // fix the Fixed 0 resolved to 1 and billed.
        $profile = $this->profile(skipZero: true);
        $this->fixedLine($profile, 0, 50, 0);
        RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id,
            'description' => 'Per workstation',
            'unit_price' => 20,
            'quantity_type' => 'per_workstation',
            'is_taxable' => true,
            'sort_order' => 1,
        ]);

        $this->assertSame('skipped', $this->generate($profile)['status']);
    }

    // ── preview ──

    public function test_preview_shows_the_zero_row_with_no_prepaid_time(): void
    {
        $sku = $this->prepaidSku();
        $profile = $this->profile(skipZero: true);
        $this->fixedLine($profile, 2, 50, 0);
        $this->fixedLine($profile, 0, 40, 1, ['sku_id' => $sku->id]);

        $preview = app(BillingService::class)->previewInvoice($profile->fresh());

        $this->assertFalse($preview['would_skip']);
        $this->assertCount(2, $preview['lines']);
        $this->assertSame(0, $preview['lines'][1]['quantity']);
        $this->assertSame(0.0, (float) $preview['lines'][1]['amount']);
        $this->assertNull($preview['lines'][1]['prepaid_time_minutes']);
        $this->assertNull($preview['total_prepaid_minutes']);
        $this->assertSame(100.0, round((float) $preview['subtotal'], 2));
    }

    // ── prepaid time on a one-unit line ──

    public function test_a_one_unit_line_carries_its_prepaid_minutes_on_generate(): void
    {
        $sku = $this->prepaidSku();
        $profile = $this->profile();
        $this->fixedLine($profile, 1, 40, 0, ['sku_id' => $sku->id]);

        $invoice = $this->generate($profile)['invoice'];
        $line = $invoice->lines()->firstOrFail();

        $this->assertSame(1.0, (float) $line->quantity);
        $this->assertSame(60, (int) $line->prepaid_time_minutes);
    }

    public function test_a_one_unit_line_carries_its_prepaid_minutes_on_preview(): void
    {
        $sku = $this->prepaidSku();
        $profile = $this->profile();
        $this->fixedLine($profile, 1, 40, 0, ['sku_id' => $sku->id]);

        $preview = app(BillingService::class)->previewInvoice($profile->fresh());

        $this->assertSame(1, $preview['lines'][0]['quantity']);
        $this->assertSame(60, $preview['lines'][0]['prepaid_time_minutes']);
        $this->assertSame(60, $preview['total_prepaid_minutes']);
    }

    // ── graduated and volume pricing ──

    public function test_a_zero_graduated_line_is_one_zero_row_with_no_band(): void
    {
        $profile = $this->profile();
        $this->fixedLine($profile, 4, 10, 0);
        $this->fixedLine($profile, 0, 10, 1, ['pricing_tiers' => [
            ['up_to' => 10, 'unit_price' => 10],
            ['up_to' => null, 'unit_price' => 8],
        ]]);

        $invoice = $this->generate($profile)['invoice'];
        $lines = $invoice->lines()->orderBy('sort_order')->get();

        // One row for the graduated line, not one per band; no band label,
        // nothing negative, nothing stray.
        $this->assertCount(2, $lines);
        $zero = $lines[1];
        $this->assertSame('Fixed line 1', $zero->description);
        $this->assertSame(0.0, (float) $zero->quantity);
        $this->assertSame(0.0, (float) $zero->amount);
        foreach ($lines as $line) {
            $this->assertGreaterThanOrEqual(0.0, (float) $line->quantity);
            $this->assertGreaterThanOrEqual(0.0, (float) $line->amount);
        }
        $this->assertSame(40.0, round((float) $invoice->subtotal, 2));
    }

    public function test_a_zero_fixed_line_on_a_volume_rate_card_sku_is_one_zero_row(): void
    {
        $sku = Sku::create([
            'name' => 'Cloud Backup Storage',
            'sku_code' => 'BKP-'.fake()->unique()->numerify('###'),
            'unit_price' => '0.00',
            'unit_cost' => '0.00',
            'default_quantity_type' => QuantityType::PerBackupStorageGb,
            'is_taxable' => true,
            'is_active' => true,
        ]);
        foreach ([[100, '1.00'], [null, '0.60']] as $i => [$upTo, $price]) {
            BackupStorageTier::create(['sku_id' => $sku->id, 'up_to_gb' => $upTo, 'unit_price' => $price, 'sort_order' => $i]);
        }

        $profile = $this->profile();
        $this->fixedLine($profile, 0, 9.99, 0, ['sku_id' => $sku->id]);
        $this->fixedLine($profile, 1, 25, 1);

        $invoice = $this->generate($profile)['invoice'];
        $lines = $invoice->lines()->orderBy('sort_order')->get();

        $this->assertCount(2, $lines);
        $this->assertSame(0.0, (float) $lines[0]->quantity);
        $this->assertSame(0.0, (float) $lines[0]->amount);
        $this->assertSame(25.0, round((float) $invoice->subtotal, 2));
    }

    // ── QBO push ──

    public function test_qbo_push_sends_the_zero_row_as_a_zero_quantity_line(): void
    {
        $profile = $this->profile();
        $this->fixedLine($profile, 2, 50, 0);
        $this->fixedLine($profile, 0, 40, 1);
        $invoice = $this->generate($profile)['invoice'];

        $posts = [];
        $this->mock(QboClient::class, function (MockInterface $m) use (&$posts): void {
            $m->shouldReceive('post')->andReturnUsing(function ($path, $payload) use (&$posts) {
                $posts[] = $payload;

                return ['Invoice' => ['Id' => '9001', 'DocNumber' => 'DOC-9001', 'TotalAmt' => 100.0, 'TxnTaxDetail' => ['TotalTax' => 0]]];
            });
        });

        app(QboSyncService::class)->pushInvoiceToQbo($invoice->fresh());

        $this->assertCount(1, $posts);
        $qboLines = $posts[0]['Line'];
        // Not dropped: both rows go, the 0 row in place, with Amount equal to
        // Qty x UnitPrice (0 = 0 x 40), the reconciliation QBO applies.
        $this->assertCount(2, $qboLines);
        $this->assertSame(0.0, $qboLines[1]['SalesItemLineDetail']['Qty']);
        $this->assertSame(40.0, $qboLines[1]['SalesItemLineDetail']['UnitPrice']);
        $this->assertSame(0.0, $qboLines[1]['Amount']);
    }

    // ── the form: whole numbers on Fixed lines ──

    private function storePayload(mixed $qty): array
    {
        $line = [
            'description' => 'Fixed service',
            'unit_price' => 10,
            'quantity_type' => 'fixed',
            'is_taxable' => 1,
        ];
        if ($qty !== 'absent') {
            $line['fixed_quantity'] = $qty;
        }

        return [
            'name' => 'Form profile',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2026-09-01',
            'lines' => [$line],
        ];
    }

    public function test_store_refuses_a_fractional_quantity(): void
    {
        $contract = $this->contract();
        $this->actingAs(User::factory()->create());

        $this->post(route('profiles.store', $contract), $this->storePayload('0.5'))
            ->assertSessionHasErrors('lines.0.fixed_quantity');
        $this->assertSame(0, RecurringInvoiceProfile::count());
    }

    public function test_store_accepts_zero_and_whole_numbers_and_defaults_null_to_one(): void
    {
        $contract = $this->contract();
        $this->actingAs(User::factory()->create());

        foreach (['0' => 0.0, '3' => 3.0, 'absent' => 1.0] as $qty => $stored) {
            RecurringInvoiceProfile::query()->delete();
            $this->post(route('profiles.store', $contract), $this->storePayload((string) $qty))
                ->assertSessionHasNoErrors()
                ->assertRedirect();
            $line = RecurringInvoiceProfile::firstOrFail()->lines()->firstOrFail();
            $this->assertSame($stored, (float) $line->fixed_quantity, "submitted {$qty}");
        }
    }

    public function test_update_refuses_a_fractional_quantity_and_accepts_zero(): void
    {
        $profile = $this->profile();
        $line = $this->fixedLine($profile, 2, 10, 0);
        $this->actingAs(User::factory()->create());

        $payload = fn ($qty) => [
            'name' => $profile->name,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2026-08-01', 'opened_next_run_date' => '2026-08-01',
            'lines' => [[
                'id' => $line->id,
                'description' => 'Fixed line 0',
                'unit_price' => 10,
                'quantity_type' => 'fixed',
                'fixed_quantity' => $qty,
                'is_taxable' => 1,
            ]],
        ];

        $this->patch(route('profiles.update', $profile), $payload('0.5'))
            ->assertSessionHasErrors('lines.0.fixed_quantity');
        $this->assertSame(2.0, (float) $profile->fresh()->lines()->firstOrFail()->fixed_quantity);

        $this->patch(route('profiles.update', $profile), $payload('0'))
            ->assertSessionHasNoErrors();
        $this->assertSame(0.0, (float) $profile->fresh()->lines()->firstOrFail()->fixed_quantity);
    }

    private function updatePayload(RecurringInvoiceProfile $profile, RecurringInvoiceProfileLine $line, string $type, string $qty): array
    {
        return [
            'name' => $profile->name,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2026-08-01', 'opened_next_run_date' => '2026-08-01',
            'lines' => [[
                'id' => $line->id,
                'description' => 'Line 0',
                'unit_price' => 10,
                'quantity_type' => $type,
                'fixed_quantity' => $qty,
                'is_taxable' => 1,
            ]],
        ];
    }

    public function test_update_saves_a_non_fixed_line_carrying_an_old_fraction_in_its_hidden_quantity(): void
    {
        // A per-workstation line stored with a fraction from before the
        // whole-number rule: the page posts that value back in the hidden
        // Qty field, and the profile must still save.
        $profile = $this->profile();
        $line = $this->fixedLine($profile, 2.5, 10, 0, ['quantity_type' => 'per_workstation']);
        $this->actingAs(User::factory()->create());

        $this->patch(route('profiles.update', $profile), $this->updatePayload($profile, $line, 'per_workstation', '2.50'))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profiles.show', $profile));

        $saved = $profile->fresh()->lines()->firstOrFail();
        $this->assertSame(QuantityType::PerWorkstation, $saved->quantity_type);
        $this->assertSame(2.5, (float) $saved->fixed_quantity);
    }

    public function test_update_refuses_a_fraction_on_a_line_switched_to_fixed_in_the_same_save(): void
    {
        // Stored as per-workstation with an old fraction; this save switches
        // it to Fixed, so the submitted type governs and the rule applies.
        $profile = $this->profile();
        $line = $this->fixedLine($profile, 2.5, 10, 0, ['quantity_type' => 'per_workstation']);
        $this->actingAs(User::factory()->create());

        $this->patch(route('profiles.update', $profile), $this->updatePayload($profile, $line, 'fixed', '2.50'))
            ->assertSessionHasErrors('lines.0.fixed_quantity');

        $kept = $profile->fresh()->lines()->firstOrFail();
        $this->assertSame(QuantityType::PerWorkstation, $kept->quantity_type);

        $this->patch(route('profiles.update', $profile), $this->updatePayload($profile, $line, 'fixed', '3'))
            ->assertSessionHasNoErrors();
        $saved = $profile->fresh()->lines()->firstOrFail();
        $this->assertSame(QuantityType::Fixed, $saved->quantity_type);
        $this->assertSame(3.0, (float) $saved->fixed_quantity);
    }

    public function test_the_quantity_inputs_step_in_whole_units(): void
    {
        $profile = $this->profile();
        $this->fixedLine($profile, 2, 10, 0);
        $this->actingAs(User::factory()->create());

        foreach ([
            $this->get(route('profiles.create', $profile->contract))->assertOk()->getContent(),
            $this->get(route('profiles.show', $profile))->assertOk()->getContent(),
        ] as $html) {
            preg_match_all('/name="lines\[[^"]*\]\[fixed_quantity\]"[^>]*>/s', $html, $m);
            $this->assertNotEmpty($m[0]);
            foreach ($m[0] as $input) {
                $this->assertStringContainsString('step="1"', $input);
            }
        }
    }

    private function renderedQtyInput(string $html, int $index): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*name="lines\['.$index.'\]\[fixed_quantity\]"[^>]*>/s', $html, $m), "line {$index} Qty input");

        return $m[0];
    }

    public function test_the_profile_page_steps_a_fixed_qty_in_whole_units_and_any_other_type_freely(): void
    {
        // A non-Fixed line keeps its Qty input (hidden) and posts it back; at
        // step 1 the browser would refuse an old fraction there and block the
        // save, so only a Fixed line is stepped in whole units.
        $profile = $this->profile();
        $this->fixedLine($profile, 2, 10, 0);
        $this->fixedLine($profile, 2.5, 10, 1, ['quantity_type' => 'per_workstation']);
        $this->actingAs(User::factory()->create());

        $html = $this->get(route('profiles.show', $profile))->assertOk()->getContent();

        $fixed = $this->renderedQtyInput($html, 0);
        $this->assertStringContainsString('step="1"', $fixed);
        $this->assertStringNotContainsString('step="any"', $fixed);

        $other = $this->renderedQtyInput($html, 1);
        $this->assertStringContainsString('value="2.50"', $other);
        $this->assertStringContainsString('step="any"', $other);
        $this->assertStringNotContainsString('step="1"', $other);
        $this->assertStringNotContainsString('disabled', $other);
    }

    public function test_the_type_toggle_sets_the_qty_step_both_ways(): void
    {
        // The page's toggleFixedQty() runs on load, on a type change and on a
        // SKU pick: a line switched to Fixed is stepped in whole units, any
        // other type is not.
        $profile = $this->profile();
        $this->fixedLine($profile, 2, 10, 0);
        $this->actingAs(User::factory()->create());

        $html = $this->get(route('profiles.show', $profile))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/function toggleFixedQty\(select\) \{(.*?)\n\}/s', $html, $m));
        $this->assertStringContainsString(
            "const fixedQtyInput = fixedCol ? fixedCol.querySelector('input[name$=\"[fixed_quantity]\"]') : null;",
            $m[1],
        );
        $this->assertStringContainsString(
            "if (fixedQtyInput) fixedQtyInput.step = select.value === 'fixed' ? '1' : 'any';",
            $m[1],
        );
    }
}
