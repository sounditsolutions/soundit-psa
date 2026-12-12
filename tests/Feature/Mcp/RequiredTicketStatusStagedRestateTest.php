<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Jobs\SendTicketNotification;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Technician\TechnicianApprovalResult;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb round 4 (ruled 05:33Z 12/12): a staged restatement yields across the
 * staging-to-approval window, on stage_email, stage_public_note and send_reply.
 *
 * Staging stores the status the ticket had when the staging call read it
 * (RequiredTicketStatus::SEEN_META_KEY) beside the carried status. At approval that stored
 * value is the status the caller saw: a carried status equal to it is a restatement, which
 * never moves the ticket and is not declined either (the send or note still goes and the
 * result names the status the ticket stayed in). A carried status that differs is a move
 * and keeps the decline check. Re-staging refreshes the stored value. A run that carries a
 * status but no stored value is declined with "stage it again". Synthetic data only.
 */
class RequiredTicketStatusStagedRestateTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    private int $sends = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        $this->sendsSucceed(function (): void {
            $this->sends++;
        });
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
    }

    private const CLOSE = ['status' => 'closed', 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00'];

    /** @return array<string, array{0: string}> */
    public static function stagedVerbs(): array
    {
        return ['stage_email' => ['stage_email'], 'stage_public_note' => ['stage_public_note'], 'send_reply' => ['send_reply']];
    }

    /** Stage through the real MCP verb; returns the tool result. */
    private function stageCall(string $verb, Ticket $ticket, string $status): array
    {
        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => $status]));
        $this->assertTrue($result['success'] ?? false, (string) json_encode($result));

        return $result;
    }

    private function stage(string $verb, Ticket $ticket, string $status): TechnicianRun
    {
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        $this->stageCall($verb, $ticket, $status);

        return TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->sole();
    }

    private function approve(TechnicianRun $run): TechnicianApprovalResult
    {
        $service = app(TechnicianApprovalService::class);

        return match ($run->action_type) {
            'stage_email' => $service->approveStagedEmail($run, 'Synthetic approved body.', $this->actor->id),
            'stage_public_note' => $service->approveStagedPublicNote($run, 'Synthetic approved body.', $this->actor->id),
            'send_reply' => $service->approveAndSend($run, 'Synthetic approved body.', $this->actor->id),
        };
    }

    private function agentNotes(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('ai_authored', true)->count();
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

    /** The send or note went, the person's status stands, nothing moved, and the result names the kept status. */
    private function assertYieldedAtApproval(string $verb, Ticket $ticket, TechnicianApprovalResult $result, TicketStatus $kept): void
    {
        $raw = $result->status.' '.$result->message;
        $this->assertSame($verb === 'stage_public_note' ? 'published' : 'sent', $result->status, $raw);
        $this->assertSame(1, $this->agentNotes($ticket), 'the note is written: '.$raw);
        $this->assertSame($verb === 'stage_public_note' ? 0 : 1, $this->sends, 'the email goes, once: '.$raw);
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame($kept, $row->status, 'the status stays the person\'s: '.$raw);
        if ($kept === TicketStatus::Closed) {
            $this->assertNotNull($row->closed_at, 'no reopen: '.$raw);
        }
        $this->assertSame(0, $this->statusMoves($ticket), 'no status_change row: '.$raw);
        $this->assertNoStatusNotice();
        // Bar 6: the approver's line says the ticket stayed in its current status, never that it was set.
        $this->assertStringContainsString("The ticket stayed in its current status, {$kept->value}", (string) $result->message, $raw);
        $this->assertStringContainsString("The ticket is {$kept->value}.", (string) $result->message, $raw);
        $this->assertStringNotContainsString('Status set to', $raw);
        $this->assertStringNotContainsString('Status unchanged', $raw);
    }

    // ── Bars 1, 2, 6: a staged restatement, a person closes the ticket, then approval ──

    #[DataProvider('stagedVerbs')]
    public function test_a_staged_restatement_yields_to_a_close_made_after_staging(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'in_progress');
        $this->assertSame('in_progress', $run->proposed_meta[RequiredTicketStatus::SEEN_META_KEY] ?? null, 'staging stores the status it read');

        Ticket::whereKey($ticket->id)->update(self::CLOSE);
        $result = $this->approve($run->fresh());

        $this->assertYieldedAtApproval($verb, $ticket, $result, TicketStatus::Closed);
    }

    // ── Bar 3: a restatement is not declined either ──

    #[DataProvider('stagedVerbs')]
    public function test_a_staged_restatement_the_move_check_would_refuse_is_not_declined_but_yields(string $verb): void
    {
        // pending_client is not an allowed move from closed, so a move check declines it;
        // as a restatement of the status seen at staging it skips that check and yields.
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $run = $this->stage($verb, $ticket, 'pending_client');

        Ticket::whereKey($ticket->id)->update(self::CLOSE);
        $result = $this->approve($run->fresh());

        $this->assertNotSame('gate_declined', $result->status, (string) $result->message);
        $this->assertYieldedAtApproval($verb, $ticket, $result, TicketStatus::Closed);
    }

    // ── Bar 4: re-staging refreshes the stored stage-time status ──

    #[DataProvider('stagedVerbs')]
    public function test_restaging_refreshes_the_stored_status_to_the_tickets_status_at_that_call(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'in_progress');
        // A person moves the ticket; the agent re-stages the same body, restating the new status.
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::PendingClient->value]);
        if ($verb === 'send_reply') {
            TicketNote::create([
                'ticket_id' => $ticket->id, 'body' => 'Synthetic follow-up.', 'note_type' => NoteType::Reply,
                'is_private' => false, 'who_type' => \App\Enums\WhoType::EndUser, 'ai_authored' => false, 'noted_at' => now()->addMinute(),
            ]);
        }

        $again = $this->stageCall($verb, $ticket->fresh(), 'pending_client');

        $this->assertSame(1, TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->count(), 'the same run is restaged');
        $meta = $run->fresh()->proposed_meta;
        $this->assertSame('pending_client', $meta[RequiredTicketStatus::META_KEY] ?? null);
        $this->assertSame('pending_client', $meta[RequiredTicketStatus::SEEN_META_KEY] ?? null, 'refreshed to the status at the re-staging call');
        $this->assertStringContainsString('(pending_client) is recorded as the status this was staged against', (string) ($again['message'] ?? ''), (string) json_encode($again));

        // So a close after the re-staging is yielded to: pending_client restates what that call read.
        Ticket::whereKey($ticket->id)->update(self::CLOSE);
        $this->assertYieldedAtApproval($verb, $ticket, $this->approve($run->fresh()), TicketStatus::Closed);
    }

    /**
     * Round 4 diff:2 (ruled 07:04Z 12/12): re-staging the SAME carried status after a person
     * moved the ticket still refreshes the stored stage-time status to the status at the
     * re-staging call, and the reply names it. Because the carried status now differs from
     * that stored status, approval treats it as a real move: the ticket moves back from the
     * person's status to the carried one, and the email verbs say the status was set. This
     * pins today's behaviour; the reply does not yet warn that approval will move the ticket
     * (ticketed with diff:1).
     */
    #[DataProvider('stagedVerbs')]
    public function test_restaging_the_same_status_after_a_person_moved_the_ticket_refreshes_the_stored_status_and_approval_moves_it_back(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'in_progress');
        $this->assertSame('in_progress', $run->proposed_meta[RequiredTicketStatus::SEEN_META_KEY] ?? null);
        // A person moves the ticket; the agent re-stages the same body with the same status.
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::PendingClient->value]);
        if ($verb === 'send_reply') {
            TicketNote::create([
                'ticket_id' => $ticket->id, 'body' => 'Synthetic follow-up.', 'note_type' => NoteType::Reply,
                'is_private' => false, 'who_type' => \App\Enums\WhoType::EndUser, 'ai_authored' => false, 'noted_at' => now()->addMinute(),
            ]);
        }

        $again = $this->stageCall($verb, $ticket->fresh(), 'in_progress');

        $this->assertSame(1, TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->count(), 'the same run is restaged');
        $meta = $run->fresh()->proposed_meta;
        $this->assertSame('in_progress', $meta[RequiredTicketStatus::META_KEY] ?? null, 'the carried status is unchanged');
        $this->assertSame('pending_client', $meta[RequiredTicketStatus::SEEN_META_KEY] ?? null, 'refreshed to the status at the re-staging call, even though the carried status did not change');
        $this->assertStringContainsString('(pending_client) is recorded as the status this was staged against', (string) ($again['message'] ?? ''), (string) json_encode($again));
        $this->assertStringNotContainsString('The status on approval is now', (string) ($again['message'] ?? ''), 'the carried status did not change');

        $result = $this->approve($run->fresh());
        $raw = $result->status.' '.$result->message;

        $this->assertContains($result->status, ['sent', 'published'], $raw);
        $this->assertSame(1, $this->agentNotes($ticket), 'the note is written: '.$raw);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, 'a real move from pending_client back to in_progress: '.$raw);
        $this->assertSame(1, $this->statusMoves($ticket), 'one status_change row: '.$raw);
        $this->assertStringNotContainsString('stayed in its current status', $raw);
        if ($verb === 'stage_public_note') {
            $this->assertSame(0, $this->sends);
            $this->assertNull($result->message, 'a published note with a real move carries no status line today');
        } else {
            $this->assertSame(1, $this->sends, 'the email goes, once: '.$raw);
            $this->assertSame('Sent. Status set to in_progress.', $result->message);
        }
    }

    // ── Bar 5: a carried status with no stored stage-time status is declined ──

    #[DataProvider('stagedVerbs')]
    public function test_a_run_carrying_a_status_but_no_stored_stage_time_status_is_declined_stage_it_again(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $verb,
            'content_hash' => hash('sha256', 'no-seen-'.$verb), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => 'pending_client'],
        ]);

        $result = $this->approve($run);

        $this->assertSame('gate_declined', $result->status, (string) $result->message);
        $this->assertStringContainsString('Stage it again.', (string) $result->message);
        $this->assertStringContainsString('Nothing was written.', (string) $result->message);
        $this->assertSame(0, $this->agentNotes($ticket), 'no note');
        $this->assertSame(0, $this->sends, 'no email');
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, 'never treated as a move');
        $this->assertSame(0, $this->statusMoves($ticket));
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'the claim is released');
    }

    // ── Positive controls: a staged real move still moves ──

    #[DataProvider('stagedVerbs')]
    public function test_a_staged_real_move_still_moves(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        $this->assertSame('in_progress', $run->proposed_meta[RequiredTicketStatus::SEEN_META_KEY] ?? null);

        $result = $this->approve($run->fresh());

        $this->assertContains($result->status, ['sent', 'published'], (string) $result->message);
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    /** A real move after a person's close keeps today's rule: closed to in_progress is allowed, so it reopens. */
    #[DataProvider('stagedVerbs')]
    public function test_a_staged_real_move_after_a_close_still_moves(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $run = $this->stage($verb, $ticket, 'in_progress');
        Ticket::whereKey($ticket->id)->update(self::CLOSE);

        $result = $this->approve($run->fresh());

        $this->assertContains($result->status, ['sent', 'published'], (string) $result->message);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(1, $this->statusMoves($ticket));
        $this->assertStringNotContainsString('stayed in its current status', (string) $result->message);
    }

    /**
     * Must-fix 2 (contract-s6:2): the parameter description says both halves. A move made
     * after the call (or the staging call) read the ticket leaves the other status in place;
     * a move made before that read is not detected, so the status passed is applied as a move.
     */
    public function test_the_parameter_description_says_which_moves_are_detected_and_which_are_not(): void
    {
        $description = RequiredTicketStatus::parameterDescription();

        $this->assertStringNotContainsString('the status you last saw', $description, 'the old over-promising sentence is gone');
        $this->assertStringContainsString('(for a staged call: when the staging call read it) and someone else moves the ticket after that read, your call leaves their status in place and says so.', $description);
        $this->assertStringContainsString('A move made before your call read the ticket is not detected, so the status you pass is then applied as a move.', $description);
    }

    /** A real move the move check refuses is still declined (bar 3's other half). */
    #[DataProvider('stagedVerbs')]
    public function test_a_staged_real_move_the_move_check_refuses_is_still_declined(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        Ticket::whereKey($ticket->id)->update(self::CLOSE);

        $result = $this->approve($run->fresh());

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('the ticket moved since this was staged', (string) $result->message);
        $this->assertSame(0, $this->agentNotes($ticket));
        $this->assertSame(TicketStatus::Closed, $ticket->fresh()->status);
    }
}
