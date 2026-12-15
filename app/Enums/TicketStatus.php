<?php

namespace App\Enums;

enum TicketStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case PendingClient = 'pending_client';
    case PendingThirdParty = 'pending_third_party';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::InProgress => 'In Progress',
            self::PendingClient => 'Pending Client',
            self::PendingThirdParty => 'Pending Third Party',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }

    /**
     * What each status means, for staff and agents choosing one. The ONE source of
     * this text: the required `status` parameter on the staff MCP write verbs and the
     * list_ticket_statuses read verb both read it through RequiredTicketStatus, so
     * the two cannot drift. Waiting on a person on our side is an assignment, never
     * a status.
     */
    public function definition(): string
    {
        return match ($this) {
            self::New => 'Not yet picked up.',
            self::InProgress => 'The next move is ours. This includes waiting on someone on our side, such as the owner: use in_progress and assign_ticket to them. Waiting on a person is an assignment, never a status.',
            self::PendingClient => 'The next move is the client\'s, and we owe them nothing we promised.',
            self::PendingThirdParty => 'Waiting on a vendor or other third party.',
            self::Resolved => 'Done. Set only by close_ticket.',
            self::Closed => 'Done. Set only by close_ticket.',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::New => 'bg-primary',
            self::InProgress => 'bg-warning text-dark',
            self::PendingClient => 'bg-info text-dark',
            self::PendingThirdParty => 'bg-info text-dark',
            self::Resolved => 'bg-success',
            self::Closed => 'bg-secondary',
        };
    }

    public function isOpen(): bool
    {
        return match ($this) {
            self::New, self::InProgress, self::PendingClient, self::PendingThirdParty => true,
            self::Resolved, self::Closed => false,
        };
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Resolved, self::Closed => true,
            default => false,
        };
    }

    public function isPending(): bool
    {
        return match ($this) {
            self::PendingClient, self::PendingThirdParty => true,
            default => false,
        };
    }

    /**
     * @return array<TicketStatus>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::New => [self::InProgress, self::PendingClient, self::PendingThirdParty, self::Resolved, self::Closed],
            self::InProgress => [self::PendingClient, self::PendingThirdParty, self::Resolved, self::Closed],
            self::PendingClient => [self::InProgress, self::Resolved, self::Closed],
            self::PendingThirdParty => [self::InProgress, self::Resolved, self::Closed],
            self::Resolved => [self::InProgress, self::Closed],
            self::Closed => [self::InProgress],
        };
    }
}
