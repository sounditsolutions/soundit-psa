<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Http\Middleware\RequireAdmin;
use App\Models\SignalConfigLog;
use App\Models\SignalDelivery;
use App\Models\SignalDestination;
use App\Models\SignalEvent;
use App\Models\SignalEventTypeSetting;
use App\Models\SignalRoute;
use App\Models\User;
use App\Services\Signals\SignalRelayMatrix;
use App\Support\McpConfig;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Alerts Hub settings are changed by administrators only. Every staff user can read the four pages. */
class AlertsHubAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'signal_destinations', 'signal_routes', 'signal_route_steps', 'signal_event_type_settings',
        'signal_events', 'signal_deliveries', 'signal_inbox', 'signal_config_log',
    ];

    /** The pages a non-admin may open. A new GET route is for admins or is added here. */
    private const OPEN_PAGES = [
        'settings.alerts.destinations.show',
        'settings.alerts.index',
        'settings.alerts.matrix',
        'settings.alerts.routes.show',
    ];

    private SignalDestination $destination;

    private SignalRoute $signalRoute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        McpConfig::rotateStaffToken(['poll_signals'], 'desk');
        McpConfig::rotateStaffToken(['poll_signals'], 'relay');
        app(SignalRelayMatrix::class)->setRelay('relay', 'ticket.created', true);
        app(SignalRelayMatrix::class)->setNudge('relay', 'ticket.created', true);
        $this->destination = SignalDestination::create(['label' => 'Desk inbox', 'type' => 'mcp', 'mcp_token_label' => 'desk', 'enabled' => true]);
        $this->signalRoute = SignalRoute::create(['label' => 'Desk route', 'event_filter' => ['types' => ['ticket.created']], 'cooldown_seconds' => 300, 'enabled' => false]);
        $this->signalRoute->steps()->create(['step_order' => 1, 'destination_id' => $this->destination->id]);
    }

    /** One request per writing route: method, name, body. */
    public static function writes(): array
    {
        $route = ['label' => 'New route', 'event_filter' => ['types' => ['ticket.created', 'agent.flag_attention']], 'steps' => [['destination_id' => 'DESTINATION']]];

        return [
            'create a destination' => ['post', 'destinations.store', ['label' => 'New', 'type' => 'webhook', 'address' => 'https://93.184.216.34/hook']],
            'change a destination' => ['put', 'destinations.update', ['label' => 'Changed', 'type' => 'email', 'address' => 'new@example.com']],
            'switch a destination' => ['post', 'destinations.toggle', []],
            'send a test' => ['post', 'destinations.test', []],
            'create a route' => ['post', 'routes.store', $route],
            'change a route' => ['put', 'routes.update', $route],
            'switch a route' => ['post', 'routes.toggle', []],
            'matrix relay' => ['post', 'matrix.relay', ['token_label' => 'desk', 'type_key' => 'ticket.created', 'relay' => 1]],
            'matrix nudge' => ['post', 'matrix.nudge', ['token_label' => 'relay', 'type_key' => 'ticket.created', 'nudge' => 0]],
            'matrix type switch' => ['post', 'matrix.type-toggle', ['type_key' => 'ticket.created', 'enabled' => 0]],
        ];
    }

    public static function nonAdminRoles(): array
    {
        $roles = array_filter(UserRole::cases(), fn (UserRole $role) => $role !== UserRole::Admin);

        return array_combine(array_column($roles, 'value'), array_map(fn (UserRole $role) => [$role], $roles));
    }

    /** @return array<string, array<int, array<string, mixed>>> every row of the Alerts Hub's tables */
    private function rows(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }

    private function address(string $name): string
    {
        return match (true) {
            in_array($name, ['destinations.show', 'destinations.update', 'destinations.toggle', 'destinations.test'], true) => route('settings.alerts.'.$name, $this->destination),
            in_array($name, ['routes.show', 'routes.update', 'routes.toggle'], true) => route('settings.alerts.'.$name, $this->signalRoute),
            default => route('settings.alerts.'.$name),
        };
    }

    private function send(string $method, string $name, array $body): TestResponse
    {
        array_walk_recursive($body, function (&$value): void {
            $value = $value === 'DESTINATION' ? $this->destination->id : $value;
        });

        return $this->{$method}($this->address($name), $body);
    }

    private function signIn(UserRole $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));
    }

    #[DataProvider('writes')]
    public function test_a_non_admin_change_is_refused_and_leaves_every_row(string $method, string $name, array $body): void
    {
        foreach (self::nonAdminRoles() as [$role]) {
            $this->signIn($role);
            $before = $this->rows();

            $this->send($method, $name, $body)->assertForbidden();

            $this->assertSame($before, $this->rows(), $role->value);
        }
    }

    #[DataProvider('writes')]
    public function test_an_admin_change_is_stored(string $method, string $name, array $body): void
    {
        $this->signIn(UserRole::Admin);
        $before = $this->rows();

        $this->send($method, $name, $body)->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $changed = array_keys(array_filter($this->rows(), fn (array $rows, string $table) => $rows !== $before[$table], ARRAY_FILTER_USE_BOTH));
        if ($name === 'destinations.test') {
            $this->assertContains('signal_inbox', $changed);
        } else {
            $this->assertContains('signal_config_log', $changed);
            $this->assertNotSame(['signal_config_log'], $changed);
            $this->assertSame(auth()->id(), SignalConfigLog::latest('id')->value('user_id'));
        }
    }

    public function test_every_writing_route_is_for_admins_and_has_a_case_here(): void
    {
        $open = [];
        $names = [];
        foreach ($this->alertRoutes() as $route) {
            if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS'])) {
                $names[] = $route->getName();
                if (! $this->isForAdmins($route)) {
                    $open[] = $route->getName() ?? $route->uri();
                }
            }
        }

        $this->assertSame([], $open);
        $this->assertEqualsCanonicalizing(array_map(fn (array $write) => 'settings.alerts.'.$write[1], array_values(self::writes())), $names);
    }

    public function test_every_page_is_for_admins_or_on_the_list_of_open_pages(): void
    {
        $open = [];
        foreach ($this->alertRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && ! $this->isForAdmins($route)) {
                $open[] = $route->getName() ?? $route->uri();
            }
        }

        $this->assertEqualsCanonicalizing(self::OPEN_PAGES, $open);
    }

    public function test_only_an_admin_opens_the_create_pages(): void
    {
        foreach (['destinations.create', 'routes.create'] as $name) {
            foreach (self::nonAdminRoles() as [$role]) {
                $this->signIn($role);
                $this->get($this->address($name))->assertForbidden();
            }
            $this->signIn(UserRole::Admin);
            $this->get($this->address($name))->assertOk()->assertSee('<form', false);
        }
    }

    #[DataProvider('nonAdminRoles')]
    public function test_the_open_pages_have_no_form_for_a_non_admin(UserRole $role): void
    {
        SignalEventTypeSetting::setGlobalEnabled('ticket.client_replied', false);
        $this->deliverTo($this->destination);
        $controls = [
            'index' => [route('settings.alerts.destinations.create'), route('settings.alerts.routes.create')],
            'matrix' => array_map(fn (string $name) => route('settings.alerts.matrix.'.$name), ['relay', 'nudge', 'type-toggle']),
            'destinations.show' => [$this->address('destinations.update'), $this->address('destinations.toggle'), $this->address('destinations.test')],
            'routes.show' => [$this->address('routes.update'), $this->address('routes.toggle')],
        ];

        foreach ($controls as $name => $addresses) {
            $this->signIn(UserRole::Admin);
            $admin = $this->content($name);
            $this->signIn($role);
            $page = $this->content($name);
            $whole = $this->get($this->address($name))->getContent();

            if ($name !== 'matrix') {
                $this->assertStringContainsString('agent.flag_attention', $page, $name.' lists the delivery');
            }
            foreach ($addresses as $address) {
                $this->assertMatchesRegularExpression('~(action|href)="'.preg_quote($address, '~').'"~', $admin, $name);
                // With or without the host, and with or without a query.
                $path = preg_quote(parse_url($address, PHP_URL_PATH), '~');
                $this->assertDoesNotMatchRegularExpression('~(action|href)=["\'](https?://[^/"\']+)?'.$path.'["\'?#]~', $whole, $name);
            }
            $this->assertStringNotContainsString('<form', $page, $name);
            $this->assertDoesNotMatchRegularExpression('~<form\b[^>]*settings/alerts~', $whole, $name);
            $this->assertDoesNotMatchRegularExpression('/<(input|select|textarea|button)\b/', $page, $name);
            // The overview says it on both cards that have a button for an administrator.
            $this->assertSame($name === 'index' ? 2 : 1, substr_count($page, 'An administrator sets this.'), $name);
            $this->assertStringNotContainsString('An administrator sets this.', $admin, $name);
        }
    }

    #[DataProvider('nonAdminRoles')]
    public function test_a_non_admin_still_reads_what_is_set(UserRole $role): void
    {
        SignalEventTypeSetting::setGlobalEnabled('ticket.client_replied', false);
        app(SignalRelayMatrix::class)->setRelay('relay', 'ticket.sla_breached', true);
        $this->signIn($role);

        $index = $this->content('index');
        foreach (['Desk inbox', 'Desk route', 'Managed by the relay matrix', 'Relay Matrix'] as $text) {
            $this->assertStringContainsString($text, $index);
        }
        $this->assertMatchesRegularExpression('~</i>Relay routes\s*<span class="badge bg-secondary ms-2">Managed by the relay matrix</span>\s*</span>\s*<a\b[^>]*>\s*<i\b[^>]*></i>Open relay matrix\s*</a>\s*</div>\s*<div class="card-body pb-0">\s*<p\b[^>]*>\s*One route per MCP token, created and maintained by the <strong>relay matrix</strong>\. They are listed so\s+nothing delivers invisibly\.\s*</p>\s*</div>\s*<div class="table-responsive">~s', $index);
        $this->assertStringContainsString('Delivery health', $this->content('destinations.show'));
        $this->assertStringContainsString('Recent fires', $this->content('routes.show'));

        $rows = $this->matrixRows();
        $this->assertStringContainsString('bg-success">Enabled<', $rows['ticket.created']);
        $this->assertStringContainsString('bg-secondary">Disabled<', $rows['ticket.client_replied']);
        // The relay token's cell is relayed and nudging; the desk token's cell is neither.
        $cells = $this->cellsByToken($rows['ticket.created']);
        foreach (['>Relay<' => 1, '>Also-nudge active<' => 1, 'bi-bell-fill"' => 1, '>Not relaying<' => 0] as $text => $count) {
            $this->assertSame($count, substr_count($cells['relay'], $text), 'relay '.$text);
            $this->assertSame($text === '>Not relaying<' ? 1 : 0, substr_count($cells['desk'], $text), 'desk '.$text);
        }
        $this->assertSame(2, substr_count($rows['ticket.client_replied'], '>Not relaying<'));
        // Relayed without the nudge: no bell, and no attribute but a class.
        $cells = $this->cellsByToken($rows['ticket.sla_breached']);
        foreach (['relay' => 'Relay', 'desk' => 'Not relaying'] as $token => $text) {
            $this->assertSame($text, trim(strip_tags($cells[$token])), $token);
            $this->assertDoesNotMatchRegularExpression('/nudge|bi-bell|\s(?!class=)[\w:-]+=/i', $cells[$token], $token);
        }
        // A type that cannot be routed is shown as neither enabled nor disabled.
        $row = $rows['asset.watch_fired'];
        $this->assertSame(1, preg_match('~<td\b.*?</td>~s', $row, $first));
        $this->assertSame(
            'Asset watch fired (owner only) asset.watch_fired no emitter yet not routable',
            trim(preg_replace('/\s+/', ' ', strip_tags($first[0]))),
        );
        $this->assertDoesNotMatchRegularExpression('/bg-(?!light)|<(i|svg|img)\b|\s(?!class=)[\w:-]+=/i', $row);
        foreach ($this->cellsByToken($row) as $token => $cell) {
            $this->assertSame('—', trim(strip_tags($cell)), $token);
        }
    }

    #[DataProvider('nonAdminRoles')]
    public function test_a_non_admin_sees_addresses_only_masked_and_no_secret(UserRole $role): void
    {
        // Each user name, each password, each part of the host, each part of the path and each secret holds the mark
        // "q-", which URL encoding leaves as it is. The layout prints file times and a random token on each page; those
        // never hold it.
        // Each address has its own last four characters. Neither ending is that of the secrets, and neither is part of
        // a user name or a password.
        $wake = 'https://q-wake-user:q-wake-pass@q-bell.q-test.q-example:8443/q-wake/q-private-q-wq-';
        $hook = 'https://q-hook-user:q-hook-pass@q-hook.q-test.q-example:9443/q-in/q-private-q-hq-';
        $this->destination->forceFill(['wake_url' => $wake, 'wake_secret' => 'q-q-q-q-q-q-'])->save();
        $webhook = SignalDestination::create(['label' => 'Hook', 'type' => 'webhook', 'address' => $hook, 'secret' => 'q-q-q-q-q-q-', 'enabled' => true]);
        $this->signalRoute->steps()->create(['step_order' => 2, 'destination_id' => $webhook->id]);
        $this->deliverTo($webhook, 2);
        $this->deliverTo($this->destination);
        $this->signIn($role);

        $pages = [
            'route page' => $this->get($this->address('routes.show'))->assertOk()->getContent(),
            'matrix' => $this->get($this->address('matrix'))->assertOk()->getContent(),
            'overview' => $this->get($this->address('index'))->assertOk()->getContent(),
            'inbox page' => $this->get($this->address('destinations.show'))->assertOk()->getContent(),
            'webhook page' => $this->get(route('settings.alerts.destinations.show', $webhook))->assertOk()->getContent(),
        ];
        foreach ($pages as $name => $page) {
            foreach (['q-wake-user', 'q-wake-pass', 'q-hook-user', 'q-hook-pass'] as $part) {
                $this->assertStringNotContainsStringIgnoringCase($part, $page, $name);
            }
        }
        // The overview shows the masked form of each address with its own destination, in the table and in the list for
        // small screens. Apart from that, no page shows a mark.
        $overview = preg_replace('/\s+/', ' ', strip_tags($pages['overview']));
        foreach ([
            'q-bell.q-test.q-example ...-wq-' => ['Desk inbox MCP desk Wake: ', 'Desk inbox Open MCP Target desk Wake: '],
            'q-hook.q-test.q-example ...-hq-' => ['Hook WEBHOOK ', 'Hook Open WEBHOOK Target '],
        ] as $masked => $places) {
            foreach ($places as $place) {
                $this->assertStringContainsString($place.$masked.' ', $overview);
            }
            $pages['overview'] = str_replace($masked, '', $pages['overview']);
        }
        foreach ($pages as $name => $page) {
            $this->assertStringNotContainsStringIgnoringCase('q-', $page, $name);
        }
        $this->assertStringContainsString('agent.flag_attention', $pages['overview']);
        // Each destination page lists its own delivery.
        foreach (['webhook page' => 'Hook', 'inbox page' => 'Desk inbox'] as $name => $label) {
            $this->assertSame(1, substr_count($pages[$name], 'Made-up error'), $name);
            $this->assertStringContainsString('Made-up error for '.$label.'<', $pages[$name]);
        }
        $this->assertStringContainsString('>Hook<', $pages['route page']);
    }

    public function test_a_non_admin_is_not_told_to_use_a_control_that_is_not_there(): void
    {
        $this->destination->forceFill(['mcp_token_label' => 'gone'])->save();
        $texts = [
            'destinations.show' => ['pick an active token below'],
            'index' => ['edit them there'],
            'matrix' => ['Choose which alert types relay'],
        ];
        foreach ($texts as $name => $advice) {
            $this->signIn(UserRole::Admin);
            $admin = $this->content($name);
            $this->signIn(UserRole::Tech);
            $page = $this->content($name);
            foreach ($advice as $text) {
                $this->assertStringContainsString($text, $admin);
                $this->assertStringNotContainsString($text, $page);
            }
        }
        $this->assertStringContainsString('No agent can poll this destination.', $this->content('destinations.show'));

        DB::table('mcp_tokens')->delete();
        $this->assertStringContainsString('No active MCP tokens yet.', $this->content('matrix'));
        $this->assertStringNotContainsString('Mint a token', $this->content('matrix'));
        $this->signIn(UserRole::Admin);
        $this->assertStringContainsString('Mint a token', $this->content('matrix'));
    }

    /** A failed delivery on the route of this test, so that the lists of the pages have a row. */
    private function deliverTo(SignalDestination $destination, int $step = 1): void
    {
        $event = SignalEvent::create(['type_key' => 'agent.flag_attention', 'summary' => 'Made up', 'context' => [], 'occurred_at' => now()]);
        SignalDelivery::create([
            'event_id' => $event->id, 'route_id' => $this->signalRoute->id, 'step_order' => $step,
            'destination_id' => $destination->id, 'status' => 'failed', 'error' => 'Made-up error for '.$destination->label,
        ]);
    }

    /** The page between the layout's own menus: from its content section to the end of <main>. */
    private function content(string $name): string
    {
        $html = $this->get($this->address($name))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<main\b.*?</main>~s', $html, $main));

        return $main[0];
    }

    /** @return array<string, string> matrix table rows by alert type */
    private function matrixRows(): array
    {
        preg_match_all('~<tr\b.*?</tr>~s', $this->content('matrix'), $found);
        $rows = [];
        foreach ($found[0] as $row) {
            if (preg_match('~<code[^>]*>([^<]+)</code>~', $row, $key)) {
                $rows[$key[1]] = $row;
            }
        }

        return $rows;
    }

    /** @return array<string, string> the token cells of one matrix row, by the label at the top of their column */
    private function cellsByToken(string $row): array
    {
        preg_match_all('~<th class="text-center".*?<div class="fw-semibold">([^<]+)</div>~s', $this->content('matrix'), $labels);
        preg_match_all('~<td\b.*?</td>~s', $row, $cells);

        return array_combine($labels[1], array_slice($cells[0], 1));
    }

    /** @return list<\Illuminate\Routing\Route> */
    private function alertRoutes(): array
    {
        return array_values(array_filter(iterator_to_array(Route::getRoutes()), fn ($route) => preg_match('~^settings/alerts(/|$)~', $route->uri()) === 1));
    }

    /** The router's own answer, so an admin check a route switches off again does not count. */
    private function isForAdmins(\Illuminate\Routing\Route $route): bool
    {
        $this->app->make(Kernel::class); // It gives the router the name 'admin'.

        return in_array(RequireAdmin::class, Route::gatherRouteMiddleware($route), true);
    }
}
