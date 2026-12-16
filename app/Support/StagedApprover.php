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
 * The user is re-read from the database, so the check uses the role and
 * active flag stored now, not those of the User object the caller passes
 * (which may have been loaded earlier in the same request or job).
 *
 * DENY is not decided here. The proposal denies use a canApprove() check that
 * also admits an active technician: the phone-call resolution and email
 * resolution denies call their own service's canApprove(); the phone-call
 * action, time-entry billing and time-entry move denies all call
 * PhoneCallActionService::canApprove().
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
