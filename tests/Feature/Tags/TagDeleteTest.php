<?php

namespace Tests\Feature\Tags;

use App\Enums\UserRole;
use App\Models\Tag;
use App\Models\TagAssignmentLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Hard delete of a tag is allowed only at zero links (person_tag + client_tag +
 * asset_tag); a tag in use answers 409 and nothing is deleted or unlinked.
 */
class TagDeleteTest extends TestCase
{
    use RefreshDatabase;
    use TagWebFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    public function test_delete_at_zero_links_succeeds_with_the_typed_name(): void
    {
        $tag = $this->makeTag('Synthetic Unused');

        $this->actingAs($this->user(UserRole::Admin))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => ' synthetic UNUSED '])
            ->assertRedirect(route('tags.index'))->assertSessionHas('success', 'Tag deleted.');

        $this->assertFalse(Tag::whereKey($tag->id)->exists());
    }

    /** @return array<string, array{0: string}> */
    public static function internalSpacingNames(): array
    {
        return [
            'three spaces inside' => ['Synthetic   Unused'],
            'a tab inside' => ["synthetic\tUNUSED"],
        ];
    }

    /** "Ignoring spacing" covers the inside of the name too: a run of spaces or a tab counts as one space. */
    #[DataProvider('internalSpacingNames')]
    public function test_delete_at_zero_links_ignores_internal_spacing_in_the_typed_name(string $typed): void
    {
        $tag = $this->makeTag('Synthetic Unused');

        $this->actingAs($this->user(UserRole::Admin))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => $typed])
            ->assertRedirect(route('tags.index'))->assertSessionHas('success', 'Tag deleted.');

        $this->assertFalse(Tag::whereKey($tag->id)->exists(), 'a delete confirmed with internal spacing was refused');
    }

    public function test_delete_at_zero_links_needs_the_typed_name(): void
    {
        $tag = $this->makeTag('Synthetic Unused');

        $this->actingAs($this->user(UserRole::Admin))->from(route('tags.index'))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => 'something else'])
            ->assertRedirect(route('tags.index'))->assertSessionHas('error');

        $this->assertTrue(Tag::whereKey($tag->id)->exists());
    }

    /** @return array<string, array{0: string}> */
    public static function nearMissNames(): array
    {
        return [
            'a prefix of the name' => ['Synthetic Unuse'],
            'a shorter prefix' => ['synthetic'],
            'a superset of the name' => ['Synthetic Unused Extra'],
            'the name with a suffix and no space' => ['Synthetic Unusedx'],
            'empty' => [''],
        ];
    }

    /** confirm_name must equal the name (ignoring case and spacing), not merely start or end it. */
    #[DataProvider('nearMissNames')]
    public function test_delete_refuses_a_prefix_or_a_superset_of_the_name(string $typed): void
    {
        $tag = $this->makeTag('Synthetic Unused');

        $this->actingAs($this->user(UserRole::Admin))->from(route('tags.index'))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => $typed])
            ->assertRedirect(route('tags.index'))
            ->assertSessionHas('error', 'Tag not deleted: the name you typed does not match.');

        $this->assertTrue(Tag::whereKey($tag->id)->exists(), "a delete confirmed with '{$typed}' went through");
    }

    /** @return array<string, array{0: string}> */
    public static function linkedTypes(): array
    {
        return ['person' => ['person'], 'client' => ['client'], 'asset' => ['asset']];
    }

    #[DataProvider('linkedTypes')]
    public function test_delete_in_use_returns_409_and_deletes_nothing(string $type): void
    {
        $client = $this->makeClient();
        $entity = match ($type) {
            'person' => $this->makePerson($client),
            'client' => $client,
            'asset' => $this->makeAsset($client),
        };
        $tag = $this->makeTag('Synthetic Used');
        $this->link($entity, $tag);
        $logRows = TagAssignmentLog::count();

        $response = $this->actingAs($this->user(UserRole::Admin))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => 'Synthetic Used']);

        $response->assertStatus(409);
        $response->assertSee('Retire instead');
        $this->assertTrue(Tag::whereKey($tag->id)->exists());
        $this->assertSame(1, $entity->fresh()->tags()->count());
        $this->assertSame($logRows, TagAssignmentLog::count());
    }

    public function test_delete_in_use_as_json_reports_the_per_type_counts(): void
    {
        $client = $this->makeClient();
        $tag = $this->makeTag('Synthetic Used');
        $this->link($this->makePerson($client), $tag);
        $this->link($this->makePerson($client, 'Other', 'Person'), $tag);
        $this->link($client, $tag);

        $this->actingAs($this->user(UserRole::Admin))
            ->deleteJson(route('tags.destroy', $tag), ['confirm_name' => 'Synthetic Used'])
            ->assertStatus(409)
            ->assertJsonPath('counts', ['person' => 2, 'client' => 1, 'asset' => 0, 'total' => 3]);

        $this->assertSame(3, DB::table('person_tag')->count() + DB::table('client_tag')->count());
    }

    public function test_a_link_held_by_a_soft_deleted_record_still_blocks_delete(): void
    {
        $person = $this->makePerson($this->makeClient());
        $tag = $this->makeTag('Synthetic Used');
        $this->link($person, $tag);
        $person->delete();

        $this->actingAs($this->user(UserRole::Admin))
            ->delete(route('tags.destroy', $tag), ['confirm_name' => 'Synthetic Used'])->assertStatus(409);
        $this->assertTrue(Tag::whereKey($tag->id)->exists());
    }

    public function test_the_in_use_modal_offers_only_retire_instead_and_cancel_and_the_unused_one_asks_for_the_name(): void
    {
        $used = $this->makeTag('Synthetic Used');
        $unused = $this->makeTag('Synthetic Unused');
        $this->link($this->makePerson($this->makeClient()), $used);

        $html = $this->actingAs($this->user(UserRole::Admin))->get(route('tags.index'))->assertOk()->getContent();

        $usedModal = $this->between($html, 'id="tag-'.$used->id.'-delete"', '<div class="modal fade');
        $this->assertStringContainsString('Retire instead', $usedModal);
        $this->assertStringContainsString('Cancel', $usedModal);
        $this->assertStringContainsString('<th class="fw-semibold pe-4">People</th><td class="text-end">1</td>', $usedModal);
        $this->assertStringNotContainsString('confirm_name', $usedModal);
        $this->assertStringNotContainsString('action="'.route('tags.destroy', $used).'"', $usedModal);

        $unusedModal = $this->between($html, 'id="tag-'.$unused->id.'-delete"', '</form>');
        $this->assertStringContainsString('name="confirm_name"', $unusedModal);
        $this->assertStringContainsString('action="'.route('tags.destroy', $unused).'"', $unusedModal);
        $this->assertStringNotContainsString('Retire instead', $unusedModal);
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        $this->assertNotFalse($from, "marker not found: {$start}");
        $to = strpos($html, $end, $from);

        return substr($html, $from, ($to === false ? strlen($html) : $to) - $from);
    }
}
