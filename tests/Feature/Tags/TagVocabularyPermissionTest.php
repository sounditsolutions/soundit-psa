<?php

namespace Tests\Feature\Tags;

use App\Enums\UserRole;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TagPolicy as measured through the /tags routes, per role:
 *  - create, and create with a chosen colour: Admin and Tech; Billing and Contractor 403.
 *  - rename, recolour, retire, reactivate, delete: Admin only; everyone else 403.
 *  - a guest is redirected to the login page and nothing changes.
 * Each refused call is also checked to have changed nothing.
 */
class TagVocabularyPermissionTest extends TestCase
{
    use RefreshDatabase;
    use TagWebFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    /** @return array<string, array{0: UserRole, 1: bool}> */
    public static function createMatrix(): array
    {
        return [
            'admin' => [UserRole::Admin, true],
            'tech' => [UserRole::Tech, true],
            'billing' => [UserRole::Billing, false],
            'contractor' => [UserRole::Contractor, false],
        ];
    }

    /** @return array<string, array{0: UserRole, 1: bool}> */
    public static function adminOnlyMatrix(): array
    {
        return [
            'admin' => [UserRole::Admin, true],
            'tech' => [UserRole::Tech, false],
            'billing' => [UserRole::Billing, false],
            'contractor' => [UserRole::Contractor, false],
        ];
    }

    #[DataProvider('createMatrix')]
    public function test_create_per_role(UserRole $role, bool $allowed): void
    {
        $user = $this->user($role);
        $response = $this->actingAs($user)->from(route('tags.index'))->post(route('tags.store'), ['name' => '  Synthetic   Buyer ']);

        if ($allowed) {
            $response->assertRedirect(route('tags.index'));
            $tag = Tag::sole();
            $this->assertSame('Synthetic Buyer', $tag->name);
            $this->assertSame(Tag::DEFAULT_COLOR, $tag->color);
            $this->assertSame($user->id, $tag->created_by);
        } else {
            $response->assertForbidden();
            $this->assertSame(0, Tag::count());
        }
    }

    #[DataProvider('createMatrix')]
    public function test_create_with_a_colour_per_role(UserRole $role, bool $allowed): void
    {
        $response = $this->actingAs($this->user($role))->post(route('tags.store'), ['name' => 'Synthetic VIP', 'color' => 'danger']);

        if ($allowed) {
            $response->assertRedirect();
            $this->assertSame('danger', Tag::sole()->color);
        } else {
            $response->assertForbidden();
            $this->assertSame(0, Tag::count());
        }
    }

    /** A new tag is always active: is_active in the request body is ignored, whatever its value. */
    public function test_store_ignores_is_active_a_new_tag_is_always_active(): void
    {
        $admin = $this->user(UserRole::Admin);

        foreach (['0', 'false', ''] as $i => $value) {
            $this->actingAs($admin)->post(route('tags.store'), ['name' => "Synthetic Fresh {$i}", 'is_active' => $value])
                ->assertRedirect()->assertSessionHas('success');
            $tag = Tag::where('name_key', "synthetic fresh {$i}")->sole();
            $this->assertTrue($tag->fresh()->is_active, "store honoured is_active='{$value}'");
        }
    }

    public function test_create_refuses_a_colour_outside_the_list_and_a_duplicate_name(): void
    {
        $tech = $this->user(UserRole::Tech);
        $this->actingAs($tech)->post(route('tags.store'), ['name' => 'Synthetic Gold', 'color' => 'gold'])->assertSessionHasErrors('color');
        $this->assertSame(0, Tag::count());

        $this->makeTag('Synthetic Buyer');
        $this->actingAs($tech)->post(route('tags.store'), ['name' => 'SYNTHETIC buyer'])->assertSessionHas('error');
        $this->assertSame(1, Tag::count());
    }

    #[DataProvider('adminOnlyMatrix')]
    public function test_rename_per_role(UserRole $role, bool $allowed): void
    {
        $tag = $this->makeTag('Synthetic Old');
        $response = $this->actingAs($this->user($role))->patch(route('tags.rename', $tag), ['name' => 'Synthetic New']);

        $allowed ? $response->assertRedirect() : $response->assertForbidden();
        $this->assertSame($allowed ? 'Synthetic New' : 'Synthetic Old', $tag->fresh()->name);
    }

