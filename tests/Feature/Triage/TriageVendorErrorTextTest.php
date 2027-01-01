<?php

namespace Tests\Feature\Triage;

use App\Enums\TicketStatus;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Cipp\CippClient;
use App\Services\Cipp\CippClientException;
use App\Services\ControlD\ControlDAnalyticsClient;
use App\Services\ControlD\ControlDClient;
use App\Services\ControlD\ControlDClientException;
use App\Services\Level\LevelClient;
use App\Services\Level\LevelClientException;
use App\Services\Ninja\NinjaClient;
use App\Services\Ninja\NinjaClientException;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Services\Technician\PromptFence;
use App\Services\TicketService;
use App\Services\Triage\AssetMatcher;
use App\Services\Triage\ClientSituationContextBuilder;
use App\Services\Triage\ConversationReviewer;
use App\Services\Triage\TechnicalTriager;
use App\Services\Triage\TriageToolExecutor;
use App\Support\ErrorSummary;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The failure lines of triage's own code, and four log lines of AiClient, hold none of
 * an error's text. Nor does what the AI in triage is given for a failed tool. Not covered:
 * what a vendor client logs itself, and what CIPP reports inside a normal answer.
 */
class TriageVendorErrorTextTest extends TestCase
{
    use RefreshDatabase;

    /** A computer name, a user name and a note, as an error could hold them. */
    private const TEXT = 'DANA-LAPTOP owned by dana.field: "my note about payroll"';

    private const DATABASE_ERROR = QueryException::class.' 42S22/1054';

    private Client $client;

    private Ticket $ticket;

    private Asset $asset;

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $log = [];

    /** @var array<string, \Throwable> log message => what is thrown right after it is written */
    private array $throwAt = [];

