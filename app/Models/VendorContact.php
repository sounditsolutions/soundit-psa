<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone at a vendor. Not a Person. Write through App\Services\Vendors\VendorService. */
class VendorContact extends Model
{
    protected $fillable = [
        'vendor_id',
        'name',
        'email',
        'phone',
        'role',
        'is_active',
    ];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
