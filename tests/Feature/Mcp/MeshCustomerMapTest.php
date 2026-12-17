<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\Mcp\StaffMeshAdminToolExecutor;
use App\Services\Mesh\MeshClient;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * PSA-487: mesh_list_customers (read) and mesh_map_client (one-client write).
 *
 * The real MeshClient runs over an injected Guzzle handler that plays Mesh's
 * customer list in pages. Rows carry the keys of Mesh's own OpenAPI Customer
 * schema (id, company_name, primary_domain, secondary_domains); the envelope
 * is its PaginatedCustomerList ({count, next, previous, results}).
 *
 * MeshClient talks Guzzle directly, so Http::fake([]), preventStrayRequests()
 * and assertNothingSent() see none of its requests: they only show that
 * nothing went out through Laravel's own HTTP client. What MeshClient sent is
 * read from the Guzzle history instead: tearDown() asserts that every request
 * it made was GET api/customers/. Synthetic data only.
 */
class MeshCustomerMapTest extends TestCase
{
    use RefreshDatabase;

    private const A = '0a0a0a0a-1111-4111-8111-000000000001';

    private const B = '0b0b0b0b-2222-4222-8222-000000000002';

    private const C = '0c0c0c0c-3333-4333-8333-000000000003';

    private const GONE = '0d0d0d0d-4444-4444-8444-000000000004';

    /** @var array<int, array<string, mixed>> */
    private array $customers = [];

    /** Page size the fake Mesh serves, whatever _size asks (Mesh may cap it). */
    private int $servedPage = 2;

