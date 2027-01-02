<?php

use App\Support\AppTimezone;
use App\Support\TechnicianConfig;
use Illuminate\Support\Facades\Schedule;

Schedule::command('contact-intake:drain')->everyMinute()->withoutOverlapping()->runInBackground()
    ->when(fn () => \App\Support\ContactIntakeConfig::enabled());

// NinjaRMM alert reconciliation — catch missed RESET webhooks
Schedule::command('ninja:reconcile-alerts')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\NinjaConfig::isEnabled());

// NinjaRMM full device sync — every 4 hours (inventory, hardware detail, status, creates, deletes)
Schedule::command('ninja:sync-devices')
    ->everyFourHours()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\NinjaConfig::isEnabled());

// Level RMM device sync — every 4 hours for mapped clients (only while level_enabled is on)
Schedule::command('level:sync-devices')
    ->everyFourHours()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\LevelConfig::isEnabled());

// LITSRMM device sync — every 4 hours: creates and updates assets from the RMM
// for mapped, active clients, and keeps their LITSRMM server/workstation seats.
// OFF BY DEFAULT: runs only once an admin switches on "Sync every 4 hours" in
// Settings (litsrmm_sync_schedule_enabled); switch it on only after a supervised
// manual run has been reviewed (nothing in code checks for one). Also
// skipped while the integration is switched off or unconfigured. It runs even
// when no client is mapped (#5347): a full run ends with a sweep, even one that
// fails by refusing a client; a run that ends early on an error (such as a failed
// first device list read, which changes nothing) does not sweep. The sweep clears
// the LITSRMM link on every asset that is not soft-deleted whose client is not a
// mapped, active client (a soft-deleted client never is one, and an asset with no
// client has none), and suspends the
// LITSRMM seats of unmapped clients that are not soft-deleted. The seats of a
// soft-deleted client, and of a client still mapped but not active, stay as
// they are (#5346).
// A failed run (non-zero exit) writes one fixed log line (#5360). Its output
// is not appended to a file, because the skip lines it prints carry
// hostnames. The sync writes its own log lines, by PSA client id only.
Schedule::command('litsrmm:sync-devices')
    ->everyFourHours()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\LitsrmmConfig::isScheduleEnabled()
        && \App\Support\LitsrmmConfig::isAvailable())
    ->onFailure(fn () => \Illuminate\Support\Facades\Log::error('[LitsrmmSyncDevices] scheduled run failed'));

// AutoElevate asset sync — hourly: links AutoElevate computers to PSA assets
// by hostname within each mapped, operational client (read-only at the
// vendor; never creates assets). A run that gets through its client list,
// including one that stops reading early (its unread clients keep their
// links), then clears the AutoElevate link on every asset that is not
// soft-deleted whose client is not a mapped, operational client; an asset
// with no client is cleared only when no client is both mapped and
// operational. A run refused for a missing API key clears nothing. A run that
// throws before that final clear skips it but keeps what it already committed:
// each client read successfully is written in its own transaction, which also
// clears that client's links its read did not return. Clients are read in
// turn, waiting CLIENT_SPACING_SECONDS before each client after the first
// (one client's pages are read without that wait); no new client is started
// once MAX_RUN_SECONDS (1800) have passed, checked before each client, and a
// client already being read runs to its own bound. The overlap lock expires
// after 55 minutes, so a run killed while holding it does not block the next
// hour's. A failed run (non-zero exit, including a run while the API key is
// not configured) logs one fixed line here; its output is not appended to a
// file, so on the no-key path that line is the only trace.
// Switched off in Settings (autoelevate_enabled=0, default 1) the run is not
// started at all (Q-5 A). The overlap lock carries a fixed name
// (AutoElevateAssetSyncService::RUN_MUTEX) so the asset page's Sync now can
// see that this run holds it and refuse with run_in_progress. A live vendor
// cooldown (a 429 from Sync now or an earlier run) makes the run read nothing.
Schedule::command('autoelevate:sync-assets')
    ->hourly()
    ->createMutexNameUsing(\App\Services\AutoElevate\AutoElevateAssetSyncService::RUN_MUTEX)
    ->withoutOverlapping(\App\Services\AutoElevate\AutoElevateAssetSyncService::RUN_MUTEX_MINUTES)
    ->runInBackground()
    ->when(fn () => \App\Support\AutoElevateConfig::isSwitchedOn())
    ->onFailure(fn () => \Illuminate\Support\Facades\Log::error('[AutoElevateSyncAssets] scheduled run failed'));

