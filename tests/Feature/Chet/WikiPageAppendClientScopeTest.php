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

        // The client's own page exists; a slug with no page in that client's scope
        // gets the same refusal, so the refusal comes before the lookup.
        foreach (['runbooks/vpn-reset', 'runbooks/no-such-page'] as $slug) {
            $response = $this->callTool($token, [
                'client_id' => $client->id,
                'slug' => $slug,
                'title' => 'Appended',
                'body_md' => "\nMore steps.\n",
                'mode' => 'append',
            ]);

            $response->assertOk();
            $this->assertTrue((bool) $response->json('result.isError'), $slug);
            $this->assertSame(self::REFUSAL, (string) $response->json('result.content.0.text'), $slug);
        }

        // Body, title, meta, every column and the revision count of both rows unchanged.
        $this->assertSame($before, $this->snapshot());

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
}
