<?php

namespace App\Support;

use App\Enums\TicketStatus;
use App\Models\Ticket;

/**
 * The required ticket `status` on the staff MCP write verbs (and the web Assistant's
 * shared add_ticket_note / create_ticket). Every verb that writes to a ticket names the
 * status the ticket should be in after the write, so the status always says whose move
 * it is. Passing the ticket's current status is "no change".
 *
 * ONE place for: the choosable values, the parameter schema (its description is built
 * from TicketStatus::definition()), the list_ticket_statuses catalog, the refusals, the
 * proposed_meta key a staged run carries its status in, and the portal pending-client
 * notice decision (portalNoticeFor()).
 *
 * Refusals happen before anything is written. A missing or unknown status is never
 * defaulted to the current one; a move that is not the current status and not in
 * TicketStatus::allowedTransitions() refuses the whole call.
 *
 * Terminal tickets (ruled on the card 22:13Z 12/11): on a resolved or closed ticket the
 * ticket's OWN current status is accepted as "no change"; resolved or closed is refused as a
 * target anywhere else (closing and resolving stay with close_ticket). The creating verbs
 * take the four working statuses only.
 */
final class RequiredTicketStatus
{
    public const PARAMETER = 'status';

    /** The proposed_meta key a staged run (stage_email, stage_public_note, send_reply) carries its status in. */
    public const META_KEY = 'status_on_approval';

    /**
     * The proposed_meta key a staged run keeps, beside META_KEY, the status the ticket had
     * when the staging call read it (refreshed when the same content is staged again). At
     * approval it is the status the caller saw: a carried status equal to it is a
     * restatement and yields to any move made since; one that differs is a move.
     */
    public const SEEN_META_KEY = 'status_seen_at_staging';

    /** The staff verbs that require a status (the web Assistant shares add_ticket_note and create_ticket). */
    public const VERBS = [
        'add_ticket_note',
        'send_email',
        'stage_email',
        'write_public_note',
        'stage_public_note',
        'update_ticket',
        'create_ticket_from_email',
        'create_ticket_from_call',
        'send_reply',
        'create_ticket',
    ];

    /** The verbs whose status change rides an email we send to the client (see portalNoticeFor()). */
    public const CLIENT_EMAIL_VERBS = [
        'send_email',
        'stage_email',
        'send_reply',
    ];

