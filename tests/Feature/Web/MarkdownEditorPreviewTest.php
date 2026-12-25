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
use Illuminate\Support\Facades\Http;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The Markdown editor loads from the app's own files and its Preview shows cleaned HTML.
 * The repo has no JavaScript test runner, so no test here runs the preview. The tests read
 * text: the script on the rendered pages, and source files. They check which files load, in
 * which order, that every editor renders its preview through the one shared function, that
 * the function is the text below, line by line, which addresses its picture pattern accepts,
 * that nothing else in the views or in public/js outside its vendor folder names the cleaning
 * library, and that EasyMDE is checked for before it is used.
 */
class MarkdownEditorPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const LIBRARY = 'js/vendor/dompurify-3.5.2/purify.min.js';

    private const LIBRARY_SHA384 = 'Zde7GXYEqivtf6MDEdlJYlSvFw8HvMuFNe97MxA/ZaALvsMNSB/+vUheqcIZyTlL';

    /** The shared preview: from a line that is only its start to the next line that is only its end, with at least one line between. */
    private const SHARED_PREVIEW = '~^window\.renderMarkdownPreview = function\(editor, text, preview\) \{\n(.*?)\n\};$~ms';

    private const EDITOR_DIR = 'js/vendor/easymde-2.18.0';

    private const EDITOR_SCRIPT_SHA384 = 'KtB38COewxfrhJxoN2d+olxJAeT08LF8cVZ6DQ8Poqu89zIptqO6zAXoIxpGNWYE';

    private const EDITOR_STYLES_SHA384 = 'uqD/OYCNfagd1EgXMgl5QedTD5K+B3e9b8GYo/41t7+Serf7CBxvl+tU1gHd+qd1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
    }

    public function test_create_ticket_from_an_email_uses_the_shared_preview(): void
    {
        $email = Email::create([
            'direction' => 'inbound', 'from_address' => 'sender@example.com', 'to_address' => 'support@example.com',
            'subject' => 'Printer', 'body_text' => 'The **printer** is offline.', 'received_at' => now(),
        ]);

        $html = $this->get(route('emails.create-ticket', $email))->assertOk()->assertSee('The **printer** is offline.')->getContent();

        $this->assertPageUsesTheSharedPreview($html, 1);
    }

    public function test_edit_note_on_a_contact_form_ticket_uses_the_shared_preview(): void
    {
        $ticket = Ticket::factory()->create();
        $ticket->forceFill(['contact_intake_origin' => true])->save();
        $note = new TicketNote([
            'ticket_id' => $ticket->id, 'body' => 'Please **call** me.', 'note_type' => NoteType::Reply,
            'who_type' => WhoType::EndUser, 'author_name' => 'Web form (unverified)', 'is_private' => true, 'noted_at' => now(),
        ]);
        $note->forceFill(['contact_intake_origin' => true])->save();

        $html = $this->get(route('tickets.show', $ticket))->assertOk()->assertSee('id="editBody'.$note->id.'"', false)->getContent();

        $this->assertPageUsesTheSharedPreview($html, 1);
    }

    public function test_create_ticket_from_a_call_uses_the_shared_preview(): void
    {
        $call = PhoneCall::create([
            'call_uuid' => 'preview-test', 'direction' => CallDirection::Inbound, 'from_number' => '+12065550199',
            'status' => CallStatus::Completed, 'started_at' => now(), 'call_summary' => 'The **printer** is offline.',
        ]);

        $html = $this->get(route('calls.create-ticket', $call))->assertOk()->assertSee('The **printer** is offline.')->getContent();

        $this->assertPageUsesTheSharedPreview($html, 1);
    }

    public function test_the_client_page_uses_the_shared_preview_in_the_shared_and_its_own_editor_code(): void
    {
        $client = Client::factory()->create(['site_notes' => 'Rack in **room 2**.']);

        $html = $this->get(route('clients.show', $client))->assertOk()->assertSee('id="site_notes_editor"', false)->getContent();

        $this->assertPageUsesTheSharedPreview($html, 2);
    }

    public function test_every_editor_in_the_source_uses_the_shared_preview(): void
    {
        $editors = 0;
        $definitions = 0;
        $libraryTags = 0;
        $libraryTag = $this->libraryTag("{{ asset('".self::LIBRARY."') }}");
        foreach ($this->filesIn(resource_path('views'), public_path('js')) as $file) {
            $editors += $this->assertEditorsUseTheSharedPreview($file->getContents(), $file->getRelativePathname());
            $definitions += $this->assertNoOtherPreviewCode($file->getContents(), $file->getRelativePathname(), $libraryTag);
            $libraryTags += preg_match_all($libraryTag, $file->getContents());
        }

        $this->assertSame(2, $editors);
        $this->assertSame(1, $definitions, 'The shared preview must be defined once.');
        $this->assertSame(1, $libraryTags, 'The source must load the pinned cleaning library once.');
        // The source too, not only the pages: a Blade condition in the function may be false on the pages read here.
        $this->assertSharedPreviewIsTheExpectedText(file_get_contents(resource_path('views/components/markdown-editor.blade.php')), "@json(url('attachments').'/')");
    }

    /** The picture rule starts from the address the app gives its attachments, also below a folder. */
    public function test_the_preview_compares_pictures_with_the_apps_own_attachment_address(): void
    {
        $client = Client::factory()->create();

        foreach (['https://psa.example.com' => '', 'https://example.com/tools/psa' => '/tools/psa'] as $root => $folder) {
            $html = $this->withServerVariables(['SCRIPT_NAME' => "$folder/index.php", 'SCRIPT_FILENAME' => public_path('index.php')])
                ->get("$root/clients/{$client->id}")->assertOk()->getContent();

            $this->assertSame("$root/attachments/", $this->attachmentsAddress($html));
            $this->assertStringStartsWith($this->attachmentsAddress($html), route('attachments.show', [7, 'shot.png']));
            $this->assertSharedPreviewIsTheExpectedText($html, json_encode(url('attachments').'/', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT));
        }
    }

    /** The pattern reads what follows the attachments address, after the browser has resolved the whole address. */
    public function test_the_picture_pattern_accepts_only_a_number_and_one_file_name(): void
    {
        $html = $this->get(route('clients.show', Client::factory()->create()))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~ && (/\^.*\$/i)\.test\(resolved\.slice\(attachments\.length\)\)\) \{$~m', $html, $match));

        foreach (['7/shot.png', '12345/screen-shot-2024.jpeg', '7/no-extension', '7/a%20b.png'] as $rest) {
            $this->assertSame(1, preg_match($match[1], $rest), $rest);
        }
        foreach ([
            '', '7', '7/', '/shot.png', 'x/shot.png', '7x/shot.png', '-7/shot.png', '7//shot.png', '7/shot.png/', '7/a/b.png', 'x/7/shot.png',
            '7/shot.png?x=1', '7/shot.png?', '7/shot.png#x', '7/..%2f..%2fsettings', '7/..%2F..%2Fsettings', '7/..%5c..%5csettings', '7/..%5C..%5Csettings',
        ] as $rest) {
            $this->assertSame(0, preg_match($match[1], $rest), $rest);
        }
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

    public function test_the_editor_files_are_the_pinned_files_with_their_licences(): void
    {
        $dir = public_path(self::EDITOR_DIR);

        foreach (['easymde.min.js' => self::EDITOR_SCRIPT_SHA384, 'easymde.min.css' => self::EDITOR_STYLES_SHA384] as $name => $hash) {
            $this->assertFileExists("$dir/$name");
            $this->assertSame($hash, base64_encode(hash_file('sha384', "$dir/$name", true)), $name);
            $this->assertStringContainsString('* easymde v2.18.0', file_get_contents("$dir/$name"));
        }

        // EasyMDE and the libraries inside its script.
        foreach ([
            'LICENSE' => 'Copyright (c) 2017 Jeroen Akkerman.',
            'LICENSE-codemirror' => 'Copyright (C) 2017 by Marijn Haverbeke',
            'LICENSE-codemirror-spell-checker' => 'Copyright (c) 2015 Wes Cossick',
            'LICENSE-marked.md' => 'Copyright (c) 2018+, MarkedJS',
            'LICENSE-typo-js' => 'Copyright (c) 2011, Christopher Finke',
        ] as $name => $copyright) {
            $this->assertFileExists("$dir/$name");
            $this->assertStringContainsString($copyright, file_get_contents("$dir/$name"));
        }
    }

    /** Without these two options EasyMDE itself loads Font Awesome and spelling lists from other hosts. */
    public function test_each_editor_turns_off_easymdes_own_downloads(): void
    {
        foreach (['components/markdown-editor.blade.php', 'clients/show.blade.php'] as $view) {
            $source = file_get_contents(resource_path("views/$view"));
            $this->assertSame(1, preg_match('~new EasyMDE\(\{(.*?)\n\s*\}\);~s', $source, $match), $view);
            foreach (['spellChecker', 'autoDownloadFontAwesome'] as $option) {
                $this->assertSame(1, preg_match_all('~\b'.$option.'\b~', $match[1]), "$option in $view");
                $this->assertMatchesRegularExpression('~^\h*'.$option.': false,$~m', $match[1], "$option in $view");
            }
        }
    }

    public function test_no_source_names_an_editor_file_on_another_host(): void
    {
        $read = 0;
        foreach ($this->filesIn(resource_path(), public_path()) as $file) {
            $this->assertNoMatch('~//[^\s"\'<>]*(?:easymde|codemirror)~i', $file->getContents(), $file->getRelativePathname());
            $read++;
        }

        $this->assertGreaterThan(0, $read);
    }

    public function test_each_editor_code_checks_for_easymde_before_using_it(): void
    {
        $component = file_get_contents(resource_path('views/components/markdown-editor.blade.php'));
        $this->assertSame(1, preg_match("~document\.addEventListener\('DOMContentLoaded', function\(\) \{(.*?)\bEasyMDE\.~s", $component, $match));
        $this->assertMatchesRegularExpression('~^\s*if \(!window\.EasyMDE\) return;$~m', $match[1]);

        // The client page's own code checks before it marks the textarea as done.
        $clientPage = file_get_contents(resource_path('views/clients/show.blade.php'));
        $this->assertSame(1, preg_match("~function initEditor\(textareaId\) \{(.*?)el\.dataset\.easymdeInit = 'true';~s", $clientPage, $match));
        $this->assertStringContainsString('if (!window.EasyMDE || !el || el.dataset.easymdeInit) return null;', $match[1]);
    }

    /**
     * Hidden files, folders with the name of a version control system and linked folders count too.
     * Left out are public/js/vendor and public/storage, the link to uploaded files.
     */
    private function filesIn(string ...$folders): Finder
    {
        return Finder::create()->files()->ignoreDotFiles(false)->ignoreVCS(false)->followLinks()->in($folders)->filter(
            fn (\SplFileInfo $file) => ! str_starts_with($file->getPathname(), public_path('js/vendor').'/')
                && ! str_starts_with($file->getPathname(), public_path('storage').'/')
        );
    }

    /** Also fails when the pattern gives up, which assertDoesNotMatchRegularExpression would let pass. */
    private function assertNoMatch(string $pattern, string $text, string $message): void
    {
        $this->assertSame(0, preg_match($pattern, $text), $message);
    }

    private function assertPageUsesTheSharedPreview(string $html, int $constructorCalls): void
    {
        $libraryTag = $this->libraryTag(asset(self::LIBRARY));
        $this->assertSame(1, preg_match_all($libraryTag, $html, $library, PREG_OFFSET_CAPTURE), 'The page must load the pinned cleaning library once.');
        $this->assertLessThan($this->assertEditorFilesLoadOnce($html), $library[0][0][1], 'The cleaning library must load before the editor.');

        $this->assertSame($constructorCalls, $this->assertEditorsUseTheSharedPreview($html, 'the page'));
        $this->assertSame(1, $this->assertNoOtherPreviewCode($html, 'the page', $libraryTag), 'The page must define the shared preview once.');
        $this->assertSharedPreviewIsTheExpectedText($html, json_encode(url('attachments').'/', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT));
    }

    /** @return int where the page loads the editor's script */
    private function assertEditorFilesLoadOnce(string $html): int
    {
        $script = '~<script src="'.preg_quote(asset(self::EDITOR_DIR.'/easymde.min.js'), '~').'"\s+integrity="sha384-'
            .preg_quote(self::EDITOR_SCRIPT_SHA384, '~').'" crossorigin="anonymous"></script>~';
        $styles = '~<link rel="stylesheet" href="'.preg_quote(asset(self::EDITOR_DIR.'/easymde.min.css'), '~').'"\s+integrity="sha384-'
            .preg_quote(self::EDITOR_STYLES_SHA384, '~').'" crossorigin="anonymous">~';
        $this->assertSame(1, preg_match_all($script, $html, $match, PREG_OFFSET_CAPTURE), 'The page must load the pinned editor script once.');
        $this->assertSame(1, preg_match_all($styles, $html), 'The page must load the pinned editor stylesheet once.');

        // No second tag for either file, pinned or not.
        $this->assertSame(2, preg_match_all('~<(?:script|link)\b[^>]*(?:easymde|codemirror)[^>]*>~i', $html), 'The page loads another editor file.');

        return $match[0][0][1];
    }

    /** @return int how many times the source calls the EasyMDE constructor */
    private function assertEditorsUseTheSharedPreview(string $source, string $where): int
    {
        $count = preg_match_all('~new\s+(?:window\.)?EasyMDE\b~', $source);
        preg_match_all('~new EasyMDE\(\{.*?\n\s*\}\);~s', $source, $editors);
        $this->assertCount($count, $editors[0], "An editor in $where could not be read.");
        foreach ($editors[0] as $editor) {
            $this->assertMatchesRegularExpression(
                '~^new EasyMDE\(\{\n(\h+)element: el,\n(?:.*\n)*?\1previewRender: function\(text, preview\) \{\n\h+return window\.renderMarkdownPreview\(this\.parent, text, preview\);\n\1\}(?:,\n\1\w+: |\n\h*\}\);)~',
                $editor,
                "An editor in $where does not use the shared preview."
            );
            $this->assertStringNotContainsString('/*', $editor, "Part of an editor in $where may be commented out.");
            $this->assertNoMatch('~@|\{\{|\{!!|<\?|<x[-:]~', $editor, "An editor in $where has an @ sign, or Blade or PHP code, which may differ between pages.");
        }

        // A later previewRender would win over the shared one, and a hook or a page-wide config would change the cleaning.
        $this->assertSame($count, substr_count($source, 'previewRender'), "previewRender is set more than once per editor in $where.");
        $this->assertNoMatch('~\b(?:addHook|setConfig)\b~', $source, "The cleaning is changed in $where.");

        return $count;
    }

    /**
     * Takes out the shared function, the statement the editors call it with, and the full tag that
     * loads the pinned library with its hash. Then refuses what is left of their names, a call to
     * .markdown(, and two of the ways to the preview pane: EasyMDE's gui property and, after a
     * quote on the same line, the editor-preview class.
     *
     * @return int how many shared functions it took out
     */
    private function assertNoOtherPreviewCode(string $source, string $where, string $libraryTag): int
    {
        $rest = preg_replace(self::SHARED_PREVIEW, '', $source, -1, $definitions);
        $this->assertNotNull($rest, "The pattern for the shared preview gave up on $where.");
        $rest = str_replace('return window.renderMarkdownPreview(this.parent, text, preview);', '', $rest);
        $rest = preg_replace($libraryTag, '', $rest);

        $this->assertNoMatch('~renderMarkdownPreview~', $rest, "Other code in $where uses or replaces the shared preview.");
        $this->assertNoMatch('~purify~i', $rest, "Other code in $where loads, uses or replaces the cleaning library.");
        $this->assertNoMatch('~\bgui\b|\.markdown\(|["\'`][^"\'`\n]*editor-preview~', $rest, "Other code in $where renders Markdown or reaches the preview pane.");

        return $definitions;
    }

    private function attachmentsAddress(string $html): string
    {
        $this->assertSame(1, preg_match_all('~^\h*address\.href = (".*");$~m', $html, $match));

        return json_decode($match[1][0], flags: JSON_THROW_ON_ERROR);
    }

    /** The full tag for the pinned library with its hash. A page has the address; a view has the Blade code for it. */
    private function libraryTag(string $address): string
    {
        return '~<script src="'.preg_quote($address, '~').'"\s+integrity="sha384-'
            .preg_quote(self::LIBRARY_SHA384, '~').'" crossorigin="anonymous"></script>~';
    }

    /**
     * Compared line by line, without the spaces at the start and end of a line. The line breaks
     * count: they decide where a line comment ends. Without the library the function shows the text as typed.
     */
    private function assertSharedPreviewIsTheExpectedText(string $source, string $attachments): void
    {
        $this->assertSame(1, preg_match_all(self::SHARED_PREVIEW, $source, $match));

        $expected = <<<'JS'
            var content;
            try {
            if (!window.DOMPurify || !window.DOMPurify.isSupported) throw new Error('DOMPurify is not available');
            content = window.DOMPurify.sanitize(editor.markdown(text), {
            ALLOWED_TAGS: ['p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 'del', 's', 'a', 'img', 'ul', 'ol', 'li',
            'table', 'thead', 'tbody', 'tr', 'th', 'td', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'blockquote', 'pre', 'code', 'span', 'div'],
            ALLOWED_ATTR: ['href', 'src', 'alt', 'title', 'width', 'height', 'align', 'start'],
            ALLOW_DATA_ATTR: false,
            ALLOW_ARIA_ATTR: false,
            RETURN_DOM_FRAGMENT: true
            });
            content.querySelectorAll('a[href]').forEach(function(link) {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            });
            // A picture stays only when its address, as the browser resolves it, is
            // <this site>/attachments/<number>/<file name>. Any other becomes text: its address,
            // or its alt text when it has no address, or [picture] when it has neither.
            // The nodes still belong to the document DOMPurify parsed them in, so no picture has loaded yet.
            var address = document.createElement('a');
            address.href = ATTACHMENTS;
            var attachments = address.href;
            content.querySelectorAll('img').forEach(function(img) {
            var typed = img.getAttribute('src') || '';
            address.href = typed;
            var resolved = address.href;
            if (resolved.startsWith(attachments) && /^[0-9]+\/(?!.*%(?:2f|5c))[^\/?#]+$/i.test(resolved.slice(attachments.length))) {
            img.setAttribute('src', resolved);
            return;
            }
            var shown = document.createElement('span');
            shown.className = 'text-break';
            shown.textContent = typed.trim() || (img.getAttribute('alt') || '').trim() || '[picture]';
            img.replaceWith(shown);
            });
            } catch (err) {
            // Without cleaned HTML the preview shows the text as typed.
            console.error('Preview shown as plain text:', err);
            content = document.createElement('pre');
            content.textContent = text;
            }
            preview.replaceChildren(content);
            return null;
            JS;

        $this->assertSame(str_replace('ATTACHMENTS', $attachments, $expected), preg_replace('~^\h+|\h+$~m', '', $match[1][0]));
    }
}
