<?php

namespace App\Services\IntegrationNotice;

use App\Models\Client;
use App\Models\QboBankAccount;
use App\Models\QboExpense;
use App\Models\Setting;
use App\Services\AppRiver\AppRiverClient;
use App\Services\AppRiver\AppRiverLicenseSyncService;
use App\Services\AppRiver\AppRiverLoginMonitor;
use App\Services\Carbon\CarbonMcpConnector;
use App\Services\Cipp\CippMcpConnector;
use App\Support\AppRiverConfig;
use App\Support\CarbonMcpConfig;
use App\Support\CippConfig;
use App\Support\CometConfig;
use App\Support\ControlDConfig;
use App\Support\HuntressConfig;
use App\Support\MeshConfig;
use App\Support\PrintixConfig;
use App\Support\ServosityConfig;
use App\Support\ZorusConfig;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;

/**
 * Reads whether each covered integration needs a person. Every probe reads
 * settings and local rows only: none builds a vendor client, and none writes.
 * (AppRiverLoginMonitor::scheduledSyncShouldRun() raises an alert, so it is
 * deliberately not used here; isDropped() only reads.)
 *
 * What counts as a successful license sync: a license row that is active with a
 * quantity above 0. synced_at alone does not prove one. The bulk clean-ups
 * (License::deactivateOrphaned / deactivateForClients and each sync's own) stamp
 * it on rows they zero and suspend, even after every read failed, and the Printix
 * sync stamps an active row with 0 when the answer had no readable count.
 *
 * ScreenConnect is not covered: screenconnect:count-licenses counts local asset
 * rows, so its synced_at says nothing about ScreenConnect.
 */
class IntegrationProbes
{
    /** A daily sync is reported once this many hours have passed since its newest success. */
    public const DAILY_STALE_HOURS = 50;

    /** The mail poll runs every 5 minutes, so it has its own, shorter limit. */
    public const MAIL_POLL_STALE_HOURS = 2;

    /** Stamped by email:poll when Graph answered the mailbox reads. */
    public const MAIL_POLL_OK_AT = 'graph_last_successful_poll_at';

    /**
     * Stamped by appriver:sync-licenses when a run read at least one subscription.
     * Needed because AppRiverLicenseSyncService::updateQuantity() stamps synced_at
     * after a staff seat change, also when the read after it failed.
     */
    public const APPRIVER_SYNC_OK_AT = 'appriver_last_successful_sync_at';

    /**
     * Present while QuickBooks is disconnected by an admin's own click. QboClient
     * deletes the same four settings when a refresh fails twice, so their absence
     * alone does not say which of the two happened.
     */
    public const QBO_ADMIN_DISCONNECTED_AT = 'qbo_admin_disconnected_at';

