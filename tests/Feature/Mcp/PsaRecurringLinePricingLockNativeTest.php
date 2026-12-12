<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\Contract;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * set_recurring_profile_line_pricing's row lock on a real MariaDB connection
 * (the "MariaDB 10.11 lock order" CI job; card peem3qD2 PR2, r2, A1). SQLite
 * compiles lockForUpdate() to nothing, so only this test sees it.
 *
 * A second connection, in a forked child, takes SELECT ... FOR UPDATE on the
 * line, then changes the line in place and commits about two seconds later,
 * as an in-place writer would. The tool call starts while that lock is held,
 * with the pre-change stamp. With the lock, the tool waits, then reads the
 * committed change and refuses: nothing it writes, no audit row. Without the
 * lock it reads the old row, passes the stamp check, waits only at its UPDATE
 * and then overwrites the other writer's change (the lost update the lock
 * exists to stop), so this test goes red.
 *
 * Fixtures must be committed for the other connection to see them, so this
 * class truncates instead of wrapping a transaction, and only on mariadb.
 */
class PsaRecurringLinePricingLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const TOOL = 'set_recurring_profile_line_pricing';

    protected function truncateDatabaseTables(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            return;
        }
        $this->truncateNativeTables();
        // Leave nothing committed behind for the tests that run after this one.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_the_row_lock_refuses_a_write_racing_an_in_place_change_native_mariadb(): void
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Native FOR UPDATE wait on a second connection; runs only on a mariadb connection (peem3qD2 PR2 A1).');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed to hold the row from a second process');

        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
        $client = Client::factory()->create();
        $contract = Contract::create([
            'client_id' => $client->id, 'name' => 'Managed Services Agreement', 'type' => 'managed',
            'status' => 'active', 'billing_source' => 'psa', 'billing_period' => 'monthly', 'billing_day' => 1,
            'payment_terms_days' => 15, 'start_date' => now()->subYear()->toDateString(),
        ]);
        $profile = RecurringInvoiceProfile::create([
            'contract_id' => $contract->id, 'name' => 'Monthly Managed', 'is_active' => true,
            'billing_period' => 'monthly', 'billing_day' => 1, 'payment_terms_days' => 15,
            'next_run_date' => today()->toDateString(), 'last_run_date' => today()->subMonth()->toDateString(),
        ]);
        $line = RecurringInvoiceProfileLine::create([
            'profile_id' => $profile->id, 'description' => 'Users Gold', 'unit_price' => 144.00,
            'pricing_tiers' => [['up_to' => 1, 'unit_price' => 144.0], ['up_to' => 4, 'unit_price' => 96.0], ['up_to' => 9, 'unit_price' => 80.0], ['up_to' => null, 'unit_price' => 64.0]],
            'pricing_mode' => 'graduated', 'quantity_type' => 'fixed', 'fixed_quantity' => 4, 'is_taxable' => true, 'sort_order' => 0,
        ])->fresh();
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'billing-writer');
        $readStamp = $line->updated_at->toIso8601String();
        $otherStamp = $line->updated_at->copy()->addMinute()->format('Y-m-d H:i:s');
        $otherTiers = json_encode([['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]]);

        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($parentEnd);
            $this->holdLockThenChangeLine($childEnd, (int) $line->id, $otherTiers, $otherStamp);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $this->assertSame("locked\n", fgets($parentEnd), 'the second connection must hold the row before the tool runs');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $started = microtime(true);
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => self::TOOL, 'arguments' => [
                'client_id' => $client->id, 'profile_id' => $profile->id, 'line_id' => $line->id,
                'expected_updated_at' => $readStamp, 'pricing_mode' => 'volume', 'reason' => 'contract rate card update',
            ]],
        ]);
        $waited = microtime(true) - $started;
        $this->assertSame("committed\n", fgets($parentEnd), 'the second connection must have committed its change');
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);

        $this->assertGreaterThan(1.0, $waited, 'the tool call must have waited on the held row');
        $this->assertTrue((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));
        $this->assertStringContainsString('changed since you read it', (string) $response->json('result.content.0.text'));

        // The row is exactly the other writer's committed change; the tool wrote nothing over it.
        $stored = (array) DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->first();
        $this->assertSame('graduated', $stored['pricing_mode']);
        $this->assertSame([['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 80]], json_decode((string) $stored['pricing_tiers'], true));
        $this->assertSame('96.00', number_format((float) $stored['unit_price'], 2, '.', ''));
        $this->assertSame($otherStamp, (string) $stored['updated_at']);
        $this->assertSame(0, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    /**
     * The forked child: its own PDO (never the parent's connection), lock the
     * line, report, wait, change it in place, commit, report, and die by
     * SIGKILL so no shutdown code touches the sockets it shares with the parent.
     *
     * @param  resource  $socket
     */
    private function holdLockThenChangeLine($socket, int $lineId, string $tiers, string $stamp): never
    {
        try {
            $config = config('database.connections.'.config('database.default'));
            $dsn = ($config['unix_socket'] ?? '') !== ''
                ? 'mysql:unix_socket='.$config['unix_socket'].';dbname='.$config['database']
                : 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];
            $pdo = new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            $pdo->prepare('select id from recurring_invoice_profile_lines where id = ? for update')->execute([$lineId]);
            fwrite($socket, "locked\n");
            usleep(2_000_000);
            $pdo->prepare('update recurring_invoice_profile_lines set pricing_tiers = ?, unit_price = ?, updated_at = ? where id = ?')
                ->execute([$tiers, '96.00', $stamp, $lineId]);
            $pdo->commit();
            fwrite($socket, "committed\n");
        } catch (\Throwable $e) {
            fwrite($socket, 'child error: '.$e->getMessage()."\n");
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
