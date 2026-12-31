<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Http\Middleware\RequireAdmin;
use App\Models\Setting;
use App\Models\TeamsPersona;
use App\Models\User;
use App\Support\TechnicianConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Forms that save a key, an address or a connection are for administrators only, and so are the
 * webhook secrets the page shows.
 */
class IntegrationFormsAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'settings.integrations.';

    /** Rows on file before each post: [key => value], encrypted ones in ENCRYPTED. */
    private const PLAIN = [
        'tactical_api_url' => 'https://93.184.216.34', 'mesh_base_url' => 'https://93.184.216.34',
        'unifi_base_url' => 'https://93.184.216.34', 'servosity_base_url' => 'https://93.184.216.34',
        'cipp_api_url' => 'https://93.184.216.34', 'comet_server_url' => 'https://93.184.216.34',
        'screenconnect_base_url' => 'https://93.184.216.34', 'qbo_environment' => 'sandbox',
        'qbo_realm_id' => 'stored', 'ninja_client_id' => 'stored', 'plivo_auth_id' => 'stored',
        'printix_partner_id' => 'stored', 'stripe_mode' => 'test', 'graph_mailbox' => 'stored@example.test',
        'ai_provider' => 'anthropic', 'portal_enabled' => '0', 'teams_bot_app_id' => 'stored',
        't2t_company_id' => 'stored', 'cipp_tenant_id' => 'stored', 'cipp_client_id' => 'stored',
        'tactical_connected_at' => '2026-01-01 00:00:00', 'stripe_connected_at' => '2026-01-01 00:00:00',
        'ninja_enabled' => '1', 'tactical_enabled' => '1', 'mesh_enabled' => '1', 'unifi_enabled' => '1',
    ];

    private const ENCRYPTED = [
        'tactical_api_key', 'mesh_api_key', 'unifi_api_key', 'servosity_api_token', 'cipp_client_secret',
        'comet_admin_user', 'comet_admin_password', 'comet_webhook_key', 'qbo_client_id', 'qbo_client_secret',
        'qbo_access_token', 'qbo_refresh_token', 'ninja_client_secret', 'level_api_key', 'plivo_auth_token',
        'printix_client_id', 'printix_client_secret', 'stripe_secret_key', 'ai_api_key', 'teams_bot_client_secret',
        't2t_api_key', 'controld_api_key', 'zorus_api_key', 'appriver_client_id', 'appriver_client_secret',
        'huntress_cw_api_key',
    ];

    /**
     * The saving routes under the Integrations settings that have no admin check of their own. A
     * line says so where the function itself refuses a non-admin. A new route is behind the admin
     * check or is added here by someone who decided it may stay open.
     */
    private const OPEN = [
        // On/off switches and how a feature behaves.
        'settings.integrations.toggle', // Carbon and AutoElevate are refused inside the action.
        'settings.integrations.assistant.update',
        'settings.integrations.avatars.update',
        'settings.integrations.calendar.update',
        'settings.integrations.intake.update',
        'settings.integrations.tickets.update',
        'settings.integrations.technician.kill-switch', // Engage only; release is refused inside the action.
        'settings.integrations.huntress.update', // Every field is refused inside the action.
        // Test buttons.
        'settings.integrations.ai.test',
        'settings.integrations.appriver.test',
        'settings.integrations.cipp.test',
        'settings.integrations.comet.test',
        'settings.integrations.controld.test',
        'settings.integrations.graph.test',
        'settings.integrations.hdb-api.test', // Refused inside the action.
        'settings.integrations.huntress.test',
        'settings.integrations.level.test',
        'settings.integrations.mesh.test',
        'settings.integrations.ninja.test',
        'settings.integrations.plivo.test',
        'settings.integrations.powerdmarc.test',
        'settings.integrations.printix.test',
        'settings.integrations.servosity.test',
        'settings.integrations.stripe.test',
        'settings.integrations.tactical.test',
        'settings.integrations.transcription.test',
        'settings.integrations.unifi.test',
        'settings.integrations.zorus.test',
        // Sync buttons, and the one that creates the alert set-up in Tactical.
        'settings.integrations.appriver.sync',
        'settings.integrations.cipp.sync',
        'settings.integrations.cipp.sync-contacts',
        'settings.integrations.cipp.sync-devices',
        'settings.integrations.cipp.sync-mcp-catalog',
        'settings.integrations.comet.sync-backup',
        'settings.integrations.controld.sync',
        'settings.integrations.controld.sync-devices',
        'settings.integrations.huntress.sync',
        'settings.integrations.mesh.sync',
        'settings.integrations.ninja.sync-backup',
        'settings.integrations.printix.sync',
        'settings.integrations.servosity.sync',
        'settings.integrations.tactical.provision-alerts',
        'settings.integrations.tactical.sync-devices',
        'settings.integrations.tactical.sync-scripts',
        'settings.integrations.zorus.sync',
        'settings.integrations.zorus.sync-devices',
        // Pages that map a vendor's customers to clients.
        'settings.appriver-customers.auto-match',
        'settings.appriver-customers.update',
        'settings.cipp-tenants.update',
        'settings.controld-orgs.auto-match',
        'settings.controld-orgs.update',
        'settings.huntress-orgs.auto-match',
        'settings.huntress-orgs.update',
        'settings.level-groups.update',
        'settings.mesh-customers.update',
        'settings.ninja-orgs.update',
        'settings.powerdmarc-domains.auto-match',
        'settings.powerdmarc-domains.update',
        'settings.printix-tenants.auto-match',
        'settings.printix-tenants.update',
        'settings.qbo-clients.auto-match',
        'settings.qbo-clients.update',
        'settings.servosity-companies.auto-match',
        'settings.servosity-companies.update',
        'settings.stripe-customers.auto-match',
        'settings.stripe-customers.update',
        'settings.tactical-sites.update',
        'settings.unifi-sites.auto-match',
        'settings.unifi-sites.update',
        'settings.zorus-customers.auto-match',
        'settings.zorus-customers.update',
    ];

    /** The pages a non-admin may open under the Integrations settings. A new GET route is for admins or is added here. */
    private const OPEN_PAGES = [
        'settings.appriver-customers.index',
        'settings.cipp-tenants.groups',
        'settings.cipp-tenants.index',
        'settings.controld-orgs.index',
        'settings.huntress-orgs.index',
        'settings.integrations',
        'settings.level-groups.index',
        'settings.mesh-customers.index',
        'settings.ninja-orgs.index',
        'settings.powerdmarc-domains.index',
        'settings.printix-tenants.index',
        'settings.qbo-clients.index',
        'settings.servosity-companies.index',
        'settings.stripe-customers.index',
        'settings.tactical-sites.index',
        'settings.unifi-sites.index',
        'settings.zorus-customers.index',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        foreach (self::PLAIN as $key => $value) {
            Setting::setValue($key, $value);
        }
        foreach (self::ENCRYPTED as $key) {
            Setting::setEncrypted($key, 'stored');
        }
    }

    /** One save per form: route, body, and a setting an administrator's save changes. */
    public static function forms(): array
    {
        $url = 'https://example.com';

        return [
            'QuickBooks' => ['qbo.update', ['client_id' => 'new', 'client_secret' => 'new', 'environment' => 'production', 'webhook_verifier_token' => 'new'], ['qbo_client_id', 'qbo_client_secret', 'qbo_environment', 'qbo_webhook_verifier_token']],
            'QuickBooks auto-push' => ['qbo.update', ['auto_push_invoices' => '1'], ['qbo_auto_push_invoices']],
            'QuickBooks disconnect' => ['settings.qbo.disconnect', [], ['qbo_access_token', 'qbo_refresh_token', 'qbo_realm_id']],
            'Stripe' => ['stripe.update', ['secret_key' => 'new', 'mode' => 'live'], ['stripe_secret_key', 'stripe_mode']],
            'Stripe auto-push' => ['stripe.update', ['auto_push_invoices' => '1'], ['stripe_auto_push_invoices']],
            'NinjaRMM' => ['ninja.update', ['client_id' => 'new', 'client_secret' => 'new'], ['ninja_client_id', 'ninja_client_secret']],
            'Level' => ['level.update', ['api_key' => 'new', 'webhook_secret' => 'new', 'install_account_token' => 'new'], ['level_api_key', 'level_webhook_secret', 'level_install_account_token']],
            'ScreenConnect' => ['screenconnect.update', ['base_url' => $url, 'generate_secret' => '1'], ['screenconnect_base_url', 'screenconnect_webhook_secret']],
            'Tactical' => ['tactical.update', ['api_url' => 'https://93.184.216.34/new', 'api_key' => 'new', 'alert_min_severity' => 'info'], ['tactical_api_url', 'tactical_api_key', 'tactical_alert_min_severity']],
            'Tactical webhook key' => ['tactical.update', ['api_url' => 'https://93.184.216.34', 'generate_webhook_key' => '1'], ['tactical_webhook_key']],
            'Comet' => ['comet.update', ['comet_server_url' => $url, 'comet_admin_user' => 'new', 'comet_admin_password' => 'new'], ['comet_server_url', 'comet_admin_user', 'comet_admin_password']],
            'Comet webhook key' => ['comet.update', ['generate_webhook_key' => '1'], ['comet_webhook_key']],
            'Mesh' => ['mesh.update', ['api_key' => 'new', 'base_url' => $url], ['mesh_api_key', 'mesh_base_url']],
            'CIPP' => ['cipp.update', ['api_url' => $url, 'tenant_id' => 'new', 'client_id' => 'new', 'client_secret' => 'new'], ['cipp_api_url', 'cipp_tenant_id', 'cipp_client_id', 'cipp_client_secret']],
            'UniFi' => ['unifi.update', ['api_key' => 'new', 'base_url' => $url], ['unifi_api_key', 'unifi_base_url']],
            'Servosity' => ['servosity.update', ['api_token' => 'new', 'base_url' => $url], ['servosity_api_token', 'servosity_base_url']],
            'Control D' => ['controld.update', ['api_key' => 'new', 'tactical_deploy_script_id' => 7], ['controld_api_key', 'controld_tactical_deploy_script_id']],
            'Zorus' => ['zorus.update', ['api_key' => 'new'], ['zorus_api_key']],
            'AppRiver' => ['appriver.update', ['client_id' => 'new', 'client_secret' => 'new'], ['appriver_client_id', 'appriver_client_secret']],
            'Printix' => ['printix.update', ['client_id' => 'new', 'client_secret' => 'new', 'partner_id' => 'new'], ['printix_client_id', 'printix_client_secret', 'printix_partner_id']],
            'Plivo' => ['plivo.update', ['auth_id' => 'new', 'auth_token' => 'new', 'webhook_secret' => 'new', 'did_number' => '5550100', 'app_id' => 'new'], ['plivo_auth_id', 'plivo_auth_token', 'plivo_webhook_secret', 'plivo_did_number', 'plivo_app_id']],
            'Graph mailbox' => ['graph.update', ['mailbox' => 'new@example.test'], ['graph_mailbox']],
            'Email signature' => ['graph.update-signature', ['email_signature' => 'new', 'email_auto_ticket' => '1'], ['email_signature', 'email_auto_ticket']],
            'AI provider' => ['ai.update', ['provider' => 'openai', 'api_key' => 'new', 'model' => 'new', 'reply_guidelines' => 'new'], ['ai_provider', 'ai_api_key', 'ai_model']],
            'Call transcription' => ['transcription.update', ['openai_api_key' => 'new', 'auto_transcribe' => '1', 'min_seconds' => '45'], ['openai_api_key', 'auto_transcribe_calls', 'auto_transcribe_min_seconds']],
            'Teams bot' => ['teams-bot.update', ['teams_bot_app_id' => 'new', 'teams_bot_tenant_id' => 'new', 'teams_bot_client_secret' => 'new'], ['teams_bot_app_id', 'teams_bot_tenant_id', 'teams_bot_client_secret']],
            'HelpDesk Buttons' => ['t2t.update', ['api_key' => 'new', 'company_id' => 'new', 'callback_url' => $url], ['t2t_api_key', 't2t_company_id', 't2t_callback_url']],
            'HelpDesk Buttons new key' => ['t2t.generate-key', [], ['t2t_api_key']],
            'Huntress intake user' => ['huntress-cw.update', ['system_user_id' => 'SELF'], ['huntress_system_user_id']],
            'Huntress intake new key' => ['huntress-cw.generate-key', [], ['huntress_cw_api_key', 'huntress_cw_public_key']],
            'Client portal' => ['portal.update', ['portal_enabled' => '1', 'portal_billing_url' => $url], ['portal_enabled', 'portal_billing_url']],
        ];
    }

    public static function nonAdminRoles(): array
    {
        $roles = array_filter(UserRole::cases(), fn (UserRole $role) => $role !== UserRole::Admin);

        return array_combine(array_column($roles, 'value'), array_map(fn (UserRole $role) => [$role], $roles));
    }

    private function signIn(UserRole $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, string|null> every stored setting, as stored */
    private function settings(): array
    {
        return Setting::orderBy('key')->pluck('value', 'key')->all();
    }

    private function save(string $form, array $body, User $user): \Illuminate\Testing\TestResponse
    {
        $body = array_map(fn ($value) => $value === 'SELF' ? $user->id : $value, $body);

        return $this->post(route(str_starts_with($form, 'settings.') ? $form : self::PREFIX.$form), $body);
    }

    #[DataProvider('forms')]
    public function test_a_non_admin_save_is_refused_and_changes_no_setting(string $form, array $body): void
    {
        foreach (self::nonAdminRoles() as [$role]) {
            $user = $this->signIn($role);
            $before = $this->settings();

            $this->save($form, $body, $user)->assertForbidden();

            $this->assertSame($before, $this->settings(), $role->value);
        }
    }

    #[DataProvider('forms')]
    public function test_an_admin_save_is_stored(string $form, array $body, array $changes): void
    {
        $user = $this->signIn(UserRole::Admin);
        $before = $this->settings();

        $this->save($form, $body, $user)->assertRedirect(route('settings.integrations'))->assertSessionHasNoErrors();

        $after = $this->settings();
        foreach ($changes as $key) {
            $this->assertNotSame($before[$key] ?? null, $after[$key] ?? null, $key);
        }
    }

    #[DataProvider('addresses')]
    public function test_a_non_admin_save_leaves_the_address_and_the_key(string $form, string $field, string $address, string $key): void
    {
        $this->signIn(UserRole::Tech);

        $this->post(route(self::PREFIX.$form), [$field => 'https://example.com'])->assertForbidden();

        $this->assertSame('https://93.184.216.34', Setting::getValue($address));
        $this->assertSame('stored', Setting::getEncrypted($key));
    }

    public static function addresses(): array
    {
        return [
            'Tactical' => ['tactical.update', 'api_url', 'tactical_api_url', 'tactical_api_key'],
            'Mesh' => ['mesh.update', 'base_url', 'mesh_base_url', 'mesh_api_key'],
            'UniFi' => ['unifi.update', 'base_url', 'unifi_base_url', 'unifi_api_key'],
            'Servosity' => ['servosity.update', 'base_url', 'servosity_base_url', 'servosity_api_token'],
        ];
    }

    public function test_only_an_admin_reaches_the_comet_set_up(): void
    {
        $route = route('settings.integrations.comet.auto-configure');
        $before = $this->settings();

        $this->signIn(UserRole::Tech);
        $this->postJson($route, ['comet_account_token' => 'new'])->assertForbidden();
        $this->assertSame($before, $this->settings());

        $this->signIn(UserRole::Admin);
        $this->postJson($route, [])->assertOk()->assertJson(['message' => 'Account API token is required']);
    }

    public function test_only_an_admin_removes_a_teams_persona_conversation(): void
    {
        $refs = ['conversation_id' => 'conv', 'service_url' => 'https://example.com'];
        $persona = TeamsPersona::create(['persona_key' => 'gus', 'display_name' => 'Gus', 'bot_app_id' => 'app', 'tenant_id' => 'tenant', 'bot_client_secret' => 'stored', 'conversation_refs' => $refs, 'enabled' => true]);
        $route = route('settings.integrations.persona.unbind-conversation', $persona);

        $this->signIn(UserRole::Tech);
        $this->delete($route)->assertForbidden();
        $this->assertSame($refs, $persona->fresh()->conversation_refs);

        $this->signIn(UserRole::Admin);
        $this->delete($route)->assertRedirect();
        $this->assertNull($persona->fresh()->conversation_refs);
    }

    #[DataProvider('connections')]
    public function test_only_an_admin_connects_a_vendor_account(string $route, string $stateKey): void
    {
        $before = $this->settings();

        $this->signIn(UserRole::Tech);
        $this->get(route($route))->assertForbidden();
        $this->withSession([$stateKey => 'state'])
            ->get(route($route.'.callback', ['state' => 'state', 'code' => 'code', 'realmId' => 'realm']))
            ->assertForbidden();
        $this->assertSame($before, $this->settings());

        $this->signIn(UserRole::Admin);
        $this->get(route($route))->assertRedirect()->assertSessionHas($stateKey);
        $this->withSession([$stateKey => 'state'])
            ->get(route($route.'.callback', ['state' => 'state', 'error' => 'access_denied']))
            ->assertRedirect(route('settings.integrations'));
    }

    public static function connections(): array
    {
        return ['QuickBooks' => ['auth.qbo', 'qbo_oauth_state'], 'AppRiver' => ['auth.appriver', 'appriver_oauth_state']];
    }

    public function test_every_role_engages_the_stop_and_only_an_admin_releases_it(): void
    {
        $route = route('settings.integrations.technician.kill-switch');

        foreach (UserRole::cases() as $role) {
            $this->signIn($role);

            Setting::setValue('technician_kill_switch', '0');
            $this->post($route, ['engaged' => '1'])->assertRedirect();
            $this->assertTrue(TechnicianConfig::killSwitchEngaged(), $role->value.' engages');

            $release = $this->post($route, ['engaged' => '0']);
            if ($role === UserRole::Admin) {
                $release->assertRedirect();
                $this->assertFalse(TechnicianConfig::killSwitchEngaged(), 'admin releases');
            } else {
                $release->assertForbidden();
                $this->assertTrue(TechnicianConfig::killSwitchEngaged(), $role->value.' does not release');
            }
        }
    }

    public function test_the_page_offers_the_release_only_to_an_admin(): void
    {
        Setting::setValue('technician_kill_switch', '1');

        $this->signIn(UserRole::Tech);
        $this->page()->assertDontSee('Release emergency stop')->assertSee('data-stop-release-admin', false);
        $this->signIn(UserRole::Admin);
        $this->page()->assertSee('Release emergency stop')->assertDontSee('data-stop-release-admin', false);

        Setting::setValue('technician_kill_switch', '0');
        $this->signIn(UserRole::Tech);
        $this->page()->assertSee('Engage emergency stop')->assertSee('data-stop-release-admin', false);
        $this->signIn(UserRole::Admin);
        $this->page()->assertSee('Engage emergency stop')->assertDontSee('data-stop-release-admin', false);
    }

    /** @param array<string, string> $stored */
    #[DataProvider('states')]
    public function test_the_page_tells_a_non_admin_the_stored_state(array $stored, string $sentence): void
    {
        foreach (self::STATE_KEYS as $key) {
            Setting::where('key', $key)->delete();
        }
        foreach ($stored as $key => $value) {
            Setting::setValue($key, $value);
        }

        $this->signIn(UserRole::Tech);
        $this->page()->assertSee($sentence);
    }

    private const STATE_KEYS = ['qbo_auto_push_invoices', 'stripe_auto_push_invoices', 'tactical_alert_min_severity', 'comet_alert_enabled',
        'auto_transcribe_calls', 'auto_transcribe_min_seconds', 'portal_enabled', 'portal_shop_enabled', 'portal_chatbot_enabled', 'email_auto_ticket'];

    public static function states(): array
    {
        return [
            'QuickBooks on' => [['qbo_auto_push_invoices' => '1'], 'Auto-push draft invoices to QBO: on.'],
            'QuickBooks off' => [['qbo_auto_push_invoices' => '0'], 'Auto-push draft invoices to QBO: off.'],
            'Stripe on' => [['stripe_auto_push_invoices' => '1'], 'Auto-push draft invoices to Stripe: on.'],
            'Stripe off' => [['stripe_auto_push_invoices' => '0'], 'Auto-push draft invoices to Stripe: off.'],
            'Tactical errors' => [['tactical_alert_min_severity' => 'error'], 'Alert ticket threshold: Error only.'],
            'Tactical warnings' => [['tactical_alert_min_severity' => 'warning'], 'Alert ticket threshold: Warning + Error.'],
            'Tactical all' => [['tactical_alert_min_severity' => 'info'], 'Alert ticket threshold: All (incl. Info).'],
            'Comet on' => [['comet_alert_enabled' => '1'], 'Create alerts for failed backup jobs: on.'],
            'Comet off' => [['comet_alert_enabled' => '0'], 'Create alerts for failed backup jobs: off.'],
            'transcription on' => [['auto_transcribe_calls' => '1', 'auto_transcribe_min_seconds' => '45'], 'Auto-transcribe calls with recordings: on. Minimum duration: 45 seconds.'],
            'portal, nothing stored' => [[], 'Client portal: off. Product shop: off. AI chatbot: off.'],
            'portal on' => [['portal_enabled' => '1'], 'Client portal: on. Product shop: off. AI chatbot: off.'],
            'chatbot on' => [['portal_chatbot_enabled' => '1'], 'Client portal: off. Product shop: off. AI chatbot: on.'],
            'email tickets on' => [['email_auto_ticket' => '1'], 'Auto-create tickets from inbound emails: on.'],
            'email tickets off' => [['email_auto_ticket' => '0'], 'Auto-create tickets from inbound emails: off.'],
        ];
    }

    public function test_every_role_is_warned_when_nobody_triages_inbound_email(): void
    {
        $warning = 'Nobody is triaging inbound email.';
        foreach (UserRole::cases() as $role) {
            $this->signIn($role);
            $admin = $role === UserRole::Admin;

            Setting::setValue('email_auto_ticket', '0');
            $html = $this->page()->getContent();
            $this->assertSame(1, substr_count($html, $warning), $role->value);
            $this->assertSame($admin ? 1 : 0, substr_count($html, 'Fix this by either re-enabling'), $role->value);
            $this->assertSame($admin ? 0 : 1, substr_count($html, 'An administrator can turn on'), $role->value);

            Setting::setValue('email_auto_ticket', '1');
            $this->page()->assertDontSee($warning);
        }
    }

    public function test_a_dropped_appriver_login_tells_each_role_what_it_can_do(): void
    {
        Setting::setValue('appriver_connected_at', '2026-01-01 00:00:00');

        $this->signIn(UserRole::Admin);
        $this->page()->assertSee('Reconnect below. An alert is open in the Alerts Hub until you do.')
            ->assertDontSee('An administrator can reconnect it here.');
        foreach (self::nonAdminRoles() as [$role]) {
            $this->signIn($role);
            $this->page()->assertSee('The AppRiver login has dropped')
                ->assertSee('An administrator can reconnect it here. An alert is open in the Alerts Hub until then.')
                ->assertDontSee('Reconnect below');
        }
    }

    public function test_every_saving_route_is_for_admins_or_on_the_open_list(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'settings/integrations') || ! array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
                continue;
            }
            if (! $this->isForAdmins($route)) {
                $open[] = $route->getName() ?? $route->uri();
            }
        }

        $this->assertEqualsCanonicalizing(self::OPEN, $open);
    }

    public function test_every_get_route_is_for_admins_or_on_the_list_of_pages(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'settings/integrations') && in_array('GET', $route->methods(), true)
                && ! $this->isForAdmins($route)) {
                $open[] = $route->getName() ?? $route->uri();
            }
        }

        $this->assertEqualsCanonicalizing(self::OPEN_PAGES, $open);
    }

    public function test_a_saving_function_has_no_second_route_anywhere(): void
    {
        $routes = [];
        $saving = [];
        foreach (Route::getRoutes() as $route) {
            $action = ltrim($route->getActionName(), '\\');
            $routes[$action][] = implode('|', $route->methods()).' '.$route->uri();
            if (str_starts_with($route->uri(), 'settings/integrations') && array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
                $saving[$action] = true;
            }
        }

        $this->assertGreaterThan(count(self::OPEN), count($saving));
        $this->assertSame([], array_filter(array_intersect_key($routes, $saving), fn (array $found) => count($found) > 1));
    }

    /** The router's own answer, so an admin check a route switches off again does not count. */
    private function isForAdmins(\Illuminate\Routing\Route $route): bool
    {
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class); // It gives the router the name 'admin'.

        return in_array(RequireAdmin::class, Route::gatherRouteMiddleware($route), true);
    }

    private function page(): \Illuminate\Testing\TestResponse
    {
        return $this->get(route('settings.integrations'))->assertOk();
    }

    /** @return list<string> */
    private function found(string $pattern, string $html): array
    {
        preg_match_all($pattern, $html, $found);

        return array_values(array_unique($found[1]));
    }

    #[DataProvider('nonAdminRoles')]
    public function test_the_page_shows_a_non_admin_the_cards_without_the_forms(UserRole $role): void
    {
        TeamsPersona::create(['persona_key' => 'gus', 'display_name' => 'Gus', 'bot_app_id' => 'app', 'tenant_id' => 'tenant', 'bot_client_secret' => 'stored', 'conversation_refs' => ['conversation_id' => 'conv'], 'enabled' => true]);
        $actions = '/<form[^>]*action="([^"]+)"/s';
        $tests = '/id="test-([a-z0-9-]+)-btn"/';

        Setting::setValue('portal_shop_enabled', '1');
        $this->signIn(UserRole::Admin);
        $admin = $this->page()->getContent();
        $this->signIn($role);
        $response = $this->page();
        $html = $response->getContent();

        $adminOnly = [];
        foreach (Route::getRoutes() as $route) {
            if ($this->isForAdmins($route) && ! str_contains($route->uri(), '{')) {
                $adminOnly[] = url($route->uri());
            }
        }
        // These four cards show their form to everyone; the server refuses a non-admin's save.
        $shown = array_map(fn (string $name) => route(self::PREFIX.$name), ['benjipays.update', 'litsrmm.update', 'powerdmarc.update', 'technician.update']);
        $this->assertEqualsCanonicalizing($shown, array_values(array_intersect($this->found($actions, $html), $adminOnly)));
        $this->assertStringNotContainsString('conversation-binding', $html);
        $this->assertStringNotContainsString('onclick="cometAutoConfigure()"', $html);
        $this->assertStringNotContainsString('href="'.route('auth.qbo').'"', $html);

        $hidden = array_values(array_unique(array_column(self::forms(), 0)));
        foreach ($hidden as $form) {
            $url = route(str_starts_with($form, 'settings.') ? $form : self::PREFIX.$form);
            $this->assertStringContainsString('"'.$url.'"', $admin, $form.' is on the admin page');
            $this->assertStringNotContainsString('"'.$url.'"', $html, $form);
        }

        $response->assertSee('An administrator sets this.')
            ->assertSee('Auto-push draft invoices to QBO: off.')
            ->assertSee('Auto-push draft invoices to Stripe: off.')
            ->assertSee('Auto-transcribe calls with recordings: off. Minimum duration: 30 seconds.')
            ->assertSee('Client portal: off. Product shop: on. AI chatbot: off.');

        $this->assertStringNotContainsString('data-admin-only', $admin);
        $this->assertStringNotContainsString('An administrator sets this', $admin);

        // The extra forms on a connected card are gone too, not only its first one.
        foreach (['name="auto_push_invoices"', 'name="alert_min_severity"', 'name="comet_alert_enabled"', 'name="auto_transcribe"', 'name="generate_webhook_key"'] as $field) {
            $this->assertStringContainsString($field, $admin);
            $this->assertStringNotContainsString($field, $html);
        }

        // The test buttons stay, each with the box its answer goes in.
        $this->assertSame($this->found($tests, $admin), $this->found($tests, $html));
        foreach ($this->found($tests, $html) as $service) {
            $this->assertSame(1, substr_count($html, 'id="test-result-'.$service.'"'), $service);
            $this->assertSame(1, substr_count($admin, 'id="test-result-'.$service.'"'), $service);
        }
    }

    #[DataProvider('nonAdminRoles')]
    public function test_the_page_source_holds_no_stored_secret_for_a_non_admin(UserRole $role): void
    {
        $shownToAdmin = ['comet_webhook_key', 'screenconnect_webhook_secret', 'plivo_webhook_secret', 'level_webhook_secret'];
        $secrets = [...self::ENCRYPTED, ...$shownToAdmin, 'comet_account_token', 'openai_api_key', 'qbo_webhook_verifier_token',
            'level_install_account_token', 'servosity_totp_secret', 'cipp_mcp_client_secret', 'tactical_webhook_key',
            'hdb_api_key', 'huntress_api_key', 'huntress_api_secret', 'huntress_user_api_key', 'huntress_user_api_secret',
            'huntress_webhook_signing_secret', 'autoelevate_api_key', 'benjipays_api_key', 'litsrmm_api_key',
            'litsrmm_webhook_secret', 'powerdmarc_api_key', 'technician_teams_webhook_url',
            'appriver_access_token', 'appriver_refresh_token', 'cipp_mcp_oauth_token', 'cipp_mcp_connector_refresh_token'];
        foreach ($secrets as $key) {
            // The ScreenConnect secret is the one stored in plain text.
            $key === 'screenconnect_webhook_secret' ? Setting::setValue($key, 'marker-'.$key) : Setting::setEncrypted($key, 'marker-'.$key);
        }

        TeamsPersona::create(['persona_key' => 'gus', 'display_name' => 'Gus', 'bot_app_id' => 'app', 'tenant_id' => 'tenant', 'bot_client_secret' => 'marker-persona', 'enabled' => true]);

        $this->signIn(UserRole::Admin);
        $admin = $this->page()->getContent();
        foreach ($shownToAdmin as $key) {
            $this->assertStringContainsString('marker-'.$key, $admin, $key.' is on the admin page');
        }
        $this->assertStringNotContainsString('data-admin-value', $admin);

        $this->signIn($role);
        $html = $this->page()->getContent();
        foreach ([...$secrets, 'persona'] as $key) {
            $this->assertStringNotContainsString('marker-'.$key, $html, $key);
        }
        // Comet, ScreenConnect and Plivo each say that a value is set.
        $this->assertSame(3, substr_count($html, 'data-admin-value'));
    }

    #[DataProvider('webhookKeyStates')]
    public function test_the_page_offers_a_new_webhook_key_only_to_an_admin(bool $stored): void
    {
        foreach (['tactical_webhook_key', 'comet_webhook_key'] as $key) {
            $stored ? Setting::setEncrypted($key, 'stored') : Setting::where('key', $key)->delete();
        }

        $this->signIn(UserRole::Admin);
        $this->assertSame(2, substr_count($this->page()->getContent(), 'name="generate_webhook_key"'));
        $this->signIn(UserRole::Tech);
        $this->page()->assertDontSee('name="generate_webhook_key"', false);
    }

    public static function webhookKeyStates(): array
    {
        return ['no key stored' => [false], 'a key stored' => [true]];
    }

    public function test_the_appriver_connect_link_is_for_admins(): void
    {
        $link = 'href="'.route('auth.appriver').'"';

        $this->signIn(UserRole::Admin);
        $this->page()->assertSee($link, false)->assertSee('You will be redirected to log in');
        $this->signIn(UserRole::Tech);
        $this->page()->assertDontSee($link, false)->assertDontSee('You will be redirected to log in');
    }
}
