<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Jobs\SendTicketNotification;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb (ruled 10:04Z 12/12, must-fix 3): tests that pin three guards no other
 * test held, each of which could be loosened with every test green.
 *
 * - permits(): resolved and closed are never a target from a non-terminal status, and
 *   resolved to closed is refused (that move belongs to close_ticket); a ticket already
 *   resolved or closed may restate its own status as "no change".
 * - update_ticket passes the status it saw: a person closes the ticket while the field
 *   update runs, the restated status yields, and no status_change row is written.
 * - send_reply rides the client-communication notice seam: with the flag off, an approved
 *   send_reply that moves the ticket to pending_client sends no portal notice.
 *
 * These pin today's behaviour, so they pass on the commit before them. Synthetic data only.
 */
class RequiredTicketStatusGuardPinsTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
    }

    // ── permits() ──

    /** @return array<string, array{0: TicketStatus, 1: TicketStatus}> */
    public static function terminalTargetsFromOpen(): array
    {
        $out = [];
        foreach ([TicketStatus::New, TicketStatus::InProgress, TicketStatus::PendingClient, TicketStatus::PendingThirdParty] as $from) {
            foreach ([TicketStatus::Resolved, TicketStatus::Closed] as $to) {
                $out["{$from->value} to {$to->value}"] = [$from, $to];
            }
        }

        return $out;
    }

    #[DataProvider('terminalTargetsFromOpen')]
    public function test_permits_never_allows_a_terminal_target_from_a_non_terminal_status(TicketStatus $from, TicketStatus $to): void
    {
        $this->assertContains($to, $from->allowedTransitions(), 'the transition table allows it, so only permits() refuses it');
        $this->assertFalse(RequiredTicketStatus::permits($from, $to));
    }

    public function test_permits_refuses_resolved_to_closed(): void
    {
        $this->assertContains(TicketStatus::Closed, TicketStatus::Resolved->allowedTransitions(), 'the transition table allows it, so only permits() refuses it');
        $this->assertFalse(RequiredTicketStatus::permits(TicketStatus::Resolved, TicketStatus::Closed));
    }

    public function test_permits_allows_no_change_on_a_ticket_already_resolved_or_closed(): void
    {
        $this->assertTrue(RequiredTicketStatus::permits(TicketStatus::Resolved, TicketStatus::Resolved));
        $this->assertTrue(RequiredTicketStatus::permits(TicketStatus::Closed, TicketStatus::Closed));
    }

    // ── update_ticket passes the status it saw ──

    public function test_update_ticket_restatement_yields_when_a_person_closes_the_ticket_during_the_field_update(): void
    {
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $closed = false;
        // A person closes the ticket the moment update_ticket saves its field change (after
        // the call read the ticket as in_progress, before the status step).
        Ticket::updated(function (Ticket $t) use ($ticket, &$closed): void {
            if (! $closed && (int) $t->id === (int) $ticket->id && $t->wasChanged('subject')) {
                $closed = true;
                Ticket::whereKey($ticket->id)->update(['status' => 'closed', 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00']);
            }
        });

        $result = $this->toolResult($this->callTool('update_ticket', $this->argsFor('update_ticket', $ticket) + ['status' => 'in_progress']));

        $raw = (string) json_encode($result);
        $this->assertTrue($closed, 'the close must happen inside the call, or this proves nothing');
        $this->assertTrue($result['success'] ?? false, $raw);
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame('Synthetic new subject', $row->subject, 'the field update is kept');
        $this->assertSame(TicketStatus::Closed, $row->status, 'the restatement yields, no reopen: '.$raw);
        $this->assertNotNull($row->closed_at);
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count(), 'no status_change row: '.$raw);
        $this->assertSame('closed', $result['status'] ?? null);
        $this->assertStringContainsString('someone else moved the ticket to closed', (string) ($result['message'] ?? ''), $raw);
    }

    // ── send_reply rides the notice seam ──

    /** @return array<string, array{0: bool}> */
    public static function noticeWays(): array
    {
        return ['flag off' => [false], 'flag on (control)' => [true]];
    }

    #[DataProvider('noticeWays')]
    public function test_an_approved_send_reply_moving_to_pending_client_follows_the_notice_seam(bool $on): void
    {
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
        config(['tickets.portal_notice_when_status_rides_client_communication' => $on]);
        $ticket = $this->withClientReply($this->ticketIn(TicketStatus::InProgress));
        $staged = $this->toolResult($this->callTool('send_reply', $this->argsFor('send_reply', $ticket) + ['status' => 'pending_client']));
        $this->assertTrue($staged['success'] ?? false, (string) json_encode($staged));
        $run = TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', 'send_reply')->sole();

        $result = app(TechnicianApprovalService::class)->approveAndSend($run, 'Synthetic approved body.', $this->actor->id);

        $this->assertSame('sent', $result->status, (string) $result->message);
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status, 'the status still moves');
        $notice = fn (SendPortalNotification $job): bool => (string) (new \ReflectionProperty($job, 'eventType'))->getValue($job) === 'status_pending_client';
        $on ? Bus::assertDispatched(SendPortalNotification::class, $notice) : Bus::assertNotDispatched(SendPortalNotification::class, $notice);
    }
}
