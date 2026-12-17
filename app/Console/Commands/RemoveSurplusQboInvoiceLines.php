<?php

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Remove the surplus invoice_lines rows left by the QuickBooks line sync
 * (#8762).
 *
 * QboSyncService::syncLineItemsFromQbo() updated PSA lines POSITIONALLY from
 * the QuickBooks invoice and never removed PSA rows beyond QuickBooks's line
 * count. On the affected paid invoices the leading rows match the invoice
 * subtotal and the trailing rows are extra, priced copies from the import.
 *
 * The rows to remove are NOT chosen here. They come from a reviewed list file,
 * accepted only by its sha256, one line per invoice:
 *
 *   LIST inv_id=<id> num=<number> date=<Y-m-d> status=paid subtotal=<d.dd>
 *        keep_rows=<n> keep_sum=<d.dd> keep_eq_subtotal=YES
 *        [keep_not_leading=YES] go_ids=<id,id,...>
 *
 * (one physical line). keep_not_leading=YES marks an invoice whose kept rows
 * are not its leading rows by id. Without --include-not-leading such a line is
 * reported as flagged and never touched. With --include-not-leading it is
 * processed exactly like any other line: the same checks below, the same
 * backup before the delete, the same restore. It is never counted as flagged:
 * if removed (or, in a dry run, would be) it counts in the invoice and row
 * totals like any other line; if refused it counts under Refused. Either way
 * its output lines carry the marker "(keep_not_leading=YES, processed under
 * --include-not-leading)", and the summary's "Not leading, processed under
 * --include-not-leading: N" (log key not_leading=N) is the number of such
 * lines put through the checks, counted whether removed or refused. Lines
 * without keep_not_leading=YES behave the same with or without the option.
 *
 * Every invoice is re-proven at run time, inside a transaction holding a row
 * lock on the invoice and its lines, and refused (left untouched) unless it
 * still exists, is not soft-deleted, is exactly 'paid', its invoices.subtotal
 * equals the list's subtotal, owns every go row, keeps at least one row, keeps
 * exactly the list's keep_rows rows, and its kept rows still sum to
 * invoices.subtotal.
 *
 * Before any delete, each removed row is written whole (every column, read
 * from the DB) to a 0600 JSON-lines backup and fsync'd;
 * invoices:restore-surplus-qbo-lines puts them back.
 *
 * Deletes go through the query builder: no model events, no observers, no
 * jobs, no QuickBooks call, and no invoices column is written.
 *
 * Dry run by default; --write opts in.
 */
class RemoveSurplusQboInvoiceLines extends Command
{
    protected $signature = 'invoices:remove-surplus-qbo-lines
        {--list= : Path to the reviewed list file.}
        {--sha256= : Expected sha256 (hex) of the list file bytes; the command refuses on a mismatch.}
        {--write : Remove the rows. Without this flag the command is a DRY RUN and changes nothing.}
        {--backup= : Path of the backup file to create (required with --write; must not exist).}
        {--yes : Skip the interactive confirmation before writing.}
        {--include-not-leading : Also process list lines marked keep_not_leading=YES, under the same checks, backup and restore as any other line. Without it they are flagged and never touched.}';

    protected $description = 'Remove surplus QuickBooks-sync invoice line rows named by a hashed list file, saving each row first (dry-run by default; #8762)';

    public const LOG_PREFIX = '[QboLineRepair]';

    public const BACKUP_FORMAT = 'qbo-line-repair-backup/1';

    /** Strict grammar of one list line. Anything else refuses the whole run. */
    private const LINE_PATTERN = '/^LIST inv_id=([1-9]\d*) num=(\S+) date=(\d{4}-\d{2}-\d{2}) status=paid'
        .' subtotal=(-?\d+\.\d{2}) keep_rows=(\d+) keep_sum=(-?\d+\.\d{2}) keep_eq_subtotal=YES'
        .'( keep_not_leading=YES)? go_ids=([1-9]\d*(?:,[1-9]\d*)*)$/';

    // Outcomes of one invoice.
    public const OUTCOME_DONE = 'done';

    public const OUTCOME_WOULD = 'would_remove';

    public const OUTCOME_REFUSED = 'refused';

    public const OUTCOME_FLAGGED = 'flagged';

