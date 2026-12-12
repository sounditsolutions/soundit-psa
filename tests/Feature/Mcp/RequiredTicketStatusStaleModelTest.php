<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb r2 (r1 diff:1): the status write after a client send runs on a model loaded
 * BEFORE the send. A person can resolve, close or pend the ticket while the send is in
 * flight. The locked re-read must bring every field the transition reads or writes up to
 * date, or a reopen leaves closed_at/resolved_at on an open ticket and pending time is
 * counted from stale fields. The "person" here is a direct row update inside the send.
 *
 * r3 part B (ruled 02:46Z 12/12, "a restatement yields"): these tests used to restate the
 * status the caller saw (in_progress on an in_progress ticket) and pinned that the restatement
 * reopened a ticket a person closed during the send. That is no longer the bar: a restatement
 * now yields (RequiredTicketStatusRestateYieldsTest). So each caller here sees a DIFFERENT
 * status (pending_client, or pending_third_party for the unsaved-edit case) and passes
 * in_progress: a real move, checked against the locked row, which is where the stale-model
 * defect lives. Synthetic.
 */
class RequiredTicketStatusStaleModelTest extends TestCase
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

    private function statusMoves(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function personMovesWhileSending(): array
    {
        return [
            'closed' => [['status' => TicketStatus::Closed->value, 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00']],
            'resolved' => [['status' => TicketStatus::Resolved->value, 'resolved_at' => '2026-01-02 10:00:00']],
        ];
    }

    #[DataProvider('personMovesWhileSending')]
    public function test_send_email_reopen_on_a_stale_model_clears_the_terminal_stamps(array $personWrites): void
    {
        // The caller saw pending_client and moves to in_progress (not a restatement).
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $this->sendsSucceed(function (Ticket $t) use ($personWrites): void {
            Ticket::whereKey($t->id)->update($personWrites);
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $this->assertTrue($result['email_sent'] ?? false, json_encode($result));
        $this->assertTrue($result['status_changed'] ?? null, json_encode($result));
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame(TicketStatus::InProgress, $row->status);
        $this->assertNull($row->closed_at, 'a reopened ticket must not keep closed_at');
        $this->assertNull($row->resolved_at, 'a reopened ticket must not keep resolved_at');
        $this->assertSame(1, $this->statusMoves($ticket));
        $note = TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->sole();
        $this->assertSame($personWrites['status'], $note->status_from->value);
    }

    public function test_send_email_leaving_a_pend_counts_pending_time_from_the_row(): void
    {
        // The caller saw pending_client and moves to in_progress; a person re-pends it to
        // pending_third_party during the send (in_progress is allowed from there).
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $pendingSince = now()->subMinutes(120)->startOfMinute();
        $this->sendsSucceed(function (Ticket $t) use ($pendingSince): void {
            Ticket::whereKey($t->id)->update([
                'status' => TicketStatus::PendingThirdParty->value,
                'pending_since' => $pendingSince,
                'total_pending_minutes' => 30,
            ]);
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $this->assertTrue($result['status_changed'] ?? null, json_encode($result));
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame(TicketStatus::InProgress, $row->status);
        $this->assertNull($row->pending_since, 'leaving a pend must stop the pending clock');
        $this->assertGreaterThanOrEqual(150, $row->total_pending_minutes, 'the 120 pended minutes must be added to the 30 already counted');
        $this->assertLessThanOrEqual(152, $row->total_pending_minutes);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_an_unsaved_edit_on_the_callers_model_is_still_saved_after_the_locked_reread(): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingThirdParty);
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::Closed->value, 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00']);
        $ticket->subject = 'Synthetic unsaved subject';

        \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\TicketService::class)
            ->applyStatusWithinTransaction($ticket, TicketStatus::InProgress, $this->actor->id, verb: 'synthetic'));

        $this->assertSame(1, $this->statusMoves($ticket), 'the move from the row\'s closed to in_progress is written');
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame('Synthetic unsaved subject', $row->subject);
        $this->assertSame(TicketStatus::InProgress, $row->status);
        $this->assertNull($row->closed_at);
        $this->assertNull($row->resolved_at);
    }

    /** @return array<string, array{0: string}> */
    public static function clientSendRuns(): array
    {
        return ['stage_email' => ['stage_email'], 'send_reply' => ['send_reply']];
    }

    #[DataProvider('clientSendRuns')]
    public function test_an_approved_send_reopen_on_a_stale_model_clears_the_terminal_stamps(string $actionType): void
    {
        // Staged and approved on a pending_client ticket, carrying in_progress: a real move.
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $actionType,
            'content_hash' => hash('sha256', 'stale-'.$actionType), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => 'in_progress', RequiredTicketStatus::SEEN_META_KEY => 'pending_client'],
        ]);
        $this->sendsSucceed(function (Ticket $t): void {
            Ticket::whereKey($t->id)->update(['status' => TicketStatus::Closed->value, 'closed_at' => '2026-01-02 10:00:00', 'resolved_at' => '2026-01-02 10:00:00']);
        });

        $service = app(TechnicianApprovalService::class);
        $result = $actionType === 'stage_email'
            ? $service->approveStagedEmail($run, 'Synthetic approved body.', $this->actor->id)
            : $service->approveAndSend($run, 'Synthetic approved body.', $this->actor->id);

        $this->assertContains($result->status, ['sent', 'published'], (string) $result->message);
        $row = Ticket::whereKey($ticket->id)->first();
        $this->assertSame(TicketStatus::InProgress, $row->status);
        $this->assertNull($row->closed_at);
        $this->assertNull($row->resolved_at);
        $this->assertSame(1, $this->statusMoves($ticket));
    }
}
