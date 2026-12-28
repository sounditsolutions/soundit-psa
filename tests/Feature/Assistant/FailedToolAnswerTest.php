<?php

namespace Tests\Feature\Assistant;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Agent\TechnicianAgent;
use App\Services\Ai\AiClient;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\Cipp\CippClientException;
use App\Services\Cipp\CippWriteHttpException;
use App\Services\Cipp\CippWriteNotSentException;
use App\Services\Cipp\CippWriteUnconfirmedException;
use App\Services\Level\LevelClient;
use App\Services\Level\LevelClientException;
use App\Services\Mcp\PsaVersionTool;
use App\Services\Ninja\NinjaClient;
use App\Services\Ninja\NinjaClientException;
use App\Services\Tactical\Actions\PatchScanAction;
use App\Services\Tactical\TacticalActionService;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Services\Tactical\TacticalReadOnlyToolset;
use App\Services\TicketService;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Repository as CacheInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesMappedTacticalAgents;
use Tests\TestCase;

/**
 * What the AI is told outside triage when a NinjaRMM, Level or Tactical read fails, when
 * the assistant cannot create a ticket, and when an error escapes a tool. Of the errors
 * that escape a staff MCP tool, only a client error of NinjaRMM, Level, Tactical or CIPP
 * that is not a CIPP write gives the fixed sentence; escaped() has examples of both.
 */
class FailedToolAnswerTest extends TestCase
{
    use CreatesMappedTacticalAgents;
    use RefreshDatabase;

    /** A tenant, a computer, a user and a note, as an error or a vendor's answer could hold them. */
    private const TEXT = 'dana-tenant.example.test DANA-LAPTOP owned by dana.field: "note about payroll"';

    private const NOT_EMPTY = ' This is not an empty result.';

    private Client $client;

    private User $user;

    private Ticket $ticket;

    private Asset $asset;

    /** Requests that reached a vendor's handler(). */
    private int $asked = 0;

