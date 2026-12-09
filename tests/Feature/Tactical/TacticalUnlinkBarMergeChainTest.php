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
        $http = new GuzzleClient([
            'base_uri' => 'https://tactical.example.test/',
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], json_encode([$this->oldAgentPayload()]))])),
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

    /**
     * #8649/#8650: the sync's skip log names the whole chain. The bar row sits
     * on the duplicate, which reached the top asset through the middle one, so
     * the line must say "directly or through earlier merges". Pins the exact
     * string on its emitting path (linkOrCreateAsset's refusal).
     */
    public function test_the_skip_log_names_a_bar_reached_through_earlier_merges(): void
    {
        $middle = $this->asset('EXAMPLE-WS-01');
        $top = $this->asset('EXAMPLE-WS-01');
        $this->unlinkDuplicate();
        $this->merge($middle, $this->duplicate);
        $this->merge($top, $middle);

        Log::spy();

        $sync = $this->syncOldAgent();

        $this->assertSame(['unlinked_by_staff' => 1], $sync->details['assets_skipped_reasons'] ?? []);
        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $message, array $context = []) => $message === '[TacticalSync] Skipped asset link — a staff unlink of this agent is recorded on this asset or on an asset merged into it, directly or through earlier merges'
                && $context === ['agent_id' => 'fixture-old-agent', 'asset_id' => $top->id])
            ->once();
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
