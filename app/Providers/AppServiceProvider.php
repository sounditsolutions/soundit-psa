<?php

namespace App\Providers;

use App\Auth\PortalUserProvider;
use App\Models\Asset;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Observers\AssetObserver;
use App\Observers\InvoiceObserver;
use App\Observers\PersonObserver;
use App\Observers\TechnicianRunObserver;
use App\Observers\TicketNoteObserver;
use App\Observers\TicketObserver;
use App\Policies\TagPolicy;
use App\Services\Agent\SignificanceGate;
use App\Services\Agent\TechnicianAgent;
use App\Services\Cipp\CippClient;
use App\Services\Cipp\CippMcpClient;
use App\Services\Cipp\CippRestWriteClient;
use App\Services\Graph\GraphClient;
use App\Services\Huntress\HuntressClient;
use App\Services\Huntress\HuntressWriteClient;
use App\Services\Level\LevelClient;
use App\Services\Mesh\MeshClient;
use App\Services\Mesh\MeshWriteClient;
use App\Services\Ninja\NinjaClient;
use App\Services\PowerDmarc\PowerDmarcClient;
use App\Services\Servosity\ServosityClient;
use App\Services\Stripe\StripeClient;
use App\Services\Tactical\TacticalClient;
use App\Services\Unifi\UnifiClient;
use App\Services\Zorus\ZorusClient;
use App\Support\AppTimezone;
use App\Support\CippConfig;
use App\Support\HuntressConfig;
use App\Support\MeshConfig;
use App\Support\ServosityConfig;
use App\Support\StripeConfig;
use App\Support\ZorusConfig;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Normalizer;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\MicrosoftExtendSocialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bind SignificanceGate to a Haiku-configured instance for production use.
        // Tests override this with $this->mock(SignificanceGate::class).
        $this->app->bind(SignificanceGate::class, fn () => SignificanceGate::haiku());

        // Bind TechnicianAgent to an Opus-configured instance (AgentConfig::agentModel()) for production.
        // Tests inject a mock AiClient directly (new TechnicianAgent($mock)) or rebind this.
        $this->app->bind(TechnicianAgent::class, fn () => TechnicianAgent::withConfiguredModel());

        // Bind TeamsReplyService to an Opus-configured instance for production (Teams E2a).
        // Tests override this with $this->mock(TeamsReplyService::class).
        $this->app->bind(\App\Services\Teams\TeamsReplyService::class, fn () => \App\Services\Teams\TeamsReplyService::withConfiguredModel());

        // Bind ChimeInGate to a Haiku-configured instance for production (Teams E2b ambient).
        // Tests inject a mock AiClient directly (new ChimeInGate($mock)) or mock the gate.
        $this->app->bind(\App\Services\Teams\ChimeInGate::class, fn () => \App\Services\Teams\ChimeInGate::haiku());

        // Stripe API client, built from the encrypted secret_key setting — mirrors
        // the other vendor-client bindings (Ninja/Mesh/Cipp). StripeClient's ctor
        // needs a config array, so without this it can't be autowired and
        // StripeSyncService can't be resolved/injected (unlike QboClient, whose
        // ctor args are all defaulted — psa-1354 gave it an optional
        // `?GuzzleHttp\Client` test seam, and the container hands back that
        // default only for as long as GuzzleHttp\Client itself stays unbound,
        // which is what keeps QboClient's own 30s timeout alive). Manual
        // `new StripeClient([...])` sites are unaffected. Tests override with
        // $this->mock(StripeClient::class).
        $this->app->singleton(StripeClient::class, fn () => new StripeClient([
            'secret_key' => StripeConfig::get('secret_key'),
        ]));

        $this->app->singleton(NinjaClient::class, function ($app) {
            $config = config('services.ninja');

            try {
                $config['client_id'] = Setting::getValue('ninja_client_id') ?? $config['client_id'];

                $encSecret = Setting::getValue('ninja_client_secret');
                $config['client_secret'] = $encSecret
                    ? Setting::getEncrypted('ninja_client_secret')
                    : $config['client_secret'];
            } catch (\Throwable) {
                // Settings table may not exist yet (fresh deploy)
            }

            return new NinjaClient(
                $config,
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
            );
        });

        $this->app->singleton(GraphClient::class, function ($app) {
            return new GraphClient(
                config('services.graph'),
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
            );
        });

        $this->app->singleton(LevelClient::class, function ($app) {
            $config = config('services.level');

            try {
                $config['api_key'] = Setting::settingOrConfig('level_api_key', 'services.level.api_key', true);
            } catch (\Throwable $e) {
                Log::warning('[LevelClient] Could not load credentials from settings', ['error' => $e->getMessage()]);
            }

            return new LevelClient($config);
        });

        // LITSRMM reads both credentials through LitsrmmConfig, which resolves
        // setting-then-config for each. base_url is a SETTING too (not just
        // env) because the host is per-deployment and an operator supplies it
        // on the settings screen; Level can read its host from config alone
        // because there is only ever one.
        $this->app->singleton(\App\Services\Litsrmm\LitsrmmClient::class, function () {
            $config = config('services.litsrmm') ?? [];

            try {
                $config['api_key'] = \App\Support\LitsrmmConfig::get('api_key');
                $config['base_url'] = \App\Support\LitsrmmConfig::get('base_url');
            } catch (\Throwable $e) {
                Log::warning('[LitsrmmClient] Could not load credentials from settings', ['error' => $e->getMessage()]);
            }

            return new \App\Services\Litsrmm\LitsrmmClient($config);
        });

        $this->app->singleton(MeshClient::class, function () {
            return new MeshClient([
                'api_key' => MeshConfig::get('api_key'),
                'base_url' => MeshConfig::get('base_url'),
            ]);
        });

        // The Mesh WRITE lane is a separate class on the same API key: the key
        // was measured to carry these routes, so there is no second credential
        // to fall back from. The separation is structural — MeshClient is
        // GET-only and cannot be made to write by any argument (#1018).
        $this->app->singleton(MeshWriteClient::class, function () {
            return new MeshWriteClient([
                'api_key' => MeshConfig::get('api_key'),
                'base_url' => MeshConfig::get('base_url'),
            ]);
        });

        $this->app->singleton(HuntressClient::class, function () {
            return new HuntressClient([
                'api_key' => HuntressConfig::get('api_key'),
                'api_secret' => HuntressConfig::get('api_secret'),
            ]);
        });

        // The Huntress WRITE lane signs with HuntressConfig::writeCredentials():
        // the earlier user pair while both halves are stored, else the same
        // API key pair the reads use.
        $this->app->singleton(HuntressWriteClient::class, function () {
            return new HuntressWriteClient(HuntressConfig::writeCredentials());
        });

        // TacticalClient reads its (encrypted) config from Settings in its own
        // constructor, so a plain zero-arg singleton mirrors NinjaClient/MeshClient.
        $this->app->singleton(TacticalClient::class);

        // UnifiClient's constructor takes an unbound array, so it is NOT auto-resolvable
        // — without this binding every live unifi_* tool call would fail before reaching
        // the API (the tool tests bind a mock, which hid it). fromConfig() reads the
        // encrypted key from Settings, mirroring the Huntress/Mesh closures above.
        $this->app->singleton(UnifiClient::class, fn () => UnifiClient::fromConfig());

        // PowerDmarcClient's constructor also takes an unbound array (same trap the
        // UnifiClient note above records) — the powerdmarc_* MCP reads resolve it
        // from the container, so it must be bound or every live call fails first.
        // fromConfig() reads the encrypted key from Settings.
        $this->app->singleton(PowerDmarcClient::class, fn () => PowerDmarcClient::fromConfig());

        // ServosityClient's constructor also takes an unbound array (same trap the
        // UnifiClient note above records) — the servosity_* MCP reads resolve it
        // from the container, so it must be bound or every live call fails first.
        $this->app->singleton(ServosityClient::class, fn () => new ServosityClient([
            'api_token' => ServosityConfig::get('api_token'),
            'base_url' => ServosityConfig::get('base_url'),
        ]));

        // ZorusClient's constructor takes an unbound array too (same trap the
        // UnifiClient note above records). Until psa-842a it was only ever built by
        // hand in ZorusSyncDevices, so nothing resolved it from the container and the
        // gap was invisible; DeviceAbsenceVerifier's live endpoint sweep does resolve
        // it, and without this binding that sweep would fail before reaching Zorus —
        // reported as cannot_determine, which is safe but permanently useless.
        $this->app->singleton(ZorusClient::class, fn () => new ZorusClient([
            'api_key' => ZorusConfig::get('api_key'),
        ]));

        $this->app->singleton(CippClient::class, function ($app) {
            return new CippClient(
                [
                    'api_url' => CippConfig::get('api_url'),
                    'tenant_id' => CippConfig::get('tenant_id'),
                    'client_id' => CippConfig::get('client_id'),
                    'client_secret' => CippConfig::get('client_secret'),
                    'application_id' => CippConfig::get('application_id'),
                ],
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
            );
        });

        $this->app->singleton(CippMcpClient::class, function ($app) {
            return new CippMcpClient(
                [
                    'api_url' => CippConfig::get('api_url'),
                    'tenant_id' => CippConfig::get('tenant_id'),
                    'client_id' => CippConfig::get('mcp_client_id'),
                    'client_secret' => CippConfig::get('mcp_client_secret'),
                ],
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
                null,
                // CIPP v11+ delegated sign-in; with no connector stored, getToken()
                // keeps the pre-v11 client_credentials behaviour.
                $app->make(\App\Services\Cipp\CippMcpConnector::class),
            );
        });

        $this->app->singleton(CippRestWriteClient::class, function ($app) {
            return new CippRestWriteClient(
                [
                    'api_url' => CippConfig::get('api_url'),
                    'tenant_id' => CippConfig::get('tenant_id'),
                    'client_id' => CippConfig::get('client_id'),
                    'client_secret' => CippConfig::get('client_secret'),
                    'application_id' => CippConfig::get('application_id'),
                ],
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Event::listen(SocialiteWasCalled::class, MicrosoftExtendSocialite::class);

        // The app's first model policy. Registered explicitly rather than left to
        // name-based discovery, so the binding is visible where it is made.
        Gate::policy(Tag::class, TagPolicy::class);

        // Unlinking a Tactical agent is an asset edit: whoever may edit the asset
        // (AssetUpdateRequest::authorize()) may unlink it. The asset page's button
        // and the POST route both ask this one ability.
        Gate::define(\App\Http\Requests\TacticalUnlinkRequest::ABILITY,
            fn (\App\Models\User $user, Asset $asset): bool => \App\Http\Requests\TacticalUnlinkRequest::mayEditAsset($user));

        // Portal guard + portal password broker resolve people through this
        // provider, which only ever returns Active-stage clients' contacts.
        // Keeps prospects structurally out of login and the reset broker.
        Auth::provider('portal-eloquent', function ($app, array $config) {
            return new PortalUserProvider($app['hash'], $config['model']);
        });

        // Portal guest limiters (routes/portal.php). Named limiters keep their
        // own counters: a plain throttle:N,M keys a signed-out caller by
        // address alone, so it shares one counter with every other plain
        // throttle that address hits, and page views would use up sign-in
        // tries again.
        RateLimiter::for('portal-page', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('portal-guest', fn (Request $request) => Limit::perMinute(6)->by($request->ip()));
        RateLimiter::for('portal-login', function (Request $request) {
            // The per-email key is the typed email: trimmed, cut to its first
            // 255 characters, lower-cased, and folded to plain letters, because
            // the account lookup's database collation treats case and accents
            // as the same letter. A character with no plain spelling is
            // dropped. The result is lower-cased again, because the fold can
            // produce a capital. The fold is close to that matching, not
            // exact; the 20-a-minute address limit below applies either way.
            //
            // The cut to 255 comes before the decomposition and the
            // plain-letter step, so the key can be longer than 255 characters
            // (one ligature or compatibility form can decompose to several
            // letters, and the plain-letter step can spell one character as
            // several, such as small gamma as "gh" or sharp s as "ss").
            //
            // ASCII control characters: the fold drops most of them, turns a
            // tab, line feed or carriage return into a space, and keeps two
            // (0x10 and 0x13). Most emails with one in them fail the `email`
            // rule before any password is checked, but not all (a NUL in the
            // local part passes); one that passes is counted under its folded
            // key.
            //
            // For a request, the global TrimStrings middleware has already
            // trimmed the email; trim() is kept for callers that do not pass
            // through that middleware.
            //
            // Both limits are counted with the cache store's increment. On
            // the file store that reads the count and writes it back with no
            // lock held across the two, so parallel requests can undercount
            // these limits, as they can every other limit on that store.
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(mb_substr(trim($email), 0, 255)) : '';
            $decomposed = Normalizer::normalize($email, Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $email = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $email;
            }
            $email = Str::ascii($email);
            $email = mb_strtolower($email);

            return [
                Limit::perMinute(5)->by('email:'.$email.'|'.$request->ip()),
                Limit::perMinute(20)->by('address:'.$request->ip()),
            ];
        });

        // Register model observers
        Asset::observe(AssetObserver::class);
        Invoice::observe(InvoiceObserver::class);
        Person::observe(PersonObserver::class);
        Ticket::observe(TicketObserver::class);
        TicketNote::observe(TicketNoteObserver::class);
        TechnicianRun::observe(TechnicianRunObserver::class);

        // Register timezone display helpers.
        // DB always stores UTC; toAppTz() converts to the configured display timezone.
        // Resolves the timezone at call time (not boot time) so changing the setting
        // takes effect on the next request without process restart.
        try {
            Carbon::macro('toAppTz', fn () => $this->copy()->setTimezone(AppTimezone::get()));
            View::share('appTz', AppTimezone::get());
        } catch (\Throwable) {
            // Settings table not yet available (fresh deploy before first migrate).
            Carbon::macro('toAppTz', fn () => $this->copy());
            View::share('appTz', 'UTC');
        }
    }
}
