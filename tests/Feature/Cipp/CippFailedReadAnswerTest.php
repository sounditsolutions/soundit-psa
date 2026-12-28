<?php

namespace Tests\Feature\Cipp;

use App\Models\CippMcpTool;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Services\Assistant\AssistantToolExecutor;
use App\Services\Cipp\CippClient;
use App\Services\Cipp\CippClientException;
use App\Services\Cipp\CippMcpClient;
use App\Services\Cipp\CippMcpDynamicToolExecutor;
use App\Services\Cipp\CippQueueGuard;
use App\Services\Cipp\CippTenantScope;
use App\Services\Cipp\CippToolContract;
use App\Services\Mcp\CippServiceHealthToolExecutor;
use App\Services\Triage\TriageToolExecutor;
use App\Support\ErrorSummary;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Cache\Repository as CacheInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use Tests\TestCase;

/**
 * What an AI is told when a CIPP read failed: nothing of CIPP's text but the bare sign-in
 * code. Most failures give a fixed sentence; the cases below show which keep the PSA's
 * own words.
 */
class CippFailedReadAnswerTest extends TestCase
{
    use RefreshDatabase;

    /** A tenant, a user, a computer, a note and ids, as CIPP's answer could hold them. */
    private const TEXT = 'invalid_grant invalid_resource dana-tenant.example.test dana.field@example.test DANA-LAPTOP "note about payroll" Trace ID: 11111111-2222-4333-8444-555555555555 Correlation ID: 66666666-7777-4888-8999-000000000000 Timestamp: 2026-01-02 03:04:05Z';

    private const WITH_CODE = 'Could not get token: AADSTS700003: '.self::TEXT;

    private const USERS_REPORTED = 'cipp_list_users failed. Kind: sign-in error reported by CIPP. HTTP status: 500. Code: AADSTS700003. This is not an empty result.';

    private Client $client;

    private Ticket $ticket;

