<?php

namespace App\Models;

use App\Enums\NoteType;
use App\Enums\TicketCategoryChangeSource;
use App\Enums\TicketPriority;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Enums\WhoType;
use App\Support\CheckOutput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ticket extends Model
{
    use HasFactory, SoftDeletes;

    /** Sources of tickets made from a monitoring alert; their description can hold check output. */
    private const MONITORING_ALERT_SOURCES = [TicketSource::Alert, TicketSource::TacticalRmm];

    protected $fillable = [
        'halo_id',
        'client_id',
        'contact_id',
        'parent_ticket_id',
        'assignee_id',
        'created_by',
        'subject',
        'description',
        'description_html',
        'resolution',
        'resolution_ai_drafted',
        'source',
        'source_ref',
        'type',
        'status',
        'priority',
        'priority_order',
        'category',
        'subcategory',
        'category_id',
        'search_keywords',
        'opened_at',
        'responded_at',
        'resolved_at',
        'closed_at',
        'sla_breach_recorded_at',
        'total_pending_minutes',
        'pending_since',
        'due_at',
        'response_due_at',
        'contract_id',
        'total_time_minutes',
        'sla_name',
        'reported_by',
    ];

    /** Set only by the intake writer; ordinary mass assignment cannot change trust. */
    public function isUnverifiedContactIntake(): bool
    {
        return (bool) $this->contact_intake_origin && $this->contact_intake_verified_at === null;
    }

    public function scopeAutomationVisible(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('tickets.contact_intake_origin', false)
            ->orWhereNotNull('tickets.contact_intake_verified_at'));
    }

    public function scopePortalVisible(Builder $query): Builder
    {
        return $query->automationVisible();
    }

    protected function casts(): array
    {
        return [
            'resolution_ai_drafted' => 'boolean',
            // Deliberately NOT fillable: category_source is stamped by
            // TicketObserver::updating() from execution context, so no mass-
            // assignment path (request input, tool input) can forge ownership.
            'category_source' => TicketCategoryChangeSource::class,
            'contact_intake_origin' => 'boolean',
            'contact_intake_verified_at' => 'datetime',
            'status' => TicketStatus::class,
            'priority' => TicketPriority::class,
            'type' => TicketType::class,
            'source' => TicketSource::class,
            'total_pending_minutes' => 'integer',
            'total_time_minutes' => 'integer',
            'opened_at' => 'datetime',
            'responded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'sla_breach_recorded_at' => 'datetime',
            'pending_since' => 'datetime',
            'due_at' => 'datetime',
            'response_due_at' => 'datetime',
        ];
    }

    // ── Mutators ──

    public function setPriorityAttribute($value): void
    {
        $this->attributes['priority'] = $value instanceof TicketPriority ? $value->value : $value;

        $enum = $value instanceof TicketPriority ? $value : TicketPriority::tryFrom($value);
        $this->attributes['priority_order'] = $enum?->sortOrder() ?? 3;
    }

    /**
     * Assignment tracking for description_html (#992): did THIS write supply a
     * rendering? Neither of the two things that look like an answer is one.
     * isDirty() compares VALUES, so an idempotent re-import writing back its
     * own HTML byte-for-byte reads as not dirty. Auth context is worse: the
     * staff MCP surface is bearer-token authenticated with no logged-in user,
     * so it attributes System, and keying on Staff exempts the very surface
     * the incident was remediated through. Only the mutator can see the
     * assignment itself, and it is writer-agnostic — a writer that OWNS a
     * rendering supplies the column from any surface and any auth context.
     * TicketObserver::updating() reads this to decide whether a description
     * rewrite would leave a stale rendering behind.
     *
     * Not set by hydration: Eloquent fills a model from the database through
     * setRawAttributes(), which bypasses mutators. TicketObserver::saved()
     * resets it at the end of EVERY save the model completes — including a
     * non-dirty save, which never fires updating() at all — so the flag cannot
     * outlive the write it describes and latch onto the next one.
     */
    protected bool $descriptionHtmlSupplied = false;

    public function setDescriptionHtmlAttribute($value): void
    {
        $this->descriptionHtmlSupplied = true;
        $this->attributes['description_html'] = $value;
    }

    public function descriptionHtmlWasSupplied(): bool
    {
        return $this->descriptionHtmlSupplied;
    }

    public function forgetSuppliedDescriptionHtml(): void
    {
        $this->descriptionHtmlSupplied = false;
    }

    // ── Relations ──

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'contact_id');
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'ticket_asset')
            ->withPivot('is_primary', 'halo_asset_id')
            ->withTimestamps();
    }

    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'ticket_vendor')
            ->withPivot('linked_by_user_id', 'linked_by_label')
            ->withTimestamps();
    }

    public function primaryAsset(): ?Asset
    {
        return $this->assets->firstWhere('pivot.is_primary', true)
            ?? $this->assets->first();
    }

    /**
     * The structured taxonomy leaf this ticket maps to (so-0ftg). Named
     * categoryNode(), NOT category(), because the legacy free-text `category`
     * string column would otherwise shadow the relation on $ticket->category.
     */
    public function categoryNode(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    /**
     * The shared category payload the ticket-list MCP tools emit per row
     * (psa-717bn), mirroring getTicketDetail's applicable_sop shape: the leaf id
     * plus the full taxonomy path, or nulls when unset. Null-safe; a retired
     * node still resolves its path. Eager-load categoryNode.parent.parent on the
     * list query so pathString() walks the ancestor chain without an N+1.
     */
    public function categoryFields(): array
    {
        $node = $this->categoryNode;

        return [
            'category_id' => $node?->id,
            'category_leaf' => $node?->name,
            'category_path' => $node?->pathString(),
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function parentTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'parent_ticket_id');
    }

    public function childTickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'parent_ticket_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(TicketNote::class)->withTrashed()->orderByDesc('noted_at');
    }

    public function phoneCalls(): HasMany
    {
        return $this->hasMany(PhoneCall::class);
    }

    public function triageRuns(): HasMany
    {
        return $this->hasMany(TriageRun::class)->orderByDesc('created_at');
    }

    public function technicianRuns(): HasMany
    {
        return $this->hasMany(TechnicianRun::class);
    }

    public function latestTriageRun(): HasOne
    {
        return $this->hasOne(TriageRun::class)->latestOfMany();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    // ── Scopes ──

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            TicketStatus::New,
            TicketStatus::InProgress,
            TicketStatus::PendingClient,
            TicketStatus::PendingThirdParty,
        ]);
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereIn('status', [
            TicketStatus::Resolved,
            TicketStatus::Closed,
        ]);
    }

    public function scopeForClient(Builder $query, int $clientId): Builder
    {
        return $query->where('client_id', $clientId);
    }

    public function scopeAssignedTo(Builder $query, int $userId): Builder
    {
        return $query->where('assignee_id', $userId);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereNull('resolved_at')
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->whereNotNull('due_at')->where('due_at', '<', now());
                })->orWhere(function ($q2) {
                    $q2->whereNotNull('response_due_at')
                        ->whereNull('responded_at')
                        ->where('response_due_at', '<', now());
                });
            });
    }

    public function scopeBreaching(Builder $query): Builder
    {
        return $query->open()->overdue();
    }

    /**
     * The search a client gets. For a monitoring-alert ticket whose text has "check" and, anywhere
     * after it, "output", only the description before a plain "Check Output:" can match, and
     * search_keywords, which are written from the whole description, cannot. Without that plain
     * label the description is not searched at all, even when the ticket holds no check output.
     */
    public function scopeClientSearch(Builder $query, ?string $term): Builder
    {
        return $this->scopeSearch($query, $term, forClient: true);
    }

    public function scopeSearch(Builder $query, ?string $term, bool $forClient = false): Builder
    {
        if (! $term) {
            return $query;
        }

        $term = trim($term);

        return $query->where(function (Builder $outer) use ($term, $forClient) {
            // ID-shortcut lookups
            if (preg_match('/^T-?(\d+)$/i', $term, $matches)) {
                $outer->orWhere('id', $matches[1]);
            }
            if (preg_match('/^#(\d+)$/', $term, $matches)) {
                $outer->orWhere('halo_id', $matches[1]);
            }

            // Tokenize for keyword search across subject/description/resolution.
            // Each token must match at least one of those columns (AND across
            // tokens, OR across columns) so multi-word queries narrow results
            // instead of failing to match a single long substring.
            $tokens = self::extractSearchTokens($term);

            if (empty($tokens)) {
                $outer->orWhere('subject', 'like', "%{$term}%");

                return;
            }

            $outer->orWhere(function (Builder $tokensGroup) use ($tokens, $forClient) {
                foreach ($tokens as $token) {
                    $tokensGroup->where(function (Builder $cols) use ($token, $forClient) {
                        $cols->where('subject', 'like', "%{$token}%")
                            ->orWhere(fn (Builder $q) => $forClient
                                ? self::whereClientTextMatches($q, $token)
                                : $q->where('description', 'like', "%{$token}%")->orWhere('search_keywords', 'like', "%{$token}%"))
                            ->orWhere('resolution', 'like', "%{$token}%")
                            ->orWhere('category', 'like', "%{$token}%")
                            ->orWhere('subcategory', 'like', "%{$token}%")
                            ->orWhereExists(function ($sub) use ($token) {
                                $sub->from('ticket_asset')
                                    ->join('assets', 'assets.id', '=', 'ticket_asset.asset_id')
                                    ->whereColumn('ticket_asset.ticket_id', 'tickets.id')
                                    ->where(function ($a) use ($token) {
                                        $a->where('assets.hostname', 'like', "%{$token}%")
                                            ->orWhere('assets.name', 'like', "%{$token}%");
                                    });
                            });
                    });
                }
            });
        });
    }

    /** The description and search_keywords part of clientSearch(). */
    private static function whereClientTextMatches(Builder $query, string $token): void
    {
        $like = "%{$token}%";
        $label = 'check output:';
        // Wider than CheckOutput's label, so a ticket it would cut is never searched whole. Some
        // that it would not cut are left out too.
        $mayHoldOutput = '%check%output%';
        // Empty when the label is not in the text.
        $before = 'substr(description, 1, instr(lower(description), ?) - 1)';

        $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $whole) => $whole
                ->whereNotIn('source', self::MONITORING_ALERT_SOURCES)
                ->orWhereRaw("coalesce(description, '') not like ? and coalesce(description_html, '') not like ?", [$mayHoldOutput, $mayHoldOutput]))
            ->where(fn (Builder $text) => $text->where('description', 'like', $like)->orWhere('search_keywords', 'like', $like))
        )->orWhere(fn (Builder $q) => $q
            ->whereRaw("{$before} like ?", [$label, $like])
            ->whereRaw("{$before} not like ?", [$label, $mayHoldOutput])
        );
    }

    /**
     * Pull keyword tokens out of a free-form search query: lowercase,
     * drop punctuation, drop short/stop words, dedupe.
     *
     * @return list<string>
     */
    private static function extractSearchTokens(string $term): array
    {
        static $stopwords = [
            'the', 'and', 'for', 'are', 'but', 'not', 'with', 'from',
            'this', 'that', 'will', 'when', 'what', 'where', 'have',
            'has', 'had', 'was', 'were', 'can', 'any', 'all', 'its',
            'our', 'you', 'how', 'why', 'who', 'use', 'using',
        ];

        $cleaned = preg_replace('/[^\p{L}\p{N}\s_-]+/u', ' ', mb_strtolower($term, 'UTF-8'));
        $parts = preg_split('/\s+/', trim((string) $cleaned)) ?: [];

        $tokens = array_filter($parts, fn ($t) => mb_strlen($t) >= 3 && ! in_array($t, $stopwords, true));

        return array_values(array_unique($tokens));
    }

    // ── Helpers ──

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * True iff this ticket has had zero human interaction since creation.
     *
     * All of the following must hold:
     *   1. No TicketNote with a non-system note_type (excludes System/StatusChange/AiTriage/Escalation).
     *   2. No portal reply — a note with who_type == EndUser (null author_id, but IS human).
     *   3. responded_at is null.
     *   4. status is still New.
     *
     * Designed to be called AFTER AlertService::resolve() has added its resolve note;
     * that note is NoteType::System (system-generated) and is therefore excluded by gate 1.
     */
    public function isUntouchedByHuman(): bool
    {
        // Gate 3 & 4: quick scalar checks first (no DB query)
        if ($this->responded_at !== null || $this->status !== TicketStatus::New) {
            return false;
        }

        // Gate 1 & 2: query via a fresh hasMany(TicketNote::class) which applies the
        // default global scope and therefore EXCLUDES soft-deleted notes by default.
        // (The notes() relation uses withTrashed() so that already-loaded relation is
        // bypassed here — we want active notes only; trashed notes don't count.)
        $systemTypes = array_map(
            fn (NoteType $t) => $t->value,
            NoteType::systemGenerated(),
        );

        return ! $this->hasMany(TicketNote::class)
            ->where(function ($q) use ($systemTypes) {
                // Gate 1: human note_type
                $q->whereNotIn('note_type', $systemTypes)
                    // Gate 2: portal reply (EndUser who_type)
                    ->orWhere('who_type', WhoType::EndUser->value);
            })
            ->exists();
    }

    public function isOverdue(): bool
    {
        return $this->due_at && now()->gt($this->due_at) && ! $this->resolved_at;
    }

    public function isResponseOverdue(): bool
    {
        return $this->response_due_at && ! $this->responded_at && now()->gt($this->response_due_at);
    }

    public function isSlaBreach(): bool
    {
        return $this->isOverdue() || $this->isResponseOverdue();
    }

    // ── Accessors ──

    /**
     * Editor-only fallback for HTML email bodies; never rewrite either stored column.
     * Existing markdown is returned verbatim, including its formatting whitespace.
     */
    public function getDescriptionForEditingAttribute(): ?string
    {
        if (filled($this->description)) {
            return $this->description;
        }

        if ($this->description_html === null) {
            return $this->description;
        }

        $text = \Soundasleep\Html2Text::convert($this->description_html, ['ignore_errors' => true]);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\S\n]+$/m', '', $text);

        return preg_replace('/\n{3,}/', "\n\n", $text);
    }

    /**
     * Rendered description: prefer pre-rendered HTML (from email), fall back to markdown.
     */
    public function getRenderedDescriptionAttribute(): ?string
    {
        if ($this->description_html) {
            return $this->description_html;
        }

        if ($this->description) {
            return \App\Helpers\MarkdownRenderer::render($this->description);
        }

        return null;
    }

    /** Whether this is a monitoring-alert ticket whose description holds check output. */
    private function holdsCheckOutput(): bool
    {
        return in_array($this->source, self::MONITORING_ALERT_SOURCES, true)
            && (CheckOutput::isIn($this->description) || CheckOutput::isIn($this->description_html));
    }

    /**
     * The description as a client may read it: the stored text, without the check output on a
     * monitoring-alert ticket. Nothing is shown when only the stored rendering has the label,
     * because the output cannot then be found in the plain text.
     */
    public function getClientDescriptionAttribute(): ?string
    {
        if (! $this->holdsCheckOutput()) {
            return $this->description;
        }

        return CheckOutput::isIn($this->description) ? CheckOutput::cut($this->description) : '';
    }

    /** client_description as HTML. A stored rendering is not used when there is output to leave out. */
    public function getClientRenderedDescriptionAttribute(): ?string
    {
        return $this->holdsCheckOutput()
            ? \App\Helpers\MarkdownRenderer::render($this->client_description)
            : $this->rendered_description;
    }

    public function getDisplayIdAttribute(): string
    {
        if ($this->halo_id) {
            return "#{$this->halo_id}";
        }

        return "T-{$this->id}";
    }

    /**
     * Resolve a ticket from an AI-tool or user-supplied reference — the inverse
     * of display_id. Accepts the internal id (8351, "8351", "T-8351") and the
     * display id shown for externally-synced tickets ("#8351" → halo_id). A bare
     * number prefers the internal id and falls back to halo_id, so internal-id
     * callers keep their existing matches while display-number callers stop
     * getting "not found" on synced tickets whose internal id diverges.
     * When $clientId is given, every lookup is scoped to that client.
     */
    public static function resolveReference(int|string $reference, ?int $clientId = null): ?self
    {
        $reference = trim((string) $reference);

        $query = fn (): Builder => static::query()
            ->when($clientId !== null, fn (Builder $q) => $q->where('client_id', $clientId));

        if (preg_match('/^T-?(\d+)$/i', $reference, $matches)) {
            return $query()->where('id', (int) $matches[1])->first();
        }

        if (preg_match('/^#(\d+)$/', $reference, $matches)) {
            return $query()->where('halo_id', (int) $matches[1])->first();
        }

        if (! preg_match('/^\d+$/', $reference)) {
            return null;
        }

        return $query()->where('id', (int) $reference)->first()
            ?? $query()->where('halo_id', (int) $reference)->first();
    }

    public function getFormattedTotalTimeAttribute(): ?string
    {
        // Prefer Halo's ticket-level total, fall back to notes sum
        $minutes = $this->total_time_minutes ?? $this->notes_sum_time_minutes ?? 0;
        if ($minutes <= 0) {
            return null;
        }

        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        if ($hours > 0 && $mins > 0) {
            return "{$hours}h {$mins}m";
        } elseif ($hours > 0) {
            return "{$hours}h";
        }

        return "{$mins}m";
    }

    public function getNetElapsedMinutesAttribute(): int
    {
        $end = $this->resolved_at ?? now();
        $totalMinutes = $this->opened_at ? $this->opened_at->diffInMinutes($end) : 0;

        return max(0, $totalMinutes - ($this->total_pending_minutes ?? 0));
    }
}
