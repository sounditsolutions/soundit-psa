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
        $this->assertSame(['new', 'in_progress', 'pending_client', 'pending_third_party'], $result['allowed_statuses']);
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
}
