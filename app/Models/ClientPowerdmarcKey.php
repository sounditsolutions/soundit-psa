<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-client PowerDMARC API key (ops 440/442): meant to be a token created in the
 * client's own PowerDMARC customer account, which nothing here can check.
 * PowerDMARC confirmed that a partner (MSSP) account key cannot read a customer's
 * aggregate reports by sending source, and that a token per customer account is
 * the way to read them. One key per client (UNIQUE on client_id); without one,
 * reads fall back to the account-level key, except the aggregate report on a
 * partner account, which is refused.
 *
 * verified_at records the last per-client Test that showed the key can read the
 * aggregate report (see PowerDmarcDomainController::testKey). A later test that
 * PowerDMARC refuses on that report clears it. A mark set before the Test read
 * that report showed domain health only. Null means
 * "not verified": never tested, or tested without that proof.
 */
class ClientPowerdmarcKey extends Model
{
    protected $fillable = ['client_id', 'api_key', 'verified_at'];

    /**
     * The `encrypted` cast DECRYPTS api_key on toArray()/toJson(), so the
     * attribute is hidden outright — no serialization path may carry the
     * plaintext token (same guard as TeamsPersona::bot_client_secret).
     */
    protected $hidden = ['api_key'];

    protected $casts = [
        'api_key' => 'encrypted',
        'verified_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
