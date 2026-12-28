<?php

namespace Tests\Feature\Signing;

use App\Models\SignableDocument;
use App\Models\Sku;
use App\Services\Signing\BillingApplyOnSign;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The order in which billing for a signed document first locks each table: the
 * contract, its documents, the profile, the profile's lines. A path with another
 * order could wait for one that waits for it. The records of billing come
 * between the contract and the profile, and a product's volume card comes before
 * the profile. An apply locks the documents before the records and a restore the
 * other way round; both lock the contract first, so for one contract they
 * take turns. That needs a lock on the contract that is not shared, and one
 * transaction around all of them, so both are checked too. Only reads that ask for a lock are seen here, not the locks a write
 * takes, and every table such a read names counts. Synthetic data only.
 */
class BillingLockOrderTest extends TestCase
{
    use BuildsChangeOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContract();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> the tables $act reads under a lock, each at its first such read */
    private function lockedTables(callable $act, string $result): array
    {
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        if ($original instanceof SQLiteGrammar) {
            // SQLite has no such lock and leaves it out; write it as an SQL comment, so the query still shows it.
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value)
                {
                    return is_string($value) ? "/* {$value} */" : ($value ? '/* for update */' : '/* lock in share mode */');
                }
            });
        }
        $base = $connection->transactionLevel();
        $tables = $outside = $sharedContract = $transactions = [];
        $begun = 0;
        $listening = true;
        Event::listen(function (TransactionBeginning $event) use (&$begun, $base): void {
            $begun += $event->connection->transactionLevel() === $base + 1 ? 1 : 0;
        });
        DB::listen(function ($query) use (&$tables, &$outside, &$sharedContract, &$transactions, &$begun, &$listening, $base): void {
            if ($listening && preg_match('/^\s*select\b.*(for update|for share|lock in share mode)/is', $query->sql)) {
                preg_match_all('/\b(?:from|join)\s+[`"]?(\w+)/i', $query->sql, $found);
                array_push($tables, ...$found[1]);
                $transactions[] = $begun;
                if (in_array('contracts', $found[1], true) && stripos($query->sql, 'for update') === false) {
                    $sharedContract[] = $query->sql;
                }
                if ($query->connection->transactionLevel() <= $base) {
                    $outside[] = $query->sql;
                }
            }
        });
        try {
            $this->assertSame($result, $act());
        } finally {
            $listening = false;
            $connection->setQueryGrammar($original);
        }
        $this->assertSame([], $outside, 'A lock taken outside the transaction ends with its own query');
        $this->assertSame([], $sharedContract, 'Two paths can hold a shared lock at once');
        $this->assertCount(1, array_unique($transactions), 'A lock ends with its transaction, so all must be taken in one');

        return array_values(array_unique($tables));
    }

    public function test_applying_an_agreement(): void
    {
        $agreement = $this->agreementNotApplied();
        $this->assertSame(
            ['contracts', 'signable_documents', 'contract_activities', 'recurring_invoice_profiles', 'recurring_invoice_profile_lines'],
            $this->lockedTables(fn () => $this->billing()->afterFinal($agreement, null), 'applied'),
        );
    }

    /** A change order with a new rate on a line that names a product, so that its billing reads the product and its volume card too. */
    private function changeOrderOnProduct(): SignableDocument
    {
        $sku = Sku::create(['name' => 'Example storage', 'sku_code' => 'EX-GB', 'unit_price' => 1, 'is_taxable' => false, 'is_active' => true]);
        $sku->backupStorageTiers()->create(['up_to_gb' => null, 'unit_price' => '0.50']);
        $this->contract->lines()->where('sort_order', 0)->update(['sku_id' => $sku->id]);
        $this->editProfile(0, ['sku_id' => $sku->id]);
        $this->agreement();

        return $this->finalChangeOrder([0 => ['unit_price' => '48.00']]);
    }

    public function test_applying_a_change_order(): void
    {
        $change = $this->changeOrderOnProduct();
        $this->assertSame(
            ['contracts', 'signable_documents', 'contract_activities', 'skus', 'backup_storage_tiers', 'recurring_invoice_profiles', 'recurring_invoice_profile_lines'],
            $this->lockedTables(fn () => $this->billing()->afterFinal($change, null), 'applied'),
        );
    }

    public function test_running_a_change_order_again_by_hand(): void
    {
        $change = $this->changeOrderOnProduct();
        $order = ['contracts', 'signable_documents', 'contract_activities', 'skus', 'backup_storage_tiers', 'recurring_invoice_profiles', 'recurring_invoice_profile_lines'];
        $code = null;
        $print = function () use ($change, &$code): string {
            $run = $this->billing()->rerun($change, $this->admin);
            $code = $run['plan']['code'] ?? null;

            return $run['status'];
        };
        $this->assertSame($order, $this->lockedTables($print, 'printed'));
        $this->assertSame($order, $this->lockedTables(fn () => $this->billing()->rerun($change, $this->admin, $code)['status'], 'applied'));
    }

    public function test_restoring_billing(): void
    {
        $agreement = $this->agreement();
        $this->assertCount(1, $this->contract->activities()->where('action', BillingApplyOnSign::APPLIED)->get());
        $this->assertSame(
            ['contracts', 'contract_activities', 'signable_documents', 'recurring_invoice_profiles', 'recurring_invoice_profile_lines'],
            $this->lockedTables(fn () => $this->billing()->restore($agreement, $this->admin), 'restored'),
        );
    }
}
