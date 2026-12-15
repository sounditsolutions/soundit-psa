<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Restore rows removed by invoices:remove-surplus-qbo-lines (#8762) from its
 * backup file.
 *
 * Each saved row is re-inserted with its original id and every saved column,
 * through the query builder (no model events, no observers, no jobs, no
 * QuickBooks call; no invoices column is written).
 *
 * A row is refused, reported and left out when its id already exists or its
 * invoice is gone; the remaining rows still restore, and the command exits
 * non-zero so the operator sees the refusal.
 *
 * A row whose invoice still exists but is soft-deleted IS restored: the rows
 * go back exactly as they were removed, which is an exact undo. The invoice
 * itself is not touched.
 *
 * If the file does not end in a newline, its last line is treated as an
 * incomplete record (a backup write cut off part-way; the remove command
 * deletes an invoice's rows only after their whole record is written). That
 * line is reported by number and left out, the rest restore, and the command
 * exits non-zero. Any other malformed line refuses the whole run before
 * anything is written.
 *
 * If an insert throws, the run stops there: the rows restored before it stay
 * restored, the message gives their count and the backup line and row id that
 * stopped it, and the command exits non-zero.
 *
 * Dry run by default; --write opts in.
 */
class RestoreSurplusQboInvoiceLines extends Command
{
    protected $signature = 'invoices:restore-surplus-qbo-lines
        {--backup= : Path of a backup file written by invoices:remove-surplus-qbo-lines.}
        {--write : Re-insert the rows. Without this flag the command is a DRY RUN and changes nothing.}
        {--yes : Skip the interactive confirmation before writing.}';

    protected $description = 'Re-insert invoice line rows saved by invoices:remove-surplus-qbo-lines (dry-run by default; #8762)';

    public function handle(): int
    {
        $path = (string) $this->option('backup');
        $write = (bool) $this->option('write');

        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            $this->error('Refused: --backup must name a readable backup file. Nothing done.');

            return self::FAILURE;
        }

        $incompleteLine = null;
        try {
            $records = self::parseBackup((string) file_get_contents($path), $incompleteLine);
        } catch (\Throwable $e) {
            $this->error('Refused: the backup file is malformed ('.$e->getMessage().'). Nothing done.');

            return self::FAILURE;
        }

        $this->info(sprintf('%s backup accepted: %d row(s). Mode: %s.', RemoveSurplusQboInvoiceLines::LOG_PREFIX, count($records), $write ? 'WRITE' : 'DRY RUN'));
        if ($incompleteLine !== null) {
            $this->warn(sprintf('  backup line %d is incomplete (the file does not end in a newline): left out.', $incompleteLine));
        }

        if ($write && ! $this->option('yes')
            && ! $this->confirm(sprintf('Re-insert %d saved row(s)?', count($records)))) {
            $this->info('Refused at the prompt. Nothing done.');

            return self::FAILURE;
        }

        $restored = 0;
        $refused = [];
        foreach ($records as $index => $record) {
            $row = $record['row'];
            $label = sprintf('row %d (invoice %d)', $row['id'], $row['invoice_id']);

            try {
                $reason = $this->restoreOne($row, $write);
            } catch (\Throwable $e) {
                $notAttempted = count($records) - $index - 1;
                $this->error(sprintf(
                    'Stopped on an error (%s) at backup line %d, row id %d. %s %d row(s) before it%s. Refused: %d. Not attempted: %d.',
                    $e::class,
                    $record['line'],
                    $row['id'],
                    $write ? 'Restored' : '[DRY RUN] Would restore',
                    $restored,
                    $write ? '; those stay restored' : '',
                    count($refused),
                    $notAttempted,
                ));
                Log::error(sprintf(
                    '%s restore %s stopped rows=%d refused=%d not_attempted=%d',
                    RemoveSurplusQboInvoiceLines::LOG_PREFIX,
                    $write ? 'write' : 'dry-run',
                    $restored,
                    count($refused),
                    $notAttempted,
                ));

                return self::FAILURE;
            }

            if ($reason !== null) {
                $refused[] = $label.': '.$reason;
                $this->warn("  {$label}: REFUSED: {$reason}");

                continue;
            }

            $restored++;
            $this->line(sprintf('  %s: %s', $label, $write ? 'restored' : 'would restore'));
        }

        $this->info(sprintf(
            '%s %s %d row(s). Refused: %d.%s',
            RemoveSurplusQboInvoiceLines::LOG_PREFIX,
            $write ? 'Restored' : '[DRY RUN] Would restore',
            $restored,
            count($refused),
            $incompleteLine !== null ? sprintf(' Left out: backup line %d (incomplete).', $incompleteLine) : '',
        ));
        foreach ($refused as $r) {
            $this->warn('  refused: '.$r);
        }

        Log::info(sprintf(
            '%s restore %s rows=%d refused=%d incomplete=%d',
            RemoveSurplusQboInvoiceLines::LOG_PREFIX,
            $write ? 'write' : 'dry-run',
            $restored,
            count($refused),
            $incompleteLine !== null ? 1 : 0,
        ));

        return ($refused === [] && $incompleteLine === null) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Re-insert one saved row under lock, or say why not.
     *
     * @param  array<string, mixed>  $row
     */
    private function restoreOne(array $row, bool $write): ?string
    {
        return DB::transaction(function () use ($row, $write) {
            $invoice = DB::table('invoices')->where('id', $row['invoice_id'])->lockForUpdate()->first(['id']);
            if ($invoice === null) {
                return 'its invoice is gone';
            }
            if (DB::table('invoice_lines')->where('id', $row['id'])->lockForUpdate()->exists()) {
                return 'its id already exists';
            }
            if ($write) {
                DB::table('invoice_lines')->insert($row);
            }

            return null;
        });
    }

    /**
     * Parse a backup strictly. When the bytes do not end in a newline, the
     * last line is an incomplete record: it is left out and its line number
     * is set in $incompleteLine. Any other malformed line throws.
     *
     * @return list<array{line:int, invoice_id:int, row:array<string, mixed>}>
     */
    public static function parseBackup(string $bytes, ?int &$incompleteLine = null): array
    {
        $incompleteLine = null;
        $lines = explode("\n", $bytes);
        if (end($lines) === '') {
            array_pop($lines);
        } elseif (count($lines) > 1) {
            // No trailing newline: the last line was cut off part-way.
            array_pop($lines);
            $incompleteLine = count($lines) + 1;
        } else {
            throw new RuntimeException('the header line is incomplete');
        }
        if ($lines === []) {
            throw new RuntimeException('empty');
        }

        $header = json_decode(array_shift($lines), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($header) || ($header['type'] ?? null) !== 'header'
            || ($header['format'] ?? null) !== RemoveSurplusQboInvoiceLines::BACKUP_FORMAT) {
            throw new RuntimeException('no valid header');
        }

        $records = [];
        $seen = [];
        foreach ($lines as $i => $text) {
            $rec = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            $row = is_array($rec) ? ($rec['row'] ?? null) : null;
            // A driver may hand integer columns back as digit strings.
            foreach (['id', 'invoice_id'] as $key) {
                if (is_array($row) && is_string($row[$key] ?? null) && preg_match('/^[1-9]\d*$/', $row[$key]) === 1) {
                    $row[$key] = (int) $row[$key];
                }
            }
            if (is_array($rec) && is_string($rec['invoice_id'] ?? null) && preg_match('/^[1-9]\d*$/', $rec['invoice_id']) === 1) {
                $rec['invoice_id'] = (int) $rec['invoice_id'];
            }
            if (($rec['type'] ?? null) !== 'row' || ! is_array($row)
                || ! is_int($row['id'] ?? null) || ! is_int($row['invoice_id'] ?? null)
                || ($rec['invoice_id'] ?? null) !== $row['invoice_id']) {
                throw new RuntimeException('record '.($i + 2).' is not a saved row');
            }
            if (isset($seen[$row['id']])) {
                throw new RuntimeException('record '.($i + 2).' repeats a row id');
            }
            $seen[$row['id']] = true;
            $records[] = ['line' => $i + 2, 'invoice_id' => $row['invoice_id'], 'row' => $row];
        }

        return $records;
    }
}
