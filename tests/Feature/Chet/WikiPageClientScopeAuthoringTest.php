<?php

namespace Tests\Feature\Chet;

use App\Enums\WikiAuthorType;
use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\WikiPage;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Optional client_id on wiki_create_page / wiki_update_page.
 *
 * With client_id the page is scope Client for that client; without it the
 * global path is unchanged. Update finds a page in exactly one scope, so no
 * call touches a page in another scope or moves a page between scopes.
 */
class WikiPageClientScopeAuthoringTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('wiki_enabled', '1');

        User::factory()->create(['name' => 'Human First']);
        $this->actor = User::factory()->create(['name' => 'Chet']);
        Setting::setValue('triage_system_user_id', (string) $this->actor->id);
    }

    private function token(): string
    {
        return McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
        );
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

    private function text(TestResponse $response): string
    {
        return (string) $response->json('result.content.0.text');
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        return json_decode($this->text($response), true) ?? [];
    }

    private function assertOkResult(TestResponse $response): void
    {
        $response->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    private function assertRefused(TestResponse $response, string $expected): void
    {
        $response->assertOk();
        $this->assertTrue((bool) $response->json('result.isError'), $this->text($response));
        $this->assertStringContainsString($expected, $this->text($response));
    }

    private function page(string $slug, ?Client $client, string $body = "## Steps\n\nOriginal.\n"): WikiPage
    {
        return WikiPage::factory()->create([
            'scope' => $client === null ? WikiScope::Global : WikiScope::Client,
            'client_id' => $client?->id,
            'slug' => $slug,
            'title' => 'Original '.($client === null ? 'global' : 'client '.$client->id),
            'kind' => WikiPageKind::Runbook,
            'body_md' => $body,
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(WikiPage $page): array
    {
        $fresh = $page->fresh();

        return [
            'scope' => $fresh->scope->value,
            'client_id' => $fresh->client_id,
            'slug' => $fresh->slug,
            'title' => $fresh->title,
            'body_md' => $fresh->body_md,
            'meta' => $fresh->meta,
            'revisions' => $fresh->revisions()->count(),
        ];
    }

    // ── Bar 1: the client must exist ──────────────────────────────────────

    public function test_create_and_update_refuse_a_client_that_does_not_exist(): void
    {
        $token = $this->token();
        $missing = (int) (Client::max('id') ?? 0) + 1000;

        foreach (['wiki_create_page', 'wiki_update_page'] as $tool) {
            $response = $this->callTool($token, $tool, [
                'client_id' => $missing,
                'slug' => 'runbooks/printer-reset',
                'title' => 'Printer Reset',
                'body_md' => "## Steps\n\nPower cycle.\n",
            ]);

            $this->assertRefused($response, "Client {$missing} not found for {$tool}.");
        }

        $this->assertSame(0, WikiPage::count());
    }

    public function test_create_refuses_a_soft_deleted_client(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $client->delete();

        $response = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/printer-reset',
            'title' => 'Printer Reset',
            'body_md' => "## Steps\n\nPower cycle.\n",
        ]);

        $this->assertRefused($response, "Client {$client->id} not found for wiki_create_page.");
        $this->assertSame(0, WikiPage::count());
    }

    public function test_update_refuses_a_soft_deleted_client(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $page = $this->page('runbooks/printer-reset', $client);
        $before = $this->snapshot($page);
        $client->delete();

        $response = $this->callTool($token, 'wiki_update_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/printer-reset',
            'title' => 'Printer Reset',
            'body_md' => "## Steps\n\nPower cycle.\n",
        ]);

        $this->assertRefused($response, "Client {$client->id} not found for wiki_update_page.");
        $this->assertSame($before, $this->snapshot($page));
        $this->assertSame(1, WikiPage::count());
    }

    // ── client_id forms: the shared positive-integer parser ───────────────

    public function test_a_digit_string_client_id_with_or_without_outer_whitespace_writes_that_clients_page_and_audits_the_integer(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();

        // The framework trims request strings before the controller reads them,
        // so padded digits name the same client as the bare digit string.
        $forms = ['bare' => (string) $client->id, 'padded' => ' '.$client->id.' '];
        foreach ($forms as $name => $form) {
            $response = $this->callTool($token, 'wiki_create_page', [
                'client_id' => $form,
                'slug' => 'runbooks/digit-string-'.$name,
                'title' => 'Digit String',
                'body_md' => "## Steps\n\nBody.\n",
            ]);

            $this->assertOkResult($response);
            $page = WikiPage::where('slug', 'runbooks/digit-string-'.$name)->firstOrFail();
            $this->assertSame(WikiScope::Client, $page->scope, $name);
            $this->assertSame($client->id, $page->client_id, $name);
        }

        $audits = McpAuditLog::where('method', 'tools/call')->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $this->assertSame($client->id, $audit->arguments['client_id']);
        }
    }

    public function test_non_canonical_client_id_forms_are_refused_and_write_nothing(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $page = $this->page('runbooks/forms', $client);
        $before = $this->snapshot($page);

        // 5.0 is sent as the raw JSON literal: postJson would encode it as 5.
        $float = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"wiki_create_page","arguments":{"client_id":5.0,"slug":"runbooks/forms","title":"Forms","body_md":"## Steps\\n\\nBody.\\n"}}}';
        $raw = $this->call('POST', '/api/mcp/staff', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $float);
        $this->assertRefused($raw, 'client_id 5 is not a positive integer');

        foreach (['0', '-5', '5.0', 'abc'] as $bad) {
            foreach (['wiki_create_page', 'wiki_update_page'] as $tool) {
                $response = $this->callTool($token, $tool, [
                    'client_id' => $bad,
                    'slug' => 'runbooks/forms',
                    'title' => 'Forms',
                    'body_md' => "## Steps\n\nBody.\n",
                ]);

                $this->assertRefused($response, 'is not a positive integer');
            }
        }

        $this->assertSame(1, WikiPage::count());
        $this->assertSame($before, $this->snapshot($page));

        // A refused malformed client_id leaves no client_id key on its audit row.
        $audits = McpAuditLog::where('method', 'tools/call')->get();
        $this->assertCount(9, $audits);
        foreach ($audits as $audit) {
            $this->assertArrayNotHasKey('client_id', (array) $audit->arguments);
        }
    }

    public function test_a_case_variant_client_id_key_puts_no_client_id_on_the_audit_row_and_writes_no_client_page(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();

        foreach (['Client_ID', 'CLIENT_ID'] as $key) {
            $r = $this->callTool($token, 'wiki_create_page', [
                $key => $client->id,
                'slug' => 'runbooks/case-variant',
                'title' => 'Case Variant',
                'body_md' => "## Steps\n\nBody.\n",
            ]);
            $this->assertRefused($r, 'Unsupported MCP argument(s): '.$key);
        }

        $this->assertSame(0, WikiPage::count());
        $this->assertSame(0, WikiPage::where('client_id', $client->id)->count());
        $audits = McpAuditLog::where('method', 'tools/call')->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $this->assertArrayNotHasKey('client_id', (array) $audit->arguments);
        }
    }

    // ── Create on the client path: scope, marker, revision, refs, result ─

    public function test_create_with_client_id_writes_a_client_runbook_with_marker_revision_refs_and_result(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();

        $response = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/printer-reset',
            'title' => 'Printer Reset',
            'body_md' => "## Steps\n\nPower cycle the front-desk printer.\n",
            'change_summary' => 'Client printer runbook',
        ]);

        $this->assertOkResult($response);
        $result = $this->decoded($response);
        $page = WikiPage::findOrFail($result['page_id']);

        // The page row.
        $this->assertSame(WikiScope::Client, $page->scope);
        $this->assertSame($client->id, $page->client_id);
        $this->assertSame('runbooks/printer-reset', $page->slug);
        $this->assertSame(WikiPageKind::Runbook, $page->kind);
        $this->assertNull($page->parent_page_id);
        $this->assertSame(WikiAuthorType::Ai, $page->created_by_type);

        // AI-draft marker and meta.
        $this->assertStringStartsWith("> AI-authored draft by Chet.\n\n## Steps", $page->body_md);
        $this->assertSame(true, $page->meta['ai_authored'] ?? null);
        $this->assertSame($this->actor->id, $page->meta['ai_author_user_id'] ?? null);
        $this->assertSame('wiki_create_page', $page->meta['ai_author_tool'] ?? null);

        // Revision and its source refs carry the real scope and client_id.
        $this->assertSame(1, $page->revisions()->count());
        $revision = $page->revisions()->firstOrFail();
        $this->assertSame(WikiAuthorType::Ai, $revision->author_type);
        $this->assertSame($this->actor->id, $revision->author_id);
        $this->assertSame('Client printer runbook', $revision->change_summary);
        $this->assertSame('mcp_staff', $revision->source_refs[0]['type']);
        $this->assertSame('wiki_create_page', $revision->source_refs[0]['tool']);
        $this->assertSame('client', $revision->source_refs[0]['scope']);
        $this->assertSame($client->id, $revision->source_refs[0]['client_id']);

        // The result carries the real scope and client_id.
        $this->assertSame([
            'page_id' => $page->id,
            'revision_id' => $revision->id,
            'scope' => 'client',
            'client_id' => $client->id,
            'slug' => 'runbooks/printer-reset',
            'title' => 'Printer Reset',
            'kind' => 'runbook',
            'ai_authored' => true,
            'body_sha256' => hash('sha256', $page->body_md),
            'body_bytes' => strlen($page->body_md),
            'readback_note' => 'body_sha256 and body_bytes describe the page body as stored after redaction and the AI-draft marker, read back after the write. They will not match a copy of the text you sent if anything was redacted or the marker line was added or rewritten.',
        ], $result);

        // The audit row records the client and still withholds title and body.
        $audit = McpAuditLog::where('tool_name', 'wiki_create_page')->firstOrFail();
        $this->assertSame('success', $audit->status);
        $this->assertSame($client->id, $audit->arguments['client_id']);
        $this->assertSame('[wiki page title withheld]', $audit->arguments['title']);
        $this->assertSame('[wiki page body withheld]', $audit->arguments['body_md']);
    }

    public function test_client_path_scrubs_credentials_and_keeps_the_slug_rule(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $planted = 'Hunter2Xyzzy99';

        $response = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/vault-access',
            'title' => "Vault password is {$planted}",
            'body_md' => "## Access\n\nThe service account password is {$planted}, rotate nightly.\n",
        ]);

        $this->assertOkResult($response);
        $page = WikiPage::firstOrFail();
        $this->assertSame($client->id, $page->client_id);
        $this->assertStringContainsString('[REDACTED:credential]', $page->body_md);
        $this->assertStringNotContainsString($planted, $page->body_md);
        $this->assertStringNotContainsString($planted, $page->title);
        $this->assertStringContainsString('rotate nightly', $page->body_md);

        // Same slug rule as the global path: out-of-namespace and overview slugs refused.
        foreach (['overview', 'partners/vendor-notes', 'runbooks/'] as $slug) {
            $refused = $this->callTool($token, 'wiki_create_page', [
                'client_id' => $client->id,
                'slug' => $slug,
                'title' => 'Nope',
                'body_md' => "## Notes\n\nNope.\n",
            ]);
            $this->assertRefused($refused, 'slug must');
        }
        $this->assertSame(1, WikiPage::count());
    }

    // ── Bar 2: update finds the page by (Client, client_id, slug) only ────

    public function test_update_with_client_id_updates_only_that_clients_page_with_marker_revision_and_refs(): void
    {
        $token = $this->token();
        $clientA = Client::factory()->create();
        $clientB = Client::factory()->create();
        $global = $this->page('runbooks/vpn-reset', null);
        $pageA = $this->page('runbooks/vpn-reset', $clientA);
        $pageB = $this->page('runbooks/vpn-reset', $clientB);
        $globalBefore = $this->snapshot($global);
        $pageBBefore = $this->snapshot($pageB);

        $response = $this->callTool($token, 'wiki_update_page', [
            'client_id' => $clientA->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'VPN Reset for A',
            'body_md' => "## Steps\n\nReset the tunnel.\n",
            'change_summary' => 'Client A practice',
        ]);

        $this->assertOkResult($response);
        $result = $this->decoded($response);
        $this->assertSame($pageA->id, $result['page_id']);
        $this->assertSame('client', $result['scope']);
        $this->assertSame($clientA->id, $result['client_id']);

        $fresh = $pageA->fresh();
        $this->assertSame(WikiScope::Client, $fresh->scope);
        $this->assertSame($clientA->id, $fresh->client_id);
        $this->assertSame('VPN Reset for A', $fresh->title);
        $this->assertStringStartsWith("> AI-authored draft by Chet.\n\n## Steps", $fresh->body_md);
        $this->assertSame(true, $fresh->meta['ai_authored'] ?? null);
        $this->assertSame('wiki_update_page', $fresh->meta['ai_author_tool'] ?? null);
        $this->assertSame(1, $fresh->revisions()->count());
        $revision = $fresh->revisions()->firstOrFail();
        $this->assertSame(WikiAuthorType::Ai, $revision->author_type);
        $this->assertSame('Client A practice', $revision->change_summary);
        $this->assertSame('client', $revision->source_refs[0]['scope']);
        $this->assertSame($clientA->id, $revision->source_refs[0]['client_id']);
        $this->assertSame($result['revision_id'], $revision->id);

        // Neither the global page nor client B's same-slug page moved.
        $this->assertSame($globalBefore, $this->snapshot($global));
        $this->assertSame($pageBBefore, $this->snapshot($pageB));
    }

    public function test_update_with_client_id_never_touches_a_global_page(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $global = $this->page('runbooks/vpn-reset', null);
        $before = $this->snapshot($global);

        $response = $this->callTool($token, 'wiki_update_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Hijack',
            'body_md' => "## Steps\n\nShould not land on the global page.\n",
        ]);

        $this->assertRefused($response, "Wiki page 'runbooks/vpn-reset' not found in client {$client->id} scope.");
        $this->assertSame($before, $this->snapshot($global));
        $this->assertSame(1, WikiPage::count());
    }

    public function test_update_without_client_id_never_touches_a_client_page(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $clientPage = $this->page('runbooks/vpn-reset', $client);
        $before = $this->snapshot($clientPage);

        $response = $this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Hijack',
            'body_md' => "## Steps\n\nShould not land on the client page.\n",
        ]);

        $this->assertRefused($response, "Global wiki page 'runbooks/vpn-reset' not found.");
        $this->assertSame($before, $this->snapshot($clientPage));
        $this->assertSame(1, WikiPage::count());
    }

    public function test_update_with_client_a_never_touches_client_bs_same_slug_page(): void
    {
        $token = $this->token();
        $clientA = Client::factory()->create();
        $clientB = Client::factory()->create();
        $pageB = $this->page('runbooks/vpn-reset', $clientB);
        $before = $this->snapshot($pageB);

        $response = $this->callTool($token, 'wiki_update_page', [
            'client_id' => $clientA->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Hijack',
            'body_md' => "## Steps\n\nShould not land on client B.\n",
        ]);

        $this->assertRefused($response, "Wiki page 'runbooks/vpn-reset' not found in client {$clientA->id} scope.");
        $this->assertSame($before, $this->snapshot($pageB));
        $this->assertSame(1, WikiPage::count());
    }

    public function test_update_with_client_id_refuses_an_archived_or_non_runbook_client_page(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $archived = $this->page('runbooks/old', $client);
        $archived->forceFill(['is_archived' => true])->save();
        $note = WikiPage::factory()->forClient($client)->create(['slug' => 'runbooks/a-note', 'kind' => WikiPageKind::Note]);
        $archivedBefore = $this->snapshot($archived);
        $noteBefore = $this->snapshot($note);

        $this->assertRefused($this->callTool($token, 'wiki_update_page', [
            'client_id' => $client->id, 'slug' => 'runbooks/old', 'title' => 'X', 'body_md' => "## X\n\nX.\n",
        ]), "Wiki page 'runbooks/old' not found in client {$client->id} scope.");
        $this->assertRefused($this->callTool($token, 'wiki_update_page', [
            'client_id' => $client->id, 'slug' => 'runbooks/a-note', 'title' => 'X', 'body_md' => "## X\n\nX.\n",
        ]), 'wiki_update_page can only update runbook/SOP pages.');

        $this->assertSame($archivedBefore, $this->snapshot($archived));
        $this->assertSame($noteBefore, $this->snapshot($note));
    }

    // ── No call moves a page between scopes; create keeps scopes apart ───

    public function test_create_with_client_id_beside_existing_global_and_other_client_pages_creates_a_new_row(): void
    {
        $token = $this->token();
        $clientA = Client::factory()->create();
        $clientB = Client::factory()->create();
        $global = $this->page('runbooks/vpn-reset', null);
        $pageB = $this->page('runbooks/vpn-reset', $clientB);
        $globalBefore = $this->snapshot($global);
        $pageBBefore = $this->snapshot($pageB);

        $response = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $clientA->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'VPN Reset for A',
            'body_md' => "## Steps\n\nClient A copy.\n",
        ]);

        $this->assertOkResult($response);
        $result = $this->decoded($response);
        $this->assertNotContains($result['page_id'], [$global->id, $pageB->id]);
        $this->assertSame($clientA->id, WikiPage::findOrFail($result['page_id'])->client_id);
        $this->assertSame(3, WikiPage::where('slug', 'runbooks/vpn-reset')->count());
        $this->assertSame($globalBefore, $this->snapshot($global));
        $this->assertSame($pageBBefore, $this->snapshot($pageB));

        // A second create in the same client scope is refused, not merged.
        $again = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $clientA->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Dup',
            'body_md' => "## Steps\n\nDup.\n",
        ]);
        $this->assertRefused($again, "Wiki page 'runbooks/vpn-reset' already exists in this scope.");
        $this->assertSame(3, WikiPage::where('slug', 'runbooks/vpn-reset')->count());
    }

    public function test_create_without_client_id_beside_an_existing_client_page_creates_a_global_row(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $clientPage = $this->page('runbooks/vpn-reset', $client);
        $before = $this->snapshot($clientPage);

        $response = $this->callTool($token, 'wiki_create_page', [
            'slug' => 'runbooks/vpn-reset',
            'title' => 'VPN Reset',
            'body_md' => "## Steps\n\nGlobal copy.\n",
        ]);

        $this->assertOkResult($response);
        $result = $this->decoded($response);
        $this->assertSame('global', $result['scope']);
        $this->assertNull($result['client_id']);
        $this->assertNotSame($clientPage->id, $result['page_id']);
        $this->assertSame($before, $this->snapshot($clientPage));
    }

    // ── Without client_id: the global path, pinned exact ─────────────────
    //
    // These pin the exact result text, stored row, revision refs and refusal
    // texts of the no-client path. The result text carries the readback keys
    // (body_sha256, body_bytes, readback_note) after the page fields; the
    // refusal texts are the same strings as before client_id was accepted.

    public function test_without_client_id_create_and_update_results_match_the_pinned_shape_with_readback(): void
    {
        $this->travelTo(now()->startOfSecond());
        $token = $this->token();

        $create = $this->callTool($token, 'wiki_create_page', [
            'slug' => 'runbooks/pin-global',
            'title' => 'Pin Global',
            'body_md' => "## Steps\n\nGlobal body.\n",
            'change_summary' => 'Pin create',
        ]);
        $this->assertOkResult($create);
        $page = WikiPage::where('slug', 'runbooks/pin-global')->firstOrFail();
        $revision = $page->revisions()->firstOrFail();

        $this->assertSame(
            '{"page_id":'.$page->id.',"revision_id":'.$revision->id.',"scope":"global","client_id":null,'
            .'"slug":"runbooks/pin-global","title":"Pin Global","kind":"runbook","ai_authored":true,'
            .'"body_sha256":"'.hash('sha256', $page->body_md).'","body_bytes":'.strlen($page->body_md).','
            .'"readback_note":"body_sha256 and body_bytes describe the page body as stored after redaction and the AI-draft marker, read back after the write. They will not match a copy of the text you sent if anything was redacted or the marker line was added or rewritten."}',
            $this->text($create),
        );
        $this->assertSame("> AI-authored draft by Chet.\n\n## Steps\n\nGlobal body.", $page->body_md);
        $this->assertSame(WikiScope::Global, $page->scope);
        $this->assertNull($page->client_id);
        $this->assertSame([[
            'type' => 'mcp_staff',
            'tool' => 'wiki_create_page',
            'actor_user_id' => $this->actor->id,
            'scope' => 'global',
            'client_id' => null,
            'submitted_at' => now()->toIso8601String(),
        ]], $revision->source_refs);

        $update = $this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/pin-global',
            'title' => 'Pin Global 2',
            'body_md' => "## Steps\n\nGlobal body two.\n",
        ]);
        $this->assertOkResult($update);
        $page = $page->fresh();
        $latest = $page->revisions()->first();
        $this->assertSame(
            '{"page_id":'.$page->id.',"revision_id":'.$latest->id.',"scope":"global","client_id":null,'
            .'"slug":"runbooks/pin-global","title":"Pin Global 2","kind":"runbook","ai_authored":true,'
            .'"body_sha256":"'.hash('sha256', $page->body_md).'","body_bytes":'.strlen($page->body_md).','
            .'"readback_note":"body_sha256 and body_bytes describe the page body as stored after redaction and the AI-draft marker, read back after the write. They will not match a copy of the text you sent if anything was redacted or the marker line was added or rewritten."}',
            $this->text($update),
        );
        $this->assertSame('Updated by MCP wiki_update_page', $latest->change_summary);
        $this->assertSame([[
            'type' => 'mcp_staff',
            'tool' => 'wiki_update_page',
            'actor_user_id' => $this->actor->id,
            'scope' => 'global',
            'client_id' => null,
            'submitted_at' => now()->toIso8601String(),
        ]], $latest->source_refs);

        // The audit row of a no-client call carries no client_id key.
        $audits = McpAuditLog::where('method', 'tools/call')->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $this->assertArrayNotHasKey('client_id', $audit->arguments);
        }
    }

    public function test_without_client_id_refusals_are_unchanged_byte_for_byte(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $this->page('runbooks/client-only', $client);
        $this->page('runbooks/existing', null);
        WikiPage::factory()->create(['slug' => 'runbooks/a-note', 'kind' => WikiPageKind::Note]);
        $body = "## Steps\n\nBody.\n";

        $cases = [
            ['wiki_update_page', ['slug' => 'runbooks/missing', 'title' => 'T', 'body_md' => $body], '{"error":"Global wiki page \'runbooks/missing\' not found."}'],
            ['wiki_update_page', ['slug' => 'runbooks/client-only', 'title' => 'T', 'body_md' => $body], '{"error":"Global wiki page \'runbooks/client-only\' not found."}'],
            ['wiki_update_page', ['slug' => 'runbooks/a-note', 'title' => 'T', 'body_md' => $body], '{"error":"wiki_update_page can only update runbook/SOP pages."}'],
            ['wiki_create_page', ['slug' => 'runbooks/existing', 'title' => 'T', 'body_md' => $body], '{"error":"Wiki page \'runbooks/existing\' already exists in this scope."}'],
            ['wiki_create_page', ['slug' => 'partners/x', 'title' => 'T', 'body_md' => $body], '{"error":"slug must start with runbooks/ or sops/ and include a page name."}'],
            ['wiki_create_page', ['slug' => 'Bad Slug', 'title' => 'T', 'body_md' => $body], '{"error":"slug must be a lowercase wiki slug under runbooks/ or sops/."}'],
            ['wiki_create_page', ['slug' => 'runbooks/x', 'title' => '', 'body_md' => $body], '{"error":"title is required and must be 255 characters or fewer."}'],
            ['wiki_create_page', ['slug' => 'runbooks/x', 'title' => 'T', 'body_md' => ' '], '{"error":"body_md is required and must be 200000 characters or fewer."}'],
        ];

        $before = WikiPage::orderBy('id')->get()->map(fn (WikiPage $p) => $this->snapshot($p))->all();

        foreach ($cases as [$tool, $arguments, $expected]) {
            $response = $this->callTool($token, $tool, $arguments);
            $response->assertOk();
            $this->assertTrue((bool) $response->json('result.isError'));
            $this->assertSame($expected, $this->text($response), $tool.' '.$arguments['slug']);
        }

        $this->assertSame($before, WikiPage::orderBy('id')->get()->map(fn (WikiPage $p) => $this->snapshot($p))->all());

        Setting::setValue('wiki_enabled', '0');
        $off = $this->callTool($token, 'wiki_create_page', ['slug' => 'runbooks/x', 'title' => 'T', 'body_md' => $body]);
        $this->assertSame('{"error":"The wiki is not enabled."}', $this->text($off));
    }

    // ── The token's own grant still gates the client path ───────────────

    public function test_a_token_without_the_grant_is_refused_on_the_client_path(): void
    {
        $client = Client::factory()->create();
        $factsOnly = McpConfig::rotateStaffToken(allowedTools: ['wiki_add_fact'], label: 'facts-only', aiActor: true);

        foreach (['wiki_create_page', 'wiki_update_page'] as $tool) {
            $response = $this->callTool($factsOnly, $tool, [
                'client_id' => $client->id,
                'slug' => 'runbooks/printer-reset',
                'title' => 'Printer Reset',
                'body_md' => "## Steps\n\nPower cycle.\n",
            ]);
            $this->assertRefused($response, 'not allowed for this token');
        }

        $this->assertSame(0, WikiPage::count());
    }

    // ── Refusal arms that audit before client_id is parsed ──────────────

    public function test_refusal_arms_before_parsing_audit_only_a_positive_integer_client_id(): void
    {
        $client = Client::factory()->create();
        $granted = $this->token();
        $factsOnly = McpConfig::rotateStaffToken(allowedTools: ['wiki_add_fact'], label: 'facts-only', aiActor: true);

        // Two arms audit the caller's raw arguments: the grant denial, and
        // execute_at on a tool that cannot be scheduled.
        $arms = [
            'denial' => [$factsOnly, [], 'not allowed for this token'],
            'execute_at' => [$granted, ['execute_at' => '2030-01-01T00:00:00Z'], 'unsupported_scheduling_type:wiki_create_page'],
        ];

        foreach ($arms as $arm => [$token, $extra, $expected]) {
            foreach ([-5, 0, 'abc', $client->id] as $value) {
                McpAuditLog::query()->delete();

                $response = $this->callTool($token, 'wiki_create_page', [
                    'client_id' => $value,
                    'slug' => 'runbooks/pre-parse',
                    'title' => 'Pre Parse',
                    'body_md' => "## Steps\n\nBody.\n",
                ] + $extra);
                $this->assertRefused($response, $expected);

                $audits = McpAuditLog::where('method', 'tools/call')->get();
                $this->assertCount(1, $audits, $arm.' '.var_export($value, true));
                $arguments = $audits->first()->arguments;
                $this->assertIsArray($arguments);
                $this->assertSame('runbooks/pre-parse', $arguments['slug'] ?? null);

                if ($value === $client->id) {
                    $this->assertSame($client->id, $arguments['client_id'] ?? null, $arm.' keeps the positive integer');
                } else {
                    $this->assertArrayNotHasKey('client_id', $arguments, $arm.' '.var_export($value, true));
                }
            }
        }

        $this->assertSame(0, WikiPage::count());
    }

    public function test_refusal_arms_before_parsing_leave_numeric_strings_off_the_audit_row_for_both_tools(): void
    {
        $client = Client::factory()->create();
        $granted = $this->token();
        $factsOnly = McpConfig::rotateStaffToken(allowedTools: ['wiki_add_fact'], label: 'facts-only', aiActor: true);

        // On the arms that run before parsing, only a raw positive integer
        // reaches the audit row. '01', '1e3' and '1.5' are strings the parser
        // refuses. The 20-digit string is one the parser accepts (it casts to
        // PHP_INT_MAX); here it is kept off the audit row only by the raw
        // is_int filter. The same rows for update as for create, plus the
        // positive integer that both arms keep.
        foreach (['wiki_create_page', 'wiki_update_page'] as $tool) {
            $arms = [
                'denial' => [$factsOnly, [], 'not allowed for this token'],
                'execute_at' => [$granted, ['execute_at' => '2030-01-01T00:00:00Z'], 'unsupported_scheduling_type:'.$tool],
            ];

            foreach ($arms as $arm => [$token, $extra, $expected]) {
                foreach (['01', '1e3', '1.5', '12345678901234567890', -5, 0, 'abc', $client->id] as $value) {
                    McpAuditLog::query()->delete();

                    $response = $this->callTool($token, $tool, [
                        'client_id' => $value,
                        'slug' => 'runbooks/pre-parse',
                        'title' => 'Pre Parse',
                        'body_md' => "## Steps\n\nBody.\n",
                    ] + $extra);
                    $this->assertRefused($response, $expected);

                    $label = $tool.' '.$arm.' '.var_export($value, true);
                    $audits = McpAuditLog::where('method', 'tools/call')->get();
                    $this->assertCount(1, $audits, $label);
                    $arguments = $audits->first()->arguments;
                    $this->assertIsArray($arguments, $label);
                    $this->assertSame('runbooks/pre-parse', $arguments['slug'] ?? null, $label);

                    if ($value === $client->id) {
                        $this->assertSame($client->id, $arguments['client_id'] ?? null, $label.' keeps the positive integer');
                    } else {
                        $this->assertArrayNotHasKey('client_id', $arguments, $label);
                    }
                }
            }
        }

        $this->assertSame(0, WikiPage::count());
    }

    // ── A stored row whose scope and client_id disagree ─────────────────

    public function test_update_never_writes_a_global_scoped_row_that_carries_a_client_id(): void
    {
        $token = $this->token();
        $client = Client::factory()->create();
        $odd = WikiPage::factory()->create([
            'scope' => WikiScope::Global,
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Original odd',
            'kind' => WikiPageKind::Runbook,
            'body_md' => "## Steps\n\nOriginal.\n",
        ]);
        $before = $this->snapshot($odd);

        $withClient = $this->callTool($token, 'wiki_update_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Hijack',
            'body_md' => "## Steps\n\nShould not land.\n",
        ]);
        $this->assertRefused($withClient, "Wiki page 'runbooks/vpn-reset' not found in client {$client->id} scope.");
        $this->assertSame($before, $this->snapshot($odd));

        $withoutClient = $this->callTool($token, 'wiki_update_page', [
            'slug' => 'runbooks/vpn-reset',
            'title' => 'Hijack',
            'body_md' => "## Steps\n\nShould not land.\n",
        ]);
        $this->assertRefused($withoutClient, 'wiki_update_page can only update global SOP/runbook pages.');
        $this->assertSame($before, $this->snapshot($odd));
        $this->assertSame(1, WikiPage::count());
    }

    // ── Bar 1 as ruled: an inactive client still exists ─────────────────

    public function test_an_inactive_client_is_accepted_and_gets_its_own_page(): void
    {
        $token = $this->token();
        $client = Client::factory()->create(['is_active' => false]);

        $response = $this->callTool($token, 'wiki_create_page', [
            'client_id' => $client->id,
            'slug' => 'runbooks/printer-reset',
            'title' => 'Printer Reset',
            'body_md' => "## Steps\n\nPower cycle.\n",
        ]);

        $this->assertOkResult($response);
        $page = WikiPage::findOrFail($this->decoded($response)['page_id']);
        $this->assertSame(WikiScope::Client, $page->scope);
        $this->assertSame($client->id, $page->client_id);
        $this->assertSame(1, WikiPage::count());
    }
}