    private mixed $execMcp = null;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        Setting::setValue('cipp_enabled', '1');
        Setting::setValue('cipp_api_url', 'https://cipp.example.test');
        Setting::setValue('cipp_tenant_id', 'synthetic-tenant');
        Setting::setValue('cipp_client_id', 'synthetic-client');
        Setting::setEncrypted('cipp_client_secret', 'synthetic');
        $this->client = Client::factory()->create(['cipp_tenant_domain' => 'client.example.test']);
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'contact_id' => null]);
        Http::fake([
            'login.microsoftonline.com/*' => fn () => Http::response(['access_token' => 'synthetic', 'expires_in' => 3600]),
            'https://cipp.example.test/api/ExecMCP*' => fn () => $this->execMcp,
        ]);
    }

    protected function tearDown(): void
    {
        CippClient::setClockForTesting(null);
        parent::tearDown();
    }

    // ── The kinds, over REST and over ExecMCP, on every surface ──

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['assistant' => ['assistant'], 'staff MCP' => ['mcp'], 'triage' => ['triage']];
    }

    #[DataProvider('surfaces')]
    public function test_a_sign_in_error_reported_by_cipp_over_rest(string $surface): void
    {
        $this->rest(new Response(500, [], self::WITH_CODE));

        $this->assertAnswer(self::USERS_REPORTED, $this->ask($surface, 'cipp_list_users'));
    }

    #[DataProvider('surfaces')]
    public function test_an_answer_without_a_code_gives_no_part_of_it(string $surface): void
    {
        $this->rest(new Response(500, [], self::TEXT));

        $this->assertAnswer('cipp_list_users failed. Kind: other. HTTP status: 500. This is not an empty result.', $this->ask($surface, 'cipp_list_users'));
    }

    #[DataProvider('surfaces')]
    public function test_the_psas_own_sign_in_to_cipp_failed(string $surface): void
    {
        $this->signInAnswers(new Response(400, [], self::WITH_CODE));

        $answer = $this->ask($surface, 'cipp_list_users');

        $this->assertAnswer("cipp_list_users failed. Kind: the PSA's own sign-in to CIPP failed. HTTP status: 400. This is not an empty result.", $answer);
        $this->assertStringNotContainsString('AADSTS', $answer);
    }

    public function test_a_sign_in_answer_without_a_token_is_the_same_kind(): void
    {
        $this->signInAnswers(new Response(200, [], '{}'));

        $this->assertAnswer("cipp_list_users failed. Kind: the PSA's own sign-in to CIPP failed. This is not an empty result.", $this->ask('assistant', 'cipp_list_users'));
    }

    /** The sign-in's own time limit, with time left before the read deadline: not "timed out". */
    public function test_a_sign_in_without_an_answer_is_the_same_kind(): void
    {
        $this->signInAnswers(new ConnectException(self::TEXT, new Request('POST', 'token'), null, ['errno' => CURLE_OPERATION_TIMEDOUT]));

        $this->assertAnswer("cipp_list_users failed. Kind: the PSA's own sign-in to CIPP failed. This is not an empty result.", $this->ask('assistant', 'cipp_list_users'));
    }

    /** @return array<string, array{int, string}> */
    public static function statuses(): array
    {
        return ['not found' => [404, 'not found'], 'timed out' => [504, 'timed out'], 'refused' => [403, 'refused'], 'other' => [502, 'other']];
    }

    #[DataProvider('statuses')]
    public function test_the_kind_from_the_status_over_both_transports(int $status, string $kind): void
    {
        $expected = "cipp_list_users failed. Kind: {$kind}. HTTP status: {$status}. This is not an empty result.";

        $this->rest(new Response($status, [], self::TEXT));
        $this->assertAnswer($expected, $this->ask('assistant', 'cipp_list_users'));

        $this->relay(Http::response(self::TEXT, $status));
        $this->assertAnswer($expected, $this->ask('assistant', 'cipp_list_users'));
    }

    /** @return array<string, array{string, ?int}> how ExecMCP reports the failure, the status it has */
    public static function execMcpFailures(): array
    {
        return ['HTTP error' => ['http', 500], 'JSON-RPC error' => ['rpc', null], 'isError with HTTP 200' => ['tool', null]];
    }

    #[DataProvider('execMcpFailures')]
    public function test_exec_mcp_gives_the_code_only(string $how, ?int $status): void
    {
        $tail = ($status ? " HTTP status: {$status}." : '');
        foreach (['assistant', 'mcp'] as $surface) {
            $this->relay($this->execMcpAnswer($how, self::WITH_CODE));
            $this->assertAnswer("cipp_list_users failed. Kind: sign-in error reported by CIPP.{$tail} Code: AADSTS700003. This is not an empty result.", $this->ask($surface, 'cipp_list_users'));

            $this->relay($this->execMcpAnswer($how, self::TEXT));
            $this->assertAnswer("cipp_list_users failed. Kind: other.{$tail} This is not an empty result.", $this->ask($surface, 'cipp_list_users'));
        }
    }

    /** The code is found in a JSON answer that has no Metadata.Error too. */
    public function test_exec_mcp_gives_the_code_of_a_json_answer(): void
    {
        $this->relay($this->execMcpAnswer('tool', json_encode(['Results' => self::WITH_CODE])));

        $this->assertAnswer('cipp_list_users failed. Kind: sign-in error reported by CIPP. Code: AADSTS700003. This is not an empty result.', $this->ask('assistant', 'cipp_list_users'));
    }

    /** The code stands after 800 other characters. For two of the three, the exception's own text keeps only 500. */
    #[DataProvider('execMcpFailures')]
    public function test_the_code_is_read_before_the_answer_is_cut(string $how, ?int $status): void
    {
        $this->relay($this->execMcpAnswer($how, str_repeat('padding ', 100).self::WITH_CODE));

        $this->assertStringContainsString(' Code: AADSTS700003. ', $this->ask('assistant', 'cipp_list_users'));
    }

    /** @return array<string, array{string, ?string}> */
    public static function codes(): array
    {
        return [
            'two codes give the first' => ['AADSTS700003 AADSTS900001', 'AADSTS700003'],
            'inside a longer word, before' => ['xAADSTS700003', null],
            'inside a longer word, then a bare one' => ['xAADSTS700003 AADSTS900001', 'AADSTS900001'],
            'a longer word first ends the search' => ['AADSTS700003x AADSTS900001', null],
            'inside a longer word, after' => ['AADSTS700003x', null],
            'underscore after' => ['AADSTS700003_1', null],
            'too few digits' => ['AADSTS123', null],
            'four digits' => ['AADSTS1234', 'AADSTS1234'],
            'sixteen digits' => ['AADSTS1234567890123456', 'AADSTS1234567890123456'],
            'too many digits' => ['AADSTS12345678901234567', null],
            'ends at the bound' => [str_repeat(' ', 65524).'AADSTS700003', 'AADSTS700003'],
            'cut by the bound' => [str_repeat(' ', 65525).'AADSTS700003', null],
            'a longer word at the bound' => [str_repeat(' ', 65524).'AADSTS700003x', null],
        ];
    }

    #[DataProvider('codes')]
    public function test_the_pattern_of_the_code(string $answer, ?string $code): void
    {
        $this->assertSame($code, CippClient::signInErrorCode($answer));

        $end = $code ? "Kind: sign-in error reported by CIPP. HTTP status: 500. Code: {$code}." : 'Kind: other. HTTP status: 500.';
        $expected = "cipp_list_users failed. {$end} This is not an empty result.";
        $this->rest(new Response(500, [], $answer));
        $this->assertSame($expected, $this->ask('assistant', 'cipp_list_users'));
        $this->relay(Http::response($answer, 500));
        $this->assertSame($expected, $this->ask('assistant', 'cipp_list_users'));
    }

    public function test_the_code_after_the_last_retry_that_the_deadline_forbids(): void
    {
        $this->rest(new Response(429, ['Retry-After' => '3600'], self::WITH_CODE));

        $this->assertAnswer('cipp_list_users failed. Kind: sign-in error reported by CIPP. HTTP status: 429. Code: AADSTS700003. This is not an empty result.', $this->ask('assistant', 'cipp_list_users'));
    }

    /** @return array<string, array{bool, int}> whether the read fails, which rewind fails */
    public static function brokenBodies(): array
    {
        return ['the read fails' => [true, 0], 'the rewind after it fails' => [false, 2]];
    }

    /** No code when reading the answer fails, or when rewinding it afterwards fails. */
    #[DataProvider('brokenBodies')]
    public function test_an_answer_that_cannot_be_read_gives_no_code(bool $readFails, int $failingRewind): void
    {
        $body = new class(Utils::streamFor('AADSTS700003 '), $readFails, $failingRewind) implements StreamInterface
        {
            use StreamDecoratorTrait;

            private int $rewinds = 0;

            private int $reads = 0;

            public function __construct(private StreamInterface $stream, private bool $readFails, private int $failingRewind) {}

            public function rewind(): void
            {
                if (++$this->rewinds === $this->failingRewind) {
                    throw new \RuntimeException('synthetic');
                }
                $this->stream->rewind();
            }

            public function read(int $length): string
            {
                if ($this->readFails && ++$this->reads > 1) {
                    throw new \RuntimeException('synthetic');
                }

                return $this->stream->read(min($length, 13));
            }
        };
        $this->rest(new ServerException('synthetic', new Request('GET', '/'), new Response(500, [], $body)));

        $error = $this->thrownBy(fn () => app(CippClient::class)->get('api/ListUsers'));

        $this->assertNull($error->signInCode);
        $this->assertSame('cipp_list_users failed. Kind: other. HTTP status: 500. This is not an empty result.', ErrorSummary::forModel('cipp_list_users', $error));
    }

    /** Every REST body in the shared trait names its own tool. */
    #[DataProvider('traitTools')]
    public function test_each_direct_read_names_its_tool(string $tool, array $input): void
    {
        foreach (['assistant', 'triage'] as $surface) {
            $this->rest(new Response(500, [], self::WITH_CODE));
            $this->assertAnswer("{$tool} failed. Kind: sign-in error reported by CIPP. HTTP status: 500. Code: AADSTS700003. This is not an empty result.", $this->ask($surface, $tool, $input));
        }
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function traitTools(): array
    {
        return [
            'user scoped' => ['cipp_list_user_groups', ['user_id' => '11111111-2222-4333-8444-555555555555']],
            'sign-ins' => ['cipp_list_sign_ins', []],
            'audit logs' => ['cipp_list_audit_logs', []],
            'message trace' => ['cipp_list_message_trace', []],
            'quarantine' => ['cipp_list_mail_quarantine', []],
            'mfa' => ['cipp_list_user_mfa_methods', ['user_id' => '11111111-2222-4333-8444-555555555555']],
            'oauth apps' => ['cipp_list_oauth_apps', []],
        ];
    }

    // ── Message trace: CIPP gives a reason beside an empty list ──

    #[DataProvider('surfaces')]
    public function test_a_message_trace_that_cipp_could_not_run(string $surface): void
    {
        $body = fn (string $error): string => json_encode(['Results' => [], 'Metadata' => ['Error' => $error]]);

        $this->rest(new Response(500, [], $body(self::WITH_CODE)));
        $this->assertAnswer('cipp_list_message_trace failed. Kind: sign-in error reported by CIPP. HTTP status: 500. Code: AADSTS700003. This is not an empty result.', $this->ask($surface, 'cipp_list_message_trace'));

        $this->rest(new Response(403, [], $body(self::TEXT)));
        $this->assertAnswer('cipp_list_message_trace failed. Kind: refused. HTTP status: 403. This is not an empty result.', $this->ask($surface, 'cipp_list_message_trace'));

        // A reason inside an HTTP 200 answer has no failed status to name.
        $this->rest(new Response(200, [], $body(self::WITH_CODE)));
        $this->assertAnswer('cipp_list_message_trace failed. Kind: sign-in error reported by CIPP. Code: AADSTS700003. This is not an empty result.', $this->ask($surface, 'cipp_list_message_trace'));
    }

    /** A mail's subject can hold a code too; when CIPP's reason is a text, only that is searched. */
    public function test_a_code_in_a_traced_mail_is_not_the_reason(): void
    {
        $body = fn (string $reason): string => json_encode(['Results' => [['Subject' => 'AADSTS900001']], 'Metadata' => ['Error' => $reason]]);

        foreach ([200 => '', 500 => ' HTTP status: 500.'] as $status => $tail) {
            $this->rest(new Response($status, [], $body(self::TEXT)));
            $this->assertAnswer("cipp_list_message_trace failed. Kind: other.{$tail} This is not an empty result.", $this->ask('assistant', 'cipp_list_message_trace'));
            $this->rest(new Response($status, [], $body(self::WITH_CODE)));
            $this->assertAnswer("cipp_list_message_trace failed. Kind: sign-in error reported by CIPP.{$tail} Code: AADSTS700003. This is not an empty result.", $this->ask('assistant', 'cipp_list_message_trace'));
        }

        foreach ([self::TEXT, ''] as $reason) {
            $this->relay($this->execMcpAnswer('tool', $body($reason)));
            $this->assertAnswer('cipp_list_message_trace failed. Kind: other. This is not an empty result.', $this->ask('assistant', 'cipp_list_message_trace'));
        }
        $this->relay($this->execMcpAnswer('tool', $body(self::WITH_CODE)));
        $this->assertAnswer('cipp_list_message_trace failed. Kind: sign-in error reported by CIPP. Code: AADSTS700003. This is not an empty result.', $this->ask('assistant', 'cipp_list_message_trace'));
    }

    /** One executor serves every call of a conversation. */
    public function test_a_second_tool_of_one_executor_is_named(): void
    {
        $executor = new AssistantToolExecutor($this->ticket->fresh());
        foreach (['cipp_list_users', 'cipp_list_audit_logs'] as $tool) {
            $this->rest(new Response(500, [], self::TEXT));
            $this->assertAnswer("{$tool} failed. Kind: other. HTTP status: 500. This is not an empty result.", $executor->execute($tool, [])['error']);
        }
    }

    /** ExecMCP keeps the envelope of a failed trace as the text of an isError answer. */
    public function test_a_message_trace_that_failed_over_exec_mcp(): void
    {
        $envelope = json_encode(['Results' => [], 'Metadata' => ['Error' => self::WITH_CODE]]);
        $this->relay($this->execMcpAnswer('tool', $envelope));

        $this->assertAnswer('cipp_list_message_trace failed. Kind: sign-in error reported by CIPP. Code: AADSTS700003. This is not an empty result.', $this->ask('mcp', 'cipp_list_message_trace'));
    }

    // ── The tools with a sentence of their own beside it ──

    public function test_the_service_health_tool_over_both_transports(): void
    {
        $unknown = ' This is NOT an empty result: the issues are unknown.';
        $reported = 'cipp_list_service_health_issues failed. Kind: sign-in error reported by CIPP.';

        $this->rest(new Response(500, [], self::WITH_CODE));
        $this->assertAnswer($reported.' HTTP status: 500. Code: AADSTS700003. This is not an empty result.'.$unknown, $this->serviceHealth());

        foreach (self::execMcpFailures() as [$how, $status]) {
            $this->relay($this->execMcpAnswer($how, self::WITH_CODE));
            $this->assertAnswer($reported.($status ? " HTTP status: {$status}." : '').' Code: AADSTS700003. This is not an empty result.'.$unknown, $this->serviceHealth());
        }

        // The code stands after 800 other characters.
        $this->relay($this->execMcpAnswer('http', str_repeat('padding ', 100).self::WITH_CODE));
        $this->assertAnswer($reported.' HTTP status: 500. Code: AADSTS700003. This is not an empty result.'.$unknown, $this->serviceHealth());

        $this->relay($this->execMcpAnswer('tool', self::TEXT));
        $this->assertAnswer("CIPP's MCP relay marked its reply as an error, so the reply is not read.".$unknown, $this->serviceHealth());

        $this->relay(Http::response(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => self::WITH_CODE])));
        $this->assertAnswer($reported.' Code: AADSTS700003. This is not an empty result.'.$unknown, $this->serviceHealth());
    }

    public function test_a_service_health_error_reply_without_a_content_list(): void
    {
        $this->relay(Http::response('{"jsonrpc":"2.0","id":1,"result":{"isError":true,"content":{"0":{"type":"text","text":"AADSTS700003"}}}}'));

        $this->assertAnswer("CIPP's MCP relay marked its reply as an error, so the reply is not read. This is NOT an empty result: the issues are unknown.", $this->serviceHealth());
    }

    public function test_the_service_health_failure_says_the_issues_are_unknown(): void
    {
        $this->assertAnswer(
            'cipp_list_service_health_issues failed. Kind: other. This is not an empty result. This is NOT an empty result: the issues are unknown.',
            CippToolContract::serviceHealthFailure(new \RuntimeException(self::TEXT))['error'],
        );
    }

    public function test_the_compare_tool(): void
    {
        $id = '11111111-1111-4111-8111-111111111111';
        $this->rest(new Response(500, [], self::WITH_CODE));

        $this->assertAnswer(
            'cipp_compare_user_access failed. Kind: sign-in error reported by CIPP. HTTP status: 500. Code: AADSTS700003. This is not an empty result.',
            $this->ask('mcp', 'cipp_compare_user_access', ['source_user' => $id, 'target_user' => $id]),
        );
    }

    #[DataProvider('execMcpFailures')]
    public function test_a_catalog_tool(string $how, ?int $status): void
    {
        $this->relay($this->execMcpAnswer($how, self::WITH_CODE));

        $this->assertAnswer('cipp_list_db_cache failed. Kind: sign-in error reported by CIPP.'.($status ? " HTTP status: {$status}." : '').' Code: AADSTS700003. This is not an empty result.', $this->catalog());
    }

    // ── What keeps the PSA's own words ──

    public function test_the_still_loading_answer_keeps_our_words_without_the_queue_message(): void
    {
        $queue = json_encode(['Results' => [], 'Metadata' => ['QueueMessage' => 'Still loading '.self::TEXT]]);
        $ours = 'CIPP query failed: CIPP returned a queue-backed result instead of data. This is NOT an empty result — the tenant data is still loading upstream, so the answer is unknown. Retry once the queue completes.';
        $this->assertSame('CIPP query failed: '.CippQueueGuard::FOR_MODEL, $ours);

        $this->rest(new Response(200, [], $queue));
        $this->assertAnswer($ours, $this->ask('assistant', 'cipp_list_users'));

        $this->rest(new Response(200, [], $queue));
        $this->assertAnswer('cipp_list_users failed. Kind: other. This is not an empty result.', $this->ask('triage', 'cipp_list_users'));

        // The service health tool adds that the issues are unknown.
        $this->rest(new Response(200, [], $queue));
        $this->assertAnswer($ours.' This is NOT an empty result: the issues are unknown.', $this->serviceHealth());

        $this->relay(Http::response(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => $queue]]]])));
        $this->assertAnswer($ours, $this->ask('assistant', 'cipp_list_users'));
        $this->assertAnswer($ours, $this->catalog());
    }

    public function test_the_read_deadline_sentence_stays_outside_triage(): void
    {
        foreach (['assistant' => 'CIPP query failed: CIPP API error: 0 ConnectException (curl 28); '.CippClient::readDeadlineSentence(), 'triage' => 'cipp_list_users failed. Kind: timed out. This is not an empty result.'] as $surface => $expected) {
            $now = 100.0;
            CippClient::setClockForTesting(function () use (&$now): float {
                return $now;
            });
            $this->rest(function (Request $request) use (&$now): never {
                $now = 200.0;
                throw new ConnectException(self::TEXT, $request, null, ['errno' => CURLE_OPERATION_TIMEDOUT]);
            });

            $this->assertAnswer($expected, $this->ask($surface, 'cipp_list_users'));
        }
    }

    public function test_the_catalog_tools_sign_in_sentence_stays(): void
    {
        $this->relay(Http::response(self::WITH_CODE, 401));

        $answer = $this->catalog();

        $this->assertStringStartsWith('CIPP catalog tool unavailable: PSA could not sign in to CIPP MCP, so this query was not run. ', $answer);
        $this->assertNoText($answer);
        $this->assertStringNotContainsString('AADSTS', $answer);
    }

    public function test_a_failed_mcp_sign_in_still_falls_back_to_rest(): void
    {
        $this->relay(Http::response(self::WITH_CODE, 401));
        $this->rest(new Response(404, [], self::TEXT));

        $this->assertAnswer('cipp_list_users failed. Kind: not found. HTTP status: 404. This is not an empty result.', $this->ask('assistant', 'cipp_list_users'));
    }

    public function test_our_own_refusals_keep_their_words(): void
    {
        $this->rest();
        foreach (['assistant', 'triage'] as $surface) {
            $this->assertSame('user_id is required', $this->ask($surface, 'cipp_list_user_groups'));
        }

        $this->client->update(['cipp_tenant_domain' => null]);
        $this->ticket->refresh();
        $refusal = CippTenantScope::resolve($this->client->fresh(), $this->client->id)['error'];
        $this->assertStringNotContainsString('failed. Kind:', $refusal);
        foreach (['assistant', 'triage'] as $surface) {
            $this->assertSame($refusal, $this->ask($surface, 'cipp_list_users'));
        }
    }

    // ── The exception ──

    public function test_the_text_and_code_of_three_exceptions_are_unchanged(): void
    {
        $this->rest(new Response(500, [], self::WITH_CODE));
        $rest = $this->thrownBy(fn () => app(CippClient::class)->get('api/ListUsers'));
        $this->assertSame(['CIPP API error: 500 ServerException (AADSTS700003)', 500, 'AADSTS700003'], [$rest->getMessage(), $rest->getCode(), $rest->signInCode]);

        $this->signInAnswers(new Response(400, [], self::WITH_CODE));
        $own = $this->thrownBy(fn () => app(CippClient::class)->get('api/ListUsers'));
        $this->assertSame(['CIPP OAuth token request failed: 400 ClientException (AADSTS700003)', 400, null, true], [$own->getMessage(), $own->getCode(), $own->signInCode, $own->ownSignInFailed]);

        $this->relay(Http::response(self::WITH_CODE, 500));
        $mcp = $this->thrownBy(fn () => app(CippMcpClient::class)->callTool('ListUsers'));
        $this->assertSame(['CIPP MCP ListUsers failed: HTTP 500 '.self::WITH_CODE, 0, 500, 'AADSTS700003'], [$mcp->getMessage(), $mcp->getCode(), $mcp->httpStatus, $mcp->signInCode]);
    }

    public function test_the_kind_is_found_on_an_inner_error(): void
    {
        $inner = new CippClientException(self::TEXT, signInCode: 'AADSTS700003');

        $this->assertSame('some_tool failed. Kind: sign-in error reported by CIPP. Code: AADSTS700003. This is not an empty result.', ErrorSummary::forModel('some_tool', new \RuntimeException(self::TEXT, 0, $inner)));
        $this->assertSame('some_tool failed. Kind: the PSA\'s own sign-in to CIPP failed. This is not an empty result.', ErrorSummary::forModel('some_tool', new CippClientException(self::TEXT, signInCode: 'AADSTS700003', ownSignInFailed: true)));
    }

    // ── Helpers ──

    private function thrownBy(callable $call): CippClientException
    {
        try {
            $call();
        } catch (CippClientException $e) {
            return $e;
        }
        $this->fail('Nothing was thrown.');
    }

    private function assertNoText(string $answer): void
    {
        foreach (['dana', 'example.test', 'payroll', 'invalid_', 'Trace ID', 'Correlation', '11111111', '66666666', '2026-01-02', 'Could not get token'] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $answer);
        }
    }

    private function assertAnswer(string $expected, string $answer): void
    {
        $this->assertSame($expected, $answer);
        $this->assertNoText($answer);
    }

    /** The error that $tool gives the AI on this surface. */
    private function ask(string $surface, string $tool, array $input = []): string
    {
        if ($surface === 'mcp') {
            $bearer = McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'reader');
            $response = $this->withHeaders(['Authorization' => 'Bearer '.$bearer])->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => $input + ['client_id' => $this->client->id]],
            ]);
            $this->assertTrue($response->json('result.isError'), $response->getContent());
            $result = json_decode((string) $response->json('result.content.0.text'), true);
        } else {
            $result = $surface === 'triage'
                ? (new TriageToolExecutor($this->ticket->fresh()))->execute($tool, $input)
                : (new AssistantToolExecutor($this->ticket->fresh()))->execute($tool, $input);
        }
        $this->assertSame(['error'], array_keys($result));

        return $result['error'];
    }

    private function serviceHealth(): string
    {
        return (new CippServiceHealthToolExecutor($this->client->id))->execute([])['error'];
    }

    private function catalog(): string
    {
        CippMcpTool::query()->firstOrCreate(['local_name' => 'cipp_list_db_cache'], [
            'upstream_name' => 'ListDBCache', 'category' => 'CIPP', 'description' => 'x', 'annotations' => ['readOnlyHint' => true],
            'input_schema' => ['type' => 'object', 'properties' => ['tenantFilter' => ['type' => 'string']], 'required' => ['tenantFilter']],
            'read_only' => true, 'sensitive' => false, 'active' => true, 'last_seen_at' => now(),
        ]);

        return app(CippMcpDynamicToolExecutor::class)->execute('cipp_list_db_cache', ['client_id' => $this->client->id], $this->client, $this->client->id)['error'];
    }

    /** The real REST client, already signed in, with these answers. */
    private function rest(mixed ...$answers): void
    {
        Cache::put('cipp_oauth_token', 'synthetic', 3600);
        $this->app->instance(CippClient::class, new CippClient(['api_url' => 'https://cipp.example.test'], app(CacheInterface::class), $this->http(...$answers)));
    }

    /** The real REST client without a token, whose sign-in gets this answer. */
    private function signInAnswers(Response|ConnectException $answer): void
    {
        Cache::forget('cipp_oauth_token');
        $client = new class([], app(CacheInterface::class), $this->http()) extends CippClient
        {
            public GuzzleClient $signIn;

            protected function tokenClient(): GuzzleClient
            {
                return $this->signIn;
            }
        };
        $client->signIn = $this->http($answer);
        $this->app->instance(CippClient::class, $client);
    }

    private function http(mixed ...$answers): GuzzleClient
    {
        return new GuzzleClient(['base_uri' => 'https://cipp.example.test/', 'handler' => HandlerStack::create(new MockHandler($answers))]);
    }

    /** The relay on, with the real ExecMCP client and this answer. */
    private function relay(mixed $answer): void
    {
        $this->execMcp = $answer;
        Setting::setValue('cipp_mcp_client_id', 'synthetic-mcp');
        Setting::setEncrypted('cipp_mcp_client_secret', 'synthetic');
        Setting::setValue('cipp_mcp_enabled', '1');
        $this->app->instance(CippMcpClient::class, new CippMcpClient([
            'api_url' => 'https://cipp.example.test', 'tenant_id' => 'synthetic-tenant', 'client_id' => 'synthetic-mcp', 'client_secret' => 'synthetic',
        ], app(CacheInterface::class), fn (): array => ['203.0.113.10']));
    }

    /** ExecMCP's three ways to report a failure (Invoke-ExecMcp.ps1, Invoke-CippMcpApiRequest.ps1). */
    private function execMcpAnswer(string $how, string $text): mixed
    {
        return match ($how) {
            'http' => Http::response($text, 500),
            'rpc' => Http::response(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => $text]])),
            'tool' => Http::response(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]])),
        };
    }
}
