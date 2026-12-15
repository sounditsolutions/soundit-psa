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
        $this->assertRefusedWhileOthersProceed($line, 88888888, 'invoice is missing');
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
