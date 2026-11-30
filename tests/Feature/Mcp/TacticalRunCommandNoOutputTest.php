<?php

namespace Tests\Feature\Mcp;

use App\Enums\PersonType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\TechnicianActionLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Card 6b0dadb1: tactical_run_command through the MCP staff endpoint, the
 * executor and the real bus, when Tactical answers with no output and no
 * numeric retcode. The tool reply must say "no output captured (retcode unknown)" and
 * must not be reported as success or counted as executed.
 *
 * TacticalClient builds its own Guzzle client, so the Http facade cannot see its
 * traffic: the upstream is an explicit Guzzle MockHandler queue bound into the
 * container. No Http::fake() stub is registered, so preventStrayRequests()
 * refuses every Http-facade request (a control below proves it does).
 * Synthetic ids and hostnames only.
 */
class TacticalRunCommandNoOutputTest extends TestCase
{
    use RefreshDatabase;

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

    /** @param list<Response> $queue */
    private function bindTactical(array $queue): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        $guzzle = new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://tactical.example.test/']);
        $this->app->bind(TacticalClient::class, fn () => new TacticalClient($guzzle));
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
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'MAC-01', 'name' => 'MAC-01']);
        TacticalAsset::create([
            'asset_id' => $asset->id,
            'agent_id' => 'agent-mac-1',
            'hostname' => 'MAC-01',
            'status' => 'online',
            'synced_at' => now(),
        ]);
        $ticket = Ticket::factory()->for($client)->create(['contact_id' => $contact->id, 'subject' => 'Synthetic issue']);
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);

        return $client;
    }

    private function callRunCommand(Client $client, string $cmd, string $shell = 'shell'): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: ['tactical_run_command'], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'tactical_run_command', 'arguments' => [
                    'client_id' => $client->id,
                    'hostname' => 'MAC-01',
                    'confirm_hostname' => 'MAC-01',
                    'shell' => $shell,
                    'cmd' => $cmd,
                    'timeout' => 30,
                    'reason' => 'Synthetic diagnostic.',
                ]],
            ]);
    }

    public function test_mac_shape_empty_reply_is_reported_as_no_output_not_success(): void
    {
        $client = $this->fixture();
        $this->bindTactical([new Response(200, ['Content-Type' => 'application/json'], '""')]);

        $response = $this->callRunCommand($client, 'exit 3');

        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertTrue((bool) $response->json('result.isError'), $text);
        $this->assertStringContainsString('no output captured (retcode unknown); the command may have run', $text);
        $decoded = json_decode($text, true) ?? [];
        $this->assertArrayNotHasKey('success', $decoded);
        $this->assertSame('no_output', $decoded['tactical_status'] ?? null);

        // The command did reach Tactical once.
        $this->assertCount(1, $this->history);
        $this->assertSame('/agents/agent-mac-1/cmd/', $this->history[0]['request']->getUri()->getPath());

        // Audited as no_output, never as ok/executed, and not as outcome_unknown.
        $this->assertSame(['no_output'], TacticalActionLog::where('action_key', 'tactical.run_command')->pluck('result_status')->all());
        $this->assertSame(['no_output'], TechnicianActionLog::where('action_type', 'tactical_run_command')->pluck('result_status')->all());
    }

    public function test_no_output_does_not_trigger_the_outcome_unknown_rerun_hold(): void
    {
        // The agent answered, so an identical command may be sent again: no #3971
        // hold (that is reserved for a send that got no answer). The re-send gets
        // a real answer here.
        $client = $this->fixture();
        $this->bindTactical([
            new Response(200, [], '""'),
            new Response(200, [], json_encode("ok-now\n")),
        ]);

        $first = $this->callRunCommand($client, 'echo hi');
        $this->assertTrue((bool) $first->json('result.isError'));

        $second = $this->callRunCommand($client, 'echo hi');
        $text = (string) $second->json('result.content.0.text');
        $this->assertFalse((bool) $second->json('result.isError'), $text);
        $this->assertStringContainsString('ok-now', $text);
        $this->assertCount(2, $this->history);
    }

    public function test_windows_control_real_stdout_is_still_reported_as_success(): void
    {
        $client = $this->fixture();
        $this->bindTactical([new Response(200, [], json_encode("MAC-01\n"))]);

        $response = $this->callRunCommand($client, 'hostname', 'cmd');

        $text = (string) $response->json('result.content.0.text');
        $this->assertFalse((bool) $response->json('result.isError'), $text);
        $decoded = json_decode($text, true) ?? [];
        $this->assertTrue($decoded['success'] ?? false);
        $this->assertSame("MAC-01\n", $decoded['stdout'] ?? null);
        $this->assertSame(['executed'], TechnicianActionLog::where('action_type', 'tactical_run_command')->pluck('result_status')->all());
    }

    public function test_control_a_stray_http_facade_request_is_refused(): void
    {
        // The docblock's claim: with no Http::fake() stub, preventStrayRequests()
        // refuses Http-facade traffic rather than answering it with a 200.
        $this->expectException(StrayRequestException::class);

        Http::get('https://stray.example.test/anything');
    }
}
