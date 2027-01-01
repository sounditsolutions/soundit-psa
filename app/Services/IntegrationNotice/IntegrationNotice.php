<?php

namespace App\Services\IntegrationNotice;

use App\Models\Setting;
use App\Services\Agent\Escalation\OperatorDelivery;
use App\Services\EmailService;
use App\Support\TeamsBotConfig;
use App\Support\TechnicianConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Tells the operator, by mail and in the operator Teams chat, which integrations
 * need a person. All open problems go in one message.
 *
 * Each channel keeps its own record of which problems it has delivered and when.
 * A channel is due when it has not yet delivered one of the open problems, or when
 * REMIND_DAYS have passed since its last delivery. So a new problem is never held
 * back by an older one's reminder, and a channel that failed tries again at the
 * next check while the one that worked stays quiet.
 *
 * It writes one settings key, STATE_KEY, and nothing else of its own.
 */
class IntegrationNotice
{
    public const STATE_KEY = 'integration_attention_state';

    public const REMIND_DAYS = 3;

    private const TIMEZONE = 'America/Los_Angeles';

    private const QUIET_FROM_HOUR = 23;

    private const QUIET_UNTIL_HOUR = 8;

    private const COUNTS = ' The last counts came in on %s. License counts used for billing can be out of date.';

    /** What stopped, since when (%s), what it affects, where to fix it. Card names as on the Integrations page. */
    public const TEXT = [
        'appriver_login' => 'AppRiver needs you: its sign-in has dropped. The PSA recorded this on %s. License counts used for billing do not update until it is reconnected. Reconnect it in Settings > Integrations > AppRiver (OpenText) M365 Licensing.',
        'quickbooks_login' => 'QuickBooks needs you: the PSA no longer has its sign-in. It was last seen signed in on %s. Invoices, payments and bank balances do not sync until it is reconnected. Reconnect it in Settings > Integrations > QuickBooks Online.',
        'cipp_mcp_login' => 'CIPP needs you: the PSA could not renew its CIPP MCP sign-in. This first failed on %s, and no renewal has worked since. Some CIPP tools for the AI assistants can fail until it is reconnected. Reconnect it in Settings > Integrations > CIPP / Microsoft 365.',
        'carbon_login' => 'Carbon needs you: the PSA could not renew its Carbon sign-in. This first failed on %s, and no renewal has worked since. Hardware requests and the Carbon tools can fail until it is reconnected. Reconnect it in Settings > Integrations > Carbon Connect (MCP).',
        'appriver_sync' => 'AppRiver needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > AppRiver (OpenText) M365 Licensing.',
        'cipp_sync' => 'CIPP needs you: its daily Microsoft 365 license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > CIPP / Microsoft 365.',
        'huntress_sync' => 'Huntress needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Huntress EDR / ITDR.',
        'mesh_sync' => 'Mesh needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Mesh Email Security.',
        'controld_sync' => 'Control D needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Control D DNS Security.',
        'zorus_sync' => 'Zorus needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Zorus DNS Security.',
        'comet_sync' => 'Comet needs you: its daily backup sync has brought in no counts for more than 2 days. The last counts came in on %s. Backup counts used for billing can be out of date. Check it in Settings > Integrations > Comet Backup.',
        'servosity_sync' => 'Servosity needs you: its daily backup license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Servosity Backup.',
        'printix_sync' => 'Printix needs you: its daily license sync has brought in no counts for more than 2 days.'.self::COUNTS.' Check it in Settings > Integrations > Printix (Tungsten Automation).',
        'quickbooks_sync' => 'QuickBooks needs you: its daily finance sync has brought in nothing for more than 2 days. The last bank balances or expenses came in on %s. The bank balances and expenses in the PSA can be out of date. Check it in Settings > Integrations > QuickBooks Online.',
        'mail_poll' => 'Email needs you: the PSA has had no successful check of the support mailbox for 2 hours or more. The last one was on %s. New email can arrive late in the PSA, or not at all. Check it in Settings > Integrations > Microsoft Graph (Email).',
    ];

    /** Used when the start was not recorded anywhere: the time is then this check's own. */
    private const APPRIVER_LOGIN_FIRST_SEEN = 'AppRiver needs you: its sign-in has dropped. This check first saw it on %s. License counts used for billing do not update until it is reconnected. Reconnect it in Settings > Integrations > AppRiver (OpenText) M365 Licensing.';

    private const FOOTER = 'This message comes again every 3 days while a problem is open, and sooner when a new one starts.';

    private const TEST_SUBJECT = 'TEST: integration notices from the PSA';

    private const TEST_BODY = 'TEST: this is a test of the notice the PSA sends when an integration needs attention. It does not report a problem, and you do not need to do anything.';

    public function __construct(
        private readonly IntegrationProbes $probes,
        private readonly EmailService $email,
        private readonly OperatorDelivery $delivery,
    ) {}

