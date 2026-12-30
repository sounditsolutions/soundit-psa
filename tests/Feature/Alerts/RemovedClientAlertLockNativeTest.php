<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\TicketSource;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\MintsApiToken;
use Tests\TestCase;

/**
 * An alert event and a client merge at the same time, on two connections of a
 * real MariaDB, and how often an event is run (PSA-605). SQLite drops the locks, so
 * there these tests are skipped. In a test with a merge, a forked child holds its
 * transaction for two seconds after a chosen query, and the parent acts in between. Fixtures must be committed for the
 * other connection to see them, so this class truncates.
 */
class RemovedClientAlertLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }
    use MintsApiToken;
    use SendsAlertEvents;

    /** @var resource */
    private $socket;

    private Client $survivor;

    private Client $removed;

    private User $user;

    /** @var list<array{string, string}> level and text */
    private array $logged = [];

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
            $this->markTestSkipped('Two connections with row locks; runs only on a mariadb connection.');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        Http::fake();
        Http::preventStrayRequests();
        $this->configureSources();
        [$this->survivor, $this->removed] = Client::factory()->count(2)->create()->all();
        $this->user = User::factory()->create();
        Log::listen(function ($line): void {
            $this->logged[] = [$line->level, (string) $line->message];
        });
    }

    private function merge(): string
    {
        return 'merged '.app(ClientService::class)->mergeClients($this->survivor, $this->removed, $this->user->id)['alerts'];
    }

    /**
     * Run $act in a forked child on its own connection, and return once it has
     * run a query that starts with $sql; it goes on two seconds later. The child
     * ends by SIGKILL, so no shutdown code touches what it shares with the parent.
     */
    private function childHoldsAfter(string $sql, callable $act): int
    {
        // Neither process may use a connection the other also holds.
        DB::disconnect();
        [$this->socket, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($this->socket);
            $paused = false;
            DB::listen(function ($query) use (&$paused, $sql, $childEnd): void {
                if (! $paused && str_starts_with($query->sql, $sql)) {
                    $paused = true;
                    fwrite($childEnd, "holding\n");
                    usleep(2_000_000);
                }
            });
            fwrite($childEnd, str_replace("\n", ' ', $this->resultOf($act))."\n");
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

    private function resultOf(callable $act): string
    {
        try {
            return $act();
        } catch (\Throwable $error) {
            return 'threw: '.$error->getMessage();
        }
    }

    /** @return array{string, float} the result and the seconds it took */
    private function timed(callable $act): array
    {
        $started = microtime(true);

        return [$this->resultOf($act), microtime(true) - $started];
    }

    /** @return list<array{?int, int}> client number and refired count of every alert */
    private function rows(): array
    {
        return Alert::orderBy('id')->get()->map(fn ($alert) => [$alert->client_id, $alert->refired_count])->all();
    }

    private function accepted(AlertSource $source, string $disposition): string
    {
        return $source === AlertSource::Comet ? "200 {$disposition}" : 'processed, attempts 0';
    }

    /** @return array<string, array{AlertSource}> */
    public static function sources(): array
    {
        return ['comet' => [AlertSource::Comet], 'ninja' => [AlertSource::Ninja], 'tactical' => [AlertSource::Tactical]];
    }

    /** The event has read the device before the merge commits, and its write waits for the merge. */
    #[DataProvider('sources')]
    public function test_a_new_alert_that_waited_for_a_merge_is_written_for_the_survivor_native_mariadb(AlertSource $source): void
    {
        Setting::setValue('tactical_auto_ticket', '1');
        $this->device($this->removed);

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$event, $waited] = $this->timed(fn () => $this->raise($source));

        $this->assertSame(['merged 0', $this->accepted($source, 'alert_created')], [$this->childResult($pid), $event]);
        $this->assertGreaterThan(1.0, $waited, 'The event must have waited for the merge');
        $this->assertSame([[$this->survivor->id, 0]], $this->rows());
        $this->assertCount(1, array_filter($this->logged, fn ($line) => preg_match('/Alert (created|triggered|upserted)/', $line[1]) === 1));
        $this->assertSame([], array_filter($this->logged, fn ($line) => $line[0] === 'error'));
        $this->assertSame($source === AlertSource::Tactical ? [$this->survivor->id] : [], Ticket::pluck('client_id')->all());
    }

    /** The resolved alert has no client and gets the device's, so this write waits for the merge too. */
    #[DataProvider('queuedSources')]
    public function test_a_resolved_alert_with_no_client_is_reopened_for_the_survivor_native_mariadb(AlertSource $source): void
    {
        $this->storedAlert($source, null, $this->device($this->removed), AlertStatus::Resolved);

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$event, $waited] = $this->timed(fn () => $this->raise($source));

        $this->assertSame(['merged 0', 'processed, attempts 0'], [$this->childResult($pid), $event]);
        $this->assertGreaterThan(1.0, $waited, 'The event must have waited for the merge');
        $this->assertSame([[$this->survivor->id, 1]], $this->rows());
    }

    #[DataProvider('sources')]
    public function test_a_merge_waits_for_a_new_alert_and_moves_it_native_mariadb(AlertSource $source): void
    {
        $this->device($this->removed);

        $pid = $this->childHoldsAfter('insert into `alerts`', fn () => $this->raise($source));
        [$merge, $waited] = $this->timed(fn () => $this->merge());

        $this->assertSame([$this->accepted($source, 'alert_created'), 'merged 1'], [$this->childResult($pid), $merge]);
        $this->assertGreaterThan(1.0, $waited, 'The merge must have waited for the event');
        $this->assertSame([[$this->survivor->id, 0]], $this->rows());
    }

    /** @return array<string, array{AlertSource, AlertStatus, string}> */
    public static function storedAlerts(): array
    {
        $cases = [];
        foreach (self::sources() as $name => [$source]) {
            $cases["{$name}, open alert, event first"] = [$source, AlertStatus::Active, 'event'];
            $cases["{$name}, open alert, merge first"] = [$source, AlertStatus::Active, 'merge'];
            $cases["{$name}, resolved alert, event first"] = [$source, AlertStatus::Resolved, 'event'];
            $cases["{$name}, resolved alert, merge first"] = [$source, AlertStatus::Resolved, 'merge'];
        }

        return $cases;
    }

    /**
     * Event first: the event has the alert, and the merge has the client and waits for
     * the alert. If the event then asked for a lock on the client, the two would deadlock.
     * Merge first: the merge has both, and the event waits for the alert.
     */
    #[DataProvider('storedAlerts')]
    public function test_a_stored_alert_is_updated_and_moved_without_a_deadlock_native_mariadb(AlertSource $source, AlertStatus $status, string $first): void
    {
        $this->storedAlert($source, $this->removed, $this->device($this->removed), $status);
        $raise = fn () => $this->raise($source);
        $merge = fn () => $this->merge();
        $deadlocks = (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value;

        if ($first === 'event') {
            $pid = $this->childHoldsAfter('update `alerts`', $raise);
            $merged = $this->resultOf($merge);
            $event = $this->childResult($pid);
        } else {
            $pid = $this->childHoldsAfter('update `alerts` set `client_id`', $merge);
            $event = $this->resultOf($raise);
            $merged = $this->childResult($pid);
        }

        $this->assertSame('merged 1', $merged);
        $this->assertSame($this->accepted($source, $status === AlertStatus::Resolved ? 'alert_reopened' : 'alert_refired'), $event);
        $this->assertSame([[$this->survivor->id, 1]], $this->rows());
        $this->assertTrue(Alert::sole()->isOpen());
        $this->assertSame($deadlocks, (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value);
    }

    /** The deadlock is thrown by the test, at each insert. Comet's own case is in CometAlertClientLockNativeTest. */
    #[DataProvider('queuedSources')]
    public function test_an_event_that_deadlocks_three_times_fails_its_job_and_is_logged_native_mariadb(AlertSource $source): void
    {
        $this->device($this->removed);
        $tries = $this->deadlockAt(fn () => true);

        $this->assertStringContainsString('Deadlock found', $this->resultOf(fn () => $this->raise($source)));

        $this->assertSame(3, $tries());
        $this->assertSame([], $this->rows());
        $this->assertSame('failed', $this->webhook->refresh()->status);
        $this->assertCount(1, array_filter($this->logged, fn ($line) => $line[0] === 'error'));
    }

    /** @return array<string, array{AlertSource}> */
    public static function queuedSources(): array
    {
        return array_diff_key(self::sources(), ['comet' => null]);
    }

    /** A deadlock and a removed client count towards one bound. */
    #[DataProvider('sources')]
    public function test_a_deadlock_and_a_removed_client_share_three_tries_native_mariadb(AlertSource $source): void
    {
        $this->device($this->removed);
        $this->removed->delete();
        $tries = $this->deadlockAt(fn (int $try) => $try === 1);

        $this->assertSame($source === AlertSource::Comet ? '500 error' : 'failed, attempts 1', $this->raise($source));

        $this->assertSame(3, $tries());
        $this->assertSame([], $this->rows());
    }

    #[DataProvider('sources')]
    public function test_an_event_that_deadlocks_once_logs_its_alert_once_native_mariadb(AlertSource $source): void
    {
        $this->device(null);
        $tries = $this->deadlockAt(fn (int $try) => $try === 1);

        $this->assertSame($this->accepted($source, 'alert_created'), $this->raise($source));

        $this->assertSame(2, $tries());
        $this->assertSame([[null, 0]], $this->rows());
        $lines = array_column($this->logged, 1);
        $this->assertSame(array_unique($lines), $lines);
    }

    /** @return \Closure(): int how often an alert was about to be inserted */
    private function deadlockAt(callable $which): \Closure
    {
        $tries = 0;
        Alert::creating(function () use (&$tries, $which): void {
            if ($which(++$tries)) {
                throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
            }
        });

        return function () use (&$tries): int {
            return $tries;
        };
    }

    /** The open alert has no client. The storm ticket would name the device's, which the merge is removing. */
    public function test_a_storm_ticket_waits_for_a_merge_and_is_not_made_for_the_removed_client_native_mariadb(): void
    {
        Setting::setValue('tactical_auto_ticket', '1');
        Ticket::factory()->count(10)->create([
            'client_id' => $this->removed->id, 'source' => TicketSource::Alert, 'subject' => 'Earlier alert', 'created_at' => now(),
        ]);
        $this->storedAlert(AlertSource::Tactical, null, $this->device($this->removed));

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        $event = $this->resultOf(fn () => $this->raise(AlertSource::Tactical));

        $this->assertSame(['merged 0', 'processed, attempts 0'], [$this->childResult($pid), $event]);
        $this->assertSame([], Ticket::where('subject', 'not like', 'Earlier alert')->pluck('client_id')->all());
        $this->assertSame(['[Tactical Alert] No automatic ticket was made: the client was removed'],
            array_values(array_column(array_filter($this->logged, fn ($line) => $line[0] === 'warning'), 1)));
    }

    public function test_the_ticket_button_waits_for_a_merge_and_makes_the_ticket_for_the_survivor_native_mariadb(): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->removed, $this->device($this->removed));

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$answer, $waited] = $this->timed(fn () => (string) $this->actingAs($this->user)->post(route('alerts.create-ticket', $alert))->status());

        $this->assertSame(['merged 1', '302'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The button must have waited for the merge');
        $this->assertSame($this->survivor->id, Ticket::sole()->client_id);
        $this->assertSame([$this->survivor->id, Ticket::sole()->id], [$alert->refresh()->client_id, $alert->ticket_id]);
    }

    /** @return array<string, array{string, string}> whose alert and whose ticket it is before the merge */
    public static function ticketsOfTheMerge(): array
    {
        return [
            'alert moves' => ['removed', 'survivor'],
            'ticket moves' => ['survivor', 'removed'],
            'both move' => ['removed', 'removed'],
        ];
    }

    #[DataProvider('ticketsOfTheMerge')]
    public function test_the_attach_button_waits_for_a_merge_and_then_compares_the_clients_native_mariadb(string $alertOf, string $ticketOf): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->{$alertOf}, $this->device($this->removed));
        $ticket = Ticket::factory()->create(['client_id' => $this->{$ticketOf}->id]);

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$answer, $waited] = $this->timed(fn () => (string) $this->actingAs($this->user)
            ->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])->assertSessionMissing('error')->status());

        $this->assertSame([$alertOf === 'removed' ? 'merged 1' : 'merged 0', '302'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The button must have waited for the merge');
        $this->assertSame([$this->survivor->id, $ticket->id], [$alert->refresh()->client_id, $alert->ticket_id]);
        $this->assertSame($this->survivor->id, $ticket->refresh()->client_id);
    }

    public function test_the_attach_button_waits_for_a_merge_and_then_sees_a_deleted_ticket_native_mariadb(): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->removed, null);
        $ticket = Ticket::factory()->create(['client_id' => $this->removed->id]);

        $pid = $this->childHoldsAfter('update `assets`', fn () => DB::transaction(function () use ($ticket) {
            $merged = $this->merge();
            Ticket::findOrFail($ticket->id)->delete();

            return $merged;
        }));
        [$answer, $waited] = $this->timed(fn () => (string) $this->actingAs($this->user)
            ->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])
            ->assertSessionHas('error', 'This ticket was deleted. The alert was not attached.')->status());

        $this->assertSame(['merged 1', '302'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The button must have waited for the merge');
        $this->assertSame([$this->survivor->id, null], [$alert->refresh()->client_id, $alert->ticket_id]);
    }

    /** @return string the status and the message or the created flag */
    private function raiseByApi(string $path, string $token): string
    {
        $response = $this->postJson($path, [
            'client_id' => $this->removed->id, 'source_alert_id' => 'key-1', 'severity' => 'warning', 'title' => 'Example',
        ], $this->bearer($token));

        return $response->status().' '.($response->json('message') ?? json_encode($response->json('created')));
    }

    /** @return array<string, array{string}> */
    public static function apiPaths(): array
    {
        return ['v1' => ['/api/v1/alerts/leif-rmm'], 'alias' => ['/api/rmm/alerts']];
    }

    #[DataProvider('apiPaths')]
    public function test_the_alert_endpoint_waits_for_a_merge_and_refuses_the_removed_client_native_mariadb(string $path): void
    {
        [, $token] = $this->mintApiToken();

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$answer, $waited] = $this->timed(fn () => $this->raiseByApi($path, $token));

        $this->assertSame(['merged 0', '422 The client of this alert was removed. The alert was not saved.'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The endpoint must have waited for the merge');
        $this->assertSame([], $this->rows());
    }

    public function test_a_merge_waits_for_the_alert_endpoint_and_moves_its_alert_native_mariadb(): void
    {
        [, $token] = $this->mintApiToken();
        $deadlocks = (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value;

        $pid = $this->childHoldsAfter('insert into `alerts`', fn () => $this->raiseByApi('/api/v1/alerts/leif-rmm', $token));
        [$merge, $waited] = $this->timed(fn () => $this->merge());

        $this->assertSame(['200 true', 'merged 1'], [$this->childResult($pid), $merge]);
        $this->assertGreaterThan(1.0, $waited, 'The merge must have waited for the endpoint');
        $this->assertSame([[$this->survivor->id, 0]], $this->rows());
        $this->assertSame($deadlocks, (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value);
    }

    /** @return array<string, array{AlertStatus, string}> */
    public static function storedApiAlerts(): array
    {
        return [
            'open alert, endpoint first' => [AlertStatus::Active, 'endpoint'],
            'open alert, merge first' => [AlertStatus::Active, 'merge'],
            'resolved alert, endpoint first' => [AlertStatus::Resolved, 'endpoint'],
            'resolved alert, merge first' => [AlertStatus::Resolved, 'merge'],
        ];
    }

    #[DataProvider('storedApiAlerts')]
    public function test_a_stored_alert_of_the_endpoint_is_updated_and_moved_without_a_deadlock_native_mariadb(AlertStatus $status, string $first): void
    {
        [, $token] = $this->mintApiToken();
        Alert::create([
            'client_id' => $this->removed->id, 'source' => AlertSource::LeifRmm, 'source_alert_id' => 'key-1',
            'severity' => 'warning', 'status' => $status, 'title' => 'First title', 'fired_at' => now()->subDay(),
        ]);
        $raise = fn () => $this->raiseByApi('/api/v1/alerts/leif-rmm', $token);
        $merge = fn () => $this->merge();
        $deadlocks = (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value;

        if ($first === 'endpoint') {
            $pid = $this->childHoldsAfter('update `alerts`', $raise);
            $merged = $this->resultOf($merge);
            $answer = $this->childResult($pid);
        } else {
            $pid = $this->childHoldsAfter('update `alerts` set `client_id`', $merge);
            $answer = $this->resultOf($raise);
            $merged = $this->childResult($pid);
        }

        $this->assertSame(['merged 1', '200 false'], [$merged, $answer]);
        $this->assertSame([[$this->survivor->id, 1]], $this->rows());
        $this->assertTrue(Alert::sole()->isOpen());
        $this->assertSame($deadlocks, (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value);
    }
}
