<?php

namespace Tests\Feature\Integrations;

use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppRiver\AppRiverClient;
use App\Services\Printix\PrintixClient;
use App\Services\Qbo\QboClient;
use App\Services\Servosity\ServosityClient;
use App\Services\Zorus\ZorusClient;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A vendor number that a removed client still holds is refused with a sentence. */
class NumberOfRemovedClientTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Example <b>Gone</b> & Co';

    private const SENTENCE = 'This number is still held by a removed client ('.self::NAME.'). It was not saved.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @return array<string, array{string, string, string, string}> route prefix, column, held number, other number */
    public static function pages(): array
    {
        return [
            'mesh' => ['settings.mesh-customers', 'mesh_customer_id', 'mesh-7', 'mesh-1'],
            'cipp' => ['settings.cipp-tenants', 'cipp_tenant_domain', 'seven.example', 'one.example'],
            'zorus' => ['settings.zorus-customers', 'zorus_customer_id', 'zorus-7', 'zorus-1'],
            'servosity' => ['settings.servosity-companies', 'servosity_company_id', '7', '1'],
            'stripe' => ['settings.stripe-customers', 'stripe_customer_id', 'cus_7', 'cus_1'],
            'qbo' => ['settings.qbo-clients', 'qbo_customer_id', '7', '1'],
            'appriver' => ['settings.appriver-customers', 'appriver_customer_id', 'river-7', 'river-1'],
            'printix' => ['settings.printix-tenants', 'printix_tenant_id', 'printix-7', 'printix-1'],
        ];
    }

    /** @return array<string, array{string, string}> column, held number; the key is the vendor */
    public static function links(): array
    {
        return array_map(fn (array $page) => [$page[1], $page[2]],
            array_diff_key(self::pages(), ['appriver' => 0, 'printix' => 0]));
    }

    private function removedHolder(string $column, string $number): Client
    {
        $client = Client::factory()->create(['name' => self::NAME]);
        $client->forceFill([$column => $number])->saveQuietly();
        $client->delete();

        return $client;
    }

    private function linkedClient(string $column, string $number): Client
    {
        $client = Client::factory()->create();
        $client->forceFill([$column => $number])->saveQuietly();

        return $client;
    }

    /** @param  array<int|string, int|string>  $clientByNumber */
    private function save(string $route, array $clientByNumber): TestResponse
    {
        $mappings = $route !== 'settings.qbo-clients' ? $clientByNumber : array_map(
            fn ($clientId) => ['client_id' => $clientId, 'display_name' => 'New name'], $clientByNumber);

        return $this->actingAs(User::factory()->create())->post(route($route.'.update'), ['mappings' => $mappings]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return DB::table('clients')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    #[DataProvider('pages')]
    public function test_the_mapping_page_saves_nothing_and_says_who_holds_the_number(string $route, string $column, string $held, string $other): void
    {
        $this->removedHolder($column, $held);
        $linked = $this->linkedClient($column, $other);
        $new = Client::factory()->create();
        $before = $this->rows();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
            $logged[] = $entry->level;
        });

        // The first row would unmap a client, so a check made after the emptying shows.
        $this->save($route, [$other => '', $held => $new->id])
            ->assertRedirect(route($route.'.index'))->assertSessionHas('error', self::SENTENCE)->assertSessionMissing('success');
        $this->assertSame($before, $this->rows());

        $this->save($route, [$other => $linked->id, $held => $new->id])->assertSessionHas('error', self::SENTENCE);
        $this->assertSame($before, $this->rows());
        $this->assertSame([], $logged);
    }

    #[DataProvider('pages')]
    public function test_a_row_without_a_client_does_not_block_the_save(string $route, string $column, string $held, string $other): void
    {
        $removed = $this->removedHolder($column, $held);
        $new = Client::factory()->create();

        $this->save($route, [$held => '', $other => $new->id])->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertEquals($other, DB::table('clients')->where('id', $new->id)->value($column));
        $this->assertEquals($held, DB::table('clients')->where('id', $removed->id)->value($column));
    }

    /** The write skips a client id of "0", so the check must not count it either. */
    #[DataProvider('pages')]
    public function test_a_row_with_the_client_id_zero_does_not_block_the_save(string $route, string $column, string $held, string $other): void
    {
        $removed = $this->removedHolder($column, $held);
        $new = Client::factory()->create();

        $response = $this->save($route, [$held => '0', $other => $new->id]);

        $this->assertNull(session('error'));
        $response->assertSessionHas('success');
        $this->assertEquals($other, DB::table('clients')->where('id', $new->id)->value($column));
        $this->assertEquals($held, DB::table('clients')->where('id', $removed->id)->value($column));
    }

    /** The unique index refuses the second client when the check did not see the first. */
    #[DataProvider('pages')]
    public function test_a_number_taken_after_the_check_says_that_nothing_was_saved(string $route, string $column, string $held, string $other): void
    {
        $linked = $this->linkedClient($column, $other);
        $new = Client::factory()->create(['name' => 'Example New']);
        $late = Client::factory()->create(['name' => self::NAME, 'deleted_at' => now()]);
        DB::listen(function ($query) use ($column, $held, $late): void {
            if (preg_match('/^update .clients. set .'.$column.'. = \?.* where .'.$column.'. is not null/', $query->sql)) {
                DB::table('clients')->where('id', $late->id)->update([$column => $held]);
            }
        });

        $this->save($route, [$other => $linked->id, $held => $new->id])->assertRedirect(route($route.'.index'))
            ->assertSessionHas('error', 'Nothing was saved. One of the links could not be written. Client: Example New');

        $this->assertEquals($other, DB::table('clients')->where('id', $linked->id)->value($column));
        $this->assertNull(DB::table('clients')->where('id', $new->id)->value($column));
    }

    public function test_an_error_after_the_commit_of_a_refusal_says_that_nothing_was_saved(): void
    {
        $this->removedHolder('qbo_customer_id', '7');
        $new = Client::factory()->create();
        $before = $this->rows();
        Event::listen(TransactionCommitted::class, fn () => throw new \PDOException('synthetic lost answer'));

        $this->save('settings.qbo-clients', ['7' => $new->id])
            ->assertSessionHas('error', 'Nothing was saved.');

        $this->assertSame($before, $this->rows());
    }

    public function test_an_error_of_the_check_itself_says_only_that_nothing_was_saved(): void
    {
        $new = Client::factory()->create();
        $before = $this->rows();
        DB::listen(function ($query): void {
            if (preg_match('/^select .name. from .clients. .*qbo_customer_id. in \(/', $query->sql)) {
                throw new \PDOException('synthetic failed check');
            }
        });

        $this->save('settings.qbo-clients', ['7' => $new->id])->assertSessionHas('error', 'Nothing was saved.');

        $this->assertSame($before, $this->rows());
    }

    public function test_with_two_held_numbers_the_removed_client_with_the_lowest_id_is_named(): void
    {
        $this->removedHolder('qbo_customer_id', '9');
        Client::factory()->create(['name' => 'Example Later', 'qbo_customer_id' => '7'])->delete();
        $new = Client::factory()->count(2)->create();

        $this->save('settings.qbo-clients', ['7' => $new[0]->id, '9' => $new[1]->id])->assertSessionHas('error', self::SENTENCE);
    }

    #[DataProvider('pages')]
    public function test_the_numbers_are_checked_as_text_inside_the_transaction(string $route, string $column, string $held, string $other): void
    {
        $outside = DB::transactionLevel();
        $checks = [];
        DB::listen(function ($query) use ($column, &$checks): void {
            if (preg_match('/^select .name. from .clients. .*.'.$column.'. in \(/', $query->sql)) {
                $checks[] = [$query->bindings, DB::transactionLevel()];
            }
        });

        $this->save($route, [$held => Client::factory()->create()->id])->assertSessionHas('success');

        $this->assertSame([[[$held], $outside + 1]], $checks);
    }

    /**
     * MariaDB reads '7x' as 7 when a text column is compared with a number. SQLite does
     * not, so there this test also passes when the numbers are not sent as text.
     */
    public function test_a_removed_client_with_a_number_that_only_starts_the_same_does_not_block(): void
    {
        $this->removedHolder('qbo_customer_id', '7x');
        $new = Client::factory()->create();

        $this->save('settings.qbo-clients', ['7' => $new->id])->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertSame('7', $new->fresh()->qbo_customer_id);
    }

    public function test_the_page_shows_the_name_of_the_removed_client_escaped(): void
    {
        $qbo = \Mockery::mock(QboClient::class);
        $qbo->shouldReceive('isConnected')->andReturn(true);
        $qbo->shouldReceive('query')->andReturn(['QueryResponse' => ['Customer' => [['Id' => '7', 'DisplayName' => 'Example Seven']]]]);
        $this->app->instance(QboClient::class, $qbo);
        $this->removedHolder('qbo_customer_id', '7');

        $this->followingRedirects()->save('settings.qbo-clients', ['7' => Client::factory()->create()->id])
            ->assertOk()->assertSee(self::SENTENCE)->assertDontSee('<b>Gone</b>', false);
    }

    #[DataProvider('links')]
    public function test_the_client_page_link_is_refused(string $column, string $held): void
    {
        config(['app.debug' => false]);
        $vendor = $this->dataName();
        $this->removedHolder($column, $held);
        $new = Client::factory()->create();
        $before = $this->rows();

        $response = $this->actingAs(User::factory()->create())
            ->post(route('clients.integrations.link', [$new, $vendor]), ['entity_id' => $held, 'display_name' => 'New name']);

        $response->assertStatus(409)->assertSee(self::SENTENCE)->assertDontSee('<b>Gone</b>', false);
        $this->assertSame(self::SENTENCE, $response->exception->getMessage());
        $this->assertSame($before, $this->rows());
    }

    #[DataProvider('links')]
    public function test_the_client_page_link_of_a_free_number_is_saved(string $column, string $held): void
    {
        $new = Client::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('clients.integrations.link', [$new, $this->dataName()]), ['entity_id' => $held])
            ->assertRedirect(route('clients.show', $new));

        $this->assertEquals($held, DB::table('clients')->where('id', $new->id)->value($column));
    }

    /** @return array<string, array{string, string}> column, number; the key is the vendor */
    public static function linksWithoutTheRefusal(): array
    {
        return ['ninja' => ['ninja_org_id', '7'], 'level' => ['level_group_id', '7'], 'comet' => ['comet_group_id', '7']];
    }

    #[DataProvider('linksWithoutTheRefusal')]
    public function test_the_client_page_link_saves_a_number_that_is_not_unique(string $column, string $held): void
    {
        $this->removedHolder($column, $held);
        $new = Client::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('clients.integrations.link', [$new, $this->dataName()]), ['entity_id' => $held])
            ->assertRedirect(route('clients.show', $new));

        $this->assertEquals($held, DB::table('clients')->where('id', $new->id)->value($column));
    }

    public function test_a_409_without_a_text_gets_the_general_one(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/synthetic-409', fn () => abort(409));

        $this->get('/synthetic-409')->assertStatus(409)->assertSee('This request could not be completed.');
        $this->actingAs(User::factory()->create())->get('/synthetic-409')->assertStatus(409)->assertSee('This request could not be completed.');
    }

    public function test_a_number_of_a_live_client_keeps_its_own_words(): void
    {
        config(['app.debug' => false]);
        $this->linkedClient('zorus_customer_id', 'zorus-7');

        $this->actingAs(User::factory()->create())
            ->post(route('clients.integrations.link', [Client::factory()->create(), 'zorus']), ['entity_id' => 'zorus-7'])
            ->assertStatus(409)->assertSee('This Zorus entity is already mapped to another client.');
    }

    /** @return array<string, array{string, string, string}> route prefix, column, number */
    public static function pagesWithoutTheRefusal(): array
    {
        return [
            'ninja' => ['settings.ninja-orgs', 'ninja_org_id', '7'],
            'tactical' => ['settings.tactical-sites', 'tactical_site_id', 'Seven|Main'],
            'level' => ['settings.level-groups', 'level_group_id', '7'],
        ];
    }

    #[DataProvider('pagesWithoutTheRefusal')]
    public function test_a_vendor_whose_number_is_not_unique_still_saves_it(string $route, string $column, string $held): void
    {
        $this->removedHolder($column, $held);
        $new = Client::factory()->create();

        $this->save($route, [$held => $new->id])->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertEquals($held, DB::table('clients')->where('id', $new->id)->value($column));
    }

    /** @return array<string, array{string, string, string, class-string, string, array{string, string}}> */
    public static function autoMatches(): array
    {
        return [
            'zorus' => ['settings.zorus-customers', 'zorus_customer_id', 'zorus-', ZorusClient::class, 'searchCustomers', ['uuid', 'name']],
            'servosity' => ['settings.servosity-companies', 'servosity_company_id', '', ServosityClient::class, 'getCompanies', ['id', 'name']],
            'appriver' => ['settings.appriver-customers', 'appriver_customer_id', 'river-', AppRiverClient::class, 'getCustomers', ['CustomerId', 'Name']],
            'printix' => ['settings.printix-tenants', 'printix_tenant_id', 'printix-', PrintixClient::class, 'getTenants', ['id', 'tenant_name']],
        ];
    }

    /**
     * @param  array{string, string}  $keys
     * @param  list<array{string, string}>  $rows  number and name
     */
    private function vendorAnswers(string $class, string $method, array $keys, array $rows): void
    {
        foreach (['servosity_api_token', 'zorus_api_key', 'appriver_client_id', 'appriver_client_secret', 'appriver_access_token',
            'printix_client_id', 'printix_client_secret'] as $name) {
            Setting::setEncrypted($name, 'synthetic');
        }
        Setting::setValue('printix_partner_id', 'synthetic');
        Setting::setValue('servosity_totp_enrollment_id', 'synthetic');

        $answer = array_map(fn (array $row) => array_combine($keys, $row) + ['CustomerType' => 'Resold'], $rows);
        // Three of these controllers build their client with `new`, so the class itself is replaced.
        $double = \Mockery::mock($class === AppRiverClient::class ? $class : 'overload:'.$class);
        if ($class === AppRiverClient::class) {
            $double = \Mockery::mock($class)->makePartial();
            $this->app->bind($class, fn () => $double);
        }
        $double->shouldReceive($method)->andReturn($answer);
    }

    /** @param  array{string, string}  $keys */
    #[DataProvider('autoMatches')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_auto_match_leaves_the_held_numbers_and_saves_the_rest(string $route, string $column, string $prefix, string $class, string $method, array $keys): void
    {
        $this->vendorAnswers($class, $method, $keys, [[$prefix.'7', 'Example Seven'], [$prefix.'8', 'Example Eight'],
            [$prefix.'9', 'Example Nobody'], [$prefix.'10', 'Example Ten']]);
        foreach (['7', '9', '10'] as $number) {
            $this->removedHolder($column, $prefix.$number);
        }
        $seven = Client::factory()->create(['name' => 'Example Seven', 'is_active' => true]);
        $ten = Client::factory()->create(['name' => 'Example Ten', 'is_active' => true]);
        $eight = Client::factory()->create(['name' => 'Example Eight', 'is_active' => true]);

        $this->actingAs(User::factory()->create())->post(route($route.'.auto-match'))
            ->assertRedirect(route($route.'.index'))->assertSessionHas('success')
            ->assertSessionHas('error', self::SENTENCE.' '.self::SENTENCE);

        $this->assertNull(DB::table('clients')->where('id', $seven->id)->value($column));
        $this->assertNull(DB::table('clients')->where('id', $ten->id)->value($column));
        $this->assertEquals($prefix.'8', DB::table('clients')->where('id', $eight->id)->value($column));
    }

    /** @param  array{string, string}  $keys */
    #[DataProvider('autoMatches')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_auto_match_does_not_say_that_nothing_matched_when_the_match_is_held(string $route, string $column, string $prefix, string $class, string $method, array $keys): void
    {
        $this->vendorAnswers($class, $method, $keys, [[$prefix.'7', 'Example Seven']]);
        $this->removedHolder($column, $prefix.'7');
        Client::factory()->create(['name' => 'Example Seven', 'is_active' => true]);

        $this->actingAs(User::factory()->create())->post(route($route.'.auto-match'))
            ->assertRedirect(route($route.'.index'))->assertSessionHas('error', self::SENTENCE);

        // Printix always gives its count.
        $this->assertSame([null, $route === 'settings.printix-tenants' ? 'Auto-matched 0 tenant(s) by name.' : null],
            [session('info'), session('success')]);
    }

    /** @param  list<string>  $held */
    #[TestWith([['7', '9'], null, 2])]
    #[TestWith([[], 'success', 0])]
    public function test_auto_match_tells_of_each_held_number_and_of_none(array $held, ?string $flash, int $sentences): void
    {
        foreach (['appriver_client_id', 'appriver_client_secret', 'appriver_access_token'] as $name) {
            Setting::setEncrypted($name, 'synthetic');
        }
        $double = \Mockery::mock(AppRiverClient::class)->makePartial();
        $double->shouldReceive('getCustomers')->andReturn(array_map(
            fn (string $id) => ['CustomerId' => $id, 'Name' => 'Example '.$id, 'CustomerType' => 'Resold'], ['7', '9']));
        $this->app->bind(AppRiverClient::class, fn () => $double);
        foreach (['7', '9'] as $id) {
            Client::factory()->create(['name' => 'Example '.$id, 'is_active' => true]);
        }
        foreach ($held as $id) {
            $this->removedHolder('appriver_customer_id', $id);
        }

        $response = $this->actingAs(User::factory()->create())->post(route('settings.appriver-customers.auto-match'));

        $this->assertSame($flash, session('info') !== null ? 'info' : (session('success') !== null ? 'success' : null));

        $this->assertSame($sentences === 0 ? null : implode(' ', array_fill(0, $sentences, self::SENTENCE)), session('error'));
        $this->assertSame(2 - $sentences, Client::whereNotNull('appriver_customer_id')->count());
    }
}
