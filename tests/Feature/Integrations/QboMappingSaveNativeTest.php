<?php

namespace Tests\Feature\Integrations;

use App\Models\Client;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The QuickBooks mapping page on a real MariaDB connection, with no transaction
 * around the test. The links are read on a second connection, which sees only
 * what was committed.
 */
class QboMappingSaveNativeTest extends TestCase
{
    private const NOT_KNOWN = 'It is not known whether the links were saved. Reload this page and check them.';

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

    /** @return list<Client> three clients with a QuickBooks link */
    private function linkedClients(): array
    {
        if (DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Reads committed rows on a second connection; runs only on a mariadb connection.');
        }
        Http::preventStrayRequests();
        config(['database.connections.reader' => config('database.connections.'.config('database.default'))]);
        $this->assertSame(0, DB::transactionLevel());

        return array_map(fn (string $number) => Client::factory()->create(
            ['name' => 'Example '.$number, 'qbo_customer_id' => $number, 'qbo_display_name' => 'Shown '.$number]), ['101', '102', '103']);
    }

    /** @param  array<int|string, int>  $clientByNumber */
    private function save(array $clientByNumber): TestResponse
    {
        return $this->actingAs(User::factory()->create())->post(route('settings.qbo-clients.update'), [
            'mappings' => array_map(fn (int $id) => ['client_id' => $id, 'display_name' => 'New name'], $clientByNumber),
        ]);
    }

    /** Ends the connection that saves, from the second connection. */
    private function loseTheConnection(): void
    {
        $id = (int) DB::connection()->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
        DB::connection('reader')->statement('KILL CONNECTION '.$id);
        $until = microtime(true) + 5;
        do {
            $open = DB::connection('reader')->table('information_schema.processlist')->where('id', $id)->exists();
        } while ($open && microtime(true) < $until && usleep(10000) === null);
        $this->assertFalse($open);
    }

    private function assertLinksAreCommittedAsBefore(): void
    {
        $this->assertCommittedLinks(['101' => 'Shown 101', '102' => 'Shown 102', '103' => 'Shown 103']);
    }

    /** @param  array<int|string, string>  $shownByNumber  in order of client id */
    private function assertCommittedLinks(array $shownByNumber): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(
            $shownByNumber,
            DB::connection('reader')->table('clients')->whereNull('deleted_at')->whereNotNull('qbo_customer_id')
                ->orderBy('id')->pluck('qbo_display_name', 'qbo_customer_id')->all(),
        );
        DB::purge('reader');
    }

    public function test_a_number_of_a_removed_client_leaves_the_links_native_mariadb(): void
    {
        [$one, $two, $three] = $this->linkedClients();
        Client::factory()->create(['name' => 'Example Removed', 'qbo_customer_id' => '7'])->delete();
        $new = Client::factory()->create();

        $response = $this->save(['7' => $new->id, '101' => $one->id, '102' => $two->id, '103' => $three->id]);

        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', 'This number is still held by a removed client (Example Removed). It was not saved.');
    }

    public function test_a_write_the_database_refuses_undoes_the_emptying_native_mariadb(): void
    {
        [$one, $two, $three] = $this->linkedClients();

        // The column holds 50 characters.
        $response = $this->save(['101' => $two->id, Str::repeat('9', 51) => $one->id, '103' => $three->id]);

        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))
            ->assertSessionHas('error', 'Nothing was saved. One of the links could not be written. Client: Example 101');
    }

    public function test_an_error_after_the_links_are_stored_does_not_say_nothing_was_saved_native_mariadb(): void
    {
        [$one, $two] = $this->linkedClients();
        // The links are stored here, and the commit that follows then fails.
        Event::listen(TransactionCommitting::class, fn (TransactionCommitting $event) => $event->connection->getPdo()->commit());

        $response = $this->save(['101' => $two->id, '102' => $one->id]);

        $this->assertCommittedLinks(['102' => 'New name', '101' => 'New name']);
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_a_connection_lost_at_the_commit_says_it_is_not_known_native_mariadb(): void
    {
        [$one, $two] = $this->linkedClients();
        Event::listen(TransactionCommitting::class, fn () => $this->loseTheConnection());

        $response = $this->save(['101' => $two->id, '102' => $one->id]);

        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_a_connection_lost_during_the_writes_says_it_is_not_known_native_mariadb(): void
    {
        [$one, $two] = $this->linkedClients();
        $lost = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$lost): void {
            if (! $lost && str_starts_with($sql, 'update `clients` set `qbo_customer_id` = ?') && str_contains($sql, 'where `id` = ?')) {
                $lost = true;
                $this->loseTheConnection();
            }
        });

        $response = $this->save(['101' => $two->id, '102' => $one->id]);

        $this->assertTrue($lost);
        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_a_connection_lost_at_the_commit_of_a_refusal_says_only_that_nothing_was_saved_native_mariadb(): void
    {
        [$one] = $this->linkedClients();
        Client::factory()->create(['name' => 'Example Removed', 'qbo_customer_id' => '7'])->delete();
        $lost = false;
        Event::listen(TransactionCommitting::class, function () use (&$lost): void {
            $lost = true;
            $this->loseTheConnection();
        });

        $response = $this->save(['7' => $one->id]);

        $this->assertTrue($lost);
        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', 'Nothing was saved.');
    }

    public function test_a_save_that_waits_too_long_for_a_lock_is_not_tried_again_native_mariadb(): void
    {
        [$one, $two] = $this->linkedClients();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $reader = DB::connection('reader');
        $emptied = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$emptied, $reader, $one): void {
            if (! str_starts_with($sql, 'update `clients` set `qbo_customer_id` = ?') || ! str_contains($sql, 'is not null')) {
                return;
            }
            // The first emptying waits for this lock. A second one would find it gone.
            if (++$emptied === 1) {
                $reader->beginTransaction();
                $reader->table('clients')->where('id', $one->id)->lockForUpdate()->first();
            } else {
                $reader->rollBack();
            }
        });

        $response = $this->save(['101' => $two->id, '102' => $one->id]);
        $reader->rollBack();

        $this->assertSame(1, $emptied);
        $this->assertLinksAreCommittedAsBefore();
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', 'Nothing was saved.');
    }
}
