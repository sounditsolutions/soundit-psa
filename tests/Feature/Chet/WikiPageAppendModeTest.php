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
 * wiki_update_page append mode, readback hash and redaction warning (card 2CI0uMZF).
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
        // Simulates a second append committing between the tool's first lookup of the
        // page and its locked re-read. The join must use the locked read, or that
        // other append is lost. (SQLite cannot show the row lock itself; see the PR.)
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
        // Simulates another writer committing after this append's locked read and just
        // before its UPDATE (what can happen if the row lock is not taken or not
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
        $this->assertStringContainsString('pattern-engine error (the body was then not scanned)', $error);
        $this->assertStringContainsString('one credential-shaped string (the body was scanned)', $error);
        $this->assertStringEndsWith('Nothing was written; the page was not changed.', $error);
        Exceptions::assertNothingReported();
        $this->assertSame("## Start\n\nENGINE-ERROR-TRIGGER\n", $this->storedBody($page->id));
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

    /**
     * contract:1. A value split across two appends: the first call stores the mark, the
     * second piece carries the rest of the value straight after it. Strings are built in
     * pieces so no source line pairs a keyword with an assignment.
     */
    private function splitValueFirstCall(string $token, string $slug): int
    {
        $page = $this->humanPage($slug, "## Access\n");
        $first = $this->ok($this->append($token, $slug, "\nThe admin pass".'word is Hunter2X'));
        $this->assertSame(1, $first['redactions'] ?? null);
        $this->assertSame(self::MARKER."## Access\n\nThe admin [REDACTED:credential]", $this->storedBody($page->id));

        return $page->id;
    }

    public function test_value_split_across_two_appends_drops_the_tail_after_the_mark_and_says_so(): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->splitValueFirstCall($token, 'runbooks/value-split');

        $second = $this->ok($this->append($token, 'runbooks/value-split', "yzzy99, rotate nightly.\n"));

        $stored = $this->storedBody($pageId);
        $this->assertSame(self::MARKER."## Access\n\nThe admin [REDACTED:credential] rotate nightly.\n", $stored);
        $this->assertStringNotContainsString('yzzy99', $stored);
        $latest = WikiPageRevision::where('page_id', $pageId)->latest('id')->firstOrFail();
        $this->assertSame($stored, $latest->body_md);
        foreach (WikiPageRevision::where('page_id', $pageId)->get() as $revision) {
            $this->assertStringNotContainsString('yzzy99', $revision->body_md);
        }
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertStringContainsString('it was dropped into that mark, not stored, and is counted as 1 redaction', (string) ($second['warning'] ?? ''));
        $this->assertArrayNotHasKey('stored_text_redactions', $second);
        $this->assertStringNotContainsString('yzzy99', json_encode($second));
        $this->assertReadbackMatchesDb($second);
    }

    public function test_piece_that_is_only_the_tail_of_a_split_value_reports_the_redaction_not_a_plain_success(): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->splitValueFirstCall($token, 'runbooks/tail-only');
        $before = $this->storedBody($pageId);
        $revisionsBefore = WikiPageRevision::where('page_id', $pageId)->count();

        // The whole piece is the tail: the stored body is byte-identical afterwards, so
        // the identical-body branch runs. It must neither refuse nor report a plain success.
        $second = $this->ok($this->append($token, 'runbooks/tail-only', 'yzzy99'));

        $this->assertSame($before, $this->storedBody($pageId));
        $this->assertStringNotContainsString('yzzy99', $this->storedBody($pageId));
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertStringContainsString('it was dropped into that mark, not stored, and is counted as 1 redaction', (string) ($second['warning'] ?? ''));
        $this->assertSame($revisionsBefore + 1, WikiPageRevision::where('page_id', $pageId)->count());
        foreach (WikiPageRevision::where('page_id', $pageId)->get() as $revision) {
            $this->assertStringNotContainsString('yzzy99', $revision->body_md);
        }
        $this->assertReadbackMatchesDb($second);
    }

    /** @return array<string, array{0: string}> */
    public static function whitespaceAfterMark(): array
    {
        return [
            'space' => [" rotate nightly.\n"],
            'newline' => ["\n## Next\n\nRotate nightly.\n"],
        ];
    }

    #[DataProvider('whitespaceAfterMark')]
    public function test_piece_starting_with_whitespace_after_a_mark_is_stored_verbatim(string $piece): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->splitValueFirstCall($token, 'runbooks/after-mark');
        $before = $this->storedBody($pageId);

        $result = $this->ok($this->append($token, 'runbooks/after-mark', $piece));

        $this->assertSame($before.$piece, $this->storedBody($pageId));
        $this->assertArrayNotHasKey('redactions', $result);
        $this->assertArrayNotHasKey('warning', $result);
        $this->assertReadbackMatchesDb($result);
    }

    /** Synthetic second half of a slash-joined credential; nothing real. */
    private const SLASH_VALUE = 'Qv7Synthetic44';

    /**
     * r3 contract:1. The redactor's "credentials are user / pass" pattern makes the
     * "/ pass" half optional, so a first call can store the mark for the user half
     * alone. $firstTail is what follows "admin" in the first piece.
     */
    private function slashSplitFirstCall(string $token, string $slug, string $firstTail): int
    {
        $page = $this->humanPage($slug, "## Access\n");
        $first = $this->ok($this->append($token, $slug, "\nThe cred".'entials are admin'.$firstTail));
        $this->assertSame(1, $first['redactions'] ?? null);
        $this->assertSame(self::MARKER."## Access\n\nThe [REDACTED:credential]".$firstTail, $this->storedBody($page->id));

        return $page->id;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function slashJoinedSplits(): array
    {
        return [
            // R1: body ends in the mark, piece starts " / value".
            'R1 mark then piece " / value"' => ['', ' / '.self::SLASH_VALUE." rest of line.\n", " rest of line.\n"],
            // R2: body ends in the mark and a slash, piece starts with the value.
            'R2 mark and "/" then piece "value"' => [' /', self::SLASH_VALUE." rest of line.\n", " rest of line.\n"],
            // R3: body ends in the mark, a slash and a space, piece starts with the value.
            'R3 mark and "/ " then piece "value"' => [' / ', self::SLASH_VALUE." rest of line.\n", " rest of line.\n"],
            // R4 (arm order): body ends in the bare mark, piece starts "/ value". A
            // leading-run-first fold would drop only the slash and keep the value.
            'R4 mark then piece "/ value"' => ['', '/ '.self::SLASH_VALUE." rest of line.\n", " rest of line.\n"],
        ];
    }

    #[DataProvider('slashJoinedSplits')]
    public function test_slash_joined_credential_split_across_two_appends_drops_the_value_and_says_so(string $firstTail, string $piece, string $kept): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->slashSplitFirstCall($token, 'runbooks/slash-split', $firstTail);
        $before = $this->storedBody($pageId);

        $second = $this->ok($this->append($token, 'runbooks/slash-split', $piece));

        $stored = $this->storedBody($pageId);
        $this->assertStringNotContainsString(self::SLASH_VALUE, $stored);
        $this->assertSame($before.$kept, $stored);
        $latest = WikiPageRevision::where('page_id', $pageId)->latest('id')->firstOrFail();
        $this->assertSame($stored, $latest->body_md);
        foreach (WikiPageRevision::where('page_id', $pageId)->get() as $revision) {
            $this->assertStringNotContainsString(self::SLASH_VALUE, $revision->body_md);
        }
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertStringContainsString('it was dropped into that mark, not stored, and is counted as 1 redaction', (string) ($second['warning'] ?? ''));
        $this->assertStringNotContainsString(self::SLASH_VALUE, json_encode($second));
        $this->assertReadbackMatchesDb($second);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function noSlashAfterMark(): array
    {
        return [
            // C: body ends in the mark and a space (no slash), piece starts with a word.
            'C mark and space then piece "next words"' => [' ', "next words stay.\n"],
            // C: body ends in the bare mark, piece starts with spaces and no slash.
            'C mark then piece "  next words"' => ['', "  next words stay.\n"],
        ];
    }

    #[DataProvider('noSlashAfterMark')]
    public function test_piece_after_a_mark_with_no_slash_and_whitespace_between_is_stored_verbatim(string $firstTail, string $piece): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->slashSplitFirstCall($token, 'runbooks/no-slash', $firstTail);
        $before = $this->storedBody($pageId);

        $result = $this->ok($this->append($token, 'runbooks/no-slash', $piece));

        $this->assertSame($before.$piece, $this->storedBody($pageId));
        $this->assertArrayNotHasKey('redactions', $result);
        $this->assertArrayNotHasKey('warning', $result);
        $this->assertReadbackMatchesDb($result);
    }

    /**
     * r4 (ruling 6b212e08, amended 6b213016): every split point. Each spacing of a
     * "credentials are admin / <value>" line is sent as two appends split at every
     * byte offset. The value's characters appear nowhere else in the text, the mark,
     * the AI marker or the warning, so after the second call no character of it may
     * be in the page body or in any revision. "admin/ v" is not here: the redactor
     * leaves it in clear even in one call (pinned below).
     */
    private const SPLIT_VALUE = '%~^';

    /** The tail-fold warning sentence, pinned byte for byte (r5). */
    private const TAIL_WARNING = 'The stored body ended in a [REDACTED:credential] mark, alone or followed by whitespace or slashes, so the start of body_md may be the rest of a redacted value. '
        .'After the bare mark, that start is a leading slash part (one or more slashes, whitespace allowed round each, and the text after them up to the next whitespace), or else the text up to the first whitespace, plus any further slash parts that follow; '
        .'after the mark and one or more slashes, any further slashes, any leading whitespace and the text up to the next whitespace; '
        .'after the mark and whitespace, only leading slash parts. '
        .'Whitespace round a slash may include line breaks. '
        ."This call's body_md started that way: it was dropped into that mark, not stored, and is counted as 1 redaction.";

    /** The trim sentence for $bytes removed bytes (whole piece, or all of it but trailing whitespace). */
    private static function trimWarning(int $bytes): string
    {
        return "That took the whole piece, or all of it but trailing whitespace, so the {$bytes} byte(s) of whitespace and slashes stored after that mark were removed and any trailing whitespace of the piece was stored after the mark. Nothing before the mark changed; the earlier revision keeps those bytes. This is counted in stored_text_redactions.";
    }

    /** @return array<string, string> */
    private static function everySplitSpacings(): array
    {
        $v = self::SPLIT_VALUE;

        return [
            'admin/v' => "admin/{$v}",
            'admin /v' => "admin /{$v}",
            'admin / v' => "admin / {$v}",
            'admin NL / v' => "admin\n/ {$v}",
            'admin / NL v' => "admin /\n{$v}",
            // r5: two spaces before the slash (case 4's leading \s*).
            'admin  / v' => "admin  / {$v}",
        ];
    }

    private static function everySplitText(string $spacing): string
    {
        return "Intro.\nThe cred".'entials are '.$spacing." rest of line.\nEnd.";
    }

    private function bodyHasSplitValue(string $text): bool
    {
        return strpbrk($text, self::SPLIT_VALUE) !== false;
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function everySplitPoint(): array
    {
        $rows = [];
        foreach (self::everySplitSpacings() as $label => $spacing) {
            $text = self::everySplitText($spacing);
            for ($offset = 1; $offset < strlen($text); $offset++) {
                $rows["{$label} @{$offset}"] = [$spacing, $offset];
            }
        }

        return $rows;
    }

    public function test_every_split_point_table_has_the_expected_size_and_value_characters_are_unique(): void
    {
        $this->assertCount(334, self::everySplitPoint());
        $warning = 'The stored body ended in a [REDACTED:credential] mark, so the start of body_md may be the rest of a redacted value.';
        foreach (self::everySplitSpacings() as $spacing) {
            $rest = str_replace(self::SPLIT_VALUE, '', self::everySplitText($spacing));
            $this->assertFalse($this->bodyHasSplitValue($rest.self::MARKER."Intro page.\n".$warning));
        }
    }

    /** Premise: each spacing sent in one call is redacted whole. */
    public function test_every_split_spacing_is_redacted_whole_in_one_call(): void
    {
        $this->actor();
        $token = $this->token();
        foreach (array_values(self::everySplitSpacings()) as $index => $spacing) {
            $page = $this->humanPage("runbooks/split-whole-{$index}", "Intro page.\n");
            $this->ok($this->append($token, "runbooks/split-whole-{$index}", self::everySplitText($spacing)));
            $this->assertFalse($this->bodyHasSplitValue($this->storedBody($page->id)), $spacing);
        }
    }

    #[DataProvider('everySplitPoint')]
    public function test_every_split_point_of_a_slash_joined_credential_stores_no_character_of_the_value(string $spacing, int $offset): void
    {
        $this->actor();
        $token = $this->token();
        $text = self::everySplitText($spacing);
        $page = $this->humanPage('runbooks/every-split', "Intro page.\n");

        $this->ok($this->append($token, 'runbooks/every-split', substr($text, 0, $offset)));
        $this->ok($this->append($token, 'runbooks/every-split', substr($text, $offset)));

        $stored = $this->storedBody($page->id);
        $this->assertFalse($this->bodyHasSplitValue($stored), json_encode($stored));
        $this->assertSame(2, WikiPageRevision::where('page_id', $page->id)->count());
        foreach (WikiPageRevision::where('page_id', $page->id)->get() as $revision) {
            $this->assertFalse($this->bodyHasSplitValue($revision->body_md), json_encode($revision->body_md));
        }
    }

    /** @return array<string, array{0: array<int, string>, 1: string}> */
    public static function loneSlashMiddlePiece(): array
    {
        $v = self::SPLIT_VALUE;
        $first = "Intro.\nThe cred".'entials are admin';

        return [
            'bare mark, "/", " value"' => [[$first, '/', " {$v} rest of line.\nEnd."], "/ rest of line.\nEnd."],
            'bare mark, "/ ", "value"' => [[$first, '/ ', "{$v} rest of line.\nEnd."], "/  rest of line.\nEnd."],
            'mark and space, " / ", "value"' => [[$first.' ', ' / ', "{$v} rest of line.\nEnd."], "  /  rest of line.\nEnd."],
        ];
    }

    /** r3 diff:1: a slash-only middle piece is kept, so the third call meets the slash arm. */
    #[DataProvider('loneSlashMiddlePiece')]
    public function test_lone_slash_middle_piece_is_kept_and_the_next_value_is_dropped(array $pieces, string $tail): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/lone-slash', "Intro page.\n");
        $results = [];
        foreach ($pieces as $piece) {
            $results[] = $this->ok($this->append($token, 'runbooks/lone-slash', $piece));
        }

        $stored = $this->storedBody($page->id);
        $this->assertSame(self::MARKER."Intro page.\nIntro.\nThe [REDACTED:credential]".$tail, $stored);
        foreach (WikiPageRevision::where('page_id', $page->id)->get() as $revision) {
            $this->assertFalse($this->bodyHasSplitValue($revision->body_md));
        }
        $this->assertArrayNotHasKey('redactions', $results[1]);
        $this->assertSame(1, $results[2]['redactions'] ?? null);
        $this->assertReadbackMatchesDb($results[2]);
    }

    /**
     * r3 diff:2 and diff:6: "admin " then "/ value" (case 4). The whole warning is
     * asserted, including the clause rewritten in r4, not only its unchanged tail.
     */
    public function test_slash_led_piece_after_mark_and_whitespace_drops_the_value_with_the_full_warning(): void
    {
        $this->actor();
        $token = $this->token();
        $pageId = $this->slashSplitFirstCall($token, 'runbooks/case-four', ' ');
        $before = $this->storedBody($pageId);

        $second = $this->ok($this->append($token, 'runbooks/case-four', '/ '.self::SLASH_VALUE." rest of line.\n"));

        $this->assertSame($before." rest of line.\n", $this->storedBody($pageId));
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertArrayNotHasKey('stored_text_redactions', $second);
        $this->assertSame(
            self::TAIL_WARNING.' The redacted text is not returned.',
            $second['warning'] ?? null,
        );
        $this->assertReadbackMatchesDb($second);
    }

    /**
     * PINNED TODAY'S REDACTOR MISS (ruling 6b213016). WikiRedactor's "credentials are"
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

    /*
     * r5 (P1, read as P1a): the fold keeps folding.
     * Case 3 takes a run of slashes, cases 1 and 4 take repeated slash parts, and
     * when case 3 or 4 drops the whole piece, or all of it but trailing whitespace,
     * the whitespace and slashes stored after the final mark are removed and that
     * trailing whitespace joined after it. Strings are built in pieces so no source
     * line pairs a keyword with an assignment.
     */

    private const R5_LEAD = "\nThe cred".'entials are ';

    /** Three appends onto a fresh human page; returns [page id, results]. */
    private function threeCalls(string $token, string $slug, array $pieces, string $start = "Intro page.\n"): array
    {
        $page = $this->humanPage($slug, $start);
        $results = [];
        foreach ($pieces as $piece) {
            $results[] = $this->ok($this->append($token, $slug, $piece));
        }

        return [$page->id, $results];
    }

    private function assertNoRevisionHasSplitValue(int $pageId): void
    {
        foreach (WikiPageRevision::where('page_id', $pageId)->get() as $revision) {
            $this->assertFalse($this->bodyHasSplitValue($revision->body_md), json_encode($revision->body_md));
        }
    }

    /**
     * Named rows, each red before r5 by assertion. The last value is the stored
     * body after the page's "Intro page.\n" line.
     *
     * @return array<string, array{0: array<int, string>, 1: string}>
     */
    public static function r5NamedRows(): array
    {
        $v = self::SPLIT_VALUE;
        $l = self::R5_LEAD;
        $m = '[REDACTED:credential]';

        return [
            // diff:1: "/ %~" folded by case 4 whole; the body stayed mark+space, so "^" was kept.
            'diff:1 "admin " | "/ %~" | "^ rest"' => [[$l.'admin ', '/ %~', "^ rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            // context:1: a "//" or "/ /" piece is kept, then case 3 took only one slash.
            'context:1 "admin" | "//" | "value rest"' => [[$l.'admin', '//', "{$v} rest of line.\nEnd."], "\nThe {$m}// rest of line.\nEnd."],
            'context:1 "admin" | "/ /" | "value rest"' => [[$l.'admin', '/ /', "{$v} rest of line.\nEnd."], "\nThe {$m}/ / rest of line.\nEnd."],
            // context:2: case 1 took "/ /" and its one optional slash part failed on " value".
            'context:2 "admin" | "/ / value rest"' => [[$l.'admin', "/ / {$v} rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            // The mark-and-slash over-fold: case 3 never left its state, so "rest" was lost.
            'over-fold "admin /" | "value" | " rest"' => [[$l.'admin /', $v, " rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            // The sixth spacing (two spaces before the slash): "~^" was kept before r5.
            'sixth spacing "admin " | " / %" | "~^ rest"' => [[$l.'admin ', ' / %', "~^ rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            // P1a, one of the nine whitespace-remainder rows: only whitespace is left after the
            // case 3 fold. Under P1 as first ruled there is no trim and "rest" is lost.
            'P1a "admin /" | "value " | "rest"' => [[$l.'admin /', "{$v} ", "rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            // Repeated slash parts: case 1 takes every further slash
            // part, case 4 every slash part, case 3 a piece's further slashes.
            'case 1 "admin" | "/ % / ~ / ^ rest"' => [[$l.'admin', "/ % / ~ / ^ rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            'case 4 "admin " | "/ % / ~^ rest"' => [[$l.'admin ', "/ % / ~^ rest of line.\nEnd."], "\nThe {$m}  rest of line.\nEnd."],
            'case 3 "admin" | "/" | " / value rest"' => [[$l.'admin', '/', " / {$v} rest of line.\nEnd."], "\nThe {$m}/ rest of line.\nEnd."],
            // Controls: ordinary words after mark plus whitespace are kept, also on the
            // call after a fold where the value has ended.
            'control "admin " | "/ value" | " rest"' => [[$l.'admin ', "/ {$v}", " rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            'control "admin" | "/ value" | " rest"' => [[$l.'admin', "/ {$v}", " rest of line.\nEnd."], "\nThe {$m} rest of line.\nEnd."],
            'control "admin " | "next words stay."' => [[$l.'admin ', "next words stay.\nEnd."], "\nThe {$m} next words stay.\nEnd."],
            // Slash runs as middle pieces after the mark and whitespace.
            'middle "admin " | "//" | "value rest"' => [[$l.'admin ', '//', "{$v} rest of line.\nEnd."], "\nThe {$m} // rest of line.\nEnd."],
            'middle "admin " | "/ /" | "value rest"' => [[$l.'admin ', '/ /', "{$v} rest of line.\nEnd."], "\nThe {$m} / / rest of line.\nEnd."],
        ];
    }

    #[DataProvider('r5NamedRows')]
    public function test_r5_named_split_rows_store_no_value_and_keep_the_words(array $pieces, string $expected): void
    {
        $this->actor();
        $token = $this->token();
        [$pageId] = $this->threeCalls($token, 'runbooks/r5-named', $pieces);

        $stored = $this->storedBody($pageId);
        $this->assertSame(self::MARKER."Intro page.\n".$expected, $stored);
        $this->assertFalse($this->bodyHasSplitValue($stored));
        $this->assertNoRevisionHasSplitValue($pageId);
    }

    /**
     * The trim is reported and counted the same way for the whole piece and for all
     * of it but trailing whitespace. Only bytes after the FINAL mark move;
     * the earlier mark and the text before it are untouched; the earlier revision
     * keeps the removed bytes.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: int}>
     */
    public static function r5TrimRows(): array
    {
        $v = self::SPLIT_VALUE;

        return [
            'case 3, whole piece' => [' /', $v, '', 2],
            'case 3, all but trailing whitespace' => [' /', "{$v} \n", " \n", 2],
            'case 3, slash and line break stored, all but trailing whitespace' => [" /\n", "{$v} ", ' ', 3],
            'case 4, whole piece' => [' ', "/ {$v}", '', 1],
            'case 4, all but trailing whitespace' => ['  ', "/ / {$v}\n", "\n", 2],
        ];
    }

    #[DataProvider('r5TrimRows')]
    public function test_r5_fold_of_the_whole_piece_or_all_but_trailing_whitespace_trims_after_the_final_mark_and_says_so(string $firstTail, string $piece, string $kept, int $bytes): void
    {
        $this->actor();
        $token = $this->token();
        // An earlier mark with whitespace and a slash after it: it must not move.
        $earlier = "Old [REDACTED:credential] / note.\n";
        $page = $this->humanPage('runbooks/r5-trim', $earlier);
        $first = $this->ok($this->append($token, 'runbooks/r5-trim', self::R5_LEAD.'admin'.$firstTail));
        $this->assertSame(1, $first['redactions'] ?? null);
        $before = $this->storedBody($page->id);
        $this->assertSame(self::MARKER.$earlier."\nThe [REDACTED:credential]".$firstTail, $before);

        $second = $this->ok($this->append($token, 'runbooks/r5-trim', $piece));

        $stored = $this->storedBody($page->id);
        $this->assertSame(self::MARKER.$earlier."\nThe [REDACTED:credential]".$kept, $stored);
        $this->assertFalse($this->bodyHasSplitValue($stored));
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertSame(self::TAIL_WARNING.' '.self::trimWarning($bytes).' The redacted text is not returned.', $second['warning'] ?? null);
        $this->assertSame(1, $second['stored_text_redactions'] ?? null);
        $this->assertStringContainsString('removed when the start of body_md dropped into that mark was the whole piece, or all of it but trailing whitespace', (string) ($second['stored_text_warning'] ?? ''));
        $revisions = WikiPageRevision::where('page_id', $page->id)->orderBy('id')->pluck('body_md')->all();
        $this->assertSame([$before, $stored], array_slice($revisions, -2));
        $this->assertNoRevisionHasSplitValue($page->id);
        $this->assertReadbackMatchesDb($second);
    }

    /**
     * No stored byte changes when any non-whitespace is left after the folded run
     * (including after whitespace or a line break), or when the body ends in other text.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: int}>
     */
    public static function r5NoTrimRows(): array
    {
        $v = self::SPLIT_VALUE;
        $l = self::R5_LEAD;

        return [
            'case 3, words left' => [$l.'admin /', "{$v} more words.", "\nThe [REDACTED:credential] / more words.", 1],
            'case 3, whitespace then words left' => [$l.'admin /', "{$v} \nmore words.", "\nThe [REDACTED:credential] / \nmore words.", 1],
            'case 4, words left' => [$l.'admin ', "/ {$v} more words.", "\nThe [REDACTED:credential]  more words.", 1],
            'case 4, a slash left after whitespace' => [$l.'admin ', "/ {$v} /", "\nThe [REDACTED:credential]  /", 1],
            'body ends in other text' => ["\nPlain text ", '/ slash words.', "\nPlain text / slash words.", 0],
        ];
    }

    #[DataProvider('r5NoTrimRows')]
    public function test_r5_no_stored_byte_changes_when_text_is_left_or_the_body_ends_in_other_text(string $first, string $piece, string $expected, int $redactions): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/r5-no-trim', "Intro page.\n");
        $this->ok($this->append($token, 'runbooks/r5-no-trim', $first));
        $before = $this->storedBody($page->id);

        $second = $this->ok($this->append($token, 'runbooks/r5-no-trim', $piece));

        $stored = $this->storedBody($page->id);
        $this->assertSame(self::MARKER."Intro page.\n".$expected, $stored);
        $this->assertStringStartsWith($before, $stored);
        $this->assertFalse($this->bodyHasSplitValue($stored));
        $this->assertArrayNotHasKey('stored_text_redactions', $second);
        $this->assertStringNotContainsString('byte(s) of whitespace and slashes', (string) ($second['warning'] ?? ''));
        if ($redactions === 0) {
            $this->assertArrayNotHasKey('redactions', $second);
        } else {
            $this->assertSame($redactions, $second['redactions'] ?? null);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function threePieceSpacings(): array
    {
        $rows = [];
        foreach (array_keys(self::everySplitSpacings()) as $label) {
            $rows[$label] = [$label];
        }

        return $rows;
    }

    public function test_three_piece_table_has_the_expected_size(): void
    {
        $rows = 0;
        foreach (self::everySplitSpacings() as $spacing) {
            $n = strlen(self::everySplitText($spacing));
            $rows += intdiv(($n - 1) * ($n - 2), 2);
        }
        $this->assertSame(9132, $rows);
        $this->assertCount(6, self::threePieceSpacings());
    }

    /**
     * r5 three-piece table: each spacing split at every pair of offsets
     * into three appends. Each row asserts that no value character is in the stored
     * body or any revision written, and that the ordinary words after the value are
     * stored whole: the body is the page, the mark, only whitespace or slashes, then
     * " rest of line.\nEnd." (the over-fold check). The appends go through the tool's
     * append path (lock, fold, redactor, compare-and-swap, revision) without the HTTP
     * layer, which the rows above exercise; failing rows are collected and listed.
     */
    #[DataProvider('threePieceSpacings')]
    public function test_three_piece_table_stores_no_value_character_and_keeps_the_words(string $label): void
    {
        $actor = $this->actor();
        $tool = app(WikiPageAuthoringTool::class);
        $text = self::everySplitText(self::everySplitSpacings()[$label]);
        $n = strlen($text);
        $words = '/\A'.preg_quote(self::MARKER."Intro page.\nIntro.\nThe [REDACTED:credential]", '/').'[\s\/]*'.preg_quote(" rest of line.\nEnd.", '/').'\z/';
        $bad = [];
        $rows = 0;
        $refused = 0;
        for ($a = 1; $a < $n; $a++) {
            for ($b = $a + 1; $b < $n; $b++) {
                $rows++;
                $slug = "runbooks/three-{$a}-{$b}";
                $page = $this->humanPage($slug, "Intro page.\n");
                $pieces = [substr($text, 0, $a), substr($text, $a, $b - $a), substr($text, $b)];
                $calls = 3;
                if (trim($pieces[1]) === '') {
                    // A whitespace-only body_md is refused by validation before any
                    // fold, with nothing written. The row goes on as a caller would:
                    // that whitespace sent at the front of the next piece.
                    $before = $this->storedBody($page->id);
                    $refusal = $tool->update(['slug' => $slug, 'title' => 'Large Page', 'body_md' => $pieces[1], 'mode' => 'append'], null, $actor->id);
                    $this->assertStringEndsWith('Nothing was written; the page was not changed.', (string) ($refusal['error'] ?? ''), "{$label} @{$a},{$b}");
                    $this->assertSame($before, $this->storedBody($page->id));
                    $pieces = [$pieces[0], $pieces[1].$pieces[2]];
                    $calls = 2;
                    $refused++;
                }
                foreach ($pieces as $piece) {
                    $result = $tool->update(['slug' => $slug, 'title' => 'Large Page', 'body_md' => $piece, 'mode' => 'append'], null, $actor->id);
                    $this->assertArrayNotHasKey('error', $result, "{$label} @{$a},{$b}");
                }
                $stored = $this->storedBody($page->id);
                $revisions = WikiPageRevision::where('page_id', $page->id)->pluck('body_md')->all();
                $leak = $this->bodyHasSplitValue($stored);
                foreach ($revisions as $revision) {
                    $leak = $leak || $this->bodyHasSplitValue($revision);
                }
                if ($leak || count($revisions) !== $calls || preg_match($words, $stored) !== 1) {
                    $bad[] = ($leak ? 'LEAK ' : 'OVER-FOLD ')."{$label} @{$a},{$b} ".json_encode(substr($stored, strlen(self::MARKER)));
                }
            }
        }
        $this->assertSame(intdiv(($n - 1) * ($n - 2), 2), $rows);
        // Every whitespace-only middle piece: a run of k whitespace bytes has k(k+1)/2.
        preg_match_all('/\s+/', $text, $runs);
        $this->assertSame(array_sum(array_map(fn (string $r): int => intdiv(strlen($r) * (strlen($r) + 1), 2), $runs[0])), $refused);
        $this->assertSame([], $bad, count($bad).' bad row(s)');
    }

    /** "admin/ / v": redacted whole in one call through the append path. */
    private static function slashSpaceSlashText(): string
    {
        return "Intro.\nThe cred".'entials are admin/ / '.self::SPLIT_VALUE." rest of line.\nEnd.";
    }

    /** @return array<string, array{0: int}> */
    public static function slashSpaceSlashOffsets(): array
    {
        $rows = [];
        for ($offset = 1; $offset < strlen(self::slashSpaceSlashText()); $offset++) {
            $rows["admin/ / v @{$offset}"] = [$offset];
        }

        return $rows;
    }

    public function test_slash_space_slash_shapes_are_redacted_whole_in_one_call(): void
    {
        $this->assertCount(57, self::slashSpaceSlashOffsets());
        $this->actor();
        $token = $this->token();
        $v = self::SPLIT_VALUE;
        foreach (['admin/ / '.$v, 'admin//'.$v, 'admin/ /'.$v, 'admin / /'.$v] as $index => $shape) {
            $page = $this->humanPage("runbooks/one-call-{$index}", "Intro page.\n");
            $this->ok($this->append($token, "runbooks/one-call-{$index}", "Intro.\nThe cred".'entials are '.$shape." rest of line.\nEnd."));
            $this->assertSame(self::MARKER."Intro page.\nIntro.\nThe [REDACTED:credential] rest of line.\nEnd.", $this->storedBody($page->id), $shape);
        }
    }

    #[DataProvider('slashSpaceSlashOffsets')]
    public function test_slash_space_slash_split_at_every_offset_stores_no_value_and_keeps_the_words(int $offset): void
    {
        $this->actor();
        $token = $this->token();
        $text = self::slashSpaceSlashText();
        [$pageId] = $this->threeCalls($token, 'runbooks/slash-space-slash', [substr($text, 0, $offset), substr($text, $offset)]);

        $stored = $this->storedBody($pageId);
        $this->assertFalse($this->bodyHasSplitValue($stored), json_encode($stored));
        $this->assertMatchesRegularExpression('/\[REDACTED:credential\][\s\/]* rest of line\.\nEnd\.\z/', $stored);
        $this->assertNoRevisionHasSplitValue($pageId);
    }

    /**
     * PINNED REDACTOR BEHAVIOUR. "credentials are user / / pass", with
     * whitespace round both slashes, is left in clear by WikiRedactor even in ONE
     * call (it stores the mark, then the value), so a split of it is not a fold
     * defect and the fold is not widened for it. Redactor ticket, filed at land of #9009 (this shape is added to it):
     * WikiRedactor credentials are pattern misses user/ pass and user/ newline pass.
     * When the redactor is fixed this row goes red, and it and the "user / / pass"
     * example in the docs sentence on slash forms are changed together.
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
     * Pins the body_md fold sentence to the rule at this head (Jeeves whole read
     * 6b214be7): the r3 wording ("starts with no whitespace ... up to its first
     * whitespace") became false when the slash arms were added.
     */
    public function test_update_schema_body_md_states_the_fold_exception_as_it_is(): void
    {
        $token = $this->token();
        $tools = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools');
        $update = collect($tools)->firstWhere('name', 'wiki_update_page');
        $description = $update['inputSchema']['properties']['body_md']['description'];

        $this->assertStringContainsString('(exception: if the stored body ends in a [REDACTED:credential] mark, or in that mark followed by whitespace or slashes, the start of body_md can be treated as the rest of the redacted value and not stored; the response then says so in warning and counts it as a redaction; when that is the whole piece, or all of it but trailing whitespace, the whitespace and slashes stored after the mark are also removed, and the response says so and counts it in stored_text_redactions)', $description);
        $this->assertStringNotContainsString('followed by whitespace or a slash,', $description);
        $this->assertStringNotContainsString('starts with no whitespace', $description);
        $this->assertStringNotContainsString('up to its first whitespace', $description);
    }
}
