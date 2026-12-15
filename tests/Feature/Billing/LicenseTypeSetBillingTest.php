<?php

namespace Tests\Feature\Billing;

use App\Enums\QuantityType;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfileLine;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\LicenseTypeSetFixtures;
use Tests\TestCase;

/**
 * Licence-type SETS on recurring lines (card peem3qD2, PR3, option B4-a).
 *
 * The figure summed is purchased licence quantity (licenses.quantity), the
 * same unit billing sums for one type. A seat held under two types in one set
 * counts twice, and the staff audit text shows the per-type breakdown.
 *
 * T-B1 set {A,B} sums both, contract-scoped and client-wide, vendor-held rows
 *      excluded on count/usage and included on the overage base;
 * T-B2 a set of one bills and reads exactly like the legacy single id;
 * T-B3 overage with sets: the quantity and the audit text agree (C5=C7, C6=C8);
 * T-B4 reseller sets across children;
 * T-B5 an empty pivot falls back to the legacy column.
 * Plus: staleness is the stalest member's (stale B, fresh A).
 *
 * The "(contract-scoped)" label in the client-wide cases is today's wording,
 * unchanged here: describeQuantity() names the scope from whether the line has
 * a contract, not from which count path ran. The figures are client-wide.
 */
class LicenseTypeSetBillingTest extends TestCase
{
    use LicenseTypeSetFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── T-B1 ──