    public function test_rename_to_another_tags_name_is_refused_ignoring_case(): void
    {
        $this->makeTag('Synthetic Alpha');
        $tag = $this->makeTag('Synthetic Bravo');
        $this->actingAs($this->user(UserRole::Admin))->patch(route('tags.rename', $tag), ['name' => 'synthetic ALPHA'])->assertSessionHas('error');
        $this->assertSame('Synthetic Bravo', $tag->fresh()->name);
    }

    #[DataProvider('adminOnlyMatrix')]
    public function test_recolour_per_role(UserRole $role, bool $allowed): void
    {
        $tag = $this->makeTag('Synthetic Hue');
        $response = $this->actingAs($this->user($role))->patch(route('tags.recolour', $tag), ['color' => 'success']);

        $allowed ? $response->assertRedirect() : $response->assertForbidden();
        $this->assertSame($allowed ? 'success' : Tag::DEFAULT_COLOR, $tag->fresh()->color);
    }

    #[DataProvider('adminOnlyMatrix')]
    public function test_retire_per_role(UserRole $role, bool $allowed): void
    {
        $tag = $this->makeTag('Synthetic Retire');
        $response = $this->actingAs($this->user($role))->post(route('tags.retire', $tag));

        $allowed ? $response->assertRedirect() : $response->assertForbidden();
        $this->assertSame(! $allowed, $tag->fresh()->is_active);
    }

    #[DataProvider('adminOnlyMatrix')]
    public function test_reactivate_per_role(UserRole $role, bool $allowed): void
    {
        $tag = $this->makeTag('Synthetic Back', ['is_active' => false]);
        $response = $this->actingAs($this->user($role))->post(route('tags.reactivate', $tag));

        $allowed ? $response->assertRedirect() : $response->assertForbidden();
        $this->assertSame($allowed, $tag->fresh()->is_active);
    }

    #[DataProvider('adminOnlyMatrix')]
    public function test_delete_per_role(UserRole $role, bool $allowed): void
    {
        $tag = $this->makeTag('Synthetic Gone');
        $response = $this->actingAs($this->user($role))->delete(route('tags.destroy', $tag), ['confirm_name' => 'Synthetic Gone']);

        $allowed ? $response->assertRedirect(route('tags.index')) : $response->assertForbidden();
        $this->assertSame(! $allowed, Tag::whereKey($tag->id)->exists());
    }

    public function test_a_guest_is_sent_to_login_by_every_tag_route_and_nothing_changes(): void
    {
        $tag = $this->makeTag('Synthetic Guest');
        $calls = [
            ['get', route('tags.index'), []],
            ['get', route('tags.show', $tag), []],
            ['post', route('tags.store'), ['name' => 'Synthetic Other']],
            ['post', route('tags.store'), ['name' => 'Synthetic Other', 'color' => 'navy']],
            ['patch', route('tags.rename', $tag), ['name' => 'Synthetic Renamed']],
            ['patch', route('tags.recolour', $tag), ['color' => 'navy']],
            ['post', route('tags.retire', $tag), []],
            ['post', route('tags.reactivate', $tag), []],
            ['delete', route('tags.destroy', $tag), ['confirm_name' => 'Synthetic Guest']],
        ];
        foreach ($calls as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect(route('login'));
        }

        $fresh = $tag->fresh();
        $this->assertSame(1, Tag::count());
        $this->assertSame(['Synthetic Guest', Tag::DEFAULT_COLOR, true], [$fresh->name, $fresh->color, $fresh->is_active]);
    }

    #[DataProvider('createMatrix')]
    public function test_every_staff_role_can_read_the_tag_pages(UserRole $role, bool $unused): void
    {
        $tag = $this->makeTag('Synthetic Read');
        $user = $this->user($role);
        $this->actingAs($user)->get(route('tags.index'))->assertOk()->assertSee('Synthetic Read');
        $this->actingAs($user)->get(route('tags.show', $tag))->assertOk();
    }

    public function test_the_settings_admin_group_is_unchanged_a_tech_still_gets_403(): void
    {
        config(['signing.enabled' => true]);
        $tech = $this->user(UserRole::Tech);
        // An existing /settings route inside the admin middleware group.
        $this->actingAs($tech)->get(route('settings.agreement-templates.index'))->assertForbidden();
        // Positive control: the same route answers an Admin, so the 403 is the group's, not a broken route.
        $this->actingAs($this->user(UserRole::Admin))->get(route('settings.agreement-templates.index'))->assertOk();
    }
}
