<?php

namespace Tests\Feature\Mcp;

use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Jobs\SendTicketNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb: every staff write verb requires a ticket status, and refuses before
 * anything is written. One test per verb for a missing status, an unknown status and a
 * not-allowed move; same-status is "no change". Synthetic data only.
 */
class RequiredTicketStatusRefusalTest extends TestCase
{
    use RefreshDatabase;
    use RequiredTicketStatusFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->setUpFixtures();
        // A send must never be reached on any refusal.
        $this->forbidSends();
    }

    /** @return array<string, array{0: string}> */
    public static function verbs(): array
    {
        $out = [];
        foreach (self::staffVerbs() as $verb) {
            $out[$verb] = [$verb];
        }

        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function existingTicketVerbs(): array
    {
        return array_diff_key(self::verbs(), array_flip(['create_ticket', 'create_ticket_from_email', 'create_ticket_from_call']));
    }

    private function subjectTicket(string $verb): ?\App\Models\Ticket
    {
        if (in_array($verb, ['create_ticket', 'create_ticket_from_email', 'create_ticket_from_call'], true)) {
            return null;
        }
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        return $verb === 'send_reply' ? $this->withClientReply($ticket) : $ticket;
    }

    #[DataProvider('verbs')]
    public function test_a_missing_status_is_refused_and_writes_zero_rows(string $verb): void
    {
        $args = $this->argsFor($verb, $this->subjectTicket($verb));
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $args));

        $this->assertSame('status_required', $result['error_code'] ?? null, json_encode($result));
        $this->assertSame(['new', 'in_progress', 'pending_client', 'pending_third_party'], $result['allowed_statuses']);
        $this->assertStringContainsString('new, in_progress, pending_client, pending_third_party', $result['error']);
        $this->assertSame($before, $this->rowCounts(), "{$verb} without a status must write nothing");
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function verbsAndBadValues(): array
    {
        $out = [];
        foreach (self::staffVerbs() as $verb) {
            foreach (['unknown' => 'waiting_on_owner', 'closed' => 'closed', 'resolved' => 'resolved', 'empty' => '', 'integer' => 2] as $label => $value) {
                $out["{$verb} {$label}"] = [$verb, $value];
            }
        }

        return $out;
    }

    #[DataProvider('verbsAndBadValues')]
    public function test_an_unknown_or_terminal_status_is_refused_and_writes_zero_rows(string $verb, mixed $value): void
    {
        $args = $this->argsFor($verb, $this->subjectTicket($verb)) + ['status' => $value];
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $args));

        $this->assertContains($result['error_code'] ?? null, ['status_invalid', 'status_required'], json_encode($result));
        // The allowed list is for THIS ticket: an in_progress ticket, or the working four on create.
        $expected = in_array($verb, ['create_ticket', 'create_ticket_from_email', 'create_ticket_from_call'], true) || ($result['error_code'] ?? null) === 'status_required'
            ? ['new', 'in_progress', 'pending_client', 'pending_third_party']
            : ['in_progress', 'pending_client', 'pending_third_party'];
        $this->assertSame($expected, $result['allowed_statuses']);
        $this->assertSame($before, $this->rowCounts(), "{$verb} with status ".json_encode($value).' must write nothing');
    }

    /**
     * Every choosable status is new or an allowed move from new, so a creating verb has no
     * not-allowed target; the existing-ticket verbs carry this bar.
     */
    #[DataProvider('existingTicketVerbs')]
    public function test_a_not_allowed_move_refuses_the_whole_call_and_names_the_allowed_ones(string $verb): void
    {
        $ticket = $this->subjectTicket($verb);
        $args = $this->argsFor($verb, $ticket) + ['status' => 'new'];
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $args));

        $this->assertSame('status_transition_not_allowed', $result['error_code'] ?? null, json_encode($result));
        $this->assertSame('in_progress', $result['current_status']);
        $this->assertSame(['in_progress', 'pending_client', 'pending_third_party'], $result['allowed_statuses']);
        $this->assertStringContainsString('the ticket is in_progress', $result['error']);
        $this->assertStringContainsString('Nothing was written.', $result['error']);
        $this->assertSame($before, $this->rowCounts(), "{$verb}: a not-allowed move writes no note, email, run or audit row");
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
    }

    #[DataProvider('existingTicketVerbs')]
    public function test_pending_client_to_pending_third_party_is_refused_with_nothing_written(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_third_party']));

        $this->assertSame('status_transition_not_allowed', $result['error_code'] ?? null, json_encode($result));
        $this->assertSame(['pending_client', 'in_progress'], $result['allowed_statuses']);
        $this->assertSame($before, $this->rowCounts());
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
    }

    #[DataProvider('verbs')]
    public function test_the_same_status_is_no_change_no_status_change_row_and_no_notice(string $verb): void
    {
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
        $ticket = $this->subjectTicket($verb);
        // An assignee other than the actor, so a status change WOULD notify them.
        $ticket?->update(['assignee_id' => \App\Models\User::factory()->create()->id]);
        $status = $ticket === null ? 'new' : 'in_progress';
        // send_email reaches the send on success; let it succeed.
        if ($verb === 'send_email') {
            $this->sendsSucceed();
        }
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => $status]));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame($before['status_change_notes'], $this->rowCounts()['status_change_notes'], "{$verb}: same status writes no status_change row");
        Bus::assertNotDispatched(SendPortalNotification::class);
        Bus::assertNotDispatched(SendTicketNotification::class, fn (SendTicketNotification $job): bool => self::eventOf($job) === \App\Enums\NotificationEventType::TicketStatusChanged->value);
        if ($ticket !== null) {
            $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        }
    }

    public static function eventOf(SendTicketNotification $job): string
    {
        return (string) (new \ReflectionProperty($job, 'eventType'))->getValue($job);
    }

    /** @return array<string, array{0: string, 1: TicketStatus}> */
    public static function existingVerbsOnTerminalTickets(): array
    {
        $out = [];
        foreach (array_keys(self::existingTicketVerbs()) as $verb) {
            foreach ([TicketStatus::Resolved, TicketStatus::Closed] as $terminal) {
                $out["{$verb} {$terminal->value}"] = [$verb, $terminal];
            }
        }

        return $out;
    }

    private function terminalTicket(string $verb, TicketStatus $terminal): \App\Models\Ticket
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        \App\Models\Ticket::whereKey($ticket->id)->update(['status' => $terminal->value, 'resolved_at' => now(), 'closed_at' => $terminal === TicketStatus::Closed ? now() : null]);
        $ticket->refresh();
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }
        $ticket->update(['assignee_id' => \App\Models\User::factory()->create()->id]);

        return $ticket;
    }

    /** Ruled 22:13Z 12/11: a terminal ticket's own status is "no change" on every verb. */
    #[DataProvider('existingVerbsOnTerminalTickets')]
    public function test_the_current_terminal_status_is_no_change_the_write_goes_with_no_status_row_or_notice(string $verb, TicketStatus $terminal): void
    {
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
        $ticket = $this->terminalTicket($verb, $terminal);
        if ($verb === 'send_email') {
            $this->sendsSucceed();
        }
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => $terminal->value]));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame($terminal, $ticket->fresh()->status, 'the ticket stays '.$terminal->value);
        $this->assertSame($before['status_change_notes'], $this->rowCounts()['status_change_notes']);
        Bus::assertNotDispatched(SendPortalNotification::class);
        Bus::assertNotDispatched(SendTicketNotification::class, fn (SendTicketNotification $job): bool => self::eventOf($job) === \App\Enums\NotificationEventType::TicketStatusChanged->value);
        $after = $this->rowCounts();
        $wrote = in_array($verb, ['stage_email', 'stage_public_note', 'send_reply'], true)
            ? $after['technician_runs'] > $before['technician_runs']
            : ($verb === 'update_ticket' ? $ticket->fresh()->subject === 'Synthetic new subject' : $after['ticket_notes'] > $before['ticket_notes']);
        $this->assertTrue($wrote, "{$verb}: the note, edit, send or held run still goes");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function verbsAndTerminalValues(): array
    {
        $out = [];
        foreach (self::staffVerbs() as $verb) {
            foreach (['resolved', 'closed'] as $value) {
                $out["{$verb} {$value}"] = [$verb, $value];
            }
        }

        return $out;
    }

    #[DataProvider('verbsAndTerminalValues')]
    public function test_closed_or_resolved_on_an_open_or_new_ticket_writes_zero_rows(string $verb, string $value): void
    {
        $args = $this->argsFor($verb, $this->subjectTicket($verb)) + ['status' => $value];
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $args));

        $this->assertSame('status_invalid', $result['error_code'] ?? null, json_encode($result));
        $this->assertStringContainsString('set only by close_ticket', $result['error']);
        $this->assertSame($before, $this->rowCounts());
    }

    #[DataProvider('existingTicketVerbs')]
    public function test_resolved_and_closed_are_not_moves_between_each_other(string $verb): void
    {
        foreach ([[TicketStatus::Closed, 'resolved'], [TicketStatus::Resolved, 'closed']] as [$current, $target]) {
            $ticket = $this->terminalTicket($verb, $current);
            $before = $this->rowCounts();

            $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => $target]));

            $this->assertSame('status_invalid', $result['error_code'] ?? null, json_encode($result));
            $this->assertSame($current->value, $result['allowed_statuses'][0], 'the error names what is allowed for THIS ticket');
            $this->assertContains('in_progress', $result['allowed_statuses']);
            $this->assertSame($before, $this->rowCounts());
            $this->assertSame($current, $ticket->fresh()->status);
        }
    }

    /**
     * A reopen through these verbs writes exactly one status_change row. Notices on a reopen
     * (read at NotificationService::notifyStatusChanged): NO portal notice (the portal is told
     * only on resolved and pending_client), and no staff status-change notice either, because
     * these staff MCP verbs (and the approval of a staged run) act as the configured AI actor
     * (triage_system_user_id) and that method skips the staff notice for the triage user, as
     * it does today. Nothing reaches the client. This holds for the MCP surface only: the web
     * Assistant's shared add_ticket_note acts as the signed-in staff user, so a reopen there
     * does notify the assignee (status changed, note added) unless the assignee is that user.
     */
    #[DataProvider('existingVerbsOnTerminalTickets')]
    public function test_in_progress_on_a_terminal_ticket_reopens_with_one_status_row_and_no_client_notice(string $verb, TicketStatus $terminal): void
    {
        Bus::fake([SendPortalNotification::class, SendTicketNotification::class]);
        $ticket = $this->terminalTicket($verb, $terminal);
        $this->sendsSucceed();
        $before = $this->rowCounts();

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'in_progress']));
        $this->assertTrue($result['success'] ?? false, json_encode($result));
        if (in_array($verb, ['stage_email', 'stage_public_note', 'send_reply'], true)) {
            // Staged: nothing moves until approval.
            $this->assertSame($terminal, $ticket->fresh()->status);
            $run = \App\Models\TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->sole();
            $service = app(\App\Services\Technician\TechnicianApprovalService::class);
            $approved = match ($verb) {
                'stage_email' => $service->approveStagedEmail($run, 'Synthetic.', $this->actor->id),
                'stage_public_note' => $service->approveStagedPublicNote($run, 'Synthetic.', $this->actor->id),
                'send_reply' => $service->approveAndSend($run, 'Synthetic.', $this->actor->id),
            };
            $this->assertContains($approved->status, ['sent', 'published'], (string) $approved->message);
        }

        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame($before['status_change_notes'] + 1, $this->rowCounts()['status_change_notes']);
        Bus::assertNotDispatched(SendPortalNotification::class);
        Bus::assertNotDispatched(SendTicketNotification::class, fn (SendTicketNotification $job): bool => self::eventOf($job) === \App\Enums\NotificationEventType::TicketStatusChanged->value);
    }

    /**
     * Same status where a MOVE would notify the client: a pending_client ticket restated as
     * pending_client. A move to pending_client sends the portal notice (positive control
     * below), so no notice here means no notification path ran.
     */
    #[DataProvider('existingTicketVerbs')]
    public function test_restating_pending_client_sends_no_portal_notice(string $verb): void
    {
        Bus::fake([SendPortalNotification::class]);
        $this->sendsSucceed();
        $ticket = $this->ticketIn(TicketStatus::PendingClient);
        if ($verb === 'send_reply') {
            $this->withClientReply($ticket);
        }

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_client']));
        $this->assertTrue($result['success'] ?? false, json_encode($result));
        if (in_array($verb, ['stage_email', 'stage_public_note', 'send_reply'], true)) {
            $run = \App\Models\TechnicianRun::where('ticket_id', $ticket->id)->where('action_type', $verb)->sole();
            $service = app(\App\Services\Technician\TechnicianApprovalService::class);
            match ($verb) {
                'stage_email' => $service->approveStagedEmail($run, 'Synthetic.', $this->actor->id),
                'stage_public_note' => $service->approveStagedPublicNote($run, 'Synthetic.', $this->actor->id),
                'send_reply' => $service->approveAndSend($run, 'Synthetic.', $this->actor->id),
            };
        }

        Bus::assertNotDispatched(SendPortalNotification::class);

        // Positive control: the same verb moving another ticket TO pending_client does notify.
        // An email verb sends to someone other than the contact, since an email to the
        // contact is itself the notice (RequiredTicketStatusNoticeRuleTest).
        $other = $this->ticketIn(TicketStatus::InProgress);
        if ($verb === 'send_reply') {
            $this->withClientReply($other);
        }
        $elsewhere = [];
        if (in_array($verb, ['send_email', 'stage_email', 'send_reply'], true)) {
            \App\Models\Person::create([
                'client_id' => $this->client->id, 'person_type' => \App\Enums\PersonType::User,
                'first_name' => 'Other', 'last_name' => 'Person', 'email' => 'other.person@example.test',
                'is_active' => true, 'portal_enabled' => false,
            ]);
            \App\Models\Setting::setValue('direct_email_new_recipients', '1');
            $elsewhere = ['other.person@example.test'];
        }
        $args = $this->argsFor($verb, $other) + ['status' => 'pending_client'] + ($verb === 'send_email' ? ['to' => $elsewhere] : []);
        $this->toolResult($this->callTool($verb, $args));
        if (in_array($verb, ['stage_email', 'stage_public_note', 'send_reply'], true)) {
            $run = \App\Models\TechnicianRun::where('ticket_id', $other->id)->where('action_type', $verb)->sole();
            $service = app(\App\Services\Technician\TechnicianApprovalService::class);
            match ($verb) {
                'stage_email' => $service->approveStagedEmail($run, 'Synthetic.', $this->actor->id, $elsewhere),
                'stage_public_note' => $service->approveStagedPublicNote($run, 'Synthetic.', $this->actor->id),
                'send_reply' => $service->approveAndSend($run, 'Synthetic.', $this->actor->id, $elsewhere),
            };
        }
        $this->assertSame(TicketStatus::PendingClient, $other->fresh()->status, 'the control must move its ticket');
        Bus::assertDispatched(SendPortalNotification::class);
    }
}
