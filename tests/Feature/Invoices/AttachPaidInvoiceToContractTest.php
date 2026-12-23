<?php

namespace Tests\Feature\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\PrepayTransactionSource;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\PrepayTransaction;
use App\Services\PrepayService;
use App\Services\ProfitabilityService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** invoices:attach-contract. All data is synthetic. */
class AttachPaidInvoiceToContractTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_NAME = 'Synthetic Attach Client';

    private const TABLES = [
        'invoices', 'invoice_lines', 'contracts', 'prepay_transactions',
        'contract_activities', 'invoice_status_change_logs',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Carbon::setTestNow('2026-06-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Fixtures ──

    private function contract(array $overrides = []): Contract
    {
        return Contract::create(array_merge([
            'client_id' => $overrides['client_id'] ?? Client::factory()->create(['name' => self::CLIENT_NAME])->id,
            'name' => 'Synthetic block of hours', 'type' => 'managed',
            'status' => 'active', 'start_date' => '2026-01-01',
            'prepay_as_amount' => false, 'prepay_total' => 5, 'prepay_used' => 1,
            'prepay_balance' => 4, 'prepay_expiry_months' => 12,
        ], $overrides));
    }

    /** A paid invoice on no contract: a 90-minute line, a 60-minute line and a line with no hours. */
    private function invoice(Contract $contract, array $overrides = [], array $minutes = [90, 60, null]): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'client_id' => $contract->client_id, 'contract_id' => null,
            'invoice_number' => 'SYN-ATTACH-1', 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-10',
            'status' => InvoiceStatus::Paid, 'subtotal' => 300, 'tax' => 30, 'total' => 330,
            'total_cost' => 120, 'margin' => 180, 'notes' => 'synthetic note',
        ], $overrides));
        foreach ($minutes as $i => $value) {
            $invoice->lines()->create([
                'description' => "Synthetic line {$i}", 'quantity' => 1, 'unit_price' => 100, 'unit_cost' => 40,
                'amount' => 100, 'cost_amount' => 40, 'prepaid_time_minutes' => $value, 'sort_order' => $i,
            ]);
        }
        DB::table('invoices')->where('id', $invoice->id)->update(['updated_at' => '2026-03-11 08:00:00']);

        return $invoice->fresh();
    }

    /** @return array{0: Invoice, 1: Contract} ids of the two differ, so a swapped id cannot pass */
    private function pair(array $contractOverrides = [], array $invoiceOverrides = [], array $minutes = [90, 60, null]): array
    {
        $filler = $this->contract(['name' => 'Synthetic filler']);
        $contract = $this->contract(array_merge(['client_id' => $filler->client_id], $contractOverrides));
        $invoice = $this->invoice($contract, $invoiceOverrides, $minutes);
        $this->assertNotSame($invoice->id, $contract->id);

        return [$invoice, $contract];
    }

    /** Every column of every row a run could touch. */
    private function snapshot(): array
    {
        $all = [];
        foreach (self::TABLES as $table) {
            $all[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $all;
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function attach(int|string $invoice, int|string $contract, array $options = []): array
    {
        $exit = Artisan::call('invoices:attach-contract', ['invoice' => $invoice, 'contract' => $contract] + $options);
        $output = Artisan::output();
        $this->assertStringNotContainsString(self::CLIENT_NAME, $output);

        return [$exit, $output];
    }

    /** The run is refused with $message in all four modes and no row changes. */
    private function assertRefused(string $message, int|string $invoice, int|string $contract, ?array $modes = null): void
    {
        $before = $this->snapshot();
        foreach ($modes ?? [[], ['--deposit' => true], ['--write' => true], ['--write' => true, '--deposit' => true]] as $options) {
            [$exit, $output] = $this->attach($invoice, $contract, $options);
            $label = json_encode($options);
            $this->assertSame(1, $exit, "Exit code for {$label}");
            $this->assertStringContainsString('Refused: '.$message, $output, "Message for {$label}");
            $this->assertStringContainsString('Nothing was written.', $output);
            $this->assertSame($before, $this->snapshot(), "Rows changed for {$label}");
        }
    }

    // ── Refusals ──

    public static function badIds(): array
    {
        return [['12abc', '1'], ['1', '1 or 1'], ['0', '1'], ['-1', '1'], ['1', '1.5']];
    }

    #[DataProvider('badIds')]
    public function test_refuses_an_id_that_is_not_a_positive_whole_number(string $invoice, string $contract): void
    {
        $this->assertRefused('invoice and contract must each be a positive whole number', $invoice, $contract);
    }

    public function test_refuses_a_missing_invoice(): void
    {
        [, $contract] = $this->pair();
        $this->assertRefused('invoice 9999 does not exist', 9999, $contract->id);
    }

    public function test_refuses_a_deleted_invoice(): void
    {
        [$invoice, $contract] = $this->pair();
        $invoice->delete();
        $this->assertRefused("invoice {$invoice->id} is deleted", $invoice->id, $contract->id);
    }

    public static function notPaid(): array
    {
        return array_map(
            fn (InvoiceStatus $s) => [$s],
            array_values(array_filter(InvoiceStatus::cases(), fn ($s) => $s !== InvoiceStatus::Paid)),
        );
    }

    #[DataProvider('notPaid')]
    public function test_refuses_an_invoice_that_is_not_paid(InvoiceStatus $status): void
    {
        [$invoice, $contract] = $this->pair([], ['status' => $status]);
        $this->assertRefused("invoice {$invoice->id} is not paid (status {$status->value})", $invoice->id, $contract->id);
    }

    public function test_refuses_an_invoice_that_already_has_a_contract(): void
    {
        [$invoice, $contract] = $this->pair();
        $other = $this->contract(['client_id' => $contract->client_id]);
        DB::table('invoices')->where('id', $invoice->id)->update(['contract_id' => $other->id]);
        $this->assertRefused("invoice {$invoice->id} already has contract {$other->id}", $invoice->id, $contract->id);
    }

    public function test_refuses_when_a_ledger_row_names_the_invoice_by_id(): void
    {
        [$invoice, $contract] = $this->pair();
        // On another client's contract and with no invoice number: only invoice_id can find it.
        $elsewhere = $this->contract();
        $row = PrepayTransaction::create([
            'contract_id' => $elsewhere->id, 'source' => PrepayTransactionSource::ManualCredit,
            'invoice_id' => $invoice->id, 'date' => now(), 'hours' => 1,
        ]);
        $this->assertRefused("prepay ledger row {$row->id} already names invoice {$invoice->id}", $invoice->id, $contract->id);
    }

    public static function numberOnlyContracts(): array
    {
        return ['the named contract' => ['named'], 'another contract' => ['other'], 'a deleted contract' => ['deleted']];
    }

    #[DataProvider('numberOnlyContracts')]
    public function test_refuses_when_a_ledger_row_of_the_same_client_names_the_invoice_by_number(string $where): void
    {
        [$invoice, $contract] = $this->pair();
        $holder = $where === 'named' ? $contract : $this->contract(['client_id' => $contract->client_id]);
        $row = PrepayTransaction::create([
            'contract_id' => $holder->id, 'source' => PrepayTransactionSource::HaloSync,
            'invoice_number' => $invoice->invoice_number, 'date' => now(), 'hours' => 2.5,
        ]);
        if ($where === 'deleted') {
            $holder->delete();
        }
        $this->assertRefused("prepay ledger row {$row->id} already names invoice {$invoice->id}", $invoice->id, $contract->id);
    }

    public function test_the_same_number_on_another_clients_contract_does_not_refuse(): void
    {
        [$invoice, $contract] = $this->pair();
        PrepayTransaction::create([
            'contract_id' => $this->contract()->id, 'source' => PrepayTransactionSource::HaloSync,
            'invoice_number' => $invoice->invoice_number, 'date' => now(), 'hours' => 2.5,
        ]);
        $this->assertSame(0, $this->attach($invoice->id, $contract->id)[0]);
    }

    public function test_refuses_a_missing_contract(): void
    {
        [$invoice] = $this->pair();
        $this->assertRefused('contract 9999 does not exist or is deleted', $invoice->id, 9999);
    }

    public function test_refuses_a_deleted_contract(): void
    {
        [$invoice, $contract] = $this->pair();
        $contract->delete();
        $this->assertRefused("contract {$contract->id} does not exist or is deleted", $invoice->id, $contract->id);
    }

    #[DataProvider('inactive')]
    public function test_refuses_a_contract_that_is_not_active(string $status): void
    {
        [$invoice, $contract] = $this->pair(['status' => $status]);
        $this->assertRefused("contract {$contract->id} is not active (status {$status})", $invoice->id, $contract->id);
    }

    public static function inactive(): array
    {
        return [['expired'], ['cancelled']];
    }

    public static function notHours(): array
    {
        return [
            'no prepay' => [['prepay_total' => null, 'prepay_used' => null, 'prepay_balance' => null]],
            'dollars' => [['prepay_as_amount' => true]],
        ];
    }

    #[DataProvider('notHours')]
    public function test_refuses_a_contract_that_is_not_hours_based(array $prepay): void
    {
        [$invoice, $contract] = $this->pair($prepay);
        $this->assertRefused("contract {$contract->id} is not an hours-based prepay contract", $invoice->id, $contract->id);
    }

    public function test_refuses_a_contract_of_another_client(): void
    {
        [$invoice] = $this->pair();
        $foreign = $this->contract();
        $this->assertRefused("invoice {$invoice->id} and contract {$foreign->id} belong to different clients", $invoice->id, $foreign->id);
    }

    public static function noMinutes(): array
    {
        return ['null' => [[null, null]], 'zero' => [[0, null]], 'no lines' => [[]]];
    }

    #[DataProvider('noMinutes')]
    public function test_deposit_refuses_when_the_lines_carry_no_prepaid_minutes(array $minutes): void
    {
        [$invoice, $contract] = $this->pair([], [], $minutes);
        $this->assertRefused(
            "--deposit was given but the lines of invoice {$invoice->id} carry no prepaid minutes",
            $invoice->id, $contract->id, [['--deposit' => true], ['--write' => true, '--deposit' => true]],
        );

        // Without the switch the same invoice attaches.
        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Hours added: none (the lines carry no prepaid minutes)', $output);
        $this->assertStringNotContainsString('cannot add', $output);
    }

    // ── Dry run ──

    public function test_dry_run_is_the_default_and_writes_and_logs_nothing(): void
    {
        [$invoice, $contract] = $this->pair();
        $before = $this->snapshot();
        $logged = $this->captureLog();

        foreach ([[], ['--deposit' => true]] as $options) {
            [$exit, $output] = $this->attach($invoice->id, $contract->id, $options);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('DRY RUN', $output);
            $this->assertStringContainsString('Nothing was written.', $output);
            $this->assertSame($before, $this->snapshot());
        }
        $this->assertSame([], $logged->getArrayCopy());
    }

    public function test_dry_run_with_deposit_prints_the_figures_the_write_then_produces(): void
    {
        [$invoice, $contract] = $this->pair();
        $expected = [
            "Invoice: {$invoice->id} (SYN-ATTACH-1)",
            "Contract on the invoice: none -> {$contract->id}",
            'Added to the contract\'s profitability: revenue 300.00, cost 120.00 (the whole invoice)',
            'Prepaid minutes on the lines: 150',
            'Hours added: 2.50',
            'Prepay balance: 4.00 -> 6.50 hours',
            'Deposit expires: 2027-03-10 (not yet past)',
        ];

        [, $dry] = $this->attach($invoice->id, $contract->id, ['--deposit' => true]);
        [$exit, $real] = $this->attach($invoice->id, $contract->id, ['--deposit' => true, '--write' => true]);

        $this->assertSame(0, $exit);
        foreach ($expected as $line) {
            $this->assertStringContainsString($line, $dry);
            $this->assertStringContainsString($line, $real);
        }
        $this->assertStringNotContainsString('DRY RUN', $real);
        $this->assertStringNotContainsString('Nothing was written', $real);
        $this->assertEquals(6.5, $contract->fresh()->prepay_balance);
        $this->assertSame('2027-03-10', PrepayTransaction::sole()->expiry_date->format('Y-m-d'));
    }

    public static function expiries(): array
    {
        return [
            'one second left' => [1, '2026-06-14 23:59:59', '2026-06-15 (not yet past)'],
            'at the moment' => [1, '2026-06-15 00:00:00', '2026-06-15 (already past)'],
            'month end overflow' => [1, '2026-06-15 12:00:00', '2026-03-03 (already past)', '2026-01-31'],
            'no expiry policy' => [null, '2026-06-15 12:00:00', 'never'],
        ];
    }

    #[DataProvider('expiries')]
    public function test_dry_and_real_runs_print_the_same_expiry_as_the_ledger_row(
        ?int $months, string $now, string $printed, string $invoiceDate = '2026-05-15',
    ): void {
        Carbon::setTestNow($now);
        [$invoice, $contract] = $this->pair(['prepay_expiry_months' => $months], ['invoice_date' => $invoiceDate]);

        foreach ([['--deposit' => true], ['--deposit' => true, '--write' => true]] as $options) {
            $this->assertStringContainsString('Deposit expires: '.$printed, $this->attach($invoice->id, $contract->id, $options)[1]);
        }
        $expiry = PrepayTransaction::sole()->expiry_date;
        $this->assertSame($months === null ? 'never' : substr($printed, 0, 10), $expiry?->format('Y-m-d') ?? 'never');
    }

    // ── Write ──

    public function test_write_without_deposit_changes_contract_id_and_nothing_else(): void
    {
        [$invoice, $contract] = $this->pair();
        $bystander = $this->invoice($contract, ['invoice_number' => 'SYN-ATTACH-2']);
        $expected = $this->snapshot();
        foreach ($expected['invoices'] as &$row) {
            if ($row['id'] === $invoice->id) {
                $row['contract_id'] = $contract->id;
            }
        }
        unset($row);
        $logged = $this->captureLog();

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true]);

        $this->assertSame(0, $exit);
        // The whole invoice row (updated_at too), its lines, the contract, the ledger and the other invoice.
        $this->assertSame($expected, $this->snapshot());
        $this->assertNull($bystander->fresh()->contract_id);
        $this->assertStringContainsString("Contract on the invoice: none -> {$contract->id}", $output);
        $this->assertStringContainsString('Prepay balance: 4.00 -> 4.00 hours', $output);
        $this->assertStringContainsString('Deposit expires: no deposit', $output);
        $this->assertSame([[
            'info', '[Invoice] Paid invoice attached to contract',
            ['invoice_id' => $invoice->id, 'contract_id' => $contract->id, 'prepay_transaction_id' => null],
        ]], $logged->getArrayCopy());
    }

    public function test_write_with_deposit_adds_one_ledger_row_and_moves_the_balance_once(): void
    {
        [$invoice, $contract] = $this->pair();
        $before = $this->snapshot();
        $logged = $this->captureLog();

        [$exit] = $this->attach($invoice->id, $contract->id, ['--write' => true, '--deposit' => true]);

        $this->assertSame(0, $exit);
        $row = PrepayTransaction::sole();
        $this->assertSame(
            [$contract->id, $invoice->id, 'SYN-ATTACH-1', PrepayTransactionSource::InvoiceDeposit, '2.5000'],
            [$row->contract_id, $row->invoice_id, $row->invoice_number, $row->source, $row->hours],
        );
        $after = $this->snapshot();
        $invoiceRow = array_merge(collect($before['invoices'])->firstWhere('id', $invoice->id), ['contract_id' => $contract->id]);
        $this->assertSame($invoiceRow, collect($after['invoices'])->firstWhere('id', $invoice->id));
        $this->assertSame($before['invoice_lines'], $after['invoice_lines']);
        $fresh = $contract->fresh();
        $this->assertSame(['7.50', '1.00', '6.50'], [$fresh->prepay_total, $fresh->prepay_used, $fresh->prepay_balance]);

        $own = array_values(array_filter($logged->getArrayCopy(), fn ($l) => str_starts_with($l[1], '[Invoice]')));
        $this->assertSame([[
            'info', '[Invoice] Paid invoice attached to contract',
            ['invoice_id' => $invoice->id, 'contract_id' => $contract->id, 'prepay_transaction_id' => $row->id],
        ]], $own);

        // A second run is refused and changes nothing.
        $this->assertRefused("invoice {$invoice->id} already has contract {$contract->id}", $invoice->id, $contract->id);
    }

    public function test_a_second_run_after_an_attach_without_deposit_changes_nothing(): void
    {
        [$invoice, $contract] = $this->pair();
        $this->assertSame(0, $this->attach($invoice->id, $contract->id, ['--write' => true])[0]);
        $this->assertRefused("invoice {$invoice->id} already has contract {$contract->id}", $invoice->id, $contract->id);
    }

    public function test_printed_profitability_is_what_the_contract_gains(): void
    {
        [$invoice, $contract] = $this->pair([], ['subtotal' => 1234.56, 'total_cost' => 78.9]);
        $this->invoice($contract, ['invoice_number' => 'SYN-ATTACH-3', 'contract_id' => $contract->id]);
        $service = app(ProfitabilityService::class);
        $before = $service->contractProfitability($contract);

        [, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true]);

        $after = $service->contractProfitability($contract);
        $this->assertEqualsWithDelta(1234.56, $after['revenue'] - $before['revenue'], 0.001);
        $this->assertEqualsWithDelta(78.9, $after['cost'] - $before['cost'], 0.001);
        $this->assertStringContainsString('revenue 1234.56, cost 78.90 (the whole invoice)', $output);
    }

    public function test_an_invoice_with_no_recorded_cost_prints_the_zero_the_report_counts(): void
    {
        [$invoice, $contract] = $this->pair([], ['total_cost' => null]);
        $this->assertStringContainsString('revenue 300.00, cost 0.00', $this->attach($invoice->id, $contract->id, ['--write' => true])[1]);
        $this->assertSame(0.0, app(ProfitabilityService::class)->contractProfitability($contract)['cost']);
    }

    // ── The warning printed when hours are left out ──

    public function test_without_deposit_the_warning_is_printed_and_its_last_sentence_is_true(): void
    {
        [$invoice, $contract] = $this->pair();
        $warning = [
            'Hours added: none (--deposit was not given)',
            'No hours are added.',
            'This command cannot add them later, because it refuses an invoice that has a contract.',
            'If the invoice is later marked unpaid and then paid again, the normal payment path adds them, unless the contract has been deleted or changed to dollar prepay by then.',
        ];
        foreach ([[], ['--write' => true]] as $options) {
            [, $output] = $this->attach($invoice->id, $contract->id, $options);
            foreach ($warning as $line) {
                $this->assertStringContainsString($line, $output);
            }
        }
        $this->assertSame(0, PrepayTransaction::count());

        $invoice->fresh()->update(['status' => InvoiceStatus::Posted]);
        $this->assertSame(0, PrepayTransaction::count());
        $this->assertSame('4.00', $contract->fresh()->prepay_balance);

        $invoice->fresh()->update(['status' => InvoiceStatus::Paid]);
        $row = PrepayTransaction::sole();
        $this->assertSame([$contract->id, $invoice->id, '2.5000'], [$row->contract_id, $row->invoice_id, $row->hours]);
        $this->assertSame('6.50', $contract->fresh()->prepay_balance);
    }

    public static function contractsThatTakeNoHours(): array
    {
        return ['deleted' => [['deleted_at' => '2026-06-15 12:00:00']], 'dollar prepay' => [['prepay_as_amount' => true]]];
    }

    #[DataProvider('contractsThatTakeNoHours')]
    public function test_paying_again_adds_no_hours_when_the_contract_was_deleted_or_moved_to_dollars(array $change): void
    {
        [$invoice, $contract] = $this->pair();
        $this->assertSame(0, $this->attach($invoice->id, $contract->id, ['--write' => true])[0]);
        DB::table('contracts')->where('id', $contract->id)->update($change);

        $invoice->fresh()->update(['status' => InvoiceStatus::Posted]);
        $invoice->fresh()->update(['status' => InvoiceStatus::Paid]);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(0, PrepayTransaction::count());
        $this->assertSame('4.00', Contract::withTrashed()->find($contract->id)->prepay_balance);
    }

    public function test_the_help_text_limits_the_command_to_its_one_approved_run(): void
    {
        $help = Artisan::all()['invoices:attach-contract']->getHelp();
        $this->assertStringContainsString('approved for one run, on one invoice and one contract', $help);
        $this->assertStringContainsString('Do not use it for any other invoice until these two gaps are decided', $help);
        $this->assertStringContainsString('credited by hand would be added a second time', $help);
        $this->assertStringContainsString("another contract's recurring profile could be attached to the wrong contract", $help);
    }

    public function test_with_deposit_the_warning_is_not_printed(): void
    {
        [$invoice, $contract] = $this->pair();
        foreach ([['--deposit' => true], ['--deposit' => true, '--write' => true]] as $options) {
            $output = $this->attach($invoice->id, $contract->id, $options)[1];
            $this->assertStringNotContainsString('No hours are added.', $output);
            $this->assertStringNotContainsString('paid again', $output);
        }
    }

    // ── Printed hours ──

    public function test_hours_that_do_not_divide_evenly_print_the_same_in_both_modes(): void
    {
        [$invoice, $contract] = $this->pair([], [], [100]);

        foreach ([['--deposit' => true], ['--deposit' => true, '--write' => true]] as $options) {
            $output = $this->attach($invoice->id, $contract->id, $options)[1];
            $this->assertStringContainsString('Hours added: 1.67', $output);
            $this->assertStringContainsString('Prepay balance: 4.00 -> 5.67 hours', $output);
        }
        $this->assertSame('1.6667', PrepayTransaction::sole()->hours);
        $this->assertSame('5.67', $contract->fresh()->prepay_balance);
    }

    public function test_a_write_prints_the_ledger_rows_hours_and_expiry_and_the_stored_balance(): void
    {
        [$invoice, $contract] = $this->pair();
        $real = app(PrepayService::class);
        $this->mock(PrepayService::class)->makePartial()->shouldReceive('depositFromInvoice')->once()
            ->andReturnUsing(function (Invoice $i, Contract $c) use ($real) {
                $row = $real->depositFromInvoice($i, $c);
                $row->update(['hours' => 1.25, 'expiry_date' => '2028-01-31']);
                DB::table('contracts')->where('id', $c->id)->update(['prepay_balance' => 9.75]);

                return $row;
            });

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true, '--deposit' => true]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Hours added: 1.25', $output);
        $this->assertStringContainsString('Prepay balance: 4.00 -> 9.75 hours', $output);
        $this->assertStringContainsString('Deposit expires: 2028-01-31 (not yet past)', $output);
    }

    // ── Rollback ──

    public function test_a_contract_set_after_the_check_is_not_overwritten_and_the_run_fails(): void
    {
        [$invoice, $contract] = $this->pair();
        $other = $this->contract(['client_id' => $contract->client_id, 'name' => 'Synthetic other']);
        $before = $this->snapshot();
        $logged = $this->captureLog();
        $setBeforeUpdate = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($invoice, $other, &$setBeforeUpdate) {
            if (! $setBeforeUpdate && str_starts_with($sql, 'update "invoices" set "contract_id"')) {
                $setBeforeUpdate = true;
                DB::table('invoices')->where('id', $invoice->id)->update(['contract_id' => $other->id]);
            }
        });

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true]);

        $this->assertTrue($setBeforeUpdate);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Failed: RuntimeException.', $output);
        $this->assertStringContainsString('Everything was rolled back', $output);
        $this->assertStringNotContainsString('WRITTEN', $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $logged->getArrayCopy());
    }

    public static function depositFaults(): array
    {
        return [
            'returns null' => ['null', 'the prepay deposit was declined'],
            'throws before writing' => ['throw', 'RuntimeException'],
            'throws after its own writes' => ['late', 'RuntimeException'],
        ];
    }

    #[DataProvider('depositFaults')]
    public function test_a_deposit_that_does_not_happen_rolls_the_attach_back(string $fault, string $message): void
    {
        [$invoice, $contract] = $this->pair();
        $before = $this->snapshot();
        $logged = $this->captureLog();
        $attachedAtDeposit = null;
        $real = app(PrepayService::class);
        $this->mock(PrepayService::class)->makePartial()->shouldReceive('depositFromInvoice')->once()
            ->andReturnUsing(function (Invoice $i, Contract $c) use ($fault, $real, &$attachedAtDeposit) {
                $attachedAtDeposit = DB::table('invoices')->where('id', $i->id)->value('contract_id');
                if ($fault === 'null') {
                    return null;
                }
                if ($fault === 'late') {
                    $this->assertNotNull($real->depositFromInvoice($i, $c));
                }
                throw new \RuntimeException('synthetic secret detail');
            });

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true, '--deposit' => true]);

        $this->assertSame($contract->id, $attachedAtDeposit, 'The attach must precede the deposit for this to test a rollback');
        $this->assertSame(1, $exit);
        $this->assertNull($invoice->fresh()->contract_id);
        $this->assertSame($before, $this->snapshot());
        $this->assertStringContainsString($message, $output);
        $this->assertStringContainsString('Everything was rolled back', $output);
        $this->assertStringNotContainsString('synthetic secret detail', $output);
        $this->assertSame([], array_filter($logged->getArrayCopy(), fn ($l) => str_starts_with($l[1], '[Invoice]')));
    }

    public function test_an_error_after_the_commit_does_not_claim_a_rollback(): void
    {
        [$invoice, $contract] = $this->pair();
        $real = app(PrepayService::class);
        $this->mock(PrepayService::class)->makePartial()->shouldReceive('depositFromInvoice')->once()
            ->andReturnUsing(function (Invoice $i, Contract $c) use ($real) {
                DB::afterCommit(fn () => throw new \RuntimeException('synthetic'));

                return $real->depositFromInvoice($i, $c);
            });

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--write' => true, '--deposit' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame($contract->id, $invoice->fresh()->contract_id);
        $this->assertStringContainsString('the change may have been kept', $output);
        $this->assertStringNotContainsString('rolled back', $output);
        $this->assertStringNotContainsString('Nothing was written', $output);
    }

    // ── The write decides for itself ──

    public static function changesAfterDryRun(): array
    {
        return [
            'unpaid' => ['invoices', ['status' => 'posted'], 'is not paid'],
            'deleted' => ['invoices', ['deleted_at' => '2026-06-15 11:00:00'], 'is deleted'],
            'cancelled' => ['contracts', ['status' => 'cancelled'], 'is not active'],
            'dollars' => ['contracts', ['prepay_as_amount' => 1], 'is not an hours-based prepay contract'],
            'minutes gone' => ['invoice_lines', ['prepaid_time_minutes' => null], 'carry no prepaid minutes'],
        ];
    }

    #[DataProvider('changesAfterDryRun')]
    public function test_a_change_between_dry_run_and_write_is_refused(string $table, array $change, string $message): void
    {
        [$invoice, $contract] = $this->pair();
        $this->assertSame(0, $this->attach($invoice->id, $contract->id, ['--deposit' => true])[0]);

        DB::table($table)
            ->where($table === 'invoice_lines' ? 'invoice_id' : 'id', $table === 'contracts' ? $contract->id : $invoice->id)
            ->update($change);
        $before = $this->snapshot();

        [$exit, $output] = $this->attach($invoice->id, $contract->id, ['--deposit' => true, '--write' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString($message, $output);
        $this->assertSame($before, $this->snapshot());
    }

    /**
     * SQLite drops FOR UPDATE, so the lock flag is read from the query builder.
     * This shows which reads ask for a lock and in what order; it is not a
     * concurrency proof.
     */
    public function test_write_locks_the_invoice_then_the_contract_before_any_other_read(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite grammar lock-flag assertion.');
        }
        [$invoice, $contract] = $this->pair();
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public array $reads = [];

            public function compileSelect(Builder $query)
            {
                $this->reads[] = [$query->from, $query->lock, $query->getBindings(), $query->getConnection()->transactionLevel()];

                return parent::compileSelect($query);
            }
        };
        $inside = $connection->transactionLevel() + 1;
        $connection->setQueryGrammar($grammar);
        try {
            $this->attach($invoice->id, $contract->id, ['--write' => true]);
        } finally {
            $connection->setQueryGrammar($original);
        }

        $this->assertSame(['invoices', true, [$invoice->id], $inside], $grammar->reads[0]);
        $this->assertSame(['contracts', true, [$contract->id], $inside], $grammar->reads[1]);
        foreach ($grammar->reads as [$table, , , $depth]) {
            $this->assertSame($inside, $depth, "{$table} was read outside the transaction");
        }
        $this->assertSame($contract->id, $invoice->fresh()->contract_id);
    }

    /** @return \ArrayObject<int, array{0: string, 1: string, 2: array}> every record logged from now on */
    private function captureLog(): \ArrayObject
    {
        $records = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $e) use ($records) {
            $records->append([$e->level, $e->message, $e->context]);
        });

        return $records;
    }
}
