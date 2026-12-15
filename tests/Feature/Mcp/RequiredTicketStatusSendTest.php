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
 * Card lA3Go3Sb, client sends (send_email; approved stage_email and send_reply): the
 * status is applied only after the send returns success. A failed send keeps the note and
 * leaves the status; a status write that fails after a good send is reported. Synthetic.
 */
class RequiredTicketStatusSendTest extends TestCase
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

    /** Fail any write of status_change notes AFTER the send: the status write itself fails. */
    private function failStatusWritesFromNowOn(): void
    {
        DB::beforeExecuting(function (string $sql, array $bindings): void {
            if (str_starts_with($sql, 'insert') && str_contains($sql, 'ticket_notes') && in_array(NoteType::StatusChange->value, $bindings, true)) {
                throw new \RuntimeException('Synthetic status write failure');
            }
        });
    }

    public function test_send_email_applies_the_status_only_after_the_send_returned(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $seenAtSend = null;
        $this->sendsSucceed(function (Ticket $t) use (&$seenAtSend): void {
            $seenAtSend = Ticket::whereKey($t->id)->value('status');
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(TicketStatus::InProgress, $seenAtSend, 'the status must not move before the send');
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertTrue($result['email_sent']);
        $this->assertTrue($result['status_changed']);
        $this->assertSame(1, $this->statusMoves($ticket));
    }

    public function test_send_email_failed_send_keeps_the_note_and_leaves_the_status_and_says_both(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $this->sendsFail();

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));

        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(0, $this->statusMoves($ticket));
        $this->assertSame(1, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::Reply->value)->count(), 'the note stays, as today');
        // r3 part B (r2 diff:6): a throw from the send may follow a send that went, so the
        // result never says NOT sent here; email_sent is null (not confirmed either way).
        $this->assertNull($result['email_sent']);
        $this->assertSame('unconfirmed', $result['send_outcome'] ?? null);
        $this->assertFalse($result['status_changed']);
        $this->assertStringContainsString('the send could not be confirmed; check the ticket before sending again', $result['message']);
        $this->assertStringNotContainsString('NOT sent', $result['message']);
        $this->assertStringContainsString('The status was NOT changed', $result['message']);
    }

    public function test_send_email_status_write_failure_after_a_good_send_is_reported_not_retried(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $sends = 0;
        $this->sendsSucceed(function () use (&$sends): void {
            $sends++;
            $this->failStatusWritesFromNowOn();
        });

        $result = $this->toolResult($this->callTool('send_email', $this->argsFor('send_email', $ticket) + ['status' => 'pending_client']));

        $this->assertSame(1, $sends, 'no silent retry');
        $this->assertTrue($result['email_sent']);
        $this->assertFalse($result['status_changed']);
        $this->assertStringContainsString('The email was sent. The status was NOT changed', $result['message']);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
    }

    /** A held run as the staging verbs now record it (status and the stage-time status in proposed_meta). */
    private function heldRun(Ticket $ticket, string $actionType, ?string $status): TechnicianRun
    {
        $meta = ['reasons' => ['Synthetic'], 'drafted_by' => 'mcp-staff:synthetic-bot'];
        if ($status !== null) {
            $meta[RequiredTicketStatus::META_KEY] = $status;
            $meta[RequiredTicketStatus::SEEN_META_KEY] = $ticket->status->value;
        }

        return TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => $actionType,
            'content_hash' => hash('sha256', $actionType.$ticket->id.($status ?? 'none')), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic staged body.', 'proposed_meta' => $meta,
        ]);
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

    /** @return array<string, array{0: string}> */
    public static function clientSendRuns(): array
    {
        return ['stage_email' => ['stage_email'], 'send_reply' => ['send_reply']];
    }

    #[DataProvider('clientSendRuns')]
    public function test_an_approved_send_applies_the_status_only_after_the_send_returned(string $actionType): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->heldRun($ticket, $actionType, 'pending_client');
        $seenAtSend = null;
        $this->sendsSucceed(function (Ticket $t) use (&$seenAtSend): void {
            $seenAtSend = Ticket::whereKey($t->id)->value('status');
        });

        $result = $this->approve($run);

        $this->assertSame('sent', $result->status, (string) $result->message);
        $this->assertSame(TicketStatus::InProgress, $seenAtSend, 'the status must not move before the send');
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
    }

    #[DataProvider('clientSendRuns')]
    public function test_an_approved_send_that_fails_keeps_the_note_and_leaves_the_status(string $actionType): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->heldRun($ticket, $actionType, 'pending_client');
        $this->sendsFail();

        $result = $this->approve($run);

        $this->assertSame('executed_with_fault', $result->status);
        // r3 part B (r2 diff:6): a throw from the send is not proof that nothing went.
        $this->assertStringContainsString('the send could not be confirmed; check the ticket before sending again', (string) $result->message);
        $this->assertStringNotContainsString('NOT sent', (string) $result->message);
        $this->assertStringContainsString('The status was NOT changed', (string) $result->message);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(1, TicketNote::where('ticket_id', $ticket->id)->where('ai_authored', true)->count(), 'the note stays, as today');
    }

    #[DataProvider('clientSendRuns')]
    public function test_an_approved_send_whose_status_write_fails_says_the_email_went(string $actionType): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $run = $this->heldRun($ticket, $actionType, 'pending_client');
        $this->sendsSucceed(fn () => $this->failStatusWritesFromNowOn());

        $result = $this->approve($run);

        $this->assertSame('executed_with_fault', $result->status);
        $this->assertStringContainsString('The email was sent. The status was NOT changed', (string) $result->message);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state, 'the send happened; the run is closed, not retried');
    }
}
