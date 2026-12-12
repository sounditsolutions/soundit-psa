<?php

namespace Tests\Feature\Mcp;

use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Models\TechnicianRun;
use App\Support\RequiredTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb r2 (r1 diff:7): send_reply reports status_on_approval only from the run THIS
 * call created, revived or restaged. A call that drafts nothing while another reply is held
 * must not report that run's status as its own, and says plainly that its status was not
 * carried. Synthetic.
 */
class RequiredTicketStatusSendReplyAttributionTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        $this->forbidSends();
    }

    public function test_a_call_that_drafts_nothing_does_not_report_an_earlier_held_runs_status(): void
    {
        $ticket = $this->withClientReply($this->ticketIn(TicketStatus::InProgress));
        // An earlier held reply, staged after the client's message, carrying pending_client.
        $earlier = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => 'send_reply',
            'content_hash' => hash('sha256', 'earlier-held'), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic earlier held reply.',
            'proposed_meta' => ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot', RequiredTicketStatus::META_KEY => 'pending_client'],
        ]);

        $result = $this->toolResult($this->callTool('send_reply', $this->argsFor('send_reply', $ticket) + ['status' => 'in_progress']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertStringContainsString('nothing unaddressed', (string) ($result['message'] ?? ''));
        $this->assertArrayNotHasKey('status_on_approval', $result, 'this call carried no status; it must not report the earlier run\'s pending_client');
        $this->assertStringContainsString('your status (in_progress) was NOT carried', (string) $result['message']);
        $this->assertSame('pending_client', $earlier->fresh()->proposed_meta[RequiredTicketStatus::META_KEY], 'the held run keeps its own status');
        $this->assertSame(1, TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', 'send_reply')->count());
    }

    public function test_a_call_that_drafts_reports_its_own_runs_status(): void
    {
        $ticket = $this->withClientReply($this->ticketIn(TicketStatus::InProgress));

        $result = $this->toolResult($this->callTool('send_reply', $this->argsFor('send_reply', $ticket) + ['status' => 'pending_third_party']));

        $run = TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', 'send_reply')->sole();
        $this->assertSame('pending_third_party', $result['status_on_approval'] ?? null, json_encode($result));
        $this->assertSame('pending_third_party', $run->proposed_meta[RequiredTicketStatus::META_KEY]);
        $this->assertStringNotContainsString('NOT carried', (string) $result['message']);
    }
}
