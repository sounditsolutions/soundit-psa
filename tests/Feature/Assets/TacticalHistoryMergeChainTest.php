<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\User;
use App\Services\AssetService;
use App\Services\AssetSources\SourcePanel;
use App\Services\Mcp\StaffTacticalActionToolExecutor;
use App\Services\Tactical\TacticalInsightService;
use App\Services\Tactical\TacticalReadOnlyToolset;
use App\Support\McpToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #8646: tactical_action_logs is append-only (MariaDB/MySQL triggers refuse an
 * UPDATE), so an asset merge leaves the duplicate's rows on the duplicate and
 * every asset-scoped reader finds them through Asset::tacticalHistoryAssetIds():
 * the asset plus every asset merged into it, through the whole chain, retired
 * duplicates included. Synthetic data only.
 */
class TacticalHistoryMergeChainTest extends TestCase
{
    use RefreshDatabase;

    private const LINKED_ONE = '1 Tactical action log stays on the duplicate and is shown in this asset\'s Tactical history.';

    private const LINKED_TWO = '2 Tactical action logs stay on the duplicate and are shown in this asset\'s Tactical history.';

    private const UNLINKED_ONE = '1 Tactical action log stays on the duplicate and will show in this asset\'s Tactical history once it is linked to a Tactical agent.';

