<?php

namespace Tests\Feature\Mcp;

use App\Enums\PersonType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TechnicianActionLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A failed Tactical call through StaffTacticalAdminToolExecutor keeps a
 * bounded, sanitised excerpt of the response body in its error message, so
 * in the tool result, the TechnicianActionLog row and the McpAuditLog row;
 * a body holding a credential word or a backslash-u escape is withheld whole.
 *
 * Every case enters through the MCP staff endpoint with tactical_run_agent_task:
 * the agent task list read answers 200, then the run POST answers the case's
 * failure.
 *
 * TacticalClient builds its own Guzzle client, so the Http facade cannot see its
 * traffic: the upstream is a Guzzle MockHandler queue bound into the container
 * (an empty queue throws, so nothing can reach a real host). No Http::fake()
 * stub is registered and preventStrayRequests() refuses every Http-facade
 * request (a control below proves it does). Synthetic data only.
 */
class TacticalFailureBodyExcerptTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'tactical_run_agent_task';

    private const ACTION = 'Tactical agent task run';

    private const DENIED = 'Tactical agent task run failed: Tactical API key lacks permission for this admin operation.';

    /** @var array<int, mixed> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
    }

    /** @param list<mixed> $queue */
    private function bindTactical(array $queue): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        $guzzle = new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://tactical.example.test/']);
        $this->app->bind(TacticalClient::class, fn () => new TacticalClient($guzzle));
    }

    /** The task list read answers 200; the run POST answers $failure. */
    private function bindRunFailure(mixed $failure): void
    {
        $this->bindTactical([
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([['id' => 21, 'name' => 'Daily cleanup']])),
            $failure,
        ]);
    }

    private function fixture(): Client
    {
        $client = Client::factory()->create(['name' => 'Synthetic Co']);
        $contact = Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Synthetic',
            'last_name' => 'Contact',
            'email' => 'contact@example.test',
            'is_active' => true,
        ]);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create([
            'asset_id' => $asset->id,
            'agent_id' => 'agent-synth-1',
            'hostname' => 'PC-01',
            'status' => 'online',
            'synced_at' => now(),
        ]);
        $ticket = Ticket::factory()->for($client)->create(['contact_id' => $contact->id, 'subject' => 'Synthetic issue']);
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);

        return $client;
    }

    private function callRun(Client $client): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => self::TOOL, 'arguments' => [
                    'client_id' => $client->id,
                    'reason' => 'Synthetic run.',
                    'hostname' => 'PC-01',
                    'task_id' => 21,
                    'confirm_hostname' => 'PC-01',
                    'confirm_task_name' => 'Daily cleanup',
                ]],
            ]);
    }

    /** Runs the tool against $failure; returns [tool error text, action-log summary, MCP audit error]. */
    private function runAgainst(mixed $failure): array
    {
        $client = $this->fixture();
        $this->bindRunFailure($failure);

        $response = $this->callRun($client);

        $response->assertOk();
        $this->assertTrue((bool) $response->json('result.isError'), (string) $response->getContent());
        $this->assertCount(2, $this->history, 'the task list read and the run POST must both be sent');
        $this->assertSame('POST', $this->history[1]['request']->getMethod());

        $rows = TechnicianActionLog::where('action_type', self::TOOL)->where('result_status', 'error')->get();
        $this->assertCount(1, $rows, 'one error row for the failed run');
        $mcp = McpAuditLog::where('tool_name', self::TOOL)->where('status', 'error')->get();
        $this->assertCount(1, $mcp, 'one MCP audit error row for the failed run');

        $decoded = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($decoded);
        $this->assertSame(['error'], array_keys($decoded));

        return [
            (string) $decoded['error'],
            (string) $rows->first()->summary,
            (string) $mcp->first()->error_message,
        ];
    }

    public function test_a_500_with_a_body_carries_the_excerpt_in_the_result_and_both_audit_rows(): void
    {
        $body = '{"detail": "Task runner failed: agent queue unavailable"}';
        $expected = self::ACTION.' failed (HTTP 500). Tactical said: {"detail": "Task runner failed: agent queue unavailable"}';

        [$result, $summary, $mcpError] = $this->runAgainst(new Response(500, ['Content-Type' => 'application/json'], $body));

        $this->assertSame($expected, $result);
        $this->assertSame($expected, $summary);
        $this->assertSame($expected, $mcpError);
    }

    public function test_a_long_body_is_capped_at_the_limit(): void
    {
        $body = trim(str_repeat('lorem ipsum ', 100));

        [$result, $summary] = $this->runAgainst(new Response(500, [], $body));

        $prefix = self::ACTION.' failed (HTTP 500). Tactical said: ';
        $this->assertStringStartsWith($prefix, $result);
        $excerpt = mb_substr($result, mb_strlen($prefix));
        $this->assertSame(mb_substr($body, 0, 300).'…', $excerpt, 'the excerpt is the first 300 characters and a truncation mark');
        $this->assertSame(301, mb_strlen($excerpt));
        $this->assertSame($result, $summary);
    }

    public function test_a_body_of_exactly_the_limit_is_not_marked_truncated(): void
    {
        $body = str_repeat('abcd ', 59).'abcde';
        $this->assertSame(300, mb_strlen($body));

        [$result] = $this->runAgainst(new Response(500, [], $body));

        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: '.$body, $result);
    }

    public function test_control_characters_are_stripped_and_whitespace_collapsed(): void
    {
        $body = "  line one\r\n\tline\x00 two\x07\u{200B}  end  ";

        [$result] = $this->runAgainst(new Response(502, [], $body));

        $this->assertSame(self::ACTION.' failed (HTTP 502). Tactical said: line one line two end', $result);
    }

    public function test_an_empty_body_gives_the_old_message_byte_for_byte(): void
    {
        [$result, $summary, $mcpError] = $this->runAgainst(new Response(500, [], ''));

        $this->assertSame('Tactical agent task run failed (HTTP 500).', $result);
        $this->assertSame('Tactical agent task run failed (HTTP 500).', $summary);
        $this->assertSame('Tactical agent task run failed (HTTP 500).', $mcpError);
    }

    public function test_a_body_of_only_whitespace_and_control_characters_gives_the_old_message(): void
    {
        [$result] = $this->runAgainst(new Response(500, [], " \r\n\t\x00 "));

        $this->assertSame('Tactical agent task run failed (HTTP 500).', $result);
    }

    public function test_a_transport_failure_with_no_body_gives_the_old_message(): void
    {
        [$result, $summary] = $this->runAgainst(new ConnectException('synthetic connect failure', new Request('POST', 'tasks/21/run/')));

        $this->assertSame('Tactical agent task run failed (HTTP unknown).', $result);
        $this->assertSame('Tactical agent task run failed (HTTP unknown).', $summary);
    }

    public function test_a_403_with_a_body_carries_the_excerpt_after_the_permission_sentence(): void
    {
        $body = '{"detail": "You do not have permission to perform this action."}';

        [$result, $summary, $mcpError] = $this->runAgainst(new Response(403, [], $body));

        $expected = self::DENIED.' Tactical said: {"detail": "You do not have permission to perform this action."}';
        $this->assertSame($expected, $result);
        $this->assertSame($expected, $summary);
        $this->assertSame($expected, $mcpError);
    }

    public function test_a_403_with_an_empty_body_gives_the_old_message_byte_for_byte(): void
    {
        [$result, $summary] = $this->runAgainst(new Response(403, [], ''));

        $this->assertSame(self::DENIED, $result);
        $this->assertSame(self::DENIED, $summary);
    }

    /** Runs the tool against $body with $status and returns the tool error text, the same in all three outputs. */
    private function messageFor(string $body, int $status = 500): string
    {
        [$result, $summary, $mcpError] = $this->runAgainst(new Response($status, [], $body));
        $this->assertSame($result, $summary);
        $this->assertSame($result, $mcpError);

        return $result;
    }

    /** The whole message for a withheld body: the status line and the fixed withheld line, nothing else. */
    private function withheld(int $status = 500): string
    {
        return self::ACTION." failed (HTTP {$status}). Response body withheld (HTTP {$status}).";
    }

    /** @return array<string, array{0: string, 1: string}> body, the synthetic value */
    public static function credentialBodies(): array
    {
        return [
            'quoted cookie value' => ['Set-Cookie: messages="synthquoted92"; Path=/', 'synthquoted92'],
            'quoted token inside a cookie' => ['Cookie: a=1; token="_synth93"', '_synth93'],
            'escaped quote inside a bracketed string' => [(string) json_encode(['x' => (string) json_encode(['secret' => ['q"]', 'synthLEAK']])]), 'synthLEAK'],
            'escaped quote opens, raw quote closes' => ['{"detail":"X-Webhook-Key=\\"synthLEAK"}', 'synthLEAK'],
            'single-quoted list' => ["{'token': [']', 'synthSQ']}", 'synthSQ'],
            'trailing backslash' => ['{"password":"synthEND\\', 'synthEND'],
            'negotiate scheme' => ['Authorization: Negotiate synthneg77abc', 'synthneg77abc'],
            'cookie pairs split by a comma' => ['Set-Cookie: a=1, sessionid=synthsess5', 'synthsess5'],
            'print_r form' => ['Array ( [password] => synthpr [detail] => bad )', 'synthpr'],
            'bearer with an escaped slash' => ['{"auth":"Bearer synthA\\/synthB"}', 'synthB'],
            'basic with an escaped slash' => ['{"auth":"Basic synthC\\/synthD"}', 'synthC'],
            'var_export nested array' => ["array ( 'token' => array ( 0 => 'synthnest', ), )", 'synthnest'],
            'mixed case' => ['{"PassWord":"synthmixed"}', 'synthmixed'],
            'a zero-width space inside the word' => ["{\"pass\u{200B}word\":\"synthzw\"}", 'synthzw'],
            'a word inside a longer word' => ['hotkey=synthhot1 monkey_count=synthmonkey2 keyboard_layout=us', 'synthhot1'],
        ];
    }

    #[DataProvider('credentialBodies')]
    public function test_a_body_holding_a_credential_word_is_withheld_whole(string $body, string $secret): void
    {
        $result = $this->messageFor($body);

        $this->assertStringNotContainsString($secret, $result);
        $this->assertStringNotContainsString('Tactical said', $result);
        $this->assertSame($this->withheld(), $result);
    }

    /**
     * @return array<string, array{0: string}> a body holding one word of the list, keyed by that word, except
     *                                         'authorization': every body holding it also holds 'auth', so that
     *                                         row only pins that such a body is withheld
     */
    public static function oneWordBodies(): array
    {
        $bodies = [
            'key' => 'missing key', 'token' => 'bad token', 'password' => 'wrong password', 'passwd' => 'no passwd file',
            'pwd' => 'pwd unset', 'secret' => 'secret missing', 'authorization' => 'authorization required',
            'credential' => 'credential expired', 'cookie' => 'cookie expired', 'bearer' => 'bearer required',
            'session' => 'session expired', 'auth' => 'auth failed', 'signature' => 'signature mismatch',
        ];

        $cases = [];
        foreach ($bodies as $word => $body) {
            $cases[$word] = [$body];
        }

        return $cases;
    }

    #[DataProvider('oneWordBodies')]
    public function test_each_word_of_the_list_withholds_the_body(string $body): void
    {
        $this->assertSame($this->withheld(), $this->messageFor($body));
    }

    public function test_a_word_after_the_cap_still_withholds_the_body(): void
    {
        $body = str_repeat('lorem ipsum ', 30).'password=synthlate';
        $this->assertGreaterThan(300, mb_strpos($body, 'password'));

        $result = $this->messageFor($body);

        $this->assertStringNotContainsString('synthlate', $result);
        $this->assertStringNotContainsString('lorem', $result);
        $this->assertSame($this->withheld(), $result);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function backslashUBodies(): array
    {
        return [
            'lowercase escape' => ['{"\\u0070assword":"synthU"}', 'synthU'],
            'uppercase escape' => ['{"\\U0070assword":"synthUU"}', 'synthUU'],
            'escape split by a control character' => ["{\"\\\x00u0070assword\":\"synthUC\"}", 'synthUC'],
            'escape at the first character' => ['\\u0070assword=synthU0', 'synthU0'],
            'escape past the cap' => [str_repeat('lorem ipsum ', 30).'{"\\u0070assword":"synthUL"}', 'synthUL'],
            'escape not starting with 0' => ['{"\\uff50assword":"synthUF"}', 'synthUF'],
            'escape with a braced code point' => ['{\\u{70}assword: synthUB}', 'synthUB'],
            'escape as the last two characters' => ['synthUE \\u', 'synthUE'],
        ];
    }

    #[DataProvider('backslashUBodies')]
    public function test_a_body_holding_a_backslash_u_escape_is_withheld(string $body, string $secret): void
    {
        foreach (['key', 'token', 'password', 'passwd', 'pwd', 'secret', 'authorization', 'credential', 'cookie', 'bearer', 'session', 'auth', 'signature'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $body, 'the fixture holds no plain word of the list');
        }

        $result = $this->messageFor($body);

        $this->assertStringNotContainsString($secret, $result);
        $this->assertSame($this->withheld(), $result);
    }

    public function test_the_escape_rows_sit_at_the_first_character_past_the_cap_and_at_the_end(): void
    {
        $bodies = self::backslashUBodies();

        $this->assertSame(0, strpos($bodies['escape at the first character'][0], '\\u'));
        $this->assertGreaterThan(300, strpos($bodies['escape past the cap'][0], '\\u'));

        $last = $bodies['escape as the last two characters'][0];
        $this->assertSame($last, trim($last), 'cleaning leaves the row unchanged at its end');
        $this->assertSame(strlen($last) - 2, strpos($last, '\\u'));
        $this->assertStringEndsWith('\\u', $last);
    }

    /** @return array<string, array{0: string, 1: string}> a listed word spelled with a non-ASCII case variant, the synthetic value */
    public static function nonAsciiCaseBodies(): array
    {
        return [
            'key with the Kelvin sign' => ["\u{212A}ey=synthkelvin", 'synthkelvin'],
            'password with two long s' => ["pa\u{17F}\u{17F}word=synthlongs", 'synthlongs'],
        ];
    }

    #[DataProvider('nonAsciiCaseBodies')]
    public function test_a_word_spelled_with_a_non_ascii_case_variant_is_withheld(string $body, string $secret): void
    {
        foreach (['key', 'token', 'password', 'passwd', 'pwd', 'secret', 'authorization', 'credential', 'cookie', 'bearer', 'session', 'auth', 'signature'] as $word) {
            $this->assertFalse(stripos($body, $word), 'the fixture holds no ASCII spelling of a word of the list');
        }
        $this->assertStringNotContainsString('\\u', $body);

        $result = $this->messageFor($body);

        $this->assertStringNotContainsString($secret, $result);
        $this->assertSame($this->withheld(), $result);
    }

    public function test_a_clean_body_still_comes_through_as_the_excerpt(): void
    {
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: Agent is offline', $this->messageFor('Agent is offline'));
    }

    public function test_the_withheld_line_carries_the_http_status(): void
    {
        $result = $this->messageFor('{"token":"synthstatus"}', 400);

        $this->assertStringNotContainsString('synthstatus', $result);
        $this->assertSame($this->withheld(400), $result);
    }

    public function test_a_403_body_holding_a_word_is_withheld_after_the_permission_sentence(): void
    {
        $result = $this->messageFor('{"detail":"Invalid token synth403"}', 403);

        $this->assertStringNotContainsString('synth403', $result);
        $this->assertSame(self::DENIED.' Response body withheld (HTTP 403).', $result);
    }

    public function test_a_secret_straddling_the_cap_is_redacted_before_the_cut_and_leaves_no_fragment(): void
    {
        // The password of the URL starts before character 300 and ends after it;
        // cutting first would keep its first characters with no '@' left to
        // match the shared redactor's URL-credential shape.
        $body = str_repeat('a', 280).' https://svc:synthstraddlepw@tactical.example.test/x';
        $this->assertSame(293, mb_strpos($body, 'synthstraddlepw'));

        $result = $this->messageFor($body);

        $this->assertStringNotContainsString('synthst', $result);
        $this->assertStringStartsWith(self::ACTION.' failed (HTTP 500). Tactical said: '.str_repeat('a', 280).' [REDACTED:cr', $result);
        $this->assertStringEndsWith('…', $result);
    }

    public function test_a_shape_only_the_shared_redactor_knows_is_redacted(): void
    {
        $body = 'upstream https://svc:synthuserinfo9@tactical.example.test/api failed';

        $result = $this->messageFor($body);

        $this->assertStringNotContainsString('synthuserinfo9', $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: upstream [REDACTED:credential] failed', $result);
    }

    public function test_control_a_stray_http_facade_request_is_refused(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://stray.example.test/anything');
    }
}
