<?php

namespace App\Services\Signing;

use App\Enums\QuantityType;
use App\Models\AgreementTemplate;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\RecurringInvoiceProfile;
use App\Models\SignableDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * S3a: apply a FINAL agreement's frozen rendered_lines to the contract's one
 * recurring profile. Runs only after the signature has committed (condition A):
 * a refusal or an exception here never undoes a signature. Off unless
 * signing.enabled and the template's apply_billing_on_sign are both on.
 *
 * Pairing is strict (card rule B): by source_profile_line_id, then by exact
 * (sku_id, description, quantity_type) with any second candidate refusing.
 * Paired lines are UPDATEd in place; nothing is deleted or added.
 */
class BillingApplyOnSign
{
    public const APPLIED = 'billing_applied_on_sign';

    public const REFUSED = 'billing_apply_refused';

    public const RESTORED = 'billing_apply_restored';

    public const SENT = 'signing_sent';

    /** Columns written to a paired line. fixed_quantity only on a fixed basis. */
    public const WRITTEN = ['description', 'unit_price', 'pricing_tiers', 'is_taxable'];

    /**
     * Called after sign()/countersign() commit. Never throws.
     *
     * @return string applied|replayed|skipped|refused:<reason>
     */
    public function afterFinal(SignableDocument $document, ?int $actorUserId): string
    {
        try {
            if (! $this->switchedOn($document)) {
                return 'skipped';
            }

            return DB::transaction(fn () => $this->apply($document->id, $actorUserId));
        } catch (BillingApplyRefused $refusal) {
            $this->recordRefusal($document, $actorUserId, $refusal->reason);

            return 'refused:'.$refusal->reason;
        } catch (Throwable $error) {
            Log::warning('signing_billing_apply_failed', ['exception_class' => $error::class, 'document_id' => $document->id]);
            $this->recordRefusal($document, $actorUserId, 'apply_error');

            return 'refused:apply_error';
        }
    }

    private function switchedOn(SignableDocument $document): bool
    {
        if (! config('signing.enabled') || $document->kind !== 'agreement' || ! $document->isFinal()) {
            return false;
        }

        return (bool) AgreementTemplate::query()->whereKey($document->agreement_template_id)->value('apply_billing_on_sign');
    }

    private function recordRefusal(SignableDocument $document, ?int $actorUserId, string $reason): void
    {
        try {
            if ($document->contract_id === null) {
                return;
            }
            ContractActivity::create([
                'contract_id' => $document->contract_id, 'user_id' => $actorUserId, 'action' => self::REFUSED,
                'changes' => ['document_id' => $document->id, 'reason' => $reason], 'created_at' => now(),
            ]);
        } catch (Throwable $error) {
            Log::warning('signing_billing_refusal_unrecorded', ['exception_class' => $error::class, 'document_id' => $document->id, 'reason' => $reason]);
        }
    }