    /**
     * null, an HTTP status, 'connect', 'endless' (always a next link),
     * 'malformed' (results is not a list), 'short' (count above the rows
     * served, no next link) or 'nocount' (no count key on the page).
     */
    private int|string|null $failure = null;

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        Http::preventStrayRequests();
        Setting::setEncrypted('mesh_api_key', 'k');
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);

        $this->customers = [
            $this->customer(self::A, 'Alpha Synthetic', 'alpha.example.com'),
            $this->customer(self::B, 'Bravo Synthetic', 'bravo.example.com'),
            $this->customer(self::C, 'Charlie Synthetic', 'charlie.example.com'),
        ];

        $handler = function (RequestInterface $request) {
            if ($this->failure === 'connect') {
                return Create::rejectionFor(new ConnectException('cURL error 7', $request, null, ['errno' => 7]));
            }
            if (is_int($this->failure)) {
                return Create::promiseFor(new Response($this->failure, [], '{"detail":"synthetic"}'));
            }
            if ($request->getMethod() !== 'GET' || $request->getUri()->getPath() !== '/api/customers/') {
                return Create::promiseFor(new Response(599, [], '{}'));
            }
            parse_str($request->getUri()->getQuery(), $q);
            $from = (int) ($q['_from'] ?? 0);
            $page = array_slice($this->customers, $from, $this->servedPage);
            $more = $from + count($page) < count($this->customers);
            $body = [
                'count' => $this->failure === 'endless' ? 999999 : count($this->customers),
                'next' => ($more || $this->failure === 'endless') ? 'https://mesh.invalid/api/customers/?_from='.($from + $this->servedPage) : null,
                'previous' => null,
                'results' => $this->failure === 'endless' ? [$this->customers[0]] : $page,
            ];
            if ($this->failure === 'malformed') {
                // count 1 and no next link: only the results-list guard can catch this page.
                $body = ['count' => 1, 'next' => null, 'previous' => null, 'results' => ['id' => self::A]];
            } elseif ($this->failure === 'short') {
                $body = ['count' => count($this->customers) + 5, 'next' => null, 'previous' => null, 'results' => $page];
            } elseif ($this->failure === 'nocount') {
                unset($body['count']);
                $body['next'] = null;
                $body['results'] = array_slice($this->customers, 0, 1);
            }

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode($body)));
        };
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

    /** @return array<string, mixed> */
    private function customer(string $id, string $name, string $domain): array
    {
        return [
            'id' => $id, 'company_name' => $name, 'active' => true, 'primary_domain' => $domain,
            'secondary_domains' => 'mail.'.$domain, 'licenses_billed' => 3, 'service_name' => 'Synthetic Service',
        ];
    }

    private function callMcp(array $grants, string $tool, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: $grants, label: 'opsbot')])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]]);
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');

        return json_decode($text, true) ?? ['error' => $text];
    }

    /** @return array<string, mixed> */
    private function map(Client $client, string $uuid, array $extra = []): array
    {
        return $this->decoded($this->callMcp(['mesh_map_client'], 'mesh_map_client', array_merge([
            'client_id' => $client->id, 'mesh_customer_uuid' => $uuid, 'reason' => 'Client signed up for Mesh this week.',
        ], $extra)));
    }

    /** @return array<int, ?string> client id => mesh_customer_id, read straight from the table */
    private function mappings(): array
    {
        return \Illuminate\Support\Facades\DB::table('clients')->orderBy('id')->pluck('mesh_customer_id', 'id')->all();
    }

    /** @return \Illuminate\Support\Collection<int, TechnicianActionLog> */
    private function audits(): \Illuminate\Support\Collection
    {
        return TechnicianActionLog::where('action_type', 'mesh_map_client')->orderBy('id')->get();
    }

    private function customerReads(): int
    {
        return count(array_filter($this->history, fn (array $h): bool => $h['request']->getUri()->getPath() === '/api/customers/'));
    }

    // ---- mesh_list_customers ------------------------------------------------

    public function test_the_list_walks_every_page_and_names_each_customers_psa_client_and_stale_mappings(): void
    {
        $alpha = Client::factory()->create(['name' => 'Alpha Client', 'mesh_customer_id' => self::A]);
        $stale = Client::factory()->create(['name' => 'Stale Client', 'mesh_customer_id' => self::GONE]);
        Client::factory()->create(['name' => 'Unmapped Client', 'mesh_customer_id' => null]);

        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $this->assertSame(3, $out['customer_count'], 'all three customers, across two pages');
        $this->assertSame(2, $this->customerReads(), 'the walk read page two because Mesh said there was more');
        $byUuid = collect($out['customers'])->keyBy('mesh_customer_uuid');
        $this->assertSame(['id' => $alpha->id, 'name' => 'Alpha Client', 'archived' => false], $byUuid[self::A]['psa_client']);
        $this->assertSame('alpha.example.com', $byUuid[self::A]['primary_domain']);
        $this->assertSame('mail.alpha.example.com', $byUuid[self::A]['secondary_domains']);
        $this->assertSame('Alpha Synthetic', $byUuid[self::A]['company_name']);
        $this->assertNull($byUuid[self::B]['psa_client']);
        $this->assertNull($byUuid[self::C]['psa_client'], 'the page-two customer is listed and unmapped');
        $this->assertSame([['client_id' => $stale->id, 'client_name' => 'Stale Client', 'mesh_customer_id' => self::GONE, 'archived' => false, 'stale' => true]], $out['stale_mappings']);
    }

    public function test_a_failed_mesh_read_is_an_error_never_an_empty_list(): void
    {
        foreach ([500, 'connect'] as $failure) {
            $this->failure = $failure;
            $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));
            $this->assertArrayHasKey('error', $out, "failure {$failure}");
            $this->assertArrayNotHasKey('customers', $out);
            $this->assertStringContainsString('not an empty list', $out['error']);
        }
    }

    public function test_the_page_ceiling_is_reported_never_a_silently_truncated_list(): void
    {
        $this->failure = 'endless';
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertArrayNotHasKey('customers', $out);
        $this->assertStringContainsString('page ceiling ('.MeshClient::CUSTOMER_PAGE_CEILING.' pages', $out['error']);
        $this->assertSame(MeshClient::CUSTOMER_PAGE_CEILING, $this->customerReads());
    }

    public function test_the_list_takes_no_client_and_no_parameters(): void
    {
        $this->assertFalse(StaffMeshAdminToolExecutor::requiresClient('mesh_list_customers'));
        $this->assertTrue(StaffMeshAdminToolExecutor::requiresClient('mesh_map_client'));
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', ['filter' => 'x']));
        $this->assertStringContainsString('REFUSED, not ignored', $out['error']);
        $direct = app(StaffMeshAdminToolExecutor::class)->execute('mesh_list_customers', ['filter' => 'x'], null, '[Test]');
        $this->assertStringContainsString('not accepted by mesh_list_customers', $direct['error']);
        $this->assertSame(0, $this->customerReads());
    }

    // ---- mesh_map_client: success and the one-row write -----------------------

    public function test_an_unmapped_client_is_mapped_to_a_live_uuid_with_one_audit_row(): void
    {
        $client = Client::factory()->create(['name' => 'New Mesh Client', 'mesh_customer_id' => null]);

        $out = $this->map($client, strtoupper(self::C));

        $this->assertSame('mapped', $out['status'] ?? null, (string) ($out['error'] ?? ''));
        $this->assertSame(self::C, $client->fresh()->mesh_customer_id, 'Mesh\'s own uuid is stored, found on page two');
        $audits = $this->audits();
        $this->assertCount(1, $audits);
        $this->assertSame('executed', $audits[0]->result_status);
        $this->assertSame($client->id, $audits[0]->client_id);
        $this->assertStringContainsString('Old mesh_customer_id: none; new: '.self::C, $audits[0]->summary);
    }

    public function test_no_other_clients_mapping_changes(): void
    {
        Client::factory()->create(['mesh_customer_id' => self::A]);
        Client::factory()->create(['mesh_customer_id' => self::GONE]);
        Client::factory()->create(['mesh_customer_id' => null]);
        $target = Client::factory()->create(['mesh_customer_id' => null]);
        Client::factory()->create(['mesh_customer_id' => null]);
        $archived = Client::factory()->create(['mesh_customer_id' => null]);
        $archived->delete();
        $before = $this->mappings();

        $this->assertSame('mapped', $this->map($target, self::B)['status'] ?? null);

        $after = $this->mappings();
        $expected = $before;
        $expected[$target->id] = self::B;
        $this->assertSame($expected, $after, 'only the target row changed');
    }

    // ---- mesh_map_client: refusals -----------------------------------------------

    public function test_a_client_that_already_has_a_mapping_is_refused_even_for_the_same_uuid(): void
    {
        $client = Client::factory()->create(['name' => 'Mapped Client', 'mesh_customer_id' => self::A]);

        foreach ([self::B, self::A] as $uuid) {
            $out = $this->map($client, $uuid);
            $this->assertStringContainsString('already mapped to a Mesh customer', $out['error'] ?? '');
            $this->assertStringContainsString('staff work on the web page', $out['error']);
            $this->assertSame(self::A, $client->fresh()->mesh_customer_id);
        }
        $this->assertSame(['rejected', 'rejected'], $this->audits()->pluck('result_status')->all(), 'one audit row per attempt');
        $this->assertStringContainsString('Old mesh_customer_id: '.self::A.'; requested: '.self::A, $this->audits()[1]->summary);
        $this->assertSame(0, $this->customerReads(), 'refused before Mesh is read');
    }

    public function test_a_uuid_mapped_to_another_client_is_refused_whatever_its_case(): void
    {
        $holder = Client::factory()->create(['mesh_customer_id' => strtoupper(self::B)]);
        $client = Client::factory()->create(['mesh_customer_id' => null]);

        $out = $this->map($client, self::B);

        $this->assertStringContainsString('already mapped to another PSA client (id '.$holder->id.')', $out['error'] ?? '');
        $this->assertStringContainsString('staff work on the web page', $out['error']);
        $this->assertNull($client->fresh()->mesh_customer_id);
        $this->assertSame(['rejected'], $this->audits()->pluck('result_status')->all());
        $this->assertStringContainsString('Old mesh_customer_id: none; requested: '.self::B, $this->audits()[0]->summary);
    }

    public function test_a_uuid_not_on_meshs_live_list_is_refused(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => null]);

        $out = $this->map($client, self::GONE);

        $this->assertStringContainsString("is not on Mesh's live customer list", $out['error'] ?? '');
        $this->assertNull($client->fresh()->mesh_customer_id);
        $this->assertSame(['rejected'], $this->audits()->pluck('result_status')->all());
        $this->assertSame(2, $this->customerReads(), 'the whole list was read before refusing');
    }

    public function test_mesh_unreachable_or_failing_refuses_and_writes_nothing(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        foreach (['connect', 503, 'endless'] as $failure) {
            $this->failure = $failure;
            $out = $this->map($client, self::A);
            $this->assertStringContainsString("Mesh's customer list could not be read", $out['error'] ?? '', "failure {$failure}");
            $this->assertNull($client->fresh()->mesh_customer_id);
        }
        $this->assertSame(['rejected', 'rejected', 'rejected'], $this->audits()->pluck('result_status')->all());
    }

    public function test_there_is_no_override_flag(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => self::A]);
        foreach (['force', 'override', 'overwrite', 'replace', 'confirm'] as $flag) {
            // Through MCP: the schema guard refuses an undeclared key before dispatch.
            $out = $this->map($client, self::B, [$flag => true]);
            $this->assertStringContainsString('REFUSED, not ignored', $out['error'] ?? '', $flag);
            // Directly: the executor's closed argument set refuses it too, and audits it.
            $direct = app(StaffMeshAdminToolExecutor::class)->execute('mesh_map_client', [
                'mesh_customer_uuid' => self::B, 'reason' => 'x', $flag => true,
            ], $client->id, '[Test]');
            $this->assertStringContainsString('not accepted by mesh_map_client', $direct['error'] ?? '', $flag);
        }
        $this->assertStringContainsString('there is no override', (string) $this->audits()->first()?->summary);
        $this->assertSame(self::A, $client->fresh()->mesh_customer_id);
        $this->assertSame(0, $this->customerReads());
    }

    public function test_a_bad_uuid_or_missing_reason_is_refused_and_audited(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        $this->assertStringContainsString('must be one Mesh customer uuid', $this->map($client, 'not-a-uuid')['error'] ?? '');
        $this->assertStringContainsString('reason is required', $this->map($client, self::A, ['reason' => ' '])['error'] ?? '');
        $this->assertCount(2, $this->audits());
        $this->assertNull($client->fresh()->mesh_customer_id);
    }

    // ---- r2: archived holders, walk guards, audit values, transaction failure ----------

    public function test_the_list_names_an_archived_holder_as_archived_and_lists_its_stale_mapping(): void
    {
        $holder = Client::factory()->create(['name' => 'Archived Holder', 'mesh_customer_id' => self::B]);
        $holder->delete();
        $staleArchived = Client::factory()->create(['name' => 'Archived Stale', 'mesh_customer_id' => self::GONE]);
        $staleArchived->delete();

        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $byUuid = collect($out['customers'] ?? [])->keyBy('mesh_customer_uuid');
        $this->assertSame(['id' => $holder->id, 'name' => 'Archived Holder', 'archived' => true], $byUuid[self::B]['psa_client'] ?? null,
            'the customer an archived client holds is not shown as free: mesh_map_client would refuse it');
        $this->assertSame([['client_id' => $staleArchived->id, 'client_name' => 'Archived Stale', 'mesh_customer_id' => self::GONE, 'archived' => true, 'stale' => true]], $out['stale_mappings'] ?? null);
    }

    public function test_a_uuid_an_archived_client_holds_is_refused(): void
    {
        $holder = Client::factory()->create(['mesh_customer_id' => self::B]);
        $holder->delete();
        $client = Client::factory()->create(['mesh_customer_id' => null]);

        $out = $this->map($client, self::B);

        $this->assertStringContainsString('already mapped to another PSA client (id '.$holder->id.', archived)', $out['error'] ?? '');
        $this->assertNull($client->fresh()->mesh_customer_id);
        $this->assertSame(['rejected'], $this->audits()->pluck('result_status')->all());
    }

    public function test_a_page_whose_results_are_not_a_list_is_an_error(): void
    {
        $this->failure = 'malformed';
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertArrayNotHasKey('customers', $out);
        $this->assertStringContainsString('a page without a results list', $out['error'] ?? '');
    }

    public function test_a_walk_that_ends_short_of_meshs_count_is_an_error(): void
    {
        $this->failure = 'short';
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertArrayNotHasKey('customers', $out);
        $this->assertStringContainsString('ended after 3 rows but Mesh reported 8', $out['error'] ?? '');
    }

    public function test_a_page_without_an_integer_count_is_an_error_not_a_complete_list(): void
    {
        $this->failure = 'nocount';
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertArrayNotHasKey('customers', $out, 'one row with no count must not come back as the whole list');
        $this->assertStringContainsString('without an integer count', $out['error'] ?? '');
    }

    public function test_a_failed_list_read_says_nothing_was_changed(): void
    {
        $this->failure = 503;
        $out = $this->decoded($this->callMcp(['mesh_list_customers'], 'mesh_list_customers', []));

        $this->assertStringContainsString('nothing was changed', $out['error'] ?? '');
        $this->assertStringNotContainsString('nothing is known', $out['error']);
    }

    public function test_the_verbs_own_guard_refusals_audit_the_real_old_value_and_the_requested_uuid(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => self::A]);
        $executor = app(StaffMeshAdminToolExecutor::class);

        // An over-long reason on a mapped client: the client is loaded before this check.
        $long = $this->map($client, self::B, ['reason' => str_repeat('r', 501)]);
        $this->assertStringContainsString('500 characters or fewer', $long['error'] ?? '');
        // A missing reason and an unknown key (straight to the executor, past the MCP schema guard).
        $executor->execute('mesh_map_client', ['mesh_customer_uuid' => self::B, 'reason' => ' '], $client->id, '[Test]');
        $executor->execute('mesh_map_client', ['mesh_customer_uuid' => self::B, 'reason' => 'x', 'force' => true], $client->id, '[Test]');
        // The kill switch.
        Setting::setValue('technician_kill_switch', '1');
        $executor->execute('mesh_map_client', ['mesh_customer_uuid' => self::B, 'reason' => 'x'], $client->id, '[Test]');

        $audits = $this->audits();
        $this->assertSame(['rejected', 'rejected', 'rejected', 'blocked'], $audits->pluck('result_status')->all());
        foreach ($audits as $i => $audit) {
            $this->assertStringContainsString('Old mesh_customer_id: '.self::A.'; requested: '.self::B, $audit->summary, "audit row {$i}");
        }
        $this->assertSame(self::A, $client->fresh()->mesh_customer_id);
        $this->assertSame(0, $this->customerReads());
    }

    public function test_a_database_failure_inside_the_write_is_refused_through_the_audit_with_no_sql_text(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        // Forced: a SQLite trigger aborts any UPDATE of clients.mesh_customer_id,
        // so the targeted update inside the transaction throws a real
        // QueryException (its message carries the SQL and the trigger text).
        \Illuminate\Support\Facades\DB::unprepared("CREATE TRIGGER synthetic_mesh_write_fault BEFORE UPDATE OF mesh_customer_id ON clients BEGIN SELECT RAISE(ABORT, 'synthetic trigger fault'); END");

        $response = $this->callMcp(['mesh_map_client'], 'mesh_map_client', [
            'client_id' => $client->id, 'mesh_customer_uuid' => self::A, 'reason' => 'Client signed up for Mesh this week.',
        ]);

        $text = (string) $response->json('result.content.0.text');
        $this->assertStringContainsString('could not save the mapping', $text);
        foreach (['synthetic trigger fault', 'update', 'SQLSTATE', 'QueryException'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $text, "the caller sees no database text ({$leak})");
        }
        $this->assertNull($client->fresh()->mesh_customer_id);
        $audits = $this->audits();
        $this->assertSame(['error'], $audits->pluck('result_status')->all(), 'the failed attempt has its audit row');
        $this->assertStringContainsString('Old mesh_customer_id: none; requested: '.self::A, $audits[0]->summary);
        $this->assertStringNotContainsStringIgnoringCase('synthetic trigger fault', $audits[0]->summary);
        // R3 case 2 with nothing stored: the reply names what the row reads now.
        $this->assertStringContainsString('now reads Mesh customer id none, so the mapping was not saved', $text);
        $this->assertStringContainsString('reads now: none', $audits[0]->summary);
        $this->assertNoRollbackClaim($text, $audits[0]->summary);
    }

    private function assertNoRollbackClaim(string $reply, string $summary): void
    {
        foreach (['rolled back', 'Nothing was written'] as $claim) {
            $this->assertStringNotContainsStringIgnoringCase($claim, $reply, "reply: {$claim}");
            $this->assertStringNotContainsStringIgnoringCase($claim, $summary, "audit summary: {$claim}");
        }
    }

    /** Forced: a SQLite trigger aborts any UPDATE of clients.mesh_customer_id, so the write inside the transaction throws. */
    private function abortMeshWrites(): void
    {
        \Illuminate\Support\Facades\DB::unprepared("CREATE TRIGGER synthetic_mesh_write_fault BEFORE UPDATE OF mesh_customer_id ON clients BEGIN SELECT RAISE(ABORT, 'synthetic trigger fault'); END");
    }

    // ---- r3: archived clients, audit row client_id, the write-failure arm ------------

    public function test_an_archived_mapped_client_is_refused_and_every_refusal_audits_its_real_old_id(): void
    {
        $client = Client::factory()->create(['name' => 'Archived Mapped', 'mesh_customer_id' => self::A]);
        $client->delete();

        $long = $this->map($client, self::B, ['reason' => str_repeat('r', 501)]);
        $archived = $this->map($client, self::B);

        $this->assertStringContainsString('500 characters or fewer', $long['error'] ?? '');
        $this->assertStringContainsString("Client {$client->id} is archived; this verb does not map archived clients.", $archived['error'] ?? '');
        $audits = $this->audits();
        $this->assertSame(['rejected', 'rejected'], $audits->pluck('result_status')->all());
        foreach ($audits as $i => $audit) {
            $this->assertStringContainsString('Old mesh_customer_id: '.self::A.'; requested: '.self::B, $audit->summary, "audit row {$i}");
            $this->assertSame($client->id, $audit->client_id, "audit row {$i}");
        }
        $this->assertStringContainsString('is archived', $audits[1]->summary);
        $this->assertSame(self::A, Client::withTrashed()->find($client->id)->mesh_customer_id);
        $this->assertSame(0, $this->customerReads());
    }

    public function test_an_archived_unmapped_client_is_refused_and_nothing_is_written(): void
    {
        $client = Client::factory()->create(['name' => 'Archived Unmapped', 'mesh_customer_id' => null]);
        $client->delete();
        $before = $this->mappings();

        $out = $this->map($client, self::B);

        $this->assertStringContainsString("Client {$client->id} is archived; this verb does not map archived clients.", $out['error'] ?? '');
        $this->assertNull(Client::withTrashed()->find($client->id)->mesh_customer_id);
        $this->assertSame($before, $this->mappings());
        $audits = $this->audits();
        $this->assertSame(['rejected'], $audits->pluck('result_status')->all());
        $this->assertSame($client->id, $audits[0]->client_id);
        $this->assertStringContainsString('Old mesh_customer_id: none; requested: '.self::B, $audits[0]->summary);
        $this->assertSame(0, $this->customerReads(), 'refused before Mesh is read');
    }

    public function test_a_client_archived_while_the_call_runs_is_refused_inside_the_transaction_and_not_written(): void
    {
        $client = Client::factory()->create(['name' => 'Archived Midway', 'mesh_customer_id' => null]);
        // Forced: a listener on TransactionBeginning archives the client after
        // the verb's first load and before its lock read, standing in for staff
        // archiving the client while the call runs.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use ($client): void {
            \Illuminate\Support\Facades\DB::table('clients')->where('id', $client->id)->update(['deleted_at' => now()]);
        });

        $out = $this->map($client, self::A);

        $this->assertStringContainsString("Client {$client->id} is archived; this verb does not map archived clients.", $out['error'] ?? '');
        $this->assertNull(Client::withTrashed()->find($client->id)->mesh_customer_id);
        $this->assertSame(['rejected'], $this->audits()->pluck('result_status')->all());
    }

    public function test_a_client_id_with_no_client_leaves_one_audit_row_with_a_null_client_and_the_requested_id(): void
    {
        // The precondition this test rests on: the test database enforces the
        // foreign key from technician_action_logs.client_id to clients, so an
        // audit row naming a missing client cannot be inserted.
        $this->assertSame(1, (int) \Illuminate\Support\Facades\DB::select('PRAGMA foreign_keys')[0]->foreign_keys, 'sqlite enforces foreign keys here');
        $missing = (int) Client::withTrashed()->max('id') + 1000;

        $out = $this->decoded($this->callMcp(['mesh_map_client'], 'mesh_map_client', [
            'client_id' => $missing, 'mesh_customer_uuid' => self::A, 'reason' => 'Client signed up for Mesh this week.',
        ]));

        $this->assertStringContainsString('Client not found.', $out['error'] ?? '');
        $audits = $this->audits();
        $this->assertCount(1, $audits, 'the refusal has its audit row');
        $this->assertNull($audits[0]->client_id);
        $this->assertStringContainsString("client_id requested: {$missing}", $audits[0]->summary);
    }

    public function test_a_failed_write_after_which_the_row_holds_the_requested_uuid_says_the_save_may_have_completed(): void
    {
        $client = Client::factory()->create(['name' => 'Commit Unknown', 'mesh_customer_id' => null]);
        \Illuminate\Support\Facades\Cache::put('integration_entities_mesh', ['stale'], 600);
        // Forced: a listener on TransactionCommitted throws once the row holds
        // the requested uuid. The transaction's write is in place and the
        // exception leaves DB::transaction after it, standing in for a commit
        // that reports an error after the row was written.
        $thrown = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use ($client, &$thrown): void {
            if (! $thrown && \Illuminate\Support\Facades\DB::table('clients')->where('id', $client->id)->value('mesh_customer_id') === self::A) {
                $thrown = true;
                throw new \RuntimeException('synthetic commit fault');
            }
        });

        $out = $this->map($client, self::A);

        $this->assertTrue($thrown, 'the forced throw fired');
        $this->assertStringContainsString('Commit Unknown now reads Mesh customer '.self::A.', the uuid requested, so the save may have completed.', $out['error'] ?? '');
        $this->assertSame(self::A, $client->fresh()->mesh_customer_id);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('integration_entities_mesh'), 'the Mesh entity cache is cleared');
        $audits = $this->audits();
        $this->assertSame(['outcome_unknown'], $audits->pluck('result_status')->all());
        $this->assertStringContainsString('may have completed', $audits[0]->summary);
        $this->assertStringContainsString('reads now: '.self::A, $audits[0]->summary);
        $this->assertStringNotContainsString('synthetic commit fault', $out['error'].$audits[0]->summary);
        $this->assertNoRollbackClaim($out['error'], $audits[0]->summary);
    }

    public function test_a_failed_write_after_which_the_row_holds_another_uuid_says_not_saved_and_names_it(): void
    {
        $client = Client::factory()->create(['name' => 'Other Value', 'mesh_customer_id' => null]);
        \Illuminate\Support\Facades\Cache::put('integration_entities_mesh', ['kept'], 600);
        // Forced: the abort trigger makes the write throw; a listener on
        // TransactionRolledBack then stores another uuid, standing in for a
        // concurrent writer, so the re-read finds a value that is not the one requested.
        $this->abortMeshWrites();
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, function () use ($client): void {
            \Illuminate\Support\Facades\DB::unprepared('DROP TRIGGER IF EXISTS synthetic_mesh_write_fault');
            \Illuminate\Support\Facades\DB::table('clients')->where('id', $client->id)->update(['mesh_customer_id' => self::B]);
        });

        $out = $this->map($client, self::A);

        $this->assertStringContainsString('Other Value now reads Mesh customer id '.self::B.', so the mapping was not saved.', $out['error'] ?? '');
        $this->assertSame(self::B, $client->fresh()->mesh_customer_id);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has('integration_entities_mesh'), 'nothing of ours was saved, so the cache is left alone');
        $audits = $this->audits();
        $this->assertSame(['error'], $audits->pluck('result_status')->all());
        $this->assertStringContainsString('reads now: '.self::B, $audits[0]->summary);
        $this->assertNoRollbackClaim($out['error'], $audits[0]->summary);
    }

    public function test_a_failed_write_whose_re_read_fails_too_says_it_is_not_known_whether_it_was_saved(): void
    {
        $client = Client::factory()->create(['name' => 'Read Fails', 'mesh_customer_id' => null]);
        // Forced: the abort trigger makes the write throw; once the rollback has
        // happened, a beforeExecuting hook throws on the next read of the
        // client's mesh_customer_id, which is the verb's re-read. Once only, so
        // the audit insert after it still runs.
        $this->abortMeshWrites();
        $armed = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, function () use (&$armed): void {
            $armed = true;
        });
        \Illuminate\Support\Facades\DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with($sql, 'select "mesh_customer_id" from "clients"')) {
                $armed = false;
                throw new \RuntimeException('synthetic re-read fault');
            }
        });

        $out = $this->map($client, self::A);

        $this->assertFalse($armed, 'the forced re-read failure fired');
        $this->assertStringContainsString('could not be read again, so it is not known whether the mapping was saved', $out['error'] ?? '');
        $this->assertStringNotContainsString('not saved', $out['error']);
        $audits = $this->audits();
        $this->assertSame(['outcome_unknown'], $audits->pluck('result_status')->all());
        $this->assertStringContainsString('reads now: unknown', $audits[0]->summary);
        $this->assertStringNotContainsString('synthetic re-read fault', $out['error'].$audits[0]->summary);
        $this->assertNoRollbackClaim($out['error'], $audits[0]->summary);
    }

    public function test_the_write_failure_arm_makes_no_rollback_claim_in_its_code(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Mcp/MeshCustomerMapVerbs.php'));
        $this->assertStringNotContainsStringIgnoringCase('rolled back', $source);
    }

    public function test_a_write_that_misses_because_the_row_changed_audits_the_value_the_row_holds_now(): void
    {
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        // Forced: a SQLite trigger stands in for a concurrent writer. When the
        // targeted update reaches the row it sets another uuid itself and
        // drops the verb's write, so the update reports 0 rows and the row
        // now holds a value the lock read did not see.
        \Illuminate\Support\Facades\DB::unprepared("CREATE TRIGGER synthetic_mesh_race BEFORE UPDATE OF mesh_customer_id ON clients WHEN NEW.mesh_customer_id = '".self::A."' BEGIN UPDATE clients SET mesh_customer_id = '".self::B."' WHERE id = OLD.id; SELECT RAISE(IGNORE); END");

        $result = $this->map($client, self::A);

        $this->assertStringContainsString('mapping changed while this call ran', $result['error'] ?? '');
        $this->assertSame(self::B, $client->fresh()->mesh_customer_id);
        $audits = $this->audits();
        $this->assertSame(['rejected'], $audits->pluck('result_status')->all());
        $this->assertStringContainsString('Old mesh_customer_id: '.self::B.'; requested: '.self::A, $audits[0]->summary);
    }

    public function test_every_mesh_admin_verb_but_the_customer_list_requires_a_client_in_both_controller_places(): void
    {
        $names = StaffMeshAdminToolExecutor::toolNames();
        $this->assertContains('mesh_list_customers', $names);
        $this->assertGreaterThan(10, count($names), 'the walk sees the whole Mesh surface');

        $exempt = array_values(array_filter($names, fn (string $n): bool => ! StaffMeshAdminToolExecutor::requiresClient($n)));
        $this->assertSame(['mesh_list_customers'], $exempt);
        $this->assertSame(['mesh_list_customers'], array_values(array_filter($names, fn (string $n): bool => StaffMeshAdminToolExecutor::takesNoClient($n))));

        // Through the controller: tools/list publishes a required client_id, and tools/call
        // without one is refused before the verb runs, for every verb but the list.
        $grants = array_map(fn (string $n): string => \App\Support\McpToolModes::isStageable($n) ? $n.':staged' : $n, $names);
        $token = McpConfig::rotateStaffToken(allowedTools: $grants, label: 'opsbot');
        $listed = collect($this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools') ?? [])->keyBy('name');
        $checked = 0;
        foreach ($names as $name) {
            if (! $listed->has($name)) {
                continue; // a staged alias is published under its canonical name
            }
            $checked++;
            $required = $listed[$name]['inputSchema']['required'] ?? [];
            $call = (string) $this->withHeaders(['Authorization' => 'Bearer '.$token])
                ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => []]])
                ->json('result.content.0.text');
            if ($name === 'mesh_list_customers') {
                $this->assertNotContains('client_id', $required, $name);
                $this->assertStringNotContainsString('client_id is required', $call, $name);
            } else {
                $this->assertContains('client_id', $required, "{$name} publishes a required client_id");
                // A stageable verb is dispatched (and named in the refusal) under its staged name.
                $this->assertStringContainsString('client_id is required for mesh_', $call, "{$name} without a client is refused");
            }
        }
        $this->assertGreaterThan(5, $checked);
    }

    // ---- registration and grants ----------------------------------------------------

    public function test_both_verbs_are_registered_direct_and_granted_to_no_token_by_default(): void
    {
        $groups = McpToolRegistry::groups();
        $this->assertContains('mesh_list_customers', array_column($groups['mesh_read']['tools'], 'name'));
        $this->assertContains('mesh_map_client', array_column($groups['mesh_admin']['tools'], 'name'));
        foreach (['mesh_list_customers', 'mesh_map_client'] as $tool) {
            $this->assertTrue(StaffMeshAdminToolExecutor::handles($tool));
            $this->assertFalse(\App\Support\McpToolModes::isStageable($tool), "{$tool} is direct, not staged");
        }
        $map = collect(StaffMeshAdminToolExecutor::definitions())->firstWhere('name', 'mesh_map_client');
        $this->assertStringContainsString('There is no override', $map['description']);
        $this->assertStringContainsString('already has a Mesh mapping', $map['description']);
        $this->assertStringContainsString('mapped to another PSA client', $map['description']);
        $this->assertStringContainsString("not on Mesh's live customer list", $map['description']);
        $this->assertStringContainsString('staff work on the web page', $map['description']);
        $this->assertStringContainsString('One Mesh customer cannot be mapped to two PSA clients.', $map['description']);
        $this->assertStringNotContainsString('to two clients, is staff work', $map['description']);
        $this->assertStringNotContainsString('for every attempt', $map['description']);
        $this->assertStringContainsString('recorded in the MCP audit log only', $map['description']);

        $legacy = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken()])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools') ?? [];
        $this->assertNotContains('mesh_list_customers', array_column($legacy, 'name'));
        $this->assertNotContains('mesh_map_client', array_column($legacy, 'name'));
        $client = Client::factory()->create(['mesh_customer_id' => null]);
        $refused = $this->decoded($this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken()])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'mesh_map_client', 'arguments' => [
                'client_id' => $client->id, 'mesh_customer_uuid' => self::A, 'reason' => 'x',
            ]]]));
        $this->assertArrayHasKey('error', $refused);
        $this->assertNull($client->fresh()->mesh_customer_id);

        $granted = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: ['mesh_list_customers', 'mesh_map_client'])])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools') ?? [];
        $byName = collect($granted)->keyBy('name');
        // Present first: a schema assertion on a tool missing from tools/list would pass vacuously.
        $this->assertTrue($byName->has('mesh_list_customers'), 'mesh_list_customers is on the granted tools/list');
        $this->assertTrue($byName->has('mesh_map_client'), 'mesh_map_client is on the granted tools/list');
        $this->assertArrayHasKey('properties', $byName['mesh_list_customers']['inputSchema']);
        $this->assertArrayNotHasKey('client_id', $byName['mesh_list_customers']['inputSchema']['properties'] ?? []);
        $this->assertContains('client_id', $byName['mesh_map_client']['inputSchema']['required'] ?? []);
    }
}
