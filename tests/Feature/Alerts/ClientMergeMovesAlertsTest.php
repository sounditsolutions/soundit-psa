<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ClientService;
use App\Services\Comet\CometAlertService;
use App\Services\Comet\CometJobCodes;
use App\Services\TagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/** PSA-571: merging two clients moves the alerts of the removed one. */
class ClientMergeMovesAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const SERIES = 'dev-1:item-1:vault-1:backup';

    private Client $survivor;

    private Client $removed;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Bus::fake();
        $this->survivor = Client::factory()->create(['name' => 'Survivor Example']);
        $this->removed = Client::factory()->create(['name' => 'Removed Example']);
        $this->user = User::factory()->create();
    }

    private function alert(?Client $client, string $key, array $overrides = []): Alert
    {
        return Alert::create(array_merge([
            'client_id' => $client?->id,
            'source' => AlertSource::Comet,
            'source_alert_id' => $key,
            'severity' => AlertSeverity::Warning,
            'status' => AlertStatus::Active,
            'title' => "Title of {$key}",
            'message' => "Message of {$key}",
            'hostname' => 'EXAMPLE-01',
            'metadata' => ['key' => $key],
            'fired_at' => now()->subDay(),
        ], $overrides));
    }

    private function row(Alert $alert): array
    {
        return (array) DB::table('alerts')->where('id', $alert->id)->first();
    }

    private function key(int $clientId, string $series = self::SERIES): string
    {
        return CometJobCodes::clientSeriesKey($series, $clientId);
    }

    private function merge(): array
    {
        $this->travel(5)->minutes();

        return app(ClientService::class)->mergeClients($this->survivor, $this->removed, $this->user->id);
    }

    public function test_open_ticketed_and_resolved_alerts_move_and_nothing_else_in_them_changes(): void
    {
        $asset = Asset::factory()->create(['client_id' => $this->removed->id]);
        $ticket = Ticket::factory()->create(['client_id' => $this->removed->id]);
        $alerts = [
            $this->alert($this->removed, 'series-open', ['source' => AlertSource::Ninja, 'asset_id' => $asset->id]),
            $this->alert($this->removed, 'series-ack', ['source' => AlertSource::Ninja, 'status' => AlertStatus::Acknowledged]),
            $this->alert($this->removed, '4711', ['source' => AlertSource::Tactical, 'status' => AlertStatus::Ticketed, 'ticket_id' => $ticket->id]),
            $this->alert($this->removed, self::SERIES, ['status' => AlertStatus::Resolved, 'resolved_at' => now()]),
        ];
        $third = Client::factory()->create();
        $others = [$this->alert($third, 'of-third'), $this->alert(null, 'of-none'), $this->alert($this->survivor, 'of-survivor')];
        $before = array_map($this->row(...), $alerts);
        $othersBefore = array_map($this->row(...), $others);

        $counts = $this->merge();

        $this->assertSame(4, $counts['alerts']);
        $this->assertSame(
            array_map(fn ($row) => array_replace($row, ['client_id' => $this->survivor->id]), $before),
            array_map($this->row(...), $alerts),
        );
        $this->assertSame($othersBefore, array_map($this->row(...), $others));
        $this->assertSame($ticket->fresh()->client_id, $alerts[2]->fresh()->client_id);
        $this->assertFalse($alerts[0]->fresh()->deviceIsAtOtherClient());
        $this->assertStringContainsString('4 alerts', $this->survivor->fresh()->notes);
    }

    public function test_the_success_text_counts_the_alerts(): void
    {
        $this->alert($this->removed, 'one');

        $this->actingAs($this->user)
            ->post(route('clients.merge', $this->survivor), ['duplicate_id' => $this->removed->id])
            ->assertSessionHas('success', fn ($text) => str_contains($text, 'Moved') && str_contains($text, '1 alert.'));
        $this->assertStringContainsString('1 alert.', $this->survivor->fresh()->notes);
    }

    public function test_a_second_comet_key_is_renamed_when_the_survivors_key_is_free(): void
    {
        // An alert under a first key comes before it, by id and by key.
        $this->alert($this->removed, 'dev-1:item-1:vault-0:backup');
        $alert = $this->alert($this->removed, $this->key($this->removed->id));
        // The survivor's key of another series, and its key under another source, take nothing.
        $this->alert($this->survivor, $this->key($this->survivor->id, 'dev-1:item-1:vault-2:backup'));
        $this->alert($this->survivor, $this->key($this->survivor->id), ['source' => AlertSource::Tactical]);
        $before = $this->row($alert);

        $this->assertSame(2, $this->merge()['alerts']);

        $this->assertSame(array_replace($before, [
            'client_id' => $this->survivor->id,
            'source_alert_id' => $this->key($this->survivor->id),
        ]), $this->row($alert));
    }

    public function test_when_the_survivors_key_is_taken_both_rows_stay_and_the_moved_one_keeps_its_key(): void
    {
        $taken = $this->alert($this->survivor, $this->key($this->survivor->id));
        $moved = $this->alert($this->removed, $this->key($this->removed->id));
        // A later row is still looked at after one that keeps its key.
        $next = $this->alert($this->removed, $this->key($this->removed->id, 'dev-2:item-1:vault-1:backup'));
        [$takenBefore, $movedBefore] = [$this->row($taken), $this->row($moved)];

        $this->assertSame(2, $this->merge()['alerts']);

        $this->assertSame($takenBefore, $this->row($taken));
        $this->assertSame(array_replace($movedBefore, ['client_id' => $this->survivor->id]), $this->row($moved));
        $this->assertSame($this->key($this->survivor->id, 'dev-2:item-1:vault-1:backup'), $next->fresh()->source_alert_id);
    }

    // -- the next backup event after a merge ------------------------------------------

    /** A failed backup of the series, through the real service. Returns the alert it was written to. */
    private function backupFails(int $after): Alert
    {
        $job = new \Comet\BackupJobDetail;
        $job->GUID = "synthetic-guid-{$after}";
        $job->Username = 'example-backup-user';
        $job->DeviceID = 'dev-1';
        $job->SourceGUID = 'item-1';
        $job->DestinationGUID = 'vault-1';
        $job->Classification = \Comet\Def::JOB_CLASSIFICATION_BACKUP;
        $job->Status = \Comet\Def::JOB_STATUS_FAILED_ERROR;
        $job->StartTime = 1_760_000_000 + $after - 60;
        $job->EndTime = 1_760_000_000 + $after;

        return app(CometAlertService::class)->handleJobCompleted($job->toArray(false))->alert;
    }

    /** @return array{Asset, Alert, Alert} a device that left $first for the removed client, and the two alerts of its series */
    private function movedDeviceWithTwoAlerts(Client $first): array
    {
        Setting::setValue('comet_server_url', 'https://comet.example.test');
        Setting::setEncrypted('comet_admin_user', 'admin');
        Setting::setEncrypted('comet_admin_password', 'pw');
        $device = Asset::factory()->create(['client_id' => $first->id, 'comet_device_id' => 'dev-1']);
        $plain = $this->backupFails(100);
        $device->update(['client_id' => $this->removed->id]);
        $second = $this->backupFails(200);
        $this->assertSame([self::SERIES, $this->key($this->removed->id)], [$plain->source_alert_id, $second->source_alert_id]);

        return [$device, $plain, $second];
    }

    public function test_after_a_rename_the_next_event_goes_to_the_moved_alert(): void
    {
        [, $plain, $second] = $this->movedDeviceWithTwoAlerts(Client::factory()->create());
        $before = $this->row($plain);
        $this->merge();

        $this->assertSame($second->id, $this->backupFails(300)->id);
        $this->assertSame(1, $second->fresh()->refired_count);
        $this->assertSame($before, $this->row($plain));
        $this->assertSame(2, Alert::count());
    }

    public function test_after_a_collision_the_next_event_goes_to_the_survivors_own_alert(): void
    {
        [, , $second] = $this->movedDeviceWithTwoAlerts(Client::factory()->create());
        $own = $this->alert($this->survivor, $this->key($this->survivor->id));
        $this->merge();
        $before = $this->row($second);

        $this->assertSame($own->id, $this->backupFails(300)->id);
        $this->assertSame($before, $this->row($second));
    }

    /** The device had left the survivor for the removed client, so both alerts of the series are now the survivor's. */
    public function test_when_the_first_alert_is_the_survivors_the_next_event_goes_to_the_renamed_one(): void
    {
        [, $plain, $second] = $this->movedDeviceWithTwoAlerts($this->survivor);
        $before = $this->row($plain);
        $this->merge();

        $this->assertSame($second->id, $this->backupFails(300)->id);
        $this->assertSame($before, $this->row($plain));
        $this->assertSame([$this->survivor->id], Alert::distinct()->pluck('client_id')->all());
    }

    public function test_the_key_ending_is_matched_exactly(): void
    {
        $this->removed = Client::factory()->create(['id' => 71]);
        $keys = [
            $this->key(711),
            $this->key(171),
            self::SERIES.':client:71:more',
            self::SERIES.'client:71',
            self::SERIES,
            CometJobCodes::clientSeriesKey(self::SERIES, null),
        ];
        $alerts = array_map(fn ($key) => $this->alert($this->removed, $key), $keys);

        $this->assertSame(count($keys), $this->merge()['alerts']);

        $this->assertSame($keys, array_map(fn ($alert) => $alert->fresh()->source_alert_id, $alerts));
    }

    public function test_another_source_or_another_client_keeps_its_key(): void
    {
        $tactical = $this->alert($this->removed, $this->key($this->removed->id), ['source' => AlertSource::Tactical]);
        $third = $this->alert(Client::factory()->create(), $this->key($this->removed->id));
        $before = $this->row($third);

        $this->assertSame(1, $this->merge()['alerts']);

        $this->assertSame($this->key($this->removed->id), $tactical->fresh()->source_alert_id);
        $this->assertSame($before, $this->row($third));
    }

    public function test_a_failed_merge_moves_nothing(): void
    {
        $asset = Asset::factory()->create(['client_id' => $this->removed->id]);
        $alert = $this->alert($this->removed, $this->key($this->removed->id), ['asset_id' => $asset->id]);
        $before = $this->row($alert);
        $seen = null;
        // The tags are moved after the alerts.
        $this->mock(TagService::class, function (MockInterface $mock) use ($alert, &$seen): void {
            $mock->shouldReceive('moveAll')->once()->andReturnUsing(function () use ($alert, &$seen): never {
                $seen = $this->row($alert)['client_id'];
                throw new \RuntimeException('synthetic failure');
            });
        });

        try {
            $this->merge();
            $this->fail('The merge must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('synthetic failure', $e->getMessage());
        }

        $this->assertSame($this->survivor->id, $seen, 'The alert had been moved when the merge failed');
        $this->assertSame($before, $this->row($alert));
        $this->assertSame($this->removed->id, $asset->fresh()->client_id);
        $this->assertNotSoftDeleted('clients', ['id' => $this->removed->id]);
    }
}
