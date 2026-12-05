<?php

namespace App\Services\Tactical;

use App\Models\Asset;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Releases an asset's Tactical binding in both directions, locally only.
 *
 * No vendor call. The agent row is kept, the asset is not retired, and tickets,
 * notes and check results stay where they are. With both back-links cleared, the
 * next device sync may adopt this asset for a DIFFERENT unlinked agent that
 * reports the same hostname (linkOrCreateAsset only adopts live assets whose
 * tactical_asset_id is NULL), which is how a reinstalled machine's new agent
 * reaches its old record. The agent unlinked here is never re-adopted by that
 * asset's automatic paths, however many unlinks follow: see isAgentBarredFrom().
 * A retired asset is never adopted by the sync until it is restored.
 */
class TacticalAssetUnlinkService
{
    public const REASON_MAX = 500;

    public const ACTION_KEY = 'tactical.unlink_asset';

    /**
     * Whether staff unlinked this Tactical agent from this asset, so that no
     * automatic path may link the two again.
     *
     * The rule: the agent is barred from the asset if ANY tactical.unlink_asset
     * row names that agent for that asset. Every unlink adds a bar and none is
     * ever lifted here: unlinking a different agent from the same asset later
     * bars that agent too, and the earlier one stays barred. A row for another
     * asset, or naming another agent, does not bar this pair. A merge does not
     * drop a bar (#8646): the rows of every asset merged into this one, through
     * the whole chain, count as this asset's rows, read through
     * Asset::tacticalHistoryAssetIdsFor() like every other asset-scoped read of
     * tactical_action_logs. A bar on a merged-away duplicate therefore bars the
     * same agent from the survivor. This makes an
     * unlink one-way for that agent on that asset; nothing here puts a mistaken
     * unlink back (tactical_action_logs is append-only, so an undo would have
     * to lift the bar by a new row).
     *
     * Callers, one rule in one place: TacticalDeviceSyncService::linkOrCreateAsset
     * (refuses the adoption and counts it as unlinked_by_staff) and
     * AssetController::toggleCometBackup / toggleServosityBackup (skip a barred
     * agent while auto-linking by hostname, and go on to a later matching agent
     * in the list, if any).
     *
     * The query is an exists() on asset_id (the merge chain's id list),
     * action_key and agent_id. On MariaDB
     * asset_id carries the index InnoDB creates for its foreign key
     * (migration 2026_06_15_000002); action_key and agent_id have their own.
     */
    public static function isAgentBarredFrom(int $assetId, string $agentId): bool
    {
        return TacticalActionLog::query()
            ->whereIn('asset_id', Asset::tacticalHistoryAssetIdsFor([$assetId]))
            ->where('action_key', self::ACTION_KEY)
            ->where('agent_id', $agentId)
            ->exists();
    }

    /** @return array{success: true, asset_id: int, agent_id: string|null, audit_id: int} */
    public function unlink(int $assetId, int $clientId, string $actorLabel, string $reason): array
    {
        return DB::transaction(function () use ($assetId, $clientId, $actorLabel, $reason) {
            // Same serialization key as discovery's linkOrCreateAsset and as
            // rebind: lock the client before reading either direction.
            if (! DB::table('clients')->where('id', $clientId)->lockForUpdate()->first()) {
                $this->refuse('A current client is required.');
            }
            $asset = Asset::withTrashed()->whereKey($assetId)->lockForUpdate()->first();
            if (! $asset || $asset->client_id !== $clientId) {
                $this->refuse('The asset must belong to this client.');
            }
            if ($asset->tactical_asset_id === null) {
                $this->refuse('This asset is not linked to a Tactical agent.');
            }
            $agent = TacticalAsset::whereKey($asset->tactical_asset_id)->lockForUpdate()->first();
            if (! $agent || $agent->asset_id !== $assetId
                || TacticalAsset::where('asset_id', $assetId)->whereKeyNot($agent->id)->exists()
                || Asset::withTrashed()->where('tactical_asset_id', $agent->id)->whereKeyNot($assetId)->exists()) {
                $this->refuse('The current binding is missing or inconsistent; reconcile it first.');
            }
            if (trim($actorLabel) === '') {
                $this->refuse('An authenticated audit actor is required.');
            }
            $reason = trim($reason);
            if ($reason === '') {
                $this->refuse('A reason is required.', 'reason');
            }
            if (mb_strlen($reason) > self::REASON_MAX) {
                $this->refuse('The reason may not be longer than '.self::REASON_MAX.' characters.', 'reason');
            }

            // Both back-links and the audit commit together; an audit failure
            // rolls the unlink back rather than leave it unrecorded.
            TacticalBindingRelease::release($asset);
            $agent->update(['asset_id' => null]);
            $log = TacticalActionLog::create([
                'actor_label' => $actorLabel,
                'action_key' => self::ACTION_KEY,
                'agent_id' => $agent->agent_id,
                'asset_id' => $assetId,
                'target_label' => 'Asset #'.$assetId,
                'params' => ['asset_id' => $assetId, 'reason' => $reason],
                'result_status' => 'success',
                'correlation_id' => (string) Str::uuid(),
            ]);

            return ['success' => true, 'asset_id' => $assetId, 'agent_id' => $agent->agent_id, 'audit_id' => $log->id];
        });
    }

    private function refuse(string $message, string $key = 'binding'): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
