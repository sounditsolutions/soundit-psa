<?php

namespace Tests\Feature\Huntress;

use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertService;
use App\Services\Huntress\HuntressClient;
use App\Services\Huntress\HuntressEscalationReconcileService;
use App\Services\Huntress\HuntressIncidentReconcileService;
use App\Services\Huntress\HuntressLinkService;
use App\Services\TicketService;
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
 * A Huntress create links or changes an alert only when the alert's client is the ticket's client.
 * Otherwise the ticket is made without an alert. Calls go through the real routes and their key
 * check. Synthetic data only; Huntress itself is never called.
 */
class HuntressCreateAlertClientTest extends TestCase
{
    use RefreshDatabase;

    private const TICKETS = '/api/huntress/v4_6_release/apis/3.0/service/tickets';

    private const KEY = 'synthetic-huntress-key';

    private const SIGNING = 'synthetic-webhook-test-key-only';

    private const REPORT = 'https://synthetic.huntress.io/org/42/incident_reports/9182';

    private const OTHER_REPORT = 'https://synthetic.huntress.io/org/42/incident_reports/9181';

    private const TITLE = 'CRITICAL - Incident on PC-02 (Synthetic Title Org)';

    private const TEXT = 'New synthetic message text.';

    private Client $one;

    private Client $two;

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        Queue::fake();
        $user = User::factory()->create();
        Setting::setValue('huntress_system_user_id', (string) $user->id);
        Setting::setEncrypted('huntress_cw_api_key', self::KEY);
        $this->one = Client::factory()->create(['name' => 'Synthetic Client One', 'is_active' => true]);
        $this->two = Client::factory()->create(['name' => 'Synthetic Client Two', 'is_active' => true]);

        // Rows a wrong match would find first: the same key from another source, and other Huntress
        // reports. No client that a test creates for owns the first Huntress row.
        $third = Client::factory()->create(['name' => 'Synthetic Client Three', 'is_active' => true]);
        $this->alert($third, ['source' => AlertSource::Tactical]);
        $this->alert($third, ['source_alert_id' => self::OTHER_REPORT]);
        $this->alert($this->one, ['source_alert_id' => self::REPORT.'0']);
        $this->alert($this->two, ['source_alert_id' => self::REPORT.'1']);
        $this->alert(null, ['source_alert_id' => self::REPORT.'2']);

