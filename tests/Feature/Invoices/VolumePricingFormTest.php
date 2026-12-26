<?php

namespace Tests\Feature\Invoices;

use App\Enums\PricingMode;
use App\Models\Client;
use App\Models\Contract;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * peem3qD2 PR1, risk R1: the profile form deletes and recreates every line on
 * save, so pricing_mode must round-trip through the form or the next
 * unrelated edit silently turns a volume line back into graduated (T-A7).
 * Also: the validation (graduated|volume, absent = graduated, volume without
 * tiers refused, never flattened) and the selector and badge on both screens.
 */
class VolumePricingFormTest extends TestCase
{
    use RefreshDatabase;

    private const USERS_GOLD = [
        ['up_to' => 1, 'unit_price' => 144.00],
        ['up_to' => 4, 'unit_price' => 96.00],
        ['up_to' => 9, 'unit_price' => 80.00],
        ['up_to' => null, 'unit_price' => 64.00],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
    }

    private function contract(): Contract
    {
        return Contract::create([
            'client_id' => Client::factory()->create()->id,
            'name' => 'Managed Services', 'type' => 'managed', 'status' => 'active',
            'billing_source' => 'psa', 'billing_period' => 'monthly', 'billing_day' => 1,
            'payment_terms_days' => 30, 'start_date' => '2026-01-01',
        ]);
    }

