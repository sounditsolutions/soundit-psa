<?php

namespace Tests\Feature\Chet;

use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\WikiPage;
use App\Support\McpConfig;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * wiki_update_page append mode is for global pages only: a call with a client_id
 * and mode "append" is refused before any page lookup, and nothing is written.
 * Every call goes through the real MCP staff entry point. Synthetic data only.
 */
class WikiPageAppendClientScopeTest extends TestCase
{
    use RefreshDatabase;

    private const READBACK_NOTE = 'body_sha256 and body_bytes describe the page body as stored after redaction and the AI-draft marker, read back after the write. They will not match a copy of the text you sent if anything was redacted or the marker line was added or rewritten.';

    private const REFUSAL = '{"error":"wiki_update_page append mode is for global pages only; use replace mode for a client page. Nothing was written; the page was not changed."}';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('wiki_enabled', '1');

        User::factory()->create(['name' => 'Human First']);
        $chet = User::factory()->create(['name' => 'Chet']);
        Setting::setValue('triage_system_user_id', (string) $chet->id);
    }

    private function callTool(string $token, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'wiki_update_page', 'arguments' => $arguments],
            ]);
    }

    /** @return array<int, array<string, mixed>> every page row as stored, with its revision count */
    private function snapshot(): array
    {
        return DB::table('wiki_pages')->orderBy('id')->get()->map(fn ($row): array => (array) $row + [
            'revision_count' => DB::table('wiki_page_revisions')->where('page_id', $row->id)->count(),
        ])->all();
    }

    public function test_client_scoped_append_is_refused_before_lookup_and_writes_nothing(): void
    {
        $token = McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
        );
        $client = Client::factory()->create();
        foreach ([null, $client->id] as $clientId) {
            WikiPage::factory()->create([
                'scope' => $clientId === null ? WikiScope::Global : WikiScope::Client,
                'client_id' => $clientId,
                'slug' => 'runbooks/vpn-reset',
                'title' => 'Original',
                'kind' => WikiPageKind::Runbook,
                'body_md' => "## Steps\n\nOriginal.\n",
            ]);
        }
        $before = $this->snapshot();
        $this->assertCount(2, $before);

        // Every query that names the wiki_pages table, recorded only while armed.
        // prepare() reads the client and actor rows before the refusal; those are
        // allowed. The refusal itself must run no query on the page table.
        $pageQueries = [];
        $armed = false;
        DB::listen(function (QueryExecuted $query) use (&$pageQueries, &$armed): void {
            if ($armed && preg_match('/\bwiki_pages\b/', $query->sql) === 1) {
                $pageQueries[] = $query->sql;
            }
        });

        // The client's own page exists; a slug with no page in that client's scope
        // gets the same refusal, so the refusal comes before the lookup.
        foreach (['runbooks/vpn-reset', 'runbooks/no-such-page'] as $slug) {
            $armed = true;
            $response = $this->callTool($token, [
                'client_id' => $client->id,
                'slug' => $slug,
                'title' => 'Appended',
                'body_md' => "\nMore steps.\n",
                'mode' => 'append',
            ]);
            $armed = false;
            $this->assertSame([], $pageQueries, $slug.': the refusal ran a query on wiki_pages');

            $response->assertOk();
            $this->assertTrue((bool) $response->json('result.isError'), $slug);
            $this->assertSame(self::REFUSAL, (string) $response->json('result.content.0.text'), $slug);
        }

        // Body, title, meta, every column and the revision count of both rows unchanged.
        $this->assertSame($before, $this->snapshot());

        // Positive control: the listener does see a query on wiki_pages.
        $armed = true;
        $this->snapshot();
        $armed = false;
        $this->assertNotSame([], $pageQueries);

        // Audited like the tool's other refusals: one error row per call, carrying the message.
        $audits = McpAuditLog::where('method', 'tools/call')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $this->assertSame('wiki_update_page', $audit->tool_name);
            $this->assertSame('error', $audit->status);
            $this->assertSame(json_decode(self::REFUSAL, true)['error'], $audit->error_message);
            $this->assertSame($client->id, $audit->arguments['client_id']);
        }
    }

    public function test_explicit_replace_mode_with_client_id_updates_the_client_page(): void
    {
        $this->travelTo(now()->startOfSecond());
        $token = McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
        );
        $client = Client::factory()->create();
        $page = WikiPage::factory()->create([
            'scope' => WikiScope::Client,
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Original',
            'kind' => WikiPageKind::Runbook,
            'body_md' => "## Steps\n\nOriginal.\n",
        ]);

        $response = $this->callTool($token, [
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Replaced',
            'body_md' => "## Steps\n\nReplaced.\n",
            'mode' => 'replace',
        ]);

        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertFalse((bool) $response->json('result.isError'), $text);
        $stored = (string) DB::table('wiki_pages')->where('id', $page->id)->value('body_md');
        $this->assertSame("> AI-authored draft by Chet.\n\n## Steps\n\nReplaced.", $stored);
        $revision = $page->fresh()->revisions()->firstOrFail();
        $this->assertSame([
            'page_id' => $page->id,
            'revision_id' => $revision->id,
            'scope' => 'client',
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Replaced',
            'kind' => 'runbook',
            'ai_authored' => true,
            'body_sha256' => hash('sha256', $stored),
            'body_bytes' => strlen($stored),
            'readback_note' => self::READBACK_NOTE,
        ], json_decode($text, true));
        $this->assertSame('client', $revision->source_refs[0]['scope']);
        $this->assertSame($client->id, $revision->source_refs[0]['client_id']);
    }

    public function test_client_path_create_and_replace_report_redactions_and_store_the_redacted_text(): void
    {
        $token = McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
        );
        $client = Client::factory()->create();
        // Synthetic credential-shaped text only.
        $planted = 'hunter2example';

        $create = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'wiki_create_page', 'arguments' => [
                    'client_id' => $client->id,
                    'slug' => 'runbooks/lab-access',
                    'title' => "Lab password: {$planted}",
                    'body_md' => "## Access\n\nThe lab password: {$planted} rotates weekly.\n",
                ]],
            ]);

        $create->assertOk();
        $createText = (string) $create->json('result.content.0.text');
        $this->assertFalse((bool) $create->json('result.isError'), $createText);
        $page = WikiPage::where('slug', 'runbooks/lab-access')->firstOrFail();
        $row = DB::table('wiki_pages')->where('id', $page->id)->first();
        $this->assertSame('Lab [REDACTED:credential]', $row->title);
        $this->assertSame("> AI-authored draft by Chet.\n\n## Access\n\nThe lab [REDACTED:credential] rotates weekly.", $row->body_md);
        $this->assertSame($client->id, (int) $row->client_id);
        $this->assertSame([
            'page_id' => $page->id,
            'revision_id' => $page->revisions()->firstOrFail()->id,
            'scope' => 'client',
            'client_id' => $client->id,
            'slug' => 'runbooks/lab-access',
            'title' => 'Lab [REDACTED:credential]',
            'kind' => 'runbook',
            'ai_authored' => true,
            'body_sha256' => hash('sha256', $row->body_md),
            'body_bytes' => strlen($row->body_md),
            'readback_note' => self::READBACK_NOTE,
            'redactions' => 2,
            'warning' => self::redactionWarning(2),
        ], json_decode($createText, true));

        $replace = $this->callTool($token, [
            'client_id' => $client->id,
            'slug' => 'runbooks/lab-access',
            'title' => 'Lab Access',
            'body_md' => "## Access\n\nThe lab token = {$planted} rotates weekly.\n",
            'change_summary' => 'Lab secret: '.$planted,
        ]);

        $replace->assertOk();
        $replaceText = (string) $replace->json('result.content.0.text');
        $this->assertFalse((bool) $replace->json('result.isError'), $replaceText);
        $row = DB::table('wiki_pages')->where('id', $page->id)->first();
        $this->assertSame('Lab Access', $row->title);
        $this->assertSame("> AI-authored draft by Chet.\n\n## Access\n\nThe lab [REDACTED:credential] rotates weekly.", $row->body_md);
        $latest = $page->fresh()->revisions()->firstOrFail();
        $this->assertSame('Lab [REDACTED:credential]', $latest->change_summary);
        $this->assertSame([
            'page_id' => $page->id,
            'revision_id' => $latest->id,
            'scope' => 'client',
            'client_id' => $client->id,
            'slug' => 'runbooks/lab-access',
            'title' => 'Lab Access',
            'kind' => 'runbook',
            'ai_authored' => true,
            'body_sha256' => hash('sha256', $row->body_md),
            'body_bytes' => strlen($row->body_md),
            'readback_note' => self::READBACK_NOTE,
            'redactions' => 2,
            'warning' => self::redactionWarning(2),
        ], json_decode($replaceText, true));

        // No stored column and no revision holds the planted value.
        $this->assertSame(0, DB::table('wiki_pages')->where('body_md', 'like', "%{$planted}%")->orWhere('title', 'like', "%{$planted}%")->count());
        $this->assertSame(0, DB::table('wiki_page_revisions')->where('body_md', 'like', "%{$planted}%")->orWhere('change_summary', 'like', "%{$planted}%")->count());
    }

    private static function redactionWarning(int $count): string
    {
        return "Across title, body and change summary, the text this call stored has {$count} more [REDACTED:credential] mark(s) than the same text before redaction (in append mode, the joined body). That is a count of marks, not of credentials found: it is net of any marks already in the text that a new mark replaced, and one mark can also stand for a whole field the redactor could not scan. The redacted text is not returned.";
    }
}
