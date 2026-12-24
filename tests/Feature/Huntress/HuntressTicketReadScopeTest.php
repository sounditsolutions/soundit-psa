<?php

namespace Tests\Feature\Huntress;

use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Huntress ticket link reads and updates Huntress tickets only, and never with check output in the
 * description. Every call goes through the real route and its key check. Synthetic data only.
 */
class HuntressTicketReadScopeTest extends TestCase
{
    use RefreshDatabase;

    private const HUNTRESS = '/api/huntress/v4_6_release/apis/3.0/service/tickets';

    private const HELPDESK_BUTTON = '/api/tier2tickets/v4_6_release/apis/3.0/service/tickets';

    private const KEY = 'synthetic-huntress-key';

    private const BUTTON_KEY = 'synthetic-button-key';

    private const OUTPUT = 'Login svc_backup / Example-Pass-1';

    private const REPORT_URL = 'https://synthetic.huntress.io/org/900001/incident_reports/5001';

    private const INCIDENT = 'HIGH - Incident on PC-01 (Synthetic Tenant)';

    private const ANNOUNCEMENT = 'Introducing a synthetic dashboard';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        Queue::fake();
        $user = User::factory()->create();
        Setting::setValue('huntress_system_user_id', (string) $user->id);
        Setting::setValue('t2t_system_user_id', (string) $user->id);
        Setting::setEncrypted('huntress_cw_api_key', self::KEY);
        Setting::setEncrypted('t2t_api_key', self::BUTTON_KEY);
        $this->client = Client::factory()->create(['name' => 'Synthetic Tenant', 'is_active' => true]);
    }

    protected function assertPostConditions(): void
    {
        Http::assertNothingSent();
        parent::assertPostConditions();
    }

    // ── Which tickets answer ──

    /** @return array<string, array{TicketSource}> */
    public static function otherSources(): array
    {
        $cases = [];
        foreach (TicketSource::cases() as $source) {
            if ($source !== TicketSource::Huntress) {
                $cases[$source->value] = [$source];
            }
        }

        return $cases;
    }

    #[DataProvider('otherSources')]
    public function test_a_ticket_from_another_source_answers_like_a_missing_one(TicketSource $source): void
    {
        $ticket = $this->ticket(['source' => $source->value, 'description' => self::withOutput()]);

        $other = $this->huntress('GET', '/'.$ticket->id);
        $missing = $this->huntress('GET', '/'.$this->missingId());

        $missing->assertStatus(404)->assertExactJson(['code' => 'NotFound', 'message' => 'Ticket not found']);
        $this->assertSame($missing->getStatusCode(), $other->getStatusCode());
        $this->assertSame($missing->getContent(), $other->getContent());
    }

    public function test_a_ticket_from_another_source_is_read_and_logged_like_a_missing_one(): void
    {
        // An id that no other traced number equals, so it can be taken out of the trace.
        $ticket = $this->ticket(['id' => 700123, 'source' => TicketSource::Manual->value]);

        $other = $this->trace($ticket->id);
        $missing = $this->trace($this->missingId());

        $this->assertNotEmpty($missing['queries']);
        $this->assertNotEmpty($missing['logs']);
        $this->assertSame($missing, $other);
    }

    public function test_a_huntress_ticket_still_answers_with_its_description(): void
    {
        $ticket = $this->ticket(['description' => "Review the activity.\n".self::REPORT_URL]);

        $this->huntress('GET', '/'.$ticket->id)->assertOk()
            ->assertJsonPath('id', $ticket->id)
            ->assertJsonPath('summary', self::INCIDENT)
            ->assertJsonPath('company.id', $this->client->id)
            ->assertJsonPath('initialDescription', "Review the activity.\n".self::REPORT_URL);
    }

    public function test_a_huntress_ticket_without_a_description_still_answers(): void
    {
        $ticket = $this->ticket(['description' => null]);

        $this->huntress('GET', '/'.$ticket->id)->assertOk()->assertJsonPath('initialDescription', null);
    }

    public function test_no_key_is_refused(): void
    {
        $ticket = $this->ticket();

        $this->getJson(self::HUNTRESS.'/'.$ticket->id)->assertStatus(401);
        $this->postJson(self::HUNTRESS, $this->payload())->assertStatus(401);
        $this->patchJson(self::HUNTRESS.'/'.$ticket->id, ['status' => ['id' => 2]])->assertStatus(401);
        $this->assertSame(1, Ticket::count());
    }

    // ── What the description holds ──

    public function test_a_read_leaves_the_output_out(): void
    {
        $ticket = $this->ticket(['description' => self::withOutput()]);

        $this->assertOutputCut($this->huntress('GET', '/'.$ticket->id)->assertOk());
        $this->assertStored($ticket->id);
    }

    public function test_the_text_before_the_output_is_kept_when_the_html_has_the_label_too(): void
    {
        $ticket = $this->ticket([
            'description' => self::withOutput(),
            'description_html' => '<p>Backup login failed</p><p>Check Output:</p><pre>'.self::OUTPUT.'</pre>',
        ]);

        $this->assertOutputCut($this->huntress('GET', '/'.$ticket->id)->assertOk());
    }

    /** @return array<string, array{string}> */
    public static function createdTitles(): array
    {
        return ['incident' => [self::INCIDENT], 'vendor announcement' => [self::ANNOUNCEMENT]];
    }

    #[DataProvider('createdTitles')]
    public function test_a_create_leaves_the_output_out(string $title): void
    {
        // A record link would make the announcement an incident.
        $text = str_replace(self::REPORT_URL, 'no link', self::withOutput());

        $response = $this->huntress('POST', '', $this->payload($title, $text))->assertStatus(201);

        $this->assertOutputCut($response);
        $this->assertStored($response->json('id'), $text);
        $this->assertSame($title === self::ANNOUNCEMENT ? 'service_request' : 'incident', Ticket::sole()->type->value);
    }

    public function test_a_duplicate_found_by_a_link_inside_the_output_leaves_the_output_out(): void
    {
        $ticket = $this->ticket(['description' => self::withOutput(), 'subject' => 'Another title']);

        $response = $this->huntress('POST', '', $this->payload())->assertStatus(201);

        $this->assertSame($ticket->id, $response->json('id'));
        $this->assertSame(1, Ticket::count());
        $this->assertOutputCut($response);
        $this->assertStored($ticket->id);
    }

    public function test_two_creates_with_a_link_inside_the_output_make_one_ticket(): void
    {
        $first = $this->huntress('POST', '', $this->payload())->assertStatus(201);
        $second = $this->huntress('POST', '', $this->payload('LOW - another title'))->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, Ticket::count());
    }

    /** @return array<string, array{array}> */
    public static function updates(): array
    {
        return [
            'flat' => [['status' => ['id' => 2]]],
            'json patch' => [[['op' => 'replace', 'path' => 'status', 'value' => ['id' => '2', 'name' => 'In Progress']]]],
        ];
    }

    #[DataProvider('updates')]
    public function test_an_update_leaves_the_output_out(array $body): void
    {
        $ticket = $this->ticket(['description' => self::withOutput()]);

        $this->assertOutputCut($this->huntress('PATCH', '/'.$ticket->id, $body)->assertOk());
        $this->assertSame(TicketStatus::InProgress, $ticket->fresh()->status);
        $this->assertStored($ticket->id);
    }

    /** @return array<string, array{string}> */
    public static function answersForAStoredTicket(): array
    {
        return ['read' => ['read'], 'duplicate' => ['duplicate'], 'update' => ['update']];
    }

    #[DataProvider('answersForAStoredTicket')]
    public function test_the_description_is_null_when_only_the_html_has_the_label(string $answer): void
    {
        $text = 'Backup login failed '.self::OUTPUT.' '.self::REPORT_URL;
        $html = '<p>Backup login failed</p><p><b>Check</b> Output:</p><pre>'.self::OUTPUT.'</pre>';
        $ticket = $this->ticket(['description' => $text, 'description_html' => $html]);

        $response = match ($answer) {
            'read' => $this->huntress('GET', '/'.$ticket->id),
            'duplicate' => $this->huntress('POST', '', $this->payload()),
            'update' => $this->huntress('PATCH', '/'.$ticket->id, ['status' => ['id' => 2]]),
        };

        $response->assertSuccessful()->assertJsonPath('id', $ticket->id)->assertJsonPath('initialDescription', null);
        $this->assertStringNotContainsString('Example-Pass-1', $response->getContent());
        $this->assertStored($ticket->id, $text);
        $this->assertSame($html, $ticket->fresh()->description_html);
    }

    // ── The update path ──

    public function test_an_update_of_a_huntress_ticket_works(): void
    {
        $ticket = $this->ticket(['description' => 'Review the activity.']);

        $this->huntress('PATCH', '/'.$ticket->id, ['status' => ['id' => 5]])->assertOk()
            ->assertJsonPath('id', $ticket->id)
            ->assertJsonPath('status.id', 5)
            ->assertJsonPath('initialDescription', 'Review the activity.');
        $this->assertSame(TicketStatus::Resolved, $ticket->fresh()->status);
    }

    #[DataProvider('otherSources')]
    public function test_an_update_of_a_ticket_from_another_source_answers_like_a_missing_one(TicketSource $source): void
    {
        $ticket = $this->ticket(['source' => $source->value, 'description' => self::withOutput()]);
        $row = (array) DB::table('tickets')->where('id', $ticket->id)->sole();
        $this->travel(5)->minutes();

        foreach (self::updates() as [$body]) {
            $other = $this->huntress('PATCH', '/'.$ticket->id, $body);
            $missing = $this->huntress('PATCH', '/'.$this->missingId(), $body);

            $missing->assertStatus(404)->assertExactJson(['code' => 'NotFound', 'message' => 'Ticket not found']);
            $this->assertSame($missing->getStatusCode(), $other->getStatusCode());
            $this->assertSame($missing->getContent(), $other->getContent());
        }

        $this->assertSame($row, (array) DB::table('tickets')->where('id', $ticket->id)->sole());
        $this->assertSame(0, $ticket->notes()->count());
    }

    public function test_an_update_of_a_ticket_from_another_source_is_read_and_logged_like_a_missing_one(): void
    {
        $ticket = $this->ticket(['id' => 700123, 'source' => TicketSource::Manual->value]);

        $other = $this->trace($ticket->id, 'PATCH', ['status' => ['id' => 5]]);
        $missing = $this->trace($this->missingId(), 'PATCH', ['status' => ['id' => 5]]);

        $this->assertNotEmpty($missing['queries']);
        $this->assertNotEmpty($missing['logs']);
        $this->assertSame($missing, $other);
    }

    /** @return array<string, array{string, array}> */
    public static function readAndUpdate(): array
    {
        return ['read' => ['GET', []], 'update' => ['PATCH', ['status' => ['id' => 2]]]];
    }

    #[DataProvider('readAndUpdate')]
    public function test_a_deleted_huntress_ticket_answers_like_a_missing_one(string $method, array $body): void
    {
        $ticket = $this->ticket();
        $ticket->delete();
        $row = (array) DB::table('tickets')->where('id', $ticket->id)->sole();
        $this->travel(5)->minutes();

        $deleted = $this->huntress($method, '/'.$ticket->id, $body);
        $missing = $this->huntress($method, '/'.$this->missingId(), $body);

        $missing->assertStatus(404);
        $this->assertSame($missing->getStatusCode(), $deleted->getStatusCode());
        $this->assertSame($missing->getContent(), $deleted->getContent());
        $this->assertSame($row, (array) DB::table('tickets')->where('id', $ticket->id)->sole());
    }

    #[DataProvider('readAndUpdate')]
    public function test_a_ticket_from_another_source_is_never_loaded(string $method, array $body): void
    {
        $other = $this->ticket(['source' => TicketSource::Manual->value]);
        $own = $this->ticket();
        $loaded = [];
        Ticket::retrieved(function (Ticket $ticket) use (&$loaded) {
            $loaded[] = $ticket->id;
        });

        $this->huntress($method, '/'.$other->id, $body)->assertStatus(404);
        $this->assertSame([], $loaded);

        $this->huntress($method, '/'.$own->id, $body)->assertOk();
        $this->assertContains($own->id, $loaded);
    }

    // ── Which tickets count as a duplicate ──

    /** @return array<string, array{string, bool}> */
    public static function lookalikes(): array
    {
        return [
            'same report link, another source' => [self::REPORT_URL, false],
            'same report link, another client' => [self::REPORT_URL, true],
            'same title, another source' => ['Review the activity.', false],
            'same title, another client' => ['Review the activity.', true],
        ];
    }

    #[DataProvider('lookalikes')]
    public function test_a_create_never_answers_with_a_ticket_from_another_source_or_client(string $text, bool $otherClient): void
    {
        // The title as the link stores it, so a match on the title is possible.
        $created = $this->huntress('POST', '', $this->payload(text: $text))->assertStatus(201)->json('id');
        $ticket = Ticket::findOrFail($created);
        $again = $this->huntress('POST', '', $this->payload(text: $text))->assertStatus(201);
        $this->assertSame($ticket->id, $again->json('id'));

        $ticket->forceFill($otherClient
            ? ['client_id' => Client::factory()->create()->id]
            : ['source' => TicketSource::Manual->value])->save();

        $new = $this->huntress('POST', '', $this->payload(text: $text))->assertStatus(201);

        $this->assertNotSame($ticket->id, $new->json('id'));
        $this->assertSame(2, Ticket::count());
    }

    // ── The Helpdesk Button link ──

    public function test_the_helpdesk_button_answers_are_unchanged(): void
    {
        $ticket = $this->ticket(['source' => TicketSource::HelpdeskButton->value, 'description' => self::withOutput()]);
        $this->ticket(['description' => self::withOutput()]);

        $list = $this->button('GET')->assertOk();
        $this->assertSame(json_encode([$this->buttonTicket($ticket->fresh())]), $list->getContent());

        $update = $this->button('PATCH', '/'.$ticket->id, ['status' => ['id' => 2]])->assertOk();
        $this->assertSame(json_encode($this->buttonTicket($ticket->fresh(), 2, 'In Progress')), $update->getContent());

        $this->button('POST', '', $this->payload())->assertStatus(201)
            ->assertJsonPath('initialDescription', self::withOutput());
    }

    /** The Helpdesk Button ticket, written out in full. */
    private function buttonTicket(Ticket $ticket, int $statusId = 1, string $status = 'New'): array
    {
        $company = $this->client->id;

        return [
            'id' => $ticket->id,
            'summary' => self::INCIDENT,
            'recordType' => 'ServiceTicket',
            'board' => ['id' => 1, 'name' => 'Service Desk'],
            'status' => ['id' => $statusId, 'name' => $status],
            'priority' => ['id' => 3, 'name' => $ticket->priority->label()],
            'type' => ['id' => 1, 'name' => 'Incident'],
            'company' => [
                'id' => $company,
                'identifier' => 'Synthetic Tenant',
                'name' => 'Synthetic Tenant',
                '_info' => ['company_href' => url('/api/tier2tickets/v4_6_release/apis/3.0/company/companies/'.$company)],
            ],
            'contact' => null,
            'initialDescription' => self::withOutput(),
            'source' => ['id' => 1, 'name' => 'Helpdesk Button'],
            'dateEntered' => $ticket->created_at->toIso8601String(),
            '_info' => ['lastUpdated' => $ticket->updated_at->toIso8601String()],
        ];
    }

    // ── Helpers ──

    /** The report link is inside the output, so only the stored text can find a duplicate by it. */
    private static function withOutput(): string
    {
        return "Backup login failed\n\nCheck Output:\n".self::OUTPUT."\n".self::REPORT_URL;
    }

    private function ticket(array $attributes = []): Ticket
    {
        return Ticket::factory()->create($attributes + [
            'client_id' => $this->client->id, 'source' => TicketSource::Huntress->value, 'subject' => self::INCIDENT,
            'description' => 'Review the activity.', 'status' => TicketStatus::New->value, 'closed_at' => null,
        ]);
    }

    private function missingId(): int
    {
        return (int) Ticket::withTrashed()->max('id') + 1000;
    }

    private function payload(string $title = self::INCIDENT, ?string $text = null): array
    {
        return [
            'summary' => $title,
            'initialDescription' => $text ?? self::withOutput(),
            'company' => ['id' => $this->client->id],
        ];
    }

    private function huntress(string $method, string $path = '', array $body = []): TestResponse
    {
        return $this->callWithKey(self::HUNTRESS, self::KEY, $method, $path, $body);
    }

    private function button(string $method, string $path = '', array $body = []): TestResponse
    {
        return $this->callWithKey(self::HELPDESK_BUTTON, self::BUTTON_KEY, $method, $path, $body);
    }

    private function callWithKey(string $base, string $key, string $method, string $path, array $body): TestResponse
    {
        return $this->json($method, $base.$path, $body, [
            'Authorization' => 'Basic '.base64_encode('SoundPSA+synthetic:'.$key),
        ]);
    }

    /** The queries and log lines of one call, with the asked id taken out. */
    private function trace(int $id, string $method = 'GET', array $body = []): array
    {
        $trace = ['queries' => [], 'logs' => []];
        $on = true;
        $strip = fn (mixed $value): string => preg_replace('/\b'.$id.'\b/', 'ID', json_encode($value, JSON_UNESCAPED_SLASHES));
        DB::listen(function ($query) use (&$trace, &$on, $strip) {
            if ($on && preg_match('/tickets|clients|people/', $query->sql) === 1) {
                $trace['queries'][] = $strip([$query->sql, $query->bindings]);
            }
        });
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$trace, &$on, $strip) {
            if ($on) {
                $trace['logs'][] = $strip([$log->level, $log->message, $log->context]);
            }
        });
        $this->huntress($method, '/'.$id, $body);
        $on = false;

        return $trace;
    }

    private function assertOutputCut(TestResponse $response): void
    {
        $this->assertSame('Backup login failed', $response->json('initialDescription'));
        $this->assertStringNotContainsString('Example-Pass-1', $response->getContent());
    }

    private function assertStored(int $id, ?string $text = null): void
    {
        $this->assertSame($text ?? self::withOutput(), Ticket::findOrFail($id)->description);
    }
}
