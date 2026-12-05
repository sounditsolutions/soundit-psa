<?php

namespace Tests\Feature\Tactical;

use App\Http\Requests\TacticalUnlinkRequest;
use App\Models\Asset;
use App\Models\Client;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The asset page's "Unlink agent" action in the Tactical source panel and its
 * POST route. Synthetic data only; no vendor may be reached.
 */
class TacticalAssetUnlinkWebTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;

    private TacticalAsset $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $client = Client::factory()->create(['name' => 'Example Dental Co.', 'tactical_site_id' => 'Example|Main']);
        $this->asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'DESK-EXAMPLE-01', 'name' => 'DESK-EXAMPLE-01']);
        $this->agent = TacticalAsset::create([
            'asset_id' => $this->asset->id, 'agent_id' => 'AGENT-SYNTH-1', 'hostname' => 'DESK-EXAMPLE-01',
            'status' => 'offline', 'last_seen_at' => now()->subDays(40), 'synced_at' => now()->subMinute(),
        ]);
        $this->asset->update(['tactical_asset_id' => $this->agent->id]);
    }

    private function tacticalPanel(string $html): string
    {
        $start = strpos($html, 'data-source-panel="tactical"');
        $this->assertNotFalse($start, 'tactical panel is rendered');
        $next = strpos($html, 'data-source-panel="', $start + 20);
        $end = $next === false ? strpos($html, '</script>', $start) : $next;

        return substr($html, $start, $end - $start);
    }

    private function denyEdit(): void
    {
        Gate::define(TacticalUnlinkRequest::ABILITY, fn () => false);
    }

    public function test_button_renders_for_a_bound_asset_and_an_authorised_user(): void
    {
        $html = $this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $this->asset))->assertOk()->getContent();
        $panel = $this->tacticalPanel($html);
        $this->assertStringContainsString('data-tactical-unlink', $panel);
        $this->assertStringContainsString('action="'.route('assets.tactical-unlink', $this->asset->id).'"', $panel);
        $this->assertStringContainsString('name="reason"', $panel);
        $this->assertStringContainsString('return confirm(', $panel);
        $this->assertStringContainsString('name="_token"', $panel);
    }

    public function test_button_is_hidden_without_permission(): void
    {
        $this->denyEdit();
        $html = $this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $this->asset))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-tactical-unlink', $this->tacticalPanel($html));
    }

    public function test_button_is_hidden_for_an_unbound_asset(): void
    {
        $this->agent->update(['asset_id' => null]);
        $this->asset->update(['tactical_asset_id' => null]);
        // Keep a Tactical panel on the page: configure Tactical so the rail lists it.
        \App\Models\Setting::setValue('tactical_api_url', 'https://tactical-api.example.test');
        \App\Models\Setting::setEncrypted('tactical_api_key', 'synthetic-tactical-key');
        $html = $this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $this->asset))->assertOk()->getContent();
        $this->assertStringContainsString('data-source-panel="tactical"', $html);
        $this->assertStringNotContainsString('data-tactical-unlink', $html);
    }

    public function test_ability_follows_the_asset_edit_permission_for_every_role(): void
    {
        foreach (['admin', 'tech', 'billing', 'contractor'] as $role) {
            $user = User::factory()->{$role}()->create();
            $mayEdit = (new \App\Http\Requests\AssetUpdateRequest)->setUserResolver(fn () => $user)->authorize();
            $this->assertSame($mayEdit, Gate::forUser($user)->allows(TacticalUnlinkRequest::ABILITY, $this->asset), $role);
        }
    }

    public function test_post_without_permission_is_403_and_changes_nothing(): void
    {
        $this->denyEdit();
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'fixture'])
            ->assertForbidden();
        $this->assertSame($this->agent->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertSame($this->asset->id, $this->agent->fresh()->asset_id);
        $this->assertSame(0, TacticalActionLog::count());
    }

    public function test_post_without_csrf_token_is_refused(): void
    {
        // ValidateCsrfToken skips itself under unit tests; bind one that does not
        // (the BenjiPays settings tests use the same idiom).
        $this->app->bind(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->actingAs(User::factory()->tech()->create())->withSession(['_token' => 'valid'])
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'fixture'])
            ->assertStatus(419);
        $this->assertSame($this->agent->id, $this->asset->fresh()->tactical_asset_id);
    }

    public function test_post_without_a_reason_fails_validation(): void
    {
        $this->actingAs(User::factory()->tech()->create())
            ->from(route('assets.show', $this->asset))
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => '   '])
            ->assertRedirect(route('assets.show', $this->asset))
            ->assertSessionHasErrors('reason');
        $this->assertSame($this->agent->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertSame($this->asset->id, $this->agent->fresh()->asset_id);
        $this->assertSame(0, TacticalActionLog::count());
    }

    public function test_successful_post_unlinks_and_redirects_with_a_flash(): void
    {
        $user = User::factory()->tech()->create(['email' => 'tech@example.test']);
        $this->actingAs($user)
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'Reinstalled; new agent.'])
            ->assertRedirect(route('assets.show', $this->asset->id))
            ->assertSessionHas('success');
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        $log = TacticalActionLog::sole();
        $this->assertSame('tactical.unlink_asset', $log->action_key);
        $this->assertSame('tech@example.test', $log->actor_label);
        $this->assertSame(['asset_id' => $this->asset->id, 'reason' => 'Reinstalled; new agent.'], $log->params);
    }

    public function test_post_on_an_unbound_asset_redirects_with_the_service_refusal(): void
    {
        $this->agent->update(['asset_id' => null]);
        $this->asset->update(['tactical_asset_id' => null]);
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'fixture'])
            ->assertRedirect(route('assets.show', $this->asset->id))
            ->assertSessionHas('error', 'This asset is not linked to a Tactical agent.');
        $this->assertSame(0, TacticalActionLog::count());
    }

    public function test_confirm_and_panel_say_the_unlinked_agent_is_not_linked_again(): void
    {
        $panel = $this->tacticalPanel($this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $this->asset))->assertOk()->getContent());
        $confirm = substr($panel, (int) strpos($panel, 'return confirm('), 400);
        $this->assertStringContainsString('will not link this agent to this asset again', $confirm);
        $this->assertStringContainsString('will not be linked to this asset again by the sync', $panel);
        $this->assertStringContainsString('link that new agent here', $panel);
        $this->assertStringNotContainsString('This asset is retired', $panel);
    }

    public function test_retired_asset_panel_and_confirm_give_the_retired_text(): void
    {
        $this->asset->delete();
        $panel = $this->tacticalPanel($this->actingAs(User::factory()->tech()->create())->get(route('assets.show', $this->asset->id))->assertOk()->getContent());
        $this->assertStringContainsString('data-tactical-unlink', $panel);
        $confirm = substr($panel, (int) strpos($panel, 'return confirm('), 400);
        $this->assertStringContainsString('will not link this agent to this asset again', $confirm);
        $this->assertStringContainsString('This asset is retired, so the sync will not link any agent to it until it is restored.', $panel);
        $this->assertStringContainsString('will not be linked to this asset again by the sync', $panel);
        $this->assertStringNotContainsString('link that new agent here', $panel);
    }

    public function test_live_asset_flash_says_one_way_and_a_new_agent_can_link(): void
    {
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'fixture'])
            ->assertSessionHas('success', function (string $flash): bool {
                return str_contains($flash, 'will not be linked to this asset again by the sync')
                    && str_contains($flash, 'can link a NEW agent with this hostname')
                    && ! str_contains($flash, 'retired');
            });
    }

    public function test_retired_asset_unlinks_with_the_retired_flash(): void
    {
        $this->asset->delete();
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.tactical-unlink', $this->asset->id), ['reason' => 'fixture'])
            ->assertRedirect(route('assets.show', $this->asset->id))
            ->assertSessionHas('success', function (string $flash): bool {
                return str_contains($flash, 'retired, so the sync will not link any agent to it until it is restored')
                    && str_contains($flash, 'will not be linked to this asset again by the sync')
                    && ! str_contains($flash, 'can link a NEW agent');
            });
        $this->assertNull(Asset::withTrashed()->find($this->asset->id)->tactical_asset_id);
        $this->assertNull($this->agent->fresh()->asset_id);
        $this->assertSame(1, TacticalActionLog::count());
    }

    /**
     * Unlink AGENT-SYNTH-1 through the service, enable Tactical, and bind a
     * TacticalClient whose getAgents() lists $agents. Http::fake cannot reach
     * TacticalClient (it calls Guzzle directly), so it runs on a MockHandler;
     * preventStrayRequests from setUp stays on. Returns the request history.
     *
     * @param  array<int, array<string, mixed>>  $agents
     */
    private function unlinkAndListAgents(array $agents): \ArrayObject
    {
        app(\App\Services\Tactical\TacticalAssetUnlinkService::class)->unlink($this->asset->id, (int) $this->asset->client_id, 'fixture-tech', 'Reinstalled.');
        \App\Models\Setting::setValue('tactical_api_url', 'https://tactical-api.example.test');
        \App\Models\Setting::setEncrypted('tactical_api_key', 'synthetic-tactical-key');
        $history = new \ArrayObject;
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], json_encode($agents)),
            new \GuzzleHttp\Psr7\Response(200, [], '{}'),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $this->app->instance(\App\Services\Tactical\TacticalClient::class, new \App\Services\Tactical\TacticalClient(
            new \GuzzleHttp\Client(['base_uri' => 'https://tactical-api.example.test/', 'handler' => $stack]),
        ));

        return $history;
    }

    /** Producer subset: agents/serializers.py AgentTableSerializer (agent_id, hostname). Synthetic. */
    private function listedAgent(string $agentId): array
    {
        return ['agent_id' => $agentId, 'hostname' => 'desk-example-01', 'client_name' => 'Example', 'site_name' => 'Main'];
    }

    public function test_comet_toggle_skips_the_unlinked_agent_and_links_the_next_match(): void
    {
        $history = $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1'), $this->listedAgent('AGENT-SYNTH-2')]);

        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.comet.toggle-backup', $this->asset->id))->assertRedirect();

        $this->assertNull($this->agent->fresh()->asset_id, 'the unlinked agent is not re-adopted');
        $next = TacticalAsset::where('agent_id', 'AGENT-SYNTH-2')->sole();
        $this->assertSame($this->asset->id, $next->asset_id);
        $this->assertSame($next->id, $this->asset->fresh()->tactical_asset_id);
        // The Comet flag went to the linked agent, not the unlinked one.
        $this->assertCount(2, $history);
        $this->assertStringEndsWith('agents/AGENT-SYNTH-2/', (string) $history[1]['request']->getUri());
    }

    public function test_comet_toggle_links_nothing_when_only_the_unlinked_agent_matches(): void
    {
        $history = $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1')]);

        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.comet.toggle-backup', $this->asset->id))->assertRedirect();

        $this->assertNull($this->agent->fresh()->asset_id);
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
        $this->assertCount(1, $history, 'no Tactical field write without a linked agent');
    }

    public function test_servosity_toggle_skips_the_unlinked_agent_and_links_the_next_match(): void
    {
        $this->asset->client->update(['servosity_company_id' => 4242]);
        $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1'), $this->listedAgent('AGENT-SYNTH-2')]);

        // The Servosity enable after the link has no test seam and fails at the
        // suite's egress sink; this test is about the auto-link before it.
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.servosity.toggle-backup', $this->asset->id))->assertRedirect();

        $this->assertNull($this->agent->fresh()->asset_id, 'the unlinked agent is not re-adopted');
        $next = TacticalAsset::where('agent_id', 'AGENT-SYNTH-2')->sole();
        $this->assertSame($this->asset->id, $next->asset_id);
        $this->assertSame($next->id, $this->asset->fresh()->tactical_asset_id);
    }

    public function test_servosity_toggle_links_nothing_when_only_the_unlinked_agent_matches(): void
    {
        $this->asset->client->update(['servosity_company_id' => 4242]);
        $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1')]);

        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.servosity.toggle-backup', $this->asset->id))
            ->assertRedirect()
            ->assertSessionHas('error', 'No Tactical RMM agent found for DESK-EXAMPLE-01. Link the device first.');

        $this->assertNull($this->agent->fresh()->asset_id);
        $this->assertNull($this->asset->fresh()->tactical_asset_id);
    }

    /**
     * setUp gives the asset and its client the same id, so a toggle that asked
     * the bar about the client id would still find the unlink row. Move the
     * asset to a second client so the two ids differ before the unlink.
     */
    private function separateAssetIdFromClientId(): void
    {
        $other = Client::factory()->create(['name' => 'Example Second Co.']);
        $this->asset->update(['client_id' => $other->id]);
        $this->asset->refresh();
        $this->assertNotSame($this->asset->id, (int) $this->asset->client_id, 'asset id and client id differ');
    }

    public function test_comet_toggle_asks_the_bar_about_the_asset_not_the_client(): void
    {
        Http::fake([]);
        $this->separateAssetIdFromClientId();
        $history = $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1'), $this->listedAgent('AGENT-SYNTH-2')]);

        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.comet.toggle-backup', $this->asset->id))->assertRedirect();

        $this->assertNull($this->agent->fresh()->asset_id, 'the unlinked agent is not re-adopted');
        $next = TacticalAsset::where('agent_id', 'AGENT-SYNTH-2')->sole();
        $this->assertSame($this->asset->id, $next->asset_id);
        $this->assertSame($next->id, $this->asset->fresh()->tactical_asset_id);
        $this->assertCount(2, $history);
        $this->assertStringEndsWith('agents/AGENT-SYNTH-2/', (string) $history[1]['request']->getUri());
        Http::assertNothingSent();
    }

    public function test_servosity_toggle_asks_the_bar_about_the_asset_not_the_client(): void
    {
        Http::fake([]);
        $this->separateAssetIdFromClientId();
        $this->asset->client->update(['servosity_company_id' => 4242]);
        $this->unlinkAndListAgents([$this->listedAgent('AGENT-SYNTH-1'), $this->listedAgent('AGENT-SYNTH-2')]);

        // As in the Servosity test above: the enable after the link has no test
        // seam and fails at the suite's egress sink; this test is about the link.
        $this->actingAs(User::factory()->tech()->create())
            ->post(route('assets.servosity.toggle-backup', $this->asset->id))->assertRedirect();

        $this->assertNull($this->agent->fresh()->asset_id, 'the unlinked agent is not re-adopted');
        $next = TacticalAsset::where('agent_id', 'AGENT-SYNTH-2')->sole();
        $this->assertSame($this->asset->id, $next->asset_id);
        $this->assertSame($next->id, $this->asset->fresh()->tactical_asset_id);
        Http::assertNothingSent();
    }

    public function test_route_sits_in_the_same_middleware_group_as_asset_update(): void
    {
        $routes = \Illuminate\Support\Facades\Route::getRoutes();
        $this->assertSame(
            $routes->getByName('assets.update')->gatherMiddleware(),
            $routes->getByName('assets.tactical-unlink')->gatherMiddleware(),
        );
    }
}