    public function test_b1_a_set_of_two_sums_purchased_seats_client_wide_and_prints_the_breakdown(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $other = $this->setType('Type Other');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $this->seats($client, $b, 4, 'Suspended');   // vendor-held: never billed
        $this->seats($client, $other, 30);           // not in the set

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$a->id, $b->id]]);

        $rows = $this->previewRows($profile);
        $this->assertCount(1, $rows);
        $this->assertSame(13, $rows[0]['quantity']);
        $this->assertSame(130.0, round((float) $rows[0]['amount'], 2));
        $this->assertSame('13 per license type set {Type A:8, Type B:5} (contract-scoped) as of 2027-01-01', $rows[0]['quantity_source']);
    }

    public function test_b1_contract_scoped_counts_only_assigned_rows_of_every_member(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $a1 = $this->seats($client, $a, 6);
        $this->seats($client, $a, 50);   // not assigned to the contract
        $b1 = $this->seats($client, $b, 3);
        $bHeld = $this->seats($client, $b, 2, 'Pending');

        $contract = $this->setContract($client);
        $contract->licenses()->attach([$a1->id, $b1->id, $bHeld->id]);
        $profile = $this->setProfile($contract);
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$a->id, $b->id]]);

        $row = $this->previewRows($profile)[0];
        $this->assertSame(9, $row['quantity']);
        $this->assertSame('9 per license type set {Type A:6, Type B:3} (contract-scoped) as of 2027-01-01', $row['quantity_source']);
    }

    public function test_b1_generate_invoice_bills_the_set_sum_like_the_preview(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $profile = $this->setProfile($this->setContract($client));
        $profile->update(['next_run_date' => '2026-12-01']);
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$a->id, $b->id]]);

        $result = app(BillingService::class)->generateInvoice($profile->fresh());

        $this->assertSame('created', $result['status']);
        $line = Invoice::findOrFail($result['invoice']->id)->lines()->sole();
        $this->assertSame(13, (int) $line->quantity);
        $this->assertSame('130.00', number_format((float) $line->amount, 2, '.', ''));
        $this->assertSame('13 per license type set {Type A:8, Type B:5} (contract-scoped) as of 2026-12-01', $line->quantity_source);
    }

    public function test_b3_generate_invoice_bills_an_overage_line_on_both_members_of_the_usage_and_base_sets(): void
    {
        $client = $this->setClient();
        $u1 = $this->setType('Usage One');
        $u2 = $this->setType('Usage Two');
        $base = $this->setType('Base Seats');
        $base2 = $this->setType('Base Extra');
        $this->seats($client, $u1, 30);
        $this->seats($client, $u2, 15);
        $this->seats($client, $base, 2);
        $this->seats($client, $base2, 1);
        $profile = $this->setProfile($this->setContract($client));
        $profile->update(['next_run_date' => '2026-12-01']);
        $this->setLine($profile, [
            'quantity_type' => 'overage', 'included_per_base_unit' => 5, 'overage_divisor' => 2,
        ], ['usage' => [$u1->id, $u2->id], 'base' => [$base->id, $base2->id]]);

        $result = app(BillingService::class)->generateInvoice($profile->fresh());

        // usage 30+15 = 45, base 2+1 = 3, included 15, raw 30, /2 = 15.
        // First members only would be usage 30, base 2: (30-10)/2 = 10.
        $this->assertSame('created', $result['status']);
        $line = Invoice::findOrFail($result['invoice']->id)->lines()->sole();
        $this->assertSame(15, (int) $line->quantity);
        $this->assertSame('150.00', number_format((float) $line->amount, 2, '.', ''));
        $this->assertSame(
            '15 overage (45 usage {Usage One:30, Usage Two:15} - 3 base {Base Seats:2, Base Extra:1} × 5 included = 30 raw / 2 divisor, contract-scoped) as of 2026-12-01',
            $line->quantity_source,
        );
    }

    // ── T-B2 ──

    public function test_b2_a_set_of_one_bills_and_reads_exactly_like_the_legacy_id_for_every_counted_type(): void
    {
        $parent = $this->setClient();
        $child = $this->setClient(['reseller_id' => $parent->id]);
        $a = $this->setType('Type A');
        $base = $this->setType('Type Base');
        $this->seats($parent, $a, 7);
        $this->seats($parent, $base, 2);
        $this->seats($child, $a, 4);

        $attrsByType = [
            'per_license_type' => ['license_type_id' => $a->id],
            'per_reseller_license_type' => ['license_type_id' => $a->id],
            'overage' => ['usage_license_type_id' => $a->id, 'base_license_type_id' => $base->id, 'included_per_base_unit' => 2, 'overage_divisor' => 1],
        ];

        foreach ($attrsByType as $type => $attrs) {
            $legacyProfile = $this->setProfile($this->setContract($parent));
            $this->setLine($legacyProfile, ['quantity_type' => $type] + $attrs);
            $legacy = $this->previewRows($legacyProfile);

            $setProfile = $this->setProfile($this->setContract($parent));
            $sets = array_filter([
                'count' => isset($attrs['license_type_id']) ? [$attrs['license_type_id']] : [],
                'usage' => isset($attrs['usage_license_type_id']) ? [$attrs['usage_license_type_id']] : [],
                'base' => isset($attrs['base_license_type_id']) ? [$attrs['base_license_type_id']] : [],
            ], fn ($ids) => $ids !== []);
            $line = $this->setLine($setProfile, ['quantity_type' => $type] + array_diff_key($attrs, array_flip(['license_type_id', 'usage_license_type_id', 'base_license_type_id'])), $sets);
            $this->assertGreaterThan(0, DB::table('recurring_invoice_profile_line_license_types')->where('profile_line_id', $line->id)->count(), "{$type}: the set rows exist");

            $this->assertSame($legacy, $this->previewRows($setProfile), "{$type}: a set of one must bill and read byte-identically to the legacy id");
        }
    }

    // ── T-B3 ──

    public function test_b3_overage_sets_quantity_and_audit_text_agree_with_held_base_counted(): void
    {
        $client = $this->setClient();
        $u1 = $this->setType('Usage One');
        $u2 = $this->setType('Usage Two');
        $base = $this->setType('Base Seats');
        $base2 = $this->setType('Base Extra');
        $this->seats($client, $u1, 30);
        $this->seats($client, $u2, 15);
        $this->seats($client, $u2, 100, 'Suspended');  // held usage: not billed
        $this->seats($client, $base, 2);
        $this->seats($client, $base2, 1, 'Suspended'); // held base: still an allowance

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, [
            'quantity_type' => 'overage', 'included_per_base_unit' => 5, 'overage_divisor' => 2,
        ], ['usage' => [$u1->id, $u2->id], 'base' => [$base->id, $base2->id]]);

        // usage 45, base 3 (held base counted), included 15, raw 30, /2 = 15
        $row = $this->previewRows($profile)[0];
        $this->assertSame(15, $row['quantity']);
        $this->assertSame(
            '15 overage (45 usage {Usage One:30, Usage Two:15} - 3 base {Base Seats:2, Base Extra:1} × 5 included = 30 raw / 2 divisor, contract-scoped) as of 2027-01-01',
            $row['quantity_source'],
        );
    }

    public function test_b3_overage_with_an_empty_base_set_uses_one_base_unit(): void
    {
        $client = $this->setClient();
        $u1 = $this->setType('Usage One');
        $u2 = $this->setType('Usage Two');
        $this->seats($client, $u1, 12);
        $this->seats($client, $u2, 3);
        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'overage', 'included_per_base_unit' => 10, 'overage_divisor' => 1], ['usage' => [$u1->id, $u2->id], 'base' => []]);

        $row = $this->previewRows($profile)[0];
        $this->assertSame(5, $row['quantity']);
        $this->assertSame('5 overage (15 usage {Usage One:12, Usage Two:3} - 1 base × 10 included = 5 raw / 1 divisor, contract-scoped) as of 2027-01-01', $row['quantity_source']);
    }

    public function test_b3_contract_scoped_overage_breakdown_counts_only_this_contracts_seats_and_adds_up(): void
    {
        // A contract-scoped Overage line with a usage set of two and a base
        // set of two. The client also holds seats of all four types assigned
        // to another contract; the breakdown must leave them out.
        $client = $this->setClient();
        $u1 = $this->setType('Usage One');
        $u2 = $this->setType('Usage Two');
        $base = $this->setType('Base Seats');
        $base2 = $this->setType('Base Extra');
        $mine = [$this->seats($client, $u1, 30), $this->seats($client, $u2, 15), $this->seats($client, $base, 2), $this->seats($client, $base2, 1)];
        $theirs = [$this->seats($client, $u1, 50), $this->seats($client, $u2, 20), $this->seats($client, $base, 7), $this->seats($client, $base2, 4)];

        $contract = $this->setContract($client);
        $contract->licenses()->attach(array_map(fn ($l) => $l->id, $mine));
        $this->setContract($client)->licenses()->attach(array_map(fn ($l) => $l->id, $theirs));
        $profile = $this->setProfile($contract);
        $this->setLine($profile, [
            'quantity_type' => 'overage', 'included_per_base_unit' => 5, 'overage_divisor' => 1,
        ], ['usage' => [$u1->id, $u2->id], 'base' => [$base->id, $base2->id]]);

        // usage 30+15 = 45, base 2+1 = 3, included 15, raw 30, /1 = 30.
        $row = $this->previewRows($profile)[0];
        $this->assertSame(30, $row['quantity']);
        $this->assertSame(
            '30 overage (45 usage {Usage One:30, Usage Two:15} - 3 base {Base Seats:2, Base Extra:1} × 5 included = 30 raw / 1 divisor, contract-scoped) as of 2027-01-01',
            $row['quantity_source'],
        );

        // Each breakdown adds up to the figure it explains.
        $this->assertSame(1, preg_match('/\((\d+) usage \{([^}]*)\} - (\d+) base \{([^}]*)\}/', (string) $row['quantity_source'], $m));
        $sum = fn (string $parts) => array_sum(array_map(fn ($p) => (int) substr($p, strrpos($p, ':') + 1), explode(', ', $parts)));
        $this->assertSame((int) $m[1], $sum($m[2]), 'usage breakdown adds up to the usage figure');
        $this->assertSame((int) $m[3], $sum($m[4]), 'base breakdown adds up to the base figure');
    }

    // ── T-B4 ──

    public function test_b4_reseller_set_sums_every_member_across_children_and_excludes_held_rows(): void
    {
        $parent = $this->setClient();
        $childOne = $this->setClient(['reseller_id' => $parent->id]);
        $childTwo = $this->setClient(['reseller_id' => $parent->id]);
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $this->seats($childOne, $a, 11);
        $this->seats($childOne, $a, 4, 'Suspended');
        $this->seats($childTwo, $a, 6);
        $this->seats($childTwo, $b, 9);
        $this->seats($parent, $b, 99);   // the parent's own rows are not a child's

        $profile = $this->setProfile($this->setContract($parent));
        $this->setLine($profile, ['quantity_type' => 'per_reseller_license_type'], ['count' => [$a->id, $b->id]]);

        $row = $this->previewRows($profile)[0];
        $this->assertSame(26, $row['quantity']);
        $this->assertSame('26 per reseller license type set {Type A:17, Type B:9} (across 2 child clients) as of 2027-01-01', $row['quantity_source']);
    }

    // ── T-B5 ──

    public function test_b5_a_line_with_no_set_rows_falls_back_to_its_legacy_column(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $profile = $this->setProfile($this->setContract($client));
        $line = $this->setLine($profile, ['quantity_type' => 'per_license_type', 'license_type_id' => $a->id]);

        $this->assertSame(0, DB::table('recurring_invoice_profile_line_license_types')->count());
        $this->assertSame([$a->id], $line->fresh()->licenseTypeSet('count'));
        $this->assertSame([], $line->fresh()->licenseTypeSet('usage'));
        $row = $this->previewRows($profile)[0];
        $this->assertSame(8, $row['quantity']);
        $this->assertSame('8 per license type (contract-scoped) as of 2027-01-01', $row['quantity_source']);
    }

    public function test_b5_the_set_rows_win_over_the_legacy_column_when_both_exist(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $profile = $this->setProfile($this->setContract($client));
        $line = $this->setLine($profile, ['quantity_type' => 'per_license_type', 'license_type_id' => $a->id]);
        DB::table('recurring_invoice_profile_line_license_types')->insert(['profile_line_id' => $line->id, 'role' => 'count', 'license_type_id' => $b->id]);

        $this->assertSame(5, $this->previewRows($profile)[0]['quantity']);
    }

    // ── staleness ──

    public function test_staleness_is_the_stalest_member_of_the_set(): void
    {
        $client = $this->setClient();
        $fresh = $this->setType('Fresh A');
        $stale = $this->setType('Stale B');
        $this->seats($client, $fresh, 8, null, '2026-12-20 10:00:00');
        $this->seats($client, $stale, 5, null, '2026-12-16 12:00:00');   // 96h before now

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$fresh->id, $stale->id]]);

        $this->assertSame(
            '13 per license type set {Fresh A:8, Stale B:5} (contract-scoped) as of 2027-01-01 [STALE: license data is 96h old]',
            $this->previewRows($profile)[0]['quantity_source'],
        );
    }

    public function test_overage_staleness_reads_the_whole_usage_set(): void
    {
        $client = $this->setClient();
        $fresh = $this->setType('Fresh A');
        $stale = $this->setType('Stale B');
        $this->seats($client, $fresh, 20, null, '2026-12-20 10:00:00');
        $this->seats($client, $stale, 5, null, '2026-12-17 12:00:00');   // 72h

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'overage', 'included_per_base_unit' => 10, 'overage_divisor' => 1], ['usage' => [$fresh->id, $stale->id]]);

        $this->assertStringEndsWith('[STALE: license data is 72h old]', (string) $this->previewRows($profile)[0]['quantity_source']);
    }

    public function test_reseller_staleness_reads_the_whole_set(): void
    {
        $parent = $this->setClient();
        $child = $this->setClient(['reseller_id' => $parent->id]);
        $fresh = $this->setType('Fresh A');
        $stale = $this->setType('Stale B');
        $this->seats($child, $fresh, 3, null, '2026-12-20 10:00:00');
        $this->seats($child, $stale, 2, null, '2026-12-14 12:00:00');   // 144h

        $profile = $this->setProfile($this->setContract($parent));
        $this->setLine($profile, ['quantity_type' => 'per_reseller_license_type'], ['count' => [$fresh->id, $stale->id]]);

        $this->assertStringEndsWith('[STALE: license data is 144h old]', (string) $this->previewRows($profile)[0]['quantity_source']);
    }

    public function test_staleness_ignores_an_older_licence_of_a_type_outside_the_set(): void
    {
        // Runs two Per License Type lines on a client that also holds an
        // Outside type synced 144h ago: a fresh-only set, and a set whose own
        // stalest member is 72h old.
        $client = $this->setClient();
        $fresh = $this->setType('Fresh A');
        $stale = $this->setType('Stale B');
        $outside = $this->setType('Outside C');
        $this->seats($client, $fresh, 8, null, '2026-12-20 10:00:00');
        $this->seats($client, $stale, 5, null, '2026-12-17 12:00:00');     // 72h
        $this->seats($client, $outside, 30, null, '2026-12-14 12:00:00');  // 144h, in no set

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$fresh->id]], 0);
        $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$fresh->id, $stale->id]], 1);
        $this->setLine($profile, ['quantity_type' => 'overage', 'included_per_base_unit' => 1, 'overage_divisor' => 1], ['usage' => [$fresh->id]], 2);

        $rows = $this->previewRows($profile);
        $this->assertSame('8 per license type (contract-scoped) as of 2027-01-01', $rows[0]['quantity_source']);
        $this->assertSame(
            '13 per license type set {Fresh A:8, Stale B:5} (contract-scoped) as of 2027-01-01 [STALE: license data is 72h old]',
            $rows[1]['quantity_source'],
        );
        $this->assertStringNotContainsString('STALE', (string) $rows[2]['quantity_source']);
    }

    public function test_reseller_staleness_ignores_an_older_licence_of_a_type_outside_the_set(): void
    {
        // Runs two Per Reseller License Type lines on a reseller whose child
        // also holds an Outside type synced 144h ago: a fresh-only set, and a
        // set whose own stalest member is 72h old.
        $parent = $this->setClient();
        $child = $this->setClient(['reseller_id' => $parent->id]);
        $fresh = $this->setType('Fresh A');
        $stale = $this->setType('Stale B');
        $outside = $this->setType('Outside C');
        $this->seats($child, $fresh, 3, null, '2026-12-20 10:00:00');
        $this->seats($child, $stale, 2, null, '2026-12-17 12:00:00');     // 72h
        $this->seats($child, $outside, 9, null, '2026-12-14 12:00:00');   // 144h, in no set

        $profile = $this->setProfile($this->setContract($parent));
        $this->setLine($profile, ['quantity_type' => 'per_reseller_license_type'], ['count' => [$fresh->id]], 0);
        $this->setLine($profile, ['quantity_type' => 'per_reseller_license_type'], ['count' => [$fresh->id, $stale->id]], 1);

        $rows = $this->previewRows($profile);
        $this->assertSame('3 per reseller license type (across 1 child clients) as of 2027-01-01', $rows[0]['quantity_source']);
        $this->assertSame(
            '5 per reseller license type set {Fresh A:3, Stale B:2} (across 1 child clients) as of 2027-01-01 [STALE: license data is 72h old]',
            $rows[1]['quantity_source'],
        );
    }

    // ── resolveQuantity keeps its int parameters ──

    public function test_resolve_quantity_still_takes_single_ids_and_takes_sets(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $billing = app(BillingService::class);

        $this->assertSame(8, $billing->resolveQuantity(QuantityType::PerLicenseType, $client, licenseTypeId: $a->id));
        $this->assertSame(13, $billing->resolveQuantity(QuantityType::PerLicenseType, $client, licenseTypeIds: [$a->id, $b->id]));
        $this->assertSame(0, $billing->resolveQuantity(QuantityType::PerLicenseType, $client, licenseTypeId: $a->id, licenseTypeIds: []));
    }

    public function test_deleting_a_line_removes_its_set_rows_and_a_type_in_a_set_cannot_be_deleted(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Type A');
        $b = $this->setType('Type B');
        $profile = $this->setProfile($this->setContract($client));
        $line = $this->setLine($profile, ['quantity_type' => 'per_license_type'], ['count' => [$a->id, $b->id]]);
        $this->assertSame(2, DB::table('recurring_invoice_profile_line_license_types')->count());

        try {
            DB::table('license_types')->where('id', $b->id)->delete();
            $this->fail('a licence type in a set must not be deletable (RESTRICT)');
        } catch (\Illuminate\Database\QueryException) {
            // expected
        }
        $this->assertSame([$a->id, $b->id], $line->fresh()->licenseTypeSet('count'));

        $profile->lines()->delete();
        $this->assertSame(0, DB::table('recurring_invoice_profile_line_license_types')->count(), 'CASCADE on the line');
    }

    public function test_the_read_tool_description_says_billing_counts_only_the_set_the_quantity_type_reads(): void
    {
        $description = \App\Support\McpToolRegistry::getRecurringProfileTool()['description'];

        $this->assertStringContainsString("are the stored sets; billing counts only the set(s) the line's quantity_type reads: license_type_ids for per_license_type and per_reseller_license_type, usage and base for overage, none for other types", $description);
        $this->assertStringNotContainsString('the full sets billing counts', $description);
    }

    public function test_an_unknown_role_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RecurringInvoiceProfileLine)->licenseTypeSet('seats');
    }
}
