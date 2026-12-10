<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #7762: General Settings > Branding edits portal_company_name / portal_logo_url (no data
 * move); the Client Portal tab links to it and its save no longer touches those keys.
 */
class GeneralBrandingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #7776: an explicit fake with no stubs, so any outbound request still throws.
        Http::fake([]);
        Http::preventStrayRequests();
    }

    private function branding(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('settings.general.update'), ['section' => 'branding'] + $fields);
    }

    public function test_branding_save_round_trips_both_keys_and_renders_them(): void
    {
        $this->actingAs(User::factory()->create());
        $this->branding(['portal_company_name' => 'Northwind MSP', 'portal_logo_url' => 'https://example.test/logo.png'])
            ->assertRedirect(route('settings.general'))->assertSessionHasNoErrors();
        $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'));
        $this->assertSame('https://example.test/logo.png', Setting::getValue('portal_logo_url'));
        $this->get(route('settings.general'))->assertOk()->assertSee('Branding')
            ->assertSee('value="Northwind MSP"', false)->assertSee('value="https://example.test/logo.png"', false);
    }

    /** #7782: a stored, non-default timezone survives a branding save. */
    public function test_branding_save_does_not_touch_a_stored_timezone(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('app_timezone', 'America/Chicago');
        $this->branding(['portal_company_name' => 'Northwind MSP', 'portal_logo_url' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'), 'positive control: the save ran');
        $this->assertSame('America/Chicago', Setting::getValue('app_timezone'));
    }

    /** #7779: the name reaches the signing mail subject, so line breaks and control characters are refused. */
    public function test_company_name_with_line_breaks_or_control_characters_is_refused(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $names = [
            'CR LF' => "Northwind\r\nBcc: alex@example.test", 'LF' => "Northwind\nMSP", 'CR' => "Northwind\rMSP",
            'tab' => "Northwind\tMSP", 'NUL' => "Northwind\x00MSP", 'ESC' => "Northwind\x1bMSP", 'DEL' => "Northwind\x7fMSP",
            'C1 NEL' => "Northwind\u{0085}MSP", 'line separator' => "Northwind\u{2028}MSP", 'paragraph separator' => "Northwind\u{2029}MSP",
        ];
        foreach ($names as $case => $name) {
            $this->branding(['portal_company_name' => $name, 'portal_logo_url' => ''])
                ->assertSessionHasErrors(['portal_company_name' => 'The company name cannot contain line breaks, tabs or other control characters.']);
            $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'), $case.': nothing stored');
        }
        $this->branding(['portal_company_name' => 'Northwind & Sons — MSP, Inc.', 'portal_logo_url' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Northwind & Sons — MSP, Inc.', Setting::getValue('portal_company_name'), 'ordinary punctuation and a dash still save');
    }

    /** #7780: the logo is a client-facing link, so only http and https are accepted. */
    public function test_logo_url_accepts_only_http_and_https(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('portal_logo_url', 'https://example.test/logo.png');
        foreach (['ftp://example.test/logo.png', 'file:///tmp/logo.png', 'javascript://example.test/%0Aalert(1)', 'data://text/plain;base64,SGVsbG8=', 'mailto:alex@example.test', 'gopher://example.test/logo'] as $url) {
            $this->branding(['portal_company_name' => 'Northwind MSP', 'portal_logo_url' => $url])
                ->assertSessionHasErrors(['portal_logo_url' => 'The logo URL must be a full web address starting with http:// or https://.']);
            $this->assertSame('https://example.test/logo.png', Setting::getValue('portal_logo_url'), $url.': nothing stored');
        }
        foreach (['http://example.test/logo.png', 'https://example.test/logo.png?v=2'] as $url) {
            $this->branding(['portal_company_name' => 'Northwind MSP', 'portal_logo_url' => $url])->assertSessionHasNoErrors();
            $this->assertSame($url, Setting::getValue('portal_logo_url'));
        }
    }

    /** #7778 and #7785: the staff hint and blurb say where the name is used and where the blank fallback applies. */
    public function test_branding_hint_and_blurb_state_where_the_name_is_used(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('settings.general'))->assertOk()
            ->assertSee('Your company name appears across the client portal and its emails, on signing pages, and in the subject line of signing emails. Your logo is used for portal branding.')
            ->assertSee('If blank, signing emails and pages use the app name. The client portal, its emails and other notices use the app name only until a blank name is first saved, on this form or on the old Client Portal tab. After that they show no name.')
            ->assertDontSee('Defaults to the app name if blank.');
    }

    /**
     * r1 context:2 / r2 contract:1: the hint's states, read from what the portal actually shows.
     * With no settings row the portal page and access email use the app name; after a Branding
     * save with the name blank they show no name. The third state, a blank row written by the
     * old Client Portal save, is test_portal_name_with_a_blank_row_and_no_branding_save.
     */
    public function test_portal_name_before_a_first_save_and_after_a_blank_save(): void
    {
        config(['app.name' => 'Synthetic App Name']);
        Setting::setValue('portal_enabled', '1');
        $this->assertNull(Setting::where('key', 'portal_company_name')->first(), 'no settings row before a first save');

        [$subjects, $person] = $this->captureAccessMail();
        $this->get(route('portal.login'))->assertOk()->assertSee('Synthetic App Name Portal');
        $this->post('/portal/request-access', ['email' => $person->email])->assertRedirect();
        $this->assertSame(['Verify your Synthetic App Name Portal access'], $subjects->all(), 'no row: the access email uses the app name');

        $this->actingAs(User::factory()->create());
        $this->get(route('settings.general'))->assertOk()->assertSee('id="portal_company_name"', false)
            ->assertSee('The client portal, its emails and other notices use the app name only until a blank name is first saved, on this form or on the old Client Portal tab. After that they show no name.');
        $this->branding(['portal_company_name' => '', 'portal_logo_url' => ''])->assertSessionHasNoErrors();
        $this->assertSame('', Setting::getValue('portal_company_name'), 'a blank save stores an empty name');
        auth()->logout();

        $subjects->splice(0);
        $page = $this->get(route('portal.login'))->assertOk();
        $page->assertDontSee('Synthetic App Name')->assertSee('<h5 class="text-muted"> Portal</h5>', false);
        $this->post('/portal/request-access', ['email' => $person->email])->assertRedirect();
        $this->assertSame(['Verify your  Portal access'], $subjects->all(), 'after a blank save: no name in the subject');
    }

    /**
     * r2 contract:1: before #7762 the Client Portal tab saved portal_company_name as '' when the
     * name was blank, so a blank row can exist without this form ever being saved. The row is
     * written directly here, not through updateBranding, and the portal shows no name.
     */
    public function test_portal_name_with_a_blank_row_and_no_branding_save(): void
    {
        config(['app.name' => 'Synthetic App Name']);
        Setting::setValue('portal_enabled', '1');
        Setting::setValue('portal_company_name', '');
        $this->assertSame('', Setting::where('key', 'portal_company_name')->value('value'), 'a blank row exists before any Branding save');

        $this->actingAs(User::factory()->create());
        $this->get(route('settings.general'))->assertOk()
            ->assertSee('The client portal, its emails and other notices use the app name only until a blank name is first saved, on this form or on the old Client Portal tab. After that they show no name.');
        auth()->logout();

        [$subjects, $person] = $this->captureAccessMail();
        $page = $this->get(route('portal.login'))->assertOk();
        $page->assertDontSee('Synthetic App Name')->assertSee('<h5 class="text-muted"> Portal</h5>', false);
        $this->post('/portal/request-access', ['email' => $person->email])->assertRedirect();
        $this->assertSame(['Verify your  Portal access'], $subjects->all(), 'blank row, no Branding save: no name in the subject');
    }

    /** @return array{0: \Illuminate\Support\Collection<int, string>, 1: \App\Models\Person} */
    private function captureAccessMail(): array
    {
        $subjects = collect();
        $this->mock(\App\Services\EmailService::class, function (\Mockery\MockInterface $m) use ($subjects): void {
            $m->shouldReceive('sendNew')->andReturnUsing(function (string $to, string $subject) use ($subjects) {
                $subjects->push($subject);

                return new \App\Models\Email;
            });
        });
        $person = \App\Models\Person::create([
            'client_id' => \App\Models\Client::factory()->create()->id,
            'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Synthetic',
            'last_name' => 'Contact',
            'email' => 'recipient@example.test',
            'is_active' => true,
            'portal_enabled' => false,
        ]);

        return [$subjects, $person];
    }

    /**
     * r1 diff:4 / context:1 / contract:3: not_regex passes when preg_match fails on invalid
     * UTF-8, so a name that is not valid UTF-8 is refused before it, with or without CR LF.
     */
    public function test_company_name_that_is_not_valid_utf8_is_refused_and_nothing_is_stored(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('portal_company_name', 'Northwind MSP');
        foreach (['invalid byte' => "Northwind\xffMSP", 'invalid byte with CR LF' => "\xff\r\nBcc: alex@example.test"] as $case => $name) {
            $this->branding(['portal_company_name' => $name, 'portal_logo_url' => ''])
                ->assertSessionHasErrors(['portal_company_name' => 'The company name contains characters that cannot be read. Type it again as plain text.']);
            $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'), $case.': nothing stored');
        }
    }

    public function test_branding_validation_refuses_and_keeps_stored_values(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('portal_company_name', 'Northwind MSP');
        Setting::setValue('portal_logo_url', 'https://example.test/logo.png');
        $this->branding(['portal_company_name' => str_repeat('n', 101), 'portal_logo_url' => 'https://example.test/ok.png'])
            ->assertSessionHasErrors('portal_company_name');
        $this->branding(['portal_company_name' => 'Fine', 'portal_logo_url' => 'not a url'])
            ->assertSessionHasErrors('portal_logo_url');
        $this->branding(['portal_company_name' => 'Fine', 'portal_logo_url' => 'https://example.test/'.str_repeat('a', 480)])
            ->assertSessionHasErrors('portal_logo_url');
        $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'));
        $this->assertSame('https://example.test/logo.png', Setting::getValue('portal_logo_url'));
        $this->branding(['portal_company_name' => str_repeat('n', 100), 'portal_logo_url' => ''])->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('n', 100), Setting::getValue('portal_company_name'), 'max:100 boundary is accepted');
    }

    public function test_branding_save_has_general_settings_permission(): void
    {
        $this->branding(['portal_company_name' => 'Northwind MSP'])->assertRedirect(route('login'));
        $this->assertNull(Setting::getValue('portal_company_name'));
    }

    public function test_client_portal_save_leaves_branding_keys_unchanged_and_links_to_branding(): void
    {
        $this->actingAs(User::factory()->create());
        Setting::setValue('portal_company_name', 'Northwind MSP');
        Setting::setValue('portal_logo_url', 'https://example.test/logo.png');
        $this->post(route('settings.integrations.portal.update'), [
            'portal_enabled' => '1', 'portal_shop_enabled' => '0', 'portal_chatbot_enabled' => '0',
            'portal_billing_url' => 'https://billing.example.test/x', 'portal_billing_label' => 'Pay', 'portal_order_url' => '',
        ])->assertRedirect(route('settings.integrations'))->assertSessionHasNoErrors();
        $this->assertSame('1', Setting::getValue('portal_enabled'), 'positive control: the portal save still writes its own fields');
        $this->assertSame('https://billing.example.test/x', Setting::getValue('portal_billing_url'));
        $this->assertSame('Northwind MSP', Setting::getValue('portal_company_name'));
        $this->assertSame('https://example.test/logo.png', Setting::getValue('portal_logo_url'));
        $html = $this->get(route('settings.integrations'))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="portal_company_name"', $html);
        $this->assertStringNotContainsString('name="portal_logo_url"', $html);
        $this->assertStringContainsString(route('settings.general').'#branding', $html);
    }
}
