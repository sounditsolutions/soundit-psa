<?php

namespace Tests\Feature\Web;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\NoteType;
use App\Enums\WhoType;
use App\Models\Client;
use App\Models\Email;
use App\Models\PhoneCall;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Markdown editor's Preview shows cleaned HTML. The repo has no JavaScript test
 * runner, so these tests read the script on the rendered pages: which files load, in
 * which order, and that every editor renders its preview through the one shared function.
 */
class MarkdownEditorPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const LIBRARY = 'js/vendor/dompurify-3.5.2/purify.min.js';

    private const LIBRARY_SHA384 = 'Zde7GXYEqivtf6MDEdlJYlSvFw8HvMuFNe97MxA/ZaALvsMNSB/+vUheqcIZyTlL';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
    }

    public function test_create_ticket_from_an_email_cleans_the_preview(): void
    {
        $email = Email::create([
            'direction' => 'inbound', 'from_address' => 'sender@example.com', 'to_address' => 'support@example.com',
            'subject' => 'Printer', 'body_text' => 'The **printer** is offline.', 'received_at' => now(),
        ]);

        $html = $this->get(route('emails.create-ticket', $email))->assertOk()->assertSee('The **printer** is offline.')->getContent();

        $this->assertPreviewIsCleaned($html, 1);
    }

    public function test_edit_note_on_a_contact_form_ticket_cleans_the_preview(): void
    {
        $ticket = Ticket::factory()->create();
        $ticket->forceFill(['contact_intake_origin' => true])->save();
        $note = new TicketNote([
            'ticket_id' => $ticket->id, 'body' => 'Please **call** me.', 'note_type' => NoteType::Reply,
            'who_type' => WhoType::EndUser, 'author_name' => 'Web form (unverified)', 'is_private' => true, 'noted_at' => now(),
        ]);
        $note->forceFill(['contact_intake_origin' => true])->save();

        $html = $this->get(route('tickets.show', $ticket))->assertOk()->assertSee('id="editBody'.$note->id.'"', false)->getContent();

        $this->assertPreviewIsCleaned($html, 1);
    }

    public function test_create_ticket_from_a_call_cleans_the_preview(): void
    {
        $call = PhoneCall::create([
            'call_uuid' => 'preview-test', 'direction' => CallDirection::Inbound, 'from_number' => '+12065550199',
            'status' => CallStatus::Completed, 'started_at' => now(), 'call_summary' => 'The **printer** is offline.',
        ]);

        $html = $this->get(route('calls.create-ticket', $call))->assertOk()->assertSee('The **printer** is offline.')->getContent();

        $this->assertPreviewIsCleaned($html, 1);
    }

    public function test_the_client_page_cleans_the_preview_in_the_shared_and_its_own_editor_code(): void
    {
        $client = Client::factory()->create(['site_notes' => 'Rack in **room 2**.']);

        $html = $this->get(route('clients.show', $client))->assertOk()->assertSee('id="site_notes_editor"', false)->getContent();

        $this->assertPreviewIsCleaned($html, 2);
    }

    public function test_every_editor_in_the_source_uses_the_shared_preview(): void
    {
        $editors = 0;
        foreach ([resource_path('views'), public_path('js')] as $root) {
            foreach (File::allFiles($root) as $file) {
                if (str_contains($file->getPathname(), '/js/vendor/')) {
                    continue;
                }
                $editors += $this->assertEditorsUseTheSharedPreview($file->getContents(), $file->getRelativePathname());
            }
        }

        $this->assertSame(2, $editors);
    }

    public function test_the_cleaning_library_is_the_pinned_file_with_its_licences(): void
    {
        $file = public_path(self::LIBRARY);

        $this->assertFileExists($file);
        $this->assertSame(self::LIBRARY_SHA384, base64_encode(hash_file('sha384', $file, true)));
        $this->assertStringContainsString('@license DOMPurify 3.5.2 ', file_get_contents($file));
        $this->assertStringContainsString('Apache License', file_get_contents(dirname($file).'/LICENSE'));
        $this->assertStringContainsString('Mozilla Public License', file_get_contents(dirname($file).'/LICENSE-MPL'));
    }

    private function assertPreviewIsCleaned(string $html, int $constructorCalls): void
    {
        $tag = '~<script src="[^"]*/'.preg_quote(self::LIBRARY, '~').'"\s+integrity="sha384-'
            .preg_quote(self::LIBRARY_SHA384, '~').'" crossorigin="anonymous"></script>~';
        $this->assertSame(1, preg_match_all($tag, $html, $library, PREG_OFFSET_CAPTURE), 'The page must load the pinned cleaning library once.');
        $editor = strpos($html, 'easymde.min.js"></script>');
        $this->assertIsInt($editor, 'The page does not load the editor.');
        $this->assertLessThan($editor, $library[0][0][1], 'The cleaning library must load before the editor.');

        $this->assertSame($constructorCalls, $this->assertEditorsUseTheSharedPreview($html, 'the page'));
        $this->assertSharedPreviewFailsClosed($html);
    }

    /** @return int how many times the source calls the EasyMDE constructor */
    private function assertEditorsUseTheSharedPreview(string $source, string $where): int
    {
        $count = preg_match_all('~new\s+(?:window\.)?EasyMDE\b~', $source);
        preg_match_all('~new EasyMDE\(\{.*?\n\s*\}\);~s', $source, $editors);
        $this->assertCount($count, $editors[0], "An editor in $where could not be read.");
        foreach ($editors[0] as $editor) {
            $this->assertMatchesRegularExpression(
                '~previewRender: function\(text, preview\) \{\s*return window\.renderMarkdownPreview\(this\.parent, text, preview\);\s*\}~',
                $editor,
                "An editor in $where does not use the shared preview."
            );
        }

        // A second previewRender would win over the shared one, and a hook or a page-wide config would change the cleaning.
        $this->assertSame($count, substr_count($source, 'previewRender'), "previewRender is set more than once per editor in $where.");
        $this->assertDoesNotMatchRegularExpression('~\b(?:addHook|setConfig)\b~', $source, "The cleaning is changed in $where.");

        return $count;
    }

    private function assertSharedPreviewFailsClosed(string $html): void
    {
        $this->assertSame(1, preg_match('~window\.renderMarkdownPreview = function\(editor, text, preview\) \{(.*?)\n\};~s', $html, $match));
        $script = preg_replace('~\s+~', ' ', $match[1]);

        // Cleaning is the only use of the rendered HTML.
        $this->assertSame(1, substr_count($script, 'editor.markdown('));
        $this->assertStringContainsString('content = window.DOMPurify.sanitize(editor.markdown(text), { '
            ."ALLOWED_TAGS: ['p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 'del', 's', 'a', 'img', 'ul', 'ol', 'li', "
            ."'table', 'thead', 'tbody', 'tr', 'th', 'td', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'span', 'div'], "
            ."ALLOWED_ATTR: ['href', 'src', 'alt', 'title', 'width', 'height', 'align', 'start'], "
            .'ALLOW_DATA_ATTR: false, ALLOW_ARIA_ATTR: false, RETURN_DOM_FRAGMENT: true });', $script);

        // Every link opens in a new tab.
        $this->assertStringContainsString("content.querySelectorAll('a[href]').forEach(function(link) { link.target = '_blank'; link.rel = 'noopener noreferrer'; });", $script);

        // Without the library the text is shown as typed.
        $this->assertStringContainsString("try { if (!window.DOMPurify || !window.DOMPurify.isSupported) throw new Error('DOMPurify is not available');", $script);
        $this->assertMatchesRegularExpression("~catch \(err\) \{.*content = document\.createElement\('pre'\); content\.textContent = text; \} preview\.replaceChildren\(content\); return null;$~", $script);
        $this->assertDoesNotMatchRegularExpression('~innerHTML|outerHTML|insertAdjacentHTML|document\.write~', $script);
    }
}
