<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\Client;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\User;
use App\Services\AssetService;
use App\Services\AssetSources\SourcePanel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #8646 regression on a real MariaDB connection (the mariadb-lock-order CI job).
 * tactical_action_logs carries BEFORE UPDATE / BEFORE DELETE triggers there
 * (migration 2026_06_15_000002) that SIGNAL SQLSTATE 45000; SQLite has none, so
 * only this test sees an asset merge that writes the table. The merge must
 * succeed, leave the duplicate's row exactly as it was, and the survivor's
 * history (the helper and a real reader) must show it. Synthetic data only.
 */
class AssetMergeTacticalHistoryNativeTest extends TestCase
{
    use RefreshDatabase;

    public function test_merge_keeps_tactical_history_native_mariadb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Native append-only trigger on tactical_action_logs; runs only on a mariadb connection (#8646).');
        }
        Bus::fake();
        Http::preventStrayRequests();

        // The triggers under test exist on this connection.
        $triggers = array_column(DB::select(
            'select trigger_name as name from information_schema.triggers where event_object_schema = database() and event_object_table = ? order by trigger_name',
            ['tactical_action_logs'],
        ), 'name');
        $this->assertSame(['tactical_action_logs_no_delete', 'tactical_action_logs_no_update'], $triggers);

        $client = Client::factory()->create();
        $user = User::factory()->create();
        $survivor = Asset::factory()->for($client)->create(['hostname' => 'DESK-NATIVE-01', 'is_active' => true]);
        $duplicate = Asset::factory()->for($client)->create(['hostname' => 'DESK-NATIVE-01-DUP', 'is_active' => true]);
        TacticalAsset::create(['asset_id' => $survivor->id, 'agent_id' => 'agent-native-1', 'hostname' => 'DESK-NATIVE-01', 'synced_at' => now()]);
        $log = TacticalActionLog::create([
            'actor_label' => 'tech@example.test',
            'action_key' => 'tactical.reboot',
            'agent_id' => 'agent-native-dup',
            'asset_id' => $duplicate->id,
            'target_label' => 'DESK-NATIVE-01-DUP',
            'params' => ['reason' => 'synthetic'],
            'result_status' => 'ok',
            'correlation_id' => '00000000-0000-4000-8000-000000008646',
        ]);
        $before = (array) DB::table('tactical_action_logs')->where('id', $log->id)->first();

        $summary = app(AssetService::class)->mergeAssets($survivor, $duplicate, $user->id);

        // The merge went through.
        $this->assertSame(1, $summary['tactical_logs']);
        $tombstone = Asset::withTrashed()->findOrFail($duplicate->id);
        $this->assertSame($survivor->id, $tombstone->merged_into_asset_id);
        $this->assertNotNull($tombstone->deleted_at);

        // The row is unchanged: same id, same asset_id (the duplicate), every column.
        $after = (array) DB::table('tactical_action_logs')->where('id', $log->id)->first();
        $this->assertSame($before, $after);
        $this->assertSame($duplicate->id, (int) $after['asset_id']);
        $this->assertSame(1, DB::table('tactical_action_logs')->count());

        // The survivor's history shows it: through the helper and a real reader.
        $survivor = $survivor->fresh();
        $this->assertEqualsCanonicalizing([$survivor->id, $duplicate->id], $survivor->tacticalHistoryAssetIds());
        $activity = SourcePanel::build($survivor, 'tactical')['activity'];
        $this->assertSame(1, $activity['total']);
        $this->assertSame('tactical.reboot', $activity['rows'][0]['action']);
    }
}
