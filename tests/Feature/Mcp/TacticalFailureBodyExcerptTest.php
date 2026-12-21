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
use Tests\TestCase;

/**
 * A failed Tactical call through StaffTacticalAdminToolExecutor keeps a
 * bounded, sanitised excerpt of the response body in its error message, so
 * in the tool result, the TechnicianActionLog row and the McpAuditLog row.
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

    public function test_secret_shaped_values_are_redacted_before_the_excerpt_is_kept(): void
    {
        $body = (string) json_encode([
            'detail' => 'bad request header',
            'api_key' => 'synthkeyvalue111',
            'X-Webhook-Key' => 'synthhookvalue222',
            'Authorization' => 'Bearer synthbearervalue333',
            'password' => 'synthpassvalue444',
            'client_secret' => 'synthsecretvalue555',
        ]).' token=synthtokenvalue666 sent with Bearer synthbarevalue777';

        [$result, $summary, $mcpError] = $this->runAgainst(new Response(500, [], $body));

        foreach ([$result, $summary, $mcpError] as $where => $text) {
            foreach (['synthkeyvalue111', 'synthhookvalue222', 'synthbearervalue333', 'synthpassvalue444', 'synthsecretvalue555', 'synthtokenvalue666', 'synthbarevalue777'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "{$secret} leaked into output {$where}");
            }
        }
        $this->assertStringStartsWith(self::ACTION.' failed (HTTP 500). Tactical said: {"detail":"bad request header","api_key":[REDACTED:credential]', $result);
        $this->assertStringContainsString('"X-Webhook-Key":[REDACTED:credential]', $result);
        $this->assertStringContainsString('"Authorization":[REDACTED:credential]', $result);
        $this->assertStringContainsString('"password":[REDACTED:credential]', $result);
        $this->assertStringContainsString('"client_secret":[REDACTED:credential]', $result);
        $this->assertStringEndsWith(' sent with Bearer [REDACTED:credential]', $result);
        $this->assertSame($result, $summary);
    }

    public function test_a_value_in_an_escaped_json_string_is_redacted(): void
    {
        $body = (string) json_encode(['rest_headers' => (string) json_encode(['X-Webhook-Key' => 'synthnestedvalue888'])]);

        [$result, $summary] = $this->runAgainst(new Response(400, [], $body));

        $this->assertStringNotContainsString('synthnestedvalue888', $result);
        $this->assertStringNotContainsString('synthnestedvalue888', $summary);
        $this->assertStringContainsString('X-Webhook-Key', $result);
    }

    public function test_a_name_holding_a_secret_word_inside_a_longer_word_keeps_its_value(): void
    {
        $body = '{"detail":"Not found.","keyboard_layout":"us","tokens_used":5}';

        [$result] = $this->runAgainst(new Response(404, [], $body));

        $this->assertSame(self::ACTION.' failed (HTTP 404). Tactical said: '.$body, $result);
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

    /** Runs the tool against a 500 with $body and returns the tool error text. */
    private function excerptFor(string $body): string
    {
        [$result, $summary, $mcpError] = $this->runAgainst(new Response(500, [], $body));
        $this->assertSame($result, $summary);
        $this->assertSame($result, $mcpError);

        return $result;
    }

    /** @param list<string> $secrets */
    private function assertNoneLeaked(array $secrets, string $text): void
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $text, "{$secret} leaked");
        }
    }

    public function test_a_scheme_credential_after_an_authorization_name_is_redacted_not_only_the_scheme_word(): void
    {
        $body = 'Authorization: Bearer synthtok123abc; Authorization: Basic c3ludGhiYXNpYzE= ; Authorization=Token synthtok456def'
            .' {"Authorization":"Token synthquoted789"}';

        $result = $this->excerptFor($body);

        $this->assertNoneLeaked(['synthtok123abc', 'c3ludGhiYXNpYzE', 'synthtok456def', 'synthquoted789'], $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: Authorization: Bearer [REDACTED:credential]; Authorization: Basic [REDACTED:credential] ;'
            .' Authorization=Token [REDACTED:credential] {"Authorization":[REDACTED:credential]}', $result);
    }

    public function test_an_escaped_quote_inside_a_quoted_value_does_not_end_the_value(): void
    {
        $body = '{"password":"ab\\"synthtail99","detail":"kept one"}';

        $result = $this->excerptFor($body);

        $this->assertStringNotContainsString('synthtail99', $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: {"password":[REDACTED:credential],"detail":"kept one"}', $result);
    }

    public function test_an_escaped_quote_inside_an_escaped_json_value_does_not_end_the_value(): void
    {
        $body = (string) json_encode(['rest_headers' => (string) json_encode(['password' => 'ab"synthtail88', 'detail' => 'kept two'])]);
        $this->assertStringContainsString('\\"password\\":\\"ab\\\\\\"synthtail88', $body, 'the fixture holds an escaped quote inside an escaped JSON value');

        $result = $this->excerptFor($body);

        $this->assertStringNotContainsString('synthtail88', $result);
        $this->assertStringContainsString('kept two', $result);
    }

    public function test_a_value_opening_with_a_bracket_is_redacted_to_its_close_or_the_end(): void
    {
        $body = '{"password":["synthval1"],"secret":{"a":["synthval2"],"b":"]}"},"detail":"kept three","token":["synthval3", "synthval4';

        $result = $this->excerptFor($body);

        $this->assertNoneLeaked(['synthval1', 'synthval2', 'synthval3', 'synthval4'], $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: {"password":[REDACTED:credential],"secret":[REDACTED:credential],"detail":"kept three","token":[REDACTED:credential]', $result);
    }

    public function test_plural_names_are_redacted(): void
    {
        $body = '{"api_keys":"synthplural1","tokens":"synthplural2","secrets":["synthplural3"],"passwords":"synthplural4"} keys=synthplural5';

        $result = $this->excerptFor($body);

        $this->assertNoneLeaked(['synthplural1', 'synthplural2', 'synthplural3', 'synthplural4', 'synthplural5'], $result);
        $this->assertStringContainsString('"api_keys":[REDACTED:credential]', $result);
    }

    public function test_the_arrow_separator_is_redacted_quoted_and_unquoted(): void
    {
        $body = "array ( 'token' => 'syntharrow5', 'api_key' => synthbarearrow6 ) end";

        $result = $this->excerptFor($body);

        $this->assertNoneLeaked(['syntharrow5', 'synthbarearrow6'], $result);
        $this->assertSame(self::ACTION." failed (HTTP 500). Tactical said: array ( 'token' => [REDACTED:credential], 'api_key' => [REDACTED:credential] ) end", $result);
    }

    public function test_cookie_values_are_redacted(): void
    {
        $body = 'Cookie: sessionid=synthsess42; csrftoken=synthsess43 Set-Cookie: sessionid=synthsess44; Path=/; HttpOnly'
            .' {"Set-Cookie":"sessionid=synthsess45; Path=/","detail":"kept four"}';

        $result = $this->excerptFor($body);

        $this->assertNoneLeaked(['synthsess42', 'synthsess43', 'synthsess44', 'synthsess45'], $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: Cookie: [REDACTED:credential] Set-Cookie: [REDACTED:credential]'
            .' {"Set-Cookie":[REDACTED:credential],"detail":"kept four"}', $result);
    }

    public function test_a_word_ending_a_longer_name_counts_and_a_word_followed_by_a_letter_does_not(): void
    {
        $body = 'hotkey=synthhot1 monkey_count=synthmonkey2 keyboard_layout=us tokens_used=5';

        $result = $this->excerptFor($body);

        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: hotkey=[REDACTED:credential] monkey_count=[REDACTED:credential] keyboard_layout=us tokens_used=5', $result);
    }

    public function test_a_secret_straddling_the_cap_is_redacted_before_the_cut_and_leaves_no_fragment(): void
    {
        // The password of the URL starts before character 300 and ends after it;
        // cutting first would keep its first characters with no '@' left to
        // match the shared redactor's URL-credential shape.
        $body = str_repeat('a', 280).' https://svc:synthstraddlepw@tactical.example.test/x';
        $this->assertSame(293, mb_strpos($body, 'synthstraddlepw'));

        $result = $this->excerptFor($body);

        $this->assertStringNotContainsString('synthst', $result);
        $this->assertStringStartsWith(self::ACTION.' failed (HTTP 500). Tactical said: '.str_repeat('a', 280).' [REDACTED:cr', $result);
        $this->assertStringEndsWith('…', $result);
    }

    public function test_a_shape_only_the_shared_redactor_knows_is_redacted(): void
    {
        $body = 'upstream https://svc:synthuserinfo9@tactical.example.test/api failed';

        $result = $this->excerptFor($body);

        $this->assertStringNotContainsString('synthuserinfo9', $result);
        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: upstream [REDACTED:credential] failed', $result);
    }

    public function test_a_long_run_of_name_characters_gives_a_plain_capped_excerpt(): void
    {
        $body = str_repeat('key_', 5000);

        $result = $this->excerptFor($body);

        $this->assertSame(self::ACTION.' failed (HTTP 500). Tactical said: '.str_repeat('key_', 75).'…', $result);
    }

    public function test_control_a_stray_http_facade_request_is_refused(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://stray.example.test/anything');
    }
}
