<?php

namespace Tests\Unit;

use App\Services\Signing\ChangeOrderDiff;
use App\Services\Signing\ChangeOrderRefused;
use App\Services\Signing\TemplateMerge;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The change-order classifier on plain arrays. Synthetic data; no database. */
class ChangeOrderDiffTest extends TestCase
{
    private const BANDS = [['up_to' => 10, 'unit_price' => 12], ['up_to' => null, 'unit_price' => 9]];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
    }

    private function line(int $position, array $with = []): array
    {
        return $with + [
            'id' => 100 + $position, 'contract_id' => 1, 'version' => 1, 'created_at' => 'a', 'updated_at' => 'a',
            'source' => 'backfill', 'source_profile_line_id' => null, 'sku_id' => 50 + $position,
            'description' => 'Example line '.$position, 'quantity_type' => 'fixed', 'fixed_quantity' => '2.00',
            'unit_price' => '45.00', 'pricing_tiers' => null, 'pricing_mode' => 'graduated', 'is_taxable' => false,
            'sort_order' => $position, 'option_group' => null, 'term' => null,
        ];
    }

    private function diff(array $was, array $becomes): array
    {
        $service = new ChangeOrderDiff;
        $diff = $service->compare($was, $becomes);
        $service->assertRebuilds($was, $diff, $becomes);

        return $diff;
    }

    private function assertRefuses(string $code, array $was, array $becomes, ?string $field = null): ChangeOrderRefused
    {
        try {
            $this->diff($was, $becomes);
        } catch (ChangeOrderRefused $refusal) {
            $this->assertSame($code, $refusal->getMessage(), $refusal->reason);
            $this->assertSame($field, $refusal->field);
            $this->assertMatchesRegularExpression('/^[A-Z].* .*\.$/', $refusal->reason);
            $this->assertStringNotContainsString('change_order_', $refusal->reason);

            return $refusal;
        }
        $this->fail('Not refused: '.$code);
    }

    /** @return array<int, array{string, string, string, string}> */
    private function rows(array $diff): array
    {
        return array_map(fn (array $row) => [$row['line'], $row['what'], $row['was'], $row['becomes']], (new ChangeOrderDiff)->table($diff));
    }

    private function assertCounts(int $changed, int $added, int $removed, array $diff): void
    {
        $this->assertSame(['changed' => $changed, 'added' => $added, 'removed' => $removed], $diff['counts']);
    }

    public function test_bookkeeping_is_the_closed_list_of_six_and_is_never_a_change(): void
    {
        $this->assertSame(['id', 'contract_id', 'version', 'created_at', 'updated_at', 'source_profile_line_id'], ChangeOrderDiff::BOOKKEEPING);
        $diff = $this->diff([$this->line(0, ['source_profile_line_id' => 7])], [$this->line(0, [
            'id' => 999, 'contract_id' => 2, 'version' => 2, 'created_at' => 'b', 'updated_at' => 'b',
        ])]);
        $this->assertSame([], $diff['lines']);
        $this->assertTrue($diff['applies_at_signing']);
    }

    #[DataProvider('appliable')]
    public function test_shown_and_appliable_fields(array $was, array $becomes, array $row): void
    {
        $diff = $this->diff([$this->line(0, $was)], [$this->line(0, $becomes)]);
        $this->assertCounts(1, 0, 0, $diff);
        $this->assertSame([$row], $this->rows($diff));
        $this->assertTrue($diff['applies_at_signing']);
        $this->assertSame([], $diff['not_applied']);
        $this->assertSame([true], array_column((new ChangeOrderDiff)->table($diff), 'applies_at_signing'));
    }

    public static function appliable(): array
    {
        $bands = ['pricing_tiers' => self::BANDS];

        return [
            'description' => [[], ['description' => 'Example reworded'], ['Example line 0', 'Description', 'Example line 0', 'Example reworded']],
            'rate' => [[], ['unit_price' => '48.00'], ['Example line 0', 'Rate', '45.00', '48.00']],
            'quantity' => [[], ['fixed_quantity' => '3.00'], ['Example line 0', 'Quantity', '2.00', '3.00']],
            'taxable' => [[], ['is_taxable' => true], ['Example line 0', 'Taxable', 'No', 'Yes']],
            'bands' => [$bands, ['pricing_tiers' => [['up_to' => 10, 'unit_price' => 11], ['up_to' => null, 'unit_price' => 9]]],
                ['Example line 0', 'Rate', 'Up to 10: 12; Up to unlimited: 9', 'Up to 10: 11; Up to unlimited: 9']],
            'mode to volume' => [$bands, $bands + ['pricing_mode' => 'volume'], ['Example line 0', 'Pricing', 'each band at its own rate', 'the whole quantity at one rate']],
            'mode to graduated' => [$bands + ['pricing_mode' => 'volume'], $bands, ['Example line 0', 'Pricing', 'the whole quantity at one rate', 'each band at its own rate']],
        ];
    }

    public function test_changed_basis_alone_is_one_changed_line_that_billing_will_not_apply(): void
    {
        $diff = $this->diff([$this->line(0)], [$this->line(0, ['quantity_type' => 'per_user'])]);
        $this->assertCounts(1, 0, 0, $diff);
        $this->assertSame([
            ['Example line 0', 'Quantity basis', 'Fixed', 'Per User'], ['Example line 0', 'Quantity', '2.00', 'variable'],
        ], $this->rows($diff));
        $this->assertFalse($diff['applies_at_signing']);
        $this->assertSame([['position' => 0, 'change' => 'changed', 'field' => 'quantity_type']], $diff['not_applied']);
        $this->assertSame([false, false], array_column((new ChangeOrderDiff)->table($diff), 'applies_at_signing'));
    }

    public function test_a_change_between_two_counted_types_gets_no_quantity_row(): void
    {
        $diff = $this->diff([$this->line(0, ['quantity_type' => 'per_user'])], [$this->line(0, ['quantity_type' => 'per_server'])]);
        $this->assertSame([['Example line 0', 'Quantity basis', 'Per User', 'Per Server']], $this->rows($diff));
    }

    public function test_a_quantity_that_changes_with_the_basis_is_shown_and_not_applied_either(): void
    {
        $diff = $this->diff([$this->line(0, ['quantity_type' => 'per_user', 'fixed_quantity' => null])], [$this->line(0, ['fixed_quantity' => '3.00'])]);
        $this->assertSame([
            ['Example line 0', 'Quantity basis', 'Per User', 'Fixed'], ['Example line 0', 'Quantity', 'variable', '3.00'],
        ], $this->rows($diff));
        $this->assertSame(['quantity_type', 'fixed_quantity'], array_column($diff['not_applied'], 'field'));
        $this->assertSame([false, false], array_column((new ChangeOrderDiff)->table($diff), 'applies_at_signing'));
    }

    /** Another real change keeps the line in the table; the quantity is only written differently. */
    public function test_a_quantity_written_differently_gets_no_row(): void
    {
        foreach ([[2, '2.00'], ['2.00', 2]] as [$old, $new]) {
            $diff = $this->diff([$this->line(0, ['fixed_quantity' => $old])], [$this->line(0, ['fixed_quantity' => $new, 'unit_price' => '48.00'])]);
            $this->assertSame([['Example line 0', 'Rate', '45.00', '48.00']], $this->rows($diff));
        }
    }

    public function test_a_line_that_gains_bands_under_a_stored_volume_mode_refuses(): void
    {
        $volume = ['pricing_mode' => 'volume'];
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $volume)], [$this->line(0, $volume + ['pricing_tiers' => self::BANDS])], 'pricing_tiers');
        $this->assertSame('A change order cannot change the rate bands on the line "Example line 0": the client would not see how the new bands are charged.', $refusal->reason);
        // A band with no price refuses as itself, so the sentence about new bands is not used.
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $volume)], [$this->line(0, $volume + ['pricing_tiers' => [['up_to' => 10, 'unit_price' => '']]])], 'pricing_tiers');
        $this->assertSame('A change order cannot change the rate bands on the line "Example line 0": a band has no price.', $refusal->reason);
    }

    /** Keys in the order the columns have, with the bands before the mode: the mode is still what the refusal names. */
    public function test_gaining_bands_while_the_stored_mode_changes_names_the_mode(): void
    {
        foreach ([['volume', 'graduated'], ['graduated', 'volume']] as [$old, $new]) {
            $was = array_replace($this->line(0), ['pricing_mode' => $old]);
            $becomes = array_replace($this->line(0), ['pricing_mode' => $new, 'pricing_tiers' => self::BANDS]);
            $refusal = $this->assertRefuses('change_order_field_unsupported', [$was], [$becomes], 'pricing_mode');
            $this->assertSame('A change order cannot change the pricing mode on the line "Example line 0": the line does not have rate bands both before and after.', $refusal->reason);
        }
    }

    #[DataProvider('unshownBandKeys')]
    public function test_a_key_inside_a_band_refuses_even_beside_a_price_change_the_client_would_see(string $field, array $was, array $becomes): void
    {
        $name = ['pricing_tiers' => 'rate bands', 'sku_volume_tiers' => 'product volume rate card'][$field];
        $refusal = $this->assertRefuses('change_order_field_unsupported', $was, $becomes, $field);
        $start = count($becomes) > count($was) ? 'A change order cannot add the line "Example line 1": its '.$name.' cannot be shown, because' : 'A change order cannot change the '.$name.' on the line "Example line 0":';
        $signed = str_contains(json_encode($was[0][$field] ?? null), 'note') ? ' as signed,' : '';
        $this->assertSame($start.$signed.' the "note" value inside a band has no client wording.', $refusal->reason);
    }

    #[DataProvider('unreadableBands')]
    public function test_bands_that_are_not_a_list_of_bands_refuse(string $field, array $readable, mixed $unreadable): void
    {
        $name = ['pricing_tiers' => 'rate bands', 'sku_volume_tiers' => 'product volume rate card'][$field];
        $good = $this->line(0, [$field => $readable]);
        $bad = $this->line(0, [$field => $unreadable]);
        $why = 'the value is not stored as a list of bands.';

        $added = $this->assertRefuses('change_order_field_unsupported', [$this->line(1)], [$bad, $this->line(1)], $field);
        $this->assertSame('A change order cannot add the line "Example line 0": its '.$name.' cannot be shown, because '.$why, $added->reason);
        foreach ([[$good, $bad, ''], [$bad, $good, 'as signed, '], [$this->line(0), $bad, '']] as [$was, $becomes, $side]) {
            $changed = $this->assertRefuses('change_order_field_unsupported', [$was], [$becomes], $field);
            $this->assertSame('A change order cannot change the '.$name.' on the line "Example line 0": '.$side.$why, $changed->reason);
        }
    }

    public static function unreadableBands(): array
    {
        $band = ['up_to' => null, 'unit_price' => 9];
        $card = ['up_to_gb' => null, 'unit_price' => '0.20'];

        return [
            'one band without its list, extra value' => ['pricing_tiers', [$band], ['up_to' => null, 'unit_price' => 8, 'note' => 'x']],
            'one band without its list' => ['pricing_tiers', [$band], ['up_to' => null, 'unit_price' => 8]],
            'text beside a band' => ['pricing_tiers', [$band], [$band, 'x']],
            'null beside a band' => ['pricing_tiers', [$band], [$band, null]],
            'text instead of bands' => ['pricing_tiers', [$band], 'x'],
            'one volume band without its list' => ['sku_volume_tiers', [$card], ['up_to_gb' => null, 'unit_price' => '0.18']],
            'text beside a volume band' => ['sku_volume_tiers', [$card], [$card, 'x']],
            'bands stored under names' => ['pricing_tiers', [$band], ['a' => ['up_to' => 10, 'unit_price' => 12], 'b' => $band]],
            'bands with a gap in their numbers' => ['pricing_tiers', [$band], [0 => ['up_to' => 10, 'unit_price' => 12], 2 => $band]],
            'volume bands stored under names' => ['sku_volume_tiers', [$card], ['a' => $card]],
            'text instead of a volume card' => ['sku_volume_tiers', [$card], 'x'],
        ];
    }

    /** Added, on either side of a change, and unchanged beside a new rate: the Rate cell would print the band in all of them. */
    #[DataProvider('bandsBillingReadsDifferently')]
    public function test_a_band_billing_would_not_charge_as_printed_refuses(string $field, array $tiers, string $why): void
    {
        $name = ['pricing_tiers' => 'rate bands', 'sku_volume_tiers' => 'product volume rate card'][$field];
        $good = [$field => [[$field === 'pricing_tiers' ? 'up_to' : 'up_to_gb' => null, 'unit_price' => '7.00']]];
        $odd = [$field => $tiers];

        $added = $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0), $this->line(1, $odd)], $field);
        $this->assertSame('A change order cannot add the line "Example line 1": its '.$name.' cannot be shown, because '.$why.'.', $added->reason);
        foreach ([[$good, $odd, ''], [$odd, $good, 'as signed, ']] as [$was, $becomes, $side]) {
            $changed = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $was)], [$this->line(0, $becomes)], $field);
            $this->assertSame('A change order cannot change the '.$name.' on the line "Example line 0": '.$side.$why.'.', $changed->reason);
        }
        $beside = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $odd)], [$this->line(0, $odd + ['unit_price' => '48.00'])], 'unit_price');
        $this->assertSame('A change order cannot change the rate on the line "Example line 0": its '.$name.' cannot be shown, because as signed, '.$why.'.', $beside->reason);
    }

    /** An empty limit and none are the same bands, so only the rate changed. The sentence names the side that cannot be shown. */
    public function test_bands_that_are_the_same_but_unshown_on_one_side_say_which_side(): void
    {
        $good = $this->line(0, ['pricing_tiers' => [['up_to' => null, 'unit_price' => 9]]]);
        $odd = $this->line(0, ['pricing_tiers' => [['up_to' => '', 'unit_price' => 9]]]);
        $this->assertSame([], $this->diff([$odd], [$good])['lines']);
        foreach ([[$odd, $good, 'as signed, '], [$good, $odd, '']] as [$was, $becomes, $side]) {
            $refusal = $this->assertRefuses('change_order_field_unsupported', [$was], [array_replace($becomes, ['unit_price' => '48.00'])], 'unit_price');
            $this->assertSame('A change order cannot change the rate on the line "Example line 0": its rate bands cannot be shown, because '.$side.'billing would not use the limit "" in a band as it is written.', $refusal->reason);
        }
    }

    /**
     * Keys in the order the columns have, so the rate is asked about first. The Rate cell prints the
     * signed side too, so signed bands it cannot show refuse beside a new rate even when they go away.
     */
    public function test_signed_bands_that_cannot_be_shown_refuse_beside_a_new_rate_when_they_change(): void
    {
        foreach ([
            ['pricing_tiers', 'rate bands', [['up_to' => null, 'unit_price' => 9], 'x']],
            ['sku_volume_tiers', 'product volume rate card', [['up_to_gb' => null, 'unit_price' => '0.20'], 'x']],
        ] as [$field, $name, $odd]) {
            $refusal = $this->assertRefuses('change_order_field_unsupported', [array_replace($this->line(0), [$field => $odd])], [array_replace($this->line(0), ['unit_price' => '48.00'])], 'unit_price');
            $this->assertSame('A change order cannot change the rate on the line "Example line 0": its '.$name.' cannot be shown, because as signed, the value is not stored as a list of bands.', $refusal->reason);
        }
    }

    /** Each side has its own fault. The sentence says "as signed", so it must name the signed one. */
    public function test_when_both_sides_cannot_be_shown_the_signed_reason_is_given(): void
    {
        $price = ['up_to' => null, 'unit_price' => 9.125];
        $limit = ['up_to' => 10.5, 'unit_price' => 5];
        foreach ([
            'both prices' => [[$price], [['up_to' => null, 'unit_price' => 9.135]], 'price "9.125"'],
            'signed price, new limit' => [[$price], [$limit, ['up_to' => null, 'unit_price' => 9]], 'price "9.125"'],
            'signed limit, new price' => [[$limit, ['up_to' => null, 'unit_price' => 9]], [$price], 'limit "10.5"'],
        ] as $case => [$was, $becomes, $fault]) {
            $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, ['pricing_tiers' => $was])], [$this->line(0, ['pricing_tiers' => $becomes])], 'pricing_tiers');
            $this->assertSame('A change order cannot change the rate bands on the line "Example line 0": as signed, billing would not use the '.$fault.' in a band as it is written.', $refusal->reason, $case);
        }
    }

    /** An empty limit and none are the same card, so only the bands changed. Gained bands leave the signed card in the cell the client compares with. A line signed with bands of its own prints no card, and refuses too. */
    public function test_an_unchanged_volume_card_that_cannot_be_shown_as_signed_refuses_beside_new_bands(): void
    {
        $with = fn (?array $bands, ?string $limit) => $this->line(0, ['pricing_tiers' => $bands, 'sku_volume_tiers' => [['up_to_gb' => $limit, 'unit_price' => '0.20']]]);
        foreach ([null, [['up_to' => null, 'unit_price' => 8]]] as $signed) {
            $refusal = $this->assertRefuses('change_order_field_unsupported', [$with($signed, '')], [$with(self::BANDS, null)], 'pricing_tiers');
            $this->assertSame('A change order cannot change the rate bands on the line "Example line 0": its product volume rate card cannot be shown, because as signed, billing would not use the limit "" in a band as it is written.', $refusal->reason);
        }
    }

    public static function bandsBillingReadsDifferently(): array
    {
        $first = ['up_to' => 10, 'unit_price' => 12];
        $last = ['up_to' => null, 'unit_price' => 9];
        $card = ['up_to_gb' => null, 'unit_price' => '0.18'];
        $not = fn (string $what, string $value = '') => 'billing would not use the '.$what.$value.' in a band as it is written';
        $same = 'two bands have the same limit, so the client could not tell which one is charged';
        $order = 'the bands are not in order of their limits';
        $second = ['up_to' => 20, 'unit_price' => 5];

        return [
            'price with three decimals' => ['pricing_tiers', [['up_to' => null, 'unit_price' => 9.125]], $not('price', ' "9.125"')],
            // PHP writes a number with 14 digits unless set otherwise, so the first would print as another amount than the one billing charges, and the second as that amount in another form.
            'price with more digits than are printed' => ['pricing_tiers', [['up_to' => null, 'unit_price' => 1234567890123.455]], $not('price', ' "1234567890123.5"')],
            'price printed with an exponent' => ['pricing_tiers', [['up_to' => null, 'unit_price' => 1.0E+15]], $not('price', ' "1.0E+15"')],
            'price as text with that many digits' => ['pricing_tiers', [['up_to' => null, 'unit_price' => '1234567890123.46']], $not('price', ' "1234567890123.46"')],
            'price that is text' => ['pricing_tiers', [$first, ['up_to' => 20, 'unit_price' => 'ask us'], $last], $not('price', ' "ask us"')],
            'price that is a list' => ['pricing_tiers', [['up_to' => null, 'unit_price' => ['amount' => 9]]], $not('price')],
            'price that is true' => ['pricing_tiers', [['up_to' => null, 'unit_price' => true]], $not('price')],
            'no price, beside good bands' => ['pricing_tiers', [$first, ['up_to' => 20, 'unit_price' => null], $last], 'a band has no price'],
            'no price, on its own' => ['pricing_tiers', [['up_to' => null]], 'a band has no price'],
            'empty band' => ['pricing_tiers', [$first, []], 'a band has no price'],
            'limit that is text' => ['pricing_tiers', [$first, ['up_to' => 'lots', 'unit_price' => 5], $last], $not('limit', ' "lots"')],
            'limit of zero' => ['pricing_tiers', [['up_to' => 0, 'unit_price' => 5], $last], $not('limit', ' "0"')],
            'limit below zero' => ['pricing_tiers', [['up_to' => -5, 'unit_price' => 5], $last], $not('limit', ' "-5"')],
            'limit that is not whole' => ['pricing_tiers', [['up_to' => 10.5, 'unit_price' => 5], $last], $not('limit', ' "10.5"')],
            'limit that is empty text' => ['pricing_tiers', [['up_to' => '', 'unit_price' => 5]], $not('limit', ' ""')],
            'limit that is a list' => ['pricing_tiers', [['up_to' => ['x'], 'unit_price' => 5], $last], $not('limit')],
            'two bands with one limit' => ['pricing_tiers', [$first, ['up_to' => '10', 'unit_price' => 11], $last], $same],
            'one limit written in two ways' => ['pricing_tiers', [$first, ['up_to' => '10.00', 'unit_price' => 11], $last], $same],
            'one limit in two bands that are apart' => ['pricing_tiers', [$first, $second, ['up_to' => 10, 'unit_price' => 11], $last], $same],
            'limit that is true' => ['pricing_tiers', [['up_to' => true, 'unit_price' => 5], $last], $not('limit')],
            'limit written with an exponent' => ['pricing_tiers', [['up_to' => '1e1', 'unit_price' => 5], $last], $not('limit', ' "1e1"')],
            'limits that fall' => ['pricing_tiers', [$second, $first, $last], $order],
            'limits that fall between the lowest and the unlimited band' => ['pricing_tiers', [$first, ['up_to' => 30, 'unit_price' => 4], $second, $last], $order],
            'limits that fall only at the start' => ['pricing_tiers', [['up_to' => 30, 'unit_price' => 4], $first, $second, $last], $order],
            'unlimited band first' => ['pricing_tiers', [$last, $first], $order],
            'unlimited band between two others' => ['pricing_tiers', [$first, $last, $second], $order],
            'two unlimited bands' => ['pricing_tiers', [$last, ['up_to' => null, 'unit_price' => 8]], $same],
            'no unlimited band' => ['pricing_tiers', [$first], 'the highest band has a limit, and billing would charge its price above that limit too'],
            'list where a band should be' => ['pricing_tiers', [[$first, $last]], 'a list is stored where a band should be'],
            'volume card, price with three decimals' => ['sku_volume_tiers', [['up_to_gb' => null, 'unit_price' => '0.185']], $not('price', ' "0.185"')],
            'volume card, no price' => ['sku_volume_tiers', [['up_to_gb' => 100, 'unit_price' => null], $card], 'a band has no price'],
            'volume card, no limit' => ['sku_volume_tiers', [['unit_price' => '0.18']], 'a band has no limit'],
            'volume card, limit that is not whole' => ['sku_volume_tiers', [['up_to_gb' => '100.5', 'unit_price' => '0.20'], $card], $not('limit', ' "100.5"')],
            'volume card, price with more digits than are printed' => ['sku_volume_tiers', [['up_to_gb' => null, 'unit_price' => 1234567890123.455]], $not('price', ' "1234567890123.5"')],
            'volume card, limit of zero' => ['sku_volume_tiers', [['up_to_gb' => 0, 'unit_price' => '0.20'], $card], $not('limit', ' "0"')],
            'volume card, two bands with one limit' => ['sku_volume_tiers', [['up_to_gb' => 100, 'unit_price' => '0.20'], ['up_to_gb' => 100, 'unit_price' => '0.19'], $card], $same],
        ];
    }

    /** Forty characters are quoted whole and longer ones are cut. The reason is plain text, so a page that prints it with {{ }} escapes it once. */
    public function test_a_stored_value_quoted_from_a_band_is_cut_short_and_prints_escaped(): void
    {
        $markup = '<script>alert("x")</script>';
        $long = $markup.str_repeat('a', 5000);
        $cut = '"'.$markup.str_repeat('a', 13).'..."';
        $refusal = fn (array $band) => $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0, ['pricing_tiers' => [$band]])], 'pricing_tiers')->reason;
        $start = 'A change order cannot change the rate bands on the line "Example line 0": ';

        foreach ([
            $start.'billing would not use the price '.$cut.' in a band as it is written.' => ['up_to' => null, 'unit_price' => $long],
            $start.'billing would not use the limit '.$cut.' in a band as it is written.' => ['up_to' => $long, 'unit_price' => 9],
            $start.'the '.$cut.' value inside a band has no client wording.' => ['up_to' => null, 'unit_price' => 9, $long => 1],
        ] as $sentence => $band) {
            $reason = $refusal($band);
            $this->assertSame($sentence, $reason);
            $this->assertSame(htmlspecialchars($sentence, ENT_QUOTES), Blade::render('{{ $reason }}', ['reason' => $reason]));
        }
        $this->assertStringContainsString('"'.str_repeat('a', 40).'"', $refusal(['up_to' => null, 'unit_price' => str_repeat('a', 40)]));
    }

    /** The checks above refuse none of these: each is charged as it is printed. */
    public function test_bands_billing_charges_as_printed_are_shown(): void
    {
        foreach ([
            ['pricing_tiers', [['up_to' => '10', 'unit_price' => '12.50'], ['up_to' => null, 'unit_price' => 9.1]], 'Up to 10: 12.50; Up to unlimited: 9.1'],
            ['pricing_tiers', [['unit_price' => 0]], 'Up to unlimited: 0'],
            'price of a thousand or more' => ['pricing_tiers', [['up_to' => 10, 'unit_price' => '1500.00'], ['up_to' => null, 'unit_price' => 1200]], 'Up to 10: 1500.00; Up to unlimited: 1200'],
            'price of a thousand or more, stored as a decimal number' => ['pricing_tiers', [['up_to' => 10, 'unit_price' => 1500.5], ['up_to' => null, 'unit_price' => 1200.25]], 'Up to 10: 1500.5; Up to unlimited: 1200.25'],
            'lowest limit' => ['pricing_tiers', [['up_to' => 1, 'unit_price' => 12], ['up_to' => null, 'unit_price' => 9]], 'Up to 1: 12; Up to unlimited: 9'],
            'lowest limit, volume card' => ['sku_volume_tiers', [['up_to_gb' => 1, 'unit_price' => '0.20'], ['up_to_gb' => null, 'unit_price' => '0.18']], null],
            ['pricing_tiers', [['up_to' => 10, 'unit_price' => '12.500'], ['up_to' => null, 'unit_price' => 9]], 'Up to 10: 12.500; Up to unlimited: 9'],
            ['pricing_tiers', [['up_to' => 9, 'unit_price' => 12], ['up_to' => '10', 'unit_price' => 11], ['up_to' => 100, 'unit_price' => 10], ['unit_price' => 9]], 'Up to 9: 12; Up to 10: 11; Up to 100: 10; Up to unlimited: 9'],
            ['sku_volume_tiers', [['up_to_gb' => 100, 'unit_price' => '0.20']], null],
            'stored out of order, printed in order' => ['sku_volume_tiers', [['up_to_gb' => null, 'unit_price' => '0.10'], ['up_to_gb' => 200, 'unit_price' => '0.15'], ['up_to_gb' => 100, 'unit_price' => '0.20']],
                TemplateMerge::rate($this->line(0, ['sku_volume_tiers' => [['up_to_gb' => 100, 'unit_price' => '0.20'], ['up_to_gb' => 200, 'unit_price' => '0.15'], ['up_to_gb' => null, 'unit_price' => '0.10']]]))],
        ] as [$field, $tiers, $cell]) {
            $rows = $this->rows($this->diff([$this->line(0)], [$this->line(0, [$field => $tiers])]));
            $this->assertSame('Rate', $rows[0][1]);
            $this->assertSame($cell ?? TemplateMerge::rate($this->line(0, [$field => $tiers])), $rows[0][3]);
        }
    }

    /** The Rate row states the line's rate, so bands it cannot show refuse even when they are the same on both sides. */
    #[DataProvider('unchangedUnshownBands')]
    public function test_a_new_rate_cell_refuses_beside_unchanged_bands_it_cannot_show(string $field, string $names, array $was, array $change): void
    {
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $was)], [$this->line(0, $change + $was)], $field);
        $this->assertSame('A change order cannot change the '.$names.'.', $refusal->reason);
    }

    public static function unchangedUnshownBands(): array
    {
        $band = ['up_to' => null, 'unit_price' => 9];
        $card = ['up_to_gb' => null, 'unit_price' => '0.20'];
        $notAList = ' cannot be shown, because as signed, the value is not stored as a list of bands';
        $note = ' cannot be shown, because as signed, the "note" value inside a band has no client wording';
        $line = ' on the line "Example line 0": its ';

        return [
            'new rate, one band without its list' => ['unit_price', 'rate'.$line.'rate bands'.$notAList, ['pricing_tiers' => $band], ['unit_price' => '48.00']],
            'new rate, text in the list' => ['unit_price', 'rate'.$line.'rate bands'.$notAList, ['pricing_tiers' => ['x']], ['unit_price' => '48.00']],
            'volume card gained, one band without its list' => ['sku_volume_tiers', 'product volume rate card'.$line.'rate bands'.$notAList, ['pricing_tiers' => $band], ['sku_volume_tiers' => [$card]]],
            'bands lost, one volume band without its list' => ['pricing_tiers', 'rate bands'.$line.'product volume rate card'.$notAList, ['pricing_tiers' => [$band], 'sku_volume_tiers' => $card], ['pricing_tiers' => null]],
            'bands lost, extra value in the volume card' => ['pricing_tiers', 'rate bands'.$line.'product volume rate card'.$note, ['pricing_tiers' => [$band], 'sku_volume_tiers' => [$card + ['note' => 'x']]], ['pricing_tiers' => null]],
        ];
    }

    public function test_a_change_that_does_not_state_the_rate_is_not_refused_for_unchanged_bands(): void
    {
        $was = ['pricing_tiers' => ['up_to' => null, 'unit_price' => 9]];
        $diff = $this->diff([$this->line(0, $was)], [$this->line(0, ['description' => 'Example reworded'] + $was)]);
        $this->assertSame([['Example line 0', 'Description', 'Example line 0', 'Example reworded']], $this->rows($diff));
    }

    /** On an added line, on a changed quantity, and on a line that goes from counted to Fixed, where the stored quantity itself stays. */
    #[DataProvider('quantitiesBillingDoesNotUse')]
    public function test_a_fixed_quantity_billing_would_not_use_as_written_refuses(mixed $quantity, string $why): void
    {
        $odd = ['fixed_quantity' => $quantity];
        $added = $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0), $this->line(1, $odd)], 'fixed_quantity');
        $this->assertSame('A change order cannot add the line "Example line 1": '.$why.'.', $added->reason);
        foreach ([[], ['quantity_type' => 'per_user'], $odd + ['quantity_type' => 'per_user']] as $was) {
            $changed = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $was)], [$this->line(0, $odd)], 'fixed_quantity');
            $this->assertSame('A change order cannot change the quantity on the line "Example line 0": '.$why.'.', $changed->reason);
        }
    }

    public static function quantitiesBillingDoesNotUse(): array
    {
        $not = fn (string $value = '') => 'billing would not use the quantity'.$value.' as it is written';

        return [
            'fraction' => ['2.50', $not(' "2.50"')],
            'fraction below one' => ['0.50', $not(' "0.50"')],
            'fraction as a number' => [2.5, $not(' "2.5"')],
            'negative' => ['-1.00', $not(' "-1.00"')],
            'empty' => [null, 'the line has no quantity'],
            'empty text' => ['', 'the line has no quantity'],
            'text' => ['two', $not(' "two"')],
            'number in another notation' => ['1e1', $not(' "1e1"')],
            'more than billing can count' => ['99999999999999999999', $not(' "99999999999999999999"')],
            'true' => [true, $not()],
            'a list' => [['2'], $not()],
            'long text' => [str_repeat('a', 5000), $not(' "'.str_repeat('a', 40).'..."')],
        ];
    }

    public function test_an_added_fixed_line_stored_without_a_quantity_key_refuses(): void
    {
        $line = $this->line(1);
        unset($line['fixed_quantity']);
        $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0), $line], 'fixed_quantity');
    }

    public function test_a_whole_fixed_quantity_and_zero_are_shown_as_written(): void
    {
        foreach (['3.00', '3', 3, '0.00', '0', 0] as $quantity) {
            $with = ['fixed_quantity' => $quantity];
            $this->assertSame([['Example line 0', 'Quantity', '2.00', (string) $quantity]], $this->rows($this->diff([$this->line(0)], [$this->line(0, $with)])));
            $added = $this->rows($this->diff([$this->line(0)], [$this->line(0), $this->line(1, $with)]));
            $this->assertSame('Fixed · Quantity: '.$quantity.' · Rate: 45.00 · Taxable: No', $added[0][3]);
        }
    }

    public function test_a_signed_quantity_billing_does_not_use_can_be_corrected(): void
    {
        foreach (['2.50', '-1.00', null] as $signed) {
            $diff = $this->diff([$this->line(0, ['fixed_quantity' => $signed])], [$this->line(0, ['fixed_quantity' => 2])]);
            $this->assertSame([['Example line 0', 'Quantity', (string) $signed, '2']], $this->rows($diff));
        }
    }

    /** The document prints no quantity for this line, so nothing it says differs from the bill. */
    public function test_a_signed_fraction_that_does_not_change_does_not_refuse_another_change(): void
    {
        $odd = ['fixed_quantity' => '2.50'];
        foreach ([[['unit_price' => '48.00'], 'Rate'], [['description' => 'Example reworded'], 'Description']] as [$change, $row]) {
            $this->assertSame([$row], array_column($this->rows($this->diff([$this->line(0, $odd)], [$this->line(0, $change + $odd)])), 1));
        }
    }

    public function test_the_quantity_of_a_counted_or_removed_line_is_not_checked(): void
    {
        $odd = ['fixed_quantity' => '2.50'];
        $counted = $odd + ['quantity_type' => 'per_user'];
        $this->assertCounts(0, 1, 0, $this->diff([$this->line(0)], [$this->line(0), $this->line(1, $counted)]));
        $this->assertCounts(0, 0, 1, $this->diff([$this->line(0), $this->line(1, $odd)], [$this->line(0)]));
        $this->assertSame([
            ['Example line 0', 'Quantity basis', 'Fixed', 'Per User'], ['Example line 0', 'Quantity', '2.50', 'variable'],
        ], $this->rows($this->diff([$this->line(0, $odd)], [$this->line(0, $counted)])));
    }

    /** The empty quantity is part of the new basis: the Quantity cell goes from a number to "variable". */
    public function test_a_quantity_emptied_with_a_change_to_a_counted_basis_is_shown(): void
    {
        $diff = $this->diff([$this->line(0)], [$this->line(0, ['quantity_type' => 'per_user', 'fixed_quantity' => null])]);
        $this->assertSame([
            ['Example line 0', 'Quantity basis', 'Fixed', 'Per User'], ['Example line 0', 'Quantity', '2.00', 'variable'],
        ], $this->rows($diff));
        $this->assertSame(['quantity_type', 'fixed_quantity'], array_column($diff['not_applied'], 'field'));
    }

    public function test_an_unknown_key_that_changes_is_named_as_it_is_stored(): void
    {
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0, ['colour' => 'red'])], 'colour');
        $this->assertSame('A change order cannot change the "colour" value on the line "Example line 0": there is no client wording for it.', $refusal->reason);
        $this->assertSame('"colour" value', ChangeOrderDiff::staffName('colour'));
    }

    public function test_an_unknown_value_on_an_added_line_says_the_line_cannot_be_added(): void
    {
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0), $this->line(1, ['note' => 'x'])], 'note');
        $this->assertSame('A change order cannot add the line "Example line 1": there is no client wording for its "note" value.', $refusal->reason);
    }

    public static function unshownBandKeys(): array
    {
        $line = fn (int $position, array $with = []) => (new self('x'))->line($position, $with);
        $bands = fn (int $price, array $extra = []) => ['pricing_tiers' => [['up_to' => 10, 'unit_price' => $price] + $extra, ['up_to' => null, 'unit_price' => 9]]];
        $card = fn (string $price, array $extra = []) => ['sku_volume_tiers' => [['up_to_gb' => null, 'unit_price' => $price] + $extra]];
        $note = ['note' => 'x'];

        return [
            'bands, key added' => ['pricing_tiers', [$line(0, $bands(12))], [$line(0, $bands(11, $note))]],
            'bands, key removed' => ['pricing_tiers', [$line(0, $bands(12, $note))], [$line(0, $bands(11))]],
            'volume card, key added' => ['sku_volume_tiers', [$line(0, $card('0.20'))], [$line(0, $card('0.18', $note))]],
            'bands, key in the last band' => ['pricing_tiers', [$line(0, $bands(12))], [$line(0, ['pricing_tiers' => [['up_to' => 10, 'unit_price' => 11], ['up_to' => null, 'unit_price' => 9] + $note]])]],
            'bands on an added line' => ['pricing_tiers', [$line(0)], [$line(0), $line(1, $bands(12, $note))]],
            'volume card on an added line' => ['sku_volume_tiers', [$line(0)], [$line(0), $line(1, $card('0.18', $note))]],
        ];
    }

    #[DataProvider('bandsThatMayChange')]
    public function test_bands_may_still_be_gained_changed_or_lost(array $was, array $becomes, string $old, string $new): void
    {
        $diff = $this->diff([$this->line(0, $was)], [$this->line(0, $becomes)]);
        $this->assertSame([['Example line 0', 'Rate', $old, $new]], $this->rows($diff));
    }

    public static function bandsThatMayChange(): array
    {
        $bands = 'Up to 10: 12; Up to unlimited: 9';
        $volume = ['pricing_mode' => 'volume'];

        return [
            'gained, graduated' => [[], ['pricing_tiers' => self::BANDS], '45.00', $bands],
            'gained, no mode stored' => [['pricing_mode' => null], ['pricing_mode' => null, 'pricing_tiers' => self::BANDS], '45.00', $bands],
            'changed, volume' => [$volume + ['pricing_tiers' => self::BANDS], $volume + ['pricing_tiers' => [['up_to' => null, 'unit_price' => 8]]], $bands, 'Up to unlimited: 8'],
            'lost, volume' => [$volume + ['pricing_tiers' => self::BANDS], $volume, $bands, '45.00'],
        ];
    }

    public function test_the_table_lists_changes_by_position_whatever_their_kind(): void
    {
        $diff = $this->diff(
            [$this->line(1), $this->line(2), $this->line(3)],
            [$this->line(0), $this->line(1), $this->line(3, ['unit_price' => '48.00'])],
        );
        $this->assertSame([['Example line 0', 'Added line'], ['Example line 2', 'Removed line'], ['Example line 3', 'Rate']],
            array_map(fn (array $row) => [$row[0], $row[1]], $this->rows($diff)));
        $this->assertSame([0, 2], array_column($diff['not_applied'], 'position'));
    }

    public function test_volume_rate_card_is_shown_but_billing_will_not_apply_it(): void
    {
        $with = fn (string $price) => ['quantity_type' => 'per_backup_storage_gb', 'sku_volume_tiers' => [['up_to_gb' => null, 'unit_price' => $price]]];
        $diff = $this->diff([$this->line(0, $with('0.18'))], [$this->line(0, $with('0.20'))]);
        $this->assertSame([['Example line 0', 'Rate', 'Volume pricing, every GB at one rate: any amount: 0.18', 'Volume pricing, every GB at one rate: any amount: 0.20']], $this->rows($diff));
        $this->assertSame([['position' => 0, 'change' => 'changed', 'field' => 'sku_volume_tiers']], $diff['not_applied']);
        $this->assertFalse($diff['applies_at_signing']);
    }

    public function test_added_and_removed_lines_are_counted_marked_and_leave_the_empty_cell_blank(): void
    {
        $diff = $this->diff(
            [$this->line(0), $this->line(1)],
            [$this->line(0), $this->line(2, ['quantity_type' => 'per_user', 'pricing_tiers' => self::BANDS, 'pricing_mode' => 'volume', 'is_taxable' => true])],
        );
        $this->assertCounts(0, 1, 1, $diff);
        $this->assertSame([
            ['Example line 1', 'Removed line', 'Fixed · Quantity: 2.00 · Rate: 45.00 · Taxable: No', ''],
            ['Example line 2', 'Added line', '', 'Per User · Rate: Up to 10: 12; Up to unlimited: 9 · Pricing: the whole quantity at one rate · Taxable: Yes'],
        ], $this->rows($diff));
        $this->assertSame(['removed', 'added'], array_column($diff['not_applied'], 'change'));
        $this->assertFalse($diff['applies_at_signing']);
    }

    #[DataProvider('summaries')]
    public function test_an_added_or_removed_line_labels_its_numbers_and_says_how_bands_are_charged_only_with_bands(array $line, string $cell): void
    {
        $added = $this->diff([$this->line(0)], [$this->line(0), $this->line(1, $line)]);
        $this->assertSame([['Example line 1', 'Added line', '', $cell]], $this->rows($added));
        $removed = $this->diff([$this->line(0), $this->line(1, $line)], [$this->line(0)]);
        $this->assertSame([['Example line 1', 'Removed line', $cell, '']], $this->rows($removed));
    }

    public static function summaries(): array
    {
        $plain = 'Fixed · Quantity: 2.00 · Rate: 45.00 · Taxable: No';
        $bands = 'Fixed · Quantity: 2.00 · Rate: Up to 10: 12; Up to unlimited: 9 · Pricing: ';

        return [
            'no bands' => [[], $plain],
            'no bands, volume mode stored' => [['pricing_mode' => 'volume'], $plain],
            'no bands, graduated mode stored' => [['pricing_mode' => 'graduated', 'pricing_tiers' => []], $plain],
            'counted, no bands' => [['quantity_type' => 'per_user', 'fixed_quantity' => null], 'Per User · Rate: 45.00 · Taxable: No'],
            'product volume card' => [
                ['quantity_type' => 'per_backup_storage_gb', 'fixed_quantity' => null, 'pricing_mode' => 'volume', 'sku_volume_tiers' => [['up_to_gb' => null, 'unit_price' => '0.18']]],
                'Backup Storage (GB) · Rate: Volume pricing, every GB at one rate: any amount: 0.18 · Taxable: No',
            ],
            'bands, no mode stored' => [['pricing_tiers' => self::BANDS, 'pricing_mode' => null], $bands.'each band at its own rate · Taxable: No'],
            'bands, graduated' => [['pricing_tiers' => self::BANDS, 'pricing_mode' => 'graduated'], $bands.'each band at its own rate · Taxable: No'],
            'bands, volume' => [['pricing_tiers' => self::BANDS, 'pricing_mode' => 'volume'], $bands.'the whole quantity at one rate · Taxable: No'],
        ];
    }

    public function test_a_removed_line_shows_its_option_and_term(): void
    {
        $diff = $this->diff([$this->line(0), $this->line(1, ['option_group' => 'Example option', 'term' => 'Example term'])], [$this->line(0)]);
        $this->assertSame([['Example line 1', 'Removed line', 'Fixed · Quantity: 2.00 · Rate: 45.00 · Taxable: No · Option group: Example option · Term: Example term', '']], $this->rows($diff));
    }

    public function test_the_table_marks_an_added_and_a_removed_line_as_not_applied_at_signing(): void
    {
        foreach ([[[$this->line(0)], [$this->line(0), $this->line(1)]], [[$this->line(0), $this->line(1)], [$this->line(0)]]] as [$was, $becomes]) {
            $this->assertSame([false], array_column((new ChangeOrderDiff)->table($this->diff($was, $becomes)), 'applies_at_signing'));
        }
    }

    #[DataProvider('unsupported')]
    public function test_a_change_with_no_client_wording_refuses_and_names_the_field(string $field, array $was, array $becomes): void
    {
        $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $was)], [$this->line(0, $becomes)], $field);
    }

    public static function unsupported(): array
    {
        $link = ['source_profile_line_id' => 7];
        $card = fn (string $price) => ['sku_volume_tiers' => [['up_to_gb' => null, 'unit_price' => $price]]];
        $twoTiers = [['up_to_gb' => 100, 'unit_price' => '0.20'], ['up_to_gb' => null, 'unit_price' => '0.18']];

        return [
            'product, same link' => ['sku_id', $link, $link + ['sku_id' => 99]],
            'position, same link' => ['sort_order', $link, $link + ['sort_order' => 5]],
            'position, same content' => ['sort_order', [], ['sort_order' => 5]],
            'source' => ['source', [], ['source' => 'staff']],
            'a future key' => ['future_key', [], ['future_key' => 'x']],
            'a future key removed' => ['future_key', ['future_key' => 'x'], []],
            'quantity on a counted line' => ['fixed_quantity', ['quantity_type' => 'per_user'], ['quantity_type' => 'per_user', 'fixed_quantity' => '3.00']],
            'quantity hidden behind a new basis' => ['fixed_quantity', [], ['quantity_type' => 'per_user', 'fixed_quantity' => '3.00']],
            'mode, no bands' => ['pricing_mode', [], ['pricing_mode' => 'volume']],
            'mode, bands on one side' => ['pricing_mode', [], ['pricing_mode' => 'volume', 'pricing_tiers' => self::BANDS]],
            'mode, bands lost with it' => ['pricing_mode', ['pricing_tiers' => self::BANDS], ['pricing_mode' => 'volume']],
            'flat price behind bands' => ['unit_price', ['pricing_tiers' => self::BANDS], ['pricing_tiers' => self::BANDS, 'unit_price' => '48.00']],
            'flat price hidden by new bands' => ['unit_price', [], ['pricing_tiers' => self::BANDS, 'unit_price' => '48.00']],
            // In the next four another change in the same cell changes its text, so only the rule for the field can refuse.
            'flat price hidden by a new volume card' => ['unit_price', [], $card('0.18') + ['unit_price' => '48.00']],
            'volume card that was behind bands' => ['sku_volume_tiers', $card('0.18') + ['pricing_tiers' => self::BANDS], $card('0.20')],
            'volume card hidden by new bands' => ['sku_volume_tiers', $card('0.18'), $card('0.20') + ['pricing_tiers' => self::BANDS]],
            'bands without a price, beside a new flat price' => ['unit_price', [], ['pricing_tiers' => [['up_to' => 10, 'unit_price' => '']], 'unit_price' => '48.00']],
            // In the next two the field has the cell to itself and the cell reads the same before and after.
            'a key inside a band that the cell does not show' => ['pricing_tiers', ['pricing_tiers' => [['up_to' => null, 'unit_price' => 9]]], ['pricing_tiers' => [['up_to' => null, 'unit_price' => 9, 'note' => 'x']]]],
            'volume card in another order' => ['sku_volume_tiers', ['sku_volume_tiers' => $twoTiers], ['sku_volume_tiers' => array_reverse($twoTiers)]],
        ];
    }

    public function test_a_future_key_on_an_added_line_refuses(): void
    {
        $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0), $this->line(1, ['future_key' => 'x'])], 'future_key');
    }

    public function test_option_or_term_refuses_when_changed_or_present_on_any_resulting_line(): void
    {
        foreach (['option_group', 'term'] as $field) {
            $set = [$field => 'Example'];
            $this->assertRefuses('change_order_option_or_term', [$this->line(0)], [$this->line(0, $set)], $field);
            $this->assertRefuses('change_order_option_or_term', [$this->line(0, $set)], [$this->line(0)], $field);
            $this->assertRefuses('change_order_option_or_term', [$this->line(0, $set)], [$this->line(0, $set)], $field);
            $this->assertRefuses('change_order_option_or_term', [$this->line(0)], [$this->line(0), $this->line(1, $set)], $field);
            $this->assertSame([], $this->diff([$this->line(0)], [$this->line(0, [$field => ''])])['lines']);
        }
    }

    public function test_the_same_value_in_another_form_is_equal_and_a_real_change_is_not(): void
    {
        $was = $this->line(0, ['pricing_tiers' => self::BANDS]);
        $same = ['unit_price' => 45, 'fixed_quantity' => 2, 'sku_id' => '50', 'is_taxable' => 0, 'sort_order' => '0',
            'pricing_tiers' => [['up_to' => '10', 'unit_price' => '12.00'], ['up_to' => '', 'unit_price' => '9.0']]];
        $this->assertSame([], $this->diff([$was], [array_replace($was, $same)])['lines']);
        $before = $was;
        unset($before['pricing_mode']);
        $this->assertSame([], $this->diff([$before], [$was])['lines'], 'Frozen before pricing_mode existed: graduated');
        foreach (['45.01', '45.001', '450.00', '-45.00'] as $price) {
            $this->assertCounts(1, 0, 0, $this->diff([$this->line(0)], [$this->line(0, ['unit_price' => $price])]));
        }
        $this->assertRefuses('change_order_field_unsupported', [$was], [array_replace($was, ['pricing_tiers' => array_reverse(self::BANDS)])], 'pricing_tiers');
    }

    /** Only numbers may be written differently: this is text the client reads. */
    public function test_a_description_that_reads_as_the_same_number_is_a_change(): void
    {
        $diff = $this->diff([$this->line(0, ['description' => '365'])], [$this->line(0, ['description' => '365.0'])]);
        $this->assertSame([['365', 'Description', '365', '365.0']], $this->rows($diff));
    }

    #[DataProvider('writtenDifferently')]
    public function test_each_other_form_of_the_same_value_is_equal(array $was, array $becomes): void
    {
        foreach ([[$was, $becomes], [$becomes, $was]] as [$old, $new]) {
            $this->assertSame([], $this->diff([$this->line(0, $old)], [$this->line(0, $new)])['lines']);
        }
    }

    public static function writtenDifferently(): array
    {
        $card = fn (mixed $limit, mixed $price) => ['quantity_type' => 'per_backup_storage_gb', 'sku_volume_tiers' => [['up_to_gb' => $limit, 'unit_price' => $price], ['up_to_gb' => null, 'unit_price' => '0.10']]];

        return [
            'volume card limit and price' => [$card(100, '0.20'), $card('100', 0.2)],
            'no bands, null and an empty list' => [['pricing_tiers' => null], ['pricing_tiers' => []]],
            'no volume card, null and an empty list' => [['sku_volume_tiers' => null], ['sku_volume_tiers' => []]],
            'the keys of a band in another order' => [['pricing_tiers' => [['up_to' => null, 'unit_price' => 9]]], ['pricing_tiers' => [['unit_price' => 9, 'up_to' => null]]]],
            'minus zero' => [['unit_price' => '0.00'], ['unit_price' => '-0.00']],
        ];
    }

    #[DataProvider('linkGoesNull')]
    public function test_a_link_going_to_or_from_null_is_not_a_change_in_any_step(array $change): void
    {
        foreach ([[7, null], [null, 7], [null, null]] as [$old, $new]) {
            $diff = $this->diff([$this->line(0, ['source_profile_line_id' => $old])], [$this->line(0, ['source_profile_line_id' => $new] + $change)]);
            $this->assertCounts($change === [] ? 0 : 1, 0, 0, $diff);
            foreach ($diff['lines'] as $line) {
                $this->assertSame(array_keys($change), array_keys($line['fields']));
            }
        }
    }

    public static function linkGoesNull(): array
    {
        return ['step two' => [[]], 'step three, description' => [['description' => 'Example reworded']], 'step three, basis' => [['quantity_type' => 'per_user']]];
    }

    public function test_the_same_link_pairs_lines_whose_content_was_swapped(): void
    {
        $diff = $this->diff(
            [$this->line(0, ['source_profile_line_id' => 7, 'sku_id' => 5]), $this->line(1, ['source_profile_line_id' => 8, 'sku_id' => 5])],
            [$this->line(0, ['source_profile_line_id' => 7, 'sku_id' => 5, 'description' => 'Example line 1']), $this->line(1, ['source_profile_line_id' => 8, 'sku_id' => 5, 'description' => 'Example line 0'])],
        );
        $this->assertCounts(2, 0, 0, $diff);
        $this->assertSame(['description'], array_keys($diff['lines'][0]['fields']));
    }

    public function test_two_set_links_that_differ_refuse_in_step_two(): void
    {
        $this->assertRefuses('change_order_source_link_changed', [$this->line(0, ['source_profile_line_id' => 7])], [$this->line(0, ['source_profile_line_id' => 8])], 'source_profile_line_id');
    }

    public function test_two_set_links_that_differ_refuse_in_step_three(): void
    {
        $this->assertRefuses('change_order_source_link_changed', [$this->line(0, ['source_profile_line_id' => 7])], [$this->line(0, ['source_profile_line_id' => 8, 'description' => 'Example reworded'])], 'source_profile_line_id');
    }

    public function test_a_repeated_link_or_repeated_content_refuses_on_either_side(): void
    {
        $linked = [$this->line(0, ['source_profile_line_id' => 7]), $this->line(1, ['source_profile_line_id' => 7])];
        $alike = [$this->line(0, ['sku_id' => 5, 'description' => 'Example']), $this->line(1, ['sku_id' => 5, 'description' => 'Example'])];
        foreach ([$linked, $alike] as $lines) {
            $this->assertRefuses('change_order_identity_ambiguous', $lines, [$this->line(3)]);
            $this->assertRefuses('change_order_identity_ambiguous', [$this->line(3)], $lines);
        }
    }

    public function test_lines_that_are_alike_are_described_as_they_are(): void
    {
        $alike = fn (?int $product) => [$this->line(0, ['sku_id' => $product, 'description' => 'Example']), $this->line(1, ['sku_id' => $product, 'description' => 'Example'])];
        foreach ([[5, 'have the same product, description and quantity basis'], [null, 'have no product, and the same description and quantity basis']] as [$product, $words]) {
            foreach ([[$alike($product), [$this->line(3)]], [[$this->line(3)], $alike($product)]] as [$was, $becomes]) {
                $this->assertSame('The line "Example" and the line "Example" '.$words.', so a change order could not tell them apart.', $this->assertRefuses('change_order_identity_ambiguous', $was, $becomes)->reason);
            }
        }
    }

    public function test_a_repeated_position_refuses_on_either_side_even_on_lines_that_match(): void
    {
        $lines = [$this->line(0, ['source_profile_line_id' => 7]), $this->line(1, ['source_profile_line_id' => 8, 'sort_order' => 0])];
        $this->assertRefuses('change_order_position_repeated', $lines, [$this->line(0, ['source_profile_line_id' => 7])], 'sort_order');
        $this->assertRefuses('change_order_position_repeated', [$this->line(0, ['source_profile_line_id' => 7])], $lines, 'sort_order');
        $this->assertRefuses('change_order_position_repeated', $lines, $lines, 'sort_order');
    }

    public function test_the_same_product_at_a_new_position_is_removed_plus_added(): void
    {
        $diff = $this->diff([$this->line(0), $this->line(1, ['sku_id' => 5])], [$this->line(0), $this->line(2, ['sku_id' => 5])]);
        $this->assertCounts(0, 1, 1, $diff);
    }

    /** With no profile link a line that is moved and reworded matches in no step. A link still finds it, and then the move refuses. */
    public function test_a_line_moved_and_reworded_is_removed_plus_added_only_without_a_link(): void
    {
        foreach ([5, null] as $product) {
            foreach ([['description' => 'Example reworded'], ['quantity_type' => 'per_user']] as $change) {
                $was = [$this->line(0), $this->line(1, ['sku_id' => $product, 'description' => 'Example'])];
                $moved = $change + ['sku_id' => $product, 'description' => 'Example'];
                $diff = $this->diff($was, [$this->line(0), $this->line(2, $moved)]);
                $this->assertSame([['Example', 'Removed line'], [$moved['description'], 'Added line']],
                    array_map(fn (array $row) => [$row[0], $row[1]], $this->rows($diff)));
                $was[1]['source_profile_line_id'] = 7;
                $this->assertRefuses('change_order_field_unsupported', $was, [$this->line(0), $this->line(2, $moved + ['source_profile_line_id' => 7])], 'sort_order');
            }
        }
    }

    public function test_a_line_moved_and_reworded_whose_old_position_is_taken_is_paired_by_product_or_refuses(): void
    {
        $was = [$this->line(1, ['sku_id' => 5, 'description' => 'Example'])];
        $moved = $this->line(2, ['sku_id' => 5, 'description' => 'Example reworded']);
        $diff = $this->diff($was, [$this->line(1, ['sku_id' => 5, 'description' => 'Another']), $moved]);
        $this->assertSame([['Example', 'Description'], ['Example reworded', 'Added line']], array_map(fn (array $row) => [$row[0], $row[1]], $this->rows($diff)));
        $this->assertRefuses('change_order_position_reused', $was, [$this->line(1, ['sku_id' => 6, 'description' => 'Another']), $moved], 'sku_id');
    }

    /** The same move without a product: the moved line counts as another one without a product until it has gained one. */
    public function test_a_line_without_a_product_moved_and_reworded_whose_old_position_is_taken_refuses_until_it_gains_a_product(): void
    {
        $none = fn (int $position, string $description) => $this->line($position, ['sku_id' => null, 'description' => $description]);
        $was = [$none(1, 'Example')];
        $this->assertRefuses('change_order_null_product_ambiguous', $was, [$none(1, 'Another'), $none(2, 'Example reworded')]);
        $diff = $this->diff($was, [$none(1, 'Another'), $this->line(2, ['sku_id' => 5, 'description' => 'Example reworded'])]);
        $this->assertSame([['Example', 'Description'], ['Example reworded', 'Added line']], array_map(fn (array $row) => [$row[0], $row[1]], $this->rows($diff)));
    }

    public function test_a_line_without_a_position_refuses_on_either_side(): void
    {
        $none = [$this->line(0, ['sort_order' => null])];
        foreach ([[$none, $none], [$none, [$this->line(0)]], [[$this->line(0)], $none]] as [$was, $becomes]) {
            $refusal = $this->assertRefuses('change_order_field_unsupported', $was, $becomes, 'sort_order');
            $this->assertSame('A change order cannot change the position on the line "Example line 0": the line has no position.', $refusal->reason);
        }
    }

    public function test_lines_that_differ_only_in_basis_are_told_apart(): void
    {
        $lines = [$this->line(0, ['sku_id' => 5, 'description' => 'Example']), $this->line(1, ['sku_id' => 5, 'description' => 'Example', 'quantity_type' => 'per_user'])];
        $this->assertSame([], $this->diff($lines, $lines)['lines']);
    }

    /** Matched by content although the product number is text on one side, so the move is seen and refuses. */
    public function test_a_product_number_written_as_text_still_matches_by_content(): void
    {
        $this->assertRefuses('change_order_field_unsupported', [$this->line(0)], [$this->line(0, ['sku_id' => '50', 'sort_order' => 5])], 'sort_order');
    }

    public function test_a_different_product_at_the_same_position_refuses(): void
    {
        foreach ([[5, 6], [null, 6], [5, null]] as [$old, $new]) {
            $this->assertRefuses('change_order_position_reused', [$this->line(0, ['sku_id' => $old])], [$this->line(0, ['sku_id' => $new])], 'sku_id');
        }
    }

    /** What the refusal tells staff to do, when the line is the last one: the place it leaves is still a signed one. */
    public function test_another_product_for_the_last_line_goes_in_at_a_place_no_signed_line_has(): void
    {
        $was = [$this->line(0), $this->line(1)];
        $new = ['sku_id' => 99, 'description' => 'Example other'];
        $sentence = 'The line "Example other" sits where the line "Example line 1" was signed, but its product is different. To change a product, remove the line and add the new one at a position that none of the signed lines has.';
        $this->assertSame($sentence, $this->assertRefuses('change_order_position_reused', $was, [$this->line(0), $this->line(1, $new)], 'sku_id')->reason);
        $diff = $this->diff($was, [$this->line(0), $this->line(2, $new)]);
        $this->assertSame([['Example line 1', 'Removed line'], ['Example other', 'Added line']], array_map(fn (array $row) => [$row[0], $row[1]], $this->rows($diff)));
    }

    /** That is not enough when another line without a product changes too: that line then refuses as itself. Reworded on its own, it goes through. */
    public function test_a_new_product_beside_another_reworded_line_without_a_product_refuses_for_that_line(): void
    {
        $none = fn (int $position, string $description) => $this->line($position, ['sku_id' => null, 'description' => $description]);
        $was = [$none(0, 'Example a'), $none(1, 'Example b')];
        $new = $this->line(2);
        $refusal = $this->assertRefuses('change_order_null_product_ambiguous', $was, [$none(1, 'Example reworded'), $new]);
        $this->assertSame('The line "Example b" has no product, and neither does another line that could not be matched, so it is not certain which line became which.', $refusal->reason);
        $this->assertCounts(0, 1, 1, $this->diff($was, [$none(1, 'Example b'), $new]));
        $this->assertCounts(1, 0, 0, $this->diff($was, [$none(0, 'Example a'), $none(1, 'Example reworded')]));
    }

    public function test_lines_without_a_product_match_by_position_only_when_each_side_has_one_left_over(): void
    {
        $none = fn (int $position, string $description) => $this->line($position, ['sku_id' => null, 'description' => $description]);
        $this->assertCounts(1, 0, 0, $this->diff([$none(0, 'Example')], [$none(0, 'Example reworded')]));
        $this->assertCounts(1, 0, 0, $this->diff([$none(0, 'Example'), $none(1, 'Example kept')], [$none(0, 'Example reworded'), $none(1, 'Example kept')]));
        $two = [$none(0, 'Example a'), $none(1, 'Example b')];
        $this->assertRefuses('change_order_null_product_ambiguous', $two, [$none(0, 'Example c'), $none(1, 'Example d')]);
        $this->assertRefuses('change_order_null_product_ambiguous', $two, [$none(0, 'Example c')]);
        $this->assertRefuses('change_order_null_product_ambiguous', [$none(0, 'Example c')], $two);
    }

    public function test_the_rebuild_refuses_a_diff_that_misses_any_difference(): void
    {
        $service = new ChangeOrderDiff;
        $was = [$this->line(0), $this->line(1)];
        $empty = $service->compare($was, $was);
        foreach ([['source' => 'staff'], ['future_key' => 'x'], ['description' => 'Example reworded'], ['sort_order' => 4], ['term' => 'Example'], ['fixed_quantity' => '9.00']] as $change) {
            $this->assertIncomplete($was, $empty, [$this->line(0, $change), $this->line(1)]);
        }
        // Every line is read, not only the first.
        $this->assertIncomplete($was, $empty, [$this->line(0), $this->line(1, ['unit_price' => '46.00'])]);
        // A value that only the signed line has.
        $this->assertIncomplete([$this->line(0, ['future_key' => 'x']), $this->line(1)], $empty, $was);
        $this->assertIncomplete($was, $empty, [$this->line(0)]);
        $this->assertIncomplete($was, $empty, array_reverse($was));
        $service->assertRebuilds($was, $empty, $was);
    }

    private function assertIncomplete(array $was, array $diff, array $becomes): void
    {
        try {
            (new ChangeOrderDiff)->assertRebuilds($was, $diff, $becomes);
        } catch (ChangeOrderRefused $refusal) {
            $this->assertSame('change_order_diff_incomplete', $refusal->getMessage());

            return;
        }
        $this->fail('An incomplete diff was accepted');
    }
}
