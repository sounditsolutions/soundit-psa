<?php

namespace Tests\Feature\Mcp;

use App\Enums\NoteType;
use App\Enums\TicketStatus;
use App\Jobs\SendPortalNotification;
use App\Models\TicketNote;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\RequiredTicketStatusFixtures;
use Tests\TestCase;

/**
 * Card lA3Go3Sb: notes-only verbs write the note (or field edit, or new ticket) and the
 * status in ONE transaction; client sends apply the status only after the send returns
 * success. Synthetic data only.
 */
class RequiredTicketStatusWriteTest extends TestCase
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

    /** Throw on the status_change note insert: the write before it must roll back too. */
    private bool $statusWriteFailed = false;

    private function failTheStatusWrite(): void
    {
        DB::beforeExecuting(function (string $sql, array $bindings): void {
            if (str_starts_with($sql, 'insert') && str_contains($sql, 'ticket_notes') && in_array(NoteType::StatusChange->value, $bindings, true)) {
                $this->statusWriteFailed = true;
                throw new \RuntimeException('Synthetic failure after the note');
            }
        });
    }

    /** Positive control: the call reached the status write (so the write before it ran). */
    private function assertTheStatusWriteWasReached(): void
    {
        $this->assertTrue($this->statusWriteFailed, 'the synthetic failure must fire, or this test proves nothing');
    }

    /** @return array<string, array{0: string}> */
    public static function notesOnlyVerbs(): array
    {
        return [
            'add_ticket_note' => ['add_ticket_note'],
            'write_public_note' => ['write_public_note'],
            'update_ticket' => ['update_ticket'],
        ];
    }

    #[DataProvider('notesOnlyVerbs')]
    public function test_notes_only_verbs_commit_the_write_and_the_status_together(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_client']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame(TicketStatus::PendingClient, $ticket->fresh()->status);
        $this->assertSame(1, TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->count());
        if ($verb === 'update_ticket') {
            $this->assertSame('Synthetic new subject', $ticket->fresh()->subject);
        } else {
            $this->assertSame(1, TicketNote::where('ticket_id', $ticket->id)->where('note_type', '!=', NoteType::StatusChange->value)->count());
        }
    }

    #[DataProvider('notesOnlyVerbs')]
    public function test_a_failure_after_the_note_persists_neither_the_note_nor_the_status(string $verb): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $before = $this->rowCounts();
        $this->failTheStatusWrite();

        try {
            $this->callTool($verb, $this->argsFor($verb, $ticket) + ['status' => 'pending_client']);
        } catch (\Throwable) {
            // The transport may surface the synthetic failure; what persisted is the question.
        }

        $this->assertTheStatusWriteWasReached();
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertSame('Synthetic printer offline', $ticket->fresh()->subject, 'the field edit rolled back');
        $this->assertSame($before['ticket_notes'], TicketNote::withTrashed()->count(), 'the note rolled back with the status');
        $this->assertSame($before['technician_action_logs'], \App\Models\TechnicianActionLog::count(), 'the audit row rolled back');
    }

    /** @return array<string, array{0: string}> */
    public static function creatingVerbs(): array
    {
        return [
            'create_ticket' => ['create_ticket'],
            'create_ticket_from_email' => ['create_ticket_from_email'],
            'create_ticket_from_call' => ['create_ticket_from_call'],
        ];
    }

    #[DataProvider('creatingVerbs')]
    public function test_a_created_ticket_is_born_new_and_moves_inside_the_creation(string $verb): void
    {
        $result = $this->toolResult($this->callTool($verb, $this->argsFor($verb, null) + ['status' => 'in_progress']));

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $ticket = \App\Models\Ticket::findOrFail($result['ticket_id']);
        $this->assertSame(TicketStatus::InProgress, $ticket->status);
        $move = TicketNote::where('ticket_id', $ticket->id)->where('note_type', NoteType::StatusChange->value)->sole();
        $this->assertSame(TicketStatus::New, $move->status_from);
        $this->assertSame(TicketStatus::InProgress, $move->status_to);
    }

    #[DataProvider('creatingVerbs')]
    public function test_a_failed_status_write_on_create_leaves_no_ticket(string $verb): void
    {
        $args = $this->argsFor($verb, null) + ['status' => 'pending_client'];
        $before = $this->rowCounts();
        $this->failTheStatusWrite();

        try {
            $this->callTool($verb, $args);
        } catch (\Throwable) {
        }

        $this->assertTheStatusWriteWasReached();
        $this->assertSame($before['tickets'], \App\Models\Ticket::withTrashed()->count(), 'no ticket survives a failed status write');
        $this->assertSame($before['technician_action_logs'], \App\Models\TechnicianActionLog::count());
    }

    public function test_the_web_assistant_add_ticket_note_is_atomic_too(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $executor = new AssistantToolExecutor(clientId: $this->client->id, userId: $this->actor->id);
        $this->failTheStatusWrite();

        $result = $executor->execute('add_ticket_note', ['ticket_id' => $ticket->id, 'body' => 'Synthetic.', 'status' => 'pending_third_party']);

        $this->assertTheStatusWriteWasReached();
        $this->assertArrayHasKey('error', $result);
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->count());
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
    }

    public function test_the_web_assistant_refuses_a_missing_status_before_any_write(): void
    {
        $ticket = $this->ticketIn(TicketStatus::InProgress);
        $executor = new AssistantToolExecutor(clientId: $this->client->id, userId: $this->actor->id);
        $before = $this->rowCounts();

        $note = $executor->execute('add_ticket_note', ['ticket_id' => $ticket->id, 'body' => 'Synthetic.']);
        $create = $executor->execute('create_ticket', ['subject' => 'Synthetic', 'description' => 'Synthetic']);

        $this->assertSame('status_required', $note['error_code'] ?? null);
        $this->assertSame('status_required', $create['error_code'] ?? null);
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_a_rolled_back_status_sends_no_notice(): void
    {
        Bus::fake([SendPortalNotification::class]);
        $ticket = $this->ticketIn(TicketStatus::InProgress);

        try {
            DB::transaction(function () use ($ticket): void {
                app(TicketService::class)->applyStatusWithinTransaction($ticket, TicketStatus::PendingClient, $this->actor->id);
                throw new \RuntimeException('Synthetic rollback');
            });
        } catch (\RuntimeException) {
        }

        Bus::assertNotDispatched(SendPortalNotification::class);
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
    }

    public function test_the_status_is_rechecked_against_the_locked_row_not_the_callers_copy(): void
    {
        // The caller checked the move against its copy (in_progress); another request moved
        // the ticket to pending_third_party before this transaction. pending_client is not
        // allowed from there, so the write must be refused and roll back.
        $stale = $this->ticketIn(TicketStatus::InProgress);
        \App\Models\Ticket::whereKey($stale->id)->update(['status' => TicketStatus::PendingThirdParty->value]);
        $notesBefore = TicketNote::withTrashed()->count();

        try {
            DB::transaction(function () use ($stale): void {
                TicketNote::create(['ticket_id' => $stale->id, 'body' => 'Synthetic.', 'note_type' => NoteType::Note, 'is_private' => true, 'noted_at' => now()]);
                app(TicketService::class)->applyStatusWithinTransaction($stale, TicketStatus::PendingClient, $this->actor->id, verb: 'add_ticket_note');
            });
            $this->fail('a move not allowed from the row\'s current status must be refused');
        } catch (\App\Support\TicketStatusMoveRefused $e) {
            $this->assertStringContainsString('the ticket is pending_third_party', $e->getMessage());
        }

        $this->assertSame(TicketStatus::PendingThirdParty, $stale->fresh()->status);
        $this->assertSame($notesBefore, TicketNote::withTrashed()->count(), 'the note rolled back');
    }
}