    /** @return list<TicketStatus> */
    public static function choosable(): array
    {
        return array_values(array_filter(TicketStatus::cases(), static fn (TicketStatus $s): bool => ! $s->isTerminal()));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (TicketStatus $s): string => $s->value, self::choosable());
    }

    /**
     * list_ticket_statuses: all six statuses with value, label, definition and allowed
     * transitions. resolved and closed are marked as set only by close_ticket.
     *
     * @return list<array{value: string, label: string, definition: string, allowed_transitions: list<string>, set_only_by: ?string}>
     */
    public static function catalog(): array
    {
        return array_map(static fn (TicketStatus $s): array => [
            'value' => $s->value,
            'label' => $s->label(),
            'definition' => $s->definition(),
            'allowed_transitions' => array_map(static fn (TicketStatus $t): string => $t->value, $s->allowedTransitions()),
            'set_only_by' => $s->isTerminal() ? 'close_ticket' : null,
        ], TicketStatus::cases());
    }

    /** The one sentence on resolved/closed, shared by the parameter description and list_ticket_statuses. */
    public const TERMINAL_SENTENCE = 'resolved and closed are set only by close_ticket; on a ticket that is already resolved or closed, pass that same status to leave it unchanged, or in_progress to reopen it.';

    /** The `status` parameter description, built from the one definitions source. */
    public static function parameterDescription(): string
    {
        $lines = array_map(
            static fn (TicketStatus $s): string => $s->value.' ('.$s->label().'): '.$s->definition(),
            self::choosable(),
        );

        return 'Required. The status the ticket should be in after this write. Pass the ticket\'s current status to leave it unchanged. '
            .implode(' ', $lines)
            .' '.self::TERMINAL_SENTENCE
            .' A move that is not allowed from the current status refuses the whole call and nothing is written; on send_email, and on an approved stage_email or send_reply, the status is applied only after the email has gone, so if the ticket moved during the send the email stays sent and only the status is refused.'
            .' If you pass the status the ticket had when your call read it (for a staged call: when the staging call read it) and someone else moves the ticket after that read, your call leaves their status in place and says so. A move made before your call read the ticket is not detected, so the status you pass is then applied as a move.'
            .' list_ticket_statuses returns these definitions and the allowed moves.';
    }

    /**
     * The schema accepts the four working statuses plus resolved and closed, because those
     * two are valid as "no change" on a ticket already in them; the server refuses them
     * everywhere else (parse()/refuseMove()). The creating verbs take the four only.
     *
     * @return array{type: string, enum: list<string>, description: string}
     */
    public static function property(bool $creates = false): array
    {
        return [
            'type' => 'string',
            'enum' => $creates ? self::values() : array_map(static fn (TicketStatus $s): string => $s->value, TicketStatus::cases()),
            'description' => self::parameterDescription(),
        ];
    }

    /** The verbs that create a ticket (born new): the four working statuses only. */
    public const CREATING_VERBS = ['create_ticket', 'create_ticket_from_email', 'create_ticket_from_call'];

    /**
     * Add the required `status` parameter to a tool definition.
     *
     * @param  array<string, mixed>  $tool
     * @return array<string, mixed>
     */
    public static function withParameter(array $tool): array
    {
        $schema = $tool['input_schema'];
        $properties = (array) ($schema['properties'] ?? []);
        $properties[self::PARAMETER] = self::property(in_array($tool['name'] ?? null, self::CREATING_VERBS, true));
        $schema['properties'] = $properties;
        $required = (array) ($schema['required'] ?? []);
        if (! in_array(self::PARAMETER, $required, true)) {
            $required[] = self::PARAMETER;
        }
        $schema['required'] = array_values($required);
        $tool['input_schema'] = $schema;

        return $tool;
    }

    /**
     * Parse the caller's status. Missing or unknown is refused with the allowed values.
     *
     * @return TicketStatus|array{error: string, error_code: string, allowed_statuses: list<string>}
     */
    public static function parse(mixed $raw, string $verb, ?TicketStatus $current = null): TicketStatus|array
    {
        $allowed = implode(', ', self::values());
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [
                'error' => "status is required on {$verb}: one of {$allowed}. Pass the ticket's current status to leave it unchanged; call list_ticket_statuses for definitions. Nothing was written.",
                'error_code' => 'status_required',
                'allowed_statuses' => self::values(),
            ];
        }

        $status = is_string($raw) ? TicketStatus::tryFrom(trim($raw)) : null;
        if ($status === null || ($status->isTerminal() && $status !== $current)) {
            $shown = is_scalar($raw) ? mb_substr((string) $raw, 0, 40) : gettype($raw);
            $forThis = $current !== null ? self::allowedFrom($current) : self::values();

            return [
                'error' => "status '{$shown}' is not allowed on {$verb}: use one of ".implode(', ', $forThis).'. resolved and closed are set only by close_ticket (pass them only to leave a ticket that is already resolved or closed unchanged). Nothing was written.',
                'error_code' => 'status_invalid',
                'allowed_statuses' => $forThis,
            ];
        }

        return $status;
    }

    /** The statuses allowed for a ticket in $current: its own status first (no change), then the working moves. @return list<string> */
    public static function allowedFrom(TicketStatus $current): array
    {
        $out = [$current->value];
        foreach ($current->allowedTransitions() as $next) {
            if (! $next->isTerminal()) {
                $out[] = $next->value;
            }
        }

        return array_values(array_unique($out));
    }

    /** Whether $to is the current status (no change) or an allowed move from it. */
    public static function permits(TicketStatus $current, TicketStatus $to): bool
    {
        // resolved/closed are never a target here, only "no change" on a ticket already in them.
        return $to === $current || (! $to->isTerminal() && in_array($to, $current->allowedTransitions(), true));
    }

    /**
     * Refuse a move that is neither the current status nor an allowed transition.
     *
     * @return array{error: string, error_code: string, current_status: string, allowed_statuses: list<string>}|null
     */
    public static function refuseMove(TicketStatus $current, TicketStatus $to, string $verb): ?array
    {
        if (self::permits($current, $to)) {
            return null;
        }

        return [
            'error' => self::moveRefusalMessage($current, $to, $verb),
            'error_code' => 'status_transition_not_allowed',
            'current_status' => $current->value,
            'allowed_statuses' => self::allowedFrom($current),
        ];
    }

    /**
     * The refusal for a check made BEFORE anything is written (resolveFor(), refuseMove(), an
     * approval's re-check): the reason, then "Nothing was written.", which is true there.
     */
    public static function moveRefusalMessage(TicketStatus $current, TicketStatus $to, string $verb): string
    {
        return self::moveRefusalReason($current, $to, $verb).' '.self::NOTHING_WRITTEN;
    }

    /**
     * The reason alone, for the locked re-check (TicketService::applyStatusWithinTransaction).
     * It says nothing about what was written: after a client send the email has gone, so
     * each caller adds what is true on its own path (r2 diff:7).
     */
    public static function moveRefusalReason(TicketStatus $current, TicketStatus $to, string $verb): string
    {
        $allowed = self::allowedFrom($current);
        $sameNote = " ({$current->value} = no change)";

        return "status {$to->value} is not allowed on {$verb}: the ticket is {$current->value}, and from there the allowed statuses are "
            .implode(', ', $allowed).$sameNote.'.';
    }

    /**
     * The true account of a restatement that yielded (TicketService: StatusApplyOutcome::Yielded):
     * the caller passed the status its call read, someone else moved the ticket after that
     * read, and the call left that move in place. Never "unchanged (X)" when the ticket is not X.
     */
    public static function yieldedSentence(string $lead, TicketStatus $restated, TicketStatus $now): string
    {
        return trim($lead." The status was NOT set to {$restated->value}: someone else moved the ticket to {$now->value} while this call ran, and your status only restated the one you had seen, so their change stands. The ticket is {$now->value}.");
    }

    /**
     * The approver's line when a staged restatement yielded (bar 6, ruled 05:33Z 12/12): the
     * ticket stayed in its current status. It never says the status was set.
     */
    public static function yieldedAtApprovalSentence(string $lead, TicketStatus $restated, TicketStatus $now): string
    {
        return trim($lead." The ticket stayed in its current status, {$now->value}: someone else moved the ticket to {$now->value} after this was staged, and the staged status ({$restated->value}) only restated the status the ticket had at staging, so the status was not changed. The ticket is {$now->value}.");
    }

    /**
     * The decline for a run that carries a status but no stored stage-time status (bar 5):
     * whether its status restates or moves cannot be told, so it is never treated as a move.
     */
    public static function unknownSeenMessage(TicketStatus $carried): string
    {
        return "Not approved: this run carries the status {$carried->value} but no record of the ticket's status when it was staged, so it cannot be told whether {$carried->value} restates that status or moves the ticket. Stage it again. ".self::NOTHING_WRITTEN;
    }

    /** Said only where the whole call was refused or rolled back before anything was kept. */
    public const NOTHING_WRITTEN = 'Nothing was written.';

    /**
     * Parse and check against the ticket's current status in one step.
     *
     * @return TicketStatus|array<string, mixed>
     */
    public static function resolveFor(Ticket $ticket, mixed $raw, string $verb): TicketStatus|array
    {
        $status = self::parse($raw, $verb, $ticket->status);
        if (is_array($status)) {
            return $status;
        }

        return self::refuseMove($ticket->status, $status, $verb) ?? $status;
    }

    /**
     * THE portal "pending client" notice decision for a status change made by a staff MCP
     * verb. The product owner's rule: our email is the notice.
     *
     * - send_email, stage_email, send_reply: when the email that was sent went to the ticket
     *   contact's own address (To or CC, compared case-insensitively), the portal notice is
     *   NOT sent. When it went only to other people, the notice is allowed.
     * - write_public_note and stage_public_note send no email, so the notice is allowed.
     * - Every other verb: the notice is allowed, as before. set_ticket_status and the web UI
     *   do not come through here and are never suppressed by it.
     *
     * "Allowed" is not "delivered": NotificationService::notifyPortalContact() and
     * SendPortalNotification still send it only to a portal-enabled contact with an email,
     * on a portal-visible ticket. A contact without portal access gets no notice either way.
     *
     * The notice goes only on a real move to pending_client. A restatement or a yielded
     * move sends nothing, whatever this returns (TicketService::applyStatusWithinTransaction()).
     *
     * @param  list<string>  $sentTo  the addresses the sent email went to (To and CC); an email verb passes them
     */
    public static function portalNoticeFor(string $verb, ?Ticket $ticket = null, array $sentTo = []): bool
    {
        if (! in_array($verb, self::CLIENT_EMAIL_VERBS, true) || $ticket === null) {
            return true;
        }

        return ! self::sentToContact($ticket, $sentTo);
    }

    /** Whether $sentTo includes the address of the ticket's contact (the address the portal notice goes to). */
    private static function sentToContact(Ticket $ticket, array $sentTo): bool
    {
        $contact = $ticket->contact_id ? \App\Models\Person::find($ticket->contact_id) : null;
        $address = mb_strtolower(trim((string) $contact?->email));
        if ($address === '') {
            return false;
        }
        foreach ($sentTo as $sent) {
            if (mb_strtolower(trim((string) $sent)) === $address) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the run's META_KEY is PRESENT but holds no readable status (a wrong-case string
     * such as 'Pending_Client', a non-string, null). fromRunMeta() returns null for this AND
     * for a run with no key at all (staged before this shipped); only the second may go as
     * before. Staging always writes ->value, so only a damaged row reaches this, and unknown
     * is never a pass (ruled 10:04Z 12/12, as r4 bar 5): the approval declines it before
     * anything is written.
     */
    public static function carriedStatusUnreadable(mixed $meta): bool
    {
        return is_array($meta) && array_key_exists(self::META_KEY, $meta) && self::fromRunMeta($meta) === null;
    }

    /** The decline for a run whose carried status is present but unreadable (carriedStatusUnreadable()). */
    public static function unreadableCarriedMessage(): string
    {
        return 'Not approved: this run carries a status that is not one of '.implode(', ', array_map(fn (TicketStatus $s): string => $s->value, TicketStatus::cases()))
            .', so the status to set on approval cannot be told. Stage it again. '.self::NOTHING_WRITTEN;
    }

    /** The status a staged run carries, or null for a run staged before this shipped (executes with no status change) or one whose value is unreadable (see carriedStatusUnreadable()). */
    public static function fromRunMeta(mixed $meta): ?TicketStatus
    {
        $raw = is_array($meta) ? ($meta[self::META_KEY] ?? null) : null;

        return is_string($raw) ? TicketStatus::tryFrom($raw) : null;
    }

    /** The status the ticket had when the run was staged (SEEN_META_KEY), or null when the run has none. */
    public static function seenFromRunMeta(mixed $meta): ?TicketStatus
    {
        $raw = is_array($meta) ? ($meta[self::SEEN_META_KEY] ?? null) : null;

        return is_string($raw) ? TicketStatus::tryFrom($raw) : null;
    }
}
