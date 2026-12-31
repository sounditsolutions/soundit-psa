<?php

namespace App\Services\Signing;

use App\Enums\QuantityType;
use App\Models\AgreementTemplate;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\RecurringInvoiceProfile;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Models\User;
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
 *
 * At signing, a final change order writes only what it changed on the document it
 * was made from (its parent), and only where the profile still holds the parent's
 * value. An admin's re-run brings every line to its signed values: see rerun().
 *
 * Lock order: the contract first, its documents before the profile, the profile
 * before its lines. The contract's activity records and, for a change order, the
 * product and its volume card are also locked before the profile.
 */
class BillingApplyOnSign
{
    public const APPLIED = 'billing_applied_on_sign';

    public const REFUSED = 'billing_apply_refused';

    public const RESTORED = 'billing_apply_restored';

    public const SENT = 'signing_sent';

    /** The actions whose stream rendering is cut to STREAM_SHOWN (their records keep every column, for restore). */
    public const STREAM_ACTIONS = [self::APPLIED, self::REFUSED, self::RESTORED];

    /**
     * Fields that price or count a line together. A change order that changes
     * one of a group needs the profile to hold the parent's value for all of
     * it. description and is_taxable each stand alone. The basis belongs with
     * the quantity, but pair() has already refused a row whose basis differs.
     */
    private const DRIFT_GROUPS = [
        ['unit_price', 'pricing_tiers', 'pricing_mode'],
        ['fixed_quantity'],
        ['description'],
        ['is_taxable'],
    ];

    /**
     * Allow-list for the staff activity stream: the only keys shown for
     * STREAM_ACTIONS. Anything not named here, including any column added to
     * the profile lines later and every cost column, is hidden by default.
     */
    public const STREAM_SHOWN = [
        'record' => ['document_id', 'document_version', 'client_id', 'profile_id', 'reason'],
        'line' => ['id', 'description', 'quantity_type', 'fixed_quantity', 'unit_price', 'pricing_tiers', 'pricing_mode', 'is_taxable'],
    ];

    /**
     * Called after sign()/countersign() commit. Never throws: every failure,
     * including a failure to log or to record the refusal, is caught here.
     *
     * @return string applied|replayed|skipped|refused:<reason>
     */
    public function afterFinal(SignableDocument $document, ?int $actorUserId): string
    {
        try {
            if (! self::switchedOn($document)) {
                return 'skipped';
            }

            return DB::transaction(fn () => $this->apply($document->id, $actorUserId));
        } catch (BillingApplyRefused $refusal) {
            $this->recordRefusal($document, $actorUserId, $refusal->reason, $refusal->detail);

            return 'refused:'.$refusal->reason;
        } catch (Throwable $error) {
            self::warn('signing_billing_apply_failed', ['exception_class' => $error::class, 'document_id' => $document->id]);
            $this->recordRefusal($document, $actorUserId, 'apply_error');

            return 'refused:apply_error';
        }
    }

    /** Log on a catch path without letting the logger itself throw. */
    private static function warn(string $event, array $context): void
    {
        try {
            Log::warning($event, $context);
        } catch (Throwable) {
            // Nothing left to report to; the caller's return value stands.
        }
    }

    /**
     * What the staff activity stream shows of a row's changes. For
     * STREAM_ACTIONS only the STREAM_SHOWN keys survive (an allow-list, so a
     * later key is hidden by default); other actions are returned unchanged.
     */
    public static function streamChanges(string $action, mixed $changes): mixed
    {
        if (! in_array($action, self::STREAM_ACTIONS, true) || ! is_array($changes)) {
            return $changes;
        }
        $shown = array_intersect_key($changes, array_flip(self::STREAM_SHOWN['record']));
        foreach (['before', 'after'] as $side) {
            if (isset($changes[$side]) && is_array($changes[$side])) {
                $shown[$side] = array_values(array_map(
                    fn ($row) => is_array($row) ? array_intersect_key($row, array_flip(self::STREAM_SHOWN['line'])) : [],
                    $changes[$side],
                ));
            }
        }

        return $shown;
    }

    private static function switchedOn(SignableDocument $document): bool
    {
        if (! config('signing.enabled') || ! in_array($document->kind, ['agreement', 'change_order'], true) || ! $document->isFinal()) {
            return false;
        }

        return self::templateApplies($document);
    }

