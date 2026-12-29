<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Jobs\ProcessLevelWebhook;
use App\Jobs\ProcessNinjaWebhook;
use App\Jobs\ProcessTacticalWebhook;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\LevelWebhook;
use App\Models\NinjaWebhook;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TacticalWebhook;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AssetHealthService;
use App\Services\AssetService;
use App\Services\ClientService;
use App\Services\Level\LevelClient;
use App\Services\Level\LevelSyncService;
use App\Services\Ninja\NinjaClient;
use App\Services\Ninja\NinjaSyncService;
use App\Services\Tactical\TacticalInsightService;
use App\Services\Triage\ContextBuilder;
use App\Services\Triage\TriageToolExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A device that goes to another client leaves its alerts unchanged.
 * They are marked for staff, shown apart on the device page, and count for
 * nothing under the new client.
 */
class MovedDeviceAlertTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = 'This device now belongs to another client.';

    private const REFUSED = 'New alerts from this device can be refused while it belongs to another client.';

    private const MARK_NO_CLIENT = 'This device now belongs to no client.';

    private const REFUSED_NO_CLIENT = 'New alerts from this device can be refused while it belongs to no client.';

    private const OLD_TITLE = 'Old client alert title';

    private const LAYOUTS = ['table' => 'd-none d-md-block', 'small screen' => 'd-md-none'];

    private Client $old;

    private Client $new;

    private User $user;

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $this->old = Client::factory()->create(['name' => 'Old Example', 'ninja_org_id' => 41, 'level_group_id' => 'group-old']);
        $this->new = Client::factory()->create(['name' => 'New Example', 'ninja_org_id' => 42, 'level_group_id' => 'group-new']);
        $this->user = User::factory()->create();
    }

    // -- helpers ---------------------------------------------------------------

    private function device(?Client $client, array $overrides = []): Asset
    {
        return Asset::factory()->create(array_merge(['client_id' => $client?->id, 'hostname' => 'MOVED-01', 'name' => 'MOVED-01'], $overrides));
    }

    private function alert(?Asset $device, ?Client $client, array $overrides = []): Alert
    {
        return Alert::create(array_merge([
            'asset_id' => $device?->id,
            'client_id' => $client?->id,
            'source' => AlertSource::Comet,
            'source_alert_id' => 'key-'.(++$this->keys),
            'severity' => AlertSeverity::Critical,
            'status' => AlertStatus::Active,
            'title' => self::OLD_TITLE,
            'message' => 'Old client alert text',
            'hostname' => 'MOVED-01',
            'fired_at' => now()->subDay(),
        ], $overrides));
    }

    private function resolved(?Asset $device, ?Client $client, array $overrides = []): Alert
    {
        return $this->alert($device, $client, $overrides + ['status' => AlertStatus::Resolved, 'resolved_at' => now()->subHour(), 'title' => 'Old resolved title']);
    }

    private function rows(): array
    {
        return DB::table('alerts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function alertsPage(string $status = ''): string
    {
        return $this->actingAs($this->user)->get(route('alerts.index', array_filter(['status' => $status])))->assertOk()->getContent();
    }

    private function devicePage(Asset $device): string
    {
        return $this->actingAs($this->user)->get(route('assets.show', $device))->assertOk()->getContent();
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);

        return new \DOMXPath($dom);
    }

    /** @return array<string, int> how often $text stands in each layout, below $within */
    private function perLayout(string $html, string $text, string $within = '//body'): array
    {
        $xpath = $this->xpath($html);

        return array_map(function (string $class) use ($xpath, $text, $within): int {
            $count = 0;
            foreach ($xpath->query("{$within}//div[contains(@class, '{$class}')]") as $node) {
                $count += substr_count(preg_replace('/\s+/', ' ', $node->textContent), $text);
            }

            return $count;
        }, self::LAYOUTS);
    }

    private function assertPerLayout(int $expected, string $html, string $text, string $within = '//body'): void
    {
        $this->assertSame(array_map(fn () => $expected, self::LAYOUTS), $this->perLayout($html, $text, $within), $text);
        // Nothing outside the two layouts.
        if ($within === '//body') {
            $this->assertSame(2 * $expected, substr_count($html, $text), $text);
        }
    }

    // -- what moves a device -----------------------------------------------------

    /** @return array<string, array{string, bool}> the mover, and whether the device then has a client */
    public static function movers(): array
    {
        return [
            'Ninja sync' => ['ninjaSync', true],
            'Level sync' => ['levelSync', true],
            'Ninja webhook, retired device' => ['ninjaWebhook', true],
            'Ninja webhook, organization not mapped' => ['ninjaWebhookUnmapped', false],
            'Level webhook' => ['levelWebhook', true],
            'form' => ['form', true],
            'form, no client' => ['formNoClient', false],
        ];
    }

    #[DataProvider('movers')]
    public function test_a_move_changes_no_alert_and_both_pages_mark_it(string $mover, bool $toClient): void
    {
        $device = $this->device($this->old, ['ninja_id' => 501, 'level_id' => 'level-501']);
        $this->alert($device, $this->old);
        $this->alert($device, $this->old, ['status' => AlertStatus::Ticketed, 'ticket_id' => Ticket::factory()->create(['client_id' => $this->old->id])->id]);
        $this->resolved($device, $this->old);
        $before = $this->rows();
        $this->travel(5)->minutes();

        $this->{$mover}($device);

        $device->refresh();
        $this->assertFalse($device->trashed());
        $this->assertSame($toClient ? $this->new->id : null, $device->client_id);
        $this->assertSame($before, $this->rows());
        [$mark, $otherMark] = $toClient ? [self::MARK, self::MARK_NO_CLIENT] : [self::MARK_NO_CLIENT, self::MARK];
        $this->assertPerLayout(2, $this->alertsPage(), $mark);
        $this->assertPerLayout(1, $this->alertsPage('resolved'), $mark);
        $this->assertPerLayout(2, $this->actingAs($this->user)->get(route('dashboard'))->assertOk()->getContent(), $mark);
        $page = $this->devicePage($device);
        $this->assertPerLayout(3, $page, $mark);
        $this->assertPerLayout(3, $page, $mark, "//div[@id='otherClientAlerts']");
        $this->assertStringNotContainsString($otherMark, $page.$this->alertsPage().$this->alertsPage('resolved'));
        $this->assertSame($before, $this->rows());
    }

    private function ninjaSync(): void
    {
        $this->mock(NinjaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrganizationDevices')->with(42)->andReturn([['id' => 501, 'systemName' => 'MOVED-01', 'nodeRoleId' => 1]]);
            $mock->shouldReceive('getDeviceDetail')->andReturn([]);
        });
        $this->assertSame(1, app(NinjaSyncService::class)->syncDevicesForClient($this->new)->updated);
    }

    private function levelSync(): void
    {
        $this->mock(LevelClient::class, fn (MockInterface $mock) => $mock->shouldReceive('getDevices')->with('group-new')->andReturn([['id' => 'level-501', 'hostname' => 'MOVED-01']]));
        $this->assertSame(1, app(LevelSyncService::class)->syncDevicesForClient($this->new)->updated);
    }

    private function ninjaWebhook(Asset $device, int $org = 42): void
    {
        $device->delete();
        Setting::setValue('ninja_enabled', '1');
        $this->mock(NinjaClient::class, function (MockInterface $mock) use ($org): void {
            $mock->shouldReceive('getDevice')->with(501)->andReturn(['id' => 501, 'organizationId' => $org, 'systemName' => 'MOVED-01', 'nodeRoleId' => 1]);
            $mock->shouldReceive('getDeviceDetail')->andReturn([]);
        });
        $webhook = NinjaWebhook::create(['activity_type' => 'NODE_UPDATED', 'ninja_device_id' => 501, 'payload' => ['deviceId' => 501], 'status' => 'pending']);
        (new ProcessNinjaWebhook($webhook->id))->handle(app(NinjaSyncService::class));
        $this->assertSame('processed', $webhook->fresh()->status);
        Setting::setValue('ninja_enabled', '0');
        // The webhook writes the client of a retired device and leaves it retired; staff bring it back.
        $this->assertTrue($device->fresh()->trashed());
        $this->assertStringNotContainsString(self::MARK, $this->alertsPage().$this->devicePage($device));
        $this->actingAs($this->user)->post(route('assets.restore', $device->id))->assertSessionHasNoErrors();
    }

    private function ninjaWebhookUnmapped(Asset $device): void
    {
        $this->ninjaWebhook($device, 999);
    }

    private function levelWebhook(): void
    {
        $webhook = LevelWebhook::create([
            'event_type' => 'device_updated', 'level_device_id' => 'level-501', 'status' => 'pending',
            'payload' => ['data' => ['id' => 'level-501', 'group_id' => 'group-new', 'hostname' => 'MOVED-01']],
        ]);
        (new ProcessLevelWebhook($webhook->id))->handle(app(LevelSyncService::class));
        $this->assertSame('processed', $webhook->fresh()->status);
    }

    private function form(Asset $device): void
    {
        $this->submitForm($device, $this->new->id);
    }

    private function formNoClient(Asset $device): void
    {
        $this->submitForm($device, null);
    }

    private function submitForm(Asset $device, ?int $clientId): void
    {
        $this->actingAs($this->user)
            ->patch(route('assets.update', $device), ['client_id' => $clientId, 'name' => 'MOVED-01', 'hostname' => 'MOVED-01', 'is_active' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('assets.show', $device));
    }

    // -- the rule ----------------------------------------------------------------

    /** @return array<string, array{string, ?string, bool}> the client of the alert, of its device (null: no device), marked */
    public static function pairs(): array
    {
        return [
            'another client, made later' => ['old', 'new', true],
            'another client, made earlier' => ['new', 'old', true],
            'device with no client' => ['old', 'none', true],
            'same client' => ['old', 'old', false],
            'alert with no client' => ['none', 'new', false],
            'neither has a client' => ['none', 'none', false],
            'no device' => ['old', null, false],
            'retired device of another client' => ['old', 'retired', false],
        ];
    }

    #[DataProvider('pairs')]
    public function test_the_rule_is_the_same_for_a_row_and_for_a_query(string $alertOf, ?string $deviceOf, bool $marked): void
    {
        // A second device that is not linked to the alert: the query must not use it.
        $other = $this->device($this->new);
        $clients = ['old' => $this->old, 'new' => $this->new, 'none' => null, 'retired' => $this->new];
        $device = $deviceOf === null ? null : $this->device($clients[$deviceOf]);
        if ($deviceOf === 'retired') {
            $device->delete();
        }
        $alert = $this->alert($device, $clients[$alertOf], ['source' => AlertSource::Ninja]);

        $this->assertSame($marked, $alert->fresh()->deviceIsAtOtherClient());
        $this->assertSame($marked, $alert->fresh()->newAlertsCanBeRefused());
        $this->assertSame($marked ? [$alert->id] : [], Alert::whereDeviceAtOtherClient()->pluck('id')->all());
        $this->assertSame($marked ? [] : [$alert->id], Alert::whereDeviceNotAtOtherClient()->pluck('id')->all());

        $this->assertPerLayout((int) $marked, $this->alertsPage(), $deviceOf === 'none' ? self::MARK_NO_CLIENT : self::MARK);
        $this->assertPerLayout((int) $marked, $this->alertsPage(), $deviceOf === 'none' ? self::REFUSED_NO_CLIENT : self::REFUSED);
        $page = $this->devicePage($device ?? $other);
        $this->assertPerLayout((int) $marked, $page, $deviceOf === 'none' ? self::MARK_NO_CLIENT : self::MARK);
        $this->assertSame($marked, str_contains($page, 'id="otherClientAlerts"'));
        if ($device) {
            $this->assertStringContainsString(self::OLD_TITLE, $page);
        }
    }

    public function test_clients_are_compared_as_integers(): void
    {
        $device = $this->device($this->old);
        $alert = $this->alert($device, $this->old)->setRelation('asset', $device);
        $device->setRawAttributes(['client_id' => (string) $this->old->id] + $device->getAttributes());

        $this->assertFalse($alert->deviceIsAtOtherClient());
    }

    public function test_a_device_that_moves_back_has_no_mark(): void
    {
        $device = $this->device($this->new);
        $this->alert($device, $this->old, ['source' => AlertSource::Ninja]);
        $this->resolved($device, $this->old, ['source' => AlertSource::Ninja]);
        $this->assertPerLayout(2, $this->devicePage($device), self::MARK);

        $device->update(['client_id' => $this->old->id]);

        $page = $this->devicePage($device);
        $this->assertStringNotContainsString(self::MARK, $page.$this->alertsPage().$this->alertsPage('resolved'));
        $this->assertStringNotContainsString(self::REFUSED, $page.$this->alertsPage().$this->alertsPage('resolved'));
        $this->assertStringNotContainsString('id="otherClientAlerts"', $page);
        $this->assertStringContainsString('1 active', $page);
        $this->assertStringContainsString('Old resolved title', $page);
    }

    // -- the second sentence -------------------------------------------------------

    /** @return array<string, array{AlertSource, string, bool}> */
    public static function keys(): array
    {
        $cases = [];
        foreach (AlertSource::cases() as $source) {
            $cases["{$source->value}, 32 hex characters"] = [$source, md5('MOVED-01:Disk'), in_array($source, [AlertSource::Ninja, AlertSource::Tactical], true)];
        }

        return $cases + [
            'ninja, a series number' => [AlertSource::Ninja, 'f1d5ac0e-0000-4000-8000-000000000001', true],
            'tactical, an alert number' => [AlertSource::Tactical, '18967', false],
            'tactical, 31 characters' => [AlertSource::Tactical, substr(md5('x'), 1), false],
            'tactical, 33 characters' => [AlertSource::Tactical, md5('x').'0', false],
            'tactical, not hex' => [AlertSource::Tactical, 'g'.substr(md5('x'), 1), false],
            'tactical, a line end after it' => [AlertSource::Tactical, md5('x')."\n", false],
        ];
    }

    #[DataProvider('keys')]
    public function test_the_second_sentence_shows_only_for_a_key_that_is_used_again(AlertSource $source, string $key, bool $shown): void
    {
        $device = $this->device($this->new);
        foreach ([AlertStatus::Active, AlertStatus::Resolved] as $status) {
            Alert::query()->delete();
            $alert = $this->alert($device, $this->old, ['source' => $source, 'source_alert_id' => $key, 'status' => $status, 'resolved_at' => $status === AlertStatus::Resolved ? now() : null]);

            foreach ([$this->alertsPage($status->value), $this->devicePage($device)] as $page) {
                $this->assertPerLayout(1, $page, self::MARK);
                $this->assertPerLayout((int) $shown, $page, self::REFUSED);
            }

            $alert->update(['client_id' => $this->new->id]);
            $this->assertStringNotContainsString(self::REFUSED, $this->alertsPage($status->value).$this->devicePage($device));
        }
    }

    public function test_a_device_with_no_client_is_not_said_to_belong_to_another_one(): void
    {
        $device = $this->device(null);
        $this->alert($device, $this->old, ['source' => AlertSource::Ninja]);
        $this->alert($device, $this->old);

        foreach ([$this->alertsPage(), $this->devicePage($device)] as $page) {
            $this->assertPerLayout(2, $page, self::MARK_NO_CLIENT);
            $this->assertPerLayout(1, $page, self::REFUSED_NO_CLIENT);
            $this->assertStringNotContainsString('belongs to another client', $page);
        }
    }

    /** The second sentence is true for a device with no client: both sources are refused. */
    #[DataProvider('sourcesThatReuseAKey')]
    public function test_a_new_alert_from_a_device_with_no_client_is_refused(AlertSource $source, AlertStatus $status): void
    {
        Setting::setValue('ninja_enabled', '1');
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        $device = $this->device(null, ['ninja_id' => 501]);
        TacticalAsset::create(['asset_id' => $device->id, 'agent_id' => 'agent-501', 'hostname' => 'MOVED-01']);
        $key = $source === AlertSource::Ninja ? 'series-501' : md5('MOVED-01:Disk check');
        $this->alert($device, $this->old, ['source' => $source, 'source_alert_id' => $key, 'status' => $status]);
        $before = $this->rows();

        if ($source === AlertSource::Ninja) {
            $webhook = NinjaWebhook::create(['activity_type' => 'TRIGGERED', 'ninja_device_id' => 501, 'status' => 'pending', 'payload' => [
                'activityType' => 'CONDITION', 'seriesUid' => $key, 'deviceId' => 501, 'severity' => 'MAJOR',
                'message' => 'New text', 'sourceName' => 'Disk check',
            ]]);
            app()->call([new ProcessNinjaWebhook($webhook->id), 'handle']);
        } else {
            $payload = json_decode(file_get_contents(base_path('tests/Fixtures/tactical/alert_failure.json')), true);
            unset($payload['alert_id']);
            $webhook = TacticalWebhook::factory()->create(['event' => 'alert_failure', 'agent_id' => 'agent-501', 'status' => 'pending', 'attempts' => 0,
                'payload' => ['agent_id' => 'agent-501', 'hostname' => 'MOVED-01', 'check_name' => 'Disk check'] + $payload]);
            app()->call([new ProcessTacticalWebhook($webhook->id), 'handle']);
        }

        $this->assertSame('failed', $webhook->fresh()->status);
        $this->assertStringContainsString('it belongs to a client and this '.$source->value.' message was matched to none.', $webhook->fresh()->error);
        $this->assertSame($before, $this->rows());
        $this->assertPerLayout(1, $this->alertsPage($status->value), self::REFUSED_NO_CLIENT);
    }

    /** @return array<string, array{AlertSource, AlertStatus}> */
    public static function sourcesThatReuseAKey(): array
    {
        return [
            'Ninja, open' => [AlertSource::Ninja, AlertStatus::Active],
            'Ninja, resolved' => [AlertSource::Ninja, AlertStatus::Resolved],
            'Tactical by host name, open' => [AlertSource::Tactical, AlertStatus::Active],
            'Tactical by host name, resolved' => [AlertSource::Tactical, AlertStatus::Resolved],
        ];
    }

    // -- the device page -------------------------------------------------------------

    public function test_the_device_page_shows_the_old_alert_apart_with_its_own_client(): void
    {
        $device = $this->device($this->new);
        $this->alert($device, $this->old);
        $this->resolved($device, $this->old);
        $this->alert($device, $this->new, ['title' => 'New client alert title']);
        $this->resolved($device, $this->new, ['title' => 'New resolved title']);

        $page = $this->devicePage($device);

        $links = [];
        $xpath = $this->xpath($page);
        foreach ($xpath->query("//a[contains(@class, 'alert-detail-link')]") as $link) {
            $apart = $xpath->query("ancestor::div[@id='otherClientAlerts']", $link)->length === 1;
            $links[] = [$link->getAttribute('data-alert-title'), $link->getAttribute('data-alert-client'), $apart];
        }
        sort($links);
        $this->assertSame([
            ['New client alert title', 'New Example', false], ['New client alert title', 'New Example', false],
            ['New resolved title', 'New Example', false], ['New resolved title', 'New Example', false],
            [self::OLD_TITLE, 'Old Example', true], [self::OLD_TITLE, 'Old Example', true],
            ['Old resolved title', 'Old Example', true], ['Old resolved title', 'Old Example', true],
        ], $links);
        $this->assertStringContainsString('1 active', $page);
        $this->assertSame(1, substr_count($page, 'id="alertDetailModal"'));
    }

    public function test_the_device_page_with_only_old_alerts_has_no_count_and_still_has_the_detail_window(): void
    {
        $device = $this->device($this->new);
        $this->alert($device, $this->old);

        $page = $this->devicePage($device);

        $this->assertDoesNotMatchRegularExpression('/\d+ active</', $page);
        $this->assertStringNotContainsString('No alerts for this device.', $page);
        $this->assertSame(1, substr_count($page, 'id="alertDetailModal"'));
    }

    public function test_the_detail_window_is_there_once_or_not_at_all(): void
    {
        $device = $this->device($this->new);
        $page = $this->devicePage($device);
        $this->assertStringContainsString('No alerts for this device.', $page);
        $this->assertStringNotContainsString('id="alertDetailModal"', $page);

        $this->alert($device, $this->new);
        $this->assertSame(1, substr_count($this->devicePage($device), 'id="alertDetailModal"'));
        $this->assertSame(1, substr_count($this->alertsPage(), 'id="alertDetailModal"'));
        Alert::query()->delete();
        $this->resolved($device, $this->new);
        $this->assertSame(1, substr_count($this->devicePage($device), 'id="alertDetailModal"'));
    }

    public function test_all_open_and_the_ten_last_resolved_are_shown_apart_newest_first(): void
    {
        $device = $this->device($this->new);
        // Written in another order than their times, so the order of the rows cannot stand in for it.
        foreach ([5, 12, 1, 9, 3, 11, 7, 2, 10, 4, 8, 6] as $n) {
            $this->alert($device, $this->old, ['title' => "open {$n}", 'fired_at' => now()->subHours(20 - $n)]);
            $this->resolved($device, $this->old, ['title' => "resolved {$n}", 'resolved_at' => now()->subHours(20 - $n)]);
        }

        $this->assertSame([
            ...array_map(fn ($n) => "open {$n}", range(12, 1)),
            ...array_map(fn ($n) => "resolved {$n}", range(12, 3)),
        ], $device->otherClientAlerts()->pluck('title')->all());
    }

    public function test_more_marked_alerts_read_no_more_devices_clients_tickets_or_users(): void
    {
        $device = $this->device($this->new);
        $ticket = Ticket::factory()->create(['client_id' => $this->old->id]);
        $add = fn () => $this->alert($device, $this->old, ['source' => AlertSource::Ninja, 'status' => AlertStatus::Ticketed, 'ticket_id' => $ticket->id, 'acknowledged_by' => $this->user->id]);
        $reads = function () use ($device): array {
            return array_map(function (callable $page): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $page();

                return count(preg_grep('/from ["`](assets|clients|tickets|users)["`]/', array_column(DB::getQueryLog(), 'query')));
            }, [fn () => $this->alertsPage(), fn () => $this->devicePage($device)]);
        };
        $add();
        $this->devicePage($device); // the first view stores the health score
        $one = $reads();
        array_map($add, range(1, 4));

        $this->assertSame($one, $reads());
    }

    // -- what counts for the new client -------------------------------------------------

    /** A Tactical device at the new client, with an open critical Tactical alert of the old one. */
    private function movedTacticalDevice(): Asset
    {
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        $device = $this->device($this->new);
        $agent = TacticalAsset::create(['asset_id' => $device->id, 'agent_id' => 'agent-1', 'hostname' => 'MOVED-01', 'status' => 'online', 'checks_failing' => 0, 'checks_total' => 1, 'synced_at' => now()]);
        $device->update(['tactical_asset_id' => $agent->id]);
        $this->alert($device, $this->old, ['source' => AlertSource::Tactical, 'source_alert_id' => '9001']);

        return $device->fresh();
    }

    private function ownAlert(Asset $device, array $overrides = []): Alert
    {
        return $this->alert($device, $this->new, $overrides + ['source' => AlertSource::Tactical, 'source_alert_id' => '9002', 'title' => 'New client alert title', 'message' => 'New text', 'severity' => AlertSeverity::Warning]);
    }

    private function alertsFactor(Asset $device): ?array
    {
        return collect(app(AssetHealthService::class)->compute($device->fresh())->factors)->firstWhere('key', 'alerts');
    }

    public function test_the_health_score_leaves_out_the_old_alert(): void
    {
        $device = $this->movedTacticalDevice();
        $this->assertSame(['No open alerts', 0], [$this->alertsFactor($device)['detail'], $this->alertsFactor($device)['points']]);

        $this->ownAlert($device);
        $this->assertSame('1 warning open', $this->alertsFactor($device)['detail']);
    }

    public function test_an_old_alert_alone_does_not_make_the_alert_factor_known(): void
    {
        $device = $this->device($this->new);
        $this->alert($device, $this->old);
        $this->resolved($device, $this->old);
        $this->assertNull($this->alertsFactor($device));

        $this->resolved($device, $this->new);
        $this->assertSame('No open alerts', $this->alertsFactor($device)['detail']);
    }

    public function test_the_tactical_reading_leaves_out_the_old_alert(): void
    {
        $device = $this->movedTacticalDevice();
        $insight = app(TacticalInsightService::class)->forAsset($device);
        $this->assertSame([0, []], [$insight->openAlerts, $insight->openAlertList]);

        $this->ownAlert($device);
        $this->ownAlert($device, ['source_alert_id' => '9003', 'title' => 'Newest title', 'fired_at' => now()]);
        $insight = app(TacticalInsightService::class)->forAsset($device);
        $this->assertSame(2, $insight->openAlerts);
        $this->assertSame(['Newest title', 'New client alert title'], array_column($insight->openAlertList, 'title'));
    }

    public function test_the_sources_tab_leaves_out_the_old_alert(): void
    {
        $device = $this->movedTacticalDevice();
        $page = fn () => $this->xpath($this->devicePage($device->fresh()));
        $sources = fn ($xpath) => preg_replace('/\s+/', ' ', $xpath->query("//div[@id='tab-sources']")->item(0)->textContent);

        $text = $sources($page());
        $this->assertStringContainsString('Open Tactical alerts', $text);
        $this->assertStringNotContainsString(self::OLD_TITLE, $text);
        $this->assertMatchesRegularExpression('/(Open Tactical alerts:? 0|\b0 Open Tactical alerts)/', $text);

        $this->ownAlert($device);
        $text = $sources($page());
        $this->assertStringContainsString('Open alert: New client alert title', $text);
        $this->assertStringNotContainsString(self::OLD_TITLE, $text);
        $this->assertMatchesRegularExpression('/(Open Tactical alerts:? 1|\b1 Open Tactical alerts)/', $text);
    }

    public function test_the_triage_text_leaves_out_the_old_alert(): void
    {
        $device = $this->movedTacticalDevice();
        $ticket = Ticket::factory()->create(['client_id' => $this->new->id]);
        $ticket->assets()->attach($device->id);
        $text = fn () => app(ContextBuilder::class)->buildForTicket($ticket->fresh());

        $this->assertStringContainsString('MOVED-01', $text());
        $this->assertStringNotContainsString('Active Alerts:', $text());
        $this->assertStringNotContainsString('Old client alert', $text());

        $this->ownAlert($device);
        $this->assertStringContainsString('Active Alerts: 1', $text());
        $this->assertStringContainsString('New client alert title', $text());
        $this->assertStringNotContainsString('Old client alert', $text());
    }

    /** ClientSituationContextBuilder and TriageToolExecutor both count through withCount('activeAlerts'). */
    public function test_the_two_triage_counters_leave_out_the_old_alert(): void
    {
        Setting::setValue('agent_situation_context_enabled', '1');
        $device = $this->movedTacticalDevice();
        $ticket = Ticket::factory()->create(['client_id' => $this->new->id, 'due_at' => null]);
        $posture = fn () => (new TriageToolExecutor($ticket->fresh()))->execute('get_client_security_posture', [])['open_device_alerts'];
        $situation = fn () => app(ContextBuilder::class)->buildForTicket($ticket->fresh(), includeClientSituation: true);

        $this->assertSame(0, $posture());
        $this->assertStringNotContainsString('Time-sensitive / ops', $situation());

        $this->ownAlert($device);
        $this->assertSame(1, $posture());
        $this->assertMatchesRegularExpression('/Time-sensitive \/ ops:.*\b1 (active|open|device)?.*alert/', $situation());
    }

    public function test_the_active_alerts_relation_works_lazily_eager_loaded_and_counted(): void
    {
        $device = $this->device($this->new);
        $this->alert($device, $this->old);
        $own = $this->alert($device, $this->new);
        $free = $this->alert($device, null);
        $this->resolved($device, $this->new);
        $stayed = $this->device($this->old);
        $theirs = $this->alert($stayed, $this->old);

        $this->assertSame([$own->id, $free->id], $device->activeAlerts->pluck('id')->sort()->values()->all());
        $loaded = Asset::with('activeAlerts')->orderBy('id')->get();
        $this->assertSame([[$own->id, $free->id], [$theirs->id]], $loaded->map(fn ($a) => $a->activeAlerts->pluck('id')->sort()->values()->all())->all());
        $this->assertSame([2, 1], Asset::withCount('activeAlerts')->orderBy('id')->pluck('active_alerts_count')->all());
        $this->assertSame([$device->id, $stayed->id], Asset::whereHas('activeAlerts')->orderBy('id')->pluck('id')->all());
    }

    // -- the stored health score --------------------------------------------------

    private const STORED = ['health_score' => 35, 'health_grade' => 'poor', 'health_summary_is_ai' => true];

    /** A poor stored score, computed a moment ago. */
    private function scored(array $overrides = []): Asset
    {
        $device = $this->device($this->old, $overrides + ['ninja_id' => 501, 'level_id' => 'level-501', 'is_active' => true]);
        $device->forceFill(self::STORED + [
            'health_summary' => 'Written for the old client.',
            'health_breakdown' => [],
            'health_computed_at' => now(),
        ])->saveQuietly();

        return $device->fresh();
    }

    private function assertMarkedOnly(Asset $device): void
    {
        $device = Asset::withTrashed()->findOrFail($device->id);
        $this->assertNull($device->health_computed_at);
        $this->assertSame([35, 'poor'], [$device->health_score, $device->health_grade->value]);
    }

    #[DataProvider('movers')]
    public function test_every_move_marks_the_score_out_of_date_and_keeps_it(string $mover, bool $toClient): void
    {
        $device = $this->scored();
        $this->{$mover}($device);

        $this->assertSame($toClient ? $this->new->id : null, $device->fresh()->client_id);
        $this->assertMarkedOnly($device);
    }

    public function test_a_device_that_had_no_client_is_marked_when_it_gets_one(): void
    {
        $device = $this->scored(['client_id' => null]);
        $this->form($device);

        $this->assertSame($this->new->id, $device->fresh()->client_id);
        $this->assertMarkedOnly($device);
    }

    public function test_a_client_merge_marks_every_device_of_the_removed_client(): void
    {
        $device = $this->scored();
        $retired = $this->scored(['ninja_id' => 502, 'level_id' => 'level-502']);
        $retired->delete();
        $own = $this->scored(['client_id' => $this->new->id, 'ninja_id' => 503, 'level_id' => 'level-503']);

        app(ClientService::class)->mergeClients($this->new, $this->old, $this->user->id);

        $this->assertSame($this->new->id, $device->fresh()->client_id);
        $this->assertMarkedOnly($device);
        $this->assertMarkedOnly($retired);
        $this->assertNotNull($own->fresh()->health_computed_at);
    }

    public function test_a_change_that_leaves_the_client_leaves_the_score_current(): void
    {
        $device = $this->scored(['name' => 'Name before']);
        $this->submitForm($device, $this->old->id);
        $this->assertSame('MOVED-01', $device->fresh()->name);
        $this->assertNotNull($device->fresh()->health_computed_at);
    }

    public function test_the_list_and_its_health_filter_keep_a_marked_device(): void
    {
        $device = $this->scored();
        $list = fn (): array => collect(app(AssetService::class)->getAssetList(['health' => 'unhealthy'])->items())->pluck('id')->all();
        $this->assertSame([$device->id], $list());

        $this->form($device);

        $this->assertMarkedOnly($device);
        $this->assertSame([$device->id], $list());
        $this->assertStringContainsString('Health score: 35/100 (Poor)', $this->actingAs($this->user)->get(route('assets.index', ['health' => 'unhealthy']))->assertOk()->getContent());
    }

    public function test_opening_the_device_page_computes_the_score_and_text_again(): void
    {
        $device = $this->scored();
        $this->form($device);
        $this->devicePage($device);

        $device->refresh();
        $this->assertNotNull($device->health_computed_at);
        $this->assertNotSame(35, $device->health_score);
        $this->assertStringNotContainsString('old client', $device->health_summary);
    }

    public function test_the_old_text_is_not_reused_when_the_result_is_the_same(): void
    {
        $device = $this->scored();
        $service = app(AssetHealthService::class);
        $result = $service->refresh($device);
        // An AI text for exactly this result.
        $device->forceFill(['health_summary' => 'Written for the old client.', 'health_summary_is_ai' => true])->saveQuietly();
        $service->refresh($device->fresh());
        $this->assertSame('Written for the old client.', $device->fresh()->health_summary);

        $this->form($device->fresh());
        $again = $service->refresh($device->fresh());

        $this->assertSame([$result->grade, $result->notableFactorKeys()], [$again->grade, $again->notableFactorKeys()]);
        $this->assertStringNotContainsString('old client', $device->fresh()->health_summary);
        $this->assertFalse($device->fresh()->health_summary_is_ai);
    }
}