// Mesh license sync — daily
Schedule::command('mesh:sync-licenses')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->runInBackground()
    // #6335: the reaper's gate (below): not while Mesh is switched off or
    // has no stored key at all (never set up), so neither logs a daily
    // warning. A stored key the PSA does not send still runs the command,
    // which logs that no licenses were synced. hasStoredKey() does not
    // decrypt, so this filter cannot throw (#6296).
    ->when(fn () => \App\Support\MeshConfig::isEnabled() && \App\Support\MeshConfig::hasStoredKey());

// Mesh allow-rule expiry — hourly. #1018: Mesh does NOT expire its own rules
// (measured 2026-09-01 — `date_expiry` is display only), so this job is the only
// thing that closes an allow rule the PSA opened. Hourly rather than daily
// because the window between "expired" and "actually removed" is a window in
// which a customer's mail filtering is still weakened.
Schedule::command('mesh:reap-allow-rules')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    // #6212: gated on a STORED key, not on a usable one. A blank or
    // unusable stored key still runs the command, which logs that no rules
    // were reaped; only no stored key at all (or Mesh switched off) skips.
    // #6296: hasStoredKey() reads whether the row exists without
    // decrypting it, so a row that does not decrypt cannot throw in this
    // filter (which schedule:run evaluates outside its per-event catch);
    // the command runs and logs that key as unusable.
    ->when(fn () => \App\Support\MeshConfig::isEnabled() && \App\Support\MeshConfig::hasStoredKey());

// CIPP M365 license sync — daily
Schedule::command('cipp:sync-licenses')
    ->dailyAt('04:45')
    ->withoutOverlapping()
    ->runInBackground();

// Huntress EDR/ITDR license sync — daily (only if configured)
Schedule::command('huntress:sync-licenses')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\HuntressConfig::isConfigured());

// Huntress incident reconcile — hourly. Closes bridged tickets whose incident was
// auto-resolved upstream without firing the CW-Manage status webhook (only if configured).
Schedule::command('huntress:reconcile-incidents')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\HuntressConfig::isConfigured());

// Huntress escalation reconcile — hourly. Resolves bridged escalation tickets whose
// escalation was resolved upstream without firing the CW-Manage status webhook (only if
// configured). Escalation analogue of the incident reconcile above.
Schedule::command('huntress:reconcile-escalations')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\HuntressConfig::isConfigured());

// Control D DNS security license sync — daily (only if switched on + configured + clients mapped)
Schedule::command('controld:sync-licenses')
    ->dailyAt('05:10')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ControlDConfig::isEnabled()
        && \App\Support\ControlDConfig::isConfigured()
        && \App\Models\Client::whereNotNull('controld_org_id')->exists());

// Control D DNS device enrichment — daily (only if switched on + configured + clients mapped)
Schedule::command('controld:sync-devices')
    ->dailyAt('05:12')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ControlDConfig::isEnabled()
        && \App\Support\ControlDConfig::isConfigured()
        && \App\Models\Client::whereNotNull('controld_org_id')->exists());

// Zorus license + device sync — daily (only if switched on + configured + clients mapped)
Schedule::command('zorus:sync-licenses')
    ->dailyAt('05:18')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ZorusConfig::isEnabled()
        && \App\Support\ZorusConfig::isConfigured()
        && \App\Models\Client::whereNotNull('zorus_customer_id')->exists());

Schedule::command('zorus:sync-devices')
    ->dailyAt('05:20')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ZorusConfig::isEnabled()
        && \App\Support\ZorusConfig::isConfigured()
        && \App\Models\Client::whereNotNull('zorus_customer_id')->exists());

// ScreenConnect license counting — daily (only if switched on + configured).
// The switch is checked first, as for Control D and Zorus (#7926).
Schedule::command('screenconnect:count-licenses')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ScreenConnectConfig::isEnabled()
        && \App\Support\ScreenConnectConfig::isConfigured());

