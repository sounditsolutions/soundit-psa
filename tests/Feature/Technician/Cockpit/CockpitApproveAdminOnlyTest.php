<?php

namespace Tests\Feature\Technician\Cockpit;

use App\Enums\EmailDirection;
use App\Enums\TechnicianRunState;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Email;
use App\Models\EmailResolutionProposal;
use App\Models\PhoneCall;
use App\Models\PhoneCallActionProposal;
use App\Models\PhoneCallResolutionProposal;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\TimeEntryBillingProposal;
use App\Models\TimeEntryMoveProposal;
use App\Models\User;
use App\Services\BillableTimeService;
use App\Services\Email\EmailResolutionService;
use App\Services\PhoneCallActionService;
use App\Services\PhoneCallResolutionService;
use App\Services\Technician\TechnicianApprovalService;
use App\Services\TimeEntryContractMoveService;
use App\Support\StagedApprover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Approving a staged action in the cockpit is admin-only, on the server, on all
 * seven approve routes. Deny on the five proposal types keeps its existing
 * admin-or-technician check. A user with the Contractor role (what a first
 * sign-in now gets) passes no approve route and no admin-middleware route.
 * Synthetic data only.
 */
class CockpitApproveAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    /** Every cockpit approve route, named explicitly. */
    private const APPROVE_ROUTES = [
        'cockpit.approve',
        'phone-call-resolutions.approve',
        'phone-call-actions.approve',
        'time-entry-billing.approve',
        'time-entry-moves.approve',
        'email-resolutions.approve',
        'cockpit.intake-merge',
    ];

    /** The approve routes whose proposal type also has a deny route (2-6). */
    private const DENY_ROUTES = [
        'phone-call-resolutions.deny' => 'phone-call-resolutions.approve',
        'phone-call-actions.deny' => 'phone-call-actions.approve',
        'time-entry-billing.deny' => 'time-entry-billing.approve',
        'time-entry-moves.deny' => 'time-entry-moves.approve',
        'email-resolutions.deny' => 'email-resolutions.approve',
    ];

    private Client $client;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $this->client = Client::factory()->create();
        $this->ticket = Ticket::factory()->for($this->client)->create();
    }

    /** @return array<string, array{0: string}> */
    public static function approveRoutes(): array
    {
        return array_combine(self::APPROVE_ROUTES, array_map(fn ($r) => [$r], self::APPROVE_ROUTES));
    }

    /** @return array<string, array{0: string}> */
    public static function denyRoutes(): array
    {
        return array_combine(array_keys(self::DENY_ROUTES), array_map(fn ($r) => [$r], array_keys(self::DENY_ROUTES)));
    }

    /** @return array<string, array{0: string, 1: UserRole}> */
    public static function nonAdminApproveCases(): array
    {
        $cases = [];
        foreach (self::APPROVE_ROUTES as $route) {
            foreach ([UserRole::Tech, UserRole::Contractor, UserRole::Billing] as $role) {
                $cases[$route.' as '.$role->value] = [$route, $role];
            }
        }

        return $cases;
    }

    private function user(UserRole $role, bool $active = true): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => $active, 'is_contractor' => false]);
    }

    private function stagedRun(string $actionType, array $meta = []): TechnicianRun
    {
        return TechnicianRun::create([
            'ticket_id' => $this->ticket->id, 'client_id' => $this->client->id, 'action_type' => $actionType,
            'content_hash' => hash('sha256', $actionType.microtime()), 'state' => TechnicianRunState::AwaitingApproval,
            'proposed_content' => 'Synthetic proposal.', 'proposed_meta' => $meta,
        ]);
    }

    /**
     * One pending row for the route's subject, the URL, a request body that reaches the
     * handler, and a reader of the row's state (the "nothing happened" witness).
     *
     * @return array{url: string, body: array<string, mixed>, state: \Closure(): array<string, mixed>}
     */
    private function subject(string $route): array
    {
        $call = fn () => PhoneCall::create(['call_uuid' => 'synthetic-'.uniqid(), 'from_number' => '+15555550100', 'ticket_id' => $this->ticket->id]);
        $stateOf = fn ($model, array $cols) => fn () => $model->fresh()->only($cols);
        $proposalCols = ['state', 'approved_by', 'handled_at'];

        switch ($route) {
            case 'cockpit.approve':
                $run = $this->stagedRun('propose_close');

                return ['url' => route($route, $run), 'body' => [], 'state' => fn () => ['state' => $run->fresh()->state->value]];
            case 'cockpit.intake-merge':
                $older = Ticket::factory()->for($this->client)->create();
                $run = $this->stagedRun('intake_route', ['decision' => 'attach', 'attached' => false,
                    'created_ticket_id' => $this->ticket->id, 'suggested_ticket_id' => $older->id]);

                return ['url' => route($route, $run), 'body' => ['survivor_ticket_id' => $older->id,
                    'suggested_ticket_id' => $older->id, 'confirmed' => 1],
                    'state' => fn () => ['state' => $run->fresh()->state->value, 'parent' => $this->ticket->fresh()->parent_ticket_id]];
            case 'phone-call-resolutions.approve':
            case 'phone-call-resolutions.deny':
                $p = PhoneCallResolutionProposal::create(['phone_call_id' => $call()->id, 'client_id' => $this->client->id,
                    'payload' => ['synthetic' => true], 'content_hash' => hash('sha256', uniqid('', true)), 'state' => 'pending', 'drafted_by' => 'synthetic']);

                return ['url' => route($route, $p->id), 'body' => [], 'state' => $stateOf($p, $proposalCols)];
            case 'phone-call-actions.approve':
            case 'phone-call-actions.deny':
                $p = PhoneCallActionProposal::create(['phone_call_id' => $call()->id, 'action_type' => 'block_caller',
                    'payload' => ['synthetic' => true], 'content_hash' => hash('sha256', uniqid('', true)), 'state' => 'pending', 'drafted_by' => 'synthetic']);

                return ['url' => route($route, $p->id), 'body' => [], 'state' => $stateOf($p, $proposalCols)];
            case 'time-entry-billing.approve':
            case 'time-entry-billing.deny':
                $note = TicketNote::create(['ticket_id' => $this->ticket->id, 'author_id' => $this->user(UserRole::Admin)->id,
                    'body' => 'Synthetic work', 'note_type' => 'note', 'is_private' => true, 'noted_at' => now()]);
                $p = TimeEntryBillingProposal::create(['entry_type' => 'note', 'entry_id' => $note->id, 'billable_minutes' => 15,
                    'reason' => 'Synthetic held request', 'actor_label' => 'Synthetic agent']);

                return ['url' => route($route, $p), 'body' => [], 'state' => $stateOf($p, ['state', 'handled_by', 'handled_at'])];
            case 'time-entry-moves.approve':
            case 'time-entry-moves.deny':
                $p = TimeEntryMoveProposal::create(['entry_type' => 'call', 'entry_id' => $call()->id, 'ticket_id' => $this->ticket->id,
                    'from_contract_id' => null, 'to_contract_id' => 999999, 'reason' => 'Synthetic reason', 'drafted_by' => 'synthetic',
                    'state' => 'pending', 'content_hash' => hash('sha256', uniqid('', true))]);

                return ['url' => route($route, $p->id), 'body' => [], 'state' => $stateOf($p, $proposalCols)];
            case 'email-resolutions.approve':
            case 'email-resolutions.deny':
                $email = Email::create(['direction' => EmailDirection::Inbound, 'from_address' => 'sender@example.test',
                    'subject' => 'Synthetic', 'body_text' => 'Synthetic', 'received_at' => now()]);
                $p = EmailResolutionProposal::create(['email_id' => $email->id, 'client_id' => $this->client->id, 'state' => 'pending',
                    'payload' => ['sender' => 'sender@example.test', 'email_ids' => [$email->id], 'reason' => 'Synthetic'], 'content_hash' => hash('sha256', uniqid('', true)), 'email_count' => 1, 'drafted_by' => 'synthetic']);

                return ['url' => route($route, $p->id), 'body' => [], 'state' => $stateOf($p, $proposalCols)];
        }
        $this->fail('No fixture for '.$route);
    }

    /**
     * The side-effect services behind every approve route, replaced by mocks that fail the
     * test if their approve path is entered. Deny paths are left alone.
     */
    private function forbidApproveSideEffects(): void
    {
        $this->instance(TechnicianApprovalService::class, \Mockery::mock(TechnicianApprovalService::class, function ($m) {
            $m->shouldNotReceive('approveClose', 'intakeMerge');
        }));
        foreach ([BillableTimeService::class, TimeEntryContractMoveService::class, PhoneCallResolutionService::class,
            PhoneCallActionService::class, EmailResolutionService::class] as $class) {
            $mock = \Mockery::mock($class)->makePartial();
            $mock->shouldNotReceive('approve');
            $this->instance($class, $mock);
        }
    }

    public function test_the_named_approve_routes_are_every_approve_route_registered(): void
    {
        $found = [];
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (str_ends_with($name, '.approve') || $name === 'cockpit.intake-merge') {
                $found[] = $name;
            }
        }
        sort($found);
        $named = self::APPROVE_ROUTES;
        sort($named);
        // A new approve route must be added to APPROVE_ROUTES (and so to every test below).
        $this->assertSame($named, $found);
    }

    #[DataProvider('nonAdminApproveCases')]
    public function test_non_admin_gets_403_and_nothing_changes(string $route, UserRole $role): void
    {
        $subject = $this->subject($route);
        $before = ($subject['state'])();
        $this->forbidApproveSideEffects();

        $this->actingAs($this->user($role))->post($subject['url'], $subject['body'])->assertForbidden();
        $this->actingAs($this->user($role))->postJson($subject['url'], $subject['body'])->assertForbidden();

        $this->assertSame($before, ($subject['state'])(), $route.' as '.$role->value.' changed state');
    }

    #[DataProvider('approveRoutes')]
    public function test_inactive_admin_gets_403_and_nothing_changes(string $route): void
    {
        $subject = $this->subject($route);
        $before = ($subject['state'])();
        $this->forbidApproveSideEffects();

        $this->actingAs($this->user(UserRole::Admin, active: false))->postJson($subject['url'], $subject['body'])->assertForbidden();

        $this->assertSame($before, ($subject['state'])());
    }

    #[DataProvider('approveRoutes')]
    public function test_admin_demoted_after_sign_in_gets_403(string $route): void
    {
        // actingAs() hands the guard this in-memory model, which still says Admin, while
        // the row now says Tech. The check re-reads the row and refuses. A real session
        // stores only the user id and loads the row on each request, so this pins the
        // re-read against a stale User object, not a session that keeps a role.
        $subject = $this->subject($route);
        $user = $this->user(UserRole::Admin);
        User::whereKey($user->id)->update(['role' => UserRole::Tech->value]);

        $this->actingAs($user)->postJson($subject['url'], $subject['body'])->assertForbidden();
    }

    #[DataProvider('approveRoutes')]
    public function test_active_admin_reaches_the_handler(string $route): void
    {
        $subject = $this->subject($route);

        $status = $this->actingAs($this->user(UserRole::Admin))->postJson($subject['url'], $subject['body'])->getStatusCode();

        // It may refuse the synthetic fixture on its merits (409/422) but never on role.
        $this->assertNotSame(403, $status, $route.' refused an active admin');
        $this->assertLessThan(500, $status, $route.' errored for an active admin');
    }

    #[DataProvider('denyRoutes')]
    public function test_deny_still_succeeds_for_a_technician(string $route): void
    {
        $subject = $this->subject($route);

        $this->actingAs($this->user(UserRole::Tech))->post($subject['url'], $subject['body'])->assertRedirect();

        $after = ($subject['state'])();
        $this->assertContains($after['state'], ['denied', 'rejected'], $route.' did not deny for a technician');
    }

    #[DataProvider('denyRoutes')]
    public function test_deny_still_refuses_contractor_and_inactive_technician(string $route): void
    {
        foreach ([$this->user(UserRole::Billing), $this->user(UserRole::Contractor), $this->user(UserRole::Tech, active: false)] as $user) {
            $subject = $this->subject($route);
            $this->actingAs($user)->post($subject['url'], $subject['body'])->assertForbidden();
            $this->assertSame('pending', ($subject['state'])()['state'], $route.' as '.$user->role->value);
        }
    }

    public function test_staged_approver_refuses_an_admin_whose_row_is_gone_at_the_re_read(): void
    {
        // The User object still says active Admin; its row no longer exists.
        $admin = $this->user(UserRole::Admin);
        $this->assertTrue(StagedApprover::allows($admin), 'control: the same admin is allowed while the row exists');
        User::query()->whereKey($admin->id)->delete();
        $this->assertTrue($admin->isAdmin() && $admin->is_active, 'the in-memory object is unchanged');

        $this->assertFalse(StagedApprover::allows($admin));
    }

    /** @return array<string, array{0: string, 1: class-string}> */
    public static function proposalServices(): array
    {
        return [
            'phone-call resolution' => ['phone-call-resolutions.approve', PhoneCallResolutionService::class],
            'phone-call action' => ['phone-call-actions.approve', PhoneCallActionService::class],
            'email resolution' => ['email-resolutions.approve', EmailResolutionService::class],
        ];
    }

    #[DataProvider('proposalServices')]
    public function test_proposal_service_approve_refuses_an_inactive_or_since_demoted_admin(string $route, string $class): void
    {
        // $inactive is inactive in memory and in its row. $demoted says Admin in memory
        // while its row says Tech. An admin loaded active whose row is deactivated
        // afterwards is the test below.
        $inactive = $this->user(UserRole::Admin, active: false);
        $demoted = $this->user(UserRole::Admin);
        User::whereKey($demoted->id)->update(['role' => UserRole::Tech->value]);
        $this->assertTrue($demoted->isAdmin(), 'the loaded object still says Admin');

        foreach (['inactive admin' => $inactive, 'since-demoted admin' => $demoted] as $label => $approver) {
            $subject = $this->subject($route);
            $id = (int) basename(dirname(parse_url($subject['url'], PHP_URL_PATH)));
            $before = ($subject['state'])();
            $result = app($class)->approve($id, $approver);
            $this->assertSame('Active administrator permission required.', $result['error'] ?? null, $class.' / '.$label);
            $this->assertSame($before, ($subject['state'])(), $class.' changed state for an '.$label);
        }
    }

    #[DataProvider('proposalServices')]
    public function test_an_admin_loaded_active_then_deactivated_in_its_row_is_refused_by_allows_and_approve(string $route, string $class): void
    {
        // The User object was loaded as an active Admin; only the stored row is then
        // deactivated, so a check that takes the active flag from the object passes it.
        $admin = $this->user(UserRole::Admin);
        $this->assertTrue(StagedApprover::allows($admin), 'control: the same admin is allowed while its row is active');
        User::whereKey($admin->id)->update(['is_active' => false]);
        $this->assertTrue($admin->isAdmin() && $admin->is_active === true, 'the loaded object still says active Admin');

        $this->assertFalse(StagedApprover::allows($admin));

        $subject = $this->subject($route);
        $id = (int) basename(dirname(parse_url($subject['url'], PHP_URL_PATH)));
        $before = ($subject['state'])();
        $result = app($class)->approve($id, $admin);
        $this->assertSame('Active administrator permission required.', $result['error'] ?? null, $class);
        $this->assertSame($before, ($subject['state'])(), $class.' changed state for an admin deactivated after load');
    }

    public function test_proposal_services_refuse_a_technician_approver_inside_approve(): void
    {
        // The services' own approve() re-check, reached without the controller.
        $tech = $this->user(UserRole::Tech);
        foreach ([
            'phone-call-resolutions.approve' => PhoneCallResolutionService::class,
            'phone-call-actions.approve' => PhoneCallActionService::class,
            'email-resolutions.approve' => EmailResolutionService::class,
        ] as $route => $class) {
            $subject = $this->subject($route);
            $id = (int) basename(dirname(parse_url($subject['url'], PHP_URL_PATH)));
            $before = ($subject['state'])();
            $result = app($class)->approve($id, $tech);
            $this->assertSame('Active administrator permission required.', $result['error'] ?? null, $class);
            $this->assertSame($before, ($subject['state'])(), $class.' changed state for a technician');
            // Deny in the same service still admits the technician.
            $this->assertTrue((bool) (app($class)->deny($id, $tech)['success'] ?? false), $class.' deny');
        }
    }

    public function test_contractor_role_is_refused_by_every_admin_middleware_route(): void
    {
        $contractor = $this->user(UserRole::Contractor);
        // Bindings and throttles are switched off so the admin middleware is what answers,
        // not a 404 on a placeholder id or a 429 from walking many routes.
        $this->withoutMiddleware([SubstituteBindings::class, ThrottleRequests::class]);
        $walked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! in_array('admin', $route->gatherMiddleware(), true)) {
                continue;
            }
            $uri = preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($route) {
                $where = $route->wheres[$m[1]] ?? null;

                return $where !== null && preg_match('/^[a-z_-]+/i', $where, $w) ? $w[0] : '1';
            }, $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $status = $this->actingAs($contractor)->json($method, '/'.ltrim($uri, '/'))->getStatusCode();
                $this->assertSame(403, $status, $method.' '.$route->uri().' let a contractor-role user through');
                $walked++;
            }
        }
        $this->assertGreaterThan(20, $walked, 'the admin-route walk found too few routes to mean anything');
    }

    public function test_cockpit_shows_approve_controls_to_admin_only_and_deny_to_tech(): void
    {
        $close = $this->stagedRun('propose_close');
        $older = Ticket::factory()->for($this->client)->create();
        $intake = $this->stagedRun('intake_route', ['decision' => 'attach', 'attached' => false,
            'created_ticket_id' => $this->ticket->id, 'suggested_ticket_id' => $older->id]);
        // A staged reply draft and a staged endpoint/account action render their own
        // Approve forms, separate from the closure card's.
        $reply = $this->stagedRun('send_reply');
        $endpoint = $this->stagedRun('tactical_stage_script');
        $approveUrls = [route('cockpit.approve', $close), route('cockpit.intake-merge', $intake),
            route('cockpit.approve', $reply), route('cockpit.approve', $endpoint)];
        $denyUrls = [route('cockpit.deny', $close), route('cockpit.deny', $reply), route('cockpit.deny', $endpoint)];
        foreach (array_keys(self::DENY_ROUTES) as $deny) {
            $url = $this->subject($deny)['url'];
            $denyUrls[] = $url;
            $approveUrls[] = preg_replace('~/deny$~', '/approve', $url);
        }

        $admin = $this->actingAs($this->user(UserRole::Admin))->get(route('cockpit.index'))->assertOk()->getContent();
        $tech = $this->actingAs($this->user(UserRole::Tech))->get(route('cockpit.index'))->assertOk()->getContent();

        foreach ($approveUrls as $url) {
            $this->assertStringContainsString('action="'.$url.'"', $admin, 'admin must see '.$url);
            $this->assertStringNotContainsString('action="'.$url.'"', $tech, 'tech must not see '.$url);
        }
        foreach ($denyUrls as $url) {
            $this->assertStringContainsString('action="'.$url.'"', $tech, 'tech keeps '.$url);
        }
    }
}
