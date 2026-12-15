<?php

namespace Tests\Feature\Assistant;

use App\Enums\PersonType;
use App\Models\Client;
use App\Models\Person;
use App\Models\Ticket;
use App\Services\Assistant\AssistantToolExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * xjROXtak: get_ticket_detail carries contact_detail (id, name, email, notes,
 * is_active) on a client-scoped read, null when the ticket has no contact,
 * withheld on the unscoped staff read. All data synthetic.
 */
class TicketDetailContactObjectTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'synth.contact.xjrox@example.test';

    private const NOTES = 'SYNTH-NOTE-xjROX prefers a call before any change';

    private function contact(Client $client): Person
    {
        return Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Synth',
            'last_name' => 'Xjrox',
            'email' => self::EMAIL,
            'notes' => self::NOTES,
            'is_active' => true,
        ]);
    }

    public function test_scoped_read_returns_contact_detail_with_exact_keys_and_values(): void
    {
        $client = Client::factory()->create();
        $person = $this->contact($client);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id]);

        $out = (new AssistantToolExecutor(clientId: $client->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertArrayHasKey('contact_detail', $out);
        $this->assertSame([
            'id' => $person->id,
            'name' => $person->fullName,
            'email' => self::EMAIL,
            'notes' => self::NOTES,
            'is_active' => true,
        ], $out['contact_detail']);

        // The existing scalar and stub are unchanged.
        $this->assertSame($person->fullName, $out['contact']);
        $this->assertSame(['id' => $person->id, 'name' => $person->fullName], $out['related']['contact']);
    }

    public function test_unscoped_read_carries_no_contact_email_or_notes_anywhere(): void
    {
        $client = Client::factory()->create();
        $person = $this->contact($client);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id]);

        $out = (new AssistantToolExecutor)->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        // Positive control: the read itself succeeded.
        $this->assertSame($ticket->id, $out['id']);
        $this->assertArrayNotHasKey('contact_detail', $out);
        $json = json_encode($out);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString(self::NOTES, $json);
        $this->assertStringContainsString('contact_detail', $out['client_scoped_detail']);
    }

    public function test_other_clients_ticket_stays_not_found_through_a_scoped_executor(): void
    {
        $mine = Client::factory()->create();
        $theirs = Client::factory()->create();
        $person = $this->contact($theirs);
        $foreign = Ticket::factory()->create(['client_id' => $theirs->id, 'contact_id' => $person->id]);

        $executor = new AssistantToolExecutor(clientId: $mine->id);
        $out = $executor->execute('get_ticket_detail', ['ticket_id' => $foreign->id]);
        $unknown = $executor->execute('get_ticket_detail', ['ticket_id' => $foreign->id + 100000]);

        $this->assertSame(['error' => 'Ticket not found'], $unknown);
        $this->assertSame($unknown, $out);
        $json = json_encode($out);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString(self::NOTES, $json);
    }

    public function test_ticket_without_contact_gives_null_contact_detail(): void
    {
        $client = Client::factory()->create();
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => null]);

        $out = (new AssistantToolExecutor(clientId: $client->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertSame($ticket->id, $out['id']);
        $this->assertArrayHasKey('contact_detail', $out);
        $this->assertNull($out['contact_detail']);
    }
}
