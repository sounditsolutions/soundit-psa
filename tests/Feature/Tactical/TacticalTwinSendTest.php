<?php

namespace Tests\Feature\Tactical;

use App\Enums\TechnicianRunState;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Models\TechnicianActionLog;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Tactical\Actions\PatchAction;
use App\Services\Tactical\Actions\PatchInstallAction;
use App\Services\Tactical\Actions\PatchScanAction;
use App\Services\Tactical\Actions\RebootAction;
use App\Services\Tactical\Actions\RecoverAction;
use App\Services\Tactical\Actions\RemoteControlAction;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\Actions\RunScriptAction;
use App\Services\Tactical\Actions\ServiceControlAction;
use App\Services\Tactical\Actions\ServiceStartTypeAction;
use App\Services\Tactical\Actions\SetMaintenanceAction;
use App\Services\Tactical\Actions\ShutdownAction;
use App\Services\Tactical\Actions\TacticalAction;
use App\Services\Tactical\Actions\TacticalActionResult;
use App\Services\Tactical\MatchingSendLock;
use App\Services\Tactical\TacticalActionConfirmToken;
use App\Services\Tactical\TacticalActionService;
use App\Services\Tactical\TacticalClient;
use App\Services\Technician\Scheduled\ScheduledCoordinator;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Support\HookedLockStore;
use Tests\TestCase;

/**
 * One matching command or script at a time, for sends through the action bus. A second send
 * that starts while the first is open is started by the fake transport from inside the first
 * POST, before that POST is answered.
 */
class TacticalTwinSendTest extends TestCase
{
    use RefreshDatabase;

    private const BUSY = [
        'command' => 'This command was not sent. A matching command to this device was started or requested less than 90 seconds ago. Check the result of that one before you send it again.',
        'script' => 'This script was not sent. The same script with matching arguments was started or requested on this device less than 90 seconds ago. Check the result of that one before you send it again.',
    ];

    private const UNAVAILABLE = [
        'command' => 'This command was not sent. The check for a matching command in progress could not be made. Try again.',
        'script' => 'This script was not sent. The check for a matching script in progress could not be made. Try again.',
    ];

    private int $posts = 0;

    private int $answered = 0;

    /** @var list<string> what happened, in order */
    private array $order = [];

    private ?\Closure $whileOpen = null;

    private Client $client;

    private Ticket $ticket;

    private User $user;

    /** @var array<string, Asset> */
    private array $assets = [];

