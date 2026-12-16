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

        // Defense-in-depth: the tenant id is the tid claim of the id_token in the token
        // response; the raw profile (Graph /me) has no tid. The provider attaches that
        // token response to the user in the user() call above, and in that same call it
        // validates a non-empty id_token: the signature against the key set named by the
        // configured tenant's discovery document, the issuer, the audience and expiry. A
        // validation failure raised as an exception is answered above; any other error
        // ends the request as a server error, with no session and no account. The payload
        // is therefore decoded here without a second check. An id_token the provider did
        // not validate carries no accepted tenant id here: it has no payload segment to
        // read. With a tenant configured, a missing id_token, or a tenant id that is
        // missing, empty, not a string or another tenant's, is refused.
        $expectedTenant = config('services.microsoft.tenant');
        $tokenResponse = $microsoftUser->accessTokenResponseBody ?? null;
        $idToken = is_array($tokenResponse) ? ($tokenResponse['id_token'] ?? null) : null;
        $actualTenant = null;
        if (is_string($idToken) && substr_count($idToken, '.') === 2) {
            $payload = base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/'), true);
            $claims = is_string($payload) ? json_decode($payload, true) : null;
            $actualTenant = is_array($claims) ? ($claims['tid'] ?? null) : null;
        }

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
