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
 * Card lA3Go3Sb (ruled 10:04Z 12/12, must-fix 1): a staged run whose carried status KEY is
 * present but holds no readable status (a wrong-case string, a non-string, null) is declined at
 * approval before anything is written or sent: the claim is released and the message says
 * to stage it again. Unknown is never a pass, as for a missing stage-time status (r4 bar 5).
 * A run with no carried-status key at all (staged before this shipped) still goes as
 * before. Staging always writes a readable value, so only a damaged row reaches the decline.
 * Synthetic data only.
 */
class RequiredTicketStatusUnreadableCarriedTest extends TestCase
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

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function verbsAndUnreadableValues(): array
    {
        $out = [];
        foreach (['stage_email', 'stage_public_note', 'send_reply'] as $verb) {
            $out["{$verb} wrong-case string"] = [$verb, 'Pending_Client'];
            $out["{$verb} non-string"] = [$verb, ['pending_client']];
            $out["{$verb} key holding null"] = [$verb, null];
        }

        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function stagedVerbs(): array
    {
        return ['stage_email' => ['stage_email'], 'stage_public_note' => ['stage_public_note'], 'send_reply' => ['send_reply']];
    }

    /** A held run of $verb on a fresh in_progress ticket, with $meta as its proposed_meta. */
    private function heldRun(string $verb, array $meta): TechnicianRun
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }

        return TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $verb,
            'content_hash' => hash('sha256', 'unreadable-'.$verb.'-'.json_encode($meta)), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot'] + $meta,
        ]);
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

    #[DataProvider('verbsAndUnreadableValues')]
    public function test_an_unreadable_carried_status_is_declined_before_anything_is_written_or_sent(string $verb, mixed $value): void
    {
        $run = $this->heldRun($verb, [
            RequiredTicketStatus::META_KEY => $value,
            RequiredTicketStatus::SEEN_META_KEY => 'in_progress',
        ]);
        $ticket = $run->ticket;

        $result = $this->approve($run);

        $raw = $result->status.' '.$result->message;
        $this->assertSame('gate_declined', $result->status, $raw);
        $this->assertStringContainsString('Stage it again.', (string) $result->message);
        $this->assertStringContainsString('Nothing was written.', (string) $result->message);
        $this->assertSame(0, $this->agentNotes($ticket), 'nothing published: '.$raw);
        $this->assertSame(0, $this->sends, 'nothing sent: '.$raw);
        $this->assertSame(0, $this->statusMoves($ticket), 'no status_change row: '.$raw);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state, 'the claim is released');
        Bus::assertNotDispatched(SendPortalNotification::class);
    }

    #[DataProvider('stagedVerbs')]
    public function test_a_run_with_no_carried_status_key_still_goes_as_before(string $verb): void
    {
        $run = $this->heldRun($verb, []);
        $ticket = $run->ticket;

        $result = $this->approve($run);

        $this->assertSame($verb === 'stage_public_note' ? 'published' : 'sent', $result->status, (string) $result->message);
        $this->assertNull($result->message, 'a run with no carried status reports exactly as before');
        $this->assertSame(1, $this->agentNotes($ticket));
        $this->assertSame($verb === 'stage_public_note' ? 0 : 1, $this->sends);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(0, $this->statusMoves($ticket));
    }
}
