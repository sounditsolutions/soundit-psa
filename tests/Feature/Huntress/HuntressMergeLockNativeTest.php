<?php

namespace Tests\Feature\Huntress;

use App\Models\Alert;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientService;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A Huntress incident and a client merge at the same time, on two connections of a
 * real MariaDB (PSA-608). SQLite drops the locks, so there these tests are
 * skipped. A forked child holds its transaction for two seconds after a chosen
 * query, and the parent acts in between. Fixtures must be committed for the
 * other connection to see them, so this class truncates.
 */
class HuntressMergeLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const KEY = 'synthetic-huntress-key';

    private const REPORT = 'https://synthetic.huntress.io/org/42/incident_reports/9182';

    private const INCIDENT = 'CRITICAL - Incident on PC-02 (Synthetic Title Org)';

    private const BULLETIN = 'Introducing the new synthetic dashboard';

    /** @var resource */
    private $socket;

    private Client $survivor;

    private Client $removed;

    private User $user;

    /** @var list<array{string, string, array}> level, text and context */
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
        [$this->survivor, $this->removed] = Client::factory()->count(2)->create(['is_active' => true])->all();
        $this->removed->update(['huntress_organization_id' => 42]);
        // Only this name leads to the survivor once the other client is removed.
        $this->survivor->update(['name' => 'Synthetic Title Org']);
        DB::table('huntress_link_mutex')->insertOrIgnore(['id' => 1, 'version' => 0]);
        [$this->user] = User::factory()->count(3)->create(['is_active' => true])->all();
        Setting::setValue('huntress_system_user_id', (string) $this->user->id);
        Setting::setEncrypted('huntress_cw_api_key', self::KEY);
        Log::listen(function ($line): void {
            $this->logged[] = [$line->level, (string) $line->message, $line->context];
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

    /** @return string the status and whether the answer names a ticket */
    private function incident(string $title = self::INCIDENT, string $text = 'Synthetic text. '.self::REPORT): string
    {
        $response = $this->postJson('/api/huntress/v4_6_release/apis/3.0/service/tickets', [
            'summary' => $title, 'initialDescription' => $text, 'company' => ['id' => $this->removed->id],
        ], ['Authorization' => 'Basic '.base64_encode('SoundPSA+synthetic:'.self::KEY)]);

        return $response->status().' '.($response->json('id') ? 'ticket' : 'none');
    }

    /** @return list<string> which client each row has: survivor, removed or other */
    private function ownersOf(string $table): array
    {
        $names = [$this->survivor->id => 'survivor', $this->removed->id => 'removed'];

        return DB::table($table)->orderBy('id')->pluck('client_id')->map(fn ($id) => $names[$id] ?? 'other')->all();
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return ['ticket' => ['tickets'], 'alert' => ['alerts']];
    }

    #[DataProvider('tables')]
    public function test_an_incident_waits_for_a_merge_and_is_written_for_the_survivor_native_mariadb(string $table): void
    {
        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$answer, $waited] = $this->timed(fn () => $this->incident());

        $this->assertSame(['merged 0', '201 ticket'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The incident must have waited for the merge');
        $this->assertSame(['survivor'], $this->ownersOf($table));
        $this->assertSame([], $this->errors());
    }

    public function test_a_bulletin_waits_for_a_merge_and_makes_a_ticket_for_the_survivor_native_mariadb(): void
    {
        // Found by its organization number, which only the removed client has until the merge ends.
        $this->survivor->update(['huntress_organization_id' => 43]);
        $pid = $this->childHoldsAfter('update `assets`', fn () => DB::transaction(function () {
            $merged = $this->merge();
            Client::withTrashed()->whereKey($this->removed->id)->update(['huntress_organization_id' => null]);
            Client::whereKey($this->survivor->id)->update(['huntress_organization_id' => 42]);

            return $merged;
        }));
        [$answer, $waited] = $this->timed(fn () => $this->incident(self::BULLETIN, 'See https://synthetic.huntress.io/org/42/dashboard'));

        $this->assertSame(['merged 0', '201 ticket'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The bulletin must have waited for the merge');
        $this->assertSame([['survivor'], []], [$this->ownersOf('tickets'), $this->ownersOf('alerts')]);
    }

    /** @return array<string, array{string, string}> table, the query after which the incident is held */
    public static function heldIncidents(): array
    {
        $cases = [];
        foreach (self::tables() as $name => [$table]) {
            $cases["{$name}, held after the client check"] = [$table, 'select `id` from `clients`'];
            $cases["{$name}, held after the ticket"] = [$table, 'insert into `tickets`'];
        }

        return $cases;
    }

    #[DataProvider('heldIncidents')]
    public function test_a_merge_waits_for_an_incident_and_moves_what_it_wrote_native_mariadb(string $table, string $heldAfter): void
    {
        $deadlocks = $this->deadlocks();
        $pid = $this->childHoldsAfter($heldAfter, fn () => $this->incident());
        [$merge, $waited] = $this->timed(fn () => $this->merge());

        $this->assertSame(['201 ticket', 'merged 1'], [$this->childResult($pid), $merge]);
        $this->assertGreaterThan(1.0, $waited, 'The merge must have waited for the incident');
        $this->assertSame(['survivor'], $this->ownersOf($table));
        $this->assertSame($deadlocks, $this->deadlocks());
    }

    /** @return array<string, array{string}> */
    public static function queues(): array
    {
        return ['sync' => ['sync'], 'database' => ['database']];
    }

    #[DataProvider('queues')]
    public function test_an_incident_that_finds_no_survivor_after_a_merge_is_refused_native_mariadb(string $queue): void
    {
        config(['queue.default' => $queue]);
        $this->survivor->update(['name' => 'Synthetic Other Name']);

        $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
        [$answer, $waited] = $this->timed(fn () => $this->incident());

        $this->assertSame(['merged 0', '500 none'], [$this->childResult($pid), $answer]);
        $this->assertGreaterThan(1.0, $waited, 'The incident must have waited for the merge');
        foreach (['tickets', 'ticket_notes', 'alerts', 'huntress_link_candidates', 'jobs', 'signal_events'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([[
            'error',
            '[Huntress CW] Incident refused, no ticket was made: its client is not available any more',
            ['record_id' => 9182, 'client_id' => $this->removed->id],
        ]], $this->errors());
    }

    /**
     * The first run finds the client and ends in a deadlock thrown by the test. The client is then
     * made inactive, and a merge of it starts. The second run reads while that merge is open.
     */
    public function test_an_incident_run_again_waits_for_a_merge_of_the_client_found_before_native_mariadb(): void
    {
        $this->survivor->update(['name' => 'Synthetic Other Name']);
        $tries = 0;
        Alert::creating(function () use (&$tries): void {
            if (++$tries === 1) {
                throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
            }
        });
        $pid = null;
        Event::listen(TransactionRolledBack::class, function () use (&$pid): void {
            if ($pid === null) {
                $pid = 0;
                Client::whereKey($this->removed->id)->update(['is_active' => false]);
                $pid = $this->childHoldsAfter('update `assets`', fn () => $this->merge());
            }
        });

        [$answer, $waited] = $this->timed(fn () => $this->incident());

        $this->assertSame(['merged 0', '500 none', 1], [$this->childResult($pid), $answer, $tries]);
        $this->assertGreaterThan(1.0, $waited, 'The second run must have waited for the merge');
        $this->assertSame([[
            'error',
            '[Huntress CW] Incident refused, no ticket was made: its client is not available any more',
            ['record_id' => 9182, 'client_id' => $this->removed->id],
        ]], $this->errors());
    }

    /** @return array<string, array{class-string, int, string, int}> model at whose insert it deadlocks, how often, answer, runs */
    public static function deadlockCases(): array
    {
        return [
            'ticket, once' => [Ticket::class, 1, '201 ticket', 2],
            'alert, once' => [Alert::class, 1, '201 ticket', 2],
            'ticket, always' => [Ticket::class, 9, '500 none', 3],
        ];
    }

    /** The deadlock is thrown by the test. The ticket is inserted in a transaction inside the incident's own. */
    #[DataProvider('deadlockCases')]
    public function test_an_incident_that_deadlocks_is_run_at_most_three_times_native_mariadb(string $model, int $times, string $expected, int $runs): void
    {
        $tries = 0;
        $model::creating(function () use (&$tries, $times): void {
            if (++$tries <= $times) {
                throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
            }
        });

        $this->assertSame([$expected, $runs], [$this->incident(), $tries]);
        $this->assertSame($expected === '201 ticket' ? ['removed'] : [], $this->ownersOf('tickets'));
    }

    private function deadlocks(): int
    {
        return (int) DB::selectOne("show global status like 'Innodb_deadlocks'")->Value;
    }

    private function errors(): array
    {
        return array_values(array_filter($this->logged, fn ($line) => $line[0] === 'error'));
    }
}
