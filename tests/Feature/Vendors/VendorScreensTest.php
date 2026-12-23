<?php

namespace Tests\Feature\Vendors;

use App\Models\Client;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\Vendors\VendorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VendorScreensTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTILE = '<script>alert("x")</script>';

    private const PERSON_REFUSAL = "This address belongs to a person in People. A vendor address must be the vendor's own. If it really is the vendor's, remove it from that person first.";

    private User $admin;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->admin = User::factory()->admin()->create(['name' => 'Alex Admin', 'email' => 'admin@staff.example']);
        $this->tech = User::factory()->tech()->create(['name' => 'Sam Tech', 'email' => 'sam@staff.example']);
    }

    private function vendor(array $data = []): Vendor
    {
        return app(VendorService::class)->createVendor($data + ['name' => 'Example Backup Co.']);
    }

    private function contact(Vendor $vendor, array $data = []): VendorContact
    {
        return app(VendorService::class)->createContact($vendor, $data + ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
    }

    private function person(string $email = 'alex@example.test'): Person
    {
        return Person::create(['client_id' => Client::factory()->create()->id, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => $email, 'is_active' => true]);
    }

    /** @return array<string, array{0: string, 1: string}> every admin route */
    public static function adminRoutes(): array
    {
        return [
            'new vendor form' => ['get', 'vendors.create'],
            'create vendor' => ['post', 'vendors.store'],
            'edit vendor form' => ['get', 'vendors.edit'],
            'update vendor' => ['patch', 'vendors.update'],
            'deactivate vendor' => ['post', 'vendors.deactivate'],
            'reactivate vendor' => ['post', 'vendors.reactivate'],
            'new contact form' => ['get', 'vendors.contacts.create'],
            'create contact' => ['post', 'vendors.contacts.store'],
            'edit contact form' => ['get', 'vendors.contacts.edit'],
            'update contact' => ['patch', 'vendors.contacts.update'],
            'deactivate contact' => ['post', 'vendors.contacts.deactivate'],
            'reactivate contact' => ['post', 'vendors.contacts.reactivate'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_admin_routes_refuse_other_staff_and_guests(string $method, string $route): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor);
        // Reactivate would change nothing on an active record, so start those from inactive.
        if (str_ends_with($route, 'reactivate')) {
            $contact->update(['is_active' => false]);
            $vendor->update(['is_active' => false]);
        }
        $parameters = match (true) {
            str_contains($route, 'contacts.create'), str_contains($route, 'contacts.store') => [$vendor],
            str_contains($route, 'contacts.') => [$vendor, $contact],
            in_array($route, ['vendors.create', 'vendors.store'], true) => [],
            default => [$vendor],
        };
        $url = route($route, $parameters);
        $input = ['name' => 'Changed', 'email' => 'changed@vendor.example', 'is_active' => '1'];
        $before = [Vendor::orderBy('id')->get()->toArray(), VendorContact::orderBy('id')->get()->toArray()];
        $unchanged = fn () => $this->assertSame($before, [Vendor::orderBy('id')->get()->toArray(), VendorContact::orderBy('id')->get()->toArray()]);

        $this->$method($url, $method === 'get' ? [] : $input)->assertRedirect(route('login'));
        $unchanged();
        foreach (['tech', 'billing', 'contractor'] as $role) {
            $this->actingAs(User::factory()->$role()->create())->$method($url, $method === 'get' ? [] : $input)->assertForbidden();
            $unchanged();
        }

        $response = $this->actingAs($this->admin)->$method($url, $method === 'get' ? [] : $input);
        if ($method === 'get') {
            $response->assertOk();
        } else {
            $response->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertNotSame($before, [Vendor::orderBy('id')->get()->toArray(), VendorContact::orderBy('id')->get()->toArray()]);
        }
    }

    public function test_every_vendor_write_route_is_in_the_admin_list_above(): void
    {
        $guarded = collect(app('router')->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'vendors.'))
            ->reject(fn ($route) => in_array($route->getName(), ['vendors.index', 'vendors.show'], true));

        $this->assertEqualsCanonicalizing(array_column(self::adminRoutes(), 1), $guarded->map->getName()->values()->all());
        foreach ($guarded as $route) {
            $this->assertContains('admin', $route->gatherMiddleware(), $route->getName());
            $this->assertNotContains('DELETE', $route->methods());
        }
    }

    public function test_guests_reach_neither_the_list_nor_the_page(): void
    {
        $vendor = $this->vendor();
        $this->get(route('vendors.index'))->assertRedirect(route('login'));
        $this->get(route('vendors.show', $vendor))->assertRedirect(route('login'));
    }

    public function test_a_portal_login_reaches_no_vendor_route(): void
    {
        $vendor = $this->vendor();
        $this->actingAs($this->person(), 'portal');
        $this->app['auth']->shouldUse('web');

        $this->get(route('vendors.index'))->assertRedirect(route('login'));
        $this->get(route('vendors.show', $vendor))->assertRedirect(route('login'));
        $this->post(route('vendors.store'), ['name' => 'Changed'])->assertRedirect(route('login'));
        $this->assertSame(1, Vendor::count());
    }

    public function test_the_sidebar_has_vendors_between_assets_and_tags_for_all_staff(): void
    {
        foreach ([$this->admin, $this->tech] as $user) {
            $this->actingAs($user)->get(route('vendors.index'))->assertOk()
                ->assertSeeInOrder(['data-bs-title="Assets"', 'data-bs-title="Vendors"', 'data-bs-title="Tags"'], false)
                ->assertSee('aria-current="page"', false)
                ->assertSeeInOrder(['<a href="'.route('vendors.index').'"', 'class="sidebar-link', 'data-bs-title="Vendors"'], false);
        }
    }

    public function test_the_list_shows_the_drawn_columns_and_counts_inactive_contacts(): void
    {
        $vendor = $this->vendor(['what_we_buy' => 'Server backup', 'support_email' => 'support@vendor.example', 'relationship_owner_id' => $this->admin->id]);
        $this->contact($vendor);
        $this->contact($vendor, ['email' => 'riley@vendor.example', 'is_active' => false]);
        $vendor->tickets()->attach(Ticket::factory()->create());
        $this->vendor(['name' => 'Another Old Vendor', 'is_active' => false]);

        $response = $this->actingAs($this->tech)->get(route('vendors.index'))->assertOk()
            ->assertSeeInOrder(['Name', 'What we buy', 'Support email', 'Relationship owner', 'Contacts', 'Tickets', 'Status'])
            ->assertSeeInOrder(['Example Backup Co.', 'Server backup', 'support@vendor.example', 'Alex Admin',
                '<td class="text-end">2</td>', '<td class="text-end">1</td>', 'Active', 'Another Old Vendor', 'Inactive'], false)
            ->assertDontSee('New vendor');
        $this->assertSame(2, $response->viewData('vendors')->total());

        $this->actingAs($this->admin)->get(route('vendors.index'))->assertSee('New vendor');
    }

    public function test_the_empty_list_shows_the_drawn_state_and_only_admins_get_the_button(): void
    {
        $this->actingAs($this->tech)->get(route('vendors.index'))->assertOk()
            ->assertSee('No vendors yet')->assertSee('A vendor is a company you buy from.')
            ->assertDontSee('New vendor')->assertDontSee('No vendors match this filter.');
        $this->actingAs($this->admin)->get(route('vendors.index'))->assertSee('New vendor');
    }

    public function test_search_and_status_filter_the_list(): void
    {
        $this->vendor(['name' => 'Example Voice Ltd.', 'what_we_buy' => 'Phone lines']);
        $this->vendor(['name' => 'Example Filter Inc.', 'what_we_buy' => 'Web filtering', 'is_active' => false]);
        $names = fn (array $query) => $this->actingAs($this->tech)->get(route('vendors.index', $query))->assertOk()->viewData('vendors')->pluck('name')->all();

        $this->assertSame(['Example Voice Ltd.'], $names(['search' => 'voice']));
        $this->assertSame(['Example Filter Inc.'], $names(['search' => 'web']));
        $this->assertSame(['Example Voice Ltd.'], $names(['status' => 'active']));
        $this->assertSame(['Example Filter Inc.'], $names(['status' => 'inactive']));
        $this->assertSame([], $names(['status' => 'active', 'search' => 'web']));
        $this->assertCount(2, $names(['status' => 'nonsense']));
        $this->assertCount(2, $names(['search' => ['x']]));
        $this->get(route('vendors.index', ['search' => 'nothing']))->assertSee('No vendors match this filter.')->assertDontSee('No vendors yet');
    }

    public function test_search_takes_wildcards_literally(): void
    {
        $this->vendor();
        $this->actingAs($this->tech);
        foreach (['%', '_'] as $wildcard) {
            $this->assertSame(0, $this->get(route('vendors.index', ['search' => $wildcard]))->viewData('vendors')->total());
        }

        // SQLite has no default escape character, so the pattern sent to MariaDB is checked here.
        DB::enableQueryLog();
        $this->get(route('vendors.index', ['search' => 'a\\b%c_d']))->assertOk();
        $patterns = collect(DB::getQueryLog())->pluck('bindings')->flatten()->filter(fn ($b) => is_string($b) && str_starts_with($b, '%'))->unique()->values()->all();
        $this->assertSame(['%a\\\\b\\%c\\_d%'], $patterns);
    }

    public function test_the_list_is_paginated_and_keeps_the_filter(): void
    {
        for ($i = 1; $i <= 51; $i++) {
            $this->vendor(['name' => sprintf('Vendor %02d', $i)]);
        }
        $this->actingAs($this->tech)->get(route('vendors.index', ['status' => 'active']))
            ->assertSee('Vendor 50')->assertDontSee('Vendor 51')->assertSee('status=active&amp;page=2', false);
        $this->get(route('vendors.index', ['page' => 2]))->assertSee('Vendor 51');
    }

    /** Queries on vendor and link tables, and user or client lookups, must not grow with the rows. */
    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();

        return count(DB::getQueryLog());
    }

    public function test_the_list_and_the_page_do_not_query_per_row(): void
    {
        $this->actingAs($this->admin);
        $vendor = $this->vendor();
        $add = function (int $n) use ($vendor): void {
            $owner = User::factory()->create();
            $other = $this->vendor(['name' => "Other {$n}", 'relationship_owner_id' => $owner->id]);
            $ticket = Ticket::factory()->create();
            app(VendorService::class)->linkTicket($ticket, $vendor, $owner);
            app(VendorService::class)->linkTicket($ticket, $other, $owner);
            $this->contact($vendor, ['email' => "c{$n}@vendor.example"]);
        };
        $add(1);
        $this->get(route('vendors.index')); // warms the sidebar counters
        $before = [$this->queries(route('vendors.index')), $this->queries(route('vendors.show', $vendor))];
        foreach (range(2, 6) as $n) {
            $add($n);
        }

        $this->assertSame($before, [$this->queries(route('vendors.index')), $this->queries(route('vendors.show', $vendor))]);
    }

    private function fullVendor(): Vendor
    {
        $vendor = $this->vendor(['what_we_buy' => 'Server backup', 'support_email' => 'support@vendor.example', 'support_portal_url' => 'https://portal.vendor.example',
            'account_number' => 'EXAMPLE-0001', 'relationship_owner_id' => $this->admin->id, 'notes' => 'Quote the account number.']);
        $this->contact($vendor, ['role' => 'Support lead', 'phone' => '555-0142']);

        return $vendor;
    }

    public function test_all_staff_read_the_whole_page_and_only_admins_get_edit_controls(): void
    {
        $vendor = $this->fullVendor();
        $controls = [route('vendors.edit', $vendor), route('vendors.deactivate', $vendor), '/contacts/', 'Add contact', '>Edit<', 'Deactivate'];

        $page = $this->actingAs($this->tech)->get(route('vendors.show', $vendor))->assertOk()
            ->assertSee('Only admins can change vendors.')
            ->assertSeeInOrder(['Server backup', 'support@vendor.example', 'https://portal.vendor.example', 'EXAMPLE-0001', 'Alex Admin', 'Quote the account number.'])
            ->assertSeeInOrder(['Jordan Example', 'Support lead', 'jordan@vendor.example', '555-0142', 'Active'])
            ->assertSee('<a href="https://portal.vendor.example" target="_blank" rel="noopener noreferrer">', false)
            ->assertSee('No linked tickets.');
        foreach ($controls as $control) {
            $page->assertDontSee($control, false);
        }

        $page = $this->actingAs($this->admin)->get(route('vendors.show', $vendor))->assertDontSee('Only admins can change vendors.');
        foreach ($controls as $control) {
            $page->assertSee($control, false);
        }
    }

    public function test_a_blank_vendor_shows_dashes_and_the_empty_lines(): void
    {
        $this->actingAs($this->tech)->get(route('vendors.show', $this->vendor()))->assertOk()
            ->assertSee('No contacts yet.')->assertSee('No linked tickets.')->assertDontSee('noopener', false);
    }

    public function test_a_portal_address_that_is_not_http_is_never_a_link(): void
    {
        $vendor = $this->vendor();
        // Past the service on purpose: the page must not trust the column.
        DB::table('vendors')->where('id', $vendor->id)->update(['support_portal_url' => 'javascript:alert(1)']);

        $this->actingAs($this->tech)->get(route('vendors.show', $vendor))->assertSee('javascript:alert(1)')->assertDontSee('href="javascript', false);
        foreach (['ftp://portal.vendor.example', 'file://host/share'] as $address) {
            DB::table('vendors')->where('id', $vendor->id)->update(['support_portal_url' => $address]);
            $this->get(route('vendors.show', $vendor))->assertSee($address)->assertDontSee('href="'.$address, false);
        }
        // Shaped like a web address, or only starting like one. The portal link is the page's only link with noopener.
        foreach (['javascript://vendor.example/%0Aalert(1)', 'JAVASCRIPT://vendor.example/%0Aalert(1)', 'httpx://host.example', 'http://', 'http:host.example'] as $address) {
            DB::table('vendors')->where('id', $vendor->id)->update(['support_portal_url' => $address]);
            $this->get(route('vendors.show', $vendor))->assertSee($address)->assertDontSee('noopener', false);
        }
    }

    /** The link rule accepts markup characters in a host name, so being a link does not make an address safe to print. */
    public function test_a_portal_address_that_is_a_link_is_escaped_in_the_link_and_in_its_text(): void
    {
        $address = 'https://a<b>c.example/?x=1&y=2';
        $this->assertTrue(Str::isUrl($address, ['http', 'https']));
        $vendor = $this->vendor();
        DB::table('vendors')->where('id', $vendor->id)->update(['support_portal_url' => $address]);

        $html = $this->actingAs($this->tech)->get(route('vendors.show', $vendor))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="'.e($address).'" target="_blank" rel="noopener noreferrer">'.e($address).' <i', $html);
        $this->assertStringNotContainsString($address, $html);
    }

    public function test_linked_tickets_are_newest_link_first_with_who_linked_them(): void
    {
        $vendor = $this->vendor();
        $client = Client::factory()->create(['name' => 'Example Dental Co.']);
        $late = Ticket::factory()->create(['client_id' => $client->id, 'subject' => 'First ticket, linked last']);
        $early = Ticket::factory()->create(['client_id' => null, 'subject' => 'Second ticket, linked first']);
        $deleted = Ticket::factory()->create(['subject' => 'Deleted ticket']);
        // 05:00 UTC is still the day before in the app timezone.
        $this->travelTo('2026-12-12 05:00:00');
        \App\Models\Setting::setValue('app_timezone', 'America/Los_Angeles');
        app(VendorService::class)->linkTicket($early, $vendor, label: 'Example agent');
        app(VendorService::class)->linkTicket($deleted, $vendor);
        app(VendorService::class)->linkTicket($late, $vendor, $this->tech);
        $deleted->delete();

        $this->actingAs($this->tech)->get(route('vendors.show', $vendor))->assertOk()
            ->assertSeeInOrder([$late->display_id, 'First ticket, linked last', 'Example Dental Co.', $late->status->label(), 'Sam Tech', 'Dec 11, 2026',
                $early->display_id, 'Second ticket, linked first', '-', 'Example agent', 'Dec 11, 2026'])
            ->assertDontSee('Deleted ticket');
    }

    public function test_the_linked_tickets_are_paginated(): void
    {
        $vendor = $this->vendor();
        foreach (range(1, 26) as $n) {
            app(VendorService::class)->linkTicket(Ticket::factory()->create(['subject' => sprintf('Subject %02d', $n)]), $vendor);
        }

        $this->actingAs($this->tech)->get(route('vendors.show', $vendor))->assertSee('Subject 26')->assertDontSee('Subject 01');
        $this->get(route('vendors.show', [$vendor, 'page' => 2]))->assertSee('Subject 01');
    }

    public function test_an_admin_creates_and_edits_a_vendor(): void
    {
        $this->actingAs($this->admin)->get(route('vendors.create'))->assertOk()
            ->assertSee('No passwords or keys here.')
            ->assertSee('Optional. Saved in lower case. Cannot be an address held by an active person, a staff user, or another vendor or its contacts. Unaccented English letters, digits and ordinary keyboard symbols only, and no domain part starting with <span class="text-nowrap">xn--</span>.', false)
            ->assertDontSee('name="is_active"', false)->assertDontSee('type="email"', false);

        $this->post(route('vendors.store'), ['name' => ' Example Backup Co. ', 'what_we_buy' => '', 'support_email' => 'Support@Vendor.example',
            'relationship_owner_id' => (string) $this->tech->id, 'notes' => '', 'support_portal_url' => '', 'account_number' => ''])
            ->assertRedirect(route('vendors.show', $vendor = Vendor::sole()))->assertSessionHas('success', 'Vendor created.');
        $this->assertSame(['Example Backup Co.', null, 'support@vendor.example', $this->tech->id, true],
            [$vendor->name, $vendor->what_we_buy, $vendor->support_email, (int) $vendor->relationship_owner_id, $vendor->is_active]);

        $this->get(route('vendors.edit', $vendor))->assertOk()->assertSee('value="support@vendor.example"', false)
            ->assertSee('An inactive vendor stays on its tickets but cannot be linked to new ones.')
            ->assertSee('<option value="'.$this->tech->id.'" selected>', false);
        $this->patch(route('vendors.update', $vendor), ['name' => 'Example Backup Inc.', 'support_email' => '', 'relationship_owner_id' => '', 'is_active' => '0'])
            ->assertRedirect(route('vendors.show', $vendor))->assertSessionHas('success', 'Changes saved.');
        $vendor->refresh();
        $this->assertSame(['Example Backup Inc.', null, null, false], [$vendor->name, $vendor->support_email, $vendor->relationship_owner_id, $vendor->is_active]);

        $this->patch(route('vendors.update', $vendor), ['is_active' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($vendor->fresh()->is_active);
    }

    public function test_an_inactive_owner_stays_selected_and_other_inactive_staff_are_not_offered(): void
    {
        $owner = User::factory()->create(['name' => 'Former Owner']);
        $vendor = $this->vendor(['relationship_owner_id' => $owner->id]);
        $owner->update(['is_active' => false]);
        User::factory()->create(['name' => 'Former Other', 'is_active' => false]);

        $this->actingAs($this->admin)->get(route('vendors.edit', $vendor))
            ->assertSee('<option value="'.$owner->id.'" selected>', false)->assertDontSee('Former Other');
        $this->get(route('vendors.create'))->assertDontSee('Former Owner');

        $form = route('vendors.edit', $vendor);
        $this->patch(route('vendors.update', $vendor), ['name' => 'Renamed'] + $this->formValues($form))->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', $owner->id], [$vendor->fresh()->name, (int) $vendor->fresh()->relationship_owner_id]);
    }

    public function test_the_owner_chosen_before_a_refusal_stays_chosen(): void
    {
        $vendor = $this->vendor();
        $this->actingAs($this->admin)->patch(route('vendors.update', $vendor), ['name' => '', 'relationship_owner_id' => (string) $this->tech->id])->assertSessionHasErrors('name');

        $this->get(route('vendors.edit', $vendor))->assertSee('<option value="'.$this->tech->id.'" selected>', false);
    }

    /** What a browser sends when the form on this page is saved as drawn, or with its boxes unticked, with each line break as two characters. */
    private function formValues(string $url, bool $untick = false): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->get($url)->assertOk()->getContent());
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query("//form[.//*[@id='name']]")->item(0);
        $values = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            if ($field->getAttribute('type') === 'checkbox' && ($untick || ! $field->hasAttribute('checked'))) {
                continue;
            }
            $values[$field->getAttribute('name')] = match ($field->nodeName) {
                'textarea' => preg_replace('/\r\n|\r|\n/', "\r\n", $field->textContent),
                'select' => $xpath->query('.//option[@selected]', $field)->item(0)?->getAttribute('value') ?? '',
                default => $field->getAttribute('value'),
            };
        }

        return array_diff_key($values, ['_token' => 1, '_method' => 1]);
    }

    /** @return array<string, array{0: string}> */
    public static function editForms(): array
    {
        return ['vendor' => ['vendor'], 'contact' => ['contact']];
    }

    /** @return array{0: Vendor|VendorContact, 1: string, 2: string} the record, its form, its save address */
    private function editForm(string $which, bool $active = true): array
    {
        $vendor = $this->vendor($which === 'vendor' ? ['is_active' => $active] : []);
        if ($which === 'vendor') {
            return [$vendor, route('vendors.edit', $vendor), route('vendors.update', $vendor)];
        }
        $contact = $this->contact($vendor, ['is_active' => $active]);

        return [$contact, route('vendors.contacts.edit', [$vendor, $contact]), route('vendors.contacts.update', [$vendor, $contact])];
    }

    #[DataProvider('editForms')]
    public function test_a_form_opened_before_a_deactivate_or_reactivate_does_not_undo_it(string $which): void
    {
        $this->actingAs($this->admin);
        foreach ([true, false] as $drawn) {
            [$record, $form, $save] = $this->editForm($which, $drawn);
            $sent = $this->formValues($form);
            $record->update(['is_active' => ! $drawn]);

            // Refused once first: the form drawn again still knows what it was opened with.
            $this->patch($save, ['name' => ''] + $sent)->assertSessionHasErrors('name');
            $again = $this->formValues($form);
            $this->patch($save, ['name' => 'Renamed'] + $again)->assertSessionHasNoErrors();
            $this->assertSame(['Renamed', ! $drawn], [$record->fresh()->name, $record->fresh()->is_active]);

            $this->patch($save, ['name' => 'Renamed again'] + $sent)->assertSessionHasNoErrors();
            $this->assertSame(['Renamed again', ! $drawn], [$record->fresh()->name, $record->fresh()->is_active]);
            $record->delete();
        }
    }

    #[DataProvider('editForms')]
    public function test_a_deliberate_change_of_active_on_the_form_takes_effect(string $which): void
    {
        $this->actingAs($this->admin);
        [$record, $form, $save] = $this->editForm($which);

        $this->patch($save, ['is_active' => '0'] + $this->formValues($form))->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->is_active);
        // Kept across a refusal of another field.
        $this->patch($save, ['is_active' => '1', 'name' => ''] + $this->formValues($form))->assertSessionHasErrors('name');
        $this->patch($save, ['name' => 'Renamed'] + $this->formValues($form))->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->is_active);
    }

    /** A browser sends nothing for an unticked box, so only the form's own hidden 0 can say it was unticked. */
    #[DataProvider('editForms')]
    public function test_unticking_active_on_the_drawn_form_deactivates(string $which): void
    {
        $this->actingAs($this->admin);
        [$record, $form, $save] = $this->editForm($which);

        $this->patch($save, $this->formValues($form, untick: true))->assertSessionHasNoErrors();
        $this->assertFalse($record->fresh()->is_active);
    }

    #[DataProvider('editForms')]
    public function test_an_opened_with_value_that_only_looks_equal_does_not_hide_a_change(string $which): void
    {
        $this->actingAs($this->admin);
        [$record, $form, $save] = $this->editForm($which, false);

        $this->patch($save, ['is_active' => '1', 'is_active_was' => '01'] + $this->formValues($form))->assertSessionHasNoErrors();
        $this->assertTrue($record->fresh()->is_active);
    }

    public function test_a_refused_odd_active_value_does_not_tick_the_box(): void
    {
        [$vendor, $form, $save] = $this->editForm('vendor', false);
        $this->actingAs($this->admin)->patch($save, ['name' => 'Renamed', 'is_active' => 'on', 'is_active_was' => '0'])->assertSessionHasErrors('is_active');

        $this->assertDoesNotMatchRegularExpression('/id="is_active"[^>]*checked/', $this->get($form)->assertSee('value="Renamed"', false)->getContent());
        $this->assertFalse($vendor->fresh()->is_active);
    }

    public function test_only_the_two_character_line_break_in_notes_is_changed(): void
    {
        $vendor = $this->vendor();
        $this->actingAs($this->admin)->patch(route('vendors.update', $vendor), ['name' => 'Renamed', 'notes' => "a\rb\r\nc"])->assertSessionHasNoErrors();

        $this->assertSame("a\rb\nc", $vendor->fresh()->notes);
    }

    public function test_notes_with_line_breaks_are_saved_as_stored_and_counted_once_per_break(): void
    {
        $notes = str_repeat(str_repeat('n', 49)."\n", 199).str_repeat('n', 50);
        $this->assertSame(10000, strlen($notes));
        $vendor = $this->vendor(['notes' => $notes]);
        $this->actingAs($this->admin);

        $sent = $this->formValues(route('vendors.edit', $vendor));
        $this->assertSame(10199, strlen($sent['notes']));
        $this->patch(route('vendors.update', $vendor), ['name' => 'Renamed'] + $sent)->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', $notes], [$vendor->fresh()->name, $vendor->fresh()->notes]);

        $this->post(route('vendors.store'), ['name' => 'Second', 'notes' => $sent['notes']])->assertSessionHasNoErrors();
        $this->assertSame($notes, Vendor::where('name', 'Second')->sole()->notes);
    }

    /** Laravel trims form input before the service sees it. Another caller's input is not trimmed of this character. */
    public function test_a_hidden_space_after_an_address_is_dropped_by_the_form_and_refused_by_the_service(): void
    {
        $this->actingAs($this->admin)->post(route('vendors.store'), ['name' => 'By form', 'support_email' => "support@vendor.example\u{200B}"])->assertSessionHasNoErrors();
        $this->assertSame('support@vendor.example', Vendor::sole()->support_email);

        try {
            $this->vendor(['support_email' => "other@vendor.example\u{200B}"]);
            $this->fail('The service saved an address that ends in a zero-width space.');
        } catch (ValidationException $e) {
            $this->assertSame(['support_email'], array_keys($e->errors()));
        }
        $this->assertSame(1, Vendor::count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> submitted values, refused field, text */
    public static function vendorRefusals(): array
    {
        return [
            'no name' => [['name' => ''], 'name', 'The name field is required.'],
            'long name' => [['name' => str_repeat('n', 256)], 'name', 'must not be greater than 255'],
            'array name' => [['name' => ['x']], 'name', 'must be a string'],
            'long purpose' => [['what_we_buy' => str_repeat('n', 256)], 'what_we_buy', 'must not be greater than 255'],
            'long account number' => [['account_number' => str_repeat('n', 101)], 'account_number', 'must not be greater than 100'],
            'long notes' => [['notes' => str_repeat('n', 10001)], 'notes', 'must not be greater than 10000'],
            'portal scheme' => [['support_portal_url' => 'ftp://portal.vendor.example'], 'support_portal_url', 'must be a valid URL'],
            'unknown owner' => [['relationship_owner_id' => '999999'], 'relationship_owner_id', 'is invalid'],
            'not an address' => [['support_email' => 'not-an-address'], 'support_email', 'must be a valid email address'],
            'accented address' => [['support_email' => 'supp%C3%B6rt@vendor.example'], 'support_email', 'only unaccented English letters'],
            'punycode domain' => [['support_email' => 'support@xn--vendr-mua.example'], 'support_email', 'no domain part can start with xn--'],
            'person' => [['support_email' => 'Alex@example.test'], 'support_email', self::PERSON_REFUSAL],
            'staff' => [['support_email' => 'sam@staff.example'], 'support_email', 'This address belongs to a staff user.'],
            'other vendor' => [['support_email' => 'help@other.example'], 'support_email', 'This address is the support email of another vendor'],
            'contact of another vendor' => [['support_email' => 'desk@other.example'], 'support_email', 'This address belongs to a contact of another vendor'],
        ];
    }

    private function occupyAddresses(): void
    {
        $this->person();
        $this->contact($this->vendor(['name' => 'Other Vendor', 'support_email' => 'help@other.example']), ['email' => 'desk@other.example']);
    }

    /** Follow a refused save back to its form: text beside the field, typed values kept, no success line. */
    private function assertRefusalShown(string $method, string $url, array $input, string $form, string $field, string $text): void
    {
        // The Referer is another page on purpose: the refusal must still land on the form.
        $this->from(route('dashboard'))->$method($url, $input)->assertRedirect($form)->assertSessionHasErrors($field)->assertSessionMissing('success');
        $page = $this->get($form)->assertOk()->assertSee($text)->assertSee('Typed value kept');
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$page->getContent());
        $xpath = new \DOMXPath($dom);
        $feedback = $xpath->query("//*[@name='{$field}' and contains(@class,'is-invalid')]/following-sibling::*[contains(@class,'invalid-feedback')]");
        $this->assertSame(1, $feedback->length, "No refusal beside {$field}.");
        $this->assertStringContainsString($text, $feedback->item(0)->textContent);
        if (is_string($input[$field] ?? null) && $field !== 'relationship_owner_id') {
            $input_ = $xpath->query("//*[@name='{$field}']")->item(0);
            $this->assertSame($input[$field], $input_->nodeName === 'textarea' ? $input_->textContent : $input_->getAttribute('value'));
        }
    }

    #[DataProvider('vendorRefusals')]
    public function test_a_refused_vendor_save_shows_beside_the_field_and_saves_nothing(array $input, string $field, string $text): void
    {
        $this->occupyAddresses();
        $input = array_map(fn ($v) => is_string($v) ? rawurldecode($v) : $v, $input);
        $vendor = $this->fullVendor();
        $before = Vendor::orderBy('id')->get()->toArray();
        $this->actingAs($this->admin);
        $kept = $field === 'what_we_buy' ? ['account_number' => 'Typed value kept'] : ['what_we_buy' => 'Typed value kept'];

        $this->assertRefusalShown('post', route('vendors.store'), $input + $kept + ['name' => 'New One'], route('vendors.create'), $field, $text);
        $this->assertRefusalShown('patch', route('vendors.update', $vendor), $input + $kept + ['name' => 'New Name', 'is_active' => '1'], route('vendors.edit', $vendor), $field, $text);
        $this->assertSame($before, Vendor::orderBy('id')->get()->toArray());
    }

    public function test_a_field_cleared_before_a_refusal_stays_cleared_and_active_stays_unticked(): void
    {
        $vendor = $this->fullVendor();
        $this->actingAs($this->admin)->patch(route('vendors.update', $vendor), ['name' => '', 'what_we_buy' => '', 'is_active' => '0'])->assertSessionHasErrors('name');

        $html = $this->get(route('vendors.edit', $vendor))->assertDontSee('Server backup')->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="is_active"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/id="is_active"[^>]*checked/', $this->get(route('vendors.edit', $vendor))->getContent());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function contactRefusals(): array
    {
        return [
            'no name' => [['name' => ''], 'name', 'The name field is required.'],
            'long phone' => [['phone' => str_repeat('5', 51)], 'phone', 'must not be greater than 50'],
            'no address' => [['email' => ''], 'email', 'The email field is required.'],
            'accented address' => [['email' => 'j%C3%B6rdan@vendor.example'], 'email', 'only unaccented English letters'],
            'person' => [['email' => 'alex@example.test'], 'email', self::PERSON_REFUSAL],
            'staff' => [['email' => 'sam@staff.example'], 'email', 'This address belongs to a staff user.'],
            'other vendor' => [['email' => 'help@other.example'], 'email', 'This address is the support email of another vendor'],
            'contact of another vendor' => [['email' => 'desk@other.example'], 'email', 'This address belongs to a contact of another vendor'],
            'second contact with the address' => [['email' => 'riley@vendor.example'], 'email', 'This address already belongs to a vendor contact.'],
        ];
    }

    #[DataProvider('contactRefusals')]
    public function test_a_refused_contact_save_shows_beside_the_field_and_saves_nothing(array $input, string $field, string $text): void
    {
        $this->occupyAddresses();
        $input = array_map('rawurldecode', $input);
        $vendor = $this->vendor();
        $contact = $this->contact($vendor);
        $this->contact($vendor, ['name' => 'Riley Example', 'email' => 'riley@vendor.example']);
        $before = VendorContact::orderBy('id')->get()->toArray();
        $this->actingAs($this->admin);
        $rest = ['role' => 'Typed value kept', 'name' => 'New One', 'email' => 'new@vendor.example'];

        $this->assertRefusalShown('post', route('vendors.contacts.store', $vendor), $input + $rest, route('vendors.contacts.create', $vendor), $field, $text);
        $this->assertRefusalShown('patch', route('vendors.contacts.update', [$vendor, $contact]), $input + $rest + ['is_active' => '1'], route('vendors.contacts.edit', [$vendor, $contact]), $field, $text);
        $this->assertSame($before, VendorContact::orderBy('id')->get()->toArray());
    }

    public function test_an_admin_adds_and_edits_a_contact(): void
    {
        $vendor = $this->vendor();
        $this->actingAs($this->admin)->get(route('vendors.contacts.create', $vendor))
            ->assertSee('For Example Backup Co. A vendor contact is not a person record: it has no portal login and does not show in client lists.')
            ->assertDontSee('name="is_active"', false);
        $this->post(route('vendors.contacts.store', $vendor), ['name' => 'Jordan Example', 'email' => 'Jordan@vendor.example', 'role' => '', 'phone' => ''])
            ->assertRedirect(route('vendors.show', $vendor))->assertSessionHas('success', 'Contact added.');
        $contact = VendorContact::sole();
        $this->assertSame([$vendor->id, 'jordan@vendor.example', true], [(int) $contact->vendor_id, $contact->email, $contact->is_active]);

        $this->get(route('vendors.contacts.edit', [$vendor, $contact]))->assertOk()->assertSee('value="jordan@vendor.example"', false);
        $this->patch(route('vendors.contacts.update', [$vendor, $contact]), ['name' => 'Jordan E.', 'email' => 'jordan@vendor.example', 'is_active' => '0'])
            ->assertRedirect(route('vendors.show', $vendor))->assertSessionHas('success', 'Changes saved.');
        $this->assertSame(['Jordan E.', false], [$contact->fresh()->name, $contact->fresh()->is_active]);
    }

    public function test_a_create_form_sets_neither_active_nor_another_vendor(): void
    {
        $other = $this->vendor(['name' => 'Other Vendor']);
        $this->actingAs($this->admin)->post(route('vendors.store'), ['name' => 'New Vendor', 'is_active' => '0'])->assertSessionHasNoErrors();
        $vendor = Vendor::where('name', 'New Vendor')->sole();
        $this->post(route('vendors.contacts.store', $vendor), ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example', 'is_active' => '0', 'vendor_id' => (string) $other->id])->assertSessionHasNoErrors();

        $contact = VendorContact::sole();
        $this->assertSame([true, true, $vendor->id], [$vendor->is_active, $contact->is_active, (int) $contact->vendor_id]);
    }

    public function test_a_contact_is_not_found_under_another_vendor(): void
    {
        $contact = $this->contact($this->vendor());
        $other = $this->vendor(['name' => 'Other Vendor']);
        $before = $contact->fresh()->toArray();
        $this->actingAs($this->admin);

        $this->get(route('vendors.contacts.edit', [$other, $contact]))->assertNotFound();
        $this->patch(route('vendors.contacts.update', [$other, $contact]), ['name' => 'Changed'])->assertNotFound();
        $this->post(route('vendors.contacts.deactivate', [$other, $contact]))->assertNotFound();
        $this->post(route('vendors.contacts.reactivate', [$other, $contact]))->assertNotFound();
        $this->assertSame($before, $contact->fresh()->toArray());
    }

    public function test_an_admin_deactivates_and_reactivates_a_vendor_and_a_contact(): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor);
        $page = route('vendors.show', $vendor);
        $this->actingAs($this->admin);

        $this->post(route('vendors.contacts.deactivate', [$vendor, $contact]))->assertRedirect($page)->assertSessionHas('success', 'Contact deactivated.');
        $this->assertFalse($contact->fresh()->is_active);
        $this->get($page)->assertSee('Contact deactivated.')->assertSee(route('vendors.contacts.reactivate', [$vendor, $contact]));
        $this->post(route('vendors.contacts.reactivate', [$vendor, $contact]))->assertRedirect($page)->assertSessionHas('success', 'Contact reactivated.');
        $this->assertTrue($contact->fresh()->is_active);

        $this->post(route('vendors.deactivate', $vendor))->assertRedirect($page)->assertSessionHas('success', 'Vendor deactivated.');
        $this->assertFalse($vendor->fresh()->is_active);
        $this->get($page)->assertSee(route('vendors.reactivate', $vendor));
        $this->post(route('vendors.reactivate', $vendor))->assertRedirect($page)->assertSessionHas('success', 'Vendor reactivated.');
        $this->assertTrue($vendor->fresh()->is_active);
    }

    private function assertRefusedOnThePage(string $url, Vendor $vendor, string $text): void
    {
        $page = route('vendors.show', $vendor);
        $this->from(route('dashboard'))->actingAs($this->admin)->post($url)->assertRedirect($page)->assertSessionMissing('success');
        $this->get($page)->assertOk()->assertSee($text)->assertDontSee('reactivated.');
    }

    public function test_a_refused_reactivation_is_shown_on_the_vendor_page(): void
    {
        $bySupport = $this->vendor(['support_email' => 'support@one.example', 'is_active' => false]);
        $this->person('support@one.example');
        $this->assertRefusedOnThePage(route('vendors.reactivate', $bySupport), $bySupport, self::PERSON_REFUSAL);

        $byContact = $this->vendor(['is_active' => false]);
        $blocking = $this->contact($byContact, ['email' => 'desk@two.example']);
        $this->person('desk@two.example');
        $this->assertRefusedOnThePage(route('vendors.reactivate', $byContact), $byContact, "Contact {$blocking->id} blocks reactivation. ".self::PERSON_REFUSAL);

        $this->assertSame([false, false], [$bySupport->fresh()->is_active, $byContact->fresh()->is_active]);
    }

    public function test_a_refused_vendor_reactivation_from_the_edit_form_is_shown_beside_active(): void
    {
        $vendor = $this->vendor(['is_active' => false]);
        $this->contact($vendor, ['email' => 'desk@two.example']);
        $this->person('desk@two.example');
        $this->actingAs($this->admin)->patch(route('vendors.update', $vendor), ['name' => 'Renamed', 'is_active' => '1'])->assertSessionHasErrors('is_active');

        $this->get(route('vendors.edit', $vendor))->assertSee('blocks reactivation.')->assertSee('value="Renamed"', false);
        $this->assertSame(['Example Backup Co.', false], [$vendor->fresh()->name, $vendor->fresh()->is_active]);
    }

    public function test_a_refused_contact_reactivation_is_shown_under_that_contact(): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor, ['name' => 'Avery Example', 'is_active' => false]);
        $this->contact($vendor, ['name' => 'Zoe Example', 'email' => 'zoe@vendor.example', 'is_active' => false]);
        $this->person('jordan@vendor.example');

        $this->actingAs($this->admin)->post(route('vendors.contacts.reactivate', [$vendor, $contact]))->assertRedirect(route('vendors.show', $vendor));
        $page = $this->get(route('vendors.show', $vendor))->assertSeeInOrder(['Avery Example', self::PERSON_REFUSAL, 'Zoe Example']);
        $this->assertSame(1, substr_count($page->getContent(), e(self::PERSON_REFUSAL)));
        $this->assertFalse($contact->fresh()->is_active);
    }

    public function test_hostile_text_is_escaped_on_every_vendor_screen(): void
    {
        $owner = User::factory()->admin()->create(['name' => self::HOSTILE]);
        $vendor = $this->vendor(['name' => self::HOSTILE, 'what_we_buy' => self::HOSTILE, 'account_number' => self::HOSTILE, 'notes' => self::HOSTILE, 'relationship_owner_id' => $owner->id]);
        $contact = $this->contact($vendor, ['name' => self::HOSTILE, 'role' => self::HOSTILE, 'phone' => self::HOSTILE]);
        $ticket = Ticket::factory()->create(['subject' => self::HOSTILE, 'client_id' => Client::factory()->create(['name' => self::HOSTILE])->id]);
        app(VendorService::class)->linkTicket($ticket, $vendor, label: self::HOSTILE);
        $this->actingAs($this->admin);

        foreach ([route('vendors.index'), route('vendors.show', $vendor), route('vendors.edit', $vendor), route('vendors.contacts.create', $vendor),
            route('vendors.contacts.edit', [$vendor, $contact]), route('vendors.index', ['search' => self::HOSTILE])] as $url) {
            $this->get($url)->assertOk()->assertDontSee(self::HOSTILE, false)->assertSee(self::HOSTILE);
        }
    }

    public function test_a_hostile_stored_address_is_escaped_on_the_list_and_the_vendor_page(): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor);
        $stored = fn (string $field) => $field.self::HOSTILE;
        // Past the service on purpose: it refuses these, and the pages must not trust the columns.
        DB::table('vendors')->where('id', $vendor->id)->update(['support_email' => $stored('email'), 'support_portal_url' => $stored('portal')]);
        DB::table('vendor_contacts')->where('id', $contact->id)->update(['email' => $stored('contact')]);

        $this->actingAs($this->tech)->get(route('vendors.index'))->assertOk()->assertDontSee(self::HOSTILE, false)->assertSee($stored('email'));
        $page = $this->get(route('vendors.show', $vendor))->assertOk()->assertDontSee(self::HOSTILE, false);
        foreach (['email', 'portal', 'contact'] as $field) {
            $page->assertSee($stored($field));
        }
    }

    public function test_the_refusal_beside_active_is_escaped(): void
    {
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['is_active' => [self::HOSTILE]]));

        $this->actingAs($this->admin)->withSession(['errors' => $errors])->get(route('vendors.edit', $this->vendor()))
            ->assertOk()->assertSee(self::HOSTILE)->assertDontSee(self::HOSTILE, false);
    }

    public function test_no_vendor_screen_offers_a_delete(): void
    {
        $vendor = $this->fullVendor();
        $this->actingAs($this->admin);
        foreach ([route('vendors.index'), route('vendors.show', $vendor), route('vendors.edit', $vendor)] as $url) {
            $this->get($url)->assertOk()->assertDontSee('value="DELETE"', false);
        }
    }
}
