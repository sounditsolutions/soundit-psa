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
 * proposed_meta key a staged run carries its status in, and the portal-notice decision
 * for a status change that rides a client communication.
 *
 * Refusals happen before anything is written. A missing or unknown status is never
 * defaulted to the current one; a move that is not the current status and not in
 * TicketStatus::allowedTransitions() refuses the whole call.
 */
final class RequiredTicketStatus
{
    public const PARAMETER = 'status';

    /** The proposed_meta key a staged run (stage_email, stage_public_note, send_reply) carries its status in. */
    public const META_KEY = 'status_on_approval';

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

    /** The verbs whose status change rides a client communication (see portalNoticeWhenRidingClientCommunication()). */
    public const CLIENT_COMMUNICATION_VERBS = [
        'send_email',
        'stage_email',
        'write_public_note',
        'stage_public_note',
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

    /** The `status` parameter description, built from the one definitions source. */
    public static function parameterDescription(): string
    {
        $lines = array_map(
            static fn (TicketStatus $s): string => $s->value.' ('.$s->label().'): '.$s->definition(),
            self::choosable(),
        );

        return 'Required. The status the ticket should be in after this write. Pass the ticket\'s current status to leave it unchanged. '
            .implode(' ', $lines)
            .' resolved and closed are set only by close_ticket. A move that is not allowed from the current status refuses the whole call and nothing is written. list_ticket_statuses returns these definitions and the allowed moves.';
    }

    /** @return array{type: string, enum: list<string>, description: string} */
    public static function property(): array
    {
        return [
            'type' => 'string',
            'enum' => self::values(),
            'description' => self::parameterDescription(),
        ];
    }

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
        $properties[self::PARAMETER] = self::property();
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
    public static function parse(mixed $raw, string $verb): TicketStatus|array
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
        if ($status === null || $status->isTerminal()) {
            $shown = is_scalar($raw) ? mb_substr((string) $raw, 0, 40) : gettype($raw);

            return [
                'error' => "status '{$shown}' is not allowed on {$verb}: use one of {$allowed}. resolved and closed are set only by close_ticket. Nothing was written.",
                'error_code' => 'status_invalid',
                'allowed_statuses' => self::values(),
            ];
        }

        return $status;
    }

    /** The choosable moves from $current, the current status first when it is choosable (no change). @return list<string> */
    public static function allowedFrom(TicketStatus $current): array
    {
        $out = $current->isTerminal() ? [] : [$current->value];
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
        return $to === $current || in_array($to, $current->allowedTransitions(), true);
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

    public static function moveRefusalMessage(TicketStatus $current, TicketStatus $to, string $verb): string
    {
        $allowed = self::allowedFrom($current);
        $sameNote = $current->isTerminal() ? '' : " ({$current->value} = no change)";

        return "status {$to->value} is not allowed on {$verb}: the ticket is {$current->value}, and from there the allowed statuses are "
            .implode(', ', $allowed).$sameNote.'. Nothing was written.';
    }

    /**
     * Parse and check against the ticket's current status in one step.
     *
     * @return TicketStatus|array<string, mixed>
     */
    public static function resolveFor(Ticket $ticket, mixed $raw, string $verb): TicketStatus|array
    {
        $status = self::parse($raw, $verb);
        if (is_array($status)) {
            return $status;
        }

        return self::refuseMove($ticket->status, $status, $verb) ?? $status;
    }

    /**
     * THE portal "pending client" notice decision for a status change that rides a client
     * communication (send_email, stage_email, write_public_note, stage_public_note,
     * send_reply). The product owner has not yet ruled whether the client should get that
     * notice in the same minute as our message; until then it behaves as today: the notice
     * is sent. One flag, config('tickets.portal_notice_when_status_rides_client_communication').
     * set_ticket_status and the web UI never read it.
     */
    public static function portalNoticeWhenRidingClientCommunication(): bool
    {
        return (bool) config('tickets.portal_notice_when_status_rides_client_communication', true);
    }

    /** Whether a status change made by $verb sends the portal pending-client notice. */
    public static function portalNoticeFor(string $verb): bool
    {
        return in_array($verb, self::CLIENT_COMMUNICATION_VERBS, true)
            ? self::portalNoticeWhenRidingClientCommunication()
            : true;
    }

    /** The status a staged run carries, or null for a run staged before this shipped (executes with no status change). */
    public static function fromRunMeta(mixed $meta): ?TicketStatus
    {
        $raw = is_array($meta) ? ($meta[self::META_KEY] ?? null) : null;

        return is_string($raw) ? TicketStatus::tryFrom($raw) : null;
    }
}