// Tactical RMM alert reconciliation — catch missed resolved webhooks
Schedule::command('tactical:reconcile-alerts')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\TacticalConfig::isEnabled());

// Tactical RMM device sync — every tactical_sync_interval_seconds (default 300),
// only if enabled + clients mapped. Registered everyMinute with a deferred
// throttle, the same shape as the offline-queue sweep below: the interval Setting
// is read at run time, never at schedule registration, so `php artisan` boots stay
// DB-free.
//
// This was dailyAt('05:32'), which left Tactical the only integration on a daily
// cadence and gave the 24h RMM staleness window no margin at all — a live machine
// could read Offline on nothing but sync lag. deviceSyncDue() goes LAST in the
// chain: a true result stamps the cache and consumes the tick, so it must not run
// ahead of the guards that decide whether the sync happens at all.
Schedule::command('tactical:sync-devices')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\TacticalConfig::isEnabled()
        && \App\Models\Client::whereNotNull('tactical_site_id')->exists()
        && \App\Support\TacticalConfig::deviceSyncDue());

// Asset watches (card K3VEcxtw). The poller reads GET agents/{id}/ for WATCHED
// assets only, every minute, bounded by asset_watch.poll_max_agents; with no armed
// watch it returns before any request. The expiry pass marks lapsed watches
// expired (firing never depends on it: the evaluator refuses a lapsed watch).
Schedule::command('assets:poll-watched')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\TacticalConfig::isEnabled()
        && \App\Models\AssetWatch::query()->armed()->exists());

Schedule::command('assets:expire-watches')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Tactical RMM script library sync — daily (only if enabled)
Schedule::command('tactical:sync-scripts')
    ->dailyAt('05:35')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\TacticalConfig::isEnabled());

// Offline-script queue fallback sweep (bd psa-xr84) — runs queued actions whose
// device is back online and expires stale ones. The device-sync hook + webhook
// fast-path are the low-latency triggers; this is the safety net at the configured
// interval (default 10 min). Registered everyMinute with a deferred throttle (so the
// interval Setting is read at run time, never at schedule registration). Runs
// whenever Tactical is configured so expiry still drains with either toggle off.
// OfflineActionSweep gates execution separately on the master and queue switches.
Schedule::command('tactical:sweep-queued-actions')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\TacticalConfig::isConfigured() && \App\Support\TacticalConfig::offlineQueueSweepDue());

// NinjaRMM backup usage + license sync — daily
Schedule::command('ninja:sync-backup')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\NinjaConfig::isEnabled() && \App\Models\Client::whereNotNull('ninja_org_id')->exists());

// Comet Backup usage + license sync — daily (only if configured + clients mapped)
Schedule::command('comet:sync-backup')
    ->dailyAt('05:40')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CometConfig::isConfigured()
        && \App\Models\Client::whereNotNull('comet_group_id')->exists());

// Servosity backup license sync — daily (only if switched on + configured + clients mapped)
Schedule::command('servosity:sync-licenses')
    ->dailyAt('05:45')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ServosityConfig::isEnabled()
        && \App\Support\ServosityConfig::isConfigured()
        && \App\Models\Client::whereNotNull('servosity_company_id')->exists());

// Servosity backup provisioning — hourly (only if switched on + configured + assets waiting)
Schedule::command('servosity:provision-backups')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\ServosityConfig::isEnabled()
        && \App\Support\ServosityConfig::isConfigured()
        && \App\Models\Asset::where('servosity_backup_enabled', true)
            ->whereNull('servosity_dr_backup_id')->exists());

Schedule::command('appriver:sync-licenses')
    ->dailyAt('05:50')
    ->withoutOverlapping()
    ->runInBackground()
    // Card 6abc5913: a previously-connected, now-disconnected login is logged under
    // [AppRiverSync] and raises/refreshes the Alerts Hub alert, not skipped silently.
    ->when(fn () => \App\Services\AppRiver\AppRiverLoginMonitor::scheduledSyncShouldRun());

// Printix license sync — daily
Schedule::command('printix:sync-licenses')
    ->dailyAt('05:52')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\PrintixConfig::isConfigured()
        && \App\Models\Client::whereNotNull('printix_tenant_id')->exists());

