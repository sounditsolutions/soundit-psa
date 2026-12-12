<?php

namespace App\Http\Controllers\Web;

use App\Enums\QuantityType;
use App\Http\Controllers\Controller;
use App\Models\LicenseType;
use App\Models\Sku;
use App\Services\Qbo\QboClient;
use App\Services\Qbo\QboClientException;
use App\Services\Qbo\QboSyncService;
use App\Services\SkuService;
use App\Services\Stripe\StripeClientException;
use App\Services\Stripe\StripeSyncService;
use App\Support\PricingModelOverride;
use App\Support\StripeConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;

class SkuController extends Controller
{
    public function __construct(
        private readonly SkuService $skuService,
    ) {}

    public function index(Request $request)
    {
        $skus = $this->skuService->getList([
            'search' => $request->query('search'),
            'is_active' => $request->query('active', '1') === '1' ? true : ($request->query('active') === 'all' ? null : false),
            'category' => $request->query('category'),
            'quantity_type' => $request->query('quantity_type'),
        ]);

        $categories = Sku::whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return view('skus.index', [
            'skus' => $skus,
            'categories' => $categories,
            'quantityTypes' => QuantityType::cases(),
            'licenseTypes' => LicenseType::active()->orderBy('name')->get(['id', 'name']),
            'search' => $request->query('search'),
            'active' => $request->query('active', '1'),
            'category' => $request->query('category'),
            'quantity_type' => $request->query('quantity_type'),
        ]);
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $request->validate([
            'action' => ['required', 'string', 'in:edit,activate,deactivate'],
        ]);

        // Resolve SKU IDs — either from filter or explicit list
        if ($request->boolean('select_all_filter')) {
            $filters = [
                'search' => $request->input('filter_search'),
                'category' => $request->input('filter_category'),
                'quantity_type' => $request->input('filter_quantity_type'),
                'is_active' => $request->input('filter_active', '1') === '1' ? true : ($request->input('filter_active') === 'all' ? null : false),
            ];

            $skuIds = $this->skuService->buildFilteredQuery($filters)->pluck('skus.id')->all();

            if (empty($skuIds)) {
                return redirect()->route('skus.index')
                    ->with('error', 'No SKUs match the current filter.');
            }
        } else {
            $validated = $request->validate([
                'sku_ids' => ['required', 'array', 'min:1'],
                'sku_ids.*' => ['required', 'integer', 'exists:skus,id'],
            ]);

            $skuIds = $validated['sku_ids'];
        }

        $action = $request->input('action');

        switch ($action) {
            case 'edit':
                $attributes = [];
                if ($request->filled('category')) {
                    $request->validate(['category' => ['string', 'max:50']]);
                    $attributes['category'] = $request->input('category');
                }
                if ($request->boolean('clear_category')) {
                    $attributes['category'] = null;
                }
                if ($request->filled('default_quantity_type')) {
                    $request->validate(['default_quantity_type' => [new Enum(QuantityType::class)]]);
                    $attributes['default_quantity_type'] = $request->input('default_quantity_type');
                }
                if ($request->filled('default_license_type_id')) {
                    $request->validate(['default_license_type_id' => ['integer', 'exists:license_types,id']]);
                    $attributes['default_license_type_id'] = (int) $request->input('default_license_type_id');
                }
                if (empty($attributes)) {
                    return redirect()->route('skus.index')
                        ->with('error', 'No fields were changed.');
                }
                $affected = Sku::whereIn('id', $skuIds)->update($attributes);
                $message = "{$affected} SKU(s) updated.";
                break;

            case 'activate':
                $affected = Sku::whereIn('id', $skuIds)
                    ->where('is_active', false)
                    ->update(['is_active' => true]);
                $message = "{$affected} SKU(s) activated.";
                break;

            case 'deactivate':
                $affected = Sku::whereIn('id', $skuIds)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
                $message = "{$affected} SKU(s) deactivated.";
                break;
        }

        return redirect()->route('skus.index')
            ->with('success', $message);
    }

