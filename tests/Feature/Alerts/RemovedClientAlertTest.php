<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\TicketSource;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertClientRemovedException;
use App\Services\AlertService;
use App\Services\ClientService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** No alert is written for a removed client, and no ticket is made from one (PSA-605). */
class RemovedClientAlertTest extends TestCase
{
    use RefreshDatabase;
    use SendsAlertEvents;

    private const ONE = 'This alert belongs to a client that was removed. No ticket was made.';

    private const WRITTEN = '/triggered|upserted|created|re-?fired|revived|reopened|unlinked|second alert/i';

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    /** @var array<string, callable> what to do when a log line with this text is written */
    private array $onLog = [];

    private User $user;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->configureSources();
        $this->user = User::factory()->create();
        // Spare rows, so that the numbers of the client, the device and the alert differ.
        Asset::factory()->count(2)->create(['client_id' => Client::factory()->create()->id]);
        $this->client = Client::factory()->create();
        Log::listen(function ($line): void {
            $this->logged[] = ['level' => $line->level, 'message' => (string) $line->message, 'context' => $line->context];
            foreach ($this->onLog as $text => $act) {
                if (str_contains((string) $line->message, $text)) {
                    unset($this->onLog[$text]);
                    $act();
                }
            }
        });
    }

    private function lines(string $level): array
    {
        return array_values(array_filter($this->logged, fn ($line) => $line['level'] === $level));
    }

    /** @return list<string> the lines that say an alert was written */
    private function writtenLines(): array
    {
        return array_values(array_filter(array_column($this->logged, 'message'), fn ($text) => preg_match(self::WRITTEN, $text) === 1));
    }

    private function table(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return array<string, array{AlertSource}> */
    public static function sources(): array
    {
        return ['comet' => [AlertSource::Comet], 'ninja' => [AlertSource::Ninja], 'tactical' => [AlertSource::Tactical]];
    }

    /** @return array<string, array{AlertSource, ?AlertStatus}> */
    public static function sourcesAndStoredAlerts(): array
    {
        $cases = [];
        foreach (self::sources() as $name => [$source]) {
            $cases["{$name}, no alert yet"] = [$source, null];
            $cases["{$name}, open alert"] = [$source, AlertStatus::Active];
            $cases["{$name}, resolved alert"] = [$source, AlertStatus::Resolved];
        }

        return $cases;
    }

    #[DataProvider('sourcesAndStoredAlerts')]
    public function test_a_device_of_a_deleted_client_writes_nothing_and_ends_as_a_logged_error(AlertSource $source, ?AlertStatus $stored): void
    {
        $device = $this->device($this->client);
        if ($stored) {
            $this->storedAlert($source, $this->client, $device, $stored);
        }
        $this->client->delete();
        $before = $this->table('alerts');
        $this->travel(5)->minutes();
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += (int) (str_starts_with($query->sql, 'select * from "assets"') || str_starts_with($query->sql, 'select * from `assets`'));
        });

        try {
            $result = $this->raise($source);
        } catch (AlertClientRemovedException) {
            // The job let the refusal through. What its row says is checked below.
            $this->webhook->refresh();
            $result = "{$this->webhook->status}, attempts {$this->webhook->attempts}";
        }

        $this->assertNotSame($this->client->id, $device->id);
        $this->assertSame($before, $this->table('alerts'));
        $this->assertSame(3, $reads, 'The device is read once in each of three runs');
        if ($source !== AlertSource::Comet) {
            $this->assertSame("No alert was written. Client {$this->client->id} was removed.", $this->webhook->error);
        }
        $this->assertSame($source === AlertSource::Comet ? '500 error' : 'failed, attempts 1', $result);
        $this->assertSame([], $this->writtenLines());

        $errors = $this->lines('error');
        $this->assertCount(1, $errors);
        $context = $errors[0]['context'];
        if ($source !== AlertSource::Comet) {
            $this->assertSame($this->webhook->id, $context['webhook_id']);
            unset($context['webhook_id']);
        }
        $this->assertSame(['source' => $source->value, 'client_id' => $this->client->id, 'asset_id' => $device->id], $context);
        $this->assertStringContainsString('No alert was written: the client was removed', $errors[0]['message']);
        $this->assertStringNotContainsString(self::HOST, json_encode($this->logged));
    }

    /** markFailed() alone keeps the row pending below three attempts. */
    public function test_a_ninja_message_the_queue_gave_up_on_ends_as_failed(): void
    {
        $this->device($this->client);
        Alert::creating(fn () => throw new \RuntimeException('Example'));

        try {
            $this->raise(AlertSource::Ninja);
            $this->fail('The error must reach the queue');
        } catch (\RuntimeException $e) {
            $this->assertSame('Example', $e->getMessage());
        }

        $this->webhook->refresh();
        $this->assertSame(['failed', 1, 'Example'], [$this->webhook->status, $this->webhook->attempts, $this->webhook->error]);
        $this->assertSame(0, Alert::count());
    }

    public function test_a_comet_failure_with_no_live_device_does_not_change_the_alert_of_a_deleted_client(): void
    {
        $this->storedAlert(AlertSource::Comet, $this->client, null);
        $this->client->delete();
        $before = $this->table('alerts');

        $this->assertSame('500 error', $this->raise(AlertSource::Comet));

        $this->assertSame($before, $this->table('alerts'));
        $this->assertSame([], array_filter(array_column($this->logged, 'message'), fn ($text) => str_contains($text, 'the event goes to the alert')));
    }

    /** The first alert of the series has another client, so the event would write a second one. */
    public function test_a_comet_failure_writes_no_second_alert_for_a_deleted_client_and_does_not_say_it_did(): void
    {
        $this->storedAlert(AlertSource::Comet, Client::factory()->create(), $this->device($this->client));
        $this->client->delete();
        $before = $this->table('alerts');

        $this->assertSame('500 error', $this->raise(AlertSource::Comet));

        $this->assertSame($before, $this->table('alerts'));
        $this->assertSame([], $this->writtenLines());
    }

    /** The resolved alert has no client and would get the device's. Comet does not give a stored alert a client. */
    #[DataProvider('queuedSources')]
    public function test_a_resolved_alert_with_no_client_is_not_reopened_for_a_deleted_client(AlertSource $source): void
    {
        $this->storedAlert($source, null, $this->device($this->client), AlertStatus::Resolved);
        $this->client->delete();
        $before = $this->table('alerts');

        $this->assertSame('failed, attempts 1', $this->raise($source));

        $this->assertSame($before, $this->table('alerts'));
    }

    /** @return array<string, array{AlertSource}> */
    public static function queuedSources(): array
    {
        return array_diff_key(self::sources(), ['comet' => null]);
    }

    /** Two runs end with the removed client and the third with a key that is taken. All count towards one bound. */
    public function test_a_comet_event_is_run_three_times_also_when_its_key_is_taken(): void
    {
        $this->storedAlert(AlertSource::Comet, Client::factory()->create(), $this->device($this->client));
        $this->client->delete();
        $before = $this->table('alerts');
        $runs = 0;
        Alert::creating(function () use (&$runs): void {
            if (++$runs === 3) {
                throw new QueryException('test', 'insert', [], new \PDOException('Duplicate entry'));
            }
        });

        $this->assertSame('500 error', $this->raise(AlertSource::Comet));

        $this->assertSame(3, $runs);
        $this->assertSame($before, $this->table('alerts'));
    }

    public function test_a_comet_event_with_another_database_error_and_no_stored_alert_is_run_once(): void
    {
        $this->device($this->client);
        $runs = 0;
        Alert::creating(function () use (&$runs): void {
            $runs++;
            throw new QueryException('test', 'insert', [], new \PDOException('Data too long'));
        });

        $this->assertSame('500 error', $this->raise(AlertSource::Comet));

        $this->assertSame([1, 0], [$runs, Alert::count()]);
    }

    /** Only the owner of the outer transaction can start again. */
    public function test_a_deadlock_inside_an_outer_transaction_is_not_run_again(): void
    {
        $runs = 0;
        try {
            DB::transaction(function () use (&$runs): void {
                app(AlertService::class)->transaction(function () use (&$runs): void {
                    $runs++;
                    throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
                });
            });
            $this->fail('The deadlock must reach the caller');
        } catch (\PDOException) {
            $this->assertSame(1, $runs);
        }
    }

    /** The row of the series exists, so a query error would be run again. This is not one. */
    public function test_a_comet_event_with_an_error_that_is_no_query_is_run_once(): void
    {
        $this->storedAlert(AlertSource::Comet, $this->client, $this->device($this->client));
        $runs = 0;
        Alert::updating(function () use (&$runs): void {
            $runs++;
            throw new \RuntimeException('Example');
        });

        $this->assertSame('500 error', $this->raise(AlertSource::Comet));

        $this->assertSame(1, $runs);
    }

    #[DataProvider('queuedSources')]
    public function test_an_event_refused_for_another_clients_alert_is_run_once(AlertSource $source): void
    {
        $this->storedAlert($source, Client::factory()->create(), $this->device($this->client));
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += (int) str_starts_with(strtr($query->sql, '`', '"'), 'select * from "assets"');
        });

        $this->assertSame('failed', explode(',', $this->raise($source))[0]);

        $this->assertSame(1, $reads);
    }

    /** An event that changes nothing is not refused, so Comet does not send it again. */
    public function test_an_old_comet_failure_for_a_deleted_client_is_answered_as_stale(): void
    {
        $alert = $this->storedAlert(AlertSource::Comet, $this->client, $this->device($this->client));
        $alert->update(['metadata' => ['last_event_time' => self::T0 + 1000, 'last_event_guid' => 'later-guid']]);
        $this->client->delete();
        $before = $this->table('alerts');

        $this->assertSame('200 stale_ignored', $this->raise(AlertSource::Comet));

        $this->assertSame($before, $this->table('alerts'));
        $this->assertSame([], $this->lines('error'));
    }

    /** @return array<string, array{AlertSource, bool}> */
    public static function sourcesAndClients(): array
    {
        $cases = [];
        foreach (self::sources() as $name => [$source]) {
            $cases["{$name}, live client"] = [$source, true];
            $cases["{$name}, no client"] = [$source, false];
        }

        return $cases;
    }

    #[DataProvider('sourcesAndClients')]
    public function test_a_live_client_or_none_gets_its_alert_and_no_log_line_twice(AlertSource $source, bool $hasClient): void
    {
        $this->device($hasClient ? $this->client : null);

        $result = $this->raise($source);

        $this->assertSame($source === AlertSource::Comet ? '200 alert_created' : 'processed, attempts 0', $result);
        $this->assertSame($hasClient ? $this->client->id : null, Alert::sole()->client_id);
        $this->assertTrue(Alert::sole()->isOpen());
        $this->assertSame([], $this->lines('error'));
        $this->assertSame(array_unique($this->writtenLines()), $this->writtenLines());
        $this->assertNotSame([], $this->writtenLines());
    }

    /** Resolving is allowed: it leaves nothing open with the removed client. */
    #[DataProvider('sources')]
    public function test_a_resolved_event_still_resolves_the_alert_of_a_deleted_client(AlertSource $source): void
    {
        $alert = $this->storedAlert($source, $this->client, $this->device($this->client));
        $this->client->delete();

        $result = $this->clear($source);

        $this->assertSame($source === AlertSource::Comet ? '200 alert_resolved' : 'processed, attempts 0', $result);
        $this->assertSame(AlertStatus::Resolved, $alert->refresh()->status);
        $this->assertSame($this->client->id, $alert->client_id);
        $this->assertSame([], $this->lines('error'));
    }

    // -- tickets -----------------------------------------------------------------

    private function alertOf(Client $client, string $key): Alert
    {
        return Alert::create([
            'client_id' => $client->id, 'asset_id' => Asset::factory()->create(['client_id' => $client->id])->id,
            'source' => AlertSource::Ninja, 'source_alert_id' => $key, 'severity' => AlertSeverity::Error,
            'status' => AlertStatus::Active, 'title' => 'Example', 'hostname' => self::HOST, 'fired_at' => now(),
        ]);
    }

    public function test_the_button_makes_no_ticket_for_a_deleted_client(): void
    {
        $alert = $this->alertOf($this->client, 'a');
        $this->client->delete();
        $before = $this->table('alerts');
        $this->travel(5)->minutes();

        $this->actingAs($this->user)->from(route('alerts.index'))->post(route('alerts.create-ticket', $alert))
            ->assertRedirect(route('alerts.index'))->assertSessionHas('error', self::ONE)->assertSessionMissing('success');

        $this->assertSame(0, Ticket::withTrashed()->count());
        $this->assertSame($before, $this->table('alerts'));
        $this->get(route('alerts.index'))->assertOk()->assertSee(self::ONE);
    }

    /** The copy in hand was read before the alert got its ticket. */
    public function test_an_alert_that_got_a_ticket_meanwhile_gets_no_second_one(): void
    {
        $alert = $this->alertOf($this->client, 'a');
        $service = app(AlertService::class);
        $first = $service->createTicket(Alert::find($alert->id), $this->user->id);

        $this->assertSame($first->id, $service->createTicket($alert, $this->user->id)->id);

        $this->assertSame(1, Ticket::count());
    }

    /** Someone else makes the ticket right after the $read-th time the client of an alert is looked up. */
    private function ticketMadeElsewhereAfter(int $read, Alert|\Closure $alert, Ticket $ticket): void
    {
        $reads = 0;
        DB::listen(function ($query) use (&$reads, $read, $alert, $ticket): void {
            if (str_starts_with(strtr($query->sql, '`', '"'), 'select "id" from "clients"') && ++$reads === $read) {
                DB::table('alerts')->where('id', ($alert instanceof Alert ? $alert : $alert())->id)->update(['ticket_id' => $ticket->id]);
            }
        });
    }

    public function test_the_button_does_not_say_it_made_a_ticket_that_someone_else_made(): void
    {
        $alert = $this->alertOf($this->client, 'a');
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id]);
        $this->ticketMadeElsewhereAfter(1, $alert, $ticket);

        $this->actingAs($this->user)->post(route('alerts.create-ticket', $alert))
            ->assertRedirect(route('tickets.show', $ticket))->assertSessionHas('success', 'Ticket already exists for this alert.');

        $this->assertSame(1, Ticket::count());
    }

    public function test_the_bulk_button_does_not_count_a_ticket_that_someone_else_made(): void
    {
        $ids = [$this->alertOf($this->client, 'a')->id, ($second = $this->alertOf($this->client, 'b'))->id];
        $this->ticketMadeElsewhereAfter(1, $second, Ticket::factory()->create(['client_id' => $this->client->id]));

        $this->actingAs($this->user)->post(route('alerts.bulk-create-tickets'), ['alert_ids' => $ids])
            ->assertSessionHas('success', '1 ticket(s) created.')->assertSessionMissing('error');

        $this->assertSame(2, Ticket::count());
    }

    /** The third look-up is the last one before the ticket: after the write, before the burst count, in createTicket(). */
    public function test_the_automatic_ticket_is_not_logged_when_someone_else_made_it(): void
    {
        $this->autoTickets();
        $this->device($this->client);
        $this->ticketMadeElsewhereAfter(3, fn () => Alert::sole(), $ticket = Ticket::factory()->create(['client_id' => $this->client->id]));

        $this->assertSame('processed, attempts 0', $this->raise(AlertSource::Tactical));

        $this->assertSame([1, $ticket->id], [Ticket::count(), Alert::sole()->ticket_id]);
        $this->assertNotContains('[Tactical Alert] Auto-ticket created', array_column($this->logged, 'message'));
    }

    /** @return array<string, array{int, ?string}> */
    public static function refusedCounts(): array
    {
        return [
            'none' => [0, null],
            'one' => [1, self::ONE],
            'two' => [2, '2 alerts belong to a removed client. No ticket was made for them.'],
        ];
    }

    #[DataProvider('refusedCounts')]
    public function test_the_bulk_button_makes_the_other_tickets_and_counts_the_refused_alerts(int $refused, ?string $text): void
    {
        $live = Client::factory()->create();
        $ids = [];
        for ($i = 0; $i < $refused; $i++) {
            $ids[] = $this->alertOf($this->client, "removed-{$i}")->id;
        }
        $this->client->delete();
        $ids[] = $this->alertOf($live, 'live-1')->id;
        $ids[] = $this->alertOf($live, 'live-2')->id;
        $before = array_slice($this->table('alerts'), 0, $refused);
        $this->travel(5)->minutes();

        $response = $this->actingAs($this->user)->from(route('alerts.index'))
            ->post(route('alerts.bulk-create-tickets'), ['alert_ids' => $ids])
            ->assertSessionHas('success', '2 ticket(s) created.');

        $text === null ? $response->assertSessionMissing('error') : $response->assertSessionHas('error', $text);
        $this->assertSame([$live->id, $live->id], Ticket::withTrashed()->pluck('client_id')->all());
        $this->assertSame($before, array_slice($this->table('alerts'), 0, $refused));
        $page = $this->get(route('alerts.index'))->assertSee('2 ticket(s) created.');
        $text === null ?: $page->assertSee($text);
    }

    private function autoTickets(int $recent = 0, ?Client $client = null): void
    {
        Setting::setValue('tactical_auto_ticket', '1');
        Setting::setValue('tactical_auto_ticket_min_severity', 'error');
        Ticket::factory()->count($recent)->create([
            'client_id' => ($client ?? $this->client)->id, 'source' => TicketSource::Alert, 'subject' => 'Earlier alert', 'created_at' => now(),
        ]);
    }

    /** @return array<string, array{int}> */
    public static function recentTickets(): array
    {
        return ['normal ticket' => [0], 'alert storm ticket' => [10]];
    }

    /** The client is deleted after the alert was written and before the ticket. */
    #[DataProvider('recentTickets')]
    public function test_the_automatic_ticket_is_skipped_and_logged_for_a_deleted_client(int $recent): void
    {
        $this->autoTickets($recent);
        $device = $this->device($this->client);
        $before = null;
        $this->onLog['Alert upserted'] = function () use (&$before): void {
            $this->client->delete();
            $before = $this->table('alerts');
            $this->travel(5)->minutes();
        };

        $this->assertSame('processed, attempts 0', $this->raise(AlertSource::Tactical));

        $this->assertSame($recent, Ticket::withTrashed()->count());
        $this->assertSame($before, $this->table('alerts'));
        $this->assertSame([[
            'level' => 'warning',
            'message' => '[Tactical Alert] No automatic ticket was made: the client was removed',
            'context' => ['alert_id' => Alert::sole()->id, 'source' => 'tactical', 'client_id' => $this->client->id, 'asset_id' => $device->id],
        ]], $this->lines('warning'));
        $this->assertNotContains('[Tactical Alert] Auto-ticket created', array_column($this->logged, 'message'));
    }

    /** The open alert has no client, so it is updated; its device has one, and the storm ticket would name it. */
    public function test_no_storm_ticket_is_made_for_the_deleted_client_of_the_device(): void
    {
        $this->autoTickets(10);
        $device = $this->device($this->client);
        $alert = $this->storedAlert(AlertSource::Tactical, null, $device);
        $this->client->delete();
        $this->assertCount(3, array_unique([$this->client->id, $device->id, $alert->id]));

        $this->assertSame('processed, attempts 0', $this->raise(AlertSource::Tactical));

        $this->assertSame(10, Ticket::withTrashed()->count());
        $this->assertSame([[
            'level' => 'warning',
            'message' => '[Tactical Alert] No automatic ticket was made: the client was removed',
            'context' => ['alert_id' => $alert->id, 'source' => 'tactical', 'client_id' => $this->client->id, 'asset_id' => $device->id],
        ]], $this->lines('warning'));
        $this->assertSame([], $this->lines('error'));
        $this->assertNull(Alert::sole()->client_id);
    }

    /** Below the burst cap the ticket takes the alert's client, which is none. */
    public function test_an_alert_with_no_client_gets_its_ticket_also_when_the_client_of_the_device_is_deleted(): void
    {
        $this->autoTickets();
        $this->storedAlert(AlertSource::Tactical, null, $this->device($this->client));
        $this->client->delete();

        $this->assertSame('processed, attempts 0', $this->raise(AlertSource::Tactical));

        $this->assertSame([null], Ticket::pluck('client_id')->all());
        $this->assertSame([], $this->lines('warning'));
    }

    /** Staff make the ticket after the alert was written and before the automatic one. */
    #[DataProvider('recentTickets')]
    public function test_no_automatic_ticket_is_made_when_the_alert_got_one_meanwhile(int $recent): void
    {
        $this->autoTickets($recent);
        $this->device($this->client);
        $this->onLog['Alert upserted'] = fn () => app(AlertService::class)->createTicket(Alert::sole(), $this->user->id);

        $this->raise(AlertSource::Tactical);

        $this->assertSame($recent + 1, Ticket::count());
        $this->assertNotContains('[Tactical Alert] Auto-ticket created', array_column($this->logged, 'message'));
    }

    #[DataProvider('recentTickets')]
    public function test_the_automatic_ticket_goes_to_the_survivor_of_a_merge(int $recent): void
    {
        $survivor = Client::factory()->create();
        $this->autoTickets($recent, $survivor);
        $this->device($this->client);
        $this->onLog['Alert upserted'] = fn () => app(ClientService::class)->mergeClients($survivor, $this->client, $this->user->id);

        $this->raise(AlertSource::Tactical);

        $ticket = Ticket::latest('id')->first();
        $this->assertSame([$recent + 1, $survivor->id], [Ticket::count(), $ticket->client_id]);
        $this->assertSame($recent === 10, str_contains($ticket->subject, 'Alert Storm'));
    }
}
