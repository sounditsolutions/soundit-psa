<?php

namespace Tests\Feature\Billing;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\Invoice;
use App\Models\RecurringInvoiceProfile;
use App\Models\SignableDocument;
use App\Models\User;
use App\Services\BillingService;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An invoice run against the other writers of a profile, on two MariaDB
 * connections. SQLite compiles lockForUpdate() to nothing. A forked child takes
 * its first locks, says so, waits two seconds and goes on; the parent starts its
 * own call in between.
 *
 * Fixtures must be committed for the other connection to see them, so this
 * class truncates instead of wrapping a transaction, and only on mariadb.
 */
class InvoiceRunLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private RecurringInvoiceProfile $profile;

    /** @var resource */
    private $socket;

    protected function truncateDatabaseTables(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            return;
        }
        $this->truncateNativeTables();
        // Leave nothing committed behind for the tests that run after this one.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Two connections with FOR UPDATE; runs only on a mariadb connection.');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        Http::fake();
        Http::preventStrayRequests();
        $contract = Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example contract', 'type' => 'breakfix', 'status' => 'active',
            'billing_source' => 'psa', 'start_date' => '2026-01-01',
        ]));
        $this->profile = RecurringInvoiceProfile::create([
            'contract_id' => $contract->id, 'name' => 'Example profile', 'is_active' => true, 'billing_period' => 'monthly',
            'billing_day' => 1, 'payment_terms_days' => 30, 'next_run_date' => now()->addMonth()->toDateString(),
        ]);
        $this->profile->lines()->create($this->line('40.00'));
    }

    private function line(string $price): array
    {
        return ['description' => 'Example care', 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00', 'unit_price' => $price, 'is_taxable' => false, 'sort_order' => 0];
    }

    /** A signed agreement with a rate of 45.00 whose billing is not applied yet. */
    private function agreement(): SignableDocument
    {
        Storage::fake('local');
        config(['signing.enabled' => true]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
        $contract = $this->profile->contract;
        $contract->lines()->create($this->line('45.00') + ['version' => 1, 'source' => 'backfill', 'source_profile_line_id' => $this->profile->lines()->sole()->id]);
        $template = AgreementTemplate::create([
            'name' => 'Example template', 'contract_type' => 'breakfix', 'kind' => 'agreement', 'body' => '{{lines_table}}',
            'is_active' => true, 'requires_countersign' => false, 'signing_steps' => 1, 'apply_billing_on_sign' => false,
        ]);
        $service = app(SigningService::class);
        $agreement = $service->generate($contract, $template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $token = Str::random(48);
        $agreement->update(['status' => 'sent', 'sent_at' => now(), 'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);
        $service->sign($token, 'Alex Example', $agreement->pdf_sha256, '127.0.0.1', 'Example');
        // What send() records, without the mail; and the switch, which was off so that signing did not apply already.
        ContractActivity::create(['contract_id' => $contract->id, 'action' => BillingApplyOnSign::SENT, 'changes' => ['document_id' => $agreement->id, 'client_id' => $contract->client_id], 'created_at' => now()]);
        $template->update(['apply_billing_on_sign' => true]);

        return $agreement->refresh();
    }

    private function runInvoice(RecurringInvoiceProfile $profile): string
    {
        $result = app(BillingService::class)->generateInvoice($profile);

        return $result['reason'] ?? $result['status'];
    }

    /** Run $act in a child that pauses after its first select from $table; return once it has paused. */
    private function startChild(string $table, callable $act): int
    {
        // Neither process may use a connection the other also holds.
        DB::disconnect();
        [$this->socket, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($this->socket);
            $paused = false;
            DB::listen(function ($query) use ($childEnd, $table, &$paused): void {
                if (! $paused && str_starts_with($query->sql, "select * from `{$table}`")) {
                    $paused = true;
                    fwrite($childEnd, "holding\n");
                    usleep(2_000_000);
                }
            });
            try {
                $result = $act();
            } catch (\Throwable $error) {
                $result = 'threw: '.$error->getMessage();
            }
            fwrite($childEnd, str_replace("\n", ' ', $result)."\n");
            // SIGKILL, so no shutdown code touches what the child shares with the parent.
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($this->socket, 20);
        $this->assertSame("holding\n", fgets($this->socket), 'The child must hold its locks before the parent starts');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');

        return $pid;
    }

    private function childResult(int $pid): string
    {
        $result = trim((string) fgets($this->socket));
        fclose($this->socket);
        pcntl_waitpid($pid, $status);

        return $result;
    }

    /** @return array{0: string, 1: float} the result, or what was thrown, and the seconds it took */
    private function timed(callable $act): array
    {
        $started = microtime(true);
        try {
            $result = $act();
        } catch (\Throwable $error) {
            $result = 'threw: '.$error->getMessage();
        }

        return [$result, microtime(true) - $started];
    }

    /** The run starts while signed billing is being applied: it waits, then bills the signed rate. */
    public function test_a_run_waits_for_an_apply_and_bills_the_signed_rate_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $read = RecurringInvoiceProfile::with(['contract.client', 'lines'])->findOrFail($this->profile->id);
        $pid = $this->startChild('contracts', fn (): string => app(BillingApplyOnSign::class)->afterFinal($agreement, null));
        [$run, $waited] = $this->timed(fn (): string => $this->runInvoice($read));
        $apply = $this->childResult($pid);

        $this->assertSame(['apply' => 'applied', 'run' => 'created'], ['apply' => $apply, 'run' => $run]);
        $this->assertGreaterThan(1.0, $waited, 'The run must have waited for the apply');
        $this->assertSame('45.00', Invoice::sole()->lines()->sole()->unit_price);
    }

    /** Signed billing is applied while a run is pricing: it waits, then refuses, because a run has billed since the agreement was sent. */
    public function test_an_apply_waits_for_a_run_and_then_refuses_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $pid = $this->startChild('recurring_invoice_profile_lines', fn (): string => $this->runInvoice($this->profile->fresh()));
        [$apply, $waited] = $this->timed(fn (): string => app(BillingApplyOnSign::class)->afterFinal($agreement, null));
        $run = $this->childResult($pid);

        $this->assertSame(['run' => 'created', 'apply' => 'refused:invoiced_since_sent'], ['run' => $run, 'apply' => $apply]);
        $this->assertGreaterThan(1.0, $waited, 'The apply must have waited for the run');
        $this->assertSame('40.00', Invoice::sole()->lines()->sole()->unit_price);
        $this->assertSame('40.00', $this->profile->lines()->sole()->unit_price);
    }

    /** Two runs for one date: the second waits, makes no invoice and does not bill the next period. */
    public function test_two_runs_at_once_make_one_invoice_native_mariadb(): void
    {
        $date = $this->profile->next_run_date;
        $read = $this->profile->fresh();
        $pid = $this->startChild('recurring_invoice_profile_lines', fn (): string => $this->runInvoice($this->profile->fresh()));
        [$second, $waited] = $this->timed(fn (): string => $this->runInvoice($read));
        $first = $this->childResult($pid);

        $this->assertSame(['first' => 'created', 'second' => 'exists'], ['first' => $first, 'second' => $second]);
        $this->assertGreaterThan(1.0, $waited, 'The second run must have waited for the first');
        $this->assertSame($date->toDateString(), Invoice::sole()->invoice_date->toDateString());
        $this->assertSame($date->copy()->addMonth()->toDateString(), $this->profile->fresh()->next_run_date->toDateString());
    }

    /**
     * Staff save only a new rate while a run holds the profile and has not read the
     * lines. The save must wait at the profile. If it took the lines first, each
     * would wait for the other and the database would end one as a deadlock. The run
     * has then moved the run date, so the save is refused and stores nothing. A save
     * that waits for a change of only the profile's name goes on and stores its line.
     */
    public function test_a_staff_save_of_the_lines_waits_for_a_run_native_mariadb(): void
    {
        $form = [
            'name' => 'Example profile', 'is_active' => 1, 'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
            'next_run_date' => $this->profile->next_run_date->toDateString(), 'opened_next_run_date' => $this->profile->next_run_date->toDateString(),
            'lines' => [$this->line('48.00')],
        ];
        $user = User::factory()->create();
        $pid = $this->startChild('recurring_invoice_profiles', fn (): string => $this->runInvoice($this->profile));
        [$save, $waited] = $this->timed(fn (): string => (string) $this->actingAs($user)->patch(route('profiles.update', $this->profile), $form)->getStatusCode());
        $run = $this->childResult($pid);

        $this->assertSame(['run' => 'created', 'save' => '302'], ['run' => $run, 'save' => $save]);
        $this->assertGreaterThan(1.0, $waited, 'The save must have waited for the run');
        $this->assertSame('40.00', Invoice::sole()->lines()->sole()->unit_price, 'The run billed the lines it had locked');
        $this->assertSame('40.00', $this->profile->lines()->sole()->unit_price, 'The refused save stored no line');
        $this->assertSame($form['next_run_date'], Invoice::sole()->invoice_date->toDateString());
        $this->assertGreaterThan($form['next_run_date'], $this->profile->fresh()->next_run_date->toDateString(), 'The save did not put the run date back');
        $this->assertSame([true, false], [session()->has('warning'), session()->has('success')]);

        $date = $this->profile->fresh()->next_run_date->toDateString();
        $pid = $this->startChild('recurring_invoice_profiles', fn (): string => DB::transaction(function (): string {
            RecurringInvoiceProfile::query()->lockForUpdate()->findOrFail($this->profile->id)->update(['name' => 'Changed name']);

            return 'changed';
        }));
        [$save] = $this->timed(fn (): string => (string) $this->actingAs($user)->patch(route('profiles.update', $this->profile),
            ['next_run_date' => $date, 'opened_next_run_date' => $date] + $form)->getStatusCode());
        $this->assertSame(['other' => 'changed', 'save' => '302'], ['other' => $this->childResult($pid), 'save' => $save]);
        $this->assertSame('Example profile', $this->profile->fresh()->name, 'The second save read the profile after the other change');
        $this->assertSame(['48.00'], $this->profile->lines()->pluck('unit_price')->all(), 'The second save stored its line');
        $this->assertTrue(session()->has('success'));
    }
}
