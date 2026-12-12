<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TicketStatus;
use App\Models\Email;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\Ticket;
use App\Models\TicketNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb r2 (r1 diff:5, contract-s2:1, contract-s5:3): an idempotent replay (identical
 * body, different status) never silently drops the status. Nothing client-facing is produced
 * again; the status alone is applied under the same rules and the result reports the status
 * in effect. The rate-limit arm refuses and says the status did not change. Synthetic.
 */
class RequiredTicketStatusReplayTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        // Replays are what is under test, not the cooldown.
        Setting::setValue('mcp_direct_send_email_cooldown_seconds', '0');
        Setting::setValue('mcp_direct_write_public_note_cooldown_seconds', '0');
    }

    private function statusMoves(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count();
    }

    private function clientNotes(Ticket $ticket): int
    {
        return TicketNote::where('ticket_id', $ticket->id)->where('ai_authored', true)->whereIn('note_type', [NoteType::Note->value, NoteType::Reply->value])->count();
    }

    public function test_write_public_note_replay_with_a_new_status_applies_and_reports_it_without_a_second_note(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $first = $this->toolResult($this->callTool('write_public_note', $this->argsFor('write_public_note', $ticket) + ['status' => 'in_progress']));
        $this->assertTrue($first['success'] ?? false, json_encode($first));

        $replay = $this->toolResult($this->callTool('write_public_note', $this->argsFor('write_public_note', $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame(1, $this->clientNotes($ticket), 'the note is never posted again to change a status');
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame('pending_client', $replay['status'] ?? null);
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_write_public_note_replay_with_the_same_status_is_no_change_and_says_so(): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        $this->toolResult($this->callTool('write_public_note', $this->argsFor('write_public_note', $ticket) + ['status' => 'pending_client']));
        $before = $this->rowCounts();

        $replay = $this->toolResult($this->callTool('write_public_note', $this->argsFor('write_public_note', $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame('pending_client', $replay['status'] ?? null);
        $this->assertFalse($replay['status_changed'] ?? null);
        $this->assertSame($before, $this->rowCounts(), 'a same-status replay writes nothing');
    }

    public function test_send_email_replay_with_a_new_status_applies_it_without_sending_again(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $sends = 0;
        $this->sendsSucceed(function () use (&$sends): void {
            $sends++;
        });
        $first = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));
        $this->assertTrue($first['email_sent'] ?? false, json_encode($first));

        $replay = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame(1, $sends, 'the email is never sent again to change a status');
        $this->assertSame(1, Email::where('ticket_id', $ticket->id)->count());
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame('pending_client', $replay['status'] ?? null);
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_send_email_replay_after_a_failed_send_does_not_apply_the_status_and_says_so(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->sendsFail();
        $first = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));
        $this->assertArrayHasKey('email_sent', $first, json_encode($first));
        $this->assertNull($first['email_sent'], json_encode($first)); // r3 part B: a throwing send is unconfirmed (null), never "sent" or "NOT sent"

        $replay = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status, 'a ticket never reads pending_client for an email that did not go');
        $this->assertSame('in_progress', $replay['status'] ?? null);
        $this->assertFalse($replay['status_changed'] ?? null);
        $this->assertStringContainsString('NOT applied', (string) ($replay['status_message'] ?? ''));
        $this->assertSame(0, $this->statusMoves($ticket));
    }

    public function test_send_email_rate_limit_says_the_status_did_not_change(): void
    {
        Setting::setValue('mcp_direct_send_email_cooldown_seconds', '300');
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->sendsSucceed();
        $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'in_progress']));

        $args = ['body' => 'A different synthetic body.'] + $this->argsFor('send_email', $ticket) + ['status' => 'pending_client'];
        $limited = $this->toolResult($this->callTool('send_email', $args));

        $this->assertStringContainsString('status was NOT changed (still in_progress)', (string) ($limited['error'] ?? ''), json_encode($limited));
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
    }

    public function test_create_ticket_replay_with_a_new_status_applies_it_to_the_earlier_ticket(): void
    {
        $first = $this->toolResult($this->callTool('create_ticket', $this->argsFor('create_ticket', null) + ['status' => 'new']));
        $this->assertTrue($first['success'] ?? false, json_encode($first));
        $ticket = Ticket::findOrFail($first['ticket_id']);

        $replay = $this->toolResult($this->callTool('create_ticket', $this->argsFor('create_ticket', null) + ['status' => 'pending_third_party']));

        $this->assertTrue($replay['idempotent'] ?? false, json_encode($replay));
        $this->assertSame($ticket->id, $replay['ticket_id']);
        $this->assertSame(1, Ticket::count(), 'no second ticket is created to carry a status');
        $this->assertSame(TicketStatus::PendingThirdParty, $ticket->fresh()->status);
        $this->assertSame('pending_third_party', $replay['status'] ?? null);
        $this->assertTrue($replay['status_changed'] ?? null);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_create_ticket_replay_never_reopens_a_closed_ticket(): void
    {
        $first = $this->toolResult($this->callTool('create_ticket', $this->argsFor('create_ticket', null) + ['status' => 'new']));
        $ticket = Ticket::findOrFail($first['ticket_id']);
        Ticket::whereKey($ticket->id)->update(['status' => TicketStatus::Closed->value, 'closed_at' => now(), 'resolved_at' => now()]);

        $replay = $this->toolResult($this->callTool('create_ticket', $this->argsFor('create_ticket', null) + ['status' => 'in_progress']));

        $this->assertSame(TicketStatus::Closed, $ticket->fresh()->status);
        $this->assertSame('closed', $replay['status'] ?? null, json_encode($replay));
        $this->assertFalse($replay['status_changed'] ?? null);
        $this->assertStringContainsString('NOT applied', (string) ($replay['status_message'] ?? ''));
        $this->assertSame(0, $this->statusMoves($ticket));
        $this->assertSame(1, TechnicianActionLog::where('action_type', 'create_ticket')->count());
    }
}
