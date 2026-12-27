<?php

namespace Tests\Feature\Billing;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfile;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * An invoice run prices the profile as it is stored when the run holds its locks,
 * not as the caller read it. SQLite has no row locks, so most of these tests
 * hand the run a profile that was read before a change. InvoiceRunLockNativeTest runs four races
 * on two MariaDB connections: a run and an apply in both orders, two runs, and a
 * staff save during a run.
 */
class InvoiceRunLockTest extends TestCase
{
    use RefreshDatabase;

    private RecurringInvoiceProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-03 12:00:00');
        $this->profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract()->id, 'name' => 'Example profile', 'is_active' => true,
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30, 'next_run_date' => '2026-08-01',
        ]);
        $this->profile->lines()->create($this->line('40.00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contract(): Contract
    {
        return Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract', 'type' => 'managed', 'status' => 'active',
            'billing_source' => 'psa', 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30, 'start_date' => '2026-01-01',
        ]);
    }

    private function line(string $price): array
    {
        return ['description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => 2, 'unit_price' => $price, 'is_taxable' => false, 'sort_order' => 0];
    }

    /** The profile as a caller holds it, with everything a run needs already loaded. */
    private function read(): RecurringInvoiceProfile
    {
        return RecurringInvoiceProfile::with(['contract.client', 'lines.sku.backupStorageTiers', 'lines.licenseTypeSetRows'])->findOrFail($this->profile->id);
    }

    private function runFor(RecurringInvoiceProfile $profile): array
    {
        return app(BillingService::class)->generateInvoice($profile);
    }

    public function test_the_run_prices_the_stored_lines_and_not_the_ones_the_caller_read(): void
    {
        $read = $this->read();
        DB::table('recurring_invoice_profile_lines')->where('profile_id', $this->profile->id)->update(['unit_price' => '45.00']);
        $this->profile->lines()->create(['description' => 'Added', 'sort_order' => 1] + $this->line('3.00'));

        $invoice = $this->runFor($read)['invoice'];

        $this->assertSame([['Example care', '45.00'], ['Added', '3.00']], $invoice->lines()->orderBy('sort_order')->get()->map(fn ($l) => [$l->description, $l->unit_price])->all());
        $this->assertSame('96.00', $invoice->fresh()->total);
    }

    public function test_the_run_uses_the_stored_payment_terms(): void
    {
        $read = $this->read();
        DB::table('recurring_invoice_profiles')->where('id', $this->profile->id)->update(['payment_terms_days' => 10]);

        $this->assertSame('2026-08-11', $this->runFor($read)['invoice']->due_date->toDateString());
    }

    public function test_a_second_run_from_the_same_read_makes_no_second_invoice(): void
    {
        [$first, $second] = [$this->read(), $this->read()];

        $this->assertSame('created', $this->runFor($first)['status']);
        $this->assertSame(['status' => 'skipped', 'invoice' => null, 'reason' => 'exists'], $this->runFor($second));
        $this->assertSame('2026-08-01', Invoice::sole()->invoice_date->toDateString());
        $this->assertSame('2026-09-01', $this->profile->fresh()->next_run_date->toDateString());
    }

    /** @return array<string, array{0: \Closure(self): array<string, mixed>}> */
    public static function changes(): array
    {
        return [
            'moved to a later date' => [fn (self $test): array => ['next_run_date' => '2026-10-01']],
            'moved to an earlier date' => [fn (self $test): array => ['next_run_date' => '2026-07-01']],
            'switched off' => [fn (self $test): array => ['is_active' => false]],
            'moved to another contract' => [fn (self $test): array => ['contract_id' => $test->contract()->id]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_profile_that_changed_since_it_was_read_is_skipped_and_left_alone(\Closure $change): void
    {
        $read = $this->read();
        $this->profile->update($change($this));
        $stored = DB::table('recurring_invoice_profiles')->find($this->profile->id);
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = [$event->level, $event->message, $event->context];
        });

        $this->assertSame(['status' => 'skipped', 'invoice' => null, 'reason' => 'profile_changed'], $this->runFor($read));
        $this->assertSame(0, Invoice::withTrashed()->count());
        $this->assertEquals($stored, DB::table('recurring_invoice_profiles')->find($this->profile->id));
        $this->assertSame([['warning', '[Billing] Skipped profile {id}: its date, contract or active flag is not the one this run was given', ['id' => $this->profile->id]]], $logged);
    }

    public function test_a_second_run_after_one_with_nothing_to_bill_does_not_bill_the_next_period(): void
    {
        $this->profile->update(['skip_zero_invoices' => true]);
        $this->profile->lines()->update(['fixed_quantity' => 0]);
        [$first, $second] = [$this->read(), $this->read()];

        $this->assertSame('nothing_to_bill', $this->runFor($first)['reason']);
        $this->profile->lines()->update(['fixed_quantity' => 2]);

        $this->assertSame(['status' => 'skipped', 'invoice' => null, 'reason' => 'profile_changed'], $this->runFor($second));
        $this->assertSame(0, Invoice::withTrashed()->count());
        $this->assertSame('2026-09-01', $this->profile->fresh()->next_run_date->toDateString());
    }

    public function test_a_profile_that_was_already_inactive_still_bills_when_a_caller_asks(): void
    {
        $this->profile->update(['is_active' => false]);

        $this->assertSame('created', $this->runFor($this->read())['status']);
    }

    public function test_the_contract_the_profile_and_the_lines_are_the_first_reads_locked_and_in_that_order(): void
    {
        // Nothing loaded: a relation loaded before the locks would then be read here.
        $read = RecurringInvoiceProfile::findOrFail($this->profile->id);
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        // SQLite omits FOR UPDATE; record the lock flag the query carried at compile time.
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public array $reads = [];

            public function compileSelect(Builder $query)
            {
                $this->reads[] = [$query->from, $query->lock, $query->getConnection()->transactionLevel()];

                return parent::compileSelect($query);
            }
        };
        $inside = $connection->transactionLevel() + 1;
        $connection->setQueryGrammar($grammar);
        try {
            $this->assertSame('created', $this->runFor($read)['status']);
        } finally {
            $connection->setQueryGrammar($original);
        }

        $this->assertSame([
            ['contracts', true, $inside],
            ['recurring_invoice_profiles', true, $inside],
            ['recurring_invoice_profile_lines', true, $inside],
        ], array_slice($grammar->reads, 0, 3));
    }

    public function test_staff_are_told_when_the_profile_changed_as_they_pressed_generate(): void
    {
        $this->app->instance(BillingService::class, new class extends BillingService
        {
            public function generateInvoice(RecurringInvoiceProfile $profile): array
            {
                DB::table('recurring_invoice_profiles')->where('id', $profile->id)->update(['is_active' => false]);

                return parent::generateInvoice($profile);
            }
        });

        $this->actingAs(User::factory()->create())->post(route('profiles.generate', $this->profile))
            ->assertRedirect(route('profiles.show', $this->profile))
            ->assertSessionHas('warning', "Skipped: The profile's run date, contract or active setting changed after this run was started. No invoice was made. Check the profile, then generate again if it is still due.");
    }

    public function test_the_command_names_a_changed_profile(): void
    {
        $this->app->instance(BillingService::class, new class extends BillingService
        {
            public function generateInvoice(RecurringInvoiceProfile $profile): array
            {
                DB::table('recurring_invoice_profiles')->where('id', $profile->id)->update(['is_active' => false]);

                return parent::generateInvoice($profile);
            }
        });

        $this->artisan('billing:generate')->expectsOutputToContain('Skipped (profile changed)')->assertSuccessful();
        $this->assertSame(0, Invoice::count());
    }
}
