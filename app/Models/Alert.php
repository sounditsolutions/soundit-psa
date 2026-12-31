<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Services\AlertService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    protected $fillable = [
        'asset_id',
        'client_id',
        'source',
        'source_alert_id',
        'severity',
        'status',
        'title',
        'message',
        'hostname',
        'ticket_id',
        'acknowledged_by',
        'acknowledged_at',
        'resolved_at',
        'refired_count',
        'metadata',
        'fired_at',
    ];

    protected function casts(): array
    {
        return [
            'source' => AlertSource::class,
            'severity' => AlertSeverity::class,
            'status' => AlertStatus::class,
            'metadata' => 'array',
            'fired_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function acknowledgedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', [
            AlertStatus::Active,
            AlertStatus::Acknowledged,
            AlertStatus::Ticketed,
        ]);
    }

    public function scopeActive($query)
    {
        return $query->where('status', AlertStatus::Active);
    }

    /**
     * Whether the linked device is now at another client than this alert, or at
     * none. False for an alert with no client, and for a retired device, which
     * the asset relation does not return. scopeWhereDeviceAtOtherClient() is the
     * same rule for a query.
     */
    public function deviceIsAtOtherClient(): bool
    {
        return $this->asset !== null && AlertService::belongsToOtherClient($this, $this->asset->client_id);
    }

    /**
     * Whether a new occurrence from the device would come under this alert's key
     * and be refused by AlertService::upsert() for its client. Ninja has one key
     * per alert series. Tactical's key is an alert number, or the md5 of host name
     * and check name when the message has no number.
     */
    public function newAlertsCanBeRefused(): bool
    {
        $reusesKey = $this->source === AlertSource::Ninja
            || ($this->source === AlertSource::Tactical && preg_match('/^[0-9a-f]{32}$/D', $this->source_alert_id) === 1);

        return $reusesKey && $this->deviceIsAtOtherClient();
    }

    /**
     * deviceIsAtOtherClient() as a condition. The device is read in a subquery,
     * so this also works where the outer query has no assets table.
     */
    public function scopeWhereDeviceAtOtherClient($query)
    {
        return $query->whereNotNull('alerts.client_id')->whereExists(fn ($device) => $device->selectRaw('1')
            ->from('assets as alert_device')
            ->whereColumn('alert_device.id', 'alerts.asset_id')
            ->whereNull('alert_device.deleted_at')
            ->where(fn ($client) => $client->whereNull('alert_device.client_id')
                ->orWhereColumn('alert_device.client_id', '!=', 'alerts.client_id')));
    }

    public function scopeWhereDeviceNotAtOtherClient($query)
    {
        return $query->whereNot(fn ($alert) => $alert->whereDeviceAtOtherClient());
    }

    /**
     * Get a URL to view this alert/device in the source RMM.
     */
    public function sourceUrl(): ?string
    {
        return match ($this->source) {
            AlertSource::Tactical => $this->tacticalUrl(),
            AlertSource::Ninja => $this->ninjaUrl(),
            AlertSource::Huntress => $this->huntressUrl(),
            AlertSource::Comet => $this->cometUrl(),
            default => null,
        };
    }

    private function tacticalUrl(): ?string
    {
        $agentId = $this->metadata['agent_id'] ?? null;
        if (! $agentId) {
            return null;
        }

        // Tactical's web console is hosted separately from its API. We store
        // the console URL in settings so operators can point to their own
        // deployment without code changes.
        $consoleUrl = rtrim(\App\Models\Setting::getValue('tactical_console_url') ?? '', '/');
        if (! $consoleUrl) {
            return null;
        }

        return "{$consoleUrl}/#/agents/{$agentId}";
    }

    private function ninjaUrl(): ?string
    {
        $deviceId = $this->metadata['ninja_device_id'] ?? null;
        if (! $deviceId) {
            return null;
        }
        $ninjaUrl = \App\Models\Setting::getValue('ninja_instance_url') ?? 'https://app.ninjarmm.com';

        return rtrim($ninjaUrl, '/').'/#/deviceDashboard/'.$deviceId.'/overview';
    }

    private function huntressUrl(): ?string
    {
        // source_alert_id is the incident report URL for Huntress
        if (str_starts_with($this->source_alert_id, 'http')) {
            return $this->source_alert_id;
        }

        return null;
    }

    private function cometUrl(): ?string
    {
        $serverUrl = \App\Support\CometConfig::serverUrl();

        return $serverUrl ? rtrim($serverUrl, '/') : null;
    }
}
