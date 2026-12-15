<?php

namespace Tests\Feature\Billing;

use App\Enums\QuantityType;
use App\Models\Asset;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\LicenseTypeSetFixtures;
use Tests\TestCase;

/**
 * Note B3, in CI: the licence-type set backfill changes no bill.
 *
 * A book of profiles covering every quantity type, contract-scoped and
 * client-wide counts, vendor-held rows and reseller children is previewed
 * twice at one frozen instant: once with the set table EMPTY (every line on
 * the legacy-column fallback) and once after running the migration's own
 * backfill. The two must be identical row for row, quantity_source included.
 * The positive control then adds a second type to one Per License Type line's
 * set and the line's quantity must move by exactly that type's seat sum, so
 * the comparison is shown able to see a difference.
 *
 * The artisan harness (billing:preview-snapshot) runs the same comparison on
 * any database; it is exercised here too, end to end.
 */
class LicenseTypeSetEqualityTest extends TestCase
{
    use LicenseTypeSetFixtures;
    use RefreshDatabase;

    private const PIVOT = 'recurring_invoice_profile_line_license_types';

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

    /** @return array<string, mixed> handles the control needs */
    private function book(): array
    {
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $base = $this->setType('Base Seats');
        $usage = $this->setType('Usage GB');

        // Client-wide client, with a vendor-held row and a stale sync.
        $wide = $this->setClient();
        $this->seats($wide, $a, 8);
        $this->seats($wide, $a, 3, 'Suspended');
        $this->seats($wide, $b, 5, null, '2026-12-15 12:00:00');
        $this->seats($wide, $base, 2);
        $this->seats($wide, $base, 1, 'Pending');
        $this->seats($wide, $usage, 900);
        $wideProfile = $this->setProfile($this->setContract($wide));
        foreach ([
            ['quantity_type' => 'fixed', 'fixed_quantity' => 3],
            ['quantity_type' => 'per_user'],
            ['quantity_type' => 'per_workstation'],
            ['quantity_type' => 'per_server'],
            ['quantity_type' => 'per_workstation_and_server'],
            ['quantity_type' => 'per_license'],
            ['quantity_type' => 'per_license_type', 'license_type_id' => $a->id],
            ['quantity_type' => 'per_license_type', 'license_type_id' => $b->id, 'pricing_tiers' => [['up_to' => 2, 'unit_price' => 12.0], ['up_to' => null, 'unit_price' => 9.0]]],
            ['quantity_type' => 'per_license_type'],
            ['quantity_type' => 'overage', 'usage_license_type_id' => $usage->id, 'base_license_type_id' => $base->id, 'included_per_base_unit' => 100, 'overage_divisor' => 50],
            ['quantity_type' => 'overage', 'usage_license_type_id' => $usage->id, 'included_per_base_unit' => 100, 'overage_divisor' => 1],
            ['quantity_type' => 'per_backup_storage_gb'],
        ] as $i => $attrs) {
            $this->setLine($wideProfile, $attrs, null, $i);
        }
        Asset::factory()->count(2)->create(['client_id' => $wide->id, 'asset_type' => 'workstation', 'is_active' => true]);

        // Contract-scoped client: only assigned rows count.
        $scoped = $this->setClient();
        $s1 = $this->seats($scoped, $a, 6);
        $this->seats($scoped, $a, 40);
        $s2 = $this->seats($scoped, $base, 1, 'Suspended');
        $s3 = $this->seats($scoped, $usage, 300);
        $scopedContract = $this->setContract($scoped);
        $scopedContract->licenses()->attach([$s1->id, $s2->id, $s3->id]);
        $scopedProfile = $this->setProfile($scopedContract);
        $this->setLine($scopedProfile, ['quantity_type' => 'per_license_type', 'license_type_id' => $a->id], null, 0);
        $this->setLine($scopedProfile, ['quantity_type' => 'overage', 'usage_license_type_id' => $usage->id, 'base_license_type_id' => $base->id, 'included_per_base_unit' => 100, 'overage_divisor' => 10], null, 1);

        // Reseller with children.
        $parent = $this->setClient();
        $childOne = $this->setClient(['reseller_id' => $parent->id]);
        $childTwo = $this->setClient(['reseller_id' => $parent->id]);
        $this->seats($childOne, $a, 11);
        $this->seats($childOne, $a, 4, 'Suspended');
        $this->seats($childTwo, $b, 9, null, '2026-12-10 12:00:00');
        $resellerProfile = $this->setProfile($this->setContract($parent));
        $this->setLine($resellerProfile, ['quantity_type' => 'per_reseller_license_type', 'license_type_id' => $a->id], null, 0);
        $this->setLine($resellerProfile, ['quantity_type' => 'per_reseller_license_type', 'license_type_id' => $b->id], null, 1);

        return ['wideProfile' => $wideProfile, 'wideA' => 8, 'typeB' => $b, 'wideB' => 5];
    }

