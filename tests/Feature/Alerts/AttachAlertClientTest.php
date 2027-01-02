<?php

namespace Tests\Feature\Alerts;

use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AlertService;
use App\Services\AlertTicketClientException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** "Attach to ticket" refuses an alert of a removed client, a deleted ticket and a ticket of another client (PSA-608). */
class AttachAlertClientTest extends TestCase
{
    use RefreshDatabase;
    use SendsAlertEvents;

    private const REMOVED = 'This alert belongs to a client that was removed. It was not attached.';

    private const OTHER = 'This ticket belongs to another client. The alert was not attached.';

    private const DELETED = 'This ticket was deleted. The alert was not attached.';

    private User $user;

    private Client $client;

    private Client $other;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $this->user = User::factory()->create();
        [$this->client, $this->other] = Client::factory()->count(2)->create()->all();
    }

    private function client(string $which): ?Client
    {
        return ['own' => $this->client, 'other' => $this->other, 'none' => null][$which];
    }

    /** Every row the action can write. */
    private function written(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->get()->map(fn ($row) => (array) $row)->all(),
            ['alerts' => 'alerts', 'tickets' => 'tickets', 'devices' => 'ticket_asset', 'notes' => 'ticket_notes'],
        );
    }

    /** @return array<string, array{string, bool, bool, string}> ticket client, alert client removed, ticket deleted, sentence */
    public static function refusals(): array
    {
        return [
            'removed client, its own ticket' => ['own', true, false, self::REMOVED],
            'removed client, ticket of another client' => ['other', true, false, self::REMOVED],
            'removed client, ticket with no client' => ['none', true, false, self::REMOVED],
            'ticket of another client' => ['other', false, false, self::OTHER],
            'deleted ticket' => ['own', false, true, self::DELETED],
            'deleted ticket of another client' => ['other', false, true, self::DELETED],
            'deleted ticket with no client' => ['none', false, true, self::DELETED],
            'removed client, its own deleted ticket' => ['own', true, true, self::REMOVED],
            'removed client, deleted ticket of another client' => ['other', true, true, self::REMOVED],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_alert_is_not_attached_and_staff_see_why(string $ticketOf, bool $removed, bool $ticketDeleted, string $sentence): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->client, $this->device($this->client));
        $ticket = Ticket::factory()->create(['client_id' => $this->client($ticketOf)?->id]);
        ! $removed ?: $this->client->delete();
        ! $ticketDeleted ?: $ticket->delete();
        $before = $this->written();
        $this->travel(5)->minutes();
        $page = route('alerts.index', ['severity' => 'error']);

        $this->actingAs($this->user)->from($page)->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])
            ->assertRedirect($page)->assertSessionHas('error', $sentence)->assertSessionMissing('success');

        $this->assertSame($before, $this->written());
        $this->get($page)->assertOk()->assertSee($sentence);
    }

    /** @return array<string, array{string}> ticket client */
    public static function deletedTickets(): array
    {
        return ['ticket of a client' => ['own'], 'ticket with no client' => ['none']];
    }

    #[DataProvider('deletedTickets')]
    public function test_an_alert_with_no_client_is_not_attached_to_a_deleted_ticket(string $ticketOf): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, null, $this->device(null));
        $ticket = Ticket::factory()->create(['client_id' => $this->client($ticketOf)?->id]);
        $ticket->delete();
        $before = $this->written();
        $this->travel(5)->minutes();

        $this->actingAs($this->user)->from(route('alerts.index'))->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])
            ->assertRedirect(route('alerts.index'))->assertSessionHas('error', self::DELETED)->assertSessionMissing('success');

        $this->assertSame($before, $this->written());
    }

    public function test_a_ticket_number_that_does_not_exist_is_refused_by_the_validation(): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->client, null);
        $before = $this->written();

        $this->actingAs($this->user)->from(route('alerts.index'))->post(route('alerts.attach-ticket', $alert), ['ticket_id' => 999999])
            ->assertRedirect(route('alerts.index'))->assertSessionHasErrors(['ticket_id' => 'The selected ticket id is invalid.']);

        $this->assertSame($before, $this->written());
    }

    /** @return array<string, array{string, string}> alert client, ticket client */
    public static function allowed(): array
    {
        return [
            'same client' => ['own', 'own'],
            'alert with no client' => ['none', 'own'],
            'ticket with no client' => ['own', 'none'],
            'no client on both' => ['none', 'none'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_the_same_client_or_none_is_attached_as_before(string $alertOf, string $ticketOf): void
    {
        $device = $this->device($this->client($alertOf));
        $alert = $this->storedAlert(AlertSource::Ninja, $this->client($alertOf), $device);
        $ticket = Ticket::factory()->create(['client_id' => $this->client($ticketOf)?->id]);

        $this->actingAs($this->user)->from(route('alerts.index'))->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])
            ->assertRedirect(route('alerts.index'))->assertSessionHas('success', "Alert attached to ticket #{$ticket->id}.")->assertSessionMissing('error');

        $alert->refresh();
        $this->assertSame([AlertStatus::Ticketed, $ticket->id, $this->client($alertOf)?->id], [$alert->status, $alert->ticket_id, $alert->client_id]);
        $this->assertSame([$device->id], $ticket->assets()->pluck('assets.id')->all());
        $this->assertStringContainsString(self::HOST, $ticket->notes()->sole()->body);
        $this->assertSame($this->client($ticketOf)?->id, $ticket->refresh()->client_id);
    }

    /** The copy in hand says the clients match; the stored alert has moved to another client. */
    public function test_the_stored_client_of_the_alert_decides_and_not_the_copy_in_hand(): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, $this->client, null);
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id]);
        Alert::whereKey($alert->id)->update(['client_id' => $this->other->id]);

        $refusal = null;
        try {
            app(AlertService::class)->attachToTicket($alert, $ticket->id, $this->user->id);
        } catch (\RuntimeException $e) {
            $refusal = [$e::class, $e->getMessage()];
        }

        $this->assertSame([AlertTicketClientException::class, "Alert {$alert->id} and ticket {$ticket->id} belong to different clients."], $refusal);
        $this->assertNull(Alert::sole()->ticket_id);
    }

    /** The alert's own client decides, not the one of its device. */
    public function test_an_alert_with_no_client_is_attached_when_the_client_of_its_device_is_removed(): void
    {
        $alert = $this->storedAlert(AlertSource::Ninja, null, $this->device($this->other));
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id]);
        $this->other->delete();

        $this->actingAs($this->user)->from(route('alerts.index'))->post(route('alerts.attach-ticket', $alert), ['ticket_id' => $ticket->id])
            ->assertSessionHas('success', "Alert attached to ticket #{$ticket->id}.")->assertSessionMissing('error');

        $this->assertSame($ticket->id, $alert->refresh()->ticket_id);
    }
}
