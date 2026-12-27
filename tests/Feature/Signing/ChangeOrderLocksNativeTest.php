<?php

namespace Tests\Feature\Signing;

use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two connections at once on a real MariaDB (the "MariaDB 10.11 lock order" CI
 * job). SQLite compiles lockForUpdate() to nothing, so only these tests see the
 * locks. A forked child takes its locks first, says so, waits two seconds and
 * goes on; the parent starts its own call in between.
 *
 * Fixtures must be committed for the other connection to see them, so this
 * class truncates instead of wrapping a transaction, and only on mariadb.
 */
class ChangeOrderLocksNativeTest extends TestCase
{
    use BuildsChangeOrders;
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    /** @var resource */
    private $socket;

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

    /**
     * An apply holds the contract; a restore of the document before it starts.
     * The restore must wait at the contract, holding nothing the apply needs, and
     * then see the apply. If it took other rows first, each would wait for the
     * other and the database would end one of them as a deadlock.
     */
    public function test_a_restore_waits_for_an_apply_and_then_sees_it_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $pid = $this->startChild(function (callable $pause) use ($change): string {
            $this->pauseAfterContractRead($pause);

            return $this->billing()->afterFinal($change, null);
        });
        [$restore, $waited] = $this->timed(fn () => $this->billing()->restore($agreement, $this->admin));
        $apply = $this->childResult($pid);

        $this->assertSame(['apply' => 'applied', 'restore' => 'refused:restore_later_apply_stands'], ['apply' => $apply, 'restore' => $restore]);
        $this->assertGreaterThan(1.0, $waited, 'The restore must have waited for the apply');
        $this->assertSame('48.00', $this->profileLine(0)['unit_price']);
        $this->assertSame(0, ContractActivity::where('action', BillingApplyOnSign::RESTORED)->count());
    }

    /**
     * Someone changes a line's rate and commits while an apply is starting. The
     * apply must wait for the row, read the new rate and refuse. Without the row
     * lock it would check the old rate and then overwrite the new one.
     */
    public function test_an_apply_waits_for_a_rate_edit_and_then_refuses_native_mariadb(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $pid = $this->startChild(function (callable $pause): string {
            DB::transaction(function () use ($pause): void {
                DB::table('recurring_invoice_profile_lines')->where('id', $this->rows[0])->lockForUpdate()->first();
                $pause();
                $this->editProfile(0, ['unit_price' => '46.00']);
            });

            return 'committed';
        });
        [$apply, $waited] = $this->timed(fn () => $this->billing()->afterFinal($change, null));
        $edit = $this->childResult($pid);

        $this->assertSame(['edit' => 'committed', 'apply' => 'refused:change_order_profile_drifted'], ['edit' => $edit, 'apply' => $apply]);
        $this->assertGreaterThan(1.0, $waited, 'The apply must have waited for the row');
        $this->assertSame('46.00', $this->profileLine(0)['unit_price'], 'The edit stands');
        $this->assertSame(1, ContractActivity::where('action', BillingApplyOnSign::APPLIED)->count(), 'Only the agreement has applied');
    }

    /**
     * Two people generate a change order at the same moment. One draft is made
     * and the other caller gets the staff refusal, never a database error. This
     * does not hold the contract lock in generateChangeOrder(): without it the
     * lock on the contract's documents still makes the second caller wait. The
     * generate-against-apply test below holds it.
     */
    public function test_two_generates_at_once_make_one_draft_and_one_staff_refusal_native_mariadb(): void
    {
        $agreement = $this->agreement();
        $this->nextLines([0 => ['unit_price' => '48.00']]);
        $generate = fn (): string => 'draft v'.app(SigningService::class)->generateChangeOrder($this->contract, $this->recipient())->version;
        $pid = $this->startChild(function (callable $pause) use ($generate): string {
            $this->pauseAfterContractRead($pause);

            return $generate();
        });
        [$second] = $this->timed($generate);
        $results = [$this->childResult($pid), $second];
        sort($results);

        $this->assertSame(['draft v1', 'threw: change_order_open'], $results);
        $made = SignableDocument::where('kind', 'change_order')->sole();
        $this->assertSame([$agreement->id, 'draft'], [$made->parent_document_id, $made->status]);
    }

    /**
     * Someone generates the next change order while the last one is being applied.
     * The generate must wait at the contract, holding nothing the apply needs, and
     * then make its draft. This is the test for the contract lock in
     * generateChangeOrder(): without it the generate locks the documents first, the
     * two wait for each other and the database ends one of them as a deadlock.
     */
    public function test_a_generate_waits_for_an_apply_and_then_makes_its_draft_native_mariadb(): void
    {
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
        $this->nextLines([0 => ['unit_price' => '51.00']]);
        $pid = $this->startChild(function (callable $pause) use ($change): string {
            $this->pauseAfterContractRead($pause);

            return $this->billing()->afterFinal($change, null);
        });
        [$generate, $waited] = $this->timed(fn (): string => 'draft v'.app(SigningService::class)->generateChangeOrder($this->contract, $this->recipient())->version);
        $apply = $this->childResult($pid);

        $this->assertSame(['apply' => 'applied', 'generate' => 'draft v2'], ['apply' => $apply, 'generate' => $generate]);
        $this->assertGreaterThan(1.0, $waited, 'The generate must have waited for the apply');
        $this->assertSame('48.00', $this->profileLine(0)['unit_price']);
        $made = SignableDocument::where('kind', 'change_order')->where('version', 2)->sole();
        $this->assertSame([$change->id, 'draft'], [$made->parent_document_id, $made->status]);
    }

    /**
     * Staff save a product, giving it its first volume card, while an apply is
     * starting. The save writes the product's row and then its card, the order
     * the product form uses. The apply must wait for the whole save, see the card and
     * refuse: the client signed the line with no card. Without the lock on the
     * product the apply does not wait for a card that is about to be written;
     * without the lock on the card it waits, but reads the cards as they were
     * when it started. Either way it would apply.
     */
    public function test_an_apply_waits_for_a_product_save_and_then_sees_its_new_card_native_mariadb(): void
    {
        $sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $storage = ['sku_id' => $sku->id, 'quantity_type' => 'per_backup_storage_gb'];
        $this->contract->lines()->where('sort_order', 0)->update($storage);
        $this->editProfile(0, $storage);
        $this->agreement();
        $change = $this->finalChangeOrder([0 => ['unit_price' => '2.00']]);
        $pid = $this->startChild(function (callable $pause) use ($sku): string {
            DB::transaction(function () use ($sku, $pause): void {
                $sku->update(['name' => 'Example storage, renamed']);
                $pause();
                $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.60']);
            });

            return 'committed';
        });
        [$apply, $waited] = $this->timed(fn () => $this->billing()->afterFinal($change, null));
        $save = $this->childResult($pid);

        $this->assertSame(['save' => 'committed', 'apply' => 'refused:change_unappliable_volume_tiers'], ['save' => $save, 'apply' => $apply]);
        $this->assertGreaterThan(1.0, $waited, 'The apply must have waited for the save');
        $this->assertSame('45.00', $this->profileLine(0)['unit_price']);
    }
}
