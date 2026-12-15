<?php

namespace Tests\Feature\Assistant;

use App\Enums\PersonType;
use App\Models\Client;
use App\Models\Person;
use App\Models\Ticket;
use App\Services\Assistant\AssistantToolDefinitions;
use App\Services\Assistant\AssistantToolExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * xjROXtak: get_ticket_detail carries contact_detail (id, name, email, notes,
 * is_active) on a client-scoped read, null when the ticket has no contact,
 * when the contact is deleted, or when the contact is not this client's;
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

    public function test_contact_of_another_client_gives_null_contact_detail_and_no_email_or_notes(): void
    {
        // The ticket is the scoped client's, but its contact_id names a person
        // of another client (a moved contact, or any existing person accepted
        // by the ticket request rules). get_person would refuse that person.
        $mine = Client::factory()->create();
        $theirs = Client::factory()->create();
        $person = $this->contact($theirs);
        $ticket = Ticket::factory()->create(['client_id' => $mine->id, 'contact_id' => $person->id]);

        $out = (new AssistantToolExecutor(clientId: $mine->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertSame($ticket->id, $out['id']);
        $this->assertArrayHasKey('contact_detail', $out);
        $this->assertNull($out['contact_detail']);
        $json = json_encode($out);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString(self::NOTES, $json);
    }

    public function test_contact_with_null_client_gives_null_contact_detail(): void
    {
        // people.client_id is nullable (create_people_table :14); a contact on
        // no client is not this client's, so the fence refuses it.
        $client = Client::factory()->create();
        $person = $this->contact($client);
        $person->forceFill(['client_id' => null])->save();
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id]);

        $out = (new AssistantToolExecutor(clientId: $client->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertSame($ticket->id, $out['id']);
        $this->assertNull($person->fresh()->client_id);
        $this->assertArrayHasKey('contact_detail', $out);
        $this->assertNull($out['contact_detail']);
        $json = json_encode($out);
        $this->assertStringNotContainsString(self::EMAIL, $json);
        $this->assertStringNotContainsString(self::NOTES, $json);
    }

    public function test_inactive_contact_is_served_with_is_active_false_and_email_as_stored(): void
    {
        $client = Client::factory()->create();
        $person = $this->contact($client);
        $person->forceFill(['is_active' => false])->save();
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id]);

        $out = (new AssistantToolExecutor(clientId: $client->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertIsArray($out['contact_detail']);
        $this->assertSame($person->id, $out['contact_detail']['id']);
        $this->assertFalse($out['contact_detail']['is_active']);
        $this->assertSame(self::EMAIL, $out['contact_detail']['email']);
    }

    public function test_soft_deleted_contact_gives_null_contact_detail(): void
    {
        $client = Client::factory()->create();
        $person = $this->contact($client);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id]);
        $person->delete();

        $out = (new AssistantToolExecutor(clientId: $client->id))
            ->execute('get_ticket_detail', ['ticket_id' => $ticket->id]);

        $this->assertTrue($person->trashed());
        $this->assertSame($ticket->id, $out['id']);
        $this->assertArrayHasKey('contact_detail', $out);
        $this->assertNull($out['contact_detail']);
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

    public function test_description_says_what_is_active_copies_and_drops_the_offboarded_claim(): void
    {
        // get_ticket_detail is served from the general (no-client) tool set.
        $tools = array_column(AssistantToolDefinitions::getTools(false), null, 'name');
        $this->assertArrayHasKey('get_ticket_detail', $tools);
        $description = $tools['get_ticket_detail']['description'];

        $this->assertStringContainsString(
            "is_active false does not by itself mean the person has left: for a Microsoft 365-synced contact it copies the account's sign-in flag (false for an offboarded user, and also for a shared or resource mailbox), and it is also set false when the person is missing from a verified directory sync. Before writing to an inactive contact, check the notes and the ticket thread to see which it is.",
            $description
        );
        $this->assertStringNotContainsString('has been offboarded: do not write to them', $description);
    }
}
