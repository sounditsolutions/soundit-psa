<?php

namespace Tests\Feature\AutoElevate;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Services\AutoElevate\AutoElevateAssetSyncReport;
use App\Services\AutoElevate\AutoElevateAssetSyncService;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Card JD2eDfYk: after the main pass, sync() reads a client that failed with `transport` once
 * more, when 1 to 3 clients failed that way, the run did not stop early, no vendor cooldown is
 * live and the deadline has not passed. No `http_*` failure is retried. A run that still ends
 * with failures logs one `run incomplete` WARNING with counts only.
 *
 * The vendor is faked per company (Http::fake + preventStrayRequests, synthetic data only): each
 * company has a SCRIPT of answers, one per request, the last repeating. A `transport` answer
 * throws a ConnectionException exactly as a dropped connection does. Every request is counted
 * in the fake itself, because a request that throws is not in Http::recorded(). Sleep is faked.
 */
class AutoElevateTransportRetryTest extends TestCase
{
    use AutoElevateFixtures;
    use RefreshDatabase;

    /** @var list<int> company slot of each request the fake vendor received, in order */
    private array $requests = [];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Cache::flush();
        Setting::setEncrypted('autoelevate_api_key', 'synthetic-only-key');
        Event::listen(MessageLogged::class, function (MessageLogged $e): void {
            $this->logged[] = ['level' => $e->level, 'message' => $e->message, 'context' => $e->context];
        });
    }

    private static function company(int $n): string
    {
        return self::uuid(0xD000 + $n);
    }

    /**
     * $plan[slot] is a list of answers, one per request for that company, the last repeating:
     * 'ok' (one computer named HOST-<slot>), 'empty', 'transport', 'envelope_drift' (a 200 whose
     * body is a bare list), 'row_drift' (a 200 envelope whose one item is a list), or an HTTP status.
     * Each client carries a synthetic name so the log can be checked for names.
     *
     * @param  array<int, list<string|int>>  $plan
     * @param  array<int, string>  $headers  extra response headers for HTTP-status answers
     * @return list<Client>
     */
    private function world(array $plan, array $headers = []): array
    {
        $clients = [];
        foreach (array_keys($plan) as $slot) {
            $clients[] = Client::factory()->create([
                'name' => "Synthetic Retry Client {$slot}",
                'autoelevate_company_id' => self::company($slot),
            ]);
        }
        $seen = [];
        Http::fake(function (Request $request) use ($plan, $headers, &$seen) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            foreach ($plan as $slot => $script) {
                if (strtolower((string) ($q['companyId'] ?? '')) !== self::company($slot)) {
                    continue;
                }
                $this->requests[] = $slot;
                $n = $seen[$slot] = ($seen[$slot] ?? 0) + 1;
                $answer = $script[min($n, count($script)) - 1];
                if ($answer === 'transport') {
                    throw new ConnectionException('cURL error 28: synthetic timeout');
                }
                if ($answer === 'ok') {
                    return Http::response(self::envelope([self::computer([
                        'id' => self::uuid(0xE000 + $slot), 'machineName' => "HOST-{$slot}",
                        'companyId' => self::company($slot), 'elevationMode' => 'live',
                    ])]), 200);
                }

                if ($answer === 'envelope_drift') {
                    return Http::response('[]', 200);
                }
                if ($answer === 'row_drift') {
                    return Http::response(['items' => [[1]], 'totalCount' => 1], 200);
                }

                return $answer === 'empty' ? Http::response(self::envelope([]), 200) : Http::response('', $answer, $headers);
            }

            return Http::response('', 404);
        });

        return $clients;
    }

    private function assetFor(Client $client, int $slot): Asset
    {
        return Asset::factory()->create(['client_id' => $client->id, 'hostname' => "HOST-{$slot}"]);
    }

    private function sync(): AutoElevateAssetSyncReport
    {
        return app(AutoElevateAssetSyncService::class)->sync();
    }

    /**
     * Run the command and feed its real exit code to the scheduled event's own after
     * callbacks, which is where the `scheduled run failed` ERROR line comes from.
     */
    private function runScheduled(): int
    {
        $code = Artisan::call('autoelevate:sync-assets');
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_ends_with($event->command ?? '', ' autoelevate:sync-assets'));
        $this->assertCount(1, $events);
        /** @var ScheduleEvent $event */
        $event = $events->first();
        $event->exitCode = $code;
        $event->callAfterCallbacks($this->app);

        return $code;
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> */
    private function logs(string $level, string $message): array
    {
        return array_values(array_filter($this->logged,
            fn ($l) => $l['level'] === $level && $l['message'] === $message));
    }

    private function errorLines(): array
    {
        return $this->logs('error', '[AutoElevateSyncAssets] scheduled run failed');
    }

    private function incompleteLines(): array
    {
        return $this->logs('warning', '[AutoElevateAssetSync] run incomplete');
    }

    // --- the retry ------------------------------------------------------------------------------

    /** One transport blip, a good second read: the run succeeds, links, and logs no ERROR line. */
    public function test_a_transport_failure_then_a_good_retry_succeeds_links_and_logs_no_error(): void
    {
        [$blip, $healthy] = $this->world([1 => ['transport', 'ok'], 2 => ['ok']]);
        $blipAsset = $this->assetFor($blip, 1);
        $healthyAsset = $this->assetFor($healthy, 2);

        $code = $this->runScheduled();

        $this->assertSame(0, $code, 'a retried-and-read client must not fail the run');
        $this->assertSame([1, 2, 1], $this->requests, 'client 1 is read once more, after the main pass');
        $this->assertSame(self::uuid(0xE001), $blipAsset->fresh()->autoelevate_computer_id);
        $this->assertSame(self::uuid(0xE002), $healthyAsset->fresh()->autoelevate_computer_id);
        $this->assertSame([], $this->errorLines());
        $this->assertSame([], $this->incompleteLines(), 'a run that ends with no failure logs no run incomplete line');
        $outcome = AutoElevateAssetSyncService::lastClientOutcome($blip->id);
        $this->assertTrue($outcome['ok'], 'the recorded outcome is the successful retry');
        // The retry keeps the normal client spacing: one wait before client 2, one before the retry.
        Sleep::assertSequence([Sleep::for(4)->seconds(), Sleep::for(4)->seconds()]);
    }

    public function test_the_report_drops_a_client_whose_retry_succeeded(): void
    {
        [$blip] = $this->world([1 => ['transport', 'ok']]);
        $this->assetFor($blip, 1);

        $report = $this->sync();

        $this->assertSame([], $report->failedClients);
        $this->assertFalse($report->hasFailures());
        $this->assertSame(1, $report->linked);
        $this->assertArrayHasKey($blip->id, $report->perClient);
    }

    public function test_a_transport_failure_that_fails_twice_still_fails_the_run(): void
    {
        [$down] = $this->world([1 => ['transport']]);
        $asset = $this->assetFor($down, 1);

        $code = $this->runScheduled();

        $this->assertSame(1, $code);
        $this->assertSame([1, 1], $this->requests, 'read once, retried once, never a third time');
        $this->assertNull($asset->fresh()->autoelevate_computer_id);
        $this->assertCount(1, $this->errorLines());
        $this->assertSame('transport', AutoElevateAssetSyncService::lastClientOutcome($down->id)['reason']);
    }

    /** Three transport failures is the cap: each is read once more. */
    public function test_three_transport_failures_are_each_retried_once(): void
    {
        $this->world([1 => ['transport', 'ok'], 2 => ['transport', 'ok'], 3 => ['transport', 'ok'], 4 => ['ok']]);

        $report = $this->sync();

        $this->assertSame([1, 2, 3, 4, 1, 2, 3], $this->requests);
        $this->assertFalse($report->hasFailures());
        $this->assertSame(3, AutoElevateAssetSyncService::MAX_TRANSPORT_RETRIES);
    }

    public function test_four_transport_failures_are_not_retried(): void
    {
        $this->world([1 => ['transport', 'ok'], 2 => ['transport', 'ok'], 3 => ['transport', 'ok'], 4 => ['transport', 'ok'], 5 => ['ok']]);

        $code = $this->runScheduled();

        $this->assertSame(1, $code);
        $this->assertSame([1, 2, 3, 4, 5], $this->requests, 'more than 3 transport failures: no client is read again');
        $this->assertCount(1, $this->errorLines());
        $this->assertSame(['transport' => 4], $this->incompleteLines()[0]['context']['failed_by_reason']);
    }

    /**
     * An http_503 is never retried, while a transport failure in the same run is: the request
     * order proves the retry pass ran and skipped the 503 client.
     */
    public function test_an_http_503_is_not_retried(): void
    {
        [, $unavailable] = $this->world([1 => ['transport', 'ok'], 2 => [503, 'ok'], 3 => ['ok']]);

        $report = $this->sync();

        $this->assertSame([1, 2, 3, 1], $this->requests, 'client 2 (http_503) must get exactly one request');
        $this->assertSame([$unavailable->id => 'http_503'], $report->failedClients);
        $this->assertTrue($report->hasFailures());
    }

    /**
     * The cap counts `transport` failures only: two transport failures plus two http_* failures
     * (four failed clients in all) are still within it, so both transport clients are read again.
     */
    public function test_the_cap_counts_only_transport_failures(): void
    {
        [$a, $b, $unavailable, $broken] = $this->world([1 => ['transport', 'ok'], 2 => ['transport', 'ok'], 3 => [503], 4 => [500], 5 => ['ok']]);

        $report = $this->sync();

        $this->assertSame([1, 2, 3, 4, 5, 1, 2], $this->requests, 'two transport failures are retried even though four clients failed');
        $this->assertSame([$unavailable->id => 'http_503', $broken->id => 'http_500'], $report->failedClients);
        $this->assertArrayNotHasKey($a->id, $report->failedClients);
        $this->assertArrayNotHasKey($b->id, $report->failedClients);
    }

    /**
     * Negative control for the reason filter: a shape failure (envelope_drift, row_drift) is
     * neither `transport` nor `http_*`, and it is never read again, while the transport failure
     * in the same run is.
     */
    public function test_a_shape_failure_is_not_retried(): void
    {
        [, $envelope, $row] = $this->world([1 => ['transport', 'ok'], 2 => ['envelope_drift', 'ok'], 3 => ['row_drift', 'ok'], 4 => ['ok']]);

        $report = $this->sync();

        $this->assertSame([1, 2, 3, 4, 1], $this->requests, 'clients 2 and 3 (shape failures) must get exactly one request each');
        $this->assertSame([$envelope->id => 'envelope_drift', $row->id => 'row_drift'], $report->failedClients);
    }

    /** A retry that fails with another reason leaves the client failed under the SECOND reason. */
    public function test_a_failed_retry_reports_the_second_reads_reason(): void
    {
        [$down] = $this->world([1 => ['transport', 503]]);

        $report = $this->sync();

        $this->assertSame([1, 1], $this->requests);
        $this->assertSame([$down->id => 'http_503'], $report->failedClients);
        $this->assertSame('http_503', AutoElevateAssetSyncService::lastClientOutcome($down->id)['reason']);
        $this->assertSame(['http_503' => 1], $this->incompleteLines()[0]['context']['failed_by_reason']);
    }

    /** A successful retry logs one INFO line with the client id: the trace of an absorbed blip. */
    public function test_a_successful_retry_logs_retry_read_ok_with_the_client_id(): void
    {
        [$blip] = $this->world([1 => ['transport', 'ok'], 2 => ['ok']]);

        $this->sync();

        $this->assertSame([['client_id' => $blip->id]],
            array_column($this->logs('info', '[AutoElevateAssetSync] retry read ok'), 'context'));
    }

    /** The failed retry's `read failed` WARNING carries `retry: true`; the first read's does not. */
    public function test_a_failed_retry_marks_its_read_failed_warning_with_retry_true(): void
    {
        [$down] = $this->world([1 => ['transport']]);

        $this->sync();

        $this->assertSame([
            ['client_id' => $down->id, 'reason' => 'transport'],
            ['client_id' => $down->id, 'reason' => 'transport', 'retry' => true],
        ], array_column($this->logs('warning', '[AutoElevateAssetSync] read failed'), 'context'));
        $this->assertSame([], $this->logs('info', '[AutoElevateAssetSync] retry read ok'));
    }

    // --- when there is no retry ------------------------------------------------------------------

    /**
     * The cooldown is checked before EACH retry read, not once before the retry pass. Client 1's
     * retry answers 429 (no Retry-After: the 60 s fallback), which starts a cooldown, so client
     * 2, the second transport failure, gets no second read.
     */
    public function test_a_cooldown_started_by_a_retry_stops_the_next_retry(): void
    {
        [$first, $second] = $this->world([1 => ['transport', 429], 2 => ['transport', 'ok'], 3 => ['ok']]);

        $report = $this->sync();

        $this->assertGreaterThan(0, AutoElevateAssetSyncService::vendorCooldownRemaining(), 'precondition: the retry\'s 429 started a cooldown');
        $this->assertSame([1, 2, 3, 1, 1, 1, 1], $this->requests, 'client 2 must not be read again once the cooldown is live');
        $this->assertSame([$first->id => 'http_429', $second->id => 'transport'], $report->failedClients);
    }

    /**
     * The deadline check is `>=`: with the clock exactly ON the deadline when the retry pass
     * starts, no retry is made. One client, so the main pass has no deadline check of its own.
     */
    public function test_a_clock_exactly_on_the_deadline_means_no_retry(): void
    {
        Carbon::setTestNow('2026-09-25 12:00:00');
        $this->world([1 => ['transport', 'ok']]);
        Http::globalRequestMiddleware(function ($request) {
            Carbon::setTestNow(Carbon::parse('2026-09-25 12:00:00')->addSeconds(AutoElevateAssetSyncService::MAX_RUN_SECONDS));

            return $request;
        });

        $report = $this->sync();

        $this->assertNull($report->stoppedEarly);
        $this->assertSame([1], $this->requests, 'no retry with the clock exactly on the deadline');
        $this->assertTrue($report->hasFailures());
        Carbon::setTestNow();
    }

    /**
     * Client 2's 429 (no Retry-After, so the 60 s fallback) starts the shared vendor cooldown
     * mid-run. The cooldown does not stop the main pass (client 3 is still read), but no
     * transport retry is made while it is live.
     */
    public function test_a_live_vendor_cooldown_means_no_retry(): void
    {
        $this->world([1 => ['transport', 'ok'], 2 => [429], 3 => ['ok']]);

        $report = $this->sync();

        $this->assertGreaterThan(0, AutoElevateAssetSyncService::vendorCooldownRemaining(), 'precondition: the 429 started a cooldown');
        $this->assertNull($report->stoppedEarly);
        $this->assertSame([1, 2, 2, 2, 2, 3], $this->requests, 'client 1 must not be read again during a cooldown');
        $this->assertSame('transport', $report->failedClients[array_key_first($report->failedClients)]);
        $this->assertTrue($report->hasFailures());
    }

    /** Each read takes 1,000 s of clock: after two reads the 1,800 s deadline has passed. */
    public function test_a_passed_deadline_means_no_retry(): void
    {
        Carbon::setTestNow('2026-09-25 12:00:00');
        $this->world([1 => ['transport', 'ok'], 2 => ['ok']]);
        Http::globalRequestMiddleware(function ($request) {
            Carbon::setTestNow(now()->addSeconds(1000));

            return $request;
        });

        $report = $this->sync();

        $this->assertNull($report->stoppedEarly, 'both clients were read: the deadline passed after the main pass');
        $this->assertSame([1, 2], $this->requests, 'no retry once the run deadline has passed');
        $this->assertTrue($report->hasFailures());
        Carbon::setTestNow();
    }

    /**
     * Three 429 clients in a row stop the run. Their `Retry-After: 0` starts a zero-length
     * cooldown, so no cooldown is live and the deadline is far: only the early stop rules out
     * the retry of client 1.
     */
    public function test_a_run_that_stopped_early_makes_no_retry(): void
    {
        $this->world([1 => ['transport', 'ok'], 2 => [429], 3 => [429], 4 => [429], 5 => ['ok']], ['Retry-After' => '0']);

        $report = $this->sync();

        $this->assertSame(0, AutoElevateAssetSyncService::vendorCooldownRemaining(), 'precondition: no live cooldown');
        $this->assertSame(AutoElevateAssetSyncReport::STOP_CONSECUTIVE_429, $report->stoppedEarly);
        $this->assertSame([1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4], $this->requests, 'no retry after an early stop');
    }

    // --- the run incomplete WARNING ---------------------------------------------------------------

    public function test_a_failed_run_logs_one_run_incomplete_warning_with_counts_and_no_names(): void
    {
        $this->world([1 => ['transport'], 2 => [503], 3 => ['ok'], 4 => [500]]);

        $report = $this->sync();

        $this->assertTrue($report->hasFailures());
        $lines = $this->incompleteLines();
        $this->assertCount(1, $lines);
        $this->assertSame([
            'clients_total' => 4,
            'failed_by_reason' => ['transport' => 1, 'http_503' => 1, 'http_500' => 1],
            'skipped' => 0,
            'stopped_early' => null,
        ], $lines[0]['context']);
        $everything = json_encode($this->logged);
        $this->assertStringNotContainsString('Synthetic Retry Client', $everything, 'no client name in any log line');
        $this->assertStringNotContainsString('synthetic timeout', $everything, 'no vendor or transport text in any log line');
    }

    public function test_the_run_incomplete_warning_carries_the_skipped_count_and_stop_reason(): void
    {
        $this->world([1 => [429], 2 => [429], 3 => [429], 4 => ['ok'], 5 => ['ok']], ['Retry-After' => '0']);

        $this->sync();

        $lines = $this->incompleteLines();
        $this->assertCount(1, $lines);
        $this->assertSame([
            'clients_total' => 5,
            'failed_by_reason' => ['http_429' => 3],
            'skipped' => 2,
            'stopped_early' => AutoElevateAssetSyncReport::STOP_CONSECUTIVE_429,
        ], $lines[0]['context']);
        $this->assertStringNotContainsString('Synthetic Retry Client', json_encode($this->logged));
    }

    /**
     * A run stopped by the deadline with every read OK has failedClients empty but a skipped
     * client: it is still incomplete and still logs the WARNING. Each read takes 2,000 s of clock.
     */
    public function test_a_skipped_only_run_still_logs_run_incomplete(): void
    {
        Carbon::setTestNow('2026-09-25 12:00:00');
        $this->world([1 => ['ok'], 2 => ['ok']]);
        Http::globalRequestMiddleware(function ($request) {
            Carbon::setTestNow(now()->addSeconds(2000));

            return $request;
        });

        $report = $this->sync();

        $this->assertSame([], $report->failedClients, 'precondition: every read was OK');
        $this->assertSame(AutoElevateAssetSyncReport::STOP_DEADLINE, $report->stoppedEarly);
        $this->assertSame([1], $this->requests);
        $lines = $this->incompleteLines();
        $this->assertCount(1, $lines);
        $this->assertSame([
            'clients_total' => 2,
            'failed_by_reason' => [],
            'skipped' => 1,
            'stopped_early' => AutoElevateAssetSyncReport::STOP_DEADLINE,
        ], $lines[0]['context']);
        Carbon::setTestNow();
    }

    public function test_a_healthy_run_logs_no_run_incomplete_warning(): void
    {
        $this->world([1 => ['ok'], 2 => ['empty']]);

        $code = $this->runScheduled();

        $this->assertSame(0, $code);
        $this->assertSame([], $this->incompleteLines());
        $this->assertSame([], $this->errorLines());
    }
}
