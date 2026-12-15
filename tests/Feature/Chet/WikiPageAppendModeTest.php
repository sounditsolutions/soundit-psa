<?php

namespace Tests\Feature\Chet;

use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Setting;
use App\Models\User;
use App\Models\WikiPage;
use App\Models\WikiPageRevision;
use App\Support\McpConfig;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * wiki_update_page append mode, readback hash and redaction warning (card 2CI0uMZF).
 * Every call goes through the real MCP staff entry point. Synthetic data only.
 */
class WikiPageAppendModeTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = "> AI-authored draft by Chet.\n\n";

    private const SECRET = 'Hunter2Xyzzy99';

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
        $second = $this->ok($this->append($token, 'runbooks/split-secret', 'word is '.self::SECRET.", rotate nightly.\n"));

        $stored = $this->storedBody($created['page_id']);
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertStringNotContainsString('ter2Xyzzy', $stored);
        $this->assertSame(self::MARKER."## Access\nThe service account [REDACTED:credential] rotate nightly.\n", $stored);
        $this->assertReadbackMatchesDb($second);

        // The redaction began inside text stored by the earlier call, so the response says so.
        $this->assertSame(1, $second['redactions'] ?? null);
        $this->assertSame(1, $second['stored_text_redactions'] ?? null);
        $this->assertStringContainsString('already stored on the page before this call', (string) ($second['stored_text_warning'] ?? ''));
        $this->assertStringNotContainsString(self::SECRET, json_encode($second));

        foreach (WikiPageRevision::where('page_id', $created['page_id'])->get() as $revision) {
            $this->assertStringNotContainsString(self::SECRET, $revision->body_md);
        }
    }

    public function test_redaction_warning_counts_new_redactions_and_never_echoes_redacted_text(): void
    {
        $this->actor();
        $token = $this->token();
        $page = $this->humanPage('runbooks/warned', "## Access\n");

        $response = $this->append($token, 'runbooks/warned', "\nThe admin password is ".self::SECRET.".\nThe backup token: AltSecret4455.\n", [
            'title' => 'Warned secret: TitleSecret77',
            'change_summary' => 'summary pwd=SummarySecret88',
        ]);
        $result = $this->ok($response);

        $this->assertSame(4, $result['redactions']);
        $this->assertSame(
            'This call replaced 4 credential-shaped string(s) with [REDACTED:credential] before storage. The redacted text is not returned.',
            $result['warning'],
        );
        // Only the added piece was redacted, so nothing stored earlier changed.
        $this->assertArrayNotHasKey('stored_text_redactions', $result);
        $this->assertArrayNotHasKey('stored_text_warning', $result);

        $raw = (string) $response->getContent();
        foreach ([self::SECRET, 'AltSecret4455', 'TitleSecret77', 'SummarySecret88'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
            $this->assertStringNotContainsString($secret, $this->storedBody($page->id).$page->fresh()->title);
        }
        $this->assertReadbackMatchesDb($result);

        // Replace mode carries the same warning.
        $replace = $this->ok($this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/warned',
            'title' => 'Warned',
            'body_md' => 'The admin password is '.self::SECRET.".\n",
        ]));
        $this->assertSame(1, $replace['redactions']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($replace));
    }

    public function test_append_that_redacts_text_saved_earlier_in_the_editor_says_so_separately(): void
    {
        $this->actor();
        $token = $this->token();
        // The web editor does not redact, so this credential is stored as typed.
        $page = $this->humanPage('runbooks/editor-secret', "## Access\n\nThe admin password is ".self::SECRET."\n");

        $result = $this->ok($this->append($token, 'runbooks/editor-secret', "\n## Notes\n\nNothing secret here.\n"));

        $this->assertSame(1, $result['redactions'] ?? null);
        $this->assertSame(1, $result['stored_text_redactions'] ?? null);
        $this->assertStringNotContainsString(self::SECRET, $this->storedBody($page->id));
        $this->assertStringNotContainsString(self::SECRET, json_encode($result));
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

    /** @return array<string, array{0: mixed}> */
    public static function unknownModes(): array
    {
        return [
            'other word' => ['prepend'],
            'upper case' => ['APPEND'],
            'empty' => [''],
            'array' => [['append']],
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

        $this->assertStringContainsString('rolled back', $text);
        $this->assertStringContainsString('the page was not changed', $text);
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
}
