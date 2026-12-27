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
        if (! QuantityType::from($line['quantity_type'])->isDynamic()) {
            $values['fixed_quantity'] = $line['fixed_quantity'];
        }

        return $values;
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
