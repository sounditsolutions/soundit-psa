<?php

namespace Tests\Feature\IntegrationNotice;

use App\Models\Client;
use App\Models\Email;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\QboBankAccount;
use App\Models\Setting;
use App\Services\AppRiver\AppRiverLoginMonitor;
use App\Services\Carbon\CarbonMcpConnector;
use App\Services\Cipp\CippMcpConnector;
use App\Services\EmailService;
use App\Services\IntegrationNotice\IntegrationNotice;
use App\Services\IntegrationNotice\IntegrationProbes;
use App\Services\Teams\TeamsBotClient;
use App\Services\Technician\Notify\TeamsNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What is reported, when, and on which channel. The real OperatorDelivery runs, at
 * the settings production uses (legacy bot off, Chet routing on, no webhook); only
 * the two transports are replaced, and each records what it was given.
 */
class IntegrationNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = 'Synthetic Client 7f3a';

    private const VENDOR_TEXT = 'VENDORTEXT-91c2';

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];

    /** @var list<string> */
    private array $posts = [];

    private bool $mailThrows = false;

    private bool $teamsThrows = false;

    /** @var list<string> */
    private array $probeWarnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Noon Pacific, winter.
        $this->travelTo(CarbonImmutable::parse('2026-01-14 20:00:00', 'UTC'));

        Setting::setValue('technician_notify_email', 'operator@example.test');
        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '1');
        Setting::setValue('teams_chet_conversation_id', 'conv-synthetic');
        Setting::setValue('teams_escalation_service_url', 'https://smba.trafficmanager.net/amer/');

        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')
            ->andReturnUsing(function (string $to, string $subject, string $body): Email {
                if ($this->mailThrows) {
                    throw new \RuntimeException('mail is down');
                }
                $this->mails[] = compact('to', 'subject', 'body');

                return new Email;
            }));
        $this->mock(TeamsBotClient::class, fn (MockInterface $m) => $m->shouldReceive('sendMessageWithMentions')
            ->andReturnUsing(function (string $url, string $conversation, string $text): bool {
                if ($this->teamsThrows) {
                    throw new \RuntimeException('teams is down');
                }
                $this->posts[] = $text;

                return true;
            }));
        $this->mock(TeamsNotifier::class, fn (MockInterface $m) => $m->shouldReceive('post')->never());

        Log::listen(function ($record): void {
            if (str_contains((string) $record->message, 'Could not check an integration')) {
                $this->probeWarnings[] = json_encode($record->context);
            }
        });
    }

    private function runCheck(): void
    {
        $this->artisan('integrations:attention-notice');
        $this->assertSame([], $this->probeWarnings, 'a probe threw');
    }

    /** @return array{0: int, 1: int} mails, posts */
    private function sent(): array
    {
        return [count($this->mails), count($this->posts)];
    }

    /** @return list<string> */
    private function open(): array
    {
        return array_keys(json_decode((string) Setting::getValue(IntegrationNotice::STATE_KEY), true)['open']);
    }

    private function dropAppRiver(): void
    {
        Setting::setValue('appriver_connected_at', now()->subDays(30)->toDateTimeString());
        Setting::setValue(AppRiverLoginMonitor::DROPPED_AT, now()->subDays(2)->toIso8601String());
    }

    private function breakCipp(string $code = 'invalid_grant '.self::VENDOR_TEXT): void
    {
        Setting::setValue('cipp_mcp_enabled', '1');
        Setting::setValue('cipp_api_url', 'https://cipp.example.test');
        Setting::setValue('cipp_tenant_id', 'synthetic-tenant');
        Setting::setValue('cipp_mcp_client_id', 'synthetic-app');
        Setting::setEncrypted(CippMcpConnector::REFRESH_TOKEN_SETTING, 'synthetic-token');
        Setting::setValue(CippMcpConnector::FAILED_AT, now()->subHour()->toIso8601String());
        Setting::setValue(CippMcpConnector::FAILED_CODE, $code);
    }

    private function breakCarbon(string $code = 'invalid_grant (HTTP 400)'): void
    {
        Setting::setValue('carbon_mcp_enabled', '1');
        Setting::setEncrypted(CarbonMcpConnector::REFRESH_TOKEN_SETTING, 'synthetic-token');
        Setting::setValue(CarbonMcpConnector::FAILED_AT, now()->subHour()->toIso8601String());
        Setting::setValue(CarbonMcpConnector::FAILED_CODE, $code);
    }

    private function connectQuickBooks(): void
    {
        Setting::setValue('qbo_realm_id', 'synthetic-realm');
        Setting::setEncrypted('qbo_access_token', 'synthetic-token');
    }

    private function loseQuickBooks(): void
    {
        $this->connectQuickBooks();
        $this->runCheck();
        Setting::whereIn('key', ['qbo_realm_id', 'qbo_access_token'])->delete();
    }

    /** Mesh set up, with one client's license last synced at $syncedAt. */
    private function mesh(CarbonImmutable $syncedAt, string $name = self::CLIENT): License
    {
        Setting::setEncrypted('mesh_api_key', 'synthetic-key');

        return $this->license('mesh', 'mesh_customer_id', $syncedAt, $name);
    }

    private function license(string $vendor, string $column, CarbonImmutable $syncedAt, string $name = self::CLIENT): License
    {
        $client = Client::factory()->create(['name' => $name, $column => 'ref-'.uniqid()]);
        $type = LicenseType::firstOrCreate(['vendor' => $vendor, 'vendor_sku_id' => 'synthetic'], ['name' => 'Synthetic', 'is_active' => true]);

        return License::create([
            'license_type_id' => $type->id, 'client_id' => $client->id, 'vendor_ref' => $client->$column,
            'quantity' => 5, 'status' => 'active', 'synced_at' => $syncedAt,
        ]);
    }

    private function hoursAgo(int $hours): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours($hours);
    }

    // ── 1. dropped sign-ins ──

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function signIns(): array
    {
        return [
            'AppRiver' => ['dropAppRiver', 'appriver_login', 'AppRiver needs you: its sign-in has dropped.'],
            'QuickBooks' => ['loseQuickBooks', 'quickbooks_login', 'QuickBooks needs you: the PSA no longer has its sign-in.'],
            'CIPP MCP' => ['breakCipp', 'cipp_mcp_login', 'CIPP needs you: the PSA could not renew its CIPP MCP sign-in.'],
            'Carbon' => ['breakCarbon', 'carbon_login', 'Carbon needs you: the PSA could not renew its Carbon sign-in.'],
        ];
    }

    #[DataProvider('signIns')]
    public function test_a_dropped_sign_in_is_reported_on_both_channels(string $break, string $key, string $sentence): void
    {
        $this->runCheck();
        $this->assertSame([0, 0], $this->sent(), 'control: nothing is wrong yet');

        $this->{$break}();
        $this->runCheck();

        $this->assertSame([$key], $this->open());
        $this->assertSame([1, 1], $this->sent());
        $this->assertSame('operator@example.test', $this->mails[0]['to']);
        $this->assertStringContainsString($sentence, $this->mails[0]['body']);
        $this->assertStringContainsString($sentence, $this->posts[0]);
    }

    public function test_a_renewal_with_no_answer_waits_as_long_as_a_daily_sync(): void
    {
        $this->breakCarbon('no response (ConnectionException)');
        $this->runCheck();
        $this->assertSame([], $this->open());

        $this->travel(50)->hours();
        $this->runCheck();
        $this->assertSame(['carbon_login'], $this->open());
    }

    // ── 2. 50 hours ──

    /** @return array<string, array{0: int, 1: list<string>}> */
    public static function ages(): array
    {
        $minute = 60;

        return [
            '49 h' => [49 * 3600, []],
            '50 h less a minute' => [50 * 3600 - $minute, []],
            '50 h' => [50 * 3600, ['mesh_sync']],
            '51 h' => [51 * 3600, ['mesh_sync']],
        ];
    }

    /** @param  list<string>  $open */
    #[DataProvider('ages')]
    public function test_a_daily_sync_is_reported_from_50_hours(int $seconds, array $open): void
    {
        $this->mesh(CarbonImmutable::now()->subSeconds($seconds));
        $this->runCheck();

        $this->assertSame($open, $this->open());
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>, 4: array<string, string>}> */
    public static function licenseSyncs(): array
    {
        return [
            'AppRiver' => ['appriver_sync', 'appriver', 'appriver_customer_id', [], ['appriver_access_token' => 'x']],
            'CIPP' => ['cipp_sync', 'cipp_m365', 'cipp_tenant_domain', ['cipp_api_url' => 'https://cipp.example.test', 'cipp_tenant_id' => 'x', 'cipp_client_id' => 'x'], ['cipp_client_secret' => 'x']],
            'Huntress' => ['huntress_sync', 'huntress', 'huntress_organization_id', [], ['huntress_api_key' => 'x', 'huntress_api_secret' => 'x']],
            'Mesh' => ['mesh_sync', 'mesh', 'mesh_customer_id', [], ['mesh_api_key' => 'x']],
            'Control D' => ['controld_sync', 'controld', 'controld_org_id', [], ['controld_api_key' => 'x']],
            'Zorus' => ['zorus_sync', 'zorus', 'zorus_customer_id', [], ['zorus_api_key' => 'x']],
            'Comet' => ['comet_sync', 'comet', 'comet_group_id', ['comet_server_url' => 'https://comet.example.test'], ['comet_admin_user' => 'x', 'comet_admin_password' => 'x']],
            'Servosity' => ['servosity_sync', 'servosity', 'servosity_company_id', [], ['servosity_api_token' => 'x']],
            'Printix' => ['printix_sync', 'printix', 'printix_tenant_id', ['printix_partner_id' => 'x'], ['printix_client_id' => 'x', 'printix_client_secret' => 'x']],
        ];
    }

    /**
     * @param  array<string, string>  $plain
     * @param  array<string, string>  $encrypted
     */
    #[DataProvider('licenseSyncs')]
    public function test_every_covered_license_sync_is_read_from_its_own_rows(string $key, string $vendor, string $column, array $plain, array $encrypted): void
    {
        foreach ($plain as $name => $value) {
            Setting::setValue($name, $value);
        }
        foreach ($encrypted as $name => $value) {
            Setting::setEncrypted($name, $value);
        }
        $license = $this->license($vendor, $column, $this->hoursAgo(51));
        // Another vendor's fresh row must not hide it.
        $this->license('synthetic_other', $column, $this->hoursAgo(1));

        $this->runCheck();
        $this->assertSame([$key], $this->open());

        $license->update(['synced_at' => now()]);
        $this->runCheck();
        $this->assertSame([], $this->open());
    }

    public function test_the_quickbooks_finance_sync_is_reported(): void
    {
        $this->connectQuickBooks();
        $account = QboBankAccount::create(['qbo_account_id' => '1', 'name' => 'Synthetic', 'current_balance' => 0, 'active' => true, 'qbo_synced_at' => $this->hoursAgo(49)]);
        $this->runCheck();
        $this->assertSame([], $this->open());

        $account->update(['qbo_synced_at' => $this->hoursAgo(51)]);
        Setting::where('key', IntegrationNotice::STATE_KEY)->delete();
        $this->runCheck();
        $this->assertSame(['quickbooks_sync'], $this->open());
    }

    // ── 3. switched off or never set up ──

    public function test_a_switched_off_integration_is_not_reported(): void
    {
        $this->dropAppRiver();
        $this->breakCipp();
        $this->breakCarbon();
        $this->mesh($this->hoursAgo(90));
        $switches = ['appriver_enabled', 'cipp_enabled', 'carbon_mcp_enabled', 'mesh_enabled'];
        foreach ($switches as $switch) {
            Setting::setValue($switch, '0');
        }

        $this->runCheck();
        $this->assertSame([], $this->open());
        $this->assertSame([0, 0], $this->sent());

        // Control: the same four are problems once switched on, except that Mesh gets
        // its full 50 hours from the moment it came back.
        foreach ($switches as $switch) {
            Setting::setValue($switch, '1');
        }
        $this->runCheck();
        $this->assertSame(['appriver_login', 'cipp_mcp_login', 'carbon_login'], $this->open());

        $this->travel(50)->hours();
        $this->runCheck();
        $this->assertContains('mesh_sync', $this->open());
    }

    public function test_a_never_set_up_integration_is_not_reported(): void
    {
        $this->license('mesh', 'mesh_customer_id', $this->hoursAgo(90));
        $this->runCheck();

        $this->assertSame([], $this->open());
    }

    // ── 4, 9, 10. how often ──

    public function test_the_reminder_comes_at_3_days_and_not_before(): void
    {
        $this->dropAppRiver();
        $this->runCheck();
        $this->runCheck();
        $this->travel(3 * 86400 - 60)->seconds();
        $this->runCheck();
        $this->assertSame([1, 1], $this->sent());

        $this->travel(60)->seconds();
        $this->runCheck();
        $this->assertSame([2, 2], $this->sent());
    }

    public function test_a_new_problem_is_sent_at_once_and_lists_the_older_one_too(): void
    {
        $this->dropAppRiver();
        $this->runCheck();
        $this->travel(1)->days();
        $this->breakCarbon();
        $this->runCheck();

        $this->assertSame([2, 2], $this->sent());
        $this->assertSame('PSA: 2 integration problems need attention', $this->mails[1]['subject']);
        foreach (['AppRiver needs you', 'Carbon needs you'] as $part) {
            $this->assertStringContainsString($part, $this->mails[1]['body']);
            $this->assertStringContainsString($part, $this->posts[1]);
        }

        // That message named both, so the 3 days run from it.
        $this->travel(2)->days();
        $this->runCheck();
        $this->assertSame([2, 2], $this->sent());
    }

    public function test_a_problem_that_ends_and_comes_back_is_a_new_start(): void
    {
        $this->dropAppRiver();
        $this->breakCarbon();
        $this->runCheck();

        Setting::setValue(CarbonMcpConnector::FAILED_AT, null);
        $this->travel(1)->hours();
        $this->runCheck();
        $this->assertSame([1, 1], $this->sent(), 'an ending sends nothing');

        $this->travel(1)->hours();
        $this->breakCarbon();
        $this->runCheck();
        $this->assertSame([2, 2], $this->sent());
    }

    public function test_an_end_and_return_between_two_checks_is_a_new_start(): void
    {
        $this->breakCarbon();
        $this->runCheck();
        $this->travel(2)->hours();
        $this->breakCarbon();
        $this->runCheck();

        $this->assertSame([2, 2], $this->sent());
    }

    /** The connectors keep FAILED_AT and store the newest code, so a refusal can be followed by no answer. */
    public function test_a_refused_renewal_stays_one_problem_when_the_vendor_then_gives_no_answer(): void
    {
        $this->breakCarbon();
        $this->runCheck();
        $this->assertSame([1, 1], $this->sent());

        foreach (['unknown_error (HTTP 503)', 'invalid_grant (HTTP 400)', 'no response (ConnectionException)'] as $code) {
            $this->travel(1)->hours();
            Setting::setValue(CarbonMcpConnector::FAILED_CODE, $code);
            $this->runCheck();
            $this->assertSame(['carbon_login'], $this->open(), $code);
            $this->assertSame([1, 1], $this->sent(), $code);
        }

        // A renewal that worked ends it: the next failure with no answer waits again.
        Setting::setValue(CarbonMcpConnector::FAILED_AT, null);
        $this->runCheck();
        $this->assertSame([], $this->open());
        $this->breakCarbon('no response (ConnectionException)');
        $this->runCheck();
        $this->assertSame([], $this->open());
        $this->assertSame([1, 1], $this->sent());
    }

    public function test_the_refusals_of_two_vendors_are_remembered_apart(): void
    {
        $this->breakCipp();
        $this->travel(1)->hours();
        $this->breakCarbon();
        $this->runCheck();
        $this->assertEqualsCanonicalizing(['cipp_mcp_login', 'carbon_login'], $this->open());
        $this->assertSame([1, 1], $this->sent());

        $this->travel(1)->hours();
        Setting::setValue(CippMcpConnector::FAILED_CODE, 'unknown_error (HTTP 503)');
        Setting::setValue(CarbonMcpConnector::FAILED_CODE, 'unknown_error (HTTP 503)');
        $this->runCheck();
        $this->assertEqualsCanonicalizing(['cipp_mcp_login', 'carbon_login'], $this->open());
        $this->assertSame([1, 1], $this->sent());
    }

    public function test_a_drop_whose_time_is_recorded_later_is_not_a_new_start(): void
    {
        $this->dropAppRiver();
        Setting::where('key', AppRiverLoginMonitor::DROPPED_AT)->delete();
        $this->runCheck();
        $this->assertSame([1, 1], $this->sent());

        $this->travel(1)->hours();
        Setting::setValue(AppRiverLoginMonitor::DROPPED_AT, now()->toIso8601String());
        $this->runCheck();
        $this->assertSame(['appriver_login'], $this->open());
        $this->assertSame([1, 1], $this->sent());
    }

    // ── 5. night ──

    /** @return array<string, array{0: string, 1: array{0: int, 1: int}}> */
    public static function hours(): array
    {
        return [
            'winter 22:59' => ['2026-01-15 06:59:00', [1, 1]],
            'winter 23:00' => ['2026-01-15 07:00:00', [0, 0]],
            'winter 07:59' => ['2026-01-15 15:59:00', [0, 0]],
            'winter 08:00' => ['2026-01-15 16:00:00', [1, 1]],
            'summer 22:59' => ['2026-07-15 05:59:00', [1, 1]],
            'summer 23:00' => ['2026-07-15 06:00:00', [0, 0]],
            'summer 07:59' => ['2026-07-15 14:59:00', [0, 0]],
            'summer 08:00' => ['2026-07-15 15:00:00', [1, 1]],
        ];
    }

    /** @param  array{0: int, 1: int}  $sent */
    #[DataProvider('hours')]
    public function test_nothing_is_sent_at_night_and_it_goes_out_in_the_morning(string $utc, array $sent): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
        $this->dropAppRiver();
        $this->runCheck();
        $this->assertSame($sent, $this->sent());

        $this->travel(9)->hours();
        $this->runCheck();
        $this->assertSame([1, 1], $this->sent());
    }

    // ── 6. one client failing ──

    public function test_one_failing_client_is_not_reported_while_others_sync(): void
    {
        $this->mesh($this->hoursAgo(500), 'Synthetic Failing Client');
        $healthy = $this->mesh($this->hoursAgo(10), 'Synthetic Healthy Client');
        $this->runCheck();
        $this->assertSame([], $this->open());

        $healthy->update(['synced_at' => $this->hoursAgo(51)]);
        Setting::where('key', IntegrationNotice::STATE_KEY)->delete();
        $this->runCheck();
        $this->assertSame(['mesh_sync'], $this->open());
    }

    // ── 7. each channel on its own ──

    public function test_teams_still_posts_when_the_mail_throws_and_only_the_mail_is_tried_again(): void
    {
        $this->mailThrows = true;
        $this->dropAppRiver();
        $this->artisan('integrations:attention-notice')->assertExitCode(1);
        $this->assertSame([0, 1], $this->sent());

        $this->mailThrows = false;
        $this->travel(1)->hours();
        $this->artisan('integrations:attention-notice')->assertExitCode(0);
        $this->assertSame([1, 1], $this->sent());
    }

    public function test_the_mail_still_goes_when_teams_throws_and_only_teams_is_tried_again(): void
    {
        $this->teamsThrows = true;
        $this->dropAppRiver();
        $this->artisan('integrations:attention-notice')->assertExitCode(1);
        $this->assertSame([1, 0], $this->sent());

        $this->teamsThrows = false;
        $this->travel(1)->hours();
        $this->artisan('integrations:attention-notice')->assertExitCode(0);
        $this->assertSame([1, 1], $this->sent());
    }

    // ── 8. read only ──

    public function test_nothing_but_its_own_key_changes_and_no_vendor_is_called(): void
    {
        $this->mesh($this->hoursAgo(90));
        Setting::setValue('graph_mailbox', 'support@example.test');
        Setting::setValue(IntegrationProbes::MAIL_POLL_OK_AT, $this->hoursAgo(5)->toIso8601String());
        $this->loseQuickBooks();
        $this->dropAppRiver();
        $this->breakCipp();
        $this->breakCarbon();

        $before = $this->database();
        $this->runCheck();

        $this->assertSame(['appriver_login', 'quickbooks_login', 'cipp_mcp_login', 'carbon_login', 'mesh_sync', 'mail_poll'], $this->open());
        $this->assertSame($before, $this->database());
        Http::assertNothingSent();
    }

    /** @return array<string, string> every table's rows, without the check's own key */
    private function database(): array
    {
        $rows = [];
        foreach (Schema::getTableListing() as $table) {
            $query = DB::table(str_contains($table, '.') ? explode('.', $table)[1] : $table);
            if (str_ends_with($table, 'settings')) {
                $query->where('key', '!=', IntegrationNotice::STATE_KEY);
            }
            $rows[$table] = $query->get()->toJson();
        }

        return $rows;
    }

    // ── 11. the text ──

    public function test_no_vendor_error_text_and_no_client_name_is_sent(): void
    {
        $this->breakCipp();
        $this->mesh($this->hoursAgo(90));
        $this->runCheck();

        $this->assertSame([1, 1], $this->sent());
        foreach ([$this->mails[0]['subject'].$this->mails[0]['body'], $this->posts[0]] as $text) {
            $this->assertSame(0, substr_count($text, self::VENDOR_TEXT));
            $this->assertSame(0, substr_count($text, 'invalid_grant'));
            $this->assertSame(0, substr_count($text, self::CLIENT));
        }
    }

    public function test_the_whole_message_reads_as_ruled(): void
    {
        $this->dropAppRiver();
        $this->runCheck();

        $body = 'AppRiver needs you: its sign-in has dropped. The PSA recorded this on 1/12/2026 at 12:00 PM Pacific. '
            .'License counts used for billing do not update until it is reconnected. '
            ."Reconnect it in Settings > Integrations > AppRiver (OpenText) M365 Licensing.\n\n"
            .'This message comes again every 3 days while a problem is open, and sooner when a new one starts.';
        $this->assertSame('PSA: an integration needs attention', $this->mails[0]['subject']);
        $this->assertSame($body, $this->mails[0]['body']);
        $this->assertSame("PSA: an integration needs attention\n\n".$body, $this->posts[0]);
    }

    public function test_the_backup_sentence_speaks_of_backup_counts(): void
    {
        $this->assertSame(
            'Comet needs you: its daily backup sync has brought in no counts for more than 2 days. The last counts came in on %s. '
            .'Backup counts used for billing can be out of date. Check it in Settings > Integrations > Comet Backup.',
            IntegrationNotice::TEXT['comet_sync'],
        );
        $this->assertStringNotContainsStringIgnoringCase('licence', implode(' ', IntegrationNotice::TEXT));
    }

    public function test_every_check_has_a_sentence_that_names_a_real_card(): void
    {
        $this->assertSame(IntegrationProbes::keys(), array_keys(IntegrationNotice::TEXT));

        $page = html_entity_decode((string) file_get_contents(resource_path('views/settings/integrations.blade.php')));
        foreach (IntegrationNotice::TEXT as $key => $text) {
            $this->assertSame(1, substr_count($text, '%s'), $key);
            $this->assertSame(1, preg_match('/Settings > Integrations > (.+)\.$/', $text, $m), $key);
            $this->assertSame(1, preg_match('~</i>\s*(?:<strong>)?'.preg_quote($m[1], '~').'\s*[\n<]~', $page), $key.' names '.$m[1]);
        }
    }

    // ── 12. schedule and the test message ──

    public function test_the_check_is_scheduled_hourly(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e) => str_contains((string) $e->command, 'integrations:attention-notice'))->values();

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
    }

    public function test_the_test_option_sends_one_marked_message_per_channel_and_keeps_no_state(): void
    {
        $this->dropAppRiver();
        $this->artisan('integrations:attention-notice', ['--test' => true])->assertExitCode(0);

        $this->assertSame([1, 1], $this->sent());
        $this->assertSame('TEST', substr($this->mails[0]['subject'], 0, 4));
        // AppRiver is down here, so the text may not say that nothing is wrong.
        $this->assertSame('TEST: this is a test of the notice the PSA sends when an integration needs attention. '
            .'It does not report a problem, and you do not need to do anything.', $this->mails[0]['body']);
        $this->assertSame('TEST', substr($this->posts[0], 0, 4));
        $this->assertNull(Setting::getValue(IntegrationNotice::STATE_KEY));

        $this->travelTo(CarbonImmutable::parse('2026-01-15 08:00:00', 'UTC'));
        $this->artisan('integrations:attention-notice', ['--test' => true])->assertExitCode(1);
        $this->assertSame([1, 1], $this->sent());
    }
}
