<?php

namespace App\Http\Controllers\Web;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AvatarService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    public function redirectToMicrosoft()
    {
        if (! config('services.microsoft.tenant')) {
            return redirect()->route('login')->withErrors([
                'sso' => 'Microsoft SSO is not configured. Set MICROSOFT_TENANT_ID in the environment.',
            ]);
        }

        return Socialite::driver('microsoft')->redirect();
    }

    public function handleMicrosoftCallback()
    {
        try {
            $microsoftUser = Socialite::driver('microsoft')->user();
        } catch (\Exception $e) {
            return redirect()->route('login')->withErrors([
                'sso' => 'Microsoft authentication failed. Please try again.',
            ]);
        }

        // Defense-in-depth: verify the token's tenant matches our configured tenant.
        // With a tenant configured, a token whose tenant id is missing or empty is
        // refused the same as one from another tenant.
        $expectedTenant = config('services.microsoft.tenant');
        $actualTenant = $microsoftUser->getRaw()['tid'] ?? null;

        if ($expectedTenant && (! is_string($actualTenant) || $actualTenant === '' || $actualTenant !== $expectedTenant)) {
            Log::warning('[Auth] Tenant ID missing or mismatched', [
                'expected' => $expectedTenant,
                'actual' => $actualTenant,
                'email' => $microsoftUser->getEmail(),
            ]);

            return redirect()->route('login')->withErrors([
                'sso' => 'Your Microsoft account is not authorized for this application.',
            ]);
        }

        // A sign-in refreshes name and Microsoft id. It sets a role only when it CREATES
        // the account: a first sign-in starts as Contractor, and an admin raises it by
        // hand. An existing account's role is never touched here, including a row another
        // request created first (firstOrCreate then returns it unchanged). is_contractor,
        // the time-pool flag, is not set and keeps its column default.
        $profile = [
            'name' => $microsoftUser->getName(),
            'microsoft_id' => $microsoftUser->getId(),
        ];
        $user = User::firstOrCreate(
            ['email' => $microsoftUser->getEmail()],
            $profile + ['role' => UserRole::Contractor],
        );
        if (! $user->wasRecentlyCreated) {
            $user->update($profile);
        }

        if (! $user->is_active) {
            Log::warning('[Auth] Inactive user attempted login', [
                'email' => $user->email,
                'user_id' => $user->id,
            ]);

            return redirect()->route('login')->withErrors([
                'sso' => 'Your account has been deactivated. Contact an administrator.',
            ]);
        }

        Auth::login($user, remember: true);

        // Fetch Entra ID profile photo in the background (after response is sent)
        if ($user->microsoft_id) {
            app()->terminating(function () use ($user) {
                app(AvatarService::class)->fetchEntraPhoto($user);
            });
        }

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
