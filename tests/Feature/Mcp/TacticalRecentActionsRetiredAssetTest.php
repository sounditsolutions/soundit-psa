<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Services\Tactical\TacticalReadOnlyToolset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #8646: the client branch of tactical_list_recent_actions reads the client's live
 * assets plus every asset merged into them. A retired (soft-deleted) asset that was
 * never merged is neither, so its rows stay out of the client listing. Synthetic data.
 */
class TacticalRecentActionsRetiredAssetTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_listing_leaves_out_a_retired_never_merged_assets_rows(): void
    {
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical-api.example.test');
        Setting::setEncrypted('tactical_api_key', 'synthetic-tactical-key');

        $client = Client::factory()->create(['name' => 'Example Co', 'tactical_site_id' => 'Example Co|HQ']);
        $live = Asset::factory()->for($client)->create(['is_active' => true]);
        $retired = Asset::factory()->for($client)->create(['is_active' => false]);
        $retired->delete();
        $this->assertSoftDeleted('assets', ['id' => $retired->id]);
        $this->assertNull(Asset::withTrashed()->findOrFail($retired->id)->merged_into_asset_id, 'never merged');

        foreach ([[$live->id, 'tactical.reboot'], [$retired->id, 'tactical.shutdown']] as $i => [$assetId, $action]) {
            TacticalActionLog::create([
                'actor_label' => 'tech@example.test',
                'action_key' => $action,
                'agent_id' => 'agent-'.$i,
                'asset_id' => $assetId,
                'target_label' => 'DESK-EXAMPLE',
                'params' => [],
                'result_status' => 'ok',
                'correlation_id' => 'synthetic-retired-'.$i,
            ]);
        }

        $out = app(TacticalReadOnlyToolset::class)->execute('tactical_list_recent_actions', [], $client->id);

        $this->assertArrayNotHasKey('error', $out, json_encode($out));
        $this->assertSame(1, $out['count']);
        $this->assertSame(['tactical.reboot'], array_column($out['actions'], 'action'));
    }
}
