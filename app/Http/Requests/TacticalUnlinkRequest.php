<?php

namespace App\Http\Requests;

use App\Models\Asset;
use App\Models\User;
use App\Services\Tactical\TacticalAssetUnlinkService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Unlinking a Tactical agent from an asset (POST /assets/{asset}/tactical/unlink).
 *
 * Who may do it: whoever may edit the asset. The 'unlink-tactical-asset' ability
 * (registered in AppServiceProvider) answers with the asset's own update request,
 * AssetUpdateRequest::authorize(), as EntityTagSyncRequest does for tags, so a
 * rule added there reaches this action too. The view's button asks the same
 * ability, and the route sits in the same middleware group as assets.update.
 */
class TacticalUnlinkRequest extends FormRequest
{
    public const ABILITY = 'unlink-tactical-asset';

    public function authorize(): bool
    {
        $asset = $this->route('asset');

        return $asset instanceof Asset && Gate::forUser($this->user())->allows(self::ABILITY, $asset);
    }

    /** The asset edit permission: AssetUpdateRequest::authorize() for this user. */
    public static function mayEditAsset(User $user): bool
    {
        $delegate = new AssetUpdateRequest;
        $delegate->setContainer(app());
        $delegate->setUserResolver(fn () => $user);

        return (bool) app()->call([$delegate, 'authorize']);
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.TacticalAssetUnlinkService::REASON_MAX],
        ];
    }
}
