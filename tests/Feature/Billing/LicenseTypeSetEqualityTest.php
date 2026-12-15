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
            $equal = Artisan::output();
            $this->assertStringContainsString('EQUAL', $equal);
            $this->assertStringContainsString('every recorded field equal (description, quantity, unit price and amount to 2 decimals, quantity_source, and each subtotal to 2 decimals)', $equal);
            $this->assertStringNotContainsString('byte-identical', $equal);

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

    /**
     * Runs the control at the test instant and returns its exit code, its
     * output and the result line it printed (null when it printed none).
     *
     * @return array{0: int, 1: string, 2: array<string, mixed>|null}
     */
    private function runTheControl(): array
    {
        $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'control', '--at' => '2026-12-20T12:00:00Z']);
        $output = Artisan::output();
        $result = null;
        foreach (preg_split('/\R/', $output) as $line) {
            if (str_starts_with($line, '{')) {
                $result = json_decode($line, true);
            }
        }

        return [$exit, $output, $result];
    }

    public function test_the_control_counts_a_held_seat_of_the_added_type_as_not_billed(): void
    {
        // Runs the control on one client-wide Per License Type line {Seat A};
        // the added type Seat B has 5 seats and 3 more vendor-held.
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $this->seats($client, $b, 3, 'Suspended');
        $this->setLine($this->setProfile($this->setContract($client)), ['quantity_type' => 'per_license_type'], ['count' => [$a->id]]);

        [$exit, $output, $result] = $this->runTheControl();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('HIT', $output);
        $this->assertSame($b->id, $result['added_type']);
        $this->assertSame('client', $result['scope']);
        $this->assertSame(5, $result['expected_seats']);
        $this->assertSame(5, $result['moved_by']);
    }

    public function test_the_control_counts_only_the_contracts_assigned_seats_of_the_added_type(): void
    {
        // Runs the control on a Per License Type line {Seat A} whose contract
        // has licence assignments: Seat B has 3 assigned seats and 40 more on
        // the client that are not assigned.
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $a1 = $this->seats($client, $a, 6);
        $b1 = $this->seats($client, $b, 3);
        $this->seats($client, $b, 40);
        $contract = $this->setContract($client);
        $contract->licenses()->attach([$a1->id, $b1->id]);
        $this->setLine($this->setProfile($contract), ['quantity_type' => 'per_license_type'], ['count' => [$a->id]]);

        [$exit, $output, $result] = $this->runTheControl();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('HIT', $output);
        $this->assertSame($b->id, $result['added_type']);
        $this->assertSame('contract', $result['scope']);
        $this->assertSame(3, $result['expected_seats']);
        $this->assertSame(3, $result['moved_by']);
    }

    public function test_the_control_reports_miss_and_exits_1_when_the_preview_does_not_move_by_the_added_seats(): void
    {
        // Runs the control with a BillingService whose preview counts only the
        // first member of each line's set, so adding Seat B (5 seats) moves
        // the line by 0.
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $this->setLine($this->setProfile($this->setContract($client)), ['quantity_type' => 'per_license_type'], ['count' => [$a->id]]);
        $this->app->instance(BillingService::class, new class extends BillingService
        {
            public function previewInvoice(RecurringInvoiceProfile $profile): array
            {
                $profile->loadMissing('lines.licenseTypeSetRows');
                foreach ($profile->lines as $line) {
                    $line->setRelation('licenseTypeSetRows', $line->licenseTypeSetRows->take(1)->values());
                }

                return parent::previewInvoice($profile);
            }
        });

        [$exit, $output, $result] = $this->runTheControl();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('MISS', $output);
        $this->assertStringNotContainsString('HIT', $output);
        $this->assertSame(5, $result['expected_seats']);
        $this->assertSame(0, $result['moved_by']);
    }

    public function test_the_control_reports_gap_and_exits_2_when_no_other_type_has_seats(): void
    {
        // Runs the control on a Per License Type line {Seat A} where Seat B
        // exists but holds no billable seat in the line's scope.
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 4, 'Pending');
        $this->setLine($this->setProfile($this->setContract($client)), ['quantity_type' => 'per_license_type'], ['count' => [$a->id]]);

        [$exit, $output, $result] = $this->runTheControl();

        $this->assertSame(2, $exit, $output);
        $this->assertStringContainsString('GAP', $output);
        $this->assertStringNotContainsString('HIT', $output);
        $this->assertNull($result);
    }

    public function test_compare_exits_2_on_an_error_entry_alone_on_the_summary_error_count_alone_and_on_zero_rows(): void
    {
        // Runs compare on a clean snapshot edited three ways, each file
        // compared with itself: one profile replaced by an error entry with
        // the summary count left at 0; the summary count set to 1 with every
        // profile still priced; zero preview rows.
        $this->book();
        $dir = sys_get_temp_dir().'/billing-eq-'.uniqid();
        mkdir($dir);

        try {
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/ok.json"]));
            $ok = json_decode((string) file_get_contents("{$dir}/ok.json"), true);
            $this->assertSame(0, $ok['summary']['profile_errors']);

            $entryOnly = $ok;
            $entryOnly['profiles'][0] = ['profile_id' => $ok['profiles'][0]['profile_id'], 'error' => 'RuntimeException: synthetic'];
            file_put_contents("{$dir}/entry.json", json_encode($entryOnly));

            $countOnly = $ok;
            $countOnly['summary']['profile_errors'] = 1;
            file_put_contents("{$dir}/count.json", json_encode($countOnly));

            $zero = $ok;
            $zero['summary']['preview_rows'] = 0;
            file_put_contents("{$dir}/zero.json", json_encode($zero));

            foreach (['entry' => 'snapshot A has 1 profile error(s)', 'count' => 'snapshot A has 1 profile error(s)', 'zero' => 'snapshot A has zero preview rows'] as $name => $says) {
                $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/{$name}.json", "{$dir}/{$name}.json"]]);
                $output = Artisan::output();
                $this->assertSame(2, $exit, "{$name}: {$output}");
                $this->assertStringContainsString('GAP, not compared', $output);
                $this->assertStringContainsString($says, $output);
                $this->assertStringNotContainsString('EQUAL', $output);
            }
        } finally {
            array_map('unlink', glob("{$dir}/*.json") ?: []);
            rmdir($dir);
        }
    }

    public function test_compare_reports_a_gap_naming_snapshot_b_when_only_b_has_an_error_entry(): void
    {
        // Runs compare on a clean snapshot A and a copy B whose first profile
        // is replaced by an error entry, summary count left at 0.
        $this->book();
        $dir = sys_get_temp_dir().'/billing-eq-'.uniqid();
        mkdir($dir);

        try {
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/a.json"]));
            $b = json_decode((string) file_get_contents("{$dir}/a.json"), true);
            $this->assertSame(0, $b['summary']['profile_errors']);
            $b['profiles'][0] = ['profile_id' => $b['profiles'][0]['profile_id'], 'error' => 'RuntimeException: synthetic'];
            file_put_contents("{$dir}/b.json", json_encode($b));

            $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/a.json", "{$dir}/b.json"]]);
            $output = Artisan::output();

            $this->assertSame(2, $exit, $output);
            $this->assertStringContainsString('GAP, not compared', $output);
            $this->assertStringContainsString('snapshot B has 1 profile error(s)', $output);
            $this->assertStringNotContainsString('snapshot A has', $output);
            $this->assertStringNotContainsString('EQUAL', $output);
            $this->assertStringNotContainsString('DIFFERENT', $output);
        } finally {
            array_map('unlink', glob("{$dir}/*.json") ?: []);
            rmdir($dir);
        }
    }

    /** Row counts and max ids of the set table and the line table. @return array<string, int> */
    private function writableCounts(): array
    {
        return [
            'set_rows' => DB::table(self::PIVOT)->count(),
            'lines' => DB::table('recurring_invoice_profile_lines')->count(),
            'set_rows_max_id' => (int) DB::table(self::PIVOT)->max('id'),
            'lines_max_id' => (int) DB::table('recurring_invoice_profile_lines')->max('id'),
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['snapshot' => ['snapshot'], 'compare' => ['compare'], 'control' => ['control']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function test_every_mode_refuses_in_production_and_writes_nothing(string $mode): void
    {
        $this->book();
        $this->runBackfill();
        $dir = sys_get_temp_dir().'/billing-eq-prod-'.uniqid();
        mkdir($dir);
        // Two valid snapshots exist, so compare would otherwise answer EQUAL.
        Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/a.json"]);
        copy("{$dir}/a.json", "{$dir}/b.json");
        $before = $this->writableCounts();
        $pivot = DB::table(self::PIVOT)->orderBy('id')->get()->toArray();
        $args = match ($mode) {
            'snapshot' => ['--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/out.json"],
            'compare' => ['files' => ["{$dir}/a.json", "{$dir}/b.json"]],
            'control' => ['--at' => '2026-12-20T12:00:00Z'],
        };

        $env = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->assertTrue(app()->environment('production'));
            $exit = Artisan::call('billing:preview-snapshot', ['mode' => $mode] + $args);
            $output = Artisan::output();
        } finally {
            $this->app['env'] = $env;
            $outWritten = file_exists("{$dir}/out.json");
            array_map('unlink', glob("{$dir}/*.json") ?: []);
        }
        $this->assertFalse($outWritten, 'no --out file in production');

        $this->assertNotSame(0, $exit, "{$mode} must exit non-zero in production");
        $this->assertStringContainsString('Refused: billing:preview-snapshot never runs in production', $output);
        $this->assertStringNotContainsString('EQUAL', $output);
        $this->assertStringNotContainsString('HIT', $output);
        $this->assertSame($before, $this->writableCounts(), 'no rows written');
        $this->assertEquals($pivot, DB::table(self::PIVOT)->orderBy('id')->get()->toArray(), 'set rows untouched');
        rmdir($dir);
    }

    public function test_snapshot_and_compare_leave_the_set_table_and_the_line_table_unchanged(): void
    {
        // Checks two tables only: the licence-type set table and
        // recurring_invoice_profile_lines (counts, max ids and full contents)
        // before and after two snapshots and a compare. No other table is
        // compared.
        $this->book();
        $this->runBackfill();
        $dir = sys_get_temp_dir().'/billing-eq-'.uniqid();
        mkdir($dir);
        $before = $this->writableCounts();
        $pivot = DB::table(self::PIVOT)->orderBy('id')->get()->toArray();
        $lines = DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->toArray();

        try {
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/a.json"]));
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/b.json"]));
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/a.json", "{$dir}/b.json"]]));
        } finally {
            array_map('unlink', glob("{$dir}/*.json") ?: []);
            rmdir($dir);
        }

        $this->assertGreaterThan(0, $before['set_rows'], 'non-vacuous: there are set rows to disturb');
        $this->assertSame($before, $this->writableCounts());
        $this->assertEquals($pivot, DB::table(self::PIVOT)->orderBy('id')->get()->toArray());
        $this->assertEquals($lines, DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->toArray());
    }

    public function test_snapshot_exits_non_zero_and_prints_the_count_when_a_profile_errors(): void
    {
        $handles = $this->book();
        // A profile whose contract is soft-deleted cannot be previewed.
        $handles['wideProfile']->contract->delete();
        $out = sys_get_temp_dir().'/billing-eq-'.uniqid().'.json';

        try {
            $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => $out]);
            $output = Artisan::output();
            $summary = json_decode((string) file_get_contents($out), true)['summary'];
        } finally {
            @unlink($out);
        }

        $this->assertSame(1, $summary['profile_errors'], 'exactly the one profile errored');
        $this->assertSame(1, $exit, 'an errored profile is a failed snapshot');
        $this->assertStringContainsString('FAILED: 1 profile(s) errored', $output);
    }

    public function test_compare_never_reports_equal_over_profile_errors_or_zero_rows(): void
    {
        $handles = $this->book();
        $dir = sys_get_temp_dir().'/billing-eq-'.uniqid();
        mkdir($dir);

        try {
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/ok.json"]));
            $ok = json_decode((string) file_get_contents("{$dir}/ok.json"), true);

            // Errors in both runs, identical: once compared as EQUAL.
            $handles['wideProfile']->contract->delete();
            Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/e1.json"]);
            Artisan::call('billing:preview-snapshot', ['mode' => 'snapshot', '--at' => '2026-12-20T12:00:00Z', '--out' => "{$dir}/e2.json"]);
            $this->assertSame(file_get_contents("{$dir}/e1.json"), file_get_contents("{$dir}/e2.json"), 'the two errored runs are byte-identical');

            $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/e1.json", "{$dir}/e2.json"]]);
            $output = Artisan::output();
            $this->assertNotSame(0, $exit, 'errors in both files');
            $this->assertStringNotContainsString('EQUAL', $output);
            $this->assertStringContainsString('snapshot A has 1 profile error(s)', $output);

            // An error in one file only.
            $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/ok.json", "{$dir}/e1.json"]]);
            $this->assertNotSame(0, $exit);
            $this->assertStringNotContainsString('EQUAL', Artisan::output());

            // Zero preview rows in both files, no errors.
            $empty = $ok;
            $empty['summary']['preview_rows'] = 0;
            $empty['profiles'] = array_map(fn ($p) => ['profile_id' => $p['profile_id'], 'subtotal' => '0.00', 'lines' => []], $ok['profiles']);
            file_put_contents("{$dir}/z.json", json_encode($empty));
            $exit = Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/z.json", "{$dir}/z.json"]]);
            $output = Artisan::output();
            $this->assertNotSame(0, $exit, 'zero preview rows');
            $this->assertStringNotContainsString('EQUAL', $output);
            $this->assertStringContainsString('zero preview rows', $output);

            // Control: the clean file still compares EQUAL with itself.
            $this->assertSame(0, Artisan::call('billing:preview-snapshot', ['mode' => 'compare', 'files' => ["{$dir}/ok.json", "{$dir}/ok.json"]]));
            $this->assertStringContainsString('EQUAL', Artisan::output());
        } finally {
            array_map('unlink', glob("{$dir}/*.json") ?: []);
            rmdir($dir);
        }
    }
}
