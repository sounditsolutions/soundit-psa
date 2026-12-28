<?php

namespace Tests\Feature\Portal;

use App\Enums\CallStatus;
use App\Enums\NoteType;
use App\Enums\PersonType;
use App\Enums\WhoType;
use App\Models\Client;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The client's ticket page shows no picture from another address, and nothing in its place. The rule itself: PortalPicturesTest. */
class PortalOutsidePicturesTest extends TestCase
{
    use RefreshDatabase;

    /** What is stored: four pictures that go, a link the sender wrote, and an attachment of this site. */
    private const STORED = '<p>Start <img src="https://pictures.example.com/logo.png" alt="Logo one" />'
        .'<img src="//pictures.example.com/two.png" alt="Logo two" />'
        .'<img src="data:image/png;base64,AAAA" alt="Logo three" />'
        .'<a href="https://shop.example.com/"><img src="https://pictures.example.com/four.png" alt="Logo four" /></a>'
        .' <a href="https://example.com/help">Help page</a> <img src="/attachments/7/printer.png" alt="Printer" /> end</p>';

    private const SHOWN = '<p>Start  <a href="https://example.com/help">Help page</a> <img src="/attachments/7/printer.png" alt="Printer" /> end</p>';

    private Client $client;

    private Person $person;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::setValue('portal_enabled', '1');
        $this->client = Client::factory()->create();
        $this->person = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User, 'first_name' => 'Sam',
            'last_name' => 'Sample', 'email' => 'sam@example.test', 'is_active' => true, 'portal_enabled' => true,
        ]);
        $this->ticket = Ticket::factory()->create([
            'client_id' => $this->client->id, 'contact_id' => $this->person->id, 'description' => 'Printer offline.',
        ]);
    }

    private function note(string $html): TicketNote
    {
        $note = new TicketNote;
        $note->forceFill([
            'ticket_id' => $this->ticket->id, 'author_id' => User::factory()->create()->id, 'author_name' => 'Test Tech',
            'who_type' => WhoType::Agent, 'note_type' => NoteType::Reply, 'is_private' => false, 'noted_at' => now(),
            'body' => 'Text', 'body_html' => $html,
        ])->save();

        return $note;
    }

    private function page(): string
    {
        return (string) $this->actingAs($this->person, 'portal')
            ->get(route('portal.tickets.show', $this->ticket))->assertOk()->getContent();
    }

    private function assertNothingOfThePictures(string $page): void
    {
        foreach (['pictures.example.com', 'shop.example.com', 'base64,AAAA', 'Logo ', '[picture]'] as $part) {
            $this->assertStringNotContainsString($part, $page);
        }
    }

    public function test_a_note(): void
    {
        $note = $this->note(self::STORED);

        $page = $this->page();
        $this->assertStringContainsString('<div>'.self::SHOWN.'</div>', $page);
        $this->assertNothingOfThePictures($page);
        $this->assertSame(self::STORED, $note->fresh()->getRawOriginal('body_html'));
    }

    public function test_a_stored_description(): void
    {
        $this->ticket->forceFill(['description_html' => self::STORED])->save();

        $page = $this->page();
        $this->assertStringContainsString('<div class="note-body">'.self::SHOWN.'</div>', $page);
        $this->assertNothingOfThePictures($page);
        $this->assertSame(self::STORED, $this->ticket->fresh()->description_html);
    }

    public function test_a_description_and_a_call_summary_written_as_markdown(): void
    {
        $markdown = fn (string $word) => "$word ![Logo one](https://pictures.example.com/logo.png) [Help page](https://example.com/help)";
        $shown = fn (string $word) => "<p>$word  <a href=\"https://example.com/help\">Help page</a></p>";
        $this->ticket->update(['description' => $markdown('Described')]);
        PhoneCall::create([
            'call_uuid' => 'call-1', 'ticket_id' => $this->ticket->id, 'from_number' => '+15095550101',
            'to_number' => '+15095550202', 'status' => CallStatus::Completed, 'started_at' => now()->subHour(),
            'call_summary' => $markdown('Called'), 'summary_is_public' => true,
        ]);

        $page = $this->page();
        $this->assertStringContainsString($shown('Described'), $page);
        $this->assertStringContainsString($shown('Called'), $page);
        $this->assertNothingOfThePictures($page);
    }
}
