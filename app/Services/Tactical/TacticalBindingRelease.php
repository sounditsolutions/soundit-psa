<?php

namespace App\Services\Tactical;

use App\Models\Asset;

/**
 * Clears an asset's forward Tactical link and, unless the asset has a ninja_id
 * or level_id, its rmm_online, last_seen_at, last_user and last_boot_at. Shared
 * by rebind (the source, and a displaced target) and unlink.
 *
 * Tactical writes those four through syncDevices' per-run refresh and
 * refreshAssetBootTime; once the link is gone neither touches this asset again
 * (the not-seen sweep only writes tactical_assets). They stay when Ninja or
 * Level still maintain the row: those syncs write the same columns on their own
 * cadence. Litsrmm is not in that keep condition: LitsrmmAssetSyncService also
 * writes these fields, so for a Litsrmm-linked asset they are cleared here and
 * Litsrmm sets the ones it observes again on its next sync.
 */
final class TacticalBindingRelease
{
    public static function release(Asset $asset): void
    {
        $release = ['tactical_asset_id' => null];
        if ($asset->ninja_id === null && $asset->level_id === null) {
            // No longer observed is Unknown, not a permanent Offline / -30.
            $release += ['rmm_online' => null, 'last_seen_at' => null, 'last_user' => null, 'last_boot_at' => null];
        }
        $asset->update($release);
    }
}
