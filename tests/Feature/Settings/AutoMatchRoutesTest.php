<?php

namespace Tests\Feature\Settings;

use App\Enums\ClientStage;
use App\Models\Client;
use App\Models\ClientUnifiSite;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppRiver\AppRiverClient;
use App\Services\ControlD\ControlDClient;
use App\Services\Huntress\HuntressClient;
use App\Services\Printix\PrintixClient;
use App\Services\Qbo\QboClient;
use App\Services\Servosity\ServosityClient;
use App\Services\Stripe\StripeClient;
use App\Services\Unifi\UnifiClient;
use App\Services\Zorus\ZorusClient;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * Auto-match saves client mappings, so it takes a POST with the form token. Every vendor
 * here answers with one row that matches the client by name, so a request that got
 * through would save a mapping.
 */
class AutoMatchRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Example Client One';

    private const FORM_VALUE = 'synthetic-form-value';

    /** Reads made by the vendor double. */
    private int $reads = 0;

    /** @return array<string, array{string, string, string}> route prefix, saved column, saved id */
    public static function vendors(): array
    {
        return [
            'huntress' => ['settings.huntress-orgs', 'huntress_organization_id', '7001'],
            'unifi' => ['settings.unifi-sites', 'unifi', 'site-7001'],
            'servosity' => ['settings.servosity-companies', 'servosity_company_id', '7001'],
            'controld' => ['settings.controld-orgs', 'controld_org_id', 'org-7001'],
            'zorus' => ['settings.zorus-customers', 'zorus_customer_id', 'customer-7001'],
            'appriver' => ['settings.appriver-customers', 'appriver_customer_id', 'customer-7001'],
            'printix' => ['settings.printix-tenants', 'printix_tenant_id', 'tenant-7001'],
            'stripe' => ['settings.stripe-customers', 'stripe_customer_id', 'cus_7001'],
            'qbo' => ['settings.qbo-clients', 'qbo_customer_id', '7001'],
        ];
    }

    private function prepare(string $route): Client
    {
        Http::preventStrayRequests();
        // The real token check; only Laravel's bypass for tests is off.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        foreach (['huntress_api_key', 'huntress_api_secret', 'unifi_api_key', 'servosity_api_token', 'controld_api_key', 'zorus_api_key',
            'appriver_client_id', 'appriver_client_secret', 'appriver_access_token', 'printix_client_id', 'printix_client_secret', 'stripe_secret_key'] as $name) {
            Setting::setEncrypted($name, 'synthetic');
        }
        Setting::setValue('printix_partner_id', 'synthetic');
        Setting::setValue('servosity_totp_enrollment_id', 'synthetic');

        $row = ['name' => self::NAME];
        [$class, $method, $answer] = match ($route) {
            'settings.huntress-orgs' => [HuntressClient::class, 'getOrganizations', [$row + ['id' => 7001]]],
            'settings.unifi-sites' => [UnifiClient::class, 'allSites', [['siteId' => 'site-7001', 'hostId' => 'host-7001', 'meta' => ['desc' => self::NAME, 'name' => 'default']]]],
            'settings.servosity-companies' => [ServosityClient::class, 'getCompanies', [$row + ['id' => 7001]]],
            'settings.controld-orgs' => [ControlDClient::class, 'getSubOrganizations', [$row + ['PK' => 'org-7001']]],
            'settings.zorus-customers' => [ZorusClient::class, 'searchCustomers', [$row + ['uuid' => 'customer-7001']]],
            'settings.appriver-customers' => [AppRiverClient::class, 'getCustomers', [['CustomerId' => 'customer-7001', 'Name' => self::NAME, 'CustomerType' => 'Resold']]],
            'settings.printix-tenants' => [PrintixClient::class, 'getTenants', [['id' => 'tenant-7001', 'tenant_name' => self::NAME]]],
            'settings.stripe-customers' => [StripeClient::class, 'getAllCustomers', [$row + ['id' => 'cus_7001']]],
            'settings.qbo-clients' => [QboClient::class, 'query', ['QueryResponse' => ['Customer' => [['Id' => '7001', 'DisplayName' => self::NAME]]]]],
        };
        // Some of these controllers build their client with `new`, so the class itself is replaced.
        $made = in_array($class, [HuntressClient::class, ServosityClient::class, ZorusClient::class, PrintixClient::class, StripeClient::class], true);
        $double = \Mockery::mock($made ? 'overload:'.$class : $class);
        if ($class === AppRiverClient::class) {
            // The connected check is static on this class and reads the setting above.
            $double = \Mockery::mock($class)->makePartial();
        }
        $double->shouldReceive($method)->andReturnUsing(function () use ($answer) {
            $this->reads++;

            return $answer;
        });
        if ($class === QboClient::class) {
            $double->shouldReceive('isConnected')->andReturn(true);
        }
        if (! $made) {
            $this->app->bind($class, fn () => $double);
        }

        return Client::factory()->create(['name' => self::NAME, 'stage' => ClientStage::Active, 'is_active' => true]);
    }

    private function saved(Client $client, string $column): ?string
    {
        $value = $column === 'unifi'
            ? ClientUnifiSite::where('client_id', $client->id)->value('unifi_site_id')
            : DB::table('clients')->where('id', $client->id)->value($column);

        return $value === null ? null : (string) $value;
    }

    #[DataProvider('vendors')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_auto_match_saves_only_on_a_post_with_the_form_token(string $route, string $column, string $id): void
    {
        $client = $this->prepare($route);
        $this->actingAs(User::factory()->admin()->create())->withSession(['_token' => self::FORM_VALUE]);
        $url = route($route.'.auto-match');

        $this->get($url)->assertStatus(405);
        $this->assertSame([null, 0], [$this->saved($client, $column), $this->reads]);

        $this->post($url)->assertStatus(419);
        $this->post($url, ['_token' => 'another-form-value'])->assertStatus(419);
        $this->assertSame([null, 0], [$this->saved($client, $column), $this->reads]);

        $this->post($url, ['_token' => self::FORM_VALUE])->assertRedirect(route($route.'.index'))->assertSessionHas('success');
        $this->assertSame([$id, 1], [$this->saved($client, $column), $this->reads]);
    }

    #[DataProvider('vendors')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_mapping_page_posts_auto_match_with_the_form_token(string $route, string $column, string $id): void
    {
        $this->prepare($route);
        $html = $this->actingAs(User::factory()->admin()->create())->withSession(['_token' => self::FORM_VALUE])
            ->get(route($route.'.index'))->assertOk()->getContent();

        $url = route($route.'.auto-match');
        $this->assertSame(1, substr_count($html, $url));
        $page = new \DOMDocument;
        @$page->loadHTML($html);
        $xpath = new \DOMXPath($page);
        $form = $xpath->query("//form[@action='{$url}']");
        $this->assertSame(1, $form->length);
        $this->assertSame('POST', strtoupper($form->item(0)->getAttribute('method')));
        $this->assertSame(self::FORM_VALUE, $xpath->evaluate("string(.//input[@name='_token']/@value)", $form->item(0)));
        $this->assertSame(1, $xpath->query(".//button[@type='submit' and contains(., 'Auto-Match')]", $form->item(0))->length);
        // A form inside another form would send the outer one. The parser above may close the outer form by itself, so the text is counted.
        $before = substr($html, 0, strpos($html, $url));
        $this->assertSame(1, preg_match_all('/<form\b/i', $before) - preg_match_all('/<\/form>/i', $before));
    }

    public function test_no_get_route_leads_to_an_auto_match_action(): void
    {
        $get = $post = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            if (str_contains(strtolower($route->getActionName()), 'automatch') || str_contains($route->uri(), 'auto-match')) {
                in_array('GET', $route->methods(), true) ? $get[] = $route->uri() : $post[] = $route->uri();
            }
        }

        $this->assertSame([], $get);
        $this->assertCount(11, $post);
    }

    /**
     * GET actions whose own code writes, each looked at one by one. A new one that uses a call
     * named below fails here, so that someone decides whether it has to be a POST. Read are the
     * methods of our controllers and the functions written in the route files, each by its own
     * code only: a write inside a service they call, or by a call not named below, does not show.
     */
    public function test_a_get_action_that_writes_is_on_the_reviewed_list(): void
    {
        $writes = '/(?:->|::)(?:save(?:Quietly|OrFail|Many|ManyQuietly)?|pushQuietly|update(?:Quietly|OrFail|OrCreate|OrInsert|ExistingPivot)?'
            .'|(?:delete|forceDelete)(?:Quietly|OrFail)?|destroy|forceDestroy|truncate|restore(?:Quietly|OrCreate)?'
            .'|(?:create|forceCreate)(?:Quietly|OrFirst|Many|ManyQuietly)?|firstOrCreate|increment(?:Quietly|Each)?|decrement(?:Quietly|Each)?'
            .'|insert(?:GetId|OrIgnore|Using)?|upsert|touch|toggle|sync(?:WithoutDetaching|WithPivotValues)?|attach|detach'
            .'|statement|unprepared|affectingStatement|setValue|setEncrypted|disconnect|notify|notifyNow|dispatch(?:Sync|AfterResponse|If|Unless)?)\('
            .'|(?<![\w>:$])dispatch(?:_sync)?\(/';
        $found = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if ($route->getAction('uses') instanceof \Closure) {
                $action = new \ReflectionFunction($route->getAction('uses'));
                if (! str_starts_with($action->getFileName(), base_path('routes'))) {
                    continue;
                }
                $name = $route->uri();
            } else {
                [$class, $method] = array_pad(explode('@', $route->getActionName()), 2, '__invoke');
                if (! str_starts_with($class, 'App\\')) {
                    continue;
                }
                $action = new \ReflectionMethod($class, $method);
                $name = class_basename($class).'@'.$method;
            }
            $lines = array_slice(file($action->getFileName()), $action->getStartLine() - 1, $action->getEndLine() - $action->getStartLine() + 1);
            $code = '';
            foreach (token_get_all('<?php '.implode('', $lines)) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }
            if (preg_match($writes, $code)) {
                $found[] = $name;
            }
        }

        $found = array_values(array_unique($found));
        sort($found);
        $this->assertSame([
            'AssistantController@general', // opens the user's own general chat
            'AuthController@handleMicrosoftCallback', // sign-in, checked by its state value
            'CarbonMcpOAuthController@callback', // connects the vendor, checked by its state value
            'EmailController@show', // marks the mail as read
            'EmergencyAckController@ack', // one-tap link, checked by its signed token
            'PortalAuthController@verifyAccess', // link from a mail, checked by its signature
            'QboController@callback', // connects QuickBooks, admin only, checked by its state value
        ], $found);
    }
}
