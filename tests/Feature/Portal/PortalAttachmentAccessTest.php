<?php

namespace Tests\Feature\Portal;

use App\Enums\NoteType;
use App\Enums\PersonType;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Which ticket files a signed-in portal person can open. */
class PortalAttachmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Person $owner;

    private Ticket $ticket;

    private User $staff;

    private int $people = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        Setting::setValue('portal_enabled', '1');
        $this->client = Client::factory()->create();
        $this->owner = $this->person($this->client);
        $this->staff = User::factory()->create();
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'contact_id' => $this->owner->id]);
    }

    private function person(Client $client, bool $companyWide = false): Person
    {
        $n = ++$this->people;

        return Person::create([
            'client_id' => $client->id, 'first_name' => "Person{$n}", 'last_name' => 'Synthetic',
            'email' => "person{$n}@example.test", 'person_type' => PersonType::User, 'is_active' => true,
            'portal_enabled' => true, 'company_wide_access' => $companyWide, 'password' => 'synthetic',
        ]);
    }

    private function note(bool $private = false, NoteType $type = NoteType::Note, string $body = 'text', ?User $author = null): TicketNote
    {
        return TicketNote::create([
            'ticket_id' => $this->ticket->id, 'body' => $body, 'is_private' => $private, 'note_type' => $type,
            'noted_at' => now(), 'author_name' => 'Synthetic', 'author_id' => $author?->id,
        ]);
    }

    private function file(Ticket|TicketNote $on, string $name = 'image001.png', ?User $uploader = null): Attachment
    {
        $path = 'attachments/'.uniqid().'/'.$name;
        Storage::disk('local')->put($path, 'synthetic bytes');

        return Attachment::create([
            'filename' => $name, 'original_filename' => $name, 'mime_type' => 'image/png', 'size_bytes' => 15,
            'storage_path' => $path, 'attachable_type' => $on::class, 'attachable_id' => $on->id,
            'uploaded_by' => $uploader?->id,
        ]);
    }

    private function answer(Attachment $file, ?Person $as = null): int
    {
        return $this->as($as)->get(route('portal.attachments.show', [$file->id, $file->filename]))->baseResponse->getStatusCode();
    }

    private function as(?Person $person): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($person ?? $this->owner, 'portal');
    }

    public function test_a_file_opens_only_when_the_portal_shows_its_note(): void
    {
        $intake = $this->note();
        // Written past the observer, which marks such a note private: the intake rule is tested alone.
        TicketNote::whereKey($intake->id)->toBase()->update(['contact_intake_origin' => true, 'is_private' => false]);
        $deleted = $this->note();
        $deletedFile = $this->file($deleted);
        $deleted->delete();

        $this->assertSame([
            'visible' => 200, 'private' => 404, 'system' => 404, 'unverified intake' => 404, 'deleted' => 404,
        ], [
            'visible' => $this->answer($this->file($this->note())),
            'private' => $this->answer($this->file($this->note(private: true))),
            'system' => $this->answer($this->file($this->note(type: NoteType::StatusChange))),
            'unverified intake' => $this->answer($this->file($intake)),
            'deleted' => $this->answer($deletedFile),
        ]);

        TicketNote::whereKey($intake->id)->toBase()->update(['contact_intake_verified_at' => now()]);
        $this->assertSame(200, $this->answer($intake->attachments()->first()));
    }

    public function test_a_visible_note_with_the_address_does_not_open_a_private_notes_file(): void
    {
        $file = $this->file($this->note(private: true));
        $this->note(body: "![x](/attachments/{$file->id}/{$file->filename})", author: $this->staff);

        $this->assertSame(404, $this->answer($file));
    }

    public function test_a_file_opens_only_for_a_person_who_may_see_the_ticket(): void
    {
        $files = ['note' => $this->file($this->note()), 'ticket' => $this->file($this->ticket)];
        $colleague = $this->person($this->client);
        $companyWide = $this->person($this->client, companyWide: true);
        $otherClient = $this->person(Client::factory()->create(), companyWide: true);

        foreach ($files as $on => $file) {
            $this->assertSame(200, $this->answer($file), "{$on} file, the ticket's own person");
            $this->assertSame(200, $this->answer($file, $companyWide), "{$on} file, colleague with company-wide access");
            $this->assertSame(404, $this->answer($file, $colleague), "{$on} file, colleague without access to the ticket");
            $this->assertSame(404, $this->answer($file, $otherClient), "{$on} file, person of another client");
        }

        $this->ticket->forceFill(['contact_intake_origin' => true])->save();
        $this->assertSame(404, $this->answer($files['ticket']), 'file of an unverified intake ticket');
    }

    public function test_a_refused_file_answers_like_one_that_does_not_exist(): void
    {
        $file = $this->file($this->note(private: true));
        config(['app.debug' => false]);

        foreach (['get', 'getJson'] as $method) {
            $refused = $this->as(null)->{$method}(route('portal.attachments.show', [$file->id, $file->filename]));
            $missing = $this->as(null)->{$method}(route('portal.attachments.show', [$file->id + 1000, $file->filename]));
            $wrongName = $this->as(null)->{$method}(route('portal.attachments.show', [$file->id, 'other.png']));

            $this->assertSame([404, 404, 404], [$refused->getStatusCode(), $missing->getStatusCode(), $wrongName->getStatusCode()]);
            $this->assertSame($missing->getContent(), $refused->getContent(), $method);
            $this->assertSame($missing->getContent(), $wrongName->getContent(), $method);
        }
    }

    public function test_a_staff_upload_left_on_the_ticket_opens_only_through_a_visible_staff_note(): void
    {
        $names = ['named nowhere', 'visible note', 'private note', 'visible and private note', 'deleted note',
            'client note', 'client note staff edited', 'only in the html', 'description', 'other ticket', 'longer id'];
        $files = [];
        foreach ($names as $name) {
            $files[$name] = $this->file($this->ticket, 'staff.png', $this->staff);
        }
        $address = fn (string $name): string => "![x](/attachments/{$files[$name]->id}/staff.png)";

        $this->note(body: $address('visible note').$address('visible and private note'), author: $this->staff);
        $this->note(private: true, body: $address('private note').$address('visible and private note'), author: $this->staff);
        $this->note(body: $address('deleted note'), author: $this->staff)->delete();
        $this->note(body: $address('client note'));
        $this->note(body: $address('client note staff edited'))->update(['edited_by' => $this->staff->id, 'edited_at' => now()]);
        $this->note(author: $this->staff)->update(['body_html' => "<img src=\"/attachments/{$files['only in the html']->id}/staff.png\">"]);
        $this->ticket->update(['description' => $address('description')]);
        $this->note(body: "/attachments/9{$files['longer id']->id}/x /attachments/{$files['longer id']->id}9/x", author: $this->staff);
        $elsewhere = $this->note(body: $address('other ticket'), author: $this->staff);
        $elsewhere->forceFill(['ticket_id' => Ticket::factory()->create(['client_id' => $this->client->id])->id])->save();

        $this->assertSame([
            'named nowhere' => 404, 'visible note' => 200, 'private note' => 404, 'visible and private note' => 200,
            'deleted note' => 404, 'client note' => 404, 'client note staff edited' => 200,
            'only in the html' => 200, 'description' => 404, 'other ticket' => 404, 'longer id' => 404,
        ], array_map(fn (Attachment $file): int => $this->answer($file), $files));
    }

    public function test_a_client_reply_takes_the_clients_own_upload_and_not_a_staff_upload(): void
    {
        $staffFile = $this->file($this->ticket, 'staff.png', $this->staff);
        $ownFile = $this->file($this->ticket, 'own.png');

        $this->as(null)->post(route('portal.tickets.reply', $this->ticket), [
            'body' => "/attachments/{$staffFile->id}/staff.png /portal/attachments/{$ownFile->id}/own.png",
        ])->assertRedirect();

        $this->assertSame(Ticket::class, $staffFile->fresh()->attachable_type);
        $this->assertSame(TicketNote::class, $ownFile->fresh()->attachable_type);
        $this->assertSame(404, $this->answer($staffFile));
        $this->assertSame(200, $this->answer($ownFile));
    }

    public function test_the_ticket_page_lists_only_files_that_open(): void
    {
        $this->ticket->update(['description' => 'Synthetic description']);
        $this->file($this->ticket, 'from-mail.png');
        $this->file($this->ticket, 'unsaved-draft.png', $this->staff);
        $this->file($this->note(private: true), 'private-note.png');

        $this->as(null)->get(route('portal.tickets.show', $this->ticket))->assertOk()
            ->assertSee('from-mail.png')
            ->assertDontSee('unsaved-draft.png')
            ->assertDontSee('private-note.png');
    }
}
