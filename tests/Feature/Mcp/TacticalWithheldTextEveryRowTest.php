<?php

namespace Tests\Feature\Mcp;

use App\Enums\PersonType;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\AssistantConversation;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Person;
use App\Models\PortalChatConversation;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiResponse;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\Mcp\PortalMcpToolDefinitions;
use App\Services\Mcp\PortalMcpToolExecutor;
use App\Services\Portal\PortalChatbotService;
use App\Services\Tactical\TacticalClient;
use App\Services\Triage\TechnicalTriager;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery;
use Monolog\Formatter\NormalizerFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Four Tactical reads withhold the text of checks and actions. These tests give
 * them many rows, with a different made-up text in each field that must stay out,
 * and search the whole answer for all of them.
 *
 * The device has no tasks here. What tactical_diagnose_device shows of a task is
 * not covered by this file.
 */
class TacticalWithheldTextEveryRowTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKS = 'tactical_get_device_checks';

    private const INSIGHT = 'tactical_get_endpoint_insight';

    private const DIAGNOSIS = 'tactical_diagnose_device';

    private const ACTIONS = 'tactical_list_recent_actions';

    private const SHORT = 12;

    private const USUAL = 36;

    private const OVER_500 = 600;

    private const OVER_1000 = 1200;

    private const DEVICE_FIELDS = [
        'asset_id', 'hostname', 'status', 'os', 'platform', 'os_version', 'public_ip', 'local_ips', 'last_user', 'cpu',
        'make_model', 'disk_summary', 'ram_gb', 'serial_number', 'agent_version', 'client_name', 'site_name', 'needs_reboot',
        'has_patches_pending', 'checks_failing', 'checks_passing', 'checks_total', 'checks_coverage', 'checks_summary',
        'last_seen_at', 'synced_at', 'stale',
    ];

    private const INSIGHT_FIELDS = [
        'linked', 'hostname', 'status', 'status_state', 'last_seen_at', 'uptime', 'uptime_state', 'freshness_note',
        'agent_status', 'agent_last_seen', 'cpu', 'ram_gb', 'disk_summary', 'disk_volumes', 'needs_reboot', 'low_disk',
        'long_offline', 'stale', 'maintenance', 'user_logged_in', 'checks_state', 'checks_failing', 'checks_passing',
        'checks_total', 'checks_as_of', 'checks_stale', 'checks_coverage', 'coverage_note', 'open_alerts', 'open_alerts_list',
        'pending_patch_count', 'has_pending_patches', 'recent_actions', 'failing_checks', 'fresh_as_of',
    ];

    private const ACTION_FIELDS = [
        'id', 'action', 'actor', 'result_status', 'retcode', 'ticket_id', 'target_label', 'message_withheld',
        'output_withheld', 'created_at',
    ];

    /** @var array<string, string> mark => the field that holds it */
    private array $marks = [];

    /** @var list<array{check: array<string, mixed>, name: string, failing: bool, flag: bool}> */
    private array $checks = [];

    /** @var array<int, array{message: ?bool, output: ?bool}> action id => what the two flags must say, null where that is left open */
    private array $actions = [];

    /** @var array<string, mixed> */
    private array $agent = [];

    /** @var list<string> the paths asked of Tactical */
    private array $requests = [];

    private Client $client;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'example');

        $this->client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $this->asset = $this->device('PC-01', 'agent-1');
        TacticalScript::create(['tactical_script_id' => 3, 'name' => 'Disk script', 'shell' => 'shell', 'supported_platforms' => ['darwin']]);
        $this->checks = $this->checkRows();
        $this->agent = [
            'hostname' => 'PC-01', 'status' => 'online', 'a_new_field' => $this->text('agent: a new field'),
            'disks' => [['device' => 'C:', 'total' => '100 GB', 'free' => '50 GB', 'percent' => 50, 'a_new_field' => $this->text('disk: a new field')]],
        ];
        $this->storeActions();
        $this->storeAlerts();
        $this->answerAsTactical();
    }

    // The upstream rows

    /** Made-up text that repeats one mark of five characters. Its first five characters are the mark. */
    private function text(string $field, int $length = self::USUAL): string
    {
        $mark = sprintf('Zq%03d', count($this->marks) + 1);
        $this->marks[$mark] = $field;

        return substr(str_repeat($mark.' ', $length), 0, $length);
    }

    /** @return list<string> the fields whose text is in $haystack */
    private function textIn(string $haystack): array
    {
        return array_values(array_filter(
            $this->marks,
            fn (string $mark): bool => stripos($haystack, $mark) !== false,
            ARRAY_FILTER_USE_KEY,
        ));
    }

    private function device(string $hostname, string $agentId): Asset
    {
        $asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => $hostname, 'name' => $hostname]);
        $agent = TacticalAsset::create([
            'asset_id' => $asset->id, 'agent_id' => $agentId, 'hostname' => $hostname, 'status' => 'online',
            'client_name' => 'Acme', 'site_name' => 'Main', 'synced_at' => now(), 'os' => 'Windows 11 Pro',
        ]);
        $asset->forceFill(['tactical_asset_id' => $agent->id])->save();

        return $asset;
    }

    /**
     * @param  list<string>  $missing  keys that are left out, in dot notation
     * @return array{check: array<string, mixed>, name: string, failing: bool, flag: bool}
     */
    private function checkRow(string $name, string $status, mixed $stdout, bool $flag, array $missing = [], string $type = 'script'): array
    {
        $text = fn (string $field): ?string => in_array($field, $missing, true) ? null : $this->text("check '{$name}' ({$status}): {$field}");
        $check = [
            'id' => 5, 'name' => $name, 'readable_desc' => $text('readable_desc'), 'check_type' => $type, 'script' => 3,
            'script_args' => [$text('script_args')], 'env_vars' => [$text('env_vars')], 'a_new_field' => $text('a new field'),
            'check_result' => [
                'id' => 6, 'status' => $status, 'retcode' => $status === 'failing' ? 7 : 0, 'last_run' => '2026-01-05T02:00:03Z',
                'stdout' => $stdout, 'stderr' => $text('stderr'), 'more_info' => $text('more_info'),
                'extra_details' => ['log' => [['message' => $text('extra_details')]]], 'history' => [$text('history')],
                'a_new_field' => $text('a new result field'),
            ],
        ];

        return [
            'check' => Arr::except($check, $missing),
            'name' => in_array('name', $missing, true) ? 'Unknown' : $name,
            'failing' => $status === 'failing' && ! in_array('check_result.status', $missing, true),
            'flag' => $flag,
        ];
    }

    /** @return list<array{check: array<string, mixed>, name: string, failing: bool, flag: bool}> */
    private function checkRows(): array
    {
        $rows = [];
        foreach (['failing', 'passing'] as $status) {
            $out = fn (string $which, int $length = self::USUAL): string => $this->text("{$which} {$status} check: stdout", $length);
            array_push(
                $rows,
                $this->checkRow('Usual text', $status, $out('usual'), true),
                $this->checkRow('Short text', $status, $out('short', self::SHORT), true),
                $this->checkRow('Over 500', $status, $out('over 500', self::OVER_500), true),
                $this->checkRow('Over 1000', $status, $out('over 1000', self::OVER_1000), true),
                $this->checkRow('No name', $status, $out('nameless'), true, ['name', 'readable_desc']),
                $this->checkRow('No return code', $status, $out('codeless'), true, ['check_result.retcode']),
                $this->checkRow('No last run', $status, $out('undated'), true, ['check_result.last_run']),
                $this->checkRow('No type', $status, $out('typeless'), true, ['check_type']),
                $this->checkRow('One space', $status, ' ', true),
                $this->checkRow('The word None', $status, 'None', true),
                $this->checkRow('Empty', $status, '', false),
                $this->checkRow('No stdout', $status, null, false, ['check_result.stdout']),
                $this->checkRow('Ping', $status, '', false, type: 'ping'),
            );
        }
        $rows[] = $this->checkRow('Pending', 'pending', $this->text('pending check: stdout'), true);
        $rows[] = $this->checkRow('No status', 'failing', $this->text('statusless check: stdout'), true, ['check_result.status']);

        return $rows;
    }

    /** Ten rows on the device, which is as many as its insight shows, and one on another device of the client. */
    private function storeActions(): void
    {
        $merged = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => 'PC-01-OLD']);
        $merged->forceFill(['merged_into_asset_id' => $this->asset->id])->save();
        $merged->delete();

        $script = 'tactical.run_script';
        $command = 'tactical.run_command';
        $this->storeAction($script, 'ok', 0, self::USUAL, self::USUAL);
        $this->storeAction($command, 'ok', 0, null, self::USUAL, asset: $merged);
        $this->storeAction($script, 'failed', 3, self::USUAL, self::OVER_500, ticket: Ticket::factory()->create(['client_id' => $this->client->id]));
        $this->storeAction($command, 'failed', null, self::USUAL, self::OVER_1000);
        $this->storeAction($script, 'blocked', null, self::USUAL, self::USUAL);
        $this->storeAction($command, 'blocked', null, self::USUAL, null);
        $this->storeAction($script, 'ok', null, self::SHORT, self::SHORT, label: '');
        $this->storeAction($command, 'error', 1, ' ', self::USUAL);
        $this->storeAction($script, 'offline', null, self::USUAL, 'None');
        $this->storeAction($command, 'ok', null, null, null);
        $this->storeAction($script, 'ok', 0, self::USUAL, self::USUAL, asset: $this->device('PC-02', 'agent-2'));
    }

    /** A number stands for made-up text of that length. */
    private function storeAction(string $key, string $status, ?int $retcode, int|string|null $message, int|string|null $output, string $label = 'PC-01', ?Asset $asset = null, ?Ticket $ticket = null): void
    {
        $row = 'action '.(count($this->actions) + 1)." ({$key}, {$status})";
        $log = TacticalActionLog::create([
            'actor_label' => 'tech-one', 'action_key' => $key, 'agent_id' => 'agent-1', 'asset_id' => ($asset ?? $this->asset)->id, 'ticket_id' => $ticket?->id,
            'target_label' => $label, 'result_status' => $status, 'retcode' => $retcode, 'correlation_id' => $row,
            'params' => ['command' => $this->text("{$row}: command"), 'args' => [$this->text("{$row}: arguments")]],
            'message' => is_int($message) ? $this->text("{$row}: message", $message) : $message,
            'output' => is_int($output) ? $this->text("{$row}: output", $output) : $output,
        ]);
        // What one flag says when only the other column has text is left open here.
        $empty = $message === null && $output === null ? false : null;
        $this->actions[$log->id] = ['message' => $message === null ? $empty : true, 'output' => $output === null ? $empty : true];
    }

    private function storeAlerts(): void
    {
        foreach (['warning' => 'Disk check on PC-01', 'error' => ''] as $severity => $title) {
            Alert::create([
                'asset_id' => $this->asset->id, 'client_id' => $this->client->id, 'source' => 'tactical',
                'source_alert_id' => $severity, 'severity' => $severity, 'status' => 'active', 'title' => $title,
                'message' => $this->text("alert ({$severity}): message"), 'metadata' => ['note' => $this->text("alert ({$severity}): metadata")],
                'fired_at' => now(),
            ]);
        }
    }

    /**
     * The real client, on a transport that answers from the rows above and keeps the path of each request.
     *
     * @param  ?callable(RequestInterface): \Throwable  $failure  how the read of $failing fails, if it does
     */
    private function answerAsTactical(?callable $failure = null, string $failing = '/agents/agent-1/checks/'): void
    {
        $answers = [
            '/agents/agent-1/' => $this->agent,
            '/agents/agent-1/checks/' => array_column($this->checks, 'check'),
            '/agents/agent-1/tasks/' => [],
            '/winupdate/agent-1/' => [['id' => 1, 'title' => 'Example update', 'installed' => false]],
        ];
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => function (RequestInterface $request) use ($answers, $failure, $failing) {
                $path = $request->getUri()->getPath();
                $this->requests[] = $path;
                $this->assertArrayHasKey($path, $answers);
                if ($failure !== null && $path === $failing) {
                    return Create::rejectionFor($failure($request));
                }

                return Create::promiseFor(new Response(200, [], json_encode($answers[$path], JSON_THROW_ON_ERROR)));
            },
        ])));
    }

    // The staff call

    /** @return array{0: string, 1: array<string, mixed>} the whole response, and the tool's answer in it */
    private function read(string $tool, string $by = 'hostname'): array
    {
        $response = $this->callStaffTool($tool, $by);
        $text = (string) $response->json('result.content.0.text');
        $this->assertNotTrue($response->json('result.isError'), $text);

        return [(string) $response->getContent(), json_decode($text, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function callStaffTool(string $tool, string $by = 'hostname'): TestResponse
    {
        $device = match ($by) {
            'hostname', 'hostname without a stored link' => ['hostname' => 'PC-01'],
            'asset_id' => ['asset_id' => $this->asset->id],
            'asset_id and hostname' => ['asset_id' => $this->asset->id, 'hostname' => 'pc-01'],
            'whole client' => ['limit' => 50],
        };
        if ($by === 'hostname without a stored link') {
            $this->asset->forceFill(['tactical_asset_id' => null])->save();
        }

        return $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => ['client_id' => $this->client->id] + $device],
            ])->assertOk();
    }

    /** @return iterable<string, array{0: string, 1: string}> tool, how the device is named */
    public static function calls(): iterable
    {
        foreach ([self::CHECKS, self::INSIGHT, self::DIAGNOSIS, self::ACTIONS] as $tool) {
            foreach (['hostname', 'hostname without a stored link', 'asset_id', 'asset_id and hostname'] as $by) {
                yield "{$tool} by {$by}" => [$tool, $by];
            }
        }
        yield self::ACTIONS.' for the whole client' => [self::ACTIONS, 'whole client'];
    }

    /** @return array<string, array{0: string}> */
    public static function tools(): array
    {
        return [self::CHECKS => [self::CHECKS], self::INSIGHT => [self::INSIGHT], self::DIAGNOSIS => [self::DIAGNOSIS], self::ACTIONS => [self::ACTIONS]];
    }

    // What the answer holds

    #[DataProvider('calls')]
    public function test_no_withheld_text_is_anywhere_in_the_answer(string $tool, string $by): void
    {
        $upstream = json_encode([$this->checks, $this->agent, TacticalActionLog::all(), Alert::all()], JSON_THROW_ON_ERROR);
        $this->assertSame(array_values($this->marks), $this->textIn($upstream), 'Every made-up text can be found where it was put.');

        [$response, $answer] = $this->read($tool, $by);

        $this->assertSame([], $this->textIn($response));

        $failing = count(array_filter(array_column($this->checks, 'failing')));
        $actions = $by === 'whole client' ? 11 : 10;
        $rows = match ($tool) {
            self::CHECKS => ['checks' => count($this->checks)],
            self::INSIGHT => ['insight.failing_checks' => $failing, 'insight.recent_actions' => 10, 'insight.open_alerts_list' => 2],
            self::DIAGNOSIS => ['insight.failing_checks' => $failing, 'insight.recent_actions' => 10, 'insight.open_alerts_list' => 2, 'recent_actions.actions' => 10],
            self::ACTIONS => ['actions' => $actions],
        };
        foreach ($rows as $path => $count) {
            $this->assertCount($count, data_get($answer, $path), $path);
        }
        if ($tool === self::CHECKS) {
            $this->assertContains(true, array_column($answer['checks'], 'platform_mismatch'));
        }
    }

    public function test_no_text_comes_back_when_standard_output_is_a_list(): void
    {
        // What the flag says of a list is left open here.
        $output = [$this->text('list: a line'), ['line' => $this->text('list: a nested line')]];
        $this->checks = [$this->checkRow('A list', 'passing', $output, true), $this->checkRow('A list', 'failing', $output, true)];
        $this->answerAsTactical();

        [$response, $answer] = $this->read(self::CHECKS);

        $this->assertCount(2, $answer['checks']);
        $this->assertSame([], $this->textIn($response));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: ?int, 3: string}> tool, how the read fails, the stored count, the state shown */
    public static function failedChecksReads(): iterable
    {
        foreach ([self::INSIGHT, self::DIAGNOSIS] as $tool) {
            foreach (['an error answer', 'no answer'] as $how) {
                yield "{$tool}, {$how}, a stored count" => [$tool, $how, 2, 'snapshot'];
                yield "{$tool}, {$how}, no stored count" => [$tool, $how, null, 'unavailable'];
            }
        }
    }

    #[DataProvider('failedChecksReads')]
    public function test_a_failed_live_read_gives_the_stored_count_an_empty_list_and_no_text(string $tool, string $how, ?int $stored, string $state): void
    {
        TacticalAsset::where('agent_id', 'agent-1')->sole()->forceFill(['checks_failing' => $stored, 'checks_total' => $stored === null ? null : 5])->save();
        $this->answerAsTactical($this->failure($how));
        $lines = '';
        $this->keepLogLines($lines);

        [$response, $answer] = $this->read($tool);

        $this->assertContains('/agents/agent-1/checks/', $this->requests);
        $this->assertSame(
            ['checks_state' => $state, 'checks_failing' => $stored, 'failing_checks' => []],
            Arr::only($answer['insight'], ['checks_state', 'checks_failing', 'failing_checks']),
        );
        $this->assertSame([], $this->textIn($response));
        $this->assertStringContainsString('bounded read degraded', $lines);
        $this->assertSame([], $this->textIn($lines));
        $this->assertNoTextInTheAuditRows($tool);
    }

    #[DataProvider('waysToFail')]
    public function test_a_failed_read_of_the_device_checks_gives_an_error_without_text(string $how, string $error): void
    {
        $this->answerAsTactical($this->failure($how));
        $lines = '';
        $this->keepLogLines($lines);

        $response = $this->callStaffTool(self::CHECKS);

        $this->assertSame(['/agents/agent-1/checks/'], $this->requests);
        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString(self::CHECKS.' failed. '.$error.' This is not an empty result.', (string) $response->json('result.content.0.text'));
        $this->assertSame([], $this->textIn((string) $response->getContent()));
        $this->assertStringContainsString('Tactical checks query failed', $lines);
        $this->assertSame([], $this->textIn($lines));
        $this->assertNoTextInTheAuditRows(self::CHECKS);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> part, its path, how the read fails, the error shown */
    public static function failedPartsOfTheDiagnosis(): iterable
    {
        foreach (['patches' => '/winupdate/agent-1/', 'tasks' => '/agents/agent-1/tasks/'] as $part => $path) {
            foreach (self::waysToFail() as $how => [, $error]) {
                yield "{$part}, {$how}" => [$part, $path, $how, $error];
            }
        }
    }

    #[DataProvider('failedPartsOfTheDiagnosis')]
    public function test_a_failed_part_of_the_diagnosis_gives_an_error_without_text(string $part, string $path, string $how, string $error): void
    {
        $this->answerAsTactical($this->failure($how), $path);
        $lines = '';
        $this->keepLogLines($lines);

        [$response, $answer] = $this->read(self::DIAGNOSIS);

        $this->assertContains($path, $this->requests);
        $this->assertSame(['count' => 0, $part => [], 'error' => "tactical_get_device_{$part} failed. {$error} This is not an empty result."], $answer[$part]);
        $this->assertSame([], $this->textIn($response));
        $this->assertStringContainsString("Tactical {$part} query failed", $lines);
        $this->assertSame([], $this->textIn($lines));
        $this->assertNoTextInTheAuditRows(self::DIAGNOSIS);
    }

    /** @return array<string, array{0: string, 1: string}> how the read fails, what the PSA says of it */
    public static function waysToFail(): array
    {
        return [
            'an error answer' => ['an error answer', 'Kind: other. HTTP status: 503.'],
            'no answer' => ['no answer', 'Kind: other.'],
        ];
    }

    /** An error answer holds the rows and the text of every check. @return callable(RequestInterface): \Throwable */
    private function failure(string $how): callable
    {
        $error = $this->text('the error');

        return fn (RequestInterface $request): \Throwable => $how === 'no answer'
            ? new ConnectException($error, $request)
            : new RequestException($error, $request, new Response(503, [], json_encode($this->checks, JSON_THROW_ON_ERROR)));
    }

    private function keepLogLines(string &$lines): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
            $lines .= $line->message.' '.json_encode((new NormalizerFormatter)->normalizeValue($line->context), JSON_THROW_ON_ERROR);
        });
    }

    /** One audit row, for this call, and no new action row. */
    private function assertNoTextInTheAuditRows(string $tool): void
    {
        $rows = DB::table('mcp_audit_logs')->get();
        $this->assertSame([$tool], $rows->pluck('tool_name')->all());
        $this->assertSame([], $this->textIn($rows->toJson()));
        $this->assertSame(count($this->actions), DB::table('tactical_action_logs')->count());
    }

    /**
     * The field names at each place of an answer. The rows of a list share one place,
     * which has one entry for each different set of names found there.
     *
     * @return array<string, list<list<string>>>
     */
    private function fields(array $value, string $place = 'answer'): array
    {
        $found = [];
        if (! array_is_list($value)) {
            $found[$place][] = array_keys($value);
        }
        foreach ($value as $key => $inner) {
            if (is_array($inner)) {
                foreach ($this->fields($inner, is_int($key) ? $place.'.*' : $place.'.'.$key) as $at => $sets) {
                    $found[$at] = array_values(array_unique([...($found[$at] ?? []), ...$sets], SORT_REGULAR));
                }
            }
        }

        return $found;
    }

    #[DataProvider('tools')]
    public function test_the_answer_has_these_fields_and_no_others(string $tool): void
    {
        $insight = [
            'answer.device' => [self::DEVICE_FIELDS],
            'answer.insight' => [self::INSIGHT_FIELDS],
            'answer.insight.disk_volumes.*' => [['drive', 'total_gb', 'free_gb', 'percent_used']],
            'answer.insight.open_alerts_list.*' => [['title', 'severity', 'source']],
            'answer.insight.recent_actions.*' => [['action', 'actor', 'result_status', 'ticket_id', 'when']],
            'answer.insight.failing_checks.*' => [['name', 'status', 'retcode', 'stdout_withheld']],
        ];
        $expected = match ($tool) {
            self::CHECKS => [
                'answer' => [['count', 'checks_total', 'checks_failing', 'checks_passing', 'checks_not_reporting', 'truncated', 'checks_coverage', 'checks_summary', 'coverage_note', 'checks']],
                'answer.checks.*' => [['check_id', 'policy_id', 'run_interval', 'alert_severity', 'email_alert', 'text_alert', 'dashboard_alert', 'name', 'check_type', 'status', 'retcode', 'last_run', 'stdout_withheld', 'platform_mismatch', 'platform_mismatch_reason']],
            ],
            self::INSIGHT => ['answer' => [['device', 'insight']], ...$insight],
            self::DIAGNOSIS => [
                'answer' => [['device', 'insight', 'patches', 'tasks', 'recent_actions']],
                ...$insight,
                'answer.patches' => [['count', 'patches']],
                // The fields of a patch row are the ones Tactical sent; none has a name that is left out.
                'answer.patches.patches.*' => [['id', 'title', 'installed']],
                'answer.tasks' => [['count', 'tasks']],
                'answer.recent_actions' => [['count', 'actions']],
                'answer.recent_actions.actions.*' => [self::ACTION_FIELDS],
            ],
            self::ACTIONS => ['answer' => [['count', 'actions']], 'answer.actions.*' => [self::ACTION_FIELDS]],
        };

        $this->assertSame($expected, $this->fields($this->read($tool)[1]));
    }

    // What the flags say

    /** @return array<string, array{0: string, 1: string}> tool, where its checks are */
    public static function checkLists(): array
    {
        return [
            'device checks' => [self::CHECKS, 'checks'],
            'endpoint insight' => [self::INSIGHT, 'insight.failing_checks'],
            'diagnosis' => [self::DIAGNOSIS, 'insight.failing_checks'],
        ];
    }

    #[DataProvider('checkLists')]
    public function test_the_flag_of_every_check_says_whether_it_wrote_to_standard_output(string $tool, string $list): void
    {
        $rows = $tool === self::CHECKS ? $this->checks : array_values(array_filter($this->checks, fn (array $row): bool => $row['failing']));
        $shown = data_get($this->read($tool)[1], $list);

        $this->assertSame(array_column($rows, 'name'), array_column($shown, 'name'));
        foreach ($rows as $i => $row) {
            $this->assertSame($row['flag'], $shown[$i]['stdout_withheld'], "row {$i}: {$row['name']}, {$shown[$i]['status']}");
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> tool, how the rows are asked for, where they are */
    public static function actionLists(): array
    {
        return [
            'recent actions of a device' => [self::ACTIONS, 'hostname', 'actions'],
            'recent actions of the whole client' => [self::ACTIONS, 'whole client', 'actions'],
            'diagnosis' => [self::DIAGNOSIS, 'hostname', 'recent_actions.actions'],
        ];
    }

    #[DataProvider('actionLists')]
    public function test_the_flags_of_every_action_are_true_when_there_was_text(string $tool, string $by, string $list): void
    {
        $shown = array_column(data_get($this->read($tool, $by)[1], $list), null, 'id');

        $this->assertCount($by === 'whole client' ? 11 : 10, $shown);
        foreach ($shown as $id => $action) {
            foreach (array_filter($this->actions[$id], is_bool(...)) as $column => $flag) {
                $this->assertSame($flag, $action[$column.'_withheld'], "action {$id} ({$action['action']}, {$action['result_status']}): {$column}");
            }
        }
    }

    // What is written down about the call

    #[DataProvider('calls')]
    public function test_no_withheld_text_is_logged(string $tool, string $by): void
    {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
            $lines[] = $line->message.' '.json_encode((new NormalizerFormatter)->normalizeValue($line->context), JSON_THROW_ON_ERROR);
        });

        $this->read($tool, $by);

        $this->assertSame([], $this->textIn(implode("\n", $lines)));
        $audit = McpAuditLog::where('tool_name', $tool)->get();
        $this->assertCount(1, $audit);
        $this->assertSame([], $this->textIn($audit->toJson()));

        // The listener does see a text that is logged: in the message, deep in the context, and in an exception.
        $seen = [$this->text('logged message'), $this->text('logged context'), $this->text('logged exception')];
        Log::debug($seen[0], ['row' => ['result' => ['stdout' => $seen[1]]], 'exception' => new \RuntimeException($seen[2])]);
        $this->assertSame(['logged message', 'logged context', 'logged exception'], $this->textIn(implode("\n", $lines)));
    }

    // Who else could get the tools

    /** @param  list<string>  $tools */
    private function assertRefusedAsUnknown(callable $executor, array $tools): void
    {
        $arguments = ['hostname' => 'PC-01', 'asset_id' => $this->asset->id, 'client_id' => $this->client->id];
        $unknown = $executor('tactical_no_such_tool', $arguments);
        $this->assertSame(['error' => 'Unknown tool: tactical_no_such_tool'], $unknown);

        $this->requests = [];
        foreach ($tools as $tool) {
            $this->assertSame(['error' => "Unknown tool: {$tool}"], $executor($tool, $arguments), $tool);
        }
        $this->assertSame([], $this->requests);
    }

    public function test_the_client_portal_chat_neither_lists_nor_answers_the_four_tools(): void
    {
        Setting::setValue('portal_enabled', '1');
        Setting::setValue('portal_chatbot_enabled', '1');
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'example');
        $person = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User, 'first_name' => 'Pat', 'last_name' => 'Portal',
            'email' => 'pat@example.test', 'is_active' => true, 'portal_enabled' => true, 'company_wide_access' => true,
        ]);
        $given = [];
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('resetTokenCounters');
        $ai->shouldReceive('cumulativeInputTokens', 'cumulativeOutputTokens')->andReturn(1);
        $ai->shouldReceive('runChatWithTools')->once()->andReturnUsing(function (mixed ...$arguments) use (&$given): AiResponse {
            $given = $arguments;

            return new AiResponse('Hello.');
        });

        app(PortalChatbotService::class)->sendMessage(
            PortalChatConversation::create(['client_id' => $this->client->id, 'person_id' => $person->id]),
            'How is my PC?',
        );

        [, , $tools, $executor] = array_values($given);
        $names = array_column($tools, 'name');
        $this->assertContains('list_devices', $names);
        $this->assertSame([], array_values(array_intersect($names, array_keys(self::tools()))));
        $this->assertArrayHasKey('open_tickets', $executor('get_account_summary', []));
        $this->assertRefusedAsUnknown($executor, array_keys(self::tools()));
    }

    public function test_the_client_portal_mcp_neither_lists_nor_answers_the_four_tools(): void
    {
        $person = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User, 'first_name' => 'Pat', 'last_name' => 'Portal',
            'email' => 'pat@example.test', 'is_active' => true, 'portal_enabled' => true, 'company_wide_access' => true,
        ]);
        $executor = (new PortalMcpToolExecutor($person))->execute(...);

        $names = array_column(PortalMcpToolDefinitions::tools(), 'name');
        $this->assertContains('list_my_assets', $names);
        $this->assertSame([], array_values(array_intersect($names, array_keys(self::tools()))));
        $this->assertArrayNotHasKey('error', $executor('list_my_assets', []));
        $this->assertRefusedAsUnknown($executor, array_keys(self::tools()));
    }

    public function test_the_client_portal_mcp_endpoint_neither_lists_nor_answers_the_four_tools(): void
    {
        Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User, 'first_name' => 'Pat', 'last_name' => 'Portal',
            'email' => 'pat@example.test', 'is_active' => true, 'portal_enabled' => true, 'company_wide_access' => true,
            'cipp_user_id' => '11111111-1111-1111-1111-111111111111',
        ]);
        $headers = ['Authorization' => 'Bearer '.McpConfig::rotatePortalToken(), 'X-Mcp-Portal-Object-Id' => '11111111-1111-1111-1111-111111111111'];
        $post = fn (string $method, array $params = []): TestResponse => $this->withHeaders($headers)
            ->postJson('/api/mcp/portal', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk();

        $names = array_column($post('tools/list')->json('result.tools'), 'name');
        $this->assertContains('list_my_assets', $names);
        $this->assertSame([], array_values(array_intersect($names, array_keys(self::tools()))));
        // The person is known and does get an answer to a tool of the portal.
        $this->assertFalse($post('tools/call', ['name' => 'list_my_assets', 'arguments' => new \stdClass])->json('result.isError'));

        $this->requests = [];
        foreach (['tactical_no_such_tool', ...array_keys(self::tools())] as $tool) {
            $answer = $post('tools/call', ['name' => $tool, 'arguments' => ['hostname' => 'PC-01', 'asset_id' => $this->asset->id, 'client_id' => $this->client->id]]);
            $this->assertSame(['content' => [['type' => 'text', 'text' => "Unknown tool: {$tool}"]], 'isError' => true], $answer->json('result'), $tool);
        }
        $this->assertSame([], $this->requests);
    }

    /** @return array<string, array{0: ?string}> */
    public static function assistantContexts(): array
    {
        return ['no context' => [null], 'a client' => ['client'], 'a ticket' => ['ticket']];
    }

    /**
     * A message sent through the service, with the AI client replaced: what the service
     * gives it as tools, and what the service answers when it asks for one. The service makes
     * its own AI client, so the class itself is replaced, in a process of its own.
     */
    #[DataProvider('assistantContexts')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_staff_assistant_service_neither_offers_nor_answers_the_four_tools(?string $context): void
    {
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'example');
        Setting::setValue('assistant_enabled', '1');
        $given = [];
        $ai = Mockery::mock('overload:'.AiClient::class);
        $ai->shouldReceive('cumulativeInputTokens', 'cumulativeOutputTokens')->andReturn(1);
        $ai->shouldReceive('runChatWithTools')->once()->andReturnUsing(function (mixed ...$arguments) use (&$given): AiResponse {
            $given = $arguments;

            return new AiResponse('Hello.');
        });

        (new AssistantService)->sendMessage(AssistantConversation::create([
            'user_id' => User::factory()->create()->id,
            'context_type' => $context,
            'context_id' => match ($context) {
                null => null,
                'client' => $this->client->id,
                'ticket' => Ticket::factory()->create(['client_id' => $this->client->id])->id,
            },
        ]), 'How is PC-01?');

        [, , $tools, $executor] = array_values($given);
        $names = array_column($tools, 'name');
        $this->assertContains($context === null ? 'search_all_tickets' : 'create_ticket', $names);
        $this->assertSame([], array_values(array_intersect($names, array_keys(self::tools()))));
        $this->assertArrayNotHasKey('error', $executor('get_queue_stats', []));
        $this->assertRefusedAsUnknown($executor, array_keys(self::tools()));
    }

    /** The list and the answers of the two classes the assistant uses; no message is sent here. */
    public function test_the_staff_assistant_is_neither_offered_nor_answered_the_four_tools(): void
    {
        foreach ([true, false] as $hasClient) {
            $names = array_column(AssistantToolDefinitions::getTools($hasClient), 'name');
            $this->assertContains($hasClient ? 'create_ticket' : 'search_all_tickets', $names);
            $this->assertSame([], array_values(array_intersect($names, array_keys(self::tools()))));
        }

        $executor = (new AssistantToolExecutor(clientId: $this->client->id))->execute(...);
        $this->assertArrayNotHasKey('error', $executor('get_queue_stats', []));
        $this->assertRefusedAsUnknown($executor, array_keys(self::tools()));
    }

    public function test_the_ticket_triage_loop_has_only_its_own_device_checks_tool(): void
    {
        $given = [];
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('runToolLoop')->once()->andReturnUsing(function (mixed ...$arguments) use (&$given): AiResponse {
            $given = $arguments;

            return new AiResponse('');
        });

        TechnicalTriager::analyze(Ticket::factory()->create(['client_id' => $this->client->id]), $ai);

        [, , $tools, $executor] = array_values($given);
        $this->assertSame([self::CHECKS], array_values(array_intersect(array_column($tools, 'name'), array_keys(self::tools()))));
        $this->assertRefusedAsUnknown($executor, [self::INSIGHT, self::DIAGNOSIS, self::ACTIONS]);

        // Its own tool does ask Tactical, so a request would have been seen above.
        $this->assertArrayHasKey('checks', $executor(self::CHECKS, ['hostname' => 'PC-01']));
        $this->assertSame(['/agents/agent-1/checks/'], $this->requests);
    }
}
