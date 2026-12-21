<?php

namespace Tests\Feature\Mcp;

use App\Enums\TechnicianRunState;
use App\Models\Client;
use App\Models\MeshAllowRule;
use App\Models\Setting;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mcp\StaffMeshAdminToolExecutor;
use App\Services\Mesh\MeshAllowRuleReaper;
use App\Services\Mesh\MeshWriteClient;
use App\Support\McpConfig;
use App\Support\McpToolModes;
use GuzzleHttp\Client as GuzzleClient;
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
 * The staged Mesh BLOCK-rule verbs: mesh_add_block_rule,
 * mesh_remove_block_rule and the read mesh_list_block_rules, and the
 * allow/block conflict check both verb families run.
 *
 * The real MeshWriteClient runs over an injected Guzzle client whose routing
 * handler plays one partner-wide rule list (rows shaped as MeshWriteClient
 * records them: the tenant only in the nested `customer.id`). It applies
 * creates and deletes to that list, so a later read sees them. The history
 * middleware records every request, so assertions read what went on the
 * wire. MeshWriteClient talks Guzzle directly; Http::fake([]) with
 * preventStrayRequests() and assertNothingSent() proves nothing else did.
 * All data is synthetic (example.test domains, made-up uuids).
 */
class MeshBlockRuleTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const OTHER_TENANT = '99999999-8888-7777-6666-555555555555';

    private const OWNER = 'keyowner@example.test';

    /** Round 3: the conflict refusal's reason, for a block being created (MeshBlockRuleVerbs::ruleConflict()'s $refuses). */
    private const BLOCK_REFUSES = 'This verb does not create a block rule while an allow rule for an overlapping sender (the same sender, a domain that covers it, or, when this sender is a domain, any address or subdomain it covers) is open in the PSA ledger for this client or its Mesh tenant, or is listed in Mesh for this customer, even if Mesh marks it inactive';

    /**
     * #8984: what clears the refusal, per arm. This client's own ALLOW record
     * refusing a block: mesh_remove_allow_rule closes it only when the record
     * has a rule id that Mesh still lists for the client's current tenant
     * (pinned by test_an_own_allow_record_a_removal_cannot_reach_stays_open_and_keeps_the_own_tail).
     */
    private const CLEAR_OWN = "; that record is on this client: mesh_remove_allow_rule closes it only if the record carries a Mesh rule id and Mesh still lists that rule for this client's current Mesh tenant; otherwise remove the allow rule from Mesh if it is still there, and have staff clear the PSA record by hand.";

    /**
     * The same arm in the other direction: this client's own BLOCK record
     * refusing an allow; mesh_remove_block_rule, on the same conditions
     * (pinned by test_an_own_block_record_a_removal_cannot_reach_stays_open_and_keeps_the_own_tail).
     */
    private const CLEAR_OWN_BLOCK = "; that record is on this client: mesh_remove_block_rule closes it only if the record carries a Mesh rule id and Mesh still lists that rule for this client's current Mesh tenant; otherwise remove the block rule from Mesh if it is still there, and have staff clear the PSA record by hand.";

    /** The allow lane's conflict reason, up to the arm's instruction. */
    private const ALLOW_REFUSES_END = 'even if Mesh marks it inactive';

    /** #8984: a ledger record on no PSA client. No removal staged for this client closes it. */
    private const CLEAR_NO_CLIENT = '; that record is on no PSA client, so no removal staged for this client closes it: remove the allow rule from Mesh if it is still there, and have staff clear the PSA record by hand.';

    /** #8984: a ledger record on another PSA client. No removal staged for this client closes it. */
    private const CLEAR_OTHER_CLIENT = '; that record is on another PSA client, so no removal staged for this client closes it: remove the allow rule from Mesh if it is still there, and have staff clear the PSA record by hand.';

    /** #8984: a row Mesh lists for this tenant: the list arm re-reads Mesh, so removing it there clears it. */
    private const CLEAR_LIST = '; remove that allow rule from Mesh first.';

    /** Round 3: the add description's refusal clause. */
    private const ADD_REFUSED_WHEN = 'Refused when an allow rule for an overlapping sender (the same sender, a domain that covers it, or, for a domain block, any address or subdomain it covers) is open in the PSA ledger for this client or its Mesh tenant, or is listed in Mesh for this customer, even if Mesh marks it inactive.';

    /** Round 3: the add description's check-scope clause. */
    private const ADD_CHECK_SCOPE = "Of Mesh's rules, only those Mesh lists for this customer are checked: the PSA reads every page of Mesh's rule list and drops each row not tied to this customer unchecked, and partner-wide and global rules are not checked, so an allow there is not caught.";

    /** The no-pins removal arm's decline, before the card-close sentence. */
    private const NO_PINS_DECLINED = "The approved proposal does not carry the values its card showed, so nothing was removed. Mesh's rule list was read; no DELETE was sent. Stage a new proposal. ";

    /** The sentence closeSpentCard() appends when it closes the card. */
    private const CARD_CLOSED = 'This card is closed, not returned to the approval queue, so approving it again cannot create a rule. Only this card is closed; any other proposal already staged for this sender stays as it is.';

    /** Round 3: the reaper's settled line for a block row. */
    private const REAPER_BLOCK_SETTLED = 'it is recorded active, and while it stays open the PSA refuses a new allow rule for an overlapping sender on its PSA client or on a PSA client mapped to its Mesh tenant, and a new block rule for the same sender on its PSA client (a row with no PSA client stops no new block rule)';

    /** #8987: what an open block row refuses, as every block line of the reaper's settle pass says it. */
    private const REAPER_BLOCK_OPEN = 'while it stays open the PSA refuses a new allow rule for an overlapping sender on its PSA client or on a PSA client mapped to its Mesh tenant, and a new block rule for the same sender on its PSA client (a row with no PSA client stops no new block rule)';

    /** #8987: per-sender block claims retired from the reaper because they are false for a row on no client or another client. */
    private const REAPER_RETIRED_PHRASES = ['keeps refusing new block rules for this sender', 'blocks new block rules for this sender', 'refuses new block and allow rules for this sender'];

    /** Round 3: phrasings retired because they were false on an emitting arm. */
    private const RETIRED_PHRASES = ['covers the same sender', 'are not read', 'refuses new block and allow rules for this sender', "Only this customer's rule list is read"];

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    /** @var array<string, array<string, mixed>> */
    private array $upstream = [];

    private int $nextId = 1;

    /** When set, the rule list read fails: an HTTP status, or 'no-results' (a 200 with no results list). */
    private int|string|null $listFailure = null;

    /** When set, a created row records this `ab` instead of the body's (a re-read that disagrees). */
    private ?bool $createdAb = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-01 12:00:00', 'UTC'));
        Http::fake([]);
        Http::preventStrayRequests();
        Setting::setEncrypted('mesh_api_key', 'k');

        $handler = function (RequestInterface $request) {
            $method = $request->getMethod();
            $path = ltrim($request->getUri()->getPath(), '/');
            $json = fn (int $status, mixed $body) => Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));

            if ($path === 'api/rule-allows-blocks/' && $method === 'GET') {
                if ($this->listFailure === 'no-results') {
                    return $json(200, ['count' => 0, 'next' => null]);
                }
                if (is_int($this->listFailure)) {
                    return $json($this->listFailure, ['detail' => 'synthetic failure']);
                }

                return $json(200, ['count' => count($this->upstream), 'next' => null, 'results' => array_values($this->upstream)]);
            }
            if ($path === 'api/rule-allows-blocks/' && $method === 'POST') {
                $body = json_decode((string) $request->getBody(), true);
                $id = sprintf('rule-%04d', $this->nextId++);
                $this->upstream[$id] = $this->row($id, (string) $body['sender'], [
                    'ab' => $this->createdAb ?? $body['ab'], 'comment' => $body['comment'], 'date_expiry' => $body['date_expiry'] ?? null,
                ]);

                return $json(201, ['detail' => 'Allow/Block Rules added', 'added_for' => [$body['customer_id']]]);
            }
            if (str_starts_with($path, 'api/rule-allows-blocks/')) {
                $id = trim(substr($path, strlen('api/rule-allows-blocks/')), '/');
                if ($method === 'DELETE') {
                    unset($this->upstream[$id]);

                    return $json(200, []);
                }
                if ($method === 'GET') {
                    return isset($this->upstream[$id]) ? $json(200, $this->upstream[$id]) : $json(404, ['detail' => 'Not found.']);
                }
            }

            return $json(599, ['unrouted' => $method.' '.$path]);
        };
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($this->history));
        $this->app->instance(MeshWriteClient::class, new MeshWriteClient(['api_key' => 'k'], new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://mesh.invalid/'])));

        // A stable attribution label: the newest observed upstream_created_by.
        MeshAllowRule::create([
            'mesh_customer_id' => self::OTHER_TENANT, 'sender' => 'old@seed.example.test', 'comment' => 'PSA allow SEED',
            'state' => MeshAllowRule::STATE_REMOVED, 'upstream_created_by' => self::OWNER, 'expires_at' => null,
        ]);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function row(string $id, string $sender, array $overrides = []): array
    {
        return array_merge([
            'id' => $id, 'sender' => $sender, 'comment' => 'Set up by hand', 'ab' => true, 'active' => true,
            'organization_level' => true, 'customer_id' => null,
            'customer' => ['id' => self::TENANT, 'name' => 'Tenant'], 'created_by' => self::OWNER,
        ], $overrides);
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

    /** @return array{client: Client, ticket: Ticket, actor: User} */
    private function fixture(): array
    {
        $client = Client::factory()->create(['name' => 'Acme', 'mesh_customer_id' => self::TENANT]);
        $ticket = Ticket::factory()->for($client)->create(['subject' => 'Repeat junk sender']);
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);

        return compact('client', 'ticket', 'actor');
    }

    /** @return array<string, mixed> */
    private function stageBlock(array $f, array $overrides = []): array
    {
        return $this->decoded($this->callMcp(['mesh_add_block_rule:staged'], 'mesh_add_block_rule', array_merge([
            'client_id' => $f['client']->id, 'ticket_id' => $f['ticket']->id,
            'sender' => 'promo@junk.example.test', 'reason' => 'Repeat unwanted sender reported three times.',
        ], $overrides)));
    }

    /** @return array<string, mixed> */
    private function stageAllow(array $f, array $overrides = []): array
    {
        return $this->decoded($this->callMcp(['mesh_add_allow_rule:staged'], 'mesh_add_allow_rule', array_merge([
            'client_id' => $f['client']->id, 'ticket_id' => $f['ticket']->id,
            'sender' => 'billing@vendor.example.test', 'confirm_domain' => 'vendor.example.test',
            'reason' => 'Vendor invoices are being quarantined.',
        ], $overrides)));
    }

    private function approve(array $f, int $runId): TestResponse
    {
        return $this->actingAs($f['actor'])->post(route('cockpit.approve', TechnicianRun::findOrFail($runId)));
    }

    /** @return list<RequestInterface> */
    private function sent(string $method): array
    {
        return array_values(array_map(fn (array $h) => $h['request'], array_filter($this->history, fn (array $h): bool => $h['request']->getMethod() === $method)));
    }

    private function blockRecord(Client $client, string $ruleId, array $overrides = []): MeshAllowRule
    {
        return MeshAllowRule::create(array_merge([
            'client_id' => $client->id, 'kind' => MeshAllowRule::KIND_BLOCK, 'mesh_customer_id' => self::TENANT,
            'sender' => 'promo@junk.example.test', 'comment' => 'PSA block ABCDEFGHIJ', 'mesh_rule_id' => $ruleId,
            'expires_at' => null, 'state' => MeshAllowRule::STATE_ACTIVE, 'scope_proved' => true,
        ], $overrides));
    }

    // ---- the client: the block value goes out only from createBlockRule() ------

    public function test_the_block_create_sends_the_block_value_customer_scoped_and_never_partner_wide(): void
    {
        app(MeshWriteClient::class)->createBlockRule(self::TENANT, 'promo@junk.example.test', 'PSA block TOKEN00001', null);

        $posts = $this->sent('POST');
        $this->assertCount(1, $posts);
        $this->assertSame('/api/rule-allows-blocks/', $posts[0]->getUri()->getPath());
        $body = json_decode((string) $posts[0]->getBody(), true);
        $this->assertFalse($body['ab'], 'a block create sends the block value');
        $this->assertSame(MeshWriteClient::BLOCK_RULE, $body['ab']);
        $this->assertSame(self::TENANT, $body['customer_id']);
        $this->assertFalse($body['organization_level']);
        $this->assertArrayNotHasKey('customers', $body, 'customers[] is the partner-wide form');
        $this->assertArrayNotHasKey('edge', $body);
        $this->assertArrayNotHasKey('date_expiry', $body, 'a permanent block omits the display expiry');
        foreach ($this->history as $h) {
            $this->assertStringNotContainsString('global', (string) $h['request']->getUri(), 'the global rules route is never bound');
        }
    }

    public function test_the_allow_create_keeps_its_pin_and_never_sends_the_block_value(): void
    {
        app(MeshWriteClient::class)->createAllowRule(self::TENANT, 'billing@vendor.example.test', 'PSA allow TOKEN00001', null);

        $body = json_decode((string) $this->sent('POST')[0]->getBody(), true);
        $this->assertTrue($body['ab'], 'an allow create sends the allow value');
        $this->assertSame(MeshWriteClient::ALLOW_RULE, $body['ab']);
        $this->assertNotSame(MeshWriteClient::ALLOW_RULE, MeshWriteClient::BLOCK_RULE, 'premise: the two values differ');
    }

    // ---- staged only, grants, closed argument set -------------------------------

    public function test_the_verbs_are_staged_only_and_no_token_holds_them_by_default(): void
    {
        foreach (['mesh_add_block_rule', 'mesh_remove_block_rule'] as $tool) {
            $this->assertTrue(McpToolModes::isHeldOnly($tool), "{$tool} has no immediate lane");
            $this->assertTrue(StaffMeshAdminToolExecutor::handles($tool));
        }
        $this->assertSame('mesh_add_block_rule', StaffMeshAdminToolExecutor::stagedToDirectMap()['mesh_stage_add_block_rule']);
        $this->assertSame('mesh_remove_block_rule', StaffMeshAdminToolExecutor::stagedToDirectMap()['mesh_stage_remove_block_rule']);

        $f = $this->fixture();
        $refused = app(StaffMeshAdminToolExecutor::class)->execute('mesh_add_block_rule', [
            'sender' => 'promo@junk.example.test', 'reason' => 'x', 'ticket_id' => $f['ticket']->id,
        ], $f['client']->id, '[Test]');
        $this->assertStringContainsString('staged-only', (string) $refused['error']);
        $this->assertStringContainsString('mesh_add_block_rule:staged', (string) $refused['error']);

        $legacy = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken()])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools') ?? [];
        $names = array_column($legacy, 'name');
        foreach (['mesh_add_block_rule', 'mesh_remove_block_rule', 'mesh_list_block_rules'] as $tool) {
            $this->assertNotContains($tool, $names, "a legacy full-surface token must not gain {$tool}");
        }
        $this->assertSame([], $this->sent('POST'));
    }

    public function test_the_argument_set_is_closed_and_widening_keys_are_refused_by_name(): void
    {
        $f = $this->fixture();
        foreach (['ab' => false, 'customers' => [self::TENANT], 'customer_id' => self::TENANT, 'edge' => true, 'global' => true, 'surprise' => 1] as $key => $value) {
            $out = $this->stageBlock($f, [$key => $value]);
            $this->assertStringContainsString("{$key} (", (string) ($out['error'] ?? ''), "{$key} must be refused");
        }
        $this->assertSame(0, TechnicianRun::count());
        $this->assertSame([], $this->sent('POST'));
    }

    public function test_a_whole_domain_block_needs_confirm_domain(): void
    {
        $f = $this->fixture();

        $missing = $this->stageBlock($f, ['sender' => 'junk.example.test']);
        $this->assertStringContainsString('A whole-domain block needs confirm_domain', (string) $missing['error']);
        $wrong = $this->stageBlock($f, ['sender' => 'junk.example.test', 'confirm_domain' => 'junk.example.net']);
        $this->assertStringContainsString('A whole-domain block needs confirm_domain', (string) $wrong['error']);
        $this->assertSame(0, TechnicianRun::count());

        $ok = $this->stageBlock($f, ['sender' => 'junk.example.test', 'confirm_domain' => 'JUNK.example.test']);
        $this->assertArrayHasKey('run_id', $ok, json_encode($ok));
        $this->assertSame('domain', $ok['scope']);
    }

    // ---- the approval card --------------------------------------------------------

    public function test_the_card_says_in_plain_words_what_approving_does_and_until_when(): void
    {
        $f = $this->fixture();
        $address = $this->stageBlock($f, ['expires_at' => '2026-11-01T17:00:00Z']);
        $domain = $this->stageBlock($f, ['sender' => 'junk.example.net', 'confirm_domain' => 'junk.example.net']);

        $addressCard = (string) TechnicianRun::findOrFail($address['run_id'])->proposed_content;
        $this->assertStringContainsString("Approving BLOCKS mail from the single address 'promo@junk.example.test' to Acme in Mesh Email Security, until the PSA removes the rule on Sun, Nov 1, 2026 5:00 PM UTC.", $addressCard);

        $domainCard = (string) TechnicianRun::findOrFail($domain['run_id'])->proposed_content;
        $this->assertStringContainsString("Approving BLOCKS mail from EVERY address at 'junk.example.net' (and at its subdomains) to Acme in Mesh Email Security, PERMANENTLY", $domainCard);

        foreach ([$addressCard, $domainCard] as $card) {
            // Read in Mesh's documentation (Creating a Block Rule; Email Statuses).
            $this->assertStringContainsString('a block rule deletes matching mail', $card);
            $this->assertStringNotContainsStringIgnoringCase('quarantine', $card);
            $this->assertStringNotContainsStringIgnoringCase('reject', $card);
            $this->assertStringNotContainsStringIgnoringCase('weakens', $card);
            // The customer read gives no domain list, so the card warns instead.
            $this->assertStringContainsString("WARNING: the PSA cannot read this client's own mail domains from Mesh", $card);
        }
        $this->assertSame([], $this->sent('POST'));
    }

    // ---- approval: create, record, pins, replay ----------------------------------

    public function test_an_approved_block_creates_one_customer_scoped_block_rule_and_a_block_ledger_row(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f, ['expires_at' => '2026-11-01']);

        $this->approve($f, $staged['run_id'])->assertSessionHas('success');

        $posts = $this->sent('POST');
        $this->assertCount(1, $posts);
        $body = json_decode((string) $posts[0]->getBody(), true);
        $this->assertFalse($body['ab']);
        $this->assertSame(self::TENANT, $body['customer_id']);
        $this->assertArrayNotHasKey('customers', $body);

        $record = MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->sole();
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->state);
        $this->assertSame('promo@junk.example.test', $record->sender);
        $this->assertTrue((bool) $record->scope_proved);
        $this->assertNotNull($record->mesh_rule_id);
        $this->assertSame('2026-11-01', $record->expires_at->toDateString());
        $this->assertSame(TechnicianRunState::Done, TechnicianRun::findOrFail($staged['run_id'])->state);
    }

    public function test_a_change_after_staging_declines_with_nothing_created(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);

        // The client's Mesh mapping is re-pointed after the card was read.
        $f['client']->forceFill(['mesh_customer_id' => self::OTHER_TENANT])->save();
        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $this->assertSame([], $this->sent('POST'), 'nothing was created');
        $this->assertSame(0, MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->count());
        $this->assertStringContainsString('has changed since it was staged (mesh_customer_id', (string) session('error'));
        $this->assertSame(TechnicianRunState::Done, TechnicianRun::findOrFail($staged['run_id'])->state, 'the card is closed, not re-approvable');
    }

    public function test_a_changed_attribution_line_on_the_card_also_declines(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);

        MeshAllowRule::create([
            'mesh_customer_id' => self::OTHER_TENANT, 'sender' => 'new@seed.example.test', 'comment' => 'PSA allow SEED2',
            'state' => MeshAllowRule::STATE_REMOVED, 'upstream_created_by' => 'someone-else@example.test', 'expires_at' => null,
        ]);
        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $this->assertSame([], $this->sent('POST'));
        $this->assertStringContainsString('attribution', (string) session('error'));
    }

    public function test_one_rule_per_approval_however_often_it_is_replayed(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->approve($f, $staged['run_id'])->assertSessionHas('success');
        $this->assertCount(1, $this->sent('POST'));

        // Replay: the run is put back in the queue (an undo, a stale claim),
        // and the ledger row the first approval wrote is gone (cleared by
        // hand), so no other brake would see it.
        MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->delete();
        $this->upstream = [];
        foreach (range(1, 3) as $_) {
            TechnicianRun::whereKey($staged['run_id'])->update(['state' => TechnicianRunState::AwaitingApproval->value, 'claimed_at' => null]);
            $this->approve($f, $staged['run_id']);
        }

        $this->assertCount(1, $this->sent('POST'), 'the card sent its create once');
        $this->assertStringContainsString('already sent its create', (string) session('error'));
    }

    // ---- conflict, both ways, at staging and at approval ------------------------

    public function test_a_block_is_refused_at_staging_when_the_address_or_its_domain_is_allowed(): void
    {
        $f = $this->fixture();
        // Live tenant list: an allow for the domain.
        $this->upstream['rule-allow-dom'] = $this->row('rule-allow-dom', 'junk.example.test');
        $out = $this->stageBlock($f);
        $this->assertStringContainsString("Mesh already holds an allow rule 'rule-allow-dom' for 'junk.example.test'", (string) $out['error']);

        // PSA ledger: an allow for the address itself.
        $this->upstream = [];
        MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow X', 'mesh_rule_id' => 'rule-a1', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $out = $this->stageBlock($f);
        $this->assertMatchesRegularExpression("/PSA record #\\d+ records an allow rule for 'promo@junk.example.test'.*Mesh rule 'rule-a1'/", (string) $out['error']);
        $this->assertSame(0, TechnicianRun::count());
    }

    public function test_an_allow_is_refused_at_staging_when_the_sender_or_its_domain_is_blocked(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-blk'] = $this->row('rule-blk', 'vendor.example.test', ['ab' => false]);
        $out = $this->stageAllow($f);
        $this->assertStringContainsString("Mesh already holds a block rule 'rule-blk' for 'vendor.example.test'", (string) $out['error']);

        $this->upstream = [];
        $record = $this->blockRecord($f['client'], 'rule-b1', ['sender' => 'billing@vendor.example.test']);
        $out = $this->stageAllow($f);
        $this->assertStringContainsString("PSA record #{$record->id} records a block rule for 'billing@vendor.example.test'", (string) $out['error']);
        $this->assertSame(0, TechnicianRun::count());
    }

    public function test_a_block_is_refused_at_approval_when_an_allow_appeared_after_staging(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->upstream['rule-allow-late'] = $this->row('rule-allow-late', 'promo@junk.example.test');

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $this->assertSame([], $this->sent('POST'));
        $this->assertStringContainsString("allow rule 'rule-allow-late'", (string) session('error'));
    }

    public function test_an_allow_is_refused_at_approval_when_a_block_appeared_after_staging(): void
    {
        $f = $this->fixture();
        $staged = $this->stageAllow($f);
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));
        $record = $this->blockRecord($f['client'], 'rule-b2', ['sender' => 'vendor.example.test']);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $this->assertSame([], $this->sent('POST'));
        $this->assertStringContainsString("PSA record #{$record->id} records a block rule for 'vendor.example.test'", (string) session('error'));
    }

    public function test_a_listed_rule_of_unstated_kind_refuses_the_block_rather_than_passing_it(): void
    {
        $f = $this->fixture();
        $this->upstream['bad'] = $this->row('bad', 'promo@junk.example.test', ['ab' => null]);
        $out = $this->stageBlock($f);
        $this->assertStringContainsString('does not state whether it is an allow or a block rule', (string) $out['error']);
    }

    // ---- removal: kind-scoped both ways ------------------------------------------

    /** @return array<string, mixed> */
    private function stageRemoval(array $f, string $tool, string $ruleId, string $sender): array
    {
        return $this->decoded($this->callMcp(["{$tool}:staged"], $tool, [
            'client_id' => $f['client']->id, 'ticket_id' => $f['ticket']->id,
            'rule_id' => $ruleId, 'confirm_sender' => $sender, 'reason' => 'Undo of an earlier change.',
        ]));
    }

    public function test_the_block_removal_deletes_a_psa_block_row_of_this_client_and_closes_it(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-b9'] = $this->row('rule-b9', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-b9');

        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-b9', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));
        $card = (string) TechnicianRun::findOrFail($staged['run_id'])->proposed_content;
        // Round 2 (diff:6): the card says what is removed, never that the
        // sender is unblocked; see test_the_removal_card_and_description_promise_no_outcome.
        $this->assertStringContainsString("Approving removes this one rule, which blocks mail from the single address 'promo@junk.example.test' to Acme.", $card);

        $this->approve($f, $staged['run_id'])->assertSessionHas('success');

        $deletes = $this->sent('DELETE');
        $this->assertCount(1, $deletes);
        $this->assertSame('/api/rule-allows-blocks/rule-b9/', $deletes[0]->getUri()->getPath());
        $this->assertSame(MeshAllowRule::STATE_REMOVED, $record->fresh()->state);
        $this->assertNotNull($record->fresh()->removed_at);
    }

    public function test_the_block_removal_cannot_remove_an_allow(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-a9'] = $this->row('rule-a9', 'billing@vendor.example.test');
        MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'billing@vendor.example.test',
            'comment' => 'PSA allow X', 'mesh_rule_id' => 'rule-a9', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);

        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-a9', 'billing@vendor.example.test');

        $this->assertStringContainsString('is not a block rule the PSA created for Acme', (string) $out['error']);
        $this->assertSame([], $this->sent('DELETE'));
        $this->assertSame(0, TechnicianRun::count());
    }

    public function test_the_block_removal_cannot_remove_another_clients_block_row(): void
    {
        $f = $this->fixture();
        // Another client's block row, stored against THIS tenant (a remap:
        // the tenant moved from that client to this one).
        $other = Client::factory()->create(['name' => 'Other', 'mesh_customer_id' => null]);
        $this->upstream['rule-b8'] = $this->row('rule-b8', 'promo@junk.example.test', ['ab' => false]);
        $this->blockRecord($other, 'rule-b8');

        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-b8', 'promo@junk.example.test');

        $this->assertStringContainsString('is not a block rule the PSA created for Acme', (string) $out['error']);
        $this->assertSame([], $this->sent('DELETE'));
    }

    public function test_the_allow_removal_cannot_remove_a_block(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-b7'] = $this->row('rule-b7', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-b7');

        $out = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-b7', 'promo@junk.example.test');

        $this->assertStringContainsString('is a BLOCK rule, not an allow rule', (string) $out['error']);
        $this->assertSame([], $this->sent('DELETE'));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state);
    }

    public function test_the_allow_removal_never_closes_a_block_row_even_when_mesh_calls_the_rule_an_allow(): void
    {
        $f = $this->fixture();
        // Mesh holds the id as an allow, but the PSA's row for that id is a
        // BLOCK row. The allow verb may remove the (allow) rule it sees, but
        // it must not treat the block row as its own and close it.
        $this->upstream['rule-x1'] = $this->row('rule-x1', 'promo@junk.example.test');
        $record = $this->blockRecord($f['client'], 'rule-x1');

        $staged = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-x1', 'promo@junk.example.test');
        $card = (string) TechnicianRun::findOrFail($staged['run_id'])->proposed_content;
        $this->assertStringContainsString('This rule is FOREIGN', $card, 'the block row is not the allow verb\'s record');
        $this->approve($f, $staged['run_id']);

        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'the block row is untouched');
    }

    // ---- the read ------------------------------------------------------------------

    public function test_block_rules_are_readable_and_every_row_is_labelled_block(): void
    {
        $f = $this->fixture();
        $this->upstream = [
            'rule-a' => $this->row('rule-a', 'billing@vendor.example.test'),
            'rule-b' => $this->row('rule-b', 'promo@junk.example.test', ['ab' => false, 'comment' => 'PSA block ABCDEFGHIJ']),
            'rule-c' => $this->row('rule-c', 'junk.example.net', ['ab' => false]),
            'rule-o' => $this->row('rule-o', 'x@other.example.test', ['ab' => false, 'customer' => ['id' => self::OTHER_TENANT]]),
        ];
        $record = $this->blockRecord($f['client'], 'rule-b');

        $out = $this->decoded($this->callMcp(['mesh_list_block_rules'], 'mesh_list_block_rules', ['client_id' => $f['client']->id]));

        $rules = collect($out['rules'])->keyBy('rule_id');
        $this->assertSame(['rule-b', 'rule-c'], $rules->keys()->all());
        foreach ($rules as $rule) {
            $this->assertSame('block', $rule['action']);
        }
        $this->assertTrue($rules['rule-b']['psa_created']);
        $this->assertSame($record->id, $rules['rule-b']['psa_record_id']);
        $this->assertTrue($rules['rule-b']['removable_with_mesh_remove_block_rule']);
        $this->assertFalse($rules['rule-c']['psa_created']);
        $this->assertSame('domain', $rules['rule-c']['scope']);

        // The allow read is unchanged: it lists no block row, only counts them.
        $allow = $this->decoded($this->callMcp(['mesh_list_allow_rules'], 'mesh_list_allow_rules', ['client_id' => $f['client']->id]));
        $this->assertSame(['rule-a'], array_column($allow['rules'], 'rule_id'));
        $this->assertSame(['allow'], array_values(array_unique(array_column($allow['rules'], 'action'))));
        $this->assertSame(2, $allow['block_rules_not_listed']);
        foreach ($this->history as $h) {
            $this->assertSame('GET', $h['request']->getMethod());
        }
    }

    public function test_the_allow_read_never_joins_a_block_row_as_an_allow_record(): void
    {
        $f = $this->fixture();
        // An allow rule in Mesh whose id a PSA BLOCK row also carries.
        $this->upstream['rule-z'] = $this->row('rule-z', 'promo@junk.example.test');
        $this->blockRecord($f['client'], 'rule-z');

        $allow = $this->decoded($this->callMcp(['mesh_list_allow_rules'], 'mesh_list_allow_rules', ['client_id' => $f['client']->id]));

        $rule = collect($allow['rules'])->firstWhere('rule_id', 'rule-z');
        $this->assertFalse($rule['psa_created'], 'a block row is never shown as the PSA record of an allow rule');
        $this->assertNull($rule['psa_record_id']);
    }

    // ---- expiry and the reaper --------------------------------------------------

    public function test_the_expiry_grammar_is_the_allow_verbs(): void
    {
        $f = $this->fixture();
        $this->assertStringContainsString('expires_at was empty', (string) $this->stageBlock($f, ['expires_at' => null])['error']);
        $this->assertStringContainsString('is not a date this system can read', (string) $this->stageBlock($f, ['expires_at' => 'soon'])['error']);
        $past = (string) $this->stageBlock($f, ['expires_at' => '2026-01-01'])['error'];
        $this->assertStringContainsString('which is in the past; a block rule cannot be created already expired', $past);
        $this->assertSame(0, TechnicianRun::count());

        $never = $this->stageBlock($f, ['expires_at' => 'never']);
        $this->assertSame('never', $never['expires_at']);
        $this->assertStringContainsString('PERMANENT', $never['message']);
    }

    public function test_the_reaper_removes_an_expired_block_row_and_says_so_truthfully(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-r1'] = $this->row('rule-r1', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-r1', ['expires_at' => now()->subHour()]);

        $this->artisan('mesh:reap-allow-rules')
            ->expectsOutput('Examined 1 expired allow or block rule(s) (1 of them block rules): 1 reaped, 0 unresolved, 0 failed.')
            ->assertExitCode(0);

        $this->assertSame(MeshAllowRule::STATE_REAPED, $record->fresh()->state);
        $this->assertSame('/api/rule-allows-blocks/rule-r1/', $this->sent('DELETE')[0]->getUri()->getPath());
    }

    public function test_the_reaper_wording_for_an_unsettled_block_row_names_block_rules_and_the_block_verb(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-r2'] = $this->row('rule-r2', 'promo@junk.example.test', ['ab' => false, 'comment' => 'PSA block ABCDEFGHIJ']);
        $record = $this->blockRecord($f['client'], 'rule-r2', ['state' => MeshAllowRule::STATE_UNRESOLVED, 'mesh_rule_id' => null, 'scope_proved' => false]);

        app(MeshAllowRuleReaper::class)->reap();

        $note = (string) $record->fresh()->last_error;
        // #8987: the per-sender claim is scoped as the checks scope it.
        $this->assertStringContainsString(self::REAPER_BLOCK_OPEN, $note);
        $this->assertStringNotContainsString('keeps refusing new block rules for this sender', $note);
        $this->assertStringContainsString('mesh_remove_block_rule', $note);
        // #8987: the note now names the allow rule an open block row refuses;
        // the allow lane's own wording and verbs stay out of it.
        $this->assertStringNotContainsString('new allow rules for this sender', $note);
        $this->assertStringNotContainsString('mesh_remove_allow_rule', $note);
        $this->assertStringNotContainsString('mesh_edit_allow_rule', $note);
        $this->assertStringNotContainsStringIgnoringCase('weakens', $note);
    }

    public function test_a_row_written_without_a_kind_is_an_allow_row(): void
    {
        $f = $this->fixture();
        $row = MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'a@b.example.test',
            'comment' => 'PSA allow Q', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $this->assertSame(MeshAllowRule::KIND_ALLOW, $row->fresh()->kind);
        $this->assertFalse($row->fresh()->isBlock());
    }

    // ---- round 2: what each refusal says was sent (G-14) ----------------------

    /** @return list<array{level: string, message: string}> */
    private function captureLogs(): \ArrayObject
    {
        $records = new \ArrayObject;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function (\Illuminate\Log\Events\MessageLogged $e) use ($records): void {
            $records[] = ['level' => $e->level, 'message' => $e->message];
        });

        return $records;
    }

    private function requestsSince(int $mark): array
    {
        return array_map(fn (array $h): string => $h['request']->getMethod(), array_slice($this->history, $mark));
    }

    public function test_an_approval_refused_on_the_ledger_arm_says_no_upstream_call_and_makes_none(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow L1', 'mesh_rule_id' => 'rule-l1', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $mark = count($this->history);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $error = (string) session('error');
        $this->assertStringContainsString("records an allow rule for 'promo@junk.example.test' on this client", $error);
        $this->assertStringEndsWith(' No upstream call was made.', $error);
        $this->assertSame([], $this->requestsSince($mark), 'the ledger arm is reached before any Mesh call');
    }

    /** @return array<string, array{string}> */
    public static function listArms(): array
    {
        return ['a listed allow rule' => ['allow'], 'a listed rule of unstated kind' => ['unstated']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listArms')]
    public function test_an_approval_refused_on_a_list_arm_says_the_list_was_read_and_no_create_was_sent(string $arm): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->upstream['rule-late'] = $this->row('rule-late', 'promo@junk.example.test', $arm === 'unstated' ? ['ab' => null] : []);
        $mark = count($this->history);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $error = (string) session('error');
        $this->assertStringContainsString($arm === 'unstated' ? 'does not state whether it is an allow or a block rule' : "Mesh already holds an allow rule 'rule-late'", $error);
        $this->assertStringEndsWith(" Mesh's rule list was read; no create was sent.", $error);
        $this->assertStringNotContainsString('No upstream call was made', $error);
        $this->assertStringNotContainsString('never apply to the same sender', $error);
        $this->assertContains('GET', $this->requestsSince($mark), 'premise: the list read was sent at approval');
        $this->assertNotContains('POST', $this->requestsSince($mark));
    }

    /** @return array<string, array{int|string}> */
    public static function listFailures(): array
    {
        return ['HTTP 503' => [503], 'HTTP 401' => [401], 'a 200 with no results list' => ['no-results']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listFailures')]
    public function test_a_failed_list_read_refuses_the_block_at_staging_with_nothing_staged(int|string $failure): void
    {
        $f = $this->fixture();
        $this->listFailure = $failure;

        $out = $this->stageBlock($f);

        $this->assertStringContainsString("Refused: this client's Mesh rules could not be read, so the check for an allow rule on 'promo@junk.example.test' was not made: ", (string) ($out['error'] ?? ''), json_encode($out));
        $this->assertStringEndsWith(' No proposal was staged.', (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(0, TechnicianRun::count());
        $this->assertSame([], $this->sent('POST'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listFailures')]
    public function test_a_failed_list_read_refuses_the_block_at_approval_with_no_create(int|string $failure): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->listFailure = $failure;
        $mark = count($this->history);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $error = (string) session('error');
        $this->assertStringStartsWith("Refused: this client's Mesh rules could not be read, so the check for an allow rule on 'promo@junk.example.test' was not made: ", $error);
        $this->assertStringEndsWith(' No create was sent.', $error);
        $this->assertStringNotContainsString('No upstream call was made', $error);
        $this->assertContains('GET', $this->requestsSince($mark), 'premise: the list read was attempted at approval');
        $this->assertSame([], $this->sent('POST'), 'zero creates');
        $this->assertSame(0, MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->count());
        $this->assertSame(TechnicianRunState::AwaitingApproval, TechnicianRun::findOrFail($staged['run_id'])->state, 'refused, not spent');
    }

    // ---- round 2: the reaper's settled line, the owner, the removal card, the log

    public function test_the_reaper_settled_line_for_a_block_row_says_it_still_refuses_and_the_next_block_is_refused(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-s1'] = $this->row('rule-s1', 'promo@junk.example.test', ['ab' => false, 'comment' => 'PSA block SETTLEDXXX']);
        $record = $this->blockRecord($f['client'], 'rule-s1', [
            'state' => MeshAllowRule::STATE_UNRESOLVED, 'mesh_rule_id' => null, 'scope_proved' => true, 'comment' => 'PSA block SETTLEDXXX',
        ]);
        $logs = $this->captureLogs();

        app(MeshAllowRuleReaper::class)->reap();

        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'premise: the row settled to active');
        $settled = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], "mesh_allow_rules#{$record->id}") && str_contains($r['message'], 'now identified')));
        $this->assertCount(1, $settled);
        $this->assertSame('info', $settled[0]['level']);
        $this->assertStringContainsString(self::REAPER_BLOCK_SETTLED.'.', $settled[0]['message']);
        $this->assertSame("[MeshAllowRuleReaper] mesh_allow_rules#{$record->id} is permanent and now identified; ".self::REAPER_BLOCK_SETTLED.". Upstream rule id is 'rule-s1', and this rule's scope was confirmed by its create response, so the PERMANENT rule is now recorded active. It has no expiry, so the expiry job never removes it; it stays until someone removes it: an approved mesh_remove_block_rule reaches this record only when it is staged for the PSA client the record is on and Mesh lists rule 'rule-s1' on that client's current Mesh tenant; otherwise the record has to be cleared by hand.", $settled[0]['message'], 'the settled PERMANENT block line, whole');
        $this->assertStringNotContainsString('no longer blocks', $settled[0]['message']);
        $this->assertStringNotContainsString('refuses new block and allow rules for this sender', $settled[0]['message']);

        // What the line now says, measured: the next block and an allow for
        // the same sender are both refused while the row is active.
        $this->assertStringContainsString("already recorded for this client as PSA record #{$record->id} (state 'active'", (string) $this->stageBlock($f)['error']);
        $this->assertStringContainsString("PSA record #{$record->id} records a block rule", (string) $this->stageAllow($f, ['sender' => 'promo@junk.example.test', 'confirm_domain' => 'junk.example.test'])['error']);
    }

    public function test_a_ledger_conflict_on_another_client_sharing_the_tenant_names_that_client_not_this_one(): void
    {
        $f = $this->fixture();
        $other = Client::factory()->create(['name' => 'Other', 'mesh_customer_id' => null]);
        $record = MeshAllowRule::create([
            'client_id' => $other->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow OT', 'mesh_rule_id' => 'rule-ot', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);

        $out = $this->stageBlock($f);

        $error = (string) ($out['error'] ?? json_encode($out));
        $this->assertStringContainsString("PSA record #{$record->id} records an allow rule for 'promo@junk.example.test' stored against this client's Mesh tenant, on another PSA client (#{$other->id})", $error);
        $this->assertStringNotContainsString('on this client', $error);
        $this->assertSame(0, TechnicianRun::count());

        // The same arm at approval, after a clean staging.
        $record->forceFill(['state' => MeshAllowRule::STATE_REMOVED])->save();
        $staged = $this->stageBlock($f);
        $record->forceFill(['state' => MeshAllowRule::STATE_ACTIVE])->save();
        $this->approve($f, $staged['run_id'])->assertSessionHas('error');
        $this->assertStringContainsString("on another PSA client (#{$other->id})", (string) session('error'));
        $this->assertSame([], $this->sent('POST'));
    }

    public function test_the_removal_card_and_description_promise_no_outcome(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-c1'] = $this->row('rule-c1', 'promo@junk.example.test', ['ab' => false]);
        $this->blockRecord($f['client'], 'rule-c1');

        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-c1', 'promo@junk.example.test');
        $card = (string) TechnicianRun::findOrFail($staged['run_id'])->proposed_content;

        $this->assertStringContainsString("Approving removes this one rule, which blocks mail from the single address 'promo@junk.example.test' to Acme. Any other rule that covers this sender still applies after it is removed", $card);
        $description = collect(StaffMeshAdminToolExecutor::definitions())->firstWhere('name', 'mesh_remove_block_rule')['description'];
        $this->assertStringContainsString('Only that rule is removed: any other rule covering the sender', $description);
        foreach ([$card, $description] as $text) {
            $this->assertStringNotContainsString('UNBLOCKS', $text);
            $this->assertStringNotContainsString('filtered like any other mail', $text);
        }
    }

    public function test_a_block_whose_ledger_write_fails_logs_a_block_rule_not_an_allow_rule(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $logs = $this->captureLogs();
        MeshAllowRule::creating(fn () => throw new \RuntimeException('synthetic ledger failure'));

        $this->approve($f, $staged['run_id']);

        $this->assertCount(1, $this->sent('POST'), 'premise: the block was created upstream');
        $lines = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], 'is live upstream but its PSA record could not be written')));
        $this->assertCount(1, $lines);
        $this->assertSame('error', $lines[0]['level']);
        $this->assertStringStartsWith('[Mesh] Block rule is live upstream', $lines[0]['message']);
    }

    public function test_an_allow_whose_ledger_write_fails_still_logs_an_allow_rule(): void
    {
        $f = $this->fixture();
        $staged = $this->stageAllow($f);
        $logs = $this->captureLogs();
        MeshAllowRule::creating(fn () => throw new \RuntimeException('synthetic ledger failure'));

        $this->approve($f, $staged['run_id']);

        $lines = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], 'is live upstream but its PSA record could not be written')));
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith('[Mesh] Allow rule is live upstream', $lines[0]['message']);
    }

    public function test_the_two_new_descriptions_state_the_read_scope_and_the_bare_grant_truthfully(): void
    {
        $defs = collect(StaffMeshAdminToolExecutor::definitions())->keyBy('name');
        foreach (['mesh_add_block_rule', 'mesh_remove_block_rule'] as $tool) {
            $text = (string) $defs[$tool]['description'];
            $this->assertStringContainsString("A bare grant is held as `{$tool}:staged`; an explicit `:immediate` grant is refused.", $text);
            $this->assertStringNotContainsString('bare (immediate) grant is refused', $text);
            // What the text says, measured: a bare grant is held as staged.
            $this->assertSame([$tool, McpToolModes::MODE_STAGED], McpToolModes::parseGrantEntry($tool));
            $this->assertSame([$tool.':immediate', null], McpToolModes::parseGrantEntry($tool.':immediate'));
        }
        $add = (string) $defs['mesh_add_block_rule']['description'];
        $this->assertStringContainsString(self::ADD_REFUSED_WHEN, $add);
        $this->assertStringContainsString(self::ADD_CHECK_SCOPE, $add);
        $this->assertStringNotContainsString('in the PSA ledger or in Mesh', $add);
    }

    // ---- round 2: guards on the removal lane ----------------------------------

    public function test_a_removal_changed_between_staging_and_approval_declines_with_no_delete(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-d1'] = $this->row('rule-d1', 'promo@junk.example.test', ['ab' => false]);
        $this->blockRecord($f['client'], 'rule-d1');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-d1', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        // The client is renamed after the card was read: the card's text changes.
        $f['client']->forceFill(['name' => 'Acme Renamed'])->save();
        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $error = (string) session('error');
        $this->assertStringContainsString('has changed since it was staged (card_sha256)', $error);
        $this->assertStringContainsString("Mesh's rule list was read; no DELETE was sent.", $error);
        $this->assertStringNotContainsString('No upstream call was made', $error);
        $this->assertSame([], $this->sent('DELETE'));
        $this->assertSame(TechnicianRunState::Done, TechnicianRun::findOrFail($staged['run_id'])->state, 'the card is closed');
    }

    public function test_a_replayed_removal_approval_sends_no_second_delete(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-d2'] = $this->row('rule-d2', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-d2');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-d2', 'promo@junk.example.test');
        $this->approve($f, $staged['run_id'])->assertSessionHas('success');
        $this->assertCount(1, $this->sent('DELETE'));

        // Replay: the run is put back in the queue, and the rule and its
        // ledger row are made to look removable again, so no other brake
        // would stop a second DELETE.
        $record->forceFill(['state' => MeshAllowRule::STATE_ACTIVE, 'removed_at' => null])->save();
        $this->upstream['rule-d2'] = $this->row('rule-d2', 'promo@junk.example.test', ['ab' => false]);
        foreach (range(1, 3) as $_) {
            TechnicianRun::whereKey($staged['run_id'])->update(['state' => TechnicianRunState::AwaitingApproval->value, 'claimed_at' => null]);
            $this->approve($f, $staged['run_id']);
        }

        $this->assertCount(1, $this->sent('DELETE'), 'the card sent its DELETE once');
        $this->assertStringContainsString('already ran its removal', (string) session('error'));
    }

    /** @return array<string, array{mixed, string}> */
    public static function meshSaysNotABlock(): array
    {
        return [
            'Mesh reads the rule as an allow' => [true, "Mesh holds rule 'rule-d3' as an ALLOW rule, not a block rule"],
            'Mesh states no kind' => [null, "Mesh did not state whether rule 'rule-d3' is an allow rule or a block rule"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('meshSaysNotABlock')]
    public function test_a_psa_block_row_whose_mesh_rule_is_not_a_block_is_refused(mixed $ab, string $expected): void
    {
        $f = $this->fixture();
        // A PSA BLOCK row for this client, so the ledger lookup passes and the
        // Mesh-side kind check is what decides.
        $record = $this->blockRecord($f['client'], 'rule-d3');
        $this->upstream['rule-d3'] = $this->row('rule-d3', 'promo@junk.example.test', ['ab' => $ab]);

        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-d3', 'promo@junk.example.test');
        $this->assertStringContainsString($expected, (string) ($out['error'] ?? ''), json_encode($out));
        $this->assertSame(0, TechnicianRun::count());

        // At approval too: staged while Mesh said block, then Mesh's answer changes.
        $this->upstream['rule-d3'] = $this->row('rule-d3', 'promo@junk.example.test', ['ab' => false]);
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-d3', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));
        $this->upstream['rule-d3'] = $this->row('rule-d3', 'promo@junk.example.test', ['ab' => $ab]);
        $this->approve($f, $staged['run_id'])->assertSessionHas('error');
        $this->assertStringContainsString($expected, (string) session('error'));

        $this->assertSame([], $this->sent('DELETE'));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state);
    }

    // ---- round 2: conflict arms ------------------------------------------------

    public function test_a_domain_block_is_refused_by_an_existing_single_address_allow(): void
    {
        $f = $this->fixture();
        // Live list: an allow on one address at the domain being blocked.
        $this->upstream['rule-rev'] = $this->row('rule-rev', 'promo@junk.example.test');
        $out = $this->stageBlock($f, ['sender' => 'junk.example.test', 'confirm_domain' => 'junk.example.test']);
        $this->assertStringContainsString("Mesh already holds an allow rule 'rule-rev' for 'promo@junk.example.test'", (string) ($out['error'] ?? json_encode($out)));
        // Round 3: the reason is true on this arm: the existing allow does not
        // cover the domain being blocked, the two senders overlap.
        $this->assertStringContainsString(self::BLOCK_REFUSES.self::CLEAR_LIST, (string) $out['error']);
        $this->assertStringNotContainsString('covers the same sender', (string) $out['error']);

        // The list arm on a row Mesh marks inactive: the same reason, still true.
        $this->upstream['rule-rev'] = $this->row('rule-rev', 'promo@junk.example.test', ['active' => false]);
        $out = $this->stageBlock($f, ['sender' => 'junk.example.test', 'confirm_domain' => 'junk.example.test']);
        $this->assertStringContainsString("Mesh already holds an allow rule 'rule-rev' for 'promo@junk.example.test' on this client's tenant (marked inactive in Mesh). ".self::BLOCK_REFUSES.self::CLEAR_LIST, (string) ($out['error'] ?? json_encode($out)));

        // PSA ledger: the same shape.
        $this->upstream = [];
        $record = MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow REV', 'mesh_rule_id' => 'rule-rev2', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $out = $this->stageBlock($f, ['sender' => 'junk.example.test', 'confirm_domain' => 'junk.example.test']);
        $this->assertStringContainsString("PSA record #{$record->id} records an allow rule for 'promo@junk.example.test' on this client", (string) ($out['error'] ?? json_encode($out)));
        $this->assertStringContainsString(self::BLOCK_REFUSES.self::CLEAR_OWN, (string) $out['error']);
        $this->assertSame(0, TechnicianRun::count());
    }

    public function test_a_block_on_a_subdomain_address_is_refused_by_an_allow_on_the_parent_domain(): void
    {
        $f = $this->fixture();
        // Mesh: a domain rule covers its subdomains.
        $this->upstream['rule-sub'] = $this->row('rule-sub', 'example.test');
        $out = $this->stageBlock($f, ['sender' => 'promo@mail.junk.example.test']);
        $this->assertStringContainsString("Mesh already holds an allow rule 'rule-sub' for 'example.test'", (string) ($out['error'] ?? json_encode($out)));

        // The reverse: an allow at a subdomain address against a parent-domain block.
        $this->upstream = ['rule-sub2' => $this->row('rule-sub2', 'vendor.example.test', ['ab' => false])];
        $out = $this->stageAllow($f, ['sender' => 'billing@eu.vendor.example.test', 'confirm_domain' => 'eu.vendor.example.test']);
        $this->assertStringContainsString("Mesh already holds a block rule 'rule-sub2' for 'vendor.example.test'", (string) ($out['error'] ?? json_encode($out)));

        // Control: a domain that merely ends in the same letters is not a subdomain.
        $this->upstream = ['rule-sub3' => $this->row('rule-sub3', 'example.test')];
        $ok = $this->stageBlock($f, ['sender' => 'promo@notexample.test']);
        $this->assertArrayHasKey('run_id', $ok, json_encode($ok));
    }

    public function test_a_create_reread_that_returns_an_allow_row_is_not_recorded_as_the_block(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        // Mesh records the created row as an allow: the re-read by comment
        // finds a row, but it is not a block rule.
        $this->createdAb = true;

        $this->approve($f, $staged['run_id']);

        $this->assertCount(1, $this->sent('POST'));
        $record = MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->sole();
        $this->assertSame(MeshAllowRule::STATE_UNRESOLVED, $record->state, 'never active on an allow row');
        $this->assertNull($record->mesh_rule_id, 'the allow row\'s id is not recorded as this block\'s');
        $this->assertStringContainsString('(re-read: the rule found by its comment is not marked as a block rule)', (string) $record->last_error);
    }

    public function test_a_wrong_confirm_domain_with_a_single_address_is_refused(): void
    {
        $f = $this->fixture();
        $out = $this->stageBlock($f, ['confirm_domain' => 'junk.example.net']);
        $this->assertStringContainsString("confirm_domain was given but does not match the sender's domain ('junk.example.test')", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(0, TechnicianRun::count());

        // Control: the right one is accepted.
        $ok = $this->stageBlock($f, ['confirm_domain' => 'Junk.Example.Test']);
        $this->assertSame('address', $ok['scope'] ?? null, json_encode($ok));
    }

    public function test_a_ledger_row_for_the_run_with_no_audit_row_stops_a_second_create(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->approve($f, $staged['run_id'])->assertSessionHas('success');
        $this->assertCount(1, $this->sent('POST'));

        // The shape an audit write failing after the ledger insert leaves: the
        // ledger row carries the run, and no executed audit row of the create
        // verb does. To build it, this test relabels the audit rows the first
        // approval wrote with a raw query-builder UPDATE. That is possible here
        // only because the model's append-only guard (TechnicianActionLog's
        // updating hook) is not run by a raw update, and the MariaDB/MySQL
        // no-update trigger is not created under SQLite. On a schema with that
        // trigger, this setup step fails, not the guard under test.
        \Illuminate\Support\Facades\DB::table('technician_action_logs')->where('run_id', $staged['run_id'])->where('action_type', 'mesh_add_block_rule')
            ->update(['action_type' => 'mesh_add_block_rule_hidden']);
        $this->assertSame(0, \App\Models\TechnicianActionLog::where('run_id', $staged['run_id'])->where('action_type', 'mesh_add_block_rule')->count(), 'premise: no audit row of the create verb for this run');
        $this->assertSame(1, MeshAllowRule::where('technician_run_id', $staged['run_id'])->count(), 'premise: the ledger row carries the run');
        $this->upstream = [];
        MeshAllowRule::where('technician_run_id', $staged['run_id'])->update(['state' => MeshAllowRule::STATE_REMOVED]);

        TechnicianRun::whereKey($staged['run_id'])->update(['state' => TechnicianRunState::AwaitingApproval->value, 'claimed_at' => null]);
        $this->approve($f, $staged['run_id']);

        $this->assertCount(1, $this->sent('POST'), 'no second create');
        $this->assertStringContainsString('already sent its create', (string) session('error'));
    }

    // ---- round 3: untested arms and the retired phrasings --------------------

    /**
     * The block lane's determinate create rejection (executeBlockRule(): a
     * create that provably sent nothing). The conflict read answers through
     * the real client; only createBlockRule() refuses, before any send.
     */
    public function test_a_block_create_that_sent_nothing_is_rejected_with_no_row_and_the_card_released(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));
        $http = (new \ReflectionProperty(MeshWriteClient::class, 'http'))->getValue(app(MeshWriteClient::class));
        $this->app->instance(MeshWriteClient::class, new class(['api_key' => 'k'], $http) extends MeshWriteClient
        {
            public function createBlockRule(string $customerId, string $sender, string $comment, ?string $dateExpiry): array
            {
                throw new \App\Services\Mesh\MeshClientException('Synthetic preflight refusal; nothing was sent.', clientDetected: true, nothingSent: true);
            }
        });
        $mark = count($this->history);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $expected = 'The block rule was not created: Synthetic preflight refusal; nothing was sent.';
        $this->assertSame($expected, (string) session('error'));
        $this->assertSame(['GET'], $this->requestsSince($mark), 'premise: the conflict read answered and nothing else went out');
        $this->assertSame(0, MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->count(), 'no row the reaper could never retire');
        $this->assertSame(TechnicianRunState::AwaitingApproval, TechnicianRun::findOrFail($staged['run_id'])->state, 'a determinate rejection releases the card');
        $this->assertSame(['rejected'], \App\Models\TechnicianActionLog::where('action_type', 'mesh_add_block_rule')->where('run_id', $staged['run_id'])->pluck('result_status')->all());
    }

    /**
     * #8988: a removal payload that carries no pinned values is not drift.
     * It is declined in the create lane's words, with no DELETE and the
     * record left open. The rule list read at approval (the target re-check)
     * is what the sentence says was read, so the read is measured here.
     */
    public function test_a_removal_approval_whose_payload_has_no_pins_declines_with_no_delete(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-p1'] = $this->row('rule-p1', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-p1');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-p1', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        $run = TechnicianRun::findOrFail($staged['run_id']);
        $meta = $run->proposed_meta;
        $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($meta['encrypted_payload']), true);
        $this->assertArrayHasKey('pinned', $payload['arguments'], 'premise: staging pins the card');
        unset($payload['arguments']['pinned']);
        $meta['encrypted_payload'] = \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload));
        \Illuminate\Support\Facades\DB::table('technician_runs')->where('id', $run->id)->update(['proposed_meta' => json_encode($meta)]);

        $mark = count($this->history);

        $this->approve($f, $staged['run_id'])->assertSessionHas('error');

        $error = (string) session('error');
        $this->assertSame(self::NO_PINS_DECLINED.self::CARD_CLOSED, $error, 'the whole message, card-close suffix included');
        $this->assertStringNotContainsString('has changed since it was staged', $error);
        $this->assertSame(['GET'], $this->requestsSince($mark), 'premise: the only request at approval was the rule list read the sentence names');
        $this->assertSame([], $this->sent('DELETE'), 'no DELETE without pins');
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state);
        $this->assertArrayHasKey('rule-p1', $this->upstream);
        $audit = \App\Models\TechnicianActionLog::where('action_type', 'mesh_remove_block_rule')->where('run_id', $run->id)->get();
        $this->assertSame(['blocked'], $audit->pluck('result_status')->all(), 'one audit row for the approval, status blocked');
        $this->assertSame($error, (string) $audit->first()->summary, 'the audit row carries the same message');
        $this->assertSame(TechnicianRunState::Done, TechnicianRun::findOrFail($run->id)->state, 'the card is closed, not returned to the queue');
    }

    /**
     * The no-pins arm's return value, read directly: the approval path
     * (approveStagedRun()) cannot show close_card on its own, because the
     * card is already closed when a missing close_card would try to release
     * it. So executeRemoveBlockRule() is called on a claimed run with the
     * staged arguments minus their pins, and its whole answer is asserted.
     */
    public function test_the_no_pins_removal_arm_returns_close_card_and_closes_the_claimed_card(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-p2'] = $this->row('rule-p2', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-p2');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-p2', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        $run = TechnicianRun::findOrFail($staged['run_id']);
        $payload = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($run->proposed_meta['encrypted_payload']), true);
        $arguments = $payload['arguments'];
        $this->assertArrayHasKey('pinned', $arguments, 'premise: staging pins the card');
        unset($arguments['pinned']);
        $this->assertTrue($run->claimForExecution(), 'premise: the run is claimed as an approval claims it');
        $mark = count($this->history);

        $execute = new \ReflectionMethod(StaffMeshAdminToolExecutor::class, 'executeRemoveBlockRule');
        $result = $execute->invoke(app(StaffMeshAdminToolExecutor::class), $arguments, $f['client']->id, 'Approver', $run, $f['actor']->id);

        $this->assertSame(['error' => self::NO_PINS_DECLINED.self::CARD_CLOSED, 'close_card' => true], $result);
        $this->assertSame(['GET'], $this->requestsSince($mark), 'only the rule list read; no DELETE');
        $this->assertSame(TechnicianRunState::Done, TechnicianRun::findOrFail($run->id)->state, 'the claimed card is closed');
        $this->assertSame(['blocked'], \App\Models\TechnicianActionLog::where('action_type', 'mesh_remove_block_rule')->where('run_id', $run->id)->pluck('result_status')->all());
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state);
    }

    /** The ledger refusal's owner arm for a row on this tenant with no PSA client. */
    public function test_a_ledger_conflict_on_a_row_with_no_client_says_so(): void
    {
        $f = $this->fixture();
        $record = MeshAllowRule::create([
            'client_id' => null, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow NC', 'mesh_rule_id' => 'rule-nc', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $this->assertNull($record->fresh()->client_id, 'premise: the row has no PSA client');

        $out = $this->stageBlock($f);

        $error = (string) ($out['error'] ?? json_encode($out));
        $this->assertStringContainsString("PSA record #{$record->id} records an allow rule for 'promo@junk.example.test' stored against this client's Mesh tenant, on no PSA client (Mesh rule 'rule-nc')", $error);
        $this->assertStringContainsString(self::BLOCK_REFUSES.self::CLEAR_NO_CLIENT, $error);
        $this->assertStringNotContainsString('on another PSA client', $error);
        $this->assertStringNotContainsString('on this client', $error);
        $this->assertSame(0, TechnicianRun::count());
    }

    /** The reaper's settled line for an ALLOW row keeps the allow wording. */
    public function test_the_reaper_settled_line_for_an_allow_row_keeps_the_allow_wording(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-s2'] = $this->row('rule-s2', 'billing@vendor.example.test', ['comment' => 'PSA allow SETTLEDYYY']);
        $record = MeshAllowRule::create([
            'client_id' => $f['client']->id, 'mesh_customer_id' => self::TENANT, 'sender' => 'billing@vendor.example.test',
            'comment' => 'PSA allow SETTLEDYYY', 'mesh_rule_id' => null, 'state' => MeshAllowRule::STATE_UNRESOLVED,
            'scope_proved' => true, 'expires_at' => null,
        ]);
        $this->assertFalse($record->isBlock(), 'premise: an allow row');
        $logs = $this->captureLogs();

        app(MeshAllowRuleReaper::class)->reap();

        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'premise: the row settled to active');
        $settled = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], "mesh_allow_rules#{$record->id}") && str_contains($r['message'], 'now identified')));
        $this->assertCount(1, $settled);
        $this->assertSame('info', $settled[0]['level']);
        $this->assertStringContainsString('now identified; it is recorded active and no longer blocks new allow rules for this sender. ', $settled[0]['message']);
        $this->assertStringNotContainsString(self::REAPER_BLOCK_SETTLED, $settled[0]['message']);
    }

    /** The phrasings round 3 retired appear in no Mesh tool description. */
    public function test_no_mesh_tool_description_carries_a_retired_phrasing(): void
    {
        $definitions = StaffMeshAdminToolExecutor::definitions();
        $this->assertNotEmpty($definitions);
        $names = array_column($definitions, 'name');
        $this->assertContains('mesh_add_block_rule', $names, 'premise: the block verbs are in the set read');
        foreach ($definitions as $def) {
            $text = json_encode($def, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach (self::RETIRED_PHRASES as $phrase) {
                $this->assertStringNotContainsString($phrase, $text, "{$def['name']} carries a retired phrasing");
            }
        }
    }

    // ---- #8984: what clears a conflict refusal, per arm ------------------------

    /**
     * #8984: the refusal fires on the same inputs as before; only its last
     * instruction differs by arm. Each arm refuses with nothing staged, and a
     * sender that overlaps nothing is still staged (the control).
     */
    public function test_each_conflict_arm_still_refuses_and_names_what_clears_it(): void
    {
        $f = $this->fixture();
        $other = Client::factory()->create(['name' => 'Other', 'mesh_customer_id' => null]);
        $arms = [
            'own' => [['client_id' => $f['client']->id], self::CLEAR_OWN],
            'no client' => [['client_id' => null], self::CLEAR_NO_CLIENT],
            'another client' => [['client_id' => $other->id], self::CLEAR_OTHER_CLIENT],
        ];
        $all = [self::CLEAR_OWN, self::CLEAR_NO_CLIENT, self::CLEAR_OTHER_CLIENT, self::CLEAR_LIST];
        foreach ($arms as $arm => [$owner, $clear]) {
            $record = MeshAllowRule::create(array_merge([
                'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test', 'comment' => 'PSA allow ARM',
                'mesh_rule_id' => 'rule-arm', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
            ], $owner));
            $error = (string) ($this->stageBlock($f)['error'] ?? 'staged');
            $this->assertStringEndsWith(self::BLOCK_REFUSES.$clear.' No proposal was staged.', $error, $arm);
            foreach (array_diff($all, [$clear]) as $wrong) {
                $this->assertStringNotContainsString($wrong, $error, "{$arm} carries another arm's instruction");
            }
            $record->delete();
        }

        $this->upstream['rule-arm'] = $this->row('rule-arm', 'promo@junk.example.test');
        $error = (string) ($this->stageBlock($f)['error'] ?? 'staged');
        $this->assertStringEndsWith(self::BLOCK_REFUSES.self::CLEAR_LIST.' No proposal was staged.', $error, 'list arm');
        foreach ([self::CLEAR_OWN, self::CLEAR_NO_CLIENT, self::CLEAR_OTHER_CLIENT] as $wrong) {
            $this->assertStringNotContainsString($wrong, $error);
        }
        $this->assertSame(0, TechnicianRun::count(), 'every arm refused; nothing was staged');

        // Control: a sender that overlaps nothing is staged as before.
        $this->assertArrayHasKey('run_id', $this->stageBlock($f, ['sender' => 'other@elsewhere.example.test']));
    }

    /** #8984: the allow lane's tail names block rules, per arm. */
    public function test_an_allow_refused_by_a_block_names_what_clears_it(): void
    {
        $f = $this->fixture();
        $record = $this->blockRecord($f['client'], 'rule-bo', ['sender' => 'billing@vendor.example.test']);
        $error = (string) ($this->stageAllow($f)['error'] ?? 'staged');
        $this->assertStringContainsString("PSA record #{$record->id} records a block rule", $error);
        $this->assertStringEndsWith(self::ALLOW_REFUSES_END.self::CLEAR_OWN_BLOCK.' No proposal was staged.', $error);

        $record->delete();
        $this->upstream['rule-bl'] = $this->row('rule-bl', 'billing@vendor.example.test', ['ab' => false]);
        $error = (string) ($this->stageAllow($f)['error'] ?? 'staged');
        $this->assertStringEndsWith('even if Mesh marks it inactive; remove that block rule from Mesh first. No proposal was staged.', $error);
        $this->assertSame(0, TechnicianRun::count());
    }

    /**
     * #8984, the claim measured: a removal staged for this client does not
     * close a ledger record on no PSA client. The allow removal runs to the
     * end (the rule is gone from Mesh), the record stays open, and the block
     * is still refused with the same instruction.
     */
    public function test_a_removal_staged_for_this_client_does_not_close_a_record_on_no_client(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-nc2'] = $this->row('rule-nc2', 'promo@junk.example.test');
        $record = MeshAllowRule::create([
            'client_id' => null, 'mesh_customer_id' => self::TENANT, 'sender' => 'promo@junk.example.test',
            'comment' => 'PSA allow NC2', 'mesh_rule_id' => 'rule-nc2', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ]);
        $staged = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-nc2', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        $this->approve($f, $staged['run_id']);

        $this->assertArrayNotHasKey('rule-nc2', $this->upstream, 'premise: the removal ran and the rule is gone from Mesh');
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'the record on no client stays open');
        $error = (string) ($this->stageBlock($f)['error'] ?? 'staged');
        $this->assertStringEndsWith(self::BLOCK_REFUSES.self::CLEAR_NO_CLIENT.' No proposal was staged.', $error);
    }

    /**
     * The own-record instruction, measured for the allow removal it names.
     * Three own ALLOW records mesh_remove_allow_rule does not close (no rule
     * id; stored against an earlier tenant; rule gone from Mesh): each keeps
     * the block refused with the same instruction. The control: a record
     * with a rule id Mesh lists for the current tenant is closed by it.
     */
    public function test_an_own_allow_record_a_removal_cannot_reach_stays_open_and_keeps_the_own_tail(): void
    {
        $f = $this->fixture();
        $allow = fn (array $o): MeshAllowRule => MeshAllowRule::create(array_merge([
            'client_id' => $f['client']->id, 'kind' => MeshAllowRule::KIND_ALLOW, 'mesh_customer_id' => self::TENANT,
            'sender' => 'promo@junk.example.test', 'comment' => 'Set up by hand', 'state' => MeshAllowRule::STATE_ACTIVE, 'expires_at' => null,
        ], $o));
        $ownTail = self::BLOCK_REFUSES.self::CLEAR_OWN.' No proposal was staged.';

        // 1. No rule id. The removal of the matching rule runs, and its card
        // says the record is not closed; the record stays open.
        $this->upstream['rule-n1'] = $this->row('rule-n1', 'promo@junk.example.test');
        $record = $allow(['mesh_rule_id' => null]);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'no rule id: before');
        $staged = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-n1', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));
        $this->assertStringContainsString('That record is NOT closed by this removal.', (string) TechnicianRun::findOrFail($staged['run_id'])->proposed_content);
        $this->approve($f, $staged['run_id']);
        $this->assertArrayNotHasKey('rule-n1', $this->upstream, 'premise: the rule is gone from Mesh');
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'no rule id: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'no rule id: after');
        $record->delete();

        // 2. Stored against an earlier tenant: Mesh lists the rule there, not
        // on this client's current tenant.
        $this->upstream['rule-t1'] = $this->row('rule-t1', 'promo@junk.example.test', ['customer' => ['id' => self::OTHER_TENANT, 'name' => 'Old']]);
        $record = $allow(['mesh_rule_id' => 'rule-t1', 'mesh_customer_id' => self::OTHER_TENANT]);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'earlier tenant: before');
        $out = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-t1', 'promo@junk.example.test');
        $this->assertStringContainsString("No allow rule with id 'rule-t1' belongs to Acme's Mesh tenant. Nothing was removed.", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'earlier tenant: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'earlier tenant: after');
        $record->delete();
        unset($this->upstream['rule-t1']);

        // 3. The rule is already gone from Mesh.
        $record = $allow(['mesh_rule_id' => 'rule-g1']);
        $out = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-g1', 'promo@junk.example.test');
        $this->assertStringContainsString("No allow rule with id 'rule-g1' belongs to Acme's Mesh tenant. Nothing was removed.", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'rule gone: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'rule gone');
        $this->assertCount(1, $this->sent('DELETE'), 'only case 1 sent a delete');
        $record->delete();

        // Control: a rule id Mesh lists for the current tenant. The removal
        // closes the record, and the block is no longer refused by it.
        $this->upstream['rule-c1'] = $this->row('rule-c1', 'promo@junk.example.test');
        $record = $allow(['mesh_rule_id' => 'rule-c1']);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageBlock($f)['error'] ?? 'staged'), 'control: before');
        $staged = $this->stageRemoval($f, 'mesh_remove_allow_rule', 'rule-c1', 'promo@junk.example.test');
        $this->approve($f, $staged['run_id'])->assertSessionHas('success');
        $this->assertSame(MeshAllowRule::STATE_REMOVED, $record->fresh()->state, 'control: the record is closed');
        $this->assertArrayHasKey('run_id', $this->stageBlock($f), 'control: the block is staged once the record is closed');
    }

    /** The same, in the other direction: own BLOCK records, mesh_remove_block_rule, an allow refused. */
    public function test_an_own_block_record_a_removal_cannot_reach_stays_open_and_keeps_the_own_tail(): void
    {
        $f = $this->fixture();
        $sender = 'billing@vendor.example.test';
        $ownTail = self::ALLOW_REFUSES_END.self::CLEAR_OWN_BLOCK.' No proposal was staged.';

        // 1. No rule id: the block removal finds no record of this client
        // under the rule's id and refuses.
        $this->upstream['rule-n2'] = $this->row('rule-n2', $sender, ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'unused', ['mesh_rule_id' => null, 'sender' => $sender]);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'no rule id: before');
        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-n2', $sender);
        $this->assertStringContainsString("Rule 'rule-n2' is not a block rule the PSA created for Acme: this client holds no PSA block record under that id.", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'no rule id: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'no rule id: after');
        $record->delete();
        unset($this->upstream['rule-n2']);

        // 2. Stored against an earlier tenant.
        $this->upstream['rule-t2'] = $this->row('rule-t2', $sender, ['ab' => false, 'customer' => ['id' => self::OTHER_TENANT, 'name' => 'Old']]);
        $record = $this->blockRecord($f['client'], 'rule-t2', ['mesh_customer_id' => self::OTHER_TENANT, 'sender' => $sender]);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'earlier tenant: before');
        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-t2', $sender);
        $this->assertStringEndsWith(" No rule with id 'rule-t2' belongs to Acme's Mesh tenant. Nothing was removed.", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'earlier tenant: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'earlier tenant: after');
        $record->delete();
        unset($this->upstream['rule-t2']);

        // 3. The rule is already gone from Mesh.
        $record = $this->blockRecord($f['client'], 'rule-g2', ['sender' => $sender]);
        $out = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-g2', $sender);
        $this->assertStringEndsWith(" No rule with id 'rule-g2' belongs to Acme's Mesh tenant. Nothing was removed.", (string) ($out['error'] ?? json_encode($out)));
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state, 'rule gone: the record stays open');
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'rule gone');
        $record->delete();

        // Control: a rule id Mesh lists for the current tenant. The removal
        // closes the record, and the allow is no longer refused by it.
        $this->upstream['rule-c2'] = $this->row('rule-c2', $sender, ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-c2', ['sender' => $sender]);
        $this->assertStringEndsWith($ownTail, (string) ($this->stageAllow($f)['error'] ?? 'staged'), 'control: before');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-c2', $sender);
        $this->approve($f, $staged['run_id'])->assertSessionHas('success');
        $this->assertSame(MeshAllowRule::STATE_REMOVED, $record->fresh()->state, 'control: the record is closed');
        $this->assertArrayHasKey('run_id', $this->stageAllow($f), 'control: the allow is staged once the record is closed');
    }

    // ---- #8987: every block arm of the reaper's settle pass --------------------

    /**
     * One block row per settle-pass arm: [row overrides, upstream matches,
     * the note the arm writes after "Upstream rule id ", whether permanent].
     * {OPEN} stands for REAPER_BLOCK_OPEN.
     *
     * @return array<string, array{array<string, mixed>, int, string, bool}>
     */
    public static function reaperBlockArms(): array
    {
        $dated = '2026-10-31 12:00:00';

        return [
            'no match' => [['state' => MeshAllowRule::STATE_UNRESOLVED, 'scope_proved' => false], 0,
                'unresolved: no rule on this tenant matches the recorded sender and comment. This rule is PERMANENT, so it is never reaped, and {OPEN}.', true],
            'ambiguous' => [['state' => MeshAllowRule::STATE_UNRESOLVED, 'scope_proved' => false], 2,
                'unresolved: 2 rules on this tenant match the recorded sender and comment, so none of their ids was recorded and this row was not settled. This rule is PERMANENT, so it is never reaped, and {OPEN}.', true],
            'reap_failed, permanent' => [['state' => MeshAllowRule::STATE_REAP_FAILED, 'scope_proved' => true], 1,
                "is 'rule-ra0'. This row records an earlier removal that did not prove the rule absent, so identifying the rule does not settle it: it stays reap_failed, and {OPEN}. It is PERMANENT, so the expiry job never retries the removal and nothing in the PSA clears this record on its own — check the rule in the Mesh portal and, if it is gone, clear the record by hand.", true],
            'reap_failed, dated' => [['state' => MeshAllowRule::STATE_REAP_FAILED, 'scope_proved' => true, 'expires_at' => $dated], 1,
                "is 'rule-ra0'. This row records an earlier removal that did not prove the rule absent, so identifying the rule does not settle it: it stays reap_failed until the PSA proves a removal against this record, and {OPEN}.", false],
            'unproved, permanent' => [['state' => MeshAllowRule::STATE_UNRESOLVED, 'scope_proved' => false], 1,
                "is 'rule-ra0'. An id is not scope evidence, so this PERMANENT rule stays unresolved: the expiry job never removes it while it has no expiry, and {OPEN}. Checking the rule in the Mesh portal does not change that — the record closes when the PSA proves the rule removed: an approved mesh_remove_block_rule does that directly only when it is staged for the PSA client the record is on, under the rule id the record carries (a stored id is kept, so it may differ from the one above), and Mesh lists that rule on that client's current Mesh tenant (there is no edit verb for block rules); otherwise the record has to be cleared by hand.", true],
            'unproved, dated' => [['state' => MeshAllowRule::STATE_UNRESOLVED, 'scope_proved' => false, 'expires_at' => $dated], 1,
                "is 'rule-ra0'. An id is not scope evidence, so this rule stays unsettled, and {OPEN}. Checking the rule in the Mesh portal does not change that.", false],
        ];
    }

    /**
     * #8987: each unsettled block arm writes its own note and logs one
     * warning, both scoped as the checks scope a block row; no retired
     * per-sender claim. What the row is and does is unchanged (state, count).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reaperBlockArms')]
    public function test_each_unsettled_block_arm_of_the_reaper_says_what_an_open_block_row_refuses(array $overrides, int $matches, string $tail, bool $permanent): void
    {
        $f = $this->fixture();
        for ($i = 0; $i < $matches; $i++) {
            $this->upstream["rule-ra{$i}"] = $this->row("rule-ra{$i}", 'promo@junk.example.test', ['ab' => false, 'comment' => 'PSA block ARMSXXXXXX']);
        }
        $state = $overrides['state'];
        $record = $this->blockRecord($f['client'], 'unused', array_merge(['mesh_rule_id' => null, 'comment' => 'PSA block ARMSXXXXXX'], $overrides));
        $logs = $this->captureLogs();

        $counts = app(MeshAllowRuleReaper::class)->reap();

        $this->assertSame(1, $counts['unresolved'], 'premise: the row is counted unsettled');
        $this->assertSame($state, $record->fresh()->state, 'premise: the row keeps its state');
        $expected = 'Upstream rule id '.str_replace('{OPEN}', self::REAPER_BLOCK_OPEN, $tail);
        $this->assertSame($expected, (string) $record->fresh()->last_error);

        $mine = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], "mesh_allow_rules#{$record->id} ")));
        $this->assertCount(1, $mine, 'one record for the row, at any level');
        $this->assertSame('warning', $mine[0]['level']);
        $which = $permanent ? 'is permanent' : 'is unexpired';
        $this->assertSame("[MeshAllowRuleReaper] mesh_allow_rules#{$record->id} {$which} and unsettled; it may be live, and ".self::REAPER_BLOCK_OPEN.". {$expected}", $mine[0]['message']);
        foreach (self::REAPER_RETIRED_PHRASES as $phrase) {
            $this->assertStringNotContainsString($phrase, $mine[0]['message']);
        }
    }

    /**
     * #8987, the claim measured: an open block row on no PSA client stops no
     * new block rule, and still refuses an overlapping allow on a client
     * mapped to its tenant.
     */
    public function test_an_open_block_row_on_no_client_stops_no_block_but_refuses_an_allow(): void
    {
        $f = $this->fixture();
        $record = $this->blockRecord($f['client'], 'rule-nb', ['client_id' => null, 'state' => MeshAllowRule::STATE_UNRESOLVED]);
        $this->assertNull($record->fresh()->client_id, 'premise: no PSA client');

        $this->assertStringContainsString("PSA record #{$record->id} records a block rule", (string) ($this->stageAllow($f, ['sender' => 'promo@junk.example.test', 'confirm_domain' => 'junk.example.test'])['error'] ?? 'staged'));
        $this->assertArrayHasKey('run_id', $this->stageBlock($f), 'a row with no PSA client stops no new block rule');
    }

    /**
     * #8987: the signal and the expired-row warning for a block row. Neither
     * makes a per-sender claim; both are pinned so a swap with the allow
     * wording is seen.
     */
    public function test_the_reaper_signal_and_the_expired_unresolved_warning_for_a_block_row(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $f = $this->fixture();
        $unproved = $this->blockRecord($f['client'], 'unused', ['mesh_rule_id' => null, 'state' => MeshAllowRule::STATE_UNRESOLVED, 'scope_proved' => false, 'comment' => 'PSA block SIGNALXXXX']);
        $expired = $this->blockRecord($f['client'], 'unused', ['mesh_rule_id' => null, 'sender' => 'late@junk.example.test', 'comment' => 'PSA block EXPIREDXXX', 'expires_at' => now()->subHour()]);
        $logs = $this->captureLogs();

        app(MeshAllowRuleReaper::class)->reap();

        $event = \App\Models\SignalEvent::where('type_key', MeshAllowRuleReaper::SIGNAL_UNRESOLVED)->sole();
        $this->assertSame("Mesh block rule #{$unproved->id} stays unresolved: its scope was never proved; check the rule in the Mesh portal and clear the PSA record by hand", $event->summary);

        $mine = array_values(array_filter((array) $logs, fn (array $r): bool => str_contains($r['message'], "mesh_allow_rules#{$expired->id} ")));
        $this->assertCount(1, $mine);
        $this->assertSame('warning', $mine[0]['level']);
        $this->assertSame("[MeshAllowRuleReaper] mesh_allow_rules#{$expired->id} is past expiry but its upstream rule id is unresolved; it cannot be reaped and may still be live, so mail from its sender may still be deleted.", $mine[0]['message']);
        $this->assertSame(MeshAllowRule::STATE_UNRESOLVED, $expired->fresh()->state);
    }

    /**
     * #8987: the retired-phrase sweep over the reaper's runtime strings. One
     * pass over a block row on every settle arm (settled included) and an
     * expired one, and over the same rows as allow rows: every log record at
     * every level, every note and every signal summary is collected and
     * none carries a retired phrase. The collection is proved non-empty and
     * to hold each row's own line, so a sweep that read nothing fails.
     */
    public function test_no_reaper_string_carries_a_retired_phrasing(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $f = $this->fixture();
        $rows = [];
        foreach ([MeshAllowRule::KIND_BLOCK, MeshAllowRule::KIND_ALLOW] as $k => $kind) {
            foreach (self::reaperBlockArms() as $arm => [$overrides, $matches]) {
                $n = count($rows);
                $sender = "s{$n}@junk.example.test";
                $comment = sprintf('PSA %s SWEEP%05d', $kind, $n);
                for ($i = 0; $i < $matches; $i++) {
                    $this->upstream["rule-sw{$n}-{$i}"] = $this->row("rule-sw{$n}-{$i}", $sender, ['ab' => $kind === MeshAllowRule::KIND_ALLOW, 'comment' => $comment]);
                }
                $rows[] = $this->blockRecord($f['client'], 'unused', array_merge(['kind' => $kind, 'mesh_rule_id' => null, 'sender' => $sender, 'comment' => $comment], $overrides));
            }
            $n = count($rows);
            $this->upstream["rule-sw{$n}"] = $this->row("rule-sw{$n}", "s{$n}@junk.example.test", ['ab' => $kind === MeshAllowRule::KIND_ALLOW, 'comment' => "PSA {$kind} SETTLE{$n}"]);
            $rows[] = $this->blockRecord($f['client'], 'unused', ['kind' => $kind, 'mesh_rule_id' => null, 'sender' => "s{$n}@junk.example.test", 'comment' => "PSA {$kind} SETTLE{$n}", 'state' => MeshAllowRule::STATE_UNRESOLVED]);
            $n = count($rows);
            $rows[] = $this->blockRecord($f['client'], 'unused', ['kind' => $kind, 'mesh_rule_id' => null, 'sender' => "s{$n}@junk.example.test", 'comment' => "PSA {$kind} EXPIRE{$n}", 'expires_at' => now()->subHour()]);
        }
        $logs = $this->captureLogs();

        app(MeshAllowRuleReaper::class)->reap();

        $texts = array_merge(
            array_map(fn (array $r): string => $r['level'].' '.$r['message'], (array) $logs),
            array_map(fn (MeshAllowRule $r): string => (string) $r->fresh()->last_error, $rows),
            \App\Models\SignalEvent::pluck('summary')->all(),
        );
        foreach ($rows as $row) {
            $this->assertNotEmpty(array_filter($texts, fn (string $t): bool => str_contains($t, "mesh_allow_rules#{$row->id} ")), "premise: the sweep holds row #{$row->id}'s line");
        }
        $this->assertNotEmpty(array_filter($texts, fn (string $t): bool => str_contains($t, self::REAPER_BLOCK_OPEN)), 'premise: the block wording is in the set swept');
        foreach ($texts as $text) {
            foreach (self::REAPER_RETIRED_PHRASES as $phrase) {
                $this->assertStringNotContainsString($phrase, $text, 'a reaper string carries a retired phrasing');
            }
        }
    }

    // ---- PSA-539: a second Approve while the first is still in flight -------------

    /**
     * The text a second Approve gets while the first request still holds the run
     * (TechnicianCockpitController::handledMessage() for a run read as Executing that is
     * not recovery-safe). Recorded here because it is what the operator's second click shows.
     */
    private const MID_FLIGHT = 'This action is still finishing — if it stays stuck it’s flagged for manual review, because it may already have partly run. Check with your admin before retrying.';

    /**
     * Puts the staged run where the first request leaves it while its vendor calls are
     * still running: Executing, with a claim stamp. Then posts cockpit.approve twice,
     * once as the cockpit page does (JSON) and once as a plain form post, and returns the
     * methods sent upstream after the mark.
     *
     * @return array{json: TestResponse, form: TestResponse, sent: list<string>}
     */
    private function approveMidFlight(array $f, int $runId): array
    {
        TechnicianRun::whereKey($runId)->update(['state' => TechnicianRunState::Executing->value, 'claimed_at' => now()->subSeconds(20)]);
        $mark = count($this->history);

        $json = $this->actingAs($f['actor'])->postJson(route('cockpit.approve', TechnicianRun::findOrFail($runId)));
        $form = $this->approve($f, $runId);

        return ['json' => $json, 'form' => $form, 'sent' => $this->requestsSince($mark)];
    }

    public function test_a_second_add_approve_while_the_first_is_in_flight_sends_nothing_and_says_still_finishing(): void
    {
        $f = $this->fixture();
        $staged = $this->stageBlock($f);
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        $out = $this->approveMidFlight($f, $staged['run_id']);

        $this->assertSame([], $out['sent'], 'no request of any kind went to Mesh');
        $this->assertSame([], $this->sent('POST'));
        $this->assertSame(0, MeshAllowRule::where('kind', MeshAllowRule::KIND_BLOCK)->count());

        // What the operator's second click sees: HTTP 200, ok false, already_handled, and this text.
        $out['json']->assertOk();
        $this->assertFalse($out['json']->json('ok'));
        $this->assertSame('already_handled', $out['json']->json('status'));
        $this->assertSame(self::MID_FLIGHT, $out['json']->json('message'));
        $out['form']->assertRedirect(route('cockpit.index'));
        $out['form']->assertSessionHas('error', self::MID_FLIGHT);

        // The first request's claim is untouched.
        $run = TechnicianRun::findOrFail($staged['run_id']);
        $this->assertSame(TechnicianRunState::Executing, $run->state);
        $this->assertNotNull($run->claimed_at);
    }

    public function test_a_second_remove_approve_while_the_first_is_in_flight_sends_nothing_and_says_still_finishing(): void
    {
        $f = $this->fixture();
        $this->upstream['rule-m1'] = $this->row('rule-m1', 'promo@junk.example.test', ['ab' => false]);
        $record = $this->blockRecord($f['client'], 'rule-m1');
        $staged = $this->stageRemoval($f, 'mesh_remove_block_rule', 'rule-m1', 'promo@junk.example.test');
        $this->assertArrayHasKey('run_id', $staged, json_encode($staged));

        $out = $this->approveMidFlight($f, $staged['run_id']);

        $this->assertSame([], $out['sent'], 'no request of any kind went to Mesh');
        $this->assertSame([], $this->sent('DELETE'));
        $this->assertArrayHasKey('rule-m1', $this->upstream);
        $this->assertSame(MeshAllowRule::STATE_ACTIVE, $record->fresh()->state);

        $out['json']->assertOk();
        $this->assertFalse($out['json']->json('ok'));
        $this->assertSame('already_handled', $out['json']->json('status'));
        $this->assertSame(self::MID_FLIGHT, $out['json']->json('message'));
        $out['form']->assertRedirect(route('cockpit.index'));
        $out['form']->assertSessionHas('error', self::MID_FLIGHT);

        $this->assertSame(TechnicianRunState::Executing, TechnicianRun::findOrFail($staged['run_id'])->state);
    }
}
