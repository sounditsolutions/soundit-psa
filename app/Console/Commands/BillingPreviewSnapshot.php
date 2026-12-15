<?php

namespace App\Console\Commands;

use App\Models\RecurringInvoiceProfile;
use App\Services\BillingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The billing equality harness (card peem3qD2, PR3, note B3): proves that a
 * change to how quantities are counted leaves every existing line billing
 * exactly what it billed before.
 *
 *   billing:preview-snapshot snapshot --at=<ISO instant> --out=<file.json>
 *     Freezes time at --at, runs BillingService::previewInvoice() for EVERY
 *     recurring profile (active or not) and records each preview row
 *     (profile_id, description, quantity, unit_price, amount,
 *     quantity_source) and each profile's subtotal. Read-only: the preview
 *     persists nothing. Prints the profile and row counts and how many
 *     Per License Type, Per Reseller License Type and Overage profile lines
 *     the run covered, so a zero shows as a gap rather than as a pass.
 *
 *   billing:preview-snapshot compare <a.json> <b.json>
 *     Exit 0 only when the two snapshots are identical (same instant, same
 *     profiles, same rows, byte-equal quantity_source); else exit 1 and print
 *     the first differences.
 *
 *   billing:preview-snapshot control --at=<ISO instant>
 *     Positive control (needs the licence-type set table): inside a
 *     transaction that is ALWAYS rolled back, adds a second licence type to
 *     one Per License Type line's set and checks that line's previewed
 *     quantity moves by exactly that type's seat sum, counted here by an
 *     independent query. Exit 0 on a hit, 1 on a miss, 2 when no line or no
 *     second type with seats exists (a gap, not a pass).
 *
 * Runs on any database the app is configured for. It never connects anywhere
 * else and writes only the --out file (and, for control, rows it rolls back).
 */
class BillingPreviewSnapshot extends Command
{
    protected $signature = 'billing:preview-snapshot
        {mode : snapshot | compare | control}
        {files?* : for compare: the two snapshot files}
        {--at= : the frozen instant (ISO-8601), required for snapshot and control}
        {--out= : snapshot: where to write the JSON}';

    protected $description = 'Billing equality harness: snapshot every profile preview, compare two snapshots, or run the licence-type set positive control';

    private const COUNTED_TYPES = ['per_license_type', 'per_reseller_license_type', 'overage'];

    public function handle(BillingService $billing): int
    {
        return match ($this->argument('mode')) {
            'snapshot' => $this->snapshot($billing),
            'compare' => $this->compare(),
            'control' => $this->control($billing),
            default => $this->fail('mode must be snapshot, compare or control'),
        };
    }

    private function freeze(): ?Carbon
    {
        $at = (string) $this->option('at');
        if ($at === '') {
            $this->error('--at=<ISO-8601 instant> is required, so two runs price at the same moment.');

            return null;
        }

        $instant = Carbon::parse($at);
        Carbon::setTestNow($instant);

        return $instant;
    }