    /** key => [license_types.vendor, clients mapping column] */
    private const LICENSE_SYNCS = [
        'appriver_sync' => ['appriver', 'appriver_customer_id'],
        'cipp_sync' => ['cipp_m365', 'cipp_tenant_domain'],
        'huntress_sync' => ['huntress', 'huntress_organization_id'],
        'mesh_sync' => ['mesh', 'mesh_customer_id'],
        'controld_sync' => ['controld', 'controld_org_id'],
        'zorus_sync' => ['zorus', 'zorus_customer_id'],
        'comet_sync' => ['comet', 'comet_group_id'],
        'servosity_sync' => ['servosity', 'servosity_company_id'],
        'printix_sync' => ['printix', 'printix_tenant_id'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return [
            'appriver_login', 'quickbooks_login', 'cipp_mcp_login', 'carbon_login',
            ...array_keys(self::LICENSE_SYNCS),
            'quickbooks_sync', 'mail_poll',
        ];
    }

    /**
     * Null when nothing needs attention (working, switched off, or never set up);
     * otherwise the recorded moment the message names, which may be unknown.
     *
     * $memory is the check's own notebook, kept in its own settings key.
     *
     * @param  array<string, string>  $memory
     * @return array{recorded: ?CarbonImmutable}|null
     */
    public function problem(string $key, array &$memory): ?array
    {
        return match ($key) {
            'appriver_login' => $this->appRiverLogin(),
            'quickbooks_login' => $this->quickBooksLogin($memory),
            'cipp_mcp_login' => CippConfig::isMcpRelayEnabled() && (new CippMcpConnector)->isConnected()
                ? $this->failedRenewal($key, CippMcpConnector::FAILED_AT, CippMcpConnector::FAILED_CODE, $memory) : null,
            'carbon_login' => CarbonMcpConfig::isEnabled() && CarbonMcpConfig::isConnected()
                ? $this->failedRenewal($key, CarbonMcpConnector::FAILED_AT, CarbonMcpConnector::FAILED_CODE, $memory) : null,
            'quickbooks_sync' => $this->stale($key, self::DAILY_STALE_HOURS, $this->quickBooksConnected(),
                // Both columns are stamped only on a row QuickBooks returned.
                fn () => max(QboBankAccount::max('qbo_synced_at'), QboExpense::max('qbo_synced_at')), $memory),
            'mail_poll' => $this->stale($key, self::MAIL_POLL_STALE_HOURS,
                Setting::getValue('graph_enabled', '1') === '1' && (bool) Setting::getValue('graph_mailbox'),
                // Not graph_last_poll_at: that is a message time and stands still on a quiet day.
                fn () => Setting::getValue(self::MAIL_POLL_OK_AT), $memory),
            default => $this->stale($key, self::DAILY_STALE_HOURS, $this->licenseSyncIsOn($key),
                fn () => $this->newestLicenseSync($key), $memory),
        };
    }

    /** @return array{recorded: ?CarbonImmutable}|null */
    private function appRiverLogin(): ?array
    {
        return AppRiverConfig::isEnabled() && AppRiverLoginMonitor::isDropped()
            ? ['recorded' => self::time(Setting::getValue(AppRiverLoginMonitor::DROPPED_AT))]
            : null;
    }

    private function quickBooksConnected(): bool
    {
        // The same two settings QboClient::isConnected() and the schedule read.
        return (bool) Setting::getValue('qbo_realm_id') && (bool) Setting::getValue('qbo_access_token');
    }

    /**
     * Lost: this check saw a connection, it is gone, and no admin disconnected it.
     * A connection that was already gone at the first check is not reported, because
     * nothing stored then tells a lost one from a deliberate disconnect.
     *
     * @param  array<string, string>  $memory
     * @return array{recorded: ?CarbonImmutable}|null
     */
    private function quickBooksLogin(array &$memory): ?array
    {
        if ($this->quickBooksConnected()) {
            $memory['quickbooks_seen'] = now()->toIso8601String();

            return null;
        }

        if (Setting::getValue(self::QBO_ADMIN_DISCONNECTED_AT) !== null) {
            unset($memory['quickbooks_seen']);
        }

        return isset($memory['quickbooks_seen']) ? ['recorded' => self::time($memory['quickbooks_seen'])] : null;
    }

    /**
     * The connectors set FAILED_AT at the first failed renewal and clear it at the
     * next one that works. FAILED_CODE is the newest failure's only. A refusal that
     * this check reads is reported at once and remembered with its FAILED_AT, so no
     * answer after it does not end the problem. When FAILED_CODE says the vendor gave
     * no answer and no refusal is remembered, the sign-in may still be good, so that
     * waits as long as a daily sync. A refusal that no answer replaced before this
     * check read it waits that long too.
     *
     * @param  array<string, string>  $memory
     * @return array{recorded: ?CarbonImmutable}|null
     */
    private function failedRenewal(string $key, string $failedAtKey, string $codeKey, array &$memory): ?array
    {
        $failedAt = self::time(Setting::getValue($failedAtKey));
        if ($failedAt === null) {
            return null;
        }

        $noAnswer = preg_match(
            '/^(unreachable|no response|temporarily_unavailable|server_error)\b|\bHTTP (5\d\d|429)\b/',
            (string) Setting::getValue($codeKey, ''),
        ) === 1;

        $episode = $failedAt->toIso8601String();
        if (! $noAnswer) {
            $memory['refused.'.$key] = $episode;
        }
        $refused = ($memory['refused.'.$key] ?? null) === $episode;

        return $refused || $failedAt->lte(now()->subHours(self::DAILY_STALE_HOURS)) ? ['recorded' => $failedAt] : null;
    }

    /**
     * @param  callable(): mixed  $newest
     * @param  array<string, string>  $memory
     * @return array{recorded: ?CarbonImmutable}|null
     */
    private function stale(string $key, int $hours, bool $on, callable $newest, array &$memory): ?array
    {
        if (! $on) {
            // Remembered so that switching it on again (or reconnecting) gives the
            // sync its full time, instead of a notice about the weeks it was off.
            $memory['off.'.$key] = now()->toIso8601String();

            return null;
        }

        // Remembered because a sync that zeroes every row leaves no row to read.
        $success = collect([self::time($newest()), self::time($memory['ok.'.$key] ?? null)])->filter()->max();
        if ($success === null) {
            return null;
        }
        $memory['ok.'.$key] = $success->toIso8601String();

        $limit = now()->subHours($hours);
        $off = self::time($memory['off.'.$key] ?? null);

        return $success->gt($limit) || $off?->gt($limit) ? null : ['recorded' => $success];
    }

    private function licenseSyncIsOn(string $key): bool
    {
        $on = match ($key) {
            'appriver_sync' => AppRiverConfig::isEnabled() && self::stored(fn () => AppRiverClient::isConnected()),
            'cipp_sync' => CippConfig::isEnabled() && self::stored(fn () => CippConfig::isConfigured()),
            'huntress_sync' => HuntressConfig::isEnabled() && self::stored(fn () => HuntressConfig::isConfigured()),
            // hasStoredKey(), as the schedule: a stored key that is unusable is a fault, not "off".
            'mesh_sync' => MeshConfig::isEnabled() && MeshConfig::hasStoredKey(),
            'controld_sync' => ControlDConfig::isEnabled() && self::stored(fn () => ControlDConfig::isConfigured()),
            'zorus_sync' => ZorusConfig::isEnabled() && self::stored(fn () => ZorusConfig::isConfigured()),
            'comet_sync' => self::stored(fn () => CometConfig::isConfigured()),
            'servosity_sync' => ServosityConfig::isEnabled() && self::stored(fn () => ServosityConfig::isConfigured()),
            'printix_sync' => PrintixConfig::isEnabled() && self::stored(fn () => PrintixConfig::isConfigured()),
        };

        // The syncs read mapped, operational clients only; AppRiver also skips Referred ones.
        return $on && Client::whereNotNull(self::LICENSE_SYNCS[$key][1])->operational()
            ->when($key === 'appriver_sync', fn ($q) => $q->whereNotIn('id', AppRiverLicenseSyncService::referredClientIds()))
            ->exists();
    }

    /** A credential that is stored but does not decrypt is set up and broken, not absent. */
    private static function stored(callable $isConfigured): bool
    {
        try {
            return (bool) $isConfigured();
        } catch (DecryptException) {
            return true;
        }
    }

    private function newestLicenseSync(string $key): mixed
    {
        // Until the first good run after this shipped there is no stamp yet.
        return ($key === 'appriver_sync' ? Setting::getValue(self::APPRIVER_SYNC_OK_AT) : null)
            ?? DB::table('licenses')
                ->join('license_types', 'license_types.id', '=', 'licenses.license_type_id')
                ->where('license_types.vendor', self::LICENSE_SYNCS[$key][0])
                ->where('licenses.status', 'active')
                ->where('licenses.quantity', '>', 0)
                ->max('licenses.synced_at');
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse($value);
    }
}
