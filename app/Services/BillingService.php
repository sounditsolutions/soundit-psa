<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PersonType;
use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Setting;
use App\Support\PricingModelOverride;
use App\Support\TieredPricing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BillingService
{
    /**
     * Resolve the quantity for a profile line.
     * When a contract has assignments, counts are contract-scoped.
     * Falls back to client-wide for contracts with no assignments.
     *
     * A Fixed line bills its stored quantity, and a stored 0 bills 0: the line
     * stays on the invoice as a zero row and never counts towards
     * skip_zero_invoices' "something to bill". Only a missing value (null)
     * defaults to 1. A stored fraction is rounded down by the int cast (0.5
     * bills 0, 2.5 bills 2); none existed in production when this landed.
     *
     * Licence-type SETS (card peem3qD2, PR3, option B4-a): a Per License Type,
     * Per Reseller License Type or Overage line counts a set of licence types,
     * and the count is the sum of purchased licence quantity across the set,
     * the same unit as for one type. The three array parameters carry the
     * sets (billing passes RecurringInvoiceProfileLine::licenseTypeSet()); a
     * null array falls back to its int parameter as a set of one, so callers
     * that pass one id keep working. An empty set counts 0 (usage, count) or
     * uses 1 as the base, exactly as a null id does.
     *
     * @param  array<int, int>|null  $licenseTypeIds
     * @param  array<int, int>|null  $usageLicenseTypeIds
     * @param  array<int, int>|null  $baseLicenseTypeIds
     */
    public function resolveQuantity(
        QuantityType $type,
        Client $client,
        ?float $fixedQuantity = null,
        ?Contract $contract = null,
        ?int $licenseTypeId = null,
        ?int $usageLicenseTypeId = null,
        ?int $baseLicenseTypeId = null,
        int $includedPerBaseUnit = 0,
        int $overageDivisor = 1,
        ?array $licenseTypeIds = null,
        ?array $usageLicenseTypeIds = null,
        ?array $baseLicenseTypeIds = null,
    ): int {
        if ($type === QuantityType::Fixed) {
            return $fixedQuantity === null ? 1 : max(0, (int) $fixedQuantity);
        }

        $countSet = $licenseTypeIds ?? self::setOfOne($licenseTypeId);
        $usageSet = $usageLicenseTypeIds ?? self::setOfOne($usageLicenseTypeId);
        $baseSet = $baseLicenseTypeIds ?? self::setOfOne($baseLicenseTypeId);

        return match ($type) {
            QuantityType::PerWorkstation => $this->countAssets(
                $client, $contract, $this->getWorkstationTypes(),
            ),

            QuantityType::PerServer => $this->countAssets(
                $client, $contract, $this->getServerTypes(),
            ),

            QuantityType::PerWorkstationAndServer => $this->countAssets(
                $client, $contract, array_merge($this->getWorkstationTypes(), $this->getServerTypes()),
            ),

            QuantityType::PerUser => $this->countPeople($client, $contract),

            QuantityType::PerLicense => $this->countLicenses($client, $contract),

            QuantityType::PerLicenseType => $this->countLicensesByType(
                $client, $contract, $countSet,
            ),

            QuantityType::PerResellerLicenseType => $this->countResellerLicensesByType(
                $client, $countSet,
            ),

            QuantityType::Overage => $this->countOverage(
                $client, $contract, $usageSet, $baseSet,
                $includedPerBaseUnit, $overageDivisor,
            ),

            QuantityType::PerBackupStorageGb => $this->countBackupStorageGb($client, $contract),

            default => 1,
        };
    }

    /**
     * A single legacy id as a set: [id], or [] for null or 0.
     *
     * @return array<int, int>
     */
    private static function setOfOne(?int $id): array
    {
        return $id ? [$id] : [];
    }

    /**
     * Count assets — contract-scoped if contract has assignments, client-wide otherwise.
     */
    private function countAssets(Client $client, ?Contract $contract, array $assetTypes): int
    {
        if ($contract && $contract->assets()->exists()) {
            return $contract->assets()
                ->whereNull('assets.deleted_at')
                ->where('assets.is_active', true)
                ->whereIn('assets.asset_type', $assetTypes)
                ->count();
        }

        return $client->assets()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->whereIn('asset_type', $assetTypes)
            ->count();
    }

    /**
     * Count people — contract-scoped if contract has assignments, client-wide otherwise.
     */
    private function countPeople(Client $client, ?Contract $contract): int
    {
        if ($contract && $contract->people()->exists()) {
            return $contract->people()
                ->whereNull('people.deleted_at')
                ->where('people.is_active', true)
                ->where('people.person_type', PersonType::User->value)
                ->count();
        }

        return $client->people()
            ->where('is_active', true)
            ->billable()
            ->count();
    }

    /**
     * Count all active licenses — contract-scoped if contract has license assignments, client-wide otherwise.
     */
    private function countLicenses(Client $client, ?Contract $contract): int
    {
        if ($contract && $contract->licenses()->exists()) {
            // vendorBillable: vendor-held rows (see License::VENDOR_HELD_STATUSES) are
            // excluded from every billed quantity; NULL vendor_status bills normally.
            return License::vendorBillable($contract->licenses(), 'licenses')
                ->where('licenses.status', 'active')
                ->sum('licenses.quantity');
        }

        return License::vendorBillable($client->licenses())
            ->where('status', 'active')
            ->sum('quantity');
    }

    /**
     * Count active licenses of a set of types — contract-scoped if possible.
     * The sum of purchased quantity across every type in the set; an empty
     * set counts 0. A licence row has one type, so no row is counted twice.
     *
     * $vendorBillableOnly is TRUE at every site that counts seats TO BILL. It is false
     * only where the count is an ALLOWANCE subtracted from a billed quantity (the
     * Overage base), because there the predicate would ADD billing rather than withhold
     * it — see countOverage().
     */
    /** @param  array<int, int>  $licenseTypeIds */
    private function countLicensesByType(Client $client, ?Contract $contract, array $licenseTypeIds, bool $vendorBillableOnly = true): int
    {
        if ($licenseTypeIds === []) {
            return 0;
        }

        if ($contract && $contract->licenses()->exists()) {
            $scoped = $contract->licenses();

            return ($vendorBillableOnly ? License::vendorBillable($scoped, 'licenses') : $scoped)
                ->where('licenses.status', 'active')
                ->whereIn('licenses.license_type_id', $licenseTypeIds)
                ->sum('licenses.quantity');
        }

        $clientWide = $client->licenses();

        return ($vendorBillableOnly ? License::vendorBillable($clientWide) : $clientWide)
            ->where('status', 'active')
            ->whereIn('license_type_id', $licenseTypeIds)
            ->sum('quantity');
    }

    /**
     * Count active licenses of a set of types across all reseller children (not contract-scoped).
     *
     * @param  array<int, int>  $licenseTypeIds
     */
    private function countResellerLicensesByType(Client $client, array $licenseTypeIds): int
    {
        if ($licenseTypeIds === []) {
            return 0;
        }

        $childIds = Client::where('reseller_id', $client->id)
            ->operational()
            ->pluck('id');

        if ($childIds->isEmpty()) {
            return 0;
        }

        // Raw query builder — no Eloquent scope reaches this site, which is why the
        // vendor-billable predicate is a static helper applied explicitly here.
        return (int) License::vendorBillable(DB::table('licenses'))
            ->whereIn('client_id', $childIds)
            ->where('status', 'active')
            ->whereIn('license_type_id', $licenseTypeIds)
            ->sum('quantity');
    }

    /**
     * Count overage: usage above what's included per base unit.
     *
     * Formula: max(0, ceil((usage - base × includedPerBase) / divisor))
     * Usage and base are each the sum across their licence-type set.
     *
     * @param  array<int, int>  $usageLicenseTypeIds
     * @param  array<int, int>  $baseLicenseTypeIds
     */
    private function countOverage(
        Client $client,
        ?Contract $contract,
        array $usageLicenseTypeIds,
        array $baseLicenseTypeIds,
        int $includedPerBaseUnit,
        int $overageDivisor,
    ): int {
        if ($usageLicenseTypeIds === []) {
            return 0;
        }

        $usage = $this->countLicensesByType($client, $contract, $usageLicenseTypeIds);

        // The BASE count is an included ALLOWANCE, not a billed quantity: it is subtracted
        // from usage below. Applying the vendor-held predicate here would drop a held base
        // row out of $base, shrink $included, and ENLARGE the overage line — so a vendor
        // suspending the base subscription would INCREASE what the client is charged. The
        // guard exists to withhold billing, never to add it, so base counts every
        // PSA-active row regardless of vendor_status; only the usage side carries the
        // predicate.
        $base = $baseLicenseTypeIds !== []
            ? $this->countLicensesByType($client, $contract, $baseLicenseTypeIds, vendorBillableOnly: false)
            : 1;

        $included = $base * $includedPerBaseUnit;
        $overageRaw = max(0, $usage - $included);
        $divisor = max(1, $overageDivisor);

        return (int) ceil($overageRaw / $divisor);
    }

    /**
     * Total backup cloud storage in whole GB — contract-scoped if the contract
     * has asset assignments, client-wide otherwise. Summed from the
     * `backup_cloud_bytes` populated on assets by backup vendor syncs, then
     * converted bytes → GB with the same binary rounding the vendor sync uses
     * for the `cloud_usage_gb` license type, so the two stay consistent.
     */
    private function countBackupStorageGb(Client $client, ?Contract $contract): int
    {
        $bytes = ($contract && $contract->assets()->exists())
            ? (int) $contract->assets()
                ->whereNull('assets.deleted_at')
                ->where('assets.is_active', true)
                ->sum('assets.backup_cloud_bytes')
            : (int) $client->assets()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->sum('backup_cloud_bytes');

        return (int) round($bytes / (1024 ** 3));
    }

    /**
     * Resolve the single unit price for a line that is NOT graduated.
     *
     * Backup-storage lines whose SKU carries a tier rate card use VOLUME
     * pricing — the whole quantity is billed at the one tier rate that covers
     * the measured GB ({@see \App\Models\Sku::priceForStorageGb()}). Everything
     * else (and backup lines without tiers) bills at the flat line unit price.
     *
     * Only ever reached from priceLineSegments(), and only when the line has no
     * graduated bands of its own — see the precedence rule there.
     */
    private function resolveUnitPrice(RecurringInvoiceProfileLine $line, int $quantity): float
    {
        if ($line->quantity_type === QuantityType::PerBackupStorageGb && $line->sku) {
            $tierPrice = $line->sku->priceForStorageGb($quantity);
            if ($tierPrice !== null) {
                return $tierPrice;
            }
        }

        return (float) $line->unit_price;
    }

    /**
     * Break a profile line into one or more priced segments — the single seam
     * where a (line, quantity) turns into money.
     *
     * Two *different* pricing models can apply to a line, and both are
     * legitimate. They are resolved here, in this order:
     *
     *   1. LINE TIERS — `pricing_tiers` on the profile line, valid with any
     *      quantity type, read under the line's `pricing_mode`
     *      ({@see \App\Enums\PricingMode}):
     *      a. GRADUATED (the default) — tax-bracket pricing: the quantity is
     *         split into bands and each band bills at its own rate. Yields one
     *         segment per consumed band. {@see \App\Support\TieredPricing::breakdown()}
     *      b. VOLUME — the whole quantity bills at the rate of the one tier
     *         that covers it. Yields one segment, with no band label: the
     *         client reads "Users Gold, 4 x 96.00" (Charlie, Q3 "plain").
     *         {@see \App\Support\TieredPricing::volume()}
     *   2. SKU VOLUME — `backup_storage_tiers` on the line's SKU, backup-storage
     *      lines only. The whole quantity bills at the single rate whose bound
     *      covers it. Yields one segment. {@see \App\Models\Sku::priceForStorageGb()}
     *   3. FLAT — the line's `unit_price`. Yields one segment.
     *
     * The line's own tiers win over the SKU card, in either mode, because they
     * are the more specific configuration: they are set on *this line*, while
     * the SKU's volume card is inherited from the product. The SKU's pricing method is a DEFAULT, not a constraint — the
     * same precedence every other override on the line-generation path follows
     * (`unit_cost_override ?? sku->unit_cost`, `prepaid_time_override ??
     * sku->prepaid_time_minutes`). The alternative fails worse: a SKU rate card
     * silently overriding bands the operator explicitly put on the line would
     * bill a pricing model nobody configured.
     *
     * The override is a supported configuration, but never a silent one
     * ({@see \App\Support\PricingModelOverride}): the profile form, the profile
     * page, the SKU tiers editor, and the invoice preview all state which card
     * applies, and the invoice line's `quantity_source` names it in the audit
     * record. The log below is the runtime's own breadcrumb of the same fact.
     *
     * Every segment carries `amount = round(quantity × unit_price, 2)`,
     * whichever model priced it, so that invariant holds for every invoice line
     * we emit. Both push paths depend on it: Stripe derives a taxable line's
     * charge from quantity × unit_amount and ignores our `amount` entirely,
     * and QBO reconciles `Amount` against `Qty × UnitPrice`. Splitting a line
     * into bands cannot lose a cent, because resolveQuantity() only ever
     * returns whole units and an integer times a 2-dp price is already exact to
     * the cent (TieredPricing::normalize() guarantees the 2 dp).
     *
     * A zero quantity yields a single zero-unit segment (record of coverage).
     *
     * @return array<int, array{quantity: int, unit_price: float, amount: float, label: ?string}>
     */
    private function priceLineSegments(RecurringInvoiceProfileLine $line, int $quantity): array
    {
        $tiers = $line->pricingTiers();

        // Untiered: one segment, priced by the SKU's volume rate card or flat.
        if ($tiers === []) {
            $unitPrice = $this->resolveUnitPrice($line, $quantity);

            return [[
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'amount' => round($quantity * $unitPrice, 2),
                'label' => null,
            ]];
        }

        $mode = $line->pricingMode();

        // Both cards in play: the line's own tiers (graduated or volume)
        // override the SKU's volume card. A supported, operator-visible
        // configuration — info, not a warning — but the runtime still records
        // which card won.
        if (PricingModelOverride::onLine($line)) {
            Log::info('[Billing] Profile line {line} prices with its own {mode} tiers, overriding its SKU\'s volume rate card (line pricing wins over the SKU default).', [
                'line' => $line->id,
                'mode' => $mode->value,
                'profile_id' => $line->profile_id,
                'sku_id' => $line->sku_id,
            ]);
        }

        // Volume: one segment, the whole quantity at the covering tier's rate.
        // No band label — the client-facing description stays the line's own
        // (Charlie, Q3 "plain"); the staff-only audit text names the tier.
        if ($mode === PricingMode::Volume) {
            return array_map(fn (array $segment) => [
                'quantity' => $segment['quantity'],
                'unit_price' => $segment['unit_price'],
                'amount' => round($segment['quantity'] * $segment['unit_price'], 2),
                'label' => null,
            ], TieredPricing::volume($tiers, $quantity));
        }

        // The client reads these band labels on the invoice, so name what is
        // being counted where the quantity type knows ("1–100 GB", "1–3
        // workstations"); "units" only where it genuinely does not.
        $noun = $line->quantity_type->unitNoun();

        $rows = [];

        foreach (TieredPricing::breakdown($tiers, $quantity) as $segment) {
            $rows[] = [
                'quantity' => $segment['quantity'],
                'unit_price' => $segment['unit_price'],
                'amount' => round($segment['quantity'] * $segment['unit_price'], 2),
                // Annotate the band range onto the invoice line description.
                // Skipped for the zero-quantity placeholder segment.
                'label' => $quantity > 0
                    ? "{$segment['from']}\u{2013}{$segment['to']} {$noun} @ \$".number_format($segment['unit_price'], 2)
                    : null,
            ];
        }

        return $rows;
    }

    public function generateInvoicesForDueProfiles(): array
    {
        $profiles = RecurringInvoiceProfile::due()->with(['contract.client', 'lines'])->get();
        $results = [];

        foreach ($profiles as $profile) {
            try {
                $result = $this->generateInvoice($profile);
                $results[] = array_merge($result, [
                    'client' => $profile->contract->client->name,
                    'profile' => $profile->name,
                ]);
            } catch (\Throwable $e) {
                Log::error("Failed to generate invoice for profile {$profile->id}: {$e->getMessage()}", [
                    'profile_id' => $profile->id,
                    'contract_id' => $profile->contract_id,
                    'exception' => $e,
                ]);
                try {
                    app(NotificationService::class)->notifyInvoiceGenerationFailed($profile, $e->getMessage());
                } catch (\Throwable $notifyError) {
                    Log::warning("[Billing] Failed to send generation failure notification: {$notifyError->getMessage()}");
                }
                $results[] = [
                    'status' => 'error',
                    'client' => $profile->contract->client->name ?? 'Unknown',
                    'profile' => $profile->name,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Generate an invoice for a recurring profile.
     *
     * The invoice is dated by the next_run_date the caller read, never by the one
     * read under the lock: a second run that waited for the first would otherwise
     * bill the next period early.
     *
     * Returns: ['status' => 'created'|'skipped', 'invoice' => ?Invoice, 'reason' => ?string]
     * with reason 'exists', 'profile_changed' or 'nothing_to_bill' when skipped.
     */
    public function generateInvoice(RecurringInvoiceProfile $profile): array
    {
        $invoiceDate = $profile->next_run_date;
        $wasActive = $profile->is_active;

        return DB::transaction(function () use ($profile, $invoiceDate, $wasActive) {
            $contract = $this->lockForRun($profile);
            $client = $contract->client;

            // Idempotency check — includes soft-deleted (voided) invoices
            $exists = Invoice::withTrashed()
                ->where('profile_id', $profile->id)
                ->where('invoice_date', $invoiceDate)
                ->exists();

            if ($exists) {
                return ['status' => 'skipped', 'invoice' => null, 'reason' => 'exists'];
            }

            // Moved to another date or contract, or switched off, since the caller read it.
            if (! $profile->next_run_date->isSameDay($invoiceDate)
                || (int) $profile->contract_id !== (int) $contract->id
                || ($wasActive && ! $profile->is_active)) {
                Log::warning('[Billing] Skipped profile {id}: its date, contract or active flag is not the one this run was given', ['id' => $profile->id]);

                return ['status' => 'skipped', 'invoice' => null, 'reason' => 'profile_changed'];
            }

            // Phase 1: Compute all line data in memory (no DB writes yet)
            $lineData = [];
            $subtotal = 0;
            $totalCost = 0;
            $hasNonZeroQty = false;
            $sortOrder = 0;

            foreach ($profile->lines as $line) {
                $quantity = $this->resolveQuantity(
                    $line->quantity_type, $client, $line->fixed_quantity, $contract,
                    $line->license_type_id,
                    $line->usage_license_type_id, $line->base_license_type_id,
                    $line->included_per_base_unit ?? 0, $line->overage_divisor ?? 1,
                    licenseTypeIds: $line->licenseTypeSet('count'),
                    usageLicenseTypeIds: $line->licenseTypeSet('usage'),
                    baseLicenseTypeIds: $line->licenseTypeSet('base'),
                );

                if ($quantity > 0) {
                    $hasNonZeroQty = true;
                }

                $unitCost = (float) ($line->unit_cost_override ?? $line->sku?->unit_cost ?? 0);
                $prepaidMinutesPerUnit = $line->prepaid_time_override ?? $line->sku?->prepaid_time_minutes;

                $quantitySource = $this->buildQuantitySource(
                    $line->quantity_type, $quantity, $invoiceDate, $contract,
                    $line->licenseTypeSet('count'), $line,
                );

                // Flat and volume-priced lines yield one segment; graduated
                // lines expand into one invoice line per consumed band.
                foreach ($this->priceLineSegments($line, $quantity) as $segment) {
                    $segQty = $segment['quantity'];
                    $amount = $segment['amount'];
                    $subtotal += $amount;

                    $costAmount = round($segQty * $unitCost, 2);
                    $totalCost += $costAmount;

                    // A zero row carries no prepaid time (null), never "0 minutes".
                    $prepaidTimeMinutes = $segQty > 0 && $prepaidMinutesPerUnit ? (int) ($segQty * $prepaidMinutesPerUnit) : null;

                    $description = $segment['label'] !== null
                        ? $line->description." ({$segment['label']})"
                        : $line->description;

                    $lineData[] = [
                        'sku_id' => $line->sku_id,
                        'description' => $description,
                        'quantity' => $segQty,
                        'unit_price' => $segment['unit_price'],
                        'unit_cost' => $unitCost,
                        'amount' => $amount,
                        'cost_amount' => $costAmount,
                        'prepaid_time_minutes' => $prepaidTimeMinutes,
                        'quantity_source' => $quantitySource,
                        'is_taxable' => $line->is_taxable,
                        'qbo_item_ref' => $line->sku?->qbo_item_id,
                        // A running counter, NOT $line->sort_order: expanding one
                        // profile line into several bands would otherwise emit
                        // invoice lines that tie on sort_order, and both QBO push
                        // (buildQboInvoice) and QBO readback (syncLineItemsFromQbo)
                        // pair lines up by their sort_order *position*. A tie makes
                        // that order DB-dependent, so a readback could write one
                        // band's amounts onto another band's row. Profile lines are
                        // already iterated in sort_order (see the lines() relation),
                        // so this preserves their order and breaks ties by band.
                        'sort_order' => $sortOrder++,
                    ];
                }
            }

            // Phase 2: Check if invoice should be skipped (nothing to bill)
            // Skip when: no lines OR all lines resolved to 0 qty
            // Do NOT skip: lines with qty >= 1 at $0 price (record of coverage)
            if ($profile->shouldSkipZeroInvoices() && (empty($lineData) || ! $hasNonZeroQty)) {
                Log::warning('[Billing] Skipped empty invoice for profile {id} ({name})', [
                    'id' => $profile->id,
                    'name' => $profile->name,
                ]);

                // Advance next_run_date even when skipping
                $this->advanceNextRunDate($profile, $invoiceDate);

                return ['status' => 'skipped', 'invoice' => null, 'reason' => 'nothing_to_bill'];
            }

            // Phase 3: Create the invoice and write lines
            $invoiceNumber = $this->nextInvoiceNumber();

            for ($attempt = 0; ; $attempt++) {
                try {
                    $invoice = Invoice::create([
                        'client_id' => $client->id,
                        'contract_id' => $contract->id,
                        'profile_id' => $profile->id,
                        'invoice_number' => $invoiceNumber,
                        'invoice_date' => $invoiceDate,
                        'due_date' => $invoiceDate->copy()->addDays($profile->payment_terms_days),
                        'status' => InvoiceStatus::Draft,
                    ]);
                    break;
                } catch (QueryException $e) {
                    if ($attempt < 1 && $e->errorInfo[1] == 1062) {
                        Log::warning("Invoice number {$invoiceNumber} collision, retrying", [
                            'profile_id' => $profile->id,
                        ]);
                        $invoiceNumber = $this->nextInvoiceNumber();

                        continue;
                    }
                    throw $e;
                }
            }

            foreach ($lineData as $data) {
                InvoiceLine::create(array_merge(['invoice_id' => $invoice->id], $data));
            }

            $invoice->update([
                'subtotal' => $subtotal,
                'total' => $subtotal,
                'total_cost' => $totalCost,
                'margin' => round($subtotal - $totalCost, 2),
            ]);

            $this->advanceNextRunDate($profile, $invoiceDate);

            return ['status' => 'created', 'invoice' => $invoice, 'reason' => null];
        });
    }

    /**
     * Lock the contract, the profile and its lines, and put what was read under
     * the locks on the caller's profile. The invoice is priced from these lines,
     * so no other transaction can change them between the pricing and the run stamp.
     *
     * Order: contract, profile, lines, as BillingApplyOnSign takes them. The
     * contract comes first because inserting the invoice locks its row anyway,
     * through the foreign key. Nothing may be read without a lock before these
     * three: on MariaDB the first read without a lock fixes what every later read
     * without a lock sees, and the check for an existing invoice is one of those.
     */
    private function lockForRun(RecurringInvoiceProfile $profile): Contract
    {
        $contract = Contract::query()->lockForUpdate()->findOrFail($profile->contract_id);
        $locked = RecurringInvoiceProfile::query()->lockForUpdate()->findOrFail($profile->id);
        $lines = $locked->lines()->lockForUpdate()->get();

        $lines->load(['sku.backupStorageTiers', 'licenseTypeSetRows']);
        $profile->setRawAttributes($locked->getAttributes(), true);
        $profile->setRelation('contract', $contract);
        $profile->setRelation('lines', $lines);

        return $contract;
    }

    private function advanceNextRunDate(RecurringInvoiceProfile $profile, $invoiceDate): void
    {
        $profile->update([
            'next_run_date' => $profile->billing_period->advance($invoiceDate),
            'last_run_date' => today(),
        ]);
    }

    public function previewInvoice(RecurringInvoiceProfile $profile): array
    {
        $profile->loadMissing(['contract.client', 'lines.sku.backupStorageTiers', 'lines.licenseTypeSetRows']);
        $contract = $profile->contract;
        $client = $contract->client;
        $invoiceDate = $profile->next_run_date ?? today();

        $lines = [];
        $subtotal = 0;
        $totalPrepaidMinutes = 0;
        $hasNonZeroQty = false;

        foreach ($profile->lines as $line) {
            $quantity = $this->resolveQuantity(
                $line->quantity_type, $client, $line->fixed_quantity, $contract,
                $line->license_type_id,
                $line->usage_license_type_id, $line->base_license_type_id,
                $line->included_per_base_unit ?? 0, $line->overage_divisor ?? 1,
                licenseTypeIds: $line->licenseTypeSet('count'),
                usageLicenseTypeIds: $line->licenseTypeSet('usage'),
                baseLicenseTypeIds: $line->licenseTypeSet('base'),
            );

            if ($quantity > 0) {
                $hasNonZeroQty = true;
            }

            $prepaidMinutesPerUnit = $line->prepaid_time_override ?? $line->sku?->prepaid_time_minutes;
            $quantityTypeLabel = $line->quantity_type->label();
            $quantitySource = $this->buildQuantitySource(
                $line->quantity_type, $quantity, $invoiceDate, $contract,
                $line->licenseTypeSet('count'), $line,
            );

            // Mirror generateInvoice(): graduated lines preview as one row per band.
            foreach ($this->priceLineSegments($line, $quantity) as $segment) {
                $segQty = $segment['quantity'];
                $amount = $segment['amount'];
                $subtotal += $amount;

                $prepaidTimeMinutes = $segQty > 0 && $prepaidMinutesPerUnit ? (int) ($segQty * $prepaidMinutesPerUnit) : null;
                if ($prepaidTimeMinutes) {
                    $totalPrepaidMinutes += $prepaidTimeMinutes;
                }

                $description = $segment['label'] !== null
                    ? $line->description." ({$segment['label']})"
                    : $line->description;

                $lines[] = [
                    'description' => $description,
                    'quantity' => $segQty,
                    'unit_price' => $segment['unit_price'],
                    'amount' => $amount,
                    'prepaid_time_minutes' => $prepaidTimeMinutes,
                    'quantity_type' => $quantityTypeLabel,
                    'quantity_source' => $quantitySource,
                ];
            }
        }

        $wouldSkip = $profile->shouldSkipZeroInvoices() && (empty($lines) || ! $hasNonZeroQty);

        return [
            'client' => $client->name,
            'invoice_date' => $invoiceDate->format('Y-m-d'),
            'due_date' => $invoiceDate->copy()->addDays($profile->payment_terms_days)->format('Y-m-d'),
            'lines' => $lines,
            'subtotal' => $subtotal,
            'total_prepaid_minutes' => $totalPrepaidMinutes > 0 ? $totalPrepaidMinutes : null,
            'would_skip' => $wouldSkip,
        ];
    }

    public function nextInvoiceNumber(): string
    {
        $prefix = config('billing.invoice_prefix', 'INV');

        // Floor number from Settings — allows continuing from prior system's numbering
        $floorNumber = (int) Setting::getValue('billing_invoice_next_number', 0);

        $last = Invoice::withTrashed()
            ->where('invoice_number', 'like', "{$prefix}-%")
            ->orderByRaw('CAST(SUBSTRING(invoice_number, ?) AS UNSIGNED) DESC', [strlen($prefix) + 2])
            ->value('invoice_number');

        $next = 1;
        if ($last && preg_match('/(\d+)$/', $last, $matches)) {
            $next = (int) $matches[1] + 1;
        }

        // Use whichever is higher: the DB sequence or the configured floor
        $next = max($next, $floorNumber);

        return sprintf('%s-%05d', $prefix, $next);
    }

    /**
     * The audit snapshot stored on each generated invoice line: how the quantity
     * was measured, and which rate card actually priced it.
     *
     * The two halves are independent, and either can be empty:
     *
     *  - A Fixed line records no *quantity* source. The operator typed the
     *    number; there is nothing to audit about how much.
     *  - A flat line records no *pricing* marker. There is no rate card to name.
     *
     * A Fixed + graduated line therefore still gets a quantity_source — just the
     * pricing half. It has to: Fixed + graduated is the commonest graduated
     * config there is ("first 10 @ $10, the rest @ $8" on a typed quantity), and
     * an audit record silent about the model that priced it is the exact failure
     * this feature is supposed to prevent. Only a plain flat Fixed line records
     * nothing at all — unchanged from before graduated pricing existed.
     */
    /** @param  array<int, int>  $licenseTypeIds  the line's count set */
    private function buildQuantitySource(
        QuantityType $type,
        int $quantity,
        $date,
        ?Contract $contract = null,
        array $licenseTypeIds = [],
        ?RecurringInvoiceProfileLine $line = null,
    ): ?string {
        $source = $this->describeQuantity($type, $quantity, $date, $contract, $licenseTypeIds, $line);
        $pricing = $this->describePricing($line, $quantity);

        if ($source === null) {
            return $pricing === '' ? null : ltrim($pricing);
        }

        return $source.$pricing;
    }

    /**
     * Name the rate card that actually priced the line, so the stored audit
     * record can never claim a rate that was not applied. Empty for plain flat
     * pricing. Mirrors the precedence in priceLineSegments() — if it did not,
     * a graduated backup-storage line would be annotated with the volume tier
     * rate its own bands overrode, or a volume-mode line with bands it never
     * used. Staff-only: this text is the audit record, never the client's line.
     */
    private function describePricing(?RecurringInvoiceProfileLine $line, int $quantity): string
    {
        if (! $line) {
            return '';
        }

        $tiers = $line->pricingTiers();
        if ($tiers !== [] && $line->pricingMode() === PricingMode::Volume) {
            // Staff-only audit text: which model, how many tiers, and the one
            // rate the whole quantity billed at. Never on the client's line.
            $rate = TieredPricing::volume($tiers, $quantity)[0]['unit_price'];

            return sprintf(' [volume: %d %s, $%.2f/unit]', count($tiers), count($tiers) === 1 ? 'tier' : 'tiers', $rate);
        }
        if ($tiers !== []) {
            return ' [graduated: '.count($tiers).' bands]';
        }

        if ($line->quantity_type === QuantityType::PerBackupStorageGb) {
            $tierPrice = $line->sku?->priceForStorageGb($quantity);
            if ($tierPrice !== null) {
                return sprintf(' [volume tier rate $%.2f/GB]', $tierPrice);
            }
        }

        return '';
    }

    /**
     * The quantity half of the audit text. A licence-type set of two or more
     * types also prints the per-type breakdown of the summed purchased
     * quantity, e.g. "13 per license type set {TypeA:8, TypeB:5}", so staff
     * can see a seat counted under two types (option B4-a counts it twice).
     * A set of one (or none) prints exactly the text it printed before sets.
     *
     * @param  array<int, int>  $licenseTypeIds  the line's count set
     */
    private function describeQuantity(
        QuantityType $type,
        int $quantity,
        $date,
        ?Contract $contract = null,
        array $licenseTypeIds = [],
        ?RecurringInvoiceProfileLine $line = null,
    ): ?string {
        if ($type === QuantityType::Fixed) {
            return null;
        }

        $dateStr = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : $date;
        $scope = $contract ? 'contract' : 'client';

        // Overage gets a detailed breakdown
        if ($type === QuantityType::Overage && $line) {
            $client = $contract?->client ?? $line->profile?->contract?->client;
            $usageSet = $line->licenseTypeSet('usage');
            $baseSet = $line->licenseTypeSet('base');
            $usage = $client ? $this->countLicensesByType($client, $contract, $usageSet) : 0;
            // Same base count as countOverage(): an included ALLOWANCE, not a billed quantity,
            // so it counts every PSA-active row regardless of vendor_status. The two sites are a
            // matched pair — if this one applied the predicate and the resolver did not, the
            // stored quantity_source would contradict the quantity it documents (and would report
            // zero base seats for a vendor-held base subscription).
            $base = $baseSet !== []
                ? ($client ? $this->countLicensesByType($client, $contract, $baseSet, vendorBillableOnly: false) : 1)
                : 1;
            $includedPer = $line->included_per_base_unit ?? 0;
            $divisor = max(1, $line->overage_divisor ?? 1);
            $included = $base * $includedPer;
            $raw = max(0, $usage - $included);

            $usageBreakdown = $client ? $this->setBreakdown($usageSet, fn (array $one) => $this->countLicensesByType($client, $contract, $one)) : '';
            $baseBreakdown = $client ? $this->setBreakdown($baseSet, fn (array $one) => $this->countLicensesByType($client, $contract, $one, vendorBillableOnly: false)) : '';

            $source = "{$quantity} overage ({$usage} usage{$usageBreakdown} - {$base} base{$baseBreakdown} × {$includedPer} included = {$raw} raw / {$divisor} divisor, {$scope}-scoped) as of {$dateStr}";

            // Staleness over the whole usage set: the oldest sync among its rows.
            $staleHours = $this->getLicenseStalenessHours($contract, $usageSet);
            if ($staleHours !== null && $staleHours > 48) {
                $source .= " [STALE: license data is {$staleHours}h old]";
                Log::warning("[Billing] Stale license data ({$staleHours}h) used for overage resolution", [
                    'contract_id' => $contract?->id,
                    'usage_license_type_ids' => $usageSet,
                    'quantity' => $quantity,
                ]);
            }

            return $source;
        }

        // Reseller license type gets its own format with child client count
        if ($type === QuantityType::PerResellerLicenseType) {
            $client = $contract?->client ?? $line?->profile?->contract?->client;
            $childCount = $client
                ? Client::where('reseller_id', $client->id)->operational()->count()
                : 0;

            $breakdown = $client ? $this->setBreakdown($licenseTypeIds, fn (array $one) => $this->countResellerLicensesByType($client, $one)) : '';
            $setWord = $breakdown !== '' ? ' set' : '';

            $source = "{$quantity} per reseller license type{$setWord}{$breakdown} (across {$childCount} child clients) as of {$dateStr}";

            $staleHours = $this->getResellerLicenseStalenessHours($client, $licenseTypeIds);
            if ($staleHours !== null && $staleHours > 48) {
                $source .= " [STALE: license data is {$staleHours}h old]";
                Log::warning("[Billing] Stale license data ({$staleHours}h) used for reseller quantity resolution", [
                    'contract_id' => $contract?->id,
                    'reseller_client_id' => $client?->id,
                    'license_type_ids' => $licenseTypeIds,
                    'quantity' => $quantity,
                ]);
            }

            return $source;
        }

        // Backup storage records the measured GB. The rate that priced it is
        // appended by describePricing() — the SKU's volume card only applies
        // when the line has no tiers of its own (graduated or volume).
        if ($type === QuantityType::PerBackupStorageGb) {
            return "{$quantity} GB backup storage ({$scope}-scoped) as of {$dateStr}";
        }

        $label = strtolower($type->label());
        if ($type === QuantityType::PerLicenseType) {
            $client = $contract?->client ?? $line?->profile?->contract?->client;
            $breakdown = $client ? $this->setBreakdown($licenseTypeIds, fn (array $one) => $this->countLicensesByType($client, $contract, $one)) : '';
            if ($breakdown !== '') {
                $label .= ' set'.$breakdown;
            }
        }
        $source = "{$quantity} {$label} ({$scope}-scoped) as of {$dateStr}";

        // Staleness warning for license-based quantities
        if ($type === QuantityType::PerLicense || $type === QuantityType::PerLicenseType) {
            $staleHours = $this->getLicenseStalenessHours($contract, $licenseTypeIds);
            if ($staleHours !== null && $staleHours > 48) {
                $source .= " [STALE: license data is {$staleHours}h old]";
                Log::warning("[Billing] Stale license data ({$staleHours}h) used for quantity resolution", [
                    'contract_id' => $contract?->id,
                    'license_type_ids' => $licenseTypeIds,
                    'quantity' => $quantity,
                ]);
            }
        }

        return $source;
    }

    /**
     * The per-type breakdown of a set of two or more licence types, as
     * " {TypeA:8, TypeB:5}", each figure counted by $count on that one type
     * with the same predicate as the summed quantity, so the figures add up
     * to it. A set of one or none returns '' (the text before sets).
     *
     * @param  array<int, int>  $licenseTypeIds
     * @param  callable(array<int, int>): int  $count
     */
    private function setBreakdown(array $licenseTypeIds, callable $count): string
    {
        if (count($licenseTypeIds) < 2) {
            return '';
        }

        $names = LicenseType::whereIn('id', $licenseTypeIds)->pluck('name', 'id');
        $parts = [];
        foreach ($licenseTypeIds as $id) {
            $parts[] = ($names[$id] ?? "#{$id}").':'.$count([$id]);
        }

        return ' {'.implode(', ', $parts).'}';
    }

    /**
     * Check how old the newest license sync is for this contract/type.
     * Returns hours since last sync, or null if no licenses found.
     */
    /** @param  array<int, int>  $licenseTypeIds  [] = every licence in scope (Per License) */
    private function getLicenseStalenessHours(?Contract $contract, array $licenseTypeIds): ?int
    {
        // Staleness is measured over the same rows the quantity resolvers count, so the
        // vendor-billable predicate applies here too: a held row's synced_at is frozen by
        // design and would otherwise flag every resolution as stale.
        $query = $contract && $contract->licenses()->exists()
            ? License::vendorBillable($contract->licenses(), 'licenses')->where('licenses.status', 'active')
            : ($contract ? License::vendorBillable($contract->client->licenses())->where('status', 'active') : null);

        if (! $query) {
            return null;
        }

        // A set is as stale as its stalest member: min(synced_at) over all its rows.
        if ($licenseTypeIds !== []) {
            $query->whereIn('license_type_id', $licenseTypeIds);
        }

        $oldestSync = $query->min('synced_at');

        if (! $oldestSync) {
            return null; // Manual licenses have no synced_at — not stale
        }

        // Sign-safe (psa-lqlu): $past->diffInHours(now()) is positive; the now()-first form is
        // NEGATIVE in Carbon 3, reporting negative "hours since sync".
        return (int) \Illuminate\Support\Carbon::parse($oldestSync)->diffInHours(now());
    }

    /**
     * Check how old the newest license sync is across all reseller children for a given type.
     * Returns hours since oldest sync, or null if no synced licenses found.
     */
    /** @param  array<int, int>  $licenseTypeIds */
    private function getResellerLicenseStalenessHours(?Client $client, array $licenseTypeIds): ?int
    {
        if (! $client) {
            return null;
        }

        $childIds = Client::where('reseller_id', $client->id)
            ->operational()
            ->pluck('id');

        if ($childIds->isEmpty()) {
            return null;
        }

        $query = License::vendorBillable(DB::table('licenses'))
            ->whereIn('client_id', $childIds)
            ->where('status', 'active');

        if ($licenseTypeIds !== []) {
            $query->whereIn('license_type_id', $licenseTypeIds);
        }

        $oldestSync = $query->min('synced_at');

        if (! $oldestSync) {
            return null;
        }

        // Sign-safe (psa-lqlu): $past->diffInHours(now()) is positive; the now()-first form is
        // NEGATIVE in Carbon 3, reporting negative "hours since sync".
        return (int) \Illuminate\Support\Carbon::parse($oldestSync)->diffInHours(now());
    }

    /**
     * Get workstation asset types from Settings (falls back to config).
     */
    private function getWorkstationTypes(): array
    {
        $json = Setting::getValue('billing_workstation_types');
        if ($json) {
            $types = json_decode($json, true);
            if (is_array($types) && count($types) > 0) {
                return $types;
            }
        }

        return config('billing.quantity_sources.per_workstation.asset_types', []);
    }

    /**
     * Get server asset types from Settings (falls back to config).
     */
    private function getServerTypes(): array
    {
        $json = Setting::getValue('billing_server_types');
        if ($json) {
            $types = json_decode($json, true);
            if (is_array($types) && count($types) > 0) {
                return $types;
            }
        }

        return config('billing.quantity_sources.per_server.asset_types', []);
    }
}