// CIPP M365 contact sync — daily (only if enabled + clients mapped)
Schedule::command('cipp:sync-contacts')
    ->dailyAt('05:55')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CippConfig::isContactSyncEnabled()
        && \App\Models\Client::whereNotNull('cipp_tenant_domain')->exists());

// CIPP Intune device sync — daily (only if device sync enabled + clients mapped)
Schedule::command('cipp:sync-devices')
    ->dailyAt('05:59')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CippConfig::isDeviceSyncEnabled()
        && \App\Models\Client::whereNotNull('cipp_tenant_domain')->exists());

// CIPP MCP tool catalog — optional weekly refresh of upstream tool metadata
Schedule::command('cipp:sync-mcp-catalog')
    ->weeklyOn(0, '06:05')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CippConfig::isMcpCatalogSyncEnabled());

// Carbon hardware requests — hourly read-only status read of open requests. Runs only
// while the hardware tenant switch and Carbon MCP are on; the client's ordering switch is checked per row.
Schedule::command('carbon:sync-order-status')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CarbonHardwareConfig::isEnabled());

// Carbon Connect MCP tool catalogue (card PEYvh4NL) — daily refresh of the tools Carbon
// publishes, so one that appears or disappears is picked up without a deploy. Runs only
// while Carbon MCP is switched on AND signed in.
Schedule::command('carbon:sync-mcp-catalog')
    ->dailyAt('06:07')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CarbonMcpConfig::isLive());

// CIPP tenant mail security posture — daily snapshot (transport, Safe Links, Safe Attachments)
Schedule::command('cipp:sync-tenant-security')
    ->dailyAt('06:01')
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\CippConfig::isConfigured()
        && \App\Models\Client::whereNotNull('cipp_tenant_domain')->exists());

// Contract assignment rules — daily reconciliation (event-driven handles real-time)
Schedule::command('contracts:evaluate-rules')
    ->dailyAt('05:15')
    ->withoutOverlapping()
    ->runInBackground();

// Tickets — auto-close resolved tickets after N days
Schedule::command('tickets:close-resolved')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->runInBackground();

// Billing — generate recurring invoices daily at 6 AM
Schedule::command('billing:generate')
    ->dailyAt('06:00')
    ->withoutOverlapping(10)
    ->runInBackground();

// Asset user assignment — match RMM last-logged-on-user to contacts
Schedule::command('assets:assign-users')
    ->dailyAt('06:15')
    ->withoutOverlapping()
    ->runInBackground();

// Asset health scores — recompute cached score + AI explanation daily, after
// the overnight vendor syncs (RMM, backup, M365) have refreshed the signals.
Schedule::command('assets:refresh-health')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->runInBackground();

// QBO — pull payment status every 4 hours (always runs)
Schedule::command('qbo:sync-invoices --pull-status')
    ->everyFourHours()
    ->withoutOverlapping(10)
    ->runInBackground();

// QBO — auto-push drafts every 4 hours (only if enabled in Settings)
Schedule::command('qbo:sync-invoices --push-drafts')
    ->everyFourHours()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => \App\Models\Setting::getValue('qbo_auto_push_invoices') === '1');

// QBO — pull bank balances and recent expenses daily (only if connected)
Schedule::command('qbo:sync-financials')
    ->dailyAt('05:40')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => (bool) \App\Models\Setting::getValue('qbo_realm_id') && (bool) \App\Models\Setting::getValue('qbo_access_token'));

// Stripe — pull payment status every 4 hours (always runs if configured)
Schedule::command('stripe:sync-invoices --pull-status')
    ->everyFourHours()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => \App\Support\StripeConfig::isConfigured());

// Stripe — auto-push drafts every 4 hours (only if enabled in Settings)
Schedule::command('stripe:sync-invoices --push-drafts')
    ->everyFourHours()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(fn () => \App\Models\Setting::getValue('stripe_auto_push_invoices') === '1');

// Microsoft Graph — renew webhook subscription (max lifetime ~3 days)
Schedule::command('email:subscription-renew')
    ->everyTwoHours()
    ->withoutOverlapping(10)
    ->runInBackground();

// Email — fallback poll for anything webhooks missed
Schedule::command('email:poll')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('email:intake-gauge')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

