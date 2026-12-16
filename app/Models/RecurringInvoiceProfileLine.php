<?php

namespace App\Models;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Support\TieredPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringInvoiceProfileLine extends Model
{
    /**
     * The licence-type set roles (card peem3qD2, PR3) and the legacy column
     * each one shadows. count: Per License Type and Per Reseller License Type;
     * usage and base: Overage.
     */
    public const LICENSE_TYPE_SET_COLUMNS = [
        'count' => 'license_type_id',
        'usage' => 'usage_license_type_id',
        'base' => 'base_license_type_id',
    ];

    /** The most types one set may hold (web form and MCP tool). */
    public const MAX_LICENSE_TYPE_SET = 20;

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

    // ── Licence-type sets ──

    /**
     * The licence types this line counts for one role, in the order they were
     * written (the first is the one the legacy column holds).
     *
     * Falls back to [legacy column] (or [] when it is null) when the pivot has
     * no rows for that role, so a line written by a path that has not learned
     * the pivot, or before the backfill, counts exactly what it did before.
     *
     * @return array<int, int>
     */
    public function licenseTypeSet(string $role): array
    {
        $column = self::LICENSE_TYPE_SET_COLUMNS[$role] ?? throw new \InvalidArgumentException("Unknown licence-type set role: {$role}");

        $ids = $this->exists
            ? $this->licenseTypeSetRows
                ->where('role', $role)
                ->pluck('license_type_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];

        if ($ids !== []) {
            return $ids;
        }

        $legacy = $this->getAttribute($column);

        return $legacy ? [(int) $legacy] : [];
    }

    /**
     * The legacy column values for the given sets: each column holds its
     * set's first member, or null for an empty set. Roles not named are left
     * out, so the caller changes only the columns it writes sets for.
     *
     * @param  array<string, array<int, int>>  $sets  role => ids
     * @return array<string, int|null>
     */
    public static function legacyColumnsForSets(array $sets): array
    {
        $columns = [];
        foreach ($sets as $role => $ids) {
            $column = self::LICENSE_TYPE_SET_COLUMNS[$role] ?? throw new \InvalidArgumentException("Unknown licence-type set role: {$role}");
            $columns[$column] = $ids !== [] ? (int) array_values($ids)[0] : null;
        }

        return $columns;
    }

    /**
     * Replace this line's pivot rows for each role named in $sets (a role not
     * named keeps its rows). The caller writes the legacy columns in the same
     * save (legacyColumnsForSets()), so they stay equal to the first member.
     * An empty set deletes the role's rows; the legacy column, null, then
     * reads as the empty set.
     *
     * @param  array<string, array<int, int>>  $sets  role => ids, in order, no repeats
     */
    public function writeLicenseTypeSetRows(array $sets): void
    {
        foreach ($sets as $role => $ids) {
            if (! array_key_exists($role, self::LICENSE_TYPE_SET_COLUMNS)) {
                throw new \InvalidArgumentException("Unknown licence-type set role: {$role}");
            }

            $this->licenseTypeSetRows()->where('role', $role)->delete();
            foreach (array_values($ids) as $id) {
                $this->licenseTypeSetRows()->create(['role' => $role, 'license_type_id' => (int) $id]);
            }
        }

        $this->unsetRelation('licenseTypeSetRows');
    }

    /** Every role's set, as stored and read by billing. @return array<string, array<int, int>> */
    public function licenseTypeSets(): array
    {
        $sets = [];
        foreach (array_keys(self::LICENSE_TYPE_SET_COLUMNS) as $role) {
            $sets[$role] = $this->licenseTypeSet($role);
        }

        return $sets;
    }

    // ── Relations ──

    /** The pivot rows of every licence-type set on this line, in written order. */
    public function licenseTypeSetRows(): HasMany
    {
        return $this->hasMany(RecurringInvoiceProfileLineLicenseType::class, 'profile_line_id')->orderBy('id');
    }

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
