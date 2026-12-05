<?php

namespace App\Services\Tactical;

use App\Models\Asset;

/**
 * Clears an asset's forward Tactical link and the observations only that link
 * kept current. Shared by rebind (the source, and a displaced target) and unlink.
 *
 * rmm_online/last_seen_at/last_user are written by syncDevices' per-run refresh
 * and last_boot_at by refreshAssetBootTime. Once the link is gone neither touches
 * this asset again (the not-seen sweep only writes tactical_assets), so leaving
 * them would assert another agent's connectivity and logged-in user with no
 * writer left to correct it. They stay when Ninja or Level still maintain the
 * row: those syncs write the same columns on their own cadence.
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
