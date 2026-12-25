<?php

namespace App\Services;

use App\Enums\EmailDirection;
use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketPriority;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Enums\WhoType;
use App\Helpers\HtmlSanitizer;
use App\Helpers\MarkdownRenderer;
use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\Agent\Intake\EmailTriageWatch;
use App\Services\Agent\Intake\IntakeDecision;
use App\Services\Agent\Intake\IntakeRouter;
use App\Services\Email\ForwardedEmailParser;
use App\Services\Graph\GraphClient;
use App\Services\Graph\GraphClientException;
use App\Services\Mesh\MeshEmailParser;
use App\Services\Triage\AssetMatcher;
use App\Services\Zorus\ZorusEmailParser;
use App\Support\AgentConfig;
use App\Support\AiConfig;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Soundasleep\Html2Text;

class EmailService
{
    public const ORIGIN_LIVE = 'live';

    public const ORIGIN_BACKFILL = 'backfill';

    // Present while a backfill poll has stopped short of the end of its backlog (see pollMailbox).
    private const BACKFILL_PENDING_KEY = 'graph_poll_backfill_pending';

    private const FREE_EMAIL_DOMAINS = \App\Support\FreeEmailDomains::ALL;

    private const GRAPH_SELECT_FIELDS = 'id,internetMessageId,conversationId,from,toRecipients,ccRecipients,subject,bodyPreview,body,hasAttachments,importance,receivedDateTime,internetMessageHeaders';

    public function __construct(
        private readonly GraphClient $graphClient,
        private readonly TicketService $ticketService,
    ) {}