    private static function templateApplies(SignableDocument $document): bool
    {
        return (bool) AgreementTemplate::query()->whereKey($document->agreement_template_id)->value('apply_billing_on_sign');
    }

    private function recordRefusal(SignableDocument $document, ?int $actorUserId, string $reason, array $detail = []): void
    {
        try {
            if ($document->contract_id === null) {
                return;
            }
            ContractActivity::create([
                'contract_id' => $document->contract_id, 'user_id' => $actorUserId, 'action' => self::REFUSED,
                'changes' => ['document_id' => $document->id, 'reason' => $reason] + $detail, 'created_at' => now(),
            ]);
        } catch (Throwable $error) {
            self::warn('signing_billing_refusal_unrecorded', ['exception_class' => $error::class, 'document_id' => $document->id, 'reason' => $reason]);
        }
    }

    /** The signing_sent / applied / restored rows on a contract naming this document id, oldest first. */
    public static function rowsFor(int $contractId, string|array $action, int $documentId): \Illuminate\Support\Collection
    {
        return ContractActivity::query()->where('contract_id', $contractId)->whereIn('action', (array) $action)
            ->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (ContractActivity $row) => is_array($row->changes)
                && isset($row->changes['document_id']) && (int) $row->changes['document_id'] === $documentId)
            ->values();
    }

    /** Runs inside the caller's transaction. Throws BillingApplyRefused to roll back. */
    private function apply(int $documentId, ?int $actorUserId): string
    {
        [$contract, $document] = $this->lockFinal($documentId);
        // Replay is decided from the record only, never by comparing lines.
        if (self::rowsFor($contract->id, self::APPLIED, $document->id)->isNotEmpty()) {
            return 'replayed';
        }
        $this->checkEvidence($contract, $document);
        $isChangeOrder = $document->kind === 'change_order';
        if ($isChangeOrder) {
            $parent = $this->appliedParent($contract, $document, newestOnly: true);
        } else {
            $this->checkOnlyFinalAgreement($contract);
        }
        $frozen = $this->frozenLines($document);
        if ($isChangeOrder) {
            $parentLines = $this->parentLines($parent);
            $diff = $this->compare($parentLines, $frozen);
            $this->refuseWhatSigningCannotApply($diff);
            $this->refuseStaleVolumeCards($diff);
        }
        $profile = $this->lockProfile($contract, $document);
        if ($this->invoicedSinceSent($profile, $document)) {
            throw new BillingApplyRefused('invoiced_since_sent');
        }
        $before = $this->profileRows($profile->id);
        $extra = [];
        $writes = [];
        if ($isChangeOrder) {
            [$writes, $extra['left_alone']] = $this->changeOrderWrites($this->pair($parentLines, $before), $diff);
        } else {
            foreach ($this->pair($frozen, $before) as [$line, $row]) {
                $writes[(int) $row['id']] = ProfileValues::of($line);
            }
        }
        $this->write($contract, $document, $profile, $actorUserId, $before, $writes, $extra);

        return 'applied';
    }

    /**
     * An admin's re-run for a final document whose billing is not applied now:
     * it was refused, or restored, or has no record at all. It pairs the profile
     * with the document's own full lines and brings every line to its signed
     * values, so it overwrites hand edits to the values ProfileValues::of() names.
     * It writes no other column but updated_at, and lists no hand edit there. An
     * edited product or quantity basis refuses in pair(), and so does an edited
     * description on a line that source_profile_line_id does not link. Without a code it writes
     * nothing and returns the list of changes with the code for exactly that list;
     * with a code it reads everything again under lock and writes only if the code
     * still fits.
     *
     * How it differs from signing (afterFinal() and apply()):
     *  - it never refuses for drift: a change order too has every signed value that
     *    differs written, not only what it changed, and nothing is recorded as left
     *    alone;
     *  - lines added, removed or counted differently are left to the pairing;
     *  - an added or changed volume card passes when the product has that card now;
     *  - a billing run since the document was sent is allowed with the code;
     *  - a restored document may be applied again;
     *  - a later final change order does not by itself stop a change order, but a
     *    later one whose billing is applied stops a change order and an agreement;
     *  - a refusal is returned to the caller and not recorded, and an unexpected
     *    error is thrown to the caller.
     *
     * The service checks isAdmin() on the user it is given; it does not
     * authenticate that user (the console command takes a typed id).
     *
     * @return array{status: string, plan?: array} status printed|applied|replayed|refused:<reason>
     */
    public function rerun(SignableDocument $document, User $user, ?string $code = null): array
    {
        if (! $user->isAdmin()) {
            return ['status' => 'refused:rerun_forbidden'];
        }
        if (! config('signing.enabled')) {
            return ['status' => 'refused:signing_disabled'];
        }
        if (! self::templateApplies($document)) {
            return ['status' => 'refused:template_does_not_apply_billing'];
        }
        try {
            return DB::transaction(fn (): array => $this->planOrRerun($document->id, $user, $code));
        } catch (BillingApplyRefused $refusal) {
            return ['status' => 'refused:'.$refusal->reason];
        }
    }

    private function planOrRerun(int $documentId, User $user, ?string $code): array
    {
        [$contract, $document] = $this->lockFinal($documentId);
        if (self::isApplied($contract->id, $document->id)) {
            return ['status' => 'replayed'];
        }
        $this->checkEvidence($contract, $document);
        $parent = null;
        if ($document->kind === 'change_order') {
            $parent = $this->appliedParent($contract, $document, newestOnly: false);
        } else {
            $this->checkOnlyFinalAgreement($contract);
        }
        if ($this->laterApplied($contract->id, $document)) {
            throw new BillingApplyRefused('chain_later_applied');
        }
        $frozen = $this->frozenLines($document);
        if ($parent !== null) {
            $this->refuseStaleVolumeCards($this->compare($this->parentLines($parent), $frozen));
        }
        $profile = $this->lockProfile($contract, $document);
        $before = $this->profileRows($profile->id);
        $changes = [];
        $writes = [];
        foreach ($this->pair($frozen, $before) as [$line, $row]) {
            $signed = ProfileValues::of($line);
            foreach ($this->differences($signed, $row) as $field => $current) {
                $changes[] = ['line_id' => (int) $row['id'], 'line' => (string) $row['description'], 'field' => $field, 'was' => $current, 'becomes' => $signed[$field]];
                $writes[(int) $row['id']][$field] = $signed[$field];
            }
        }
        $lastRun = $profile->last_run_date?->toDateString();
        $sent = $document->sent_at->toDateString();
        $plan = [
            'last_run_date' => $lastRun, 'sent_date' => $sent,
            'run_since_sent' => $this->invoicedSinceSent($profile, $document), 'changes' => $changes,
            // The last run date is part of the code but not of the hash, so a moved date gives another code.
            'code' => ($lastRun === null ? 'never' : str_replace('-', '', $lastRun)).'-'.substr(hash('sha256', json_encode(
                [$document->id, $document->rendered_lines_sha256, $sent, $changes], JSON_THROW_ON_ERROR,
            )), 0, 16),
        ];
        if ($code === null) {
            return ['status' => 'printed', 'plan' => $plan];
        }
        if (! hash_equals($plan['code'], $code)) {
            // One reason for every mismatch: an old code, a mistyped one and another document's look alike here.
            throw new BillingApplyRefused('rerun_code_does_not_match');
        }
        $this->write($contract, $document, $profile, $user->id, $before, $writes, [
            'last_run_date' => $lastRun, 'run_since_sent' => $plan['run_since_sent'],
        ]);

        return ['status' => 'applied', 'plan' => $plan];
    }

    /**
     * The contract and the document, locked, the document final.
     *
     * @return array{0: Contract, 1: SignableDocument}
     */
    private function lockFinal(int $documentId): array
    {
        // Lock order contract -> document, the order SigningService::generate() takes
        // (it locks the contract, then the contract's documents), so the two cannot
        // deadlock on each other. contract_id never changes after generate(); the
        // unlocked read only names which contract to lock, and is re-checked below.
        $contractId = SignableDocument::query()->whereKey($documentId)->value('contract_id');
        if ($contractId === null) {
            throw new BillingApplyRefused('document_not_final');
        }
        $contract = Contract::withTrashed()->lockForUpdate()->findOrFail($contractId);
        $document = SignableDocument::query()->lockForUpdate()->findOrFail($documentId);
        if (! in_array($document->kind, ['agreement', 'change_order'], true) || ! $document->isFinal() || (int) $document->contract_id !== (int) $contract->id) {
            throw new BillingApplyRefused('document_not_final');
        }

        return [$contract, $document];
    }

    /** The contract still stands with the client it was sent for, and the frozen lines are the ones hashed. */
    private function checkEvidence(Contract $contract, SignableDocument $document): void
    {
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
        // One-step: generate() stores rendered_lines_sha256 = sha256 of the JSON it
        // stores. Two-step: it stores the acceptance's lines_sha256 and writes
        // rendered_lines as encode(decode(acceptance bytes)). generate() refuses unless
        // sha256(acceptance bytes) equals that hash, and the acceptance bytes are
        // themselves encode(decode(proposal bytes)) whose hash matched, so the
        // re-encoding is a fixed point and the agreement's bytes hash the same
        // (this relies on the json column keeping the bytes written, as MariaDB's
        // text-backed JSON and SQLite do).
        // A two-step test (test_two_step_agreement_applies) proves it on the code.
        if (! $this->hashMatches($document)) {
            throw new BillingApplyRefused('rendered_lines_hash_mismatch');
        }
    }

    private function checkOnlyFinalAgreement(Contract $contract): void
    {
        $finals = SignableDocument::query()->where('contract_id', $contract->id)->where('kind', 'agreement')->lockForUpdate()->get()
            ->filter(fn (SignableDocument $other) => $other->isFinal());
        if ($finals->count() !== 1) {
            throw new BillingApplyRefused('multiple_final_documents');
        }
    }

    /** The document a change order was made from, once the chain is sound and billing for that document is applied. */
    private function appliedParent(Contract $contract, SignableDocument $document, bool $newestOnly): SignableDocument
    {
        $chain = ChangeOrderChain::locked($contract->id);
        try {
            $finals = $chain->finals();
            $parent = $chain->parentOf($document);
        } catch (ChangeOrderRefused $refusal) {
            throw new BillingApplyRefused($refusal->getMessage());
        }
        if ($newestOnly && end($finals)->id !== $document->id) {
            throw new BillingApplyRefused('chain_not_newest');
        }
        if (! self::isApplied($contract->id, $parent->id)) {
            throw new BillingApplyRefused('chain_parent_not_applied');
        }

        return $parent;
    }

    /** Is billing for this document applied now: is APPLIED the newest of its APPLIED and RESTORED records? */
    private static function isApplied(int $contractId, int $documentId): bool
    {
        return self::rowsFor($contractId, [self::APPLIED, self::RESTORED], $documentId)->last()?->action === self::APPLIED;
    }

    private function laterApplied(int $contractId, SignableDocument $document): bool
    {
        foreach (ChangeOrderChain::locked($contractId)->after($document) as $later) {
            if (self::isApplied($contractId, $later->id)) {
                return true;
            }
        }

        return false;
    }

    private function parentLines(SignableDocument $parent): array
    {
        if (! $this->hashMatches($parent)) {
            throw new BillingApplyRefused('change_order_parent_hash_mismatch');
        }

        return $this->frozenLines($parent);
    }

    private function hashMatches(SignableDocument $document): bool
    {
        $raw = $document->getRawOriginal('rendered_lines');

        return is_string($raw) && is_string($document->rendered_lines_sha256) && hash_equals($document->rendered_lines_sha256, hash('sha256', $raw));
    }

    private function compare(array $parentLines, array $lines): array
    {
        try {
            return (new ChangeOrderDiff)->compare($parentLines, $lines);
        } catch (ChangeOrderRefused $refusal) {
            throw new BillingApplyRefused($refusal->getMessage());
        }
    }

    /** A change order is applied whole or not at all. */
    private function refuseWhatSigningCannotApply(array $diff): void
    {
        foreach ($diff['not_applied'] as $item) {
            throw new BillingApplyRefused(match (true) {
                $item['change'] === 'added' => 'line_added_needs_staff',
                $item['change'] === 'removed' => 'line_removed_needs_staff',
                $item['field'] === 'sku_volume_tiers' => 'change_unappliable_volume_tiers',
                default => 'change_unappliable_quantity_type',
            });
        }
    }

    /**
     * Stricter than the price needs: ProfileValues::of() writes the signed price of
     * a storage line onto the line, so a card that moved later does not change what
     * an applied line bills. Where the change order added a line, or changed a
     * line's rate, rate bands, quantity basis or card, the signed card must be the
     * one volumeCard() gives for that line today; a line signed with no card passes
     * only while it gives none. It reads the line's signed bands and basis and
     * the product; compare() has refused a line whose product changed. Not checked:
     * unchanged and removed lines, and a changed line where none of those four
     * changed.
     */
    private function refuseStaleVolumeCards(array $diff): void
    {
        foreach ($diff['lines'] as $change) {
            $line = $change['becomes'];
            if ($change['change'] !== 'added' && array_intersect(['unit_price', 'pricing_tiers', 'quantity_type', 'sku_volume_tiers'], array_keys($change['fields'])) === []) {
                continue;
            }
            // Read under lock: a plain read here could be older than the locks this transaction waited for.
            $sku = $this->sku($line['sku_id'] ?? null) === null ? null
                : Sku::query()->with(['backupStorageTiers' => fn ($tiers) => $tiers->sharedLock()])->sharedLock()->find($line['sku_id']);
            $now = SigningService::volumeCard($line['pricing_tiers'], QuantityType::from($line['quantity_type']), $sku);
            if (! (new ChangeOrderDiff)->same('sku_volume_tiers', $line['sku_volume_tiers'] ?? null, $now)) {
                throw new BillingApplyRefused('change_unappliable_volume_tiers');
            }
        }
    }

    /** The contract's one active profile, locked, with no billing run due. */
    private function lockProfile(Contract $contract, SignableDocument $document): RecurringInvoiceProfile
    {
        $profiles = RecurringInvoiceProfile::query()->where('contract_id', $contract->id)->orderBy('id')->lockForUpdate()->get();
        if ($profiles->count() !== 1) {
            throw new BillingApplyRefused('profile_count');
        }
        $profile = $profiles->first();
        if (! $profile->is_active) {
            throw new BillingApplyRefused('profile_inactive');
        }
        // A profile with a billing run due (next_run_date on or before today, by
        // today() in the app timezone, as BillingService's due() scope reads it) is
        // refused. Wider than due(): it does not look at the contract's status or
        // billing source. A run cannot be pricing from these lines meanwhile:
        // BillingService::generateInvoice() locks the contract, the profile and its
        // lines in this same order, so it waits for this transaction and then reads
        // what was written here, or this one waits for it and then reads the profile
        // as it left it. When it billed, next_run_date may no longer be due, and
        // last_run_date is what refuses the apply (invoicedSinceSent()). Nothing
        // re-tries an apply refused here by itself; an admin can re-run it once no
        // run is due.
        // next_run_date is NOT NULL in the schema.
        if ($profile->next_run_date->toDateString() <= today()->toDateString()) {
            throw new BillingApplyRefused('billing_run_due');
        }
        if ($document->sent_at === null) {
            throw new BillingApplyRefused('sent_at_missing');
        }

        return $profile;
    }

    private function invoicedSinceSent(RecurringInvoiceProfile $profile, SignableDocument $document): bool
    {
        return $profile->last_run_date !== null && $profile->last_run_date->toDateString() >= $document->sent_at->toDateString();
    }

    /**
     * What a change order writes at signing: on each changed line, the values
     * ProfileValues::of() gives differently for it than for its parent's line, on
     * the profile row the parent's line pairs with. Only the values
     * ProfileValues::of() names are compared. One that differs from the parent's
     * refuses the whole apply when the change order changes a value of the same
     * DRIFT_GROUPS group on that line; any other is left alone and listed. Any
     * other hand edit is kept and not listed. An edited product or quantity basis
     * refuses in pair(), and so does an edited description on a line that
     * source_profile_line_id does not link.
     *
     * @param  array<int, array{0: array, 1: array}>  $pairs  the parent's lines with their profile rows
     * @return array{0: array<int, array>, 1: list<array{line: string, field: string, signed: mixed, profile: mixed}>}
     */
    private function changeOrderWrites(array $pairs, array $diff): array
    {
        // compare() has refused a repeated position in either document.
        $changed = array_column($diff['lines'], null, 'position');
        $writes = [];
        $leftAlone = [];
        foreach ($pairs as [$line, $row]) {
            $change = $changed[(int) $line['sort_order']] ?? null;
            $signed = ProfileValues::of($line);
            // By value, not by the document's field names: a new flat rate on a storage line also changes the bands that hold it.
            $fields = $change === null ? [] : $this->differences(ProfileValues::of($change['becomes']), $signed);
            $drift = $this->differences($signed, $row);
            foreach (self::DRIFT_GROUPS as $group) {
                foreach (array_intersect($group, array_keys($drift)) as $field) {
                    if (array_intersect($group, array_keys($fields)) !== []) {
                        throw new BillingApplyRefused('change_order_profile_drifted', ['line' => (string) $line['description'], 'field' => $field]);
                    }
                    $leftAlone[] = ['line' => (string) $line['description'], 'field' => $field, 'signed' => $signed[$field], 'profile' => $drift[$field]];
                }
            }
            if ($fields !== []) {
                $writes[(int) $row['id']] = array_intersect_key(ProfileValues::of($change['becomes']), $fields);
            }
        }

        return [$writes, $leftAlone];
    }

    /** The profile row's own value for each field that does not mean what was signed. */
    private function differences(array $signed, array $row): array
    {
        $row = ProfileValues::ofRow($row);

        return array_filter(array_intersect_key($row, $signed), fn (mixed $value, string $field) => ! (new ChangeOrderDiff)->same($field, $signed[$field], $value), ARRAY_FILTER_USE_BOTH);
    }

    /** @param  array<int, array>  $writes  profile line id => values */
    private function write(Contract $contract, SignableDocument $document, RecurringInvoiceProfile $profile, ?int $actorUserId, array $before, array $writes, array $extra): void
    {
        foreach ($writes as $id => $values) {
            DB::table('recurring_invoice_profile_lines')->where('id', $id)->update(ProfileValues::columns($values) + ['updated_at' => now()]);
        }
        ContractActivity::create([
            'contract_id' => $contract->id, 'user_id' => $actorUserId, 'action' => self::APPLIED,
            'changes' => [
                'document_id' => $document->id, 'document_version' => $document->version,
                'client_id' => (int) $contract->client_id, 'profile_id' => $profile->id,
                'before' => $before, 'after' => $this->profileRows($profile->id),
            ] + $extra,
            'created_at' => now(),
        ]);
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
     * Put a profile's lines back to the `before` rows of a document's newest
     * apply record, by UPDATE on each id. A line added since is not looked at and
     * stays, and so do licence types stored outside the line's own columns. Refuses
     * (writing nothing) when any id is gone or any line no longer equals the
     * recorded `after` (card change 3) as normal() compares them, and while a later
     * document in the chain is applied. After a restore only an admin's re-run
     * applies the document again.
     * The service checks isAdmin() on the user it is given; it does not
     * authenticate that user (the console command takes a typed id).
     *
     * @return string restored|refused:<reason>
     */
    public function restore(SignableDocument $document, User $user): string
    {
        if (! $user->isAdmin()) {
            return 'refused:restore_forbidden';
        }
        try {
            return DB::transaction(function () use ($document, $user): string {
                if ($document->contract_id === null) {
                    throw new BillingApplyRefused('restore_record_missing');
                }
                // The contract first, as apply() does, so the two wait for each other.
                Contract::withTrashed()->whereKey($document->contract_id)->lockForUpdate()->firstOrFail();
                $records = self::rowsFor($document->contract_id, self::APPLIED, $document->id)
                    ->concat(self::rowsFor($document->contract_id, self::RESTORED, $document->id))->sortBy('id')->values();
                foreach ($records as $index => $row) {
                    if ($row->action !== ($index % 2 === 0 ? self::APPLIED : self::RESTORED)) {
                        throw new BillingApplyRefused('restore_record_missing');
                    }
                }
                $newest = $records->last();
                if ($newest === null) {
                    throw new BillingApplyRefused('restore_record_missing');
                }
                if ($newest->action === self::RESTORED) {
                    throw new BillingApplyRefused('restore_already_done');
                }
                if ($this->laterApplied($document->contract_id, $document)) {
                    throw new BillingApplyRefused('restore_later_apply_stands');
                }
                $record = $newest->changes;
                $profileId = (int) $record['profile_id'];
                // The recorded profile must still be this contract's (nothing reassigns
                // profile.contract_id today; this keeps a restore off another contract's lines).
                $owner = RecurringInvoiceProfile::query()->whereKey($profileId)->lockForUpdate()->value('contract_id');
                if ($owner === null || (int) $owner !== (int) $document->contract_id) {
                    throw new BillingApplyRefused('restore_profile_moved');
                }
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
                    'changes' => ['document_id' => $document->id, 'profile_id' => $profileId, 'applied_record_id' => $newest->id],
                    'created_at' => now(),
                ]);

                return 'restored';
            });
        } catch (BillingApplyRefused $refusal) {
            return 'refused:'.$refusal->reason;
        }
    }

    /**
     * Compare stored rows by value: JSON round-trip, scalars as strings. The
     * description is compared as text, exactly, spaces included: "365" edited to
     * "365.0" is a change. In every other column a plain decimal is compared digit by
     * digit, without zeros that do not count. Rate bands are one text and are compared
     * as stored, numbers inside included. Without updated_at: restoring a later
     * document moves it and puts every value back.
     */
    private static function normal(array $row): array
    {
        unset($row['updated_at']);
        $row = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        ksort($row);

        foreach ($row as $column => $value) {
            $row[$column] = match (true) {
                $value === null => null,
                $column === 'description' => (string) $value,
                is_bool($value) => $value ? '1' : '0',
                is_array($value) => json_encode($value),
                default => (string) (new ChangeOrderDiff)->number($value),
            };
        }

        return $row;
    }

    /** The reason of this document's newest refusal row, when nothing has applied since. */
    public static function refusalFor(SignableDocument $document): ?string
    {
        $latest = self::latest($document, [self::REFUSED, self::APPLIED]);

        return $latest?->action === self::REFUSED ? (string) ($latest->changes['reason'] ?? 'unknown') : null;
    }

    /**
     * Should this final document's billing have a result, and is none recorded? The
     * process can stop between the signature and the apply, or the refusal record can
     * fail to write, so the missing record is itself the sign. It is also true for a
     * document that became final while a switch was off, once both are on. Worked out
     * from what is stored: nothing is written or logged. A restored document has its
     * APPLIED record, so it has a result.
     */
    public static function resultMissing(SignableDocument $document): bool
    {
        return self::switchedOn($document) && self::latest($document, [self::APPLIED, self::REFUSED]) === null;
    }

    /** What staff can do about that refusal, where the signing card says more than its reason. */
    public static function refusalHelpFor(SignableDocument $document): ?string
    {
        return match (self::refusalFor($document)) {
            'billing_run_due' => 'Billing was not changed because a billing run was due for this profile. Once no billing run is due for it, an administrator can apply the signed values with signing:apply-billing. First make sure the profile has the same lines as the signed document, with the same products, quantity basis and wording. The command lists every change before it writes anything.',
            'change_order_profile_drifted' => self::driftHelp(self::latest($document, [self::REFUSED])->changes),
            default => null,
        };
    }

    private static function driftHelp(array $refusal): string
    {
        return 'The recurring profile no longer matches the signed document this change order was made from on '.($refusal['line'] ?? '').', '.ChangeOrderDiff::staffName($refusal['field'] ?? '')
            .'. An administrator can re-run billing for this change order (signing:apply-billing). First make sure the profile has the same lines as this signed change order, with the same products, quantity basis and wording.';
    }

    /** The left_alone list of an applied change order (see changeOrderWrites()), in words for the signing card. */
    public static function leftAloneFor(SignableDocument $document): ?string
    {
        $latest = self::latest($document, [self::APPLIED, self::RESTORED]);
        if ($latest?->action !== self::APPLIED || empty($latest->changes['left_alone'])) {
            return null;
        }

        return 'Billing applied. These profile values already differed from what was signed and were left as they are: '
            .implode('; ', array_map(fn (array $item) => $item['line'].', '.ChangeOrderDiff::staffName($item['field'])
                .': signed '.ProfileValues::text($item['field'], $item['signed']).', profile '.ProfileValues::text($item['field'], $item['profile']), $latest->changes['left_alone'])).'.';
    }

    /** What a restore did, for the signing card, while it is the newest of this document's applied and restored rows. */
    public static function undoneFor(SignableDocument $document): ?string
    {
        $latest = self::latest($document, [self::APPLIED, self::RESTORED]);
        if ($latest?->action !== self::RESTORED) {
            return null;
        }

        return 'Billing for this document was undone on '.$latest->created_at->toAppTz()->format('M j, Y')
            .'. Each recurring profile line that this document had changed was put back to its values from before. No line was removed from the profile. Invoices already made are not changed.';
    }

    /** This document's newest row with one of these actions. For display: read without a lock. */
    private static function latest(SignableDocument $document, array $actions): ?ContractActivity
    {
        if ($document->contract_id === null) {
            return null;
        }

        return ContractActivity::query()->where('contract_id', $document->contract_id)
            ->whereIn('action', $actions)->orderByDesc('id')->get()
            ->first(fn (ContractActivity $row) => is_array($row->changes) && (int) ($row->changes['document_id'] ?? 0) === $document->id);
    }
}
