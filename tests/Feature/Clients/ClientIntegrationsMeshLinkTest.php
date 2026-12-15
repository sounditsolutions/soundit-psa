<?php

namespace Tests\Feature\Clients;

use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\Mesh\MeshClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * PSA-487: the client's Integrations tab links a client to its Mesh customer,
 * end to end: the Mesh card with its Link control, the entity list the Link
 * control loads, the link post, and the refusal of a customer another client
 * holds.
 *
 * The entity list is read through the app's MeshClient over an injected Guzzle
 * handler. Its rows carry the keys of Mesh's own OpenAPI Customer schema (the
 * customer uuid is `id`; there is no `uuid` key) inside PaginatedCustomerList
 * ({count, next, previous, results}). Synthetic data only.
 *
 * MeshClient talks Guzzle directly, so Http::fake([]), preventStrayRequests()
 * and assertNothingSent() see none of its requests: they only show that
 * nothing went out through Laravel's own HTTP client. What MeshClient sent is
 * read from the Guzzle history: tearDown() asserts every request was GET
 * api/customers/.
 */
class ClientIntegrationsMeshLinkTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE = '0a0a0a0a-1111-4111-8111-00000000000a';

    private const TAKEN = '0b0b0b0b-2222-4222-8222-00000000000b';

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        Http::preventStrayRequests();
        Cache::flush();
        Setting::setEncrypted('mesh_api_key', 'k');
        $this->actingAs(User::factory()->create());

        $rows = [
            ['id' => self::LIVE, 'company_name' => 'Live Synthetic', 'primary_domain' => 'live.example.com', 'secondary_domains' => '', 'active' => true],
            ['id' => self::TAKEN, 'company_name' => 'Taken Synthetic', 'primary_domain' => 'taken.example.com', 'secondary_domains' => '', 'active' => true],
        ];
        $handler = fn (RequestInterface $r) => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode(
            $r->getUri()->getPath() === '/api/customers/'
                ? ['count' => count($rows), 'next' => null, 'previous' => null, 'results' => $rows]
                : ['detail' => 'unrouted'],
        )));
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($this->history));
        $mesh = new MeshClient(['api_key' => 'k', 'base_url' => 'https://mesh.invalid']);
        (new \ReflectionProperty($mesh, 'http'))->setValue($mesh, new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://mesh.invalid/']));
        $this->app->instance(MeshClient::class, $mesh);
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
            // What MeshClient itself sent (Guzzle, not Laravel's HTTP client): only reads of the customer list.
            foreach ($this->history as $i => $h) {
                $this->assertSame('GET', $h['request']->getMethod(), "Mesh request {$i} was not a GET");
                $this->assertSame('/api/customers/', $h['request']->getUri()->getPath(), "Mesh request {$i} was not api/customers/");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_an_unmapped_client_is_linked_to_its_mesh_customer_from_the_integrations_tab(): void
    {
        $holder = Client::factory()->create(['mesh_customer_id' => self::TAKEN]);
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        $bystander = Client::factory()->create(['mesh_customer_id' => null]);

        // 1. The tab shows the Mesh card, unmapped, with its Link control.
        $page = $this->get(route('clients.show', $client))->assertOk()->getContent();
        $this->assertStringContainsString('Mesh (Email Security)', $page);
        $this->assertMatchesRegularExpression('/class="[^"]*integration-link-btn[^"]*" data-vendor="mesh"/', $page);
        $this->assertStringContainsString('action="'.route('clients.integrations.link', [$client, 'mesh']).'"', $page);
        $this->assertSame([], $this->history, 'rendering the tab reads no vendor');

        // 2. The Link control's entity list: Mesh is asked for a page of customers,
        //    not for customers matching the text "200".
        $entities = $this->getJson(route('clients.integrations.entities', [$client, 'mesh']))->assertOk()->json();
        $this->assertCount(1, $this->history);
        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        $this->assertArrayNotHasKey('filter', $query, 'the page size must not be sent as the customer search filter');
        $this->assertSame('200', $query['_size'] ?? null);
        //    Each entity carries Mesh's customer uuid; the customer another client holds is left out.
        $this->assertSame([['id' => self::LIVE, 'name' => 'Live Synthetic']], $entities);

        // 3. Link with the live uuid maps this client and nothing else.
        $this->post(route('clients.integrations.link', [$client, 'mesh']), ['entity_id' => $entities[0]['id']])
            ->assertRedirect(route('clients.show', $client));
        $this->assertSame(self::LIVE, $client->fresh()->mesh_customer_id);
        $this->assertNull($bystander->fresh()->mesh_customer_id);
        $this->assertSame(self::TAKEN, $holder->fresh()->mesh_customer_id);

        // 4. A uuid another client holds is refused with 409 and changes nothing.
        $this->post(route('clients.integrations.link', [$bystander, 'mesh']), ['entity_id' => self::TAKEN])->assertStatus(409);
        $this->assertNull($bystander->fresh()->mesh_customer_id);
        $this->assertSame(self::TAKEN, $holder->fresh()->mesh_customer_id);
        $this->assertSame(self::LIVE, $client->fresh()->mesh_customer_id);
    }
}
