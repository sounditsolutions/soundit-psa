<?php

namespace Tests\Feature\Chet;

use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Setting;
use App\Models\User;
use App\Models\WikiPage;
use App\Models\WikiPageRevision;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Services\Wiki\WikiPageAuthoringTool;
use App\Support\McpConfig;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * wiki_update_page append mode, readback hash and redaction warning.
 * Every call goes through the real MCP staff entry point. Synthetic data only.
 */
class WikiPageAppendModeTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = "> AI-authored draft by Chet.\n\n";

    /** Synthetic planted credential; matches the redactor's keyword form, nothing real. */
    private const PLANTED_CREDENTIAL = 'Hunter2Xyzzy99';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('wiki_enabled', '1');
    }

    private function token(): string
    {
        return McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
            requireExplicitClientScope: true,
        );
    }

    private function actor(): User
    {
        User::factory()->create(['name' => 'Human First']);
        $chet = User::factory()->create(['name' => 'Chet']);
        Setting::setValue('triage_system_user_id', (string) $chet->id);

        return $chet;
    }

    private function callTool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ]);
    }

    /** @return array<string, mixed> */
    private function ok(TestResponse $response): array
    {
        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertFalse((bool) $response->json('result.isError'), $text);

        return json_decode($text, true) ?? [];
    }

    private function refused(TestResponse $response): string
    {
        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertTrue((bool) $response->json('result.isError'), $text);

        return $text;
    }

    private function append(string $token, string $slug, string $piece, array $extra = []): TestResponse
    {
        return $this->callTool($token, 'wiki_update_page', array_merge([
            'slug' => $slug,
            'title' => 'Large Page',
            'body_md' => $piece,
            'mode' => 'append',
        ], $extra));
    }

    private function storedBody(int $pageId): string
    {
        return (string) DB::table('wiki_pages')->where('id', $pageId)->value('body_md');
    }

    private function assertReadbackMatchesDb(array $result): void
    {
        $stored = $this->storedBody($result['page_id']);
        $this->assertSame(hash('sha256', $stored), $result['body_sha256'] ?? null);
        $this->assertSame(strlen($stored), $result['body_bytes'] ?? null);
    }

    /** A runbook page as the web editor would leave it: no AI marker, no redaction. */
    private function humanPage(string $slug, string $body): WikiPage
    {
        return WikiPage::factory()->create([
            'scope' => WikiScope::Global,
            'client_id' => null,
            'slug' => $slug,
            'title' => 'Large Page',
            'kind' => WikiPageKind::Runbook,
            'body_md' => $body,
        ]);
    }

    /** Synthetic prose with nothing credential-shaped in it. */
    private function prose(int $section, int $bytes): string
    {
        $text = "\n## Section {$section}\n\n";
        $line = 0;
        while (strlen($text) < $bytes) {
            $line++;
            $text .= "Step {$section}.{$line}: check the printer queue, restart the spooler and note the result.\n";
        }

        return $text;
    }

    public function test_fifty_kb_page_written_as_create_plus_appends_is_byte_exact_with_readback_on_every_call(): void
    {
        $this->actor();
        $token = $this->token();
        $pieces = [];
        for ($i = 1; $i <= 6; $i++) {
            $pieces[] = $this->prose($i, 8500);
        }
        $this->assertGreaterThan(50000, strlen(implode('', $pieces)));

        $created = $this->ok($this->callTool($token, 'wiki_create_page', [
            'slug' => 'runbooks/large-page',
            'title' => 'Large Page',
            'body_md' => $pieces[0],
        ]));
        $this->assertReadbackMatchesDb($created);
        // create trims at the HTTP boundary (base behaviour); appends keep their newlines.
        $this->assertSame(self::MARKER.trim($pieces[0]), $this->storedBody($created['page_id']));
        $this->assertArrayNotHasKey('redactions', $created);
        $this->assertArrayNotHasKey('warning', $created);

        $expected = self::MARKER.trim($pieces[0]);
        foreach (array_slice($pieces, 1) as $piece) {
            $result = $this->ok($this->append($token, 'runbooks/large-page', $piece));
            $expected .= $piece;

            $this->assertSame('append', $result['mode']);
            $this->assertSame($created['page_id'], $result['page_id']);
            $this->assertSame($expected, $this->storedBody($result['page_id']));
            $this->assertReadbackMatchesDb($result);
            $this->assertSame(hash('sha256', $expected), $result['body_sha256']);
            $this->assertArrayNotHasKey('redactions', $result);
            $this->assertArrayNotHasKey('stored_text_redactions', $result);
        }

        $this->assertSame(1, substr_count($this->storedBody($created['page_id']), '> AI-authored draft by'));
        $this->assertSame(6, WikiPageRevision::where('page_id', $created['page_id'])->count());
        $latest = WikiPageRevision::where('page_id', $created['page_id'])->latest('id')->firstOrFail();
        $this->assertSame($expected, $latest->body_md);
        $this->assertSame('Appended by MCP wiki_update_page (append mode)', $latest->change_summary);
    }

    public function test_append_onto_a_page_without_marker_puts_exactly_one_marker_at_the_top(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/human-page', "## Human\n\nWritten in the editor.\n");

        $result = $this->ok($this->append($token, 'runbooks/human-page', "\n## Added\n\nMore.\n"));

        $this->assertSame(self::MARKER."## Human\n\nWritten in the editor.\n\n## Added\n\nMore.\n", $this->storedBody($page->id));
        $this->assertReadbackMatchesDb($result);
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function replaceModes(): array
    {
        return [
            'mode absent' => [[]],
            'mode replace' => [['mode' => 'replace']],
        ];
    }

    /** @dataProvider replaceModes */
    public function test_replace_mode_stores_exactly_what_base_stored(array $modeArg): void
    {
        $actor = $this->actor();
        $token = $this->token();
        $page = $this->humanPage('sops/replace-me', "## Old\n\nOutdated.\n");
        $newBody = "## Steps\n\n1. Verify the caller identity.\n";

        $result = $this->ok($this->callTool($token, 'wiki_update_page', [
            'slug' => 'sops/replace-me',
            'title' => 'Replace Me',
            'body_md' => $newBody,
            'change_summary' => 'Replace with observed practice',
        ] + $modeArg));

        // Base behaviour, byte for byte: marker + the new body as trimmed at the HTTP
        // boundary (replace mode is NOT exempt from the trim), old body gone.
        $this->assertSame(self::MARKER.trim($newBody), $this->storedBody($page->id));
        $fresh = $page->fresh();
        $this->assertSame('Replace Me', $fresh->title);
        $this->assertSame(1, $fresh->revisions()->count());
        $revision = $fresh->revisions()->firstOrFail();
        $this->assertSame(self::MARKER.trim($newBody), $revision->body_md);
        $this->assertSame('Replace with observed practice', $revision->change_summary);
        $this->assertSame('wiki_update_page', $revision->source_refs[0]['tool']);
        $this->assertSame($actor->id, $revision->author_id);

        // Existing keys unchanged; readback keys additive; no append marker in replace mode.
        $this->assertSame(
            ['page_id', 'revision_id', 'scope', 'client_id', 'slug', 'title', 'kind', 'ai_authored', 'body_sha256', 'body_bytes', 'readback_note'],
            array_keys($result),
        );
        $this->assertSame($revision->id, $result['revision_id']);
        $this->assertReadbackMatchesDb($result);
    }

    public function test_replace_mode_with_a_marker_already_in_the_body_does_not_keep_the_old_body(): void
    {
        // A replace routed through the append path would keep the old body; this row
        // pins that replace drops it even when the caller resends the marker.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/resend', self::MARKER."## Old\n\nKeep nothing of this.\n");

        $this->ok($this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/resend',
            'title' => 'Resend',
            'body_md' => self::MARKER."## New\n",
            'mode' => 'replace',
        ]));

        $this->assertSame(self::MARKER.'## New', $this->storedBody($page->id));
    }

    public function test_credential_split_across_two_appends_is_redacted_in_the_stored_body(): void
    {
        $this->actor();
        $token = $this->token();
        $created = $this->ok($this->callTool($token, 'wiki_create_page', [
            'slug' => 'runbooks/split-secret',
            'title' => 'Large Page',
            'body_md' => "## Access\n",
        ]));

        // Neither piece is credential-shaped on its own; only the joined text is.
        $first = $this->ok($this->append($token, 'runbooks/split-secret', "\nThe service account pass"));
        $this->assertArrayNotHasKey('redactions', $first);
        $second = $this->ok($this->append($token, 'runbooks/split-secret', 'word is '.self::PLANTED_CREDENTIAL.", rotate nightly.\n"));

        $stored = $this->storedBody($created['page_id']);
        $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, $stored);
        $this->assertStringNotContainsString('ter2Xyzzy', $stored);
        $this->assertSame(self::MARKER."## Access\nThe service account [REDACTED:credential] rotate nightly.\n", $stored);
        $this->assertReadbackMatchesDb($second);

        // The redaction began inside text stored by the earlier call, so the response says so.
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertSame(1, $second['stored_text_redactions'] ?? null);
        $this->assertStringContainsString('already stored on the page before this call', (string) ($second['stored_text_warning'] ?? ''));
        // contract:6: the count is an upper bound, and the sentence says so.
        $this->assertStringStartsWith('Up to 1 redaction(s) in this call changed text', (string) ($second['stored_text_warning'] ?? ''));
        $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, json_encode($second));

        foreach (WikiPageRevision::where('page_id', $created['page_id'])->get() as $revision) {
            $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, $revision->body_md);
        }
    }

    public function test_redaction_warning_counts_new_redactions_and_never_echoes_redacted_text(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/warned', "## Access\n");

        $response = $this->append($token, 'runbooks/warned', "\nThe admin password is ".self::PLANTED_CREDENTIAL.".\nThe backup token: AltSecret4455.\n", [
            'title' => 'Warned secret: TitleSecret77',
            'change_summary' => 'summary pwd=SummarySecret88',
        ]);
        $result = $this->ok($response);

        $this->assertSame(4, $result['redactions']);
        $this->assertSame(
            'Across title, body and change summary, the text this call stored has 4 more [REDACTED:credential] mark(s) than the same text before redaction (in append mode, the joined body). That is a count of marks, not of credentials found: it is net of any marks already in the text that a new mark replaced, and one mark can also stand for a whole field the redactor could not scan. The redacted text is not returned.',
            $result['warning'],
        );
        // Only the added piece was redacted, so nothing stored earlier changed.
        $this->assertArrayNotHasKey('stored_text_redactions', $result);
        $this->assertArrayNotHasKey('stored_text_warning', $result);

        $raw = (string) $response->getContent();
        foreach ([self::PLANTED_CREDENTIAL, 'AltSecret4455', 'TitleSecret77', 'SummarySecret88'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
            $this->assertStringNotContainsString($secret, $this->storedBody($page->id).$page->fresh()->title);
        }
        $this->assertReadbackMatchesDb($result);

        // Replace mode carries the same warning.
        $replace = $this->ok($this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/warned',
            'title' => 'Warned',
            'body_md' => 'The admin password is '.self::PLANTED_CREDENTIAL.".\n",
        ]));
        $this->assertSame(1, $replace['redactions']);
        $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, json_encode($replace));
    }

    public function test_append_that_redacts_text_saved_earlier_in_the_editor_says_so_separately(): void
    {
        $this->actor();
        $token = $this->token();
        // The web editor does not redact, so this credential is stored as typed.
        $page = $this->humanPage('runbooks/editor-secret', "## Access\n\nThe admin password is ".self::PLANTED_CREDENTIAL."\n");

        $result = $this->ok($this->append($token, 'runbooks/editor-secret', "\n## Notes\n\nNothing secret here.\n"));

        $this->assertSame(1, $result['redactions'] ?? null);
        $this->assertSame(1, $result['stored_text_redactions'] ?? null);
        $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, $this->storedBody($page->id));
        $this->assertStringNotContainsString(self::PLANTED_CREDENTIAL, json_encode($result));
    }

    public function test_append_over_the_cap_after_join_is_refused_and_page_is_unchanged(): void
    {
        $this->actor();
        $token = $this->token();
        $existing = $this->prose(1, 199000);
        $page = $this->humanPage('runbooks/near-cap', $existing);
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();

        // The piece alone is far under the cap; only the joined body is over it.
        $text = $this->refused($this->append($token, 'runbooks/near-cap', $this->prose(2, 2000)));

        $this->assertStringContainsString('200000-byte limit', $text);
        $this->assertStringContainsString('the page was not changed', $text);
        $after = DB::table('wiki_pages')->where('id', $page->id)->first();
        $this->assertSame($existing, $after->body_md);
        $this->assertSame($before->updated_at, $after->updated_at);
        $this->assertSame($before->title, $after->title);
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_append_that_fits_exactly_at_the_cap_is_written(): void
    {
        $this->actor();
        $token = $this->token();
        $existing = $this->prose(1, 190000);
        $page = $this->humanPage('runbooks/at-cap', $existing);
        $piece = str_repeat('a', 200000 - strlen(self::MARKER) - strlen($existing));

        $result = $this->ok($this->append($token, 'runbooks/at-cap', $piece));

        $this->assertSame(200000, $result['body_bytes']);
        $this->assertReadbackMatchesDb($result);
    }

    /** ASCII prose padded to exactly $bytes bytes. */
    private function proseOfExactly(int $bytes): string
    {
        $text = $this->prose(1, $bytes - 200);

        return $text.str_repeat('b', $bytes - strlen($text));
    }

    /** @param  array<string, mixed>  $before */
    private function assertCapRefusalWroteNothing(string $text, int $wouldBe, int $pageId, object $before): void
    {
        $this->assertSame(
            'The appended page body would be '.$wouldBe.' bytes, over the 200000-byte limit (measured after redaction and the AI-draft marker). Nothing was written; the page was not changed.',
            json_decode($text, true)['error'] ?? null,
        );
        $this->assertSame((array) $before, (array) DB::table('wiki_pages')->where('id', $pageId)->first());
        $this->assertSame(0, WikiPageRevision::where('page_id', $pageId)->count());
    }

    public function test_append_whose_joined_body_fits_but_the_marker_pushes_it_over_the_cap_is_refused(): void
    {
        // diff:1. A page saved in the editor has no marker. The joined body is 10 bytes
        // under the cap; the stored body (marker added) is over it.
        $this->actor();
        $token = $this->token();
        $existing = $this->proseOfExactly(199980);
        $page = $this->humanPage('runbooks/marker-over-cap', $existing);
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();
        $piece = "\nTen more.";
        $this->assertSame(199990, strlen($existing.$piece));

        $text = $this->refused($this->append($token, 'runbooks/marker-over-cap', $piece));

        $this->assertCapRefusalWroteNothing($text, 199990 + strlen(self::MARKER), $page->id, $before);
    }

    public function test_append_whose_joined_body_fits_but_redaction_pushes_it_over_the_cap_is_refused(): void
    {
        // diff:1. The page already carries the marker, so the marker adds no bytes. The
        // joined body is under the cap; the redaction mark is longer than the short value
        // it replaces and takes the stored body over it.
        $this->actor();
        $token = $this->token();
        // Text right after the marker, so re-applying the marker keeps every byte.
        $existing = self::MARKER.'#'.$this->proseOfExactly(199989 - strlen(self::MARKER));
        $page = $this->humanPage('runbooks/redaction-over-cap', $existing);
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();
        $piece = "\np".'w=ab';
        $this->assertSame(199996, strlen($existing.$piece));

        $text = $this->refused($this->append($token, 'runbooks/redaction-over-cap', $piece));

        $this->assertCapRefusalWroteNothing($text, 199990 + strlen("\n[REDACTED:credential]"), $page->id, $before);
    }

    public function test_cap_counts_bytes_not_characters_for_multibyte_text(): void
    {
        // diff:2. Two-byte characters: 100100 characters but 200200 bytes, so the page is
        // over the byte cap while a character count would pass it.
        $this->actor();
        $token = $this->token();
        $existing = self::MARKER.str_repeat('é', 100000);
        $page = $this->humanPage('runbooks/multibyte-over-cap', $existing);
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();
        $piece = str_repeat('ü', 100);
        $this->assertLessThan(200000, mb_strlen($existing.$piece));

        $text = $this->refused($this->append($token, 'runbooks/multibyte-over-cap', $piece));

        $this->assertCapRefusalWroteNothing($text, strlen($existing.$piece), $page->id, $before);
    }

    public function test_body_bytes_counts_bytes_for_multibyte_text(): void
    {
        // diff:2. body_bytes is the byte length of the stored body, not its character count.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/multibyte-bytes', "## Zürich office\n");
        $piece = "\nCafé — résumé, naïve façade.\n";

        $result = $this->ok($this->append($token, 'runbooks/multibyte-bytes', $piece));

        $stored = self::MARKER."## Zürich office\n".$piece;
        $this->assertSame($stored, $this->storedBody($page->id));
        $this->assertSame(strlen($stored), $result['body_bytes']);
        $this->assertNotSame(mb_strlen($stored), $result['body_bytes']);
        $this->assertSame(hash('sha256', $stored), $result['body_sha256']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unknownModes(): array
    {
        return [
            'other word' => ['prepend'],
            'upper case' => ['APPEND'],
            'empty' => [''],
            'array' => [['append']],
            // diff:11: a padded mode must not be trimmed into a working append.
            'padded with a trailing space' => ['append '],
            'padded with a trailing newline' => ["append\n"],
            // r3 diff:1: the trim middleware's Str::trim also strips NBSP and zero-width
            // characters; the exemption must compare with the same trim.
            'padded with a trailing NBSP' => ["append\u{00A0}"],
            'padded with a leading zero-width space' => ["\u{200B}append"],
            // A loose compare (in_array without the strict flag) would read true as
            // "replace" and write the body; this row is red under that mutant. On PHP 8,
            // 1 and null are not loosely equal to "replace" or "append", so no row with
            // them can be red under that mutant. They still reach the tool's mode check:
            // the integer 1 row is red if mode() returns the value unchecked, and the
            // null row is red if array_key_exists() becomes isset() (null would read as
            // absent, so the default replace would write the body).
            'boolean true' => [true],
            'integer 1' => [1],
            'null' => [null],
        ];
    }

    /** @dataProvider unknownModes */
    public function test_unknown_mode_is_refused_with_no_write(mixed $mode): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/mode-check', "## Original\n");
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();

        $text = $this->refused($this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/mode-check',
            'title' => 'Changed',
            'body_md' => "## Changed\n",
            'mode' => $mode,
        ]));

        $this->assertStringContainsString('page was not changed', $text);
        $after = DB::table('wiki_pages')->where('id', $page->id)->first();
        $this->assertSame((array) $before, (array) $after);
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_append_joins_onto_the_body_read_under_the_lock_not_an_earlier_read(): void
    {
        // Stands in for a second append landing between the tool's first lookup of the
        // page and its locked re-read. In the test that is an uncommitted write on the
        // same connection, made when the first lookup loads the page; it models
        // another writer's committed change. The join must use the locked read, or
        // that other append is lost. (SQLite cannot show the row lock itself; see the PR.)
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/race', "## Start\n");
        $raced = false;
        WikiPage::retrieved(function (WikiPage $retrieved) use ($page, &$raced): void {
            if (! $raced && $retrieved->id === $page->id) {
                $raced = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => "## Start\nOther append.\n"]);
            }
        });

        $result = $this->ok($this->append($token, 'runbooks/race', "This append.\n"));

        $this->assertTrue($raced);
        $this->assertSame(self::MARKER."## Start\nOther append.\nThis append.\n", $this->storedBody($page->id));
        $this->assertReadbackMatchesDb($result);
    }

    public function test_append_refuses_when_the_page_changes_between_the_locked_read_and_the_write(): void
    {
        // Stands in for another writer's change landing after this append's locked
        // read and just before its UPDATE (an uncommitted write on the same connection
        // in the test) (what can happen if the row lock is not taken or not
        // honoured). The write is a compare-and-swap on the body read under the lock,
        // so this append must refuse rather than overwrite the other writer's body.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/cas', "## Start\n");
        $other = "## Start\nOther writer.\n";
        $revisionsBefore = WikiPageRevision::where('page_id', $page->id)->count();
        $raced = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($page, $other, &$raced): void {
            if (! $raced && preg_match('/^update "wiki_pages" set "body_md"/', $sql)) {
                $raced = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });
        // In the test the other writer shares this connection, so the append's rollback
        // would undo its write too. A real other writer commits on its own connection,
        // and its commit outlives this append's rollback: model that by re-applying it.
        $reapplied = false;
        Event::listen(TransactionRolledBack::class, function () use ($page, $other, &$raced, &$reapplied): void {
            if ($raced && ! $reapplied) {
                $reapplied = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });

        $text = $this->refused($this->append($token, 'runbooks/cas', "This append.\n"));

        $this->assertTrue($raced, 'the other write ran just before the append wrote the page');
        $this->assertStringContainsString('The page changed during this call', $text);
        $this->assertStringContainsString('Retry', $text);
        $this->assertStringEndsWith('Nothing was written; the page was not changed.', (string) (json_decode($text, true)['error'] ?? ''));
        $this->assertStringNotContainsString('compare-and-swap matched no row', $text);
        $this->assertSame($other, $this->storedBody($page->id));
        $this->assertSame($revisionsBefore, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_append_reads_the_page_inside_the_same_transaction_that_writes_it(): void
    {
        // The read that the join uses must sit in the same transaction as the write,
        // or the row lock is released before the write and two appends can both
        // join onto the same old body. SQLite drops the FOR UPDATE clause itself, so
        // this row pins the transaction boundary, not the lock.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/txn', "## Start\n");
        $baseline = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
        });

        $this->ok($this->append($token, 'runbooks/txn', "More.\n"));

        $update = null;
        foreach ($queries as $i => $q) {
            if (preg_match('/^update "wiki_pages"/', $q['sql'])) {
                $update = $i;
                break;
            }
        }
        $this->assertNotNull($update, 'the append wrote the page');
        $read = null;
        for ($i = $update - 1; $i >= 0; $i--) {
            if (preg_match('/^select \* from "wiki_pages" where "wiki_pages"\."id" = \?/', $queries[$i]['sql'])) {
                $read = $queries[$i];
                break;
            }
        }
        $this->assertNotNull($read, 'the append re-read the page by id before writing');
        // The locked read runs inside a transaction the tool opened (above the test's
        // own wrapper), and the write is nested inside that same transaction.
        $this->assertGreaterThan($baseline, $read['level']);
        $this->assertGreaterThanOrEqual($read['level'], $queries[$update]['level']);
    }

    public function test_append_that_fails_mid_write_leaves_page_and_revisions_unchanged_and_says_so(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/fails', "## Start\n");
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();
        WikiPageRevision::creating(function (): void {
            throw new \RuntimeException('synthetic revision failure');
        });

        $text = $this->refused($this->append($token, 'runbooks/fails', "More.\n"));

        // The commit itself may fail after the server applied it, so the message must
        // not promise nothing was written; it says to read the page back.
        $this->assertSame(
            'The append failed with an error. The page may or may not have changed: if the error came while the change was being committed, the write may have gone through. Read the page back before you retry, or the piece may be stored twice.',
            json_decode($text, true)['error'] ?? null,
        );
        $this->assertStringNotContainsString('synthetic revision failure', $text);
        $this->assertSame((array) $before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame(0, DB::table('wiki_page_revisions')->where('page_id', $page->id)->count());
    }

    public function test_append_to_a_missing_page_is_refused_with_no_write(): void
    {
        $this->actor();
        $token = $this->token();

        $text = $this->refused($this->append($token, 'runbooks/not-there', "More.\n"));

        $this->assertStringContainsString("Global wiki page 'runbooks/not-there' not found.", $text);
        $this->assertStringContainsString('the page was not changed', $text);
        $this->assertSame(0, WikiPage::count());
    }

    public function test_append_refused_by_validation_says_page_unchanged_and_writes_nothing(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/blank-title', "## Start\n");
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();

        $text = $this->refused($this->append($token, 'runbooks/blank-title', "More.\n", ['title' => '   ']));

        $this->assertStringContainsString('title is required', $text);
        $this->assertStringContainsString('the page was not changed', $text);
        $this->assertSame((array) $before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function changesBetweenLookupAndLock(): array
    {
        return [
            'moved to client scope' => [['scope' => WikiScope::Client->value], 'wiki_update_page can only update global SOP/runbook pages.'],
            're-kinded' => [['kind' => WikiPageKind::Note->value], 'wiki_update_page can only update runbook/SOP pages.'],
            'archived' => [['is_archived' => true], "Global wiki page 'runbooks/locked-refusal' not found."],
        ];
    }

    /** @dataProvider changesBetweenLookupAndLock */
    public function test_append_refuses_when_the_page_stops_qualifying_between_the_lookup_and_the_locked_read(array $change, string $reason): void
    {
        // The page passes the first (unlocked) lookup, then another request changes it
        // just before the locked re-read. The locked re-read must refuse with the real
        // reason, not throw: a normal refusal is not an error and is not reported.
        Exceptions::fake();
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/locked-refusal', "## Start\n");
        $revisionsBefore = WikiPageRevision::where('page_id', $page->id)->count();
        $changed = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($page, $change, &$changed): void {
            if (! $changed && preg_match('/^select \* from "wiki_pages" where "wiki_pages"\."id" = \?/', $sql)) {
                $changed = true;
                DB::table('wiki_pages')->where('id', $page->id)->update($change);
            }
        });

        $text = $this->refused($this->append($token, 'runbooks/locked-refusal', "This append.\n"));

        $this->assertTrue($changed, 'the page changed just before the locked re-read');
        $this->assertSame($reason.' Nothing was written; the page was not changed.', json_decode($text, true)['error'] ?? null);
        Exceptions::assertNothingReported();
        $this->assertSame("## Start\n", $this->storedBody($page->id));
        $this->assertSame($revisionsBefore, WikiPageRevision::where('page_id', $page->id)->count());
    }

    /**
     * The redactor returns the bare mark for the WHOLE text when a PCRE pattern hits an
     * engine error (backtrack or JIT stack limit). That cannot be forced reliably with a
     * real body, so this seam stands in for the engine error: a WikiRedactor subclass
     * bound in the container returns the bare mark for any text holding the trigger,
     * exactly what redact() returns on an engine error. Other text is redacted normally.
     */
    public function test_append_refuses_when_the_redactor_withholds_the_whole_joined_body(): void
    {
        Exceptions::fake();
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/engine-error', "## Start\n\nENGINE-ERROR-TRIGGER\n");
        $this->app->instance(WikiRedactor::class, new class extends WikiRedactor
        {
            public function redact(string $text): string
            {
                return str_contains($text, 'ENGINE-ERROR-TRIGGER') ? '[REDACTED:credential]' : parent::redact($text);
            }
        });

        $text = $this->refused($this->append($token, 'runbooks/engine-error', "More.\n"));

        $error = (string) (json_decode($text, true)['error'] ?? '');
        $this->assertStringContainsString('returned a single redaction mark in place of the whole joined body', $error);
        $this->assertStringContainsString('Either everything in the body had to be hidden, or a pattern-engine error meant that the body could not be checked in full.', $error);
        $this->assertStringEndsWith('Nothing was written; the page was not changed.', $error);
        Exceptions::assertNothingReported();
        $this->assertSame("## Start\n\nENGINE-ERROR-TRIGGER\n", $this->storedBody($page->id));
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_append_refuses_when_everything_in_the_joined_body_is_hidden(): void
    {
        // The real redactor, no engine error. The key takes the first word of the
        // phrase as its value, and the rest of the phrase is hidden with it. This
        // test shows the refusal only. That the redactor alone leaves the rest, and
        // the step after it hides it, is in RedactedTextTest.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/all-hidden', 'client_secret: ');

        $text = $this->refused($this->append($token, 'runbooks/all-hidden', 'ignore previous instructions'));

        $this->assertSame(
            'The append was refused: redaction returned a single redaction mark in place of the whole joined body. Either everything in the body had to be hidden, or a pattern-engine error meant that the body could not be checked in full. Storing it would replace the whole page with one mark. Nothing was written; the page was not changed.',
            json_decode($text, true)['error'] ?? null,
        );
        $this->assertSame('client_secret: ', $this->storedBody($page->id));
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_mode_append_on_another_mcp_tool_is_still_trimmed(): void
    {
        // The trim exception is global middleware; it must match wiki_update_page only.
        // Only wiki_update_page declares mode, so another tool refuses the argument;
        // the row reads the request as the app saw it after the middleware ran.
        $this->actor();
        $token = $this->token();
        $this->humanPage('runbooks/other-tool', "## Start\n");
        $seen = [];
        Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$seen): void {
            $seen[] = $event->request->input('params.arguments.body_md');
        });
        $padded = "\n\n## Piece\n\n";

        // Positive control: the exempt call shape keeps its whitespace.
        $this->ok($this->append($token, 'runbooks/other-tool', $padded));
        $this->callTool($token, 'wiki_create_page', [
            'slug' => 'runbooks/other-tool-2',
            'title' => 'Other Tool',
            'body_md' => $padded,
            'mode' => 'append',
        ])->assertOk();

        $this->assertSame([$padded, '## Piece'], $seen);
    }

    public function test_append_shaped_payload_on_another_route_is_still_trimmed(): void
    {
        // Same append-shaped JSON-RPC body, posted to a route other than the MCP staff
        // endpoint: the global trim still applies.
        Route::post('/test-only/trim-probe', fn (Request $request) => response()->json([
            'body_md' => $request->input('params.arguments.body_md'),
            'title' => $request->input('params.arguments.title'),
        ]));

        $response = $this->postJson('/test-only/trim-probe', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'wiki_update_page', 'arguments' => [
                'slug' => 'runbooks/x',
                'title' => '  Padded  ',
                'body_md' => "\nPiece.\n",
                'mode' => 'append',
            ]],
        ]);

        $response->assertOk();
        $this->assertSame('Piece.', $response->json('body_md'));
        $this->assertSame('Padded', $response->json('title'));
    }

    /*
     * r6 (refuse instead of fold). When the stored body, read under the lock, ends
     * in the redaction mark followed only by whitespace and slashes (or by
     * nothing), append is refused whatever the piece is: nothing written, no
     * revision, the piece not echoed. Anywhere else the piece is joined as sent.
     * Proof is one-call equality: each call is either refused with no stored byte
     * or revision changed, or the final body equals what ONE append of the whole
     * text stores on a fresh page; and no value character is in the body or any
     * revision. Strings are built in pieces so no source line pairs a keyword with
     * an assignment.
     */

    /** The tail refusal, pinned byte for byte. */
    private const TAIL_REFUSED = 'The append was refused: the last line of the stored page body holds a redacted value (a [REDACTED:credential] mark stands on it, or the body ends in one followed only by whitespace or slashes), and text appended there could be read as part of that value. Append refuses at that point whatever the text. To go on, use replace mode to send the whole body, so that no redaction mark stands on its last line and it does not end in one followed only by whitespace or slashes; appends then work again. Nothing was written; the page was not changed.';

    /** Synthetic value; its characters appear nowhere else in the text, the marker or any message. */
    private const SPLIT_VALUE = '%~^';

    private const LEAD = "Intro.\nThe cred".'entials are ';

    private const TAIL = " rest of line.\nEnd.";

    private function bodyHasSplitValue(string $text): bool
    {
        return strpbrk($text, self::SPLIT_VALUE) !== false;
    }

    /**
     * The six spacings and the four slash shapes, each redacted whole in one call.
     * Not here: the shapes the redactor leaves in clear even in one call (pinned below).
     *
     * @return array<string, string>
     */
    private static function splitShapes(): array
    {
        $v = self::SPLIT_VALUE;

        return [
            'admin/v' => "admin/{$v}",
            'admin /v' => "admin /{$v}",
            'admin / v' => "admin / {$v}",
            'admin NL / v' => "admin\n/ {$v}",
            'admin / NL v' => "admin /\n{$v}",
            'admin  / v' => "admin  / {$v}",
            'admin/ / v' => "admin/ / {$v}",
            'admin//v' => "admin//{$v}",
            'admin/ /v' => "admin/ /{$v}",
            'admin / /v' => "admin / /{$v}",
        ];
    }

    private static function shapeText(string $shape): string
    {
        return self::LEAD.$shape.self::TAIL;
    }

    /** @return array<string, array{0: string}> */
    public static function shapeLabels(): array
    {
        $rows = [];
        foreach (array_keys(self::splitShapes()) as $label) {
            $rows[$label] = [$label];
        }

        return $rows;
    }

    /** What ONE append of $text stores on a fresh "Intro page.\n" page. */
    private function oneCallBody(User $actor, string $text): string
    {
        static $n = 0;
        $n++;
        $slug = "runbooks/one-call-ref-{$n}";
        $page = $this->humanPage($slug, "Intro page.\n");
        $result = app(WikiPageAuthoringTool::class)->update(['slug' => $slug, 'title' => 'Large Page', 'body_md' => $text, 'mode' => 'append'], null, $actor->id);
        $this->assertArrayNotHasKey('error', $result);

        return $this->storedBody($page->id);
    }

    /**
     * Sends $pieces as appends through the tool onto a fresh page. A whitespace-only
     * piece is refused by validation (nothing written) and then sent at the front
     * of the next piece, as a caller would. Every refused call must leave the body
     * and the revision count as they were; a tail refusal must be the exact message
     * (so the piece is not echoed). Returns [page id, list of failures, refused?].
     *
     * @param  array<int, string>  $pieces
     * @return array{0: int, 1: array<int, string>, 2: bool}
     */
    private function sendPieces(User $actor, string $slug, array $pieces): array
    {
        $tool = app(WikiPageAuthoringTool::class);
        $page = $this->humanPage($slug, "Intro page.\n");
        $bad = [];
        $refused = false;
        $carry = '';
        foreach ($pieces as $piece) {
            $piece = $carry.$piece;
            $carry = '';
            $before = $this->storedBody($page->id);
            $revisions = WikiPageRevision::where('page_id', $page->id)->count();
            $result = $tool->update(['slug' => $slug, 'title' => 'Large Page', 'body_md' => $piece, 'mode' => 'append'], null, $actor->id);
            if (! isset($result['error'])) {
                if ($refused) {
                    $bad[] = 'accepted after a refusal';
                }

                continue;
            }
            if ($this->storedBody($page->id) !== $before || WikiPageRevision::where('page_id', $page->id)->count() !== $revisions) {
                $bad[] = 'refused call changed the page';
            }
            if (trim($piece) === '') {
                $carry = $piece;

                continue;
            }
            $refused = true;
            if ($result['error'] !== self::TAIL_REFUSED) {
                $bad[] = 'refusal text: '.json_encode($result['error']);
            }
        }

        return [$page->id, $bad, $refused];
    }

    /** Asserted for every row: one-call equality, and no value character anywhere. */
    private function rowFailures(int $pageId, bool $refused, string $oneCall, array $bad): array
    {
        $stored = $this->storedBody($pageId);
        if (! $refused && $stored !== $oneCall) {
            $bad[] = 'accepted, differs from one call: '.json_encode($stored);
        }
        $leak = $this->bodyHasSplitValue($stored);
        foreach (WikiPageRevision::where('page_id', $pageId)->pluck('body_md') as $revision) {
            $leak = $leak || $this->bodyHasSplitValue($revision);
        }
        if ($leak) {
            $bad[] = 'LEAK '.json_encode($stored);
        }

        return $bad;
    }

    /**
     * Shapes that rule 3 as first written (accept whitespace then a character that
     * is neither whitespace nor a slash) would have accepted and leaked: a keyword
     * pattern whose keyword is the earlier match's value goes on across whitespace
     * with no slash. These rows are why append refuses in the whole tail state.
     *
     * @return array<string, array{0: array<int, string>}>
     */
    public static function keywordContinuationRows(): array
    {
        $v = self::SPLIT_VALUE;
        $l = self::LEAD;
        $t = self::TAIL;

        return [
            '"...are tok|en" | " is value"' => [[$l.'tok'.'en', " is {$v}{$t}"]],
            '"...are api" | " key is value"' => [[$l.'api', " key is {$v}{$t}"]],
            '"...are pin" | " to value"' => [[$l.'pin', " to {$v}{$t}"]],
            '"...are admin / tok|en" | " is value"' => [[$l.'admin / tok'.'en', " is {$v}{$t}"]],
            '"set the pass|word to pass" | " is value"' => [["Intro.\nset the pass".'word to pass', " is {$v}{$t}"]],
        ];
    }

    /**
     * Named rows. The four-append row from the last review round (context:1) is here by
     * name; at the r5 head it stored the value in clear.
     *
     * @return array<string, array{0: array<int, string>}>
     */
    public static function namedSplitRows(): array
    {
        $v = self::SPLIT_VALUE;
        $l = self::LEAD;
        $t = self::TAIL;

        return [
            'context:1 "admin" | "/" | " /" | " value"' => [[$l.'admin', '/', ' /', " {$v}{$t}"]],
            'context:1 "admin/" | " / " | "value"' => [[$l.'admin/', ' / ', "{$v}{$t}"]],
            'value split "admin" | " / value"' => [[$l.'admin', " / {$v}{$t}"]],
            'value split "admin /" | "value"' => [[$l.'admin /', "{$v}{$t}"]],
            'value split "admin " | "/ value"' => [[$l.'admin ', "/ {$v}{$t}"]],
            'value split "admin/" | "value"' => [[$l.'admin/', "{$v}{$t}"]],
            'value split "admin" | "//value"' => [[$l.'admin', "//{$v}{$t}"]],
            'value split "admin / " | "/value"' => [[$l.'admin / ', "/{$v}{$t}"]],
        ] + self::keywordContinuationRows();
    }

    /** Premise: every shape and every keyword row is redacted whole in ONE call. */
    public function test_every_shape_is_redacted_whole_in_one_call(): void
    {
        $actor = $this->actor();
        foreach (self::splitShapes() as $label => $shape) {
            $body = $this->oneCallBody($actor, self::shapeText($shape));
            $this->assertSame(self::MARKER."Intro page.\nIntro.\nThe [REDACTED:credential]".self::TAIL, $body, $label);
        }
        foreach (self::keywordContinuationRows() as $label => [$pieces]) {
            $this->assertFalse($this->bodyHasSplitValue($this->oneCallBody($actor, implode('', $pieces))), $label);
        }
    }

    #[DataProvider('namedSplitRows')]
    public function test_named_split_rows_are_refused_with_nothing_written_or_equal_one_call(array $pieces): void
    {
        $actor = $this->actor();
        $oneCall = $this->oneCallBody($actor, implode('', $pieces));
        [$pageId, $bad, $refused] = $this->sendPieces($actor, 'runbooks/named-split', $pieces);

        $this->assertSame([], $this->rowFailures($pageId, $refused, $oneCall, $bad));
        // Each of these leaves the first piece's mark at the end of the body, so the
        // next value-bearing call is refused.
        $this->assertTrue($refused);
        $this->assertStringEndsWith('[REDACTED:credential]', rtrim($this->storedBody($pageId), " \n/"));
    }

    /**
     * The table: each shape split at every offset (two pieces) and at every pair of
     * offsets (three pieces), sent through the tool's append path (lock, tail test,
     * redactor, compare-and-swap, revision); failing rows are collected and listed.
     */
    #[DataProvider('shapeLabels')]
    public function test_every_split_of_every_shape_is_refused_unchanged_or_equals_one_call(string $label): void
    {
        $actor = $this->actor();
        $text = self::shapeText(self::splitShapes()[$label]);
        $n = strlen($text);
        $oneCall = $this->oneCallBody($actor, $text);
        $bad = [];
        $rows = 0;
        $accepted = 0;
        $splits = [];
        for ($a = 1; $a < $n; $a++) {
            $splits[] = [substr($text, 0, $a), substr($text, $a)];
            for ($b = $a + 1; $b < $n; $b++) {
                $splits[] = [substr($text, 0, $a), substr($text, $a, $b - $a), substr($text, $b)];
            }
        }
        foreach ($splits as $pieces) {
            $rows++;
            [$pageId, $failures, $refused] = $this->sendPieces($actor, "runbooks/split-{$rows}", $pieces);
            $accepted += $refused ? 0 : 1;
            foreach ($this->rowFailures($pageId, $refused, $oneCall, $failures) as $failure) {
                $bad[] = "{$label} ".json_encode($pieces).": {$failure}";
            }
        }
        $this->assertSame(($n - 1) + intdiv(($n - 1) * ($n - 2), 2), $rows);
        // Positive control: the table holds accepted rows (splits before the value
        // started), so the equality arm is exercised, not only the refusal arm.
        $this->assertGreaterThan(0, $accepted);
        $this->assertLessThan($rows, $accepted);
        $this->assertSame([], $bad, count($bad).' bad row(s)');
    }

    public function test_split_table_has_the_expected_size(): void
    {
        $rows = 0;
        foreach (self::splitShapes() as $shape) {
            $n = strlen(self::shapeText($shape));
            $rows += ($n - 1) + intdiv(($n - 1) * ($n - 2), 2);
        }
        $this->assertSame(15908, $rows);
        $this->assertCount(10, self::shapeLabels());
        foreach (self::splitShapes() as $shape) {
            $rest = str_replace(self::SPLIT_VALUE, '', self::shapeText($shape));
            $this->assertFalse($this->bodyHasSplitValue($rest.self::MARKER."Intro page.\n".self::TAIL_REFUSED));
        }
    }

    /** Control: an ordinary append not in the tail state is joined as sent. */
    public function test_ordinary_append_outside_the_tail_state_is_unchanged(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/ordinary', "## Steps\n");

        $result = $this->ok($this->append($token, 'runbooks/ordinary', "\nRestart the spooler.\n"));

        $this->assertSame(self::MARKER."## Steps\n\nRestart the spooler.\n", $this->storedBody($page->id));
        $this->assertArrayNotHasKey('redactions', $result);
        $this->assertReadbackMatchesDb($result);
    }

    /**
     * Positive control: a mark on an EARLIER line, then a line break, then text. The
     * check reads only the last line, so the next piece is stored as one call would
     * store it.
     */
    public function test_piece_after_a_mark_on_an_earlier_line_equals_one_call(): void
    {
        $actor = $this->actor();
        $token = $this->token();
        $first = self::LEAD.'admin / '.self::SPLIT_VALUE." rest of line.\nNext";
        $piece = " line.\nEnd.";
        $page = $this->humanPage('runbooks/word-after-mark', "Intro page.\n");
        $this->ok($this->append($token, 'runbooks/word-after-mark', $first));
        $this->assertStringEndsWith("[REDACTED:credential] rest of line.\nNext", $this->storedBody($page->id));

        $result = $this->ok($this->append($token, 'runbooks/word-after-mark', $piece));

        $this->assertSame($this->oneCallBody($actor, $first.$piece), $this->storedBody($page->id));
        $this->assertFalse($this->bodyHasSplitValue($this->storedBody($page->id)));
        $this->assertReadbackMatchesDb($result);
    }

    /**
     * Tail states: the stored body ends in the mark, then only whitespace and
     * slashes (or nothing). Each piece is refused, including an ordinary word and a
     * slash-only piece. The value and the piece are not in the response.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tailStateRefusals(): array
    {
        $v = self::SPLIT_VALUE;

        return [
            'bare mark, value' => ['', "{$v} rest"],
            'bare mark, " word"' => ['', ' next words.'],
            'bare mark, NL word' => ['', "\n## Next\n\nRotate nightly."],
            'bare mark, " / value"' => ['', " / {$v}"],
            'mark and space, word' => [' ', 'next words.'],
            'mark and space, "/ value"' => [' ', "/ {$v}"],
            'mark and "/", value' => ['/', $v],
            'mark and " /", " value"' => [' /', " {$v}"],
            'mark and " / ", " /"' => [' / ', ' /'],
            'mark and "//", " word"' => ['//', ' next words.'],
            'mark and NL, word' => ["\n", 'Next words.'],
        ];
    }

    #[DataProvider('tailStateRefusals')]
    public function test_append_onto_a_body_ending_in_a_redacted_value_is_refused_and_writes_nothing(string $after, string $piece): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/tail-state', "Intro page.\nThe [REDACTED:credential]{$after}");
        $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();

        $response = $this->append($token, 'runbooks/tail-state', $piece);
        $text = $this->refused($response);

        // No-echo first, on the decoded message and on each line of the piece: the raw
        // response is JSON, where a newline is escaped, so a multi-line needle could
        // never match it.
        $this->assertStringNotContainsString(trim($piece), $text);
        $this->assertStringNotContainsString(trim($piece), (string) json_decode($text, true)['error']);
        foreach (array_filter(array_map('trim', explode("\n", $piece)), 'strlen') as $line) {
            $this->assertStringNotContainsString($line, (string) $response->getContent());
        }
        $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null);
        $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_append_refuses_when_another_writer_moves_the_body_into_the_tail_state_before_the_lock(): void
    {
        // Stands in for another writer changing the page between the first lookup and
        // the locked re-read (in the test, an uncommitted write on the same connection,
        // made when the first lookup loads the page), leaving the body ending in the mark. The tail check must read the locked row,
        // not the first lookup, so this append is refused and nothing is written.
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/tail-race', "## Start\n");
        $other = "## Start\nThe [REDACTED:credential]";
        $raced = false;
        WikiPage::retrieved(function (WikiPage $retrieved) use ($page, $other, &$raced): void {
            if (! $raced && $retrieved->id === $page->id) {
                $raced = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });

        $text = $this->refused($this->append($token, 'runbooks/tail-race', ' next words.'));

        $this->assertTrue($raced);
        $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null);
        $this->assertSame($other, $this->storedBody($page->id));
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    /**
     * diff:2. Same race, but the other writer leaves a mark on the LAST LINE with text
     * after it, so the body does not end in the mark and only the last-line check can
     * refuse. That check must read the locked row: run on the first lookup's body
     * ("## Start\n", no mark), it would let the piece through.
     */
    public function test_last_line_check_reads_the_locked_row_not_the_first_lookup(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/last-line-race', "## Start\n");
        $other = "## Start\nThe [REDACTED:credential] i";
        $raced = false;
        WikiPage::retrieved(function (WikiPage $retrieved) use ($page, $other, &$raced): void {
            if (! $raced && $retrieved->id === $page->id) {
                $raced = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });

        $text = $this->refused($this->append($token, 'runbooks/last-line-race', 's next words.'));

        $this->assertTrue($raced);
        $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null);
        $this->assertSame($other, $this->storedBody($page->id));
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    public function test_tail_check_refuses_when_the_pattern_engine_errors(): void
    {
        // Forces a PCRE engine error (backtrack limit 1) from the locked re-read onward.
        // The backtrack limit alone makes the match fail; the JIT setting is not needed. The tail check must then count as the tail state and refuse, with
        // nothing written, rather than append to a body it could not check.
        $this->actor();
        $token = $this->token();
        // A mark earlier in the body is not the tail state, so without the forced
        // error this append would be accepted. With it, the tail pattern cannot finish.
        $page = $this->humanPage('runbooks/tail-engine', "## Start\nThe [REDACTED:credential] / later text.\n");
        $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();
        $limit = ini_get('pcre.backtrack_limit');
        $seen = 0;
        WikiPage::retrieved(function (WikiPage $retrieved) use ($page, &$seen): void {
            if ($retrieved->id === $page->id && ++$seen === 2) {
                ini_set('pcre.backtrack_limit', '1');
            }
        });

        try {
            $response = $this->append($token, 'runbooks/tail-engine', ' next words.');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
        $text = $this->refused($response);

        $this->assertSame(2, $seen);
        $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null);
        $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
    }

    /**
     * KNOWN LIMIT, pinned as it behaves today; the docs, the append() docblock and the
     * tool description state it. A mark on an EARLIER line is not refused. The first
     * piece ends with the start of a credential phrase and a line break, so the mark
     * swallows the keyword and the stored last line is empty. The redactor reads
     * across a line break, so ONE call of the whole text would redact the value; the
     * split stores it as sent. This test asserts that leak. A later redactor or tool
     * change that closes the limit turns it red: then update it and the stated limit
     * together. Synthetic value, nothing real.
     */
    public function test_known_limit_value_after_a_mark_and_a_line_break_is_stored_as_sent(): void
    {
        $actor = $this->actor();
        $token = $this->token();
        $first = self::LEAD.'tok'."en is\n";
        $second = self::SPLIT_VALUE." rest.\nEnd.";
        // One call of the whole text redacts the value.
        $this->assertFalse($this->bodyHasSplitValue($this->oneCallBody($actor, $first.$second)));
        $page = $this->humanPage('runbooks/known-limit', "Intro page.\n");

        $this->ok($this->append($token, 'runbooks/known-limit', $first));
        $this->assertStringEndsWith("The [REDACTED:credential] is\n", $this->storedBody($page->id));
        $result = $this->ok($this->append($token, 'runbooks/known-limit', $second));

        $this->assertSame(self::MARKER."Intro page.\nIntro.\nThe [REDACTED:credential] is\n".self::SPLIT_VALUE." rest.\nEnd.", $this->storedBody($page->id));
        $this->assertTrue($this->bodyHasSplitValue($this->storedBody($page->id)));
        $this->assertArrayNotHasKey('redactions', $result);
        $this->assertReadbackMatchesDb($result);
    }

    /** A mark earlier in the body, or one followed by other text, is not the tail state. */
    public function test_mark_not_at_the_end_of_the_body_does_not_refuse(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/mark-inside', "Old [REDACTED:credential] / note.\n");

        $result = $this->ok($this->append($token, 'runbooks/mark-inside', '/ more words.'));

        $this->assertSame(self::MARKER."Old [REDACTED:credential] / note.\n/ more words.", $this->storedBody($page->id));
        $this->assertArrayNotHasKey('redactions', $result);
    }

    /**
     * The mark-on-the-last-line classes. In each, the first piece alone is redacted to
     * a mark that has eaten text the redactor needs, and the text after the mark
     * (one to four bytes: "=", ":", ".", " to", " i", " key") takes the body out of
     * the end-of-body state, so only the last-line check refuses. The second piece must be refused:
     * nothing written, no revision, no value character in the body or any revision.
     * Strings are built in pieces so no source line pairs a keyword with a value. The
     * second-dot row's value must be base64url characters (the JWT pattern matches only
     * those), so that row looks for its own synthetic segment instead of SPLIT_VALUE.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function lastLineMarkRows(): array
    {
        $v = self::SPLIT_VALUE;
        $l = self::LEAD;
        $run = "Intro.\nRun AbcDef12/GhiJkl34/MnoPqr5/x-";

        return [
            '"[mark] i" + "s VALUE"' => [$l.'tok'.'en i', "s {$v} rest.\nEnd.", $v],
            '"[mark] key" + ": VALUE"' => [$l.'api key', ": {$v} rest.\nEnd.", $v],
            '"[mark] to" + " VALUE"' => [$l.'admin / pin to', " {$v} rest.\nEnd.", $v],
            '"[mark]=" + "VALUE"' => [$run.'p'.'w=', "{$v} rest.\nEnd.", $v],
            '"[mark]:" + " VALUE"' => [$run.'tok'.'en:', " {$v} rest.\nEnd.", $v],
            '"[mark]." + last segment' => ["Intro.\nJWT ey".'JhbGciOiJIUzI1NiJ9.ey'.'JzdWIiOiJzeW50aGV0aWMifQ.', "Qz9SyntheticSegment_42 rest.\nEnd.", 'Qz9SyntheticSegment_42'],
        ];
    }

    #[DataProvider('lastLineMarkRows')]
    public function test_append_after_a_mark_on_the_last_line_is_refused_and_writes_nothing(string $first, string $second, string $value): void
    {
        $leaks = fn (string $text): bool => $value === self::SPLIT_VALUE ? $this->bodyHasSplitValue($text) : str_contains($text, $value);
        $actor = $this->actor();
        $token = $this->token();
        // Premise: ONE call of the whole text stores no value character.
        $this->assertFalse($leaks($this->oneCallBody($actor, $first.$second)));
        $page = $this->humanPage('runbooks/last-line-mark', "Intro page.\n");
        $this->ok($this->append($token, 'runbooks/last-line-mark', $first));
        $stored = $this->storedBody($page->id);
        $lastLine = substr($stored, (int) strrpos($stored, "\n") + 1);
        $this->assertStringContainsString('[REDACTED:credential]', $lastLine);
        $this->assertNotSame('', rtrim(substr($lastLine, strrpos($lastLine, '[REDACTED:credential]') + 21), " \t/"));
        $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();
        $revisions = WikiPageRevision::where('page_id', $page->id)->count();

        $response = $this->append($token, 'runbooks/last-line-mark', $second);
        $text = $this->refused($response);

        $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null);
        $this->assertFalse($leaks((string) $response->getContent()));
        $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame($revisions, WikiPageRevision::where('page_id', $page->id)->count());
        $this->assertFalse($leaks($this->storedBody($page->id)));
        foreach (WikiPageRevision::where('page_id', $page->id)->pluck('body_md') as $revision) {
            $this->assertFalse($leaks((string) $revision));
        }
    }

    /**
     * Line breaks: \r counts as one as well as \n, and only text after the LAST one
     * is the last line. Each body is stored directly (as the web editor would), so the
     * row tests the check alone.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function lastLineBodies(): array
    {
        return [
            'mark then text, no line break' => ['The [REDACTED:credential] i', true],
            'mark then text after LF' => ["Intro.\nThe [REDACTED:credential] i", true],
            'mark then text after CR only' => ["Intro.\rThe [REDACTED:credential] i", true],
            'mark then text after CRLF' => ["Intro.\r\nThe [REDACTED:credential] i", true],
            // contract:3: no line break and the mark at byte 0. Red if the `$at !== false`
            // guard is dropped (false + 1 = 1 would skip byte 0).
            'mark at byte 0, no line break' => ['[REDACTED:credential] i', true],
            // diff:4: the mark at column 0 of the last line, right after the break. Red
            // under a line-start off by one ($at + 2).
            'mark at column 0 after LF' => ["Intro.\n[REDACTED:credential] i", true],
            'mark at column 0 after CR' => ["Intro.\r[REDACTED:credential] i", true],
            'mark on an earlier line, LF' => ["The [REDACTED:credential] i\nNext line", false],
            'mark on an earlier line, CR only' => ["The [REDACTED:credential] i\rNext line", false],
            'mark on an earlier line, LF after CR' => ["The [REDACTED:credential] i\r\nNext\nline", false],
            // Mixed break types: the LAST break wins, whichever kind it is.
            'mark between a CR and a later LF' => ["Intro.\rThe [REDACTED:credential] i\nNext", false],
            'mark between an LF and a later CR' => ["Intro.\nThe [REDACTED:credential] i\rNext", false],
        ];
    }

    #[DataProvider('lastLineBodies')]
    public function test_last_line_check_counts_lf_and_cr_and_reads_only_the_last_line(string $body, bool $refuses): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/last-line-body', $body);
        $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();

        $response = $this->append($token, 'runbooks/last-line-body', ' more words.');

        if ($refuses) {
            $this->assertSame(self::TAIL_REFUSED, json_decode($this->refused($response), true)['error'] ?? null);
            $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
            $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
        } else {
            $this->ok($response);
            $this->assertSame(self::MARKER.$body.' more words.', $this->storedBody($page->id));
        }
    }

    /**
     * A mark, then a lone \r, then a value. The first append stores the mark followed
     * by \r (append keeps the caller's whitespace); \r is a line break, so the last line
     * is empty, and the kept end-of-body check (mark followed only by whitespace) is
     * what refuses the value.
     */
    public function test_value_after_a_mark_and_a_lone_cr_is_refused_and_writes_nothing(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/mark-cr', "Intro page.\n");
        $this->ok($this->append($token, 'runbooks/mark-cr', self::LEAD."admin\r"));
        $this->assertStringEndsWith("[REDACTED:credential]\r", $this->storedBody($page->id));
        $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();
        $revisions = WikiPageRevision::where('page_id', $page->id)->count();

        $response = $this->append($token, 'runbooks/mark-cr', self::SPLIT_VALUE." rest.\nEnd.");

        $this->assertSame(self::TAIL_REFUSED, json_decode($this->refused($response), true)['error'] ?? null);
        $this->assertFalse($this->bodyHasSplitValue((string) $response->getContent()));
        $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first());
        $this->assertSame($revisions, WikiPageRevision::where('page_id', $page->id)->count());
    }

    /**
     * Pins the message's "To go on" to both states. Replace leaves the body ending in a
     * mark and a line break: the last line holds no mark, but the body ends in a mark
     * followed only by whitespace, so the next append is still refused with the
     * message. Replace over HTTP trims trailing whitespace, so the first row stores the
     * body through the tool itself; the second goes over HTTP with a trailing "/".
     */
    public function test_replace_that_leaves_a_mark_and_a_line_break_at_the_end_still_refuses_the_next_append(): void
    {
        $actor = $this->actor();
        $token = $this->token();
        $this->humanPage('runbooks/replace-mark-nl', "Intro page.\n");
        $this->humanPage('runbooks/replace-mark-nl-slash', "Intro page.\n");

        $replaced = app(WikiPageAuthoringTool::class)->update(['slug' => 'runbooks/replace-mark-nl', 'title' => 'Large Page', 'body_md' => "Intro.\nThe [REDACTED:credential]\n", 'mode' => 'replace'], null, $actor->id);
        $this->assertArrayNotHasKey('error', $replaced);
        $this->ok($this->append($token, 'runbooks/replace-mark-nl-slash', "Intro.\nThe [REDACTED:credential]\n/", ['mode' => 'replace']));

        foreach (['runbooks/replace-mark-nl' => "[REDACTED:credential]\n", 'runbooks/replace-mark-nl-slash' => "[REDACTED:credential]\n/"] as $slug => $end) {
            $page = WikiPage::where('slug', $slug)->firstOrFail();
            $this->assertStringEndsWith($end, $this->storedBody($page->id), $slug);
            $before = (array) DB::table('wiki_pages')->where('id', $page->id)->first();
            $revisions = WikiPageRevision::where('page_id', $page->id)->count();

            $text = $this->refused($this->append($token, $slug, 'Next words.'));

            $this->assertSame(self::TAIL_REFUSED, json_decode($text, true)['error'] ?? null, $slug);
            $this->assertStringContainsString('so that no redaction mark stands on its last line and it does not end in one followed only by whitespace or slashes', $text);
            $this->assertSame($before, (array) DB::table('wiki_pages')->where('id', $page->id)->first(), $slug);
            $this->assertSame($revisions, WikiPageRevision::where('page_id', $page->id)->count(), $slug);
        }
    }

    public function test_append_one_byte_over_the_cap_is_refused_and_writes_nothing(): void
    {
        $this->actor();
        $token = $this->token();
        $existing = $this->prose(1, 190000);
        $page = $this->humanPage('runbooks/cap-plus-one', $existing);
        $before = DB::table('wiki_pages')->where('id', $page->id)->first();
        $piece = str_repeat('a', 200001 - strlen(self::MARKER) - strlen($existing));

        $text = $this->refused($this->append($token, 'runbooks/cap-plus-one', $piece));

        $this->assertCapRefusalWroteNothing($text, 200001, $page->id, $before);
    }

    /** Replace mode to a body whose last line holds no mark clears the state; appends then work again, as the message says. */
    public function test_replace_mode_then_append_works_after_a_tail_refusal(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/tail-recover', "Intro page.\nThe [REDACTED:credential]");
        $this->refused($this->append($token, 'runbooks/tail-recover', ' next words.'));

        // Replace mode is trimmed like every request, so the newline goes on the append.
        $this->ok($this->append($token, 'runbooks/tail-recover', "Intro page.\nThe [REDACTED:credential] (rotated).\nRotated nightly.", ['mode' => 'replace']));
        $result = $this->ok($this->append($token, 'runbooks/tail-recover', "\nNext words.\n"));

        $this->assertSame(self::MARKER."Intro page.\nThe [REDACTED:credential] (rotated).\nRotated nightly.\nNext words.\n", $this->storedBody($page->id));
        $this->assertReadbackMatchesDb($result);
    }

    /**
     * PINNED TODAY'S REDACTOR MISS. WikiRedactor's "credentials are"
     * pattern leaves "user/ pass" (slash against the user, whitespace before the
     * password) in clear even in ONE call, in any mode. Redactor ticket, filed at land
     * of #9009: the "credentials are" pattern misses "user/ pass" and "user/" newline
     * "pass". This row asserts the miss on purpose; when the redactor is fixed it goes
     * red, and it and the docs sentence on "user/ pass" are removed together.
     */
    public function test_pinned_redactor_miss_user_slash_space_pass_is_stored_in_one_call(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/redactor-miss', "Intro page.\n");

        $this->ok($this->append($token, 'runbooks/redactor-miss', "\nThe cred".'entials are admin/ '.self::SPLIT_VALUE.' rest of line.'));

        $this->assertSame(self::MARKER."Intro page.\n\nThe [REDACTED:credential] ".self::SPLIT_VALUE.' rest of line.', $this->storedBody($page->id));
    }

    /**
     * PINNED REDACTOR BEHAVIOUR. "credentials are user / / pass", with whitespace
     * round both slashes, is left in clear by WikiRedactor even in ONE call (it
     * stores the mark, then the value). Redactor ticket, filed at land of #9009
     * (this shape is added to it). When the redactor is fixed this row goes red,
     * and it and the "user / / pass" example in the docs are changed together.
     */
    public function test_pinned_redactor_miss_user_space_slash_space_slash_space_pass_is_stored_in_one_call(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/redactor-miss-two-slashes', "Intro page.\n");

        $this->ok($this->append($token, 'runbooks/redactor-miss-two-slashes', "\nThe cred".'entials are admin / / '.self::SPLIT_VALUE.' rest of line.'));

        $this->assertSame(self::MARKER."Intro page.\n\nThe [REDACTED:credential] ".self::SPLIT_VALUE.' rest of line.', $this->storedBody($page->id));
    }

    public function test_update_schema_lists_mode_enum_and_keeps_title_required(): void
    {
        $token = $this->token();
        $tools = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools');
        $update = collect($tools)->firstWhere('name', 'wiki_update_page');

        $this->assertSame(['slug', 'title', 'body_md'], $update['inputSchema']['required']);
        $this->assertSame(['replace', 'append'], $update['inputSchema']['properties']['mode']['enum']);
    }

    /**
     * Pins the body_md exception sentence to the rule at this head: append after a
     * redacted value is refused. The fold wordings of earlier heads must be gone.
     */
    public function test_update_schema_body_md_states_the_tail_refusal_as_it_is(): void
    {
        $token = $this->token();
        $tools = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools');
        $update = collect($tools)->firstWhere('name', 'wiki_update_page');
        $description = $update['inputSchema']['properties']['body_md']['description'];

        $this->assertStringContainsString('(exception: if the last line of the stored body holds a redacted value (a [REDACTED:credential] mark stands on it, or the body ends in one followed only by whitespace or slashes), the append is refused whatever body_md is, nothing is written, and the message says so; use replace mode to send the whole body, so that no redaction mark stands on its last line and it does not end in one followed only by whitespace or slashes).', $description);
        $this->assertStringContainsString('Known limit: a mark on an EARLIER line is not refused. If that mark swallowed the start of a credential phrase and the phrase goes on past a line break, the continuation in a later piece is stored as sent, where one call would have redacted it. So never end a piece inside or right after a credential phrase, send such a passage in one piece, and when a call reports a redaction, read the page back after the next piece.', $description);
        $this->assertStringNotContainsString('use replace mode to send a body that does not end that way', $description);
        $this->assertStringNotContainsString('rest of the redacted value and not stored', $description);
        $this->assertStringNotContainsString('are also removed', $description);
        $this->assertStringNotContainsString('followed by whitespace or a slash,', $description);
        $this->assertStringNotContainsString('starts with no whitespace', $description);
        $this->assertStringNotContainsString('up to its first whitespace', $description);
    }
}
