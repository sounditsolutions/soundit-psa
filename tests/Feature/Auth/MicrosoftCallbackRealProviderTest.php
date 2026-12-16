<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Firebase\JWT\JWT;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * The Microsoft sign-in callback through the real vendored provider. Only its
 * HTTP transport is replaced: a Guzzle handler answers the token endpoint, the
 * Graph profile, the tenant's discovery document and its key set, all
 * synthetic. Tokens are signed with an RSA key generated per test, so the
 * provider's own id_token validation (signature, issuer, audience, expiry)
 * runs exactly as it does in production.
 */
class MicrosoftCallbackRealProviderTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '00000000-0000-4000-8000-00000000000a';

    private const FOREIGN_TENANT = '00000000-0000-4000-8000-00000000000b';

    private const CLIENT_ID = '00000000-0000-4000-8000-0000000000c1';

    private const KID = 'synthetic-key-1';

    private const STATE = 'synthetic-state';

    private const EMAIL = 'admin.person@example.test';

    /** @var \OpenSSLAsymmetricKey */
    private $signingKey;

    /** @var array<string, mixed>|null */
    private ?array $tokenResponse = null;

    /** @var list<string> */
    private array $requested = [];

    /**
     * Extra fields on the synthetic Graph profile. Graph's /me carries no tid; a
     * test sets one here to prove the controller never reads it from the profile.
     *
     * @var array<string, mixed>
     */
    private array $profileExtra = [];

    /**
     * The issuer the synthetic discovery document publishes. A tenant-specific
     * document names the tenant; the multi-tenant shape carries the {tenantid}
     * placeholder, which the provider fills with the token's own tid. Under that
     * shape the foreign-tenant refusal under test is the controller's.
     */
    private string $discoveryIssuer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();

        $this->signingKey = $this->newRsaKey();
        $this->discoveryIssuer = self::issuer(self::TENANT);

        config([
            'services.microsoft.client_id' => self::CLIENT_ID,
            'services.microsoft.client_secret' => 'synthetic-secret',
            'services.microsoft.redirect' => 'https://psa.example.test/auth/microsoft/callback',
            'services.microsoft.tenant' => self::TENANT,
            'services.microsoft.guzzle' => ['handler' => HandlerStack::create(fn (RequestInterface $request) => $this->answer($request))],
        ]);
    }

    private function newRsaKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertNotFalse($key);

        return $key;
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function issuer(string $tenant): string
    {
        return 'https://login.microsoftonline.com/'.$tenant.'/v2.0';
    }

    /**
     * An id_token as the tenant would issue it, signed with the given key.
     *
     * @param  array<string, mixed>  $overrides  claims to replace; a null value removes the claim
     */
    private function idToken(array $overrides = [], ?\OpenSSLAsymmetricKey $key = null): string
    {
        $tenant = array_key_exists('tid', $overrides) && is_string($overrides['tid']) ? $overrides['tid'] : self::TENANT;
        $claims = array_merge([
            'aud' => self::CLIENT_ID,
            'iss' => self::issuer($tenant),
            'iat' => time() - 60,
            'nbf' => time() - 60,
            'exp' => time() + 3600,
            'tid' => self::TENANT,
            'oid' => 'synthetic-oid-1',
            'preferred_username' => self::EMAIL,
        ], $overrides);

        return JWT::encode(array_filter($claims, fn ($value) => $value !== null), $key ?? $this->signingKey, 'RS256', self::KID);
    }

    /** @param  array<string, mixed>  $tokenResponse */
    private function signInThroughProvider(array $tokenResponse)
    {
        $this->tokenResponse = $tokenResponse + ['token_type' => 'Bearer', 'access_token' => 'synthetic-access-token', 'expires_in' => 3600];

        return $this->withSession(['state' => self::STATE])
            ->get('/auth/microsoft/callback?code=synthetic-code&state='.self::STATE);
    }

    private function existingAdmin(): User
    {
        return User::factory()->create(['email' => self::EMAIL, 'role' => UserRole::Admin, 'is_active' => true]);
    }

    private function assertSignedInAsAdmin($response, User $admin): void
    {
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin->fresh());
        $this->assertSame('synthetic-oid-1', $admin->fresh()->microsoft_id);
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    private function assertRefused($response, User $admin, string $message): void
    {
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['sso' => $message]);
        $this->assertGuest();
        $this->assertNull($admin->fresh()->microsoft_id, 'a refused sign-in must not touch the account');
        $this->assertSame(1, User::count(), 'a refused sign-in creates no account');
    }

    private const NOT_AUTHORIZED = 'Your Microsoft account is not authorized for this application.';

    private const AUTH_FAILED = 'Microsoft authentication failed. Please try again.';

    public function test_own_tenant_token_signs_in_an_existing_active_admin(): void
    {
        $admin = $this->existingAdmin();

        $response = $this->signInThroughProvider(['id_token' => $this->idToken()]);

        $this->assertSignedInAsAdmin($response, $admin);
        $this->assertContains('GET https://login.microsoftonline.com/'.self::TENANT.'/discovery/v2.0/keys', $this->requested, 'the provider fetched the key set, so it checked the signature');
    }

    public function test_foreign_tenant_token_is_refused(): void
    {
        $admin = $this->existingAdmin();

        // Signed by the same key, issued for another tenant: the tenant-specific
        // issuer check in the provider refuses it before the controller sees it.
        $response = $this->signInThroughProvider(['id_token' => $this->idToken(['tid' => self::FOREIGN_TENANT])]);

        $this->assertRefused($response, $admin, self::AUTH_FAILED);
    }

    public function test_foreign_tid_under_a_valid_issuer_is_refused_by_the_tenant_check(): void
    {
        $admin = $this->existingAdmin();
        Log::spy();

        // Passes signature, issuer and audience; only the controller's own tenant
        // comparison stands between this token and a session.
        $response = $this->signInThroughProvider(['id_token' => $this->idToken(['tid' => self::FOREIGN_TENANT, 'iss' => self::issuer(self::TENANT)])]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'Tenant ID') && ($context['actual'] ?? null) === self::FOREIGN_TENANT)->once();
    }

    public function test_foreign_tid_under_a_valid_issuer_is_refused_with_the_own_tenant_on_the_profile(): void
    {
        $admin = $this->existingAdmin();
        $this->profileExtra = ['tid' => self::TENANT];
        Log::spy();

        // A readable, validated token for another tenant; the profile carries ours.
        // The tenant id is taken from the token, never from the profile.
        $response = $this->signInThroughProvider(['id_token' => $this->idToken(['tid' => self::FOREIGN_TENANT, 'iss' => self::issuer(self::TENANT)])]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'Tenant ID') && ($context['actual'] ?? null) === self::FOREIGN_TENANT)->once();
    }

    public function test_foreign_tenant_token_under_a_multi_tenant_issuer_is_refused_by_the_tenant_check(): void
    {
        $admin = $this->existingAdmin();
        $this->discoveryIssuer = 'https://login.microsoftonline.com/{tenantid}/v2.0';

        // With the placeholder the provider fills in the token's own tid; the
        // refusal under test is the controller's.
        $response = $this->signInThroughProvider(['id_token' => $this->idToken(['tid' => self::FOREIGN_TENANT])]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
    }

    public function test_token_without_the_tid_claim_is_refused(): void
    {
        $admin = $this->existingAdmin();

        // The provider's issuer check reads the claim, so a validly signed token
        // without it already fails there; the controller's missing-tid arm is
        // pinned by the stubbed cases in MicrosoftCallbackRoleAndTenantTest.
        $response = $this->signInThroughProvider(['id_token' => $this->idToken(['tid' => null])]);

        $this->assertRefused($response, $admin, self::AUTH_FAILED);
    }

    public function test_token_signed_by_another_key_is_refused(): void
    {
        $admin = $this->existingAdmin();

        $response = $this->signInThroughProvider(['id_token' => $this->idToken([], $this->newRsaKey())]);

        $this->assertRefused($response, $admin, self::AUTH_FAILED);
    }

    public function test_unsigned_token_carrying_the_own_tenant_is_refused(): void
    {
        $admin = $this->existingAdmin();
        [$header, $payload] = explode('.', $this->idToken());
        $unsigned = self::b64url((string) json_encode(['alg' => 'none', 'typ' => 'JWT'])).'.'.$payload.'.';

        $response = $this->signInThroughProvider(['id_token' => $unsigned]);

        $this->assertRefused($response, $admin, self::AUTH_FAILED);
    }

    public function test_token_with_a_payload_altered_after_signing_is_refused(): void
    {
        $admin = $this->existingAdmin();
        [$header, , $signature] = explode('.', $this->idToken(['tid' => self::FOREIGN_TENANT, 'iss' => self::issuer(self::TENANT)]));
        $claims = json_decode(base64_decode(strtr(explode('.', $this->idToken())[1], '-_', '+/')), true);
        $forged = $header.'.'.self::b64url((string) json_encode($claims)).'.'.$signature;

        $response = $this->signInThroughProvider(['id_token' => $forged]);

        $this->assertRefused($response, $admin, self::AUTH_FAILED);
    }

    public function test_token_response_without_an_id_token_is_refused(): void
    {
        $admin = $this->existingAdmin();
        Log::spy();

        $response = $this->signInThroughProvider([]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'Tenant ID'))->once();
    }

    public function test_own_tenant_tid_on_the_profile_without_an_id_token_is_refused(): void
    {
        $admin = $this->existingAdmin();
        $this->profileExtra = ['tid' => self::TENANT];

        $response = $this->signInThroughProvider([]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
    }

    public function test_own_tenant_tid_on_the_profile_with_an_unreadable_id_token_payload_is_refused(): void
    {
        $admin = $this->existingAdmin();
        $this->profileExtra = ['tid' => self::TENANT];
        // A token signed over a payload segment carrying characters outside the
        // base64url alphabet. The provider's lenient decoder skips them, so the
        // signature, issuer, audience and expiry all pass; the controller's strict
        // decode cannot read the payload, so no tenant id is accepted from it.
        [, $payload] = explode('.', $this->idToken());
        $header = self::b64url((string) json_encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => self::KID]));
        $body = substr($payload, 0, 8).'!!!!'.substr($payload, 8);
        $token = $header.'.'.$body.'.'.self::b64url(JWT::sign($header.'.'.$body, $this->signingKey, 'RS256'));

        $response = $this->signInThroughProvider(['id_token' => $token]);

        $this->assertRefused($response, $admin, self::NOT_AUTHORIZED);
        $this->assertContains('GET https://login.microsoftonline.com/'.self::TENANT.'/discovery/v2.0/keys', $this->requested, 'the provider validated the token');
    }

    public function test_existing_inactive_account_is_refused_stays_inactive_and_gets_no_session(): void
    {
        $inactive = User::factory()->create(['email' => self::EMAIL, 'role' => UserRole::Admin, 'is_active' => false]);

        $response = $this->signInThroughProvider(['id_token' => $this->idToken()]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(['sso' => 'Your account has been deactivated. Contact an administrator.']);
        $this->assertGuest();
        $this->assertFalse($inactive->fresh()->is_active, 'a sign-in must not re-activate the account');
        $this->assertSame(UserRole::Admin, $inactive->fresh()->role);
        $this->assertSame(1, User::count());
    }

    public function test_existing_account_in_the_contractor_time_pool_stays_in_it_after_sign_in(): void
    {
        $pooled = User::factory()->create(['email' => self::EMAIL, 'role' => UserRole::Tech, 'is_active' => true, 'is_contractor' => true]);

        $response = $this->signInThroughProvider(['id_token' => $this->idToken()]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($pooled->fresh());
        $this->assertTrue($pooled->fresh()->is_contractor, 'a sign-in must not clear the time-pool flag');
        $this->assertSame(UserRole::Tech, $pooled->fresh()->role);
    }

    /** The synthetic transport: one answer per endpoint, anything else fails. */
    private function answer(RequestInterface $request)
    {
        $uri = (string) $request->getUri();
        $this->requested[] = $request->getMethod().' '.$uri;
        $json = fn (array $body) => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body)));
        $base = 'https://login.microsoftonline.com/'.self::TENANT;

        if ($request->getMethod() === 'POST' && $uri === $base.'/oauth2/v2.0/token') {
            return $json($this->tokenResponse ?? []);
        }
        if (str_starts_with($uri, 'https://graph.microsoft.com/v1.0/me?')) {
            return $json(['id' => 'synthetic-oid-1', 'displayName' => 'Synthetic Person', 'userPrincipalName' => self::EMAIL, 'mail' => self::EMAIL] + $this->profileExtra);
        }
        if ($uri === $base.'/v2.0/.well-known/openid-configuration') {
            return $json(['issuer' => $this->discoveryIssuer, 'jwks_uri' => $base.'/discovery/v2.0/keys', 'id_token_signing_alg_values_supported' => ['RS256']]);
        }
        if ($uri === $base.'/discovery/v2.0/keys') {
            $rsa = openssl_pkey_get_details($this->signingKey)['rsa'];

            return $json(['keys' => [['kty' => 'RSA', 'use' => 'sig', 'kid' => self::KID, 'n' => self::b64url($rsa['n']), 'e' => self::b64url($rsa['e'])]]]);
        }

        return Create::rejectionFor(new \RuntimeException('unexpected request in test: '.$uri));
    }
}
