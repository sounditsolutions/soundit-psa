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
 * reaches its old record. The agent unlinked here is not re-adopted: see
 * barredAgentFor(). A retired asset is never adopted by the sync until it is
 * restored.
 */
class TacticalAssetUnlinkService
{
    public const REASON_MAX = 500;

    public const ACTION_KEY = 'tactical.unlink_asset';

    /**
     * The Tactical agent_id that may not be linked to this asset again by an
     * automatic path, or null when none is barred.
     *
     * The rule: only the MOST RECENT tactical.unlink_asset row for the asset
     * counts (highest id), and it bars only the agent it names. A later unlink
     * of a different agent on the same asset replaces the bar: the earlier
     * agent is no longer barred and the newly unlinked one is. This makes an
     * unlink one-way for that agent; nothing here puts a mistaken unlink back.
     *
     * Callers, one rule in one place: TacticalDeviceSyncService::linkOrCreateAsset
     * (refuses the adoption and counts it as unlinked_by_staff) and
     * AssetController::toggleCometBackup / toggleServosityBackup (skip the barred
     * agent while auto-linking by hostname, and go on to a later matching agent
     * in the list, if any).
     *
     * The query filters on asset_id and action_key and orders by id. On MariaDB
     * asset_id carries the index InnoDB creates for its foreign key
     * (migration 2026_06_15_000002); action_key has its own index.
     */
    public static function barredAgentFor(int $assetId): ?string
    {
        $agentId = TacticalActionLog::query()
            ->where('asset_id', $assetId)
            ->where('action_key', self::ACTION_KEY)
            ->orderByDesc('id')
            ->value('agent_id');

        return $agentId === null ? null : (string) $agentId;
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
