<?php

namespace Tests\Feature\Vendors;

use App\Models\Client;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Services\Vendors\VendorService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The vendor and contact web saves while a second MariaDB connection holds a lock for longer than
 * a save may wait. SQLite has no row locks, so there these tests are skipped.
 *
 * vendors.support_email has no index, so the address check reads and locks the vendor rows one by
 * one: a row of any vendor held for update stops it, whatever that vendor's address is.
 *
 * Fixtures must be committed for the other connection to see them, so this class truncates
 * instead of wrapping a transaction, and only on mariadb.
 */
class VendorSaveLockTimeoutNativeTest extends TestCase
{
    use ChecksStoppedVendorSaves;
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const VENDOR_READ = 'select `id` from `vendors` where `support_email` = ?';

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
            $this->markTestSkipped('Native lock wait on a second connection; runs only on a mariadb connection.');
        }
    }

    public function test_a_vendor_save_answers_when_a_ticket_link_holds_another_vendor_native_mariadb(): void
    {
        $this->assertStoppedWhileAnotherVendorIsLinked(['vendor create', 'vendor change', 'vendor reactivate']);
    }

    public function test_a_contact_save_answers_when_a_ticket_link_holds_another_vendor_native_mariadb(): void
    {
        $this->assertStoppedWhileAnotherVendorIsLinked(['contact create', 'contact change', 'contact reactivate']);
    }

    public function test_every_save_answers_when_another_save_holds_the_lock_row_native_mariadb(): void
    {
        $saves = $this->vendorSaves();
        // Creates the lock row.
        app(VendorService::class)->createVendor(['name' => 'Other Example']);

        $this->assertStoppedThenSaved($saves, 'insert into `settings`',
            fn () => DB::table('settings')->where('key', 'vendor_address_lock')->lockForUpdate()->sole());
    }

    /** @param array<int, string> $names */
    private function assertStoppedWhileAnotherVendorIsLinked(array $names): void
    {
        $saves = array_intersect_key($this->vendorSaves(), array_flip($names));
        $this->assertCount(count($names), $saves);
        $other = Vendor::create(['name' => 'Other Example']);
        $ticket = Ticket::factory()->create(['client_id' => Client::factory()->create()->id]);

        $this->assertStoppedThenSaved($saves, self::VENDOR_READ,
            // Read again here, so both models use the second connection.
            fn () => app(VendorService::class)->linkTicket(Ticket::findOrFail($ticket->id), Vendor::findOrFail($other->id)));
    }

    /**
     * $hold runs in an open transaction on the second connection.
     *
     * @param  array<string, array{0: string, 1: string, 2: array<string, string>, 3: string, 4: array<int, string>|null}>  $saves
     */
    private function assertStoppedThenSaved(array $saves, string $stoppedAt, Closure $hold): void
    {
        config(['database.connections.lock_holder' => config('database.connections.'.DB::getDefaultConnection())]);
        $holder = DB::connection('lock_holder');
        $wait = DB::scalar('select @@session.innodb_lock_wait_timeout');
        $statements = [];
        DB::connection()->beforeExecuting(function (string $sql) use (&$statements): void {
            $statements[] = $sql;
        });
        $this->captureLogs();

        $holder->beginTransaction();
        try {
            DB::usingConnection('lock_holder', $hold);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach ($saves as $name => $save) {
                $statements = [];
                $this->assertAnsweredWithTheSentence($name, $save, 1205);
                // The last lock the save asked for is the one it did not get.
                $locks = preg_grep('/^insert into `settings`| for update$| lock in share mode$/', $statements);
                $this->assertStringStartsWith($stoppedAt, end($locks) ?: 'no lock', $name);
            }
        } finally {
            $holder->rollBack();
            DB::purge('lock_holder');
            DB::statement("SET SESSION innodb_lock_wait_timeout = {$wait}");
        }

        // Only the held row was in the way: once it is free, the same saves go through.
        foreach ($saves as $name => [$method, $url, $input]) {
            $before = $this->storedVendors();
            $this->$method($url, $input)->assertSessionHasNoErrors()->assertSessionMissing('error')->assertSessionHas('success');
            $this->assertNotEquals($before, $this->storedVendors(), $name);
        }
    }
}
