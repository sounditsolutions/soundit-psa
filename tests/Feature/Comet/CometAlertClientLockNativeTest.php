<?php

namespace Tests\Feature\Comet;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Comet\CometAlertService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The lock CometAlertService::pickAlert() takes on the first alert of a series,
 * on two connections of a real MariaDB (PSA-570). SQLite drops FOR UPDATE, so
 * there these tests are skipped.
 *
 * A forked child does its first step, says so, waits two seconds and goes on;
 * the parent sends its event in between. Fixtures must be committed for the
 * other connection to see them, so this class truncates instead of wrapping a
 * transaction, and only on mariadb.
 */
class CometAlertClientLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const KEY = 'dev-1:item-1:vault-1:backup';

    private const T0 = 1_760_000_000;

    /** @var resource */
    private $socket;

    private Client $old;

    private Client $new;

    protected function truncateDatabaseTables(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            return;
        }
        $this->truncateNativeTables();
        // Leave nothing committed behind for the tests that run after this one.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Two connections with FOR UPDATE; runs only on a mariadb connection.');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        Http::fake();
        Http::preventStrayRequests();
        Setting::setValue('comet_server_url', 'https://comet.example.test');
        Setting::setEncrypted('comet_admin_user', 'admin');
        Setting::setEncrypted('comet_admin_password', 'pw');
        [$this->old, $this->new] = Client::factory()->count(2)->create()->all();
    }

    private function device(Client $client, ?string $cometId = 'dev-1'): Asset
    {
        return Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'MOVED-SRV-01', 'comet_device_id' => $cometId]);
    }

    private function firstAlert(Asset $device): Alert
    {
        return Alert::create([
            'asset_id' => $device->id, 'client_id' => $this->old->id, 'source' => AlertSource::Comet, 'source_alert_id' => self::KEY,
            'severity' => AlertSeverity::Error, 'status' => AlertStatus::Active, 'title' => 'First title', 'hostname' => 'MOVED-SRV-01',
            'metadata' => ['last_event_time' => self::T0, 'last_event_guid' => 'first-guid'], 'fired_at' => now()->subDay(),
        ]);
    }

    private function row(Alert $alert): array
    {
        return (array) DB::table('alerts')->where('id', $alert->id)->first();
    }

    private function job(int $status, int $after, string $vault = 'vault-1'): array
    {
        $job = new \Comet\BackupJobDetail;
        $job->GUID = (string) Str::uuid();
        $job->Username = 'example-backup-user';
        $job->DeviceID = 'dev-1';
        $job->SourceGUID = 'item-1';
        $job->DestinationGUID = $vault;
        $job->Classification = \Comet\Def::JOB_CLASSIFICATION_BACKUP;
        $job->Status = $status;
        $job->StartTime = self::T0 + $after - 60;
        $job->EndTime = self::T0 + $after;

        return $job->toArray(false);
    }

    /** @return string the disposition and the client number of the alert used */
    private function send(int $status, int $after, string $vault = 'vault-1'): string
    {
        $outcome = app(CometAlertService::class)->handleJobCompleted($this->job($status, $after, $vault));

        return $outcome->disposition->value.' '.($outcome->alert?->client_id ?? 'none');
    }

    private function fails(int $after): string
    {
        return $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, $after);
    }

    private function succeeds(int $after): string
    {
        return $this->send(\Comet\Def::JOB_STATUS_STOP_SUCCESS, $after);
    }

    /**
     * Run $act in a forked child on its own connection, and return once the
     * child has called $pause. The child ends by SIGKILL, so no shutdown code
     * touches what it shares with the parent.
     */
    private function startChild(callable $act): int
    {
        // Neither process may use a connection the other also holds.
        DB::disconnect();
        [$this->socket, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($this->socket);
            try {
                $result = $act(function () use ($childEnd): void {
                    fwrite($childEnd, "holding\n");
                    usleep(2_000_000);
                });
            } catch (\Throwable $error) {
                $result = 'threw: '.$error->getMessage();
            }
            fwrite($childEnd, str_replace("\n", ' ', $result)."\n");
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($this->socket, 20);
        $this->assertSame("holding\n", fgets($this->socket), 'The child must hold its locks before the parent starts');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');

        return $pid;
    }

    private function childResult(int $pid): string
    {
        $result = trim((string) fgets($this->socket));
        fclose($this->socket);
        pcntl_waitpid($pid, $status);

        return $result;
    }

    /** Send an event in the child and hold its transaction right after the first query that has $binding. */
    private function childHoldsAfter(string $binding, callable $event): int
    {
        return $this->startChild(function (callable $pause) use ($binding, $event): string {
            $paused = false;
            DB::listen(function ($query) use (&$paused, $binding, $pause): void {
                if (! $paused && in_array($binding, $query->bindings, true)) {
                    $paused = true;
                    $pause();
                }
            });

            return $event();
        });
    }

    /** @return array{0: string, 1: float} the result, or what was thrown, and the seconds it took */
    private function timed(callable $act): array
    {
        $started = microtime(true);
        try {
            $result = $act();
        } catch (\Throwable $error) {
            $result = 'threw: '.$error->getMessage();
        }

        return [$result, microtime(true) - $started];
    }

    public function test_two_failures_of_a_moved_device_make_one_second_alert_native_mariadb(): void
    {
        $first = $this->firstAlert($this->device($this->new));
        $before = $this->row($first);

        $pid = $this->childHoldsAfter(self::KEY, fn () => $this->fails(100));
        [$parent, $waited] = $this->timed(fn () => $this->fails(200));
        $child = $this->childResult($pid);

        $this->assertSame(["alert_created {$this->new->id}", "alert_refired {$this->new->id}"], [$child, $parent]);
        $this->assertGreaterThan(1.0, $waited, 'The second failure must have waited for the first');
        $this->assertSame(2, Alert::count());
        $this->assertSame($before, $this->row($first));
    }

    public function test_a_success_waits_for_a_failure_that_uses_the_second_alert_native_mariadb(): void
    {
        $first = $this->firstAlert($this->device($this->new));
        $before = $this->row($first);
        $this->fails(50);

        $pid = $this->childHoldsAfter(self::KEY, fn () => $this->fails(100));
        [$parent, $waited] = $this->timed(fn () => $this->succeeds(200));
        $child = $this->childResult($pid);

        $this->assertSame(["alert_refired {$this->new->id}", "alert_resolved {$this->new->id}"], [$child, $parent]);
        $this->assertGreaterThan(1.0, $waited, 'The success must have waited for the failure');
        $this->assertSame($before, $this->row($first));
    }

    /** The failure has chosen the second alert; the device moves back; the next event uses the first alert, and still waits. */
    public function test_events_that_use_different_alerts_of_a_series_wait_for_each_other_native_mariadb(): void
    {
        $device = $this->device($this->new);
        $this->firstAlert($device);
        $this->fails(50);

        $pid = $this->childHoldsAfter(self::KEY.':client:'.$this->new->id, fn () => $this->fails(100));
        DB::table('assets')->where('id', $device->id)->update(['client_id' => $this->old->id]);
        [$parent, $waited] = $this->timed(fn () => $this->succeeds(200));
        $child = $this->childResult($pid);

        $this->assertSame(["alert_refired {$this->new->id}", "alert_resolved {$this->old->id}"], [$child, $parent]);
        $this->assertGreaterThan(1.0, $waited, 'The success must have waited for the failure');
    }

    /** @return array<string, array{string, bool}> */
    public static function pathsAndLookups(): array
    {
        return [
            'failure, found by Comet number' => ['fails', true], 'success, found by Comet number' => ['succeeds', true],
            'failure, linked to the alert' => ['fails', false], 'success, linked to the alert' => ['succeeds', false],
        ];
    }

    /** The device moves while the event waits for the lock. A copy read before the lock would name the old client. */
    #[DataProvider('pathsAndLookups')]
    public function test_the_device_is_read_after_the_lock_native_mariadb(string $event, bool $found): void
    {
        $device = $this->device($this->old, $found ? 'dev-1' : null);
        $first = $this->firstAlert($device);
        $before = $this->row($first);

        $pid = $this->startChild(function (callable $pause) use ($device, $first): string {
            DB::transaction(function () use ($pause, $device, $first): void {
                DB::table('alerts')->where('id', $first->id)->lockForUpdate()->first();
                DB::table('assets')->where('id', $device->id)->update(['client_id' => $this->new->id]);
                $pause();
            });

            return 'moved';
        });
        [$parent, $waited] = $this->timed(fn () => $this->{$event}(100));

        $this->assertSame('moved', $this->childResult($pid));
        $this->assertSame($event === 'fails' ? "alert_created {$this->new->id}" : 'no_open_alert none', $parent);
        $this->assertGreaterThan(1.0, $waited, 'The event must have waited for the lock');
        $this->assertSame($before, $this->row($first));
    }

    /**
     * One series of a moved device needs its second alert while another series of
     * it fails for the first time. Each has locked the gap the other inserts into,
     * so the database ends one of them, and that one must be run again.
     */
    public function test_a_deadlock_with_a_neighbouring_series_loses_no_failure_native_mariadb(): void
    {
        $first = $this->firstAlert($this->device($this->new));
        $before = $this->row($first);

        $pid = $this->childHoldsAfter('dev-1:item-1:vault-2:backup', fn () => $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, 100, 'vault-2'));
        [$parent] = $this->timed(fn () => $this->fails(200));

        $this->assertSame(["alert_created {$this->new->id}", "alert_created {$this->new->id}"], [$this->childResult($pid), $parent]);
        $this->assertSame(3, Alert::count());
        $this->assertSame($before, $this->row($first));
    }

    /** The deadlock is thrown by the test, at each insert of the second alert. */
    public function test_a_failure_that_deadlocks_three_times_is_logged_and_answered_with_500_native_mariadb(): void
    {
        $first = $this->firstAlert($this->device($this->new));
        $before = $this->row($first);
        Setting::setEncrypted('comet_webhook_key', 'test-key');
        $tries = 0;
        Alert::creating(function () use (&$tries): void {
            $tries++;
            throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
        });
        $errors = [];
        Event::listen(function (MessageLogged $line) use (&$errors): void {
            if ($line->level === 'error') {
                $errors[] = $line->message;
            }
        });

        $response = $this->withHeaders(['Authorization' => 'Bearer test-key'])->postJson('/api/webhooks/comet', [
            'Type' => \Comet\Def::SEVT_JOB_COMPLETED, 'Data' => $this->job(\Comet\Def::JOB_STATUS_FAILED_ERROR, 100),
        ]);

        $response->assertStatus(500)->assertJsonPath('status', 'error');
        $this->assertSame(3, $tries);
        $this->assertSame(['[Comet Webhook] Error processing webhook'], $errors);
        $this->assertSame(1, Alert::count());
        $this->assertSame($before, $this->row($first));
    }

    /** The other side writes the device, then the alert. An event that locked the device row would deadlock with it. */
    public function test_an_event_does_not_wait_for_a_device_write_native_mariadb(): void
    {
        $device = $this->device($this->old);
        $first = $this->firstAlert($device);

        $pid = $this->startChild(function (callable $pause) use ($device, $first): string {
            DB::transaction(function () use ($pause, $device, $first): void {
                DB::table('assets')->where('id', $device->id)->update(['client_id' => $this->new->id]);
                $pause();
                DB::table('alerts')->where('id', $first->id)->update(['client_id' => $this->new->id]);
            });

            return 'moved';
        });
        [$parent, $waited] = $this->timed(fn () => $this->fails(100));

        $this->assertSame(['moved', "alert_refired {$this->old->id}"], [$this->childResult($pid), $parent]);
        $this->assertLessThan(1.0, $waited, 'The event must not have waited for the device');
    }
}
