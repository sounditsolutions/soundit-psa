<?php

namespace Tests\Feature\Triage;

use App\Models\Client;
use App\Models\Person;
use App\Models\Ticket;
use App\Services\Triage\ContactResolver;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The contact step's ticket lock and its second try, on a real MariaDB. SQLite
 * compiles lockForUpdate() to nothing, so there these tests are skipped.
 *
 * Fixtures must be committed for a second connection to see them, so this class
 * truncates instead of wrapping a transaction, and only on mariadb.
 */
class ContactResolverLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private Client $own;

    private Client $other;

    private Person $person;

    private Ticket $ticket;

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
        Http::preventStrayRequests();
        $this->own = Client::factory()->create();
        $this->other = Client::factory()->create();
        $this->person = Person::create([
            'client_id' => $this->other->id, 'first_name' => 'Dana', 'last_name' => 'Example',
            'email' => 'dana@example.test', 'is_active' => true,
        ]);
        $this->ticket = Ticket::factory()->create([
            'client_id' => null, 'contact_id' => null,
            'subject' => 'please look', 'description' => 'mail from dana@example.test',
        ])->fresh();
    }

    private static function secondConnection(): \PDO
    {
        $config = config('database.connections.'.config('database.default'));
        $dsn = ($config['unix_socket'] ?? '') !== ''
            ? 'mysql:unix_socket='.$config['unix_socket'].';dbname='.$config['database']
            : 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];

        return new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * A forked child locks the ticket, says so, waits, runs one update and commits.
     * It ends by SIGKILL, so no shutdown code touches what it shares with the parent.
     *
     * @return array{int, resource}
     */
    private function holdTheTicketThen(int $microseconds, string $update, array $bindings): array
    {
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            try {
                $pdo = self::secondConnection();
                $pdo->beginTransaction();
                $pdo->prepare('select id from tickets where id = ? for update')->execute([$this->ticket->id]);
                fwrite($childEnd, "locked\n");
                usleep($microseconds);
                $pdo->prepare($update)->execute($bindings);
                $pdo->commit();
                fwrite($childEnd, "committed\n");
            } catch (\Throwable $e) {
                fwrite($childEnd, 'child error: '.$e->getMessage()."\n");
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $this->assertSame("locked\n", fgets($parentEnd), 'the second connection must hold the ticket before the step starts');

        return [$pid, $parentEnd];
    }

    /** @param  array{int, resource}  $child */
    private function assertCommitted(array $child): void
    {
        $this->assertSame("committed\n", fgets($child[1]));
        fclose($child[1]);
        pcntl_waitpid($child[0], $status);
    }

    /** The change is to the match's own client, so only the comparison with the start stops the write. */
    public function test_the_step_waits_for_a_staff_change_and_then_leaves_the_ticket_alone_native_mariadb(): void
    {
        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $child = $this->holdTheTicketThen(2_000_000, 'update tickets set client_id = ? where id = ?', [$this->other->id, $this->ticket->id]);

        $started = microtime(true);
        $resolution = ContactResolver::resolve($this->ticket);
        $waited = microtime(true) - $started;

        $this->assertCommitted($child);
        $this->assertNull($resolution);
        $this->assertSame([$this->other->id, null], [$this->ticket->fresh()->client_id, $this->ticket->fresh()->contact_id]);
        $this->assertGreaterThan(1.0, $waited, 'the step must have waited on the held ticket');
    }

    /** The first try times out after two seconds; the ticket is released a second later, while the second try waits. */
    public function test_a_lock_wait_gets_a_second_try_native_mariadb(): void
    {
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
        $child = $this->holdTheTicketThen(3_000_000, 'update people set client_id = ? where id = ?', [$this->own->id, $this->person->id]);
        $tries = $this->countRollbacks();

        $this->assertNotNull(ContactResolver::resolve($this->ticket));

        $this->assertCommitted($child);
        $this->assertSame(1, $tries());
        $this->assertSame([$this->own->id, $this->person->id], [$this->ticket->fresh()->client_id, $this->ticket->fresh()->contact_id]);
    }

    /** The first try has read ticket, person and client when it ends in a deadlock; the person changes before the second try. */
    public function test_the_second_try_uses_no_value_of_the_first_native_mariadb(): void
    {
        $this->deadlockAtTheUpdate(1);
        // Before the rollback the ticket's update holds a lock on the person, for its foreign key.
        app('events')->listen(TransactionRolledBack::class, fn () => self::secondConnection()
            ->exec("update people set client_id = {$this->own->id} where id = {$this->person->id}"));

        $resolution = ContactResolver::resolve($this->ticket);

        $this->assertSame($this->own->id, $resolution?->client?->id);
        $this->assertSame([$this->own->id, $this->person->id], [$this->ticket->fresh()->client_id, $this->ticket->fresh()->contact_id]);
        $this->assertSame([$this->own->id, $this->person->id], [$this->ticket->client_id, $this->ticket->contact_id]);
    }

    public function test_a_second_deadlock_ends_the_step_native_mariadb(): void
    {
        $failures = $this->deadlockAtTheUpdate(2);

        try {
            ContactResolver::resolve($this->ticket);
            $this->fail('the second deadlock must come out');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Deadlock found', $e->getMessage());
        }

        $this->assertSame(2, $failures());
        $this->assertSame([null, null], [$this->ticket->fresh()->client_id, $this->ticket->fresh()->contact_id]);
        // The object the caller goes on with holds nothing that was rolled back.
        $this->assertSame([null, null], [$this->ticket->client_id, $this->ticket->contact_id]);
        $this->assertSame([], $this->ticket->getDirty());
    }

    private function countRollbacks(): \Closure
    {
        $count = 0;
        app('events')->listen(TransactionRolledBack::class, function () use (&$count): void {
            $count++;
        });

        return function () use (&$count): int {
            return $count;
        };
    }

    /** Fail as a deadlock does, right after the ticket's update, the given number of times. */
    private function deadlockAtTheUpdate(int $times): \Closure
    {
        $count = 0;
        DB::listen(function ($query) use (&$count, $times): void {
            if (str_starts_with($query->sql, 'update `tickets`')) {
                $count++;
                if ($count <= $times) {
                    throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
                }
            }
        });

        return function () use (&$count): int {
            return $count;
        };
    }
}