    private function snapshot(BillingService $billing): int
    {
        $instant = $this->freeze();
        $out = (string) $this->option('out');
        if ($instant === null || $out === '') {
            $this->error($out === '' ? '--out=<file> is required.' : '');

            return self::FAILURE;
        }

        $profiles = [];
        $rows = 0;
        $lineTypes = array_fill_keys(self::COUNTED_TYPES, 0);
        $profileLines = 0;
        $errors = 0;

        foreach (RecurringInvoiceProfile::query()->orderBy('id')->pluck('id') as $id) {
            $profile = RecurringInvoiceProfile::find($id);
            foreach ($profile->lines as $line) {
                $profileLines++;
                $type = $line->quantity_type?->value;
                if (isset($lineTypes[$type])) {
                    $lineTypes[$type]++;
                }
            }

            try {
                $preview = $billing->previewInvoice($profile);
            } catch (\Throwable $e) {
                $errors++;
                $profiles[] = ['profile_id' => $id, 'error' => get_class($e).': '.$e->getMessage()];

                continue;
            }

            $lines = [];
            foreach ($preview['lines'] as $row) {
                $lines[] = [
                    'profile_id' => $id,
                    'description' => $row['description'],
                    'quantity' => $row['quantity'],
                    'unit_price' => number_format((float) $row['unit_price'], 2, '.', ''),
                    'amount' => number_format((float) $row['amount'], 2, '.', ''),
                    'quantity_source' => $row['quantity_source'],
                ];
            }
            $rows += count($lines);
            $profiles[] = [
                'profile_id' => $id,
                'subtotal' => number_format((float) $preview['subtotal'], 2, '.', ''),
                'lines' => $lines,
            ];
        }

        $summary = [
            'at' => $instant->toIso8601String(),
            'profiles' => count($profiles),
            'profile_lines' => $profileLines,
            'preview_rows' => $rows,
            'profile_errors' => $errors,
            'lines_by_type' => $lineTypes,
            'set_table' => Schema::hasTable('recurring_invoice_profile_line_license_types')
                ? DB::table('recurring_invoice_profile_line_license_types')->count().' rows'
                : 'absent',
        ];

        file_put_contents($out, json_encode(['summary' => $summary, 'profiles' => $profiles], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES));
        foreach ($lineTypes as $type => $count) {
            if ($count === 0) {
                $this->warn("GAP: no {$type} line in this data; the run cannot speak for that type.");
            }
        }

        return self::SUCCESS;
    }

    private function compare(): int
    {
        $files = $this->argument('files');
        if (count($files) !== 2) {
            $this->error('compare needs exactly two snapshot files.');

            return self::FAILURE;
        }

        [$a, $b] = array_map(fn (string $f) => json_decode((string) file_get_contents($f), true), $files);
        if (! is_array($a) || ! is_array($b)) {
            $this->error('a snapshot file is not readable JSON.');

            return self::FAILURE;
        }

        $diffs = [];
        if ($a['summary']['at'] !== $b['summary']['at']) {
            $diffs[] = "instant differs: {$a['summary']['at']} vs {$b['summary']['at']}";
        }

        $byId = fn (array $snap) => array_column($snap['profiles'], null, 'profile_id');
        $pa = $byId($a);
        $pb = $byId($b);
        foreach (array_unique(array_merge(array_keys($pa), array_keys($pb))) as $id) {
            if (! isset($pa[$id]) || ! isset($pb[$id])) {
                $diffs[] = "profile {$id} is in only one snapshot";

                continue;
            }
            if ($pa[$id] === $pb[$id]) {
                continue;
            }
            $la = $pa[$id]['lines'] ?? [];
            $lb = $pb[$id]['lines'] ?? [];
            for ($i = 0; $i < max(count($la), count($lb)); $i++) {
                if (($la[$i] ?? null) !== ($lb[$i] ?? null)) {
                    $diffs[] = "profile {$id} row {$i}: ".json_encode($la[$i] ?? null).' != '.json_encode($lb[$i] ?? null);
                }
            }
            if (($pa[$id]['subtotal'] ?? null) !== ($pb[$id]['subtotal'] ?? null) || ($pa[$id]['error'] ?? null) !== ($pb[$id]['error'] ?? null)) {
                $diffs[] = "profile {$id} subtotal/error: ".json_encode([$pa[$id]['subtotal'] ?? $pa[$id]['error'] ?? null, $pb[$id]['subtotal'] ?? $pb[$id]['error'] ?? null]);
            }
        }

        $this->line('A: '.json_encode($a['summary'], JSON_UNESCAPED_SLASHES));
        $this->line('B: '.json_encode($b['summary'], JSON_UNESCAPED_SLASHES));

        if ($diffs === []) {
            $this->info('EQUAL: '.count($pa).' profiles, '.$a['summary']['preview_rows'].' preview rows, every row and quantity_source byte-identical.');

            return self::SUCCESS;
        }

        $this->error('DIFFERENT: '.count($diffs).' difference(s).');
        foreach (array_slice($diffs, 0, 20) as $d) {
            $this->line('  '.$d);
        }

        return self::FAILURE;
    }

