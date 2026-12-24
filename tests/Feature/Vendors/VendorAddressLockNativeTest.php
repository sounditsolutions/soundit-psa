<?php

namespace Tests\Feature\Vendors;

use App\Models\Client;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\Vendors\VendorService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * VendorService's address lock on real MariaDB connections. SQLite has no row locks, so
 * there these tests are skipped.
 *
 * All but the two lock timeout tests race two real service calls. The first runs in a forked child on its own
 * connection and pauses for two seconds, by default after its address check and before its
 * write. The second starts during that pause. Without the lock, the second passes its own
 * check and saves. With it, the second waits, sees what the first committed and answers from that.
 *
 * In the lock timeout tests a second connection holds only the lock row, for longer than the
 * save may wait.
 *
 * Fixtures must be committed for the other connection to see them, so this class truncates
 * instead of wrapping a transaction, and only on mariadb.
 */
class VendorAddressLockNativeTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateNativeTables;
    }

    private const ADDRESS = 'support@vendor.example';

    private const HELD_BY_VENDOR = 'This address is the support email of another vendor';

    private const HELD_BY_CONTACT = 'This address belongs to a contact of another vendor';

    /** @var array<int, mixed> keeps the parent's connection open in the child */
    private static array $kept = [];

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

    public function test_two_first_saves_with_no_lock_row_native_mariadb(): void
    {
        $this->assertSame(0, $this->lockRows());

        $this->assertWaitsAndIsRefused('support_email', self::HELD_BY_VENDOR,
            fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            fn () => $this->service()->createVendor(['name' => 'Second Example', 'support_email' => self::ADDRESS]));

        $this->assertSame(1, Vendor::count());
        $this->assertSame(1, $this->lockRows());
    }

    public function test_a_contact_waits_for_a_vendor_native_mariadb(): void
    {
        $other = $this->vendorWithLockRow();

        $this->assertWaitsAndIsRefused('email', self::HELD_BY_VENDOR,
            fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            fn () => $this->service()->createContact($other, ['name' => 'Jordan Example', 'email' => self::ADDRESS]));

        $this->assertSame(0, VendorContact::count());
    }

    public function test_a_vendor_waits_for_a_contact_native_mariadb(): void
    {
        $other = $this->vendorWithLockRow();

        $this->assertWaitsAndIsRefused('support_email', self::HELD_BY_CONTACT,
            fn () => $this->service()->createContact($other, ['name' => 'Jordan Example', 'email' => self::ADDRESS]),
            fn () => $this->service()->createVendor(['name' => 'Second Example', 'support_email' => self::ADDRESS]));

        $this->assertSame(1, Vendor::count());
    }

    public function test_an_address_change_waits_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();

        $this->assertWaitsAndIsRefused('support_email', self::HELD_BY_VENDOR,
            fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            fn () => $this->service()->updateVendor($vendor, ['support_email' => self::ADDRESS]));

        $this->assertNull($vendor->fresh()->support_email);
    }

    public function test_a_reactivation_waits_native_mariadb(): void
    {
        $first = $this->vendorWithLockRow();
        // An overlap from before: the inactive vendor's address, which the first save takes by a plain write.
        $inactive = Vendor::create(['name' => 'Inactive Example', 'support_email' => self::ADDRESS, 'is_active' => false]);

        $this->assertWaitsAndIsRefused('support_email', self::HELD_BY_VENDOR,
            function () use ($first): void {
                Vendor::updating(fn (Vendor $vendor) => $vendor->support_email = self::ADDRESS);
                $this->service()->updateVendor($first, ['name' => 'First Example']);
            },
            fn () => $this->service()->updateVendor($inactive, ['is_active' => true]));

        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_a_contact_address_change_waits_native_mariadb(): void
    {
        $contact = VendorContact::create(['vendor_id' => $this->vendorWithLockRow()->id, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);

        $this->assertWaitsAndIsRefused('email', self::HELD_BY_VENDOR,
            fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            fn () => $this->service()->updateContact($contact, ['email' => self::ADDRESS]));

        $this->assertSame('jordan@vendor.example', $contact->fresh()->email);
    }

    public function test_a_contact_reactivation_waits_native_mariadb(): void
    {
        $first = $this->vendorWithLockRow();
        $other = Vendor::create(['name' => 'Second Example']);
        // An overlap from before, as in the vendor reactivation test.
        $inactive = VendorContact::create(['vendor_id' => $other->id, 'name' => 'Jordan Example', 'email' => self::ADDRESS, 'is_active' => false]);

        $this->assertWaitsAndIsRefused('email', self::HELD_BY_VENDOR,
            function () use ($first): void {
                Vendor::updating(fn (Vendor $vendor) => $vendor->support_email = self::ADDRESS);
                $this->service()->updateVendor($first, ['name' => 'First Example']);
            },
            fn () => $this->service()->updateContact($inactive, ['is_active' => true]));

        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_a_caller_that_read_before_waiting_sees_the_vendor_native_mariadb(): void
    {
        $other = $this->vendorWithLockRow();

        $this->assertWaitsAndIsRefused('email', self::HELD_BY_VENDOR,
            fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            fn () => $this->afterARead(fn () => $this->service()->createContact($other, ['name' => 'Jordan Example', 'email' => self::ADDRESS])));

        $this->assertSame(0, VendorContact::count());
    }

    public function test_a_caller_that_read_before_waiting_sees_the_contact_native_mariadb(): void
    {
        $other = $this->vendorWithLockRow();

        $this->assertWaitsAndIsRefused('support_email', self::HELD_BY_CONTACT,
            fn () => $this->service()->createContact($other, ['name' => 'Jordan Example', 'email' => self::ADDRESS]),
            fn () => $this->afterARead(fn () => $this->service()->createVendor(['name' => 'Second Example', 'support_email' => self::ADDRESS])));

        $this->assertSame(1, Vendor::count());
    }

    public function test_reactivating_a_vendor_sees_a_contact_changed_while_it_waited_native_mariadb(): void
    {
        $inactive = Vendor::create(['name' => 'Inactive Example', 'is_active' => false]);
        $contact = VendorContact::create(['vendor_id' => $inactive->id, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $this->service()->createVendor(['name' => 'Second Example', 'support_email' => self::ADDRESS]);

        $this->assertWaitsAndIsRefused('is_active', "Contact {$contact->id} blocks reactivation. ".self::HELD_BY_VENDOR,
            function () use ($contact): void {
                // A plain write inside the first save gives the contact an address its own check would refuse.
                VendorContact::updating(fn (VendorContact $changed) => $changed->email = self::ADDRESS);
                $this->service()->updateContact($contact, ['name' => 'Riley Example']);
            },
            fn () => $this->afterARead(fn () => $this->service()->updateVendor($inactive, ['is_active' => true])));

        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_the_record_is_read_again_after_waiting_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();

        [$errors, $waited] = $this->race(
            fn () => $this->service()->updateVendor($vendor, ['is_active' => false]),
            fn () => $this->afterARead(fn () => $this->service()->updateVendor($vendor, ['is_active' => true])),
        );

        $this->assertSame([], $errors);
        $this->assertGreaterThan(1.0, $waited);
        $this->assertTrue($vendor->fresh()->is_active, 'the second save asked for active, and must see that the first one deactivated');
    }

    public function test_the_lock_is_held_until_the_outer_commit_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();

        [$errors, $waited] = $this->race(
            fn (Closure $pause) => DB::transaction(function () use ($pause): void {
                // No address, so the first save does not read the other vendors and locks no row of $vendor.
                $this->service()->createVendor(['name' => 'First Example']);
                $pause();
            }),
            // Shares no vendor row with the first save, so only the lock row can make it wait.
            fn () => $this->service()->updateVendor($vendor, ['name' => 'Renamed Example']),
            pauseBeforeWrite: false,
        );

        $this->assertSame([], $errors);
        $this->assertGreaterThan(1.0, $waited, 'the save must wait for the outer transaction, not only for the service call');
    }

    public function test_a_save_waits_for_a_ticket_link_and_a_link_for_a_save_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();
        [$one, $two] = Ticket::factory()->count(2)->create(['client_id' => Client::factory()->create()->id])->all();
        $save = fn () => $this->service()->updateVendor($vendor, ['support_email' => self::ADDRESS]);

        [$errors, $waited] = $this->race(
            fn (Closure $pause) => DB::transaction(function () use ($pause, $one, $vendor): void {
                $this->service()->linkTicket($one, $vendor);
                $pause();
            }),
            $save,
            pauseBeforeWrite: false,
        );
        $this->assertSame([], $errors);
        $this->assertGreaterThan(1.0, $waited, 'the save must have waited for the link');

        [$errors, $waited] = $this->race(
            fn () => $this->service()->updateVendor($vendor, ['name' => 'Renamed Example']),
            fn () => $this->service()->linkTicket($two, $vendor),
        );
        $this->assertSame([], $errors);
        $this->assertGreaterThan(1.0, $waited, 'the link must have waited for the save');
        $this->assertSame(2, DB::table('ticket_vendor')->count());
        $this->assertSame(self::ADDRESS, $vendor->fresh()->support_email);
    }

    public function test_a_vendor_save_stops_when_the_lock_times_out_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();
        $inactive = Vendor::create(['name' => 'Inactive Example', 'is_active' => false]);

        $this->assertStopsWhenTheLockTimesOut([
            'create' => fn () => $this->service()->createVendor(['name' => 'First Example', 'support_email' => self::ADDRESS]),
            'change' => fn () => $this->service()->updateVendor($vendor, ['support_email' => 'other@vendor.example']),
            'reactivate' => fn () => $this->service()->updateVendor($inactive, ['is_active' => true]),
        ]);
    }

    public function test_a_contact_save_stops_when_the_lock_times_out_native_mariadb(): void
    {
        $vendor = $this->vendorWithLockRow();
        $contact = VendorContact::create(['vendor_id' => $vendor->id, 'name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
        $inactive = VendorContact::create(['vendor_id' => $vendor->id, 'name' => 'Riley Example', 'email' => 'riley@vendor.example', 'is_active' => false]);

        $this->assertStopsWhenTheLockTimesOut([
            'create' => fn () => $this->service()->createContact($vendor, ['name' => 'Alex Example', 'email' => self::ADDRESS]),
            'change' => fn () => $this->service()->updateContact($contact, ['email' => 'other@vendor.example']),
            'reactivate' => fn () => $this->service()->updateContact($inactive, ['is_active' => true]),
        ]);
    }

    /** @param array<string, Closure> $saves */
    private function assertStopsWhenTheLockTimesOut(array $saves): void
    {
        $stored = fn (): array => [DB::table('vendors')->orderBy('id')->get()->all(), DB::table('vendor_contacts')->orderBy('id')->get()->all()];
        $before = $stored();
        config(['database.connections.lock_holder' => config('database.connections.'.DB::getDefaultConnection())]);
        $holder = DB::connection('lock_holder');
        $holder->beginTransaction();
        $results = [];
        try {
            $holder->table('settings')->where('key', 'vendor_address_lock')->lockForUpdate()->sole();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach ($saves as $name => $save) {
                try {
                    $save();
                    $results[$name] = 'saved without the lock';
                } catch (QueryException $e) {
                    $results[$name] = [$e->errorInfo[1], str_starts_with($e->getSql(), 'insert into `settings`')];
                }
            }
        } finally {
            $holder->rollBack();
            DB::purge('lock_holder');
        }

        // 1205 is MariaDB's lock wait timeout.
        $this->assertSame(array_fill_keys(array_keys($saves), [1205, true]), $results);
        $this->assertEquals($before, $stored(), 'a stopped save must store nothing');

        // Only the lock row was in the way: once it is free, the same saves go through.
        foreach ($saves as $save) {
            $this->assertTrue($save()->fresh()->is_active);
        }
        $this->assertNotEquals($before, $stored());
    }

    private function service(): VendorService
    {
        return app(VendorService::class);
    }

    private function lockRows(): int
    {
        return DB::table('settings')->where('key', 'vendor_address_lock')->count();
    }

    /** A saved vendor with no address. The save has also created the lock row. */
    private function vendorWithLockRow(): Vendor
    {
        $vendor = $this->service()->createVendor(['name' => 'Example Backup Co.']);
        $this->assertSame(1, $this->lockRows());

        return $vendor;
    }

    /** Runs $save in an outer transaction that has already read, so its snapshot is older than the wait. */
    private function afterARead(Closure $save): mixed
    {
        return DB::transaction(function () use ($save) {
            Vendor::count();

            return $save();
        });
    }

    private function assertWaitsAndIsRefused(string $field, string $refusal, Closure $first, Closure $second): void
    {
        [$errors, $waited] = $this->race($first, $second);

        $this->assertStringContainsString($refusal, $errors[$field][0] ?? 'not refused');
        $this->assertGreaterThan(1.0, $waited, 'the second save must have waited for the first');
    }

    /** @return array{0: array<string, array<int, string>>, 1: float} the second call's refusals, and how long it took */
    private function race(Closure $first, Closure $second, bool $pauseBeforeWrite = true): array
    {
        $this->assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl and posix are needed for a second process');
        [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            fclose($parentEnd);
            $this->runFirst($childEnd, $first, $pauseBeforeWrite);
        }
        fclose($childEnd);
        stream_set_timeout($parentEnd, 15);
        $this->assertSame("paused\n", fgets($parentEnd), 'the first call must be paused before the second starts');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
        $errors = [];
        $started = microtime(true);
        try {
            $second();
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        $waited = microtime(true) - $started;
        $this->assertSame("committed\n", fgets($parentEnd), 'the first call must have committed');
        fclose($parentEnd);
        pcntl_waitpid($pid, $status);

        return [$errors, $waited];
    }

    /**
     * The forked child: a connection of its own, the first call with its pause, a report,
     * and SIGKILL, so no shutdown code touches what it shares with the parent.
     *
     * @param  resource  $socket
     */
    private function runFirst($socket, Closure $first, bool $pauseBeforeWrite): never
    {
        try {
            self::$kept[] = DB::connection()->getRawPdo();
            DB::purge();
            $pause = function () use ($socket): void {
                fwrite($socket, "paused\n");
                usleep(2_000_000);
            };
            if ($pauseBeforeWrite) {
                Vendor::saving($pause);
                VendorContact::saving($pause);
            }
            $first($pause);
            fwrite($socket, "committed\n");
        } catch (\Throwable $e) {
            fwrite($socket, 'child error: '.str_replace("\n", ' ', $e->getMessage())."\n");
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }
}
