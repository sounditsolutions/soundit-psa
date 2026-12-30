<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use App\Support\TechnicianConfig;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * The real Tactical client runs here on a fake connection that holds a few checks,
 * merges the sent fields into them, and records every write. The rows have some of the
 * fields of Tactical's CheckSerializer (checks/serializers.py); all values are made up.
 */
class TacticalCheckEditDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const UPDATE = 'tactical_update_check';

    private const DELETE = 'tactical_delete_check';

    private const SETTINGS = 'tactical_get_alert_settings';

    private const AGENT_LIST = 'agents/agent-1/checks';

    private const POLICY_LIST = 'automation/policies/7/checks';

    /** @var array<int, array<string, mixed>> the checks Tactical holds, by id */
    private array $checks = [];

    /** @var list<array{0: string, 1: string, 2: mixed}> method, path and body of each write */
    private array $writes = [];

    /** @var list<string> */
    private array $reads = [];

    /** What a write answers: null for the normal answer. */
    private ?\Closure $writeAnswer = null;

    /** Whether a write changes the checks. */
    private bool $writeActs = true;

    /** @var array<string, \Closure> answers of a read by path, used once a write was tried */
    private array $readsAfter = [];

    /** @var array<string, \Closure> answers of a read by path, always */
    private array $readAnswers = [];

    private Client $client;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create(['name' => 'AI Actor'])->id);

        $this->client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $this->asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $this->asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'plat' => 'windows', 'status' => 'online', 'synced_at' => now()]);

        $this->checks = [
            31 => $this->row(31, ['name' => 'Update check', 'script_args' => ['-Mode', 'Check']]),
            32 => $this->row(32, ['name' => null, 'check_type' => 'ping', 'readable_desc' => 'Ping Check: gateway']),
            41 => $this->row(41, ['agent' => null, 'policy' => 7, 'name' => 'Policy check']),
            42 => $this->row(42, ['agent' => null, 'policy' => 7, 'name' => 'Second policy check']),
        ];

        $this->app->instance(TacticalClient::class, new TacticalClient(new HttpClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => HandlerStack::create(fn (RequestInterface $request): PromiseInterface => $this->answer($request)),
        ])));
    }

    /** @return array<string, mixed> */
    private function row(int $id, array $fields = []): array
    {
        return $fields + [
            'id' => $id, 'agent' => 5, 'policy' => null, 'name' => "Check {$id}", 'check_type' => 'script', 'script' => 102,
            'readable_desc' => 'Script Check: Example', 'script_args' => [], 'env_vars' => [], 'run_interval' => 0,
            'alert_severity' => 'warning', 'email_alert' => false, 'text_alert' => false, 'dashboard_alert' => false,
            'success_return_codes' => [0, 5], 'info_return_codes' => [10], 'warning_return_codes' => [20, 21],
            'assignedtasks' => [], 'check_result' => [], 'alert_template' => null,
        ];
    }

    private function answer(RequestInterface $request): PromiseInterface
    {
        $path = trim($request->getUri()->getPath(), '/');
        $id = preg_match('~^checks/(\d+)$~', $path, $match) === 1 ? (int) $match[1] : null;

        if ($request->getMethod() !== 'GET') {
            $body = json_decode((string) $request->getBody(), true);
            $this->writes[] = [$request->getMethod(), $path, $body];
            if ($this->writeActs && $id !== null) {
                if ($request->getMethod() === 'DELETE') {
                    unset($this->checks[$id]);
                } else {
                    $this->checks[$id] = array_merge($this->checks[$id], $body);
                }
            }

            return $this->writeAnswer !== null ? ($this->writeAnswer)($request) : self::respond('Script Check: Example was edited!');
        }

        $this->reads[] = $path;
        $answer = ($this->writes !== [] ? $this->readsAfter[$path] ?? null : null) ?? $this->readAnswers[$path] ?? null;
        if ($answer !== null) {
            return $answer($request);
        }

        return match (true) {
            $path === 'automation/policies' => self::respond([['id' => 7, 'name' => 'Workstations']]),
            // An agent's list holds its own checks and those of its policies.
            $path === self::AGENT_LIST => self::respond(array_values($this->checks)),
            $path === self::POLICY_LIST => self::respond(array_values(array_filter($this->checks, fn (array $check): bool => $check['policy'] === 7))),
            isset($this->checks[$id]) => self::respond($this->checks[$id]),
            default => self::respond('Not found.', 404),
        };
    }

    private static function respond(mixed $body, int $status = 200): PromiseInterface
    {
        return Create::promiseFor(new Response($status, [], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    private static function timeout(RequestInterface $request): PromiseInterface
    {
        return Create::rejectionFor(new ConnectException('synthetic timeout', $request, null, ['errno' => 28, 'request_size' => 200]));
    }

    private static function notConnected(RequestInterface $request): PromiseInterface
    {
        return Create::rejectionFor(new ConnectException('synthetic refusal', $request, null, ['errno' => 7]));
    }

    private function callTool(string $name, array $arguments, ?string $token = null): TestResponse
    {
        $token ??= McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments + ['reason' => 'Synthetic test call.']],
            ]);
    }

    /** @return array<string, mixed> */
    private function agentCheck(int $id = 31, array $more = []): array
    {
        return $more + ['client_id' => $this->client->id, 'hostname' => 'PC-01', 'confirm_hostname' => 'PC-01', 'check_id' => $id];
    }

    /** @return array<string, mixed> */
    private function policyCheck(int $id = 41, array $more = []): array
    {
        return $more + ['policy_id' => 7, 'confirm_policy_name' => 'Workstations', 'check_id' => $id];
    }

    private function text(TestResponse $response): string
    {
        return (string) $response->json('result.content.0.text');
    }

    /** @return array<string, mixed> */
    private function payload(TestResponse $response): array
    {
        return json_decode($this->text($response), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function ok(TestResponse $response): array
    {
        $this->assertNotTrue($response->json('result.isError'), $this->text($response));

        return $this->payload($response);
    }

    private function assertRefused(TestResponse $response, string $text, string $status = 'rejected'): void
    {
        $this->assertSame([], $this->writes, 'A write was sent to Tactical.');
        $this->assertTrue($response->json('result.isError'), $this->text($response));
        $this->assertStringContainsString($text, $this->text($response));
        $this->assertSame($status, $this->lastAudit()->result_status);
    }

    private function lastAudit(): TechnicianActionLog
    {
        return TechnicianActionLog::query()->latest('id')->firstOrFail();
    }

    // Edit

    public function test_an_edit_sends_only_the_given_fields_and_answers_with_the_values_read(): void
    {
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => '3600', 'email_alert' => true])));

        $this->assertSame([['PUT', 'checks/31', ['run_interval' => 3600, 'email_alert' => true]]], $this->writes);
        $this->assertTrue($answer['success']);
        $this->assertTrue($answer['verified']);
        $this->assertSame('Tactical check edited; the check was read back and has the values asked for.', $answer['message']);
        $this->assertSame([
            'check_id' => 31, 'name' => 'Update check', 'check_type' => 'script', 'run_interval' => 3600, 'alert_severity' => 'warning',
            'email_alert' => true, 'text_alert' => false, 'dashboard_alert' => false, 'script_args_count' => 2,
        ], $answer['check']);
        $this->assertSame(1, TechnicianActionLog::count());
        $this->assertSame('executed', $this->lastAudit()->result_status);
        $this->assertSame($this->client->id, $this->lastAudit()->client_id);
        $this->assertStringContainsString("Tactical check 'Update check' (id 31) of agent PC-01, asked for run_interval=3600, email_alert=true.", $this->lastAudit()->summary);
    }

    /** @return array<string, array{0: int, 1: string, 2: mixed}> */
    public static function editableFields(): array
    {
        return [
            'arguments' => [31, 'script_args', ['-Mode', 'Repair']],
            'no arguments' => [31, 'script_args', []],
            'interval' => [31, 'run_interval', 900],
            'severity' => [32, 'alert_severity', 'error'],
            'email' => [31, 'email_alert', true],
            'text' => [31, 'text_alert', true],
            'dashboard' => [31, 'dashboard_alert', true],
            'success codes' => [31, 'success_return_codes', [0, 6]],
            'info codes' => [31, 'info_return_codes', [11]],
            'warning codes' => [31, 'warning_return_codes', [22]],
            'no warning codes' => [31, 'warning_return_codes', []],
        ];
    }

    #[DataProvider('editableFields')]
    public function test_each_field_can_be_changed_alone(int $id, string $field, mixed $value): void
    {
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck($id, [$field => $value])));

        $this->assertSame([['PUT', "checks/{$id}", [$field => $value]]], $this->writes);
        $this->assertSame($value, $this->checks[$id][$field]);
        $this->assertSame([true, true], [$answer['success'], $answer['verified']]);
    }

    /** @return array<string, array{0: string, 1: list<int>}> field and the codes it has before */
    public static function returnCodeLists(): array
    {
        return ['success' => ['success_return_codes', [0, 5]], 'info' => ['info_return_codes', [10]], 'warning' => ['warning_return_codes', [20, 21]]];
    }

    /** @param list<int> $before */
    #[DataProvider('returnCodeLists')]
    public function test_a_list_of_return_codes_is_changed_alone_and_shown_before_and_after(string $field, array $before): void
    {
        $others = array_diff_key(array_column(self::returnCodeLists(), 1, 0), [$field => true]);
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, [$field => ['30', 31, 30]])));

        $this->assertSame([['PUT', 'checks/31', [$field => [30, 31]]]], $this->writes);
        $this->assertSame([$field => ['before' => $before, 'after' => [30, 31]]], $answer['return_codes']);
        $this->assertCount(2, $others);
        foreach ($others as $other => $codes) {
            $this->assertSame($codes, $this->checks[31][$other], "{$other} was not named and must stay.");
        }
        $this->assertStringContainsString("{$field}=[30,31]", $this->lastAudit()->summary);
        $this->assertSame(['30', 31, 30], McpAuditLog::query()->where('tool_name', self::UPDATE)->sole()->arguments[$field]);
    }

    /** @param list<int> $before */
    #[DataProvider('returnCodeLists')]
    public function test_an_edit_of_another_field_leaves_a_list_of_return_codes(string $field, array $before): void
    {
        $answer = $this->ok($this->callTool(self::UPDATE, $this->policyCheck(41, ['run_interval' => 900])));

        $this->assertSame([['PUT', 'checks/41', ['run_interval' => 900]]], $this->writes);
        $this->assertSame($before, $this->checks[41][$field]);
        $this->assertArrayNotHasKey('return_codes', $answer);
    }

    public function test_the_codes_shown_after_an_edit_are_the_ones_read_back(): void
    {
        $this->writeActs = false;
        $response = $this->callTool(self::UPDATE, $this->agentCheck(31, ['warning_return_codes' => [22]]));

        $this->assertFalse($this->payload($response)['success']);
        $this->assertSame(['warning_return_codes'], $this->payload($response)['differing_fields']);
        $this->assertSame(['warning_return_codes' => ['before' => [20, 21], 'after' => [20, 21]]], $this->payload($response)['return_codes']);
    }

    public function test_codes_that_could_not_be_read_back_are_unknown(): void
    {
        $this->checks[31]['info_return_codes'] = null;
        $this->readsAfter[self::AGENT_LIST] = fn (): PromiseInterface => self::respond('Server error', 500);
        $answer = $this->payload($this->callTool(self::UPDATE, $this->agentCheck(31, ['info_return_codes' => [11]])));

        $this->assertFalse($answer['verified']);
        $this->assertSame(['info_return_codes' => ['before' => 'unknown', 'after' => 'unknown']], $answer['return_codes']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unreadableCodes(): array
    {
        return ['null' => [null], 'number' => [20], 'text in the list' => [[20, 'x']], 'object' => [['a' => 20]]];
    }

    #[DataProvider('unreadableCodes')]
    public function test_codes_that_are_no_list_of_numbers_are_shown_as_unknown(mixed $stored): void
    {
        $this->checks[31]['warning_return_codes'] = $stored;
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['warning_return_codes' => [22]])));

        $this->assertSame(['warning_return_codes' => ['before' => 'unknown', 'after' => [22]]], $answer['return_codes']);
    }

    public function test_codes_the_check_already_has_are_not_sent(): void
    {
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['warning_return_codes' => [20, 21]])));

        $this->assertSame([], $this->writes);
        $this->assertTrue($answer['idempotent']);
        $this->assertSame(['warning_return_codes' => ['before' => [20, 21], 'after' => [20, 21]]], $answer['return_codes']);
    }

    public function test_an_interval_of_zero_is_accepted(): void
    {
        $this->checks[31]['run_interval'] = 900;
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 0])));

        $this->assertSame(0, $answer['check']['run_interval']);
        $this->assertSame([['PUT', 'checks/31', ['run_interval' => 0]]], $this->writes);
    }

    public function test_a_policy_check_is_edited_under_its_policy_without_a_client(): void
    {
        $this->ok($this->callTool(self::UPDATE, $this->policyCheck(41, ['dashboard_alert' => true])));

        $this->assertSame([['PUT', 'checks/41', ['dashboard_alert' => true]]], $this->writes);
        $this->assertNull($this->lastAudit()->client_id);
        $this->assertStringContainsString("of policy 'Workstations'", $this->lastAudit()->summary);
    }

    public function test_a_change_of_a_policy_check_is_logged_under_no_client_even_when_one_is_given(): void
    {
        $client = ['client_id' => $this->client->id];
        $this->ok($this->callTool(self::UPDATE, $this->policyCheck(41, $client + ['dashboard_alert' => true])));
        $this->assertNull($this->lastAudit()->client_id);

        $this->ok($this->callTool(self::DELETE, $this->policyCheck(41, $client + ['confirm_check_name' => 'Policy check'])));
        $this->assertNull($this->lastAudit()->client_id);
    }

    public function test_a_change_there_and_back_and_there_again_is_sent_each_time(): void
    {
        foreach ([900, 1800, 900, 1800] as $interval) {
            $this->assertArrayNotHasKey('idempotent', $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => $interval]))));
        }

        $this->assertSame([900, 1800, 900, 1800], array_column(array_column($this->writes, 2), 'run_interval'));
    }

    public function test_the_logged_hash_differs_by_check_and_by_change(): void
    {
        $hash = function (string $tool, array $arguments): string {
            $this->ok($this->callTool($tool, $arguments));

            return (string) $this->lastAudit()->content_hash;
        };
        $first = $hash(self::UPDATE, $this->policyCheck(41, ['run_interval' => 900]));

        $this->assertSame($first, $hash(self::UPDATE, $this->policyCheck(41, ['run_interval' => 900])));
        $this->assertSame($first, $hash(self::UPDATE, $this->policyCheck(41, ['run_interval' => 900, 'reason' => 'Another synthetic reason.'])));
        $this->assertNotSame($first, $hash(self::UPDATE, $this->policyCheck(41, ['run_interval' => 1800])));
        $this->assertNotSame($first, $hash(self::UPDATE, $this->policyCheck(42, ['run_interval' => 900])));
        $this->assertNotSame($hash(self::DELETE, $this->policyCheck(41, ['confirm_check_name' => 'Policy check'])), $hash(self::DELETE, $this->policyCheck(42, ['confirm_check_name' => 'Second policy check'])));
    }

    public function test_an_edit_the_check_already_has_is_not_sent(): void
    {
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['email_alert' => false, 'script_args' => ['-Mode', 'Check']])));

        $this->assertSame([], $this->writes);
        $this->assertSame([true, true], [$answer['success'], $answer['idempotent']]);
        $this->assertSame('The check already has these values in Tactical; no edit was sent.', $answer['message']);
        $this->assertSame([31, 'Update check', 2], [$answer['check']['check_id'], $answer['check']['name'], $answer['check']['script_args_count']]);
        $this->assertSame('blocked', $this->lastAudit()->result_status);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function valuesThatAreNotFalse(): array
    {
        return ['a number' => [['email_alert' => 0]], 'null' => [['email_alert' => null]], 'missing' => [[]]];
    }

    #[DataProvider('valuesThatAreNotFalse')]
    public function test_a_missing_or_odd_live_value_is_not_taken_for_the_value_asked_for(array $live): void
    {
        unset($this->checks[31]['email_alert']);
        $this->checks[31] += $live;
        $this->writeActs = false;
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['email_alert' => false])));

        $this->assertSame([['PUT', 'checks/31', ['email_alert' => false]]], $this->writes);
        $this->assertFalse($answer['success']);
        $this->assertSame(['email_alert'], $answer['differing_fields']);
        $this->assertSame('unknown', $answer['check']['email_alert']);
    }

    // Delete

    public function test_a_delete_is_answered_as_gone_after_the_list_was_read_again(): void
    {
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'update CHECK'])));

        $this->assertSame([['DELETE', 'checks/31', null]], $this->writes);
        $this->assertSame([self::AGENT_LIST, self::AGENT_LIST], $this->reads);
        $this->assertTrue($answer['success']);
        $this->assertTrue($answer['verified_gone']);
        $this->assertSame([31, 0], [$answer['check_id'] ?? null, $answer['assigned_tasks']]);
        $this->assertSame('Tactical check deleted; reading Tactical afterwards showed that it is gone.', $answer['message']);
        $this->assertSame(1, TechnicianActionLog::count());
        $this->assertSame('executed', $this->lastAudit()->result_status);
        $this->assertStringContainsString("'Update check' (id 31)", $this->lastAudit()->summary);
    }

    public function test_a_policy_check_is_deleted_under_its_policy(): void
    {
        $this->ok($this->callTool(self::DELETE, $this->policyCheck(41, ['confirm_check_name' => 'Policy check'])));

        $this->assertSame([['DELETE', 'checks/41', null]], $this->writes);
        $this->assertNull($this->lastAudit()->client_id);
    }

    public function test_the_readable_description_is_the_name_of_a_check_without_one(): void
    {
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(32, ['confirm_check_name' => 'Ping Check: gateway'])));

        $this->assertSame('Ping Check: gateway', $answer['check_name']);
        $this->assertCount(1, $this->writes);
    }

    public function test_the_readable_description_is_not_accepted_for_a_check_with_a_name(): void
    {
        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Script Check: Example'])), 'The typed check name does not match');
    }

    public function test_the_readable_description_is_the_name_of_a_check_whose_name_cannot_be_read(): void
    {
        $this->checks[31] = array_merge($this->checks[31], ['name' => 5]);

        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => '5'])), "The name compared is the check's name in Tactical or, when that is empty or cannot be read, its readable_desc.");
        $this->assertTrue($this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Script Check: Example'])))['verified_gone']);
    }

    public function test_a_check_without_any_name_is_not_deleted(): void
    {
        $this->checks[32]['readable_desc'] = ' ';

        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(32, ['confirm_check_name' => 'x'])), 'no name and no readable_desc that can be read');
    }

    public function test_a_blank_name_counts_as_no_name(): void
    {
        $this->checks[32]['name'] = ' ';

        $this->assertSame('Ping Check: gateway', $this->ok($this->callTool(self::DELETE, $this->agentCheck(32, ['confirm_check_name' => 'Ping Check: gateway'])))['check_name']);
    }

    public function test_spaces_around_a_name_are_not_part_of_it(): void
    {
        $this->checks[31]['name'] = ' Update check ';

        $this->assertSame('Update check', $this->payload($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])))['check_name'] ?? 'refused');
    }

    public function test_the_device_can_be_named_by_its_asset_id(): void
    {
        $device = ['client_id' => $this->client->id, 'asset_id' => $this->asset->id, 'confirm_hostname' => 'PC-01', 'check_id' => 31];
        $this->callTool(self::UPDATE, $device + ['run_interval' => 900]);
        $this->callTool(self::DELETE, $device + ['confirm_check_name' => 'Update check']);

        $this->assertSame([['PUT', 'checks/31', ['run_interval' => 900]], ['DELETE', 'checks/31', null]], $this->writes);
    }

    public function test_a_refused_call_for_a_device_is_logged_under_its_client(): void
    {
        foreach ([[self::UPDATE, ['run_interval' => 900]], [self::DELETE, ['confirm_check_name' => 'Update check']]] as [$tool, $more]) {
            $this->assertRefused($this->callTool($tool, $this->agentCheck(99, $more)), 'Check id 99 is not in the checks');
            $this->assertSame([$tool, $this->client->id], [$tool, $this->lastAudit()->client_id]);
        }
    }

    public function test_a_delete_without_a_typed_check_name_is_refused(): void
    {
        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(31)), 'The typed check name does not match');
        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => null])), 'The typed check name does not match');
        $this->assertRefused($this->callTool(self::DELETE, $this->policyCheck(41)), 'The typed check name does not match');
    }

    public function test_a_wrong_check_name_is_refused_before_the_number_of_tasks_is_told(): void
    {
        $this->assertRefused($this->deleteWithTasks(2, ['confirm_check_name' => 'Other check']), 'The typed check name does not match');
    }

    /** @return array<string, array{0: string}> */
    public static function partsOfAName(): array
    {
        return ['start' => ['Second'], 'end' => ['policy check'], 'middle' => ['policy'], 'name and more' => ['Second policy check 2']];
    }

    #[DataProvider('partsOfAName')]
    public function test_only_the_whole_check_name_is_accepted(string $typed): void
    {
        $this->assertRefused($this->callTool(self::DELETE, $this->policyCheck(42, ['confirm_check_name' => $typed])), 'The typed check name does not match');
    }

    /** @param array<string, mixed> $more */
    private function deleteWithTasks(int $tasks, array $more = []): TestResponse
    {
        $this->checks[31]['assignedtasks'] = array_map(fn (int $id): array => ['id' => $id], $tasks === 0 ? [] : range(1, $tasks));

        return $this->callTool(self::DELETE, $this->agentCheck(31, $more + ['confirm_check_name' => 'Update check']));
    }

    public function test_a_check_with_tasks_is_not_deleted_until_their_number_is_typed(): void
    {
        $this->assertRefused($this->deleteWithTasks(2), '2 task(s) are assigned to this check');
        $this->assertStringContainsString('confirm_task_count', $this->lastAudit()->summary);
        $this->assertArrayHasKey(31, $this->checks);

        $answer = $this->ok($this->deleteWithTasks(2, ['confirm_task_count' => 2]));

        $this->assertSame([['DELETE', 'checks/31', null]], $this->writes);
        $this->assertTrue($answer['verified_gone']);
        $this->assertSame(2, $answer['assigned_tasks']);
        $this->assertStringContainsString('2 task(s) were assigned to this check', $answer['message']);
        $this->assertStringContainsString('2 task(s) were assigned', $this->lastAudit()->summary);
    }

    /** @return array<string, array{0: mixed}> */
    public static function wrongTaskCounts(): array
    {
        return [
            'lower' => [1], 'higher' => [3], 'zero' => [0], 'null' => [null], 'empty' => [''], 'yes' => [true],
            'words' => ['two'], 'fraction' => [2.5], 'number then text' => ['2 tasks'], 'list' => [[2]],
        ];
    }

    #[DataProvider('wrongTaskCounts')]
    public function test_a_wrong_number_of_tasks_is_refused(mixed $typed): void
    {
        $this->assertRefused($this->deleteWithTasks(2, ['confirm_task_count' => $typed]), '2 task(s) are assigned to this check');
    }

    public function test_a_number_of_tasks_that_changed_is_refused_with_the_new_number(): void
    {
        $this->assertRefused($this->deleteWithTasks(2), '2 task(s) are assigned to this check');
        $this->assertRefused($this->deleteWithTasks(3, ['confirm_task_count' => 2]), '3 task(s) are assigned to this check');
        $this->assertRefused($this->deleteWithTasks(0, ['confirm_task_count' => 2]), 'No tasks are assigned to this check. To delete the check, repeat the call');
        $this->assertStringNotContainsString('leaves them', $this->lastAudit()->summary);
        $this->assertRefused($this->deleteWithTasks(0, ['confirm_task_count' => null]), 'No tasks are assigned to this check. To delete the check, repeat the call');
    }

    public function test_a_check_of_a_policy_needs_the_number_of_tasks_too(): void
    {
        $this->checks[41]['assignedtasks'] = [['id' => 1]];

        $this->assertRefused($this->callTool(self::DELETE, $this->policyCheck(41, ['confirm_check_name' => 'Policy check'])), '1 task(s) are assigned to this check');
        $answer = $this->ok($this->callTool(self::DELETE, $this->policyCheck(41, ['confirm_check_name' => 'Policy check', 'confirm_task_count' => 1])));
        $this->assertArrayNotHasKey(41, $this->checks);
        $this->assertSame([41, 1], [$answer['check_id'] ?? null, $answer['assigned_tasks']]);
        $this->assertStringContainsString('Before the delete, 1 task(s) were assigned to this check.', $answer['message']);
    }

    public function test_the_number_of_tasks_can_be_typed_as_text(): void
    {
        $this->assertSame(2, $this->ok($this->deleteWithTasks(2, ['confirm_task_count' => '2']))['assigned_tasks']);
    }

    public function test_a_check_without_tasks_can_be_deleted_with_the_number_zero(): void
    {
        $this->assertSame(0, $this->ok($this->deleteWithTasks(0, ['confirm_task_count' => 0]))['assigned_tasks']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unreadableTasks(): array
    {
        return ['missing' => ['missing'], 'null' => [null], 'text' => ['2'], 'number' => [2], 'object' => [['id' => 1]]];
    }

    #[DataProvider('unreadableTasks')]
    public function test_a_check_whose_tasks_cannot_be_read_is_not_deleted(mixed $tasks): void
    {
        $this->checks[31]['assignedtasks'] = $tasks;
        if ($tasks === 'missing') {
            unset($this->checks[31]['assignedtasks']);
        }

        foreach ([[], ['confirm_task_count' => 0], ['confirm_task_count' => 1]] as $typed) {
            $this->assertRefused(
                $this->callTool(self::DELETE, $this->agentCheck(31, $typed + ['confirm_check_name' => 'Update check'])),
                'did not say readably how many tasks are assigned',
            );
        }
    }

    public function test_an_empty_list_after_the_delete_counts_only_with_a_404_for_the_check(): void
    {
        $this->checks = [31 => $this->checks[31]];
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));

        $this->assertTrue($answer['verified_gone']);
        $this->assertSame('checks/31', end($this->reads));
    }

    /** @return array<string, array{0: \Closure}> */
    public static function answersThatAreNo404(): array
    {
        return [
            'an error' => [fn (): PromiseInterface => self::respond('busy', 500)],
            'JSON text' => [fn (): PromiseInterface => self::respond('ok')],
            'not JSON' => [fn (): PromiseInterface => Create::promiseFor(new Response(200, [], '<html></html>'))],
            'another check' => [fn (): PromiseInterface => self::respond(['id' => 32])],
            'no answer' => [fn (RequestInterface $request): PromiseInterface => self::timeout($request)],
        ];
    }

    #[DataProvider('answersThatAreNo404')]
    public function test_an_empty_list_and_no_404_for_the_check_do_not_count_as_gone(\Closure $check): void
    {
        $this->readsAfter = [self::AGENT_LIST => fn (): PromiseInterface => self::respond([]), 'checks/31' => $check];
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));

        $this->assertFalse($answer['verified_gone']);
        $this->assertStringContainsString('It is not known whether the check is gone, because reading Tactical afterwards gave no clear answer.', $answer['message']);
    }

    /** @return array<string, array{0: \Closure}> */
    public static function listsReadAsEmpty(): array
    {
        return [
            'an empty list' => [fn (): PromiseInterface => self::respond([])],
            'not JSON' => [fn (): PromiseInterface => Create::promiseFor(new Response(200, [], '<html></html>'))],
        ];
    }

    #[DataProvider('listsReadAsEmpty')]
    public function test_after_a_list_read_as_empty_the_check_itself_settles_the_delete(\Closure $list): void
    {
        $arguments = $this->agentCheck(31, ['confirm_check_name' => 'Update check']);
        $this->readsAfter = [self::AGENT_LIST => $list, 'checks/31' => fn (): PromiseInterface => self::respond(['id' => 31])];
        $there = $this->ok($this->callTool(self::DELETE, $arguments));

        $this->assertSame([false, false, 'Tactical reported no error for the delete. Reading Tactical afterwards showed that the check was still there. Read the list again before trying again.'], [$there['success'], $there['verified_gone'], $there['message']]);
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);

        $this->writes = [];
        $this->checks[31] = $this->row(31, ['name' => 'Update check']);
        $this->readsAfter['checks/31'] = fn (): PromiseInterface => self::respond('Not found.', 404);
        $gone = $this->ok($this->callTool(self::DELETE, $arguments));

        $this->assertSame([true, true, 'Tactical check deleted; reading Tactical afterwards showed that it is gone.'], [$gone['success'], $gone['verified_gone'], $gone['message']]);
        $this->assertSame('executed', $this->lastAudit()->result_status);
    }

    public function test_an_empty_list_before_a_change_is_told_apart_from_a_list_without_the_check(): void
    {
        $this->checks = [];

        $this->assertRefused($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])), "Tactical's answer for the checks of agent PC-01 was empty or could not be read, so check id 31 could not be verified.");
    }

    /** @return array<string, array{0: \Closure}> */
    public static function unreadableLists(): array
    {
        return [
            'not JSON' => [fn (): PromiseInterface => Create::promiseFor(new Response(200, [], '<html></html>'))],
            'JSON text' => [fn (): PromiseInterface => self::respond('ok')],
            'an object' => [fn (): PromiseInterface => self::respond(['results' => []])],
            'a row without an id' => [fn (): PromiseInterface => self::respond([['name' => 'Other']])],
            'an object with a check in it' => [fn (): PromiseInterface => self::respond(['31' => ['id' => 31, 'agent' => 5, 'policy' => null]])],
            'an object with another check in it' => [fn (): PromiseInterface => self::respond(['32' => ['id' => 32, 'agent' => 5, 'policy' => null]])],
            'a good row and one without an id' => [fn (): PromiseInterface => self::respond([['id' => 32, 'agent' => 5, 'policy' => null], ['name' => 'Other']])],
            'a row that is no check' => [fn (): PromiseInterface => self::respond(['x'])],
            'an error' => [fn (): PromiseInterface => self::respond('busy', 500)],
            'no answer' => [fn (RequestInterface $request): PromiseInterface => self::timeout($request)],
        ];
    }

    #[DataProvider('unreadableLists')]
    public function test_after_a_delete_an_unreadable_list_does_not_count_as_gone(\Closure $list): void
    {
        $this->readsAfter = [self::AGENT_LIST => $list, 'checks/31' => fn (): PromiseInterface => self::respond('busy', 500)];
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));

        $this->assertFalse($answer['success']);
        $this->assertFalse($answer['verified_gone']);
        $this->assertStringContainsString('It is not known whether the check is gone, because reading Tactical afterwards gave no clear answer.', $answer['message']);
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);
    }

    #[DataProvider('unreadableLists')]
    public function test_after_an_edit_an_unreadable_list_is_said(\Closure $list): void
    {
        $this->readsAfter = [self::AGENT_LIST => $list];
        $answer = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])));

        $this->assertFalse($answer['success']);
        $this->assertArrayNotHasKey('check', $answer);
        $this->assertSame('Tactical reported no error for the edit, and the check could not be read back. It is not known whether the edit was made. Read the check before trying again.', $answer['message']);
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);
    }

    #[DataProvider('unreadableLists')]
    public function test_nothing_is_sent_when_the_checks_cannot_be_read_first(\Closure $list): void
    {
        $this->readAnswers = [self::AGENT_LIST => $list];

        foreach ([[self::UPDATE, ['run_interval' => 900]], [self::DELETE, ['confirm_check_name' => 'Update check']]] as [$tool, $more]) {
            $response = $this->callTool($tool, $this->agentCheck(31, $more));
            $this->assertSame([], $this->writes);
            $this->assertTrue($response->json('result.isError'));
            $this->assertStringContainsString('No change was sent.', $this->text($response));
        }
    }

    #[DataProvider('unreadableLists')]
    public function test_an_unreadable_list_of_a_policy_is_said_before_and_after_a_change(\Closure $list): void
    {
        $edit = $this->policyCheck(41, ['run_interval' => 900]);
        $delete = $this->policyCheck(41, ['confirm_check_name' => 'Policy check']);

        $this->readAnswers = [self::POLICY_LIST => $list];
        foreach ([[self::UPDATE, $edit], [self::DELETE, $delete]] as [$tool, $arguments]) {
            $response = $this->callTool($tool, $arguments);
            $this->assertSame([], $this->writes);
            $this->assertTrue($response->json('result.isError'));
            $this->assertStringContainsString('No change was sent.', $this->text($response));
        }

        $this->readAnswers = [];
        $this->readsAfter = [self::POLICY_LIST => $list, 'checks/41' => fn (): PromiseInterface => self::respond('busy', 500)];
        $this->assertStringContainsString('It is not known whether the edit was made.', $this->ok($this->callTool(self::UPDATE, $edit))['message']);

        $this->writes = [];
        $this->assertStringContainsString('It is not known whether the check is gone', $this->ok($this->callTool(self::DELETE, $delete))['message']);
        $this->assertCount(1, $this->writes);
    }

    public function test_a_failed_first_read_is_logged_as_an_error_and_an_unreadable_one_as_refused(): void
    {
        foreach ([['error', fn (): PromiseInterface => self::respond('busy', 500)], ['rejected', fn (): PromiseInterface => self::respond('ok')]] as [$status, $list]) {
            $this->readAnswers = [self::AGENT_LIST => $list];
            foreach ([[self::UPDATE, ['run_interval' => 900]], [self::DELETE, ['confirm_check_name' => 'Update check']]] as [$tool, $more]) {
                $response = $this->callTool($tool, $this->agentCheck(31, $more));
                $this->assertSame([$tool, $status], [$tool, $this->lastAudit()->result_status]);
                if ($status === 'rejected') {
                    $this->assertStringContainsString('The checks of agent PC-01 did not come back from Tactical as a readable list', $this->text($response));
                }
            }
        }
        $this->assertSame([], $this->writes);
    }

    // A write without a clear answer

    /** @return array<string, array{0: \Closure}> */
    public static function unclearAnswers(): array
    {
        return [
            'timeout' => [fn (RequestInterface $request): PromiseInterface => self::timeout($request)],
            'gateway timeout' => [fn (): PromiseInterface => self::respond('timeout', 504)],
            'request timeout' => [fn (): PromiseInterface => self::respond('timeout', 408)],
            'server error' => [fn (): PromiseInterface => self::respond('busy', 500)],
        ];
    }

    #[DataProvider('unclearAnswers')]
    public function test_a_write_without_a_clear_answer_is_settled_by_the_read(\Closure $writeAnswer): void
    {
        $this->writeAnswer = $writeAnswer;

        $edit = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])));
        $this->assertTrue($edit['success']);
        $this->assertStringContainsString('Tactical did not confirm the edit. The check was read back and has the values asked for.', $edit['message']);
        $this->assertSame('executed', $this->lastAudit()->result_status);

        $delete = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));
        $this->assertTrue($delete['verified_gone']);
        $this->assertStringContainsString('Tactical did not confirm the delete. Reading Tactical afterwards showed that the check is gone.', $delete['message']);
        $this->assertSame('executed', $this->lastAudit()->result_status);
    }

    #[DataProvider('unclearAnswers')]
    public function test_a_write_without_a_clear_answer_or_a_read_is_an_unknown_outcome(\Closure $writeAnswer): void
    {
        $this->writeAnswer = $writeAnswer;
        $this->readsAfter = [self::AGENT_LIST => fn (RequestInterface $request): PromiseInterface => self::timeout($request)];

        $edit = $this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900]));
        $this->assertTrue($edit->json('result.isError'));
        $this->assertStringContainsString('It is not known whether the edit was made.', $this->text($edit));
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);

        $this->writes = [];
        $delete = $this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check']));
        $this->assertTrue($delete->json('result.isError'));
        $this->assertStringContainsString('It is not known whether the check is gone, because reading Tactical afterwards gave no clear answer.', $this->text($delete));
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);
    }

    public function test_an_unknown_outcome_of_a_delete_names_the_assigned_tasks(): void
    {
        $this->writeAnswer = fn (RequestInterface $request): PromiseInterface => self::timeout($request);
        $this->readsAfter = [self::AGENT_LIST => fn (RequestInterface $request): PromiseInterface => self::timeout($request)];

        $delete = $this->deleteWithTasks(2, ['confirm_task_count' => 2]);

        $this->assertTrue($delete->json('result.isError'));
        $answer = $this->payload($delete);
        $this->assertSame($answer['message'], $answer['error']);
        $this->assertStringContainsString('Before the delete, 2 task(s) were assigned to this check.', $answer['error']);
    }

    public function test_a_connection_that_never_opened_is_settled_by_the_read(): void
    {
        $this->writeActs = false;
        $this->writeAnswer = fn (RequestInterface $request): PromiseInterface => self::notConnected($request);

        $edit = $this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900]));
        $this->assertTrue($edit->json('result.isError'));
        $this->assertStringContainsString('did not have the value asked for in: run_interval.', $this->text($edit));

        $this->writes = [];
        $delete = $this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check']));
        $this->assertTrue($delete->json('result.isError'));
        $this->assertStringContainsString('Reading Tactical afterwards showed that the check was still there.', $this->text($delete));
    }

    public function test_a_write_that_changed_nothing_is_not_a_success(): void
    {
        $this->writeActs = false;

        $edit = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900, 'email_alert' => false])));
        $this->assertFalse($edit['success']);
        $this->assertSame('Tactical reported no error for the edit. When the check was read back, it did not have the value asked for in: run_interval. Read the check again before trying again.', $edit['message']);
        $this->assertSame(['run_interval'], $edit['differing_fields']);
        $this->assertSame(0, $edit['check']['run_interval']);
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);

        $delete = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));
        $this->assertFalse($delete['success']);
        $this->assertSame('Tactical reported no error for the delete. Reading Tactical afterwards showed that the check was still there. Read the list again before trying again.', $delete['message']);
        $this->assertSame('executed_unverified', $this->lastAudit()->result_status);
    }

    public function test_a_refusal_by_tactical_is_an_error_without_a_second_read(): void
    {
        $this->writeActs = false;
        $this->writeAnswer = fn (): PromiseInterface => self::respond('No permission', 403);

        foreach ([[self::UPDATE, ['run_interval' => 900], 'edit'], [self::DELETE, ['confirm_check_name' => 'Update check'], 'delete']] as [$tool, $more, $word]) {
            $this->reads = [];
            $response = $this->callTool($tool, $this->agentCheck(31, $more));
            $this->assertTrue($response->json('result.isError'));
            $this->assertStringContainsString("Tactical check {$word} failed: Tactical API key lacks permission", $this->text($response));
            $this->assertSame([self::AGENT_LIST], $this->reads);
            $this->assertSame('error', $this->lastAudit()->result_status);
        }
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: string}> */
    public static function otherRefusals(): array
    {
        return [
            'edit, bad request' => [self::UPDATE, ['run_interval' => 900], 400, 'Tactical check edit failed'],
            'edit, not found' => [self::UPDATE, ['run_interval' => 900], 404, 'Tactical check edit failed'],
            'delete, bad request' => [self::DELETE, ['confirm_check_name' => 'Update check'], 400, 'Tactical check delete failed'],
        ];
    }

    #[DataProvider('otherRefusals')]
    public function test_other_refusals_by_tactical_are_errors_without_a_second_read(string $tool, array $more, int $status, string $text): void
    {
        $this->writeActs = false;
        $this->writeAnswer = fn (): PromiseInterface => self::respond('no', $status);
        $response = $this->callTool($tool, $this->agentCheck(31, $more));

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString($text, $this->text($response));
        $this->assertSame([self::AGENT_LIST], $this->reads);
        $this->assertSame('error', $this->lastAudit()->result_status);
    }

    public function test_a_404_for_the_delete_is_settled_by_the_list(): void
    {
        $this->writeAnswer = fn (): PromiseInterface => self::respond('Not found.', 404);
        $answer = $this->ok($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])));

        $this->assertTrue($answer['verified_gone']);
        $this->assertStringContainsString('Tactical did not confirm the delete.', $answer['message']);
        $this->assertSame('executed', $this->lastAudit()->result_status);
    }

    // Refusals: nothing is sent

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function refusedForBoth(): array
    {
        $cases = [];
        foreach ([self::UPDATE => ['run_interval' => 900], self::DELETE => ['confirm_check_name' => 'Update check']] as $tool => $more) {
            $agent = $more + ['client_id' => '{client}', 'hostname' => 'PC-01', 'confirm_hostname' => 'PC-01', 'check_id' => 31];
            $policy = $more + ['policy_id' => 7, 'confirm_policy_name' => 'Workstations', 'check_id' => 41];
            $cases += [
                "{$tool}: policy check under an agent" => [$tool, ['check_id' => 41] + $agent, 'comes from automation policy id 7, not from this agent. Changing or deleting it would do so on every device'],
                "{$tool}: agent check under a policy" => [$tool, ['check_id' => 31] + $policy, 'Check id 31 is not in the checks Tactical lists for policy'],
                "{$tool}: unknown check" => [$tool, ['check_id' => 99] + $agent, 'Check id 99 is not in the checks Tactical lists for agent PC-01'],
                "{$tool}: no check id" => [$tool, ['check_id' => 0] + $agent, 'check_id must be a positive integer'],
                "{$tool}: wrong hostname typed" => [$tool, ['confirm_hostname' => 'PC-02'] + $agent, 'The typed hostname does not match'],
                "{$tool}: no hostname typed" => [$tool, ['confirm_hostname' => ''] + $agent, 'The typed hostname does not match'],
                "{$tool}: wrong policy name typed" => [$tool, ['confirm_policy_name' => 'Servers'] + $policy, 'The typed policy name does not match'],
                "{$tool}: both targets" => [$tool, $policy + $agent, 'Name exactly one target'],
                "{$tool}: no target" => [$tool, $more + ['check_id' => 31], 'policy_id, asset_id, or hostname is required'],
                "{$tool}: agent without a client" => [$tool, array_diff_key($agent, ['client_id' => 1]), 'client_id is required for a check on an agent'],
                "{$tool}: device of another client" => [$tool, ['client_id' => '{other}'] + $agent, 'belongs to a different client'],
                "{$tool}: no reason" => [$tool, ['reason' => ' '] + $agent, 'reason is required'],
                "{$tool}: a field that is not accepted" => [$tool, ['timeout' => 5] + $agent, "Not accepted by {$tool}: timeout."],
                "{$tool}: a Tactical agent id" => [$tool, ['agent_id' => 'agent-1'] + $agent, 'upstream Tactical identifiers are not accepted'],
            ];
        }

        return $cases + [
            'a field to edit in a delete' => [self::DELETE, $agent + ['run_interval' => 900], 'Not accepted by tactical_delete_check: run_interval.'],
        ];
    }

    #[DataProvider('refusedForBoth')]
    public function test_a_wrong_target_or_argument_is_refused(string $tool, array $arguments, string $text): void
    {
        $ids = ['{client}' => $this->client->id, '{other}' => Client::factory()->create()->id];
        $arguments = array_map(fn (mixed $value): mixed => is_string($value) ? $ids[$value] ?? $value : $value, $arguments);

        $this->assertRefused($this->callTool($tool, $arguments), $text);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusedEdits(): array
    {
        return [
            'nothing to change' => [[], 'At least one of these is required'],
            'script' => [['script_name' => 'Other'], 'Not accepted by tactical_update_check: script_name.'],
            'name' => [['name' => 'Other'], 'Not accepted by tactical_update_check: name.'],
            'check name of a delete' => [['run_interval' => 900, 'confirm_check_name' => 'Update check'], 'Not accepted by tactical_update_check: confirm_check_name.'],
            'number of tasks of a delete' => [['run_interval' => 900, 'confirm_task_count' => 0], 'Not accepted by tactical_update_check: confirm_task_count.'],
            'environment' => [['env_vars' => ['A=b']], 'Not accepted by tactical_update_check: env_vars.'],
            'arguments that are no list' => [['script_args' => 'x'], 'script_args must be a list of strings.'],
            'negative interval' => [['run_interval' => -1], 'run_interval must be a whole number of seconds, 0 or more.'],
            'unknown severity' => [['check_id' => 32, 'alert_severity' => 'critical'], 'alert_severity must be one of: info, warning, error.'],
            'email that is no boolean' => [['email_alert' => 'false'], 'email_alert must be a boolean.'],
            'text that is no boolean' => [['text_alert' => 0], 'text_alert must be a boolean.'],
            'dashboard that is no boolean' => [['dashboard_alert' => null], 'dashboard_alert must be a boolean.'],
            'arguments of a ping check' => [['check_id' => 32, 'script_args' => ['x']], 'only on a script check'],
            'success codes that are no list' => [['success_return_codes' => 1], 'success_return_codes must be a list of non-negative integers.'],
            'info codes with a key' => [['info_return_codes' => ['a' => 1]], 'info_return_codes must be a list of non-negative integers.'],
            'a negative warning code' => [['warning_return_codes' => [1, -1]], 'warning_return_codes must be a list of non-negative integers.'],
            'warning codes that are null' => [['warning_return_codes' => null], 'warning_return_codes must be a list of non-negative integers.'],
            'success codes of a ping check' => [['check_id' => 32, 'success_return_codes' => [0]], 'success_return_codes can be changed only on a script check'],
            'info codes of a ping check' => [['check_id' => 32, 'info_return_codes' => [1]], 'info_return_codes can be changed only on a script check'],
            'warning codes of a ping check' => [['check_id' => 32, 'warning_return_codes' => [1]], 'warning_return_codes can be changed only on a script check'],
            'hidden value' => [['script_args' => ['-Token', '[REDACTED:credential]']], 'A mark that stands for a hidden value'],
            'hidden arguments' => [['script_args' => ['[task script args withheld]']], 'nothing was changed'],
        ];
    }

    #[DataProvider('refusedEdits')]
    public function test_a_wrong_edit_is_refused(array $more, string $text): void
    {
        $this->assertRefused($this->callTool(self::UPDATE, $this->agentCheck(31, $more)), $text);
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function severityByType(): array
    {
        return [
            'ping' => ['ping', true], 'service' => ['winsvc', true], 'event log' => ['eventlog', true],
            'script' => ['script', false], 'disk' => ['diskspace', false], 'CPU' => ['cpuload', false], 'memory' => ['memory', false], 'unknown' => ['other', false], 'yes' => [true, false],
        ];
    }

    #[DataProvider('severityByType')]
    public function test_a_severity_is_changed_only_where_tactical_reads_it(mixed $type, bool $accepted): void
    {
        $this->checks[31]['check_type'] = $type;
        $response = $this->callTool(self::UPDATE, $this->agentCheck(31, ['alert_severity' => 'info']));

        $accepted
            ? $this->assertSame('info', $this->ok($response)['check']['alert_severity'])
            : $this->assertRefused($response, 'alert_severity has an effect only on a ping, service or event log check');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function scriptOnlyFields(): array
    {
        return [
            'arguments' => ['script_args', ['x']], 'success codes' => ['success_return_codes', [1]],
            'info codes' => ['info_return_codes', [1]], 'warning codes' => ['warning_return_codes', [1]],
        ];
    }

    #[DataProvider('scriptOnlyFields')]
    public function test_a_script_field_is_refused_when_the_type_of_the_check_is_no_text(string $field, mixed $value): void
    {
        $this->checks[31]['check_type'] = true;

        $this->assertRefused($this->callTool(self::UPDATE, $this->agentCheck(31, [$field => $value])), "{$field} can be changed only on a script check");
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function rowsWithoutAProvedOwner(): array
    {
        return [
            'no policy field' => [[], ['policy']],
            'policy of another type' => [['policy' => 'x'], []],
            'no agent field' => [[], ['agent']],
            'neither agent nor policy' => [['agent' => null], []],
            'agent zero' => [['agent' => 0], []],
            'agent of another type' => [['agent' => 'x'], []],
        ];
    }

    #[DataProvider('rowsWithoutAProvedOwner')]
    public function test_a_check_whose_owner_is_not_shown_is_refused(array $fields, array $missing): void
    {
        $this->checks[31] = array_diff_key(array_merge($this->checks[31], $fields), array_flip($missing));

        $this->assertRefused($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])), 'does not show that check id 31 belongs to agent PC-01 itself');
    }

    public function test_a_row_of_another_policy_is_refused_under_a_policy(): void
    {
        $this->readAnswers = [self::POLICY_LIST => fn (): PromiseInterface => self::respond([$this->row(41, ['agent' => null, 'policy' => 8])])];

        $this->assertRefused($this->callTool(self::UPDATE, $this->policyCheck(41, ['run_interval' => 900])), 'does not show that check id 41 belongs to');
    }

    public function test_the_kill_switch_stops_all_three(): void
    {
        Setting::setValue('technician_kill_switch', '1');
        $this->assertTrue(TechnicianConfig::killSwitchEngaged());

        $this->assertRefused($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])), 'kill-switch', 'blocked');
        $this->assertRefused($this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check'])), 'kill-switch', 'blocked');
        $this->assertRefused($this->callTool(self::SETTINGS, []), 'kill-switch', 'blocked');
        $this->assertSame([], $this->reads);
    }

    // What is shown and kept

    public function test_script_arguments_are_in_no_answer_and_no_audit(): void
    {
        $this->checks[31]['script_args'] = ['zebra-old-7431'];
        $response = $this->callTool(self::UPDATE, $this->agentCheck(31, ['script_args' => ['zebra-new-7431', 'two']]));

        $this->assertSame(2, $this->ok($response)['check']['script_args_count']);
        $this->assertSame(['zebra-new-7431', 'two'], $this->checks[31]['script_args']);
        $kept = $this->text($response).json_encode(TechnicianActionLog::all()).json_encode(McpAuditLog::all());
        $this->assertStringNotContainsString('zebra', $kept);
        $this->assertStringContainsString('script_args (2, withheld)', $this->lastAudit()->summary);
    }

    public function test_script_arguments_of_a_wrong_shape_are_in_no_answer_and_no_log(): void
    {
        $response = $this->callTool(self::UPDATE, $this->agentCheck(31, ['script_args' => 'zebra-text-7431']));

        $this->assertRefused($response, 'script_args must be a list of strings.');
        $this->assertStringNotContainsString('zebra', $this->text($response).json_encode(TechnicianActionLog::all()).json_encode(McpAuditLog::all()));
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', self::UPDATE)->sole()->arguments['script_args_count']);
    }

    public function test_a_missing_severity_is_unknown_and_a_null_one_is_null(): void
    {
        $this->checks[31]['alert_severity'] = null;
        $this->assertNull($this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])))['check']['alert_severity']);

        unset($this->checks[31]['alert_severity']);
        $this->assertSame('unknown', $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 1800])))['check']['alert_severity']);
    }

    public function test_the_call_log_keeps_the_check_id_the_typed_name_and_the_typed_number_of_tasks(): void
    {
        $this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Update check', 'confirm_task_count' => 2]));
        $arguments = McpAuditLog::query()->where('tool_name', self::DELETE)->sole()->arguments;

        $this->assertSame(31, $arguments['check_id']);
        $this->assertSame('Update check', $arguments['confirm_check_name']);
        $this->assertSame(2, $arguments['confirm_task_count']);
        $this->callTool(self::UPDATE, $this->agentCheck(32, ['run_interval' => 900]));
        $this->assertSame(32, McpAuditLog::query()->where('tool_name', self::UPDATE)->sole()->arguments['check_id']);
    }

    public function test_a_credential_in_a_check_name_is_hidden(): void
    {
        $this->checks[31]['name'] = 'Check password=Example-Pass-7431';
        $edit = $this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900]));
        $delete = $this->callTool(self::DELETE, $this->agentCheck(31, ['confirm_check_name' => 'Check password=Example-Pass-7431']));

        $this->assertStringContainsString('[REDACTED', $this->ok($edit)['check']['name']);
        $this->assertStringContainsString('[REDACTED', $this->ok($delete)['check_name']);
        $this->assertStringNotContainsString('Example-Pass-7431', $this->text($edit).$this->text($delete).json_encode(TechnicianActionLog::all()).json_encode(McpAuditLog::all()));
    }

    public function test_a_check_without_a_readable_name_is_shown_with_an_empty_name(): void
    {
        $this->checks[31] = array_merge($this->checks[31], ['name' => 5, 'readable_desc' => null]);

        $this->assertSame('', $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['run_interval' => 900])))['check']['name']);
    }

    public function test_malformed_values_are_not_shown_as_off(): void
    {
        $this->checks[31] = array_merge($this->checks[31], ['check_type' => 5, 'alert_severity' => 'loud', 'text_alert' => 0, 'dashboard_alert' => null, 'script_args' => null]);
        $this->checks[31]['run_interval'] = -1;
        $check = $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['email_alert' => true])))['check'];

        foreach (['check_type', 'alert_severity', 'text_alert', 'dashboard_alert', 'run_interval', 'script_args_count'] as $field) {
            $this->assertSame('unknown', $check[$field], $field);
        }
        $this->assertTrue($check['email_alert']);
    }

    /** @return array<string, array{0: string, 1: mixed, 2: string}> */
    public static function valuesOfAnotherType(): array
    {
        return [
            'interval as text' => ['run_interval', '900', 'run_interval'], 'interval as a fraction' => ['run_interval', 900.5, 'run_interval'],
            'severity yes' => ['alert_severity', true, 'alert_severity'],
            'arguments as an object' => ['script_args', ['a' => '-x'], 'script_args_count'], 'arguments as text' => ['script_args', '-x', 'script_args_count'],
        ];
    }

    #[DataProvider('valuesOfAnotherType')]
    public function test_a_value_of_another_type_is_shown_as_unknown(string $field, mixed $stored, string $shown): void
    {
        $this->checks[31][$field] = $stored;

        $this->assertSame('unknown', $this->ok($this->callTool(self::UPDATE, $this->agentCheck(31, ['email_alert' => true])))['check'][$shown]);
    }

    public function test_the_tool_descriptions_state_the_rules_that_hold(): void
    {
        $tools = array_column(\App\Services\Mcp\StaffTacticalAdminToolExecutor::definitions(), null, 'name');
        $edit = json_encode($tools[self::UPDATE], JSON_THROW_ON_ERROR);
        $delete = json_encode($tools[self::DELETE], JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('Exit code 0 passes even when it is not listed here, unless it is in the info or warning list.', $edit);
        $this->assertStringContainsString('their number must be typed in confirm_task_count. Without it, or with another number, the call is refused and the refusal gives the number.', $delete);
        $this->assertStringContainsString('When it is given for a check without tasks, it must be 0.', $delete);
    }

    // The alert settings

    /** @return array<string, array{0: array<string, string>, 1: array{0: string, 1: string}, 2: array{0: string, 1: string}, 3: array{0: string, 1: string}}> */
    public static function alertSettings(): array
    {
        $none = 'default (nothing is stored)';
        $bad = 'default (the stored value is empty or not a known one)';
        $all = fn (string $minimum, string $auto, string $ticket): array => [
            'tactical_alert_min_severity' => $minimum, 'tactical_auto_ticket' => $auto, 'tactical_auto_ticket_min_severity' => $ticket,
        ];

        return [
            'nothing stored' => [[], ['warning', $none], ['off', $none], ['error', $none]],
            'stored' => [$all('error', '1', 'warning'), ['error', 'stored'], ['on', 'stored'], ['warning', 'stored']],
            'stored, the other way' => [$all('info', '0', ' INFO '), ['info', 'stored'], ['off', 'stored'], ['info', 'stored']],
            'stored as the defaults' => [$all('warning', '0', 'error'), ['warning', 'stored'], ['off', 'stored'], ['error', 'stored']],
            'the long word for info' => [$all('informational', '1', 'informational'), ['info', 'stored'], ['on', 'stored'], ['info', 'stored']],
            'empty' => [$all('', '', ''), ['warning', $bad], ['off', $bad], ['error', $bad]],
            'not known' => [$all('Error', 'false', 'loud'), ['warning', $bad], ['on', 'stored'], ['error', $bad]],
        ];
    }

    #[DataProvider('alertSettings')]
    public function test_the_alert_settings_that_take_effect_are_shown_with_their_source(array $stored, array $minimum, array $auto, array $ticket): void
    {
        foreach ($stored as $key => $value) {
            Setting::setValue($key, $value);
        }
        $answer = $this->ok($this->callTool(self::SETTINGS, []));

        $this->assertSame($minimum, array_values($answer['minimum_alert_severity']));
        $this->assertSame($auto, array_values($answer['auto_ticket']));
        $this->assertSame($ticket, array_values($answer['auto_ticket_minimum_severity']));
        $this->assertSame(['success', 'minimum_alert_severity', 'auto_ticket', 'auto_ticket_minimum_severity', 'note'], array_keys($answer));
        $this->assertSame('An alert below minimum_alert_severity is dropped before the auto-ticket settings are looked at. auto_ticket_minimum_severity has no effect while auto_ticket is off.', $answer['note']);
        $this->assertSame([], $this->reads);
        $this->assertSame([], $this->writes);
        $this->assertSame(['executed', null, 'Read the PSA settings for Tactical alerts.'], [$this->lastAudit()->result_status, $this->lastAudit()->client_id, $this->lastAudit()->summary]);
    }

    #[DataProvider('alertSettings')]
    public function test_the_settings_shown_are_the_ones_the_alert_service_uses(array $stored, array $minimum, array $auto, array $ticket): void
    {
        foreach ($stored as $key => $value) {
            Setting::setValue($key, $value);
        }
        $levels = ['info' => 1, 'warning' => 2, 'error' => 3];

        foreach ($levels as $severity => $level) {
            $payload = json_decode((string) file_get_contents(base_path('tests/Fixtures/tactical/alert_failure.json')), true);
            $alert = app(\App\Services\Tactical\TacticalAlertService::class)->handleAlertFailure(['severity' => $severity, 'alert_id' => 9000 + $level] + $payload);

            $this->assertSame($level >= $levels[$minimum[0]], $alert !== null, "{$severity}: alert");
            $this->assertSame($alert !== null && $auto[0] === 'on' && $level >= $levels[$ticket[0]], $alert?->ticket_id !== null, "{$severity}: ticket");
        }
    }

    // Who gets the tools

    public function test_no_token_has_the_tools_without_a_grant_by_name(): void
    {
        $tools = [self::UPDATE, self::DELETE, self::SETTINGS];
        $group = array_column(McpToolRegistry::groups()['tactical_admin']['tools'], 'name');
        $this->assertSame($tools, array_values(array_intersect($group, $tools)));

        $relatives = array_values(array_diff($group, $tools));
        foreach (['full surface' => McpConfig::rotateStaffToken(), 'the rest of the family' => McpConfig::rotateStaffToken(allowedTools: $relatives, label: 'opsbot')] as $case => $token) {
            $listed = array_column($this->withHeaders(['Authorization' => 'Bearer '.$token])
                ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])->json('result.tools'), 'name');
            $this->assertNotSame([], $listed, $case);
            $this->assertSame([], array_intersect($tools, $listed), $case);

            foreach ($tools as $tool) {
                $response = $this->callTool($tool, $this->agentCheck(31, ['run_interval' => 900]), $token);
                $this->assertTrue($response->json('result.isError') === true || $response->json('error') !== null, "{$case}: {$tool}");
            }
        }
        $this->assertSame([], $this->writes);
        $this->assertSame([], $this->reads);
        $this->assertSame(0, TechnicianActionLog::count());
    }

    public function test_a_granted_token_sees_the_tools_with_their_required_arguments(): void
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [self::UPDATE, self::DELETE, self::SETTINGS], label: 'opsbot');
        $listed = collect($this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])->json('result.tools'))->keyBy('name');

        $this->assertSame(['reason', 'check_id'], $listed[self::UPDATE]['inputSchema']['required']);
        $this->assertSame(['reason', 'check_id', 'confirm_check_name'], $listed[self::DELETE]['inputSchema']['required']);
        $this->assertSame(['reason'], $listed[self::SETTINGS]['inputSchema']['required']);
        $this->assertStringContainsString('readable_desc', $listed[self::DELETE]['inputSchema']['properties']['confirm_check_name']['description']);
    }
}
