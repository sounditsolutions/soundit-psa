<?php

namespace Tests\Feature\T2T;

use App\Enums\TicketPriority;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Jobs\SendTicketNotification;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The Helpdesk Button link's note route and update route write only to a ticket whose own
 * source is the Helpdesk Button. For any other ticket they answer as they do for a number
 * that does not exist, and write nothing.
 */
class HelpdeskButtonTicketScopeTest extends TestCase
{
    use RefreshDatabase;

    private const TICKETS = '/api/tier2tickets/v4_6_release/apis/3.0/service/tickets/';

    private const UNKNOWN = 987654;

    private const REFUSAL = '[T2T] Ticket is not from the Helpdesk Button; answered as not found';

    /** @var list<array{string, string, array<mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Setting::setEncrypted('t2t_api_key', $this->key());
        Log::listen(function ($line) {
            $this->log[] = [$line->level, $line->message, $line->context];
        });
    }

    private function key(): string
    {
        return 'synthetic'.'-button-'.'key';
    }

    private function systemUser(): User
    {
        // Notes by the triage user tell nobody, so it must not be the link's own user.
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
        $user = User::factory()->create();
        Setting::setValue('t2t_system_user_id', (string) $user->id);

        return $user;
    }

    private function ticket(TicketSource $source): Ticket
    {
        // An assignee, so that an accepted note has someone to tell. An open status, because the factory makes closed tickets.
        return Ticket::factory()->create([
            'source' => $source->value,
            'status' => TicketStatus::InProgress->value,
            'closed_at' => null,
            'assignee_id' => User::factory()->create()->id,
        ]);
    }

    private function send(string $method, string $path, array $data): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Basic '.base64_encode('Example+public:'.$this->key())])
            ->json($method, self::TICKETS.$path, $data);
    }

    /** Every table's rows, without the ones a request may touch by itself. */
    private function database(): array
    {
        $rows = [];
        foreach (DB::connection()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, ['cache', 'cache_locks', 'sessions', 'sqlite_sequence'], true)) {
                $rows[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
            }
        }

