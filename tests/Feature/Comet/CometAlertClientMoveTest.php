<?php

namespace Tests\Feature\Comet;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\CometJobDisposition;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Comet\CometAlertService;
use App\Services\Comet\CometJobCodes;
use App\Services\Comet\CometJobEventOutcome;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * After a device has moved to another client, its Comet events are not
 * written into the first client's alert and do not resolve it.
 *
 * Job payloads are serialized by the vendor SDK (\Comet\BackupJobDetail), as in
 * CometWebhookAlertTest. SQLite drops FOR UPDATE, so the locks themselves are
 * tested in CometAlertClientLockNativeTest.
 */
class CometAlertClientMoveTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'dev-1:item-1:vault-1:backup';

    private const HOST = 'MOVED-SRV-01';

    private const USER = 'example-backup-user';

    private const WEBHOOK_KEY = 'example-comet-key';

    private const T0 = 1_760_000_000;

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Setting::setValue('comet_server_url', 'https://comet.example.test');
        Setting::setEncrypted('comet_admin_user', 'admin');
        Setting::setEncrypted('comet_admin_password', 'pw');
        Setting::setEncrypted('comet_webhook_key', self::WEBHOOK_KEY);
        Log::listen(function ($event): void {
            $this->logged[] = ['level' => $event->level, 'message' => (string) $event->message, 'context' => $event->context];
        });
    }

    // -- helpers ---------------------------------------------------------------

    private function client(): Client
    {
        return Client::factory()->create();
    }

    private function device(?Client $client, ?string $cometId = 'dev-1'): Asset
    {
        return Asset::factory()->create([
            'client_id' => $client?->id, 'hostname' => self::HOST, 'comet_username' => self::USER, 'comet_device_id' => $cometId,
        ]);
    }

    /** The first alert of the series, under the plain key; its mark is at T0. */
    private function firstAlert(?Client $client, ?Asset $device = null, AlertStatus $status = AlertStatus::Active): Alert
    {
        $alert = Alert::create([
            'asset_id' => $device?->id,
            'client_id' => $client?->id,
            'source' => AlertSource::Comet,
            'source_alert_id' => self::KEY,
            'severity' => AlertSeverity::Error,
            'status' => $status,
            'title' => 'First title',
            'message' => 'first text',
            'hostname' => 'FIRST-HOST',
            'resolved_at' => $status === AlertStatus::Resolved ? now()->subDay() : null,
            'refired_count' => 3,
            'metadata' => ['kept' => 'yes', 'last_event_time' => self::T0, 'last_event_guid' => 'first-guid'],
            'fired_at' => now()->subDays(2),
        ]);
        // An old stamp, so a write in this second still shows.
        DB::table('alerts')->where('id', $alert->id)->update(['updated_at' => '2025-01-01 00:00:00']);

        return $alert;
    }

    /** Every column as stored. */
    private function row(Alert $alert): array
    {
        return (array) DB::table('alerts')->where('id', $alert->id)->first();
    }

    private function send(int $status, int $end, ?string $guid = null, array $ids = []): CometJobEventOutcome
    {
        return app(CometAlertService::class)->handleJobCompleted($this->job($status, $end, $guid, $ids));
    }

    /**
     * The same event through the webhook, which turns an exception into a 500.
     *
     * @return array{int, ?string} the HTTP status and the status in the answer
     */
    private function byWebhook(int $status, int $after): array
    {
        $response = $this->withToken(self::WEBHOOK_KEY)->postJson('/api/webhooks/comet', [
            'Type' => \Comet\Def::SEVT_JOB_COMPLETED,
            'Data' => $this->job($status, self::T0 + $after),
        ]);

        return [$response->status(), $response->json('status')];
    }

    private function job(int $status, int $end, ?string $guid = null, array $ids = []): array
    {
        $job = new \Comet\BackupJobDetail;
        $job->GUID = $guid ?? (string) Str::uuid();
        $job->Username = self::USER;
        $job->DeviceID = $ids[0] ?? 'dev-1';
        $job->SourceGUID = $ids[1] ?? 'item-1';
        $job->DestinationGUID = $ids[2] ?? 'vault-1';
        $job->Classification = \Comet\Def::JOB_CLASSIFICATION_BACKUP;
        $job->Status = $status;
        $job->StartTime = $end - 60;
        $job->EndTime = $end;

        return $job->toArray(false);
    }

    private function fails(int $after, ?string $guid = null): CometJobEventOutcome
    {
        return $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, self::T0 + $after, $guid);
    }

    private function succeeds(int $after, ?string $guid = null): CometJobEventOutcome
    {
        return $this->send(\Comet\Def::JOB_STATUS_STOP_SUCCESS, self::T0 + $after, $guid);
    }

    private function keyFor(?Client $client): string
    {
        return self::KEY.':client:'.($client?->id ?? 'none');
    }

    private function second(?Client $client): Alert
    {
        return Alert::where('source_alert_id', $this->keyFor($client))->sole();
    }

    private function lines(string $level, string $needle): array
    {
        return array_values(array_filter($this->logged, fn ($l) => $l['level'] === $level && str_contains($l['message'], $needle)));
    }

    private function linesAtAnyLevel(string $needle): array
    {
        return array_values(array_filter($this->logged, fn ($l) => str_contains($l['message'], $needle)));
    }

    /** Every key that a logged line names. */
    private function loggedKeys(): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($l) => $l['context']['source_alert_id'] ?? null, $this->logged))));
    }

    private function secondAlertWarnings(): array
    {
        return $this->linesAtAnyLevel('second alert');
    }

    private function notKnownLines(): array
    {
        return $this->linesAtAnyLevel('No live device has this Comet number');
    }

    private function assertGoesTo(CometJobDisposition $disposition, ?Alert $alert, CometJobEventOutcome $outcome): void
    {
        $this->assertSame([$disposition, $alert?->id], [$outcome->disposition, $outcome->alert?->id]);
    }

    /** A failure makes a second alert for the client, a refire and a success stay on it, and $first never changes. */
    private function assertSeriesRunsOnSecondAlert(Alert $first, ?Client $client, Asset $device): void
    {
        $before = $this->row($first);

        $this->assertGoesTo(CometJobDisposition::NoOpenAlert, null, $this->succeeds(50));
        $this->assertSame(1, Alert::count());

        $created = $this->fails(100);
        $this->assertSame($this->keyFor($client), $created->alert?->source_alert_id);
        $second = $this->second($client);
        $this->assertGoesTo(CometJobDisposition::AlertCreated, $second, $created);
        $this->assertSame([$client?->id, $device->id, AlertStatus::Active, 0], [$second->client_id, $second->asset_id, $second->status, (int) $second->fresh()->refired_count]);
        $this->assertSame(self::HOST, $second->hostname);
        $this->assertSame(self::T0 + 100, $second->metadata['last_event_time']);

        $this->assertGoesTo(CometJobDisposition::AlertRefired, $second, $this->fails(200));
        $this->assertGoesTo(CometJobDisposition::AlertResolved, $second, $this->succeeds(300));
        $this->assertSame(AlertStatus::Resolved, $second->fresh()->status);
        $this->assertGoesTo(CometJobDisposition::AlertReopened, $second, $this->fails(400));

        $this->assertSame($before, $this->row($first));
        $this->assertSame(2, Alert::count());
    }

    /** A failure updates $first and a success resolves it; no second alert. */
    private function assertSeriesRunsOnFirstAlert(Alert $first): void
    {
        $clientId = $first->client_id;

        $this->assertGoesTo(CometJobDisposition::AlertRefired, $first, $this->fails(100));
        $this->assertSame([4, $clientId], [(int) $first->fresh()->refired_count, $first->fresh()->client_id]);
        $this->assertSame(self::T0 + 100, $first->fresh()->metadata['last_event_time']);
        $this->assertGoesTo(CometJobDisposition::AlertResolved, $first, $this->succeeds(200));
        $this->assertSame(AlertStatus::Resolved, $first->fresh()->status);
        $this->assertSame(1, Alert::count());
        $this->assertSame([], $this->secondAlertWarnings());
    }

    // -- the device is found, with another client or none ----------------------

    /** @return array<string, array{AlertStatus}> */
    public static function everyStatus(): array
    {
        return collect(AlertStatus::cases())->mapWithKeys(fn ($s) => [$s->value => [$s]])->all();
    }

    #[DataProvider('everyStatus')]
    public function test_a_failure_leaves_another_clients_alert_unchanged_and_makes_a_second_one(AlertStatus $status): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $device = $this->device($new);
        $first = $this->firstAlert($old, $device, $status);
        $before = $this->row($first);

        $outcome = $this->fails(100);

        $this->assertSame($before, $this->row($first));
        $this->assertGoesTo(CometJobDisposition::AlertCreated, $this->second($new), $outcome);
        $this->assertSame([$new->id, $device->id], [$outcome->alert->client_id, $outcome->alert->asset_id]);
        $this->assertSame(2, Alert::count());
    }

    public function test_a_success_resolves_the_new_clients_alert_and_not_the_old_clients(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $first = $this->firstAlert($old, $this->device($new));
        $before = $this->row($first);
        $this->fails(100);

        $this->assertGoesTo(CometJobDisposition::AlertResolved, $this->second($new), $this->succeeds(200));

        $this->assertSame($before, $this->row($first));
        $this->assertSame(AlertStatus::Active, $first->fresh()->status);
        $this->assertSame(AlertStatus::Resolved, $this->second($new)->status);
    }

    #[DataProvider('everyStatus')]
    public function test_a_success_with_no_second_alert_changes_nothing(AlertStatus $status): void
    {
        $first = $this->firstAlert($this->client(), $this->device($this->client()), $status);
        $before = $this->row($first);

        $this->assertGoesTo(CometJobDisposition::NoOpenAlert, null, $this->succeeds(100));

        $this->assertSame($before, $this->row($first));
        $this->assertSame(1, Alert::count());
        $this->assertSame([], $this->secondAlertWarnings());
    }

    public function test_a_found_device_with_no_client_uses_the_none_alert(): void
    {
        $device = $this->device(null);
        $first = $this->firstAlert($this->client(), $device);

        $this->assertSeriesRunsOnSecondAlert($first, null, $device);
        $this->assertSame([], $this->notKnownLines(), 'A device that is found is not "not known"');
    }

    public function test_a_second_failure_after_the_move_updates_the_second_alert(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $device = $this->device($new);

        $this->assertSeriesRunsOnSecondAlert($this->firstAlert($old, $device), $new, $device);
    }

    public function test_each_later_client_gets_its_own_alert_and_a_device_that_moves_back_uses_the_first(): void
    {
        [$a, $b, $c] = [$this->client(), $this->client(), $this->client()];
        $device = $this->device($a);
        $this->fails(0);
        $first = Alert::sole();
        $this->assertSame(self::KEY, $first->source_alert_id);

        $device->update(['client_id' => $b->id]);
        $this->fails(100);
        $device->update(['client_id' => $c->id]);
        $created = $this->fails(200);
        $this->assertGoesTo(CometJobDisposition::AlertCreated, $this->second($c), $created);
        $others = [$this->row($this->second($b)), $this->row($this->second($c))];

        $device->update(['client_id' => $a->id]);
        $this->assertGoesTo(CometJobDisposition::AlertRefired, $first, $this->fails(300));
        $this->assertGoesTo(CometJobDisposition::AlertResolved, $first, $this->succeeds(400));

        $this->assertSame($others, [$this->row($this->second($b)), $this->row($this->second($c))]);
        $this->assertSame(3, Alert::count());
    }

    public function test_the_second_alert_is_still_used_when_the_first_one_has_lost_its_client(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $first = $this->firstAlert($old, $this->device($new));
        $this->fails(100);
        DB::table('alerts')->where('id', $first->id)->update(['client_id' => null]);
        $before = $this->row($first);
        $this->logged = [];

        $this->assertGoesTo(CometJobDisposition::AlertResolved, $this->second($new), $this->succeeds(200));
        $this->assertSame($before, $this->row($first));
        // The two clients are not compared here, so the text says nothing about them.
        $this->assertSame(
            [['warning', '[Comet Alert] Event written to a second alert of the series; the first alert is left unchanged']],
            array_map(fn (array $l): array => [$l['level'], $l['message']], $this->secondAlertWarnings()),
        );
    }

    public function test_the_second_alert_has_its_own_mark(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $first = $this->firstAlert($old, $this->device($new));
        $before = $this->row($first);

        // Older than the first alert's mark and with its job GUID: neither counts against the second alert.
        $this->assertSame(CometJobDisposition::AlertCreated, $this->fails(-500, 'first-guid')->disposition);
        $second = $this->second($new);
        $this->assertGoesTo(CometJobDisposition::AlertRefired, $second, $this->fails(-400, 'second-guid'));

        $after = $this->row($second);
        $this->logged = [];
        $this->assertGoesTo(CometJobDisposition::StaleIgnored, $second, $this->fails(-300, 'second-guid'));
        $this->assertGoesTo(CometJobDisposition::StaleIgnored, $second, $this->fails(-450));
        $this->assertGoesTo(CometJobDisposition::StaleIgnored, $second, $this->succeeds(-400));
        $this->assertSame($after, $this->row($second));
        $this->assertSame([], $this->secondAlertWarnings(), 'A refused event writes nothing');
        $this->assertSame($before, $this->row($first));
    }

    public function test_every_log_line_that_names_a_key_names_the_second_one(): void
    {
        $new = $this->client();
        $this->firstAlert($this->client(), $this->device($new));

        // Created, refused, updated, refused, resolved, refused, mark advanced, reopened.
        $steps = [
            'Alert created' => fn () => $this->fails(100),
            'Stale/replayed failure event ignored' => fn () => $this->fails(50),
            'Alert re-fired' => fn () => $this->fails(200),
            'Stale success rejected, alert stays open' => fn () => $this->succeeds(150),
            'Alert resolved on job success' => fn () => $this->succeeds(300),
            'Stale/replayed success ignored' => fn () => $this->succeeds(250),
            'Success for an already-resolved series' => fn () => $this->succeeds(400),
            'Resolved alert reopened by new failure' => fn () => $this->fails(500),
        ];
        foreach ($steps as $message => $event) {
            $this->logged = [];
            $event();
            $this->assertCount(1, $this->linesAtAnyLevel($message), $message);
            $this->assertSame([$this->keyFor($new)], $this->loggedKeys(), $message);
        }
    }

    // -- the device is found, and the first alert may be used --------------------

    public function test_the_same_client_and_none_on_both_sides_use_the_first_alert(): void
    {
        foreach ([$this->client(), null] as $client) {
            $device = $this->device($client);
            $first = $this->firstAlert($client, $device);
            $this->assertSeriesRunsOnFirstAlert($first);
            $first->delete();
            $device->forceDelete();
        }
    }

    public function test_an_alert_with_no_client_is_used_by_a_device_that_has_one(): void
    {
        $this->assertSeriesRunsOnFirstAlert($this->firstAlert(null, $this->device($this->client())));
    }

    // -- no live device has the Comet number --------------------------------------

    public function test_not_known_with_no_alert_is_a_first_failure_as_before(): void
    {
        $this->assertGoesTo(CometJobDisposition::NoOpenAlert, null, $this->succeeds(0));
        $this->assertSame(CometJobDisposition::AlertCreated, $this->fails(100)->disposition);

        $alert = Alert::sole();
        $this->assertSame([self::KEY, null, null, self::USER], [$alert->source_alert_id, $alert->client_id, $alert->asset_id, $alert->hostname]);
        $this->assertSame([], $this->notKnownLines());
    }

    public function test_not_known_and_an_alert_with_no_client_use_the_first_alert(): void
    {
        // Linked to a device that has a client: an alert with none still conflicts with nothing.
        $this->assertSeriesRunsOnFirstAlert($this->firstAlert(null, $this->device($this->client(), null)));
        $this->assertSame([], $this->notKnownLines());
    }

    public function test_not_known_and_an_alert_with_no_device_link_use_the_first_alert_with_one_info_line_each(): void
    {
        $first = $this->firstAlert($this->client());

        $this->fails(50);
        $lines = $this->notKnownLines();
        $this->assertCount(1, $lines);
        $this->assertSame('info', $lines[0]['level']);
        $this->assertSame(['alert_id' => $first->id, 'alert_client_id' => $first->client_id], $lines[0]['context']);
        $this->assertSame([], $this->linesAtAnyLevel('No client match for device'));
        $this->logged = [];
        DB::table('alerts')->where('id', $first->id)->update(['refired_count' => 3]);

        $this->assertSeriesRunsOnFirstAlert($first);
        $this->assertSame(['info', 'info'], array_column($this->notKnownLines(), 'level'), 'One line for the failure and one for the success');
    }

    public function test_not_known_and_a_linked_device_with_the_same_client_use_the_first_alert(): void
    {
        $client = $this->client();

        $this->assertSeriesRunsOnFirstAlert($this->firstAlert($client, $this->device($client, null)));
        $this->assertSame(['info', 'info'], array_column($this->notKnownLines(), 'level'));
    }

    public function test_not_known_and_a_linked_device_with_another_client_use_a_second_alert(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $device = $this->device($new, null);

        $this->assertSeriesRunsOnSecondAlert($this->firstAlert($old, $device), $new, $device);
        $this->assertSame([], $this->notKnownLines());
    }

    public function test_not_known_and_a_linked_device_with_no_client_use_the_none_alert(): void
    {
        $device = $this->device(null, null);

        $this->assertSeriesRunsOnSecondAlert($this->firstAlert($this->client(), $device), null, $device);
    }

    public function test_a_retired_device_counts_as_not_known(): void
    {
        // Retired, with the Comet number and with another client: found by neither lookup.
        $device = $this->device($this->client());
        $first = $this->firstAlert($this->client(), $device);
        $device->delete();

        $this->assertSeriesRunsOnFirstAlert($first);
        $this->assertSame(['info', 'info'], array_column($this->notKnownLines(), 'level'));
    }

    public function test_the_device_with_the_comet_number_decides_before_the_linked_one(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $linked = $this->device($this->client(), null);
        $first = $this->firstAlert($old, $linked);
        $found = $this->device($new);

        $this->assertSeriesRunsOnSecondAlert($first, $new, $found);
    }

    // -- the warning ---------------------------------------------------------------

    /** @return array<string, array{bool}> */
    public static function newClientOrNone(): array
    {
        return ['another client' => [true], 'no client' => [false]];
    }

    #[DataProvider('newClientOrNone')]
    public function test_each_write_to_a_second_alert_gives_one_warning_with_numbers_only(bool $hasClient): void
    {
        $new = $hasClient ? $this->client() : null;
        $first = $this->firstAlert($this->client(), $this->device($new));

        // Created, updated, resolved, mark advanced on the resolved one, reopened.
        foreach ([fn () => $this->fails(100), fn () => $this->fails(200), fn () => $this->succeeds(300), fn () => $this->succeeds(400), fn () => $this->fails(500)] as $event) {
            $this->logged = [];
            $event();
            $warnings = $this->lines('warning', '');
            $this->assertCount(1, $warnings);
            $this->assertSame([
                'alert_id' => $first->id, 'alert_client_id' => $first->client_id, 'incoming_client_id' => $new?->id,
            ], $warnings[0]['context']);
            foreach ([self::HOST, self::USER, 'dev-1', 'item-1', 'First title', 'first text', 'FIRST-HOST'] as $private) {
                $this->assertStringNotContainsString($private, $warnings[0]['message']);
            }
        }
    }

    public function test_a_write_to_the_first_alert_succeeds_and_gives_no_warning(): void
    {
        $this->device($this->client());
        $answers = [];

        // Created, updated, resolved, mark advanced on the resolved one, reopened.
        foreach ([[100, false], [200, false], [300, true], [400, true], [500, false]] as [$after, $success]) {
            $answers[] = $this->byWebhook($success ? \Comet\Def::JOB_STATUS_STOP_SUCCESS : \Comet\Def::JOB_STATUS_FAILED_ERROR, $after);
        }

        $this->assertSame([
            [200, 'alert_created'], [200, 'alert_refired'], [200, 'alert_resolved'], [200, 'no_open_alert'], [200, 'alert_reopened'],
        ], $answers);
        $this->assertSame([], $this->secondAlertWarnings());
        $this->assertSame([self::KEY], Alert::pluck('source_alert_id')->all());
    }

    // -- locks, order and retry -----------------------------------------------------

    /** @return array<string, array{int}> */
    public static function failureAndSuccess(): array
    {
        return ['failure' => [\Comet\Def::JOB_STATUS_FAILED_ERROR], 'success' => [\Comet\Def::JOB_STATUS_STOP_SUCCESS]];
    }

    #[DataProvider('failureAndSuccess')]
    public function test_the_first_alert_is_read_before_the_devices_and_the_second_key(int $status): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $this->firstAlert($old, $this->device($new, null));
        // The queries of the transaction that reads the series, from its first one on.
        $queries = [];
        Event::listen(TransactionBeginning::class, function () use (&$queries): void {
            if (! in_array(['comet', self::KEY], array_column($queries, 1), true)) {
                $queries = [];
            }
        });
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = [str_replace(['"', '`'], '', $query->sql), $query->bindings];
        });

        $this->send($status, self::T0 + 100);

        $this->assertStringStartsWith('select * from alerts', $queries[0][0]);
        $this->assertSame(['comet', self::KEY], $queries[0][1]);
        $this->assertStringStartsWith('select * from assets where comet_device_id', $queries[1][0]);
        $this->assertStringStartsWith('select * from assets where assets.id', $queries[2][0]);
        $this->assertStringStartsWith('select * from alerts', $queries[3][0]);
        $this->assertSame(['comet', $this->keyFor($new)], $queries[3][1]);
        // SQLite has no FOR UPDATE; the device rows are never locked.
        $locks = DB::getDriverName() === 'mariadb';
        $this->assertSame([$locks, false, false, $locks], array_map(fn ($q) => str_ends_with($q[0], 'for update'), array_slice($queries, 0, 4)));
    }

    /** @return array<string, array{int, bool}> */
    public static function failureAndSuccessFoundAndLinked(): array
    {
        [$failure, $success] = [\Comet\Def::JOB_STATUS_FAILED_ERROR, \Comet\Def::JOB_STATUS_STOP_SUCCESS];

        return [
            'failure, found' => [$failure, true], 'success, found' => [$success, true],
            'failure, linked' => [$failure, false], 'success, linked' => [$success, false],
        ];
    }

    #[DataProvider('failureAndSuccessFoundAndLinked')]
    public function test_a_client_that_changes_after_the_lock_and_before_the_device_is_read_is_the_one_used(int $status, bool $found): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $device = $this->device($old, $found ? 'dev-1' : null);
        $first = $this->firstAlert($old, $device);
        $before = $this->row($first);
        $moved = false;
        DB::listen(function ($query) use (&$moved, $device, $new): void {
            if (! $moved && in_array(self::KEY, $query->bindings, true)) {
                $moved = true;
                DB::table('assets')->where('id', $device->id)->update(['client_id' => $new->id]);
            }
        });

        $outcome = $this->send($status, self::T0 + 100);

        $this->assertTrue($moved);
        $this->assertSame($before, $this->row($first));
        $this->assertSame($status === \Comet\Def::JOB_STATUS_FAILED_ERROR ? $new->id : null, $outcome->alert?->client_id);
    }

    public function test_a_failed_insert_of_the_second_alert_is_retried_once(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        $first = $this->firstAlert($old, $this->device($new));
        $before = $this->row($first);
        $tries = 0;
        Alert::creating(function () use (&$tries): void {
            if (++$tries === 1) {
                throw new QueryException('test', 'insert', [], new \PDOException('Duplicate entry'));
            }
        });

        // Through the webhook: without the new try the answer is a 500.
        $answer = $this->byWebhook(\Comet\Def::JOB_STATUS_FAILED_ERROR, 100);

        $this->assertSame([[200, 'alert_created'], 2], [$answer, $tries]);
        $this->assertSame([$new->id, self::T0 + 100], [$this->second($new)->client_id, $this->second($new)->metadata['last_event_time']]);
        $this->assertSame($before, $this->row($first));
        $this->assertSame(2, Alert::count());
    }

    // -- the key ----------------------------------------------------------------------

    public function test_the_longest_realistic_key_fits_the_column(): void
    {
        [$old, $new] = [$this->client(), $this->client()];
        // 40 + 36 + 36 and the separators: a plain key of 121 characters.
        $ids = [str_repeat('d', 40), str_repeat('a', 36), str_repeat('b', 36)];
        $device = $this->device($old, $ids[0]);
        $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, self::T0, null, $ids);
        $plain = Alert::sole()->source_alert_id;
        $this->assertSame(121, strlen($plain));
        $device->update(['client_id' => $new->id]);

        $second = $this->send(\Comet\Def::JOB_STATUS_FAILED_ERROR, self::T0 + 100, null, $ids)->alert;
        $this->assertSame($plain.':client:'.$new->id, $second->fresh()->source_alert_id);

        // With the largest client number PHP can hold.
        $longest = CometJobCodes::clientSeriesKey($plain, PHP_INT_MAX);
        $this->assertSame(148, strlen($longest));
        DB::table('alerts')->where('id', $second->id)->update(['source_alert_id' => $longest]);
        $this->assertSame($longest, $second->fresh()->source_alert_id);
    }
}
