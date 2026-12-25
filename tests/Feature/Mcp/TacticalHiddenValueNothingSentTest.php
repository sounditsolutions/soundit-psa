<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\Mcp\StaffTacticalAdminToolExecutor;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * A mark that stands for a hidden value must not leave the PSA. The real Tactical
 * client runs here on a fake connection that records every write it sends.
 */
class TacticalHiddenValueNothingSentTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '[REDACTED:credential]';

    private const WITHHELD = [
        'script body' => '[script body withheld]',
        'task command' => '[task command withheld]',
        'task script arguments' => '[task script args withheld]',
        'policy description' => '[policy description withheld]',
    ];

    /** @var list<array{0: string, 1: string, 2: mixed}> method, path and body of each request that is not a read */
    private array $writes = [];

    private string $description = 'Installs the app.';

    private string $scriptType = 'userdefined';

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create(['name' => 'AI Actor'])->id);

        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'plat' => 'windows', 'status' => 'online', 'synced_at' => now()]);
        $script = TacticalScript::create(['tactical_script_id' => 102, 'name' => 'Deploy App', 'shell' => 'powershell', 'supported_platforms' => ['windows'], 'synced_at' => now()]);
        $this->ids = ['{client}' => $client->id, '{asset}' => $asset->id, '{script}' => $script->id];

        $this->app->instance(TacticalClient::class, new TacticalClient(new HttpClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => HandlerStack::create(fn (RequestInterface $request): PromiseInterface => $this->answer($request)),
        ])));
    }

    private function answer(RequestInterface $request): PromiseInterface
    {
        $path = trim($request->getUri()->getPath(), '/');
        if ($request->getMethod() !== 'GET') {
            $this->writes[] = [$request->getMethod(), $path, json_decode((string) $request->getBody(), true)];

            return Create::promiseFor(new Response(200, [], '"ok"'));
        }

        $script = [
            'id' => 102,
            'name' => 'Deploy App',
            'description' => $this->description,
            'script_type' => $this->scriptType,
            'shell' => 'powershell',
            'args' => [],
            'env_vars' => [],
            'supported_platforms' => ['windows'],
            'script_body' => 'Write-Host ok',
        ];
        $task = ['id' => 21, 'name' => 'Cleanup', 'policy' => 7, 'task_type' => 'manual', 'actions' => []];
        $body = match ($path) {
            'scripts' => [$script],
            'scripts/102' => $script,
            'automation/policies' => [['id' => 7, 'name' => 'Workstations']],
            'tasks' => [$task],
            'tasks/21' => $task,
            'agents/agent-1' => ['agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online', 'plat' => 'windows'],
            default => [],
        };

        return Create::promiseFor(new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)));
    }

    private function callTool(string $name, array $arguments): TestResponse
    {
        array_walk_recursive($arguments, function (mixed &$value): void {
            $value = is_string($value) ? ($this->ids[$value] ?? $value) : $value;
        });
        $token = McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments + ['reason' => 'Synthetic test call.']],
            ]);
    }

    private function text(TestResponse $response): string
    {
        return (string) $response->json('result.content.0.text');
    }

    private function assertRefusedAndNothingSent(string $tool, array $arguments, string $field): void
    {
        TechnicianActionLog::query()->delete();

        $response = $this->callTool($tool, $arguments);

        $this->assertSame([], $this->writes, 'A write was sent to Tactical.');
        $this->assertTrue((bool) $response->json('result.isError'), $this->text($response));
        $this->assertStringContainsString("or text that looks like part of one, is in: {$field}. The read tools show such a mark", $this->text($response));
        $this->assertSame(['rejected'], TechnicianActionLog::query()->where('action_type', $tool)->pluck('result_status')->all(), 'The refusal is not in the action log once.');
    }

    /** Reads the script, as a caller would, and returns the description it is shown. */
    private function readDescriptionCutAfter(int $kept): string
    {
        $this->description = str_repeat('é', 999 - $kept).' password=synthetic-one and more';
        $read = json_decode($this->text($this->callTool('tactical_get_script_detail', ['script_name' => 'Deploy App'])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1000, mb_strlen($read['description']));
        $this->assertSame(' '.substr(self::MARK, 0, $kept), substr($read['description'], -$kept - 1));

        return $read['description'];
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function shortStarts(): array
    {
        $cases = [];
        foreach (range(1, 4) as $kept) {
            foreach (['one character' => 'x', 'a sentence' => 'Checked today. ', 'more than one read' => str_repeat('Checked today. ', 100)] as $name => $front) {
                $cases[substr(self::MARK, 0, $kept).' after '.$name] = [$kept, $front];
            }
        }

        return $cases;
    }

    /** Text in front moves the start of the mark past the 1000th character; it is still at the end. */
    #[DataProvider('shortStarts')]
    public function test_a_cut_mark_with_text_added_in_front_cannot_be_written_back(int $kept, string $front): void
    {
        $description = $front.$this->readDescriptionCutAfter($kept);

        $this->assertRefusedAndNothingSent('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $description], 'description');
        $this->assertRefusedAndNothingSent('tactical_create_script', ['name' => 'Copy', 'shell' => 'powershell', 'script_body' => 'Write-Host ok', 'description' => $description], 'description');
        $this->assertRefusedAndNothingSent('tactical_update_script', ['script_name' => 'Deploy App', 'description' => mb_strtolower($description)], 'description');
    }

    /** Called without the HTTP layer, which trims the text before the tool sees it. */
    public function test_spaces_after_a_short_start_at_the_end_of_a_long_description_do_not_hide_it(): void
    {
        $texts = array_map(fn (string $start): string => str_repeat('x', 1200).$start." \n ", ['[', '[R', '[RE', '[RED']);
        // Two million spaces after a bracket that is not the last one.
        $texts[] = str_repeat('x', 1200).'['.str_repeat(' ', 2_000_000).'x [RED';
        foreach ($texts as $text) {
            $result = app(StaffTacticalAdminToolExecutor::class)->execute('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $text, 'reason' => 'Synthetic test call.'], null, 'opsbot');

            $this->assertSame([], $this->writes, 'A write was sent to Tactical.');
            $this->assertStringContainsString('is in: description.', (string) ($result['error'] ?? ''));
        }
    }

    /** Text follows here, so only the look at the first 1000 characters can find the start. */
    public function test_a_short_start_at_the_1000th_character_is_found_in_any_case_and_before_spaces(): void
    {
        foreach (['[', '[R', '[r', '[RE', '[re', '[RED', '[red'] as $start) {
            foreach (['', ' ', " \n  "] as $space) {
                $description = str_repeat('é', 1000 - strlen($start.$space)).$start.$space.'more text';

                $this->assertRefusedAndNothingSent('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $description], 'description');
            }
        }
    }

    public function test_a_long_description_that_ends_in_ordinary_brackets_is_written(): void
    {
        $description = str_repeat('x', 1200).' then press [Restart]';

        $this->callTool('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $description]);

        $this->assertSame([['PUT', 'scripts/102', ['description' => $description]]], $this->writes);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function markedCalls(): array
    {
        $cmd = ['type' => 'cmd', 'shell' => 'powershell', 'command' => 'whoami', 'timeout' => 30];
        $script = ['type' => 'script', 'script_name' => 'Deploy App', 'script_args' => ['-Quiet'], 'timeout' => 30];
        $markedCmd = ['command' => 'run '.self::MARK] + $cmd;
        $markedScript = ['script_args' => [self::MARK]] + $script;
        $device = ['client_id' => '{client}', 'asset_id' => '{asset}'];
        $policy = ['policy_id' => 7, 'confirm_policy_name' => 'Workstations'];
        $byName = ['script_name' => 'Deploy App'];
        $new = ['name' => 'New', 'shell' => 'powershell', 'script_body' => 'Write-Host ok'];

        $cases = [
            'script picked by its id' => ['tactical_update_script', ['script_id' => '{script}', 'args' => [self::MARK]], 'args'],
            'script told to run as the user' => ['tactical_update_script', $byName + ['run_as_user' => true, 'args' => [self::MARK]], 'args'],
            'script with every other setting beside it' => ['tactical_update_script', $byName + ['favorite' => true, 'hidden' => false, 'run_as_user' => false, 'shell' => 'cmd', 'default_timeout' => 30, 'category' => 'Ops', 'env_vars' => [self::MARK]], 'env_vars'],
            'new script told to run as the user' => ['tactical_create_script', $new + ['run_as_user' => true, 'args' => [self::MARK]], 'args'],
            'check on a device picked by its id' => ['tactical_create_check', $device + $byName + ['confirm_hostname' => 'PC-01', 'env_vars' => ['TOKEN='.self::MARK]], 'env_vars'],
            'check on a policy, script picked by its id' => ['tactical_create_check', $policy + ['script_id' => '{script}', 'script_args' => ['--token='.self::MARK]], 'script_args'],
            'task with its type and other settings beside it' => ['tactical_update_task', ['task_id' => 21, 'task_type' => 'manual', 'enabled' => true, 'name' => self::MARK], 'name'],
            'task on a device picked by its id' => ['tactical_create_agent_task', $device + ['name' => 'Cleanup', 'task_type' => 'manual', 'actions' => [$markedCmd]], 'actions'],
        ];

        $actions = [
            'first of two actions' => [$markedCmd, $cmd],
            'middle of three actions' => [$cmd, $markedScript, $cmd],
            'third of four actions' => [$cmd, $script, $markedCmd, $script],
            'command, type in capitals' => [['type' => 'CMD'] + $markedCmd],
            'script arguments, type in capitals' => [['type' => 'SCRIPT'] + $markedScript],
            'script arguments, script picked by its id' => [['type' => 'script', 'script_id' => '{script}', 'script_args' => [self::MARK], 'timeout' => 30]],
            'second script argument' => [['script_args' => ['-Password', self::MARK]] + $script],
            'last of twelve script arguments' => [['script_args' => [...array_fill(0, 11, '-Quiet'), self::MARK]] + $script],
        ];
        foreach ($actions as $name => $list) {
            $cases["new task, {$name}"] = ['tactical_create_policy_task', ['policy_id' => 7, 'name' => 'Cleanup', 'task_type' => 'manual', 'actions' => $list], 'actions'];
            $cases["task update, {$name}"] = ['tactical_update_task', ['task_id' => 21, 'actions' => $list], 'actions'];
        }

        foreach (['args', 'env_vars', 'supported_platforms'] as $field) {
            foreach ([4, 12, 60] as $place) {
                $list = [...array_fill(0, $place - 1, 'windows'), self::MARK, 'windows'];
                $cases["entry {$place} of {$field}"] = ['tactical_update_script', $byName + [$field => $list], $field];
            }
        }

        $texts = [
            'after 100 characters' => str_repeat('x', 150).self::MARK,
            'after 1000 characters' => str_repeat('x', 1500).self::MARK,
            'after 5000 characters' => str_repeat('x', 6000).self::MARK,
            'on a line of its own' => "first\n".self::MARK."\nlast",
            'between two spaces' => 'run '.self::MARK.' now',
            'twice' => 'run '.self::MARK.' and '.self::MARK,
        ];
        foreach (self::WITHHELD as $name => $mark) {
            $texts["{$name} withheld, in capitals"] = strtoupper($mark);
            $texts["{$name} withheld, inside a sentence"] = "It says {$mark} here";
        }
        foreach ($texts as $name => $text) {
            $cases["script body, mark {$name}"] = ['tactical_update_script', $byName + ['script_body' => $text], 'script_body'];
            $cases["script argument, mark {$name}"] = ['tactical_update_script', $byName + ['args' => [$text]], 'args'];
            $cases["task command, mark {$name}"] = ['tactical_update_task', ['task_id' => 21, 'actions' => [['command' => $text] + $cmd]], 'actions'];
            $cases["policy description, mark {$name}"] = ['tactical_update_automation_policy', ['policy_id' => 7, 'desc' => $text], 'desc'];
        }

        return $cases;
    }

    /** The same call with ordinary text for the mark is sent, so the mark is the only reason for the refusal. */
    #[DataProvider('markedCalls')]
    public function test_a_marked_call_sends_nothing_and_the_same_call_without_the_mark_is_sent(string $tool, array $arguments, string $field): void
    {
        $this->assertRefusedAndNothingSent($tool, $arguments, $field);

        array_walk_recursive($arguments, function (mixed &$value): void {
            $value = is_string($value) ? str_ireplace([self::MARK, ...self::WITHHELD], 'ordinary', $value) : $value;
        });
        $response = $this->callTool($tool, $arguments);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
        $this->assertCount(1, $this->writes);
    }

    public function test_the_same_marked_call_is_refused_every_time(): void
    {
        $calls = [
            'tactical_update_script' => ['script_name' => 'Deploy App', 'args' => [self::MARK]],
            'tactical_create_script' => ['name' => 'New', 'shell' => 'powershell', 'script_body' => self::MARK],
            'tactical_update_task' => ['task_id' => 21, 'name' => self::MARK],
        ];
        foreach ($calls as $tool => $arguments) {
            foreach ([1, 2, 3] as $time) {
                $response = $this->callTool($tool, $arguments);

                $this->assertSame([], $this->writes, "Call {$time} was sent to Tactical.");
                $this->assertStringContainsString('A mark that stands for a hidden value', $this->text($response));
                $this->assertSame($time, TechnicianActionLog::query()->where('action_type', $tool)->where('result_status', 'rejected')->count());
            }
        }
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function actionsWithAFieldOfTheOtherType(): array
    {
        $script = ['type' => 'script', 'script_name' => 'Deploy App', 'script_args' => [], 'timeout' => 30];
        $cmd = ['type' => 'cmd', 'shell' => 'powershell', 'command' => 'whoami', 'timeout' => 30];
        $cases = [];
        foreach ([
            'tactical_update_task' => ['task_id' => 21],
            'tactical_create_policy_task' => ['policy_id' => 7, 'name' => 'Cleanup', 'task_type' => 'manual'],
            'tactical_create_agent_task' => ['client_id' => '{client}', 'asset_id' => '{asset}', 'name' => 'Cleanup', 'task_type' => 'manual'],
        ] as $tool => $target) {
            $cases["{$tool}, command in a script action"] = [$tool, $target + ['actions' => [$script + ['command' => self::MARK]]], 'Unsupported script action fields at actions[0]: command.'];
            $cases["{$tool}, script arguments in a cmd action"] = [$tool, $target + ['actions' => [$cmd + ['script_args' => [self::MARK]]]], 'Unsupported cmd action fields at actions[0]: script_args.'];
        }

        return $cases;
    }

    /** The check reads both fields of every action, so with a mark its answer comes first. Either way nothing is sent. */
    #[DataProvider('actionsWithAFieldOfTheOtherType')]
    public function test_a_mark_in_a_field_an_action_does_not_take_gets_the_mark_answer(string $tool, array $arguments, string $answerWithoutAMark): void
    {
        $this->assertRefusedAndNothingSent($tool, $arguments, 'actions');

        array_walk_recursive($arguments, function (mixed &$value): void {
            $value = $value === self::MARK ? 'ordinary' : $value;
        });
        $this->assertStringContainsString($answerWithoutAMark, $this->text($this->callTool($tool, $arguments)));
        $this->assertSame([], $this->writes, 'A write was sent to Tactical.');
    }

    /** What the action log and the Laravel log hold, as one text. */
    private function logged(array $laravelLog): string
    {
        return json_encode([TechnicianActionLog::query()->get()->toArray(), $laravelLog], JSON_THROW_ON_ERROR);
    }

    public function test_no_argument_value_of_a_refused_call_reaches_the_action_log_or_the_laravel_log(): void
    {
        $laravelLog = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$laravelLog): void {
            $laravelLog[] = [$event->message, $event->context];
        });

        // Both searches find a value that is there.
        Log::warning('Synthetic line', ['args' => ['seen-in-laravel-log']]);
        $this->callTool('tactical_update_script', ['script_name' => 'seen-in-action-log', 'category' => 'Ops']);
        $this->assertStringContainsString('seen-in-laravel-log', $this->logged($laravelLog));
        $this->assertStringContainsString('seen-in-action-log', $this->logged([]));

        $value = 'zebra-7431 '.self::MARK;
        $action = ['type' => 'cmd', 'shell' => 'powershell', 'command' => $value, 'timeout' => 30];
        $scriptFields = ['name' => $value, 'description' => $value, 'category' => $value, 'syntax' => $value, 'filename' => $value, 'script_body' => $value, 'args' => [$value], 'supported_platforms' => [$value], 'env_vars' => [$value]];
        $calls = [
            ['tactical_update_script', ['script_name' => 'Deploy App', 'args' => [$value]]],
            ['tactical_update_script', ['script_name' => 'Deploy App'] + $scriptFields],
            ['tactical_create_script', ['shell' => 'powershell'] + $scriptFields],
            ['tactical_create_check', ['policy_id' => 7, 'script_name' => 'zebra-7431', 'name' => $value, 'script_args' => [$value], 'env_vars' => [$value]]],
            ['tactical_create_agent_task', ['client_id' => '{client}', 'hostname' => 'zebra-7431', 'name' => $value, 'actions' => [$action]]],
            ['tactical_create_policy_task', ['policy_id' => 7, 'name' => $value, 'actions' => [$action]]],
            ['tactical_update_task', ['task_id' => 21, 'actions' => [$action]]],
            ['tactical_create_automation_policy', ['name' => $value, 'desc' => $value]],
            ['tactical_update_automation_policy', ['policy_id' => 7, 'desc' => $value]],
        ];
        foreach ($calls as [$tool, $arguments]) {
            TechnicianActionLog::query()->delete();
            $laravelLog = [];

            $response = $this->callTool($tool, $arguments + ['reason' => 'zebra-7431']);

            $this->assertStringContainsString('A mark that stands for a hidden value', $this->text($response));
            $this->assertStringContainsString('A mark that stands for a hidden value', $this->logged([]), "{$tool} did not log its refusal.");
            $this->assertStringNotContainsString('zebra-7431', $this->text($response).$this->logged($laravelLog), $tool);
        }
        $this->assertSame([], $this->writes);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function protectedScriptSettings(): array
    {
        $cases = [];
        foreach (['builtin', 'community'] as $type) {
            foreach (['favorite', 'hidden'] as $setting) {
                $cases["{$type}, {$setting} on"] = [$type, $setting, true];
                $cases["{$type}, {$setting} off"] = [$type, $setting, false];
            }
        }

        return $cases;
    }

    /** The mark check is skipped for these scripts because nothing but the setting is sent. */
    #[DataProvider('protectedScriptSettings')]
    public function test_only_the_setting_is_sent_for_a_builtin_or_community_script(string $type, string $setting, bool $on): void
    {
        $this->scriptType = $type;

        $response = $this->callTool('tactical_update_script', [
            'script_name' => 'Deploy App',
            $setting => $on,
            'name' => self::MARK,
            'description' => self::MARK,
            'category' => self::MARK,
            'syntax' => self::MARK,
            'filename' => self::MARK,
            'script_body' => self::MARK,
            'args' => [self::MARK],
            'supported_platforms' => [self::MARK],
            'env_vars' => [self::MARK],
            'shell' => 'cmd',
            'default_timeout' => 30,
            'run_as_user' => true,
        ]);

        $this->assertSame([['PUT', 'scripts/102', [$setting => $on]]], $this->writes);
        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }
}
