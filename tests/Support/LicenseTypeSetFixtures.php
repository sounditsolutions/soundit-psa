<?php

namespace Tests\Support;

use App\Enums\ClientStage;
use App\Models\Client;
use App\Models\Contract;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;

/**
 * Synthetic fixtures for the licence-type set tests (card peem3qD2, PR3).
 * Names and figures are invented.
 */
trait LicenseTypeSetFixtures
{
    protected function setClient(array $attrs = []): Client
    {
        return Client::factory()->create(array_merge(['stage' => ClientStage::Active, 'is_active' => true], $attrs));
    }

    protected function setType(string $name): LicenseType
    {
        return LicenseType::create([
            'vendor' => 'synthetic',
            'vendor_sku_id' => strtolower(str_replace(' ', '-', $name)),
            'name' => $name,
            'is_active' => true,
        ]);
    }

    protected function seats(Client $client, LicenseType $type, int $quantity, ?string $vendorStatus = null, ?string $syncedAt = 'now', string $status = 'active'): License
    {
        static $ref = 0;

        return License::create([
            'license_type_id' => $type->id,
            'client_id' => $client->id,
            'vendor_ref' => 'ref-'.(++$ref),
            'quantity' => $quantity,
            'status' => $status,
            'vendor_status' => $vendorStatus,
            'synced_at' => $syncedAt === 'now' ? now() : $syncedAt,
        ]);
    }

    protected function setContract(Client $client): Contract
    {
        return Contract::create([
            'client_id' => $client->id,
            'name' => 'Managed Services Agreement',
            'type' => 'managed',
            'status' => 'active',
            'billing_source' => 'psa',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'start_date' => '2026-01-01',
        ]);
    }

    protected function setProfile(Contract $contract): RecurringInvoiceProfile
    {
        return RecurringInvoiceProfile::create([
            'contract_id' => $contract->id,
            'name' => 'Monthly',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2027-01-01',
        ]);
    }

    /**
     * A line with its legacy columns, and (when $sets is given) its set rows
     * written as the app writes them: legacy column = first member.
     *
     * @param  array<string, array<int, int>>|null  $sets
     */
    protected function setLine(RecurringInvoiceProfile $profile, array $attrs, ?array $sets = null, int $sort = 0): RecurringInvoiceProfileLine
    {
        $line = RecurringInvoiceProfileLine::create(array_merge([
            'profile_id' => $profile->id,
            'description' => 'Users Gold',
            'unit_price' => 10.00,
            'fixed_quantity' => 0,
            'is_taxable' => true,
            'sort_order' => $sort,
        ], $attrs, $sets !== null ? RecurringInvoiceProfileLine::legacyColumnsForSets($sets) : []));

        if ($sets !== null) {
            $line->writeLicenseTypeSetRows($sets);
        }

        return $line;
    }

    /** @return array<int, array<string, mixed>> */
    protected function previewRows(RecurringInvoiceProfile $profile): array
    {
        return app(\App\Services\BillingService::class)->previewInvoice($profile->fresh())['lines'];
    }
}
