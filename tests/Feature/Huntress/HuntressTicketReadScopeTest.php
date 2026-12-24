<?php

namespace Tests\Feature\Huntress;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Alert;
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

    /** @return array<string, array{string}> */
    public static function wrongKeys(): array
    {
        return [
            'another text' => ['some-other-key'],
            'the key cut short' => [substr(self::KEY, 0, -1)],
            'the key with one more character' => [self::KEY.'x'],
            'the key in capitals' => [strtoupper(self::KEY)],
            'the key of the Helpdesk Button link' => [self::BUTTON_KEY],
            'empty' => [''],
        ];
    }

    #[DataProvider('wrongKeys')]
    public function test_a_wrong_key_is_refused_and_no_ticket_is_read_or_written(string $key): void
    {
        $ticket = $this->ticket();
        $this->ticket(['subject' => 'Another title']);
        $rows = $this->rows();
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            $queries += preg_match('/tickets|ticket_notes|alerts|clients|people/', $query->sql);
        });
        $this->travel(5)->minutes();

        foreach ([['GET', '/'.$ticket->id, []], ['POST', '', $this->payload()], ['PATCH', '/'.$ticket->id, ['status' => ['id' => 5]]]] as [$method, $path, $body]) {
            $this->callWithKey(self::HUNTRESS, $key, $method, $path, $body)->assertStatus(401)
                ->assertExactJson(['code' => 'Unauthorized', 'message' => 'Invalid API key']);
        }

        $this->assertSame(0, $queries);
        $this->assertSame($rows, $this->rows());

        // The right key does reach the ticket, so the count above can rise.
        $this->huntress('GET', '/'.$ticket->id)->assertOk();
        $this->assertGreaterThan(0, $queries);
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

    /** @return array<string, array{string, string, array}> */
    public static function tiesToHuntress(): array
    {
        $cases = [];
        foreach (['a linked Huntress alert', 'an outside reference', 'a Huntress child ticket', 'the Huntress system user as its maker'] as $tie) {
            foreach (self::readAndUpdate() as $name => [$method, $body]) {
                $cases[$name.', '.$tie] = [$tie, $method, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('tiesToHuntress')]
    public function test_a_manual_ticket_tied_to_huntress_answers_like_a_missing_one(string $tie, string $method, array $body): void
    {
        $this->ticket();
        $ticket = $this->ticket(['source' => TicketSource::Manual->value]);
        match ($tie) {
            'a linked Huntress alert' => Alert::create([
                'client_id' => $this->client->id, 'ticket_id' => $ticket->id, 'source' => AlertSource::Huntress,
                'source_alert_id' => self::REPORT_URL, 'severity' => AlertSeverity::Critical, 'status' => AlertStatus::Ticketed,
                'title' => self::INCIDENT, 'fired_at' => now(),
            ]),
            'an outside reference' => $ticket->update(['source_ref' => 'synthetic-reference']),
            'a Huntress child ticket' => $this->ticket(['parent_ticket_id' => $ticket->id]),
            'the Huntress system user as its maker' => $ticket->update([
                'created_by' => (int) Setting::getValue('huntress_system_user_id'),
            ]),
        };

        $this->assertAnswersLikeAMissingOne($ticket->id, $method, $body);
    }

    /** @return array<string, array{string, string, array}> */
    public static function oddSources(): array
    {
        $cases = [];
        foreach (['empty' => '', 'capitals' => 'HUNTRESS', 'a space in front' => ' huntress', 'more text after it' => 'huntress_old'] as $odd => $source) {
            foreach (self::readAndUpdate() as $name => [$method, $body]) {
                $cases[$name.', '.$odd] = [$source, $method, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('oddSources')]
    public function test_a_ticket_with_an_oddly_spelt_source_answers_like_a_missing_one(string $source, string $method, array $body): void
    {
        if ($source === 'HUNTRESS' && DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Without SQLite, a plain comparison may treat capitals as the same source.');
        }
        $this->ticket();
        $ticket = $this->ticket();
        // No enum case has this value, so it cannot be written through the model.
        DB::table('tickets')->where('id', $ticket->id)->update(['source' => $source]);

        $this->assertAnswersLikeAMissingOne($ticket->id, $method, $body);
    }

    /** @return array<string, array{TicketSource, bool, string, array}> */
    public static function refusedTickets(): array
    {
        $tickets = ['deleted huntress' => [TicketSource::Huntress, true], 'deleted alert' => [TicketSource::Alert, true]];
        foreach (self::otherSources() as $name => [$source]) {
            $tickets['live '.$name] = [$source, false];
        }
        $cases = [];
        foreach ($tickets as $ticket => [$source, $deleted]) {
            foreach (self::readAndUpdate() as $name => [$method, $body]) {
                $cases[$name.', '.$ticket] = [$source, $deleted, $method, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('refusedTickets')]
    public function test_a_refused_ticket_gives_the_same_headers_and_log_lines_as_a_missing_number(TicketSource $source, bool $deleted, string $method, array $body): void
    {
        // An id that no other logged number equals, so it can be taken out of the log lines.
        $ticket = $this->ticket(['id' => 700123, 'source' => $source->value]);
        if ($deleted) {
            $ticket->delete();
        }
        $rows = $this->rows();
        $this->travel(5)->minutes();

        $missing = $this->headersAndLogs($this->missingId(), $method, $body);
        $refused = $this->headersAndLogs($ticket->id, $method, $body);
        $alsoMissing = $this->headersAndLogs($this->missingId() + 1, $method, $body);

        // The date, and any header that differs between two missing numbers (a request id would), is compared by name only.
        foreach ($missing['headers'] as $name => $value) {
            if ($name === 'date' || $value !== ($alsoMissing['headers'][$name] ?? null)) {
                $missing['headers'][$name] = 'differs';
                if (isset($refused['headers'][$name])) {
                    $refused['headers'][$name] = 'differs';
                }
            }
        }

        $this->assertArrayHasKey('content-type', $missing['headers']);
        $this->assertStringContainsString($method.' /service/tickets/ID', implode("\n", $missing['logs']));
        $this->assertSame($missing['headers'], $refused['headers']);
        $this->assertSame($missing['logs'], $refused['logs']);
        $this->assertSame($rows, $this->rows());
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

    /** @return array<string, array{string}> */
    public static function waysToMatch(): array
    {
        return ['by report link' => ['link'], 'by title' => ['title']];
    }

    #[DataProvider('waysToMatch')]
    public function test_a_create_does_not_match_a_deleted_huntress_ticket(string $way): void
    {
        $others = [$this->lookalike($way), $this->lookalike($way)];
        foreach ($others as $other) {
            $other->delete();
        }

        $this->assertCreateMakesItsOwnTicket($way, $others);
    }

    /** @return array<string, array{TicketSource, string}> */
    public static function otherSourcesByWay(): array
    {
        $cases = [];
        foreach (self::otherSources() as $name => [$source]) {
            foreach (self::waysToMatch() as $how => [$way]) {
                $cases[$name.', '.$how] = [$source, $way];
            }
        }

        return $cases;
    }

    #[DataProvider('otherSourcesByWay')]
    public function test_a_create_does_not_match_a_new_resolved_or_closed_ticket_from_another_source(TicketSource $source, string $way): void
    {
        $others = array_map(
            fn (TicketStatus $status) => $this->lookalike($way, ['source' => $source->value, 'status' => $status->value]),
            [TicketStatus::New, TicketStatus::Resolved, TicketStatus::Closed],
        );

        $this->assertCreateMakesItsOwnTicket($way, $others);
    }

    #[DataProvider('waysToMatch')]
    public function test_a_create_does_not_match_a_ticket_of_the_client_in_the_call_when_the_link_names_another(string $way): void
    {
        $this->client->forceFill(['huntress_organization_id' => 900001])->save();
        $inTheCall = Client::factory()->create(['is_active' => true]);
        $others = [$this->lookalike($way, ['client_id' => $inTheCall->id])];

        $this->assertCreateMakesItsOwnTicket($way, $others, $inTheCall);
    }

    #[DataProvider('waysToMatch')]
    public function test_a_duplicate_with_a_parent_answers_with_itself_and_not_the_parent(string $way): void
    {
        $parent = $this->ticket(['source' => TicketSource::Manual->value, 'subject' => 'The parent']);
        $this->ticket(['subject' => 'Another title']);
        $ticket = $this->lookalike($way, ['parent_ticket_id' => $parent->id]);
        $rows = $this->rows();
        $this->travel(5)->minutes();

        $this->createBy($way)->assertStatus(201)
            ->assertJsonPath('id', $ticket->id)
            ->assertJsonPath('summary', $ticket->subject);

        $this->assertSame($rows, $this->rows());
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

    /** A ticket that createBy() would match if its source, client and deleted mark allowed it. */
    private function lookalike(string $way, array $attributes = []): Ticket
    {
        return $this->ticket($attributes + ($way === 'link'
            ? ['subject' => 'An earlier title', 'description' => 'See '.self::REPORT_URL]
            : ['subject' => self::INCIDENT, 'description' => 'Review the activity.']));
    }

    /** By link: another title. By title: a link to the same Huntress organization, but to no report. */
    private function createBy(string $way, ?Client $inTheCall = null): TestResponse
    {
        $body = $way === 'link'
            ? $this->payload('LOW - another title', 'Now see '.self::REPORT_URL)
            : $this->payload(self::INCIDENT, 'https://synthetic.huntress.io/org/900001/dashboard');

        return $this->huntress('POST', '', ['company' => ['id' => ($inTheCall ?? $this->client)->id]] + $body);
    }

    /** @param array<int, Ticket> $others tickets the create must neither answer with nor change */
    private function assertCreateMakesItsOwnTicket(string $way, array $others, ?Client $inTheCall = null): void
    {
        $this->ticket(['subject' => 'A Huntress ticket with another title and no link']);
        $rows = $this->rows();
        $last = (int) Ticket::withTrashed()->max('id');
        $this->travel(5)->minutes();

        $response = $this->createBy($way, $inTheCall)->assertStatus(201);

        $this->assertNotContains($response->json('id'), array_map(fn (Ticket $ticket) => $ticket->id, $others));
        $new = Ticket::withTrashed()->where('id', '>', $last)->sole();
        $response->assertJsonPath('id', $new->id)->assertJsonPath('company.id', $this->client->id);
        $this->assertSame([TicketSource::Huntress, $this->client->id], [$new->source, $new->client_id]);
        $this->assertSame($rows, $this->rows($last));

        // The same call again finds the new ticket, so this call can match.
        $this->createBy($way, $inTheCall)->assertStatus(201)->assertJsonPath('id', $new->id);
        $this->assertSame($rows, $this->rows($last));
        $this->assertSame(1, Ticket::withTrashed()->where('id', '>', $last)->count());
    }

    private function assertAnswersLikeAMissingOne(int $id, string $method, array $body): void
    {
        $rows = $this->rows();
        $this->travel(5)->minutes();

        $other = $this->huntress($method, '/'.$id, $body);
        $missing = $this->huntress($method, '/'.$this->missingId(), $body);

        $missing->assertStatus(404)->assertExactJson(['code' => 'NotFound', 'message' => 'Ticket not found']);
        $this->assertSame($missing->getStatusCode(), $other->getStatusCode());
        $this->assertSame($missing->getContent(), $other->getContent());
        $this->assertSame($rows, $this->rows());
    }

    /** The stored tickets, with their notes and alerts; with $last, only tickets up to that id. */
    private function rows(int $last = PHP_INT_MAX): array
    {
        return [
            'tickets' => DB::table('tickets')->where('id', '<=', $last)->orderBy('id')->get()->toJson(),
            'notes' => DB::table('ticket_notes')->where('ticket_id', '<=', $last)->orderBy('id')->get()->toJson(),
            'alerts' => DB::table('alerts')->where('ticket_id', '<=', $last)->orderBy('id')->get()->toJson(),
        ];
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

    /** The headers and log lines of one refused call, with the asked id taken out. */
    private function headersAndLogs(int $id, string $method, array $body): array
    {
        $logs = $this->trace($id, $method, $body, $response)['logs'];
        $response->assertStatus(404);

        return [
            'headers' => array_map(fn (array $values) => preg_replace('/\b'.$id.'\b/', 'ID', $values), $response->headers->all()),
            'logs' => $logs,
        ];
    }

    /** The queries and log lines of one call, with the asked id taken out. */
    private function trace(int $id, string $method = 'GET', array $body = [], ?TestResponse &$response = null): array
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
        $response = $this->huntress($method, '/'.$id, $body);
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