// Integrations — tell the operator (mail and Teams) when one needs attention. Reads
// stored state only; the 3-day reminder and the night hours are kept in IntegrationNotice.
Schedule::command('integrations:attention-notice')
    ->hourly()
    ->withoutOverlapping(10)
    ->runInBackground();

// AI Triage — review open tickets for status changes (only if enabled)
// Frequency configurable via triage_review_frequency_minutes setting (default: 60)
Schedule::command('triage:review-open')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(function () {
        // Trip-critical: the whole agent (close + reply + flag + emergency review) rides
        // this pass. The throttle decision lives in TriageSchedule (sign-safe + unit-tested)
        // after a Carbon-3 signed-diffInMinutes bug wedged it dead for 12.7h (psa-lqlu).
        if (! \App\Support\TriageSchedule::reviewPassDue()) {
            return false;
        }
        \App\Support\TriageSchedule::markReviewPassRun();

        return true;
    });

// Calls — resolve missing recordings from Plivo API (safety net for missed webhooks)
Schedule::command('calls:resolve-recordings')
    ->hourly()
    ->withoutOverlapping(5)
    ->runInBackground();

// Calls — report voicemail notifications withheld for want of end evidence and
// never released. Read-only: it counts and logs, and deliberately does NOT
// resend, because releasing a withheld email without end evidence is the defect
// the notify guard exists to prevent. Ordinary deferrals clear in the same
// request, so only markers older than the default 60-minute threshold count.
Schedule::command('calls:report-stranded-voicemail-deferrals')
    ->hourly()
    ->withoutOverlapping(5)
    ->runInBackground();

// Calls — finalise rows left with no ended_at that carry stored evidence they
// ended. Registered since its own leg landed but never scheduled, so every run
// has been by hand and the ongoing exposure never closed.
//
// --max-age-hours=48 is load-bearing, not tuning. The command's age filter is a
// FLOOR and --limit defaults to unlimited, so without a ceiling the first
// cadenced --apply run would sweep the entire history in one unattended minute:
// measured in production 2026-09-21, 219 rows back to May, 36 of them moving
// ringing -> missed, which puts them in the technicians' follow-up queue and the
// triage client context (Missed is in PhoneCall::scopeUnfollowedUp(); Ringing is
// not) - back-dated, unannounced. The window keeps this entry to fresh rows; the
// historical backlog is a separate, attended decision and the command reports
// the rows it excludes so that backlog stays visible.
//
// 48h sits well past the 2h floor and past a weekend-length redelivery gap.
// withoutOverlapping matters more than usual: an unbounded query on an hourly
// tick is the shape that overlaps.
Schedule::command('calls:finalise-stuck --apply --max-age-hours=48')
    ->hourly()
    ->withoutOverlapping(5)
    ->runInBackground();

// Prepay — forfeit unconsumed remainder of expired prepaid-time credits (daily,
// before reconcile/billing). No-op until a contract sets prepay_expiry_months.
Schedule::command('prepay:expire')
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();

// Prepay — check for low balances and trigger alerts/auto-top-ups
Schedule::command('prepay:check-balances')
    ->hourly()
    ->withoutOverlapping(5)
    ->runInBackground();

// Attachments — clean up orphaned uploads from abandoned editor sessions
Schedule::command('attachments:clean-orphans')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->runInBackground();

// Integrations — prune processed/terminal webhook rows older than 30 days
Schedule::command('integrations:prune-webhooks')
    ->dailyAt('04:05')
    ->withoutOverlapping()
    ->runInBackground();

// API Tokens — prune api_request_logs rows older than 90 days (ApiRequestLog::prunable)
Schedule::command('model:prune', ['--model' => [\App\Models\ApiRequestLog::class]])
    ->dailyAt('04:10')
    ->withoutOverlapping()
    ->runInBackground();

// Wiki — nightly maintenance sweeps (staleness/contradiction/link-lint/open-ticket/stale-only regen)
// withoutOverlapping(60): 60-minute overlap-lock guard for a scheduled command.
// NOT ->expireAfter() — that is queue-middleware-only and throws BadMethodCallException on Schedule events.
Schedule::command('wiki:maintain')
    ->dailyAt('03:00')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->when(fn () => \App\Support\WikiConfig::maintenanceEnabled());