    private function control(BillingService $billing): int
    {
        if ($this->freeze() === null) {
            return self::FAILURE;
        }
        if (! Schema::hasTable('recurring_invoice_profile_line_license_types')) {
            $this->error('The licence-type set table does not exist here; run the control after the migration.');

            return self::FAILURE;
        }

        $result = null;
        DB::beginTransaction();
        try {
            $result = $this->runControl($billing);
        } finally {
            DB::rollBack();
        }

        if ($result === null) {
            $this->warn('GAP: no Per License Type line with a second licence type holding seats in its scope. The control could not run.');

            return 2;
        }

        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES));
        if ($result['moved_by'] === $result['expected_seats'] && $result['expected_seats'] > 0) {
            $this->info("HIT: line {$result['line_id']} moved by {$result['moved_by']}, exactly the added type's seat sum. Rolled back.");

            return self::SUCCESS;
        }

        $this->error('MISS: the quantity did not move by the added type\'s seat sum. Rolled back.');

        return self::FAILURE;
    }

    /** @return array<string, mixed>|null */
    private function runControl(BillingService $billing): ?array
    {
        $lines = \App\Models\RecurringInvoiceProfileLine::query()
            ->where('quantity_type', 'per_license_type')
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $profile = $line->profile()->with('contract.client')->first();
            $contract = $profile?->contract;
            if ($contract === null || $contract->client === null) {
                continue;
            }

            $set = $line->licenseTypeSet('count');
            if ($set === []) {
                continue;
            }

            // Independent of BillingService: the rows the line's scope bills,
            // as raw queries. Contract-scoped when the contract has licence
            // assignments, client-wide otherwise; PSA-active and not
            // vendor-held (NULL vendor_status bills).
            $scoped = DB::table('contract_license')->where('contract_id', $contract->id)->exists();
            $seatsOf = function (int $typeId) use ($scoped, $contract): int {
                $q = DB::table('licenses')->where('licenses.status', 'active')->where('licenses.license_type_id', $typeId)
                    ->where(fn ($w) => $w->whereNull('licenses.vendor_status')->orWhereNotIn('licenses.vendor_status', \App\Models\License::VENDOR_HELD_STATUSES));
                $q = $scoped
                    ? $q->join('contract_license', 'contract_license.license_id', '=', 'licenses.id')->where('contract_license.contract_id', $contract->id)
                    : $q->where('licenses.client_id', $contract->client_id);

                return (int) $q->sum('licenses.quantity');
            };

            $candidate = null;
            foreach (DB::table('license_types')->whereNotIn('id', $set)->orderBy('id')->pluck('id') as $typeId) {
                if (($seats = $seatsOf((int) $typeId)) > 0) {
                    $candidate = [(int) $typeId, $seats];
                    break;
                }
            }
            if ($candidate === null) {
                continue;
            }

            $before = $this->previewQuantity($billing, $profile, $line->id);
            $line->writeLicenseTypeSetRows(['count' => array_merge($set, [$candidate[0]])]);
            $after = $this->previewQuantity($billing, $profile->fresh(), $line->id);

            return [
                'line_id' => $line->id,
                'profile_id' => $profile->id,
                'set_before' => $set,
                'added_type' => $candidate[0],
                'scope' => $scoped ? 'contract' : 'client',
                'quantity_before' => $before,
                'quantity_after' => $after,
                'moved_by' => $after - $before,
                'expected_seats' => $candidate[1],
            ];
        }

        return null;
    }

    /** The previewed quantity of one line: the sum of its preview rows (graduated bands add up to it). */
    private function previewQuantity(BillingService $billing, RecurringInvoiceProfile $profile, int $lineId): int
    {
        $single = clone $profile;
        $single->setRelation('lines', $profile->lines()->whereKey($lineId)->get());

        return (int) array_sum(array_column($billing->previewInvoice($single)['lines'], 'quantity'));
    }
}
