<?php

namespace Tests\Feature\Comet;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\ClientService;
use App\Services\Comet\CometAlertService;
use App\Services\Comet\CometJobCodes;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A client merge and a Comet event at the same time, on two connections of a
 * real MariaDB (PSA-571). SQLite drops FOR UPDATE, so there these tests are
 * skipped. A forked child holds its transaction for two seconds after a chosen
 * query, and the parent acts in between. Fixtures must be committed for the
 * other connection to see them, so this class truncates.
 */
class ClientMergeCometLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const KEY = 'dev-1:item-1:vault-1:backup';

    private const T0 = 1_760_000_000;

    /** @var resource */
    private $socket;

    private Client $survivor;

    private Client $removed;

    private Client $third;

    private User $user;

    private Asset $device;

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
        [$this->survivor, $this->removed, $this->third] = Client::factory()->count(3)->create()->all();
        $this->user = User::factory()->create();
    }

    private function key(Client $client): string
    {
        return CometJobCodes::clientSeriesKey(self::KEY, $client->id);
    }

    private function alert(Client $client, string $key): Alert
    {
        return Alert::create([
            'asset_id' => $this->device->id, 'client_id' => $client->id, 'source' => AlertSource::Comet, 'source_alert_id' => $key,
            'severity' => AlertSeverity::Error, 'status' => AlertStatus::Active, 'title' => 'First title', 'hostname' => 'MERGED-SRV-01',
            'metadata' => ['last_event_time' => self::T0, 'last_event_guid' => 'first-guid'], 'fired_at' => now()->subDay(),
        ]);
    }

    /** The alerts there are when a device of the removed client reports. */
    private function series(string $rows): void
    {
        $this->device = Asset::factory()->create(['client_id' => $this->removed->id, 'hostname' => 'MERGED-SRV-01', 'comet_device_id' => 'dev-1']);
        if ($rows !== 'none') {
            $this->alert($rows === 'own' ? $this->removed : $this->third, self::KEY);
        }
        if ($rows === 'second') {
            $this->alert($this->removed, $this->key($this->removed));
        }
    }

    private function merge(): string
    {
        return 'merged '.app(ClientService::class)->mergeClients($this->survivor, $this->removed, $this->user->id)['alerts'];
    }

    /** Run $act in the child and hold its transaction right after the first query that $match accepts. */
    private function childHolds(callable $match, callable $act): int
    {
        return $this->startChild(function (callable $pause) use ($match, $act): string {
            $paused = false;
            DB::listen(function ($query) use (&$paused, $match, $pause): void {
                if (! $paused && $match($query)) {
                    $paused = true;
                    $pause();
                }
            });

            return $act();
        });
    }

    /** @return string the disposition and the client number of the alert used */
    private function send(int $status, int $after, string $vault = 'vault-1'): string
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
        $outcome = app(CometAlertService::class)->handleJobCompleted($job->toArray(false));

        return $outcome->disposition->value.' '.($outcome->alert?->client_id ?? 'none');
    }

    private function fails(int $after): string
    {
        return $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, $after);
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

    private function onLockOf(Client $client): \Closure
    {
        return fn ($query) => str_contains($query->sql, 'for update') && in_array($this->key($client), $query->bindings, true);
    }

    /** @return list<array{string, int, int}> key, client number and refired count of every alert */
    private function rows(): array
    {
        return Alert::orderBy('id')->get()->map(fn ($alert) => [$alert->source_alert_id, $alert->client_id, $alert->refired_count])->all();
    }

    /** The event has the removed client's second alert locked when the merge comes. */
    public function test_a_merge_waits_for_an_event_and_moves_its_alert_native_mariadb(): void
    {
        $this->series('second');

        $pid = $this->childHolds($this->onLockOf($this->removed), fn () => $this->fails(500));
        [$merge, $waited] = $this->timed(fn () => $this->merge());

        $this->assertSame(["alert_refired {$this->removed->id}", 'merged 1'], [$this->childResult($pid), $merge]);
        $this->assertGreaterThan(1.0, $waited, 'The merge must have waited for the event');
        $this->assertSame([[self::KEY, $this->third->id, 0], [$this->key($this->survivor), $this->survivor->id, 1]], $this->rows());
    }

    /** The device is at the survivor already, so the event and the merge both want the survivor's free key. */
    #[DataProvider('orders')]
    public function test_an_event_and_a_merge_that_want_the_same_key_make_one_alert_native_mariadb(bool $eventFirst): void
    {
        $this->series('second');
        DB::table('assets')->update(['client_id' => $this->survivor->id]);
        $acts = [fn () => $this->fails(500), fn () => $this->merge()];

        $pid = $this->childHolds($this->onLockOf($this->survivor), $acts[$eventFirst ? 0 : 1]);
        [$parent] = $this->timed($acts[$eventFirst ? 1 : 0]);
        $results = [$this->childResult($pid), $parent];

        $this->assertSame(["alert_refired {$this->survivor->id}", 'merged 1'], $eventFirst ? $results : array_reverse($results));
        $this->assertSame([[self::KEY, $this->third->id, 0], [$this->key($this->survivor), $this->survivor->id, 1]], $this->rows());
    }

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return ['event first' => [true], 'merge first' => [false]];
    }

    /**
     * The merge has made its first plain read, which fixes what later plain reads
     * see, when an event takes the survivor's key. The merge must still see it.
     */
    public function test_a_key_taken_after_the_merge_began_is_seen_native_mariadb(): void
    {
        $this->series('second');
        DB::table('assets')->update(['client_id' => $this->survivor->id]);

        $pid = $this->childHolds(fn ($query) => str_starts_with($query->sql, 'select * from `licenses`'), fn () => $this->merge());
        [$event, $waited] = $this->timed(fn () => $this->fails(500));

        $this->assertLessThan(1.0, $waited, 'The event must have been written while the merge ran');
        $this->assertSame(['merged 1', "alert_created {$this->survivor->id}"], [$this->childResult($pid), $event]);
        $this->assertSame([
            [self::KEY, $this->third->id, 0],
            [$this->key($this->removed), $this->survivor->id, 0],
            [$this->key($this->survivor), $this->survivor->id, 0],
        ], $this->rows());
    }

    /**
     * The event reads the device before the merge commits, so its new alert names
     * the removed client. It is kept, open, and marked for staff.
     */
    public function test_a_new_alert_written_during_a_merge_is_kept_and_marked_native_mariadb(): void
    {
        $this->series('none');

        $pid = $this->childHolds(fn ($query) => str_starts_with($query->sql, 'update `assets`'), fn () => $this->merge());
        [$event] = $this->timed(fn () => $this->fails(500));

        $this->assertSame(['merged 0', "alert_created {$this->removed->id}"], [$this->childResult($pid), $event]);
        $this->assertTrue(Alert::sole()->isOpen());
        $this->assertTrue(Alert::sole()->deviceIsAtOtherClient());
    }
}
