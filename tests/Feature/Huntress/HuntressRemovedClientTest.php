<?php

namespace Tests\Feature\Huntress;

use App\Models\Alert;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A Huntress incident whose client is removed after it was found (PSA-608). The removal is
 * made on the one connection of the test, right after the client was read; the refused run
 * undoes it, and $afterRun makes it again. The real merge on a second connection is in
 * HuntressMergeLockNativeTest.
 */
class HuntressRemovedClientTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'synthetic-huntress-key';

    private const INCIDENT = 'CRITICAL - Incident on PC-02 (Synthetic Title Org)';

    private const BULLETIN = 'Introducing the new synthetic dashboard';

    private const REPORT = 'Synthetic text. https://synthetic.huntress.io/org/42/incident_reports/9182';

    private Client $client;

    private int $runs = 0;

    private int $jobsRun = 0;

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        [$user] = User::factory()->count(3)->create(['is_active' => true])->all();
        Setting::setValue('huntress_system_user_id', (string) $user->id);
        Setting::setEncrypted('huntress_cw_api_key', self::KEY);
        $this->client = Client::factory()->create(['name' => 'Synthetic Client One', 'is_active' => true, 'huntress_organization_id' => 42]);
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $this->logs[] = ['level' => $log->level, 'message' => $log->message, 'context' => $log->context];
        });
        Event::listen(JobProcessing::class, function (): void {
            $this->jobsRun++;
        });
    }

    /** Remove the client each time a run has found it, and call $afterRun when that run was undone. */
    private function removeWhenFound(?callable $afterRun = null): void
    {
        Client::retrieved(function (Client $found): void {
            // The check reads the number only, and must not count as finding the client.
            if ($found->id === $this->client->id && isset($found->name)) {
                $this->runs++;
                DB::table('clients')->where('id', $found->id)->update(['deleted_at' => now()]);
            }
        });
        Event::listen(TransactionRolledBack::class, function () use ($afterRun): void {
            $afterRun === null ?: $afterRun();
        });
    }

    private function removeForGood(): void
    {
        DB::table('clients')->where('id', $this->client->id)->update(['deleted_at' => now()]);
    }

    private function send(string $title = self::INCIDENT, string $text = self::REPORT, ?int $company = null): TestResponse
    {
        return $this->postJson('/api/huntress/v4_6_release/apis/3.0/service/tickets', [
            'summary' => $title, 'initialDescription' => $text, 'company' => ['id' => $company ?? $this->client->id],
        ], ['Authorization' => 'Basic '.base64_encode('SoundPSA+synthetic:'.self::KEY)]);
    }

    /** @return array<string, int> */
    private function written(): array
    {
        $counts = ['jobs run' => $this->jobsRun];
        foreach (['tickets', 'ticket_notes', 'alerts', 'huntress_link_candidates', 'jobs', 'signal_events'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private function logged(string $level): array
    {
        return array_values(array_filter($this->logs, fn ($log) => $log['level'] === $level));
    }

    private function assertRefused(TestResponse $response, ?int $record): void
    {
        $response->assertStatus(500)->assertExactJson(['code' => 'ServerError', 'message' => 'The ticket was not created.']);
        $this->assertSame([0], array_values(array_unique($this->written())), json_encode($this->written()));
        $this->assertSame([[
            'level' => 'error',
            'message' => '[Huntress CW] Incident refused, no ticket was made: its client is not available any more',
            'context' => ['record_id' => $record, 'client_id' => $this->client->id],
        ]], $this->logged('error'));
        $this->assertStringNotContainsString('dropped as unmapped', json_encode($this->logs));
        $this->assertStringNotContainsString('unmapped organization', json_encode($this->logs));
    }

    /** @return array<string, array{string, string, string, ?int}> queue, title, text, record number */
    public static function refusals(): array
    {
        $cases = [];
        foreach (['sync', 'database'] as $queue) {
            $cases["incident, {$queue}"] = [$queue, self::INCIDENT, self::REPORT, 9182];
            $cases["incident with the older link, {$queue}"] = [$queue, self::INCIDENT, 'https://huntress.io/org/42/infection_reports/77 x', 77];
            $cases["incident with no link, {$queue}"] = [$queue, self::INCIDENT, 'Synthetic text.', null];
            $cases["incident with a number of 19 digits, {$queue}"] = [$queue, self::INCIDENT, 'https://huntress.io/org/42/incident_reports/1234567890123456789', null];
            $cases["incident with a control character in its number, {$queue}"] = [$queue, self::INCIDENT, "https://huntress.io/org/42/incident_reports/91\x0782", 9182];
            $cases["incident with its link after 255 characters, {$queue}"] = [$queue, self::INCIDENT, str_repeat('Synthetic text. ', 20).'https://huntress.io/org/42/incident_reports/9182', 9182];
            $cases["bulletin, {$queue}"] = [$queue, self::BULLETIN, 'Synthetic text.', null];
        }

        return $cases;
    }

    #[DataProvider('refusals')]
    public function test_a_removed_client_and_no_other_on_the_next_run_is_an_error(string $queue, string $title, string $text, ?int $record): void
    {
        config(['queue.default' => $queue]);
        $this->removeWhenFound(fn () => $this->removeForGood());

        $this->assertRefused($this->send($title, $text), $record);
        $this->assertSame(1, $this->runs);
    }

    #[DataProvider('refusals')]
    public function test_a_client_found_removed_by_every_run_is_an_error_after_three(string $queue, string $title, string $text, ?int $record): void
    {
        config(['queue.default' => $queue]);
        $this->removeWhenFound();

        $this->assertRefused($this->send($title, $text), $record);
        $this->assertSame(3, $this->runs);
    }

    /** The client is checked before the ticket of the same report is looked up. */
    public function test_a_report_that_has_a_ticket_already_is_an_error_too_when_its_client_is_removed(): void
    {
        $first = $this->send()->assertStatus(201)->json('id');
        $this->assertSame($first, $this->send()->assertStatus(201)->json('id'), 'The same report again gives the first ticket');
        $before = $this->written();
        $this->logs = [];
        $this->removeWhenFound();

        $response = $this->send();

        $this->assertSame([500, 'The ticket was not created.', 3], [$response->status(), $response->json('message'), $this->runs]);
        $this->assertSame($before, $this->written());
        $this->assertSame([['record_id' => 9182, 'client_id' => $this->client->id]], array_column($this->logged('error'), 'context'));
    }

    /** @return array<string, array{string, string, int}> queue, title, alerts */
    public static function survivors(): array
    {
        return [
            'incident, sync' => ['sync', self::INCIDENT, 1],
            'incident, database' => ['database', self::INCIDENT, 1],
            'bulletin, sync' => ['sync', self::BULLETIN, 0],
            'bulletin, database' => ['database', self::BULLETIN, 0],
        ];
    }

    /** Also shows that the counts of a refusal are not zero by themselves. */
    #[DataProvider('survivors')]
    public function test_the_next_run_makes_one_ticket_for_the_survivor(string $queue, string $title, int $alerts): void
    {
        config(['queue.default' => $queue]);
        $survivor = Client::factory()->create(['name' => 'Synthetic Client Two', 'is_active' => true]);
        $this->removeWhenFound(function () use ($survivor): void {
            $this->removeForGood();
            DB::table('clients')->where('id', $this->client->id)->update(['huntress_organization_id' => null]);
            DB::table('clients')->where('id', $survivor->id)->update(['huntress_organization_id' => 42]);
        });

        $text = $alerts ? self::REPORT : 'See https://synthetic.huntress.io/org/42/dashboard';
        $response = $this->send($title, $text)->assertStatus(201);

        $ticket = Ticket::sole();
        $this->assertSame([$ticket->id, $survivor->id], [$response->json('id'), $ticket->client_id]);
        $this->assertSame(array_fill(0, $alerts, [$survivor->id, $ticket->id]), Alert::get()->map(fn ($a) => [$a->client_id, $a->ticket_id])->all());
        $written = $this->written();
        $this->assertSame([1, $alerts, 1], [$written['ticket_notes'], $written['huntress_link_candidates'], $written['signal_events']]);
        $this->assertGreaterThan(0, $written[$queue === 'sync' ? 'jobs run' : 'jobs']);
        $this->assertSame([], $this->logged('error'));
    }

    /** The order in which a run takes its locks. SQLite has no row locks, so this shows the order only. */
    public function test_a_run_takes_the_link_lock_then_the_client_then_the_ticket_then_the_alert(): void
    {
        $steps = [
            'link lock' => 'update "huntress_link_mutex"',
            'client' => 'select "id" from "clients"',
            'ticket' => 'insert into "tickets"',
            'alert' => 'insert into "alerts"',
        ];
        $seen = [];
        DB::listen(function ($query) use ($steps, &$seen): void {
            foreach ($steps as $step => $sql) {
                if (str_starts_with($query->sql, $sql) && ! in_array($step, $seen, true)) {
                    $seen[] = $step;
                }
            }
        });

        $this->send()->assertStatus(201);

        $this->assertSame(array_keys($steps), $seen);
    }

    public function test_an_organization_with_no_client_on_the_first_run_is_answered_and_logged_as_before(): void
    {
        $this->client->delete();

        $this->send(company: 999999)->assertStatus(201)->assertExactJson([
            'id' => 0,
            'summary' => self::INCIDENT,
            '_info' => ['notes' => 'Dropped — organization not mapped to a client'],
        ]);

        $this->assertSame([0], array_values(array_unique($this->written())));
        $this->assertSame([], $this->logged('error'));
        $this->assertSame([[
            'level' => 'warning',
            'message' => '[Huntress CW] Could not resolve client — incident will be dropped as unmapped',
            'context' => ['company_id' => 999999, 'org_name' => 'Synthetic Title Org'],
        ], [
            'level' => 'info',
            'message' => '[Huntress CW] Dropping incident for unmapped organization',
            'context' => ['org_name' => 'Synthetic Title Org', 'subject' => self::INCIDENT],
        ]], array_slice($this->logs, -2));
    }
}