    private function profileWithLine(array $line): RecurringInvoiceProfile
    {
        $profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract()->id, 'name' => 'Users Gold profile', 'is_active' => true,
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 30,
            'next_run_date' => '2026-08-01',
        ]);
        RecurringInvoiceProfileLine::create($line + [
            'profile_id' => $profile->id, 'description' => 'Users Gold', 'unit_price' => 144.00,
            'pricing_tiers' => self::USERS_GOLD, 'quantity_type' => 'fixed', 'fixed_quantity' => 4,
            'is_taxable' => true, 'sort_order' => 0,
        ]);

        return $profile;
    }

    /**
     * What a browser would submit for #profileForm as rendered: every named
     * input (checkboxes only when checked), every select's selected option,
     * every textarea. Nothing is added by hand, so a field the page does not
     * carry is not carried.
     *
     * @return array<string, mixed>
     */
    private function submittedForm(string $html): array
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);
        $form = $xpath->query('//form[@id="profileForm"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form, 'profile form not rendered');

        $pairs = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            /** @var DOMElement $field */
            if ($field->hasAttribute('disabled')) {
                continue;
            }
            $name = $field->getAttribute('name');
            if ($field->tagName === 'input') {
                $type = strtolower($field->getAttribute('type') ?: 'text');
                if (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked')) {
                    continue;
                }
                $pairs[] = [$name, $field->getAttribute('value')];
            } elseif ($field->tagName === 'select') {
                $value = null;
                foreach ($xpath->query('.//option', $field) as $option) {
                    /** @var DOMElement $option */
                    if ($value === null || $option->hasAttribute('selected')) {
                        $value = $option->getAttribute('value');
                        if ($option->hasAttribute('selected')) {
                            break;
                        }
                    }
                }
                $pairs[] = [$name, $value ?? ''];
            } else {
                $pairs[] = [$name, $field->textContent];
            }
        }

        $query = implode('&', array_map(fn ($p) => rawurlencode($p[0]).'='.rawurlencode((string) $p[1]), $pairs));
        parse_str($query, $data);

        return $data;
    }

    // ── T-A7: a web save round-trip keeps volume ──

    public function test_saving_the_show_form_unchanged_keeps_a_volume_line_volume(): void
    {
        $profile = $this->profileWithLine(['pricing_mode' => 'volume']);

        $html = $this->get(route('profiles.show', $profile))->assertOk()->getContent();
        $data = $this->submittedForm($html);
        $this->assertSame('volume', $data['lines'][0]['pricing_mode'] ?? null, 'the form must carry the mode');

        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors()->assertRedirect();

        $line = $profile->fresh()->lines()->sole();
        $this->assertSame(PricingMode::Volume, $line->pricingMode());
        $this->assertSame(self::USERS_GOLD, $line->pricingTiers());

        // And it still bills volume: 4 x 96 = 384, not graduated 432.
        $preview = app(\App\Services\BillingService::class)->previewInvoice($profile->fresh());
        $this->assertSame(384.00, round((float) $preview['subtotal'], 2));
    }

    public function test_saving_the_show_form_unchanged_keeps_a_graduated_line_graduated(): void
    {
        $profile = $this->profileWithLine([]);

        $data = $this->submittedForm($this->get(route('profiles.show', $profile))->getContent());
        $this->assertSame('graduated', $data['lines'][0]['pricing_mode'] ?? null);
        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors();

        $this->assertSame(PricingMode::Graduated, $profile->fresh()->lines()->sole()->pricingMode());
        $preview = app(\App\Services\BillingService::class)->previewInvoice($profile->fresh());
        $this->assertSame(432.00, round((float) $preview['subtotal'], 2));
    }

    // ── MF1: turning tiers off on a volume line saves graduated ──

    /**
     * After "Tiered pricing" is unticked the page posts no tiers and either no
     * pricing_mode (the select is disabled) or 'graduated'. Both must save, and
     * the line that was volume comes back graduated and flat.
     */
    public function test_update_turning_tiers_off_on_a_volume_line_saves_graduated(): void
    {
        foreach (['absent' => [], 'graduated' => ['pricing_mode' => 'graduated']] as $case => $mode) {
            $profile = $this->profileWithLine(['pricing_mode' => 'volume']);

            $this->patch(route('profiles.update', $profile), ['opened_next_run_date' => '2026-08-01'] + $this->payload($mode))
                ->assertSessionHasNoErrors()->assertRedirect();

            $line = $profile->fresh()->lines()->sole();
            $this->assertFalse($line->isTiered(), "{$case}: tiers must be gone");
            $this->assertSame(PricingMode::Graduated, $line->pricingMode(), "{$case}: mode must be graduated");
        }
    }

    /**
     * The same flow through the rendered page: an untiered line whose stored
     * mode is volume must not post that volume back (its hidden select is
     * disabled), so saving the page unchanged is not refused.
     */
    public function test_saving_the_show_form_unchanged_on_an_untiered_volume_line_saves_graduated(): void
    {
        $profile = $this->profileWithLine(['pricing_mode' => 'volume', 'pricing_tiers' => null]);

        $data = $this->submittedForm($this->get(route('profiles.show', $profile))->assertOk()->getContent());
        $this->assertNotSame('volume', $data['lines'][0]['pricing_mode'] ?? null, 'a hidden select must not post volume');

        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(PricingMode::Graduated, $profile->fresh()->lines()->sole()->pricingMode());
    }

    /**
     * The browser half of MF1 is JavaScript, so pin it by source text: the
     * select starts disabled wherever it starts hidden, and unticking resets it
     * to graduated and disables it (ticking re-enables it).
     */
    public function test_both_screens_disable_the_mode_select_while_untiered(): void
    {
        $contract = $this->contract();
        $profile = $this->profileWithLine(['pricing_tiers' => null]);

        foreach ([route('profiles.create', $contract), route('profiles.show', $profile)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach (["modeSelect.value = 'graduated';", 'modeSelect.disabled = true;', 'modeSelect.disabled = false;'] as $needle) {
                $this->assertStringContainsString($needle, $html, "{$needle} missing on {$url}");
            }
            // pricingModeSelectHtml() (lines added client-side) starts disabled.
            $this->assertMatchesRegularExpression('/name="lines\[\$\{lineIdx\}\]\[pricing_mode\]"[^>]*\bdisabled\b/s', $html, "client-side select not disabled on {$url}");
            // The server-rendered first line is untiered on both pages: its select is disabled.
            $this->assertMatchesRegularExpression('/name="lines\[0\]\[pricing_mode\]"[^>]*\bdisabled\b/s', $html, "line 0 select not disabled on {$url}");
        }

        // A tiered line's select is live.
        $tiered = $this->profileWithLine([]);
        $html = $this->get(route('profiles.show', $tiered))->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="lines\[0\]\[pricing_mode\]"[^>]*\bdisabled\b/s', $html);
    }

    // ── store/update carry and validate the mode ──

    private function payload(array $line): array
    {
        return [
            'name' => 'Users Gold profile', 'billing_period' => 'monthly', 'billing_day' => 1,
            'payment_terms_days' => 30, 'next_run_date' => '2026-09-01',
            'lines' => [$line + [
                'description' => 'Users Gold', 'unit_price' => 144, 'quantity_type' => 'fixed',
                'fixed_quantity' => 4, 'is_taxable' => 1,
            ]],
        ];
    }

    public function test_store_persists_volume(): void
    {
        $contract = $this->contract();
        $this->post(route('profiles.store', $contract), $this->payload(['pricing_tiers' => self::USERS_GOLD, 'pricing_mode' => 'volume']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $line = RecurringInvoiceProfileLine::sole();
        $this->assertSame('volume', \DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->value('pricing_mode'));
    }

    public function test_an_absent_mode_stores_graduated(): void
    {
        $contract = $this->contract();
        $this->post(route('profiles.store', $contract), $this->payload(['pricing_tiers' => self::USERS_GOLD]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('graduated', \DB::table('recurring_invoice_profile_lines')->value('pricing_mode'));
    }

    public function test_an_untiered_line_stores_graduated(): void
    {
        $contract = $this->contract();
        $this->post(route('profiles.store', $contract), $this->payload(['pricing_mode' => 'graduated']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('graduated', \DB::table('recurring_invoice_profile_lines')->value('pricing_mode'));
    }

    public function test_volume_without_tiers_is_refused_on_store_and_update_never_flattened(): void
    {
        $contract = $this->contract();
        foreach ([[], [['up_to' => 3, 'unit_price' => '']], null] as $tiers) {
            $line = ['pricing_mode' => 'volume'];
            if ($tiers !== null) {
                $line['pricing_tiers'] = $tiers;
            }
            $this->post(route('profiles.store', $contract), $this->payload($line))
                ->assertSessionHasErrors('lines.0.pricing_mode');
        }
        $this->assertSame(0, RecurringInvoiceProfile::count());

        $profile = $this->profileWithLine(['pricing_mode' => 'volume']);
        $before = $profile->lines()->sole()->id;
        $this->patch(route('profiles.update', $profile), ['opened_next_run_date' => '2026-08-01'] + $this->payload(['pricing_mode' => 'volume']))
            ->assertSessionHasErrors('lines.0.pricing_mode');
        // Refused before the delete-and-recreate: the line is untouched.
        $this->assertSame($before, $profile->fresh()->lines()->sole()->id);
        $this->assertSame(PricingMode::Volume, $profile->fresh()->lines()->sole()->pricingMode());
    }

    public function test_an_unknown_mode_is_refused(): void
    {
        $this->post(route('profiles.store', $this->contract()), $this->payload(['pricing_tiers' => self::USERS_GOLD, 'pricing_mode' => 'tiered']))
            ->assertSessionHasErrors('lines.0.pricing_mode');
        $this->assertSame(0, RecurringInvoiceProfile::count());
    }

    // ── the selector and the badge ──

    public function test_show_page_badge_names_the_mode(): void
    {
        $volume = $this->profileWithLine(['pricing_mode' => 'volume']);
        $this->get(route('profiles.show', $volume))->assertOk()
            ->assertSee('Volume &middot; 4 tiers', false)
            ->assertDontSee('Graduated &middot;', false)
            ->assertSee('<option value="volume" selected>', false);

        $graduated = $this->profileWithLine([]);
        $this->get(route('profiles.show', $graduated))->assertOk()
            ->assertSee('Graduated &middot; 4 bands', false)
            ->assertDontSee('Volume &middot;', false);
    }

    /**
     * Each option of the mode select posts the value its label names, in the
     * Blade-built select on both screens and in the select the "+ Add line"
     * script builds. A swap would save volume for a line marked Graduated.
     */
    public function test_each_mode_option_posts_the_value_its_label_names(): void
    {
        $contract = $this->contract();
        $profile = $this->profileWithLine([]);
        $expected = ['graduated' => 'Graduated (each band at its own rate)', 'volume' => "Volume (all units at one tier's rate)"];

        foreach ([route('profiles.create', $contract), route('profiles.show', $profile)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            // The Blade-built select for line 0.
            $dom = new DOMDocument;
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
            libxml_clear_errors();
            $options = (new DOMXPath($dom))->query('//select[@name="lines[0][pricing_mode]"]/option');
            $seen = [];
            foreach ($options as $option) {
                /** @var DOMElement $option */
                $seen[$option->getAttribute('value')] = trim($option->textContent);
            }
            $this->assertSame($expected, $seen, "Blade select options on {$url}");

            // The select built by pricingModeSelectHtml() for added lines.
            $start = strpos($html, 'function pricingModeSelectHtml');
            $this->assertNotFalse($start, "pricingModeSelectHtml missing on {$url}");
            $end = strpos($html, 'function ', $start + 10);
            $body = substr($html, $start, $end === false ? null : $end - $start);
            preg_match_all('/<option value="([^"]*)"[^>]*>([^<]*)<\/option>/', $body, $m, PREG_SET_ORDER);
            $js = [];
            foreach ($m as $match) {
                $js[$match[1]] = trim(html_entity_decode($match[2], ENT_QUOTES));
            }
            $this->assertSame($expected, $js, "script-built select options on {$url}");
        }
    }

    public function test_both_screens_ship_the_mode_selector_behaviour(): void
    {
        $contract = $this->contract();
        $profile = $this->profileWithLine([]);

        foreach ([route('profiles.create', $contract), route('profiles.show', $profile)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach (['pricing-mode-select', 'function pricingModeSelectHtml', 'function onPricingModeChanged', '[pricing_mode]', 'tier-help-volume'] as $needle) {
                $this->assertStringContainsString($needle, $html, "{$needle} missing on {$url}");
            }
        }
    }
}