    public function create()
    {
        return view('skus.create', [
            'licenseTypes' => LicenseType::active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'portal_description' => ['nullable', 'string', 'max:500'],
            'sku_code' => ['required', 'string', 'max:50', 'unique:skus,sku_code'],
            'category' => ['nullable', 'string', 'max:50'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'prepaid_time_minutes' => ['nullable', 'integer', 'min:0'],
            'included_per_unit' => ['nullable', 'integer', 'min:0'],
            'default_quantity_type' => ['nullable', new Enum(QuantityType::class)],
            'default_license_type_id' => ['nullable', 'integer', 'exists:license_types,id'],
            'is_taxable' => ['boolean'],
            'is_active' => ['boolean'],
            'tiers' => ['nullable', 'array'],
            'tiers.*.up_to_gb' => ['nullable', 'integer', 'min:1'],
            'tiers.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'portal_orderable' => ['boolean'],
        ] + self::PROMO_RULES);

        $validated = $this->resolvePortalPromo($validated);
        $validated['is_taxable'] = $request->boolean('is_taxable');
        $validated['is_active'] = $request->boolean('is_active', true);
        unset($validated['tiers']);
        $validated['portal_orderable'] = $request->boolean('portal_orderable');

        $sku = DB::transaction(function () use ($validated, $request) {
            $sku = $this->skuService->createSku($validated);
            $this->syncBackupStorageTiers($sku, $request->input('tiers', []));

            return $sku;
        });

        return redirect()->route('skus.edit', $sku)
            ->with('success', "SKU \"{$sku->name}\" created.");
    }

    public function edit(Sku $sku)
    {
        $profileLines = $sku->profileLines()
            ->with(['profile.contract.client'])
            ->get();

        // Lines that price this SKU with their own tiers (either mode) override the
        // volume rate card configured below — the tiers editor names them, so
        // the operator setting the product's default sees who will not follow it.
        $overridingProfileNames = PricingModelOverride::profileNames(
            PricingModelOverride::graduatedBackupLinesForSku($sku),
        );

        $invoiceLines = $sku->invoiceLines()
            ->with(['invoice.client'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $qboIncomeAccounts = [];
        $qboExpenseAccounts = [];
        if (app(QboClient::class)->isConnected()) {
            try {
                $qboSync = app(QboSyncService::class);
                $qboIncomeAccounts = $qboSync->listIncomeAccounts();
                $qboExpenseAccounts = $qboSync->listExpenseAccounts();
            } catch (\Throwable $e) {
                Log::warning('[SkuController] Failed to list QBO accounts', ['error' => $e->getMessage()]);
            }
        }

        return view('skus.edit', [
            'sku' => $sku,
            'profileLines' => $profileLines,
            'overridingProfileNames' => $overridingProfileNames,
            'invoiceLines' => $invoiceLines,
            'licenseTypes' => LicenseType::active()->orderBy('name')->get(['id', 'name']),
            'qboIncomeAccounts' => $qboIncomeAccounts,
            'qboExpenseAccounts' => $qboExpenseAccounts,
        ]);
    }

    public function update(Request $request, Sku $sku)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'portal_description' => ['nullable', 'string', 'max:500'],
            'sku_code' => ['required', 'string', 'max:50', "unique:skus,sku_code,{$sku->id}"],
            'category' => ['nullable', 'string', 'max:50'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'prepaid_time_minutes' => ['nullable', 'integer', 'min:0'],
            'included_per_unit' => ['nullable', 'integer', 'min:0'],
            'default_quantity_type' => ['nullable', new Enum(QuantityType::class)],
            'default_license_type_id' => ['nullable', 'integer', 'exists:license_types,id'],
            'is_taxable' => ['boolean'],
            'is_active' => ['boolean'],
            'portal_orderable' => ['boolean'],
            'qbo_income_account_id' => ['nullable', 'string', 'max:50'],
            'qbo_expense_account_id' => ['nullable', 'string', 'max:50'],
            'tiers' => ['nullable', 'array'],
            'tiers.*.up_to_gb' => ['nullable', 'integer', 'min:1'],
            'tiers.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ] + self::PROMO_RULES);

        $validated = $this->resolvePortalPromo($validated);
        $validated['is_taxable'] = $request->boolean('is_taxable');
        $validated['is_active'] = $request->boolean('is_active');
        $validated['portal_orderable'] = $request->boolean('portal_orderable');
        $validated['qbo_income_account_id'] = $request->input('qbo_income_account_id') ?: null;
        $validated['qbo_expense_account_id'] = $request->input('qbo_expense_account_id') ?: null;
        unset($validated['tiers']);

        DB::transaction(function () use ($sku, $validated, $request) {
            $this->skuService->updateSku($sku, $validated);
            $this->syncBackupStorageTiers($sku, $request->input('tiers', []));
        });

        return redirect()->route('skus.edit', $sku)
            ->with('success', 'SKU updated.');
    }

    /** Shape rules for the portal promo fields; consistency is resolvePortalPromo(). */
    private const PROMO_RULES = [
        'portal_promo_price' => ['nullable', 'numeric'],
        'portal_promo_starts_at' => ['nullable', 'date_format:Y-m-d\\TH:i:s,Y-m-d\\TH:i'],
        'portal_promo_ends_at' => ['nullable', 'date_format:Y-m-d\\TH:i:s,Y-m-d\\TH:i'],
    ];

    /**
     * Validate the portal promo as a whole and convert its window from
     * Pacific (Sku::PROMO_TIMEZONE) to UTC. Refuses exactly what
     * Sku::hasValidPortalPromo() would ignore: a partial promo, an end not
     * after the start, or a price not above zero and below unit_price. All
     * three blank clears the promo.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolvePortalPromo(array $validated): array
    {
        $price = $validated['portal_promo_price'] ?? null;
        $start = $validated['portal_promo_starts_at'] ?? null;
        $end = $validated['portal_promo_ends_at'] ?? null;
        $set = array_filter([$price, $start, $end], fn ($v) => $v !== null && $v !== '');

        if ($set === []) {
            return array_merge($validated, [
                'portal_promo_price' => null,
                'portal_promo_starts_at' => null,
                'portal_promo_ends_at' => null,
            ]);
        }

        if (count($set) !== 3) {
            throw ValidationException::withMessages([
                'portal_promo_price' => 'Set all three promo fields, or leave all three blank.',
            ]);
        }

        $errors = [];
        $priceCents = (int) round((float) $price * 100);
        $unitCents = (int) round((float) $validated['unit_price'] * 100);
        if ($priceCents <= 0 || $priceCents >= $unitCents) {
            $errors['portal_promo_price'] = 'The promo price must be above zero and below the unit price.';
        }

        $startUtc = Carbon::parse($start, Sku::PROMO_TIMEZONE)->utc();
        $endUtc = Carbon::parse($end, Sku::PROMO_TIMEZONE)->utc();
        if ($endUtc->lessThanOrEqualTo($startUtc)) {
            $errors['portal_promo_ends_at'] = 'The promo end must be after the start.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return array_merge($validated, [
            'portal_promo_price' => round((float) $price, 2),
            'portal_promo_starts_at' => $startUtc,
            'portal_promo_ends_at' => $endUtc,
        ]);
    }

    /**
     * Replace a SKU's backup-storage VOLUME tier rate card from submitted rows.
     * Fully-empty template rows are ignored; a blank `up_to_gb` marks the
     * unbounded catch-all tier.
     *
     * The card is this product's pricing DEFAULT, not a constraint: a recurring
     * profile line that carries its own graduated bands overrides it (see
     * {@see \App\Support\PricingModelOverride}), so writing a card under an
     * already-graduated line is allowed — the SKU form names those lines beside
     * this editor rather than refusing the save.
     */
    private function syncBackupStorageTiers(Sku $sku, array $tiers): void
    {
        $rows = $this->submittedStorageTiers($tiers);

        $sku->backupStorageTiers()->delete();

        foreach ($rows as $order => $tier) {
            $upTo = $tier['up_to_gb'] ?? null;
            $price = $tier['unit_price'] ?? null;

            $sku->backupStorageTiers()->create([
                'up_to_gb' => ($upTo === '' || $upTo === null) ? null : (int) $upTo,
                'unit_price' => ($price === '' || $price === null) ? 0 : $price,
                'sort_order' => $order,
            ]);
        }
    }

    /**
     * The tier rows a submitted form actually asks us to persist — leftover
     * add-row templates (no bound AND no price) are not tiers.
     *
     * @param  array<int, mixed>  $tiers
     * @return array<int, array<string, mixed>>
     */
    private function submittedStorageTiers(array $tiers): array
    {
        return array_values(array_filter($tiers, function ($tier): bool {
            if (! is_array($tier)) {
                return false;
            }

            $upTo = $tier['up_to_gb'] ?? null;
            $price = $tier['unit_price'] ?? null;

            return ! (($upTo === '' || $upTo === null) && ($price === '' || $price === null));
        }));
    }

    public function destroy(Sku $sku)
    {
        $sku->delete();

        return redirect()->route('skus.index')
            ->with('success', "SKU \"{$sku->name}\" deleted.");
    }

    public function importFromQbo(Request $request, QboSyncService $qboSync)
    {
        try {
            $result = $qboSync->importQboItems();
        } catch (QboClientException $e) {
            return back()->with('error', "QBO import failed: {$e->getMessage()}");
        }

        return back()->with('success', "Imported {$result['created']} new SKUs, updated {$result['updated']}, skipped {$result['skipped']}.");
    }

    public function pushToQbo(Sku $sku, QboSyncService $qboSync)
    {
        try {
            $qboSync->pushItemToQbo($sku);
        } catch (QboClientException $e) {
            return back()->with('error', "QBO push failed: {$e->getMessage()}");
        }

        return back()->with('success', "SKU \"{$sku->name}\" pushed to QuickBooks.");
    }

    public function importFromStripe()
    {
        if (! StripeConfig::isConfigured()) {
            return back()->with('error', 'Stripe is not configured.');
        }

        $client = new \App\Services\Stripe\StripeClient([
            'secret_key' => StripeConfig::get('secret_key'),
        ]);
        $service = new StripeSyncService($client);

        try {
            $result = $service->importStripeProducts();
        } catch (StripeClientException $e) {
            return back()->with('error', "Stripe import failed: {$e->getMessage()}");
        }

        return back()->with('success', "Imported {$result['created']} new SKUs, updated {$result['updated']}.");
    }

    public function pushToStripe(Sku $sku)
    {
        if (! StripeConfig::isConfigured()) {
            return back()->with('error', 'Stripe is not configured.');
        }

        $client = new \App\Services\Stripe\StripeClient([
            'secret_key' => StripeConfig::get('secret_key'),
        ]);
        $service = new StripeSyncService($client);

        try {
            $service->pushProductToStripe($sku);
        } catch (StripeClientException $e) {
            return back()->with('error', "Stripe push failed: {$e->getMessage()}");
        }

        return back()->with('success', "SKU \"{$sku->name}\" pushed to Stripe.");
    }

    /**
     * JSON endpoint for SKU autocomplete in profile line editor.
     */
    public function apiSearch(Request $request)
    {
        $term = $request->query('q', '');

        $skus = Sku::active()
            ->search($term)
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'sku_code', 'unit_price', 'unit_cost', 'prepaid_time_minutes', 'included_per_unit', 'default_quantity_type', 'default_license_type_id', 'is_taxable']);

        return response()->json($skus);
    }
}