    public function handle(): int
    {
        $listPath = (string) $this->option('list');
        $expected = strtolower(trim((string) $this->option('sha256')));
        $write = (bool) $this->option('write');
        $backupPath = (string) $this->option('backup');

        if ($listPath === '' || $expected === '') {
            $this->error('Refused: --list and --sha256 are both required. Nothing done.');

            return self::FAILURE;
        }

        if ($write && $backupPath === '') {
            $this->error('Refused: --write requires --backup=<path>. Nothing done.');

            return self::FAILURE;
        }

        if ($write && (file_exists($backupPath) || is_link($backupPath))) {
            $this->error('Refused: the backup path already exists; give a new path. Nothing done.');

            return self::FAILURE;
        }

        if (! is_file($listPath) || ! is_readable($listPath)) {
            $this->error('Refused: the list file cannot be read. Nothing done.');

            return self::FAILURE;
        }

        $bytes = (string) file_get_contents($listPath);
        $actual = hash('sha256', $bytes);
        if (! hash_equals($expected, $actual)) {
            $this->error('Refused: the list file sha256 does not match --sha256. Nothing done.');

            return self::FAILURE;
        }

        try {
            $entries = self::parseList($bytes);
        } catch (RuntimeException $e) {
            $this->error('Refused: '.$e->getMessage().' Nothing done.');

            return self::FAILURE;
        }

        return $this->processList($entries, $write, $backupPath, $actual, (bool) $this->option('include-not-leading'));
    }