    /** The signing_sent / applied rows on a contract naming this document id. */
    public static function rowsFor(int $contractId, string $action, int $documentId): \Illuminate\Support\Collection
    {
        return ContractActivity::query()->where('contract_id', $contractId)->where('action', $action)
            ->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (ContractActivity $row) => is_array($row->changes)
                && isset($row->changes['document_id']) && (int) $row->changes['document_id'] === $documentId)
            ->values();
    }

    /** Runs inside the caller's transaction. Throws BillingApplyRefused to roll back. */
    private function apply(int $documentId, ?int $actorUserId): string
    {
        $document = SignableDocument::query()->lockForUpdate()->findOrFail($documentId);
        if ($document->kind !== 'agreement' || ! $document->isFinal() || $document->contract_id === null) {
            throw new BillingApplyRefused('document_not_final');
        }
        // Replay is decided from the record only, never by comparing lines.
        if (self::rowsFor($document->contract_id, self::APPLIED, $document->id)->isNotEmpty()) {
            return 'replayed';
        }
        $contract = Contract::withTrashed()->lockForUpdate()->findOrFail($document->contract_id);
        if ($contract->trashed()) {
            throw new BillingApplyRefused('contract_unavailable');
        }
        $sent = self::rowsFor($contract->id, self::SENT, $document->id);
        if ($sent->count() !== 1 || ! isset($sent->first()->changes['client_id'])) {
            throw new BillingApplyRefused('client_at_send_unknown');
        }
        if ((int) $sent->first()->changes['client_id'] !== (int) $contract->client_id) {
            throw new BillingApplyRefused('client_changed_since_send');
        }
        // generate() stores rendered_lines_sha256 = sha256 of the stored JSON (or the accepted proposal's lines hash, which generate() checks the same way).
        $raw = $document->getRawOriginal('rendered_lines');
        if (! is_string($raw) || ! is_string($document->rendered_lines_sha256) || ! hash_equals($document->rendered_lines_sha256, hash('sha256', $raw))) {
            throw new BillingApplyRefused('rendered_lines_hash_mismatch');
        }
        $finals = SignableDocument::query()->where('contract_id', $contract->id)->where('kind', 'agreement')->lockForUpdate()->get()
            ->filter(fn (SignableDocument $other) => $other->isFinal());
        if ($finals->count() !== 1) {
            throw new BillingApplyRefused('multiple_final_documents');
        }
        $frozen = $this->frozenLines($document);
        $profiles = RecurringInvoiceProfile::query()->where('contract_id', $contract->id)->orderBy('id')->lockForUpdate()->get();
        if ($profiles->count() !== 1) {
            throw new BillingApplyRefused('profile_count');
        }
        $profile = $profiles->first();
        if (! $profile->is_active) {
            throw new BillingApplyRefused('profile_inactive');
        }
        if ($document->sent_at === null) {
            throw new BillingApplyRefused('sent_at_missing');
        }
        if ($profile->last_run_date !== null && $profile->last_run_date->toDateString() >= $document->sent_at->toDateString()) {
            throw new BillingApplyRefused('invoiced_since_sent');
        }
        $before = $this->profileRows($profile->id);
        $pairs = $this->pair($frozen, $before);
        foreach ($pairs as [$line, $row]) {
            $update = [
                'description' => (string) $line['description'],
                'unit_price' => $line['unit_price'],
                'pricing_tiers' => $line['pricing_tiers'] === null ? null : json_encode($line['pricing_tiers'], JSON_THROW_ON_ERROR),
                'is_taxable' => (bool) $line['is_taxable'],
                'updated_at' => now(),
            ];
            if (! QuantityType::from($line['quantity_type'])->isDynamic()) {
                $update['fixed_quantity'] = $line['fixed_quantity'];
            }
            DB::table('recurring_invoice_profile_lines')->where('id', $row['id'])->update($update);
        }
        ContractActivity::create([
            'contract_id' => $contract->id, 'user_id' => $actorUserId, 'action' => self::APPLIED,
            'changes' => [
                'document_id' => $document->id, 'document_version' => $document->version,
                'client_id' => (int) $contract->client_id, 'profile_id' => $profile->id,
                'before' => $before, 'after' => $this->profileRows($profile->id),
            ],
            'created_at' => now(),
        ]);

        return 'applied';
    }

    /** @return array<int, array> the frozen lines, each with a recognised basis and no option. */
    private function frozenLines(SignableDocument $document): array
    {
        $lines = $document->rendered_lines;
        if (! is_array($lines) || $lines === []) {
            throw new BillingApplyRefused('frozen_lines_unrecognised');
        }
        foreach ($lines as $line) {
            if (! is_array($line) || ! array_key_exists('description', $line) || ! is_string($line['quantity_type'] ?? null)
                || QuantityType::tryFrom($line['quantity_type']) === null || ! array_key_exists('unit_price', $line)) {
                throw new BillingApplyRefused('frozen_lines_unrecognised');
            }
            if (! QuantityType::from($line['quantity_type'])->isDynamic() && ! is_numeric($line['fixed_quantity'] ?? null)) {
                throw new BillingApplyRefused('frozen_lines_unrecognised');
            }
        }
        // Nothing on a signed document records which option was chosen (card change 4).
        foreach ($lines as $line) {
            if ((($line['option_group'] ?? null) !== null && $line['option_group'] !== '') || (($line['term'] ?? null) !== null && $line['term'] !== '')) {
                throw new BillingApplyRefused('option_line_unchosen');
            }
        }

        return array_values($lines);
    }

    /** Every line on the profile as a raw row, read under a row lock. */
    private function profileRows(int $profileId): array
    {
        return DB::table('recurring_invoice_profile_lines')->where('profile_id', $profileId)
            ->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * Card rule B, strict. Every frozen line and every profile line must end in
     * exactly one pair, or the whole apply refuses.
     *
     * @return array<int, array{0: array, 1: array}>
     */
    private function pair(array $frozen, array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $pairs = [];
        $unpaired = [];
        foreach ($frozen as $line) {
            $source = $line['source_profile_line_id'] ?? null;
            if ($source !== null && isset($byId[(int) $source])) {
                $row = $byId[(int) $source];
                if ($this->sku($line['sku_id'] ?? null) !== $this->sku($row['sku_id']) || $line['quantity_type'] !== $row['quantity_type']) {
                    throw new BillingApplyRefused('paired_line_identity_changed');
                }
                $pairs[] = [$line, $row];
                unset($byId[(int) $source]);
            } else {
                $unpaired[] = $line;
            }
        }
        $order = fn (array $a, array $b) => [(int) ($a['sort_order'] ?? 0), (int) ($a['id'] ?? 0)] <=> [(int) ($b['sort_order'] ?? 0), (int) ($b['id'] ?? 0)];
        usort($unpaired, $order);
        $remaining = array_values($byId);
        usort($remaining, $order);
        $key = fn (array $line) => [$this->sku($line['sku_id'] ?? null), (string) $line['description'], (string) $line['quantity_type']];
        foreach ($unpaired as $line) {
            $candidates = array_values(array_filter($remaining, fn (array $row) => $key($row) === $key($line)));
            $rivals = array_filter($unpaired, fn (array $other) => $key($other) === $key($line));
            if (count($candidates) > 1 || count($rivals) > 1) {
                throw new BillingApplyRefused('ambiguous_pairing');
            }
            if ($candidates === []) {
                throw new BillingApplyRefused('unpaired_frozen_line');
            }
            $pairs[] = [$line, $candidates[0]];
            $remaining = array_values(array_filter($remaining, fn (array $row) => (int) $row['id'] !== (int) $candidates[0]['id']));
        }
        if ($remaining !== []) {
            throw new BillingApplyRefused('unpaired_profile_line');
        }

        return $pairs;
    }

    private function sku(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /**
     * Put a profile's lines back to the `before` rows of a document's apply
     * record, by UPDATE on each id. Refuses (writing nothing) when any id is
     * gone or any line no longer equals the recorded `after` (card change 3).
     * After a restore the document does not apply again in this version.
     *
     * @return string restored|refused:<reason>
     */
    public function restore(SignableDocument $document, \App\Models\User $user): string
    {
        if (! $user->isAdmin()) {
            return 'refused:restore_forbidden';
        }
        try {
            return DB::transaction(function () use ($document, $user): string {
                if ($document->contract_id === null) {
                    throw new BillingApplyRefused('restore_record_missing');
                }
                $records = self::rowsFor($document->contract_id, self::APPLIED, $document->id);
                if ($records->count() !== 1) {
                    throw new BillingApplyRefused('restore_record_missing');
                }
                if (self::rowsFor($document->contract_id, self::RESTORED, $document->id)->isNotEmpty()) {
                    throw new BillingApplyRefused('restore_already_done');
                }
                $record = $records->first()->changes;
                $profileId = (int) $record['profile_id'];
                $current = [];
                foreach (DB::table('recurring_invoice_profile_lines')->where('profile_id', $profileId)->lockForUpdate()->get() as $row) {
                    $current[(int) $row->id] = (array) $row;
                }
                foreach ($record['after'] as $after) {
                    if (! isset($current[(int) $after['id']])) {
                        throw new BillingApplyRefused('restore_line_gone');
                    }
                    if (self::normal($current[(int) $after['id']]) !== self::normal($after)) {
                        throw new BillingApplyRefused('restore_line_changed');
                    }
                }
                foreach ($record['before'] as $before) {
                    $values = array_diff_key($before, array_flip(['id', 'profile_id', 'created_at', 'updated_at']));
                    DB::table('recurring_invoice_profile_lines')->where('id', (int) $before['id'])->update($values + ['updated_at' => now()]);
                }
                ContractActivity::create([
                    'contract_id' => $document->contract_id, 'user_id' => $user->id, 'action' => self::RESTORED,
                    'changes' => ['document_id' => $document->id, 'profile_id' => $profileId],
                    'created_at' => now(),
                ]);

                return 'restored';
            });
        } catch (BillingApplyRefused $refusal) {
            return 'refused:'.$refusal->reason;
        }
    }

    /** Compare stored rows by value: JSON round-trip, scalars as strings. */
    private static function normal(array $row): array
    {
        $row = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        ksort($row);

        return array_map(fn ($value) => match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            is_float($value), is_int($value) => rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.'),
            is_numeric($value) => rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.'),
            default => is_array($value) ? json_encode($value) : (string) $value,
        }, $row);
    }

    /** The reason of this document's newest refusal row, when nothing has applied since. */
    public static function refusalFor(SignableDocument $document): ?string
    {
        if ($document->contract_id === null) {
            return null;
        }
        $rows = ContractActivity::query()->where('contract_id', $document->contract_id)
            ->whereIn('action', [self::REFUSED, self::APPLIED])->orderByDesc('id')->get()
            ->filter(fn (ContractActivity $row) => is_array($row->changes) && (int) ($row->changes['document_id'] ?? 0) === $document->id);
        $latest = $rows->first();

        return $latest && $latest->action === self::REFUSED ? (string) ($latest->changes['reason'] ?? 'unknown') : null;
    }
}