    /** @var array<int, array<string, mixed>> requests sent to the AI */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('ninja_enabled', '1');
        Setting::setValue('ninja_client_id', 'synthetic');
        Setting::setEncrypted('ninja_client_secret', 'synthetic');
        Setting::setValue('level_enabled', '1');
        Setting::setEncrypted('level_api_key', 'synthetic');
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic');
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'synthetic');
        $this->user = User::factory()->create();
        $this->client = Client::factory()->create(['ninja_org_id' => 7]);
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'contact_id' => null, 'subject' => 'slow', 'description' => 'it is slow']);
        $this->asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => 'DANA-LAPTOP', 'ninja_id' => 41, 'level_id' => 'lvl-1']);
        $this->createMappedTacticalAgent(['asset_id' => $this->asset->id, 'agent_id' => 'agent-1', 'hostname' => 'DANA-LAPTOP']);
    }

    /** @return array<string, array{int|null, string}> the vendor's status (null: no answer in time), the sentence's middle */
    public static function kinds(): array
    {
        return [
            'not found' => [404, 'Kind: not found. HTTP status: 404.'],
            'timed out' => [null, 'Kind: timed out.'],
            'refused' => [403, 'Kind: refused. HTTP status: 403.'],
            'other' => [500, 'Kind: other. HTTP status: 500.'],
        ];
    }

    #[DataProvider('kinds')]
    public function test_ninja_reads(?int $status, string $kind): void
    {
        foreach (['ninja_search_devices' => ['query' => 'DANA-LAPTOP'], 'ninja_get_device' => ['device_id' => 41], 'ninja_get_device_volumes' => ['device_id' => 41]] as $tool => $input) {
            $this->ninja($status);
            $this->assertAnswer("{$tool} failed. {$kind}", $this->assistant($tool, $input));
        }
        $this->ninja($status);
        $this->assertAnswer("ninja_get_device failed. {$kind}", $this->mcp('ninja_get_device', ['device_id' => 41]));
    }

    #[DataProvider('kinds')]
    public function test_the_level_read(?int $status, string $kind): void
    {
        $this->app->instance(LevelClient::class, new LevelClient(['api_key' => 'synthetic', 'handler' => $this->handler($status)]));

        $this->assertAnswer("level_get_device failed. {$kind}", $this->assistant('level_get_device', ['device_id' => 'lvl-1']));
        $this->app->instance(LevelClient::class, new LevelClient(['api_key' => 'synthetic', 'handler' => $this->handler($status)]));
        $this->assertAnswer("level_get_device failed. {$kind}", $this->mcp('level_get_device', ['device_id' => 'lvl-1']));
    }

    /** @return array<string, array{string}> */
    public static function tacticalReads(): array
    {
        return array_map(fn (string $tool): array => [$tool], [
            'tactical_get_device', 'tactical_get_device_checks', 'tactical_get_device_network', 'tactical_get_device_software',
            'tactical_get_device_services', 'tactical_get_device_disks', 'tactical_get_device_patches', 'tactical_get_device_tasks',
            'tactical_list_policies', 'tactical_list_url_actions', 'tactical_list_alert_templates', 'tactical_get_core_settings',
        ]);
    }

    #[DataProvider('tacticalReads')]
    public function test_tactical_reads(string $tool): void
    {
        $input = TacticalReadOnlyToolset::requiresClient($tool) ? ['asset_id' => $this->asset->id] : [];
        foreach (self::kinds() as [$status, $kind]) {
            $this->tactical($status);
            $result = app(TacticalReadOnlyToolset::class)->execute($tool, $input, $input === [] ? null : $this->client->id);
            $this->assertAnswer("{$tool} failed. {$kind}", $result);
        }
    }

    public function test_a_tactical_read_over_staff_mcp_and_inside_the_diagnosis(): void
    {
        $this->tactical(403);
        $this->assertAnswer('tactical_get_device failed. Kind: refused. HTTP status: 403.', $this->mcp('tactical_get_device', ['asset_id' => $this->asset->id]));

        $this->tactical(403);
        $result = app(TacticalReadOnlyToolset::class)->execute('tactical_diagnose_device', ['asset_id' => $this->asset->id], $this->client->id);
        $this->assertSame('tactical_get_device_patches failed. Kind: refused. HTTP status: 403.'.self::NOT_EMPTY, $result['patches']['error']);
        $this->assertSame('tactical_get_device_tasks failed. Kind: refused. HTTP status: 403.'.self::NOT_EMPTY, $result['tasks']['error']);
    }

    public function test_a_ticket_that_could_not_be_created(): void
    {
        $tickets = $this->mock(TicketService::class);
        $tickets->shouldReceive('createTicket')->andThrow($this->databaseError());
        $input = ['subject' => 'DANA-LAPTOP', 'description' => 'note about payroll', 'status' => 'new'];

        $this->assertAnswer('create_ticket failed. Kind: other.', $this->assistant('create_ticket', $input));
    }

    // ── An error that escapes a tool ──

    /** The AI technician's own run, with the real AI client. */
    public function test_an_error_that_escapes_a_tool_of_the_ai_technician(): void
    {
        $this->breakToolCalls('[Triage] Tool call');

        (new TechnicianAgent($this->ai('search_tickets', ['query' => 'slow'])))->run($this->ticket->fresh());

        $this->assertSame(json_encode(['error' => 'search_tickets failed. Kind: other.'.self::NOT_EMPTY]), $this->givenToTheAi());
    }

    /** The loop of the ticket assistant and the Teams bot, with the assistant's executor. */
    public function test_an_error_that_escapes_a_tool_of_the_assistant(): void
    {
        $this->breakToolCalls('[Assistant] Tool call');

        $this->ai('search_tickets', ['query' => 'slow'])->runChatWithTools(
            system: 'system',
            messages: [['role' => 'user', 'content' => 'question']],
            tools: [['name' => 'search_tickets', 'description' => 'x', 'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]]],
            executor: [new AssistantToolExecutor($this->ticket), 'execute'],
        );

        $this->assertSame(json_encode(['error' => 'search_tickets failed. Kind: other.'.self::NOT_EMPTY]), $this->givenToTheAi());
    }

    /** @return array<string, array{\Throwable, string}> */
    public static function escaped(): array
    {
        $fixed = fn (string $kind): string => "get_psa_version failed. {$kind} This is not an empty result.";

        return [
            'NinjaRMM' => [new NinjaClientException(self::TEXT, 404), $fixed('Kind: not found. HTTP status: 404.')],
            'Level' => [new LevelClientException(self::TEXT, 403), $fixed('Kind: refused. HTTP status: 403.')],
            'Tactical' => [new TacticalClientException(self::TEXT, statusCode: 504), $fixed('Kind: timed out. HTTP status: 504.')],
            'CIPP' => [new CippClientException(self::TEXT, httpStatus: 500, signInCode: 'AADSTS700003'), $fixed('Kind: sign-in error reported by CIPP. HTTP status: 500. Code: AADSTS700003.')],
            'another class' => [new \RuntimeException('our own words'), 'Tool execution failed: our own words'],
            'a CIPP write, by status' => [new CippWriteHttpException(500), 'Tool execution failed: CIPP write failed: HTTP 500'],
            'a CIPP write that was not sent' => [new CippWriteNotSentException('our own words'), 'Tool execution failed: our own words'],
            'a CIPP write that was not confirmed' => [new CippWriteUnconfirmedException('api/Example', CippWriteUnconfirmedException::UNKNOWN), 'Tool execution failed: CIPP write api/Example was sent but not confirmed (unknown)'],
        ];
    }

    #[DataProvider('escaped')]
    public function test_an_error_that_escapes_a_staff_mcp_tool(\Throwable $error, string $expected): void
    {
        $this->app->bind(PsaVersionTool::class, fn () => throw $error);

        $response = $this->callMcp(PsaVersionTool::NAME, []);

        $this->assertTrue($response->json('result.isError'));
        $this->assertSame(str_replace('get_psa_version', PsaVersionTool::NAME, $expected), $response->json('result.content.0.text'));
    }

    // ── What keeps the PSA's own words ──

    public function test_our_own_refusals_keep_their_words(): void
    {
        $this->assertSame(['error' => 'device_id is required'], $this->assistant('ninja_get_device', []));
        $this->assertSame(['error' => 'Device not found or belongs to a different client'], $this->assistant('level_get_device', ['device_id' => 'other']));
        $this->assertSame(['error' => 'asset_id or hostname is required'], app(TacticalReadOnlyToolset::class)->execute('tactical_get_device', [], $this->client->id));
        $this->assertSame(['error' => 'subject and description are required'], $this->assistant('create_ticket', ['subject' => 'x', 'status' => 'new']));
    }

    public function test_a_switched_off_integration_is_named(): void
    {
        $this->ninja(500);
        $this->app->instance(LevelClient::class, new LevelClient(['api_key' => 'synthetic', 'handler' => $this->handler(500)]));
        Setting::setValue('ninja_enabled', '0');
        Setting::setValue('level_enabled', '0');

        foreach (['ninja_search_devices' => ['query' => 'x'], 'ninja_get_device' => ['device_id' => 41], 'ninja_get_device_volumes' => ['device_id' => 41]] as $tool => $input) {
            $this->assertSame(['error' => 'NinjaRMM integration is switched off'], $this->assistant($tool, $input));
        }
        $this->assertSame(['error' => 'Level integration is switched off'], $this->assistant('level_get_device', ['device_id' => 'lvl-1']));
        $this->assertSame(0, $this->asked, 'A switched-off integration must not be asked.');
    }

    /** Each vendor has its own switch. */
    public function test_the_other_integration_being_off_changes_nothing(): void
    {
        Setting::setValue('level_enabled', '0');
        foreach (['ninja_search_devices' => ['query' => 'x'], 'ninja_get_device' => ['device_id' => 41], 'ninja_get_device_volumes' => ['device_id' => 41]] as $tool => $input) {
            $this->ninja(500);
            $this->assertAnswer("{$tool} failed. Kind: other. HTTP status: 500.", $this->assistant($tool, $input));
        }

        Setting::setValue('level_enabled', '1');
        Setting::setValue('ninja_enabled', '0');
        $this->app->instance(LevelClient::class, new LevelClient(['api_key' => 'synthetic', 'handler' => $this->handler(500)]));
        $this->assertAnswer('level_get_device failed. Kind: other. HTTP status: 500.', $this->assistant('level_get_device', ['device_id' => 'lvl-1']));
    }

    /** One executor serves every call of a conversation. */
    public function test_a_second_tool_of_one_executor_is_named(): void
    {
        $executor = new AssistantToolExecutor($this->ticket, userId: $this->user->id);
        foreach (['ninja_get_device', 'ninja_get_device_volumes'] as $tool) {
            $this->ninja(500);
            $this->assertAnswer("{$tool} failed. Kind: other. HTTP status: 500.", $executor->execute($tool, ['device_id' => 41]));
        }
    }

    public function test_an_offline_tactical_agent_keeps_our_sentence(): void
    {
        $this->tactical(null);

        $result = app(TacticalActionService::class)->dispatch(new PatchScanAction, $this->asset->fresh(), $this->user, []);

        $this->assertSame(['offline', 'Tactical agent is unreachable (offline)'], [$result->status, $result->message]);
    }

    // ── Helpers ──

    /** @param array<string, mixed> $result */
    private function assertAnswer(string $expected, array $result): void
    {
        $this->assertSame(['error' => $expected.self::NOT_EMPTY], $result);
        $this->assertNoText(json_encode($result));
    }

    private function assertNoText(string $answer): void
    {
        foreach (['dana', 'payroll', 'example.test', 'insert into'] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $answer);
        }
    }

    private function assistant(string $tool, array $input): array
    {
        return (new AssistantToolExecutor($this->ticket, userId: $this->user->id))->execute($tool, $input);
    }

    private function mcp(string $tool, array $input): array
    {
        $response = $this->callMcp($tool, $input + ['client_id' => $this->client->id]);

        return json_decode((string) $response->json('result.content.0.text'), true) ?? [$response->getContent()];
    }

    private function callMcp(string $tool, array $arguments): \Illuminate\Testing\TestResponse
    {
        $bearer = McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'reader');

        return $this->withHeaders(['Authorization' => 'Bearer '.$bearer])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);
    }

    /** A vendor whose every answer has this status, or that gives none in time. */
    private function handler(?int $status): HandlerStack
    {
        $answer = function (Request $request) use ($status): Response {
            $this->asked++;

            return $status === null
                ? throw new ConnectException(self::TEXT, $request, null, ['errno' => CURLE_OPERATION_TIMEDOUT])
                : new Response($status, [], json_encode(['message' => self::TEXT]));
        };

        return HandlerStack::create(new MockHandler(array_fill(0, 12, $answer)));
    }

    private function ninja(?int $status): void
    {
        cache()->put('ninja_api_token', 'synthetic', 3600);
        $this->app->instance(NinjaClient::class, new NinjaClient(['handler' => $this->handler($status)], app(CacheInterface::class)));
    }

    private function tactical(?int $status): void
    {
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient(['base_uri' => 'https://tactical.example.test/', 'handler' => $this->handler($status)])));
    }

    private function databaseError(): QueryException
    {
        return new QueryException('mysql', 'insert into tickets (subject) values (?)', [self::TEXT], new \PDOException(self::TEXT));
    }

    /** A database error right after this line is logged, where no tool catches it. */
    private function breakToolCalls(string $line): void
    {
        Log::listen(fn ($m) => $m->message === $line ? throw $this->databaseError() : null);
    }

    /** The real AI client; the service asks for one tool, then ends. */
    private function ai(string $tool, array $input): AiClient
    {
        $answer = fn (array $content): Response => new Response(200, [], json_encode(['content' => [$content], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
        $stack = HandlerStack::create(new MockHandler([
            $answer(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $tool, 'input' => $input]),
            $answer(['type' => 'text', 'text' => 'done']),
        ]));
        $stack->push(Middleware::history($this->sent));

        return new AiClient(http: new GuzzleClient(['handler' => $stack]));
    }

    private function givenToTheAi(): string
    {
        $this->assertCount(2, $this->sent);
        $messages = json_decode((string) $this->sent[1]['request']->getBody(), true)['messages'];
        $given = end($messages)['content'][0]['content'];
        $this->assertNoText($given);

        return $given;
    }
}
