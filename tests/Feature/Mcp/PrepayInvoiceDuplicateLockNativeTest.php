<?php

namespace Tests\Feature\Mcp;

use App\Enums\PersonType;
use App\Enums\TechnicianRunState;
use App\Enums\TicketStatus;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Mcp\StaffPrepayInvoiceToolExecutor;
use App\Services\Stripe\StripeSyncService;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The prepay-invoice verb's contract row lock on a real MariaDB connection (#8980 item 5).
 * SQLite compiles lockForUpdate() to nothing, so only this test sees it. Synthetic data only.
 *
 * A second connection, in a forked child, locks the contract row FOR UPDATE, inserts another
 * awaiting run of this verb for the same client and contract (as a concurrent staging does),
 * and commits about two seconds later. The staging or approval under test starts while that
 * lock is held. With the lock it waits, then reads the committed run: the staged card names it,
 * or the approval refuses with nothing created. Without the lock its read does not see the
 * uncommitted run, so the card has no warning, or an invoice is created, and this test goes red.
 *
 * Fixtures must be committed for the other connection to see them, so this class truncates
 * instead of wrapping a transaction, and only on mariadb.
 */
class PrepayInvoiceDuplicateLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const TOOL = StaffPrepayInvoiceToolExecutor::TOOL;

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
            $this->markTestSkipped('Native FOR UPDATE wait on a second connection; runs only on a mariadb connection (#8980).');
        }
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed to hold the row from a second process');
        Http::preventStrayRequests();
        Queue::fake();
        $actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
    }

    /** @return array{client: Client, contract: Contract, person: Person, ticket: Ticket, other_ticket: Ticket} */
    private function fixture(): array
    {
        $sku = Sku::create(['name' => 'Example Prepaid Block', 'sku_code' => 'EX-BLOCK-'.uniqid(), 'unit_price' => 100.00, 'unit_cost' => 40.00,
            'prepaid_time_minutes' => 120, 'is_taxable' => false, 'is_active' => true]);
        $client = Client::create(['name' => 'Example Studio Co.', 'stripe_customer_id' => 'cus_synthetic1']);
        $contract = Contract::create(['client_id' => $client->id, 'name' => 'Example Managed Services', 'type' => 'managed', 'status' => 'active',
            'start_date' => '2026-01-01', 'prepay_as_amount' => false, 'prepay_total' => 0, 'prepay_used' => 0, 'prepay_balance' => 0,
            'portal_prepay_sku_id' => $sku->id]);
        $person = Person::create(['client_id' => $client->id, 'person_type' => PersonType::User, 'first_name' => 'Alex', 'last_name' => 'Example',
            'email' => 'alex@example.test', 'is_active' => true]);
        $ticket = Ticket::factory()->for($client)->create(['subject' => 'Prepaid block request', 'status' => TicketStatus::New->value]);
        $otherTicket = Ticket::factory()->for($client)->create(['subject' => 'Prepaid block request again', 'status' => TicketStatus::New->value]);

        return ['client' => $client, 'contract' => $contract, 'person' => $person, 'ticket' => $ticket, 'other_ticket' => $otherTicket];
    }

    /** @return array<string, mixed> */
    private function stageCall(array $f, string $token, array $extra = []): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => self::TOOL, 'arguments' => array_merge([
                'client_id' => $f['client']->id, 'contract_id' => $f['contract']->id, 'person_id' => $f['person']->id,
                'ticket_id' => $f['ticket']->id, 'reason' => 'client asked for a prepaid block', 'staged' => true,
            ], $extra)],
        ]);

        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }

    /**
     * Run $act while a forked child holds the contract row and inserts another awaiting run for it.
     *
     * @return array{0: mixed, 1: int, 2: float} the act's result, the child's run id and the seconds $act waited
     */
    private function whileAnotherStagingHoldsTheContract(array $f, callable $act): array
    {
        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($parentEnd);
            $this->holdContractThenInsertRun($childEnd, (int) $f['contract']->id, (int) $f['client']->id, (int) $f['other_ticket']->id);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $this->assertSame("locked\n", fgets($parentEnd), 'the second connection must hold the contract before the act runs');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $started = microtime(true);
        $result = $act();
        $waited = microtime(true) - $started;
        $line = (string) fgets($parentEnd);
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);
        $this->assertMatchesRegularExpression('/^committed \d+\n$/', $line, 'the second connection must have committed its run');

        return [$result, (int) substr(trim($line), strlen('committed ')), $waited];
    }

    public function test_a_staging_racing_another_staging_for_the_contract_waits_and_names_it_native_mariadb(): void
    {
        $f = $this->fixture();
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL.':staged'], label: 'agentbot', aiActor: true);

        [$staged, $otherId, $waited] = $this->whileAnotherStagingHoldsTheContract($f, fn () => $this->stageCall($f, $token));

        $this->assertTrue($staged['success'] ?? false, json_encode($staged));
        $this->assertGreaterThan(1.0, $waited, 'the staging must have waited on the held contract row');
        $content = (string) TechnicianRun::findOrFail($staged['run_id'])->proposed_content;
        $this->assertStringContainsString('WARNING (as of staging): another prepaid-block invoice proposal for this contract exists: run #'.$otherId.' on ticket '.$f['other_ticket']->display_id.' (awaiting approval).', $content);
    }

    public function test_an_approval_racing_another_staging_for_the_contract_waits_and_refuses_native_mariadb(): void
    {
        $f = $this->fixture();
        $this->mock(StripeSyncService::class, fn (MockInterface $m) => $m->shouldNotReceive('pushInvoiceToStripe'));
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL.':staged'], label: 'agentbot', aiActor: true);
        $staged = $this->stageCall($f, $token);
        $this->assertTrue($staged['success'] ?? false, json_encode($staged));
        $run = TechnicianRun::findOrFail($staged['run_id']);
        $this->assertStringNotContainsString('WARNING', (string) $run->proposed_content, 'positive control: staged alone');
        $admin = User::factory()->admin()->create(['is_active' => true]);

        [$result, $otherId, $waited] = $this->whileAnotherStagingHoldsTheContract($f,
            fn () => app(StaffPrepayInvoiceToolExecutor::class)->approveStagedRun($run, $admin->id));

        $this->assertGreaterThan(1.0, $waited, 'the approval must have waited on the held contract row');
        $this->assertSame('gate_declined', $result->status, (string) $result->message);
        $this->assertStringContainsString('run #'.$otherId.' on ticket '.$f['other_ticket']->display_id.' (awaiting approval)', (string) $result->message);
        $this->assertStringContainsString('Nothing was created', (string) $result->message);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(TechnicianRunState::AwaitingApproval, $run->fresh()->state);
    }

    /**
     * The other direction: this staging holds the contract row until its run is committed. A
     * second connection that asks for the row while this staging is writing its run waits until
     * the run is committed, so a concurrent staging always reads it. Without the transaction the
     * lock would end with the SELECT and the second connection would not wait.
     */
    public function test_a_staging_holds_the_contract_until_its_run_is_committed_native_mariadb(): void
    {
        $f = $this->fixture();
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL.':staged'], label: 'agentbot', aiActor: true);
        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($parentEnd);
            $this->waitThenLockContract($childEnd, (int) $f['contract']->id);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $signalled = false;
        TechnicianRun::creating(function () use ($parentEnd, &$signalled): void {
            // The run is about to be written: let the other connection ask for the contract now.
            fwrite($parentEnd, "go\n");
            $signalled = true;
            usleep(2_000_000);
        });

        $staged = $this->stageCall($f, $token);
        $line = (string) fgets($parentEnd);
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);

        $this->assertTrue($signalled, 'positive control: the staging reached the run insert');
        $this->assertTrue($staged['success'] ?? false, json_encode($staged));
        $this->assertMatchesRegularExpression('/^waited (\d+\.\d+) saw_run=1\n$/', $line, 'the other connection reports its wait and that it saw the committed run');
        $this->assertGreaterThan(1.0, (float) substr($line, strlen('waited ')), 'the other connection waited for the staging to commit');
    }

    /**
     * Forked child for the test above: wait for "go", then lock the contract, time the wait,
     * check the staged run is visible, report and die by SIGKILL.
     *
     * @param  resource  $socket
     */
    private function waitThenLockContract($socket, int $contractId): never
    {
        try {
            $config = config('database.connections.'.config('database.default'));
            $dsn = ($config['unix_socket'] ?? '') !== ''
                ? 'mysql:unix_socket='.$config['unix_socket'].';dbname='.$config['database']
                : 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];
            $pdo = new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            stream_set_timeout($socket, 15);
            fgets($socket);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');
            $pdo->beginTransaction();
            $started = microtime(true);
            $pdo->prepare('select id from contracts where id = ? for update')->execute([$contractId]);
            $waited = microtime(true) - $started;
            $seen = (int) $pdo->query("select count(*) from technician_runs where action_type = '".StaffPrepayInvoiceToolExecutor::STAGED_TOOL."'")->fetchColumn();
            $pdo->commit();
            fwrite($socket, sprintf("waited %.3f saw_run=%d\n", $waited, $seen));
        } catch (\Throwable $e) {
            fwrite($socket, 'child error: '.$e->getMessage()."\n");
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    /**
     * The forked child: its own PDO (never the parent's connection), lock the contract, report,
     * wait, insert an awaiting run of this verb for the same client and contract, commit, report
     * its id, and die by SIGKILL so no shutdown code touches the sockets it shares with the parent.
     *
     * @param  resource  $socket
     */
    private function holdContractThenInsertRun($socket, int $contractId, int $clientId, int $ticketId): never
    {
        try {
            $config = config('database.connections.'.config('database.default'));
            $dsn = ($config['unix_socket'] ?? '') !== ''
                ? 'mysql:unix_socket='.$config['unix_socket'].';dbname='.$config['database']
                : 'mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'];
            $pdo = new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            $pdo->prepare('select id from contracts where id = ? for update')->execute([$contractId]);
            fwrite($socket, "locked\n");
            usleep(2_000_000);
            $now = date('Y-m-d H:i:s');
            $pdo->prepare('insert into technician_runs (ticket_id, client_id, action_type, content_hash, state, proposed_content, proposed_meta, tokens_used, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
                ->execute([$ticketId, $clientId, StaffPrepayInvoiceToolExecutor::STAGED_TOOL, hash('sha256', 'concurrent-'.$contractId),
                    TechnicianRunState::AwaitingApproval->value, 'concurrent staging', json_encode(['redacted_params' => ['contract_id' => $contractId]]), $now, $now]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
            fwrite($socket, "committed {$id}\n");
        } catch (\Throwable $e) {
            fwrite($socket, 'child error: '.$e->getMessage()."\n");
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
