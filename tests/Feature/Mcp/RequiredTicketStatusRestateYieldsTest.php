<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Jobs\SendTicketNotification;
use App\Models\Email;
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
 * Card lA3Go3Sb r3 part B (r2 diff:1; ruled 02:46Z 12/12, "a restatement yields"). When the
 * status passed equals the status the caller's ticket had before the lock, and the locked
 * row now differs, nothing is written (no status_change row, no reopen), no notice goes,
 * and the answer gives the status the ticket really has and says someone else moved it. It
 * never says "unchanged (X)" when the ticket is not X. A status different from the one the
 * caller saw is a move, checked against the locked row, and still lands.
 *
 * The person's close is a direct row update made after the caller read the ticket: on the
 * direct verbs when the verb's own note is written (before the status step), on the client
 * sends inside the send. Synthetic data only.
 */
class RequiredTicketStatusRestateYieldsTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
    }

    private const CLOSE = ['status' => 'closed', 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00'];

    /** A person closes $ticket the moment the verb writes its own note (after the caller read it). */
    private function personClosesWhenTheNoteIsWritten(Ticket $ticket): void
    {
        TicketNote::created(function (TicketNote $note) use ($ticket): void {
            if ((int) $note->ticket_id === (int) $ticket->id && $note->note_type !== NoteType::StatusChange) {
                Ticket::whereKey($ticket->id)->update(self::CLOSE);
            }
        });
    }

    private function statusMoves(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count();
    }

    private function assertNoStatusNotice(): void
    {
        Bus::assertNotDispatched(SendPortalNotification::class);
        Bus::assertNotDispatched(SendTicketNotification::class, fn (SendTicketNotification $job): bool => RequiredTicketStatusRefusalTest::eventOf($job) === \App\Enums\NotificationEventType::TicketStatusChanged->value);
    }

    private function assertYieldedToTheClose(Ticket $ticket, string $message, string $raw): void
    {
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame(TicketStatus::Closed, $row->status, 'no reopen: '.$raw);
        $this->assertNotNull($row->closed_at, 'the close stands: '.$raw);
        $this->assertSame(0, $this->statusMoves($ticket), 'no status_change row: '.$raw);
        $this->assertNoStatusNotice();
        $this->assertStringContainsString('someone else moved the ticket to closed', $message, $raw);
        $this->assertStringContainsString('The ticket is closed.', $message);
        $this->assertStringNotContainsString('unchanged (in_progress)', $raw);
        $this->assertStringNotContainsString('Status set to', $raw);
    }

    /** @return array<string, array{0: string}> */
    public static function directVerbs(): array
    {
        return ['add_ticket_note' => ['add_ticket_note'], 'write_public_note' => ['write_public_note']];
    }

    #[DataProvider('directVerbs')]
    public function test_a_restatement_on_a_direct_verb_yields_to_a_concurrent_close(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->personClosesWhenTheNoteIsWritten($ticket);

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'in_progress']));

        $raw = (string) json_encode($result);
        $this->assertTrue($result['success'] ?? false, $raw);
        $this->assertSame('closed', $result['status'] ?? null, 'the answer gives the status the ticket really has');
        $this->assertYieldedToTheClose($ticket, (string) ($result['message'] ?? ''), $raw);
    }

    public function test_a_restatement_on_send_email_yields_the_email_goes_and_the_status_is_untouched(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $sends = 0;
        $this->sendsSucceed(function (Ticket $t) use (&$sends): void {
            $sends++;
            Ticket::whereKey($t->id)->update(self::CLOSE);
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $raw = (string) json_encode($result);
        $this->assertSame(1, $sends, 'the email goes, once');
        $this->assertTrue($result['email_sent'] ?? null, $raw);
        $this->assertSame(1, Email::where('ticket_id', $ticket->id)->count());
        $this->assertFalse($result['status_changed'] ?? null, $raw);
        $this->assertSame('closed', $result['status'] ?? null);
        $this->assertStringStartsWith('Email sent.', (string) $result['message']);
        $this->assertYieldedToTheClose($ticket, (string) $result['message'], $raw);
    }

    /** @return array<string, array{0: string}> */
    public static function approvedSends(): array
    {
        return ['stage_email' => ['stage_email'], 'send_reply' => ['send_reply']];
    }

    #[DataProvider('approvedSends')]
    public function test_a_restatement_on_an_approved_send_yields_the_email_goes_and_the_status_is_untouched(string $actionType): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $actionType,
            'content_hash' => hash('sha256', 'yield-'.$actionType), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => 'in_progress', RequiredTicketStatus::SEEN_META_KEY => 'in_progress'],
        ]);
        $sends = 0;
        $this->sendsSucceed(function (Ticket $t) use (&$sends): void {
            $sends++;
            Ticket::whereKey($t->id)->update(self::CLOSE);
        });

        $service = app(TechnicianApprovalService::class);
        $result = $actionType === 'stage_email'
            ? $service->approveStagedEmail($run, 'Synthetic approved body.', $this->actor->id)
            : $service->approveAndSend($run, 'Synthetic approved body.', $this->actor->id);

        $raw = $result->status.' '.$result->message;
        $this->assertSame('sent', $result->status, $raw);
        $this->assertSame(1, $sends, 'the email goes, once');
        $this->assertYieldedToTheClose($ticket, (string) $result->message, $raw);
    }

    public function test_a_restatement_on_an_approved_public_note_yields(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => 'stage_public_note',
            'content_hash' => hash('sha256', 'yield-public'), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => 'in_progress', RequiredTicketStatus::SEEN_META_KEY => 'in_progress'],
        ]);
        $this->personClosesWhenTheNoteIsWritten($ticket);

        $result = app(TechnicianApprovalService::class)->approveStagedPublicNote($run, 'Synthetic approved body.', $this->actor->id);

        $raw = $result->status.' '.$result->message;
        $this->assertSame('published', $result->status, $raw);
        $this->assertYieldedToTheClose($ticket, (string) $result->message, $raw);
    }

    // ── Positive controls ──

    /** A status different from the one the caller saw is a move: checked against the locked row, it lands. */
    #[DataProvider('directVerbs')]
    public function test_a_real_move_on_a_direct_verb_still_lands_after_a_concurrent_close(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $this->personClosesWhenTheNoteIsWritten($ticket);

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'in_progress']));

        $raw = (string) json_encode($result);
        $this->assertTrue($result['success'] ?? false, $raw);
        $this->assertSame('in_progress', $result['status'] ?? null, $raw);
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame(TicketStatus::InProgress, $row->status);
        $this->assertNull($row->closed_at);
        $this->assertSame(1, $this->statusMoves($ticket));
        $this->assertSame('closed', TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->sole()->status_from->value);
        $this->assertStringNotContainsString('someone else moved', $raw);
    }

    public function test_a_real_move_on_send_email_still_lands_after_a_concurrent_close(): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $this->sendsSucceed(function (Ticket $t): void {
            Ticket::whereKey($t->id)->update(self::CLOSE);
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $raw = (string) json_encode($result);
        $this->assertTrue($result['status_changed'] ?? null, $raw);
        $this->assertSame('Email sent. Status set to in_progress.', $result['message']);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    /** With no concurrent move, a restatement is plain "no change" and says so. */
    public function test_a_restatement_with_no_concurrent_move_is_unchanged(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->sendsSucceed();

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $this->assertSame('Email sent. Status unchanged (in_progress).', $result['message'] ?? null, (string) json_encode($result));
        $this->assertSame(0, $this->statusMoves($ticket));
    }
}
