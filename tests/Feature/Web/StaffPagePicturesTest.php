<?php

namespace Tests\Feature\Web;

use App\Enums\CallStatus;
use App\Enums\NoteType;
use App\Enums\PersonType;
use App\Enums\TranscriptionStatus;
use App\Enums\WhoType;
use App\Helpers\MarkdownRenderer;
use App\Models\AssistantConversation;
use App\Models\Client;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Services\ClientReportService;
use App\Services\EmailService;
use App\Services\Graph\GraphClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** Which pictures of a stored text a staff page loads. The rule itself: Tests\Unit\Helpers\StaffPagePicturesTest. */
class StaffPagePicturesTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Client $client;

    private Person $person;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Storage::fake('local');

        $this->staff = User::factory()->create()->refresh();
        $this->client = Client::factory()->create();
        $this->person = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User, 'first_name' => 'Sam',
            'last_name' => 'Sample', 'email' => 'sam@example.test', 'is_active' => true,
            'portal_enabled' => true, 'company_wide_access' => true,
        ]);
        $this->ticket = Ticket::factory()->create([
            'client_id' => $this->client->id, 'contact_id' => $this->person->id, 'description' => 'Printer offline.',
        ]);
    }

    // ── The ticket page ──

    /** @return array{0: string, 1: string} the stored HTML and what the ticket page shows for it */
    private function threePictures(): array
    {
        $outside = 'https://pictures.example.com/';
        $page = url('/tickets/'.$this->ticket->id);
        $link = fn (string $file, string $text) => '<a href="'.$outside.$file.'" target="_blank" rel="noopener noreferrer">'.$text.'</a>';

        return [
            '<p>Start <img src="'.$outside.'logo.png" alt="Outside logo" /> <img src="'.$outside.'open.gif?m=1" width="1" height="1" alt="" /> <img src="'.$page.'" alt="Own page" /> end</p>',
            '<p>Start '.$link('logo.png', 'Outside logo').' '.$link('open.gif?m=1', '[picture]').' Own page end</p>',
        ];
    }

    private function assertShowsThreePicturesAsText(string $page, string $shown): void
    {
        $this->assertStringContainsString($shown, $page);
        $this->assertDoesNotMatchRegularExpression('~(?<!href=")https://pictures\.example\.com~', $page);
        $this->assertStringNotContainsString('alt="Own page"', $page);
    }

    public function test_the_description_loads_no_other_picture(): void
    {
        [$stored, $shown] = $this->threePictures();
        $this->ticket->forceFill(['description_html' => $stored])->save();

        $this->assertShowsThreePicturesAsText($this->ticketPage(), $shown);
        $this->assertSame($stored, $this->ticket->fresh()->description_html);
    }

    public function test_a_note_loads_no_other_picture_and_stays_as_stored(): void
    {
        [$stored, $shown] = $this->threePictures();
        $note = $this->note(NoteType::Reply, $stored);

        $this->assertShowsThreePicturesAsText($this->ticketPage(), $shown);
        $this->assertSame($stored, $note->fresh()->getRawOriginal('body_html'));
        $this->assertSame($stored, $note->fresh()->rendered_body);
    }

    public function test_an_uploaded_attachment_still_shows(): void
    {
        foreach (['' => 'http://psa.example.test', '/desk' => 'http://psa.example.test/desk'] as $folder => $base) {
            // An install below a folder: the web server names the script with the folder.
            $this->withServerVariables(['SCRIPT_NAME' => $folder.'/index.php', 'SCRIPT_FILENAME' => '/srv/index.php']);
            $upload = $this->actingAs($this->staff)
                ->post($base.'/tickets/'.$this->ticket->id.'/attachments', ['file' => UploadedFile::fake()->image('Front desk (2).png', 4, 4)], ['Accept' => 'application/json'])
                ->assertOk();
            $this->assertStringStartsWith($base.'/attachments/', $upload->json('url'));

            $html = (string) MarkdownRenderer::render($upload->json('markdown'));
            $this->assertStringContainsString('<img src="'.$upload->json('url').'"', $html);
            $this->ticket->update(['description' => $upload->json('markdown')]);
            $note = $this->note(NoteType::Reply, $html);

            $page = $this->page($base.'/tickets/'.$this->ticket->id);
            $this->assertSame(2, substr_count($page, trim($html)), $base);
            $note->forceDelete();
        }
    }

    // ── Every place that prints such a text ──

    public function test_ticket_description_from_markdown(): void
    {
        $this->ticket->update(['description' => $this->markdown('description')]);
        $this->assertFiltered(['description'], $this->ticketPage());
    }

    public function test_ticket_resolution(): void
    {
        $this->ticket->forceFill(['resolution' => $this->markdown('resolution')])->save();
        $this->assertFiltered(['resolution'], $this->ticketPage());
    }

    public function test_ticket_call_summary_in_the_timeline_and_in_the_edit_form(): void
    {
        $this->phoneCall(['call_summary' => $this->markdown('summary')]);
        $this->assertFiltered(['summary', 'summary'], $this->ticketPage());
    }

    public function test_ticket_note(): void
    {
        $this->note(NoteType::Note, $this->html('note'));
        $this->assertFiltered(['note'], $this->ticketPage());
    }

    public function test_deleted_ticket_note(): void
    {
        $this->note(NoteType::Note, $this->html('deleted'))->delete();
        $page = $this->ticketPage();
        $this->assertStringContainsString('Note deleted', $page);
        $this->assertFiltered(['deleted'], $page);
    }

    public function test_ai_analysis_note(): void
    {
        $this->note(NoteType::AiTriage, $this->html('analysis'), str_repeat('Long text. ', 20));
        $page = $this->ticketPage();
        $this->assertStringContainsString('Show full analysis', $page);
        $this->assertFiltered(['analysis'], $page);
    }

    public function test_site_notes_card_on_the_ticket_page(): void
    {
        $this->siteNotes(str_repeat('Long text. ', 40));
        $this->assertFiltered(['site'], $this->ticketPage());
    }

    public function test_active_ai_chat_in_the_ticket_timeline(): void
    {
        $this->chat();
        Setting::setValue('assistant_enabled', '1');
        $page = $this->ticketPage();
        $this->assertStringContainsString('data-is-active="1"', $page);
        $this->assertFiltered(['chat'], $page);
    }

    public function test_earlier_ai_chat_in_the_ticket_timeline(): void
    {
        $this->chat();
        Setting::setValue('assistant_enabled', '0');
        $page = $this->ticketPage();
        $this->assertStringContainsString('data-is-active="0"', $page);
        $this->assertFiltered(['chat'], $page);
    }

    public function test_call_page(): void
    {
        $call = $this->phoneCall([
            'call_summary' => $this->markdown('summary'),
            'next_steps' => $this->markdown('steps'),
            'coaching_notes' => $this->markdown('coaching'),
        ]);
        $call->forceFill([
            'recording_url' => 'https://recordings.example.com/1.mp3', 'transcription' => 'Text',
            'transcription_status' => TranscriptionStatus::Completed,
        ])->save();
        $this->assertFiltered(['summary', 'steps', 'coaching'], $this->page(route('calls.show', $call)));
    }

    public function test_client_page_site_notes(): void
    {
        $this->siteNotes();
        $this->assertFiltered(['site'], $this->page(route('clients.show', $this->client)));
    }

    public function test_client_page_credentials_text(): void
    {
        $this->client->forceFill(['credentials' => $this->markdown('credentials')])->save();
        $this->assertFiltered(['credentials'], $this->page(route('clients.show', $this->client)));
    }

    public function test_weekly_report(): void
    {
        $this->partialMock(ClientReportService::class, fn ($mock) => $mock
            ->shouldReceive('generateRecommendations')->andReturn($this->markdown('report')));
        $this->assertFiltered(['report'], $this->page(route('clients.weekly-report', $this->client)));
    }

    // ── What stays as it was ──

    public function test_a_sent_mail_keeps_the_logo_of_the_signature(): void
    {
        Setting::setValue('graph_mailbox', 'sender@example.test');
        Setting::setValue('email_signature', "Test Tech\n\n".$this->markdown('signature'));
        $sent = null;
        $graph = Mockery::mock(GraphClient::class);
        $graph->shouldReceive('post')->once()->andReturnUsing(function (string $path, array $payload) use (&$sent) {
            $sent = $payload['message']['body']['content'];

            return [];
        });
        $this->app->instance(GraphClient::class, $graph);
        $note = $this->note(NoteType::Reply, $this->html('body'), $this->markdown('body'));

        app(EmailService::class)->sendTicketReplyNote($this->ticket, $note);

        foreach (['signature', 'body'] as $name) {
            $this->assertStringContainsString('<img src="https://pictures.example.com/'.$name.'.png" alt="Logo '.$name.'" />', (string) $sent);
        }
    }

    public function test_the_portal_ticket_page_is_unchanged(): void
    {
        $this->ticket->update(['description' => $this->markdown('description')]);
        $this->phoneCall(['call_summary' => $this->markdown('summary'), 'summary_is_public' => true]);
        $this->assertPortalShows(['description', 'summary']);

        $this->note(NoteType::Reply, $this->html('note'));
        $this->assertPortalShows(['summary', 'note']);
    }

    /** @param list<string> $names */
    private function assertPortalShows(array $names): void
    {
        Setting::setValue('portal_enabled', '1');
        auth()->guard('web')->logout();
        $page = (string) $this->actingAs($this->person, 'portal')->get(route('portal.tickets.show', $this->ticket))->assertOk()->getContent();
        foreach ($names as $name) {
            $this->assertStringContainsString('<img src="https://pictures.example.com/'.$name.'.png" alt="Logo '.$name.'" />', $page);
        }
    }

    // ── Made-up data ──

    private function markdown(string $name): string
    {
        return "![Logo $name](https://pictures.example.com/$name.png)";
    }

    private function html(string $name): string
    {
        return (string) MarkdownRenderer::render($this->markdown($name));
    }

    /** @param list<string> $names each picture is shown as a link this many times, and never as a picture */
    private function assertFiltered(array $names, string $page): void
    {
        foreach (array_count_values($names) as $name => $times) {
            $link = '<a href="https://pictures.example.com/'.$name.'.png" target="_blank" rel="noopener noreferrer">Logo '.$name.'</a>';
            $this->assertSame($times, substr_count($page, $link), $name);
        }
        $this->assertStringNotContainsString('src="https://pictures.example.com', $page);
    }

    private function page(string $address): string
    {
        return (string) $this->actingAs($this->staff)->get($address)->assertOk()->getContent();
    }

    private function ticketPage(): string
    {
        return $this->page(route('tickets.show', $this->ticket));
    }

    private function note(NoteType $type, string $html, string $body = 'Text'): TicketNote
    {
        $note = new TicketNote;
        $note->forceFill([
            'ticket_id' => $this->ticket->id, 'author_id' => $this->staff->id, 'author_name' => 'Test Tech',
            'who_type' => WhoType::Agent, 'note_type' => $type, 'is_private' => false, 'noted_at' => now(),
            'body' => $body, 'body_html' => $html,
        ])->save();

        return $note;
    }

    private function phoneCall(array $texts): PhoneCall
    {
        return PhoneCall::create($texts + [
            'call_uuid' => 'call-1', 'ticket_id' => $this->ticket->id, 'from_number' => '+15095550101',
            'to_number' => '+15095550202', 'status' => CallStatus::Completed, 'started_at' => now()->subHour(),
        ]);
    }

    private function siteNotes(string $before = ''): void
    {
        $this->client->forceFill([
            'site_notes' => $before.$this->markdown('site'),
            'site_notes_html' => '<p>'.$before.'</p>'.$this->html('site'),
        ])->save();
    }

    private function chat(): void
    {
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'test-key');
        AssistantConversation::create([
            'user_id' => $this->staff->id, 'context_type' => 'ticket', 'context_id' => $this->ticket->id,
        ])->messages()->create(['role' => 'assistant', 'content' => $this->markdown('chat')]);
    }
}