// AI Technician — worker-liveness ping every 5 minutes; the worker processing it proves
// the technician queue is draining even when no tickets are flowing, and records the heartbeat.
Schedule::job(new \App\Jobs\TechnicianPing)
    ->everyFiveMinutes()
    ->when(fn () => \App\Support\TechnicianConfig::emergencyBackstopEnabled());

// AI Technician — dead-man's-switch: check the worker heartbeat AND the agent review-pass
// recency every minute, alerting the operator (self-throttled) if either is stale. Runs on
// the web/cron scheduler — fires even when the technician queue worker is down. Gated by
// EITHER subsystem so the review-pass staleness alarm still fires when only auto-review is on
// (psa-lqlu: the alarm must not be blind to the very stall it exists to catch).
Schedule::command('technician:heartbeat')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => TechnicianConfig::emergencyBackstopEnabled() || \App\Support\TriageConfig::autoReviewEnabled());

// AI Technician — daily operator digest at the operator-local configured time (default 08:00).
// Fires once per local day at the configured HH:MM minute; send is skipped inside the command
// when the subsystem is disabled, so the schedule guard is a cheap early-exit only.
Schedule::command('technician:digest')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(function () {
        if (! TechnicianConfig::enabled() || ! TechnicianConfig::digestEnabled()) {
            return false;
        }
        // Fire only at the operator-local digest minute, and only once per local day.
        $localNow = now()->setTimezone(AppTimezone::get());
        if ($localNow->format('H:i') !== TechnicianConfig::digestTimeLocal()) {
            return false;
        }
        $last = TechnicianConfig::lastDigestAt();

        return $last === null || $last->setTimezone(AppTimezone::get())->toDateString() !== $localNow->toDateString();
    });

// AI Technician — emergency backstop sweep: every minute, detect → group → escalate →
// honest max-hold for open tickets while the operator is away. Dormant: the ->when()
// guard fires nothing in prod while the subsystem is disabled, and the command itself
// early-exits on disabled too. The scan is intentionally NOT self-throttled (CO-17):
// Ticket::open() is cheap + indexed and re-detection is deduped by the open-emergency
// skip (CO-1), not by a cadence.
Schedule::command('technician:emergency-sweep')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => TechnicianConfig::emergencyBackstopEnabled());

// Scheduled execution: every minute, dispatch scheduled_authorizations whose window has
// opened and deliver their private result notes. There is no global on/off (the
// execute_at parameter on a granted tool is the feature); the sweep itself is a no-op
// on an empty table, and every dispatch re-checks the technician kill switch, clock
// health, token grant lineage and target identity before any vendor I/O.
Schedule::command('technician:scheduled-sweep')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// AI Technician — stale-claim reaper (psa-xz0z): return runs stranded in 'executing' by a
// process death or a DEPLOY (PHP-FPM restart mid-approval) to the approval queue, so an
// approvable action is never silently lost behind an "already handled" message. NOT config-gated:
// the approval path is core, and a run stranded before the subsystem was toggled off still needs
// recovering. everyMinute for fast recovery; the scan is a cheap indexed lookup on 'executing'.
Schedule::command('technician:reap-stale-claims')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// AI Technician — escalation degradation sweep: re-deliver unacked flag_attention
// escalations and advance them up the operator chain so nothing is ever silently
// stuck. Cadence (30 min) is less than the default reping window (120 min), so the
// sweep fires at least once before any window lapses. Dormant when escalation is off.
Schedule::command('agent:escalation-sweep')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => \App\Support\AgentConfig::escalationEnabled());

// Daily technician briefing — a personalized start-of-day digest (open tickets,
// SLA risks, overnight alerts, voicemails + AI-suggested next actions) emailed to
// each active technician at the operator-local configured time (default 07:00).
// Runs everyMinute and self-gates to fire once per local day at the configured
// minute (mirrors technician:digest); per-technician idempotency is enforced by
// the daily_briefings table. Ships dormant — briefing_enabled defaults to off.
Schedule::command('briefing:send-daily')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->when(function () {
        if (! \App\Support\BriefingConfig::isEnabled()) {
            return false;
        }

        return now()->setTimezone(AppTimezone::get())->format('H:i') === \App\Support\BriefingConfig::sendTimeLocal();
    });
