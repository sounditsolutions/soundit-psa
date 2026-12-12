<?php

namespace App\Enums;

/**
 * How a line's own tier list prices a quantity. The same list of
 * `[up_to, unit_price]` tiers means different money under each mode:
 *
 *   Graduated: each band bills only the units inside it at its own rate
 *              (TieredPricing::breakdown). 4 units over 1@144, 2-4@96 = 432.
 *   Volume:    the whole quantity bills at the rate of the first tier that
 *              covers it (TieredPricing::volume). 4 units = 4 x 96 = 384.
 *
 * Only meaningful on a line that has tiers. An untiered line ignores its mode:
 * it bills at the flat unit price, or by its SKU's volume rate card when it is
 * a Backup Storage (GB) line on a SKU that has one. Graduated is the default and the only model before this enum.
 */
enum PricingMode: string
{
    case Graduated = 'graduated';
    case Volume = 'volume';

    public function label(): string
    {
        return match ($this) {
            self::Graduated => 'Graduated',
            self::Volume => 'Volume',
        };
    }

    /** Null or an unknown stored value reads as Graduated, the historical model. */
    public static function fromStored(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return is_string($value) ? (self::tryFrom($value) ?? self::Graduated) : self::Graduated;
    }
}
