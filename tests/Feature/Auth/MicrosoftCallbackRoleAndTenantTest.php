<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Manager\OAuth2\User as SocialiteUser;
use Tests\TestCase;

/**
 * The Microsoft sign-in callback: a first sign-in creates a non-admin
 * (Contractor) account, an existing account's role is never changed by a
 * sign-in, and a token whose tenant id is missing, empty or foreign is refused
 * while a tenant is configured. Synthetic identities only.
 *
 * These cases stub the provider, so the id_token they hand the controller is
 * unsigned and never validated: they pin the controller's role and tenant
 * rules only. MicrosoftCallbackRealProviderTest drives the real provider,
 * signature and all.
 */
class MicrosoftCallbackRoleAndTenantTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '00000000-0000-4000-8000-00000000000a';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        config(['services.microsoft.tenant' => self::TENANT]);
    }

    /**
     * The provider's user carries the token response; the tenant id is a claim
     * of its id_token, never of the raw profile.
     *
     * @param  array<string, mixed>  $claims
     */
    private function fakeMicrosoftUser(string $email, array $claims): void
    {
        $segment = fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');
        $user = (new SocialiteUser)->setRaw([])->map([
            'id' => 'synthetic-oid-'.md5($email),
            'name' => 'Synthetic Person',
            'email' => $email,
        ]);
        $user->setAccessTokenResponseBody([
            'access_token' => 'synthetic-access-token',
            'id_token' => $segment(['alg' => 'none']).'.'.$segment($claims).'.',
        ]);
        Socialite::shouldReceive('driver->user')->andReturn($user);
    }

    private function signInCallback()
    {
        return $this->get('/auth/microsoft/callback');
    }

    public function test_first_sign_in_creates_a_contractor_role_account_without_the_time_pool_flag(): void
    {
        $this->fakeMicrosoftUser('new.person@example.test', ['tid' => self::TENANT]);

        $this->signInCallback();

        $user = User::where('email', 'new.person@example.test')->sole();
        $this->assertSame(UserRole::Contractor, $user->role);
        $this->assertFalse($user->isAdmin());
        $this->assertFalse($user->is_contractor, 'a new account joins no contractor time pool');
        $this->assertTrue($user->is_active);
        $this->assertSame('Synthetic Person', $user->name);
    }

    public function test_existing_admin_signing_in_stays_admin_and_profile_is_refreshed(): void
    {
        $admin = User::factory()->create(['email' => 'admin.person@example.test', 'role' => UserRole::Admin, 'name' => 'Old Name']);
        $this->fakeMicrosoftUser('admin.person@example.test', ['tid' => self::TENANT]);

        $this->signInCallback()->assertRedirect(route('dashboard'));

        $fresh = $admin->fresh();
        $this->assertSame(UserRole::Admin, $fresh->role);
        $this->assertSame('Synthetic Person', $fresh->name);
        $this->assertSame('synthetic-oid-'.md5('admin.person@example.test'), $fresh->microsoft_id);
        $this->assertAuthenticatedAs($fresh);
    }

    /** @return array<string, array{UserRole}> */
    public static function nonAdminRoles(): array
    {
        return [
            'tech' => [UserRole::Tech],
            'billing' => [UserRole::Billing],
            'contractor' => [UserRole::Contractor],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonAdminRoles')]
    public function test_existing_non_admin_role_is_unchanged_by_sign_in(UserRole $role): void
    {
        $email = $role->value.'.person@example.test';
        $user = User::factory()->create(['email' => $email, 'role' => $role, 'is_contractor' => false]);
        $this->fakeMicrosoftUser($email, ['tid' => self::TENANT]);

        $this->signInCallback()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame($role, $user->fresh()->role, $role->value.' must not change on sign-in');
        $this->assertFalse($user->fresh()->is_contractor);
    }

    public function test_missing_tenant_id_is_refused_without_login_or_account(): void
    {
        $this->assertTenantRefused([]);
    }

    public function test_empty_tenant_id_is_refused_without_login_or_account(): void
    {
        $this->assertTenantRefused(['tid' => '']);
    }

    public function test_whitespace_padded_tenant_id_is_refused_without_login_or_account(): void
    {
        $this->assertTenantRefused(['tid' => ' '.self::TENANT.' ']);
    }

    public function test_whitespace_only_tenant_id_is_refused_without_login_or_account(): void
    {
        $this->assertTenantRefused(['tid' => '   ']);
    }

    public function test_foreign_tenant_id_is_still_refused(): void
    {
        $this->assertTenantRefused(['tid' => '00000000-0000-4000-8000-00000000000b']);
    }

    public function test_missing_tenant_id_does_not_log_in_an_existing_admin(): void
    {
        $admin = User::factory()->create(['email' => 'admin.person@example.test', 'role' => UserRole::Admin]);
        Log::spy();
        $this->fakeMicrosoftUser('admin.person@example.test', []);

        $this->signInCallback()->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertGuest();
        $this->assertNull($admin->fresh()->microsoft_id);
    }

    /** @param  array<string, mixed>  $claims */
    private function assertTenantRefused(array $claims): void
    {
        Log::spy();
        $this->fakeMicrosoftUser('outsider@example.test', $claims);

        $response = $this->signInCallback();

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['sso' => 'Your Microsoft account is not authorized for this application.']);
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'outsider@example.test']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'Tenant ID'))->once();
    }
}
