<?php

namespace Tests\Feature\Tactical;

use App\Models\Asset;
use App\Models\Client;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Services\Mcp\StaffPsaActionToolExecutor;
use App\Services\Tactical\TacticalAssetUnlinkService;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalDeviceSyncService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Unlink releases an asset's Tactical binding in both directions, locally only.
 * Synthetic data only; every sync in here goes through syncWith(), which runs
 * it against a Guzzle MockHandler.
 */
class TacticalAssetUnlinkTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Asset $asset;

    private TacticalAsset $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->client = Client::factory()->create(['tactical_site_id' => 'Example|Main', 'is_active' => true]);
        $this->asset = Asset::factory()->create([
            'client_id' => $this->client->id, 'name' => 'EXAMPLE-WS-01', 'hostname' => 'EXAMPLE-WS-01',
            'rmm_online' => false, 'last_seen_at' => now()->subDays(20),
            'last_user' => 'fixture-old-user', 'last_boot_at' => now()->subDays(25),
        ]);
        $this->agent = TacticalAsset::create(['agent_id' => 'fixture-old-agent', 'hostname' => 'EXAMPLE-WS-01', 'asset_id' => $this->asset->id]);
        $this->asset->update(['tactical_asset_id' => $this->agent->id]);
    }

    private function unlink(?int $clientId = null, string $actor = 'mcp:fixture-operator', string $reason = 'Machine reinstalled; new agent reports the same hostname.'): array
    {
        return app(TacticalAssetUnlinkService::class)->unlink($this->asset->id, $clientId ?? $this->client->id, $actor, $reason);
    }

    private function refused(callable $call, string $expect): void
    {
        try {
            $call();
            $this->fail('Expected a refusal containing: '.$expect);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($expect, $e->validator->errors()->first());
        }
    }

    private function assertUnchanged(): void
    {
        $this->assertSame($this->agent->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertSame($this->asset->id, $this->agent->fresh()->asset_id);
        $this->assertSame(0, TacticalActionLog::count());
    }

    public function test_unlink_clears_both_links_releases_observations_and_audits_once(): void
    {
        $result = $this->unlink();

        $this->assertTrue($result['success']);
        $this->assertSame($this->asset->id, $result['asset_id']);
        $this->assertSame('fixture-old-agent', $result['agent_id']);
        $asset = $this->asset->fresh();
        $this->assertNull($asset->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        foreach (['rmm_online', 'last_seen_at', 'last_user', 'last_boot_at'] as $field) {
            $this->assertNull($asset->$field, $field);
        }
        // The agent row is kept and the asset is not retired.
        $this->assertNotNull(TacticalAsset::find($this->agent->id));
        $this->assertFalse($asset->trashed());
        $log = TacticalActionLog::sole();
        $this->assertSame($result['audit_id'], $log->id);
        $this->assertSame('tactical.unlink_asset', $log->action_key);
        $this->assertSame('fixture-old-agent', $log->agent_id);
        $this->assertSame($this->asset->id, $log->asset_id);
        $this->assertSame('mcp:fixture-operator', $log->actor_label);
        $this->assertSame('success', $log->result_status);
        $this->assertSame(['asset_id' => $this->asset->id, 'reason' => 'Machine reinstalled; new agent reports the same hostname.'], $log->params);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $log->correlation_id);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherRmm')]
    public function test_unlink_keeps_observations_another_rmm_maintains(string $field): void
    {
        $this->asset->update([$field => '123']);
        $before = $this->asset->fresh()->getRawOriginal();

        $this->assertTrue($this->unlink()['success']);

        $after = $this->asset->fresh();
        $this->assertNull($after->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        foreach (['rmm_online', 'last_seen_at', 'last_user', 'last_boot_at'] as $column) {
            $this->assertSame($before[$column], $after->getRawOriginal($column), $column);
        }
    }

    public static function otherRmm(): array
    {
        return ['ninja' => ['ninja_id'], 'level' => ['level_id']];
    }

    public function test_a_retired_asset_can_be_unlinked(): void
    {
        $this->asset->delete();
        $this->assertTrue($this->unlink()['success']);
        $this->assertNull(Asset::withTrashed()->find($this->asset->id)->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
    }

    public function test_wrong_client_is_refused(): void
    {
        $other = Client::factory()->create();
        $this->refused(fn () => $this->unlink($other->id), 'must belong to this client');
        $this->assertUnchanged();
    }

    public function test_missing_asset_is_refused(): void
    {
        $this->refused(fn () => app(TacticalAssetUnlinkService::class)->unlink(999999, $this->client->id, 'mcp:fixture-operator', 'fixture reason'), 'must belong to this client');
        $this->assertUnchanged();
    }

    public function test_unbound_asset_is_refused(): void
    {
        $unbound = Asset::factory()->create(['client_id' => $this->client->id]);
        $this->refused(fn () => app(TacticalAssetUnlinkService::class)->unlink($unbound->id, $this->client->id, 'mcp:fixture-operator', 'fixture reason'), 'not linked');
        $this->assertUnchanged();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inconsistentBindings')]
    public function test_inconsistent_binding_is_refused(string $shape): void
    {
        $extra = null;
        if ($shape === 'agent row missing') {
            // The FK (nullOnDelete) forbids this in normal writes; the guard must
            // still hold if data drifted, so build it with SQLite's FK check
            // deferred to a commit that RefreshDatabase's rollback never reaches.
            \Illuminate\Support\Facades\DB::statement('PRAGMA defer_foreign_keys = ON');
            \Illuminate\Support\Facades\DB::table('assets')->where('id', $this->asset->id)->update(['tactical_asset_id' => 999999]);
        } elseif ($shape === 'agent points elsewhere') {
            $elsewhere = Asset::factory()->create(['client_id' => $this->client->id]);
            $this->agent->update(['asset_id' => $elsewhere->id]);
        } elseif ($shape === 'agent points nowhere') {
            $this->agent->update(['asset_id' => null]);
        } elseif ($shape === 'another agent points at the asset') {
            $extra = TacticalAsset::create(['agent_id' => 'fixture-extra', 'hostname' => 'fixture-extra', 'asset_id' => $this->asset->id]);
        } else {
            $extra = Asset::factory()->create(['client_id' => $this->client->id, 'tactical_asset_id' => $this->agent->id]);
            if ($shape === 'another retired asset points at the agent') {
                $extra->delete();
            }
        }
        $assetBefore = \Illuminate\Support\Facades\DB::table('assets')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $agentsBefore = \Illuminate\Support\Facades\DB::table('tactical_assets')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->refused(fn () => $this->unlink(), 'reconcile it first');

        $this->assertSame($assetBefore, \Illuminate\Support\Facades\DB::table('assets')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($agentsBefore, \Illuminate\Support\Facades\DB::table('tactical_assets')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame(0, TacticalActionLog::count());
    }

    public static function inconsistentBindings(): array
    {
        return array_combine($shapes = [
            'agent row missing', 'agent points elsewhere', 'agent points nowhere',
            'another agent points at the asset', 'another asset points at the agent',
            'another retired asset points at the agent',
        ], array_map(fn ($s) => [$s], $shapes));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('blankReasons')]
    public function test_blank_reason_is_refused(string $reason): void
    {
        $this->refused(fn () => $this->unlink(reason: $reason), 'reason is required');
        $this->assertUnchanged();
    }

    public static function blankReasons(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'whitespace' => ["\t\n "]];
    }

    public function test_overlong_reason_is_refused(): void
    {
        $this->refused(fn () => $this->unlink(reason: str_repeat('x', TacticalAssetUnlinkService::REASON_MAX + 1)), 'may not be longer');
        $this->assertUnchanged();
        // The cap itself is accepted.
        $this->assertTrue($this->unlink(reason: str_repeat('x', TacticalAssetUnlinkService::REASON_MAX))['success']);
    }

    public function test_blank_actor_is_refused(): void
    {
        $this->refused(fn () => $this->unlink(actor: '  '), 'audit actor');
        $this->assertUnchanged();
    }

    public function test_audit_failure_rolls_back_both_links(): void
    {
        // Fail at the LAST write: without the transaction both back-links have
        // already been cleared by the time this exception fires.
        $event = 'eloquent.creating: '.TacticalActionLog::class;
        Event::listen($event, function (): void {
            throw new \RuntimeException('fixture audit failure');
        });
        try {
            $this->unlink();
            $this->fail('Expected audit failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('fixture audit failure', $e->getMessage());
        } finally {
            Event::forget($event);
        }
        $this->assertUnchanged();
        $this->assertSame('fixture-old-user', $this->asset->fresh()->last_user);
    }

    /**
     * @param  array<int, array<string, mixed>>  $agents
     */
    private function syncWith(array $agents): \App\Services\SyncResult
    {
        $http = new GuzzleClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], json_encode($agents))])),
        ]);

        return (new TacticalDeviceSyncService(new TacticalClient($http)))->syncDevices();
    }

    /**
     * Producer: amidaware/tacticalrmm e56ebd3e, agents/serializers.py
     * AgentTableSerializer.Meta.fields + get_logged_username (the same subset the
     * rebind refresh control uses). Synthetic values; never a live vendor call.
     *
     * @return array<string, mixed>
     */
    private function newAgentPayload(): array
    {
        return [
            'agent_id' => 'fixture-new-agent', 'hostname' => 'EXAMPLE-WS-01',
            'client_name' => 'Example', 'site_name' => 'Main',
            'status' => 'online', 'last_seen' => '2026-12-01T03:00:00Z',
            'logged_username' => 'fixture-new-user', 'plat' => 'windows',
            'monitoring_type' => 'workstation',
        ];
    }

    /**
     * The key test. A reinstall gives the machine a new agent with the same
     * hostname while the old agent still holds the asset. Before the unlink the
     * sync refuses to adopt or create (hostname_conflict); after it, the very next
     * sync links the NEW agent to the SAME asset and creates nothing.
     */
    public function test_after_unlink_the_next_sync_links_the_new_agent_to_the_same_asset(): void
    {
        $assetsBefore = Asset::withTrashed()->count();

        // The problem, on unchanged code: the new agent cannot link.
        $first = $this->syncWith([$this->newAgentPayload()]);
        $new = TacticalAsset::where('agent_id', 'fixture-new-agent')->sole();
        $this->assertNull($new->asset_id);
        $this->assertSame(1, $first->details['assets_skipped_reasons']['hostname_conflict'] ?? 0);
        $this->assertSame($this->agent->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());

        $this->assertTrue($this->unlink()['success']);

        $second = $this->syncWith([$this->newAgentPayload()]);
        $this->assertSame(0, $second->errors);
        $asset = $this->asset->fresh();
        $this->assertSame($new->id, $asset->tactical_asset_id);
        $this->assertSame($this->asset->id, $new->fresh()->asset_id);
        $this->assertSame(1, $second->details['linked'] ?? 0);
        $this->assertSame(0, $second->details['assets_created'] ?? 0);
        $this->assertArrayNotHasKey('hostname_conflict', $second->details['assets_skipped_reasons'] ?? []);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
        // The asset now carries the new agent's observations, not the old ones.
        $this->assertTrue((bool) $asset->rmm_online);
        $this->assertSame('fixture-new-user', $asset->last_user);
        // The old agent row is kept, unlinked.
        $this->assertNull($this->agent->fresh()->asset_id);
    }

    /**
     * The OLD agent after a reinstall: same hostname, still listed by Tactical
     * (offline). Same producer subset as newAgentPayload().
     *
     * @return array<string, mixed>
     */
    private function oldAgentPayload(): array
    {
        return array_merge($this->newAgentPayload(), [
            'agent_id' => 'fixture-old-agent', 'status' => 'offline',
            'last_seen' => '2026-11-10T03:00:00Z', 'logged_username' => 'fixture-old-user',
        ]);
    }

    private function assertNewAgentLinkedNothingCreated(\App\Services\SyncResult $sync, int $assetsBefore): void
    {
        $this->assertSame(0, $sync->errors);
        $new = TacticalAsset::where('agent_id', 'fixture-new-agent')->sole();
        $this->assertSame($new->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertSame($this->asset->id, $new->asset_id);
        $this->assertNull($this->agent->fresh()->asset_id, 'the old agent is not re-adopted');
        $this->assertSame(1, $sync->details['linked'] ?? 0);
        $this->assertSame(0, $sync->details['assets_created'] ?? 0);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
    }

    public function test_old_agent_listed_first_is_not_re_adopted_and_the_new_agent_links(): void
    {
        $assetsBefore = Asset::withTrashed()->count();
        $this->assertTrue($this->unlink()['success']);

        $sync = $this->syncWith([$this->oldAgentPayload(), $this->newAgentPayload()]);

        $this->assertNewAgentLinkedNothingCreated($sync, $assetsBefore);
        $this->assertSame(1, $sync->details['assets_skipped_reasons']['unlinked_by_staff'] ?? 0);
    }

    public function test_old_agent_listed_second_is_not_re_adopted_and_the_new_agent_links(): void
    {
        $assetsBefore = Asset::withTrashed()->count();
        $this->assertTrue($this->unlink()['success']);

        $sync = $this->syncWith([$this->newAgentPayload(), $this->oldAgentPayload()]);

        $this->assertNewAgentLinkedNothingCreated($sync, $assetsBefore);
    }

    public function test_old_agent_alone_stays_unlinked_creates_nothing_and_is_counted(): void
    {
        $assetsBefore = Asset::withTrashed()->count();
        $this->assertTrue($this->unlink()['success']);

        $sync = $this->syncWith([$this->oldAgentPayload()]);

        $this->assertSame(0, $sync->errors);
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
        $this->assertSame(0, $sync->details['linked'] ?? 0);
        $this->assertSame(0, $sync->details['assets_created'] ?? 0);
        // Refused outright: no fall-through to createAssetFromAgent, whose
        // conflict check would have counted a hostname_conflict as well.
        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
        $this->assertSame(1, $sync->details['assets_skipped'] ?? 0);
    }

    /**
     * Refused outright, with no fall-through to another candidate: a second
     * unbound asset with the same hostname in the same client sits beside the
     * barred one, and the barred agent is linked to neither.
     */
    public function test_the_refusal_does_not_fall_through_to_a_second_same_hostname_asset(): void
    {
        $twin = Asset::factory()->create([
            'client_id' => $this->client->id, 'name' => 'EXAMPLE-WS-01', 'hostname' => 'EXAMPLE-WS-01',
        ]);
        $this->assertNull($twin->tactical_asset_id);
        $this->assertGreaterThan($this->asset->id, $twin->id, 'the barred asset is the first candidate');
        $this->assertTrue($this->unlink()['success']);
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncWith([$this->oldAgentPayload()]);

        $this->assertSame(0, $sync->errors);
        $this->assertNull($this->agent->fresh()->asset_id, 'the barred agent is linked to no asset');
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertNull($twin->fresh()->tactical_asset_id, 'the second same-hostname asset is not adopted');
        $this->assertSame(0, $sync->details['linked'] ?? 0);
        $this->assertSame(0, $sync->details['assets_created'] ?? 0);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
    }

    /**
     * The helper's rule: ANY unlink row naming an agent for an asset bars that
     * agent from that asset. Unlink agent 1, link agent 2, unlink agent 2: both
     * stay barred, so a sync listing both (agent 1 first) links neither and
     * creates nothing.
     */
    public function test_a_later_unlink_of_a_different_agent_keeps_the_earlier_bar(): void
    {
        $this->assertTrue($this->unlink()['success']);
        $this->syncWith([$this->newAgentPayload()]);
        $new = TacticalAsset::where('agent_id', 'fixture-new-agent')->sole();
        $this->assertSame($new->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertTrue($this->unlink(reason: 'Second reinstall; the first agent was right after all.')['success']);
        $assetsBefore = Asset::withTrashed()->count();

        // The earlier agent is listed first, so it gets the first try.
        $sync = $this->syncWith([$this->oldAgentPayload(), $this->newAgentPayload()]);

        $this->assertSame(0, $sync->errors);
        $this->assertNull($this->asset->fresh()->tactical_asset_id, 'the asset stays unlinked');
        $this->assertNull($this->agent->fresh()->asset_id, 'the earlier agent stays barred');
        $this->assertNull($new->fresh()->asset_id, 'the later agent is barred');
        $this->assertSame(0, $sync->details['linked'] ?? 0);
        $this->assertSame(0, $sync->details['assets_created'] ?? 0);
        $this->assertSame(['unlinked_by_staff' => 2], $sync->details['assets_skipped_reasons'] ?? []);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
    }

    /**
     * The bar is per asset: an unlink row for this agent on asset A does not
     * bar the same agent from asset B. The machine is renamed to asset B's
     * hostname after it was unlinked from A.
     */
    public function test_an_unlink_on_one_asset_does_not_bar_the_agent_from_another_asset(): void
    {
        $other = Asset::factory()->create([
            'client_id' => $this->client->id, 'name' => 'EXAMPLE-WS-02', 'hostname' => 'EXAMPLE-WS-02',
        ]);
        $this->assertTrue($this->unlink()['success']);
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncWith([array_merge($this->oldAgentPayload(), ['hostname' => 'EXAMPLE-WS-02'])]);

        $this->assertSame(0, $sync->errors);
        $this->assertSame($other->id, $this->agent->fresh()->asset_id, 'the agent links to the other asset');
        $this->assertSame($this->agent->id, $other->fresh()->tactical_asset_id);
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertSame(1, $sync->details['linked'] ?? 0);
        $this->assertArrayNotHasKey('unlinked_by_staff', $sync->details['assets_skipped_reasons'] ?? []);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
    }

    /**
     * The bar is per agent: an unlink row on this asset naming another agent
     * (here agent Y, unlinked earlier) does not bar agent X from this asset.
     * Only X is listed here; the case where Y is listed beside X is pinned by
     * the old-agent-listed-first and old-agent-listed-second tests.
     */
    public function test_an_unlink_naming_another_agent_does_not_bar_this_agent(): void
    {
        $this->assertTrue($this->unlink()['success']);
        $this->assertSame(['fixture-old-agent'], TacticalActionLog::pluck('agent_id')->all());
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncWith([$this->newAgentPayload()]);

        $this->assertNewAgentLinkedNothingCreated($sync, $assetsBefore);
        $this->assertArrayNotHasKey('unlinked_by_staff', $sync->details['assets_skipped_reasons'] ?? []);
    }

    public function test_only_unlink_rows_count_toward_the_bar(): void
    {
        $this->assertTrue($this->unlink()['success']);
        // An audit row of another kind on the same asset, naming the NEW agent,
        // must not bar it: only tactical.unlink_asset rows count.
        TacticalActionLog::create([
            'actor_label' => 'fixture-tech', 'action_key' => 'tactical.remote_control',
            'agent_id' => 'fixture-new-agent', 'asset_id' => $this->asset->id,
            'target_label' => 'EXAMPLE-WS-01', 'params' => ['link_type' => 'control'],
            'result_status' => 'ok', 'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncWith([$this->oldAgentPayload(), $this->newAgentPayload()]);

        $this->assertNewAgentLinkedNothingCreated($sync, $assetsBefore);
    }

    public function test_retired_asset_after_unlink_is_not_linked_by_the_sync(): void
    {
        $this->asset->delete();
        $this->assertTrue($this->unlink()['success']);
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncWith([$this->newAgentPayload()]);

        $this->assertSame(0, $sync->errors);
        $this->assertNull(Asset::withTrashed()->find($this->asset->id)->tactical_asset_id);
        $this->assertNull(TacticalAsset::where('agent_id', 'fixture-new-agent')->sole()->asset_id);
        $this->assertSame(1, $sync->details['assets_skipped_reasons']['soft_deleted_conflict'] ?? 0);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
    }

    public function test_mcp_description_states_one_way_retired_and_litsrmm_behaviour(): void
    {
        $tool = collect(\App\Support\McpToolRegistry::psaRecordsTools())->firstWhere('name', 'unlink_tactical_asset');
        $description = $tool['description'];
        $this->assertStringContainsString('will NOT be linked to this asset again by the sync', $description);
        $this->assertStringContainsString('a retired asset is not linked to any agent by the sync until it is restored', $description);
        $this->assertStringContainsString('Unless the asset has a Ninja or Level link', $description);
        $this->assertStringContainsString('Litsrmm', $description);
        $this->assertStringNotContainsString('only Tactical kept current', $description);
    }

    public function test_executor_refuses_unlink_while_the_kill_switch_is_engaged(): void
    {
        \App\Models\Setting::setValue('technician_kill_switch', '1');
        $result = app(StaffPsaActionToolExecutor::class)->execute('unlink_tactical_asset', [
            'asset_id' => $this->asset->id, 'reason' => 'fixture',
        ], $this->client->id, 'mcp:fixture-operator');
        $this->assertStringContainsString('kill-switch engaged', $result['error'] ?? '');
        $this->assertArrayNotHasKey('success', $result);
        $this->assertUnchanged();
    }

    public function test_executor_refuses_a_client_id_without_the_controller_in_front(): void
    {
        // Straight to the executor, in the right client scope: only its own
        // 'prohibited' rule stands between this call and an unlink.
        $result = app(StaffPsaActionToolExecutor::class)->execute('unlink_tactical_asset', [
            'asset_id' => $this->asset->id, 'reason' => 'fixture', 'client_id' => $this->client->id,
        ], $this->client->id, 'mcp:fixture-operator');
        $this->assertStringContainsString('client id field is prohibited', $result['error'] ?? '');
        $this->assertArrayNotHasKey('success', $result);
        $this->assertUnchanged();
    }

    private function rpc(string $token, string $method, array $params): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ]);
    }

    public function test_mcp_tool_is_listed_unlinks_and_audits_only_ids_and_reason(): void
    {
        $token = \App\Support\McpConfig::rotateStaffToken(allowedTools: ['unlink_tactical_asset'], label: 'fixture-operator');

        $tools = collect($this->rpc($token, 'tools/list', [])->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools->has('unlink_tactical_asset'));
        $schema = $tools['unlink_tactical_asset']['inputSchema'];
        $this->assertEqualsCanonicalizing(['asset_id', 'reason'], $schema['required']);
        $this->assertArrayNotHasKey('client_id', $schema['properties']);
        $this->assertStringContainsString('Does NOT call Tactical', $tools['unlink_tactical_asset']['description']);

        $args = ['asset_id' => $this->asset->id, 'reason' => 'fixture reinstall'];
        $good = $this->rpc($token, 'tools/call', ['name' => 'unlink_tactical_asset', 'arguments' => $args]);
        $result = json_decode($good->json('result.content.0.text'), true);
        $this->assertTrue($result['success'] ?? false, $good->getContent());
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        $log = TacticalActionLog::findOrFail($result['audit_id']);
        $this->assertSame('mcp-staff:fixture-operator', $log->actor_label);
        $this->assertSame(['asset_id' => $this->asset->id, 'reason' => 'fixture reinstall'], $log->params);

        $audit = \App\Models\McpAuditLog::where('tool_name', 'unlink_tactical_asset')->where('status', 'success')->sole();
        $this->assertSame(['asset_id' => $this->asset->id, 'reason' => 'fixture reinstall'], $audit->arguments);
    }

    public function test_mcp_audit_arguments_drop_anything_but_asset_id_and_reason(): void
    {
        $token = \App\Support\McpConfig::rotateStaffToken(allowedTools: ['unlink_tactical_asset'], label: 'fixture-operator');
        $this->rpc($token, 'tools/call', ['name' => 'unlink_tactical_asset', 'arguments' => [
            'asset_id' => $this->asset->id, 'reason' => 'fixture', 'secret_extra' => 'fixture-should-not-be-stored',
        ]]);
        $audit = \App\Models\McpAuditLog::where('tool_name', 'unlink_tactical_asset')->latest('id')->firstOrFail();
        $this->assertSame(['asset_id', 'reason'], array_keys($audit->arguments));
    }

    public function test_mcp_rejects_a_supplied_client_id(): void
    {
        $token = \App\Support\McpConfig::rotateStaffToken(allowedTools: ['unlink_tactical_asset'], label: 'fixture-operator');
        $bad = $this->rpc($token, 'tools/call', ['name' => 'unlink_tactical_asset', 'arguments' => [
            'asset_id' => $this->asset->id, 'reason' => 'fixture', 'client_id' => $this->client->id,
        ]]);
        $this->assertTrue($bad->json('result.isError'));
        $this->assertStringContainsString('client_id must be omitted', $bad->json('result.content.0.text'));
        $this->assertUnchanged();
    }

    public function test_mcp_refuses_without_a_reason_and_without_a_grant(): void
    {
        $token = \App\Support\McpConfig::rotateStaffToken(allowedTools: ['unlink_tactical_asset'], label: 'fixture-operator');
        $noReason = $this->rpc($token, 'tools/call', ['name' => 'unlink_tactical_asset', 'arguments' => ['asset_id' => $this->asset->id]]);
        $this->assertStringContainsString('reason', strtolower((string) $noReason->json('result.content.0.text')));
        $this->assertUnchanged();

        $legacy = \App\Support\McpConfig::rotateStaffToken();
        $denied = $this->rpc($legacy, 'tools/call', ['name' => 'unlink_tactical_asset', 'arguments' => ['asset_id' => $this->asset->id, 'reason' => 'fixture']]);
        $this->assertTrue($denied->json('result.isError') === true || $denied->json('error') !== null, $denied->getContent());
        $this->assertUnchanged();
    }

    public function test_executor_refuses_an_asset_in_another_client(): void
    {
        // The controller derives client_id from the asset; here the scope handed
        // to the executor names a different client, so the service must refuse.
        $other = Client::factory()->create();
        $result = app(StaffPsaActionToolExecutor::class)->execute('unlink_tactical_asset', [
            'asset_id' => $this->asset->id, 'reason' => 'fixture',
        ], $other->id, 'mcp:fixture-operator');
        $this->assertStringContainsString('must belong to this client', $result['error'] ?? '');
        $this->assertUnchanged();
    }
}