    /**
     * @param  list<array{line:int, invoice_id:int, number:string, subtotal_cents:int, keep_rows:int, flagged:bool, go_ids:list<int>}>  $entries
     */
    private function processList(array $entries, bool $write, string $backupPath, string $listSha, bool $includeNotLeading): int
    {
        $this->info(sprintf('%s list accepted: %d invoice line(s). Mode: %s.', self::LOG_PREFIX, count($entries), $write ? 'WRITE' : 'DRY RUN'));

        if ($write && ! $this->option('yes')
            && ! $this->confirm('Remove the listed surplus rows (each saved to the backup file first)?')) {
            $this->info('Refused at the prompt. Nothing done.');

            return self::FAILURE;
        }

        $backup = null;
        if ($write) {
            try {
                $backup = self::openBackup($backupPath, [
                    'type' => 'header',
                    'format' => self::BACKUP_FORMAT,
                    'list_sha256' => $listSha,
                    'run_at' => now()->utc()->toIso8601String(),
                ]);
            } catch (RuntimeException $e) {
                // Code BACKUP_LEFT: a partial file could not be removed.
                $this->error('Refused: '.$e->getMessage().($e->getCode() === self::BACKUP_LEFT
                    ? ' No invoice line was touched.'
                    : ' Nothing done.'));

                return self::FAILURE;
            }
        }

        $totals = ['invoices' => 0, 'rows' => 0, 'priced' => 0, 'cents' => 0];
        $refused = [];
        $flagged = [];
        $notLeading = 0;

        try {
            foreach ($entries as $entry) {
                $label = sprintf('invoice %d (%s)', $entry['invoice_id'], $entry['number']);

                if ($entry['flagged'] && ! $includeNotLeading) {
                    $flagged[] = $label;
                    $this->warn("  {$label}: skipped: flagged, by hand");

                    continue;
                }

                $result = $this->processInvoice($entry, $backup);

                $marker = $entry['flagged'] ? ' (keep_not_leading=YES, processed under --include-not-leading)' : '';
                if ($entry['flagged']) {
                    $notLeading++;
                }

                if ($result['outcome'] === self::OUTCOME_REFUSED) {
                    $refused[] = $label.': '.$result['reason'].$marker;
                    $this->warn("  {$label}: REFUSED, untouched: {$result['reason']}{$marker}");

                    continue;
                }

                $totals['invoices']++;
                $totals['rows'] += $result['rows'];
                $totals['priced'] += $result['priced'];
                $totals['cents'] += $result['cents'];
                $this->line(sprintf(
                    '  %s: %s %d row(s), %d priced, amount %s%s',
                    $label,
                    $write ? 'removed' : 'would remove',
                    $result['rows'],
                    $result['priced'],
                    self::money($result['cents']),
                    $marker,
                ));
            }
        } catch (\Throwable $e) {
            // Stop the run: a failing backup write or delete must not be retried
            // blindly. Whether the invoice in progress was changed is not known
            // here (the error may come at or after its commit), so the message
            // says only what the counts prove.
            if ($write) {
                $this->error(sprintf(
                    'Aborted on an error (%s) at %s. %s Refused invoices (%d) and flagged invoices (%d) were not touched.'
                    .' The invoice in progress may or may not have been changed: check it by number against the backup and the table;'
                    .' restore refuses any of its rows still in the table as already present.',
                    $e::class,
                    $label ?? 'the first list entry',
                    $totals['invoices'] === 0
                        ? 'Nothing was removed before the error.'
                        : sprintf('Removed before the error: %d invoice(s), %d row(s), all in the backup.', $totals['invoices'], $totals['rows']),
                    count($refused),
                    count($flagged),
                ));
                Log::error(self::LOG_PREFIX.' aborted', ['mode' => 'write', 'error_class' => $e::class, 'removed_invoices' => $totals['invoices']]);
            } else {
                $this->error(sprintf('Aborted on an error (%s) in a DRY RUN. Nothing was removed and no backup was written.', $e::class));
                Log::error(self::LOG_PREFIX.' aborted', ['mode' => 'dry-run', 'error_class' => $e::class, 'would_remove_invoices' => $totals['invoices']]);
            }

            return self::FAILURE;
        } finally {
            if (is_resource($backup)) {
                fclose($backup);
            }
        }

        $this->info(sprintf(
            '%s %s: %d invoice(s), %d row(s), %d priced row(s), amount %s. Refused: %d. Flagged (by hand): %d.%s',
            self::LOG_PREFIX,
            $write ? 'Removed' : '[DRY RUN] Would remove',
            $totals['invoices'],
            $totals['rows'],
            $totals['priced'],
            self::money($totals['cents']),
            count($refused),
            count($flagged),
            $includeNotLeading ? sprintf(' Not leading, processed under --include-not-leading: %d.', $notLeading) : '',
        ));

        foreach ($refused as $r) {
            $this->warn('  refused: '.$r);
        }
        foreach ($flagged as $f) {
            $this->warn('  skipped: flagged, by hand: '.$f);
        }

        // Counts only: no per-client amounts in the persisted log.
        Log::info(sprintf(
            '%s %s invoices=%d rows=%d priced_rows=%d refused=%d flagged=%d%s',
            self::LOG_PREFIX,
            $write ? 'write' : 'dry-run',
            $totals['invoices'],
            $totals['rows'],
            $totals['priced'],
            count($refused),
            count($flagged),
            $includeNotLeading ? ' not_leading='.$notLeading : '',
        ));

        return $refused === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Re-prove one invoice under lock and, when $backup is open, save then
     * delete its go rows. All checks read the DB inside the transaction.
     *
     * @param  array{line:int, invoice_id:int, number:string, subtotal_cents:int, keep_rows:int, flagged:bool, go_ids:list<int>}  $entry
     * @param  resource|null  $backup
     * @return array{outcome:string, reason?:string, rows:int, priced:int, cents:int}
     */
    private function processInvoice(array $entry, $backup): array
    {
        return DB::transaction(function () use ($entry, $backup) {
            $refuse = fn (string $reason) => ['outcome' => self::OUTCOME_REFUSED, 'reason' => $reason, 'rows' => 0, 'priced' => 0, 'cents' => 0];

            $invoiceId = $entry['invoice_id'];
            $goIds = $entry['go_ids'];

            $invoice = DB::table('invoices')->where('id', $invoiceId)->lockForUpdate()
                ->first(['id', 'status', 'subtotal', 'deleted_at']);

            if ($invoice === null) {
                return $refuse('invoice is missing');
            }
            if ($invoice->deleted_at !== null) {
                return $refuse('invoice is soft-deleted');
            }
            if ($invoice->status !== InvoiceStatus::Paid->value) {
                return $refuse('invoice status is not paid');
            }
            // Exact in cents, so "within 0.005".
            if (self::cents($invoice->subtotal) !== $entry['subtotal_cents']) {
                return $refuse('invoice subtotal differs from the list');
            }

            $lines = DB::table('invoice_lines')->where('invoice_id', $invoiceId)
                ->orderBy('id')->lockForUpdate()->get();

            $goRows = DB::table('invoice_lines')->whereIn('id', $goIds)
                ->orderBy('id')->lockForUpdate()->get();

            if ($goRows->count() !== count($goIds)) {
                return $refuse('a go id is missing');
            }
            foreach ($goRows as $row) {
                if ((int) $row->invoice_id !== $invoiceId) {
                    return $refuse('a go id belongs to another invoice');
                }
            }

            $kept = $lines->reject(fn ($row) => in_array((int) $row->id, $goIds, true));
            if ($kept->isEmpty()) {
                return $refuse('no row would be kept');
            }
            if ($kept->count() !== $entry['keep_rows']) {
                return $refuse('kept row count differs from the list keep_rows');
            }

            // Exact in cents: decimal(10,2) values convert to integer cents
            // without loss, so equality here is "within 0.005".
            $keptCents = $kept->sum(fn ($row) => self::cents($row->amount));
            if ($keptCents !== self::cents($invoice->subtotal)) {
                return $refuse('kept rows do not sum to the subtotal');
            }

            if (DB::table('invoice_line_description_repairs')->whereIn('invoice_line_id', $goIds)->exists()) {
                return $refuse('a go row is referenced by invoice_line_description_repairs');
            }

            $priced = $goRows->filter(fn ($row) => self::cents($row->amount) !== 0)->count();
            $cents = $goRows->sum(fn ($row) => self::cents($row->amount));
            $summary = ['rows' => $goRows->count(), 'priced' => $priced, 'cents' => $cents];

            if ($backup === null) {
                return ['outcome' => self::OUTCOME_WOULD] + $summary;
            }

            // Save every removed row whole, durably, BEFORE the delete.
            $payload = '';
            foreach ($goRows as $row) {
                $payload .= json_encode(
                    ['type' => 'row', 'invoice_id' => $invoiceId, 'row' => (array) $row],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
                )."\n";
            }
            self::writeDurably($backup, $payload);

            // Query-builder delete: no model events, observers or jobs.
            $deleted = DB::table('invoice_lines')
                ->where('invoice_id', $invoiceId)
                ->whereIn('id', $goIds)
                ->delete();

            if ($deleted !== count($goIds)) {
                throw new RuntimeException('delete count did not match the go ids');
            }

            return ['outcome' => self::OUTCOME_DONE] + $summary;
        });
    }

    /** RuntimeException code: the backup file was created, then could not be removed. */
    public const BACKUP_LEFT = 2;

    /**
     * Create the backup file exclusively, 0600 from the first byte, and write
     * its header durably. If the chmod or the header write fails after the
     * file was created, the file is removed; if that removal fails too, the
     * exception has code BACKUP_LEFT and names the path.
     *
     * @return resource
     */
    public static function openBackup(string $path, array $header)
    {
        $old = umask(0077);
        try {
            $fh = @fopen($path, 'x');
        } finally {
            umask($old);
        }
        if ($fh === false) {
            throw new RuntimeException('the backup file could not be created (it may already exist).');
        }
        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('the backup file could not be set to mode 0600.');
            }
            self::writeDurably($fh, json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
        } catch (\Throwable $e) {
            @fclose($fh);
            $why = $e instanceof RuntimeException ? $e->getMessage() : 'the backup header could not be written.';
            if (@unlink($path)) {
                throw new RuntimeException($why.' The new backup file was removed.', 0, $e);
            }

            throw new RuntimeException($why.' The new backup file could not be removed and was left at '.$path.'.', self::BACKUP_LEFT, $e);
        }

        return $fh;
    }