    /**
     * Poll the mailbox for new emails and import them.
     */
    public function pollMailbox(?string $sinceDate = null): SyncResult
    {
        $result = new SyncResult;

        $mailbox = Setting::getValue('graph_mailbox');
        if (! $mailbox) {
            $result->recordError('No mailbox configured (graph_mailbox setting is empty).');

            return $result;
        }

        $storedCursor = Setting::getValue('graph_last_poll_at');
        // A backfill that stopped short (page limit, or a failure holding the cursor back)
        // left the stored cursor inside its backlog. The scheduled polls that walk the rest
        // of that backlog continue the backfill; they are not live until one reaches the end.
        $backfillPending = Setting::getValue(self::BACKFILL_PENDING_KEY) !== null;
        $origin = $sinceDate === null && $storedCursor !== null && ! $backfillPending
            ? self::ORIGIN_LIVE
            : self::ORIGIN_BACKFILL;
        $unresolved = [];

        $since = $sinceDate
            ?? $storedCursor
            ?? now()->subDays(30)->toIso8601String();

        // Look back from the cursor to catch emails that were created in the DB
        // (by a failed webhook) but never fully processed. The cursor advance at the
        // end of the poll is clamped to this same window, so the two stay in step.
        $lookbackHours = 4;
        $sinceFormatted = Carbon::parse($since)->subHours($lookbackHours)->toIso8601String();

        try {
            $messages = $this->graphClient->getMailboxMessages($mailbox, [
                '$select' => self::GRAPH_SELECT_FIELDS,
                '$filter' => "receivedDateTime ge {$sinceFormatted}",
                '$orderby' => 'receivedDateTime asc',
                '$top' => 50,
            ]);
        } catch (GraphClientException $e) {
            $result->recordError('Graph API error: '.$e->getMessage());

            return $result;
        }

        $lastSuccessfulReceivedAt = null;
        $failures = [];
        $failedGraphIds = [];
        $hitPageLimit = count($messages) >= 2500; // 50 pages * 50 per page

        $seenGraphIds = [];
        $passOneErrors = 0;
        foreach ([1, 2] as $pass) {
            if ($pass === 2) {
                $passOneErrors = $result->errors;
                try {
                    $messages = $this->graphClient->getMailboxMessages($mailbox, [
                        '$select' => self::GRAPH_SELECT_FIELDS,
                        '$filter' => "lastModifiedDateTime ge {$sinceFormatted}",
                        '$orderby' => 'lastModifiedDateTime asc',
                        '$top' => 50,
                    ]);
                } catch (GraphClientException $e) {
                    $result->recordError('Graph API error: '.$e->getMessage());

                    break;
                }

                // Pass 2 walks oldest-modified first and never moves the cursor, so a walk
                // that fills the page limit can leave the newest-modified messages unread on
                // every poll until pass 1's cursor moves the window. Record it as an error.
                // The backfill flag stays with pass 1: holding it on this cap would keep
                // every later poll backfill while the cap persists.
                if (count($messages) >= 2500) { // 50 pages * 50 per page
                    Log::warning('[EmailService] Hit page limit during modified pass', [
                        'since' => $sinceFormatted,
                    ]);
                    $result->recordError('Hit page limit during modified pass');
                }
            }
            foreach ($messages as $msg) {
                try {
                    $graphId = $msg['id'] ?? null;
                    if (! $graphId) {
                        continue;
                    }

                    if ($pass === 2 && isset($seenGraphIds[$graphId])) {
                        continue;
                    }
                    if ($pass === 1) {
                        $seenGraphIds[$graphId] = true;
                    }

                    $mapped = $this->mapGraphMessage($msg);
                    $internetMessageId = $mapped['internet_message_id'] ?? null;

                    // Dedup by internet_message_id (globally unique RFC 5322 ID).
                    // Graph's internal id can be recycled when messages are deleted/moved.
                    // internet_message_id is only indexed, not unique, so several rows can
                    // share one — prefer the row that already carries this graph id, which
                    // needs no write at all.
                    $email = null;
                    if ($internetMessageId) {
                        $email = Email::where('internet_message_id', $internetMessageId)
                            ->where('graph_id', $graphId)
                            ->first()
                            ?? Email::where('internet_message_id', $internetMessageId)->first();
                    }

                    if ($email) {
                        // Exact match by internet_message_id — same email, maybe different graph_id
                        if ($email->graph_id !== $graphId) {
                            // graph_id is UNIQUE. If another row already owns this id, claiming
                            // it throws on every poll forever and (before the cursor fix below)
                            // froze graph_last_poll_at with it. Leave the id where it is.
                            $owner = Email::where('graph_id', $graphId)
                                ->where('id', '!=', $email->id)
                                ->first();

                            if ($owner && $owner->internet_message_id === $internetMessageId) {
                                // Duplicate rows for one message. Work on the row Graph's id
                                // already points at and leave the id alone.
                                Log::warning('[EmailService] Duplicate email rows share an internet_message_id — using the row that holds the graph id', [
                                    'graph_id' => $graphId,
                                    'owner_email_id' => $owner->id,
                                    'duplicate_email_id' => $email->id,
                                ]);
                                $email = $owner;
                            } else {
                                if ($owner) {
                                    // Recycled graph id: clear it off the stale row first, the
                                    // same way the new-email branch below does.
                                    $owner->update(['graph_id' => null]);
                                }
                                $email->update(['graph_id' => $graphId]);
                            }
                        }

                        // Retry processing for unprocessed inbound emails. Pass 2 selects by
                        // lastModifiedDateTime, so it revisits rows of any age (a backfill import,
                        // a row from before the once-check) whenever they are read, flagged or
                        // categorised, and a LIVE retry would notify for each. Pass 2 retries only
                        // a row created inside this poll's window that has no intake.email_received
                        // signal. processInbound ends by emitting one whenever it leaves a row
                        // inbound, unticketed and undismissed, so a row without one is a row whose
                        // processing threw (or whose signal emit failed). Pass 1 does not fetch such
                        // a row again once its receivedDateTime is behind the window.
                        if ($email->direction === \App\Enums\EmailDirection::Inbound
                            && $email->ticket_id === null
                            && $email->dismissed_at === null
                            && ($pass === 1 || (
                                $email->created_at?->gte(Carbon::parse($sinceFormatted))
                                && ! \App\Models\SignalEvent::where('type_key', 'intake.email_received')
                                    ->where('entity_type', $email->getMorphClass())
                                    ->where('entity_id', $email->id)
                                    ->exists()
                            ))
                        ) {
                            $this->resolveSender($email);
                            $this->processInbound($email, $origin);
                            if ($email->fresh()->ticket_id !== null) {
                                $result->created++;
                            }
                        }
                    } else {
                        // New email — clear any stale graph_id from old records before creating
                        Email::where('graph_id', $graphId)->update(['graph_id' => null]);

                        $email = Email::create(array_merge(['graph_id' => $graphId], $mapped));
                        $result->created++;
                        $this->resolveSender($email);
                        $this->processInbound($email, $origin);
                        if ($origin === self::ORIGIN_BACKFILL && $this->isUnsignalledUnresolved($email->fresh())) {
                            $unresolved[$email->id] = true;
                        }
                    }

                    if ($pass === 1) {
                        $lastSuccessfulReceivedAt = $msg['receivedDateTime'] ?? $lastSuccessfulReceivedAt;
                    }
                } catch (\Throwable $e) {
                    $failedGraphIds[] = $graphId ?? 'unknown';
                    // Every pass-1 failure needs its own retry window. Recording only the oldest
                    // means that once the oldest is dropped the cursor advances past every
                    // other failure in the page, including ones that have failed just once.
                    // Pass-2 failures stay out of this clamp: pass 2 never moves the cursor.
                    if ($pass === 1 && isset($msg['receivedDateTime'])) {
                        $failures[] = [
                            'graph_id' => $graphId ?? 'unknown',
                            'received_at' => $msg['receivedDateTime'],
                        ];
                    }
                    $result->recordError("Failed to import message {$graphId}: ".$e->getMessage());
                    Log::error('[EmailService] Failed to import email', [
                        'graph_id' => $graphId ?? 'unknown',
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($origin === self::ORIGIN_BACKFILL) {
            $this->emitUnresolvedImportSummary(count($unresolved));
        }

        if ($hitPageLimit) {
            Log::warning('[EmailService] Hit page limit during poll', [
                'since' => $sinceFormatted,
                'imported' => $result->created,
            ]);
        }

        // Advance the cursor to the last message that imported cleanly, even when
        // others in the page failed. Holding the cursor back on a per-message failure
        // means one message that can never import freezes the whole poll: every later
        // poll re-walks from the same point and re-fails it forever.
        //
        // The advance has to stay inside the lookback the retry depends on. A single
        // page can span months — the backlog behind a cursor frozen at 2026-07-01 is
        // walked in one poll — so advancing to the newest success would leave a
        // failure early in that page days behind the next poll's window, never
        // fetched again. Clamp the advance to each failure plus the lookback and keep
        // the earliest of those clamps, which is exactly far enough that the next poll
        // still sees every message that failed.
        //
        // A failure whose retry window is already behind the start of this walk has had
        // its retry and failed again: report it and let the cursor move past that one
        // rather than parking on it forever — the other failures keep their own clamp.
        // The comparison is against $since (the window this page was actually walked
        // from), not the stored cursor: on an operator backfill the stored cursor is
        // unrelated to this page and would call a first failure "already retried".
        $cursorTarget = $lastSuccessfulReceivedAt;
        $heldAtFloor = false;

        if ($cursorTarget !== null && $failures !== []) {
            $windowStart = Carbon::parse($since);
            $clamp = null;
            $droppedGraphIds = [];

            foreach ($failures as $failure) {
                $retryUntil = Carbon::parse($failure['received_at'])->addHours($lookbackHours);

                if ($windowStart->gte($retryUntil)) {
                    $droppedGraphIds[] = $failure['graph_id'];

                    continue;
                }

                if ($clamp === null || $retryUntil->lt($clamp)) {
                    $clamp = $retryUntil;
                }
            }

            if ($droppedGraphIds !== []) {
                Log::warning('[EmailService] Message still failing after its retry window — cursor advancing past it', [
                    'failed_graph_ids' => $droppedGraphIds,
                ]);
            }

            if ($clamp !== null) {
                // The clamp only ever holds the cursor back — it must never drag it
                // backwards. On an operator backfill the failure sits behind the live
                // cursor, so rewinding to it would re-walk the whole backfill on the
                // next scheduled poll and, past the page limit, stall new mail behind
                // it. The stored cursor is the floor.
                $floor = $storedCursor !== null ? Carbon::parse($storedCursor) : null;
                $floorHolds = $floor !== null && $floor->gt($clamp);
                $clampTarget = $floorHolds ? $floor : $clamp;

                if (Carbon::parse($cursorTarget)->gt($clampTarget)) {
                    $cursorTarget = $clampTarget->toIso8601String();
                    $heldAtFloor = $floorHolds;
                }
            }
        }

        if ($cursorTarget) {
            Setting::setValue('graph_last_poll_at', $cursorTarget);
        }

        // A backfill that did not reach the end of its backlog keeps the next scheduled
        // poll backfill; one that did hands the cursor back to live polling. When the
        // cursor did not move (held at the stored cursor, or nothing imported cleanly),
        // this walk put it into no backlog, so the flag stays as it was.
        if ($origin === self::ORIGIN_BACKFILL) {
            $cursorHeld = $heldAtFloor || ($cursorTarget === null && $passOneErrors > 0);
            $stoppedShort = $hitPageLimit
                || ($cursorHeld ? $backfillPending : $cursorTarget !== $lastSuccessfulReceivedAt);

            if ($stoppedShort) {
                Setting::setValue(self::BACKFILL_PENDING_KEY, '1');
            } else {
                Setting::where('key', self::BACKFILL_PENDING_KEY)->delete();
            }
        }

        if ($result->errors > 0) {
            Log::warning('[EmailService] Poll finished with errors', [
                'errors' => $result->errors,
                'failed_graph_ids' => $failedGraphIds,
                'cursor_advanced_to' => $cursorTarget,
            ]);
        }

        return $result;
    }

    /**
     * Import a single message from its Graph resource data.
     * Used by webhook handler after fetching the full message.
     *
     * Wrapped in a transaction with lockForUpdate to prevent duplicate processing
     * when Graph delivers the same webhook notification concurrently.
     */
    public function importSingleMessage(array $msg): ?Email
    {
        $graphId = $msg['id'] ?? null;
        if (! $graphId) {
            return null;
        }

        return DB::transaction(function () use ($msg, $graphId) {
            $mapped = $this->mapGraphMessage($msg);
            $internetMessageId = $mapped['internet_message_id'] ?? null;

            // Dedup by internet_message_id (globally unique RFC 5322 ID)
            $email = null;
            if ($internetMessageId) {
                $email = Email::lockForUpdate()
                    ->where('internet_message_id', $internetMessageId)
                    ->first();
            }

            if (! $email) {
                // New email — clear any stale graph_id from old records
                Email::where('graph_id', $graphId)->update(['graph_id' => null]);

                $email = Email::create(array_merge(['graph_id' => $graphId], $mapped));
                $this->resolveSender($email);
                $this->processInbound($email, self::ORIGIN_LIVE);
            } else {
                // Update graph_id if it changed
                if ($email->graph_id !== $graphId) {
                    $email->update(['graph_id' => $graphId]);
                }
            }

            return $email;
        });
    }

    /**
     * Process an inbound email after import: thread-match to existing tickets,
     * add client reply notes, auto-transition statuses, or auto-create a ticket.
     *
     * Public for testability. Called from both importSingleMessage() (webhook path)
     * and pollMailbox() (poll path) — these are separate code paths that each
     * handle their own import loop.
     */
    public function processInbound(Email $email, string $origin = self::ORIGIN_BACKFILL): void
    {
        // direction is cast to EmailDirection enum — must compare to enum, not string
        if ($email->direction !== EmailDirection::Inbound || $email->ticket_id !== null) {
            return;
        }

        // Auto-dismiss auto-replies, OOO messages, bounces — they create junk tickets
        // and should never appear in the "Needs Attention" queue
        if ($this->isAutoReply($email)) {
            $email->update(['dismissed_at' => now()]);
            Log::info('[EmailService] Auto-dismissed auto-reply email', ['email_id' => $email->id]);

            return;
        }

        $ticket = $this->matchToExistingTicket($email);

        if ($ticket) {
            $this->linkEmailToTicket($email, $ticket);
            Log::info('[EmailService] Email matched to existing ticket', [
                'email_id' => $email->id,
                'ticket_id' => $ticket->id,
            ]);

            $this->emitIntakeSignal('intake.email_received', $email, 'inbound email matched to existing ticket');

            return;
        }

        // Auto-dismiss spam from unknown senders (no client, no contact match).
        // Known contacts are never filtered — a client saying "I can't unsubscribe"
        // will always have person_id/client_id set from resolveSender().
        if (! $email->client_id && ! $email->person_id) {
            $spamResult = $this->evaluateSpam($email);
            if ($spamResult) {
                $email->update(['dismissed_at' => now()]);
                Log::info('[EmailService] Auto-dismissed spam from unknown sender', [
                    'email_id' => $email->id,
                    'from' => $email->from_address,
                    'subject' => $email->subject,
                    'method' => $spamResult['method'],
                    'score' => $spamResult['score'],
                    'reason' => $spamResult['reason'],
                ]);

                return;
            }
        }

        // Auto-ticketing requires the setting, a known client and receipt within 24 hours.
        if (Setting::getValue('email_auto_ticket')
            && $email->client_id
            && $email->received_at >= now()->subHours(24)
        ) {
            $this->routeInboundEmail($email);
        }

        // Notify if email remains unresolved after all processing paths
        $email->refresh();
        if ($origin === self::ORIGIN_LIVE && $this->isUnsignalledUnresolved($email)) {
            app(NotificationService::class)->notifyUnresolvedEmail($email);

            $this->emitIntakeSignal('intake.email_unresolved', $email, 'inbound email unresolved (no ticket)');

            $this->warnIfNobodyIsWatching($email);
        }

        // E1 umbrella intake feed for fallthrough survivors. Outcome is derived from whether a
        // ticket now exists. NOTE: a non-null ticket_id is labeled "created", but the dormant
        // intake-router attach sub-path (routeInboundEmail) could also produce a non-null
        // ticket_id via *attach* — accurate today because that path is off by default
        // (AgentConfig::intakeEmailEnabled()). Revisit this label if intake routing is enabled.
        $outcome = $email->ticket_id !== null ? 'ticket created' : 'unresolved (no ticket)';
        $this->emitIntakeSignal('intake.email_received', $email, 'inbound email received — '.$outcome);
    }

    public function isUnsignalledUnresolved(Email $email): bool
    {
        return $email->ticket_id === null
            && $email->dismissed_at === null
            && $email->direction === EmailDirection::Inbound
            && ! \App\Models\SignalEvent::where('type_key', 'intake.email_unresolved')
                ->where('entity_type', $email->getMorphClass())
                ->where('entity_id', $email->id)
                ->exists();
    }

    public function emitUnresolvedImportSummary(int $count): void
    {
        if ($count > 0) {
            try {
                app(\App\Services\Signals\SignalHub::class)->emit('intake.email_unresolved', null, "{$count} unresolved imported", []);
            } catch (\Throwable $e) {
                Log::warning('[EmailService] Intake summary signal emit failed', [
                    'type_key' => 'intake.email_unresolved',
                    'count' => $count,
                    'error' => class_basename($e),
                ]);
            }
        }
    }

    /**
     * SCREAM when a real support email has just landed with nothing to catch it.
     *
     * psa-28j4.3. Turning off email_auto_ticket is a legitimate operator choice — but ONLY
     * if something else is watching. When auto-ticketing is off and no signal route delivers
     * intake.email_unresolved to an enabled MCP destination, this email creates no ticket and
     * notifies no agent: it becomes nobody's job, and every layer of that is quiet. The signal
     * row is written, the router matches nothing, no delivery is attempted, and no error is
     * raised anywhere. The inbox does not fail — it just stops being read.
     *
     * That is the exact failure class CLAUDE.md's third rule was written against: a clean,
     * confident, EMPTY result that an operator cannot tell apart from a genuine all-clear.
     * A support inbox nobody is reading looks precisely like a quiet one. So it must be loud.
     *
     * Fail-soft: a guard that cannot answer must never take down inbound email processing.
     * If the check itself throws, we log and move on — the email is already saved either way.
     */
    private function warnIfNobodyIsWatching(Email $email): void
    {
        try {
            if (! app(EmailTriageWatch::class)->isPileUpRisk()) {
                return;
            }

            Log::warning(
                '[EmailService] UNWATCHED SUPPORT EMAIL — auto-ticketing is OFF and no agent is being notified. '.
                'This email created no ticket and reached no AI technician; it will sit unhandled until a human finds it. '.
                'Fix: either re-enable email_auto_ticket, or wire a signal route for '.EmailTriageWatch::SIGNAL.
                ' to an enabled MCP destination in Settings → Alerts so Chet is told to triage it.',
                // No from_address here: email_id + client_id are enough to investigate, and
                // this warning lands in laravel.log at warning level (psa-28j4.3 gate advisory).
                [
                    'email_id' => $email->id,
                    'client_id' => $email->client_id,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('[EmailService] unwatched-inbox check failed', [
                'email_id' => $email->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Reference-only signal emission for the intake email feed (E1 intake.email_received /
     * E2 intake.email_unresolved). Wrapped in its own try/catch because SignalHub::emit()'s
     * internal catch only guards its own method body — the app(SignalHub::class) container
     * resolution and the method dispatch happen in the CALLER's frame, so an unwrapped call
     * here could still throw and break the native inbound-email path (parallel-plane
     * violation). A signal delivery failure must never take down email processing.
     */
    private function emitIntakeSignal(string $typeKey, Email $email, string $summary): void
    {
        try {
            app(\App\Services\Signals\SignalHub::class)->emit($typeKey, $email, $summary, ['client_id' => $email->client_id]);
        } catch (\Throwable $e) {
            Log::warning('[EmailService] Intake signal emit failed', [
                'email_id' => $email->id,
                'type_key' => $typeKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Heuristic filter for OOO, bounces, and auto-responders.
     * False negatives (letting a junk email through) are safer than false positives
     * (dropping a real client reply). Bias toward false negatives is intentional.
     */
    private function isAutoReply(Email $email): bool
    {
        $from = strtolower($email->from_address);
        $subject = strtolower($email->subject ?? '');

        // Mesh delivery requests come from noreply@emailsecurity.app but are legitimate
        // support requests, not auto-replies. Narrowed to delivery requests only so other
        // Mesh notification types still get filtered. Also allowlisted in JunkDetector's
        // MONITORING_ALLOWLIST — both layers must agree to pass vendor notifications.
        if (str_ends_with($from, '@emailsecurity.app')
            && str_starts_with($subject, 'email delivery request:')) {
            return false;
        }

        // Zorus unblock requests come from no-reply@zorustech.com — legitimate
        // support requests from end users whose DNS queries were blocked.
        if ($from === 'no-reply@zorustech.com'
            && str_contains($subject, 'requests to unblock')) {
            return false;
        }

        // Known bounce/system senders
        $systemSenders = ['mailer-daemon@', 'postmaster@', 'noreply@', 'no-reply@', 'donotreply@', 'microsoftexchange'];
        foreach ($systemSenders as $prefix) {
            if (str_contains($from, $prefix)) {
                return true;
            }
        }

        // Common auto-reply subject patterns
        $autoSubjects = [
            'out of office', 'auto:', 'automatic reply', 'autoreply',
            'delivery status notification', 'undeliverable', 'delivery failed',
            'failure notice', 'mail delivery failed', 'returned mail',
        ];
        foreach ($autoSubjects as $pattern) {
            if (str_contains($subject, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate an unknown-sender email for spam. Hybrid approach:
     * 1. Deterministic scoring for obvious spam (score >= 5) — instant, no AI cost
     * 2. AI evaluation for gray zone (score 1-4) — returns spam likelihood percentage
     *
     * Only called when client_id and person_id are both null, so known contacts
     * are never affected.
     *
     * @return array{method: string, score: int|float, reason: string}|null Null = not spam
     */
    private function evaluateSpam(Email $email): ?array
    {
        $score = $this->spamScore($email);

        // High confidence: obvious spam, no AI needed
        if ($score >= 5) {
            return [
                'method' => 'deterministic',
                'score' => $score,
                'reason' => "Deterministic spam score {$score}/10",
            ];
        }

        // Gray zone: some signals but not conclusive — ask AI if available
        if ($score >= 1 && AiConfig::isConfigured()) {
            $aiResult = $this->aiSpamCheck($email);
            if ($aiResult && $aiResult['spam_percent'] >= 70) {
                return [
                    'method' => 'ai',
                    'score' => $aiResult['spam_percent'],
                    'reason' => $aiResult['reason'] ?? "AI spam likelihood: {$aiResult['spam_percent']}%",
                ];
            }
        }

        return null;
    }

    /**
     * Deterministic spam scoring for unknown-sender emails.
     * Returns 0-10 score based on multiple weighted signals.
     */
    private function spamScore(Email $email): int
    {
        $body = strtolower(strip_tags($email->body_html ?? $email->body_text ?? ''));
        $subject = strtolower($email->subject ?? '');
        $from = strtolower($email->from_address ?? '');

        $score = 0;

        // Signal 1: Body contains unsubscribe language (weight: 2)
        $unsubPhrases = [
            'unsubscribe', 'opt out', 'opt-out', 'manage your preferences',
            'email preferences', 'stop receiving', 'remove from',
            'mailing list', 'you are receiving this',
        ];
        foreach ($unsubPhrases as $phrase) {
            if (str_contains($body, $phrase)) {
                $score += 2;
                break;
            }
        }

        // Signal 2: Body contains sales/marketing language (weight: 1 each, max 3)
        $salesPhrases = [
            'pre-qualified', 'pre-approved', 'limited time', 'act now',
            'exclusive offer', 'special offer', 'free consultation',
            'schedule a call', 'book a demo', 'get started today',
            'click here', 'apply now', 'get approved', 'no obligation',
            'qualified for up to', 'business funding', 'business loan',
            'line of credit', 'working capital', 'merchant cash advance',
        ];
        $salesMatches = 0;
        foreach ($salesPhrases as $phrase) {
            if (str_contains($body, $phrase) || str_contains($subject, $phrase)) {
                $salesMatches++;
                if ($salesMatches >= 3) {
                    break;
                }
            }
        }
        $score += min($salesMatches, 3);

        // Signal 3: Free email domain is extra suspicious for "business" outreach (weight: 1)
        $senderDomain = str_contains($from, '@') ? explode('@', $from, 2)[1] : '';
        if (in_array($senderDomain, self::FREE_EMAIL_DOMAINS)) {
            $score += 1;
        }

        // Signal 4: Physical address pattern typical of CAN-SPAM compliance (weight: 1)
        if (preg_match('/\b[A-Z]{2}\s+\d{5}\b/i', $body) || preg_match('/\b\d{5}[-–]\d{4}\b/', $body)) {
            $score += 1;
        }

        // Signal 5: Links to known marketing/tracking platforms (weight: 2)
        // Check raw HTML too — strip_tags removes href URLs but spammers embed tracking links
        $htmlLower = strtolower($email->body_html ?? '');
        $marketingDomains = [
            'acemlnd.com', 'activehosted.com', 'mailchimp.com', 'sendgrid.net',
            'constantcontact.com', 'hubspot.com', 'mailgun.net', 'aweber.com',
            'getresponse.com', 'activecampaign.com', 'drip.com', 'convertkit.com',
            'mailerlite.com', 'brevo.com', 'sendinblue.com', 'campaign-archive.com',
            'list-manage.com', 'click.pstmrk.it', 'emltrk.com', 'mktomail.com',
        ];
        foreach ($marketingDomains as $domain) {
            if (str_contains($body, $domain) || str_contains($htmlLower, $domain)) {
                $score += 2;
                break;
            }
        }

        return $score;
    }

    /**
     * Ask AI to evaluate whether an email is spam.
     * Returns spam likelihood percentage (0-100) and reason.
     * Returns null on AI failure (fail-open — email passes through).
     *
     * @return array{spam_percent: int, reason: string}|null
     */
    private function aiSpamCheck(Email $email): ?array
    {
        $body = mb_substr(strip_tags($email->body_html ?? $email->body_text ?? ''), 0, 3000);

        $prompt = <<<PROMPT
You are a spam filter for an IT Managed Services Provider's support inbox.

Evaluate this email and determine the likelihood it is spam, marketing, or unsolicited outreach (NOT a legitimate support request from a client or potential client).

Context: This email is from an unknown sender — it did not match any known client or contact in our system. Legitimate new support requests DO come from unknown senders sometimes (new employees, new clients, referrals), so unknown sender alone does not mean spam.

SENDER: {$email->from_address}
SENDER NAME: {$email->from_name}
SUBJECT: {$email->subject}

BODY:
{$body}

Respond with a JSON object only. No markdown fences.
{"spam_percent": 0-100, "reason": "Brief explanation"}

- 0-30: Likely legitimate (support request, inquiry, vendor notification)
- 31-69: Uncertain
- 70-100: Likely spam (cold sales, marketing, phishing, unsolicited outreach)
PROMPT;

        try {
            $ai = new \App\Services\Ai\AiClient;
            $result = $ai->completeJson(
                'You are a spam detection assistant. Respond only with the requested JSON.',
                $prompt,
                200,
            );

            $percent = (int) ($result['spam_percent'] ?? 50);
            $reason = $result['reason'] ?? 'No reason provided';

            Log::info('[EmailService] AI spam check', [
                'email_id' => $email->id,
                'from' => $email->from_address,
                'spam_percent' => $percent,
                'reason' => $reason,
            ]);

            return ['spam_percent' => $percent, 'reason' => $reason];
        } catch (\Throwable $e) {
            Log::warning('[EmailService] AI spam check failed, passing email through', [
                'email_id' => $email->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Match an inbound email to an existing ticket, in priority order:
     *  1. conversation_id  — same Graph conversation thread (most reliable)
     *  2. In-Reply-To      — RFC 5322 header chain
     *  3. Subject [T-123]  — Sound PSA ticket ID
     *  4. Subject [ID:123] — Halo ticket ID (legacy)
     *  5. Subject [#123]   — Halo display ID (legacy)
     *
     * Subject-token matching lets staff thread a forwarded email onto an
     * existing ticket by putting the ticket's display ID in the subject — the
     * basis of the forward-attribution flow (see ForwardedEmailParser).
     */
    private function matchToExistingTicket(Email $email): ?Ticket
    {
        // A held form ticket keeps its thread: a reply lands on it, where the ticket-level guards
        // keep it contained until staff verify it, rather than falling through to a separate
        // automation-visible ticket that is never re-threaded (diff:3, context:3).
        return $this->matchToExistingTicketUnfiltered($email);
    }

    private function matchToExistingTicketUnfiltered(Email $email): ?Ticket
    {
        // 1. conversation_id — same Graph conversation thread
        if ($email->conversation_id) {
            $match = Email::where('conversation_id', $email->conversation_id)
                ->whereNotNull('ticket_id')
                ->where('id', '!=', $email->id)
                ->orderByDesc('received_at')
                ->with('ticket')
                ->first();
            if ($match?->ticket) {
                return $match->ticket;
            }
        }

        // 2. In-Reply-To — RFC 5322 header chain
        if ($email->in_reply_to) {
            $match = Email::where('internet_message_id', $email->in_reply_to)
                ->whereNotNull('ticket_id')
                ->with('ticket')
                ->first();
            if ($match?->ticket) {
                return $match->ticket;
            }
        }

        // 3. Subject [T-123] — Sound PSA ticket ID
        $subject = $email->subject ?? '';
        if (preg_match('/\[T-(\d+)\]/i', $subject, $m)) {
            $ticket = Ticket::find((int) $m[1]);
            if ($ticket) {
                return $ticket;
            }
        }

        // 4. Subject [ID:123] — Halo ticket ID
        if (preg_match('/\[ID:(\d+)\]/i', $subject, $m)) {
            $ticket = Ticket::where('halo_id', (int) $m[1])->first();
            if ($ticket) {
                return $ticket;
            }
        }

        // 5. Subject [#123] — Halo display ID (e.g., [#72504])
        if (preg_match('/\[#(\d+)\]/i', $subject, $m)) {
            $ticket = Ticket::where('halo_id', (int) $m[1])->first();
            if ($ticket) {
                return $ticket;
            }
        }

        return null;
    }

    /**
     * Link an email to a ticket: set ticket_id, create a client reply note,
     * and auto-transition PendingClient or Resolved tickets to InProgress.
     *
     * - Downloads email attachments via Graph and links them to the note
     * - If inline attachments exist, replaces CID refs in HTML body (sanitized via HtmlSanitizer)
     * - Falls back to body_text when no inline images present
     * - author_id = null, who_type = WhoType::EndUser — renders green avatar in timeline
     * - noted_at = email->received_at — note appears at email arrival time, not processing time
     * - Closed excluded from auto-reopen — explicit team decision must not be overridden
     * - PendingThirdParty excluded — client reply does not mean the third party responded
     *
     * $predownloadedAttachments: null means no download was attempted, so this method downloads
     * when the email has a graph_id; a failed read there links no attachments (#5394: `?? []`).
     * An array, even an empty one, is used as-is and nothing is fetched here (#5143: a refused
     * or failed item must not be fetched and warned about twice). createTicketFromLockedEmail
     * passes [] after a failed message read and re-reads after commit instead (#5394).
     *
     * Returns the client reply note, or null when none was created.
     */
    public function linkEmailToTicket(Email $email, Ticket $ticket, ?array $predownloadedAttachments = null): ?TicketNote
    {
        return $this->linkEmailToTicketWith($email, $ticket, $predownloadedAttachments, deferCommitWork: false);
    }

    /**
     * linkEmailToTicket; with $deferCommitWork the email-added commit work (the RunTechnicianLoop
     * dispatch and notifyEmailAdded) is not registered here, because a RetryEmailAttachments job
     * runs it after the retry (#5453/#5549).
     */
    private function linkEmailToTicketWith(Email $email, Ticket $ticket, ?array $predownloadedAttachments, bool $deferCommitWork): ?TicketNote
    {
        $note = null;

        // Mark as read so the email UI unread count stays meaningful
        $email->update(['ticket_id' => $ticket->id, 'is_read' => true]);

        $body = trim($email->body_text ?? $this->extractPlainText($email->body_html) ?? '');

        // Always try to download attachments when we have a Graph ID — Microsoft
        // Graph's hasAttachments field is FALSE for messages containing only
        // inline images, so gating on it loses screenshot-only emails.
        if ($body !== '' || $email->has_attachments || $email->graph_id) {
            $attachmentService = app(AttachmentService::class);
            $emailAttachments = $predownloadedAttachments ?? [];
            if ($predownloadedAttachments === null && $email->graph_id) {
                $graph = app(GraphClient::class);
                $mailbox = Setting::getValue('graph_mailbox');
                if ($mailbox) {
                    $emailAttachments = $attachmentService->downloadEmailAttachments($email, $graph, $mailbox) ?? [];
                }
            }

            // Build body_html: use email HTML with CID replacement if we have inline attachments
            $bodyHtml = $this->inlineBodyHtml($email, $emailAttachments, $attachmentService);

            // Forwarded customer emails arrive with the forwarder (a technician)
            // as the envelope sender. Recover the original sender so the note is
            // attributed to the customer, with a provenance line naming the forwarder.
            $authorName = $email->from_name ?? $email->from_address;
            $forward = $this->forwardProvenance($email, $ticket);
            if ($forward !== null) {
                $authorName = $forward['author'];
                $body = $forward['line']."\n\n".($body !== '' ? $body : '[see attachments]');
                if ($bodyHtml !== null) {
                    $bodyHtml = '<p>'.e($forward['line']).'</p>'.$bodyHtml;
                }
            }

            $note = TicketNote::create([
                'ticket_id' => $ticket->id,
                'author_id' => null,
                'author_name' => $authorName,
                'who_type' => WhoType::EndUser,
                'email_id' => $email->id,
                'body' => $body ?: '[see attachments]',
                'body_html' => $bodyHtml,
                'note_type' => NoteType::Reply,
                'is_private' => false,
                'noted_at' => $email->received_at,
            ]);

            // Link attachments to the note
            foreach ($emailAttachments as $attachment) {
                $attachmentService->linkTo($attachment, 'App\\Models\\TicketNote', $note->id);
            }

            // AI Technician (Plan 1B): a client reply re-opens drafting. The pipeline's
            // own substance/idempotency logic (Task 10) decides whether to actually draft.
            // afterCommit: creation now runs inside the email-row transaction, and a
            // worker must never pick this job up for a ticket a rollback removed.
            if (! $deferCommitWork && \App\Support\TechnicianConfig::enabled() && ! $ticket->isUnverifiedContactIntake()) {
                \App\Jobs\RunTechnicianLoop::dispatch($ticket->id)->afterCommit();
            }
        }

        // Touch ticket so updated_at reflects latest activity
        $ticket->touch();

        // Notifications are not transactional: creation now runs inside the email-row
        // transaction, and a deadlock/lock-wait rollback must not leave technicians
        // notified about a ticket that does not exist (nor notify twice on retry).
        // With no transaction open this runs immediately, so every other path is
        // byte-identical in behaviour.
        if (! $deferCommitWork) {
            DB::afterCommit(fn () => app(NotificationService::class)->notifyEmailAdded($ticket, $email));
        }

        // Auto-transition PendingClient or Resolved → InProgress when client replies
        $reopenable = [TicketStatus::PendingClient, TicketStatus::Resolved];
        if (in_array($ticket->status, $reopenable, true)) {
            if ($ticket->status === TicketStatus::PendingClient && $ticket->pending_since) {
                // Use email->received_at (not now()) so webhook delivery delays don't inflate SLA pending time
                $elapsed = (int) $ticket->pending_since->diffInMinutes($email->received_at);
                $ticket->update([
                    'status' => TicketStatus::InProgress,
                    'pending_since' => null,
                    'total_pending_minutes' => (int) $ticket->total_pending_minutes + $elapsed,
                ]);
            } else {
                // Clear resolved_at so net_elapsed_minutes and isOverdue() are not frozen at old resolution time
                $ticket->update(['status' => TicketStatus::InProgress, 'resolved_at' => null]);
            }

            TicketNote::create([
                'ticket_id' => $ticket->id,
                'author_id' => null,
                'author_name' => 'System',
                'who_type' => WhoType::System,
                'body' => 'Client replied via email — status updated to In Progress.',
                'note_type' => NoteType::StatusChange,
                'is_private' => true,
                'noted_at' => now(),
            ]);
        }

        return $note;
    }

    /**
     * The email's HTML with cid: references pointed at the stored inline attachments, sanitized;
     * null when no attachment is inline or the email has no HTML.
     *
     * @param  array<\App\Models\Attachment>  $attachments
     */
    private function inlineBodyHtml(Email $email, array $attachments, AttachmentService $attachmentService): ?string
    {
        $hasInline = collect($attachments)->contains(fn ($a) => $a->is_inline);
        if (! $hasInline || ! $email->body_html) {
            return null;
        }

        return HtmlSanitizer::sanitize($attachmentService->replaceCidReferences($email->body_html, $attachments));
    }

    /**
     * For a forwarded customer email whose original sender is not the forwarder: the note's
     * author name and the provenance line naming the forwarder. Null otherwise.
     *
     * @return array{author: string, line: string}|null
     */
    private function forwardProvenance(Email $email, Ticket $ticket): ?array
    {
        if (! ForwardedEmailParser::isForwarded($email)) {
            return null;
        }
        $sender = ForwardedEmailParser::parseOriginalSender($email);
        if (! $sender || $sender['email'] === strtolower($email->from_address)) {
            return null;
        }
        $forwarder = $email->from_name ?? $email->from_address;

        return [
            'author' => $sender['name'] ?? $sender['email'],
            'line' => "[Forwarded into {$ticket->display_id} by {$forwarder}]",
        ];
    }

    /**
     * Intake front-door (psa-xcyo): when enabled, ask the IntakeRouter whether this
     * known-sender email belongs to an existing OPEN ticket (attach) or is a new issue
     * (create). DORMANT → calls autoCreateTicketFromEmail exactly as before.
     *
     * Behaviour:
     *  - DORMANT (intake_email_enabled off): autoCreateTicketFromEmail — byte-identical.
     *  - enabled + create decision: autoCreateTicketFromEmail, no intake_route record.
     *  - enabled + attach, conf >= threshold (set): linkEmailToTicket (no new ticket) + Done record.
     *  - enabled + attach, threshold null / below threshold (held-first): autoCreate + AwaitingApproval record.
     *  - enabled + attach but ticket vanished/closed/cross-client: falls through to autoCreate (safe).
     *  - any exception: fail-soft → autoCreateTicketFromEmail, never loses an email.
     *
     * DOUBLE-CREATE GUARD: autoCreateTicketFromEmail is called ONCE, OUTSIDE the try block.
     * The old pattern (autoCreate inside try + retry in catch when ticket_id is null) created
     * an orphan ticket when autoCreate threw after persisting the ticket row but before
     * linkEmailToTicket set ticket_id. The restructured path has a single call site with no
     * catch-block retry — a throw propagates immediately rather than triggering a second create.
     */
    private function routeInboundEmail(Email $email): void
    {
        // psa-28j4 §3.2: the EMAIL-channel gate. Previously this read the shared master
        // gate, so disabling PSA-native call intake silently knee-capped email intake too.
        if (! AgentConfig::intakeEmailEnabled()) {
            $this->autoCreateTicketFromEmail($email);

            return;
        }

        // Initialise with a safe "router unavailable" fallback so $decision is always defined
        // after the try block, even when the router throws.
        $decision = \App\Services\Agent\Intake\IntakeDecision::create('router unavailable');
        try {
            $decision = app(IntakeRouter::class)->route($email);
            $threshold = AgentConfig::intakeAttachAutoThreshold();

            // GRADUATED auto-attach — only when confident AND the threshold is set.
            if ($decision->isAttach() && $threshold !== null && $decision->confidence >= $threshold) {
                $ticket = Ticket::find($decision->ticketId);
                // Re-validate server-side: still the same client + still open + not a held form
                // ticket (context:1) (may have changed since route).
                if ($ticket && $ticket->client_id === $email->client_id && $ticket->status->isOpen() && ! $ticket->isUnverifiedContactIntake()) {
                    $this->linkEmailToTicket($email, $ticket);
                    $this->recordIntakeRoute($email, $decision, attachedTicketId: $ticket->id, createdTicketId: null);

                    return;
                }
                // ticket vanished/closed/cross-client → fall through to the single safe create below.
            }
        } catch (\Throwable $e) {
            Log::warning('[Intake] route/attach failed — falling back to create', [
                'email_id' => $email->id,
                'error' => $e->getMessage(),
            ]);
            // fall through to the single safe create below
        }

        // Single create path — runs at most once, OUTSIDE the try (no retry double-create).
        // The ticket_id guard handles the rare case linkEmailToTicket (inside try) already ticketed
        // the email before throwing, so we don't double-create on attach-path exceptions either.
        if ($email->fresh()->ticket_id === null) {
            $this->autoCreateTicketFromEmail($email);
        }
        // If the router suggested an attach (held-first / below threshold) record it as an
        // observational suggestion even though we created a new ticket (the safe default).
        if ($decision->isAttach()) {
            $this->recordIntakeRoute($email, $decision, attachedTicketId: null, createdTicketId: $email->fresh()->ticket_id);
        }
    }

    /**
     * Write an observational intake_route TechnicianRun for the cockpit Intake lane.
     *
     * - attachedTicketId non-null → auto-attach already actioned → Done state.
     * - createdTicketId non-null → held suggestion (duplicate created) → AwaitingApproval state.
     *
     * content_hash is keyed on the email id so re-runs on the same email are idempotent.
     * ticket_id is the attached or newly created ticket (non-null FK required by the schema).
     */
    private function recordIntakeRoute(Email $email, IntakeDecision $decision, ?int $attachedTicketId, ?int $createdTicketId): void
    {
        $auto = $attachedTicketId !== null;

        TechnicianRun::create([
            'ticket_id' => $attachedTicketId ?? $createdTicketId,
            'client_id' => $email->client_id,
            'action_type' => 'intake_route',
            'content_hash' => hash('sha256', 'intake:'.$email->id),
            'state' => $auto ? TechnicianRunState::Done : TechnicianRunState::AwaitingApproval,
            'proposed_content' => mb_substr($decision->reason, 0, 1000),
            'proposed_meta' => [
                'email_id' => $email->id,
                'decision' => $decision->decision,
                'suggested_ticket_id' => $decision->ticketId,
                'confidence' => $decision->confidence,
                'attached' => $auto,
                'created_ticket_id' => $createdTicketId,
            ],
            'tokens_used' => 0,
        ]);
    }

    /**
     * Create a ticket for a known client; processInbound requires auto-ticketing on and receipt within 24 hours.
     *
     * Public (psa-ip15 W2): reused directly by the MCP intake_manage
     * create_ticket_from_email verb. Returns the ticket — either the
     * newly-created one, or the existing ticket a vendor-notification burst
     * was deduplicated onto (see the early-return branch below).
     */
    /**
     * @param  mixed  $contractId  optional contract for a NEW ticket (card I3EvQKUV PR 3);
     *                             TicketService::createTicket refuses one that is not an
     *                             active contract of the email's client. Omitted, the
     *                             client rules apply. Ignored when an existing ticket is
     *                             returned (already linked, or a vendor burst).
     */
    public function autoCreateTicketFromEmail(Email $email, mixed $contractId = null): Ticket
    {
        return DB::transaction(function () use ($email, $contractId): Ticket {
            // Callers may hold a stale resolved-but-unticketed model. Serialize
            // creation and linking on the durable email row, not that snapshot.
            $locked = Email::whereKey($email->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->ticket_id !== null) {
                // Ticket soft-deletes: a merged/cleaned-up ticket leaves the email
                // unticketed again. Fall through and create a fresh one rather than
                // failing this email forever on a dangling pointer (findOrFail would
                // throw every poll cycle and the email could never be re-ticketed).
                $existing = Ticket::find($locked->ticket_id);
                if ($existing !== null) {
                    return $existing;
                }
            }

            return $this->createTicketFromLockedEmail($locked, $contractId);
        });
    }

    private function createTicketFromLockedEmail(Email $email, mixed $contractId = null): Ticket
    {
        $isMeshDeliveryRequest = MeshEmailParser::isMeshDeliveryRequest($email);
        $isZorusUnblockRequest = ZorusEmailParser::isZorusUnblockRequest($email);
        $isVendorRequest = $isMeshDeliveryRequest || $isZorusUnblockRequest;

        // Dedup: vendor notification emails often arrive in bursts for the same issue.
        // If an open ticket with the same subject exists for this client within 2 hours, link instead of creating a duplicate.
        if ($isVendorRequest) {
            $existing = Ticket::automationVisible()->where('client_id', $email->client_id)
                ->where('subject', $email->subject)
                ->whereNotIn('status', [TicketStatus::Closed, TicketStatus::Resolved])
                ->where('created_at', '>=', now()->subHours(2))
                ->first();

            if ($existing) {
                $this->linkEmailToTicket($email, $existing);
                Log::info('[EmailService] Linked duplicate vendor request to existing ticket', [
                    'email_id' => $email->id,
                    'ticket_id' => $existing->id,
                    'type' => $isMeshDeliveryRequest ? 'Mesh' : 'Zorus',
                ]);

                return $existing;
            }
        }

        $subject = trim(preg_replace('/^(Re:|Fwd?:)\s*/i', '', $email->subject ?? ''));
        if (! $subject) {
            $subject = 'Email from '.($email->from_name ?? $email->from_address);
        }
        $subject = Str::limit($subject, 250); // Guard against DB truncation on long subjects

        // Vendor requests get enriched ticket data
        $ticketData = [
            'subject' => $subject,
            'client_id' => $email->client_id,
            'contact_id' => $email->person_id,
            'priority' => TicketPriority::P3->value,
            'source' => TicketSource::Email->value,
            'contract_id' => $contractId,
        ];

        if ($isMeshDeliveryRequest) {
            $parsed = MeshEmailParser::parse($email);
            $ticketData['type'] = TicketType::ServiceRequest->value;

            if ($parsed) {
                $ticketData['description'] = MeshEmailParser::buildDescription($parsed);
            }
        } elseif ($isZorusUnblockRequest) {
            $parsed = ZorusEmailParser::parse($email);
            $ticketData['type'] = TicketType::ServiceRequest->value;

            if ($parsed) {
                $ticketData['description'] = ZorusEmailParser::buildDescription($parsed);

                // Link the asset by hostname so the ticket has the device attached. Fail closed
                // (card 6abe578e, Z-S2): two or more of the client's assets matching the
                // hostname are ambiguous, so none is attached.
                $zorusHostname = $parsed['hostname'] ? html_entity_decode($parsed['hostname']) : null;
                if ($zorusHostname && $email->client_id) {
                    $zorusMatches = \App\Models\Asset::where('client_id', $email->client_id)
                        ->where(fn ($q) => $q->whereRaw('LOWER(hostname) = ?', [strtolower($zorusHostname)])
                            ->orWhereRaw('LOWER(name) = ?', [strtolower($zorusHostname)]))
                        ->orderBy('id')
                        ->limit(2)
                        ->get();

                    if ($zorusMatches->count() === 1) {
                        $zorusAsset = $zorusMatches->first();
                    }
                }
            }
        } else {
            $ticketData['type'] = TicketType::Incident->value;
        }

        $ticket = $this->ticketService->createTicket($ticketData, null);

        // Link Zorus asset to ticket
        if (isset($zorusAsset)) {
            $ticket->assets()->syncWithoutDetaching([$zorusAsset->id]);
        }

        // Download email attachments for the description. We always attempt
        // the download when we have a Graph ID — Microsoft Graph's
        // hasAttachments field is FALSE for messages containing only inline
        // images (screenshots in Outlook), so gating on has_attachments
        // silently strips screenshot-only emails of their images.
        $attachmentService = app(AttachmentService::class);
        $messageReadFailed = false;
        if ($email->graph_id) {
            $graph = app(GraphClient::class);
            $mailbox = Setting::getValue('graph_mailbox');
            if ($mailbox) {
                $emailAttachments = $attachmentService->downloadEmailAttachments($email, $graph, $mailbox);
                if ($emailAttachments === null) {
                    $messageReadFailed = true;
                    $emailAttachments = [];
                }
                $this->attachToNewTicket($email, $ticket, $emailAttachments, $attachmentService);
            }
        }

        // #5394: a failed FIRST read is retried after the outermost transaction commits, by the
        // queued RetryEmailAttachments job (#5457: the webhook's 202 no longer waits on it). The
        // job makes one Graph read; a refusal whose cause can clear is re-queued once and that
        // run reads Graph again, so a retry makes at most two reads (#5558, #5812).
        // #5455: only that retry is off the lock. The first read above still runs inside
        // autoCreateTicketFromEmail's transaction, under its lockForUpdate on the email row (and
        // under any lock a caller's own transaction holds), so it holds those locks through
        // Graph's 429 backoff or timeouts, as does the read linkEmailToTicket makes on the
        // vendor-dedup branch above and on the reply path (#5452, open). The retry itself holds
        // no lock during its Graph read (EmailRetryLockProofTest).
        //
        // #5453/#5549: on a failed first read the job owns the email-added commit work (the
        // RunTechnicianLoop dispatch and notifyEmailAdded), so linkEmailToTicket registers
        // neither here. The job runs it once the retry has finished, so it sees the retry's
        // attachments, description_html and note body_html, as it sees a first-read success's;
        // and it runs it on every way the job ends, including a timeout (RetryEmailAttachments).
        //
        // null when no download was attempted above (no graph_id or no mailbox). An array
        // (possibly empty) otherwise, so linkEmailToTicket does not fetch (#5143); after a
        // failed message read that array is [] and the read is retried by the job (#5394).
        $note = $this->linkEmailToTicketWith($email, $ticket, $emailAttachments ?? null, deferCommitWork: $messageReadFailed);

        // psa-vggw: link the sender's device(s) onto the ticket at creation so it
        // carries real asset context from the start (held-first, fail-soft). Skips when
        // a vendor-specific hostname link (e.g. Zorus, above) already attached an asset;
        // the later async triage run then simply skips an already-linked ticket.
        AssetMatcher::matchAtIntake($ticket);

        // #5447/#5460: what the retry must still find before it writes, read after every write
        // this method makes to the ticket and note. A write a caller makes later in the same
        // transaction is not in it and would refuse the retry. The job is queued only now, with
        // the note id and this baseline in its payload (#5711), and only once the outermost
        // transaction commits (afterCommit): a rollback queues nothing. #5810: a push that throws
        // after the commit is recorded and the commit work runs without the job
        // (RetryEmailAttachments::queueAfterCommit).
        if ($messageReadFailed) {
            (new \App\Jobs\RetryEmailAttachments(
                $email->id, $ticket->id, $note?->id, $this->retryBaseline($ticket->id, $note?->id),
            ))->queueAfterCommit();
        }

        Log::info('[EmailService] Auto-created ticket from email', [
            'email_id' => $email->id,
            'ticket_id' => $ticket->id,
            'mesh_delivery_request' => $isMeshDeliveryRequest,
        ]);

        return $ticket;
    }

    /**
     * A new ticket's share of a successful message read: the description's cid: images point at
     * the stored inline attachments, and each attachment is linked to the ticket. The caller
     * then links the same attachments to the client reply note when there is one, which
     * replaces the ticket link (linkTo sets attachable_type/id), as on main before #5394.
     *
     * @param  array<\App\Models\Attachment>  $attachments
     */
    private function attachToNewTicket(Email $email, Ticket $ticket, array $attachments, AttachmentService $attachmentService): void
    {
        if ($attachments === []) {
            return;
        }

        $descHtml = $this->inlineBodyHtml($email, $attachments, $attachmentService);
        if ($descHtml !== null) {
            $ticket->update(['description_html' => $descHtml]);
        }

        foreach ($attachments as $attachment) {
            $attachmentService->linkTo($attachment, 'App\\Models\\Ticket', $ticket->id);
        }
    }

    /**
     * #5447/#5460: the state the after-commit retry must still find before it writes: the
     * ticket's description and description_html, the client note's ticket, email, body and
     * body_html, and the ids of the attachments linked to that ticket or note. Null when the
     * ticket no longer exists (deleted or soft-deleted). With $lock, the ticket and note rows
     * are read FOR UPDATE, so no other write to those rows lands until the caller's transaction
     * ends. The attachment ids are read without a lock: a second retry for the same ticket is
     * kept out by the ticket row lock both take first. A writer that does not take that lock
     * (BackfillEmailInlineImages) is not, and its insert of a new attachments row is not
     * blocked by the ticket or note row locks either (the link is polymorphic, no foreign key),
     * so the compare cannot exclude a copy such a writer links during the retry (#5547).
     *
     * @return array{ticket: array<string, mixed>, note: array<string, mixed>|null, attachments: list<int>}|null
     */
    private function retryState(int $ticketId, ?int $noteId, bool $lock = false): ?array
    {
        $ticket = DB::table('tickets')->where('id', $ticketId)->whereNull('deleted_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(['description', 'description_html']);
        if ($ticket === null) {
            return null;
        }

        $note = $noteId === null ? null : DB::table('ticket_notes')->where('id', $noteId)->whereNull('deleted_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(['ticket_id', 'email_id', 'body', 'body_html']);

        $attachments = \App\Models\Attachment::query()
            ->where(fn ($q) => $q->where(fn ($t) => $t->where('attachable_type', Ticket::class)->where('attachable_id', $ticketId))
                ->when($noteId !== null, fn ($n) => $n->orWhere(fn ($t) => $t->where('attachable_type', TicketNote::class)->where('attachable_id', $noteId))))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [
            'ticket' => (array) $ticket,
            'note' => $note === null ? null : (array) $note,
            'attachments' => $attachments,
        ];
    }

    /**
     * The baseline for retryState: taken inside the creating transaction, after every write
     * createTicketFromLockedEmail makes to the ticket and note.
     *
     * #5807: it travels in the queued job's payload (jobs.payload, and failed_jobs.payload after
     * a failure), so it carries no content: the ticket and note rows are each reduced to a
     * sha256 of their serialised values (retryFingerprint), the attachments to their ids.
     *
     * @return array{ticket?: string, note?: string|null, attachments?: list<int>}
     */
    private function retryBaseline(int $ticketId, ?int $noteId): array
    {
        return self::retryFingerprint($this->retryState($ticketId, $noteId)) ?? [];
    }

    /**
     * #5807: retryState with the ticket and note rows replaced by a sha256 of serialize() of
     * each, so two states compare equal exactly when their rows are identical in value and type,
     * as the !== on the rows themselves did. A row given as a hash already is kept. Public so
     * RetryEmailAttachments re-queues a payload queued before #5807 as its fingerprint, never
     * its raw rows.
     *
     * @param  array<string, mixed>|null  $state
     * @return array{ticket: mixed, note: mixed, attachments: mixed}|null
     */
    public static function retryFingerprint(?array $state): ?array
    {
        if ($state === null) {
            return null;
        }
        $hash = fn ($row) => is_array($row) ? hash('sha256', serialize($row)) : $row;

        return [
            'ticket' => $hash($state['ticket'] ?? null),
            'note' => $hash($state['note'] ?? null),
            'attachments' => $state['attachments'] ?? null,
        ];
    }

    /**
     * Why the retry must not write, or null when the email is still linked to the ticket and the
     * ticket, note and their attachments are exactly as the creating transaction left them.
     * With $lock, the rows are read FOR UPDATE ticket first, then note, then email: the order
     * TicketService::mergeTickets takes them (tickets, then their notes, then their emails), so
     * a merge of this ticket and this re-check wait on the ticket row instead of each holding a
     * row the other needs.
     */
    private function retryChange(int $emailId, int $ticketId, ?int $noteId, array $baseline, bool $lock): ?string
    {
        $now = $this->retryState($ticketId, $noteId, $lock);
        $email = Email::whereKey($emailId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($email === null) {
            return 'email_gone';
        }
        if ((int) $email->ticket_id !== $ticketId) {
            return 'email_relinked';
        }
        if ($now === null) {
            return 'ticket_gone';
        }
        if ($now['note'] === null) {
            return 'client_note_missing';
        }
        // #5807: both sides as fingerprints; a payload queued before #5807 carries the raw rows,
        // which are hashed the same way, so it compares as it did.
        $now = self::retryFingerprint($now);
        $was = self::retryFingerprint($baseline);
        foreach (['ticket' => 'ticket_changed', 'note' => 'note_changed', 'attachments' => 'attachments_changed'] as $key => $reason) {
            if (($was[$key] ?? null) !== $now[$key]) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Ids of the Attachment rows created while a retry runs; null when none is running. A retry
     * saves and restores the value around itself, so one nested inside another's Graph read
     * (as a second delivery could be) leaves the outer one's list intact. Ids leave the list
     * only once the discard has run over them (#5554).
     */
    private static ?array $retryStoredIds = null;

    /** The one created-listener that fills $retryStoredIds; see trackRetryStores (#5555). */
    private static ?\Closure $retryListener = null;

    /**
     * #5555: makes sure the created-listener that records what the retry stores is registered on
     * Attachment's current event dispatcher, re-registering it when the dispatcher was replaced
     * or its listeners were flushed. False when Attachment has no dispatcher or a NullDispatcher
     * (model events suppressed, #5715): then nothing the retry stored could be found again.
     */
    private function trackRetryStores(): bool
    {
        $dispatcher = \App\Models\Attachment::getEventDispatcher();
        // #5715: Model::withoutEvents installs a NullDispatcher, which accepts listeners and
        // fires none; that is suppression too.
        if ($dispatcher === null || $dispatcher instanceof \Illuminate\Events\NullDispatcher) {
            return false;
        }
        self::$retryListener ??= function (\App\Models\Attachment $a): void {
            if (self::$retryStoredIds !== null) {
                self::$retryStoredIds[] = (int) $a->id;
            }
        };
        $event = 'eloquent.created: '.\App\Models\Attachment::class;
        $registered = is_callable([$dispatcher, 'getRawListeners'])
            && in_array(self::$retryListener, $dispatcher->getRawListeners()[$event] ?? [], true);
        if (! $registered) {
            \App\Models\Attachment::created(self::$retryListener);
        }

        return true;
    }

    /**
     * #5394: one run of the retry of a new ticket's failed message read, by the queued
     * RetryEmailAttachments job after the creating transaction commits (a refusal whose cause
     * can clear is re-queued once, and that run reads Graph again, #5812). Its Graph read holds
     * no lock and no transaction. What it writes on success matches a first-read success:
     * attachToNewTicket, then the note's body_html as linkEmailToTicket builds it (forward
     * provenance line included) and the note links. The job runs notifyEmailAdded and the
     * RunTechnicianLoop dispatch after it returns (#5453).
     *
     * #5447/#5460: it writes only if, re-checked under lockForUpdate on the ticket, note and
     * email rows (taken in that order, see retryChange) in one short transaction, the email is
     * still linked to the ticket and the ticket's description/description_html, the note's
     * ticket/email/body/body_html and the attachments linked to either are exactly as the
     * creating transaction left them ($baseline). The same check runs once, unlocked, before
     * the Graph read, so a retry that would be refused anyway makes no Graph call. So does a
     * retry with nothing to read (email gone, graph_id or mailbox setting cleared, #5557), no
     * baseline (#5551) or no way to track what it stores (#5555). Each refusal writes nothing
     * and logs one status-only WARNING naming the reason.
     *
     * Run a second time with the same baseline, it is refused because the first run's writes
     * changed what it compares: ticket_changed when the first run wrote description_html
     * (inline images), attachments_changed when it only linked attachments (#5556). A run that
     * starts after the first has linked is refused at the unlocked check, before any Graph
     * call; one whose read overlaps the first's link is refused at the locked re-check and its
     * stored rows are discarded. Between two retries it therefore creates no duplicate rows or files; a writer
     * that takes no ticket row lock can still link its own copy (see retryState, #5547).
     *
     * #5454: the Attachment rows and files its read stores are force-deleted (row and file)
     * when it then links nothing: a refused re-check, a failed (rolled back) link transaction,
     * or a throw while storing. Rows whose force-delete throws, or whose file is still on disk
     * afterwards, are not retried; the WARNING carries how many were stored, how many were
     * discarded and the ids of the rest (#5545), also when loading them for discard throws
     * (#5554). A read that fails again, or returns no attachments, stores nothing and writes
     * nothing here; downloadEmailAttachments writes the failed read's own records.
     *
     * Returns null when the retry linked what it read or the read had no attachments;
     * otherwise the outcome for the job's #5558 marker: the reason, whether the job may
     * re-queue it (a refusal whose cause can clear may, see refusalCanClear; a failed read or a
     * throw may not) and the ids left undiscarded. #5801: a throw after the link wrote, whose
     * read-back of the link also threw, returns RETRY_LINK_UNKNOWN with the kept rows' ids, so
     * the job's marker says the link state is unknown instead of nothing being written.
     *
     * @param  array<string, mixed>|null  $baseline  retryBaseline() as the creating transaction left it
     * @return array{reason: string, requeueable: bool, undiscarded_attachment_ids: list<int>}|null
     */
    public function retryMessageRead(int $emailId, int $ticketId, ?int $noteId, ?array $baseline): ?array
    {
        $stage = 'lookup';
        $committed = false;
        $wrote = false;
        $discard = null;
        $outerStoredIds = self::$retryStoredIds;
        $outerLinked = self::$retryLinked;
        $outerLinkIds = self::$retryLinkIds;
        self::$retryLinkIds = [];
        self::$retryStoredIds = [];
        self::$retryLinked = false;
        try {
            $email = Email::find($emailId);
            $mailbox = Setting::getValue('graph_mailbox');
            $change = match (true) {
                $email === null => 'email_gone',
                ! $email->graph_id => 'graph_id_missing',
                ! $mailbox => 'mailbox_unset',
                $baseline === null => 'baseline_missing',
                default => $this->retryChange($emailId, $ticketId, $noteId, $baseline, lock: false),
            };
            if ($change === null && ! $this->trackRetryStores()) {
                $change = 'tracking_unavailable';
            }
            if ($change !== null) {
                $this->warnRetrySkipped($emailId, $ticketId, $change);

                return self::retryOutcome($change, self::refusalCanClear($change));
            }

            $stage = 'download';
            $attachmentService = app(AttachmentService::class);
            $attachments = $attachmentService->downloadEmailAttachments($email, app(GraphClient::class), $mailbox);
            if ($attachments === null) {
                // The read failed again; downloadEmailAttachments wrote its own record and
                // stored nothing. Final: the job writes the marker (#5558).
                return self::retryOutcome('read_failed', false);
            }
            // #5555: whatever the listener saw, everything the read returned is discarded on a refusal.
            self::$retryStoredIds = array_values(array_unique(array_merge(
                self::$retryStoredIds ?? [], array_map(fn ($a) => (int) $a->id, $attachments),
            )));
            if ($attachments === []) {
                return null;
            }

            $stage = 'link';
            self::$retryLinkIds = array_map(fn ($a) => (int) $a->id, $attachments);
            $change = DB::transaction(function () use ($emailId, $ticketId, $noteId, $baseline, $attachments, $attachmentService, &$committed, &$wrote): ?string {
                $change = $this->retryChange($emailId, $ticketId, $noteId, $baseline, lock: true);
                if ($change !== null) {
                    return $change;
                }
                // #5544: registered only on the write path, first among this transaction's
                // after-commit callbacks: a later one that throws after the commit must not
                // discard attachments that are now linked. A refusal's (empty) commit leaves it false.
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                    self::$retryLinked = true;
                });
                $email = Email::findOrFail($emailId);
                $ticket = Ticket::findOrFail($ticketId);
                $note = TicketNote::findOrFail($noteId);

                $this->attachToNewTicket($email, $ticket, $attachments, $attachmentService);

                $bodyHtml = $this->inlineBodyHtml($email, $attachments, $attachmentService);
                $forward = $this->forwardProvenance($email, $ticket);
                if ($bodyHtml !== null && $forward !== null) {
                    $bodyHtml = '<p>'.e($forward['line']).'</p>'.$bodyHtml;
                }
                if ($bodyHtml !== null) {
                    $note->update(['body_html' => $bodyHtml]);
                }

                foreach ($attachments as $attachment) {
                    $attachmentService->linkTo($attachment, 'App\\Models\\TicketNote', $note->id);
                }
                $wrote = true;

                return null;
            });
            if ($change !== null) {
                $stage = 'discard';
                $discard = $this->discardRetryStored();
                $this->warnRetrySkipped($emailId, $ticketId, $change, $discard);

                return self::retryOutcome($change, self::refusalCanClear($change), $discard['undiscarded_attachment_ids']);
            }

            return null;
        } catch (\Throwable $e) {
            // The ticket is already committed; a failed retry must not fail the email. A failed
            // Graph read never reaches here: downloadEmailAttachments catches it, logs it and
            // returns null. This arm is a throw from a lookup, from storing what the read
            // returned, from the link transaction (rolled back), from a later after-commit
            // callback of a committed link, or from a refusal's discard or record. C-56: ids,
            // the stage, the exception class and counts only, never the message.
            // linked is true only when the link transaction committed its writes before the
            // throw; then nothing is discarded, and the record still counts what the retry stored.
            // A discard that already ran is not run again.
            // #5708: the flag above is first only among this level's callbacks; one staged by a
            // nested transaction runs before it. So when the write path finished and the flag is
            // still false, whether the link committed is read back: a rolled-back link left the
            // stored rows unlinked. A read that throws keeps the rows (linked is then null).
            if (! $committed && $wrote) {
                $committed = $this->retryLinkPersisted($noteId);
                self::$retryLinked = $committed !== false;
            }
            $discard ??= $committed !== false
                ? ['stored_attachments' => count(array_unique(self::$retryStoredIds ?? []))] + self::NOTHING_DISCARDED
                : $this->discardRetryStored();
            try {
                Log::warning('[EmailService] Attachment retry after ticket creation threw', [
                    'email_id' => $emailId,
                    'ticket_id' => $ticketId,
                    'stage' => $stage,
                    'linked' => $committed,
                    'exception' => $e::class,
                ] + ($discard ?? self::NOTHING_DISCARDED));
            } catch (\Throwable) {
                // #5710: a logger that keeps failing must not escape the retry; the job's marker
                // (a ticket note as well as a record) still reports the outcome.
            }

            if ($committed === null) {
                // #5801: the rows were kept unread; whether they are linked is not known.
                return self::retryOutcome(self::RETRY_LINK_UNKNOWN, false, array_values(array_unique(self::$retryStoredIds ?? [])));
            }

            return $committed ? null : self::retryOutcome('retry_threw', false, ($discard ?? self::NOTHING_DISCARDED)['undiscarded_attachment_ids']);
        } finally {
            self::$retryStoredIds = $outerStoredIds;
            self::$retryLinked = $outerLinked;
            self::$retryLinkIds = $outerLinkIds;
        }
    }

    /**
     * #5802: the refusals a later run against the same payload can find cleared: an edit to the
     * ticket, note or their attachments that is undone, the mailbox setting restored, or model
     * events available again in another worker. The rest (the email or ticket gone, the email
     * moved to another ticket, no graph_id, no client note, no baseline) read the same rows or
     * the same payload again, so they are final at the first run.
     */
    private static function refusalCanClear(string $reason): bool
    {
        return in_array($reason, ['ticket_changed', 'note_changed', 'attachments_changed', 'mailbox_unset', 'tracking_unavailable'], true);
    }

    /** @return array{reason: string, requeueable: bool, undiscarded_attachment_ids: list<int>} */
    private static function retryOutcome(string $reason, bool $requeueable, array $undiscarded = []): array
    {
        return ['reason' => $reason, 'requeueable' => $requeueable, 'undiscarded_attachment_ids' => $undiscarded];
    }

    /**
     * #5708: whether every row the link writes that still exists (at least one) is linked to the
     * client note in the database: true or false, or null when the read itself throws. Only the
     * link's own rows are read, so neither a tracked id with no row (a store that removed its own
     * failed row, #5553/#5709) nor an unlinked row a skipped store left behind counts against it.
     */
    private function retryLinkPersisted(?int $noteId): ?bool
    {
        $ids = array_values(array_unique(self::$retryLinkIds));
        if ($ids === [] || $noteId === null) {
            return false;
        }
        try {
            $present = \App\Models\Attachment::withTrashed()->whereIn('id', $ids)->count();
            $linked = \App\Models\Attachment::withTrashed()->whereIn('id', $ids)
                ->where('attachable_type', TicketNote::class)->where('attachable_id', $noteId)
                ->count();

            return $present > 0 && $linked === $present;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Whether the running retry's link transaction committed; see abandonRetry. */
    private static bool $retryLinked = false;

    /** @var list<int> The ids of the rows the running retry's link writes; see retryLinkPersisted. */
    private static array $retryLinkIds = [];

    /**
     * For a RetryEmailAttachments job killed while its retry was running (a timeout): discards
     * what that retry stored unless its link committed, and returns the discard record with
     * linked: true when the link committed, false when it did not, null when that could not be
     * read (the rows are then kept and reported as undiscarded). The worker has already rolled
     * back an open transaction. #5708: the link level's flag is set after any after-commit
     * callback a nested transaction staged, so a kill in between is read back, as the retry's
     * catch arm does. With no retry running, nothing (linked false).
     *
     * @return array{linked: bool|null, stored_attachments: int, discarded_attachments: int, undiscarded_attachment_ids: list<int>}
     */
    public function abandonRetry(?int $noteId = null): array
    {
        if (self::$retryStoredIds === null) {
            return ['linked' => false] + self::NOTHING_DISCARDED;
        }
        $linked = self::$retryLinked ?: $this->retryLinkPersisted($noteId);
        if ($linked !== false) {
            $ids = array_values(array_unique(self::$retryStoredIds));

            return ['linked' => $linked, 'stored_attachments' => count($ids), 'discarded_attachments' => 0,
                'undiscarded_attachment_ids' => $linked === null ? $ids : []];
        }

        return ['linked' => false] + $this->discardRetryStored();
    }

    private const NOTHING_DISCARDED = ['stored_attachments' => 0, 'discarded_attachments' => 0, 'undiscarded_attachment_ids' => []];

    /** #5801: the retry's reason when its link could not be read back after a throw. */
    public const RETRY_LINK_UNKNOWN = 'link_state_unknown';

    /**
     * Force-deletes (row and stored file) the Attachment rows this retry stored. Does not throw.
     * Returns how many were stored, how many are gone row and file, and the ids of the rest: a
     * row whose force-delete threw, a row whose file is still on disk (Storage::delete returns
     * false rather than throwing, #5545), or every id when loading the rows threw (#5554).
     *
     * @return array{stored_attachments: int, discarded_attachments: int, undiscarded_attachment_ids: list<int>}
     */
    private function discardRetryStored(): array
    {
        $ids = array_values(array_unique(self::$retryStoredIds ?? []));
        if ($ids === []) {
            return self::NOTHING_DISCARDED;
        }
        try {
            $stored = \App\Models\Attachment::withTrashed()->whereIn('id', $ids)->get();
            $disk = Storage::disk('local');
        } catch (\Throwable) {
            // The catch arm calls this too; a throw here would escape the retry and fail the
            // job, skipping its outcome marker.
            // #5554: the ids are kept and reported, nothing was discarded.
            return ['stored_attachments' => count($ids), 'discarded_attachments' => 0, 'undiscarded_attachment_ids' => $ids];
        }
        $left = [];
        $discarded = 0;
        // A tracked id with no row (storeFromContent removed its own failed row, #5553) is
        // discarded when nothing is left under its directory.
        foreach (array_diff($ids, $stored->map(fn ($a) => (int) $a->id)->all()) as $goneId) {
            try {
                $gone = $disk->files("attachments/{$goneId}") === [];
            } catch (\Throwable) {
                $gone = false;
            }
            if ($gone) {
                $discarded++;
            } else {
                $left[] = (int) $goneId;
            }
        }
        foreach ($stored as $attachment) {
            // #5718: a delete a listener halted (forceDelete() returns false) keeps the row, and
            // is not counted as discarded; the row's absence is read back before counting.
            try {
                $halted = $attachment->forceDelete() === false;
            } catch (\Throwable) {
                $left[] = (int) $attachment->id;

                continue;
            }
            try {
                // #5553: a row whose storage_path update failed or never ran (a store killed by
                // the job's timeout) still names the placeholder, so the model hook did not
                // delete its file: the row's own directory (attachments/{id}, this row's only)
                // is removed too, then looked for.
                if (! $halted) {
                    $disk->deleteDirectory("attachments/{$attachment->id}");
                }
                $gone = ! $halted
                    && ! \App\Models\Attachment::withTrashed()->whereKey($attachment->id)->exists()
                    && ! $disk->exists($attachment->storage_path)
                    && $disk->files("attachments/{$attachment->id}") === [];
            } catch (\Throwable) {
                // What is left cannot be confirmed, so the id is reported as left, as when the
                // delete itself throws (#5717: kept on the conservative side).
                $gone = false;
            }
            if ($gone) {
                $discarded++;
            } else {
                $left[] = (int) $attachment->id;
            }
        }
        sort($left);
        self::$retryStoredIds = [];

        return ['stored_attachments' => count($ids), 'discarded_attachments' => $discarded, 'undiscarded_attachment_ids' => $left];
    }

    /**
     * C-56: status only — ids, the reason code and counts. No mailbox, body or vendor text.
     * #5546: the message names the event; the reason key says why.
     *
     * @param  array{stored_attachments: int, discarded_attachments: int, undiscarded_attachment_ids: list<int>}|null  $discard
     */
    private function warnRetrySkipped(int $emailId, int $ticketId, string $reason, ?array $discard = null): void
    {
        Log::warning('[EmailService] Attachment retry after ticket creation skipped', [
            'email_id' => $emailId,
            'ticket_id' => $ticketId,
            'reason' => $reason,
        ] + ($discard ?? self::NOTHING_DISCARDED));
    }

    /**
     * Native sender-wide client resolution, shared by the cockpit and held MCP
     * approval. Lock in stable ID order like ticket creation. An approval may
     * bind an exact cohort; never resolve an unseen newer email under that seal.
     *
     * @return array<int, int>
     */
    public function linkSenderClient(Email $email, int $clientId, ?array $expectedIds = null): array
    {
        return DB::transaction(function () use ($email, $clientId, $expectedIds): array {
            Client::findOrFail($clientId);
            $rows = Email::where('from_address', $email->from_address)
                ->whereNull('client_id')->orderBy('id')->lockForUpdate()->get();
            $ids = $rows->modelKeys();
            if (! in_array($email->id, $ids, true) || ($expectedIds !== null && $ids !== $expectedIds)) {
                throw new \DomainException('Sender backlog changed; re-stage resolution for a fresh approval.');
            }
            // ID-bound write, not a second open-ended sender query: a new arrival
            // between selection and update cannot be swept into this approval.
            Email::whereIn('id', $ids)->whereNull('client_id')->update(['client_id' => $clientId]);
            DB::afterCommit(fn () => $this->forgetFolderCounts());

            return $ids;
        });
    }

    /**
     * Resolve the sender to a person and/or client.
     */
    public function resolveSender(Email $email): Email
    {
        $fromAddress = strtolower($email->from_address);

        // 0. Vendor notification emails: resolve by the actual user in the body,
        // not the vendor's noreply address. Must run before generic person lookup
        // to avoid matching a stale Person record for the noreply address.
        if (MeshEmailParser::isMeshDeliveryRequest($email)) {
            return $this->resolveFromMeshDeliveryRequest($email);
        }
        if (ZorusEmailParser::isZorusUnblockRequest($email)) {
            return $this->resolveFromZorusUnblockRequest($email);
        }

        // 1. Check if sender is a staff member
        $user = User::where('email', $fromAddress)->first();
        if ($user) {
            $email->update(['user_id' => $user->id]);

            return $email;
        }

        // 2. Exact match by email address (includes additional emails)
        $person = Person::whereEmailMatch($fromAddress)->first();
        if ($person) {
            $email->update([
                'person_id' => $person->id,
                'client_id' => $person->client_id,
            ]);

            return $email;
        }

        $domain = $email->fromDomain();
        if (! $domain || in_array(strtolower($domain), self::FREE_EMAIL_DOMAINS)) {
            return $email; // Can't resolve free email domains
        }

        // 3. Match client by website domain
        $client = Client::where('website', 'like', "%{$domain}%")
            ->active()
            ->first();

        if ($client) {
            $email->update(['client_id' => $client->id]);

            return $email;
        }

        // 4. Match client via people with same domain (includes additional emails)
        $personWithDomain = Person::whereEmailDomain($domain)
            ->whereNotNull('client_id')
            ->first();

        if ($personWithDomain) {
            $email->update(['client_id' => $personWithDomain->client_id]);

            return $email;
        }

        return $email;
    }

    /**
     * Resolve client/contact from a Mesh delivery request email.
     * Extracts the recipient email from the parsed body and runs the same
     * resolution chain (person match → website domain → people domain).
     */
    private function resolveFromMeshDeliveryRequest(Email $email): Email
    {
        $parsed = MeshEmailParser::parse($email);
        $recipientEmail = $parsed['recipient'] ?? null;

        if (! $recipientEmail) {
            return $email;
        }

        // Note: parse() HTML-escapes values, but we need the raw email for lookups
        $recipientEmail = strtolower(html_entity_decode($recipientEmail));

        // Try exact person match on the recipient
        $person = Person::whereEmailMatch($recipientEmail)->first();
        if ($person) {
            $email->update([
                'person_id' => $person->id,
                'client_id' => $person->client_id,
            ]);

            return $email;
        }

        // Fall back to domain-based resolution (same as steps 2-3 above)
        $recipientDomain = Str::after($recipientEmail, '@');
        if (! $recipientDomain || in_array($recipientDomain, self::FREE_EMAIL_DOMAINS)) {
            return $email;
        }

        $client = Client::where('website', 'like', "%{$recipientDomain}%")
            ->active()
            ->first();

        if ($client) {
            $email->update(['client_id' => $client->id]);

            return $email;
        }

        $personWithDomain = Person::whereEmailDomain($recipientDomain)
            ->whereNotNull('client_id')
            ->first();

        if ($personWithDomain) {
            $email->update(['client_id' => $personWithDomain->client_id]);

            return $email;
        }

        return $email;
    }

    /**
     * Resolve client/contact from a Zorus domain unblock request email.
     *
     * Resolution strategy (two paths, first match wins):
     * 1. Company name → Zorus API → zorus_customer_id → client
     * 2. Hostname → asset (by hostname or zorus_endpoint_id) → client
     *
     * Then: person by name match within client, or via shared contract assignments.
     */
    private function resolveFromZorusUnblockRequest(Email $email): Email
    {
        $parsed = ZorusEmailParser::parse($email);
        if (! $parsed) {
            return $email;
        }

        $companyName = $parsed['company_name'] ? html_entity_decode($parsed['company_name']) : null;
        $hostname = $parsed['hostname'] ? html_entity_decode($parsed['hostname']) : null;

        $client = null;
        $asset = null;
        $resolvedVia = 'none';

        // Strategy 1: company name → Zorus API → client
        if ($companyName) {
            $client = ZorusEmailParser::resolveClient($companyName);
            if ($client) {
                $resolvedVia = 'api';
            }
        }

        // Strategy 2: hostname → asset → client (fallback if API lookup fails).
        // Fail closed (card 6abe578e, Z-S2): a hostname matching assets of MORE than
        // one Zorus-mapped client is not attributable, so the email stays unattributed
        // and only the count is logged. Within the one matching client, more than one
        // matching asset means no asset link; the client attribution stands.
        if (! $client && $hostname) {
            $matches = \App\Models\Asset::where(fn ($q) => $q
                ->whereRaw('LOWER(hostname) = ?', [strtolower($hostname)])
                ->orWhereRaw('LOWER(name) = ?', [strtolower($hostname)]))
                ->whereHas('client', fn ($q) => $q->whereNotNull('zorus_customer_id'))
                ->orderBy('id')
                ->get(['id', 'client_id']);

            $clientIds = $matches->pluck('client_id')->unique()->values();

            if ($clientIds->count() > 1) {
                Log::info('[EmailService] Zorus unblock request: hostname matches assets of more than one client; left unattributed', [
                    'email_id' => $email->id,
                    'matching_client_count' => $clientIds->count(),
                ]);

                return $email;
            }

            if ($clientIds->count() === 1) {
                $client = Client::find($clientIds->first());
                $asset = $matches->count() === 1 ? \App\Models\Asset::find($matches->first()->id) : null;
                $resolvedVia = 'hostname';
            }
        }

        if (! $client) {
            Log::info('[EmailService] Zorus unblock request: no client match', [
                'email_id' => $email->id,
                'company_name' => $companyName,
                'hostname' => $hostname,
            ]);

            return $email;
        }

        $updates = ['client_id' => $client->id];

        // Find the asset within this client if we didn't already. More than one
        // match is ambiguous: no asset link (Z-S2), the client attribution stands.
        if (! $asset && $hostname) {
            $assetMatches = \App\Models\Asset::where('client_id', $client->id)
                ->where(fn ($q) => $q->whereRaw('LOWER(hostname) = ?', [strtolower($hostname)])
                    ->orWhereRaw('LOWER(name) = ?', [strtolower($hostname)]))
                ->orderBy('id')
                ->limit(2)
                ->get();

            $asset = $assetMatches->count() === 1 ? $assetMatches->first() : null;

            if ($assetMatches->count() > 1) {
                Log::info('[EmailService] Zorus unblock request: hostname matches more than one asset in the client; no asset link', [
                    'email_id' => $email->id,
                    'client_id' => $client->id,
                ]);
            }
        }

        // Resolve person: try name match first, then contract-based
        if ($companyName) {
            $person = Person::where('client_id', $client->id)
                ->whereRaw("CONCAT(first_name, ' ', last_name) = ?", [$companyName])
                ->first();

            if ($person) {
                $updates['person_id'] = $person->id;
            }
        }

        if (! isset($updates['person_id']) && $asset) {
            $sharedContractIds = $asset->contracts()->pluck('contracts.id');
            if ($sharedContractIds->isNotEmpty()) {
                $person = Person::where('client_id', $client->id)
                    ->whereHas('contracts', fn ($q) => $q->whereIn('contracts.id', $sharedContractIds))
                    ->first();

                if ($person) {
                    $updates['person_id'] = $person->id;
                }
            }
        }

        $email->update($updates);

        Log::info('[EmailService] Resolved Zorus unblock request', [
            'email_id' => $email->id,
            'client_id' => $client->id,
            'person_id' => $updates['person_id'] ?? null,
            'hostname' => $hostname,
            'strategy' => $resolvedVia,
        ]);

        return $email;
    }

    /** Cache key and TTL (seconds) for the /emails folder-rail counts. */
    public const FOLDER_COUNTS_CACHE_KEY = 'emails:folder_counts';

    public const FOLDER_COUNTS_TTL = 30;

    /**
     * The mailbox folders, keyed by the `preset` query value. The pre-mailbox
     * preset names stay working as aliases (old links, saved defaults).
     */
    public const FOLDER_ALIASES = [
        'inbox' => 'inbox',
        'needs_attention' => 'inbox',
        'filed' => 'filed',
        'archive' => 'archive',
        'dismissed' => 'archive',
        'sent' => 'sent',
        'outbound' => 'sent',
        'all' => 'all',
        'inbound' => 'inbound',
    ];

    /** Resolve a `preset` query value (new name or legacy alias) to its folder, or null. */
    public function resolveFolder(?string $preset): ?string
    {
        return self::FOLDER_ALIASES[$preset ?? ''] ?? null;
    }

    /**
     * Whether the list applies the 7-day default window: the All mail folder (or
     * no folder and no direction) with no date and no search set.
     */
    public function appliesDefaultWindow(array $filters): bool
    {
        $raw = $filters['preset'] ?? null;
        $folder = $this->resolveFolder($raw);

        if (! ($folder === 'all' || (! $raw && empty($filters['direction'])))) {
            return false;
        }

        return empty($filters['date_from']) && empty($filters['date_to']) && empty($filters['search']);
    }

    /**
     * Folder-rail counts in one grouped query, cached briefly like the sidebar
     * badge. Each CASE mirrors the list scope of the same folder in
     * getEmailList(); the feature tests hold count == list total per folder.
     * all = the All mail default window (last 7 days).
     *
     * @return array{inbox: int, filed: int, archive: int, sent: int, all: int, no_client: int}
     */
    public function folderCounts(): array
    {
        return Cache::remember(self::FOLDER_COUNTS_CACHE_KEY, self::FOLDER_COUNTS_TTL, function () {
            $in = EmailDirection::Inbound->value;
            $out = EmailDirection::Outbound->value;

            $row = Email::query()->toBase()->selectRaw(
                'SUM(CASE WHEN direction = ? AND ticket_id IS NULL AND dismissed_at IS NULL THEN 1 ELSE 0 END) AS inbox,'
                .' SUM(CASE WHEN direction = ? AND ticket_id IS NOT NULL THEN 1 ELSE 0 END) AS filed,'
                .' SUM(CASE WHEN dismissed_at IS NOT NULL THEN 1 ELSE 0 END) AS archive,'
                .' SUM(CASE WHEN direction = ? THEN 1 ELSE 0 END) AS sent,'
                .' SUM(CASE WHEN received_at >= ? THEN 1 ELSE 0 END) AS all_recent,'
                .' SUM(CASE WHEN direction = ? AND ticket_id IS NULL AND dismissed_at IS NULL AND client_id IS NULL THEN 1 ELSE 0 END) AS no_client',
                [$in, $in, $out, now()->subDays(7), $in]
            )->first();

            return [
                'inbox' => (int) ($row->inbox ?? 0),
                'filed' => (int) ($row->filed ?? 0),
                'archive' => (int) ($row->archive ?? 0),
                'sent' => (int) ($row->sent ?? 0),
                'all' => (int) ($row->all_recent ?? 0),
                'no_client' => (int) ($row->no_client ?? 0),
            ];
        });
    }

    public function forgetFolderCounts(): void
    {
        Cache::forget(self::FOLDER_COUNTS_CACHE_KEY);
    }

    /** Set is_read on the given emails (bulk Mark read / Mark unread). */
    public function bulkSetRead(array $emailIds, bool $read): int
    {
        return Email::whereIn('id', $emailIds)->update(['is_read' => $read]);
    }

    /**
     * Get a filtered, paginated list of emails.
     */
    public function getEmailList(array $filters): LengthAwarePaginator
    {
        $query = Email::with(['client', 'person', 'user', 'ticket' => fn ($q) => $q->select('id', 'halo_id', 'subject', 'category_id'), 'ticket.categoryNode.parent.parent'])
            ->orderByDesc('received_at');

        $preset = $this->resolveFolder($filters['preset'] ?? null);

        // Folder scopes (legacy preset names arrive here already aliased)
        if ($preset === 'inbox') {
            $query->needsAttention();
        } elseif ($preset === 'filed') {
            $query->inbound()->whereNotNull('ticket_id');
        } elseif ($preset === 'inbound') {
            $query->inbound();
        } elseif ($preset === 'sent') {
            $query->where('direction', EmailDirection::Outbound);
        } elseif ($preset === 'archive') {
            $query->whereNotNull('dismissed_at');
        }

        // Direction filter (when not using a preset)
        if (empty($filters['preset']) && ! empty($filters['direction'])) {
            $query->where('direction', $filters['direction']);
        }

        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }

        if (isset($filters['is_read']) && $filters['is_read'] !== '') {
            $query->where('is_read', (bool) $filters['is_read']);
        }

        if (! empty($filters['date_from'])) {
            $query->where('received_at', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->where('received_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        if (! empty($filters['client_id'])) {
            $query->where('client_id', $filters['client_id']);
        }

        if (! empty($filters['no_client'])) {
            $query->noClient();
        }

        // Default to last 7 days only for the All mail view with no date/search filters
        if ($this->appliesDefaultWindow($filters)) {
            $query->where('received_at', '>=', now()->subDays(7));
        }

        return $query->paginate(50)->withQueryString();
    }

    public function dismissEmail(Email $email, int $userId): void
    {
        $email->update([
            'dismissed_at' => now(),
            'dismissed_by' => $userId,
        ]);
    }

    public function undismissEmail(Email $email): void
    {
        $email->update([
            'dismissed_at' => null,
            'dismissed_by' => null,
        ]);
    }

    public function bulkDismiss(array $emailIds, int $userId): int
    {
        return Email::whereIn('id', $emailIds)
            ->whereNull('dismissed_at')
            ->update([
                'dismissed_at' => now(),
                'dismissed_by' => $userId,
            ]);
    }

    public function bulkLinkToTicket(array $emailIds, int $ticketId): int
    {
        $ticket = Ticket::findOrFail($ticketId);
        $count = 0;

        foreach (Email::whereIn('id', $emailIds)->whereNull('ticket_id')->get() as $email) {
            $this->linkEmailToTicket($email, $ticket);
            $count++;
        }

        return $count;
    }

    /**
     * Send a reply to an inbound email via Graph API.
     *
     * Body is plain text — converted to HTML server-side to avoid XSS.
     * Outbound Email record is stored only after Graph confirms delivery (202).
     *
     * Uses Graph's native reply endpoint when graph_id is available (proper threading).
     * Falls back to sendMail for emails without graph_id (no threading).
     */
    public function sendReply(Email $original, string $bodyText, ?array $cc = null): Email
    {
        $mailbox = Setting::getValue('graph_mailbox');
        if (! $mailbox) {
            throw new GraphClientException('No mailbox configured (graph_mailbox setting is empty).');
        }

        // Build HTML body from plain text + signature
        $bodyHtml = $this->buildHtmlBody($bodyText, auth()->id());

        $replySubject = str_starts_with($original->subject, 'Re:')
            ? $original->subject
            : "Re: {$original->subject}";

        if ($original->graph_id) {
            // Use Graph's native reply endpoint — handles In-Reply-To/References automatically
            $payload = [
                'message' => [
                    'body' => ['contentType' => 'HTML', 'content' => $bodyHtml],
                ],
                'comment' => '', // Required but we use body instead
            ];

            if ($cc) {
                $payload['message']['ccRecipients'] = array_map(fn (string $addr) => [
                    'emailAddress' => ['address' => strtolower(trim($addr))],
                ], $cc);
            }

            $this->graphClient->post("users/{$mailbox}/messages/{$original->graph_id}/reply", $payload);
        } else {
            // Fallback: sendMail, whose payload carries no In-Reply-To or References header.
            // Whether the recipient's client threads the result is not observable from here, so
            // this record names the route taken and the headers omitted, and predicts nothing
            // about the other end. It is emitted before the send, so it states the route chosen
            // rather than a completed delivery: a failed post throws and stores no outbound row.
            Log::warning('[EmailService] Replying to email without graph_id — replying via sendMail, whose payload carries no threading headers', [
                'email_id' => $original->id,
                'send_path' => 'sendMail',
                'threading_headers' => false,
            ]);

            $payload = [
                'message' => [
                    'subject' => $replySubject,
                    'body' => ['contentType' => 'HTML', 'content' => $bodyHtml],
                    'toRecipients' => [['emailAddress' => [
                        'address' => $original->from_address,
                        'name' => $original->from_name,
                    ]]],
                ],
            ];

            if ($cc) {
                $payload['message']['ccRecipients'] = array_map(fn (string $addr) => [
                    'emailAddress' => ['address' => strtolower(trim($addr))],
                ], $cc);
            }

            $this->graphClient->post("users/{$mailbox}/sendMail", $payload);
        }

        // Store outbound record only after successful send
        return Email::create([
            'graph_id' => null,
            'direction' => 'outbound',
            'from_address' => strtolower($mailbox),
            'from_name' => null,
            'to_recipients' => [['name' => $original->from_name, 'address' => $original->from_address]],
            'cc_recipients' => $cc ? array_map(fn ($a) => ['address' => strtolower(trim($a))], $cc) : null,
            'subject' => $replySubject,
            'body_preview' => mb_substr($bodyText, 0, 500),
            'body_text' => $bodyText,
            'body_html' => $bodyHtml,
            'conversation_id' => $original->conversation_id,
            'internet_message_id' => null,
            'in_reply_to' => $original->internet_message_id,
            'has_attachments' => false,
            'importance' => 'normal',
            'received_at' => now(),
            'is_read' => true,
            'client_id' => $original->client_id,
            'person_id' => $original->person_id,
            'user_id' => $original->user_id,
            'ticket_id' => $original->ticket_id,
        ]);
    }

    /**
     * Send a new email (not a reply) via Graph API. With $waitOnRateLimit false, a 429 fails the
     * send at once instead of waiting and trying again.
     */
    public function sendNew(string $to, string $subject, string $bodyText, ?string $toName = null, ?array $cc = null, ?int $userId = null, array $redact = [], string $redactLabel = '[signing link]', bool $waitOnRateLimit = true): Email
    {
        $mailbox = Setting::getValue('graph_mailbox');
        if (! $mailbox) {
            throw new \App\Services\Graph\GraphMailboxMissingException('No mailbox configured (graph_mailbox setting is empty).');
        }

        $bodyHtml = $this->buildHtmlBody($bodyText, $userId);

        $payload = [
            'message' => [
                'subject' => $subject,
                'body' => ['contentType' => 'HTML', 'content' => $bodyHtml],
                'toRecipients' => [['emailAddress' => [
                    'address' => strtolower(trim($to)),
                    'name' => $toName,
                ]]],
            ],
        ];

        if ($cc) {
            $payload['message']['ccRecipients'] = array_map(fn (string $addr) => [
                'emailAddress' => ['address' => strtolower(trim($addr))],
            ], $cc);
        }

        if ($waitOnRateLimit) {
            $this->graphClient->post("users/{$mailbox}/sendMail", $payload);
        } else {
            $this->graphClient->postWithoutRateLimitWait("users/{$mailbox}/sendMail", $payload);
        }

        $resolved = $this->resolveRecipient(strtolower(trim($to)));

        return Email::create([
            'graph_id' => null,
            'direction' => 'outbound',
            'from_address' => strtolower($mailbox),
            'from_name' => null,
            'to_recipients' => [['name' => $toName, 'address' => strtolower(trim($to))]],
            'cc_recipients' => $cc ? array_map(fn ($a) => ['address' => strtolower(trim($a))], $cc) : null,
            'subject' => $subject,
            'body_preview' => mb_substr(str_replace($redact, $redactLabel, $bodyText), 0, 500),
            'body_text' => str_replace($redact, $redactLabel, $bodyText),
            'body_html' => str_replace($redact, $redactLabel, $bodyHtml),
            'conversation_id' => null,
            'internet_message_id' => null,
            'in_reply_to' => null,
            'has_attachments' => false,
            'importance' => 'normal',
            'received_at' => now(),
            'is_read' => true,
            'client_id' => $resolved['client_id'],
            'person_id' => $resolved['person_id'],
            'user_id' => $resolved['user_id'],
        ]);
    }

    /**
     * Send a ticket reply note to the ticket's contact via Graph API.
     *
     * Returns the Email record if sent, null if silently skipped (no mailbox configured
     * or no contact email). Caller is responsible for showing appropriate flash messages.
     */
    public function sendTicketReplyNote(Ticket $ticket, TicketNote $note, ?string $toEmail = null, array $ccEmails = []): ?Email
    {
        if ($ticket->fresh()?->isUnverifiedContactIntake() || $note->fresh()?->isUnverifiedContactIntake()) {
            throw new ContactIntakeContainedException('Unverified contact intake.');
        }

        $mailbox = Setting::getValue('graph_mailbox');
        $toEmail = $toEmail ?: $ticket->contact?->email;

        if (! $mailbox || ! $toEmail) {
            Log::info('[EmailService] Skipping ticket reply email', [
                'ticket_id' => $ticket->id,
                'reason' => ! $mailbox ? 'no graph_mailbox configured' : 'no contact email',
            ]);

            return null;
        }

        // Use "Re:" only for email-sourced tickets — other sources are first contact
        $prefix = $ticket->source === TicketSource::Email ? 'Re: ' : '';
        $subject = $prefix.'['.$ticket->display_id.'] '.$ticket->subject;
        $bodyHtml = $this->buildHtmlBody($note->body, $note->author_id);

        // Resolve TO recipient name from contacts if possible
        $toName = '';
        if (strtolower(trim($toEmail)) === strtolower($ticket->contact?->email ?? '')) {
            $toName = $ticket->contact->fullName ?? '';
        }

        $payload = [
            'message' => [
                'subject' => $subject,
                'body' => ['contentType' => 'HTML', 'content' => $bodyHtml],
                'toRecipients' => [[
                    'emailAddress' => [
                        'address' => strtolower(trim($toEmail)),
                        'name' => $toName,
                    ],
                ]],
            ],
        ];

        if ($ccEmails) {
            $payload['message']['ccRecipients'] = array_map(fn (string $addr) => [
                'emailAddress' => ['address' => strtolower(trim($addr))],
            ], $ccEmails);
        }

        $this->graphClient->post("users/{$mailbox}/sendMail", $payload);

        // Build CC recipients array for Email record
        $ccRecipientsData = $ccEmails
            ? array_map(fn ($addr) => ['address' => strtolower(trim($addr)), 'name' => null], $ccEmails)
            : null;

        // Record outbound email — graph_id is NULL (Graph returns 202 with no body)
        try {
            return Email::create([
                'graph_id' => null,
                'direction' => 'outbound',
                'from_address' => strtolower($mailbox),
                'from_name' => null,
                'to_recipients' => [['address' => strtolower(trim($toEmail)), 'name' => $toName ?: null]],
                'cc_recipients' => $ccRecipientsData,
                'subject' => $subject,
                'body_preview' => mb_substr($note->body, 0, 500),
                'body_text' => $note->body,
                'body_html' => $bodyHtml,
                'conversation_id' => null,
                'internet_message_id' => null,
                'in_reply_to' => null,
                'has_attachments' => false,
                'importance' => 'normal',
                'received_at' => now(),
                'is_read' => true,
                'client_id' => $ticket->client_id,
                'person_id' => $ticket->contact_id,
                'ticket_id' => $ticket->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('[EmailService] Email sent but record creation failed', [
                'ticket_id' => $ticket->id,
                'to' => $toEmail,
                'subject' => $subject,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Resolve an outbound recipient address to client_id/person_id.
     * Same 3-step logic as resolveSender, but for outbound emails.
     */
    public function resolveRecipient(string $address): array
    {
        $result = ['client_id' => null, 'person_id' => null, 'user_id' => null];

        // 0. Check if recipient is a staff member
        $user = User::where('email', $address)->first();
        if ($user) {
            $result['user_id'] = $user->id;

            return $result;
        }

        // 1. Exact match by email address (includes additional emails)
        $person = Person::whereEmailMatch($address)->first();
        if ($person) {
            $result['person_id'] = $person->id;
            $result['client_id'] = $person->client_id;

            return $result;
        }

        $parts = explode('@', $address);
        $domain = $parts[1] ?? null;
        if (! $domain || in_array(strtolower($domain), self::FREE_EMAIL_DOMAINS)) {
            return $result;
        }

        // 2. Match client by website domain
        $client = Client::where('website', 'like', "%{$domain}%")
            ->active()
            ->first();

        if ($client) {
            $result['client_id'] = $client->id;

            return $result;
        }

        // 3. Match client via people with same domain (includes additional emails)
        $personWithDomain = Person::whereEmailDomain($domain)
            ->whereNotNull('client_id')
            ->first();

        if ($personWithDomain) {
            $result['client_id'] = $personWithDomain->client_id;

            return $result;
        }

        return $result;
    }

    /**
     * Convert markdown body to email-safe HTML and append email signature.
     *
     * Signature priority: user's personal signature → global signature → none.
     */
    private function buildHtmlBody(string $text, ?int $userId = null): string
    {
        $style = 'font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.6; color: #374151;';
        $html = '<div style="'.$style.'">'.MarkdownRenderer::render($text).'</div>';

        // User signature takes priority, fall back to global
        $signature = null;
        if ($userId) {
            $signature = User::where('id', $userId)->value('email_signature');
        }
        $signature = $signature ?: Setting::getValue('email_signature');

        if ($signature) {
            $sigStyle = $style.' color: #6b7280; font-size: 13px;';
            $html .= '<br><div style="'.$sigStyle.'">'.MarkdownRenderer::render($signature).'</div>';
        }

        return $html;
    }

    /**
     * Map a Graph API message response to Email model attributes.
     */
    private function mapGraphMessage(array $msg): array
    {
        $from = $msg['from']['emailAddress'] ?? [];
        $headers = $msg['internetMessageHeaders'] ?? [];

        $inReplyTo = null;
        foreach ($headers as $header) {
            if (strcasecmp($header['name'] ?? '', 'In-Reply-To') === 0) {
                $inReplyTo = $header['value'] ?? null;
                break;
            }
        }

        return [
            'internet_message_id' => $msg['internetMessageId'] ?? null,
            'conversation_id' => $msg['conversationId'] ?? null,
            'in_reply_to' => $inReplyTo,
            'direction' => 'inbound',
            'from_address' => strtolower($from['address'] ?? ''),
            'from_name' => $from['name'] ?? null,
            'to_recipients' => $this->mapRecipients($msg['toRecipients'] ?? []),
            'cc_recipients' => $this->mapRecipients($msg['ccRecipients'] ?? []),
            'subject' => $msg['subject'] ?? '(no subject)',
            'body_preview' => mb_substr($msg['bodyPreview'] ?? '', 0, 500),
            'body_text' => $this->extractPlainText($msg['body']['content'] ?? null),
            'body_html' => $msg['body']['content'] ?? null,
            'has_attachments' => $msg['hasAttachments'] ?? false,
            'importance' => strtolower($msg['importance'] ?? 'normal'),
            'received_at' => $msg['receivedDateTime'] ?? now(),
        ];
    }

    /**
     * Extract readable plain text from HTML email body.
     */
    public function extractPlainText(?string $html): ?string
    {
        if (! $html) {
            return null;
        }

        try {
            return Html2Text::convert($html, ['ignore_errors' => true]);
        } catch (\Throwable $e) {
            Log::warning('[EmailService] Failed to extract plain text from email', [
                'error' => $e->getMessage(),
            ]);

            return strip_tags($html);
        }
    }

    /**
     * Map Graph recipient arrays to [{name, address}, ...] format.
     */
    private function mapRecipients(array $recipients): ?array
    {
        if (empty($recipients)) {
            return null;
        }

        return array_map(fn ($r) => [
            'name' => $r['emailAddress']['name'] ?? null,
            'address' => strtolower($r['emailAddress']['address'] ?? ''),
        ], $recipients);
    }
}