    /** @return array{open: list<string>, quiet: bool, delivered: array<string, bool>} */
    public function check(): array
    {
        $state = json_decode((string) Setting::getValue(self::STATE_KEY, ''), true);
        $state = is_array($state) ? $state : [];
        $memory = $state['memory'] ?? [];
        $open = [];

        foreach (IntegrationProbes::keys() as $key) {
            $before = $state['open'][$key] ?? null;

            try {
                $problem = $this->probes->problem($key, $memory);
            } catch (\Throwable $e) {
                // Not known is neither fine nor broken: an open problem stays open.
                // The class only: a query exception's message carries its bindings.
                Log::warning('[IntegrationNotice] Could not check an integration', ['check' => $key, 'exception' => class_basename($e)]);
                if ($before !== null) {
                    $open[$key] = $before;
                }

                continue;
            }

            if ($problem === null) {
                continue;
            }

            $recorded = $problem['recorded']?->toIso8601String();
            // A different recorded time means it worked in between: a new start.
            $same = $before !== null
                && ($before['recorded'] === null || $recorded === null || $before['recorded'] === $recorded);
            $open[$key] = [
                'started' => $same ? $before['started'] : now()->toIso8601String(),
                'recorded' => $recorded,
            ];
        }

        $state = ['memory' => $memory, 'open' => $open, 'channels' => $open === [] ? [] : ($state['channels'] ?? [])];
        $this->save($state);

        $quiet = self::isQuietHour();
        $delivered = [];

        if ($open !== [] && ! $quiet) {
            [$subject, $body] = self::message($open);

            foreach (['mail', 'teams'] as $channel) {
                if (! self::isDue($state['channels'][$channel] ?? [], $open)) {
                    continue;
                }
                $delivered[$channel] = $this->send($channel, $subject, $body);
                if ($delivered[$channel]) {
                    $state['channels'][$channel] = [
                        'sent_at' => now()->toIso8601String(),
                        'told' => array_map(fn (array $p): string => $p['started'], $open),
                    ];
                    // Saved per channel, so a crash in the next one cannot repeat this one.
                    $this->save($state);
                }
            }
        }

        return ['open' => array_keys($open), 'quiet' => $quiet, 'delivered' => $delivered];
    }

    /**
     * One message marked as a test on each channel. Reads no integration and
     * leaves the state alone.
     *
     * @return array<string, bool>
     */
    public function sendTest(): array
    {
        return [
            'mail' => $this->send('mail', self::TEST_SUBJECT, self::TEST_BODY),
            'teams' => $this->send('teams', self::TEST_SUBJECT, self::TEST_BODY),
        ];
    }

    public static function isQuietHour(): bool
    {
        $hour = (int) now()->setTimezone(self::TIMEZONE)->format('G');

        return $hour >= self::QUIET_FROM_HOUR || $hour < self::QUIET_UNTIL_HOUR;
    }

    /**
     * @param  array{sent_at?: string, told?: array<string, string>}  $channel
     * @param  array<string, array{started: string, recorded: ?string}>  $open
     */
    private static function isDue(array $channel, array $open): bool
    {
        foreach ($open as $key => $problem) {
            if (($channel['told'][$key] ?? null) !== $problem['started']) {
                return true;
            }
        }

        return CarbonImmutable::parse($channel['sent_at'])->addDays(self::REMIND_DAYS)->lte(now());
    }

    /**
     * @param  array<string, array{started: string, recorded: ?string}>  $open
     * @return array{0: string, 1: string}
     */
    private static function message(array $open): array
    {
        $count = count($open);
        $subject = $count === 1 ? 'PSA: an integration needs attention' : "PSA: {$count} integration problems need attention";

        $lines = [];
        foreach ($open as $key => $problem) {
            $text = $key === 'appriver_login' && $problem['recorded'] === null ? self::APPRIVER_LOGIN_FIRST_SEEN : self::TEXT[$key];
            $when = CarbonImmutable::parse($problem['recorded'] ?? $problem['started'])->setTimezone(self::TIMEZONE);
            $lines[] = sprintf($text, $when->format('n/j/Y \a\t g:i A').' Pacific');
        }

        // Blank lines between them: a single line break is lost in Teams.
        return [$subject, implode("\n\n", [...$lines, self::FOOTER])];
    }

    /** True only when the channel accepted the message. Never throws. */
    private function send(string $channel, string $subject, string $body): bool
    {
        $reason = 'not_accepted';
        try {
            if ($channel === 'mail') {
                $to = TechnicianConfig::notifyEmail();
                if ($to !== null) {
                    $this->email->sendNew($to, $subject, $body);

                    return true;
                }
                $reason = 'no_address_set';
            } elseif ($this->delivery->send(
                // No recipient: with one, send() also mails them, and the mail channel already does.
                null,
                TeamsBotConfig::chetConversationId(),
                TeamsBotConfig::escalationServiceUrl(),
                $subject,
                // The bot posts the body only, so the subject is its first line.
                $subject."\n\n".$body,
            )->posted) {
                return true;
            }
        } catch (\Throwable $e) {
            $reason = class_basename($e);
        }

        Log::warning('[IntegrationNotice] Channel did not deliver', ['channel' => $channel, 'reason' => $reason]);

        return false;
    }

    /** @param  array<string, mixed>  $state */
    private function save(array $state): void
    {
        Setting::setValue(self::STATE_KEY, json_encode($state));
    }
}
