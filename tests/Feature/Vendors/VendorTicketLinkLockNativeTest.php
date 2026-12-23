<?php

namespace Tests\Feature\Vendors;

use App\Enums\TicketStatus;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Services\Vendors\VendorService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * VendorService::linkTicket()'s ticket lock on a real MariaDB connection. SQLite
 * compiles lockForUpdate() to nothing, so there this test is skipped.
 *
 * A second connection, in a forked child, takes SELECT ... FOR UPDATE on the
 * ticket, waits about two seconds, marks it merged into another ticket and
 * commits. The link call starts while that lock is held. With the lock in
 * linkTicket(), the call waits, then reads the merge and refuses. Without it, the
 * call reads the ticket as not merged, can still wait at the insert's foreign
 * key, and then links the vendor to the merged ticket. So the refusal and the
 * empty link table are asserted, not only the wait.
 *
 * Fixtures must be committed for the other connection to see them, so this
 * class truncates instead of wrapping a transaction, and only on mariadb.
 */
class VendorTicketLinkLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    protected function truncateDatabaseTables(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            return;
        }
        $this->truncateNativeTables();
        // Leave nothing committed behind for the tests that run after this one.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_a_link_waits_for_a_merge_and_is_then_refused_native_mariadb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Native FOR UPDATE wait on a second connection; runs only on a mariadb connection.');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed to hold the row from a second process');

        [$surviving, $merged] = Ticket::factory()->count(2)->create(['client_id' => Client::factory()->create()->id])->all();
        $vendor = Vendor::create(['name' => 'Example Backup Co.']);

        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($parentEnd);
            $this->holdLockThenMerge($childEnd, (int) $merged->id, (int) $surviving->id);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $this->assertSame("locked\n", fgets($parentEnd), 'the second connection must hold the ticket before the link starts');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $errors = [];
        $started = microtime(true);
        try {
            app(VendorService::class)->linkTicket($merged, $vendor);
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        $waited = microtime(true) - $started;
        $this->assertSame("committed\n", fgets($parentEnd), 'the second connection must have committed its merge');
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);

        $this->assertSame(
            ['ticket_id' => ["This ticket was merged into ticket {$surviving->id}. A vendor cannot be linked to a merged ticket."]],
            $errors,
            'the link must be refused because the ticket was merged while it waited',
        );
        $this->assertSame(0, DB::table('ticket_vendor')->count(), 'a refused link must leave no row');
        $this->assertGreaterThan(1.0, $waited, 'the link must have waited on the held ticket');
        $this->assertSame($surviving->id, $merged->fresh()->parent_ticket_id);
    }

    /**
     * The forked child: its own PDO (never the parent's connection), lock the
     * ticket, report, wait, write the fields mergeTickets() writes on the merged
     * ticket, commit, report, and die by SIGKILL so no shutdown code touches the
     * sockets it shares with the parent.
     *
     * @param  resource  $socket
     */
    private function holdLockThenMerge($socket, int $mergedId, int $survivingId): never
    {
        try {
            $config = config('database.connections.'.config('database.default'));
            $dsn = ($config['unix_socket'] ?? '') !== ''
                ? 'mysql:unix_socket='.$config['unix_socket'].';dbname='.$config['database']
                : 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];
            $pdo = new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            $pdo->prepare('select id from tickets where id = ? for update')->execute([$mergedId]);
            fwrite($socket, "locked\n");
            usleep(2_000_000);
            $pdo->prepare('update tickets set parent_ticket_id = ?, status = ?, closed_at = now(), resolved_at = now(), resolution = ? where id = ?')
                ->execute([$survivingId, TicketStatus::Closed->value, 'Merged.', $mergedId]);
            $pdo->commit();
            fwrite($socket, "committed\n");
        } catch (\Throwable $e) {
            fwrite($socket, 'child error: '.$e->getMessage()."\n");
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
