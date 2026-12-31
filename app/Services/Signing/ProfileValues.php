<?php

namespace App\Services\Signing;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Support\TieredPricing;

/**
 * What a frozen line means for its recurring profile line. of() is the only
 * place that decides it: billing writes these values, and the check for hand
 * edits compares the profile with them, so the two cannot disagree.
 */
class ProfileValues
{
    /**
     * The profile columns a frozen line sets, as PHP values. A counted line has
     * no fixed_quantity here: its stored quantity is never written.
     *
     * @return array<string, mixed>
     */
    public static function of(array $line): array
    {
        $values = [
            'description' => (string) $line['description'],
            'unit_price' => $line['unit_price'],
            'pricing_tiers' => $line['pricing_tiers'],
            // As AcceptanceDiff reads it: a line frozen before the column existed has no key and was graduated.
            'pricing_mode' => PricingMode::fromStored($line['pricing_mode'] ?? null)->value,
            'is_taxable' => (bool) $line['is_taxable'],
        ];
        $values = self::signedStoragePrice($line) + $values;
        if (! QuantityType::from($line['quantity_type'])->isDynamic()) {
            $values['fixed_quantity'] = $line['fixed_quantity'];
        }

        return $values;
    }

    /**
     * Billing prices a backup-storage line that has no bands of its own from its
     * product's volume card as it is on the day of the run. So the price that was
     * signed goes onto the line as its own bands, which billing reads first: the
     * frozen card, or, where the line was signed with no card, its flat rate as
     * one band. Volume mode bills the whole quantity at one band's rate, as the
     * card does. unit_price is the first band's, as the profile form stores it.
     * A line signed with neither a card nor a product is left flat: billing has
     * no card to price it from.
     *
     * @return array<string, mixed> empty where the line's own values already say the price
     */
    private static function signedStoragePrice(array $line): array
    {
        if (QuantityType::from($line['quantity_type']) !== QuantityType::PerBackupStorageGb || TieredPricing::normalize($line['pricing_tiers'] ?? []) !== []) {
            return [];
        }
        $card = $line['sku_volume_tiers'] ?? null;
        if (empty($card)) {
            if (($line['sku_id'] ?? null) === null) {
                return [];
            }
            $card = [['up_to_gb' => null, 'unit_price' => $line['unit_price']]];
        }
        $bands = is_array($card) ? TieredPricing::normalize(array_map(
            fn (mixed $tier) => is_array($tier) ? ['up_to' => $tier['up_to_gb'] ?? null, 'unit_price' => $tier['unit_price'] ?? null] : $tier,
            $card,
        )) : [];
        // normalize() drops a tier it cannot use, and the rest would then bill another price than the one signed.
        if ($bands === [] || count($bands) !== count($card)) {
            throw new BillingApplyRefused('frozen_volume_card_unusable');
        }

        return ['unit_price' => $bands[0]['unit_price'], 'pricing_tiers' => $bands, 'pricing_mode' => PricingMode::Volume->value];
    }

    /** The same values as column values for a query-builder update. */
    public static function columns(array $values): array
    {
        if (isset($values['pricing_tiers'])) {
            $values['pricing_tiers'] = json_encode($values['pricing_tiers'], JSON_THROW_ON_ERROR);
        }

        return $values;
    }

    /** A raw profile row with its bands decoded, to compare with of(). */
    public static function ofRow(array $row): array
    {
        if (is_string($row['pricing_tiers'])) {
            $row['pricing_tiers'] = json_decode($row['pricing_tiers'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    /** One value in words for staff. */
    public static function text(string $field, mixed $value): string
    {
        return match (true) {
            $field === 'is_taxable' => $value ? 'yes' : 'no',
            $field === 'pricing_mode' => strtolower(PricingMode::fromStored($value)->label()),
            $value === null, $value === '', $value === [] => 'none',
            is_array($value) => count(TieredPricing::normalize($value)) === count($value)
                ? TemplateMerge::rate(['pricing_tiers' => $value]) : json_encode($value, JSON_THROW_ON_ERROR),
            default => (string) $value,
        };
    }
}
