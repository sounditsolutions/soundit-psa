<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\TechnicianRunState;
use App\Jobs\ProcessNinjaWebhook;
use App\Jobs\ProcessTacticalWebhook;
use App\Jobs\SweepQueuedActionsForAgent;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\NinjaWebhook;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TacticalWebhook;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertClientConflictException;
use App\Services\AlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An occurrence for one client is not written into another client's
 * open alert, and a Tactical "resolved" matched by host name and check name
 * does not close another client's alert.
 */
class SharedAlertClientCheckTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'SHARED-SRV-01';

    private const CHECK = 'Disk Space - C:';

    /** Texts of the occurrence, none of which may reach a log line about a refusal. */
    private const PRIVATE_TEXTS = [self::HOST, self::CHECK, 'incoming-text', 'owner-text', 'Owner title'];

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setValue('ninja_enabled', '1');
        Log::listen(function ($event): void {
            $this->logged[] = ['level' => $event->level, 'message' => (string) $event->message, 'context' => $event->context];
        });
    }

    // -- helpers ---------------------------------------------------------------

    private function nameKey(): string
    {
        return md5(self::HOST.':'.self::CHECK);
    }

    private function alert(AlertSource $source, string $key, ?Client $client, AlertStatus $status = AlertStatus::Active): Alert
    {
        return Alert::create([
            'source' => $source,
            'source_alert_id' => $key,
            'client_id' => $client?->id,
            'severity' => AlertSeverity::Warning,
            'status' => $status,
            'title' => 'Owner title',
            'message' => 'owner-text',
            'hostname' => self::HOST,
            'metadata' => ['kept' => 'yes'],
            'fired_at' => now()->subDay(),
        ]);
    }

    /** Every column as stored, so an unchanged row is proven column by column. */
    private function row(Alert $alert): array
    {
        return (array) DB::table('alerts')->where('id', $alert->id)->first();
    }

    private function occurrence(?int $clientId): array
    {
        return [
            'client_id' => $clientId,
            'severity' => AlertSeverity::Error,
            'title' => 'incoming-text title',
            'message' => 'incoming-text',
            'hostname' => self::HOST,
            'metadata' => ['kept' => 'no'],
            'fired_at' => now(),
        ];
    }

    private function tacticalDevice(?Client $client, string $agentId = 'agent-under-test'): string
    {
        $asset = Asset::factory()->create(['client_id' => $client?->id, 'hostname' => self::HOST]);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => $agentId, 'hostname' => self::HOST]);

        return $agentId;
    }

    /** The captured webhook shape in tests/Fixtures/tactical, without an alert number. */
    private function tacticalWebhook(string $event, ?string $agentId): TacticalWebhook
    {
        $payload = json_decode(file_get_contents(base_path("tests/Fixtures/tactical/{$event}.json")), true);
        unset($payload['alert_id']);
        $payload = array_replace($payload, [
            'agent_id' => $agentId, 'hostname' => self::HOST, 'check_name' => self::CHECK, 'alert_message' => 'incoming-text',
        ]);

        return TacticalWebhook::factory()->create([
            'event' => $event, 'agent_id' => $agentId, 'payload' => $payload, 'status' => 'pending', 'attempts' => 0,
        ]);
    }

    private function ninjaWebhook(int $deviceId): NinjaWebhook
    {
        return NinjaWebhook::create([
            'activity_type' => 'TRIGGERED',
            'ninja_device_id' => $deviceId,
            'status' => 'pending',
            'payload' => [
                'activityType' => 'CONDITION', 'seriesUid' => 'series-1', 'deviceId' => $deviceId,
                'severity' => 'MAJOR', 'message' => 'incoming-text', 'sourceName' => 'Disk health',
            ],
        ])->refresh();
    }

    /** Every line but info and debug. */
    private function warnings(): array
    {
        return array_values(array_filter($this->logged, fn ($l) => ! in_array($l['level'], ['info', 'debug'], true)));
    }

    private function assertOneRefusalWarning(string $label, AlertSource $source, Alert $alert, ?int $incomingClientId): void
    {
        $lines = $this->warnings();
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame("{$label} refused: it was not matched to the client of the alert under this key", $lines[0]['message']);
        $this->assertSame([
            'source' => $source->value,
            'alert_id' => $alert->id,
            'alert_client_id' => $alert->client_id,
            'incoming_client_id' => $incomingClientId,
        ], $lines[0]['context']);
        foreach (self::PRIVATE_TEXTS as $text) {
            $this->assertStringNotContainsString($text, $lines[0]['message']);
        }
    }

    // -- the shared check ------------------------------------------------------

    /** @return array<string, array{AlertSource, AlertStatus}> */
    public static function everySourceAndStatus(): array
    {
        $cases = [];
        foreach (AlertSource::cases() as $source) {
            foreach (AlertStatus::cases() as $status) {
                $cases["{$source->value} {$status->value}"] = [$source, $status];
            }
        }

        return $cases;
    }

    #[DataProvider('everySourceAndStatus')]
    public function test_another_clients_occurrence_changes_no_column(AlertSource $source, AlertStatus $status): void
    {
        $owner = Client::factory()->create();
        $other = Client::factory()->create();
        $alert = $this->alert($source, 'shared-key', $owner, $status);

        foreach ([$other->id, null] as $incoming) {
            $before = $this->row($alert);
            try {
                app(AlertService::class)->upsert($source, 'shared-key', $this->occurrence($incoming));
                $this->fail('Expected AlertClientConflictException');
            } catch (AlertClientConflictException $e) {
                $this->assertSame([$source, $alert->id, $owner->id, $incoming], [$e->source, $e->alertId, $e->alertClientId, $e->incomingClientId]);
            }
            $this->assertSame($before, $this->row($alert));
        }
        $this->assertSame(1, Alert::count());
    }

    public function test_the_same_client_still_updates_its_open_alert_also_when_the_number_is_a_string(): void
    {
        $owner = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, 'shared-key', $owner);

        app(AlertService::class)->upsert(AlertSource::Tactical, 'shared-key', $this->occurrence($owner->id));
        app(AlertService::class)->upsert(AlertSource::Tactical, 'shared-key', ['client_id' => (string) $owner->id] + $this->occurrence(null));

        $fresh = $alert->fresh();
        $this->assertSame(2, $fresh->refired_count);
        $this->assertSame('incoming-text', $fresh->message);
        $this->assertSame($owner->id, $fresh->client_id);
    }

    public function test_an_open_alert_with_no_client_is_updated_as_before_and_gets_no_client(): void
    {
        $client = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, 'shared-key', null);

        app(AlertService::class)->upsert(AlertSource::Tactical, 'shared-key', $this->occurrence($client->id));
        app(AlertService::class)->upsert(AlertSource::Tactical, 'shared-key', $this->occurrence(null));

        $fresh = $alert->fresh();
        $this->assertSame(2, $fresh->refired_count);
        $this->assertSame('incoming-text', $fresh->message);
        $this->assertNull($fresh->client_id);
    }

    // -- Tactical failure through the queued job ---------------------------------

    public function test_a_refused_tactical_message_is_failed_after_one_try_with_its_content_kept(): void
    {
        $owner = Client::factory()->create();
        $other = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), $owner);
        $webhook = $this->tacticalWebhook('alert_failure', $this->tacticalDevice($other));
        $before = $this->row($alert);
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame($before, $this->row($alert));
        $this->assertSame(1, Alert::count());
        $fresh = $webhook->fresh();
        $this->assertSame(['failed', 1], [$fresh->status, (int) $fresh->attempts]);
        $this->assertSame($webhook->payload, $fresh->payload);
        $this->assertStringNotContainsString(self::HOST, $fresh->error);
        $this->assertOneRefusalWarning('[Tactical Webhook] Alert', AlertSource::Tactical, $alert, $other->id);
    }

    public function test_a_tactical_failure_from_a_device_with_no_client_is_refused_too(): void
    {
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), Client::factory()->create());
        $webhook = $this->tacticalWebhook('alert_failure', 'agent-we-do-not-know');
        $before = $this->row($alert);
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame($before, $this->row($alert));
        $this->assertSame('failed', $webhook->fresh()->status);
        $this->assertOneRefusalWarning('[Tactical Webhook] Alert', AlertSource::Tactical, $alert, null);
    }

    public function test_a_tactical_failure_for_the_same_client_updates_the_alert(): void
    {
        $owner = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), $owner);
        $webhook = $this->tacticalWebhook('alert_failure', $this->tacticalDevice($owner));

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame('processed', $webhook->fresh()->status);
        $this->assertSame(1, $alert->fresh()->refired_count);
    }

    // -- Tactical "resolved" by host name and check name --------------------------

    public function test_a_resolved_event_by_name_from_another_clients_device_leaves_the_alert_open(): void
    {
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), Client::factory()->create());
        $other = Client::factory()->create();
        $webhook = $this->tacticalWebhook('alert_resolved', $this->tacticalDevice($other));
        $before = $this->row($alert);
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame($before, $this->row($alert));
        $this->assertSame(['skipped', "Refusing to resolve alert {$alert->id}: it belongs to a different client than the one this tactical message was matched to."], [$webhook->fresh()->status, $webhook->fresh()->error]);
        $this->assertOneRefusalWarning('[Tactical Webhook] Resolved event', AlertSource::Tactical, $alert, $other->id);
    }

    public function test_only_a_resolved_event_that_is_not_refused_sends_the_sweep_of_queued_actions(): void
    {
        Queue::fake([SweepQueuedActionsForAgent::class]);
        $owner = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), $owner);
        $senders = [
            'agent-other' => [Client::factory()->create(), 'alert_resolved', 'skipped', "Refusing to resolve alert {$alert->id}: it belongs to a different client than the one this tactical message was matched to.", AlertStatus::Active, 0],
            'agent-no-client' => [null, 'alert_resolved', 'skipped', "Refusing to resolve alert {$alert->id}: it belongs to a client and this tactical message was matched to none.", AlertStatus::Active, 0],
            'agent-owner-failure' => [$owner, 'alert_failure', 'processed', null, AlertStatus::Active, 1],
            'agent-owner' => [$owner, 'alert_resolved', 'processed', null, AlertStatus::Resolved, 1],
        ];
        foreach ($senders as $agentId => [$client, $event, $webhookStatus, $reason, $alertStatus, $refired]) {
            $this->tacticalDevice($client, $agentId);
            $ticket = Ticket::factory()->create();
            TechnicianRun::create([
                'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id,
                'action_type' => 'tactical_stage_script', 'content_hash' => hash('sha256', $agentId),
                'state' => TechnicianRunState::QueuedOffline, 'queued_agent_id' => $agentId,
                'queued_dedup_key' => $agentId, 'queued_at' => now()->subMinutes(5), 'expires_at' => now()->addDay(),
            ]);
            $webhook = $this->tacticalWebhook($event, $agentId);
            ProcessTacticalWebhook::dispatchSync($webhook->id);
            $this->assertSame([$webhookStatus, $reason, $alertStatus, $refired], [$webhook->fresh()->status, $webhook->fresh()->error, $alert->fresh()->status, $alert->fresh()->refired_count], $agentId);
        }

        $this->assertSame(['agent-owner'], Queue::pushed(SweepQueuedActionsForAgent::class)->map->agentId->all());
    }

    /** @return array<string, array{string}> */
    public static function sendersWithNoClient(): array
    {
        return ['no agent number' => ['none'], 'agent not known' => ['unknown'], 'agent with no device record' => ['unlinked'], 'device with no client' => ['clientless']];
    }

    #[DataProvider('sendersWithNoClient')]
    public function test_a_resolved_event_by_name_from_a_sender_with_no_client_leaves_the_alert_open(string $sender): void
    {
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), Client::factory()->create());
        $agentId = match ($sender) {
            'none' => null,
            'unknown' => 'agent-we-do-not-know',
            'unlinked' => TacticalAsset::create(['agent_id' => 'agent-unlinked', 'hostname' => self::HOST])->agent_id,
            'clientless' => $this->tacticalDevice(null),
        };
        $webhook = $this->tacticalWebhook('alert_resolved', $agentId);
        $before = $this->row($alert);
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame($before, $this->row($alert));
        $this->assertSame(['skipped', "Refusing to resolve alert {$alert->id}: it belongs to a client and this tactical message was matched to none."], [$webhook->fresh()->status, $webhook->fresh()->error]);
        $this->assertOneRefusalWarning('[Tactical Webhook] Resolved event', AlertSource::Tactical, $alert, null);
    }

    public function test_a_resolved_event_by_name_from_the_same_client_resolves(): void
    {
        $owner = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), $owner);
        $webhook = $this->tacticalWebhook('alert_resolved', $this->tacticalDevice($owner));
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame(AlertStatus::Resolved, $alert->fresh()->status);
        $this->assertSame([], $this->warnings());
    }

    public function test_an_alert_with_no_client_is_resolved_by_name_from_a_device_with_one_and_says_so_in_numbers(): void
    {
        $client = Client::factory()->create();
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), null);
        $webhook = $this->tacticalWebhook('alert_resolved', $this->tacticalDevice($client));
        $this->logged = [];

        ProcessTacticalWebhook::dispatchSync($webhook->id);

        $this->assertSame(AlertStatus::Resolved, $alert->fresh()->status);
        $this->assertSame([], $this->warnings());
        $lines = array_values(array_filter($this->logged, fn ($l) => str_contains($l['message'], 'Alert with no client is resolved')));
        $this->assertCount(1, $lines);
        $this->assertSame(['info', ['alert_id' => $alert->id, 'incoming_client_id' => $client->id]], [$lines[0]['level'], $lines[0]['context']]);
    }

    public function test_an_alert_with_no_client_is_resolved_by_name_from_a_sender_with_none(): void
    {
        $alert = $this->alert(AlertSource::Tactical, $this->nameKey(), null);

        ProcessTacticalWebhook::dispatchSync($this->tacticalWebhook('alert_resolved', null)->id);

        $this->assertSame(AlertStatus::Resolved, $alert->fresh()->status);
        $this->assertSame([], array_filter($this->logged, fn ($l) => str_contains($l['message'], 'Alert with no client is resolved')));
    }

    // -- Ninja through the queued job --------------------------------------------

    /** @return array<string, array{bool}> */
    public static function ninjaSenders(): array
    {
        return ['device of another client' => [true], 'device we do not know' => [false]];
    }

    #[DataProvider('ninjaSenders')]
    public function test_a_refused_ninja_message_is_failed_after_one_try_not_pending(bool $known): void
    {
        $alert = $this->alert(AlertSource::Ninja, 'series-1', Client::factory()->create());
        $other = Client::factory()->create();
        if ($known) {
            Asset::factory()->create(['client_id' => $other->id, 'ninja_id' => 4711, 'hostname' => self::HOST]);
        }
        $webhook = $this->ninjaWebhook(4711);
        $before = $this->row($alert);
        $this->logged = [];

        ProcessNinjaWebhook::dispatchSync($webhook->id);

        $this->assertSame($before, $this->row($alert));
        $this->assertSame(1, Alert::count());
        $fresh = $webhook->fresh();
        $this->assertSame(['failed', 1], [$fresh->status, (int) $fresh->attempts]);
        $this->assertSame($webhook->payload, $fresh->payload);
        $this->assertStringNotContainsString(self::HOST, $fresh->error);
        $this->assertOneRefusalWarning('[Ninja Webhook] Alert', AlertSource::Ninja, $alert, $known ? $other->id : null);
    }

    public function test_a_ninja_message_for_the_same_client_updates_the_alert(): void
    {
        $owner = Client::factory()->create();
        Asset::factory()->create(['client_id' => $owner->id, 'ninja_id' => 4711, 'hostname' => self::HOST]);
        $alert = $this->alert(AlertSource::Ninja, 'series-1', $owner);
        $webhook = $this->ninjaWebhook(4711);

        ProcessNinjaWebhook::dispatchSync($webhook->id);

        $this->assertSame('processed', $webhook->fresh()->status);
        $this->assertSame(1, $alert->fresh()->refired_count);
    }

    // -- where staff see it ------------------------------------------------------

    public function test_the_settings_page_counts_failed_ninja_and_tactical_messages(): void
    {
        $this->actingAs(User::factory()->create());
        $refused = 'refused because they were not matched to the client of the alert under the same key';

        $this->get(route('settings.integrations'))->assertOk()
            ->assertDontSee('Webhooks marked failed, for example', false)->assertDontSee($refused, false);

        $this->ninjaWebhook(1)->markRefused('x');
        $this->ninjaWebhook(2)->markRefused('x');
        $this->ninjaWebhook(3);
        TacticalWebhook::factory()->create(['status' => 'failed']);
        TacticalWebhook::factory()->create(['status' => 'skipped']);

        $html = $this->get(route('settings.integrations'))->assertOk()->assertSee($refused, false)->getContent();
        $this->assertMatchesRegularExpression('/Webhooks marked failed, for example an alert refused because it was not matched to the client of the alert under the same key\. See the logs\.">\s*<i [^>]*><\/i>2 failed/', $html);
        $this->assertMatchesRegularExpression('/title="Webhooks that used up their retries, or alert messages refused because they were not matched to the client of the alert under the same key\. A refused \'resolved\' message is not counted here\. See the logs\.">\s*<i [^>]*><\/i>1 failed/', $html);
    }
}
