<?php

namespace Tests\Feature\IntegrationNotice;

use App\Models\Client;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppRiver\AppRiverClient;
use App\Services\Graph\GraphClient;
use App\Services\Graph\GraphClientException;
use App\Services\IntegrationNotice\IntegrationNotice;
use App\Services\IntegrationNotice\IntegrationProbes;
use App\Services\Mesh\MeshClient;
use App\Services\Mesh\MeshLicenseSyncService;
use App\Services\Qbo\QboClient;
use App\Services\Qbo\QboClientException;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Where "the newest success" comes from. Each source is driven through the code
 * that writes it, with only the vendor's answer replaced.
 */
class IntegrationNoticeSourcesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $memory = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-01-14 20:00:00', 'UTC'));
    }

    /** The recorded moment of the problem, or 'fine'. */
    private function probe(string $key): ?string
    {
        $problem = (new IntegrationProbes)->problem($key, $this->memory);

        return $problem === null ? 'fine' : $problem['recorded']?->toIso8601String();
    }

    private function ago(int $hours): string
    {
        return now()->subHours($hours)->toIso8601String();
    }

    private function license(string $vendor, string $column, int $hoursAgo): License
    {
        $client = Client::factory()->create(['name' => 'Synthetic Client', $column => 'ref-'.uniqid()]);
        $type = LicenseType::firstOrCreate(['vendor' => $vendor, 'vendor_sku_id' => 'synthetic'], ['name' => 'Synthetic', 'is_active' => true]);

        return License::create([
            'license_type_id' => $type->id, 'client_id' => $client->id, 'vendor_ref' => 'sub-1',
            'quantity' => 5, 'status' => 'active', 'synced_at' => now()->subHours($hoursAgo),
        ]);
    }

    // ── license rows ──

    public function test_a_clean_up_after_failed_reads_is_not_a_success(): void
    {
        Setting::setEncrypted('mesh_api_key', 'synthetic-key');
        $this->license('mesh', 'mesh_customer_id', 60);
        $unmapped = $this->license('mesh', 'mesh_customer_id', 60);
        $unmapped->client->update(['mesh_customer_id' => null]);

        // The real sync: the one read fails, and the clean-up still stamps the unmapped row.
        $mesh = Mockery::mock(MeshClient::class);
        $mesh->shouldReceive('getCustomer')->once()->andThrow(new \RuntimeException('down'));
        (new MeshLicenseSyncService($mesh))->syncLicenses();

        $this->assertSame(now()->toIso8601String(), $unmapped->fresh()->synced_at->toIso8601String(), 'control: the clean-up stamped it');
        $this->assertSame($this->ago(60), $this->probe('mesh_sync'));
    }

    public function test_an_active_row_with_no_count_is_not_a_success(): void
    {
        Setting::setEncrypted('mesh_api_key', 'synthetic-key');
        $this->license('mesh', 'mesh_customer_id', 60);
        $this->license('mesh', 'mesh_customer_id', 1)->update(['quantity' => 0]);

        $this->assertSame($this->ago(60), $this->probe('mesh_sync'));
    }

    public function test_the_last_success_is_remembered_when_no_row_shows_it_any_more(): void
    {
        Setting::setEncrypted('mesh_api_key', 'synthetic-key');
        $license = $this->license('mesh', 'mesh_customer_id', 1);
        $at = $this->ago(1);
        $this->assertSame('fine', $this->probe('mesh_sync'));

        $license->update(['quantity' => 0, 'status' => 'suspended']);
        $this->travel(60)->hours();
        $this->assertSame($at, $this->probe('mesh_sync'));
    }

    public function test_an_unreadable_stored_credential_is_not_taken_for_switched_off(): void
    {
        Setting::setValue('zorus_api_key', 'not-encrypted');
        $this->license('zorus', 'zorus_customer_id', 60);

        $this->assertSame($this->ago(60), $this->probe('zorus_sync'));
    }

    // ── AppRiver ──

    private function runAppRiverSync(bool $answers): void
    {
        $vendor = Mockery::mock(AppRiverClient::class);
        $vendor->shouldReceive('getCustomers')->andReturn([]);
        $read = $vendor->shouldReceive('getSubscriptions');
        $answers
            ? $read->andReturn([['SubscriptionStatus' => 'Active', 'SubscriptionKey' => 'sub-1', 'ProductName' => 'Synthetic']])
            : $read->andThrow(new \RuntimeException('down'));
        $vendor->shouldReceive('getSubscriptionDetail')->andReturn(['ReadonlySubscriptionDetails' => [
            ['Name' => 'TotalLicenses', 'Value' => '5'], ['Name' => 'AssignedLicenses', 'Value' => '3'],
        ]]);
        $this->app->instance(AppRiverClient::class, $vendor);
        $this->artisan('appriver:sync-licenses');
    }

    public function test_the_appriver_sync_counts_only_when_it_read_something(): void
    {
        Setting::setEncrypted('appriver_access_token', 'synthetic-token');
        $license = $this->license('appriver', 'appriver_customer_id', 1);

        $this->runAppRiverSync(true);
        $good = now()->toIso8601String();
        $this->assertSame($good, Setting::getValue(IntegrationProbes::APPRIVER_SYNC_OK_AT));

        $this->travel(60)->hours();
        $this->runAppRiverSync(false);
        $this->assertSame($good, Setting::getValue(IntegrationProbes::APPRIVER_SYNC_OK_AT), 'a failed run must not count');
        // A staff seat change stamps synced_at without a sync; it must not hide the fault.
        $license->update(['synced_at' => now()]);

        $this->assertSame($good, $this->probe('appriver_sync'));
    }

    // ── QuickBooks ──

    private function connectQuickBooks(): void
    {
        Setting::setValue('qbo_realm_id', 'synthetic-realm');
        foreach (['qbo_access_token', 'qbo_refresh_token', 'qbo_client_id', 'qbo_client_secret'] as $key) {
            Setting::setEncrypted($key, 'synthetic');
        }
        Setting::setValue('qbo_token_expires_at', now()->subMinute()->toDateTimeString());
    }

    private function qboClient(Response ...$answers): QboClient
    {
        return new QboClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($answers))]));
    }

    public function test_a_sign_in_quickbooks_lost_is_told_from_one_an_admin_ended(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->connectQuickBooks();
        $this->assertSame('fine', $this->probe('quickbooks_login'));
        $seen = now()->toIso8601String();

        // The admin's own click, through the real route.
        $this->actingAs($admin)->post(route('settings.qbo.disconnect'))->assertRedirect();
        $this->assertNull(Setting::getValue('qbo_realm_id'));
        $this->assertSame(now()->toIso8601String(), Setting::getValue(IntegrationProbes::QBO_ADMIN_DISCONNECTED_AT));
        $this->assertSame('fine', $this->probe('quickbooks_login'));

        // A reconnect that QuickBooks refuses leaves the admin's choice in place.
        $chosen = Setting::getValue(IntegrationProbes::QBO_ADMIN_DISCONNECTED_AT);
        $this->app->instance(QboClient::class, $this->qboClient(new Response(400, [], '{"error":"invalid_grant"}')));
        $this->actingAs($admin)->withSession(['qbo_oauth_state' => 's'])
            ->get(route('auth.qbo.callback', ['state' => 's', 'code' => 'c', 'realmId' => 'r']))->assertSessionHas('error');
        $this->assertSame($chosen, Setting::getValue(IntegrationProbes::QBO_ADMIN_DISCONNECTED_AT));
        $this->assertSame('fine', $this->probe('quickbooks_login'));

        // Reconnected through the real callback, which ends the admin's choice.
        $this->app->instance(QboClient::class, $this->qboClient(new Response(200, [], json_encode([
            'access_token' => 'synthetic', 'refresh_token' => 'synthetic', 'expires_in' => 0,
        ]))));
        $this->actingAs($admin)->withSession(['qbo_oauth_state' => 's'])
            ->get(route('auth.qbo.callback', ['state' => 's', 'code' => 'c', 'realmId' => 'r']))->assertRedirect();
        $this->assertSame('fine', $this->probe('quickbooks_login'));

        // The real refresh fails twice, and QboClient deletes the same settings.
        try {
            $this->qboClient(new Response(503), new Response(503))->query('SELECT 1');
            $this->fail('the refresh should have failed');
        } catch (QboClientException) {
        }
        $this->assertNull(Setting::getValue('qbo_realm_id'));
        $this->assertNull(Setting::getValue(IntegrationProbes::QBO_ADMIN_DISCONNECTED_AT), 'a failed refresh is not an admin disconnect');
        $this->assertSame($seen, $this->probe('quickbooks_login'));
    }

    public function test_a_quickbooks_that_was_never_seen_connected_is_not_reported(): void
    {
        $this->assertSame('fine', $this->probe('quickbooks_login'));
    }

    // ── the mail poll ──

    /** @param  array<int, mixed>  $answers one per mailbox read */
    private function poll(array $answers): void
    {
        $graph = Mockery::mock(GraphClient::class);
        $graph->shouldReceive('getMailboxMessages')->times(count($answers))->andReturnUsing(function () use (&$answers) {
            $answer = array_shift($answers);

            return $answer instanceof \Throwable ? throw $answer : $answer;
        });
        $this->app->instance(GraphClient::class, $graph);
        $this->artisan('email:poll');
    }

    public function test_a_quiet_mailbox_is_a_working_poll_and_a_failed_read_is_not(): void
    {
        Setting::setValue('graph_mailbox', 'support@example.test');
        Setting::setValue('graph_last_poll_at', $this->ago(72));

        $this->poll([[], []]);
        $good = now()->toIso8601String();
        $this->assertSame($good, Setting::getValue(IntegrationProbes::MAIL_POLL_OK_AT));
        $this->assertSame('fine', $this->probe('mail_poll'), 'no message for 3 days, but the poll works');

        $this->travel(119)->minutes();
        $this->poll([new GraphClientException('down')]);
        $this->assertSame($good, Setting::getValue(IntegrationProbes::MAIL_POLL_OK_AT), 'a failed read must not count');
        $this->assertSame('fine', $this->probe('mail_poll'));

        $this->travel(1)->minutes();
        $this->poll([[], new GraphClientException('down')]);
        $this->assertSame($good, $this->probe('mail_poll'));
    }

    public function test_one_message_that_cannot_be_imported_is_still_a_working_poll(): void
    {
        Setting::setValue('graph_mailbox', 'support@example.test');
        $this->poll([[['id' => 'synthetic', 'receivedDateTime' => 'not a date', 'from' => 'not a list']], []]);

        $this->assertSame(now()->toIso8601String(), Setting::getValue(IntegrationProbes::MAIL_POLL_OK_AT));
    }

    // ── a check that cannot be made ──

    public function test_a_probe_that_throws_keeps_an_open_problem_open_and_does_not_stop_the_others(): void
    {
        Setting::setValue('appriver_connected_at', now()->subDays(30)->toDateTimeString());
        Setting::setEncrypted('mesh_api_key', 'synthetic-key');
        $this->license('mesh', 'mesh_customer_id', 60);
        $open = fn (): array => json_decode(Setting::getValue(IntegrationNotice::STATE_KEY), true)['open'];

        $this->artisan('integrations:attention-notice');
        $before = $open();
        $this->assertSame(['appriver_login', 'mesh_sync'], array_keys($before));

        // isDropped() decrypts the stored token, and this one does not decrypt.
        Setting::setValue('appriver_access_token', 'not-encrypted');
        $this->artisan('integrations:attention-notice');
        $this->assertSame($before, $open());
    }
}