    /** @var array<int, TacticalScript> by Tactical script id */
    private array $scripts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
        $this->user = User::factory()->create();
        $this->client = Client::factory()->create();
        $this->ticket = Ticket::factory()->for($this->client)->create();
        foreach (['PC-01' => 'AGENT-1', 'PC-02' => 'AGENT-2'] as $name => $agent) {
            $asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => $name, 'name' => $name]);
            TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => $agent, 'hostname' => $name, 'status' => 'online', 'synced_at' => now()]);
            $this->ticket->assets()->attach($asset->id, ['is_primary' => $name === 'PC-01']);
            $this->assets[$name] = $asset;
        }
        foreach ([201 => 'Disk Health', 202 => 'Disk Report'] as $id => $name) {
            $this->scripts[$id] = TacticalScript::create(['tactical_script_id' => $id, 'name' => $name, 'shell' => 'powershell', 'hidden' => false, 'synced_at' => now()]);
        }

        $handler = function (RequestInterface $request) {
            if ($request->getMethod() !== 'POST') {
                // The agent's history: one finished row for each script answered so far.
                $rows = array_map(fn (int $id): array => ['id' => $id, 'script' => 201, 'script_results' => ['stdout' => 'done', 'stderr' => '', 'retcode' => 0]], $this->answered === 0 ? [] : range($this->answered, 1));

                return Create::promiseFor(new Response(200, [], (string) json_encode(['count' => count($rows), 'results' => $rows])));
            }
            $n = ++$this->posts;
            $this->order[] = "open {$n}";
            if ($n === 1 && $this->whileOpen !== null) {
                ($this->whileOpen)();
            }
            $this->order[] = "answer {$n}";
            $this->answered++;

            return Create::promiseFor(new Response(200, [], (string) json_encode('done')));
        };
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient([
            'base_uri' => 'https://t.example.com/', 'handler' => HandlerStack::create($handler),
        ])));
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['command' => ['command'], 'script' => ['script']];
    }

    /** @return array<string, array{string, string}> */
    public static function lanes(): array
    {
        $out = [];
        foreach (['command', 'script'] as $kind) {
            foreach (['bus', 'device page', 'ticket page', 'mcp tool'] as $lane) {
                $out["{$kind}, {$lane}"] = [$kind, $lane];
            }
        }

        return $out;
    }

    /** @return array{0: RunCommandAction|RunScriptAction, 1: array<string, mixed>} */
    private function action(string $kind, array $with = []): array
    {
        return $kind === 'command'
            ? [new RunCommandAction, array_intersect_key($with, ['shell' => 1, 'cmd' => 1, 'timeout' => 1]) + ['shell' => 'powershell', 'cmd' => 'Long-Job', 'timeout' => 25]]
            : [new RunScriptAction, ['tactical_script_id' => $with['script'] ?? 201, 'args' => $with['args'] ?? '', 'timeout' => $with['timeout'] ?? 60]];
    }

    /** The lock that another request would hold for the same command or script on PC-01. */
    private function lockOfAnotherRequest(string $kind, array $with = []): MatchingSendLock
    {
        [$action, $params] = $this->action($kind, $with);

        return app(TacticalActionService::class)->takeMatchingSendLock($action, $this->assets['PC-01']->fresh(), $params);
    }

    private function dispatch(string $kind, array $with = [], ?MatchingSendLock $lock = null): TacticalActionResult
    {
        [$action, $params] = $this->action($kind, $with);
        $asset = $this->assets[$with['device'] ?? 'PC-01']->fresh();
        $confirm = $kind === 'command' ? TacticalActionConfirmToken::issue($action->key(), $asset->tacticalAsset->agent_id, $this->user->id, $action->payloadHash($action->validateParams($params))) : null;

        return app(TacticalActionService::class)->dispatch($action, $asset, $this->user, $params, $confirm, matchingSend: $lock);
    }

    private function callTool(string $tool, array $arguments): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => ['client_id' => $this->client->id, 'hostname' => 'PC-01', 'reason' => 'Synthetic run.'] + $arguments],
        ]);
    }

    /** Sends on PC-01 through one lane and returns the error text its caller got, or null. */
    private function send(string $kind, string $lane, array $with = []): ?string
    {
        $asset = $this->assets['PC-01'];
        [, $params] = $this->action($kind, $with);
        $input = $kind === 'command' ? $params : ['script_id' => $this->scripts[$params['tactical_script_id']]->id, 'args' => $params['args'], 'timeout' => $params['timeout']];
        $route = "run-tactical-{$kind}";

        return match ($lane) {
            'bus' => (function () use ($kind, $with): ?string {
                $result = $this->dispatch($kind, $with);

                return $result->isOk() ? null : $result->message;
            })(),
            'device page' => $this->actingAs($this->user)->postJson(route("assets.{$route}", $asset), $input + ['hostname' => 'PC-01'])->json('error'),
            'ticket page' => $this->actingAs($this->user)->postJson(route("tickets.{$route}", $this->ticket), $input + ['hostname' => 'PC-01', 'asset_id' => $asset->id])->json('error'),
            'mcp tool' => $this->toolError($this->callTool("tactical_run_{$kind}", $input + ($kind === 'command' ? ['confirm_hostname' => 'PC-01'] : ['ticket_id' => $this->ticket->id]))),
        };
    }

    private function toolError(TestResponse $response): ?string
    {
        $text = (string) $response->json('result.content.0.text');

        return $response->json('result.isError') ? (json_decode($text, true)['error'] ?? $text) : null;
    }

    /** @return list<string> the message of every refused row, in order */
    private function refusedRows(): array
    {
        return TacticalActionLog::where('result_status', 'blocked')->orderBy('id')->pluck('message')->all();
    }

    #[DataProvider('lanes')]
    public function test_a_second_identical_send_while_the_first_is_open_is_not_sent(string $kind, string $lane): void
    {
        $second = [];
        $this->whileOpen = function () use ($kind, $lane, &$second): void {
            $second[] = $this->send($kind, $lane);
        };

        $first = $this->send($kind, $lane);

        $this->assertCount(1, $second, 'the second send was started while the first was open');
        $this->assertSame(1, $this->posts, implode(' > ', $this->order));
        $this->assertNull($first);
        $this->assertSame([self::BUSY[$kind]], $second);
        $this->assertSame([self::BUSY[$kind]], $this->refusedRows());
        $this->assertSame(2, TacticalActionLog::count(), 'one row for each of the two');
    }

    /** Control: after a clear answer the bus and the pages send it again; the MCP tool has its own 24-hour refusal. */
    #[DataProvider('lanes')]
    public function test_the_same_send_after_a_clear_answer(string $kind, string $lane): void
    {
        $this->send($kind, $lane);
        $this->assertSame('ok', TacticalActionLog::sole()->result_status, 'the first answer is clear');
        $this->send($kind, $lane);

        $this->assertSame($lane === 'mcp tool' ? 1 : 2, $this->posts, implode(' > ', $this->order));
    }

    /** The tool's 24-hour check compares the timeout and the lock does not, so this shows that the tool gave the lock back. */
    #[DataProvider('kinds')]
    public function test_the_mcp_tool_gives_the_lock_back_after_a_clear_answer(string $kind): void
    {
        $this->send($kind, 'mcp tool');
        $this->send($kind, 'mcp tool', ['timeout' => 20]);

        $this->assertSame(2, $this->posts);
    }

    /** @return array<string, array{string, string}> */
    public static function earlierCalls(): array
    {
        $out = [];
        foreach (['command', 'script'] as $kind) {
            foreach (['executed', 'outcome_unknown'] as $status) {
                $out["{$kind}, {$status}"] = [$kind, $status];
            }
        }

        return $out;
    }

    #[DataProvider('earlierCalls')]
    public function test_the_mcp_tool_gives_the_lock_back_when_an_earlier_call_refuses_this_one(string $kind, string $status): void
    {
        TechnicianActionLog::creating(function (TechnicianActionLog $row) use ($status): void {
            $row->result_status = $row->result_status === 'executed' ? $status : $row->result_status;
        });
        $this->send($kind, 'mcp tool');
        $this->send($kind, 'mcp tool');
        $this->assertSame([$status, 'blocked'], TechnicianActionLog::orderBy('id')->pluck('result_status')->all());
        $this->assertSame([1, 1], [$this->posts, TacticalActionLog::count()], 'the tool refused before the bus');

        $this->assertSame(MatchingSendLock::HELD, $this->lockOfAnotherRequest($kind)->state);
    }

    #[DataProvider('lanes')]
    public function test_the_lock_is_given_back_when_the_send_throws(string $kind, string $lane): void
    {
        $this->withoutExceptionHandling();
        $this->whileOpen = fn () => throw new \LogicException('synthetic failure in the send');
        try {
            $this->send($kind, $lane);
        } catch (\LogicException) {
        }
        $this->assertSame([1, 0], [$this->posts, TacticalActionLog::count()], 'the first send threw and has no row');

        $this->assertNull($this->send($kind, $lane));
        $this->assertSame(2, $this->posts);
    }

    #[DataProvider('kinds')]
    public function test_a_lock_that_is_never_given_back_ends_after_90_seconds(string $kind): void
    {
        $this->freezeSecond();
        $this->assertTrue($this->lockOfAnotherRequest($kind)->isHeld());

        $this->travel(89)->seconds();
        $this->assertSame(self::BUSY[$kind], $this->dispatch($kind)->message);
        $this->assertSame(0, $this->posts);

        $this->travel(1)->seconds();
        $this->assertSame('ok', $this->dispatch($kind)->status);
        $this->assertSame(1, $this->posts);
    }

    /** @return array<string, array{string, array<string, mixed>, array<string, mixed>, int}> */
    public static function pairs(): array
    {
        return [
            'command, another device' => ['command', [], ['device' => 'PC-02'], 2],
            'command, another shell' => ['command', [], ['shell' => 'cmd'], 2],
            'command, another text' => ['command', [], ['cmd' => 'Other-Job'], 2],
            'command, another timeout' => ['command', [], ['timeout' => 20], 1],
            'command, texts that redact alike' => ['command', ['cmd' => 'net user admin Synthetic-One1'], ['cmd' => 'net user admin Synthetic-Two2'], 1],
            'script, another device' => ['script', [], ['device' => 'PC-02'], 2],
            'script, another script' => ['script', [], ['script' => 202], 2],
            'script, other arguments' => ['script', [], ['args' => '-Deep'], 2],
            'script, another timeout' => ['script', [], ['timeout' => 90], 1],
            'script, arguments that redact alike' => ['script', ['args' => '-Password Synthetic-One1'], ['args' => '-Password Synthetic-Two2'], 1],
        ];
    }

    #[DataProvider('pairs')]
    public function test_which_second_sends_are_held(string $kind, array $first, array $second, int $sends): void
    {
        $this->whileOpen = fn () => $this->dispatch($kind, $second);
        $this->dispatch($kind, $first);

        $this->assertSame($sends, $this->posts);
    }

    #[DataProvider('kinds')]
    public function test_another_lane_is_held_too(string $kind): void
    {
        $second = null;
        $this->whileOpen = function () use ($kind, &$second): void {
            $second = $this->send($kind, 'mcp tool');
        };
        $this->send($kind, 'device page');

        $this->assertSame([1, self::BUSY[$kind]], [$this->posts, $second]);
    }

    public function test_the_lock_name_is_a_hash_and_a_reboot_takes_none(): void
    {
        $store = HookedLockStore::install('lock');
        $action = new RebootAction;
        $result = app(TacticalActionService::class)->dispatch($action, $this->assets['PC-01'], $this->user, [], TacticalActionConfirmToken::issue($action->key(), 'AGENT-1', $this->user->id));
        $this->assertSame(['ok', 1, []], [$result->status, $this->posts, $store->names], 'a reboot is sent and asks for no lock');

        $this->dispatch('command');
        $this->dispatch('script');
        $this->assertCount(2, $store->names);
        foreach ($store->names as $name) {
            $this->assertMatchesRegularExpression('/\Atactical-matching-send:[0-9a-f]{64}\z/', $name);
        }
    }

    /** Every action class of the bus but the two that run a command or a script. */
    public function test_no_other_action_has_a_lock(): void
    {
        $others = [
            [new PatchAction, ['patch_id' => 1, 'action' => 'approve']], [new PatchInstallAction, []], [new PatchScanAction, []],
            [new RebootAction, []], [new RecoverAction, []], [new RemoteControlAction, ['type' => 'control']],
            [new ServiceControlAction('restart'), ['service_name' => 'Spooler']],
            [new ServiceStartTypeAction, ['service_name' => 'Spooler', 'start_type' => 'auto']],
            [new SetMaintenanceAction, ['enabled' => true]], [new ShutdownAction, []],
        ];
        $classes = [];
        foreach (glob(app_path('Services/Tactical/Actions/*.php')) as $file) {
            $class = 'App\\Services\\Tactical\\Actions\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, TacticalAction::class) && ! in_array($class, [RunCommandAction::class, RunScriptAction::class], true)) {
                $classes[] = $class;
            }
        }
        $this->assertEqualsCanonicalizing($classes, array_map(fn (array $other): string => $other[0]::class, $others));

        $store = HookedLockStore::install();
        $asked = [];
        foreach ($others as [$action, $params]) {
            $action->validateParams($params);
            if (app(TacticalActionService::class)->takeMatchingSendLock($action, $this->assets['PC-01'], $params) !== null) {
                $asked[] = $action->key();
            }
        }
        $this->assertSame([[], []], [$asked, $store->names]);
    }

    #[DataProvider('kinds')]
    public function test_another_action_ignores_a_passed_lock(string $kind): void
    {
        $this->assertTrue($this->lockOfAnotherRequest($kind)->isHeld());
        $busy = $this->lockOfAnotherRequest($kind);
        $this->assertSame(MatchingSendLock::BUSY, $busy->state);

        $action = new RebootAction;
        $result = app(TacticalActionService::class)->dispatch($action, $this->assets['PC-01'], $this->user, [], TacticalActionConfirmToken::issue($action->key(), 'AGENT-1', $this->user->id), matchingSend: $busy);

        $this->assertSame(['ok', null, 1], [$result->status, $result->message, $this->posts]);
    }

    public function test_a_caller_gets_no_lock_without_an_agent_or_with_params_that_are_not_valid(): void
    {
        $store = HookedLockStore::install();
        $bus = app(TacticalActionService::class);
        $noAgent = Asset::factory()->create(['client_id' => $this->client->id]);

        foreach (['command', 'script'] as $kind) {
            [$action, $params] = $this->action($kind);
            $this->assertNull($bus->takeMatchingSendLock($action, $noAgent, $params));
            $this->assertNull($bus->takeMatchingSendLock($action, $this->assets['PC-01'], ['timeout' => 'x'] + $params));
        }
        $this->assertSame([], $store->names);
    }

    /** @return array<string, array{string, string, string}> */
    public static function cacheFailures(): array
    {
        $out = [];
        foreach (self::lanes() as $name => [$kind, $lane]) {
            foreach (['lock', 'get'] as $point) {
                $out["{$name}, {$point}"] = [$kind, $lane, $point];
            }
        }

        return $out;
    }

    #[DataProvider('cacheFailures')]
    public function test_nothing_is_sent_when_the_cache_cannot_be_asked(string $kind, string $lane, string $point): void
    {
        $logged = $this->logLines();
        HookedLockStore::install($point);

        $error = $this->send($kind, $lane);

        $this->assertSame(0, $this->posts);
        $this->assertSame(self::UNAVAILABLE[$kind], $error);
        $this->assertSame([self::UNAVAILABLE[$kind]], $this->refusedRows());
        $this->assertSame(1, TacticalActionLog::count());
        $this->assertSame([['warning', '[Tactical] matching-send lock could not be taken', ['exception' => \RuntimeException::class]]], $logged->getArrayCopy(), 'the class of the error only');
    }

    #[DataProvider('kinds')]
    public function test_a_lock_that_the_cache_wrote_before_it_threw_is_given_back(string $kind): void
    {
        $store = HookedLockStore::install('after get');
        $this->assertSame(self::UNAVAILABLE[$kind], $this->dispatch($kind)->message);

        $store->failAt = null;
        $this->assertSame('ok', $this->dispatch($kind)->status);
        $this->assertSame(1, $this->posts);
    }

    /** @return \ArrayObject<int, array{string, string, array<string, mixed>}> the log lines about the lock or with the text of the cache error, as they come */
    private function logLines(): \ArrayObject
    {
        $lines = new \ArrayObject;
        Event::listen(function (MessageLogged $line) use ($lines): void {
            if (str_contains($line->message, 'matching-send lock') || str_contains($line->message.print_r($line->context, true), HookedLockStore::ERROR)) {
                $lines[] = [$line->level, $line->message, $line->context];
            }
        });

        return $lines;
    }

    /** The second call has begun and is about to take the lock; the first runs from start to end just before it does. */
    #[DataProvider('kinds')]
    public function test_the_mcp_tool_makes_its_24_hour_check_under_the_lock(string $kind): void
    {
        $ran = 0;
        HookedLockStore::install()->beforeTake = function () use ($kind, &$ran): void {
            $ran++;
            $this->send($kind, 'mcp tool');
        };

        $this->send($kind, 'mcp tool');

        $this->assertSame(1, $ran);
        $this->assertSame(1, $this->posts);
        $this->assertSame(['executed', 'blocked'], TechnicianActionLog::orderBy('id')->pluck('result_status')->all());
    }

    /** The second send has begun and is about to take the lock; the first runs from start to end just before it does, and its answer does not show whether it ran. */
    #[DataProvider('kinds')]
    public function test_the_bus_reads_its_24_hour_hold_under_the_lock(string $kind): void
    {
        $this->whileOpen = fn () => throw new ServerException('synthetic', new Request('POST', 'https://t.example.com/'), new Response(504));
        $first = null;
        HookedLockStore::install()->beforeTake = function () use ($kind, &$first): void {
            $first = $this->dispatch($kind)->status;
        };

        $second = $this->dispatch($kind);

        $this->assertSame(['outcome_unknown', 'blocked', 1], [$first, $second->status, $this->posts]);
        $this->assertStringContainsString('It was not sent again.', (string) $second->message);
        $this->assertNull($second->matchingSend, 'the 24-hour hold refused it, not the lock');
    }

    /** The second call comes when the bus has answered the first, just before the tool writes its own row. */
    #[DataProvider('kinds')]
    public function test_the_mcp_tool_holds_the_lock_until_its_own_row_is_written(string $kind): void
    {
        $second = [];
        TechnicianActionLog::creating(function (TechnicianActionLog $row) use ($kind, &$second): void {
            if ($row->result_status === 'executed' && $second === []) {
                $second[] = 'started';
                $second[] = $this->send($kind, 'mcp tool');
            }
        });

        $this->send($kind, 'mcp tool');

        $this->assertSame(1, $this->posts);
        $this->assertSame(['started', self::BUSY[$kind]], $second);
    }

    /** @return array<string, array{string, string, class-string, string}> */
    public static function rowsThatFail(): array
    {
        $out = [];
        foreach (['command', 'script'] as $kind) {
            foreach (['ok', 'error'] as $answer) {
                $out["{$kind}, {$answer}, bus"] = [$kind, 'bus', TacticalActionLog::class, $answer];
                $out["{$kind}, {$answer}, mcp tool, row of the bus"] = [$kind, 'mcp tool', TacticalActionLog::class, $answer];
                $out["{$kind}, {$answer}, mcp tool, own row"] = [$kind, 'mcp tool', TechnicianActionLog::class, $answer];
            }
        }

        return $out;
    }

    #[DataProvider('rowsThatFail')]
    public function test_a_send_whose_log_row_cannot_be_written_keeps_the_lock(string $kind, string $lane, string $model, string $answer): void
    {
        $this->withoutExceptionHandling();
        $this->freezeSecond();
        if ($answer === 'error') {
            $this->whileOpen = fn () => throw new ServerException('synthetic', new Request('POST', 'https://t.example.com/'), new Response(500));
        }
        $fail = true;
        $status = null;
        $model::creating(function ($row) use (&$fail, &$status): void {
            if ($fail) {
                $fail = false;
                $status = $row->result_status;
                throw new \LogicException('synthetic row failure');
            }
        });
        $first = null;
        try {
            $first = ['answered', $this->send($kind, $lane)];
        } catch (\LogicException $e) {
            $first = ['threw', $e->getMessage()];
        }
        $this->assertSame([false, 1], [$fail, $this->posts], 'the first was sent and its row failed');
        $this->assertSame($answer === 'error' ? 'error' : ($model === TechnicianActionLog::class ? 'executed' : 'ok'), $status);
        $this->assertSame($lane === 'bus' ? ['threw', 'synthetic row failure'] : ['answered', 'Tool execution failed: synthetic row failure'], $first, 'the failure is not hidden');

        $this->assertSame(self::BUSY[$kind], $this->send($kind, $lane));
        $this->assertSame(1, $this->posts);

        $this->travel(90)->seconds();
        $this->send($kind, $lane);
        $this->assertSame(2, $this->posts, 'the lock ended by itself');
    }

    /** The bus refuses here because of its 24-hour hold, so there is no send for the lock to stand for. */
    #[DataProvider('kinds')]
    public function test_a_refused_call_whose_own_row_cannot_be_written_gives_the_lock_back(string $kind): void
    {
        $this->withoutExceptionHandling();
        $this->dispatch($kind);
        $sent = TacticalActionLog::sole();
        TacticalActionLog::create(['result_status' => 'outcome_unknown'] + $sent->only($sent->getFillable()));
        TechnicianActionLog::creating(fn () => throw new \LogicException('synthetic row failure'));
        try {
            $this->send($kind, 'mcp tool');
        } catch (\LogicException) {
        }

        $this->assertSame([1, 1], [$this->posts, count($this->refusedRows())]);
        $this->assertSame(MatchingSendLock::HELD, $this->lockOfAnotherRequest($kind)->state);
    }

    #[DataProvider('lanes')]
    public function test_a_failure_to_give_the_lock_back_does_not_change_the_result(string $kind, string $lane): void
    {
        $logged = $this->logLines();
        HookedLockStore::install('release');

        $this->assertNull($this->send($kind, $lane));

        $this->assertSame(['ok'], TacticalActionLog::pluck('result_status')->all());
        $this->assertSame([['warning', '[Tactical] matching-send lock could not be given back', ['exception' => \RuntimeException::class]]], $logged->getArrayCopy());
    }

    #[DataProvider('kinds')]
    public function test_a_lock_that_ended_and_was_taken_by_another_request_is_not_given_back(string $kind): void
    {
        $this->freezeSecond();
        $other = null;
        $this->whileOpen = function () use ($kind, &$other): void {
            $this->travel(90)->seconds();
            $other = $this->lockOfAnotherRequest($kind);
        };
        $this->assertSame('ok', $this->dispatch($kind)->status);
        $this->assertTrue($other->isHeld(), 'the lock had ended, so another request could take it');

        $this->assertSame(self::BUSY[$kind], $this->dispatch($kind)->message);
        $this->assertSame(1, $this->posts);
    }

    #[DataProvider('kinds')]
    public function test_a_lock_the_caller_passes_is_used_and_not_given_back(string $kind): void
    {
        $lock = $this->lockOfAnotherRequest($kind);

        $this->assertSame('ok', $this->dispatch($kind, lock: $lock)->status);
        $this->assertSame(self::BUSY[$kind], $this->dispatch($kind)->message, 'the caller still has it');

        $lock->release();
        $this->assertSame('ok', $this->dispatch($kind)->status);
        $this->assertSame(2, $this->posts);
    }

    #[DataProvider('kinds')]
    public function test_a_passed_lock_for_something_else_does_not_stand_in(string $kind): void
    {
        $wrong = $this->lockOfAnotherRequest($kind, ['cmd' => 'Other-Job', 'args' => '-Other']);
        $this->whileOpen = fn () => $this->dispatch($kind);

        $this->dispatch($kind, lock: $wrong);

        $this->assertSame(1, $this->posts);
        $this->assertSame([self::BUSY[$kind]], $this->refusedRows());
    }

    #[DataProvider('kinds')]
    public function test_a_passed_lock_that_was_given_back_does_not_stand_in(string $kind): void
    {
        $lock = $this->lockOfAnotherRequest($kind);
        $lock->release();
        $second = null;
        $this->whileOpen = function () use ($kind, &$second): void {
            $second = $this->dispatch($kind)->message;
        };

        $this->assertSame('ok', $this->dispatch($kind, lock: $lock)->status);

        $this->assertSame([1, self::BUSY[$kind]], [$this->posts, $second], 'dispatch() took a lock of its own');
    }

    #[DataProvider('kinds')]
    public function test_a_passed_lock_that_was_left_to_end_by_itself_refuses_as_busy(string $kind): void
    {
        $lock = $this->lockOfAnotherRequest($kind);
        $lock->keepUntilItEnds();

        $result = $this->dispatch($kind, lock: $lock);

        $this->assertSame([MatchingSendLock::BUSY, self::BUSY[$kind], 0], [$result->matchingSend, $result->message, $this->posts]);
    }

    /** The tool's own 24-hour check would refuse this call too; with the lock busy, the lock's sentence is the answer. */
    #[DataProvider('kinds')]
    public function test_the_mcp_tool_says_busy_when_an_earlier_call_would_refuse_it_too(string $kind): void
    {
        $this->assertNull($this->send($kind, 'mcp tool'));
        $this->assertTrue($this->lockOfAnotherRequest($kind)->isHeld());

        $this->assertSame(self::BUSY[$kind], $this->send($kind, 'mcp tool'));
        $this->assertSame([1, [self::BUSY[$kind]]], [$this->posts, $this->refusedRows()]);
    }

    /** @return array<string, array{string, string|list<string>, string, int}> */
    public static function doubleFailures(): array
    {
        $out = [];
        foreach (['command', 'script'] as $kind) {
            $out["{$kind}, not taken and not given back"] = [$kind, ['after get', 'release'], 'blocked', 0];
            $out["{$kind}, not taken and not logged"] = [$kind, 'lock', 'blocked', 0];
            $out["{$kind}, not given back and not logged"] = [$kind, 'release', 'ok', 1];
        }

        return $out;
    }

    /** @param string|list<string> $failAt */
    #[DataProvider('doubleFailures')]
    public function test_a_second_failure_does_not_change_the_result(string $kind, string|array $failAt, string $status, int $sends): void
    {
        $logFailed = 0;
        if (is_string($failAt)) {
            Event::listen(function (MessageLogged $line) use (&$logFailed): void {
                if (str_contains($line->message, 'matching-send lock')) {
                    $logFailed++;
                    throw new \RuntimeException('synthetic log failure');
                }
            });
        }
        HookedLockStore::install($failAt);

        try {
            $result = $this->dispatch($kind);
            $got = [$result->status, $result->message];
        } catch (\RuntimeException $e) {
            $got = ['threw', $e->getMessage()];
        }

        $this->assertSame([$status, $status === 'ok' ? null : self::UNAVAILABLE[$kind], $sends], [...$got, $this->posts]);
        $this->assertSame([$status], TacticalActionLog::pluck('result_status')->all());
        $this->assertSame(is_string($failAt) ? 1 : 0, $logFailed);
    }

    private function stagedRun(string $kind): TechnicianRun
    {
        [, $params] = $this->action($kind);
        $input = $kind === 'command' ? $params : ['script_id' => $this->scripts[201]->id, 'timeout' => 60];
        $this->assertNull($this->toolError($this->callTool("tactical_stage_{$kind}", $input + ['ticket_id' => $this->ticket->id])));

        return TechnicianRun::sole();
    }

    /** @return array<string, array{string, string}> */
    public static function refusals(): array
    {
        return [
            'command, busy' => ['command', 'busy'], 'command, unavailable' => ['command', 'unavailable'],
            'script, busy' => ['script', 'busy'], 'script, unavailable' => ['script', 'unavailable'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_approval_goes_back_to_awaiting_approval(string $kind, string $why): void
    {
        $run = $this->stagedRun($kind);
        $store = HookedLockStore::install($why === 'busy' ? null : 'get');
        $lock = $why === 'busy' ? $this->lockOfAnotherRequest($kind) : null;

        $result = app(StaffTacticalActionToolExecutor::class)->approveStagedRun($run, $this->user->id);

        $this->assertSame(0, $this->posts);
        $this->assertSame('gate_declined', $result->status);
        $this->assertSame('Nothing was sent: '.($why === 'busy' ? self::BUSY : self::UNAVAILABLE)[$kind], $result->message);
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
        $this->assertSame(1, TacticalActionLog::count());

        $lock?->release();
        $store->failAt = null;
        $this->assertSame('executed', app(StaffTacticalActionToolExecutor::class)->approveStagedRun($run->fresh(), $this->user->id)->status);
        $this->assertSame(1, $this->posts);
    }

    /** Only a script is ever in the offline queue. */
    public function test_a_refused_reconnect_run_goes_back_to_the_offline_queue(): void
    {
        $run = $this->stagedRun('script');
        $queued = ['state' => TechnicianRunState::QueuedOffline->value, 'queued_agent_id' => 'AGENT-1', 'queued_dedup_key' => 'synthetic-key'];
        TechnicianRun::whereKey($run->id)->update($queued + ['queued_at' => now(), 'expires_at' => now()->addDay()]);
        $run->fresh()->update(['proposed_meta' => $run->proposed_meta + ['queued_approver_id' => $this->user->id]]);
        $lock = $this->lockOfAnotherRequest('script');

        $result = app(StaffTacticalActionToolExecutor::class)->runQueuedOnReconnect($run->fresh());

        $this->assertSame(0, $this->posts);
        $this->assertSame('Nothing was sent: '.self::BUSY['script'], $result->message);
        $this->assertSame($queued, array_intersect_key($run->fresh()->getAttributes(), $queued));

        $lock->release();
        $this->assertSame('executed', app(StaffTacticalActionToolExecutor::class)->runQueuedOnReconnect($run->fresh())->status);
        $this->assertSame(1, $this->posts);
    }

    /** A lock passed in as refused stays refused, also when a new take would succeed. */
    #[DataProvider('kinds')]
    public function test_a_passed_lock_that_was_refused_is_not_taken_again(string $kind): void
    {
        $store = HookedLockStore::install('get');
        $unavailable = $this->lockOfAnotherRequest($kind);
        $store->failAt = null;
        $first = $this->dispatch($kind, lock: $unavailable);
        $this->assertSame([self::UNAVAILABLE[$kind], 0], [$first->message, $this->posts]);

        $holder = $this->lockOfAnotherRequest($kind);
        $busy = $this->lockOfAnotherRequest($kind);
        $holder->release();
        $second = $this->dispatch($kind, lock: $busy);
        $this->assertSame([self::BUSY[$kind], 0], [$second->message, $this->posts]);
    }

    /** A cache error in one request leaves the lock of another. */
    #[DataProvider('kinds')]
    public function test_a_cache_error_does_not_drop_the_lock_of_another_request(string $kind): void
    {
        $store = HookedLockStore::install();
        $this->assertTrue($this->lockOfAnotherRequest($kind)->isHeld());
        $store->failAt = 'get';
        $this->assertSame(self::UNAVAILABLE[$kind], $this->dispatch($kind)->message);
        $store->failAt = null;

        $this->assertSame([self::BUSY[$kind], 0], [$this->dispatch($kind)->message, $this->posts]);
    }

    /** With the cache failing, the lock's sentence is the answer, not the tool's own refusal. */
    #[DataProvider('kinds')]
    public function test_the_mcp_tool_says_unavailable_when_an_earlier_call_would_refuse_it_too(string $kind): void
    {
        $store = HookedLockStore::install();
        $this->assertNull($this->send($kind, 'mcp tool'));
        $store->failAt = 'get';

        $this->assertSame(self::UNAVAILABLE[$kind], $this->send($kind, 'mcp tool'));
        $this->assertSame([1, [self::UNAVAILABLE[$kind]]], [$this->posts, $this->refusedRows()]);
    }

    /** The refusal names the lock when a 24-hour hold applies as well. */
    #[DataProvider('kinds')]
    public function test_a_busy_lock_is_named_before_a_24_hour_hold(string $kind): void
    {
        $this->whileOpen = fn () => throw new ServerException('synthetic', new Request('POST', 'https://t.example.com/'), new Response(504));
        $first = $this->dispatch($kind)->status;
        $held = $this->lockOfAnotherRequest($kind);

        $second = $this->dispatch($kind);

        $this->assertTrue($held->isHeld());
        $this->assertSame(
            ['outcome_unknown', 'blocked', MatchingSendLock::BUSY, self::BUSY[$kind], 1],
            [$first, $second->status, $second->matchingSend, $second->message, $this->posts],
        );
    }

    /** @return array<string, array{string, string}> */
    public static function reasonsWithAnotherOutcome(): array
    {
        $out = [];
        foreach (['no_vendor_request', 'matching_send_in_progress', 'matching_send_check_failed'] as $reason) {
            foreach (['completed', 'submitted', 'uncertain'] as $outcome) {
                $out["{$reason}, {$outcome}"] = [$reason, $outcome];
            }
        }

        return $out;
    }

    #[DataProvider('reasonsWithAnotherOutcome')]
    public function test_a_not_sent_reason_goes_only_with_failed(string $reason, string $outcome): void
    {
        $got = 'accepted';
        try {
            app(ScheduledCoordinator::class)->settle(0, 'synthetic', $outcome, $reason);
        } catch (\InvalidArgumentException $e) {
            $got = $e->getMessage();
        }

        $this->assertSame('invalid_reason', $got);
    }
}
