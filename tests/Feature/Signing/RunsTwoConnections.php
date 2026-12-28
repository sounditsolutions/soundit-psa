<?php

namespace Tests\Feature\Signing;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Two connections at once on a real MariaDB (the "MariaDB 10.11 lock order" CI
 * job). SQLite compiles lockForUpdate() to nothing, so only these tests see the
 * locks. A forked child takes its locks first, says so, waits two seconds and
 * goes on; the parent starts its own call in between.
 *
 * Fixtures must be committed for the other connection to see them, so a class
 * with this trait truncates instead of wrapping a transaction, and only on mariadb.
 */
trait RunsTwoConnections
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    /** @var resource */
    private $socket;

    /** The fixture each test starts from. */
    abstract private function buildContract(): void;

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
        $this->buildContract();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Run $act in a forked child on its own connection, and return once the
     * child reports that it holds its first locks. The child ends by SIGKILL, so
     * no shutdown code touches what it shares with the parent.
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
            $pause = function () use ($childEnd): void {
                fwrite($childEnd, "holding\n");
                usleep(2_000_000);
            };
            try {
                $result = $act($pause);
            } catch (\Throwable $error) {
                $result = 'threw: '.$error->getMessage();
            }
            fwrite($childEnd, str_replace("\n", ' ', $result)."\n");
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($childEnd);
        stream_set_timeout($this->socket, 20);
        $said = fgets($this->socket);
        if ($said !== "holding\n") {
            // Do not leave a child behind that could write during the next test.
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame("holding\n", $said, 'The child must hold its locks before the parent starts');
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

    /** Pause the child right after its first read of the contract row. */
    private function pauseAfterContractRead(callable $pause): void
    {
        $paused = false;
        DB::listen(function ($query) use (&$paused, $pause): void {
            if (! $paused && str_starts_with($query->sql, 'select * from `contracts`')) {
                $paused = true;
                $pause();
            }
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
}
