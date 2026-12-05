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

    public function test_route_sits_in_the_same_middleware_group_as_asset_update(): void
    {
        $routes = \Illuminate\Support\Facades\Route::getRoutes();
        $this->assertSame(
            $routes->getByName('assets.update')->gatherMiddleware(),
            $routes->getByName('assets.tactical-unlink')->gatherMiddleware(),
        );
    }
}
