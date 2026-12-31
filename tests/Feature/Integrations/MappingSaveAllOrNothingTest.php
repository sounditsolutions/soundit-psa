<?php

namespace Tests\Feature\Integrations;

use App\Models\Client;
use App\Models\License;
use App\Models\LicenseType;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** The vendor mapping pages save every link or none. */
class MappingSaveAllOrNothingTest extends TestCase
{
    use RefreshDatabase;

    private const SENTENCE = 'Nothing was saved. One of the links could not be written.';

    private const NOT_KNOWN = 'It is not known whether the links were saved. Reload this page and check them.';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $line): void {
            $this->logged[] = $line;
        });
    }

    /** @return array<string, array{string, string, string, list<string>}> vendor, route prefix, column, numbers */
    public static function pages(): array
    {
        return [
            'qbo' => ['qbo', 'settings.qbo-clients', 'qbo_customer_id', ['101', '102', '103']],
            'ninja' => ['ninja', 'settings.ninja-orgs', 'ninja_org_id', ['201', '202', '203']],
            'tactical' => ['tactical', 'settings.tactical-sites', 'tactical_site_id', ['One|Main', 'Two|Main', 'Three|Main']],
        ];
    }

    /**
     * @param  list<string>  $numbers
     * @return list<Client>
     */
    private function linked(string $vendor, string $column, array $numbers): array
    {
        return array_map(function (string $number) use ($vendor, $column): Client {
            $client = Client::factory()->create(['name' => 'Example '.$number]);
            $client->forceFill([$column => $number] + ($vendor === 'qbo' ? ['qbo_display_name' => 'Shown '.$number] : []))->saveQuietly();

            return $client;
        }, $numbers);
    }

    /** @param  array<int|string, int|string>  $clientByNumber */
    private function save(string $vendor, string $route, array $clientByNumber): TestResponse
    {
        $mappings = $vendor !== 'qbo' ? $clientByNumber : array_map(
            fn ($clientId) => ['client_id' => $clientId, 'display_name' => 'New name'], $clientByNumber);

        return $this->actingAs(User::factory()->create())->post(route($route.'.update'), ['mappings' => $mappings]);
    }

    /** @return array<int, string|null> number by client id */
    private function links(string $column): array
    {
        return DB::table('clients')->orderBy('id')->pluck($column, 'id')->map(fn ($n) => $n === null ? null : (string) $n)->all();
    }

    private function license(Client $client, string $vendor = 'ninjaone'): License
    {
        $type = LicenseType::firstOrCreate(['vendor' => $vendor, 'name' => 'Example Backup'], ['is_active' => true]);

        return License::create(['license_type_id' => $type->id, 'client_id' => $client->id, 'quantity' => 4, 'status' => 'active']);
    }

    /** Throws instead of running the nth query that matches; a database error unless told otherwise. */
    private function failQuery(string $pattern, int $nth = 1, ?\Throwable $with = null): void
    {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($pattern, &$nth, $with): void {
            if (preg_match($pattern, str_replace('`', '"', $sql)) && --$nth === 0) {
                $previous = new \PDOException('synthetic failure');
                $previous->errorInfo = ['HY000', 1205, 'synthetic failure'];
                throw $with ?? new QueryException('testing', $sql, $bindings, $previous);
            }
        });
    }

    private function writeOf(string $column): string
    {
        return '/^update "clients" set "'.$column.'" = \?.* where "id" = \?/';
    }

    public function test_a_number_of_a_removed_client_does_not_empty_the_quickbooks_links(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101', '102', '103']);
        $removed = Client::factory()->create(['name' => 'Example Removed', 'qbo_customer_id' => '7']);
        $removed->delete();
        $new = Client::factory()->create();
        $links = $this->links('qbo_customer_id');
        $names = $this->links('qbo_display_name');

        $response = $this->save('qbo', 'settings.qbo-clients',
            ['7' => $new->id, '101' => $clients[0]->id, '102' => $clients[1]->id, '103' => $clients[2]->id]);

        $this->assertSame(3, Client::whereNotNull('qbo_customer_id')->count());
        $this->assertSame($links, $this->links('qbo_customer_id'));
        $this->assertSame($names, $this->links('qbo_display_name'));
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionMissing('success')
            ->assertSessionHas('error', 'This number is still held by a removed client (Example Removed). It was not saved.');
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_a_write_that_fails_halfway_leaves_every_link(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);
        $links = $this->links($column);
        $names = $this->links('qbo_display_name');

        // The first two swap their numbers and the third is unmapped. The second write fails.
        $this->failQuery($this->writeOf($column), 2);
        $response = $this->save($vendor, $route, [$numbers[0] => $clients[1]->id, $numbers[1] => $clients[0]->id, $numbers[2] => '']);

        $this->assertSame($links, $this->links($column));
        $this->assertSame($names, $this->links('qbo_display_name'));
        $response->assertRedirect(route($route.'.index'))->assertSessionMissing('success')
            ->assertSessionHas('error', self::SENTENCE.' Client: '.$clients[0]->name);

        $this->assertCount(1, $this->logged);
        $this->assertSame(['error', '[ClientLinks] Mapping page save ended with a database error'], [$this->logged[0]->level, $this->logged[0]->message]);
        $this->assertSame([
            'exception' => QueryException::class, 'sqlstate' => 'HY000', 'driver_code' => 1205, 'code' => 0,
            'vendor' => $vendor, 'client_id' => $clients[0]->id,
        ], $this->logged[0]->context);
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_no_client_is_named_when_the_emptying_fails(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);
        $links = $this->links($column);

        $this->failQuery('/^update "clients" set .* where "'.$column.'" is not null/');
        $response = $this->save($vendor, $route, [$numbers[0] => $clients[1]->id]);

        $response->assertRedirect(route($route.'.index'))->assertSessionHas('error', 'Nothing was saved.');
        $this->assertSame($links, $this->links($column));
        $this->assertCount(1, $this->logged);
        $this->assertNull($this->logged[0]->context['client_id']);
    }

    public function test_a_failed_license_write_leaves_the_ninja_links(): void
    {
        $clients = $this->linked('ninja', 'ninja_org_id', ['201', '202']);
        $license = $this->license($clients[1]);
        $links = $this->links('ninja_org_id');

        $this->failQuery('/^update "licenses"/');
        $response = $this->save('ninja', 'settings.ninja-orgs', ['201' => $clients[0]->id, '202' => '']);

        $this->assertSame($links, $this->links('ninja_org_id'));
        $this->assertSame([4, 'active'], [$license->fresh()->quantity, $license->fresh()->status]);
        $response->assertRedirect(route('settings.ninja-orgs.index'))->assertSessionHas('error', 'Nothing was saved.');
    }

    /** The page reads the linked clients before the emptying and again after the writes. */
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_a_failed_read_on_the_ninja_page_does_not_say_that_a_link_could_not_be_written(int $nth): void
    {
        $clients = $this->linked('ninja', 'ninja_org_id', ['201', '202']);
        $links = $this->links('ninja_org_id');

        $this->failQuery('/^select "id" from "clients" where "ninja_org_id" is not null/', $nth);
        $response = $this->save('ninja', 'settings.ninja-orgs', ['201' => $clients[1]->id, '202' => $clients[0]->id]);

        $response->assertRedirect(route('settings.ninja-orgs.index'))->assertSessionHas('error', 'Nothing was saved.');
        $this->assertSame($links, $this->links('ninja_org_id'));
        $this->assertCount(1, $this->logged);
    }

    public function test_the_sentence_is_given_when_the_client_name_cannot_be_read(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);

        $this->failQuery($this->writeOf('qbo_customer_id'));
        $this->failQuery('/^select "name" from "clients" where "clients"."id" = /');
        $response = $this->save('qbo', 'settings.qbo-clients', ['101' => $clients[0]->id]);

        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::SENTENCE);
        $this->assertCount(1, $this->logged);
        $this->assertSame($clients[0]->id, $this->logged[0]->context['client_id']);
    }

    public function test_an_error_that_is_not_from_the_database_is_not_hidden_while_the_name_is_read(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);

        $this->failQuery($this->writeOf('qbo_customer_id'));
        $this->failQuery('/^select "name" from "clients" where "clients"."id" = /', 1, new \LogicException('synthetic programming error'));

        $this->save('qbo', 'settings.qbo-clients', ['101' => $clients[0]->id])->assertStatus(500)->assertSessionMissing('error');
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_an_error_after_the_commit_does_not_say_that_nothing_was_saved(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);
        Event::listen(TransactionCommitted::class, fn () => throw new \PDOException('synthetic lost answer'));

        $response = $this->save($vendor, $route, [$numbers[0] => $clients[1]->id, $numbers[1] => $clients[0]->id]);

        $this->assertSame([$numbers[1], $numbers[0], null], array_values($this->links($column)));
        $response->assertRedirect(route($route.'.index'))->assertSessionMissing('success')->assertSessionHas('error', self::NOT_KNOWN);
        // The error has no database code, and its text is not logged in place of one.
        $this->assertCount(1, $this->logged);
        $this->assertSame(['error', '[ClientLinks] Mapping page save ended with a database error'], [$this->logged[0]->level, $this->logged[0]->message]);
        $this->assertSame([
            'exception' => \PDOException::class, 'sqlstate' => null, 'driver_code' => null, 'code' => 0, 'vendor' => $vendor, 'client_id' => null,
        ], $this->logged[0]->context);
    }

    public function test_an_error_after_the_undo_does_not_say_that_nothing_was_saved(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $this->failQuery($this->writeOf('qbo_customer_id'));
        Event::listen(TransactionRolledBack::class, fn () => throw new \PDOException('synthetic error after the undo'));

        $response = $this->save('qbo', 'settings.qbo-clients', ['101' => $clients[0]->id]);

        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
        $this->assertCount(1, $this->logged);
        $this->assertSame($clients[0]->id, $this->logged[0]->context['client_id']);
    }

    public function test_a_later_error_of_the_same_kind_does_not_say_that_nothing_was_saved(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $this->failQuery($this->writeOf('qbo_customer_id'), 1, new \PDOException('synthetic failure'));
        Event::listen(TransactionRolledBack::class, fn () => throw new \PDOException('synthetic failure'));

        $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id])
            ->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_a_database_error_after_the_undo_takes_the_place_of_another_error(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $this->failQuery($this->writeOf('qbo_customer_id'), 1, new \LogicException('synthetic programming error'));
        Event::listen(TransactionRolledBack::class, fn () => throw new \PDOException('synthetic error after the undo'));

        $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id])
            ->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_the_sentence_is_given_when_reading_the_name_ends_with_a_plain_database_error(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $this->failQuery($this->writeOf('qbo_customer_id'));
        $this->failQuery('/^select "name" from "clients" where "clients"."id" = /', 1, new \PDOException('synthetic failed read'));

        $this->save('qbo', 'settings.qbo-clients', ['101' => $clients[0]->id])
            ->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::SENTENCE);
    }

    public function test_nothing_was_saved_when_the_transaction_cannot_start(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $links = $this->links('qbo_customer_id');
        DB::connection()->beforeStartingTransaction(fn () => throw new \PDOException('synthetic failed start', 2002));

        $response = $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', 'Nothing was saved.');
        $this->assertSame($links, $this->links('qbo_customer_id'));
        $this->assertCount(1, $this->logged);
        $this->assertSame(['error', '[ClientLinks] Mapping page save ended with a database error'], [$this->logged[0]->level, $this->logged[0]->message]);
        $this->assertSame([
            'exception' => \PDOException::class, 'sqlstate' => null, 'driver_code' => null, 'code' => 2002, 'vendor' => 'qbo', 'client_id' => null,
        ], $this->logged[0]->context);
    }

    public function test_a_failed_query_after_the_commit_does_not_say_that_nothing_was_saved(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        Event::listen(TransactionCommitted::class, fn () => throw new QueryException('testing', 'select 1', [], new \PDOException('synthetic failure')));

        $response = $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $this->assertSame('102', $this->links('qbo_customer_id')[$clients[0]->id]);
        $response->assertRedirect(route('settings.qbo-clients.index'))->assertSessionHas('error', self::NOT_KNOWN);
    }

    public function test_nothing_was_saved_when_a_write_ends_with_a_plain_database_error(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $links = $this->links('qbo_customer_id');
        $this->failQuery($this->writeOf('qbo_customer_id'), 1, new \PDOException('synthetic failure'));

        $response = $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $response->assertRedirect(route('settings.qbo-clients.index'))
            ->assertSessionHas('error', self::SENTENCE.' Client: '.$clients[0]->name);
        $this->assertSame($links, $this->links('qbo_customer_id'));
    }

    public function test_no_client_is_named_for_a_client_id_that_is_not_a_number(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);

        $this->failQuery($this->writeOf('qbo_customer_id'));
        $response = $this->save('qbo', 'settings.qbo-clients', ['101' => $clients[0]->id.'x']);

        $response->assertSessionHas('error', self::SENTENCE);
        $this->assertNull($this->logged[0]->context['client_id']);
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_an_error_that_is_not_from_the_database_is_not_hidden(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);
        $links = $this->links($column);

        $this->failQuery($this->writeOf($column), 2, new \LogicException('synthetic programming error'));
        $response = $this->save($vendor, $route, [$numbers[0] => $clients[1]->id, $numbers[1] => $clients[0]->id]);

        $response->assertStatus(500)->assertSessionMissing('error');
        $this->assertSame($links, $this->links($column));
        $this->assertCount(1, $this->logged);
        $this->assertSame('synthetic programming error', $this->logged[0]->message);
    }

    public function test_an_error_after_the_commit_that_is_not_from_the_database_is_not_hidden(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        Event::listen(TransactionCommitted::class, fn () => throw new \LogicException('synthetic programming error'));

        $response = $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $this->assertSame('102', $this->links('qbo_customer_id')[$clients[0]->id]);
        $response->assertStatus(500)->assertSessionMissing('error');
    }

    public function test_a_runtime_error_during_the_writes_is_not_taken_for_a_database_error(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $links = $this->links('qbo_customer_id');
        $this->failQuery($this->writeOf('qbo_customer_id'), 1, new \RuntimeException('synthetic runtime error'));

        $response = $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $response->assertStatus(500)->assertSessionMissing('error');
        $this->assertSame($links, $this->links('qbo_customer_id'));
    }

    public function test_a_code_that_is_not_a_number_is_logged_as_it_is(): void
    {
        $clients = $this->linked('qbo', 'qbo_customer_id', ['101']);
        $error = new class('synthetic failure') extends \PDOException
        {
            protected $code = 'HY000';
        };
        $error->errorInfo = ['HY000', 1205, 'synthetic failure'];
        $this->failQuery($this->writeOf('qbo_customer_id'), 1, new QueryException('testing', 'update', [], $error));

        $this->save('qbo', 'settings.qbo-clients', ['102' => $clients[0]->id]);

        $this->assertCount(1, $this->logged);
        $this->assertSame([
            'exception' => QueryException::class, 'sqlstate' => 'HY000', 'driver_code' => 1205, 'code' => 'HY000', 'vendor' => 'qbo', 'client_id' => $clients[0]->id,
        ], $this->logged[0]->context);
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_a_save_that_works_moves_keeps_and_unmaps(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);
        $new = Client::factory()->create();
        $kept = $this->license($clients[0]);
        $dropped = $this->license($clients[2]);
        $otherVendor = $this->license($clients[2], 'mesh');

        $response = $this->save($vendor, $route, [$numbers[0] => $clients[0]->id, $numbers[1] => $new->id, $numbers[2] => '']);

        $said = ['qbo' => 'Saved 2 QBO customer mapping(s).', 'ninja' => 'Saved 2 organization mapping(s).', 'tactical' => 'Saved 2 site mapping(s).'];
        $response->assertRedirect(route($route.'.index'))->assertSessionHas('success', $said[$vendor])->assertSessionMissing('error');
        $ids = [$clients[0]->id, $clients[1]->id, $clients[2]->id, $new->id];
        $this->assertSame(array_combine($ids, [$numbers[0], null, null, $numbers[1]]), $this->links($column));
        if ($vendor === 'qbo') {
            $this->assertSame(array_combine($ids, ['New name', null, null, 'New name']), $this->links('qbo_display_name'));
        }
        $this->assertSame([4, 'active'], [$kept->fresh()->quantity, $kept->fresh()->status]);
        $this->assertSame($vendor === 'ninja' ? [0, 'suspended'] : [4, 'active'], [$dropped->fresh()->quantity, $dropped->fresh()->status]);
        $this->assertSame([4, 'active'], [$otherVendor->fresh()->quantity, $otherVendor->fresh()->status]);
        $this->assertSame([], $this->logged);
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_a_removed_client_gets_no_link(string $vendor, string $route, string $column, array $numbers): void
    {
        $removed = Client::factory()->create();
        $removed->delete();

        $this->save($vendor, $route, [$numbers[0] => $removed->id])->assertRedirect(route($route.'.index'))
            ->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertSame([$removed->id => null], $this->links($column));
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_the_client_id_zero_is_no_client_and_is_not_counted(string $vendor, string $route, string $column, array $numbers): void
    {
        $clients = $this->linked($vendor, $column, $numbers);

        $response = $this->save($vendor, $route, [$numbers[0] => $clients[0]->id, $numbers[1] => '0', $numbers[2] => '0']);

        $said = ['qbo' => 'Saved 1 QBO customer mapping(s).', 'ninja' => 'Saved 1 organization mapping(s).', 'tactical' => 'Saved 1 site mapping(s).'];
        $response->assertRedirect(route($route.'.index'))->assertSessionHas('success', $said[$vendor])->assertSessionMissing('error');
        $this->assertSame([$numbers[0], null, null], array_values($this->links($column)));
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('pages')]
    public function test_a_removed_client_is_not_named_when_its_write_fails(string $vendor, string $route, string $column, array $numbers): void
    {
        $removed = Client::factory()->create(['name' => 'Example Removed']);
        $removed->delete();

        $this->failQuery($this->writeOf($column));
        $response = $this->save($vendor, $route, [$numbers[0] => $removed->id]);

        $response->assertRedirect(route($route.'.index'))->assertSessionMissing('success')->assertSessionHas('error', self::SENTENCE);
        $this->assertCount(1, $this->logged);
        $this->assertSame($removed->id, $this->logged[0]->context['client_id']);
    }

    public function test_the_ninja_number_is_stored_as_a_number(): void
    {
        $client = Client::factory()->create();

        $this->save('ninja', 'settings.ninja-orgs', ['201abc' => $client->id])->assertSessionHas('success');

        $this->assertSame([$client->id => '201'], $this->links('ninja_org_id'));
    }

    /** @return array<string, array{string, string, string|null, list<string>, string}> route prefix, column, license vendor, numbers, text of a save */
    public static function otherPages(): array
    {
        return [
            'mesh' => ['settings.mesh-customers', 'mesh_customer_id', 'mesh', ['mesh-1', 'mesh-2', 'mesh-3'], 'Saved 2 Mesh customer mapping(s).'],
            'cipp' => ['settings.cipp-tenants', 'cipp_tenant_domain', 'cipp_m365', ['one.example', 'two.example', 'three.example'], 'Saved 2 CIPP tenant mapping(s).'],
            'zorus' => ['settings.zorus-customers', 'zorus_customer_id', 'zorus', ['zorus-1', 'zorus-2', 'zorus-3'], 'Saved 2 Zorus customer mapping(s).'],
            'servosity' => ['settings.servosity-companies', 'servosity_company_id', 'servosity', ['301', '302', '303'], 'Saved 2 Servosity company mapping(s).'],
            'appriver' => ['settings.appriver-customers', 'appriver_customer_id', 'appriver', ['river-1', 'river-2', 'river-3'], 'Saved 2 AppRiver customer mapping(s).'],
            'printix' => ['settings.printix-tenants', 'printix_tenant_id', 'printix', ['printix-1', 'printix-2', 'printix-3'], 'Saved 2 Printix tenant mapping(s).'],
            'stripe' => ['settings.stripe-customers', 'stripe_customer_id', null, ['cus_1', 'cus_2', 'cus_3'], 'Saved 2 Stripe customer mapping(s).'],
        ];
    }

    /** @return array<string, array{string, string, string|null, list<string>, string}> */
    public static function otherPagesWithLicenses(): array
    {
        return array_filter(self::otherPages(), fn (array $page) => $page[2] !== null);
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('otherPagesWithLicenses')]
    public function test_a_failed_license_write_leaves_the_links_of_the_other_pages(string $route, string $column, string $licenseVendor, array $numbers): void
    {
        $clients = $this->linked('', $column, $numbers);
        $license = $this->license($clients[2], $licenseVendor);
        $links = $this->links($column);

        $this->failQuery('/^update "licenses"/');
        $response = $this->save('', $route, [$numbers[0] => $clients[1]->id, $numbers[1] => $clients[0]->id, $numbers[2] => '']);

        $this->assertSame($links, $this->links($column));
        $this->assertSame([4, 'active'], [$license->fresh()->quantity, $license->fresh()->status]);
        $response->assertRedirect(route($route.'.index'))->assertSessionMissing('success')->assertSessionHas('error', 'Nothing was saved.');
    }

    /** @param  list<string>  $numbers */
    #[DataProvider('otherPages')]
    public function test_a_save_of_the_other_pages_counts_the_links_and_suspends_only_its_own_licenses(string $route, string $column, ?string $licenseVendor, array $numbers, string $said): void
    {
        $clients = $this->linked('', $column, $numbers);
        $new = Client::factory()->create();
        $own = $licenseVendor === null ? [] : [$this->license($clients[0], $licenseVendor), $this->license($clients[2], $licenseVendor)];
        $otherVendor = $this->license($clients[2]);

        $response = $this->save('', $route, [$numbers[0] => $clients[0]->id, $numbers[1] => $new->id, $numbers[2] => '']);

        $response->assertRedirect(route($route.'.index'))->assertSessionMissing('error');
        $this->assertSame($said, session('success'));
        $this->assertSame([$numbers[0], null, null, $numbers[1]], array_values($this->links($column)));
        $this->assertSame($own === [] ? [] : [[4, 'active'], [0, 'suspended']],
            array_map(fn (License $license) => [$license->fresh()->quantity, $license->fresh()->status], $own));
        $this->assertSame([4, 'active'], [$otherVendor->fresh()->quantity, $otherVendor->fresh()->status]);
    }

    public function test_the_cipp_page_stores_the_chosen_group(): void
    {
        $clients = $this->linked('', 'cipp_tenant_domain', ['one.example', 'two.example']);

        $this->actingAs(User::factory()->create())->post(route('settings.cipp-tenants.update'), [
            'mappings' => ['one.example' => $clients[0]->id, 'two.example' => $clients[1]->id],
            'groups' => ['one.example' => 'group-1'],
        ])->assertSessionHas('success');

        $this->assertSame(['group-1', null], array_values($this->links('cipp_sync_group_id')));
    }

    public function test_the_cipp_page_takes_the_group_off_a_client_that_loses_its_link(): void
    {
        $clients = $this->linked('', 'cipp_tenant_domain', ['one.example', 'two.example']);
        DB::table('clients')->update(['cipp_sync_group_id' => 'group-1']);

        $this->actingAs(User::factory()->create())->post(route('settings.cipp-tenants.update'), [
            'mappings' => ['one.example' => $clients[0]->id, 'two.example' => ''],
            'groups' => ['one.example' => 'group-1', 'two.example' => 'group-1'],
        ])->assertSessionHas('success');

        $this->assertSame(['group-1', null], array_values($this->links('cipp_sync_group_id')));
    }

    public function test_the_servosity_number_is_stored_as_a_number(): void
    {
        $client = Client::factory()->create();

        $this->save('', 'settings.servosity-companies', ['301abc' => $client->id])->assertSessionHas('success');

        $this->assertSame([$client->id => '301'], $this->links('servosity_company_id'));
    }

    public function test_an_empty_save_unmaps_every_quickbooks_client(): void
    {
        $this->linked('qbo', 'qbo_customer_id', ['101', '102']);

        $this->save('qbo', 'settings.qbo-clients', ['101' => '', '102' => ''])->assertSessionHas('success', 'Saved 0 QBO customer mapping(s).');

        $this->assertSame(0, Client::whereNotNull('qbo_customer_id')->orWhereNotNull('qbo_display_name')->count());
    }
}
