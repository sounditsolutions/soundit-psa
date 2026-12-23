<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Support\CreatesMappedTacticalAgents;
use Tests\TestCase;

/**
 * tactical_list_audit_log and tactical_list_debug_log: reads of Tactical's own logs.
 *
 * TacticalClient builds its own Guzzle client, which Http::fake() cannot see, so the
 * Tactical traffic goes to a handler here that records every request.
 *
 * Row keys are the producer's serializer fields (tacticalrmm@271759af,
 * api/tacticalrmm/logs/serializers.py and models.py, fields="__all__"). The audit
 * handler pages as Django's Paginator.get_page does: a page past the end is the last
 * page again. Every value is synthetic. The debug row shape comes from that source
 * only; it has not been seen on a real server.
 */
class TacticalLogReadToolsTest extends TestCase
{
    use CreatesMappedTacticalAgents;
    use RefreshDatabase;

    private const AUDIT = 'tactical_list_audit_log';

    private const DEBUG = 'tactical_list_debug_log';

    private const FROM = '2026-01-10T00:00:00Z';

    private const TO = '2026-01-11T00:00:00Z';

    /** @var list<array{method: string, uri: string, body: array<string, mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-01-12T12:00:00Z'));

        Setting::setValue('tactical_api_url', 'https://tactical.invalid');
        Setting::setEncrypted('tactical_api_key', 'test-key');
        $this->tactical(fn (): Response => new Response(500));
    }

    /** @param  \Closure(array<string, mixed>): Response  $answer */
    private function tactical(\Closure $answer): void
    {
        $this->requests = [];
        // HandlerStack::create() keeps Guzzle's own http_errors behaviour.
        $stack = HandlerStack::create(function (RequestInterface $request) use ($answer) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $this->requests[] = ['method' => $request->getMethod(), 'uri' => (string) $request->getUri(), 'body' => $body];

            return Create::promiseFor($answer($body));
        });
        $this->app->instance(TacticalClient::class, new TacticalClient(
            new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://tactical.invalid/']),
        ));
    }

    /** @param  list<array<string, mixed>>  $rows  Newest first. */
    private function auditServer(array $rows): void
    {
        $this->tactical(function (array $body) use ($rows): Response {
            $size = $body['pagination']['rowsPerPage'];
            $page = min($body['pagination']['page'], max(1, (int) ceil(count($rows) / $size)));

            return new Response(200, [], json_encode([
                'audit_logs' => array_slice($rows, ($page - 1) * $size, $size),
                'total' => count($rows),
            ]));
        });
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function debugServer(array $rows): void
    {
        $this->tactical(fn (): Response => new Response(200, [], json_encode($rows)));
    }

    /** @return array<string, mixed> */
    private function auditRow(int $id, string $at = '2026-01-10T12:00:00.123456Z', array $over = []): array
    {
        return $over + [
            'id' => $id,
            'entry_time' => $at,
            'ip_address' => '192.0.2.10',
            'site' => null,
            'username' => 'tech-one',
            'agent' => null,
            'agent_id' => null,
            'action' => 'modify',
            'object_type' => 'automatedtask',
            'before_value' => null,
            'after_value' => null,
            'message' => 'tech-one modified automatedtask Example Task',
            'debug_info' => ['ip' => '192.0.2.10'],
        ];
    }

    /** @return array<string, mixed> */
    private function debugRow(int $id, string $at = '2026-01-10T12:00:00.123456Z', array $over = []): array
    {
        return $over + [
            'id' => $id,
            'entry_time' => $at,
            'agent' => 'PC-01',
            'log_level' => 'error',
            'log_type' => 'scripting',
            'message' => 'PC-01 timed out running script.',
        ];
    }

    /** @return list<array<string, mixed>> $count rows, newest first, all at $at. */
    private function auditRows(int $count, string $at = '2026-01-10T12:00:00Z'): array
    {
        return array_map(fn (int $id): array => $this->auditRow($id, $at), range($count, 1));
    }

    private function token(array $tools): string
    {
        return McpConfig::rotateStaffToken(allowedTools: $tools, label: 'opsbot');
    }

    private function callTool(string $tool, array $arguments = [], ?string $token = null): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token([$tool]))])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => $arguments],
            ]);
    }

    /** @return array<string, mixed> */
    private function read(string $tool, array $arguments = []): array
    {
        $response = $this->callTool($tool, $arguments + ['from' => self::FROM, 'to' => self::TO]);

        return json_decode((string) $response->json('result.content.0.text'), true)
            ?? ['error' => (string) $response->json('result.content.0.text')];
    }

    /** @return array{client: Client, asset: Asset} */
    private function device(string $hostname, string $agentId): array
    {
        $client = Client::factory()->create();
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => $hostname]);
        $this->createMappedTacticalAgent(['asset_id' => $asset->id, 'agent_id' => $agentId, 'hostname' => $hostname, 'synced_at' => now()]);

        return ['client' => $client, 'asset' => $asset];
    }

    /** @return array<string, array{0: string}> */
    public static function tools(): array
    {
        return ['audit' => [self::AUDIT], 'debug' => [self::DEBUG]];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function serve(string $tool, array $rows): void
    {
        $tool === self::AUDIT ? $this->auditServer($rows) : $this->debugServer($rows);
    }

    /** @return array<string, mixed> */
    private function row(string $tool, int $id, string $at): array
    {
        return $tool === self::AUDIT ? $this->auditRow($id, $at) : $this->debugRow($id, $at);
    }

    #[DataProvider('tools')]
    public function test_from_is_included_and_to_is_excluded(string $tool): void
    {
        $this->serve($tool, [
            $this->row($tool, 4, '2026-01-11T00:00:00Z'),
            $this->row($tool, 3, '2026-01-10T23:59:59.999999Z'),
            $this->row($tool, 2, '2026-01-10T00:00:00Z'),
            $this->row($tool, 1, '2026-01-09T23:59:59.999999Z'),
        ]);

        $result = $this->read($tool);

        $this->assertSame([3, 2], array_column($result['entries'], 'id'));
        $this->assertSame(2, $result['count']);
        $this->assertTrue($result['complete']);
        $this->assertSame([], $result['incomplete_reasons']);
        Http::assertNothingSent();
    }

    public function test_the_window_is_compared_as_an_instant_whatever_the_offset(): void
    {
        $this->auditServer([$this->auditRow(2, '2026-01-10T20:00:00Z'), $this->auditRow(1, '2026-01-10T19:59:59Z')]);

        $result = $this->read(self::AUDIT, ['from' => '2026-01-10T12:00:00-08:00', 'to' => '2026-01-10T13:00:00-08:00']);

        $this->assertSame([2], array_column($result['entries'], 'id'));
        $this->assertSame('2026-01-10T20:00:00.000000Z', $result['from']);
    }

    public function test_the_audit_read_sends_whole_days_back_rounded_up_plus_one(): void
    {
        $this->auditServer([]);

        $result = $this->read(self::AUDIT);

        // 2.5 days back: 3 whole days, plus one.
        $this->assertSame([[
            'method' => 'PATCH',
            'uri' => 'https://tactical.invalid/logs/audit/',
            'body' => [
                'timeFilter' => 4,
                'pagination' => ['sortBy' => 'id', 'descending' => true, 'rowsPerPage' => 100, 'page' => 1],
            ],
        ]], $this->requests);
        $this->assertSame(0, $result['count']);
        $this->assertTrue($result['complete']);
        $this->assertStringContainsString('does not mean nothing ran', $result['note']);
    }

    public function test_audit_paging_stops_by_total(): void
    {
        // All newer than the window, so only the total can end the walk.
        $this->auditServer($this->auditRows(250, '2026-01-11T06:00:00Z'));

        $result = $this->read(self::AUDIT);

        $this->assertSame([1, 2, 3], array_column(array_column(array_column($this->requests, 'body'), 'pagination'), 'page'));
        $this->assertSame([], $result['entries']);
        $this->assertTrue($result['complete']);
    }

    public function test_an_exact_multiple_of_the_page_size_does_not_ask_for_a_page_past_the_end(): void
    {
        $this->auditServer($this->auditRows(200, '2026-01-11T06:00:00Z'));

        $this->assertTrue($this->read(self::AUDIT)['complete']);
        $this->assertCount(2, $this->requests);
    }

    public function test_audit_paging_stops_once_a_whole_page_is_older_than_the_window(): void
    {
        $this->auditServer([...$this->auditRows(5), ...$this->auditRows(500, '2026-01-09T06:00:00Z')]);

        $result = $this->read(self::AUDIT);

        $this->assertCount(2, $this->requests);
        $this->assertSame(5, $result['count']);
        $this->assertTrue($result['complete']);
    }

    public function test_the_audit_page_cap_gives_complete_false(): void
    {
        $this->auditServer($this->auditRows(4001, '2026-01-11T06:00:00Z'));

        $result = $this->read(self::AUDIT);

        $this->assertCount(40, $this->requests);
        $this->assertSame([], $result['entries']);
        $this->assertFalse($result['complete']);
        $this->assertSame(['page_cap'], $result['incomplete_reasons']);
        $this->assertStringStartsWith('INCOMPLETE', $result['note']);
        $this->assertStringNotContainsString('does not mean nothing ran', $result['note']);
    }

    public function test_the_audit_time_cap_gives_complete_false(): void
    {
        $this->tactical(function (): Response {
            $this->travel(20)->seconds();

            return new Response(200, [], json_encode(['audit_logs' => $this->auditRows(100, '2026-01-11T06:00:00Z'), 'total' => 1000]));
        });

        $result = $this->read(self::AUDIT);

        $this->assertCount(3, $this->requests);
        $this->assertFalse($result['complete']);
        $this->assertSame(['time_cap'], $result['incomplete_reasons']);
    }

    #[DataProvider('tools')]
    public function test_the_limit_gives_complete_false_and_keeps_the_newest(string $tool): void
    {
        $this->serve($tool, array_map(fn (int $id): array => $this->row($tool, $id, '2026-01-10T12:00:00Z'), range(3, 1)));

        $cut = $this->read($tool, ['limit' => 2]);
        $this->assertSame([3, 2], array_column($cut['entries'], 'id'));
        $this->assertFalse($cut['complete']);
        $this->assertSame(['limit'], $cut['incomplete_reasons']);

        $exact = $this->read($tool, ['limit' => 3]);
        $this->assertSame(3, $exact['count']);
        $this->assertTrue($exact['complete']);
    }

    #[DataProvider('tools')]
    public function test_the_limit_defaults_to_50_and_is_at_most_200(string $tool): void
    {
        $this->serve($tool, array_map(fn (int $id): array => $this->row($tool, $id, '2026-01-10T12:00:00Z'), range(300, 1)));

        $this->assertSame(50, $this->read($tool)['count']);
        $this->assertSame(200, $this->read($tool, ['limit' => 5000])['count']);
    }

    public function test_1000_debug_rows_that_do_not_reach_from_give_complete_false(): void
    {
        $rows = array_map(fn (int $id): array => $this->debugRow($id, '2026-01-11T06:00:00Z'), range(1000, 1));

        $this->debugServer($rows);
        $result = $this->read(self::DEBUG);
        $this->assertSame([], $result['entries']);
        $this->assertFalse($result['complete']);
        $this->assertSame(['server_cap'], $result['incomplete_reasons']);
        $this->assertStringContainsString('only gives its newest 1000', $result['note']);

        $this->debugServer([...array_slice($rows, 0, 999), $this->debugRow(1, '2026-01-09T23:00:00Z')]);
        $this->assertTrue($this->read(self::DEBUG)['complete'], '1000 rows that reach past from show the whole window');

        $this->debugServer(array_slice($rows, 0, 999));
        $this->assertTrue($this->read(self::DEBUG)['complete'], 'under 1000 rows is everything the server had');
    }

    public function test_an_asset_and_the_filters_are_sent_to_the_audit_log(): void
    {
        ['client' => $client, 'asset' => $asset] = $this->device('PC-01', 'agent-one');
        $over = ['agent' => 'PC-01', 'agent_id' => 'agent-one', 'action' => 'execute_command', 'object_type' => 'agent'];
        $this->auditServer([$this->auditRow(1, over: $over)]);

        $result = $this->read(self::AUDIT, [
            'client_id' => $client->id, 'asset_id' => $asset->id, 'action' => 'execute_command', 'object_type' => 'agent',
        ]);

        $this->assertSame('PC-01', $result['entries'][0]['agent']);
        $body = $this->requests[0]['body'];
        $this->assertSame(['agent-one'], $body['agentFilter']);
        $this->assertSame(['execute_command'], $body['actionFilter']);
        $this->assertSame(['agent'], $body['objectFilter']);
    }

    public function test_an_asset_and_the_filters_are_sent_to_the_debug_log(): void
    {
        ['client' => $client, 'asset' => $asset] = $this->device('PC-01', 'agent-one');
        $this->debugServer([$this->debugRow(1)]);

        $result = $this->read(self::DEBUG, [
            'client_id' => $client->id, 'asset_id' => $asset->id, 'log_type' => 'scripting', 'log_level' => 'error',
        ]);

        $this->assertSame(1, $result['count']);
        $this->assertSame([[
            'method' => 'PATCH',
            'uri' => 'https://tactical.invalid/logs/debug/',
            'body' => ['agentFilter' => 'agent-one', 'logTypeFilter' => 'scripting', 'logLevelFilter' => 'error'],
        ]], $this->requests);
    }

    #[DataProvider('tools')]
    public function test_a_bad_device_scope_is_refused_before_any_call(string $tool): void
    {
        ['asset' => $asset] = $this->device('PC-01', 'agent-one');
        ['client' => $other] = $this->device('PC-02', 'agent-two');
        $this->serve($tool, []);

        $scopes = [
            'belongs to a different client' => ['client_id' => $other->id, 'asset_id' => $asset->id],
            'client_id is required with asset_id' => ['asset_id' => $asset->id],
            'client_id is used only with asset_id' => ['client_id' => $other->id],
            'is not a positive integer' => ['client_id' => 'garbage'],
            'asset_id must be a positive integer' => ['client_id' => $other->id, 'asset_id' => 'garbage'],
        ];
        foreach ($scopes as $message => $scope) {
            $this->assertStringContainsString($message, (string) ($this->read($tool, $scope)['error'] ?? ''));
        }
        $this->assertSame([], $this->requests);
    }

    public function test_values_that_must_never_leave_are_absent_from_the_whole_audit_answer(): void
    {
        $this->auditServer([
            $this->auditRow(4, over: [
                'action' => 'execute_command', 'object_type' => 'agent', 'agent' => 'PC-01', 'agent_id' => 'agent-one',
                'after_value' => 'MARKER-COMMAND', 'message' => 'tech-one issued cmd command on PC-01.',
            ]),
            $this->auditRow(3, over: [
                'before_value' => ['id' => 81, 'name' => 'MARKER-BEFORE', 'enabled' => true, 'MARKER KEY' => 1],
                'after_value' => ['id' => 81, 'name' => 'MARKER-AFTER', 'enabled' => true, 'env' => ['MARKER-NESTED']],
                'ip_address' => 'MARKER-IP',
                'site' => ['name' => 'MARKER-SITE'],
                'debug_info' => ['ip' => 'MARKER-IP', 'body' => 'MARKER-BODY', 'headers' => ['X' => 'MARKER-HEADER']],
            ]),
            $this->auditRow(2, over: [
                'action' => 'url_action', 'object_type' => 'agent',
                'message' => 'tech-one ran url action: https://hook.invalid/MARKER-URL on Agent: PC-01',
            ]),
            $this->auditRow(1, over: ['message' => 'tech-one modified script password=MARKER-MESSAGE']),
        ]);

        $response = $this->callTool(self::AUDIT, ['from' => self::FROM, 'to' => self::TO]);
        $this->assertStringNotContainsString('MARKER', (string) $response->getContent());

        $entries = json_decode((string) $response->json('result.content.0.text'), true)['entries'];
        $this->assertCount(4, $entries);
        $keys = ['id', 'entry_time', 'username', 'agent', 'action', 'object_type', 'object_id', 'changed_fields', 'message', 'details_withheld'];
        foreach ($entries as $entry) {
            $this->assertSame($keys, array_keys($entry));
        }

        $this->assertTrue($entries[0]['details_withheld']);
        $this->assertNull($entries[0]['object_id']);
        $this->assertSame([], $entries[0]['changed_fields']);

        $this->assertSame(81, $entries[1]['object_id']);
        $this->assertSame(['name', 'env'], $entries[1]['changed_fields']);
        $this->assertStringContainsString('tech-one modified automatedtask Example Task', $entries[1]['message']);

        $this->assertStringContainsString('The URL is withheld', $entries[2]['message']);
        $this->assertFalse($entries[2]['details_withheld']);

        $this->assertStringContainsString('[REDACTED:credential]', $entries[3]['message']);
    }

    public function test_object_id_falls_back_to_before_value_and_is_an_integer_or_null(): void
    {
        $this->auditServer([
            $this->auditRow(2, over: ['action' => 'delete', 'before_value' => ['id' => 81]]),
            $this->auditRow(1, over: ['after_value' => ['id' => 'MARKER-ID']]),
        ]);

        $entries = $this->read(self::AUDIT)['entries'];

        $this->assertSame([81, null], array_column($entries, 'object_id'));
        $this->assertSame([true, true], array_column($entries, 'details_withheld'), 'a value on either side counts');
    }

    public function test_at_most_30_changed_field_names_are_returned(): void
    {
        $fields = array_map(fn (int $n): string => 'field_'.$n, range(1, 40));
        $this->auditServer([$this->auditRow(1, over: [
            'before_value' => array_fill_keys($fields, 1),
            'after_value' => array_fill_keys($fields, 2),
        ])]);

        $this->assertSame(array_slice($fields, 0, 30), $this->read(self::AUDIT)['entries'][0]['changed_fields']);
    }

    public function test_a_secret_shape_in_a_debug_message_is_redacted_and_the_message_is_capped(): void
    {
        $token = str_repeat('Ab1', 14);
        $this->debugServer([
            $this->debugRow(3, over: ['message' => "Request failed: Authorization Bearer {$token} for PC-01"]),
            // The cap falls inside this one: it must be recognised before the cut.
            $this->debugRow(2, over: ['message' => str_repeat('x ', 490).$token]),
            $this->debugRow(1, over: ['message' => str_repeat('long ', 1000), 'extra' => 'MARKER-EXTRA']),
        ]);

        $response = $this->callTool(self::DEBUG, ['from' => self::FROM, 'to' => self::TO]);
        $raw = (string) $response->getContent();
        $this->assertStringNotContainsString(substr($token, 0, 12), $raw);
        $this->assertStringNotContainsString('MARKER', $raw);

        $entries = json_decode((string) $response->json('result.content.0.text'), true)['entries'];
        $this->assertSame(['id', 'entry_time', 'agent', 'log_level', 'log_type', 'message'], array_keys($entries[0]));
        $this->assertStringContainsString('[REDACTED:credential]', $entries[0]['message']);
        $this->assertStringContainsString('for PC-01', $entries[0]['message']);
        $this->assertLessThan(1200, mb_strlen($entries[2]['message']));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function wrongShapes(): array
    {
        $cases = [];
        foreach (['empty body' => '', 'html' => '<html>Sign in</html>', 'null' => 'null', 'empty object' => '{}', 'scalar' => '"ok"'] as $name => $body) {
            $cases["audit {$name}"] = [self::AUDIT, $body];
            $cases["debug {$name}"] = [self::DEBUG, $body];
        }

        return $cases + [
            'audit bare list' => [self::AUDIT, '[]'],
            'audit rows not a list' => [self::AUDIT, '{"audit_logs":{},"total":0}'],
            'audit row not an object' => [self::AUDIT, '{"audit_logs":[1],"total":1}'],
            'audit without total' => [self::AUDIT, '{"audit_logs":[]}'],
            'audit fewer rows than total' => [self::AUDIT, '{"audit_logs":[],"total":3}'],
            'debug envelope' => [self::DEBUG, '{"results":[]}'],
            'debug row not an object' => [self::DEBUG, '[[]]'],
        ];
    }

    #[DataProvider('wrongShapes')]
    public function test_a_wrong_shape_is_an_error_not_an_empty_list(string $tool, string $body): void
    {
        $this->tactical(fn (): Response => new Response(200, [], $body));

        $result = $this->read($tool);

        $this->assertSame(['error'], array_keys($result));
        $this->assertStringContainsString('unexpected shape', $result['error']);
    }

    #[DataProvider('tools')]
    public function test_a_row_that_cannot_be_read_is_an_error(string $tool): void
    {
        $good = $this->row($tool, 1, '2026-01-10T12:00:00Z');
        $bad = [
            'no time' => ['entry_time' => null] + $good,
            'no zone' => ['entry_time' => '2026-01-10T12:00:00'] + $good,
            'words' => ['entry_time' => 'yesterday'] + $good,
            'text id' => ['id' => '1'] + $good,
            'missing key' => array_diff_key($good, ['message' => 1]),
        ];
        foreach ($bad as $case => $row) {
            $this->serve($tool, [$row]);
            $this->assertStringContainsString('unexpected shape', $this->read($tool)['error'] ?? '', $case);
        }
    }

    public function test_a_debug_row_with_no_agent_arrives_without_that_key_and_is_still_read(): void
    {
        $this->debugServer([array_diff_key($this->debugRow(1), ['agent' => 1])]);

        $result = $this->read(self::DEBUG);

        $this->assertSame(1, $result['count'] ?? null);
        $this->assertNull($result['entries'][0]['agent']);
    }

    public function test_a_row_outside_the_filters_sent_is_an_error(): void
    {
        ['client' => $client, 'asset' => $asset] = $this->device('PC-01', 'agent-one');
        $this->auditServer([$this->auditRow(1, over: ['agent' => 'PC-02', 'agent_id' => 'agent-two'])]);
        $this->assertStringContainsString('unexpected shape', $this->read(self::AUDIT, ['client_id' => $client->id, 'asset_id' => $asset->id])['error'] ?? '');

        $this->debugServer([$this->debugRow(1, over: ['log_level' => 'info'])]);
        $this->assertStringContainsString('unexpected shape', $this->read(self::DEBUG, ['log_level' => 'error'])['error'] ?? '');
    }

    #[DataProvider('tools')]
    public function test_an_upstream_failure_reports_status_and_class_only(string $tool): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $line) use (&$logged): void {
            $logged[] = $line->message.' '.json_encode(array_map(fn (mixed $v): mixed => is_object($v) ? $v::class : $v, $line->context));
        });
        $this->tactical(fn (): Response => new Response(403, [], json_encode(['detail' => 'MARKER-BODY'])));

        $result = $this->read($tool);

        $this->assertSame([
            'error' => 'Tactical '.($tool === self::AUDIT ? 'audit' : 'debug').' log query failed',
            'status' => 403,
            'class' => class_basename(TacticalClientException::class),
        ], $result);
        $this->assertNotSame([], $logged);
        $this->assertStringNotContainsString('MARKER', implode("\n", $logged));
    }

    #[DataProvider('tools')]
    public function test_a_bad_window_or_filter_is_refused_before_any_call(string $tool): void
    {
        $this->serve($tool, []);
        $cases = [
            'no from' => [['to' => self::TO], 'from is required'],
            'no to' => [['from' => self::FROM], 'to is required'],
            'from without a zone' => [['from' => '2026-01-10T00:00:00', 'to' => self::TO], 'from is required'],
            'to without a zone' => [['from' => self::FROM, 'to' => '2026-01-11T00:00:00'], 'to is required'],
            'date only' => [['from' => '2026-01-10', 'to' => self::TO], 'from is required'],
            'words' => [['from' => 'yesterday', 'to' => self::TO], 'from is required'],
            'no such day' => [['from' => '2025-11-31T00:00:00Z', 'to' => self::TO], 'from is required'],
            'to equals from' => [['from' => self::FROM, 'to' => self::FROM], 'to must be after from'],
            'over 7 days' => [['from' => '2026-01-04T23:59:59Z', 'to' => '2026-01-12T00:00:00Z'], 'at most 7 days'],
            'over 90 days back' => [['from' => '2025-10-14T11:59:59Z', 'to' => '2025-10-15T00:00:00Z'], 'at most 90 days back'],
            'from in the future' => [['from' => '2026-01-13T00:00:00Z', 'to' => '2026-01-14T00:00:00Z'], 'in the future'],
            'unknown filter value' => [['from' => self::FROM, 'to' => self::TO, ($tool === self::AUDIT ? 'action' : 'log_type') => 'nonsense'], 'must be one of'],
        ];
        foreach ($cases as $case => [$arguments, $message]) {
            $text = (string) $this->callTool($tool, $arguments)->json('result.content.0.text');
            $this->assertStringContainsString($message, $text, $case);
        }
        $this->assertSame([], $this->requests);
    }

    public function test_a_window_of_exactly_7_days_and_a_start_exactly_90_days_back_are_accepted(): void
    {
        $this->auditServer([]);
        $this->travelTo(CarbonImmutable::parse('2026-01-12T12:00:00Z'));

        $this->assertTrue($this->read(self::AUDIT, ['from' => '2026-01-05T00:00:00Z', 'to' => '2026-01-12T00:00:00Z'])['complete']);
        $this->assertTrue($this->read(self::AUDIT, ['from' => '2025-10-14T12:00:00Z', 'to' => '2025-10-15T00:00:00Z'])['complete']);
    }

    public function test_a_window_still_open_is_answered_up_to_now(): void
    {
        $this->auditServer([]);

        $this->assertSame('2026-01-12T12:00:00.000000Z', $this->read(self::AUDIT, ['to' => '2026-01-13T00:00:00Z'])['to']);
    }

    #[DataProvider('tools')]
    public function test_a_token_without_the_grant_does_not_see_the_tool_and_is_refused(string $tool): void
    {
        $this->serve($tool, []);
        $names = fn (string $token): array => array_column(
            $this->withHeaders(['Authorization' => 'Bearer '.$token])
                ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
                ->json('result.tools') ?? [],
            'name',
        );
        $this->assertContains($tool, McpToolRegistry::allToolNames());
        $this->assertContains($tool, $names($this->token([$tool])));

        $sibling = $this->token(['tactical_list_custom_fields']);
        $this->assertNotContains($tool, $names($sibling));
        $refused = (string) $this->callTool($tool, ['from' => self::FROM, 'to' => self::TO], $sibling)->json('result.content.0.text');
        $this->assertStringContainsString('Tool not allowed for this token: '.$tool, $refused);

        $this->assertNotContains($tool, $names(McpConfig::rotateStaffToken()));
        $this->assertSame([], $this->requests);
    }

    public function test_the_descriptions_say_whose_log_it_is_and_what_an_empty_list_means(): void
    {
        $definitions = collect(McpToolRegistry::groups()['integration']['tools'])->keyBy('name');
        foreach ([self::AUDIT, self::DEBUG] as $tool) {
            $description = $definitions[$tool]['description'];
            $this->assertStringContainsString('tactical_list_recent_actions is the PSA\'s', $description);
            $this->assertStringContainsString('It does not mean nothing ran', $description);
            $this->assertStringContainsString('withheld', $description);
        }
        $this->assertStringContainsString('no code that writes an audit entry for a scheduled task run', $definitions[self::AUDIT]['description']);
    }
}
