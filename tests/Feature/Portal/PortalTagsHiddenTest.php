<?php

namespace Tests\Feature\Portal;

use App\Enums\InvoiceStatus;
use App\Enums\PersonType;
use App\Enums\TicketStatus;
use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\Tag;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Tags are staff-internal: no portal page renders one.
 *
 * What is covered: EVERY GET route of the portal, enumerated from the router
 * (every route named portal.*, which takes in the /setup install pages, plus
 * every route under the /portal prefix, named or not). The test fails if the
 * router holds a portal GET route this test does not visit, so a new portal
 * page cannot slip past it. Route parameters come from one tagged client, one
 * tagged person (a portal user of that client) and one tagged asset, plus the
 * ticket, attachment, agreements, invoice and products that make each page
 * render that client's records. Each response must have the expected status
 * and contain none of the three tag names and no tag pill.
 *
 * The three flag-gated pages (chatbot, shop, hardware) answer 404 while their
 * flags are off, so this test switches those flags on in its own database
 * (portal_chatbot_enabled, portal_shop_enabled, and the Carbon hardware
 * settings with a client mapped for it) and visits the rendered page. The
 * /setup page is given a configured installer, so it renders the real page,
 * not the "not configured" one.
 *
 * Skipped: none. Redirects (the bare /portal, the signed verify-access and
 * install-download links) and the two JSON payment-status polls are visited
 * too; their bodies are checked the same way.
 *
 * Positive control: the same check, run on the staff person, client and asset
 * pages for the same records as a Tech, fails on each page on the person
 * tag's name, and the failure message starts with "<url> renders the tag
 * <person tag>", which only the name check writes. So the name check can fail,
 * not only the pill check. The names come from the tag picker
 * (tags/_entity.blade.php): for a Tech it prints every active tag, and
 * assertNoTagName checks the person tag first, so the person tag fails first
 * on each staff page.
 * The control does not prove that a page shows its own record's pill.
 */
class PortalTagsHiddenTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON_TAG = 'Qzpersontagname';

    private const ASSET_TAG = 'Qzassettagname';

    private const CLIENT_TAG = 'Qzclienttagname';

    private const SETUP_FIXTURE = 'synthinstall00000000';

    private Client $client;

    private Person $person;

    private Asset $asset;

    private Contract $contract;

    private Ticket $ticket;

    private Invoice $invoice;

    private Attachment $attachment;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        Setting::setValue('portal_enabled', '1');
        // Flag-gated pages, switched on so they render (see the docblock).
        Setting::setValue('portal_chatbot_enabled', '1');
        Setting::setValue('portal_shop_enabled', '1');
        Setting::setValue('carbon_mcp_enabled', '1');
        Setting::setEncrypted('carbon_mcp_refresh_token', 'synthetic-refresh');
        Setting::setValue('carbon_hardware_ordering_enabled', '1');
        // A configured installer for the /setup page (no vendor call is made to render it).
        Setting::setEncrypted('level_api_key', 'synthetic-level-key');
        Setting::setEncrypted('level_install_account_token', 'synthetic-account');

        $this->client = Client::create([
            'name' => 'Synthetic Portal Co',
            'level_group_id' => base64_encode('gid://level/DeviceGroup/40123'),
            'portal_install_token' => self::SETUP_FIXTURE,
        ]);
        $this->client->forceFill(['carbon_customer_id' => 91001, 'carbon_hardware_ordering_enabled' => true])->save();
        $this->client->hardwareModels()->create(['mfg_part_no' => 'SYNTH-LAPTOP', 'label' => 'Synthetic Laptop', 'sell_price' => '200.01', 'carbon_price' => '123.45']);

        $this->person = Person::create([
            'client_id' => $this->client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Portal',
            'last_name' => 'Sample',
            'email' => 'portal-'.uniqid().'@example.test',
            'is_active' => true,
            'portal_enabled' => true,
            'company_wide_access' => true,
        ]);
        $this->asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => 'SYN-PORTAL-01', 'is_active' => true]);
        $this->asset->users()->attach($this->person->id);

        $sku = Sku::create([
            'name' => 'Synthetic Prepaid Hour', 'sku_code' => 'SYN-PREPAID-1', 'category' => 'Synthetic',
            'unit_price' => 100.00, 'unit_cost' => 40.00, 'prepaid_time_minutes' => 60,
            'is_taxable' => false, 'is_active' => true, 'portal_orderable' => true,
        ]);
        $this->contract = $this->makeContract('Synthetic Agreement A', $sku);
        $this->makeContract('Synthetic Agreement B', $sku); // two purchasable, so the picker renders instead of redirecting
        $this->contract->assets()->attach($this->asset->id);
        $this->contract->people()->attach($this->person->id);

        $this->ticket = Ticket::factory()->create([
            'client_id' => $this->client->id, 'contact_id' => $this->person->id,
            'subject' => 'Synthetic portal ticket', 'status' => TicketStatus::InProgress->value, 'closed_at' => null,
        ]);
        $this->attachment = Attachment::create([
            'filename' => 'note.txt', 'original_filename' => 'note.txt', 'mime_type' => 'text/plain',
            'size_bytes' => 9, 'storage_path' => 'attachments/synthetic/note.txt',
            'attachable_type' => Ticket::class, 'attachable_id' => $this->ticket->id,
        ]);
        Storage::disk('local')->put('attachments/synthetic/note.txt', 'synthetic');

        // One invoice serves the invoice page and both confirmation pages:
        // portal-visible status, no profile, an agreement, and the shop's notes prefix.
        $this->invoice = Invoice::create([
            'client_id' => $this->client->id, 'contract_id' => $this->contract->id,
            'invoice_number' => 'INV-SYN-0001', 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => '100.00', 'tax' => '0.00', 'total' => '100.00', 'total_cost' => '40.00', 'margin' => '60.00',
            'status' => InvoiceStatus::Synced, 'notes' => 'Product order via client portal (synthetic)',
        ]);

        $service = app(TagService::class);
        $service->attach($this->person, Tag::create(['name' => self::PERSON_TAG]), null, 'system');
        $service->attach($this->asset, Tag::create(['name' => self::ASSET_TAG]), null, 'system');
        $service->attach($this->client, Tag::create(['name' => self::CLIENT_TAG]), null, 'system');
    }

    private function makeContract(string $name, Sku $sku): Contract
    {
        return Contract::create([
            'client_id' => $this->client->id, 'name' => $name, 'type' => 'managed', 'status' => 'active',
            'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0,
            'prepay_balance' => 0, 'portal_prepay_sku_id' => $sku->id,
        ]);
    }

    private function assertNoTagName(string $html, string $where): void
    {
        foreach ([self::PERSON_TAG, self::ASSET_TAG, self::CLIENT_TAG] as $name) {
            $this->assertStringNotContainsString($name, $html, "{$where} renders the tag {$name}");
        }
        $this->assertStringNotContainsString('tag-pill', $html, "{$where} renders a tag pill");
    }

    /**
     * Every GET route of the portal, keyed by route name (or 'uri:<uri>' when
     * unnamed): every route named portal.*, and every route under /portal.
     *
     * @return list<string>
     */
    private function portalGetRoutes(): array
    {
        $keys = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $name = (string) $route->getName();
            $uri = $route->uri();
            if (str_starts_with($name, 'portal.') || $uri === 'portal' || str_starts_with($uri, 'portal/')) {
                $keys[] = $name !== '' ? $name : 'uri:'.$uri;
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * The visit plan: key => [url, signed-in as the portal person?, expected status, text the page must show].
     *
     * @return array<string, array{0: string, 1: bool, 2: int, 3: ?string}>
     */
    private function visits(): array
    {
        $invoice = $this->invoice;

        return [
            // Signed out: the sign-in pages, the signed links and the public install page.
            'portal.login' => [route('portal.login'), false, 200, null],
            'portal.password.request' => [route('portal.password.request'), false, 200, null],
            'portal.password.reset' => [route('portal.password.reset', ['token' => 'synthetic-token']), false, 200, null],
            'portal.request-access' => [route('portal.request-access'), false, 200, null],
            'portal.verify-access' => [URL::temporarySignedRoute('portal.verify-access', now()->addHour(), ['person' => $this->person->id]), false, 302, null],
            'portal.install.show' => [route('portal.install.show', ['token' => self::SETUP_FIXTURE]), false, 200, 'Synthetic Portal Co'],
            'portal.install.download' => [URL::temporarySignedRoute('portal.install.download', now()->addHour(), ['token' => self::SETUP_FIXTURE, 'platform' => 'windows']), false, 302, null],
            // Signed in as the tagged portal person.
            'uri:portal' => [url('/portal'), true, 302, null],
            'portal.dashboard' => [route('portal.dashboard'), true, 200, 'Synthetic portal ticket'],
            'portal.chatbot' => [route('portal.chatbot'), true, 200, null],
            'portal.tickets.index' => [route('portal.tickets.index'), true, 200, 'Synthetic portal ticket'],
            'portal.tickets.create' => [route('portal.tickets.create'), true, 200, null],
            'portal.tickets.show' => [route('portal.tickets.show', $this->ticket), true, 200, 'Synthetic portal ticket'],
            'portal.attachments.show' => [route('portal.attachments.show', [$this->attachment->id, $this->attachment->filename]), true, 200, null],
            'portal.invoices.index' => [route('portal.invoices.index'), true, 200, 'INV-SYN-0001'],
            'portal.invoices.show' => [route('portal.invoices.show', $invoice), true, 200, 'INV-SYN-0001'],
            'portal.assets.index' => [route('portal.assets.index'), true, 200, 'SYN-PORTAL-01'],
            'portal.assets.show' => [route('portal.assets.show', $this->asset), true, 200, 'SYN-PORTAL-01'],
            'portal.contracts.index' => [route('portal.contracts.index'), true, 200, 'Synthetic Agreement A'],
            'portal.contracts.show' => [route('portal.contracts.show', $this->contract), true, 200, 'Synthetic Agreement A'],
            'portal.prepaid.select' => [route('portal.prepaid.select'), true, 200, 'Synthetic Agreement A'],
            'portal.prepaid.form' => [route('portal.prepaid.form', $this->contract), true, 200, 'Synthetic Agreement A'],
            'portal.prepaid.confirmation' => [route('portal.prepaid.confirmation', $invoice), true, 200, 'Synthetic Agreement A'],
            'portal.prepaid.payment-status' => [route('portal.prepaid.payment-status', $invoice), true, 200, null],
            'portal.hardware' => [route('portal.hardware'), true, 200, 'Synthetic Laptop'],
            'portal.shop.index' => [route('portal.shop.index'), true, 200, 'Synthetic Prepaid Hour'],
            'portal.shop.confirmation' => [route('portal.shop.confirmation', $invoice), true, 200, 'INV-SYN-0001'],
            'portal.shop.payment-status' => [route('portal.shop.payment-status', $invoice), true, 200, null],
            'portal.account' => [route('portal.account'), true, 200, null],
        ];
    }

    public function test_the_visit_plan_covers_every_portal_get_route_in_the_router(): void
    {
        $plan = array_keys($this->visits());
        sort($plan);
        $routes = $this->portalGetRoutes();

        $this->assertNotEmpty($routes);
        $this->assertSame([], array_values(array_diff($routes, $plan)), 'portal GET routes this test does not visit');
        $this->assertSame([], array_values(array_diff($plan, $routes)), 'visited keys that are not portal GET routes');
    }

    public function test_no_portal_page_renders_a_tag_for_a_tagged_person_client_or_asset(): void
    {
        foreach ($this->visits() as $key => [$url, $signedIn, $status, $marker]) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $request = $signedIn ? $this->actingAs($this->person, 'portal') : $this;
            $response = $request->get($url);

            $actual = $response->baseResponse->getStatusCode();
            $this->assertSame($status, $actual, "{$key} answered {$actual}, expected {$status}");
            $body = (string) ($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
                ? $response->streamedContent()
                : $response->getContent());
            if ($marker !== null) {
                $this->assertStringContainsString($marker, $body, "{$key} did not render its record, so the absence below would prove nothing");
            }
            $this->assertNoTagName($body, $key);
        }
    }

    public function test_positive_control_the_same_check_fails_on_the_staff_pages(): void
    {
        $staff = User::factory()->create(['role' => UserRole::Tech, 'is_active' => true]);

        foreach ([
            route('people.show', $this->person) => self::PERSON_TAG,
            route('clients.show', $this->client) => self::CLIENT_TAG,
            route('assets.show', $this->asset) => self::ASSET_TAG,
        ] as $url => $name) {
            $html = $this->actingAs($staff)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($name, $html, "the staff page {$url} does not show the tag {$name}");
            $failed = false;
            try {
                $this->assertNoTagName($html, $url);
            } catch (\PHPUnit\Framework\ExpectationFailedException $e) {
                $failed = true;
                // The message starts with our own text; PHPUnit's printed haystack comes after it.
                // The person tag always fails first: assertNoTagName checks it first and, for a Tech, the picker prints every active tag.
                $this->assertMatchesRegularExpression('/\A'.preg_quote($url, '/').' renders the tag '.preg_quote(self::PERSON_TAG, '/').'\b/', $e->getMessage(), "the check failed on {$url}, but not on the person tag's name");
            }
            $this->assertTrue($failed, "the no-tag check passed on the staff page {$url}, so it cannot detect a tag");
        }
    }
}
