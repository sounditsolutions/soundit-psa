<?php

namespace App\Models;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Support\TieredPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringInvoiceProfileLine extends Model
{
    protected $fillable = [
        'halo_id',
        'profile_id',
        'sku_id',
        'license_type_id',
        'usage_license_type_id',
        'base_license_type_id',
        'included_per_base_unit',
        'overage_divisor',
        'description',
        'unit_price',
        'pricing_tiers',
        'pricing_mode',
        'unit_cost_override',
        'prepaid_time_override',
        'quantity_type',
        'fixed_quantity',
        'is_taxable',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'quantity_type' => QuantityType::class,
            'unit_price' => 'decimal:2',
            'pricing_tiers' => 'array',
            'pricing_mode' => PricingMode::class,
            'unit_cost_override' => 'decimal:2',
            'prepaid_time_override' => 'integer',
            'included_per_base_unit' => 'integer',
            'overage_divisor' => 'integer',
            'fixed_quantity' => 'decimal:2',
            'is_taxable' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    // ── Tiered pricing ──

    /**
     * The normalized graduated pricing tiers for this line, or an empty array
     * when the line uses flat unit pricing.
     *
     * @return array<int, array{up_to: int|null, unit_price: float}>
     */
    public function pricingTiers(): array
    {
        return TieredPricing::normalize($this->pricing_tiers ?? []);
    }

    /**
     * Whether this line prices its quantity across graduated tiers rather than
     * a single flat unit price.
     */
    public function isTiered(): bool
    {
        return $this->pricingTiers() !== [];
    }

    /**
     * How this line's own tiers price a quantity. A line created in memory
     * without the column (or a stored value this code does not know) reads as
     * Graduated, the database default and the only model before volume mode.
     * Ignored on an untiered line, which bills at the flat unit price (or by
     * its SKU's volume rate card for a Backup Storage line) whatever this says.
     */
    public function pricingMode(): PricingMode
    {
        // The raw attribute, not the enum cast: the cast throws on a value this
        // code does not know, and billing must never fail on a stored string.
        return PricingMode::fromStored($this->getAttributes()['pricing_mode'] ?? null);
    }

    // ── Relations ──

    public function profile(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoiceProfile::class, 'profile_id');
    }

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class);
    }

    public function licenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class);
    }

    public function usageLicenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class, 'usage_license_type_id');
    }

    public function baseLicenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class, 'base_license_type_id');
    }
}
