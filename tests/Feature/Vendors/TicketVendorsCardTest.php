<?php

namespace Tests\Feature\Vendors;

use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\VendorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class TicketVendorsCardTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTILE = '</script><script>alert("x")</script>';

    private User $tech;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->tech = User::factory()->tech()->create(['name' => 'Sam Tech']);
        $this->ticket = Ticket::factory()->create();
    }

    private function vendor(array $data = []): Vendor
    {
        return app(VendorService::class)->createVendor($data + ['name' => 'Example Backup Co.']);
    }

    private function link(Vendor $vendor, ?User $user = null, ?string $label = null): void
    {
        app(VendorService::class)->linkTicket($this->ticket, $vendor, $user, $label);
    }

    private function page()
    {
        return $this->get(route('tickets.show', $this->ticket))->assertOk();
    }

    /** The card alone, so other cards on the page cannot satisfy an assertion. */
    private function card(): string
    {
        $html = $this->page()->getContent();
        $from = strpos($html, 'id="ticketVendors"');
        $this->assertNotFalse($from);

        return substr($html, $from, strpos($html, '<i class="bi bi-info-circle me-2"></i>Details', $from) - $from);
    }

    public function test_the_card_sits_between_ticket_info_and_details(): void
    {
        $this->actingAs($this->tech);
        $this->page()->assertSeeInOrder(['</i>Ticket Info</div>', '</i>Vendors</div>', 'No vendor linked.', 'Link vendor', '</i>Details</div>'], false);
    }

    public function test_guests_and_portal_logins_reach_no_link_route(): void
    {
        $vendor = $this->vendor();
        $this->link($vendor);
        $other = $this->vendor(['name' => 'Other Vendor']);
        $refused = function () use ($vendor, $other): void {
            $this->get(route('tickets.vendors.options', $this->ticket))->assertRedirect(route('login'));
            $this->post(route('tickets.vendors.store', $this->ticket), ['vendor_id' => $other->id])->assertRedirect(route('login'));
            $this->delete(route('tickets.vendors.destroy', [$this->ticket, $vendor]))->assertRedirect(route('login'));
            $this->assertSame([$vendor->id], $this->ticket->vendors()->pluck('vendors.id')->all());
        };

        $refused();
        $person = Person::create(['client_id' => $this->ticket->client_id, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'alex@example.test', 'is_active' => true]);
        $this->actingAs($person, 'portal');
        $this->app['auth']->shouldUse('web');
        $refused();
    }

    public function test_any_staff_user_links_and_unlinks_and_the_link_records_them(): void
    {
        $vendor = $this->vendor(['support_email' => 'support@vendor.example']);
        Setting::setValue('app_timezone', 'America/Los_Angeles');
        foreach (['admin', 'tech', 'billing', 'contractor'] as $role) {
            $user = User::factory()->$role()->create(['name' => "Example {$role}"]);
            $this->travelTo('2026-12-19 05:00:00');
            $this->actingAs($user)->post(route('tickets.vendors.store', $this->ticket), ['vendor_id' => (string) $vendor->id])
                ->assertRedirect(route('tickets.show', $this->ticket))->assertSessionHas('success', 'Vendor linked.');
            $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $this->ticket->id, 'vendor_id' => $vendor->id, 'linked_by_user_id' => $user->id, 'linked_by_label' => null]);

            $card = $this->card();
            foreach (['Example Backup Co.', 'support@vendor.example', "Linked by Example {$role}, Dec 18", 'aria-label="Unlink Example Backup Co."'] as $text) {
                $this->assertStringContainsString($text, $card);
            }

            $this->delete(route('tickets.vendors.destroy', [$this->ticket, $vendor]))
                ->assertRedirect(route('tickets.show', $this->ticket))->assertSessionHas('success', 'Vendor unlinked.');
            $this->assertDatabaseCount('ticket_vendor', 0);
        }
    }

    public function test_an_agent_link_shows_its_label(): void
    {
        $this->link($this->vendor(), label: 'Example agent');
        $this->actingAs($this->tech);
        $this->assertStringContainsString('Linked by Example agent, ', $this->card());
    }

    public function test_a_second_link_keeps_the_first_linker_and_says_it_was_already_linked(): void
    {
        $vendor = $this->vendor();
        $this->link($vendor, $this->tech);

        $this->actingAs(User::factory()->tech()->create())->post(route('tickets.vendors.store', $this->ticket), ['vendor_id' => $vendor->id])
            ->assertRedirect(route('tickets.show', $this->ticket))->assertSessionMissing('success')->assertSessionHasNoErrors();
        $this->assertStringContainsString('This vendor is already linked.', $this->card());
        $this->assertStringNotContainsString('This vendor is already linked.', $this->card(), 'Said once, not on the next visit');
        $this->assertSame([$this->tech->id], DB::table('ticket_vendor')->pluck('linked_by_user_id')->all());
    }

    private function assertLinkRefused(mixed $vendorId, string $text): void
    {
        $this->actingAs($this->tech)->from(route('dashboard'))->post(route('tickets.vendors.store', $this->ticket), ['vendor_id' => $vendorId])
            ->assertRedirect(route('tickets.show', $this->ticket))->assertSessionMissing('success');
        $this->assertStringContainsString(e($text), $this->card());
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_an_inactive_vendor_is_refused_when_posted(): void
    {
        $this->assertLinkRefused($this->vendor(['is_active' => false])->id, 'This vendor is inactive. Reactivate the vendor before linking it to a ticket.');
    }

    public function test_a_missing_or_unknown_vendor_is_refused(): void
    {
        $this->assertLinkRefused('', 'The vendor id field is required.');
        $this->assertLinkRefused('999999', 'The selected vendor id is invalid.');
        $this->assertLinkRefused('abc', 'The vendor id field must be an integer.');
    }

    public function test_a_merged_ticket_refuses_a_direct_link_and_keeps_only_unlink(): void
    {
        $linked = $this->vendor();
        $this->link($linked, $this->tech);
        $into = Ticket::factory()->create(['client_id' => $this->ticket->client_id]);
        $this->ticket->forceFill(['parent_ticket_id' => $into->id])->save();

        $this->actingAs($this->tech)->post(route('tickets.vendors.store', $this->ticket), ['vendor_id' => $this->vendor(['name' => 'Other Vendor'])->id])
            ->assertRedirect(route('tickets.show', $this->ticket))->assertSessionMissing('success');
        $card = $this->card();
        $this->assertStringContainsString("This ticket was merged into ticket {$into->id}. A vendor cannot be linked to a merged ticket.", $card);
        $this->assertStringNotContainsString('Link vendor', $card);
        $this->assertStringContainsString('aria-label="Unlink Example Backup Co."', $card);
        $this->assertDatabaseCount('ticket_vendor', 1);

        $this->delete(route('tickets.vendors.destroy', [$this->ticket, $linked]))->assertSessionHas('success', 'Vendor unlinked.');
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_unlinking_a_vendor_that_is_not_linked_is_refused(): void
    {
        $this->actingAs($this->tech)->delete(route('tickets.vendors.destroy', [$this->ticket, $this->vendor()]))->assertSessionMissing('success');
        $this->assertStringContainsString('This vendor is not linked to this ticket.', $this->card());
    }

    public function test_a_linked_vendor_that_is_now_inactive_is_marked(): void
    {
        $vendor = $this->vendor();
        $this->link($vendor);
        $this->actingAs($this->tech);
        $this->assertStringNotContainsString('Inactive', $this->card());
        app(VendorService::class)->updateVendor($vendor, ['is_active' => false]);
        $this->assertStringContainsString('<span class="badge bg-secondary">Inactive</span>', $this->card());
    }

    private function offered(string $q): array
    {
        return $this->actingAs($this->tech)->getJson(route('tickets.vendors.options', [$this->ticket, 'q' => $q]))->assertOk()->json();
    }

    public function test_the_picker_offers_active_vendors_that_are_not_linked_yet(): void
    {
        $this->link($this->vendor());
        $voice = $this->vendor(['name' => 'Example Voice Ltd.', 'what_we_buy' => 'Phone lines', 'notes' => 'Private note', 'account_number' => 'EXAMPLE-0001']);
        $this->vendor(['name' => 'Example Filter Inc.', 'is_active' => false]);

        $expected = ['vendors' => [['id' => $voice->id, 'name' => 'Example Voice Ltd.', 'what_we_buy' => 'Phone lines']], 'no_match' => false];
        $this->assertSame($expected, $this->offered('exa'));
        $this->assertSame($expected, $this->offered('phone'));
        $this->assertSame(['vendors' => [], 'no_match' => true], $this->offered('filter'));
        $this->assertSame(['vendors' => [], 'no_match' => true], $this->offered('%'));
        $this->assertSame(['vendors' => [], 'no_match' => false], $this->offered('backup'));
    }

    public function test_the_picker_lists_by_name(): void
    {
        foreach (['Example Middle', 'Example Apple', 'Example Zebra'] as $name) {
            $this->vendor(['name' => $name]);
        }
        $this->assertSame(['Example Apple', 'Example Middle', 'Example Zebra'], array_column($this->offered('example')['vendors'], 'name'));
    }

    public function test_the_picker_answer_is_capped(): void
    {
        foreach (range(1, 21) as $n) {
            $this->vendor(['name' => "Example {$n}"]);
        }
        $this->assertCount(20, $this->offered('example')['vendors']);
    }

    public function test_the_picker_markup_is_there_and_its_script_builds_text_only(): void
    {
        $this->actingAs($this->tech);
        $card = $this->card();
        foreach (['Link a vendor', 'Active vendors only.', 'No active vendor matches.', 'name="vendor_id"', e(route('tickets.vendors.options', $this->ticket))] as $text) {
            $this->assertStringContainsString($text, $card);
        }
        // Each line is on the page, hidden until the script shows it.
        foreach (['None' => 'No active vendor matches.', 'Linked' => 'Already linked to this ticket.', 'Failed' => 'Vendor search failed. Try again.'] as $id => $text) {
            $this->assertMatchesRegularExpression('#<div id="vendorPicker'.$id.'" class="[^"]*\bd-none\b[^"]*" role="\w+">'.preg_quote($text, '#').'</div>#', $card);
        }
        $this->page()->assertSee('js/ticket-vendor-picker.js', false);

        $script = file_get_contents(public_path('js/ticket-vendor-picker.js'));
        $this->assertStringContainsString('name.textContent = vendor.name;', $script);
        $this->assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML|document\.write/', $script);
    }

    /** The suite runs no JavaScript, so this holds the script's text: any failed search shows the fixed line, and nothing from the error. */
    public function test_a_failed_search_shows_the_fixed_line_only(): void
    {
        $script = preg_replace('/\s+/', ' ', file_get_contents(public_path('js/ticket-vendor-picker.js')));
        $this->assertStringContainsString("failed: document.getElementById('vendorPickerFailed'),", $script);
        $this->assertStringContainsString("(r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)))", $script);
        $this->assertStringContainsString(".catch(function (e) { console.error('Vendor lookup failed', e); if (request === latest) { show([], 'failed'); } });", $script);
        $this->assertStringContainsString("show(data.vendors, data.vendors.length ? null : (data.no_match ? 'none' : 'linked'));", $script);
        $this->assertStringContainsString("Object.keys(notes).forEach((name) => notes[name].classList.toggle('d-none', name !== note));", $script);
    }

    /** Text only, as above: typing drops the old matches and the choice, and a late answer to older text is ignored. */
    public function test_the_picker_script_cannot_link_a_vendor_the_text_no_longer_names(): void
    {
        $script = preg_replace('/\s+/', ' ', file_get_contents(public_path('js/ticket-vendor-picker.js')));
        foreach (["const request = ++latest; const text = search.value.trim(); clearTimeout(timer); show([], null); if (text === '') { return; }",
            '.then(function (data) { if (request === latest) { show(data.vendors,',
            'select(list.firstElementChild);',
            "vendorId.value = option ? option.dataset.vendorId : ''; linkBtn.disabled = !option;",
            "search.addEventListener('input', lookUp);",
            "if (vendorId.value === '') { e.preventDefault(); }"] as $text) {
            $this->assertStringContainsString($text, $script);
        }
    }

    public function test_a_hostile_vendor_name_is_escaped_in_the_card_and_the_picker_answer(): void
    {
        $this->link($this->vendor(['name' => self::HOSTILE]), label: self::HOSTILE);
        $this->actingAs($this->tech);
        $this->page()->assertDontSee(self::HOSTILE, false)->assertSee(self::HOSTILE);

        $this->vendor(['name' => self::HOSTILE.' two']);
        $response = $this->getJson(route('tickets.vendors.options', [$this->ticket, 'q' => 'two']))->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertSame(self::HOSTILE.' two', $response->json('vendors.0.name'));
    }

    public function test_a_hostile_stored_support_email_is_escaped_in_the_card(): void
    {
        $vendor = $this->vendor();
        $this->link($vendor);
        // Past the service on purpose: it refuses this, and the card must not trust the column.
        DB::table('vendors')->where('id', $vendor->id)->update(['support_email' => self::HOSTILE]);

        $this->actingAs($this->tech)->page()->assertDontSee(self::HOSTILE, false)->assertSee(self::HOSTILE);
    }

    public function test_the_unlink_form_sends_delete_to_the_unlink_address(): void
    {
        $this->link($vendor = $this->vendor());

        $this->assertMatchesRegularExpression('#<form method="POST" action="'.preg_quote(route('tickets.vendors.destroy', [$this->ticket, $vendor]), '#')
            .'">(?:(?!</form>).)*<input type="hidden" name="_method" value="DELETE">#s', $this->actingAs($this->tech)->card());
    }

    public function test_the_cards_refusal_and_notice_are_escaped(): void
    {
        $this->actingAs($this->tech);
        foreach (['errors' => (new ViewErrorBag)->put('vendors', new MessageBag(['vendor_id' => [self::HOSTILE]])), 'vendorNotice' => self::HOSTILE] as $key => $value) {
            $this->withSession([$key => $value]);
            $card = $this->card();
            $this->assertStringContainsString(e(self::HOSTILE), $card);
            $this->assertStringNotContainsString(self::HOSTILE, $card);
            $this->flushSession();
        }
    }

    public function test_the_card_does_not_query_per_vendor(): void
    {
        $this->actingAs($this->tech);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page();

            return count(DB::getQueryLog());
        };
        $this->link($this->vendor(), User::factory()->create());
        $this->page();
        $before = $count();
        foreach (range(1, 4) as $n) {
            $this->link($this->vendor(['name' => "Example {$n}"]), User::factory()->create());
        }
        $this->assertSame($before, $count());
    }

    public function test_the_portal_ticket_page_shows_no_vendor(): void
    {
        Setting::setValue('portal_enabled', '1');
        $person = Person::create(['client_id' => $this->ticket->client_id, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'alex@example.test', 'is_active' => true]);
        $person->forceFill(['portal_enabled' => true, 'person_type' => \App\Enums\PersonType::User])->save();
        $this->ticket->forceFill(['contact_id' => $person->id])->save();
        $this->link($this->vendor(), $this->tech);

        $this->actingAs($person, 'portal')->get(route('portal.tickets.show', $this->ticket))->assertOk()
            ->assertSee($this->ticket->subject)->assertDontSee('Example Backup Co.');
    }
}
