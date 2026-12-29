<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalReadOnlyToolset;
use App\Services\Triage\TriageToolDefinitions;
use App\Support\McpConfig;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The rows have some of the fields of Tactical's CheckSerializer
 * (checks/serializers.py); all values are made up.
 */
class TacticalDeviceCheckSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'tactical_get_device_checks';

    private const FIELDS = ['check_id', 'policy_id', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert'];

    private const ROW = [
        'id' => 31, 'agent' => 5, 'policy' => null, 'name' => 'Example check', 'check_type' => 'ping', 'run_interval' => 0,
        'alert_severity' => 'warning', 'email_alert' => false, 'text_alert' => true, 'dashboard_alert' => false, 'check_result' => [],
    ];

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>> the seven fields of each check in the answer
     */
    private function read(array $rows): array
    {
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic');
        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create([
            'asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online',
            'client_name' => 'Acme', 'site_name' => 'Main', 'synced_at' => now(),
        ]);
        $this->app->instance(TacticalClient::class, new TacticalClient(new HttpClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => fn () => Create::promiseFor(new Response(200, [], json_encode($rows, JSON_THROW_ON_ERROR))),
        ])));

        $response = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => self::TOOL, 'arguments' => ['client_id' => $client->id, 'hostname' => 'PC-01']],
            ]);
        $text = (string) $response->json('result.content.0.text');
        $this->assertNotTrue($response->json('result.isError'), $text);

        return array_map(
            fn (array $check): array => Arr::only($check, self::FIELDS),
            json_decode($text, true, flags: JSON_THROW_ON_ERROR)['checks'],
        );
    }

    public function test_each_check_shows_its_id_its_policy_and_its_alert_settings(): void
    {
        $policyCheck = ['id' => 41, 'agent' => null, 'policy' => 7, 'run_interval' => 3600, 'alert_severity' => null, 'email_alert' => true, 'text_alert' => false, 'dashboard_alert' => false] + self::ROW;

        $this->assertSame([
            ['check_id' => 31, 'policy_id' => null, 'run_interval' => 0, 'alert_severity' => 'warning', 'email_alert' => false, 'text_alert' => true, 'dashboard_alert' => false],
            ['check_id' => 41, 'policy_id' => 7, 'run_interval' => 3600, 'alert_severity' => null, 'email_alert' => true, 'text_alert' => false, 'dashboard_alert' => false],
        ], $this->read([self::ROW, $policyCheck]));
    }

    public function test_missing_values_are_unknown_and_not_off(): void
    {
        $row = Arr::except(self::ROW, ['id', 'policy', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert']);

        $this->assertSame([array_fill_keys(self::FIELDS, 'unknown')], $this->read([$row]));
    }

    /** @return array<string, array{0: mixed}> */
    public static function malformed(): array
    {
        return ['text' => ['x'], 'number as text' => ['0'], 'negative' => [-1], 'list' => [[]], 'fraction' => [1.5]];
    }

    public function test_zero_is_no_id(): void
    {
        $check = $this->read([['id' => 0, 'policy' => 0] + self::ROW])[0];

        $this->assertSame(['unknown', 'unknown'], [$check['check_id'], $check['policy_id']]);
    }

    #[DataProvider('malformed')]
    public function test_malformed_values_are_unknown_and_not_off(mixed $value): void
    {
        $row = array_fill_keys(['id', 'policy', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert'], $value) + self::ROW;

        $this->assertSame([array_fill_keys(self::FIELDS, 'unknown')], $this->read([$row]));
    }

    public function test_yes_is_no_severity(): void
    {
        $this->assertSame('unknown', $this->read([['alert_severity' => true] + self::ROW])[0]['alert_severity']);
    }

    public function test_null_is_a_value_only_for_the_policy_and_the_severity(): void
    {
        $row = array_fill_keys(['id', 'policy', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert'], null) + self::ROW;

        $this->assertSame([['policy_id' => null, 'alert_severity' => null] + array_fill_keys(self::FIELDS, 'unknown')], array_map(
            fn (array $check): array => ['policy_id' => $check['policy_id'], 'alert_severity' => $check['alert_severity']] + $check,
            $this->read([$row]),
        ));
    }

    public function test_only_the_staff_description_names_the_fields(): void
    {
        $staff = array_column(TacticalReadOnlyToolset::definitions(), 'description', 'name')[self::TOOL];
        $triage = array_column(TriageToolDefinitions::tacticalTools(), 'description', 'name')[self::TOOL];

        foreach (self::FIELDS as $field) {
            $this->assertStringContainsString($field, $staff);
            $this->assertStringNotContainsString($field, $triage);
        }
        $this->assertStringContainsString('not that it is off', $staff);
    }
}
