<?php

namespace Tests\Feature\Mcp;

use App\Enums\PersonType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TacticalAsset;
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
use Tests\TestCase;

/**
 * tactical_run_agent_task sends the resolved device's Tactical agent_id in
 * the body of POST tasks/{id}/run/: the agent_id of the TacticalAsset linked to
 * the PSA asset the tool resolved, the same one it read the agent task list for.
 *
 * TacticalClient builds its own Guzzle client, so the Http facade cannot see its
 * traffic and Http::assertSent() cannot inspect it. The upstream is a Guzzle
 * MockHandler queue bound into the container, and Guzzle's history middleware
 * records each request, method, path and JSON body. No Http::fake() stub is
 * registered and preventStrayRequests() refuses every Http-facade request (a
 * control below proves it does). Synthetic data only.
 */
class TacticalRunAgentTaskAgentIdTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'tactical_run_agent_task';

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

    private function bindTactical(): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([['id' => 21, 'name' => 'Daily cleanup']])),
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode('Daily cleanup will now be run.')),
        ]));
        $stack->push(Middleware::history($this->history));
        $guzzle = new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://tactical.example.test/']);
        $this->app->bind(TacticalClient::class, fn () => new TacticalClient($guzzle));
    }

    /** Two linked devices under one client, so a wrong device's agent id is distinguishable. */
    private function fixture(): array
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
        $other = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-00', 'name' => 'PC-00']);
        TacticalAsset::create(['asset_id' => $other->id, 'agent_id' => 'agent-synth-other', 'hostname' => 'PC-00', 'status' => 'online', 'synced_at' => now()]);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-synth-run', 'hostname' => 'PC-01', 'status' => 'online', 'synced_at' => now()]);
        $ticket = Ticket::factory()->for($client)->create(['contact_id' => $contact->id, 'subject' => 'Synthetic issue']);
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);

        return compact('client', 'asset');
    }

    private function runTool(Client $client, array $selector): array
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'opsbot');
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => self::TOOL, 'arguments' => array_merge([
                    'client_id' => $client->id,
                    'reason' => 'Synthetic run.',
                    'task_id' => 21,
                    'confirm_hostname' => 'PC-01',
                    'confirm_task_name' => 'Daily cleanup',
                ], $selector)],
            ]);
        $response->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->getContent());

        return $this->requests();
    }

    /** @return list<array{0: string, 1: string, 2: mixed}> method, path, decoded JSON body */
    private function requests(): array
    {
        $out = [];
        foreach ($this->history as $t) {
            $request = $t['request'];
            $raw = (string) $request->getBody();
            $out[] = [$request->getMethod(), $request->getUri()->getPath(), $raw === '' ? null : json_decode($raw, true)];
        }

        return $out;
    }

    public function test_the_run_post_carries_the_resolved_devices_agent_id_by_hostname(): void
    {
        $fx = $this->fixture();
        $this->bindTactical();

        $requests = $this->runTool($fx['client'], ['hostname' => 'PC-01']);

        $this->assertSame([
            ['GET', '/agents/agent-synth-run/tasks/', null],
            ['POST', '/tasks/21/run/', ['agent_id' => 'agent-synth-run']],
        ], $requests);
    }

    public function test_the_run_post_carries_the_resolved_devices_agent_id_by_asset_id(): void
    {
        $fx = $this->fixture();
        $this->bindTactical();

        $requests = $this->runTool($fx['client'], ['asset_id' => $fx['asset']->id]);

        $this->assertSame(['POST', '/tasks/21/run/', ['agent_id' => 'agent-synth-run']], $requests[1] ?? null);
    }

    public function test_control_a_stray_http_facade_request_is_refused(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://stray.example.test/anything');
    }
}
