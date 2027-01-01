<?php

namespace Tests\Feature\Huntress;

use App\Models\Alert;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertService;
use App\Services\ClientService;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A Huntress incident that is run again, when its client changed between the runs. A deadlock is
 * run again only with no outer transaction open. RefreshDatabase keeps one open, so each test
 * here builds an in-memory database of its own.
 */
class HuntressRerunAfterDeadlockTest extends TestCase
{
    private const KEY = 'synthetic-huntress-key';

    /** Lines that these tests do not compare when their level is info or debug. */
    private const LINES_NOT_COMPARED = [
        '[Huntress CW] Incoming request',
        '[Huntress CW] POST /service/tickets',
        '[Huntress CW] Request body: POST /service/tickets',
        '[Huntress CW] No asset match for hostname',
        '[Huntress CW] Client resolved by org name match',
    ];

    private Client $client;

    /** @var list<array{string, string, array}> every line, except the LINES_NOT_COMPARED at info or debug */
    private array $logs = [];

    /** How often the incident was run: each run starts with this one write. */
    private int $runs = 0;

    /** How often a run after the first reached the alert. */
    private int $secondRuns = 0;

    /** @var list<int> */
    private array $removed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'These tests build their database again');
        $this->artisan('migrate:fresh')->assertSuccessful();
        config(['queue.default' => 'database']);
        Http::fake();
        Http::preventStrayRequests();
        [$user] = User::factory()->count(3)->create(['is_active' => true])->all();
        Setting::setValue('huntress_system_user_id', (string) $user->id);
        Setting::setEncrypted('huntress_cw_api_key', self::KEY);
        $this->client = Client::factory()->create(['id' => 50, 'name' => 'Synthetic Client One', 'is_active' => true, 'huntress_organization_id' => 42]);
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            if (! in_array($log->level, ['info', 'debug'], true) || ! in_array($log->message, self::LINES_NOT_COMPARED, true)) {
                $this->logs[] = [$log->level, $log->message, $log->context];
            }
        });
        DB::listen(function ($query): void {
            $this->runs += (int) str_starts_with($query->sql, 'update "huntress_link_mutex"');
        });
    }

    private function send(string $text = 'Synthetic text. https://synthetic.huntress.io/org/42/incident_reports/9182'): TestResponse
    {
        return $this->postJson('/api/huntress/v4_6_release/apis/3.0/service/tickets', [
            'summary' => 'CRITICAL - Incident on PC-02 (Synthetic Title Org)',
            'initialDescription' => $text,
        ], ['Authorization' => 'Basic '.base64_encode('SoundPSA+synthetic:'.self::KEY)]);
    }

    private function deadlock(): QueryException
    {
        return new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
    }

    /**
     * The first run ends in a deadlock after its ticket was written. Then the client gets $change,
     * or $change is called.
     */
    private function deadlockOnceThen(array|callable $change): void
    {
        $tries = 0;
        Alert::creating(function () use (&$tries): void {
            if (++$tries === 1) {
                throw $this->deadlock();
            }
        });
        $undone = false;
        Event::listen(TransactionRolledBack::class, function () use ($change, &$undone): void {
            if (! $undone) {
                $undone = true;
                is_array($change)
                    ? DB::table('clients')->where('id', $this->client->id)->update($change)
                    : $change();
            }
        });
    }

    /**
     * The first run finds the client, which then gets $change. The second finds another by its
     * name, which is then made inactive. Both end in a deadlock, and the third finds none.
     */
    private function secondClientThenNone(array $change, int $number = 70): Client
    {
        $next = Client::factory()->create(['id' => $number, 'name' => 'Synthetic Title Org', 'is_active' => true]);
        $this->deadlockOnceThen($change);
        $this->secondRuns = 0;
        Alert::creating(function (): void {
            if (++$this->secondRuns === 1) {
                throw $this->deadlock();
            }
        });
        $undone = 0;
        Event::listen(TransactionRolledBack::class, function () use ($next, &$undone): void {
            if (++$undone === 2) {
                DB::table('clients')->where('id', $next->id)->update(['is_active' => false]);
            }
        });

        return $next;
    }

    private function assertRefused(TestResponse $response, int $client, int $runs): void
    {
        $response->assertStatus(500)->assertExactJson(['code' => 'ServerError', 'message' => 'The ticket was not created.']);
        $this->assertSame([0, 0], [Ticket::count(), Alert::count()]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame([[
            'error',
            '[Huntress CW] Incident refused, no ticket was made: its client is not available any more',
            ['record_id' => 9182, 'client_id' => $client],
        ]], $this->logs);
        $this->assertSame($runs, $this->runs);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function liveButNotFound(): array
    {
        return [
            'its number was taken away' => [['huntress_organization_id' => null]],
            'it was made inactive' => [['is_active' => false]],
        ];
    }

    #[DataProvider('liveButNotFound')]
    public function test_a_client_that_still_exists_but_is_not_found_again_is_answered_as_unmapped(array $values): void
    {
        $this->deadlockOnceThen($values);

        $response = $this->send();

        $this->assertSame([201, 'Dropped — organization not mapped to a client'], [$response->status(), $response->json('_info.notes')]);
        $this->assertSame([0, 0], [Ticket::count(), Alert::count()]);
        $this->assertSame([[
            'warning',
            '[Huntress CW] Could not resolve client — incident will be dropped as unmapped',
            ['record_id' => 9182, 'client_id' => $this->client->id],
        ]], $this->logs);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(2, $this->runs);
    }

    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'a control character in its number' => ["https://huntress.io/org/42/incident_reports/91\x0782"],
            'its link after 255 characters' => [str_repeat('Synthetic text. ', 20).'https://huntress.io/org/42/incident_reports/9182'],
        ];
    }

    #[DataProvider('texts')]
    public function test_the_unmapped_warning_reads_the_record_number_from_the_whole_cleaned_text(string $text): void
    {
        $this->deadlockOnceThen(['huntress_organization_id' => null]);

        $this->assertSame(201, $this->send($text)->status());

        $this->assertSame([[
            'warning',
            '[Huntress CW] Could not resolve client — incident will be dropped as unmapped',
            ['record_id' => 9182, 'client_id' => $this->client->id],
        ]], $this->logs);
        $this->assertSame(2, $this->runs);
    }

    /** @return array<string, array{int}> the number of the client found last; the first one is 50 */
    public static function numbers(): array
    {
        return ['a higher number' => [70], 'a lower number' => [7]];
    }

    #[DataProvider('numbers')]
    public function test_the_unmapped_warning_names_the_client_that_was_found_last(int $number): void
    {
        $this->secondClientThenNone(['huntress_organization_id' => null], $number);

        $this->assertSame(201, $this->send()->status());

        $this->assertSame([0, 0], [Ticket::count(), Alert::count()]);
        $this->assertSame([[
            'warning',
            '[Huntress CW] Could not resolve client — incident will be dropped as unmapped',
            ['record_id' => 9182, 'client_id' => $number],
        ]], $this->logs);
        $this->assertSame([1, 3], [$this->secondRuns, $this->runs]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function removed(): array
    {
        return [
            'removed' => [['deleted_at' => '2026-01-01 00:00:00']],
            'removed, and its number was taken away' => [['deleted_at' => '2026-01-01 00:00:00', 'huntress_organization_id' => null]],
        ];
    }

    #[DataProvider('removed')]
    public function test_a_client_removed_after_a_deadlock_is_an_error(array $values): void
    {
        $this->deadlockOnceThen($values);

        $this->assertRefused($this->send(), $this->client->id, 2);
    }

    public function test_a_client_merged_after_a_deadlock_is_an_error(): void
    {
        $survivor = Client::factory()->create(['name' => 'Synthetic Survivor', 'is_active' => true]);
        $this->deadlockOnceThen(fn () => app(ClientService::class)->mergeClients($survivor, $this->client, User::value('id')));

        $response = $this->send();

        $this->assertSame([true, false], [$this->client->refresh()->trashed(), $survivor->refresh()->trashed()]);
        $this->assertRefused($response, $this->client->id, 2);
    }

    /** The last run finds none; the client of the second run still exists, the one of the first does not. */
    public function test_a_removed_client_of_the_first_run_is_an_error_when_the_one_of_the_second_still_exists(): void
    {
        $this->secondClientThenNone(['deleted_at' => '2026-01-01 00:00:00']);

        $response = $this->send();

        $this->assertSame(1, $this->secondRuns, 'The second run must have found the other client');
        $this->assertRefused($response, $this->client->id, 3);
    }

    /** The last run finds none, and both clients that were found are removed by then. */
    #[DataProvider('numbers')]
    public function test_the_error_of_a_run_that_finds_none_names_the_client_that_was_found_last(int $number): void
    {
        $this->secondClientThenNone(['deleted_at' => '2026-01-01 00:00:00'], $number);
        $undone = 0;
        Event::listen(TransactionRolledBack::class, function () use ($number, &$undone): void {
            if (++$undone === 2) {
                DB::table('clients')->where('id', $number)->update(['deleted_at' => '2026-01-01 00:00:00']);
            }
        });

        $response = $this->send();

        $this->assertSame(1, $this->secondRuns, 'The second run must have found the other client');
        $this->assertRefused($response, $number, 3);
    }

    public function test_an_incident_is_not_dropped_when_the_client_cannot_be_read_again(): void
    {
        $this->deadlockOnceThen(function (): void {
            DB::table('clients')->where('id', $this->client->id)->update(['is_active' => false]);
            DB::connection()->beforeExecuting(function (string $query): void {
                if (str_starts_with($query, 'select "id" from "clients"')) {
                    throw new \RuntimeException('Synthetic read failure');
                }
            });
        });

        $response = $this->send();

        $this->assertSame([500, 'Synthetic read failure'], [$response->status(), $response->exception?->getMessage()]);
        $this->assertSame([0, 0], [Ticket::count(), Alert::count()]);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_deadlock_alone_makes_one_ticket_on_the_next_run(): void
    {
        $this->deadlockOnceThen(fn () => null);

        $this->send()->assertStatus(201);

        $this->assertSame([$this->client->id], Ticket::pluck('client_id')->all());
        $this->assertSame([$this->client->id], Alert::pluck('client_id')->all());
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'A ticket that stays must start jobs');
    }

    public function test_the_error_names_the_client_that_was_found_last(): void
    {
        $next = Client::factory()->create(['name' => 'Synthetic Title Org', 'is_active' => true]);
        Client::retrieved(function (Client $found): void {
            // The check reads the number only, and must not count as finding the client.
            if (isset($found->name)) {
                DB::table('clients')->where('id', $found->id)->update(['deleted_at' => now()]);
                $this->removed[] = $found->id;
            }
        });
        // The undone run undoes the removal as well, so it is made again.
        Event::listen(TransactionRolledBack::class, function (): void {
            DB::table('clients')->whereIn('id', $this->removed)->update(['deleted_at' => now()]);
        });

        $this->assertRefused($this->send(), $next->id, 3);
        $this->assertSame([$this->client->id, $next->id], $this->removed);
    }

    /** MariaDB has undone the outer transaction too, so a second run would write outside of any. */
    public function test_a_deadlock_inside_the_only_outer_transaction_is_not_run_again(): void
    {
        $runs = 0;
        $caught = null;
        try {
            DB::transaction(function () use (&$runs): void {
                app(AlertService::class)->transaction(function () use (&$runs): void {
                    $runs++;
                    throw $this->deadlock();
                });
            });
        } catch (\PDOException $e) {
            $caught = $e->getMessage();
        }

        $this->assertSame(1, $runs);
        $this->assertStringContainsString('Deadlock found', (string) $caught);
    }
}
