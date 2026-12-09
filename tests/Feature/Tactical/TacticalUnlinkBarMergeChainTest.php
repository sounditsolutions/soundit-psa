<?php

namespace Tests\Feature\Tactical;

use App\Models\Asset;
use App\Models\Client;
use App\Models\TacticalAsset;
use App\Models\User;
use App\Services\AssetService;
use App\Services\Tactical\TacticalAssetUnlinkService;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalDeviceSyncService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * #8646 condition 6: the unlink bar follows a merged duplicate to its survivor.
 * Staff unlink agent X from asset D; D is then merged into S (same machine
 * record). The sync must not adopt X onto S, because the bar lives on D's
 * tactical_action_logs row, which the merge leaves on D.
 */
class TacticalUnlinkBarMergeChainTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Asset $duplicate;

    private TacticalAsset $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->client = Client::factory()->create(['tactical_site_id' => 'Example|Main', 'is_active' => true]);
        $this->duplicate = $this->asset('EXAMPLE-WS-01');
        $this->agent = TacticalAsset::create(['agent_id' => 'fixture-old-agent', 'hostname' => 'EXAMPLE-WS-01', 'asset_id' => $this->duplicate->id]);
        $this->duplicate->update(['tactical_asset_id' => $this->agent->id]);
    }

    private function asset(string $hostname): Asset
    {
        return Asset::factory()->create([
            'client_id' => $this->client->id, 'name' => $hostname, 'hostname' => $hostname,
        ]);
    }

    private function unlinkDuplicate(): void
    {
        $this->assertTrue(app(TacticalAssetUnlinkService::class)->unlink(
            $this->duplicate->id, $this->client->id, 'mcp:fixture-operator', 'Machine reinstalled.'
        )['success']);
    }

    private function merge(Asset $survivor, Asset $duplicate): void
    {
        app(AssetService::class)->mergeAssets(
            $survivor->fresh(), Asset::withTrashed()->findOrFail($duplicate->id), User::factory()->create()->id
        );
    }

    /**
     * Same producer subset as TacticalAssetUnlinkTest::oldAgentPayload()
     * (amidaware/tacticalrmm e56ebd3e AgentTableSerializer). Synthetic values.
     *
     * @return array<string, mixed>
     */
    private function oldAgentPayload(): array
    {
        return [
            'agent_id' => 'fixture-old-agent', 'hostname' => 'EXAMPLE-WS-01',
            'client_name' => 'Example', 'site_name' => 'Main',
            'status' => 'offline', 'last_seen' => '2026-11-10T03:00:00Z',
            'logged_username' => 'fixture-old-user', 'plat' => 'windows',
            'monitoring_type' => 'workstation',
        ];
    }

    private function syncOldAgent(): \App\Services\SyncResult
    {
        return $this->syncAgents([$this->oldAgentPayload()]);
    }

    /**
     * @param  list<array<string, mixed>>  $agents
     */
    private function syncAgents(array $agents): \App\Services\SyncResult
    {
        $http = new GuzzleClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], json_encode($agents))])),
        ]);

        return (new TacticalDeviceSyncService(new TacticalClient($http)))->syncDevices();
    }

    public function test_a_merged_duplicates_barred_agent_is_not_re_adopted_by_the_survivor(): void
    {
        $survivor = $this->asset('EXAMPLE-WS-01');
        $this->unlinkDuplicate();
        $this->merge($survivor, $this->duplicate);
        $this->assertSame($survivor->id, Asset::withTrashed()->find($this->duplicate->id)->merged_into_asset_id);
        $this->assertNull($survivor->fresh()->tactical_asset_id);
        $assetsBefore = Asset::withTrashed()->count();

        $sync = $this->syncOldAgent();

        $this->assertSame(0, $sync->errors);
        $this->assertNull($this->agent->fresh()->asset_id, 'the barred agent is not adopted by the survivor');
        $this->assertNull($survivor->fresh()->tactical_asset_id);
        $this->assertSame(0, $sync->details['linked'] ?? 0);
        $this->assertSame(0, $sync->details['assets_created'] ?? 0);
        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
        $this->assertSame($assetsBefore, Asset::withTrashed()->count());
    }

    public function test_the_bar_follows_the_whole_merge_chain(): void
    {
        $middle = $this->asset('EXAMPLE-WS-01');
        $top = $this->asset('EXAMPLE-WS-01');
        $this->unlinkDuplicate();
        $this->merge($middle, $this->duplicate);
        $this->merge($top, $middle);

        $this->assertTrue(TacticalAssetUnlinkService::isAgentBarredFrom($top->id, 'fixture-old-agent'));
        $this->assertTrue(TacticalAssetUnlinkService::isAgentBarredFrom($middle->id, 'fixture-old-agent'));

        $sync = $this->syncOldAgent();

        $this->assertNull($this->agent->fresh()->asset_id);
        $this->assertNull($top->fresh()->tactical_asset_id);
        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
    }

    private const REFUSAL = '[TacticalSync] Skipped asset link — a staff unlink of this agent is recorded on this asset or on an asset merged into it, directly or through earlier merges';

    /**
     * Every level method the Log facade exposes except info, plus the generic
     * calls. The tests add info where the sentence must not appear at all.
     */
    private const OTHER_LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'debug', 'log', 'write'];

    private function carriesRefusal(mixed ...$args): bool
    {
        foreach ($args as $arg) {
            if (is_string($arg) && str_contains($arg, 'a staff unlink of this agent is recorded')) {
                return true;
            }
            if (is_array($arg) && $this->carriesRefusal(...array_values($arg))) {
                return true;
            }
        }

        return false;
    }

    /**
     * #8649/#8650: the skip log line says the bar can come through earlier
     * merges. The bar row sits on the duplicate, which reached the top asset
     * through the middle one. The line carries only agent_id and the top
     * asset's id; it does not list the chain. Pins the exact string and
     * context once at info, exactly one info call carrying the sentence in any
     * form, and the sentence at no other level (in the message or nested in
     * context). Calls through Log::channel() are not seen by the spy; a sync
     * error from such a call fails the errors assertion.
     */
    public function test_the_skip_log_says_the_bar_can_come_through_earlier_merges(): void
    {
        $middle = $this->asset('EXAMPLE-WS-01');
        $top = $this->asset('EXAMPLE-WS-01');
        $this->unlinkDuplicate();
        $this->merge($middle, $this->duplicate);
        $this->merge($top, $middle);

        Log::spy();

        $sync = $this->syncOldAgent();

        $this->assertSame(0, $sync->errors);
        $this->assertNull($this->agent->fresh()->asset_id, 'the barred agent stays unlinked');
        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context = []) => $message === self::REFUSAL
                && $context === ['agent_id' => 'fixture-old-agent', 'asset_id' => $top->id])
            ->once();
        Log::shouldHaveReceived('info')
            ->withArgs(fn (mixed ...$args) => $this->carriesRefusal(...$args))
            ->once();
        foreach (self::OTHER_LEVELS as $level) {
            Log::shouldNotHaveReceived($level, fn (mixed ...$args) => $this->carriesRefusal(...$args));
        }
    }

    /**
     * Control for the line above: agents the bar does not cover link normally
     * and the refusal sentence is logged at no level. One is another agent on
     * the same chain's hostname, one an unrelated hostname with an asset, and
     * one a new hostname with no asset, so the create-and-link arm runs too.
     */
    public function test_agents_the_bar_does_not_cover_link_without_the_skip_log(): void
    {
        $middle = $this->asset('EXAMPLE-WS-01');
        $top = $this->asset('EXAMPLE-WS-01');
        $unrelated = $this->asset('EXAMPLE-WS-09');
        $this->unlinkDuplicate();
        $this->merge($middle, $this->duplicate);
        $this->merge($top, $middle);

        Log::spy();

        $sync = $this->syncAgents([
            array_merge($this->oldAgentPayload(), ['agent_id' => 'fixture-other-agent', 'status' => 'online']),
            array_merge($this->oldAgentPayload(), ['agent_id' => 'fixture-unrelated-agent', 'hostname' => 'EXAMPLE-WS-09', 'status' => 'online']),
            array_merge($this->oldAgentPayload(), ['agent_id' => 'fixture-new-agent', 'hostname' => 'EXAMPLE-WS-77', 'status' => 'online']),
        ]);

        $this->assertSame(0, $sync->errors);
        $this->assertSame(3, $sync->details['linked'] ?? 0);
        $this->assertSame(1, $sync->details['assets_created'] ?? 0);
        $this->assertSame([], $sync->details['assets_skipped_reasons'] ?? []);
        $this->assertNotNull(TacticalAsset::where('agent_id', 'fixture-new-agent')->value('asset_id'));
        $this->assertSame($top->id, TacticalAsset::where('agent_id', 'fixture-other-agent')->value('asset_id'));
        $this->assertSame($unrelated->id, TacticalAsset::where('agent_id', 'fixture-unrelated-agent')->value('asset_id'));
        foreach (array_merge(['info'], self::OTHER_LEVELS) as $level) {
            Log::shouldNotHaveReceived($level, fn (mixed ...$args) => $this->carriesRefusal(...$args));
        }
    }

    /**
     * The bar spreads only along the merge chain and only for the barred
     * agent: an unrelated asset of the same client is not barred, and another
     * agent is not barred from the survivor.
     */
    public function test_the_bar_does_not_spread_beyond_the_chain_or_the_agent(): void
    {
        $survivor = $this->asset('EXAMPLE-WS-01');
        $unrelated = $this->asset('EXAMPLE-WS-09');
        $this->unlinkDuplicate();
        $this->merge($survivor, $this->duplicate);

        $this->assertTrue(TacticalAssetUnlinkService::isAgentBarredFrom($survivor->id, 'fixture-old-agent'));
        $this->assertFalse(TacticalAssetUnlinkService::isAgentBarredFrom($unrelated->id, 'fixture-old-agent'));
        $this->assertFalse(TacticalAssetUnlinkService::isAgentBarredFrom($survivor->id, 'fixture-other-agent'));
    }
}