    /** @return array<int, array<string, mixed>> */
    private function previewAll(): array
    {
        $billing = app(BillingService::class);
        $out = [];
        foreach (RecurringInvoiceProfile::query()->orderBy('id')->get() as $profile) {
            $preview = $billing->previewInvoice($profile);
            $out[$profile->id] = [$preview['lines'], $preview['subtotal']];
        }

        return $out;
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_15_100000_create_recurring_invoice_profile_line_license_types_table.php');
        (new \ReflectionMethod($migration, 'backfill'))->invoke($migration);
    }

    public function test_fallback_and_backfilled_previews_are_identical_and_the_positive_control_moves_by_exactly_the_added_seats(): void
    {
        $handles = $this->book();

        // Coverage: a zero count would be a gap, not a pass.
        $types = RecurringInvoiceProfileLine::query()->pluck('quantity_type')->map(fn ($t) => $t->value)->countBy();
        foreach (QuantityType::cases() as $case) {
            $this->assertGreaterThan(0, $types[$case->value] ?? 0, "the book has no {$case->value} line");
        }

        $this->assertSame(0, DB::table(self::PIVOT)->count(), 'fallback run: the set table is empty');
        $fallback = $this->previewAll();

        $this->runBackfill();
        $this->assertSame(
            RecurringInvoiceProfileLine::whereNotNull('license_type_id')->count()
            + RecurringInvoiceProfileLine::whereNotNull('usage_license_type_id')->count()
            + RecurringInvoiceProfileLine::whereNotNull('base_license_type_id')->count(),
            DB::table(self::PIVOT)->count(),
            'one set row per non-null legacy column',
        );
        $this->runBackfill();
        $rowsAfterTwo = DB::table(self::PIVOT)->count();
        $this->runBackfill();
        $this->assertSame($rowsAfterTwo, DB::table(self::PIVOT)->count(), 'the backfill is idempotent');

        RecurringInvoiceProfile::query()->get()->each->unsetRelation('lines');
        $backfilled = $this->previewAll();

        $this->assertSame($fallback, $backfilled, 'the backfilled sets must bill exactly what the legacy columns billed');

        // Non-vacuous: the book really bills licence-counted quantities.
        $wideRows = $backfilled[$handles['wideProfile']->id][0];
        $this->assertSame(8, $wideRows[6]['quantity'], 'per_license_type A, held row excluded');

        // Positive control: add type B to the A line's set.
        $line = $handles['wideProfile']->lines()->where('sort_order', 6)->sole();
        $line->writeLicenseTypeSetRows(['count' => [$line->license_type_id, $handles['typeB']->id]]);
        $after = app(BillingService::class)->previewInvoice($handles['wideProfile']->fresh())['lines'][6];
        $this->assertSame($handles['wideA'] + $handles['wideB'], $after['quantity'], 'the quantity moves by exactly type B\'s seat sum');
        $this->assertNotSame($backfilled, $this->previewAll(), 'the comparison sees the control');
    }

    public function test_the_artisan_harness_compares_equal_runs_equal_and_runs_its_control(): void
    {
        $this->book();
        $dir = sys_get_temp_dir().'/billing-eq-'.uniqid();
        mkdir($dir);

        try {
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/a.json"]));
            $summary = json_decode((string) file_get_contents("{$dir}/a.json"), true)['summary'];
            $this->assertSame(['per_license_type' => 4, 'per_reseller_license_type' => 2, 'overage' => 3], $summary['lines_by_type']);
            $this->assertSame('0 rows', $summary['set_table']);

            $this->runBackfill();
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/b.json"]));
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/a.json", "{$dir}/b.json"]]));
            $this->assertStringContainsString('EQUAL', Artisan::output());

            // The compare can fail: one byte of one quantity_source.
            $tampered = json_decode((string) file_get_contents("{$dir}/b.json"), true);
            $tampered['profiles'][0]['lines'][6]['quantity_source'] .= ' ';
            file_put_contents("{$dir}/c.json", json_encode($tampered));
            $this->assertSame(1, Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/a.json", "{$dir}/c.json"]]));

            $pivotBefore = DB::table(self::PIVOT)->orderBy('id')->get()->toArray();
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'control', '--at' => '2026-12-20T12:00:00Z']));
            $this->assertStringContainsString('HIT', Artisan::output());
            $this->assertEquals($pivotBefore, DB::table(self::PIVOT)->orderBy('id')->get()->toArray(), 'the control rolls back');
        } finally {
            array_map('unlink', glob("{$dir}/*.json") ?: []);
            rmdir($dir);
        }
    }
}
