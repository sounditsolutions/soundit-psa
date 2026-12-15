<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member of a recurring line's licence-type set (card peem3qD2, PR3).
 * role is 'count' (Per License Type / Per Reseller License Type), 'usage' or
 * 'base' (Overage). Written only through
 * RecurringInvoiceProfileLine::writeLicenseTypeSets(), which keeps the line's
 * legacy column equal to the set's first member.
 */
class RecurringInvoiceProfileLineLicenseType extends Model
{
    protected $table = 'recurring_invoice_profile_line_license_types';

    protected $fillable = ['profile_line_id', 'role', 'license_type_id'];

    protected function casts(): array
    {
        return [
            'profile_line_id' => 'integer',
            'license_type_id' => 'integer',
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoiceProfileLine::class, 'profile_line_id');
    }

    public function licenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class);
    }
}
