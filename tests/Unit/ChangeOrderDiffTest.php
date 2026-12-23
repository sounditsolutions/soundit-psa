<?php

namespace Tests\Unit;

use App\Services\Signing\ChangeOrderDiff;
use App\Services\Signing\ChangeOrderRefused;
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
        // Bands with no price in them are not bands, so the sentence about new bands is not used.
        $refusal = $this->assertRefuses('change_order_field_unsupported', [$this->line(0, $volume)], [$this->line(0, $volume + ['pricing_tiers' => [['up_to' => 10, 'unit_price' => '']]])], 'pricing_tiers');
        $this->assertSame('A change order cannot change the rate bands on the line "Example line 0": the client would not see it in the table of changes.', $refusal->reason);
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
        $start = count($becomes) > count($was) ? 'A change order cannot add the line "Example line 1"' : 'A change order cannot change the '.$name.' on the line "Example line 0"';
        $this->assertSame($start.': the "note" value inside a band has no client wording.', $refusal->reason);
    }

    #[DataProvider('unreadableBands')]
    public function test_bands_that_are_not_a_list_of_bands_refuse(string $field, array $readable, mixed $unreadable): void
    {
        $name = ['pricing_tiers' => 'rate bands', 'sku_volume_tiers' => 'product volume rate card'][$field];
        $good = $this->line(0, [$field => $readable]);
        $bad = $this->line(0, [$field => $unreadable]);
        $why = ': the value is not stored as a list of bands.';

        $added = $this->assertRefuses('change_order_field_unsupported', [$this->line(1)], [$bad, $this->line(1)], $field);
        $this->assertSame('A change order cannot add the line "Example line 0"'.$why, $added->reason);
        foreach ([[$good, $bad], [$bad, $good], [$this->line(0), $bad]] as [$was, $becomes]) {
            $changed = $this->assertRefuses('change_order_field_unsupported', [$was], [$becomes], $field);
            $this->assertSame('A change order cannot change the '.$name.' on the line "Example line 0"'.$why, $changed->reason);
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
            'text instead of a volume card' => ['sku_volume_tiers', [$card], 'x'],
        ];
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
        $notAList = ' cannot be shown, because the value is not stored as a list of bands';
        $note = ' cannot be shown, because the "note" value inside a band has no client wording';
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
            'bands without a price, beside a new flat price' => ['pricing_tiers', [], ['pricing_tiers' => [['up_to' => 10, 'unit_price' => '']], 'unit_price' => '48.00']],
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
        $reversed = array_reverse(self::BANDS);
        $this->assertCounts(1, 0, 0, $this->diff([$was], [array_replace($was, ['pricing_tiers' => $reversed])]));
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

    public function test_a_different_product_at_the_same_position_refuses(): void
    {
        foreach ([[5, 6], [null, 6], [5, null]] as [$old, $new]) {
            $this->assertRefuses('change_order_position_reused', [$this->line(0, ['sku_id' => $old])], [$this->line(0, ['sku_id' => $new])], 'sku_id');
        }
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
