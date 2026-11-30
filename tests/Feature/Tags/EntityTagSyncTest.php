<?php

namespace Tests\Feature\Tags;

use App\Enums\UserRole;
use App\Http\Requests\AssetUpdateRequest;
use App\Http\Requests\ClientUpdateRequest;
use App\Http\Requests\EntityTagSyncRequest;
use App\Http\Requests\PersonUpdateRequest;
use App\Models\Tag;
use App\Models\TagAssignmentLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Setting tags on a person, client or asset is for Admin and Tech only (Jeeves's
 * r1 ruling on PR #8586). Billing and Contractor users keep the record's update
 * route (people.update, clients.update and assets.update sit in the bare 'auth'
 * group and their form requests' authorize() returns true), but every tag sync
 * route answers them 403, with no link changed and no log row written. A guest
 * is sent to login. Each case also runs the record's real update route, so the
 * test shows the update permission is unchanged while the tag one is narrower.
 */
class EntityTagSyncTest extends TestCase
{
    use RefreshDatabase;
    use TagWebFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    /** @return array<string, array{0: string, 1: UserRole}> */
    public static function entityRoleMatrix(): array
    {
        $out = [];
        foreach (['person', 'client', 'asset'] as $entity) {
            foreach (self::roles() as $label => $role) {
                $out["{$entity} {$label}"] = [$entity, $role];
            }
        }

        return $out;
    }

    private function entity(string $type)
    {
        $client = $this->makeClient();

        return match ($type) {
            'person' => $this->makePerson($client),
            'client' => $client,
            'asset' => $this->makeAsset($client),
        };
    }

    private function syncUrl(string $type, $entity): string
    {
        return match ($type) {
            'person' => route('people.tags.sync', $entity),
            'client' => route('clients.tags.sync', $entity),
            'asset' => route('assets.tags.sync', $entity),
        };
    }

    /** The record's own update call, with a valid body. */
    private function updateStatus(string $type, $entity): int
    {
        return match ($type) {
            'person' => $this->patch(route('people.update', $entity), ['client_id' => $entity->client_id, 'first_name' => 'Sample'])->status(),
            'client' => $this->patch(route('clients.update', $entity), ['name' => 'Synthetic Client Co'])->status(),
            'asset' => $this->patch(route('assets.update', $entity), ['name' => $entity->name])->status(),
        };
    }

    #[DataProvider('entityRoleMatrix')]
    public function test_sync_is_admin_and_tech_only_while_the_entity_update_stays_open(string $type, UserRole $role): void
    {
        $entity = $this->entity($type);
        $keep = $this->makeTag('Synthetic Keep');
        $add = $this->makeTag('Synthetic Add');
        $drop = $this->makeTag('Synthetic Drop');
        $this->link($entity, $keep, $drop);
        $logRowsBefore = TagAssignmentLog::count();
        $user = $this->user($role);

        $updateStatus = $this->actingAs($user)->updateStatus($type, $entity);
        $response = $this->actingAs($user)->post($this->syncUrl($type, $entity), ['tags' => [$keep->id, $add->id]]);

        // The update route is untouched by this PR: every staff role still gets through.
        $this->assertSame(302, $updateStatus, "{$type}.update answered {$updateStatus} for {$role->value}");
        $ids = $entity->fresh()->tags()->pluck('tags.id')->sort()->values()->all();
        if (in_array($role, [UserRole::Admin, UserRole::Tech], true)) {
            $response->assertRedirect();
            $response->assertSessionHas('success');
            $this->assertSame([$keep->id, $add->id], $ids);
            $this->assertSame($logRowsBefore + 2, TagAssignmentLog::count());
        } else {
            $response->assertForbidden();
            $this->assertSame([$keep->id, $drop->id], $ids, "{$role->value} changed the tags on a {$type}");
            $this->assertSame($logRowsBefore, TagAssignmentLog::count(), "{$role->value} sync wrote a log row");
        }
    }

    /** @return array<string, array{0: string, 1: UserRole}> */
    public static function entityRefusedRoleMatrix(): array
    {
        $out = [];
        foreach (['person', 'client', 'asset'] as $entity) {
            foreach (['billing' => UserRole::Billing, 'contractor' => UserRole::Contractor] as $label => $role) {
                $out["{$entity} {$label}"] = [$entity, $role];
            }
        }

        return $out;
    }

    /**
     * The case the restriction exists for: a Billing or Contractor user cannot strip
     * a retired tag (which only an Admin reactivate could bring back), nor empty the set.
     */
    #[DataProvider('entityRefusedRoleMatrix')]
    public function test_billing_and_contractor_cannot_strip_tags_including_a_retired_one(string $type, UserRole $role): void
    {
        $entity = $this->entity($type);
        $active = $this->makeTag('Synthetic Active');
        $retired = $this->makeTag('Synthetic Retired');
        $this->link($entity, $active, $retired);
        $retired->update(['is_active' => false]);
        $logRowsBefore = TagAssignmentLog::count();

        $this->actingAs($this->user($role))->post($this->syncUrl($type, $entity), [])->assertForbidden();
        $this->actingAs($this->user($role))->post($this->syncUrl($type, $entity), ['tags' => [$active->id]])->assertForbidden();

        $this->assertEqualsCanonicalizing([$active->id, $retired->id], $entity->fresh()->tags()->pluck('tags.id')->all());
        $this->assertSame($logRowsBefore, TagAssignmentLog::count());
    }

    /** @return array<string, array{0: string}> */
    public static function entities(): array
    {
        return ['person' => ['person'], 'client' => ['client'], 'asset' => ['asset']];
    }

    #[DataProvider('entities')]
    public function test_a_guest_is_sent_to_login_and_no_link_changes(string $type): void
    {
        $entity = $this->entity($type);
        $tag = $this->makeTag('Synthetic Guest');

        $this->patch(match ($type) {
            'person' => route('people.update', $entity),
            'client' => route('clients.update', $entity),
            'asset' => route('assets.update', $entity),
        }, [])->assertRedirect(route('login'));
        $this->post($this->syncUrl($type, $entity), ['tags' => [$tag->id]])->assertRedirect(route('login'));

        $this->assertSame(0, $entity->fresh()->tags()->count());
        $this->assertSame(0, TagAssignmentLog::count());
    }

    #[DataProvider('entities')]
    public function test_sync_writes_log_rows_with_source_web_and_the_actor(string $type): void
    {
        $entity = $this->entity($type);
        $old = $this->makeTag('Synthetic Old');
        $new = $this->makeTag('Synthetic New');
        $this->link($entity, $old);
        $before = TagAssignmentLog::max('id');
        $tech = $this->user(UserRole::Tech);

        $this->actingAs($tech)->post($this->syncUrl($type, $entity), ['tags' => [$new->id]])->assertRedirect();

        $rows = TagAssignmentLog::where('id', '>', $before)->orderBy('id')->get();
        $this->assertSame(['detached', 'attached'], $rows->pluck('action')->all());
        $this->assertSame(['web', 'web'], $rows->pluck('source')->all());
        $this->assertSame([$tech->id, $tech->id], $rows->pluck('changed_by')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$old->id, $new->id], $rows->pluck('tag_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$type, $type], $rows->pluck('entity_type')->all());
    }

    public function test_an_empty_set_removes_every_tag_and_a_retired_linked_tag_is_kept_while_posted(): void
    {
        $client = $this->makeClient();
        $person = $this->makePerson($client);
        $active = $this->makeTag('Synthetic Active');
        $retired = $this->makeTag('Synthetic Retired');
        $this->link($person, $active, $retired);
        $retired->update(['is_active' => false]);
        $admin = $this->user(UserRole::Admin);

        $this->actingAs($admin)->post(route('people.tags.sync', $person), ['tags' => [$active->id, $retired->id]])->assertSessionHas('success');
        $this->assertSame(2, $person->fresh()->tags()->count());

        $this->actingAs($admin)->post(route('people.tags.sync', $person), [])->assertSessionHas('success');
        $this->assertSame(0, $person->fresh()->tags()->count());
    }

    public function test_a_retired_tag_cannot_be_added_anew_through_the_route(): void
    {
        $person = $this->makePerson($this->makeClient());
        $retired = $this->makeTag('Synthetic Retired', ['is_active' => false]);

        $this->actingAs($this->user(UserRole::Admin))->post(route('people.tags.sync', $person), ['tags' => [$retired->id]])
            ->assertSessionHas('error', 'Tags not saved: A retired tag cannot be assigned.');
        $this->assertSame(0, $person->fresh()->tags()->count());
    }

    /** @return array<string, array{0: UserRole, 1: bool}> */
    public static function createFromPickerMatrix(): array
    {
        return [
            'admin' => [UserRole::Admin, true],
            'tech' => [UserRole::Tech, true],
            'billing' => [UserRole::Billing, false],
            'contractor' => [UserRole::Contractor, false],
        ];
    }

    #[DataProvider('createFromPickerMatrix')]
    public function test_create_from_the_picker_needs_the_tag_create_ability(UserRole $role, bool $allowed): void
    {
        $asset = $this->makeAsset($this->makeClient());
        $existing = $this->makeTag('Synthetic Existing');
        $this->link($asset, $existing);

        $response = $this->actingAs($this->user($role))->post(route('assets.tags.sync', $asset), [
            'tags' => [$existing->id], 'q' => '  Synthetic  Kiosk ', 'create' => '1',
        ]);

        if ($allowed) {
            $response->assertSessionHas('success');
            $created = Tag::where('name_key', 'synthetic kiosk')->sole();
            $this->assertSame('Synthetic Kiosk', $created->name);
            $this->assertEqualsCanonicalizing([$existing->id, $created->id], $asset->fresh()->tags()->pluck('tags.id')->all());
        } else {
            $response->assertForbidden();
            $this->assertSame(1, Tag::count());
            $this->assertSame([$existing->id], $asset->fresh()->tags()->pluck('tags.id')->all());
        }
    }

    public function test_create_from_the_picker_reuses_an_existing_name_ignoring_case(): void
    {
        $person = $this->makePerson($this->makeClient());
        $kiosk = $this->makeTag('Synthetic Kiosk');

        $this->actingAs($this->user(UserRole::Tech))->post(route('people.tags.sync', $person), ['q' => 'SYNTHETIC KIOSK', 'create' => '1'])
            ->assertSessionHas('success');

        $this->assertSame(1, Tag::count());
        $this->assertSame([$kiosk->id], $person->fresh()->tags()->pluck('tags.id')->all());
    }

    /**
     * After the role check, the sync request also asks the entity's own update
     * request, so a future rule on that request reaches tags too. Proven by
     * swapping the update request for one that refuses, for an Admin.
     */
    public function test_the_sync_request_asks_each_entity_update_request(): void
    {
        $this->assertSame([
            'people.tags.sync' => PersonUpdateRequest::class,
            'clients.tags.sync' => ClientUpdateRequest::class,
            'assets.tags.sync' => AssetUpdateRequest::class,
        ], EntityTagSyncRequest::UPDATE_REQUESTS);

        $person = $this->makePerson($this->makeClient());
        $tag = $this->makeTag('Synthetic Refused');
        $admin = $this->user(UserRole::Admin);

        // Control: with the real mapping, an Admin's sync goes through.
        $this->actingAs($admin)->post(route('people.tags.sync', $person), ['tags' => [$tag->id]])->assertSessionHas('success');
        $this->assertSame(1, $person->fresh()->tags()->count());

        // Same route, the person update request swapped for one whose authorize() refuses.
        $this->app->bind(EntityTagSyncRequest::class, RefusingSyncRequest::class);
        $this->actingAs($admin)->post(route('people.tags.sync', $person), ['tags' => []])->assertForbidden();
        $this->assertSame(1, $person->fresh()->tags()->count());
    }

    /**
     * With no signed-in user, authorize() answers false on each sync route by
     * itself, not only because the routes sit behind the auth middleware. The
     * request carries the real named route, so a role check that let a missing
     * user through would reach the update request, whose authorize() is true.
     */
    public function test_authorize_is_false_with_no_user_on_every_sync_route(): void
    {
        foreach (array_keys(EntityTagSyncRequest::UPDATE_REQUESTS) as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "{$name} is not registered");

            $request = EntityTagSyncRequest::create('/'.$route->uri(), 'POST');
            $request->setContainer($this->app);
            $request->setRouteResolver(fn () => $route);
            $request->setUserResolver(fn () => null);

            $this->assertNull($request->user());
            $this->assertFalse($request->authorize(), "{$name}: authorize() allowed a request with no user");
        }
    }

    public function test_each_sync_route_sits_in_the_same_middleware_group_as_its_update_route(): void
    {
        foreach (['people', 'clients', 'assets'] as $prefix) {
            $update = Route::getRoutes()->getByName("{$prefix}.update");
            $sync = Route::getRoutes()->getByName("{$prefix}.tags.sync");
            $this->assertNotNull($sync, "{$prefix}.tags.sync is not registered");
            $this->assertSame($update->gatherMiddleware(), $sync->gatherMiddleware(), "{$prefix}: tag sync middleware differs from update");
        }
    }
}

class RefusingPersonUpdateRequest extends PersonUpdateRequest
{
    public function authorize(): bool
    {
        return false;
    }
}

class RefusingSyncRequest extends EntityTagSyncRequest
{
    protected function updateRequestClass(): string
    {
        return RefusingPersonUpdateRequest::class;
    }
}
