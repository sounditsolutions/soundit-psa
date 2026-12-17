<?php

namespace Tests\Feature\Invoices;

use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\LicenseTypeSetFixtures;
use Tests\TestCase;

/**
 * peem3qD2 PR3, risk R1 for sets (card bar 2): the profile form deletes and
 * recreates every line on save, so each licence-type set must round-trip
 * through the rendered form, or the next unrelated edit silently drops a set
 * to its first member (or to nothing). For count, usage and base: render the
 * show page, submit exactly what a browser would, and the set of two survives
 * with the same bill.
 */
class LicenseTypeSetFormTest extends TestCase
{
    use LicenseTypeSetFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
    }

    /**
     * What a browser submits for #profileForm as rendered: every enabled named
     * field, checkboxes only when checked, each select's selected option. Repeated
     * names (lines[0][license_type_ids][]) are kept, in document order.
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

        parse_str(implode('&', array_map(fn ($p) => rawurlencode($p[0]).'='.rawurlencode((string) $p[1]), $pairs)), $data);

        return $data;
    }

    /** @return array{0: RecurringInvoiceProfile, 1: array<string, int>} */
    private function profileWithSets(): array
    {
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');
        $u1 = $this->setType('Usage One');
        $u2 = $this->setType('Usage Two');
        $b1 = $this->setType('Base One');
        $b2 = $this->setType('Base Two');
        $this->seats($client, $a, 8);
        $this->seats($client, $b, 5);
        $this->seats($client, $u1, 300);
        $this->seats($client, $u2, 100);
        $this->seats($client, $b1, 2);
        $this->seats($client, $b2, 1);

        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'per_license_type', 'description' => 'Users Gold'], ['count' => [$b->id, $a->id]], 0);
        $this->setLine($profile, ['quantity_type' => 'overage', 'description' => 'Storage overage', 'included_per_base_unit' => 50, 'overage_divisor' => 10],
            ['usage' => [$u1->id, $u2->id], 'base' => [$b1->id, $b2->id]], 1);

        return [$profile, ['a' => $a->id, 'b' => $b->id, 'u1' => $u1->id, 'u2' => $u2->id, 'b1' => $b1->id, 'b2' => $b2->id]];
    }

    public function test_saving_the_show_form_unchanged_keeps_every_set_of_two_and_the_bill(): void
    {
        [$profile, $ids] = $this->profileWithSets();
        $billBefore = $this->previewRows($profile);
        // 13 seats; overage (400 - 3 x 50) / 10 = 25
        $this->assertSame([13, 25], array_column($billBefore, 'quantity'));

        $html = $this->get(route('profiles.show', $profile))->assertOk()->getContent();
        $data = $this->submittedForm($html);
        $this->assertSame([(string) $ids['b'], (string) $ids['a']], $data['lines'][0]['license_type_ids'] ?? null, 'the form carries the count set, in order');
        $this->assertSame([(string) $ids['u1'], (string) $ids['u2']], $data['lines'][1]['usage_license_type_ids'] ?? null, 'the form carries the usage set');
        $this->assertSame([(string) $ids['b1'], (string) $ids['b2']], $data['lines'][1]['base_license_type_ids'] ?? null, 'the form carries the base set');

        $oldIds = $profile->lines()->pluck('id')->all();
        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors()->assertRedirect();

        $lines = $profile->fresh()->lines()->with('licenseTypeSetRows')->get();
        $this->assertEmpty(array_intersect($oldIds, $lines->pluck('id')->all()), 'the save recreated the lines (delete and recreate)');
        $this->assertSame([$ids['b'], $ids['a']], $lines[0]->licenseTypeSet('count'));
        $this->assertSame([$ids['u1'], $ids['u2']], $lines[1]->licenseTypeSet('usage'));
        $this->assertSame([$ids['b1'], $ids['b2']], $lines[1]->licenseTypeSet('base'));
        // Legacy columns = first member.
        $this->assertSame($ids['b'], $lines[0]->license_type_id);
        $this->assertSame($ids['u1'], $lines[1]->usage_license_type_id);
        $this->assertSame($ids['b1'], $lines[1]->base_license_type_id);

        $this->assertSame($billBefore, $this->previewRows($profile), 'the same bill, audit text included');
        $this->assertSame(0, DB::table('recurring_invoice_profile_line_license_types')->whereNotIn('profile_line_id', $lines->pluck('id'))->count(), 'no orphan set rows');
    }

    public function test_a_line_on_the_legacy_fallback_saves_as_a_set_of_one(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $this->seats($client, $a, 8);
        $profile = $this->setProfile($this->setContract($client));
        $this->setLine($profile, ['quantity_type' => 'per_license_type', 'license_type_id' => $a->id]);
        $this->assertSame(0, DB::table('recurring_invoice_profile_line_license_types')->count());

        $data = $this->submittedForm($this->get(route('profiles.show', $profile))->getContent());
        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors();

        $line = $profile->fresh()->lines()->sole();
        $this->assertSame([$a->id], $line->licenseTypeSet('count'));
        $this->assertSame(1, DB::table('recurring_invoice_profile_line_license_types')->count());
        $this->assertSame(8, $this->previewRows($profile)[0]['quantity']);
    }

    private function storePayload(array $line): array
    {
        return [
            'name' => 'Monthly', 'is_active' => 1, 'billing_period' => 'monthly', 'billing_day' => 1,
            'payment_terms_days' => 30, 'next_run_date' => '2027-01-01',
            'lines' => [array_merge(['description' => 'Users Gold', 'unit_price' => 10, 'quantity_type' => 'per_license_type', 'is_taxable' => 1], $line)],
        ];
    }

    public function test_store_writes_the_set_rows_and_the_first_member_to_the_legacy_column(): void
    {
        $contract = $this->setContract($this->setClient());
        $a = $this->setType('Seat A');
        $b = $this->setType('Seat B');

        $this->post(route('profiles.store', $contract), $this->storePayload(['license_type_ids' => [(string) $b->id, (string) $a->id, '']]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $line = RecurringInvoiceProfileLine::query()->sole();
        $this->assertSame([$b->id, $a->id], $line->licenseTypeSet('count'));
        $this->assertSame($b->id, $line->license_type_id);
    }

    public function test_store_still_accepts_the_legacy_scalar_as_a_set_of_one(): void
    {
        $contract = $this->setContract($this->setClient());
        $a = $this->setType('Seat A');

        $this->post(route('profiles.store', $contract), $this->storePayload(['license_type_id' => $a->id]))->assertSessionHasNoErrors();

        $this->assertSame([$a->id], RecurringInvoiceProfileLine::query()->sole()->licenseTypeSet('count'));
    }

    public function test_a_repeated_or_unknown_type_is_refused_and_nothing_is_written(): void
    {
        $contract = $this->setContract($this->setClient());
        $a = $this->setType('Seat A');

        $this->post(route('profiles.store', $contract), $this->storePayload(['license_type_ids' => [$a->id, $a->id]]))
            ->assertSessionHasErrors('lines.0.license_type_ids.0');
        $this->post(route('profiles.store', $contract), $this->storePayload(['license_type_ids' => [$a->id, 999999]]))
            ->assertSessionHasErrors('lines.0.license_type_ids.1');

        $this->assertSame(0, RecurringInvoiceProfileLine::count());
    }

    public function test_an_overage_line_needs_a_usage_type_as_a_set_or_a_scalar(): void
    {
        $contract = $this->setContract($this->setClient());
        $u = $this->setType('Usage One');
        $overage = ['quantity_type' => 'overage', 'included_per_base_unit' => 10];

        $this->post(route('profiles.store', $contract), $this->storePayload($overage + ['usage_license_type_ids' => ['']]))
            ->assertSessionHasErrors('lines.0.usage_license_type_id');
        $this->assertSame(0, RecurringInvoiceProfileLine::count());

        $this->post(route('profiles.store', $contract), $this->storePayload($overage + ['usage_license_type_ids' => [(string) $u->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$u->id], RecurringInvoiceProfileLine::query()->sole()->licenseTypeSet('usage'));
    }

    public function test_both_screens_ship_the_add_type_control_for_every_set(): void
    {
        [$profile] = $this->profileWithSets();
        $create = $this->get(route('profiles.create', $profile->contract))->assertOk()->getContent();
        $show = $this->get(route('profiles.show', $profile))->assertOk()->getContent();

        foreach (['profiles.create' => $create, 'profiles.show' => $show] as $screen => $html) {
            foreach (['function addLicenseTypeToSet', 'function removeLicenseTypeFromSet', 'function licenseTypeSetHtml',
                "licenseTypeSetHtml(i, 'license_type_ids'", "licenseTypeSetHtml(i, 'usage_license_type_ids'", "licenseTypeSetHtml(i, 'base_license_type_ids'",
                '[license_type_ids][]', '[usage_license_type_ids][]', '[base_license_type_ids][]'] as $needle) {
                $this->assertStringContainsString($needle, $html, "{$screen} must carry {$needle}");
            }
            $this->assertStringNotContainsString('[license_type_id]"', $html, "{$screen} must not post the scalar any more");
        }
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$show);
        libxml_clear_errors();
        $sets = (new DOMXPath($dom))->query('//form[@id="profileForm"]//div[contains(@class,"license-type-set") and not(contains(@class,"member"))]');
        $this->assertSame(6, $sets->length, 'show renders the three sets on each of its two lines');
        foreach ($sets as $set) {
            /** @var DOMElement $set */
            $this->assertSame(1, (new DOMXPath($dom))->query('.//button[contains(@class,"add-license-type-btn")]', $set)->length, 'each set has its Add type control');
        }
    }

    public function test_two_lines_sharing_a_type_save_unchanged_on_update(): void
    {
        $client = $this->setClient();
        $a = $this->setType('Seat A');
        $u = $this->setType('Usage One');
        $base = $this->setType('Base One');
        $this->seats($client, $a, 8);
        $this->seats($client, $u, 300);
        $this->seats($client, $base, 2);
        $profile = $this->setProfile($this->setContract($client));
        // Count set shared by a Per License Type and a Per Reseller License
        // Type line; usage and base sets shared by two Overage lines.
        $this->setLine($profile, ['quantity_type' => 'per_license_type', 'description' => 'Users Gold'], ['count' => [$a->id]], 0);
        $this->setLine($profile, ['quantity_type' => 'per_reseller_license_type', 'description' => 'Users Resold'], ['count' => [$a->id]], 1);
        $this->setLine($profile, ['quantity_type' => 'overage', 'description' => 'Storage one', 'included_per_base_unit' => 50, 'overage_divisor' => 10], ['usage' => [$u->id], 'base' => [$base->id]], 2);
        $this->setLine($profile, ['quantity_type' => 'overage', 'description' => 'Storage two', 'included_per_base_unit' => 100, 'overage_divisor' => 1], ['usage' => [$u->id], 'base' => [$base->id]], 3);
        $billBefore = $this->previewRows($profile);
        $setsBefore = $profile->lines()->orderBy('sort_order')->get()->map->licenseTypeSets()->all();

        $data = $this->submittedForm($this->get(route('profiles.show', $profile))->assertOk()->getContent());
        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($setsBefore, $profile->fresh()->lines()->orderBy('sort_order')->get()->map->licenseTypeSets()->all(), 'every set unchanged');
        $this->assertSame($billBefore, $this->previewRows($profile), 'the same bill');
    }

    public function test_two_lines_sharing_a_type_store(): void
    {
        $contract = $this->setContract($this->setClient());
        $a = $this->setType('Seat A');
        $u = $this->setType('Usage One');
        $payload = $this->storePayload(['license_type_ids' => [(string) $a->id]]);
        $payload['lines'][] = ['description' => 'Users Resold', 'unit_price' => 10, 'quantity_type' => 'per_reseller_license_type', 'is_taxable' => 1, 'license_type_ids' => [(string) $a->id]];
        foreach ([0, 1] as $n) {
            $payload['lines'][] = ['description' => "Storage {$n}", 'unit_price' => 1, 'quantity_type' => 'overage', 'is_taxable' => 1, 'included_per_base_unit' => 10,
                'usage_license_type_ids' => [(string) $u->id], 'base_license_type_ids' => [(string) $a->id]];
        }

        $this->post(route('profiles.store', $contract), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $lines = RecurringInvoiceProfileLine::query()->orderBy('sort_order')->get();
        $this->assertCount(4, $lines);
        $this->assertSame([$a->id], $lines[0]->licenseTypeSet('count'));
        $this->assertSame([$a->id], $lines[1]->licenseTypeSet('count'));
        $this->assertSame([$u->id], $lines[2]->licenseTypeSet('usage'));
        $this->assertSame([$u->id], $lines[3]->licenseTypeSet('usage'));
        $this->assertSame([$a->id], $lines[3]->licenseTypeSet('base'));
    }

    public function test_a_repeat_inside_one_set_is_still_refused_on_update_and_nothing_is_written(): void
    {
        [$profile, $ids] = $this->profileWithSets();
        $data = $this->submittedForm($this->get(route('profiles.show', $profile))->getContent());
        $data['lines'][1]['usage_license_type_ids'] = [(string) $ids['u1'], (string) $ids['u2'], (string) $ids['u1']];
        $linesBefore = DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->toArray();
        $setRowsBefore = DB::table('recurring_invoice_profile_line_license_types')->orderBy('id')->get()->toArray();

        $this->patch(route('profiles.update', $profile), $data)->assertSessionHasErrors('lines.1.usage_license_type_ids.0');

        $this->assertEquals($linesBefore, DB::table('recurring_invoice_profile_lines')->orderBy('id')->get()->toArray());
        $this->assertEquals($setRowsBefore, DB::table('recurring_invoice_profile_line_license_types')->orderBy('id')->get()->toArray());
    }
}
