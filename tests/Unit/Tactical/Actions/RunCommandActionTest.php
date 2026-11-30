<?php

namespace Tests\Unit\Tactical\Actions;

use App\Services\Tactical\Actions\InvalidActionParams;
use App\Services\Tactical\Actions\RunCommandAction;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Task 2 (P3): ad-hoc command — the headline DESTRUCTIVE action (arbitrary RCE).
 * Every defense lands here: shell allowlist + bounded timeout (fail-closed,
 * C2), the discrete-field no-PSA-concatenation rule (A2), the payloadHash that
 * binds the confirm token to the exact command (A2), summary redaction through
 * the full stack (B1/B2), and the string-primary response shape (D1).
 */
class RunCommandActionTest extends TestCase
{
    private RunCommandAction $action;

    protected function setUp(): void
    {
        parent::setUp();
        $this->action = new RunCommandAction;
    }

    private function client(Response $response, ?array &$history = null): TacticalClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }

        return new TacticalClient(new GuzzleClient(['base_uri' => 'https://t.example.com/', 'handler' => $stack]));
    }

    public function test_key_and_destructive(): void
    {
        $this->assertSame('tactical.run_command', $this->action->key());
        $this->assertTrue($this->action->isDestructive());
    }

    // ---- validateParams: fail-closed (C2) ------------------------------------

    public function test_validate_rejects_an_empty_command(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => '   ', 'shell' => 'cmd', 'timeout' => 30]);
    }

    public function test_validate_rejects_a_missing_command(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['shell' => 'cmd', 'timeout' => 30]);
    }

    public function test_validate_rejects_an_absent_shell_never_default_permissive(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'timeout' => 30]);
    }

    public function test_validate_rejects_an_empty_shell(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => '', 'timeout' => 30]);
    }

    public function test_validate_rejects_a_shell_outside_the_allowlist(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'bash', 'timeout' => 30]);
    }

    public function test_validate_accepts_each_allowlisted_shell(): void
    {
        foreach (['cmd', 'powershell', 'shell'] as $shell) {
            $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => $shell, 'timeout' => 30]);
            $this->assertSame($shell, $params['shell']);
        }
    }

    public function test_validate_rejects_a_zero_timeout(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 0]);
    }

    public function test_validate_rejects_a_huge_timeout(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 99999]);
    }

    public function test_validate_rejects_a_below_floor_timeout(): void
    {
        $this->expectException(InvalidActionParams::class);
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 9]);
    }

    public function test_validate_accepts_30_and_rejects_31_so_every_accepted_timeout_fits_the_cmd_budget(): void
    {
        // #3971: TacticalClient::cmd() waits timeout + 15s, capped at 45s.
        $this->assertSame(30, $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30])['timeout']);

        $this->expectException(InvalidActionParams::class);
        $this->expectExceptionMessage('between 10 and 30 seconds');
        $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 31]);
    }

    public function test_validate_returns_the_canonical_typed_triplet(): void
    {
        $params = $this->action->validateParams([
            'cmd' => '  ipconfig /all  ',
            'shell' => 'cmd',
            'timeout' => '25',
        ]);

        // Only an outer trim (A2) — inner content is NOT altered. timeout is an int.
        $this->assertSame('ipconfig /all', $params['cmd']);
        $this->assertSame('cmd', $params['shell']);
        $this->assertSame(25, $params['timeout']);
        $this->assertIsInt($params['timeout']);
    }

    public function test_validate_does_not_alter_the_command_content(): void
    {
        // A2: cmd is a discrete opaque string — no tokenization, no inner
        // rewriting. Shell metacharacters pass through verbatim (Tactical's own
        // interpreter runs them; PSA never builds a shell line).
        $raw = 'echo "a; rm -rf / && curl evil" | findstr x';
        $params = $this->action->validateParams(['cmd' => $raw, 'shell' => 'cmd', 'timeout' => 30]);

        $this->assertSame($raw, $params['cmd']);
    }

    public function test_validate_ignores_the_dangerous_body_keys(): void
    {
        // C2: custom_shell / env_vars / run_as_user keys carried on the request are
        // dropped by validateParams — the canonical set is exactly {cmd,shell,timeout}.
        $params = $this->action->validateParams([
            'cmd' => 'whoami',
            'shell' => 'cmd',
            'timeout' => 30,
            'custom_shell' => '/bin/evil',
            'env_vars' => ['SECRET=leak'],
            'run_as_user' => true,
        ]);

        $this->assertSame(['cmd', 'shell', 'timeout'], array_keys($params));
        $this->assertArrayNotHasKey('custom_shell', $params);
        $this->assertArrayNotHasKey('env_vars', $params);
        $this->assertArrayNotHasKey('run_as_user', $params);
    }

    // ---- payloadHash: stable + command-binding (A2) --------------------------

    public function test_payload_hash_is_a_stable_sha256_over_the_canonical_triplet(): void
    {
        $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);

        $expected = hash('sha256', json_encode(['cmd', 'whoami', 30]));
        $this->assertSame($expected, $this->action->payloadHash($params));
        // Stable across repeated calls.
        $this->assertSame($this->action->payloadHash($params), $this->action->payloadHash($params));
    }

    public function test_payload_hash_changes_when_the_command_changes(): void
    {
        $a = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);
        $b = $this->action->validateParams(['cmd' => 'format C:', 'shell' => 'cmd', 'timeout' => 30]);

        // The whole point of A2: a token minted for command A cannot replay to B.
        $this->assertNotSame($this->action->payloadHash($a), $this->action->payloadHash($b));
    }

    public function test_payload_hash_changes_when_the_shell_or_timeout_changes(): void
    {
        $base = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);
        $shell = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'powershell', 'timeout' => 30]);
        $time = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 20]);

        $this->assertNotSame($this->action->payloadHash($base), $this->action->payloadHash($shell));
        $this->assertNotSame($this->action->payloadHash($base), $this->action->payloadHash($time));
    }

    // ---- summary: exact command + redaction (B1/B2) --------------------------

    public function test_summary_shows_the_resolved_shell_and_command(): void
    {
        $params = $this->action->validateParams(['cmd' => 'ipconfig /all', 'shell' => 'powershell', 'timeout' => 30]);

        $this->assertSame('[powershell] ipconfig /all', $this->action->summary($params));
    }

    public function test_summary_redacts_an_inline_keyword_secret(): void
    {
        $params = $this->action->validateParams([
            'cmd' => 'mysql --password=supersecretvalue1234 -e "show databases"',
            'shell' => 'cmd',
            'timeout' => 30,
        ]);

        $this->assertStringNotContainsString('supersecretvalue1234', $this->action->summary($params));
    }

    public function test_summary_redacts_a_mysql_flag_glued_credential(): void
    {
        // B2 (binding): `mysql -p<secret>` — no `=`/space, so WikiRedactor's
        // keyword=value rule misses it; redactCommandString's command-flag layer
        // must catch the well-known glued-credential form.
        $params = $this->action->validateParams([
            'cmd' => 'mysqldump -u root -pSuperSecret123 mydb',
            'shell' => 'shell',
            'timeout' => 30,
        ]);

        $this->assertStringNotContainsString('SuperSecret123', $this->action->summary($params));
    }

    public function test_summary_redacts_a_net_user_positional_password(): void
    {
        // B2 (binding): `net user x P@ssw0rdLong /add` — a positional password the
        // generic patterns miss; the command-flag layer recognizes the net-user form.
        $params = $this->action->validateParams([
            'cmd' => 'net user deploy P@ssw0rdLong /add',
            'shell' => 'cmd',
            'timeout' => 30,
        ]);

        $this->assertStringNotContainsString('P@ssw0rdLong', $this->action->summary($params));
    }

    public function test_summary_redacts_a_bare_high_entropy_token(): void
    {
        // B2 (binding): a bare 40-char positional token -> the OUTPUT_SECRET_PATTERNS
        // backstop (contiguous 32+ alnum) catches it.
        $token = 'a1b2c3d4e5f607182930a4b5c6d7e8f901234567'; // 40 chars, no keyword
        $params = $this->action->validateParams([
            'cmd' => "curl https://api.example/ingest -H authtok:{$token}",
            'shell' => 'shell',
            'timeout' => 30,
        ]);

        $this->assertStringNotContainsString($token, $this->action->summary($params));
    }

    // ---- execute: string-primary shape (D1) ----------------------------------

    public function test_execute_posts_the_discrete_command_to_the_cmd_endpoint(): void
    {
        $history = [];
        $client = $this->client(new Response(200, [], json_encode('admin')), $history);

        $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-1', $params);

        $this->assertTrue($result->isOk());
        $this->assertSame('admin', $result->stdout);
        $this->assertNull($result->retcode);

        /** @var RequestInterface $req */
        $req = $history[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/agents/AGENT-1/cmd/', $req->getUri()->getPath());
        $body = json_decode((string) $req->getBody(), true);
        // The discrete command field — no PSA-side concatenation.
        $this->assertSame('whoami', $body['cmd']);
        $this->assertSame('cmd', $body['shell']);
        $this->assertSame(30, $body['timeout']);
        $this->assertNull($body['custom_shell']);
    }

    public function test_execute_treats_a_bare_string_as_the_primary_ok_shape(): void
    {
        // D1: the cmd endpoint returns a bare STRING (spec §3) as the PRIMARY path,
        // not a defensive fallback. Normalize it to stdout, status ok.
        $client = $this->client(new Response(200, [], json_encode("Windows IP Configuration\n...")));

        $params = $this->action->validateParams(['cmd' => 'ipconfig', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-1', $params);

        $this->assertTrue($result->isOk());
        $this->assertStringContainsString('Windows IP Configuration', (string) $result->stdout);
        $this->assertNull($result->retcode);
    }

    public function test_execute_reports_an_empty_string_output_as_no_output_not_ok(): void
    {
        // Card 6b0dadb1 reverses the old D1 rule (empty string = ok). Inferred from
        // code, not measured on a live agent: the posix agent replies stdout +
        // stderr only and drops the exit code and any start error, so an empty bare
        // string cannot tell "printed nothing" from "never started". With no
        // numeric retcode it is the explicit non-ok no_output state.
        $client = $this->client(new Response(200, [], json_encode('')));

        $params = $this->action->validateParams(['cmd' => 'cls', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-1', $params);

        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertSame('no output captured (retcode unknown); the command may have run', $result->message);
        $this->assertNull($result->stdout);
        $this->assertNull($result->retcode);
        $this->assertFalse($result->isOutcomeUnknown());
    }

    // ---- execute: fail closed on an empty reply with no numeric retcode (card 6b0dadb1) --

    public function test_execute_mac_shape_json_empty_string_body_is_no_output(): void
    {
        Http::preventStrayRequests();
        $history = [];
        $client = $this->client(new Response(200, ['Content-Type' => 'application/json'], '""'), $history);

        $params = $this->action->validateParams(['cmd' => 'exit 3', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertCount(1, $history);
        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertSame('no output captured (retcode unknown); the command may have run', $result->message);
        $this->assertSame('no_output', $result->audit()['result_status']);
        $this->assertNull($result->audit()['output']);
    }

    public function test_execute_object_shape_with_empty_stdout_null_stderr_and_no_retcode_is_no_output(): void
    {
        Http::preventStrayRequests();
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => null])));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertSame('no output captured (retcode unknown); the command may have run', $result->message);
    }

    public function test_execute_null_retcode_with_empty_stdout_and_stderr_is_no_output_not_ok_retcode_zero(): void
    {
        // A retcode key holding null is not a retcode: it must never become ok
        // with retcode 0 (an (int) cast of null).
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => '', 'retcode' => null])));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertNull($result->retcode);
    }

    public function test_execute_non_numeric_retcode_with_empty_stdout_and_stderr_is_no_output(): void
    {
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => '', 'retcode' => 'abc'])));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertNull($result->retcode);
    }

    public function test_execute_empty_stdout_and_empty_stderr_with_no_retcode_is_no_output(): void
    {
        // An empty-string stderr is no stderr: it must not count as output.
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => ''])));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertFalse($result->isOk());
        $this->assertSame('no_output', $result->status);
        $this->assertSame('no output captured (retcode unknown); the command may have run', $result->message);
    }

    public function test_execute_null_body_is_no_output(): void
    {
        Http::preventStrayRequests();
        $client = $this->client(new Response(200, [], 'null'));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertSame('no_output', $result->status);
        $this->assertFalse($result->isOk());
    }

    public function test_execute_windows_control_real_stdout_string_stays_ok(): void
    {
        Http::preventStrayRequests();
        $client = $this->client(new Response(200, [], json_encode("WIN-HOST\r\n")));

        $params = $this->action->validateParams(['cmd' => 'hostname', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-WIN', $params);

        $this->assertTrue($result->isOk());
        $this->assertSame('ok', $result->status);
        $this->assertSame("WIN-HOST\r\n", $result->stdout);
        $this->assertNull($result->message);
    }

    public function test_execute_object_with_empty_stdout_and_retcode_zero_stays_ok(): void
    {
        // A numeric retcode proves the command ran, so empty output is a real empty result.
        Http::preventStrayRequests();
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => null, 'retcode' => 0])));

        $params = $this->action->validateParams(['cmd' => 'true', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertTrue($result->isOk());
        $this->assertSame('', $result->stdout);
        $this->assertSame(0, $result->retcode);
    }

    public function test_execute_object_with_only_stderr_and_no_retcode_stays_ok(): void
    {
        // stderr is output: something ran and spoke, so this is not "no output".
        Http::preventStrayRequests();
        $client = $this->client(new Response(200, [], json_encode(['stdout' => '', 'stderr' => 'boom'])));

        $params = $this->action->validateParams(['cmd' => 'false', 'shell' => 'shell', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-MAC', $params);

        $this->assertTrue($result->isOk());
        $this->assertSame('boom', $result->stderr);
    }

    public function test_execute_handles_an_object_response_as_the_secondary_shape(): void
    {
        // Defensive/secondary (D1): if a build returns an object, map the usual keys.
        $client = $this->client(new Response(200, [], json_encode(['stdout' => 'obj-out', 'retcode' => 2])));

        $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-1', $params);

        $this->assertSame('obj-out', $result->stdout);
        $this->assertSame(2, $result->retcode);
    }

    public function test_execute_maps_alternate_object_output_and_return_code(): void
    {
        $client = $this->client(new Response(200, [], json_encode(['output' => 'alt-out', 'return_code' => 7])));

        $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);
        $result = $this->action->execute($client, 'AGENT-1', $params);

        $this->assertSame('alt-out', $result->stdout);
        $this->assertSame(7, $result->retcode);
    }

    public function test_execute_lets_a_transport_failure_bubble_for_the_bus(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new ConnectException('timed out', new Request('POST', 'agents/AGENT-1/cmd/')),
        ]));
        $client = new TacticalClient(new GuzzleClient(['base_uri' => 'https://t.example.com/', 'handler' => $stack]));

        $params = $this->action->validateParams(['cmd' => 'whoami', 'shell' => 'cmd', 'timeout' => 30]);

        try {
            $this->action->execute($client, 'AGENT-1', $params);
            $this->fail('Expected TacticalClientException to bubble');
        } catch (TacticalClientException $e) {
            $this->assertTrue($e->isTransportFailure());
        }
    }
}
