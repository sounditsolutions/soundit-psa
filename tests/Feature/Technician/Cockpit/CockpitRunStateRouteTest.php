<?php

namespace Tests\Feature\Technician\Cockpit;

use App\Enums\TechnicianRunState;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PSA-539: GET cockpit.state, the read the cockpit polls after an approve or
 * hold request got no answer within 12 s. It sits behind cockpit.approve's own
 * middleware and admin check, answers GET only, and returns the run's state and
 * nothing else. A run the caller could not open answers as cockpit.approve
 * answers for it. Synthetic data only.
 */
class CockpitRunStateRouteTest extends TestCase
{
    use RefreshDatabase;

    private TechnicianRun $run;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $client = Client::factory()->create();
        $ticket = Ticket::factory()->for($client)->create();
        $this->run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $client->id, 'action_type' => 'propose_close',
            'content_hash' => hash('sha256', 'psa539'), 'state' => TechnicianRunState::Executing,
            'claimed_at' => now(), 'proposed_content' => 'Synthetic proposal.', 'proposed_meta' => [],
        ]);
    }

    private function user(UserRole $role, bool $active = true): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => $active, 'is_contractor' => false]);
    }

    public function test_the_route_sits_in_the_approve_routes_group_with_its_middleware(): void
    {
        $state = Route::getRoutes()->getByName('cockpit.state');
        $approve = Route::getRoutes()->getByName('cockpit.approve');
        $this->assertNotNull($state, 'cockpit.state is registered');
        $this->assertSame('cockpit/runs/{run}/state', $state->uri());
        $this->assertSame($approve->gatherMiddleware(), $state->gatherMiddleware());
        $this->assertSame(['GET', 'HEAD'], $state->methods());
    }

    /** @return array<string, array{0: TechnicianRunState}> */
    public static function states(): array
    {
        return array_combine(
            array_map(fn (TechnicianRunState $s) => $s->value, TechnicianRunState::cases()),
            array_map(fn (TechnicianRunState $s) => [$s], TechnicianRunState::cases()),
        );
    }

    #[DataProvider('states')]
    public function test_an_admin_gets_the_runs_state_and_nothing_else(TechnicianRunState $state): void
    {
        $this->run->forceFill(['state' => $state])->save();

        $response = $this->actingAs($this->user(UserRole::Admin))
            ->getJson(route('cockpit.state', $this->run))
            ->assertOk();

        $this->assertSame(['state' => $state->value], $response->json());
        $this->assertSame('{"state":"'.$state->value.'"}', $response->getContent());
    }

    public function test_the_read_changes_nothing_on_the_run(): void
    {
        $before = $this->run->fresh()->getAttributes();

        $this->actingAs($this->user(UserRole::Admin))->getJson(route('cockpit.state', $this->run))->assertOk();

        $this->assertSame($before, $this->run->fresh()->getAttributes());
    }

    /** @return array<string, array{0: UserRole, 1: bool}> */
    public static function nonAdmins(): array
    {
        return [
            'technician' => [UserRole::Tech, true],
            'contractor' => [UserRole::Contractor, true],
            'billing' => [UserRole::Billing, true],
            'inactive admin' => [UserRole::Admin, false],
        ];
    }

    #[DataProvider('nonAdmins')]
    public function test_a_non_admin_is_refused_with_403_and_no_state(UserRole $role, bool $active): void
    {
        $user = $this->user($role, $active);

        $response = $this->actingAs($user)->getJson(route('cockpit.state', $this->run))->assertForbidden();
        $this->assertStringNotContainsString('executing', (string) $response->getContent());

        // The same answer cockpit.approve gives this user.
        $this->actingAs($user)->postJson(route('cockpit.approve', $this->run))->assertForbidden();
    }

    public function test_a_signed_out_caller_is_sent_to_login_as_the_cockpit_does(): void
    {
        $this->get(route('cockpit.state', $this->run))->assertRedirect(route('login'));
        $this->post(route('cockpit.approve', $this->run))->assertRedirect(route('login'));
        $this->get(route('cockpit.index'))->assertRedirect(route('login'));

        $this->getJson(route('cockpit.state', $this->run))->assertUnauthorized();
        $this->postJson(route('cockpit.approve', $this->run))->assertUnauthorized();
    }

    public function test_post_and_other_writes_are_not_allowed(): void
    {
        $admin = $this->user(UserRole::Admin);
        $url = route('cockpit.state', $this->run);

        $this->actingAs($admin)->postJson($url)->assertStatus(405);
        $this->actingAs($admin)->putJson($url)->assertStatus(405);
        $this->actingAs($admin)->patchJson($url)->assertStatus(405);
        $this->actingAs($admin)->deleteJson($url)->assertStatus(405);
        $this->assertSame(TechnicianRunState::Executing, $this->run->fresh()->state);
    }

    /** @return array<string, array{0: UserRole}> */
    public static function anyRole(): array
    {
        return ['admin' => [UserRole::Admin], 'technician' => [UserRole::Tech]];
    }

    /**
     * A run the caller cannot open is one that does not resolve: cockpit.approve has no
     * per-run visibility rule beyond the admin check, so a missing run is the case. Both
     * routes answer it through the same route-model binding.
     */
    #[DataProvider('anyRole')]
    public function test_a_run_that_cannot_be_opened_answers_as_the_cockpit_approve_does(UserRole $role): void
    {
        $user = $this->user($role);
        $missing = $this->run->id + 1000;

        $approve = $this->actingAs($user)->postJson(url("/cockpit/runs/{$missing}/approve"));
        $state = $this->actingAs($user)->getJson(url("/cockpit/runs/{$missing}/state"));

        $this->assertSame(404, $approve->getStatusCode());
        $this->assertSame($approve->getStatusCode(), $state->getStatusCode());
        $this->assertArrayNotHasKey('state', (array) $state->json());

        $this->actingAs($user)->get(url("/cockpit/runs/{$missing}/state"))->assertNotFound();

        // Positive control: the 404 is the missing run, not a missing route. The same
        // caller on an existing run gets what approve's admin check gives it.
        $this->actingAs($user)->getJson(route('cockpit.state', $this->run))
            ->assertStatus($role === UserRole::Admin ? 200 : 403);
    }
}
