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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb, staged runs (stage_email, stage_public_note, send_reply): the status is
 * validated at stage time and carried in proposed_meta, re-checked against the ticket's
 * CURRENT status at approval, and untouched by deny, expiry or a lost claim. A run staged
 * before this shipped (no status) executes as before with no status change. Synthetic.
 */
class RequiredTicketStatusStagedTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        $this->sendsSucceed();
    }

    /** @return array<string, array{0: string}> */
    public static function stagedVerbs(): array
    {
        return ['stage_email' => ['stage_email'], 'stage_public_note' => ['stage_public_note'], 'send_reply' => ['send_reply']];
    }

    private function stage(string $verb, Ticket $ticket, string $status): TechnicianRun
    {
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => $status]));
        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame($status, $result['status_on_approval'] ?? null);

        return TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->sole();
    }

    private function approve(TechnicianRun $run): \App\Services\Technician\TechnicianApprovalResult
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

    #[DataProvider('stagedVerbs')]
    public function test_staging_stores_the_status_and_writes_no_status_yet(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $run = $this->stage($verb, $ticket, 'pending_client');

        $this->assertSame('pending_client', $run->proposed_meta[RequiredTicketStatus::META_KEY]);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, 'nothing moves at stage time');
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count());
    }

    #[DataProvider('stagedVerbs')]
    public function test_approval_applies_the_carried_status(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');

        $result = $this->approve($run);

        $this->assertContains($result->status, ['sent', 'published'], (string) $result->message);
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
    }

    #[DataProvider('stagedVerbs')]
    public function test_a_ticket_that_moved_since_staging_is_declined_with_no_note(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        // Meanwhile the ticket went to pending_third_party: pending_client is no longer allowed.
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::PendingThirdParty->value]);
        $notesBefore = $this->agentNotes($ticket);

        $result = $this->approve($run->fresh());

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('the ticket moved since this was staged', (string) $result->message);
        $this->assertStringContainsString('the ticket is pending_third_party', (string) $result->message);
        $this->assertSame($notesBefore, $this->agentNotes($ticket), 'no note is written');
        $this->assertSame(TicketStatus::PendingThirdParty, $ticket->fresh()->status);
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'the claim is released');
    }

    #[DataProvider('stagedVerbs')]
    public function test_deny_leaves_the_status_untouched(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');

        $this->assertTrue(app(TechnicianApprovalService::class)->deny($run));

        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(0, $this->agentNotes($ticket));
    }

    #[DataProvider('stagedVerbs')]
    public function test_an_expired_or_superseded_run_leaves_the_status_untouched(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');

        foreach ([TechnicianRunState::Expired, TechnicianRunState::Superseded] as $gone) {
            TechnicianRun::whereKey($run->id)->update(['state' => $gone->value]);
            $result = $this->approve($run->fresh());

            $this->assertSame('already_handled', $result->status);
            $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
            $this->assertSame(0, $this->agentNotes($ticket));
        }
    }

    #[DataProvider('stagedVerbs')]
    public function test_a_lost_claim_leaves_the_status_untouched(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        $lost = false;
        DB::beforeExecuting(function (string $sql, array $bindings) use ($run, &$lost): void {
            if (! $lost && str_starts_with($sql, 'update') && str_contains($sql, 'technician_runs')
                && in_array(TechnicianRunState::Done->value, $bindings, true)) {
                $lost = true;
                TechnicianRun::whereKey($run->id)->update(['claimed_at' => now()->addMinute()]);
            }
        });

        $result = $this->approve($run);

        $this->assertTrue($lost, 'the claim must be lost inside the approval, or this proves nothing');
        $this->assertSame('gate_declined', $result->status);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(0, $this->agentNotes($ticket));
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count());
    }

    #[DataProvider('stagedVerbs')]
    public function test_a_run_staged_before_deploy_executes_with_no_status_change(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        // The pre-deploy shape: proposed_meta has no status key.
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $verb,
            'content_hash' => hash('sha256', 'pre-deploy-'.$verb), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic pre-deploy body.', 'proposed_meta' => ['reasons' => ['Synthetic']],
        ]);

        $result = $this->approve($run);

        $this->assertContains($result->status, ['sent', 'published'], (string) $result->message);
        $this->assertNull($result->message, 'a pre-deploy run reports exactly as before');
        $this->assertSame(1, $this->agentNotes($ticket));
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count());
    }

    #[DataProvider('stagedVerbs')]
    public function test_restaging_the_same_body_with_a_new_status_updates_the_carried_status(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        if ($verb === 'send_reply') {
            // send_reply drafts only for an unaddressed client message; a newer one arrives.
            TicketNote::create([
                'ticket_id' => $ticket->id, 'body' => 'Synthetic follow-up.', 'note_type' => NoteType::Reply,
                'is_private' => false, 'who_type' => \App\Enums\WhoType::EndUser, 'ai_authored' => false, 'noted_at' => now()->addMinute(),
            ]);
        }

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_third_party']));

        $this->assertSame('pending_third_party', $result['status_on_approval'] ?? null, json_encode($result));
        $this->assertSame('pending_third_party', $run->fresh()->proposed_meta[RequiredTicketStatus::META_KEY]);
        $this->assertSame(1, TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->count());
    }

    public function test_send_reply_that_drafts_nothing_claims_no_carried_status(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        // A finished reply run and no client message since: nothing to answer.
        TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => 'send_reply',
            'content_hash' => hash('sha256', 'earlier'), 'state' => TechnicianRunState::Done, 'proposed_content' => 'Earlier.',
        ]);

        $result = $this->toolResult($this->callTool('send_reply', $this->argsFor('send_reply', $ticket) + ['status' => 'pending_client']));

        $this->assertStringContainsString('nothing unaddressed', (string) ($result['message'] ?? ''));
        $this->assertArrayNotHasKey('status_on_approval', $result);
        $this->assertSame(0, TechnicianRun::where('ticket_id', $ticket->id)->where('state', TechnicianRunState::AwaitingApproval->value)->count());
    }

    #[DataProvider('stagedVerbs')]
    public function test_a_ticket_closed_after_staging_is_declined_with_no_note(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->stage($verb, $ticket, 'pending_client');
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::Closed->value, 'closed_at' => now()]);

        $result = $this->approve($run->fresh());

        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('the ticket is closed', (string) $result->message);
        $this->assertSame(0, $this->agentNotes($ticket));
        $this->assertSame(TicketStatus::Closed, $ticket->fresh()->status);
    }
}
