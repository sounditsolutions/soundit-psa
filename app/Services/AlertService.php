<?php

namespace App\Services;

use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\NoteType;
use App\Enums\TicketSource;
use App\Enums\TicketType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\User;
use App\Support\TriageConfig;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AlertService
{
    use DetectsConcurrencyErrors;

    /** The most runs transaction() gives its closure, for every reason together. */
    private const WRITE_TRIES = 3;

    public function __construct(
        private readonly TicketService $ticketService,
    ) {}

    /**
     * Run $write in a transaction. It is run again from the start when it ends in a
     * deadlock or a lock wait timeout, in an AlertClientRemovedException, or in another
     * exception that $runAgain accepts: at most WRITE_TRIES runs for all of these
     * together. Any other exception, and that of the last run, goes to the caller.
     *
     * When this one runs inside another transaction, a deadlock or a lock wait timeout
     * is not run again: it goes to the caller at once. With no such outer
     * transaction, one in a transaction inside $write is run again.
     *
     * With $clientIsFixed a removed client is not run again: the caller names the
     * client, so another run would find the same one.
     *
     * $write must read the device itself, before anything else it reads without a
     * lock: on MariaDB the first plain SELECT of a transaction fixes what later
     * ones see.
     *
     * @template T
     *
     * @param  \Closure(): T  $write
     * @param  (\Closure(\Throwable): bool)|null  $runAgain
     * @return T
     */
    public function transaction(\Closure $write, ?\Closure $runAgain = null, bool $clientIsFixed = false): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return DB::transaction($write);
            } catch (\Throwable $e) {
                if ($try >= self::WRITE_TRIES) {
                    throw $e;
                }

                // With an outer transaction open, only its owner can start again.
                // A deadlock in a transaction inside $write is run again.
                $again = $this->causedByConcurrencyError($e)
                    ? DB::transactionLevel() === 0
                    : ($e instanceof AlertClientRemovedException && ! $clientIsFixed) || ($runAgain !== null && $runAgain($e));

                if (! $again) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Call this after an alert was written, in the same transaction, so that the
     * exception undoes the write.
     *
     * A write that sets client_id takes a shared lock on the client's row (foreign
     * key), so it has waited for a merge of that client. Only a locking read sees
     * what the merge did, and it locks nothing that is not locked already.
     *
     * Any other write does not lock the client's row, and a lock on it here would be
     * taken after the alert's, while a merge takes the client's first. It is not
     * needed for a merge: the alert is stored already, so a merge that is running
     * moves it. A deletion that commits while the event runs may not be seen. The
     * alert then ends as if the event had come first: a deletion leaves alerts alone.
     *
     * @throws AlertClientRemovedException
     */
    public function refuseRemovedClient(Alert $alert): void
    {
        $clientRowIsLocked = $alert->wasRecentlyCreated || $alert->wasChanged('client_id');

        if (self::clientIsRemoved($alert->client_id, $clientRowIsLocked)) {
            throw new AlertClientRemovedException($alert->source, $alert->client_id, $alert->asset_id);
        }
    }

    /**
     * Call this before a ticket is made from $alert, or before $alert is attached to
     * one. It waits for a merge of the client that is running and reads the alert
     * again: the merge moves it to the surviving client.
     *
     * The lock is not held afterwards. A client removed between this check and the
     * write is not seen.
     *
     * @throws AlertClientRemovedException
     */
    public function refuseTicketForRemovedClient(Alert $alert): void
    {
        do {
            $clientId = $alert->client_id;
            $removed = self::clientIsRemoved($clientId);
            $alert->refresh();
        } while ($alert->client_id !== $clientId);

        if ($removed) {
            throw new AlertClientRemovedException($alert->source, $clientId, $alert->asset_id);
        }
    }

    public static function clientIsRemoved(?int $clientId, bool $lock = true): bool
    {
        return $clientId !== null
            && Client::whereKey($clientId)->when($lock, fn ($client) => $client->sharedLock())->value('id') === null;
    }

    /**
     * Create or update an alert (upsert with dedup).
     */
    public function upsert(
        AlertSource $source,
        string $sourceAlertId,
        array $data,
    ): Alert {
        $existing = Alert::where('source', $source)
            ->where('source_alert_id', $sourceAlertId)
            ->whereIn('status', [AlertStatus::Active, AlertStatus::Acknowledged, AlertStatus::Ticketed])
            ->first();

        if ($existing) {
            self::refuseOtherClient($existing, $source, $data['client_id'] ?? null, 'update');

            // Re-fired — update existing
            $existing->update([
                'message' => $data['message'] ?? $existing->message,
                'fired_at' => $data['fired_at'] ?? $existing->fired_at,
                'refired_count' => $existing->refired_count + 1,
                'metadata' => array_merge($existing->metadata ?? [], $data['metadata'] ?? []),
            ]);

            DB::afterCommit(fn () => Log::debug("[Alert] Re-fired {$source->value} alert {$sourceAlertId}", [
                'alert_id' => $existing->id,
                'refired_count' => $existing->refired_count,
            ]));

            return $existing;
        }

        // The `alerts` table has unique(source, source_alert_id) (the
        // create_alerts_table migration), so a given key is owned by exactly
        // one row for the table's entire lifetime, even after that row
        // resolves. Without this branch, any source whose alert resolves and
        // later recurs under the same source_alert_id would hit a duplicate-key
        // error on the INSERT below instead of getting an alert. So a resolved
        // row under this key is revived in place, reset to Active for the new
        // occurrence, rather than a second row being created (which the index
        // forbids) or the occurrence being lost.
        $resolved = Alert::where('source', $source)
            ->where('source_alert_id', $sourceAlertId)
            ->where('status', AlertStatus::Resolved)
            ->first();

        if ($resolved) {
            self::refuseOtherClient($resolved, $source, $data['client_id'] ?? null, 'revive');

            $metadata = array_merge($resolved->metadata ?? [], $data['metadata'] ?? []);
            if ($resolved->ticket_id !== null) {
                $metadata['previous_ticket_id'] = $resolved->ticket_id;
            }
            if ($resolved->resolved_at !== null) {
                $metadata['previous_resolved_at'] = $resolved->resolved_at->toIso8601String();
            }

            // title and severity are overwritten unconditionally: every caller
            // passes both. Everything else that is not part of "this occurrence
            // is new" falls back to the resolved row's value when the payload
            // omits it, as the re-fire branch above does.
            $resolved->update([
                'asset_id' => $data['asset_id'] ?? $resolved->asset_id,
                'client_id' => $data['client_id'] ?? $resolved->client_id,
                'severity' => $data['severity'],
                'status' => AlertStatus::Active,
                'title' => $data['title'],
                'message' => $data['message'] ?? $resolved->message,
                'hostname' => $data['hostname'] ?? $resolved->hostname,
                'ticket_id' => null,
                'acknowledged_by' => null,
                'acknowledged_at' => null,
                'resolved_at' => null,
                'refired_count' => $resolved->refired_count + 1,
                'metadata' => $metadata,
                'fired_at' => $data['fired_at'] ?? now(),
            ]);

            DB::afterCommit(fn () => Log::info("[Alert] Revived {$source->value} alert {$sourceAlertId}", [
                'alert_id' => $resolved->id,
                'refired_count' => $resolved->refired_count,
            ]));

            return $resolved;
        }

        $alert = Alert::create([
            'asset_id' => $data['asset_id'] ?? null,
            'client_id' => $data['client_id'] ?? null,
            'source' => $source,
            'source_alert_id' => $sourceAlertId,
            'severity' => $data['severity'],
            'status' => AlertStatus::Active,
            'title' => $data['title'],
            'message' => $data['message'] ?? null,
            'hostname' => $data['hostname'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'fired_at' => $data['fired_at'] ?? now(),
        ]);

        DB::afterCommit(fn () => Log::info("[Alert] Created {$source->value} alert", [
            'alert_id' => $alert->id,
            'severity' => $data['severity']->value ?? $data['severity'],
            'title' => $data['title'],
            'hostname' => $data['hostname'] ?? null,
        ]));

        return $alert;
    }

    /**
     * Whether an occurrence for $clientId may not touch $alert: the alert has a
     * client, and $clientId is another one or null. An alert with no
     * client conflicts with nothing, because a device can alert first and be
     * matched to a client later.
     *
     * Compared as integers: Laravel's `integer` validation rule accepts a
     * numeric string without casting it, so a caller may pass "5" while the
     * model's own attribute is a native int.
     */
    public static function belongsToOtherClient(Alert $alert, int|string|null $clientId): bool
    {
        if ($alert->client_id === null) {
            return false;
        }

        return $clientId === null || (int) $alert->client_id !== (int) $clientId;
    }

    /**
     * The one client check, made before any write: upsert() makes it for an open
     * and for a resolved alert, and Tactical before it resolves an alert by name.
     *
     * A key does not prove the client. Tactical's fallback key
     * (md5("{hostname}:{checkLabel}") in TacticalAlertService::handleAlertFailure)
     * is not client-scoped, so two clients can each have a "SERVER01" with the
     * same check and share one source_alert_id. Without this check an open alert
     * would take the other client's message and details, and a resolved one would
     * move to the other client with its history.
     *
     * An occurrence with NO client is refused too when the alert has one,
     * open or resolved. Tactical and Ninja pass a null client_id for a device
     * with no PSA asset. A second row is not an option: the unique (source,
     * source_alert_id) index forbids it.
     *
     * @throws AlertClientConflictException
     */
    public static function refuseOtherClient(Alert $alert, AlertSource $source, int|string|null $clientId, string $verb): void
    {
        if (! self::belongsToOtherClient($alert, $clientId)) {
            return;
        }

        $why = $clientId === null
            ? "it belongs to a client and this {$source->value} message was matched to none."
            : "it belongs to a different client than the one this {$source->value} message was matched to.";

        throw new AlertClientConflictException(
            $alert->id,
            "Refusing to {$verb} alert {$alert->id}: {$why}",
            $source,
            (int) $alert->client_id,
            $clientId === null ? null : (int) $clientId,
        );
    }

    /**
     * Acknowledge an alert.
     */
    public function acknowledge(Alert $alert, User $user): void
    {
        if ($alert->status === AlertStatus::Resolved) {
            return;
        }

        $alert->update([
            'status' => AlertStatus::Acknowledged,
            'acknowledged_by' => $user->id,
            'acknowledged_at' => now(),
        ]);
    }

    /**
     * Convert an alert to a ticket. An alert that has a ticket already gets no
     * second one: that ticket is returned, and its wasRecentlyCreated is false. The
     * alert is not locked, so two calls at the same moment can still make two tickets.
     *
     * @throws AlertClientRemovedException before anything is written
     */
    public function createTicket(Alert $alert, ?int $userId = null): ?Ticket
    {
        if ($alert->ticket_id) {
            return $alert->ticket;
        }

        $this->refuseTicketForRemovedClient($alert);

        // The alert was read again just now.
        if ($alert->ticket_id) {
            return $alert->ticket;
        }

        $priority = $alert->severity->toTicketPriority();
        $subject = "[{$alert->source->label()}] {$alert->severity->label()} — {$alert->title} on {$alert->hostname}";

        // The device's primary user is the contact only when that person belongs
        // to the alert's client. The device, or the person, may be at another
        // client by now, and a ticket's contact can receive its notices.
        $contactId = null;
        $primaryUser = $alert->asset?->primaryUser();
        if ($primaryUser) {
            if ($alert->client_id !== null && (int) $primaryUser->client_id === (int) $alert->client_id) {
                $contactId = $primaryUser->id;
            } else {
                Log::info('[Alert] Device primary user not used as ticket contact', [
                    'alert_id' => $alert->id,
                    'alert_client_id' => $alert->client_id,
                    'person_id' => $primaryUser->id,
                    'person_client_id' => $primaryUser->client_id,
                ]);
            }
        }

        // Build description
        $descLines = ["**{$alert->source->label()} Alert**"];
        $descLines[] = "- Device: {$alert->hostname}";
        $descLines[] = "- Severity: {$alert->severity->label()}";
        $descLines[] = "- Alert: {$alert->title}";
        if ($alert->fired_at) {
            $descLines[] = "- Fired: {$alert->fired_at->toDateTimeString()}";
        }
        if ($alert->message) {
            $descLines[] = '';
            $descLines[] = '**Details:**';
            $descLines[] = '```';
            $descLines[] = substr($alert->message, 0, 3000);
            $descLines[] = '```';
        }

        $ticket = $this->ticketService->createTicket([
            'subject' => $subject,
            'description' => implode("\n", $descLines),
            'client_id' => $alert->client_id,
            'contact_id' => $contactId,
            'priority' => $priority->value,
            'type' => TicketType::Incident->value,
            'source' => TicketSource::Alert->value,
            'source_ref' => (string) $alert->id,
        ], $userId);

        if ($ticket && $alert->asset_id) {
            $ticket->assets()->syncWithoutDetaching([$alert->asset_id]);
        }

        $alert->update([
            'status' => AlertStatus::Ticketed,
            'ticket_id' => $ticket?->id,
        ]);

        Log::info('[Alert] Ticket created from alert', [
            'alert_id' => $alert->id,
            'ticket_id' => $ticket?->id,
        ]);

        return $ticket;
    }

    /**
     * Attach an alert to an existing ticket. An alert or a ticket with no client
     * goes with any other.
     *
     * @throws AlertClientRemovedException before anything is written
     * @throws AlertTicketDeletedException before anything is written
     * @throws AlertTicketClientException before anything is written
     */
    public function attachToTicket(Alert $alert, int $ticketId, ?int $userId = null): void
    {
        $this->refuseTicketForRemovedClient($alert);

        // Read after the wait: a merge moves the ticket as well as the alert.
        $stored = Ticket::withTrashed()->whereKey($ticketId)->first(['id', 'client_id', 'deleted_at']);
        if ($stored?->trashed()) {
            throw new AlertTicketDeletedException($alert->id, $ticketId);
        }

        $ticketClientId = $stored?->client_id;
        if ($ticketClientId !== null && self::belongsToOtherClient($alert, $ticketClientId)) {
            throw new AlertTicketClientException($alert->id, $ticketId);
        }

        $alert->update([
            'status' => AlertStatus::Ticketed,
            'ticket_id' => $ticketId,
        ]);

        // Link asset to ticket if not already linked
        $ticket = Ticket::find($ticketId);
        if ($ticket && $alert->asset_id) {
            $ticket->assets()->syncWithoutDetaching([$alert->asset_id]);
        }

        // Add a system note to the ticket documenting the linkage
        if ($ticket) {
            $authorId = $userId ?? TriageConfig::systemUserId() ?? User::orderBy('id')->value('id');
            if ($authorId) {
                $noteLines = ["**{$alert->source->label()} alert attached to this ticket**"];
                $noteLines[] = "- Alert: {$alert->title}";
                $noteLines[] = "- Severity: {$alert->severity->label()}";
                if ($alert->hostname) {
                    $noteLines[] = "- Device: {$alert->hostname}";
                }
                if ($alert->fired_at) {
                    $noteLines[] = "- Fired: {$alert->fired_at->toAppTz()->format('M j, Y g:ia T')}";
                }
                if ($alert->message) {
                    $noteLines[] = '';
                    $noteLines[] = '**Details:**';
                    $noteLines[] = '```';
                    $noteLines[] = substr($alert->message, 0, 3000);
                    $noteLines[] = '```';
                }

                $this->ticketService->addNote(
                    $ticket,
                    implode("\n", $noteLines),
                    NoteType::System,
                    true,
                    $authorId,
                );
            }
        }

        Log::info('[Alert] Attached to existing ticket', [
            'alert_id' => $alert->id,
            'ticket_id' => $ticketId,
        ]);
    }

    /**
     * Resolve an alert (from RMM or manual).
     */
    public function resolve(Alert $alert, ?string $reason = null): void
    {
        if ($alert->status === AlertStatus::Resolved) {
            return;
        }

        $alert->update([
            'status' => AlertStatus::Resolved,
            'resolved_at' => now(),
        ]);

        // Add note to linked ticket if exists
        if ($alert->ticket_id) {
            $ticket = $alert->ticket;
            if ($ticket && $ticket->status->isOpen()) {
                $systemUserId = TriageConfig::systemUserId() ?? User::orderBy('id')->value('id');
                if ($systemUserId) {
                    $noteBody = $reason ?? "Alert resolved by {$alert->source->label()} monitoring.";
                    $this->ticketService->addNote(
                        $ticket,
                        $noteBody,
                        NoteType::System,
                        true,
                        $systemUserId,
                    );
                }
            }
        }

        Log::info('[Alert] Resolved', [
            'alert_id' => $alert->id,
            'source' => $alert->source->value,
            'title' => $alert->title,
        ]);
    }

    /**
     * Bulk acknowledge alerts.
     */
    public function bulkAcknowledge(array $alertIds, User $user): int
    {
        return Alert::whereIn('id', $alertIds)
            ->where('status', AlertStatus::Active)
            ->update([
                'status' => AlertStatus::Acknowledged,
                'acknowledged_by' => $user->id,
                'acknowledged_at' => now(),
            ]);
    }

    /**
     * Bulk create tickets from alerts.
     *
     * @return array{created: int, client_removed: int} client_removed counts the alerts that got no ticket for that reason
     */
    public function bulkCreateTickets(array $alertIds, ?int $userId = null): array
    {
        $alerts = Alert::whereIn('id', $alertIds)
            ->whereNull('ticket_id')
            ->whereIn('status', [AlertStatus::Active, AlertStatus::Acknowledged])
            ->get();

        $counts = ['created' => 0, 'client_removed' => 0];
        foreach ($alerts as $alert) {
            try {
                // An alert that got a ticket from someone else meanwhile is not counted.
                if ($this->createTicket($alert, $userId)?->wasRecentlyCreated) {
                    $counts['created']++;
                }
            } catch (AlertClientRemovedException) {
                $counts['client_removed']++;
            }
        }

        return $counts;
    }

    /**
     * Bulk resolve alerts.
     */
    public function bulkResolve(array $alertIds): int
    {
        $alerts = Alert::whereIn('id', $alertIds)
            ->whereIn('status', [AlertStatus::Active, AlertStatus::Acknowledged, AlertStatus::Ticketed])
            ->get();

        foreach ($alerts as $alert) {
            $this->resolve($alert, 'Manually resolved.');
        }

        return $alerts->count();
    }
}
