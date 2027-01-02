<?php

namespace Tests\Feature\IntegrationNotice;

use App\Enums\ClientStage;
use App\Models\Client;
use App\Models\Email;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\QboBankAccount;
use App\Models\QboExpense;
use App\Models\Setting;
use App\Services\AppRiver\AppRiverLicenseSyncService;
use App\Services\AppRiver\AppRiverLoginMonitor;
use App\Services\Carbon\CarbonMcpConnector;
use App\Services\Cipp\CippMcpConnector;
use App\Services\EmailService;
use App\Services\IntegrationNotice\IntegrationNotice;
use App\Services\IntegrationNotice\IntegrationProbes;
use App\Services\Teams\TeamsBotClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each condition that decides whether a problem is reported, one at a time: the
 * same old sync is a problem before the condition changes and is not one after it.
 */
class IntegrationNoticeSwitchesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_TEXT = 'EXCEPTIONTEXT-4d1e';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Noon Pacific, winter.
        $this->travelTo(CarbonImmutable::parse('2026-01-14 20:00:00', 'UTC'));
    }

    /** 'problem' or 'fine', read with an empty notebook. */
    private function probe(string $key): string
    {
        $memory = [];

        return (new IntegrationProbes)->problem($key, $memory) === null ? 'fine' : 'problem';
    }

    /** A sync that is set up, with one client whose license was last synced 51 hours ago. */
    private function oldSync(string $case): Client
    {
        [, $vendor, $column, $plain, $encrypted] = IntegrationNoticeTest::licenseSyncs()[$case];
        foreach ($plain as $name => $value) {
            Setting::setValue($name, $value);
        }
        foreach ($encrypted as $name => $value) {
            Setting::setEncrypted($name, $value);
        }
        $client = Client::factory()->create(['name' => 'Synthetic Client', $column => 'ref-'.uniqid()]);
        $type = LicenseType::create(['vendor' => $vendor, 'vendor_sku_id' => 'synthetic', 'name' => 'Synthetic', 'is_active' => true]);
        License::create([
            'license_type_id' => $type->id, 'client_id' => $client->id, 'vendor_ref' => $client->$column,
            'quantity' => 5, 'status' => 'active', 'synced_at' => now()->subHours(51),
        ]);

        return $client;
    }

    // ── license syncs ──

    /** @return array<string, array{0: string, 1: string, 2: string}> Comet has no switch of its own. */
    public static function switches(): array
    {
        return [
            'AppRiver' => ['AppRiver', 'appriver_sync', 'appriver_enabled'],
            'CIPP' => ['CIPP', 'cipp_sync', 'cipp_enabled'],
            'Huntress' => ['Huntress', 'huntress_sync', 'huntress_enabled'],
            'Mesh' => ['Mesh', 'mesh_sync', 'mesh_enabled'],
            'Control D' => ['Control D', 'controld_sync', 'controld_enabled'],
            'Zorus' => ['Zorus', 'zorus_sync', 'zorus_enabled'],
            'Servosity' => ['Servosity', 'servosity_sync', 'servosity_enabled'],
            'Printix' => ['Printix', 'printix_sync', 'printix_enabled'],
        ];
    }

    #[DataProvider('switches')]
    public function test_each_sync_is_silent_when_its_own_switch_is_off(string $case, string $key, string $switch): void
    {
        $this->oldSync($case);
        $this->assertSame('problem', $this->probe($key));

        Setting::setValue($switch, '0');
        $this->assertSame('fine', $this->probe($key));
    }

    /** @return array<string, array{0: string, 1: string}> case, key */
    public static function syncs(): array
    {
        return array_map(fn (array $row, string $case): array => [$case, $row[0]],
            IntegrationNoticeTest::licenseSyncs(), array_keys(IntegrationNoticeTest::licenseSyncs()));
    }

    #[DataProvider('syncs')]
    public function test_each_sync_is_silent_without_a_credential_and_not_with_an_unreadable_one(string $case, string $key): void
    {
        $this->oldSync($case);
        $encrypted = array_keys(IntegrationNoticeTest::licenseSyncs()[$case][4]);

        Setting::setValue($encrypted[0], 'not-encrypted');
        $this->assertSame('problem', $this->probe($key));

        Setting::whereIn('key', $encrypted)->delete();
        $this->assertSame('fine', $this->probe($key));
    }

    #[DataProvider('syncs')]
    public function test_a_suspended_license_with_a_count_is_not_a_good_sync(string $case, string $key): void
    {
        $client = $this->oldSync($case);
        $row = License::where('client_id', $client->id)->sole();
        $suspended = License::create([
            'license_type_id' => $row->license_type_id, 'client_id' => $client->id, 'vendor_ref' => 'synthetic-second',
            'quantity' => 5, 'status' => 'suspended', 'synced_at' => now()->subHour(),
        ]);
        $this->assertSame('problem', $this->probe($key));

        // The same row, active: now it is one.
        $suspended->update(['status' => 'active']);
        $this->assertSame('fine', $this->probe($key));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function clientsNoSyncReads(): array
    {
        return [
            'not mapped' => [['mesh_customer_id' => null]],
            'not active' => [['is_active' => false]],
            'a prospect' => [['stage' => ClientStage::Prospect]],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('clientsNoSyncReads')]
    public function test_a_sync_with_no_client_left_to_read_is_not_reported(array $change): void
    {
        $client = $this->oldSync('Mesh');
        $this->assertSame('problem', $this->probe('mesh_sync'));

        $client->forceFill($change)->save();
        $this->assertSame('fine', $this->probe('mesh_sync'));
    }

    public function test_appriver_is_not_reported_when_only_referred_clients_are_left(): void
    {
        $client = $this->oldSync('AppRiver');
        $this->assertSame('problem', $this->probe('appriver_sync'));

        Setting::setValue(AppRiverLicenseSyncService::REFERRED_CLIENTS_SETTING, json_encode([$client->id]));
        $this->assertSame('fine', $this->probe('appriver_sync'));
    }

    // ── QuickBooks: either of the two reads is a success ──

    public function test_the_quickbooks_sync_works_while_either_table_is_fresh(): void
    {
        Setting::setValue('qbo_realm_id', 'synthetic-realm');
        Setting::setEncrypted('qbo_access_token', 'synthetic-token');
        $old = now()->subHours(51);
        $account = QboBankAccount::create(['qbo_account_id' => '1', 'name' => 'Synthetic', 'current_balance' => 0, 'active' => true, 'qbo_synced_at' => $old]);
        $expense = QboExpense::create(['qbo_purchase_id' => '1', 'txn_date' => '2026-01-01', 'total_amount' => 1, 'qbo_synced_at' => $old]);
        $this->assertSame('problem', $this->probe('quickbooks_sync'));

        $expense->update(['qbo_synced_at' => now()]);
        $this->assertSame('fine', $this->probe('quickbooks_sync'));

        $expense->update(['qbo_synced_at' => $old]);
        $account->update(['qbo_synced_at' => now()]);
        $this->assertSame('fine', $this->probe('quickbooks_sync'));

        // Disconnected: old rows alone are not a problem.
        $account->update(['qbo_synced_at' => $old]);
        $this->assertSame('problem', $this->probe('quickbooks_sync'));
        Setting::where('key', 'qbo_access_token')->delete();
        $this->assertSame('fine', $this->probe('quickbooks_sync'));
    }

    // ── the mail poll ──

    public function test_the_mail_poll_is_silent_when_switched_off_or_without_a_mailbox(): void
    {
        Setting::setValue('graph_mailbox', 'support@example.test');
        Setting::setValue(IntegrationProbes::MAIL_POLL_OK_AT, now()->subHours(5)->toIso8601String());
        $this->assertSame('problem', $this->probe('mail_poll'));

        Setting::setValue('graph_enabled', '0');
        $this->assertSame('fine', $this->probe('mail_poll'));

        Setting::setValue('graph_enabled', '1');
        Setting::setValue('graph_mailbox', '');
        $this->assertSame('fine', $this->probe('mail_poll'));
    }

    public function test_a_poll_without_a_mailbox_is_not_recorded_as_a_success(): void
    {
        $this->artisan('email:poll');

        $this->assertNull(Setting::getValue(IntegrationProbes::MAIL_POLL_OK_AT));
    }

    // ── a renewal that got no answer, and one that was refused ──

    /** @return array<string, array{0: string, 1: string}> */
    public static function renewalCodes(): array
    {
        return [
            'unreachable' => ['unreachable (ConnectException)', 'fine'],
            'no response' => ['no response (ConnectionException)', 'fine'],
            'temporarily unavailable' => ['temporarily_unavailable', 'fine'],
            'server error' => ['server_error', 'fine'],
            'HTTP 500' => ['unknown_error (HTTP 500)', 'fine'],
            'HTTP 503' => ['unknown_error (HTTP 503)', 'fine'],
            'HTTP 429' => ['unknown_error (HTTP 429)', 'fine'],
            'HTTP 400' => ['invalid_grant (HTTP 400)', 'problem'],
            'HTTP 401' => ['unknown_error (HTTP 401)', 'problem'],
            'no code stored' => ['', 'problem'],
            'a refusal that names a no-answer word' => ['invalid_grant server_error', 'problem'],
        ];
    }

    #[DataProvider('renewalCodes')]
    public function test_only_a_renewal_that_got_no_answer_waits(string $code, string $expected): void
    {
        Setting::setEncrypted(CarbonMcpConnector::REFRESH_TOKEN_SETTING, 'synthetic-token');
        Setting::setValue('carbon_mcp_enabled', '1');
        Setting::setValue(CarbonMcpConnector::FAILED_AT, now()->subHour()->toIso8601String());
        Setting::setValue(CarbonMcpConnector::FAILED_CODE, $code);

        $this->assertSame($expected, $this->probe('carbon_login'));
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: array<string, string>}> */
    public static function renewals(): array
    {
        return [
            'Carbon' => ['carbon_login', CarbonMcpConnector::REFRESH_TOKEN_SETTING, CarbonMcpConnector::FAILED_AT, CarbonMcpConnector::FAILED_CODE, [
                'carbon_mcp_enabled' => '1',
            ]],
            'CIPP MCP' => ['cipp_mcp_login', CippMcpConnector::REFRESH_TOKEN_SETTING, CippMcpConnector::FAILED_AT, CippMcpConnector::FAILED_CODE, [
                'cipp_mcp_enabled' => '1', 'cipp_api_url' => 'https://cipp.example.test', 'cipp_tenant_id' => 'x', 'cipp_mcp_client_id' => 'x',
            ]],
        ];
    }

    /** @param  array<string, string>  $plain */
    #[DataProvider('renewals')]
    public function test_a_renewal_with_no_answer_waits_exactly_50_hours(string $key, string $token, string $failedAt, string $code, array $plain): void
    {
        foreach ($plain as $name => $value) {
            Setting::setValue($name, $value);
        }
        Setting::setEncrypted($token, 'synthetic-token');
        Setting::setValue($code, 'unknown_error (HTTP 503)');

        Setting::setValue($failedAt, now()->subHours(50)->addSecond()->toIso8601String());
        $this->assertSame('fine', $this->probe($key));

        Setting::setValue($failedAt, now()->subHours(50)->toIso8601String());
        $this->assertSame('problem', $this->probe($key));
    }

    public function test_a_refused_renewal_is_silent_once_the_sign_in_is_gone(): void
    {
        // With a client secret CIPP MCP stays configured when its sign-in is gone.
        Setting::setEncrypted('cipp_mcp_client_secret', 'synthetic-secret');
        foreach ([
            'carbon_login' => [CarbonMcpConnector::REFRESH_TOKEN_SETTING, CarbonMcpConnector::FAILED_AT, ['carbon_mcp_enabled' => '1']],
            'cipp_mcp_login' => [CippMcpConnector::REFRESH_TOKEN_SETTING, CippMcpConnector::FAILED_AT, [
                'cipp_mcp_enabled' => '1', 'cipp_api_url' => 'https://cipp.example.test', 'cipp_tenant_id' => 'x', 'cipp_mcp_client_id' => 'x',
            ]],
        ] as $key => [$token, $failedAt, $plain]) {
            foreach ($plain as $name => $value) {
                Setting::setValue($name, $value);
            }
            Setting::setEncrypted($token, 'synthetic-token');
            Setting::setValue($failedAt, now()->subHour()->toIso8601String());
            $this->assertSame('problem', $this->probe($key), $key);

            Setting::where('key', $token)->delete();
            $this->assertSame('fine', $this->probe($key), $key);
        }
    }

    /** @return list<string> what the command has open after one run, with its memory saved and read again each time */
    private function openAfterACheck(): array
    {
        // checkAndReadLog() sets up a dropped AppRiver sign-in, which is not what is read here.
        Setting::setValue('appriver_enabled', '0');
        Setting::setValue('technician_notify_email', 'operator@example.test');
        $this->checkAndReadLog(fn (): Email => new Email, 0);

        return array_keys(json_decode((string) Setting::getValue(IntegrationNotice::STATE_KEY), true)['open']);
    }

    /** A sign-in whose renewal failed at $at with $code. */
    private function failedRenewal(string $case, CarbonImmutable $at, string $code): string
    {
        [$key, $token, $failedAt, $failedCode, $plain] = self::renewals()[$case];
        foreach ($plain as $name => $value) {
            Setting::setValue($name, $value);
        }
        Setting::setEncrypted($token, 'synthetic-token');
        Setting::setValue($failedAt, $at->toIso8601String());
        Setting::setValue($failedCode, $code);

        return $key;
    }

    #[DataProvider('renewals')]
    public function test_a_refusal_is_not_carried_to_a_new_failure_seconds_later(string $key): void
    {
        $case = (string) $this->dataName();
        $refused = CarbonImmutable::now()->subMinutes(30);

        $this->failedRenewal($case, $refused, 'invalid_grant (HTTP 400)');
        $this->assertSame([$key], $this->openAfterACheck());

        // A renewal worked and the next one failed, with no check in between.
        $failed = $refused->addSecond();
        $this->failedRenewal($case, $failed, 'unknown_error (HTTP 503)');
        $this->assertSame([], $this->openAfterACheck());

        // It waits its 50 hours, and is then reported.
        $this->travelTo($failed->addHours(50)->subSecond());
        $this->assertSame([], $this->openAfterACheck());
        $this->travelTo($failed->addHours(50));
        $this->assertSame([$key], $this->openAfterACheck());
    }

    public function test_a_refusal_at_one_vendor_says_nothing_about_another_that_failed_at_the_same_moment(): void
    {
        $now = CarbonImmutable::now();
        $at = $now->subMinutes(30);
        foreach ([['Carbon', 'CIPP MCP'], ['CIPP MCP', 'Carbon']] as [$refused, $noAnswer]) {
            $this->travelTo($now);
            $memory = [];
            $probes = new IntegrationProbes;
            $refusedKey = $this->failedRenewal($refused, $at, 'invalid_grant (HTTP 400)');
            $noAnswerKey = $this->failedRenewal($noAnswer, $at, 'unknown_error (HTTP 503)');

            $this->assertSame($at->toIso8601String(), $probes->problem($refusedKey, $memory)['recorded']?->toIso8601String(), $refusedKey);
            $this->assertNull($probes->problem($noAnswerKey, $memory), $noAnswerKey);

            $this->travelTo($at->addHours(50));
            $this->assertSame($at->toIso8601String(), $probes->problem($noAnswerKey, $memory)['recorded']?->toIso8601String(), $noAnswerKey);
        }
    }

    // ── the message and its record ──

    /** @return list<array{channel: string, reason: string}> */
    private function checkAndReadLog(callable $mail, int $exit = 1): array
    {
        $lines = [];
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->andReturnUsing($mail));
        $this->mock(TeamsBotClient::class, fn (MockInterface $m) => $m->shouldReceive('sendMessageWithMentions')->andReturn(true));
        Setting::setValue('teams_chet_routing_enabled', '1');
        Setting::setValue('teams_chet_conversation_id', 'conv-synthetic');
        Setting::setValue('teams_escalation_service_url', 'https://smba.trafficmanager.net/amer/');
        Setting::setValue('appriver_connected_at', now()->subDays(30)->toDateTimeString());
        Log::listen(function ($record) use (&$lines): void {
            if (str_starts_with((string) $record->message, '[IntegrationNotice]')) {
                $lines[] = $record->context;
            }
        });
        $this->artisan('integrations:attention-notice')->assertExitCode($exit);

        return $lines;
    }

    /** @return list<string> */
    private function deliveredChannels(): array
    {
        return array_keys(json_decode((string) Setting::getValue(IntegrationNotice::STATE_KEY), true)['channels']);
    }

    public function test_a_missing_notify_address_is_not_a_delivery(): void
    {
        $lines = $this->checkAndReadLog(fn () => $this->fail('no address, so no mail'));

        $this->assertSame([['channel' => 'mail', 'reason' => 'no_address_set']], $lines);
        $this->assertSame(['teams'], $this->deliveredChannels());
    }

    public function test_a_failed_mail_logs_the_class_and_not_the_message(): void
    {
        Setting::setValue('technician_notify_email', 'operator@example.test');
        $lines = $this->checkAndReadLog(fn () => throw new \RuntimeException(self::SECRET_TEXT));

        $this->assertSame([['channel' => 'mail', 'reason' => 'RuntimeException']], $lines);
        $this->assertSame(['teams'], $this->deliveredChannels());
    }

    public function test_a_check_that_throws_logs_the_class_and_not_the_message(): void
    {
        $this->mock(IntegrationProbes::class, fn (MockInterface $m) => $m->shouldReceive('problem')
            ->andReturnUsing(fn (string $key) => $key === 'mesh_sync' ? throw new \RuntimeException(self::SECRET_TEXT) : null));
        $lines = [];
        Log::listen(function ($record) use (&$lines): void {
            $lines[] = $record->context;
        });
        $this->artisan('integrations:attention-notice')->assertExitCode(0);

        $this->assertSame([['check' => 'mesh_sync', 'exception' => 'RuntimeException']], $lines);
    }

    public function test_a_drop_with_no_recorded_time_says_when_this_check_first_saw_it(): void
    {
        $bodies = [];
        Setting::setValue('technician_notify_email', 'operator@example.test');
        $this->checkAndReadLog(function (string $to, string $subject, string $body) use (&$bodies): Email {
            $bodies[] = $body;

            return new Email;
        }, 0);
        $this->assertNull(Setting::getValue(AppRiverLoginMonitor::DROPPED_AT));

        $this->assertSame('AppRiver needs you: its sign-in has dropped. This check first saw it on 1/14/2026 at 12:00 PM Pacific. '
            .'License counts used for billing do not update until it is reconnected. '
            .'Reconnect it in Settings > Integrations > AppRiver (OpenText) M365 Licensing.', explode("\n\n", $bodies[0])[0]);
    }

    /** @return array<string, array{0: string, 1: string}> UTC time of the drop, as the message must write it */
    public static function clockTimes(): array
    {
        return [
            'evening' => ['2026-01-13 04:05:00', '1/12/2026 at 8:05 PM Pacific'],
            'morning' => ['2026-01-13 17:07:00', '1/13/2026 at 9:07 AM Pacific'],
            'just after midnight' => ['2026-01-13 08:09:00', '1/13/2026 at 12:09 AM Pacific'],
            'in summer, on a one-digit day' => ['2025-07-06 04:05:00', '7/5/2025 at 9:05 PM Pacific'],
        ];
    }

    #[DataProvider('clockTimes')]
    public function test_the_message_writes_the_time_on_a_12_hour_clock(string $utc, string $written): void
    {
        $bodies = [];
        Setting::setValue('technician_notify_email', 'operator@example.test');
        Setting::setValue(AppRiverLoginMonitor::DROPPED_AT, CarbonImmutable::parse($utc, 'UTC')->toIso8601String());
        $this->checkAndReadLog(function (string $to, string $subject, string $body) use (&$bodies): Email {
            $bodies[] = $body;

            return new Email;
        }, 0);

        $this->assertSame("AppRiver needs you: its sign-in has dropped. The PSA recorded this on {$written}.",
            explode(' License counts', $bodies[0])[0]);
    }
}
