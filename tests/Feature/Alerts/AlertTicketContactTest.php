<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Ticket;
use App\Services\AlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A ticket made from an alert takes the device's primary user as its contact
 * only when that person belongs to the alert's client.
 */
class AlertTicketContactTest extends TestCase
{
    use RefreshDatabase;

    private int $key = 0;

    private function person(?Client $client): Person
    {
        return Person::create([
            'client_id' => $client?->id,
            'first_name' => 'Dana',
            'last_name' => 'Example',
            'email' => 'dana'.(++$this->key).'@example.test',
            'is_active' => true,
        ]);
    }

    private function device(?Client $client, ?Person $primary, ?Person $other = null): Asset
    {
        $asset = Asset::factory()->create(['client_id' => $client?->id]);
        if ($other) {
            $asset->users()->attach($other->id, ['is_primary' => false, 'assignment_source' => 'manual']);
        }
        if ($primary) {
            $asset->users()->attach($primary->id, ['is_primary' => true, 'assignment_source' => 'manual']);
        }

        return $asset;
    }

    private function alert(?Client $client, ?Asset $asset): Alert
    {
        return Alert::create([
            'client_id' => $client?->id,
            'asset_id' => $asset?->id,
            'source' => AlertSource::Ninja,
            'source_alert_id' => 'contact-test-'.(++$this->key),
            'severity' => AlertSeverity::Warning,
            'status' => AlertStatus::Active,
            'title' => 'Disk space low',
            'hostname' => 'EXAMPLE-PC-01',
            'fired_at' => now(),
        ]);
    }

    private function ticketFor(Alert $alert): Ticket
    {
        $ticket = app(AlertService::class)->createTicket($alert->fresh());

        $this->assertNotNull($ticket);
        $this->assertSame($alert->client_id, $ticket->fresh()->client_id);
        $this->assertSame(AlertStatus::Ticketed, $alert->fresh()->status);

        return $ticket->fresh();
    }

    public function test_a_primary_user_at_another_client_is_not_the_contact(): void
    {
        $old = Client::factory()->create();
        $new = Client::factory()->create();
        $asset = $this->device($new, $this->person($new));

        $this->assertNull($this->ticketFor($this->alert($old, $asset))->contact_id);
    }

    public function test_a_primary_user_who_moved_away_is_not_the_contact_though_the_device_stayed(): void
    {
        $client = Client::factory()->create();
        $asset = $this->device($client, $this->person(Client::factory()->create()));

        $this->assertNull($this->ticketFor($this->alert($client, $asset))->contact_id);
    }

    /** @return array<string, array{int, int}> */
    public static function otherClientIds(): array
    {
        return ['lower' => [40, 7], 'higher' => [7, 40], 'starts with the same digit' => [1, 12], 'the same, the other way' => [12, 1]];
    }

    #[DataProvider('otherClientIds')]
    public function test_only_the_same_client_number_is_a_match(int $alertClient, int $personClient): void
    {
        $client = Client::factory()->create(['id' => $alertClient]);
        $other = Client::factory()->create(['id' => $personClient]);

        $this->assertNull($this->ticketFor($this->alert($client, $this->device($client, $this->person($other))))->contact_id);
    }

    public function test_a_primary_user_at_the_alerts_client_is_the_contact(): void
    {
        $client = Client::factory()->create();
        $primary = $this->person($client);
        $asset = $this->device($client, $primary, $this->person($client));
        $first = $this->person($client);
        $second = $this->person($client);
        $shared = $this->device($client, $second, $first);

        $this->assertSame($second->id, $this->ticketFor($this->alert($client, $shared))->contact_id);
        $this->assertSame($primary->id, $this->ticketFor($this->alert($client, $asset))->contact_id);
    }

    public function test_the_persons_client_decides_not_the_devices(): void
    {
        $client = Client::factory()->create();
        $primary = $this->person($client);
        $asset = $this->device(Client::factory()->create(), $primary);

        $this->assertSame($primary->id, $this->ticketFor($this->alert($client, $asset))->contact_id);
    }

    public function test_an_alert_with_no_client_gets_no_contact(): void
    {
        $client = Client::factory()->create();
        $asset = $this->device($client, $this->person($client));

        $this->assertNull($this->ticketFor($this->alert(null, $asset))->contact_id);
    }

    public function test_no_client_on_either_side_is_not_a_match(): void
    {
        $asset = $this->device(null, $this->person(null));

        $this->assertNull($this->ticketFor($this->alert(null, $asset))->contact_id);
    }

    public function test_a_primary_user_with_no_client_is_not_the_contact(): void
    {
        $client = Client::factory()->create();
        $asset = $this->device($client, $this->person(null));

        $this->assertNull($this->ticketFor($this->alert($client, $asset))->contact_id);
    }

    public function test_bulk_ticketing_checks_each_alert_against_its_own_client(): void
    {
        $first = Client::factory()->create();
        $second = Client::factory()->create();
        $primary = $this->person($second);
        $asset = $this->device($second, $primary);
        $foreign = $this->alert($first, $asset);
        $own = $this->alert($second, $asset);

        $this->assertSame(
            ['created' => 2, 'client_removed' => 0],
            app(AlertService::class)->bulkCreateTickets([$foreign->id, $own->id]),
        );

        $this->assertNull($foreign->fresh()->ticket->contact_id);
        $this->assertSame($primary->id, $own->fresh()->ticket->contact_id);
    }

    /** @return array<string, array{bool, bool}> */
    public static function refusals(): array
    {
        return [
            'two clients' => [true, true],
            'an alert with no client' => [false, true],
            'a person with no client' => [true, false],
            'no client on either side' => [false, false],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_contact_writes_one_info_line_with_numbers_only(bool $alertHasClient, bool $personHasClient): void
    {
        $alertClient = $alertHasClient ? Client::factory()->create() : null;
        $personClient = $personHasClient ? Client::factory()->create() : null;
        $person = $this->person($personClient);
        $alert = $this->alert($alertClient, $this->device($personClient, $person));
        $lines = $this->captureContactLines();

        $this->ticketFor($alert);

        $this->assertSame([[
            'info',
            '[Alert] Device primary user not used as ticket contact',
            [
                'alert_id' => $alert->id,
                'alert_client_id' => $alertClient?->id,
                'person_id' => $person->id,
                'person_client_id' => $personClient?->id,
            ],
        ]], $lines->getArrayCopy());
    }

    public function test_no_line_is_written_for_a_kept_contact_or_a_device_with_no_primary_user(): void
    {
        $client = Client::factory()->create();
        $lines = $this->captureContactLines();

        $person = $this->person($client);
        $this->assertSame($person->id, $this->ticketFor($this->alert($client, $this->device($client, $person)))->contact_id);
        $this->assertNull($this->ticketFor($this->alert($client, $this->device($client, null)))->contact_id);
        $this->assertNull($this->ticketFor($this->alert($client, null))->contact_id);

        $this->assertSame([], $lines->getArrayCopy());
    }

    private function captureContactLines(): \ArrayObject
    {
        $lines = new \ArrayObject;
        Log::listen(function ($event) use ($lines) {
            if (str_contains($event->message, 'ticket contact')) {
                $lines[] = [$event->level, $event->message, $event->context];
            }
        });

        return $lines;
    }
}