        return $rows;
    }

    /** Every header; only the values that change with each request are left out. */
    private function headers(TestResponse $answer): array
    {
        $headers = $answer->headers->all();
        foreach (['date', 'x-ratelimit-remaining'] as $name) {
            if (isset($headers[$name])) {
                $headers[$name] = 'changes';
            }
        }
        ksort($headers);

        return $headers;
    }

    /** The log lines of the last call, with the ticket number masked where the request's own path is logged. */
    private function logLines(int $id): array
    {
        $mask = fn (string $text) => preg_replace('#(/service/tickets/)'.$id.'(?!\d)#', '$1{id}', $text);

        return array_map(function ($line) use ($mask) {
            [$level, $message, $context] = $line;
            if (isset($context['url'])) {
                $context['url'] = $mask($context['url']);
            }

            return [$level, $mask($message), $context];
        }, $this->log);
    }

    private function assertAnsweredAsUnknown(string $method, int $id, string $suffix, array $data, bool $refused = true): void
    {
        $this->log = [];
        $unknown = $this->send($method, self::UNKNOWN.$suffix, $data);
        $unknownLines = $this->logLines(self::UNKNOWN);
        $this->assertNotEmpty($unknownLines);
        $unknown->assertStatus(404)->assertExactJson(['code' => 'NotFound', 'message' => 'Ticket not found']);

        Notification::fake();
        Queue::fake();
        Event::fake([MessageSending::class]);
        $before = $this->database();
        $this->travel(5)->minutes();

        $this->log = [];
        $answer = $this->send($method, $id.$suffix, $data);

        // The same log lines as for an unknown number, then the refusal's own line if $refused is true, and nothing else.
        $refusal = $refused ? [['info', self::REFUSAL, ['ticket_id' => $id]]] : [];
        $this->assertSame([...$unknownLines, ...$refusal], $this->logLines($id));
        $this->assertSame($unknown->getStatusCode(), $answer->getStatusCode());
        $this->assertSame($unknown->getContent(), $answer->getContent());
        $this->assertSame($this->headers($unknown), $this->headers($answer));
        $this->assertSame($before, $this->database());
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Event::assertNotDispatched(MessageSending::class);
        Http::assertNothingSent();
    }

    /** @return array<string, array{TicketSource}> */
    public static function otherSources(): array
    {
        $cases = [];
        foreach (TicketSource::cases() as $source) {
            if ($source !== TicketSource::HelpdeskButton) {
                $cases[$source->value] = [$source];
            }
        }

        return $cases;
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function notes(): array
    {
        return [
            'private' => [['text' => 'Synthetic note', 'internalAnalysisFlag' => true]],
            'client-visible' => [['text' => 'Synthetic note', 'internalAnalysisFlag' => false]],
            'no flag' => [['text' => 'Synthetic note']],
            'the other text field' => [['noteText' => 'Synthetic note', 'internalAnalysisFlag' => false]],
            'empty text' => [['text' => '']],
            'no text' => [[]],
        ];
    }

    /** @return array<string, array{array<mixed>}> */
    public static function updates(): array
    {
        return [
            'status' => [['status' => ['id' => 5]]],
            'priority' => [['priority' => ['id' => 1]]],
            'patch list' => [[['op' => 'replace', 'path' => 'status/id', 'value' => 5], ['op' => 'replace', 'path' => 'priority/id', 'value' => 1]]],
            'nothing' => [[]],
        ];
    }

    #[DataProvider('otherSources')]
    public function test_a_ticket_from_any_other_source_gets_no_note_and_no_update(TicketSource $source): void
    {
        $this->systemUser();
        $ticket = $this->ticket($source);

        $this->assertAnsweredAsUnknown('POST', $ticket->id, '/notes', ['text' => 'Synthetic note', 'internalAnalysisFlag' => false]);
        $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['status' => ['id' => 5]]);
    }

    #[DataProvider('notes')]
    public function test_a_note_on_a_staff_ticket_is_answered_as_an_unknown_number(array $note): void
    {
        $this->systemUser();

        $this->assertAnsweredAsUnknown('POST', $this->ticket(TicketSource::Manual)->id, '/notes', $note);
    }

    #[DataProvider('updates')]
    public function test_an_update_of_a_staff_ticket_is_answered_as_an_unknown_number(array $update): void
    {
        $this->systemUser();

        $this->assertAnsweredAsUnknown('PATCH', $this->ticket(TicketSource::Manual)->id, '', $update);
    }

    #[DataProvider('notes')]
    public function test_a_staff_ticket_stays_unknown_when_there_is_no_system_user(array $note): void
    {
        $ticket = $this->ticket(TicketSource::Manual);
        $ticket->forceFill(['assignee_id' => null])->save();
        User::query()->forceDelete();
        $this->assertSame(0, User::count());

        $this->assertAnsweredAsUnknown('POST', $ticket->id, '/notes', $note);
        $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['status' => ['id' => 5]]);
    }

    public function test_a_staff_ticket_stays_unknown_when_it_is_merged_with_a_helpdesk_button_ticket(): void
    {
        $user = $this->systemUser();
        $into = $this->ticket(TicketSource::Manual);
        $button = $this->ticket(TicketSource::HelpdeskButton);
        $into->forceFill(['client_id' => $button->client_id])->save();
        app(TicketService::class)->mergeTickets($button, $into, $user->id);
        $this->assertSame($button->id, $into->fresh()->parent_ticket_id);

        $holds = $this->ticket(TicketSource::Manual);
        $child = $this->ticket(TicketSource::HelpdeskButton);
        $holds->forceFill(['client_id' => $child->client_id])->save();
        app(TicketService::class)->mergeTickets($holds, $child, $user->id);
        $this->assertSame($holds->id, $child->fresh()->parent_ticket_id);

        foreach ([$into, $holds] as $ticket) {
            $this->assertAnsweredAsUnknown('POST', $ticket->id, '/notes', ['text' => 'Synthetic note', 'internalAnalysisFlag' => false]);
            $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['status' => ['id' => 5]]);
            $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['priority' => ['id' => 1]]);
        }
    }

    public function test_a_deleted_helpdesk_button_ticket_is_answered_as_an_unknown_number(): void
    {
        $this->systemUser();
        $ticket = $this->ticket(TicketSource::HelpdeskButton);
        $ticket->delete();

        $this->assertAnsweredAsUnknown('POST', $ticket->id, '/notes', ['text' => 'Synthetic note'], refused: false);
        $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['priority' => ['id' => 1]], refused: false);
    }

    /** @return array<string, array{array<string, null>}> */
    public static function missingPeople(): array
    {
        return [
            'no client' => [['client_id' => null]],
            'no contact' => [['contact_id' => null]],
            'no client and no contact' => [['client_id' => null, 'contact_id' => null]],
        ];
    }

    #[DataProvider('missingPeople')]
    public function test_a_staff_ticket_without_a_client_or_a_contact_is_answered_as_an_unknown_number(array $missing): void
    {
        $this->systemUser();
        $ticket = $this->ticket(TicketSource::Manual);
        $ticket->forceFill(['contact_id' => Person::create(['client_id' => $ticket->client_id, 'first_name' => 'Synthetic', 'last_name' => 'Contact', 'is_active' => true])->id])->save();
        $this->assertNotNull($ticket->fresh()->client_id);
        $ticket->forceFill($missing)->save();
        $this->assertSame($missing, array_intersect_key($ticket->fresh()->getAttributes(), $missing));

        $this->assertAnsweredAsUnknown('POST', $ticket->id, '/notes', ['text' => 'Synthetic note', 'internalAnalysisFlag' => false]);
        $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['status' => ['id' => 5]]);
        $this->assertAnsweredAsUnknown('PATCH', $ticket->id, '', ['priority' => ['id' => 1]]);
    }

    /** @return array<string, array{bool, bool}> */
    public static function ownTickets(): array
    {
        return [
            'private note' => [true, false],
            'client-visible note' => [false, false],
            'private note, merged ticket' => [true, true],
            'client-visible note, merged ticket' => [false, true],
        ];
    }

    #[DataProvider('ownTickets')]
    public function test_a_helpdesk_button_ticket_still_takes_a_note_and_an_update(bool $private, bool $merged): void
    {
        $user = $this->systemUser();
        $ticket = $this->ticket(TicketSource::HelpdeskButton);
        if ($merged) {
            $primary = $this->ticket(TicketSource::Manual);
            $primary->forceFill(['client_id' => $ticket->client_id])->save();
            app(TicketService::class)->mergeTickets($primary, $ticket, $user->id);
            $this->assertSame([TicketStatus::Closed, $primary->id], [$ticket->fresh()->status, $ticket->fresh()->parent_ticket_id]);
        }

        $others = $this->rowsOfOtherTickets($ticket->id);
        $this->assertCount($merged ? 1 : 0, $others['tickets']);
        $this->travel(5)->minutes();

        Queue::fake();
        $this->send('POST', $ticket->id.'/notes', ['text' => 'Synthetic note', 'internalAnalysisFlag' => $private])
            ->assertCreated()
            ->assertJson(['ticketId' => $ticket->id, 'text' => 'Synthetic note', 'internalAnalysisFlag' => $private]);

        $note = TicketNote::where('ticket_id', $ticket->id)->where('body', 'Synthetic note')->sole();
        $this->assertSame([$private, $user->id], [$note->is_private, $note->author_id]);
        // The control for the refusals above: an accepted note does queue a message to the assignee.
        Queue::assertPushed(SendTicketNotification::class, 1);
        Queue::assertPushed(fn (SendTicketNotification $job) => (new ReflectionProperty($job, 'recipientUserId'))->getValue($job) === $ticket->assignee_id);

        $this->send('PATCH', (string) $ticket->id, ['priority' => ['id' => 1]])->assertOk()->assertJson(['id' => $ticket->id]);
        $this->assertSame(TicketPriority::P1, $ticket->fresh()->priority);
        // Neither call changes the ticket that a merged one went into. The queue is faked, so queued jobs do not run here.
        $this->assertSame($others, $this->rowsOfOtherTickets($ticket->id));
    }

    /** The other tickets, and the rows of every other table whose ticket_id is another ticket's. */
    private function rowsOfOtherTickets(int $id): array
    {
        $rows = [];
        foreach ($this->database() as $table => $all) {
            $key = $table === 'tickets' ? 'id' : 'ticket_id';
            $rows[$table] = array_values(array_filter($all, fn ($row) => isset($row[$key]) && (int) $row[$key] !== $id));
        }

        return $rows;
    }

    public function test_a_helpdesk_button_ticket_keeps_its_other_refusals(): void
    {
        $ticket = $this->ticket(TicketSource::HelpdeskButton);
        $this->systemUser();
        $this->send('POST', $ticket->id.'/notes', ['text' => ''])
            ->assertStatus(400)->assertExactJson(['code' => 'InvalidArgument', 'message' => 'Note text required']);

        $ticket->forceFill(['status' => TicketStatus::Closed->value])->save();
        $this->send('PATCH', (string) $ticket->id, ['status' => ['id' => 5]])
            ->assertStatus(400)->assertJson(['code' => 'InvalidArgument']);
        $this->assertSame(TicketStatus::Closed, $ticket->fresh()->status);

        $ticket->forceFill(['assignee_id' => null])->save();
        User::query()->forceDelete();
        Setting::setValue('t2t_system_user_id', '');
        $this->send('POST', $ticket->id.'/notes', ['text' => 'Synthetic note'])
            ->assertStatus(500)->assertExactJson(['code' => 'ServerError', 'message' => 'System user not configured']);
    }

    public function test_the_routes_still_ask_for_the_key(): void
    {
        $ticket = $this->ticket(TicketSource::HelpdeskButton);

        $this->postJson(self::TICKETS.$ticket->id.'/notes', ['text' => 'Synthetic note'])->assertUnauthorized();
        $this->patchJson(self::TICKETS.$ticket->id, ['priority' => ['id' => 1]])->assertUnauthorized();
        $this->assertSame(0, TicketNote::where('ticket_id', $ticket->id)->count());
    }
}
