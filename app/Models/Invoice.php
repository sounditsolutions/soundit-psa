<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceStatusChangeSource;
use App\Enums\PushRecordOutcome;
use App\Support\InvoiceStatusChangeContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Invoice extends Model
{
    use SoftDeletes;

    /**
     * The statuses staff may push to a billing backend by hand. The one set
     * behind isManuallyPushable() (show-page button, bulk 'push') and
     * hasManuallyPushableStatus() (the single push-qbo / push-stripe routes).
     *
     * @var list<InvoiceStatus>
     */
    public const MANUALLY_PUSHABLE_STATUSES = [InvoiceStatus::Draft, InvoiceStatus::PendingSync, InvoiceStatus::Posted];

    /**
     * What the writer about to save this instance wants recorded about the
     * status move it is making (#1173). Set immediately before the save;
     * InvoiceObserver consumes it and clears it, so it cannot leak onto a
     * later, unrelated write of the same instance.
     *
     * NOT persisted and deliberately not $fillable — it is execution context,
     * not an attribute, and must never be settable from request input.
     */
    public ?InvoiceStatusChangeContext $statusChangeContext = null;

    protected $fillable = [
        'halo_id',
        'client_id',
        'contract_id',
        'profile_id',
        'invoice_number',
        'invoice_date',
        'due_date',
        'subtotal',
        'tax',
        'total',
        'total_cost',
        'margin',
        'pre_void_subtotal',
        'pre_void_tax',
        'pre_void_total',
        'pre_void_total_cost',
        'pre_void_margin',
        'status',
        'qbo_invoice_id',
        'qbo_doc_number',
        'qbo_synced_at',
        'qbo_sync_error',
        'stripe_invoice_id',
        'stripe_invoice_url',
        'stripe_synced_at',
        'stripe_sync_error',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'invoice_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'margin' => 'decimal:2',
            'pre_void_subtotal' => 'decimal:2',
            'pre_void_tax' => 'decimal:2',
            'pre_void_total' => 'decimal:2',
            'pre_void_total_cost' => 'decimal:2',
            'pre_void_margin' => 'decimal:2',
            'qbo_synced_at' => 'datetime',
            'stripe_synced_at' => 'datetime',
        ];
    }

    // ── Relations ──

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoiceProfile::class, 'profile_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order');
    }

    /** Every recorded status move on this invoice, newest first (#1173). */
    public function statusChangeLogs(): HasMany
    {
        return $this->hasMany(InvoiceStatusChangeLog::class)->latest('created_at');
    }

    /**
     * The most recent status move QuickBooks caused (#1173).
     *
     * Eager-load this wherever qboOwedBalance() is read across a collection —
     * the portal invoice list does — or it is one query per row.
     */
    public function latestQboStatusChange(): HasOne
    {
        // The source filter MUST live inside ofMany()'s closure, not on the
        // relation. Laravel builds the MAX(id) sub-query from a fresh query on
        // the related model, so a where() applied outside it never reaches the
        // sub-select: the aggregate would pick the newest row of ANY source and
        // the outer filter would then drop it, resolving this relation to null
        // the moment a staff write, a push job or the Stripe pull logs a status
        // after a QBO pull — silently removing the client's partial-balance note
        // while the invoice is still payable and billing them the full total.
        return $this->hasOne(InvoiceStatusChangeLog::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->where('source', InvoiceStatusChangeSource::QboPull),
        );
    }

    // ── Scopes ──

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::Draft);
    }

    public function scopeSynced(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::Synced);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::Paid);
    }

    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->whereNotIn('status', [InvoiceStatus::Paid, InvoiceStatus::Void]);
    }

    public function scopeForClient(Builder $query, int $clientId): Builder
    {
        return $query->where('client_id', $clientId);
    }

    /**
     * Invoices awaiting payment (posted or synced to the billing backend).
     * Mirrors the "Outstanding" dashboard stat and list filter.
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', [InvoiceStatus::Posted, InvoiceStatus::Synced]);
    }

    /**
     * Posted invoices whose due date has passed. Kept in lockstep with the
     * isOverdue() accessor so the list filter matches the "Overdue" badge.
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', InvoiceStatus::Posted)
            ->whereNotNull('due_date')
            ->where('due_date', '<', now());
    }

    /**
     * Apply an invoice-list status filter value to the query. Routes the
     * derived filters ("outstanding", "overdue") to their scopes and falls
     * back to an exact status match for concrete statuses. Mirrors the values
     * exposed by InvoiceStatus::filterOptions().
     */
    public function scopeStatusFilter(Builder $query, string $status): Builder
    {
        return match ($status) {
            'outstanding' => $query->outstanding(),
            'overdue' => $query->overdue(),
            default => $query->where('status', $status),
        };
    }

    // ── Accessors ──

    public function getFormattedTotalAttribute(): string
    {
        return '$'.number_format((float) $this->total, 2);
    }

    /**
     * True when this invoice was voided and carries a pre-void snapshot of
     * its original amounts. On void the live money fields are zeroed so
     * aggregates exclude voided invoices structurally; the originals move to
     * pre_void_* columns (see InvoiceVoidService). The detail view uses this
     * to show the originals alongside an explicit "voided" banner.
     */
    public function isVoidWithSnapshot(): bool
    {
        return $this->status === InvoiceStatus::Void && $this->pre_void_total !== null;
    }

    /** Original pre-void value for voided invoices, live value otherwise. */
    public function getDisplaySubtotalAttribute(): ?string
    {
        return $this->isVoidWithSnapshot() ? $this->pre_void_subtotal : $this->subtotal;
    }

    public function getDisplayTaxAttribute(): ?string
    {
        return $this->isVoidWithSnapshot() ? $this->pre_void_tax : $this->tax;
    }

    public function getDisplayTotalAttribute(): ?string
    {
        return $this->isVoidWithSnapshot() ? $this->pre_void_total : $this->total;
    }

    public function getDisplayTotalCostAttribute(): ?string
    {
        return $this->isVoidWithSnapshot() ? $this->pre_void_total_cost : $this->total_cost;
    }

    public function getDisplayMarginAttribute(): ?string
    {
        return $this->isVoidWithSnapshot() ? $this->pre_void_margin : $this->margin;
    }

    public function getDisplayNumberAttribute(): string
    {
        return $this->invoice_number;
    }

    public function getIsEditableAttribute(): bool
    {
        if (! in_array($this->status, [InvoiceStatus::Draft, InvoiceStatus::Synced, InvoiceStatus::Posted])) {
            return false;
        }

        // Stripe-synced invoices are not editable (no update path yet)
        if ($this->stripe_invoice_id) {
            return false;
        }

        return true;
    }

    /**
     * Whether staff may push this invoice to a billing backend by hand (the
     * show-page button and the bulk 'push' action): a Draft, Pending Sync or
     * Posted invoice that carries NO backend id. Posted covers the invoice a
     * portal or prepay order creates as Posted and strands when its own push
     * fails. An invoice holding either id is already linked upstream and is
     * not offered or pushed by hand. Server-side, InvoiceController refuses
     * either id on push-qbo and a QBO id on push-stripe; a Stripe id on
     * push-stripe is refused by StripeSyncService::pushInvoiceToStripe(), not
     * by the controller. Synced, Paid and Void are never offered. The
     * per-backend conditions (mapping, configuration) are the caller's.
     */
    public function isManuallyPushable(): bool
    {
        return $this->hasManuallyPushableStatus()
            && ! $this->qbo_invoice_id
            && ! $this->stripe_invoice_id;
    }

    /**
     * The status half of isManuallyPushable(), on its own: whether this
     * invoice's status is one staff may push by hand (Draft, Pending Sync or
     * Posted). The single push-qbo / push-stripe routes check it after their
     * own id checks, so they and the bulk 'push' action share one set.
     */
    public function hasManuallyPushableStatus(): bool
    {
        return in_array($this->status, self::MANUALLY_PUSHABLE_STATUSES, true);
    }

    public function isOverdue(): bool
    {
        return $this->status === InvoiceStatus::Posted
            && $this->due_date !== null
            && $this->due_date->isPast();
    }

    /**
     * True when this invoice may be marked Paid by hand.
     *
     * Manual payment recording exists for standalone (no-backend) invoices:
     * a Posted invoice whose payment can never arrive via Stripe/QBO sync
     * because it carries no billing-backend link. For a backend-synced
     * invoice the backend is the system of record for payment — marking it
     * Paid in PSA would desync the two — so those are excluded and the
     * operator uses "Refresh from Stripe/QBO" instead. Draft (not yet issued),
     * Void (terminal), and Paid (already) are likewise never eligible.
     *
     * The single source of truth consulted by the detail view, the single
     * mark-paid action, and the bulk action so they cannot disagree.
     */
    public function canMarkPaid(): bool
    {
        return $this->status === InvoiceStatus::Posted
            && $this->qbo_invoice_id === null
            && $this->stripe_invoice_id === null;
    }

    /**
     * The audit row proving QuickBooks says LESS than this invoice's total is
     * still owed — i.e. a part payment QBO has recorded and the PSA has no
     * column for (#1173, T-22802).
     *
     * The PSA stores no balance/amount-paid on invoices (whether it should is
     * Charlie's call, deferred on T-22802), so the last QBO-sourced status
     * move is the only place that number exists. Returning the LOG ROW rather
     * than a bare float is deliberate: the balance is as-of that row's
     * created_at and can be up to one pull cycle stale, so any surface showing
     * the amount can — and the portal does — show the date beside it. A number
     * with no date would read as current when it is not.
     *
     * Null unless the invoice is still payable (a re-paid or voided invoice
     * has no outstanding partial to report), the row carries a balance, and
     * that balance is a genuine partial: above zero and below the total.
     */
    public function qboPartialBalanceLog(): ?InvoiceStatusChangeLog
    {
        if (! $this->status->isClientPayable()) {
            return null;
        }

        $log = $this->latestQboStatusChange;

        if ($log === null || $log->qbo_balance === null) {
            return null;
        }

        $balance = (float) $log->qbo_balance;

        return ($balance > 0 && $balance < (float) $this->total) ? $log : null;
    }

    /**
     * Whether the portal's Pay Online for THIS invoice mints a BenjiPays
     * applied link (#2065) rather than opening the Stripe hosted page.
     *
     * All three must hold: the admin toggle is on (and a key is stored),
     * the invoice carries a QuickBooks id (the applied link is addressed by
     * it), and the status is client-payable. Every Blade surface and the
     * portal action read this one predicate, so "toggle off" or "no QBO id"
     * is Stripe on all of them at once.
     */
    public function paysOnlineViaBenjiPays(): bool
    {
        return $this->qbo_invoice_id !== null
            && trim((string) $this->qbo_invoice_id) !== ''
            && $this->status->isClientPayable()
            && \App\Support\BenjiPaysConfig::payOnlineEnabled();
    }

    /**
     * Atomically record a billing-backend push result at the invoice row.
     *
     * The single guarded write-point every push writer funnels through — QBO
     * create AND update, Stripe create — so no push can clobber a terminal
     * state a concurrent writer committed while the backend API call was in
     * flight. The row is re-read under lock, so this re-check serialises with
     * InvoiceService::markPaid()'s own locked check: psa-946hr's rule that
     * EVERY financial-status writer sharing the invariant re-checks at the
     * write, not only the newest one.
     *
     * Two terminal states are protected, each a different way (psa-8yhp):
     *
     * - Paid (manual Mark-as-Paid won the race): status is preserved, not
     *   overwritten back to Synced. The backend id in $attributes is still
     *   recorded, so the external invoice is not orphaned — a Paid invoice
     *   legitimately carries a backend id (exactly how backend-synced-then-paid
     *   invoices look), and its live tax/total are legitimate too.
     *
     * - Void (a void committed mid-push): status is preserved AND every
     *   reportable money field (subtotal/tax/total/total_cost/margin) is dropped
     *   from the write. InvoiceVoidService has already zeroed those and
     *   snapshotted the originals into pre_void_*, so aggregates exclude the
     *   invoice structurally; writing the backend's live tax/total back would
     *   re-inflate a voided invoice and silently re-enter it into Outstanding /
     *   profitability totals while it still reads as Void (psa-la350 R2). The
     *   backend id/url/timestamp are still recorded, so the external invoice is
     *   flagged for reconciliation, not orphaned — PSA Void state and backend
     *   state cannot silently diverge.
     *
     * This locked write is also the Stripe push's send/result AUTHORIZATION
     * boundary (psa-bl36l R5): pushInvoiceToStripe() calls it BEFORE any client
     * email and consults the return value — and InvoiceVoidService locks this
     * same row — so "void committed before the boundary" means compensation and
     * no email, while "void committed after the boundary" reads the id recorded
     * here and propagates the void upstream itself. An unlocked fresh() check
     * cannot provide that ordering; this is the seam that does.
     *
     * @param  array<string, mixed>  $attributes  Backend ids/tax/timestamps to persist. The `status` key is managed here, not by the caller.
     * @param  bool  $transitionToSynced  CREATE (true) transitions a live invoice to Synced; UPDATE/re-push (false) keeps the current status. Terminal Paid/Void are preserved regardless.
     * @return PushRecordOutcome Recorded (live row, full result written), RowVoided (money/URL/error-clear dropped; the caller must compensate and never email), or DuplicateId (NOTHING written; the caller must void its own just-created upstream invoice). QBO callers ignore the return value.
     */
    public function recordPushResult(array $attributes, bool $transitionToSynced = true): PushRecordOutcome
    {
        return DB::transaction(function () use ($attributes, $transitionToSynced) {
            $locked = static::whereKey($this->getKey())->lockForUpdate()->first();

            // A concurrent push already recorded a DIFFERENT Stripe invoice id
            // (two pushes admitted before either recorded): this attempt's
            // created object is a duplicate the row must never point at. Write
            // NOTHING — the id, the URL, and any per-cause divergence error on
            // the row belong to the winning attempt's chain (psa-bl36l R6;
            // re-pointing the link is how a paid divergence for the first id
            // lost its only anchor in the R5 security repro). Stripe-only by
            // design: QBO's UPDATE path re-records the SAME id, its CREATE
            // flow never races itself today, and widening this guard would
            // silently change QBO semantics this bead has not proven.
            $incomingStripeId = $attributes['stripe_invoice_id'] ?? null;
            if ($incomingStripeId !== null
                && $locked->stripe_invoice_id !== null
                && $locked->stripe_invoice_id !== $incomingStripeId) {
                $this->setRawAttributes($locked->getAttributes(), true);
                $this->syncOriginal();

                return PushRecordOutcome::DuplicateId;
            }

            $isVoid = $locked->status === InvoiceStatus::Void;

            if ($isVoid) {
                // Never re-inflate a zeroed, voided invoice — drop every
                // reportable money field. Also (psa-bl36l R4/B): never store a
                // live hosted payment URL on a void row (a push that finalized
                // just as the void committed must not leave a payable link the
                // client can reach), and never clear a divergence sync error a
                // void propagation recorded. The backend id/timestamp are still
                // recorded below so the external invoice is flagged, not orphaned.
                unset(
                    $attributes['subtotal'],
                    $attributes['tax'],
                    $attributes['total'],
                    $attributes['total_cost'],
                    $attributes['margin'],
                    $attributes['stripe_sync_error'],
                    $attributes['qbo_sync_error'],
                );
                if (array_key_exists('stripe_invoice_url', $attributes)) {
                    $attributes['stripe_invoice_url'] = null;
                }
            } elseif ($transitionToSynced && $locked->status !== InvoiceStatus::Paid) {
                $attributes['status'] = InvoiceStatus::Synced;
            }

            $locked->update($attributes);

            // Keep the caller's in-memory model consistent with the committed row.
            $this->setRawAttributes($locked->getAttributes(), true);
            $this->syncOriginal();

            return $isVoid ? PushRecordOutcome::RowVoided : PushRecordOutcome::Recorded;
        });
    }

    /**
     * Apply a billing-backend STATUS-PULL result under a row lock, refusing to
     * re-inflate a locally voided invoice (psa-qfhc5).
     *
     * The pull writers (QboSyncService::syncInvoiceStatusFromQbo,
     * StripeSyncService::syncInvoiceStatusFromStripe) check status BEFORE the
     * vendor GET, then write the read-back tax/total — and possibly status=Paid
     * (QBO Balance==0 / Stripe "paid") — AFTER the network round-trip. A local
     * InvoiceVoidService::void() committing mid-round-trip would otherwise be
     * re-inflated: its zeroed money re-entered into sum-safe aggregates, or its
     * Void flipped to Paid. This mirrors the push-path guard (recordPushResult):
     * re-read the row under lock and, when the committed row is Void, drop every
     * reportable money field AND any status write — the void service has already
     * zeroed the money, snapshotted the originals into pre_void_*, and "PSA wins
     * for void". The *_synced_at stamp is kept (the vendor WAS contacted), but a
     * *_sync_error CLEAR is dropped on a Void row (psa-bl36l MF8): a refused pull
     * converged nothing, so it must not erase a divergence error a concurrent
     * void propagation recorded.
     *
     * $context (#1173) is what the caller wants the resulting
     * invoice_status_change_logs row to say — the QBO balance that justified a
     * revert, in particular. It is attached to the LOCKED instance, not to
     * $this, because the locked instance is the one whose save fires
     * InvoiceObserver; and it is attached inside the transaction, so the audit
     * row and the status write commit together or not at all. On a Void row the
     * status write is dropped, no status change fires, and no log row is
     * written — correctly: nothing moved.
     *
     * @param  array<string, mixed>  $attributes  Read-back money/status/provenance to persist.
     * @return bool true if the locked row was Void — money and status were dropped,
     *              and the caller MUST skip any dependent line-amount write.
     */
    public function recordStatusPullResult(array $attributes, ?InvoiceStatusChangeContext $context = null): bool
    {
        return DB::transaction(function () use ($attributes, $context) {
            $locked = static::whereKey($this->getKey())->lockForUpdate()->first();
            $locked->statusChangeContext = $context;

            $isVoid = $locked->status === InvoiceStatus::Void;

            if ($isVoid) {
                unset(
                    $attributes['subtotal'],
                    $attributes['tax'],
                    $attributes['total'],
                    $attributes['total_cost'],
                    $attributes['margin'],
                    $attributes['status'],
                    // psa-bl36l MF8: a refused stale pull converged NOTHING, so it
                    // must not clear a sync error. The pull writers set
                    // *_sync_error => null on the happy path; keeping that on a
                    // Void row would erase a divergence signal a concurrent void
                    // propagation (voidInvoiceInStripe / voidInvoiceInQbo) just
                    // recorded — the exact audit TOCTOU that hides a paid-but-voided
                    // invoice. Preserve whatever error is already on the row.
                    $attributes['stripe_sync_error'],
                    $attributes['qbo_sync_error'],
                );
            }

            $locked->update($attributes);

            // #1173: a pull that reports a CHANGED balance without moving the
            // status still has to leave a record. InvoiceObserver fires on a
            // status change only, so once an invoice has been reverted to
            // Posted nothing else would ever refresh the number the portal
            // prints as "still owed per QuickBooks" — it would be frozen at the
            // revert-time figure for ever. Written here, inside the same
            // transaction as the write it describes, so the pair still commits
            // together or not at all. Dropped on a Void row for the same reason
            // the status write is: nothing moved.
            if ($context !== null && ! $isVoid && ! $locked->wasChanged('status')) {
                InvoiceStatusChangeLog::recordFor($locked, $context);
                // The observer never ran, so nothing consumed the context.
                $locked->statusChangeContext = null;
            }

            // Keep the caller's in-memory model consistent with the committed row.
            $this->setRawAttributes($locked->getAttributes(), true);
            $this->syncOriginal();

            return $isVoid;
        });
    }

    /**
     * Status label for display, accounting for the computed "Overdue" state.
     *
     * Overdue is not a stored status — an unpaid Posted invoice past its due
     * date reads as "Overdue" wherever it is surfaced. Use this (and
     * displayStatusBadgeClass()) instead of $invoice->status->label() so the
     * detail, list, and contract views cannot disagree about billing state.
     */
    public function displayStatusLabel(): string
    {
        return $this->isOverdue() ? 'Overdue' : $this->status->label();
    }

    /** Badge class matching displayStatusLabel(). */
    public function displayStatusBadgeClass(): string
    {
        return $this->isOverdue() ? 'bg-danger' : $this->status->badgeClass();
    }
}
