<?php

namespace Tests\Feature\Billing;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfile;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A profile page keeps the run date it was opened with. Saved after an invoice run,
 * it would put that date back, and later runs would skip on the invoice that exists.
 */
class ProfileStaleRunDateTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = 'This profile was billed or changed after you opened this page. Nothing was saved. Reload the page and make the change again.';

    private const NOT_SENT = 'This page did not send the run date it was opened with. Nothing was saved. Reload the page and make the change again.';

    private RecurringInvoiceProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-03 12:00:00');
        $contract = Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract', 'type' => 'managed', 'status' => 'active',
            'billing_source' => 'psa', 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30, 'start_date' => '2026-01-01',
        ]);
        $this->profile = RecurringInvoiceProfile::create([
            'contract_id' => $contract->id, 'name' => 'Example profile', 'is_active' => true,
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30, 'next_run_date' => '2026-08-01',
        ]);
        $line = ['description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => 2, 'unit_price' => '40.00', 'is_taxable' => false, 'sort_order' => 0];
        $source = $this->profile->lines()->create($line);
        // A save that replaces the profile's lines clears this link.
        $contract->lines()->create($line + ['version' => 1, 'source' => 'backfill', 'source_profile_line_id' => $source->id]);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Opens the page and returns the two dates its form would post. */
    private function open(): array
    {
        $html = $this->get(route('profiles.show', $this->profile))->assertOk()->getContent();
        $dates = [];
        foreach (['next_run_date', 'opened_next_run_date'] as $name) {
            if (preg_match('/<input[^>]*\sname="'.$name.'"[^>]*\svalue="([^"]*)"/', $html, $found)) {
                $dates[$name] = $found[1];
            }
        }

        return $dates;
    }

    private function form(array $fields): array
    {
        return $fields + [
            'name' => 'Renamed profile', 'is_active' => 1, 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 10,
            'lines' => [['description' => 'New care', 'quantity_type' => 'fixed', 'fixed_quantity' => 3, 'unit_price' => '41.00']],
        ];
    }

    private function save(array $fields)
    {
        return $this->from(route('profiles.show', $this->profile))->patch(route('profiles.update', $this->profile), $this->form($fields))
            ->assertRedirect(route('profiles.show', $this->profile));
    }

    private function runBilling(): array
    {
        return array_column(app(BillingService::class)->generateInvoicesForDueProfiles(), 'status');
    }

    /** The rows of the profile, its lines, their licence types and the contract lines that point at them. */
    private function stored(): array
    {
        return array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(),
            ['recurring_invoice_profiles', 'recurring_invoice_profile_lines', 'recurring_invoice_profile_line_license_types', 'contract_lines']);
    }

    public function test_a_page_opened_before_a_run_saves_nothing_and_the_profile_keeps_billing(): void
    {
        $page = $this->open();
        $this->assertSame(['created'], $this->runBilling());
        $stored = $this->stored();

        $response = $this->save($page);

        $this->assertSame('2026-09-01', $this->profile->fresh()->next_run_date->toDateString());
        $response->assertSessionHas('warning', self::REFUSED)->assertSessionMissing('success')->assertSessionMissing('_old_input');
        $this->assertEquals($stored, $this->stored());

        Carbon::setTestNow('2026-09-02 12:00:00');
        $this->assertSame(['created'], $this->runBilling());
        $this->assertSame(2, Invoice::count());
    }

    public function test_the_page_after_a_refusal_has_the_stored_date_and_can_be_saved(): void
    {
        $page = $this->open();
        $this->runBilling();
        $this->save($page);

        $this->get(route('profiles.show', $this->profile))->assertSee(self::REFUSED);
        $page = $this->open();

        $this->assertSame(['next_run_date' => '2026-09-01', 'opened_next_run_date' => '2026-09-01'], $page);
        $this->save($page)->assertSessionHas('success');
        $this->assertSame('41.00', $this->profile->lines()->sole()->unit_price);
    }

    public function test_a_date_typed_on_an_old_page_is_refused_too(): void
    {
        $page = $this->open();
        $this->runBilling();

        $this->save(['next_run_date' => '2026-12-01'] + $page)->assertSessionHas('warning', self::REFUSED);

        $this->assertSame('2026-09-01', $this->profile->fresh()->next_run_date->toDateString());
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function freshSaves(): array
    {
        return ['date left alone' => [null, '2026-09-01'], 'later date' => ['2026-12-01', '2026-12-01'], 'earlier date' => ['2026-08-15', '2026-08-15']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('freshSaves')]
    public function test_a_page_opened_after_the_run_saves_as_before(?string $typed, string $expected): void
    {
        $this->runBilling();
        $page = $this->open();

        $this->save(array_filter(['next_run_date' => $typed]) + $page)->assertSessionHas('success', 'Profile updated.')->assertSessionMissing('warning');

        $profile = $this->profile->fresh();
        $this->assertSame([$expected, 'Renamed profile', 10], [$profile->next_run_date->toDateString(), $profile->name, $profile->payment_terms_days]);
        $this->assertSame(['New care', '41.00'], [$profile->lines()->sole()->description, $profile->lines()->sole()->unit_price]);
    }

    public function test_a_run_between_the_page_read_and_the_lock_is_seen(): void
    {
        $page = $this->open();
        $stored = null;
        $billed = false;
        // The route has read the profile by now; the save has not locked it yet.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$billed, &$stored): void {
            if (! $billed) {
                $billed = true;
                DB::table('recurring_invoice_profiles')->where('id', $this->profile->id)->update(['next_run_date' => '2026-09-01']);
                $stored = $this->stored();
            }
        });

        $this->save($page)->assertSessionHas('warning', self::REFUSED);

        $this->assertTrue($billed);
        $this->assertEquals($stored, $this->stored());
    }

    /** @return array<string, array{0: string}> */
    public static function datesStaffSet(): array
    {
        return ['earlier month' => ['2026-07-15'], 'later in the same month' => ['2026-08-20']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('datesStaffSet')]
    public function test_a_page_opened_before_staff_moved_the_date_is_refused(string $moved): void
    {
        $page = $this->open();
        $this->save(['next_run_date' => $moved] + $page)->assertSessionHas('success');
        $stored = $this->stored();

        $this->save($page)->assertSessionHas('warning', self::REFUSED)->assertSessionMissing('success');

        $this->assertSame($moved, $this->profile->fresh()->next_run_date->toDateString());
        $this->assertEquals($stored, $this->stored());
    }

    public function test_the_browser_is_asked_not_to_restore_either_date(): void
    {
        $html = $this->get(route('profiles.show', $this->profile))->assertOk()->getContent();

        foreach (['next_run_date', 'opened_next_run_date'] as $name) {
            $this->assertSame(1, preg_match('/<input[^>]*\sname="'.$name.'"[^>]*>/', $html, $input), $name);
            $this->assertStringContainsString(' autocomplete="off"', $input[0], $name);
        }
    }

    public function test_a_page_that_failed_another_check_keeps_the_date_it_was_opened_with(): void
    {
        $page = $this->open();
        $this->runBilling();
        $this->save(['name' => ''] + $page)->assertSessionHasErrors('name');

        $again = $this->open();

        $this->assertSame('2026-08-01', $again['opened_next_run_date']);
        $this->save($again)->assertSessionHas('warning', self::REFUSED);
    }

    public function test_a_save_that_does_not_say_which_date_it_was_opened_with_is_refused(): void
    {
        $stored = $this->stored();

        foreach ([[], ['opened_next_run_date' => ''], ['opened_next_run_date' => 'not a date']] as $sent) {
            $this->save($sent + ['next_run_date' => '2026-08-01'])->assertSessionHasErrors(['opened_next_run_date' => self::NOT_SENT]);
        }
        $this->get(route('profiles.show', $this->profile))->assertSee(self::NOT_SENT);

        $this->assertEquals($stored, $this->stored());
    }

    public function test_a_page_that_never_had_the_opened_date_is_refused_until_it_is_reloaded(): void
    {
        $page = $this->open();
        $this->runBilling();
        unset($page['opened_next_run_date']);
        $this->save($page)->assertSessionHasErrors(['opened_next_run_date' => self::NOT_SENT]);

        $again = $this->open();

        $this->assertSame(['next_run_date' => '2026-08-01', 'opened_next_run_date' => ''], $again);
        $this->save($again)->assertSessionHasErrors(['opened_next_run_date' => self::NOT_SENT]);
        $this->assertSame('2026-09-01', $this->profile->fresh()->next_run_date->toDateString());

        $this->open();
        $this->assertSame(['next_run_date' => '2026-09-01', 'opened_next_run_date' => '2026-09-01'], $this->open());
    }
}
