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
            ->assertSee('If blank, signing emails and pages use the app name. Everywhere else (the client portal, its emails and other notices) the name is left blank.')
            ->assertDontSee('Defaults to the app name if blank.');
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
