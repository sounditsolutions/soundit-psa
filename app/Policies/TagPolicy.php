<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Tag;
use App\Models\User;

/**
 * Who may change the tag vocabulary (custom tags PR2).
 *
 *  - Any signed-in staff user may read it (/tags and /tags/{tag}).
 *  - Admin and Tech may create a tag, and choose its colour when they do.
 *  - Only Admin may rename, recolour, retire, reactivate or delete one.
 *
 * Linking a tag to a person, client or asset is NOT decided here: it needs the
 * Admin or Tech role and that record's own update permission (see EntityTagSyncRequest).
 */
class TagPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Tag $tag): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->hasRole(UserRole::Admin, UserRole::Tech);
    }

    public function rename(User $user, Tag $tag): bool
    {
        return $user->hasRole(UserRole::Admin);
    }

    public function recolour(User $user, Tag $tag): bool
    {
        return $user->hasRole(UserRole::Admin);
    }

    public function retire(User $user, Tag $tag): bool
    {
        return $user->hasRole(UserRole::Admin);
    }

    public function reactivate(User $user, Tag $tag): bool
    {
        return $user->hasRole(UserRole::Admin);
    }

    public function delete(User $user, Tag $tag): bool
    {
        return $user->hasRole(UserRole::Admin);
    }
}