    /** @param resource $fh */
    public static function writeDurably($fh, string $payload): void
    {
        $len = strlen($payload);
        $written = 0;
        while ($written < $len) {
            $n = fwrite($fh, substr($payload, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('the backup write failed.');
            }
            $written += $n;
        }
        if (! fflush($fh) || ! fsync($fh)) {
            throw new RuntimeException('the backup flush/fsync failed.');
        }
    }

    /** A decimal(10,2) value as integer cents. */
    public static function cents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').number_format(intdiv(abs($cents), 100)).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Parse the list strictly. Any malformed line, a duplicate invoice, or a
     * go id named twice refuses the whole list.
     *
     * @return list<array{line:int, invoice_id:int, number:string, subtotal_cents:int, keep_rows:int, flagged:bool, go_ids:list<int>}>
     */
    public static function parseList(string $bytes): array
    {
        if ($bytes === '') {
            throw new RuntimeException('the list file is empty.');
        }

        $lines = explode("\n", $bytes);
        if (end($lines) === '') {
            array_pop($lines);
        }

        $entries = [];
        $seenInvoices = [];
        $seenGo = [];
        foreach ($lines as $i => $text) {
            $lineNo = $i + 1;
            if (preg_match(self::LINE_PATTERN, $text, $m) !== 1) {
                throw new RuntimeException("list line {$lineNo} is malformed.");
            }

            $invoiceId = (int) $m[1];
            if (isset($seenInvoices[$invoiceId])) {
                throw new RuntimeException("list line {$lineNo} repeats an invoice.");
            }
            $seenInvoices[$invoiceId] = true;

            $goIds = array_map('intval', explode(',', $m[8]));
            foreach ($goIds as $goId) {
                if (isset($seenGo[$goId])) {
                    throw new RuntimeException("list line {$lineNo} repeats a go id.");
                }
                $seenGo[$goId] = true;
            }

            $entries[] = [
                'line' => $lineNo,
                'invoice_id' => $invoiceId,
                'number' => $m[2],
                'subtotal_cents' => self::cents($m[4]),
                'keep_rows' => (int) $m[5],
                'flagged' => $m[7] !== '',
                'go_ids' => $goIds,
            ];
        }

        return $entries;
    }
}