    private const UNLINKED_TWO = '2 Tactical action logs stay on the duplicate and will show in this asset\'s Tactical history once it is linked to a Tactical agent.';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
    }

    private function client(): Client
    {
        return Client::factory()->create(['name' => 'Example Co', 'tactical_site_id' => 'Example Co|HQ']);
    }

    private function asset(Client $client, array $overrides = []): Asset
    {
        return Asset::factory()->for($client)->create(array_merge(['is_active' => true], $overrides));
    }

    /** Links $asset to a synthetic agent both ways, on the client's mapped site. */
    private function link(Asset $asset, string $agentId): Asset
    {
        $agent = TacticalAsset::create([
            'asset_id' => $asset->id,
            'agent_id' => $agentId,
            'hostname' => $asset->hostname,
            'client_name' => 'Example Co',
            'site_name' => 'HQ',
            'status' => 'online',
            'synced_at' => now(),
        ]);
        $asset->update(['tactical_asset_id' => $agent->id]);

        return $asset->fresh();
    }

    private function logRow(int $assetId, string $actionKey = 'tactical.reboot', string $agentId = 'agent-old'): TacticalActionLog
    {
        return TacticalActionLog::create([
            'actor_label' => 'tech@example.test',
            'action_key' => $actionKey,
            'agent_id' => $agentId,
            'asset_id' => $assetId,
            'target_label' => 'DESK-EXAMPLE',
            'params' => [],
            'result_status' => 'ok',
            'correlation_id' => 'synthetic-'.(++$this->seq),
        ]);
    }

    /** Sets merged_into_asset_id directly (and soft-deletes), as a finished merge leaves it. */
    private function markMerged(Asset $duplicate, Asset $into): void
    {
        DB::table('assets')->where('id', $duplicate->id)->update([
            'merged_into_asset_id' => $into->id,
            'is_active' => false,
            'deleted_at' => now(),
        ]);
    }

    private function merge(Asset $survivor, Asset $duplicate): array
    {
        return app(AssetService::class)->mergeAssets($survivor->fresh(), Asset::withTrashed()->findOrFail($duplicate->id), User::factory()->create()->id);
    }

    /** @return array<string, mixed> every column of the row, as stored */
    private function rawRow(int $id): array
    {
        return (array) DB::table('tactical_action_logs')->where('id', $id)->first();
    }

    // -- the helper ----------------------------------------------------------

    public function test_helper_returns_only_the_asset_itself_when_nothing_was_merged_into_it(): void
    {
        $client = $this->client();
        $asset = $this->asset($client);
        $this->asset($client); // an unrelated asset of the same client

        $this->assertSame([$asset->id], $asset->tacticalHistoryAssetIds());
    }

    public function test_helper_includes_a_merged_duplicate_that_is_retired(): void
    {
        $client = $this->client();
        $survivor = $this->asset($client);
        $duplicate = $this->asset($client);
        $this->merge($survivor, $duplicate);

        $this->assertSoftDeleted('assets', ['id' => $duplicate->id]);
        $this->assertEqualsCanonicalizing([$survivor->id, $duplicate->id], $survivor->fresh()->tacticalHistoryAssetIds());
    }

    public function test_helper_follows_the_whole_chain_and_leaves_out_unrelated_assets(): void
    {
        $client = $this->client();
        $a = $this->asset($client);
        $b = $this->asset($client);
        $c = $this->asset($client);
        $sibling = $this->asset($client);
        $otherClientAsset = Asset::factory()->create();

        $this->merge($b, $a); // A merged into B
        $this->merge($c, $b); // then B merged into C

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $c->fresh()->tacticalHistoryAssetIds());
        // A retired asset reads its own subtree only, never its survivor's.
        $this->assertEqualsCanonicalizing([$a->id, $b->id], Asset::withTrashed()->findOrFail($b->id)->tacticalHistoryAssetIds());
        $this->assertSame([$a->id], Asset::withTrashed()->findOrFail($a->id)->tacticalHistoryAssetIds());
        $this->assertSame([$sibling->id], $sibling->tacticalHistoryAssetIds());
        $this->assertSame([$otherClientAsset->id], $otherClientAsset->tacticalHistoryAssetIds());

        // Fan-in: a second duplicate that is itself a chain (E into D, D into C).
        $d = $this->asset($client);
        $e = $this->asset($client);
        $this->merge($d, $e);
        $this->merge($c, $d);
        $all = [$a->id, $b->id, $c->id, $d->id, $e->id];
        $this->assertEqualsCanonicalizing($all, $c->fresh()->tacticalHistoryAssetIds());
        $this->assertEqualsCanonicalizing($all, Asset::tacticalHistoryAssetIdsFor([$c->id]));
    }

    public function test_helper_terminates_on_a_cycle(): void
    {
        // mergeAssets refuses to make one (a merged-away row cannot survive), so a
        // cycle can only come from a hand edit; the visited set must still stop it.
        $client = $this->client();
        $a = $this->asset($client);
        $b = $this->asset($client);
        $this->markMerged($a, $b);
        $this->markMerged($b, $a);

        $ids = Asset::withTrashed()->findOrFail($a->id)->tacticalHistoryAssetIds();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
        $this->assertCount(2, $ids, 'each id once');
    }

    // -- the merge ------------------------------------------------------------

    public function test_merge_leaves_the_duplicates_rows_unchanged_and_counts_them(): void
    {
        $client = $this->client();
        $survivor = $this->asset($client, ['hostname' => 'WS-01']);
        $duplicate = $this->asset($client, ['hostname' => 'WS-01-DUP']);
        $row = $this->logRow($duplicate->id);
        $this->logRow($survivor->id, 'tactical.run_script', 'agent-new');
        $before = $this->rawRow($row->id);

        $summary = $this->merge($survivor, $duplicate);

        $this->assertSame($before, $this->rawRow($row->id), 'every column of the duplicate\'s row unchanged');
        $this->assertSame($duplicate->id, (int) $this->rawRow($row->id)['asset_id']);
        $this->assertSame(1, $summary['tactical_logs'], 'the duplicate\'s rows, not the survivor\'s');
        $this->assertSame(2, TacticalActionLog::whereIn('asset_id', $survivor->fresh()->tacticalHistoryAssetIds())->count());

        // Neither asset has a Tactical link, so no survivor-page reader shows the row yet.
        $note = (string) $survivor->fresh()->notes;
        $this->assertStringContainsString(self::UNLINKED_ONE, $note);
        $this->assertStringNotContainsString('shown in this asset', $note);
        $this->assertStringNotContainsString('Moved: 1 Tactical', $note);
    }

    public function test_merge_summary_counts_the_duplicates_rows_in_the_plural_and_the_web_flash_says_they_stay(): void
    {
        $client = $this->client();
        $survivor = $this->asset($client, ['hostname' => 'WS-02']);
        $duplicate = $this->asset($client, ['hostname' => 'WS-02-DUP']);
        $this->logRow($duplicate->id);
        $this->logRow($duplicate->id, 'tactical.run_script');
        foreach (range(1, 3) as $i) {
            $this->logRow($survivor->id, 'tactical.run_script', 'agent-new');
        }

        $response = $this->actingAs(User::factory()->create())
            ->post(route('assets.merge', $survivor), ['duplicate_id' => $duplicate->id]);

        $response->assertSessionHas('success');
        $flash = (string) session('success');
        // Neither asset is linked: the unlinked sentence, in the flash and the note.
        $this->assertStringContainsString(self::UNLINKED_TWO, $flash);
        $this->assertStringNotContainsString('shown in this asset', $flash);
        $this->assertStringNotContainsString('Moved 2 Tactical', $flash);
        $this->assertSame(2, TacticalActionLog::where('asset_id', $duplicate->id)->count());
        $this->assertStringContainsString(self::UNLINKED_TWO, (string) $survivor->fresh()->notes);
    }

    // -- the sentence follows the survivor's Tactical link at the end of the merge --

    public function test_note_says_shown_when_the_survivor_is_linked(): void
    {
        $client = $this->client();
        $survivor = $this->link($this->asset($client, ['hostname' => 'WS-03']), 'agent-ws03');
        $duplicate = $this->asset($client, ['hostname' => 'WS-03-DUP']);
        $this->logRow($duplicate->id);

        $this->merge($survivor, $duplicate);

        $note = (string) $survivor->fresh()->notes;
        $this->assertStringContainsString(self::LINKED_ONE, $note);
        $this->assertStringNotContainsString('once it is linked', $note);
    }

    public function test_flash_and_note_say_shown_in_the_plural_when_the_survivor_is_linked(): void
    {
        $client = $this->client();
        $survivor = $this->link($this->asset($client, ['hostname' => 'WS-04']), 'agent-ws04');
        $duplicate = $this->asset($client, ['hostname' => 'WS-04-DUP']);
        $this->logRow($duplicate->id);
        $this->logRow($duplicate->id, 'tactical.run_script');

        $this->actingAs(User::factory()->create())
            ->post(route('assets.merge', $survivor), ['duplicate_id' => $duplicate->id])
            ->assertSessionHas('success');

        $flash = (string) session('success');
        $this->assertStringContainsString(self::LINKED_TWO, $flash);
        $this->assertStringNotContainsString('once it is linked', $flash);
        $this->assertStringContainsString(self::LINKED_TWO, (string) $survivor->fresh()->notes);
    }

    public function test_a_tactical_link_carried_from_the_duplicate_makes_note_and_flash_say_shown(): void
    {
        // The duplicate holds the agent, the survivor none: the merge repoints the
        // agent's detail row (and carries tactical_asset_id) to the survivor, so the
        // survivor ends the merge linked and its readers show the duplicate's rows.
        $client = $this->client();
        $survivor = $this->asset($client, ['hostname' => 'WS-05']);
        $duplicate = $this->link($this->asset($client, ['hostname' => 'WS-05-DUP']), 'agent-ws05');
        $this->logRow($duplicate->id);
        $this->assertNull($survivor->fresh()->tacticalAsset, 'survivor starts unlinked');

        $this->actingAs(User::factory()->create())
            ->post(route('assets.merge', $survivor), ['duplicate_id' => $duplicate->id])
            ->assertSessionHas('success');

        $this->assertNotNull($survivor->fresh()->tacticalAsset, 'the link carried to the survivor');
        $flash = (string) session('success');
        $this->assertStringContainsString(self::LINKED_ONE, $flash);
        $this->assertStringContainsString(self::LINKED_ONE, (string) $survivor->fresh()->notes);
        // And the readers do show it.
        $this->assertSame(1, SourcePanel::build($survivor->fresh(), 'tactical')['activity']['total']);
    }

    public function test_helper_reads_the_link_fresh_not_off_the_instance_it_is_given(): void
    {
        $client = $this->client();
        $survivor = $this->asset($client);
        $stale = $survivor->fresh();
        $stale->load('tacticalAsset'); // relation cached as null
        $this->assertNull($stale->tacticalAsset);
        $this->link($survivor, 'agent-fresh'); // linked after the instance was loaded

        $this->assertSame(' '.self::LINKED_ONE, AssetService::tacticalLogsKeptSentence(1, $stale));

        $unlinked = $this->asset($client);
        $this->assertSame(' '.self::UNLINKED_TWO, AssetService::tacticalLogsKeptSentence(2, $unlinked));
    }

    public function test_merge_tool_descriptions_and_the_confirm_text_carry_the_link_condition(): void
    {
        $ruled = 'Tactical action history stays recorded on the retired duplicate and is read through the survivor\'s Tactical history while the survivor has a Tactical link. The duplicate is retired with a tombstone.';
        foreach ([McpToolRegistry::mergeAssetTool(), McpToolRegistry::proposeAssetMergeTool()] as $tool) {
            $this->assertStringContainsString($ruled, $tool['description'], $tool['name']);
            $this->assertSame(1, substr_count($tool['description'], 'The duplicate is retired with a tombstone.'), $tool['name']);
        }

        $client = $this->client();
        $survivor = $this->asset($client, ['hostname' => 'WS-06']);
        $this->asset($client, ['hostname' => 'WS-06']); // a merge candidate, so the modal renders
        $html = $this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $survivor))->assertOk()->getContent();

        $this->assertStringContainsString(
            'its Tactical action history stays recorded on the selected asset and shows in this asset\'s Tactical history while this asset is linked to a Tactical agent.',
            preg_replace('/\s+/', ' ', $html),
        );
    }

    public function test_merge_with_no_tactical_rows_says_nothing_about_them(): void
    {
        $client = $this->client();
        $survivor = $this->asset($client);
        $duplicate = $this->asset($client);
        $this->logRow($survivor->id);

        $summary = $this->merge($survivor, $duplicate);

        $this->assertSame(0, $summary['tactical_logs']);
        $this->assertStringNotContainsString('Tactical action log', (string) $survivor->fresh()->notes);
        $this->assertSame('', AssetService::tacticalLogsKeptSentence(0, $survivor));
    }

    // -- the readers: each shows a merged duplicate's rows on the survivor -----

    private function configureTactical(): void
    {
        Setting::setValue('tactical_api_url', 'https://tactical-api.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-tactical-key');
    }

    /**
     * C <- B <- A (A merged into B, B into C), each with its own log row before
     * its merge; C is linked to a live agent. Returns [C, B, A, unrelated].
     *
     * @return array{0: Asset, 1: Asset, 2: Asset, 3: Asset}
     */
    private function mergedChain(): array
    {
        $client = $this->client();
        $a = $this->asset($client, ['hostname' => 'DESK-A']);
        $b = $this->asset($client, ['hostname' => 'DESK-B']);
        $c = $this->link($this->asset($client, ['hostname' => 'DESK-C']), 'agent-c');
        $unrelated = $this->link($this->asset($client, ['hostname' => 'DESK-X']), 'agent-x');
        $this->logRow($a->id, 'tactical.reboot', 'agent-a');
        $this->logRow($b->id, 'tactical.shutdown', 'agent-b');
        $this->logRow($c->id, 'tactical.run_script', 'agent-c');
        $this->logRow($unrelated->id, 'tactical.recover', 'agent-x');
        $this->merge($b, $a);
        $this->merge($c, $b);

        return [$c->fresh(), Asset::withTrashed()->findOrFail($b->id), Asset::withTrashed()->findOrFail($a->id), $unrelated];
    }

    public function test_asset_page_action_total_counts_the_merged_chain(): void
    {
        $this->configureTactical();
        [$c] = $this->mergedChain();

        $html = $this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $c))->assertOk()->getContent();

        // AssetController::tacticalActionTotal (Overview link) and SourcePanel (panel).
        $this->assertStringContainsString('Recent actions (3) · View in Sources', $html);
        $this->assertSame(3, substr_count($html, 'data-activity-row'));
    }

    public function test_source_panel_activity_lists_and_counts_the_merged_chain(): void
    {
        [$c, , , $unrelated] = $this->mergedChain();

        $activity = SourcePanel::build($c, 'tactical')['activity'];

        $this->assertSame(3, $activity['total']);
        $this->assertEqualsCanonicalizing(
            ['tactical.reboot', 'tactical.shutdown', 'tactical.run_script'],
            array_column($activity['rows'], 'action'),
        );
        $this->assertSame(1, SourcePanel::build($unrelated, 'tactical')['activity']['total']);
    }

    public function test_insight_recent_actions_list_the_merged_chain(): void
    {
        [$c] = $this->mergedChain();

        $insight = app(TacticalInsightService::class)->forAsset($c);

        $this->assertEqualsCanonicalizing(
            ['tactical.reboot', 'tactical.shutdown', 'tactical.run_script'],
            array_column($insight->recentActions, 'action'),
        );
    }

    public function test_cooldown_counts_a_merged_duplicates_recent_action(): void
    {
        [$c, , , $unrelated] = $this->mergedChain();
        $executor = app(StaffTacticalActionToolExecutor::class);
        $cooldown = new \ReflectionMethod($executor, 'cooldownActive');

        // tactical.reboot was logged on A only; A is merged (through B) into C.
        $this->assertTrue($cooldown->invoke($executor, 'tactical_reboot_device', $c, null, 3600));
        $this->assertFalse($cooldown->invoke($executor, 'tactical_reboot_device', $unrelated, null, 3600));
        // Every shipped cooldown is 0, which short-circuits before the read.
        $this->assertFalse($cooldown->invoke($executor, 'tactical_reboot_device', $c, null, 0));
    }

    public function test_list_recent_actions_for_a_device_reads_the_merged_chain(): void
    {
        $this->configureTactical();
        [$c, , , $unrelated] = $this->mergedChain();

        $out = app(TacticalReadOnlyToolset::class)->execute('tactical_list_recent_actions', ['asset_id' => $c->id], $c->client_id);

        $this->assertArrayNotHasKey('error', $out, json_encode($out));
        $this->assertSame(3, $out['count']);
        $this->assertEqualsCanonicalizing(['tactical.reboot', 'tactical.shutdown', 'tactical.run_script'], array_column($out['actions'], 'action'));
    }

    public function test_list_recent_actions_for_the_client_includes_merged_duplicates(): void
    {
        $this->configureTactical();
        [$c] = $this->mergedChain();
        $foreign = $this->asset(Client::factory()->create());
        $this->logRow($foreign->id, 'tactical.reboot', 'agent-foreign');

        $out = app(TacticalReadOnlyToolset::class)->execute('tactical_list_recent_actions', [], $c->client_id);

        $this->assertArrayNotHasKey('error', $out, json_encode($out));
        $this->assertSame(4, $out['count']);
        $this->assertEqualsCanonicalizing(['tactical.reboot', 'tactical.shutdown', 'tactical.run_script', 'tactical.recover'], array_column($out['actions'], 'action'));
    }
}
