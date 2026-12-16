<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Who may APPROVE a staged action in the technician cockpit: an active
 * administrator, and nobody else.
 *
 * Used by every cockpit approve route (staged technician runs, the intake
 * merge, and the phone-call resolution, phone-call action, time-entry billing,
 * time-entry move and email resolution proposals), and by the approve() bodies
 * of the proposal services that re-check their caller.
 *
 * The user is re-read from the database, so a role change or a deactivation
 * takes effect on the next request even if the session still holds the old
 * model.
 *
 * DENY is not decided here: the proposal denies keep their own services'
 * canApprove() check, which also admits an active technician.
 */
final class StagedApprover
{
    public static function allows(?User $user): bool
    {
        if ($user === null || $user->getKey() === null) {
            return false;
        }

        $current = User::query()->find($user->getKey());

        return $current !== null
            && $current->is_active === true
            && $current->role === UserRole::Admin;
    }
}