        Event::listen(MessageLogged::class, function (MessageLogged $log) {
            $this->logs[] = ['level' => $log->level, 'message' => $log->message, 'context' => $log->context];
        });
    }

    protected function assertPostConditions(): void
    {
        Http::assertNothingSent();
        parent::assertPostConditions();
    }

    // ── The alert is not the ticket client's ──

    /** @return array<string, array{string, string, AlertStatus}> alert client, ticket client, alert status */
    public static function mismatches(): array
    {
        $cases = [];
        foreach ([['one', 'two'], ['two', 'one'], ['one', 'none'], ['none', 'two']] as [$alert, $ticket]) {
            foreach (AlertStatus::cases() as $status) {
                $cases["alert {$alert}, ticket {$ticket}, {$status->value}"] = [$alert, $ticket, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('mismatches')]
    public function test_the_ticket_is_made_and_no_alert_is_touched(string $alertOf, string $ticketOf, AlertStatus $status): void
    {
        $alert = $this->alert($this->client($alertOf), ['status' => $status]);
        $alerts = $this->alertRows();
        $this->travel(5)->minutes();

        $response = $this->createFor($ticketOf)->assertStatus(201);

        $ticket = Ticket::sole();
        $this->assertSame($ticket->id, $response->json('id'));
        $this->assertSame($this->client($ticketOf)?->id, $ticket->client_id);
        $this->assertSame(self::TEXT.' '.self::REPORT, $ticket->description);
        $this->assertSame($alerts, $this->alertRows());
        $this->assertDatabaseCount('huntress_link_candidates', 0);
        $this->assertSame([[
            'alert_id' => $alert->id,
            'alert_client_id' => $this->client($alertOf)?->id,
            'ticket_id' => $ticket->id,
            'ticket_client_id' => $this->client($ticketOf)?->id,
        ]], array_column($this->logged('warning'), 'context'));
    }

    public function test_the_answer_is_the_same_as_for_a_create_with_a_new_report(): void
    {
        $this->freezeSecond();
        $new = $this->create($this->two, text: self::TEXT.' https://synthetic.huntress.io/org/42/incident_reports/7001')->assertStatus(201);
        $this->alert($this->one, ['status' => AlertStatus::Resolved]);

        $response = $this->create($this->two)->assertStatus(201);

        $this->assertNotSame($new->json('id'), $response->json('id'));
        $this->assertSame(
            array_replace($new->json(), ['id' => $response->json('id'), 'initialDescription' => self::TEXT.' '.self::REPORT]),
            $response->json(),
        );
    }

    public function test_the_log_holds_numbers_only_and_names_no_new_alert(): void
    {
        $this->alert($this->one);

        $id = $this->create($this->two)->assertStatus(201)->json('id');

        $warnings = $this->logged('warning');
        $this->assertCount(1, $warnings);
        $line = $warnings[0]['message'].json_encode($warnings[0]['context'], JSON_UNESCAPED_SLASHES);
        foreach (['Synthetic', 'PC-0', 'message text', 'huntress.io', '9182', 'Stored'] as $text) {
            $this->assertStringNotContainsString($text, $line);
        }
        foreach ($warnings[0]['context'] as $value) {
            $this->assertIsInt($value);
        }

        $messages = array_column($this->logs, 'message');
        $this->assertNotContains('[Huntress CW] Created ticket and alert', $messages);
        $created = array_values(array_filter($this->logged('info'), fn ($log) => $log['message'] === '[Huntress CW] Created ticket without an alert'));
        $this->assertSame([[
            'ticket_id' => $id, 'client_id' => $this->two->id, 'priority' => 'p1', 'source' => 'huntress',
        ]], array_column($created, 'context'));
    }

    /** Without a report link the key is made from the title and the client number, joined without a separator. */
    public function test_an_alert_found_by_a_key_without_a_report_link_is_checked_too(): void
    {
        $key = md5(self::TITLE.$this->two->id);
        $alert = $this->alert($this->one, ['source_alert_id' => $key]);
        $alerts = $this->alertRows();

        $id = $this->create($this->two, text: self::TEXT)->assertStatus(201)->json('id');

        $this->assertSame($id, Ticket::sole()->id);
        $this->assertSame($alerts, $this->alertRows());
        $this->assertDatabaseCount('huntress_link_candidates', 0);
        $this->assertSame([[
            'alert_id' => $alert->id, 'alert_client_id' => $this->one->id, 'ticket_id' => $id, 'ticket_client_id' => $this->two->id,
        ]], array_column($this->logged('warning'), 'context'));
    }

    public function test_the_same_create_again_makes_no_second_ticket(): void
    {
        $this->alert($this->one);
        $alerts = $this->alertRows();
        $id = $this->create($this->two)->assertStatus(201)->json('id');
        $ticket = DB::table('tickets')->find($id);
        $this->travel(1)->hours();

        $this->create($this->two)->assertStatus(201)->assertJsonPath('id', $id);

        $this->assertSame(1, Ticket::count());
        $this->assertEquals($ticket, DB::table('tickets')->find($id));
        $this->assertSame($alerts, $this->alertRows());
        $this->assertDatabaseCount('huntress_link_candidates', 0);
    }

    public function test_the_client_found_by_the_link_decides_and_not_the_number_in_the_call(): void
    {
        $this->two->update(['huntress_organization_id' => 42]);
        $this->alert($this->one);
        $alerts = $this->alertRows();

        // The call names the alert's own client; the link belongs to the other one.
        $this->create($this->one)->assertStatus(201);

        $this->assertSame($this->two->id, Ticket::sole()->client_id);
        $this->assertSame($alerts, $this->alertRows());
        $this->assertDatabaseCount('huntress_link_candidates', 0);
    }

    // ── The alert is the ticket client's, or there is none ──

    /** @return array<string, array{AlertStatus}> */
    public static function statuses(): array
    {
        return array_column(array_map(fn (AlertStatus $s) => [$s->value, [$s]], AlertStatus::cases()), 1, 0);
    }

    #[DataProvider('statuses')]
    public function test_the_clients_own_alert_is_updated_and_linked(AlertStatus $status): void
    {
        $alert = $this->alert($this->one, ['status' => $status]);
        $others = $this->alertRows($alert->id);

        $id = $this->create($this->one)->assertStatus(201)->json('id');

        $this->assertOwnAlertLinked($alert, $id);
        $this->assertSame($others, $this->alertRows($alert->id));
        $this->assertNotContains('[Huntress CW] Alert client is not the ticket client; alert left unchanged', array_column($this->logs, 'message'));
        $this->assertSame([], $this->logged('warning'));
    }

    public function test_the_own_alert_is_linked_when_the_call_names_another_client(): void
    {
        $this->one->update(['huntress_organization_id' => 42]);
        $alert = $this->alert($this->one);

        $id = $this->create($this->two)->assertStatus(201)->json('id');

        $this->assertSame($this->one->id, Ticket::sole()->client_id);
        $this->assertOwnAlertLinked($alert, $id);
    }

    /** @return array<string, array{class-string, string}> */
    public static function clientNumbersAsText(): array
    {
        return ['on the ticket' => [Ticket::class, 'created'], 'on the alert' => [Alert::class, 'retrieved']];
    }

    #[DataProvider('clientNumbersAsText')]
    public function test_a_client_number_held_as_text_is_the_same_client(string $model, string $event): void
    {
        $alert = $this->alert($this->one);
        $model::{$event}(function ($row) {
            $row->client_id = $row->client_id === null ? null : (string) $row->client_id;
        });

        $id = $this->create($this->one)->assertStatus(201)->json('id');

        $this->assertOwnAlertLinked($alert, $id);
        $this->assertNotContains('[Huntress CW] Alert client is not the ticket client; alert left unchanged', array_column($this->logs, 'message'));
        $this->assertSame([], $this->logged('warning'));
    }

    public function test_a_new_report_makes_a_new_alert(): void
    {
        $alerts = $this->alertRows();

        $id = $this->create($this->two)->assertStatus(201)->json('id');

        $alert = Alert::where('ticket_id', $id)->sole();
        $this->assertSame([$this->two->id, self::REPORT, AlertStatus::Ticketed], [$alert->client_id, $alert->source_alert_id, $alert->status]);
        $this->assertSame($alerts, $this->alertRows($alert->id));
        $this->assertDatabaseHas('huntress_link_candidates', ['alert_id' => $alert->id, 'ticket_id' => $id]);
        $this->assertContains('[Huntress CW] Created ticket and alert', array_column($this->logs, 'message'));
    }

    /**
     * The link record's client may not be empty, so a create with no client on either side fails
     * there. The link step is replaced here to show that the alert check lets it through.
     */
    public function test_no_client_on_both_sides_is_not_a_mismatch(): void
    {
        $alert = $this->alert(null);
        $this->mock(HuntressLinkService::class)->shouldReceive('capture')->once();

        $id = $this->createFor('none')->assertStatus(201)->json('id');

        $this->assertNull(Ticket::sole()->client_id);
        $this->assertSame([$id, null], [$alert->fresh()->ticket_id, $alert->fresh()->client_id]);
        $this->assertNotContains('[Huntress CW] Alert client is not the ticket client; alert left unchanged', array_column($this->logs, 'message'));
        $this->assertSame([], $this->logged('warning'));
    }

    // ── Later updates ──

    /** @return array<string, array{array, array}> */
    public static function resolves(): array
    {
        return [
            'list of changes' => [
                [['op' => 'replace', 'path' => 'priority', 'value' => ['id' => '3']]],
                [['op' => 'replace', 'path' => 'status', 'value' => ['id' => '5', 'name' => 'Resolved']]],
            ],
            'plain fields' => [['priority' => ['id' => 3]], ['status' => ['id' => 5]]],
        ];
    }

    #[DataProvider('resolves')]
    public function test_an_update_by_ticket_number_reaches_the_ticket_and_leaves_the_alert(array $priority, array $status): void
    {
        $this->alert($this->one);
        $alerts = $this->alertRows();
        $id = $this->create($this->two)->assertStatus(201)->json('id');
        $this->assertSame([TicketStatus::New, TicketPriority::P1], [Ticket::find($id)->status, Ticket::find($id)->priority]);
        $this->travel(5)->minutes();

        $this->huntress('PATCH', '/'.$id, $priority)->assertOk()->assertJsonPath('priority.id', 3);
        $this->assertSame([TicketStatus::New, TicketPriority::P3], [Ticket::find($id)->status, Ticket::find($id)->priority]);

        $this->huntress('PATCH', '/'.$id, $status)->assertOk()->assertJsonPath('status.id', 5);
        $this->assertSame(TicketStatus::Resolved, Ticket::find($id)->status);
        $this->assertSame($alerts, $this->alertRows());

        $this->huntress('GET', '/'.$id)->assertOk()->assertJsonPath('status.id', 5);
    }

    public function test_the_validated_link_stays_and_only_its_own_ticket_is_closed_by_events_and_polling(): void
    {
        [$first, $second, $alert] = $this->validatedLinkThenOtherClient();

        // A signed event from Huntress that the incident is closed.
        $this->deliverClosedEvent();
        $this->assertSame(TicketStatus::New, $second->fresh()->status);
        $this->assertNotNull($alert->fresh()->huntress_event_id);

        // The hourly checks. Only the first ticket's report is asked for.
        $huntress = $this->mock(HuntressClient::class);
        $huntress->shouldReceive('getIncidentReport')->once()->with(9182)
            ->andReturn(['id' => 9182, 'organization_id' => 42, 'status' => 'closed']);
        $incidents = $this->reconcile(HuntressIncidentReconcileService::class);
        $escalations = $this->reconcile(HuntressEscalationReconcileService::class);

        $this->assertSame(1, $incidents->updated);
        $this->assertSame(["#{$second->id}: no_validated_link"], $incidents->skippedMessages);
        $this->assertSame(["#{$second->id}: no_validated_link"], $escalations->skippedMessages);
        $this->assertSame(TicketStatus::Resolved, $first->fresh()->status);
        $this->assertSame(AlertStatus::Resolved, $alert->fresh()->status);
        $this->assertSame(TicketStatus::New, $second->fresh()->status);
    }

    // ── Helpers ──

    /** The first client's ticket and alert with a validated link, then a create for the second client. */
    private function validatedLinkThenOtherClient(): array
    {
        Setting::setValue('huntress_webhooks_enabled', '1');
        Setting::setValue('huntress_webhook_account_id', '11');
        Setting::setEncrypted('huntress_webhook_signing_secret', 'whsec_'.base64_encode(self::SIGNING));
        $this->one->update(['huntress_organization_id' => 42]);
        $this->two->update(['huntress_organization_id' => 43]);
        $now = now('UTC')->toDateTimeString();
        DB::table('huntress_webhook_events')->insert([
            'delivery_id' => 'synthetic-created', 'content_hash' => str_repeat('a', 64),
            'event_type' => 'incident_report.created', 'record_type' => 'incident_report', 'record_id' => 9182,
            'account_id' => 11, 'organization_ids' => '[42]', 'agent_id' => null, 'resolved' => false,
            'record_created_at' => $now, 'correlation_at' => $now, 'received_at' => $now,
        ]);

        $first = Ticket::findOrFail($this->create($this->one)->assertStatus(201)->json('id'));
        $alert = Alert::where('ticket_id', $first->id)->sole();
        $this->assertNotNull($alert->huntress_event_id);
        $alerts = $this->alertRows();
        $candidates = DB::table('huntress_link_candidates')->get()->toJson();
        $this->travel(1)->minutes();

        // Two organizations in the text, so the client is the one the call names.
        $text = self::TEXT.' '.self::REPORT.' https://synthetic.huntress.io/org/43/dashboard';
        $second = Ticket::findOrFail($this->create($this->two, text: $text)->assertStatus(201)->json('id'));
        $this->assertSame([$this->one->id, $this->two->id], [$first->client_id, $second->client_id]);

        $this->assertSame($alerts, $this->alertRows());
        $this->assertSame($candidates, DB::table('huntress_link_candidates')->get()->toJson());

        return [$first, $second, $alert];
    }

    private function deliverClosedEvent(): void
    {
        $at = now('UTC')->format('Y-m-d\TH:i:s\Z');
        $body = json_encode([
            'event_type' => 'incident_report.closed', 'id' => 9182, 'account' => ['id' => 11, 'name' => null],
            'organization' => ['id' => 42, 'name' => null], 'created_at' => $at, 'updated_at' => $at,
            'sent_at' => null, 'closed_at' => $at, 'agent_id' => null, 'status' => 'closed',
        ]);
        $time = time();
        $signature = base64_encode(hash_hmac('sha256', 'synthetic-closed.'.$time.'.'.$body, self::SIGNING, true));

        $this->call('POST', '/api/huntress/webhooks', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_SVIX_ID' => 'synthetic-closed',
            'HTTP_SVIX_TIMESTAMP' => (string) $time, 'HTTP_SVIX_SIGNATURE' => 'v1,'.$signature,
        ], $body)->assertOk();
        $this->assertDatabaseHas('huntress_webhook_events', ['delivery_id' => 'synthetic-closed', 'resolved' => true]);
    }

    private function reconcile(string $service): \App\Services\Huntress\HuntressReconcileResult
    {
        return (new $service(app(HuntressClient::class), app(TicketService::class), app(AlertService::class)))->reconcile();
    }

    private function assertOwnAlertLinked(Alert $before, int $ticketId): void
    {
        $after = $before->fresh();
        $this->assertSame(
            [$this->one->id, $ticketId, AlertStatus::Ticketed, self::TEXT.' '.self::REPORT, 1],
            [(int) $after->client_id, $after->ticket_id, $after->status, $after->message, $after->refired_count],
        );
        $this->assertDatabaseCount('huntress_link_candidates', 1);
        $this->assertDatabaseHas('huntress_link_candidates', ['alert_id' => $before->id, 'ticket_id' => $ticketId]);
    }

    private function client(string $which): ?Client
    {
        return ['one' => $this->one, 'two' => $this->two, 'none' => null][$which];
    }

    private function alert(?Client $client, array $attributes = []): Alert
    {
        return Alert::create($attributes + [
            'source' => AlertSource::Huntress, 'source_alert_id' => self::REPORT, 'client_id' => $client?->id,
            'severity' => 'warning', 'status' => AlertStatus::Ticketed, 'title' => 'Stored title', 'message' => 'Stored message',
            'hostname' => 'PC-01', 'metadata' => ['agent' => 'PC-01'], 'fired_at' => now()->subHour(),
        ])->fresh();
    }

    /** Every column of every alert, except one alert when it is named. */
    private function alertRows(?int $except = null): string
    {
        return DB::table('alerts')->when($except, fn ($q) => $q->where('id', '!=', $except))->orderBy('id')->get()->toJson();
    }

    private function logged(string $level): array
    {
        return array_values(array_filter($this->logs, fn ($log) => $log['level'] === $level));
    }

    /**
     * Neither the route nor the service makes a ticket with no client: a create that finds no
     * client is dropped. For 'none' the client is taken off as the ticket is saved.
     */
    private function createFor(string $which): TestResponse
    {
        if ($which === 'none') {
            Ticket::creating(function (Ticket $ticket) {
                $ticket->client_id = null;
            });
        }

        return $this->create($this->client($which) ?? $this->two);
    }

    private function create(Client $named, ?string $text = null): TestResponse
    {
        return $this->huntress('POST', '', [
            'summary' => self::TITLE,
            'initialDescription' => $text ?? self::TEXT.' '.self::REPORT,
            'company' => ['id' => $named->id],
        ]);
    }

    private function huntress(string $method, string $path, array $body = []): TestResponse
    {
        return $this->json($method, self::TICKETS.$path, $body, [
            'Authorization' => 'Basic '.base64_encode('SoundPSA+synthetic:'.self::KEY),
        ]);
    }
}