    /** @var array<int, array<string, mixed>> requests sent to the AI */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'test-key');
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setEncrypted('controld_api_key', 'synthetic-test-key');
        Setting::setValue('controld_stats_endpoint', 'fixture');

        $this->client = Client::factory()->create(['ninja_org_id' => 7, 'controld_org_id' => 'org-1', 'cipp_tenant_domain' => 'client.example.test']);
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'contact_id' => null, 'status' => TicketStatus::New, 'subject' => 'please look', 'description' => 'it is slow'])->fresh();
        // A set id, far from the counted ids of the client, the ticket and the Tactical row.
        $this->asset = Asset::factory()->create(['id' => 900041, 'client_id' => $this->client->id, 'hostname' => 'DANA-LAPTOP', 'ninja_id' => 41, 'level_id' => 'lvl-1', 'asset_type' => 'workstation', 'last_user' => null]);
        TacticalAsset::create(['asset_id' => $this->asset->id, 'agent_id' => 'agent-1', 'hostname' => 'DANA-LAPTOP']);

        Log::listen(function ($m): void {
            $this->log[] = ['level' => $m->level, 'message' => $m->message, 'context' => $m->context];
            if ($error = $this->throwAt[$m->message] ?? null) {
                throw $error;
            }
        });
    }

    private static function databaseError(): QueryException
    {
        $cause = new \PDOException(self::TEXT);
        $cause->errorInfo = ['42S22', 1054, self::TEXT];

        return new QueryException('mysql', 'update assets set last_user = ?', [self::TEXT], $cause);
    }

    private static function http(int $status): RequestException
    {
        return RequestException::create(new Request('GET', 'https://vendor.example.test/DANA-LAPTOP'), new Response($status, [], self::TEXT));
    }

    private static function timeout(): ConnectException
    {
        return new ConnectException(self::TEXT, new Request('GET', 'https://vendor.example.test/DANA-LAPTOP'), null, ['errno' => CURLE_OPERATION_TIMEDOUT]);
    }

    /** The tool-call line holds what the AI asked for, not an error. */
    private function assertNoErrorText(mixed ...$more): void
    {
        $all = [array_filter($this->log, fn ($line) => $line['message'] !== '[Triage] Tool call'), $more];
        array_walk_recursive($all, function (&$value): void {
            $value = $value instanceof \Throwable ? (string) $value : $value;
        });
        $written = json_encode($all, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (['dana', 'payroll', 'vendor.example', 'update assets'] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $written);
        }
    }

    private function contextOf(string $message, string $level = 'warning'): array
    {
        $lines = array_values(array_filter($this->log, fn ($line) => $line['message'] === $message));
        $this->assertCount(1, $lines, $message);
        $this->assertSame($level, $lines[0]['level']);

        return $lines[0]['context'];
    }

    /** @return array<string, array{string, array<string, mixed>, class-string, string, string, array<string, mixed>}> tool, input, client, its method, log line, its context without the error */
    public static function vendorTools(): array
    {
        $host = ['hostname' => 'dana-laptop'];

        return [
            'ninja search' => ['ninja_search_devices', ['query' => 'DANA-LAPTOP'], NinjaClient::class, 'get', 'NinjaRMM search failed', []],
            'ninja device' => ['ninja_get_device', ['device_id' => 41], NinjaClient::class, 'getDeviceDetail', 'NinjaRMM device query failed', ['device_id' => 41]],
            'ninja sub-resource' => ['ninja_get_device_volumes', ['device_id' => 41], NinjaClient::class, 'get', 'NinjaRMM sub-resource query failed', ['device_id' => 41, 'sub' => 'volumes']],
            'level' => ['level_get_device', ['device_id' => 'lvl-1'], LevelClient::class, 'getDevice', 'Level device query failed', ['device_id' => 'lvl-1']],
            'control d devices' => ['controld_get_devices', [], ControlDClient::class, 'getDevices', 'Control D device query failed', []],
            'control d queries' => ['controld_dns_queries', ['device_name' => 'DANA-LAPTOP'], ControlDAnalyticsClient::class, 'getActivityLog', 'Control D analytics query failed', []],
            'tactical device' => ['tactical_get_device', $host, TacticalClient::class, 'getAgent', 'Tactical device query failed', ['asset_id' => null]],
            'tactical checks' => ['tactical_get_device_checks', $host, TacticalClient::class, 'getAgentChecks', 'Tactical checks query failed', ['asset_id' => null]],
            'tactical network' => ['tactical_get_device_network', $host, TacticalClient::class, 'getAgent', 'Tactical network query failed', ['asset_id' => null]],
            'tactical software' => ['tactical_get_device_software', $host, TacticalClient::class, 'getSoftware', 'Tactical software query failed', ['asset_id' => null]],
            'tactical services' => ['tactical_get_device_services', $host, TacticalClient::class, 'getAgent', 'Tactical services query failed', ['asset_id' => null]],
            'tactical disks' => ['tactical_get_device_disks', $host, TacticalClient::class, 'getAgent', 'Tactical disks query failed', ['asset_id' => null]],
            'cipp' => ['cipp_list_users', [], CippClient::class, 'get', 'CIPP query failed', ['endpoint' => 'api/ListUsers']],
        ];
    }

    #[DataProvider('vendorTools')]
    public function test_a_failed_vendor_tool(string $tool, array $input, string $class, string $method, string $line, array $context): void
    {
        $client = \Mockery::mock($class);
        $client->shouldReceive('readDeadline')->andReturn(microtime(true) + 60);
        $client->shouldReceive($method)->once()->andThrow(new \DomainException(self::TEXT, 0, self::http(404)));
        $this->app->bind($class, fn () => $client);
        if (array_key_exists('asset_id', $context)) {
            $context['asset_id'] = $this->asset->id;
        }

        $result = (new TriageToolExecutor($this->ticket))->execute($tool, $input);

        $this->assertSame(['error' => "{$tool} failed. Kind: not found. HTTP status: 404. This is not an empty result."], $result);
        $this->assertSame($context + ['error' => \DomainException::class.' HTTP 404'], $this->contextOf('[Triage] '.$line));
        $this->assertNoErrorText($result);
    }

    /** @return array<string, array{\Throwable, string, string}> the error, the kind and status the AI is told, what the log line holds */
    public static function kinds(): array
    {
        return [
            'not found' => [new NinjaClientException(self::TEXT, 404), 'Kind: not found. HTTP status: 404.', NinjaClientException::class.' HTTP 404'],
            'gone' => [new LevelClientException(self::TEXT, 410), 'Kind: not found. HTTP status: 410.', LevelClientException::class.' HTTP 410'],
            'timed out, no answer' => [TacticalClientException::fromGuzzle('', self::timeout()), 'Kind: timed out.', TacticalClientException::class],
            'timed out, by status' => [TacticalClientException::fromGuzzle('', self::http(504)), 'Kind: timed out. HTTP status: 504.', TacticalClientException::class.' HTTP 504'],
            'timed out, request' => [new ControlDClientException(self::TEXT, 408, self::http(408)), 'Kind: timed out. HTTP status: 408.', ControlDClientException::class.' HTTP 408'],
            'timed out, our own limit' => [CippClient::readDeadlineFailure(self::TEXT), 'Kind: timed out.', CippClientException::class],
            'timed out, a RequestException' => [new RequestException(self::TEXT, new Request('GET', '/'), null, null, ['errno' => CURLE_OPERATION_TIMEDOUT]), 'Kind: timed out.', RequestException::class],
            'refused, sign-in' => [new NinjaClientException(self::TEXT, previous: self::http(401)), 'Kind: refused. HTTP status: 401.', NinjaClientException::class.' HTTP 401'],
            'refused, rights' => [new LevelClientException(self::TEXT, 403), 'Kind: refused. HTTP status: 403.', LevelClientException::class.' HTTP 403'],
            'refused, the status without a cause' => [new TacticalClientException(self::TEXT, statusCode: 403), 'Kind: refused. HTTP status: 403.', TacticalClientException::class.' HTTP 403'],
            'refused, too many' => [self::http(429), 'Kind: refused. HTTP status: 429.', ClientException::class.' HTTP 429'],
            'other, by status' => [new ControlDClientException(self::TEXT, 500, self::http(500)), 'Kind: other. HTTP status: 500.', ControlDClientException::class.' HTTP 500'],
            'other, no answer' => [new ConnectException(self::TEXT, new Request('GET', '/'), null, ['errno' => CURLE_COULDNT_CONNECT]), 'Kind: other.', ConnectException::class],
            'other, a RequestException without an answer' => [new RequestException(self::TEXT, new Request('GET', '/'), null, null, ['errno' => CURLE_COULDNT_CONNECT]), 'Kind: other.', RequestException::class],
            'other, a database error' => [self::databaseError(), 'Kind: other.', self::DATABASE_ERROR],
            'not found, two errors down' => [new \RuntimeException(self::TEXT, 0, new \RuntimeException(self::TEXT, 0, self::http(404))), 'Kind: not found. HTTP status: 404.', \RuntimeException::class.' HTTP 404'],
            'timed out, two errors down' => [new \RuntimeException(self::TEXT, 0, new \RuntimeException(self::TEXT, 0, self::timeout())), 'Kind: timed out.', \RuntimeException::class],
            'timed out, our own limit one error down' => [new \RuntimeException(self::TEXT, 0, CippClient::readDeadlineFailure(self::TEXT)), 'Kind: timed out.', \RuntimeException::class],
            'not found, over a cause with another status' => [new NinjaClientException(self::TEXT, 404, previous: self::http(500)), 'Kind: not found. HTTP status: 404.', NinjaClientException::class.' HTTP 404'],
            'timed out, over a cause that was not found' => [new ConnectException(self::TEXT, new Request('GET', '/'), self::http(404), ['errno' => CURLE_OPERATION_TIMEDOUT]), 'Kind: timed out. HTTP status: 404.', ConnectException::class.' HTTP 404'],
            // The code of an ordinary error is not an HTTP status.
            'other, a code that is no status' => [new \RuntimeException(self::TEXT, 404), 'Kind: other.', \RuntimeException::class],
        ];
    }

    #[DataProvider('kinds')]
    public function test_each_kind(\Throwable $error, string $kind, string $logged): void
    {
        $this->assertSame("some_tool failed. {$kind} This is not an empty result.", ErrorSummary::forModel('some_tool', $error));
        $this->assertSame($logged, ErrorSummary::of($error));
    }

    public function test_a_diagnostic_that_did_not_succeed(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(500, [], self::TEXT), new Response(500, [], self::TEXT)]));
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient(['base_uri' => 'https://t.example.test/', 'handler' => $stack])));

        $result = (new TriageToolExecutor($this->ticket))->execute('tactical_run_diagnostic', ['hostname' => 'dana-laptop', 'diagnostic' => 'disk_health']);

        $this->assertSame(['error' => 'Tactical diagnostic failed: Tactical API error (HTTP 500)'], $result);
        $this->assertSame(['asset_id' => $this->asset->id, 'diagnostic' => 'disk_health', 'status' => 'error'], $this->contextOf('[Triage] Tactical diagnostic did not succeed'));
        $this->assertNoErrorText($result);
    }

    /** @return array<string, array{\Throwable, string, string}> the error, what the log line holds, the kind and status the AI is told */
    public static function escaping(): array
    {
        return [
            'a database error' => [self::databaseError(), self::DATABASE_ERROR, 'Kind: other.'],
            'an error in the code' => [new \TypeError(self::TEXT), \TypeError::class, 'Kind: other.'],
            'a refused call' => [self::http(403), ClientException::class.' HTTP 403', 'Kind: refused. HTTP status: 403.'],
        ];
    }

    /** The whole step, with the real AI client: a tool's error that nothing in the tool catches. */
    #[DataProvider('escaping')]
    public function test_an_error_that_escapes_a_tool_in_the_triage_step(\Throwable $error, string $logged, string $told): void
    {
        $this->throwAt = ['[Triage] Tool call' => $error];

        TechnicalTriager::analyze($this->ticket, $this->ai([$this->toolUse('search_tickets'), $this->text('done')]));

        $this->assertSame(['tool' => 'search_tickets', 'error' => $logged], $this->contextOf('[Triage] Tool failed'));
        $this->assertSame(['tool', 'ticket_id', 'input'], array_keys($this->contextOf('[Triage] Tool call', 'debug')));
        $given = $this->toolResult();
        $this->assertStringContainsString("search_tickets failed. {$told} This is not an empty result.", $given);
        $this->assertNoErrorText($given);
    }

    public function test_asset_matching_at_intake(): void
    {
        $this->throwAt = ['[Triage] Asset matching skipped — assets already linked' => self::databaseError()];
        $this->ticket->assets()->attach($this->asset->id);

        $this->assertNull(AssetMatcher::matchAtIntake($this->ticket));

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => self::DATABASE_ERROR], $this->contextOf('[Intake] Asset matching failed — ticket left without a linked asset'));
        $this->assertNoErrorText();
    }

    public function test_the_ninja_lookup_of_asset_matching(): void
    {
        $person = Person::create(['client_id' => $this->client->id, 'first_name' => 'Robin', 'last_name' => 'Vale']);
        $this->ticket->update(['contact_id' => $person->id]);
        $ninja = $this->mock(NinjaClient::class);
        $ninja->shouldReceive('isHealthy')->andReturn(true);
        $ninja->shouldReceive('getDevice')->once()->andThrow(new NinjaClientException(self::TEXT, 503));

        AssetMatcher::match($this->ticket->fresh());

        $this->assertSame(['ninja_id' => 41, 'error' => NinjaClientException::class.' HTTP 503'], $this->contextOf('[Triage] NinjaRMM device query failed', 'debug'));
        $this->assertNoErrorText();
    }

    public function test_a_review_that_cannot_close_the_ticket(): void
    {
        Setting::setValue('triage_review_auto_close', '1');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
        $service = $this->mock(TicketService::class);
        $service->shouldReceive('changeStatus')->once()->andThrow(self::databaseError());
        $service->shouldReceive('addNote');
        $review = json_encode(['assessment' => 'resolved', 'confidence' => 'high', 'confidence_score' => 100, 'summary' => 'done', 'recommended_action' => 'close']);

        ConversationReviewer::review($this->ticket, $this->ai([$this->text($review)]), $service, isManual: true);

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => self::DATABASE_ERROR], $this->contextOf('[Triage] Failed to auto-close ticket', 'error'));
        $this->assertNoErrorText();
    }

    public function test_the_client_summary(): void
    {
        $this->mock(PromptFence::class)->shouldReceive('fence')->andThrow(self::databaseError());

        $this->assertSame('', app(ClientSituationContextBuilder::class)->build($this->ticket));

        $this->assertSame(['ticket_id' => $this->ticket->id, 'error' => self::DATABASE_ERROR], $this->contextOf('[Triage] ClientSituationContextBuilder failed'));
        $this->assertNoErrorText();
    }

    public function test_a_yes_or_no_question_that_failed(): void
    {
        $this->assertFalse($this->ai([self::http(500)])->confirmYesNo('question'));

        $this->assertSame(['error' => \GuzzleHttp\Exception\ServerException::class.' HTTP 500'], $this->contextOf('[AiClient] confirmYesNo failed, defaulting to NO'));
        $this->assertNoErrorText();
    }

    /** An error that escapes a tool outside triage: the same fixed sentence, from AiClient itself. */
    public function test_a_tool_that_failed_outside_triage(): void
    {
        $this->ai([$this->toolUse('search_tickets'), $this->text('done')])->runToolLoop(
            'system', 'question',
            [['name' => 'search_tickets', 'description' => 'x', 'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]]],
            fn () => throw new NinjaClientException(self::TEXT, 503),
        );

        $this->assertSame(['tool' => 'search_tickets', 'error' => NinjaClientException::class.' HTTP 503'], $this->contextOf('[AiClient] Tool execution failed'));
        $this->assertNoErrorText();
        $this->assertSame(json_encode(['error' => 'search_tickets failed. Kind: other. HTTP status: 503. This is not an empty result.']), $this->toolResult());
    }

    /** @return array<string, array{string, string|int|null, string|int|null}> the service's answer, the type and the code that are logged */
    public static function refusals(): array
    {
        return [
            'a type' => [json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => self::TEXT]]), 'invalid_request_error', null],
            'a type and a code' => [json_encode(['error' => ['type' => 'billing', 'code' => 'credit_low', 'message' => self::TEXT]]), 'billing', 'credit_low'],
            'a number as code' => [json_encode(['error' => ['code' => 1113, 'message' => self::TEXT]]), null, 1113],
            'text where a word belongs' => [json_encode(['error' => ['type' => self::TEXT, 'code' => [self::TEXT]]]), null, null],
            'words with spaces' => [json_encode(['error' => ['type' => 'note of dana.field', 'code' => 'on DANA-LAPTOP']]), null, null],
            'a word with a line break behind it' => [json_encode(['error' => ['type' => "billing\n", 'code' => "credit_low\n"]]), null, null],
            'a word of 64 characters' => [json_encode(['error' => ['type' => str_repeat('a', 64), 'code' => str_repeat('b', 64)]]), str_repeat('a', 64), str_repeat('b', 64)],
            'a word of 65 characters' => [json_encode(['error' => ['type' => str_repeat('a', 65), 'code' => str_repeat('b', 65)]]), null, null],
            'an error that is only text' => [json_encode(['error' => self::TEXT]), null, null],
            'not JSON' => [self::TEXT, null, null],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_call_the_ai_service_refused(string $answer, string|int|null $type, string|int|null $code): void
    {
        try {
            $this->ai([new Response(400, [], $answer)])->complete('system', 'question');
            $this->fail('not refused');
        } catch (ClientException) {
        }

        $this->assertSame(
            ['status' => 400, 'error_type' => $type, 'error_code' => $code, 'message_count' => 1, 'tool_count' => 0],
            $this->contextOf('[AiClient] Anthropic API error', 'error'),
        );
        $this->assertNoErrorText();
    }

    public function test_an_ai_answer_that_is_not_json(): void
    {
        try {
            $this->ai([$this->text(self::TEXT)])->completeJson('system', 'question');
            $this->fail('parsed');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['response_length' => strlen(self::TEXT)], $this->contextOf('[AiClient] Failed to parse JSON from AI response'));
        $this->assertNoErrorText();
    }

    private function ai(array $responses): AiClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new AiClient(http: new GuzzleClient(['handler' => $stack]));
    }

    /** What the AI was given for its tool call, in the second request. */
    private function toolResult(): string
    {
        $this->assertCount(2, $this->sent);
        $messages = json_decode((string) $this->sent[1]['request']->getBody(), true)['messages'];

        return end($messages)['content'][0]['content'];
    }

    private function toolUse(string $name): Response
    {
        return $this->answer([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $name, 'input' => ['query' => 'slow']]]);
    }

    private function text(string $text): Response
    {
        return $this->answer([['type' => 'text', 'text' => $text]]);
    }

    private function answer(array $content): Response
    {
        return new Response(200, [], json_encode(['content' => $content, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
    }
}
