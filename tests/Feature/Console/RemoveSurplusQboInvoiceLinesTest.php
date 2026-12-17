<?php

namespace Tests\Feature\Console;

use App\Enums\InvoiceStatus;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * invoices:remove-surplus-qbo-lines and invoices:restore-surplus-qbo-lines
 * (#8762). All data here is synthetic.
 */
class RemoveSurplusQboInvoiceLinesTest extends TestCase
{
    use RefreshDatabase;

    private const REMOVE = 'invoices:remove-surplus-qbo-lines';

    private const RESTORE = 'invoices:restore-surplus-qbo-lines';

    private static int $seq = 0;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * An invoice whose kept rows sum to its subtotal, plus priced surplus rows.
     *
     * @param  list<string>  $kept  amounts
     * @param  list<string>  $go  amounts
     * @return array{invoice:Invoice, kept:list<int>, go:list<int>}
     */
    private function makeCase(array $kept = ['100.00', '50.00'], array $go = ['100.00', '50.00'], array $attrs = []): array
    {
        $subtotal = array_sum(array_map(fn ($a) => (int) round(((float) $a) * 100), $kept)) / 100;
        $n = ++self::$seq;

        $invoice = Invoice::create(array_merge([
            'client_id' => Client::factory()->create()->id,
            'invoice_number' => 'T8762-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'invoice_date' => '2025-01-15',
            'due_date' => '2025-02-14',
            'subtotal' => $subtotal,
            'tax' => '0.00',
            'total' => $subtotal,
            'total_cost' => '12.34',
            'status' => InvoiceStatus::Paid,
        ], $attrs));

        $sort = 0;
        $keptIds = [];
        foreach ($kept as $amount) {
            $keptIds[] = $this->makeLine($invoice, $amount, $sort++)->id;
        }
        $goIds = [];
        foreach ($go as $amount) {
            $goIds[] = $this->makeLine($invoice, $amount, $sort++)->id;
        }

        return ['invoice' => $invoice, 'kept' => $keptIds, 'go' => $goIds];
    }

    private function makeLine(Invoice $invoice, string $amount, int $sort): InvoiceLine
    {
        return InvoiceLine::create([
            'halo_id' => 900000 + (++self::$seq),
            'invoice_id' => $invoice->id,
            'description' => 'Synthetic line '.$sort,
            'quantity' => '1.00',
            'unit_price' => $amount,
            'unit_cost' => '3.00',
            'amount' => $amount,
            'cost_amount' => '3.00',
            'quantity_source' => 'manual',
            'sort_order' => $sort,
        ]);
    }

    /** @param  array{invoice:Invoice, kept:list<int>, go:list<int>}  $case */
    private function listLine(array $case, bool $flagged = false, ?array $goIds = null): string
    {
        $inv = $case['invoice']->fresh();
        $sub = number_format((float) $inv->subtotal, 2, '.', '');

        return sprintf(
            'LIST inv_id=%d num=%s date=2025-01-15 status=paid subtotal=%s keep_rows=%d keep_sum=%s keep_eq_subtotal=YES%s go_ids=%s',
            $inv->id,
            preg_replace('/\D/', '', $inv->invoice_number),
            $sub,
            count($case['kept']),
            $sub,
            $flagged ? ' keep_not_leading=YES' : '',
            implode(',', $goIds ?? $case['go']),
        );
    }

    /** @return array{0:string, 1:string} [path, sha256] */
    private function writeList(array $lines): array
    {
        $path = tempnam(sys_get_temp_dir(), 'psa8762-list-');
        $this->tempFiles[] = $path;
        file_put_contents($path, implode("\n", $lines)."\n");

        return [$path, hash_file('sha256', $path)];
    }

    private function newBackupPath(): string
    {
        $path = sys_get_temp_dir().'/psa8762-backup-'.bin2hex(random_bytes(6)).'.jsonl';
        $this->tempFiles[] = $path;

        return $path;
    }

    /** @return array<int, array<string, mixed>> every invoice_lines row, raw */
    private function lineSnapshot(): array
    {
        return DB::table('invoice_lines')->orderBy('id')->get()
            ->mapWithKeys(fn ($r) => [$r->id => (array) $r])->all();
    }

    /** @return array<int, array<string, mixed>> every invoices row, raw */
    private function headerSnapshot(): array
    {
        return DB::table('invoices')->orderBy('id')->get()
            ->mapWithKeys(fn ($r) => [$r->id => (array) $r])->all();
    }

    // -------------------------------------------------------------------------
    // 1-3: dry run, hash, malformed
    // -------------------------------------------------------------------------

    public function test_dry_run_changes_nothing_and_reports_counts(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00', '0.00', '5.25']);
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $lines = $this->lineSnapshot();
        $headers = $this->headerSnapshot();

        $this->artisan(self::REMOVE, ['--list' => $list, '--sha256' => $sha])
            ->expectsOutputToContain('[DRY RUN] Would remove: 2 invoice(s), 5 row(s), 4 priced row(s), amount 175.25. Refused: 0. Flagged (by hand): 0.')
            ->assertExitCode(0);

        $this->assertSame($lines, $this->lineSnapshot());
        $this->assertSame($headers, $this->headerSnapshot());
    }

    public function test_hash_mismatch_refuses_with_no_change(): void
    {
        $a = $this->makeCase();
        [$list] = $this->writeList([$this->listLine($a)]);
        $lines = $this->lineSnapshot();
        $backup = $this->newBackupPath();

        $this->runWrite($list, str_repeat('0', 64), $backup)
            ->expectsOutputToContain('sha256 does not match')
            ->assertExitCode(1);

        $this->assertSame($lines, $this->lineSnapshot());
        $this->assertFileDoesNotExist($backup);
    }

    public function test_malformed_line_refuses_with_no_change(): void
    {
        $a = $this->makeCase();
        $b = $this->makeCase();
        foreach ([
            str_replace('status=paid', 'status=posted', $this->listLine($b)),
            str_replace('go_ids=', 'go_ids=,', $this->listLine($b)),
            $this->listLine($b).' ',
            'LIST inv_id='.$b['invoice']->id,
            '',
        ] as $bad) {
            [$list, $sha] = $this->writeList([$this->listLine($a), $bad]);
            $lines = $this->lineSnapshot();
            $backup = $this->newBackupPath();

            $this->runWrite($list, $sha, $backup)
                ->expectsOutputToContain('malformed')
                ->assertExitCode(1);

            $this->assertSame($lines, $this->lineSnapshot(), 'malformed: '.$bad);
            $this->assertFileDoesNotExist($backup);
        }
    }

    // -------------------------------------------------------------------------
    // 4: the write removes exactly the go rows; nothing else moves
    // -------------------------------------------------------------------------

    public function test_write_removes_exactly_the_go_rows_and_leaves_headers(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00', '0.00']);
        $bystander = $this->makeCase(['7.00'], ['7.00']); // not on the list
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();

        $this->runWrite($list, $sha)
            ->expectsOutputToContain('Removed: 2 invoice(s), 4 row(s), 3 priced row(s), amount 170.00. Refused: 0.')
            ->assertExitCode(0);

        $expected = $before;
        foreach (array_merge($a['go'], $b['go']) as $id) {
            unset($expected[$id]);
        }
        $this->assertSame($expected, $this->lineSnapshot());
        $this->assertSame($headers, $this->headerSnapshot());
        $this->assertSame(2, DB::table('invoice_lines')->where('invoice_id', $bystander['invoice']->id)->count());
    }

    // -------------------------------------------------------------------------
    // 5: per-invoice refusals; the others proceed
    // -------------------------------------------------------------------------

    /**
     * Run a write over [control, subject] and assert the subject is refused
     * and wholly untouched while the control's go rows are removed.
     */
    private function assertRefusedWhileOthersProceed(string $subjectLine, int $subjectInvoiceId, string $reason, ?callable $mutate = null): void
    {
        $control = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($control), $subjectLine]);
        if ($mutate !== null) {
            $mutate();
        }
        $subjectLines = DB::table('invoice_lines')->where('invoice_id', $subjectInvoiceId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $allLines = $this->lineSnapshot();
        $headers = $this->headerSnapshot();

        $this->runWrite($list, $sha)
            ->expectsOutputToContain($reason)
            ->expectsOutputToContain('Refused: 1.')
            ->assertExitCode(1);

        $this->assertSame(
            $subjectLines,
            DB::table('invoice_lines')->where('invoice_id', $subjectInvoiceId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'refused invoice was touched',
        );
        $this->assertSame(0, DB::table('invoice_lines')->whereIn('id', $control['go'])->count(), 'control did not proceed');
        $expected = $allLines;
        foreach ($control['go'] as $id) {
            unset($expected[$id]);
        }
        $this->assertSame($expected, $this->lineSnapshot());
        $this->assertSame($headers, $this->headerSnapshot());
    }

    public function test_each_non_paid_status_is_refused(): void
    {
        foreach (InvoiceStatus::cases() as $status) {
            if ($status === InvoiceStatus::Paid) {
                continue;
            }
            $s = $this->makeCase();
            $line = $this->listLine($s);
            $this->assertRefusedWhileOthersProceed($line, $s['invoice']->id, 'invoice status is not paid',
                fn () => DB::table('invoices')->where('id', $s['invoice']->id)->update(['status' => $status->value]));
        }
    }

    public function test_kept_sum_not_equal_to_subtotal_is_refused(): void
    {
        $s = $this->makeCase();
        $this->assertRefusedWhileOthersProceed($this->listLine($s), $s['invoice']->id, 'kept rows do not sum to the subtotal',
            fn () => DB::table('invoice_lines')->where('id', $s['kept'][0])->update(['amount' => '100.01']));
    }

    public function test_go_id_of_another_invoice_is_refused(): void
    {
        $s = $this->makeCase();
        $other = $this->makeCase();
        // Steal one of $other's rows; $other is not on the list.
        $goIds = [$s['go'][0], $other['go'][0]];
        $s2 = $s;
        $s2['go'] = $goIds;
        $this->assertRefusedWhileOthersProceed($this->listLine($s2), $s['invoice']->id, 'a go id belongs to another invoice');
        $this->assertSame(1, DB::table('invoice_lines')->where('id', $other['go'][0])->count());
    }

    public function test_missing_go_id_is_refused(): void
    {
        $s = $this->makeCase();
        $s2 = $s;
        $s2['go'] = [$s['go'][0], 99999999];
        $this->assertRefusedWhileOthersProceed($this->listLine($s2), $s['invoice']->id, 'a go id is missing');
    }

    public function test_soft_deleted_invoice_is_refused(): void
    {
        $s = $this->makeCase();
        $this->assertRefusedWhileOthersProceed($this->listLine($s), $s['invoice']->id, 'invoice is soft-deleted',
            fn () => $s['invoice']->delete());
    }

    public function test_missing_invoice_is_refused(): void
    {
        $s = $this->makeCase();
        $line = preg_replace('/inv_id=\d+/', 'inv_id=88888888', $this->listLine($s));
        // The subject is $s: the list line names $s's go rows under a missing
        // invoice id, so $s's rows (which exist) must stay untouched.
        $this->assertNotEmpty(DB::table('invoice_lines')->where('invoice_id', $s['invoice']->id)->get()->all());
        $this->assertRefusedWhileOthersProceed($line, $s['invoice']->id, 'invoice is missing');
    }

    public function test_empty_kept_set_is_refused(): void
    {
        $s = $this->makeCase(['0.00'], ['10.00'], ['subtotal' => '0.00']);
        $s2 = $s;
        $s2['go'] = array_merge($s['kept'], $s['go']);
        $this->assertRefusedWhileOthersProceed($this->listLine($s2), $s['invoice']->id, 'no row would be kept');
    }

    public function test_go_row_in_description_repair_ledger_is_refused(): void
    {
        $s = $this->makeCase();
        $this->assertRefusedWhileOthersProceed($this->listLine($s), $s['invoice']->id, 'referenced by invoice_line_description_repairs',
            fn () => DB::table('invoice_line_description_repairs')->insert([
                'invoice_line_id' => $s['go'][1],
                'invoice_id' => $s['invoice']->id,
                'description_before' => 'a &amp; b',
                'description_after' => 'a & b',
                'invoice_status_at_repair' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]));
    }

    public function test_flagged_line_is_skipped_and_untouched(): void
    {
        $control = $this->makeCase();
        $flagged = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($control), $this->listLine($flagged, flagged: true)]);
        $flaggedLines = DB::table('invoice_lines')->where('invoice_id', $flagged['invoice']->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->runWrite($list, $sha)
            ->expectsOutputToContain('skipped: flagged, by hand')
            ->expectsOutputToContain('Refused: 0. Flagged (by hand): 1.')
            ->assertExitCode(0);

        $this->assertSame($flaggedLines, DB::table('invoice_lines')->where('invoice_id', $flagged['invoice']->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, DB::table('invoice_lines')->whereIn('id', $control['go'])->count());
    }

    // -------------------------------------------------------------------------
    // 6-7: backup preconditions and contents
    // -------------------------------------------------------------------------

    public function test_write_without_backup_refuses(): void
    {
        $a = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a)]);
        $lines = $this->lineSnapshot();

        $this->artisan(self::REMOVE, ['--list' => $list, '--sha256' => $sha, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('--write requires --backup')
            ->assertExitCode(1);

        $this->assertSame($lines, $this->lineSnapshot());
    }

    public function test_write_with_existing_backup_path_refuses(): void
    {
        $a = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a)]);
        $backup = $this->newBackupPath();
        file_put_contents($backup, 'earlier run');
        $lines = $this->lineSnapshot();

        $this->runWrite($list, $sha, $backup)
            ->expectsOutputToContain('backup path already exists')
            ->assertExitCode(1);

        $this->assertSame($lines, $this->lineSnapshot());
        $this->assertSame('earlier run', file_get_contents($backup));
    }

    public function test_backup_is_0600_and_holds_every_column_of_every_removed_row(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $before = $this->lineSnapshot();
        $backup = $this->newBackupPath();

        $this->runWrite($list, $sha, $backup)->assertExitCode(0);

        clearstatcache();
        $this->assertSame(0600, fileperms($backup) & 0777);

        $records = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim((string) file_get_contents($backup), "\n")));
        $header = array_shift($records);
        $this->assertSame('header', $header['type']);
        $this->assertSame($sha, $header['list_sha256']);
        $this->assertNotEmpty($header['run_at']);

        $goIds = array_merge($a['go'], $b['go']);
        $columns = array_keys(reset($before));
        $this->assertContains('halo_id', $columns);
        $this->assertContains('cost_amount', $columns);
        $this->assertContains('sort_order', $columns);
        $this->assertContains('created_at', $columns);
        $saved = [];
        foreach ($records as $rec) {
            $this->assertSame('row', $rec['type']);
            $saved[$rec['row']['id']] = $rec['row'];
        }
        ksort($saved);
        $this->assertSame($goIds, array_keys($saved));
        foreach ($goIds as $id) {
            $this->assertSame($columns, array_keys($saved[$id]));
            $this->assertEquals($before[$id], $saved[$id]);
        }
    }

    // -------------------------------------------------------------------------
    // 8: remove-then-restore round trip
    // -------------------------------------------------------------------------

    public function test_remove_then_restore_round_trip(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00', '0.00']);
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();

        $this->runWrite($list, $sha, $backup)->assertExitCode(0);
        $afterRemove = $this->lineSnapshot();
        $this->assertNotSame($before, $afterRemove);

        // Restore dry run changes nothing.
        $this->artisan(self::RESTORE, ['--backup' => $backup])
            ->expectsOutputToContain('[DRY RUN] Would restore 4 row(s). Refused: 0.')
            ->assertExitCode(0);
        $this->assertSame($afterRemove, $this->lineSnapshot());

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('Restored 4 row(s). Refused: 0.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->lineSnapshot());
        $this->assertSame($headers, $this->headerSnapshot());

        // A second restore refuses every id (they exist again) and changes nothing.
        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('its id already exists')
            ->expectsOutputToContain('Restored 0 row(s). Refused: 4.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->lineSnapshot());
    }

    public function test_restore_refuses_existing_id_and_gone_invoice_but_restores_the_rest(): void
    {
        $a = $this->makeCase(['100.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        $c = $this->makeCase(['30.00'], ['30.00']);
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b), $this->listLine($c)]);
        $before = $this->lineSnapshot();
        $backup = $this->newBackupPath();
        $this->runWrite($list, $sha, $backup)->assertExitCode(0);

        // One of a's ids is re-used by a new row; invoice c is gone entirely.
        $squatter = $before[$a['go'][0]];
        $squatter['description'] = 'squatter';
        DB::table('invoice_lines')->insert($squatter);
        DB::table('invoice_lines')->where('invoice_id', $c['invoice']->id)->delete();
        DB::table('invoices')->where('id', $c['invoice']->id)->delete();

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('its id already exists')
            ->expectsOutputToContain('its invoice is gone')
            ->expectsOutputToContain('Restored 2 row(s). Refused: 2.')
            ->assertExitCode(1);

        $now = $this->lineSnapshot();
        $this->assertSame('squatter', $now[$a['go'][0]]['description']);
        $this->assertSame($before[$a['go'][1]], $now[$a['go'][1]]);
        $this->assertSame($before[$b['go'][0]], $now[$b['go'][0]]);
        $this->assertArrayNotHasKey($c['go'][0], $now);
    }

    public function test_restore_refuses_a_malformed_backup_with_no_change(): void
    {
        $this->makeCase();
        $lines = $this->lineSnapshot();
        $backup = $this->newBackupPath();
        file_put_contents($backup, "{\"type\":\"row\"}\n");

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('malformed')
            ->assertExitCode(1);
        $this->assertSame($lines, $this->lineSnapshot());
    }

    // -------------------------------------------------------------------------
    // 9: no HTTP, no jobs
    // -------------------------------------------------------------------------

    public function test_no_http_and_no_jobs_on_write_and_restore(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $a = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a)]);
        $backup = $this->newBackupPath();

        $this->runWrite($list, $sha, $backup)->assertExitCode(0);
        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])->assertExitCode(0);

        Http::assertNothingSent();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // r2 additions (held review r1 ruling)
    // -------------------------------------------------------------------------

    /** Throw once, after the first query matching $match runs. */
    private function throwAfterQuery(callable $match): void
    {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $match) {
            if (! $fired && $match(strtolower($query->sql), $query->bindings)) {
                $fired = true;
                throw new \RuntimeException('synthetic failure');
            }
        });
    }

    public function test_abort_in_dry_run_says_nothing_was_removed(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $a = $this->makeCase();
        $b = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $lines = $this->lineSnapshot();
        $bId = $b['invoice']->id;
        $this->throwAfterQuery(fn ($sql, $bind) => str_contains($sql, 'from "invoices"') && ($bind[0] ?? null) === $bId);

        $this->artisan(self::REMOVE, ['--list' => $list, '--sha256' => $sha])
            ->expectsOutput('Aborted on an error (RuntimeException) in a DRY RUN. Nothing was removed and no backup was written.')
            ->doesntExpectOutputToContain('Earlier invoices stand')
            ->assertExitCode(1);

        $this->assertSame($lines, $this->lineSnapshot());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with('[QboLineRepair] aborted', [
            'mode' => 'dry-run', 'error_class' => 'RuntimeException', 'would_remove_invoices' => 1,
        ]);
    }

    public function test_abort_in_write_mode_says_earlier_invoices_stand_and_warns_about_the_one_in_progress(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $before = $this->lineSnapshot();
        $backup = $this->newBackupPath();
        $bId = $b['invoice']->id;
        // Fail on b's delete: its rows are already in the backup, then roll back.
        $this->throwAfterQuery(fn ($sql, $bind) => str_starts_with($sql, 'delete from "invoice_lines"') && ($bind[0] ?? null) === $bId);

        $this->runWrite($list, $sha, $backup)
            ->expectsOutput(sprintf('Aborted on an error (RuntimeException) at invoice %d (%s).', $bId, preg_replace('/\D/', '', $b['invoice']->invoice_number))
                .' Removed before the error: 1 invoice(s), 2 row(s), all in the backup. Refused invoices (0) and flagged invoices (0) were not touched.'
                .' The invoice in progress may or may not have been changed: check it by number against the backup and the table;'
                .' restore refuses any of its rows still in the table as already present.')
            ->doesntExpectOutputToContain('Nothing was removed')
            ->doesntExpectOutputToContain('rolled back')
            ->assertExitCode(1);

        // a's go rows are gone and saved; b's row is still in the table AND in the backup.
        $expected = $before;
        foreach ($a['go'] as $id) {
            unset($expected[$id]);
        }
        $this->assertSame($expected, $this->lineSnapshot());
        $saved = [];
        foreach (array_slice(explode("\n", rtrim((string) file_get_contents($backup), "\n")), 1) as $l) {
            $rec = json_decode($l, true, 512, JSON_THROW_ON_ERROR);
            $saved[] = $rec['row']['id'];
        }
        $this->assertSame(array_merge($a['go'], $b['go']), $saved);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with('[QboLineRepair] aborted', [
            'mode' => 'write', 'error_class' => 'RuntimeException', 'removed_invoices' => 1,
        ]);

        // Restore puts a's rows back and refuses b's as already present.
        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('Restored 2 row(s). Refused: 1.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->lineSnapshot());
    }

    public function test_abort_in_write_mode_after_only_refused_and_flagged_entries_says_nothing_was_removed(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $refused = $this->makeCase(['100.00', '50.00'], ['100.00']);
        $refusedLine = str_replace(' subtotal=150.00 ', ' subtotal=150.01 ', $this->listLine($refused));
        $this->assertStringContainsString(' subtotal=150.01 ', $refusedLine);
        $flagged = $this->makeCase(['30.00'], ['30.00']);
        $c = $this->makeCase(['20.00'], ['20.00']);
        [$list, $sha] = $this->writeList([$refusedLine, $this->listLine($flagged, flagged: true), $this->listLine($c)]);
        $before = $this->lineSnapshot();
        $backup = $this->newBackupPath();
        $cId = $c['invoice']->id;
        $this->throwAfterQuery(fn ($sql, $bind) => str_starts_with($sql, 'delete from "invoice_lines"') && ($bind[0] ?? null) === $cId);

        $this->runWrite($list, $sha, $backup)
            ->expectsOutput(sprintf('Aborted on an error (RuntimeException) at invoice %d (%s).', $cId, preg_replace('/\D/', '', $c['invoice']->invoice_number))
                .' Nothing was removed before the error. Refused invoices (1) and flagged invoices (1) were not touched.'
                .' The invoice in progress may or may not have been changed: check it by number against the backup and the table;'
                .' restore refuses any of its rows still in the table as already present.')
            ->doesntExpectOutputToContain('Removed before the error')
            ->doesntExpectOutputToContain('Earlier invoices stand')
            ->assertExitCode(1);

        $this->assertSame($before, $this->lineSnapshot());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with('[QboLineRepair] aborted', [
            'mode' => 'write', 'error_class' => 'RuntimeException', 'removed_invoices' => 0,
        ]);
    }

    public function test_list_subtotal_differing_from_the_table_is_refused(): void
    {
        $s = $this->makeCase(['100.00', '50.00'], ['100.00']);
        $line = str_replace(' subtotal=150.00 ', ' subtotal=150.01 ', $this->listLine($s));
        $this->assertStringContainsString(' subtotal=150.01 ', $line);
        $this->assertRefusedWhileOthersProceed($line, $s['invoice']->id, 'invoice subtotal differs from the list');
    }

    public function test_kept_row_count_differing_from_keep_rows_is_refused(): void
    {
        $s = $this->makeCase(['100.00', '50.00'], ['100.00']);
        $line = str_replace(' keep_rows=2 ', ' keep_rows=3 ', $this->listLine($s));
        $this->assertStringContainsString(' keep_rows=3 ', $line);
        $this->assertRefusedWhileOthersProceed($line, $s['invoice']->id, 'kept row count differs from the list keep_rows');
    }

    /** @return array{0:string, 1:string} [wrapper path, real path] */
    private function failingBackupPath(bool $unlinkFails): array
    {
        if (! in_array(Psa8762FailingHeaderStream::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(Psa8762FailingHeaderStream::SCHEME, Psa8762FailingHeaderStream::class);
        }
        Psa8762FailingHeaderStream::$unlinkFails = $unlinkFails;
        $real = $this->newBackupPath();

        return [Psa8762FailingHeaderStream::SCHEME.'://'.$real, $real];
    }

    public function test_failed_header_write_removes_the_new_backup_file_and_says_nothing_done(): void
    {
        $a = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a)]);
        $lines = $this->lineSnapshot();
        [$path, $real] = $this->failingBackupPath(unlinkFails: false);

        try {
            $this->runWrite($list, $sha, $path)
                ->expectsOutput('Refused: the backup write failed. The new backup file was removed. Nothing done.')
                ->assertExitCode(1);
        } finally {
            stream_wrapper_unregister(Psa8762FailingHeaderStream::SCHEME);
        }

        $this->assertTrue(Psa8762FailingHeaderStream::$created, 'the seam did not create the file');
        clearstatcache();
        $this->assertFileDoesNotExist($real);
        $this->assertSame($lines, $this->lineSnapshot());
    }

    public function test_failed_header_write_with_failed_unlink_says_where_the_file_was_left(): void
    {
        $a = $this->makeCase();
        [$list, $sha] = $this->writeList([$this->listLine($a)]);
        $lines = $this->lineSnapshot();
        [$path, $real] = $this->failingBackupPath(unlinkFails: true);

        try {
            $this->runWrite($list, $sha, $path)
                ->expectsOutput('Refused: the backup write failed. The new backup file could not be removed and was left at '.$path.'. No invoice line was touched.')
                ->doesntExpectOutputToContain('Nothing done.')
                ->assertExitCode(1);
        } finally {
            stream_wrapper_unregister(Psa8762FailingHeaderStream::SCHEME);
        }

        clearstatcache();
        $this->assertFileExists($real);
        $this->assertSame($lines, $this->lineSnapshot());
    }

    /** Remove a and b to a backup; return [backup path, snapshot before]. */
    private function removeTwoToBackup(array $a, array $b): array
    {
        [$list, $sha] = $this->writeList([$this->listLine($a), $this->listLine($b)]);
        $before = $this->lineSnapshot();
        $backup = $this->newBackupPath();
        $this->runWrite($list, $sha, $backup)->assertExitCode(0);

        return [$backup, $before];
    }

    public function test_restore_leaves_out_a_cut_off_last_record_and_restores_every_complete_row(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$backup, $before] = $this->removeTwoToBackup($a, $b);

        // Cut the last record (b's row, backup line 4) part-way: no trailing newline.
        $bytes = (string) file_get_contents($backup);
        $lastStart = strrpos(rtrim($bytes, "\n"), "\n") + 1;
        file_put_contents($backup, substr($bytes, 0, $lastStart + 20));
        $this->assertSame(4, substr_count((string) file_get_contents($backup), "\n") + 1);

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('backup line 4 is incomplete (the file does not end in a newline): left out.')
            ->expectsOutputToContain('Restored 2 row(s). Refused: 0. Left out: backup line 4 (incomplete).')
            ->assertExitCode(1);

        $now = $this->lineSnapshot();
        foreach ($a['go'] as $id) {
            $this->assertSame($before[$id], $now[$id]);
        }
        $this->assertArrayNotHasKey($b['go'][0], $now);
    }

    public function test_restore_refuses_a_malformed_middle_record_with_nothing_written(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$backup] = $this->removeTwoToBackup($a, $b);
        $records = explode("\n", rtrim((string) file_get_contents($backup), "\n"));
        $records[2] = substr($records[2], 0, 20); // line 3 of 4

        foreach (["\n", ''] as $tail) { // with and without a trailing newline
            file_put_contents($backup, implode("\n", $records).$tail);
            $after = $this->lineSnapshot();

            $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
                ->expectsOutputToContain('Refused: the backup file is malformed')
                ->assertExitCode(1);

            $this->assertSame($after, $this->lineSnapshot(), 'tail: '.json_encode($tail));
        }
    }

    public function test_restore_stops_on_an_insert_error_with_a_count(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$backup, $before] = $this->removeTwoToBackup($a, $b);

        // A new row takes a's second go row's (invoice_id, halo_id) under a
        // different id: the second insert violates the unique key.
        $blocker = $before[$a['go'][1]];
        $blocker['id'] = 77777777;
        DB::table('invoice_lines')->insert($blocker);
        \Illuminate\Support\Facades\Log::spy();

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain(sprintf('at backup line 3, row id %d. Restored 1 row(s) before it; those stay restored. Refused: 0. Not attempted: 1.', $a['go'][1]))
            ->doesntExpectOutputToContain('Restored 1 row(s). Refused')
            ->assertExitCode(1);

        $now = $this->lineSnapshot();
        $this->assertSame($before[$a['go'][0]], $now[$a['go'][0]]);
        $this->assertArrayNotHasKey($a['go'][1], $now);
        $this->assertArrayNotHasKey($b['go'][0], $now);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()
            ->with('[QboLineRepair] restore write stopped rows=1 refused=0 not_attempted=1');
    }

    public function test_restore_puts_rows_back_on_a_soft_deleted_invoice(): void
    {
        $a = $this->makeCase(['100.00', '50.00'], ['100.00', '50.00']);
        $b = $this->makeCase(['20.00'], ['20.00']);
        [$backup, $before] = $this->removeTwoToBackup($a, $b);
        $a['invoice']->delete();
        $this->assertNotNull(DB::table('invoices')->where('id', $a['invoice']->id)->value('deleted_at'));

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('Restored 3 row(s). Refused: 0.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->lineSnapshot());
    }

    // -------------------------------------------------------------------------
    // 9: keep_not_leading=YES lines and --include-not-leading
    // -------------------------------------------------------------------------

    /**
     * An invoice whose rows are created in the given order, so a kept row
     * need not come first by id. $shape is a list of [k|g, amount].
     *
     * @param  list<array{0:string, 1:string}>  $shape
     * @return array{invoice:Invoice, kept:list<int>, go:list<int>}
     */
    private function makeShapedCase(array $shape): array
    {
        $keptCents = 0;
        foreach ($shape as [$kind, $amount]) {
            if ($kind === 'k') {
                $keptCents += (int) round(((float) $amount) * 100);
            }
        }
        $subtotal = number_format($keptCents / 100, 2, '.', '');
        $n = ++self::$seq;

        $invoice = Invoice::create([
            'client_id' => Client::factory()->create()->id,
            'invoice_number' => 'T8762-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'invoice_date' => '2025-01-15',
            'due_date' => '2025-02-14',
            'subtotal' => $subtotal,
            'tax' => '0.00',
            'total' => $subtotal,
            'total_cost' => '12.34',
            'status' => InvoiceStatus::Paid,
        ]);

        $kept = [];
        $go = [];
        foreach ($shape as $sort => [$kind, $amount]) {
            $id = $this->makeLine($invoice, $amount, $sort)->id;
            if ($kind === 'k') {
                $kept[] = $id;
            } else {
                $go[] = $id;
            }
        }

        return ['invoice' => $invoice, 'kept' => $kept, 'go' => $go];
    }

    /** Go rows first by id (two of them zero), kept rows after: the not-leading shape. */
    private function makeNotLeadingCase(): array
    {
        return $this->makeShapedCase([
            ['g', '40.00'], ['g', '0.00'], ['g', '25.50'], ['g', '0.00'],
            ['k', '40.00'], ['k', '25.50'], ['k', '9.00'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function invoiceRows(int $invoiceId): array
    {
        return DB::table('invoice_lines')->where('invoice_id', $invoiceId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function runWriteNotLeading(string $list, string $sha, string $backup)
    {
        return $this->artisan(self::REMOVE, [
            '--list' => $list,
            '--sha256' => $sha,
            '--write' => true,
            '--yes' => true,
            '--backup' => $backup,
            '--include-not-leading' => true,
        ]);
    }

    public function test_not_leading_line_is_skipped_and_untouched_without_the_option(): void
    {
        $control = $this->makeCase();
        $s = $this->makeNotLeadingCase();
        [$list, $sha] = $this->writeList([$this->listLine($control), $this->listLine($s, flagged: true)]);
        $subject = $this->invoiceRows($s['invoice']->id);
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();
        \Illuminate\Support\Facades\Log::spy();

        $this->runWrite($list, $sha, $backup)
            ->expectsOutputToContain(sprintf('invoice %d (%s): skipped: flagged, by hand', $s['invoice']->id, preg_replace('/\D/', '', $s['invoice']->invoice_number)))
            ->expectsOutputToContain('Removed: 1 invoice(s), 2 row(s), 2 priced row(s), amount 150.00. Refused: 0. Flagged (by hand): 1.')
            ->doesntExpectOutputToContain('include-not-leading')
            ->assertExitCode(0);

        $this->assertSame($subject, $this->invoiceRows($s['invoice']->id));
        $this->assertSame($headers, $this->headerSnapshot());
        $this->assertSame(0, DB::table('invoice_lines')->whereIn('id', $control['go'])->count());
        foreach (explode("\n", rtrim((string) file_get_contents($backup), "\n")) as $rec) {
            $this->assertNotContains(json_decode($rec, true)['row']['id'] ?? null, $s['go']);
        }
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()
            ->with('[QboLineRepair] write invoices=1 rows=2 priced_rows=2 refused=0 flagged=1');
    }

    public function test_not_leading_line_is_processed_with_the_option(): void
    {
        $s = $this->makeNotLeadingCase();
        $this->assertGreaterThan(max($s['go']), min($s['kept']), 'fixture: every kept row comes after every go row');
        [$list, $sha] = $this->writeList([$this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();
        \Illuminate\Support\Facades\Log::spy();

        $this->runWriteNotLeading($list, $sha, $backup)
            ->expectsOutputToContain(sprintf('invoice %d (%s): removed 4 row(s), 2 priced, amount 65.50 (keep_not_leading=YES, processed under --include-not-leading)', $s['invoice']->id, preg_replace('/\D/', '', $s['invoice']->invoice_number)))
            ->expectsOutputToContain('Removed: 1 invoice(s), 4 row(s), 2 priced row(s), amount 65.50. Refused: 0. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->doesntExpectOutputToContain('skipped: flagged')
            ->assertExitCode(0);

        $expected = $before;
        foreach ($s['go'] as $id) {
            unset($expected[$id]);
        }
        $this->assertSame($expected, $this->lineSnapshot(), 'exactly the go rows went; kept rows untouched');
        $this->assertSame($s['kept'], array_column($this->invoiceRows($s['invoice']->id), 'id'));
        $this->assertSame($headers, $this->headerSnapshot());

        $records = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim((string) file_get_contents($backup), "\n")));
        $this->assertSame('header', array_shift($records)['type']);
        $saved = [];
        foreach ($records as $rec) {
            $this->assertSame('row', $rec['type']);
            $saved[$rec['row']['id']] = $rec['row'];
        }
        ksort($saved);
        $this->assertSame($s['go'], array_keys($saved), 'every go row, zero-amount ones included, is in the backup');
        foreach ($s['go'] as $id) {
            $this->assertSame(array_keys($before[$id]), array_keys($saved[$id]));
            $this->assertEquals($before[$id], $saved[$id]);
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()
            ->with('[QboLineRepair] write invoices=1 rows=4 priced_rows=2 refused=0 flagged=0 not_leading=1');
    }

    public function test_option_leaves_ordinary_lines_as_they_were_and_handles_an_interleaved_not_leading_line(): void
    {
        $plain = $this->makeCase(['20.00'], ['20.00', '0.00']);
        $mixed = $this->makeShapedCase([['g', '30.00'], ['k', '30.00'], ['g', '0.00'], ['k', '12.25'], ['g', '12.25'], ['k', '0.00']]);
        [$list, $sha] = $this->writeList([$this->listLine($plain), $this->listLine($mixed, flagged: true)]);
        $before = $this->lineSnapshot();

        $this->runWriteNotLeading($list, $sha, $this->newBackupPath())
            ->expectsOutputToContain(sprintf('invoice %d (%s): removed 2 row(s), 1 priced, amount 20.00', $plain['invoice']->id, preg_replace('/\D/', '', $plain['invoice']->invoice_number)))
            ->doesntExpectOutputToContain('amount 20.00 (keep_not_leading')
            ->expectsOutputToContain('removed 3 row(s), 2 priced, amount 42.25 (keep_not_leading=YES, processed under --include-not-leading)')
            ->expectsOutputToContain('Removed: 2 invoice(s), 5 row(s), 3 priced row(s), amount 62.25. Refused: 0. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(0);

        $expected = $before;
        foreach (array_merge($plain['go'], $mixed['go']) as $id) {
            unset($expected[$id]);
        }
        $this->assertSame($expected, $this->lineSnapshot());
        $this->assertSame($mixed['kept'], array_column($this->invoiceRows($mixed['invoice']->id), 'id'));
    }

    public function test_option_does_not_bypass_the_kept_sum_check_on_a_not_leading_line(): void
    {
        $control = $this->makeCase();
        $s = $this->makeNotLeadingCase();
        // The list is right; the table moved after it was written.
        DB::table('invoice_lines')->where('id', $s['kept'][2])->update(['amount' => '9.01']);
        [$list, $sha] = $this->writeList([$this->listLine($control), $this->listLine($s, flagged: true)]);
        $subject = $this->invoiceRows($s['invoice']->id);
        $backup = $this->newBackupPath();

        $this->runWriteNotLeading($list, $sha, $backup)
            ->expectsOutputToContain('REFUSED, untouched: kept rows do not sum to the subtotal')
            ->expectsOutputToContain('Refused: 1. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(1);

        $this->assertSame($subject, $this->invoiceRows($s['invoice']->id));
        $this->assertSame(0, DB::table('invoice_lines')->whereIn('id', $control['go'])->count(), 'control did not proceed');
    }

    public function test_refused_not_leading_line_is_counted_and_marked_under_the_option(): void
    {
        $s = $this->makeNotLeadingCase();
        // The list is right; the table moved after it was written.
        DB::table('invoice_lines')->where('id', $s['kept'][2])->update(['amount' => '9.01']);
        [$list, $sha] = $this->writeList([$this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();
        $label = sprintf('invoice %d (%s)', $s['invoice']->id, preg_replace('/\D/', '', $s['invoice']->invoice_number));
        $marker = ' (keep_not_leading=YES, processed under --include-not-leading)';
        \Illuminate\Support\Facades\Log::spy();

        $this->runWriteNotLeading($list, $sha, $backup)
            ->expectsOutputToContain($label.': REFUSED, untouched: kept rows do not sum to the subtotal'.$marker)
            ->expectsOutputToContain('refused: '.$label.': kept rows do not sum to the subtotal'.$marker)
            ->expectsOutputToContain('Removed: 0 invoice(s), 0 row(s), 0 priced row(s), amount 0.00. Refused: 1. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(1);

        $this->assertSame($before, $this->lineSnapshot(), 'nothing deleted');
        $this->assertSame($headers, $this->headerSnapshot());
        $records = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim((string) file_get_contents($backup), "\n")));
        $this->assertSame(['header'], array_column($records, 'type'), 'no backup row written');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()
            ->with('[QboLineRepair] write invoices=0 rows=0 priced_rows=0 refused=1 flagged=0 not_leading=1');
    }

    public function test_removed_and_refused_not_leading_lines_both_count_under_the_option(): void
    {
        $ok = $this->makeNotLeadingCase();
        $bad = $this->makeNotLeadingCase();
        DB::table('invoice_lines')->where('id', $bad['kept'][2])->update(['amount' => '9.01']);
        [$list, $sha] = $this->writeList([$this->listLine($ok, flagged: true), $this->listLine($bad, flagged: true)]);
        $badRows = $this->invoiceRows($bad['invoice']->id);
        \Illuminate\Support\Facades\Log::spy();

        $this->runWriteNotLeading($list, $sha, $this->newBackupPath())
            ->expectsOutputToContain('removed 4 row(s), 2 priced, amount 65.50 (keep_not_leading=YES, processed under --include-not-leading)')
            ->expectsOutputToContain('REFUSED, untouched: kept rows do not sum to the subtotal (keep_not_leading=YES, processed under --include-not-leading)')
            ->expectsOutputToContain('Removed: 1 invoice(s), 4 row(s), 2 priced row(s), amount 65.50. Refused: 1. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 2.')
            ->assertExitCode(1);

        $this->assertSame($ok['kept'], array_column($this->invoiceRows($ok['invoice']->id), 'id'));
        $this->assertSame($badRows, $this->invoiceRows($bad['invoice']->id));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()
            ->with('[QboLineRepair] write invoices=1 rows=4 priced_rows=2 refused=1 flagged=0 not_leading=2');
    }

    public function test_option_does_not_bypass_the_keep_rows_check_on_a_not_leading_line(): void
    {
        $s = $this->makeNotLeadingCase();
        $line = preg_replace('/keep_rows=\d+/', 'keep_rows=2', $this->listLine($s, flagged: true));
        [$list, $sha] = $this->writeList([$line]);
        $subject = $this->invoiceRows($s['invoice']->id);

        $this->runWriteNotLeading($list, $sha, $this->newBackupPath())
            ->expectsOutputToContain('REFUSED, untouched: kept row count differs from the list keep_rows')
            ->assertExitCode(1);

        $this->assertSame($subject, $this->invoiceRows($s['invoice']->id));
    }

    public function test_dry_run_with_the_option_removes_nothing_and_writes_no_backup(): void
    {
        $s = $this->makeNotLeadingCase();
        [$list, $sha] = $this->writeList([$this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();

        $this->artisan(self::REMOVE, ['--list' => $list, '--sha256' => $sha, '--include-not-leading' => true, '--backup' => $backup])
            ->expectsOutputToContain('would remove 4 row(s), 2 priced, amount 65.50 (keep_not_leading=YES, processed under --include-not-leading)')
            ->expectsOutputToContain('[DRY RUN] Would remove: 1 invoice(s), 4 row(s), 2 priced row(s), amount 65.50. Refused: 0. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->lineSnapshot());
        $this->assertSame($headers, $this->headerSnapshot());
        $this->assertFileDoesNotExist($backup);
    }

    public function test_not_leading_remove_with_the_option_then_restore_round_trip(): void
    {
        $plain = $this->makeCase(['20.00'], ['20.00', '0.00']);
        $s = $this->makeNotLeadingCase();
        [$list, $sha] = $this->writeList([$this->listLine($plain), $this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();

        $this->runWriteNotLeading($list, $sha, $backup)->assertExitCode(0);
        $this->assertSame(0, DB::table('invoice_lines')->whereIn('id', array_merge($plain['go'], $s['go']))->count());

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('Restored 6 row(s). Refused: 0.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->lineSnapshot(), 'every row back, every column identical');
        $this->assertSame($headers, $this->headerSnapshot());
    }

    public function test_option_with_a_negative_kept_row_first_removes_one_go_row_and_restores_exactly(): void
    {
        // Kept set: a negative row at the first sort position (and first id),
        // then priced rows; one priced go row between them. Kept sum = subtotal
        // only when the negative row is counted.
        $s = $this->makeShapedCase([['k', '-45.50'], ['k', '100.00'], ['g', '80.00'], ['k', '25.50']]);
        $this->assertSame('80.00', number_format((float) $s['invoice']->fresh()->subtotal, 2, '.', ''), 'fixture: subtotal counts the negative row');
        $this->assertSame(min(array_merge($s['kept'], $s['go'])), $s['kept'][0], 'fixture: the negative kept row is first by id');
        $this->assertSame(0, (int) DB::table('invoice_lines')->where('id', $s['kept'][0])->value('sort_order'), 'fixture: the negative kept row is at sort 0');
        [$list, $sha] = $this->writeList([$this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();

        $this->runWriteNotLeading($list, $sha, $backup)
            ->expectsOutputToContain(sprintf('invoice %d (%s): removed 1 row(s), 1 priced, amount 80.00 (keep_not_leading=YES, processed under --include-not-leading)', $s['invoice']->id, preg_replace('/\D/', '', $s['invoice']->invoice_number)))
            ->expectsOutputToContain('Removed: 1 invoice(s), 1 row(s), 1 priced row(s), amount 80.00. Refused: 0. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(0);

        $expected = $before;
        unset($expected[$s['go'][0]]);
        $this->assertSame($expected, $this->lineSnapshot(), 'only the go row went; the negative and other kept rows are untouched');
        $this->assertSame($s['kept'], array_column($this->invoiceRows($s['invoice']->id), 'id'));
        $this->assertSame($headers, $this->headerSnapshot());

        $records = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim((string) file_get_contents($backup), "\n")));
        $this->assertSame('header', array_shift($records)['type']);
        $this->assertCount(1, $records);
        $this->assertSame($s['go'][0], $records[0]['row']['id']);
        $this->assertSame(array_keys($before[$s['go'][0]]), array_keys($records[0]['row']));
        $this->assertEquals($before[$s['go'][0]], $records[0]['row']);

        $this->artisan(self::RESTORE, ['--backup' => $backup, '--write' => true, '--yes' => true])
            ->expectsOutputToContain('Restored 1 row(s). Refused: 0.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->lineSnapshot(), 'every row back, every column identical');
        $this->assertSame($headers, $this->headerSnapshot());
    }

    public function test_option_leaves_kept_zero_rows_after_the_go_row_untouched(): void
    {
        // One priced go row, then kept zero-amount rows after it by id and sort.
        $s = $this->makeShapedCase([
            ['k', '60.00'], ['k', '15.00'], ['g', '60.00'], ['k', '0.00'], ['k', '0.00'], ['k', '0.00'],
        ]);
        $zeros = array_slice($s['kept'], 2);
        $this->assertGreaterThan($s['go'][0], min($zeros), 'fixture: every kept zero row comes after the go row by id');
        [$list, $sha] = $this->writeList([$this->listLine($s, flagged: true)]);
        $before = $this->lineSnapshot();
        $headers = $this->headerSnapshot();
        $backup = $this->newBackupPath();
        \Illuminate\Support\Facades\Log::spy();

        $this->runWriteNotLeading($list, $sha, $backup)
            ->expectsOutputToContain(sprintf('invoice %d (%s): removed 1 row(s), 1 priced, amount 60.00 (keep_not_leading=YES, processed under --include-not-leading)', $s['invoice']->id, preg_replace('/\D/', '', $s['invoice']->invoice_number)))
            ->expectsOutputToContain('Removed: 1 invoice(s), 1 row(s), 1 priced row(s), amount 60.00. Refused: 0. Flagged (by hand): 0. Not leading, processed under --include-not-leading: 1.')
            ->assertExitCode(0);

        $expected = $before;
        unset($expected[$s['go'][0]]);
        $this->assertSame($expected, $this->lineSnapshot(), 'only the go row went');
        foreach ($zeros as $id) {
            $this->assertSame($before[$id], $this->lineSnapshot()[$id], 'kept zero row untouched');
        }
        $this->assertSame($s['kept'], array_column($this->invoiceRows($s['invoice']->id), 'id'));
        $this->assertSame($headers, $this->headerSnapshot());

        $records = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim((string) file_get_contents($backup), "\n")));
        array_shift($records);
        $this->assertSame([$s['go'][0]], array_map(fn ($r) => $r['row']['id'], $records), 'the backup holds the go row only');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()
            ->with('[QboLineRepair] write invoices=1 rows=1 priced_rows=1 refused=0 flagged=0 not_leading=1');
    }

    private function runWrite(string $list, string $sha, ?string $backup = null)
    {
        return $this->artisan(self::REMOVE, [
            '--list' => $list,
            '--sha256' => $sha,
            '--write' => true,
            '--yes' => true,
            '--backup' => $backup ?? $this->newBackupPath(),
        ]);
    }
}

/**
 * Test seam: a stream wrapper over a real file whose create and chmod succeed
 * and whose every write fails, so openBackup fails after the file exists.
 */
class Psa8762FailingHeaderStream
{
    public const SCHEME = 'psa8762failhdr';

    public static bool $unlinkFails = false;

    public static bool $created = false;

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $fh = null;

    private static function real(string $url): string
    {
        return substr($url, strlen(self::SCHEME.'://'));
    }

    public function stream_open(string $url, string $mode, int $options, ?string &$opened): bool
    {
        $fh = @fopen(self::real($url), $mode);
        if ($fh === false) {
            return false;
        }
        $this->fh = $fh;
        self::$created = true;

        return true;
    }

    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function stream_metadata(string $url, int $option, mixed $value): bool
    {
        return $option === STREAM_META_ACCESS ? chmod(self::real($url), $value) : false;
    }

    public function unlink(string $url): bool
    {
        return self::$unlinkFails ? false : unlink(self::real($url));
    }

    public function url_stat(string $url, int $flags): array|false
    {
        $real = self::real($url);
        if (! file_exists($real)) {
            return false;
        }

        return stat($real);
    }
}
