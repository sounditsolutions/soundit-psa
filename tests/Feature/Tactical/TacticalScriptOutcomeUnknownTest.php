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
use App\Models\TicketNote;
use App\Models\User;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\Actions\RunScriptAction;
use App\Services\Tactical\Actions\TacticalActionResult;
use App\Services\Tactical\TacticalActionConfirmToken;
use App\Services\Tactical\TacticalActionService;
use App\Services\Tactical\TacticalClient;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #8354: a script run with no answer that shows whether it ran is outcome_unknown
 * in every lane: the bus, the asset and ticket pages, the MCP tool and an approved
 * proposal. The first history read is refused in most cases, so the POST's answer
 * is what the action classifies.
 */
class TacticalScriptOutcomeUnknownTest extends TestCase
{
    use RefreshDatabase;

    private const SENTENCE = 'The script was sent, but Tactical gave no answer that shows whether it ran. It may have run. Do not run it again before checking the device.';

    /** @var array<int, array{request: Request}> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-03-02 10:00:30');
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
    }

    /** @param list<Response|\Throwable|\Closure> $queue */
    private function bindClient(array $queue): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient(['base_uri' => 'https://t.example.com/', 'handler' => $stack])));
    }

    private function noHistory(): Response
    {
        return new Response(403, [], '');
    }

    private function answer(mixed $body): Response
    {
        return new Response(200, [], (string) json_encode($body));
    }

    private function curlFailure(int $errno, int $requestSize): ConnectException
    {
        return new ConnectException("cURL error {$errno}", new Request('POST', 'x'), null, ['errno' => $errno, 'request_size' => $requestSize]);
    }

    private function postCount(): int
    {
        return count(array_filter($this->history, fn (array $h): bool => $h['request']->getMethod() === 'POST'));
    }

    /** @return array{client: Client, asset: Asset, ticket: Ticket, script: TacticalScript} */
    private function fixture(): array
    {
        $client = Client::factory()->create();
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'AGENT-1', 'hostname' => 'PC-01', 'status' => 'online', 'synced_at' => now()]);
        $ticket = Ticket::factory()->for($client)->create();
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);
        $script = TacticalScript::create(['tactical_script_id' => 201, 'name' => 'Disk Health', 'shell' => 'powershell', 'hidden' => false, 'synced_at' => now()]);

        return compact('client', 'asset', 'ticket', 'script');
    }

    private function dispatch(Asset $asset, string $args = '-Check Disk', int $script = 201, int $timeout = 60): TacticalActionResult
    {
        return app(TacticalActionService::class)->dispatch(
            new RunScriptAction, $asset->refresh(), User::factory()->create(),
            ['tactical_script_id' => $script, 'args' => $args, 'timeout' => $timeout],
        );
    }

    // ── the bus ─────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function bareWords(): array
    {
        return ['timeout' => ['timeout'], 'natsdown' => ['natsdown'], 'a made-up word' => ['flibbertigibbet']];
    }

    #[DataProvider('bareWords')]
    public function test_a_bare_word_is_outcome_unknown_and_the_audit_row_keeps_it(string $word): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer($word)]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $result->status);
        $this->assertSame(self::SENTENCE, $result->message);
        $row = TacticalActionLog::sole();
        $this->assertSame('outcome_unknown', $row->result_status);
        $this->assertSame($word, $row->output);
        $this->assertNull($row->retcode);
    }

    /** @return array<string, array{int}> */
    public static function lostAnswers(): array
    {
        return ['timed out' => [28], 'closed with no answer' => [52], 'reset while waiting' => [56]];
    }

    #[DataProvider('lostAnswers')]
    public function test_a_script_that_was_sent_and_got_no_answer_is_outcome_unknown(int $errno): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->curlFailure($errno, 149)]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $result->status);
        $this->assertSame(self::SENTENCE, $result->message);
        $this->assertSame('outcome_unknown', TacticalActionLog::sole()->result_status);
    }

    public function test_two_new_history_rows_after_the_send_are_outcome_unknown(): void
    {
        $f = $this->fixture();
        $row = fn (int $id): array => ['id' => $id, 'script' => 201, 'script_results' => ['stdout' => 'done', 'retcode' => 0]];
        $this->bindClient([
            $this->answer(['count' => 1, 'results' => [$row(10)]]),
            $this->answer('done'),
            $this->answer(['count' => 3, 'results' => [$row(12), $row(11), $row(10)]]),
        ]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $result->status);
        $this->assertSame('done', $result->stdout);
    }

    /** @return array<string, array{bool, Response|\Throwable}> whether the paged address answers, and the read after the send */
    public static function laterReadsThatShowNothing(): array
    {
        $word = new Response(200, [], '"timeout"');

        return [
            'a bare word from the paged address' => [true, $word],
            'a bare word from the old address' => [false, $word],
            'HTTP 500' => [true, new Response(500, [], '')],
            'timed out' => [true, new ConnectException('cURL error 28', new Request('GET', 'x'), null, ['errno' => 28, 'request_size' => 100])],
        ];
    }

    #[DataProvider('laterReadsThatShowNothing')]
    public function test_a_later_history_read_that_shows_nothing_is_outcome_unknown_with_one_audit_row(bool $paged, Response|\Throwable $later): void
    {
        $f = $this->fixture();
        $before = $paged ? [$this->answer(['count' => 0, 'results' => []])] : [new Response(404, [], ''), $this->answer([])];
        $this->bindClient([...$before, $this->answer('real output'), $later]);

        try {
            $status = $this->dispatch($f['asset'])->status;
        } catch (\Throwable $e) {
            $status = $e::class;
        }

        $this->assertSame('outcome_unknown', $status);
        $this->assertSame([['outcome_unknown', 'real output']], TacticalActionLog::get()->map(fn ($row): array => [$row->result_status, $row->output])->all());
        $this->assertSame([...array_fill(0, count($before), 'GET'), 'POST', 'GET'], array_map(fn (array $h): string => $h['request']->getMethod(), $this->history));
    }

    /** @return array<string, array{string}> */
    public static function natsMarkers(): array
    {
        return ['natsdown' => ['"natsdown"'], 'nats timeout' => ['"nats timeout"']];
    }

    #[DataProvider('natsMarkers')]
    public function test_a_400_that_names_a_nats_failure_is_outcome_unknown_for_a_script(string $body): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response(400, [], $body)]);

        $this->assertSame('outcome_unknown', $this->dispatch($f['asset'])->status);
    }

    /** @return array<string, array{int}> */
    public static function neverSent(): array
    {
        return ['refused' => [7], 'timed out before connecting' => [28]];
    }

    #[DataProvider('neverSent')]
    public function test_a_connection_that_never_opened_stays_offline(int $errno): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->curlFailure($errno, 0)]);

        $this->assertSame('offline', $this->dispatch($f['asset'])->status);
    }

    public function test_a_400_that_says_the_agent_is_offline_stays_offline(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response(400, [], '"Unable to contact the agent"')]);

        $this->assertSame('offline', $this->dispatch($f['asset'])->status);
    }

    public function test_a_400_that_only_says_timeout_is_not_offline(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response(400, [], '"timeout"')]);

        $this->assertSame('error', $this->dispatch($f['asset'])->status);
        $this->assertSame('error', TacticalActionLog::sole()->result_status);
    }

    public function test_a_403_whose_text_names_natsdown_stays_an_error(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response(403, [], '"natsdown"')]);

        $this->assertSame('error', $this->dispatch($f['asset'])->status);
    }

    // ── the hold ────────────────────────────────────────────────────────

    public function test_a_matching_script_is_held_for_24_hours_and_the_refusal_says_why_and_until_when(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer('timeout'), $this->noHistory(), $this->answer('timeout')]);
        $this->assertSame('outcome_unknown', $this->dispatch($f['asset'])->status);

        Carbon::setTestNow('2026-03-03 10:00:29');
        $held = $this->dispatch($f['asset'], timeout: 300);

        $this->assertSame('blocked', $held->status);
        $this->assertSame('This script was sent to this device with matching arguments and may have run. No answer showed whether it did. It was not sent again. Refused until Mar 3, 2026 10:01 AM UTC. Check the device.', $held->message);
        $this->assertSame(1, $this->postCount(), 'the held run was not sent');

        Carbon::setTestNow('2026-03-03 10:01:00');
        $this->assertSame('outcome_unknown', $this->dispatch($f['asset'])->status, 'sent again at the time the refusal named');
        $this->assertSame(2, $this->postCount());
    }

    public function test_the_latest_unknown_run_sets_the_end_of_the_hold(): void
    {
        $f = $this->fixture();
        foreach (['2026-03-02 08:00:00', '2026-03-02 09:30:00'] as $at) {
            Carbon::setTestNow($at);
            TacticalActionLog::create([
                'actor_label' => 'x', 'action_key' => 'tactical.run_script', 'agent_id' => 'AGENT-1', 'target_label' => 'PC-01',
                'params' => ['tactical_script_id' => 201, 'args' => ['-Check', 'Disk'], 'timeout' => 60],
                'result_status' => 'outcome_unknown', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
        }
        $this->bindClient([]);

        $this->assertStringContainsString('Refused until Mar 3, 2026 9:30 AM UTC.', (string) $this->dispatch($f['asset'])->message);
    }

    public function test_the_end_of_the_hold_is_rounded_up_and_shown_in_the_app_timezone(): void
    {
        Setting::setValue('app_timezone', 'America/Los_Angeles');

        $this->assertSame('Mar 3, 2026 2:01 AM PST', TacticalActionService::holdEndText(Carbon::parse('2026-03-03 10:00:10', 'UTC')));
    }

    public function test_another_script_other_arguments_or_another_agent_is_not_held(): void
    {
        $f = $this->fixture();
        $other = Asset::factory()->create(['hostname' => 'PC-02']);
        TacticalAsset::create(['asset_id' => $other->id, 'agent_id' => 'AGENT-2', 'hostname' => 'PC-02', 'status' => 'online']);
        $this->bindClient(array_merge(...array_fill(0, 4, [$this->noHistory(), $this->answer('timeout')])));
        $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $this->dispatch($f['asset'], script: 202)->status);
        $this->assertSame('outcome_unknown', $this->dispatch($f['asset'], args: '-Check Memory')->status);
        $this->assertSame('outcome_unknown', $this->dispatch($other)->status);
        $this->assertSame(4, $this->postCount());
    }

    public function test_arguments_that_redact_alike_are_held_together(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer('timeout')]);
        $this->dispatch($f['asset'], args: '-Password first-synthetic-value');

        $held = $this->dispatch($f['asset'], args: '-Password second-synthetic-value');

        $this->assertSame('blocked', $held->status);
        $this->assertStringNotContainsString('synthetic-value', (string) json_encode(TacticalActionLog::pluck('params')));
    }

    public function test_an_ok_or_offline_run_does_not_hold(): void
    {
        $f = $this->fixture();
        $this->bindClient([
            $this->noHistory(), $this->answer(['stdout' => 'x', 'retcode' => 0]),
            $this->noHistory(), $this->curlFailure(7, 0),
            $this->noHistory(), $this->answer(['stdout' => 'x', 'retcode' => 0]),
        ]);

        $this->assertSame('ok', $this->dispatch($f['asset'])->status);
        $this->assertSame('offline', $this->dispatch($f['asset'])->status);
        $this->assertSame('ok', $this->dispatch($f['asset'])->status);
    }

    // ── the two page buttons ──────────────────────────────────────────────────────

    public function test_the_ticket_button_shows_the_fixed_sentence_and_adds_no_note(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer('timeout')]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('tickets.run-tactical-script', $f['ticket']), ['asset_id' => $f['asset']->id, 'script_id' => $f['script']->id, 'timeout' => 60])
            ->assertStatus(500)
            ->assertExactJson(['error' => self::SENTENCE]);

        $this->assertSame(0, TicketNote::where('ticket_id', $f['ticket']->id)->count());
        $this->assertSame($f['ticket']->id, TacticalActionLog::sole()->ticket_id);
    }

    public function test_the_asset_button_shows_the_fixed_sentence(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->curlFailure(28, 149)]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('assets.run-tactical-script', $f['asset']), ['script_id' => $f['script']->id, 'timeout' => 600])
            ->assertStatus(500)
            ->assertExactJson(['error' => self::SENTENCE]);
    }

    // ── MCP and approval ────────────────────────────────────────────────

    private function callTool(string $name, array $f): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => [
                'client_id' => $f['client']->id, 'ticket_id' => $f['ticket']->id, 'hostname' => 'PC-01',
                'script_id' => $f['script']->id, 'args' => '-Check Disk', 'timeout' => 120, 'reason' => 'Check the disk.',
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        return (array) json_decode((string) $response->json('result.content.0.text'), true);
    }

    public function test_the_mcp_tool_returns_the_answer_text_then_refuses_with_the_end_time(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer('disk is fine')]);

        $first = $this->decoded($this->callTool('tactical_run_script', $f));
        $this->assertSame(self::SENTENCE, $first['error']);
        $this->assertSame('outcome_unknown', $first['tactical_status']);
        $this->assertSame('disk is fine', $first['stdout'] ?? null);
        $this->assertSame(1, TechnicianActionLog::where('result_status', 'outcome_unknown')->count());

        $again = $this->decoded($this->callTool('tactical_run_script', $f));
        $this->assertSame('blocked', $again['tactical_status']);
        $this->assertStringContainsString('its outcome is unknown; it may have run', $again['error']);
        $this->assertStringEndsWith('This refusal ends Mar 3, 2026 10:01 AM UTC.', $again['error']);
        $this->assertSame(1, $this->postCount());
    }

    public function test_the_mcp_refusal_names_the_end_set_by_the_latest_unknown_run(): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), $this->answer('timeout')]);
        $this->callTool('tactical_run_script', $f);
        Carbon::setTestNow('2026-03-02 12:00:00');
        TechnicianActionLog::where('result_status', 'outcome_unknown')->sole()->replicate()->save();

        $this->assertStringEndsWith('This refusal ends Mar 3, 2026 12:00 PM UTC.', $this->decoded($this->callTool('tactical_run_script', $f))['error']);
    }

    /** @return array<string, array{string}> */
    public static function unknownOutcomes(): array
    {
        return ['bare natsdown' => ['natsdown'], 'timed out after sending' => ['']];
    }

    #[DataProvider('unknownOutcomes')]
    public function test_an_approved_script_with_an_unknown_outcome_is_closed_and_not_queued(string $word): void
    {
        $f = $this->fixture();
        $this->assertTrue(\App\Support\TacticalConfig::offlineQueueEnabled(), 'precondition: the offline queue is on');
        $run = TechnicianRun::findOrFail($this->decoded($this->callTool('tactical_stage_script', $f))['run_id']);
        $this->bindClient([$this->noHistory(), $word !== '' ? $this->answer($word) : $this->curlFailure(28, 149)]);

        $approval = app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);

        $this->assertSame('gate_declined', $approval->status);
        $this->assertSame('The approved script was sent, but Tactical gave no answer that shows whether it ran; it may have run. The run is closed, not reopened for re-approval. Check the device to find out whether it ran.', $approval->message);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
        $this->assertNull($run->fresh()->queued_at);
        $this->assertSame(0, TechnicianRun::where('state', TechnicianRunState::QueuedOffline->value)->count());
        $statuses = TechnicianActionLog::where('run_id', $run->id)->pluck('result_status')->all();
        $this->assertContains('outcome_unknown', $statuses);
        $this->assertNotContains('executed', $statuses);

        $again = $this->decoded($this->callTool('tactical_stage_script', $f));
        $this->assertSame('blocked', $again['tactical_status'] ?? null);
        $this->assertStringEndsWith('This refusal ends Mar 3, 2026 10:01 AM UTC.', $again['error']);
    }

    /** #6197: another request takes the run's claim while the script is being sent. */
    public function test_an_approved_script_with_an_unknown_outcome_whose_claim_was_lost_says_the_run_was_not_closed(): void
    {
        $f = $this->fixture();
        $run = TechnicianRun::findOrFail($this->decoded($this->callTool('tactical_stage_script', $f))['run_id']);
        $this->bindClient([$this->noHistory(), function () use ($run): Response {
            TechnicianRun::whereKey($run->id)->update(['claimed_at' => now()->addMinute()]);

            return $this->answer('timeout');
        }]);

        $approval = app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);

        $this->assertSame('gate_declined', $approval->status);
        $this->assertSame('The approved script was sent, but Tactical gave no answer that shows whether it ran; it may have run. The run was not closed: this request no longer holds it, and this request did not reopen it. Check the device to find out whether it ran, and check the run before acting on it again.', $approval->message);
        $this->assertSame(TechnicianRunState::Executing, $run->fresh()->state);
        $this->assertSame(1, $this->postCount());
    }

    // ── #9581: a proxy's error answer to the send ───────────────────────

    /** @return array<string, array{int}> */
    public static function proxyErrors(): array
    {
        return ['HTTP 502' => [502], 'HTTP 503' => [503], 'HTTP 504' => [504], 'HTTP 524' => [524]];
    }

    /** @param list<array<string, mixed>> $rows */
    private function historyPage(array $rows): Response
    {
        return $this->answer(['count' => count($rows), 'results' => $rows]);
    }

    #[DataProvider('proxyErrors')]
    public function test_a_proxy_error_on_the_send_is_outcome_unknown_and_holds_the_script(int $status): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response($status, [], '<html>proxy page</html>'), $this->noHistory(), $this->answer('timeout')]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $result->status);
        $this->assertSame(self::SENTENCE, $result->message);
        $row = TacticalActionLog::sole();
        $this->assertSame('outcome_unknown', $row->result_status);
        $this->assertStringNotContainsString('proxy page', $row->output.$row->message);

        Carbon::setTestNow('2026-03-03 10:00:29');
        $this->assertSame('blocked', $this->dispatch($f['asset'])->status);
        $this->assertSame(1, $this->postCount());

        Carbon::setTestNow('2026-03-03 10:00:31');
        $this->dispatch($f['asset']);
        $this->assertSame(2, $this->postCount());
    }

    /** The new row can be another run of the same script, so it is not read. */
    #[DataProvider('proxyErrors')]
    public function test_a_proxy_error_is_outcome_unknown_when_the_history_has_a_new_row_with_a_return_code(int $status): void
    {
        $f = $this->fixture();
        $this->bindClient([
            $this->historyPage([['id' => 10, 'script' => 201]]),
            new Response($status, [], ''),
            $this->historyPage([
                ['id' => 11, 'script' => 201, 'script_results' => ['stdout' => 'disk is fine', 'stderr' => '', 'retcode' => 0]],
                ['id' => 10, 'script' => 201],
            ]),
        ]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('outcome_unknown', $result->status);
        $this->assertNull($result->retcode);
        $this->assertSame(self::SENTENCE, $result->message);
        $this->assertStringNotContainsString('disk is fine', (string) TacticalActionLog::sole()->output);
        $this->assertSame(['GET', 'POST'], array_map(fn (array $sent): string => $sent['request']->getMethod(), $this->history));
        $this->assertSame('blocked', $this->dispatch($f['asset'])->status);
    }

    #[DataProvider('proxyErrors')]
    public function test_the_mcp_tool_says_the_script_may_have_run_after_a_proxy_error(int $status): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->noHistory(), new Response($status, [], '')]);

        $first = $this->decoded($this->callTool('tactical_run_script', $f));
        $this->assertSame(self::SENTENCE, $first['error']);
        $this->assertSame('outcome_unknown', $first['tactical_status']);
        $this->assertSame('blocked', $this->decoded($this->callTool('tactical_run_script', $f))['tactical_status']);
        $this->assertSame(1, $this->postCount());
    }

    #[DataProvider('proxyErrors')]
    public function test_an_approved_script_that_got_a_proxy_error_is_closed_and_not_queued(int $status): void
    {
        $f = $this->fixture();
        $this->assertTrue(\App\Support\TacticalConfig::offlineQueueEnabled(), 'precondition: the offline queue is on');
        $run = TechnicianRun::findOrFail($this->decoded($this->callTool('tactical_stage_script', $f))['run_id']);
        $this->bindClient([$this->noHistory(), new Response($status, [], '')]);

        $approval = app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);

        $this->assertSame('gate_declined', $approval->status);
        $this->assertSame('The approved script was sent, but Tactical gave no answer that shows whether it ran; it may have run. The run is closed, not reopened for re-approval. Check the device to find out whether it ran.', $approval->message);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
        $this->assertNull($run->fresh()->queued_at);
        $this->assertSame(1, $this->postCount());
    }

    /** A run from the offline queue goes the same way: it is closed, not put back on the queue. */
    #[DataProvider('proxyErrors')]
    public function test_a_queued_script_that_got_a_proxy_error_is_closed_and_not_queued_again(int $status): void
    {
        $f = $this->fixture();
        $run = TechnicianRun::findOrFail($this->decoded($this->callTool('tactical_stage_script', $f))['run_id']);
        $this->bindClient([$this->noHistory(), new Response(400, [], '"Unable to contact the agent"')]);
        app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);
        $this->assertSame(TechnicianRunState::QueuedOffline, $run->fresh()->state, 'precondition: the run is on the offline queue');

        $this->history = [];
        $this->bindClient([$this->noHistory(), new Response($status, [], '')]);
        $result = app(StaffTacticalActionToolExecutor::class)->runQueuedOnReconnect($run->fresh());

        $this->assertSame(1, $this->postCount());
        $this->assertSame('gate_declined', $result->status);
        $this->assertStringContainsString('it may have run. The run is closed', (string) $result->message);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
    }

    /** @return array<string, array{int}> */
    public static function otherServerErrors(): array
    {
        return ['HTTP 500' => [500], 'HTTP 501' => [501], 'HTTP 505' => [505], 'HTTP 520' => [520], 'HTTP 521' => [521], 'HTTP 522' => [522], 'HTTP 523' => [523]];
    }

    #[DataProvider('otherServerErrors')]
    public function test_another_server_error_on_the_send_stays_an_error(int $status): void
    {
        $f = $this->fixture();
        $this->bindClient([$this->historyPage([['id' => 10, 'script' => 201]]), new Response($status, [], '')]);

        $result = $this->dispatch($f['asset']);

        $this->assertSame('error', $result->status);
        $this->assertSame("Tactical API error (HTTP {$status})", $result->message);
        $this->assertCount(2, $this->history);
    }

    #[DataProvider('proxyErrors')]
    public function test_a_command_that_got_a_proxy_error_stays_an_error(int $status): void
    {
        $f = $this->fixture();
        $this->bindClient([new Response($status, [], '')]);

        $action = new RunCommandAction;
        $user = User::factory()->create();
        $params = ['cmd' => 'hostname', 'shell' => 'cmd', 'timeout' => 30];
        $token = TacticalActionConfirmToken::issue($action->key(), 'AGENT-1', $user->id, $action->payloadHash($action->validateParams($params)));

        $result = app(TacticalActionService::class)->dispatch($action, $f['asset']->refresh(), $user, $params, $token);

        $this->assertSame(1, $this->postCount());
        $this->assertSame('error', $result->status);
    }
}
