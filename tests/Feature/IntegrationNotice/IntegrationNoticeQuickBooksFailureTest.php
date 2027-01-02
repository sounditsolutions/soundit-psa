<?php

namespace Tests\Feature\IntegrationNotice;

use App\Models\Setting;
use App\Services\IntegrationNotice\IntegrationProbes;
use App\Services\Qbo\QboClient;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A QuickBooks sync can fail on every run while the sign-in stays stored. The
 * sign-in check then sees nothing wrong, so the sync check has to report it.
 */
class IntegrationNoticeQuickBooksFailureTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $memory = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-01-12 12:00:00', 'UTC'));

        Setting::setValue('qbo_realm_id', 'synthetic-realm');
        foreach (['qbo_access_token', 'qbo_refresh_token', 'qbo_client_id', 'qbo_client_secret'] as $key) {
            Setting::setEncrypted($key, 'synthetic');
        }
        Setting::setValue('qbo_token_expires_at', now()->addDays(30)->toDateTimeString());
    }

    private function runSync(int $expectedExit, Response ...$answers): void
    {
        $this->app->instance(QboClient::class, new QboClient(
            new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($answers))]),
        ));
        $this->artisan('qbo:sync-financials')->assertExitCode($expectedExit);
    }

    /** @return array<string, ?string> the recorded moment per check, or 'fine' */
    private function probes(): array
    {
        $seen = [];
        foreach (['quickbooks_login', 'quickbooks_sync'] as $key) {
            $problem = (new IntegrationProbes)->problem($key, $this->memory);
            $seen[$key] = $problem === null ? 'fine' : $problem['recorded']?->toIso8601String();
        }

        return $seen;
    }

    public function test_a_sync_that_fails_every_night_is_reported_while_the_sign_in_is_still_stored(): void
    {
        $this->runSync(0,
            new Response(200, [], json_encode(['QueryResponse' => ['Account' => [['Id' => '1', 'Name' => 'Synthetic', 'CurrentBalance' => 10]]]])),
            new Response(200, [], json_encode(['QueryResponse' => []])),
        );
        $this->assertSame(['quickbooks_login' => 'fine', 'quickbooks_sync' => 'fine'], $this->probes());

        foreach ([1, 2] as $night) {
            $this->travel(1)->days();
            $this->runSync(1, new Response(500), new Response(500));
            $this->assertSame(['quickbooks_login' => 'fine', 'quickbooks_sync' => 'fine'], $this->probes(), "after failed night {$night}");
        }

        $this->travel(2)->hours();
        $this->assertNotNull(Setting::getValue('qbo_access_token'), 'The sign-in must still be stored.');
        $this->assertSame(
            ['quickbooks_login' => 'fine', 'quickbooks_sync' => '2026-01-12T12:00:00+00:00'],
            $this->probes(),
        );
    }
}
