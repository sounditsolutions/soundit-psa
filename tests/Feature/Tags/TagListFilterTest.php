<?php

namespace Tests\Feature\Tags;

use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * The ?tag[]= filter on the People, Clients and Assets lists: several tags
 * combine with AND, so a record with only one of two selected tags is excluded.
 * Chips remove one tag each; "Clear tags" keeps the other filters.
 */
class TagListFilterTest extends TestCase
{
    use RefreshDatabase;
    use TagWebFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    public function test_people_filter_is_and_a_person_with_only_one_of_two_tags_is_excluded(): void
    {
        $client = $this->makeClient();
        $both = $this->makePerson($client, 'Bothtags', 'Sample');
        $one = $this->makePerson($client, 'Onetag', 'Sample');
        $none = $this->makePerson($client, 'Notags', 'Sample');
        $a = $this->makeTag('Synthetic Alpha');
        $b = $this->makeTag('Synthetic Bravo');
        $this->link($both, $a, $b);
        $this->link($one, $a);

        $response = $this->actingAs($this->user(UserRole::Tech))->get(route('people.index', ['tag' => [$a->id, $b->id]]));

        $response->assertOk()->assertSee('Bothtags')->assertDontSee('Onetag')->assertDontSee('Notags');

        // Control: one tag alone lists both tagged people, so the exclusion above is the AND.
        $this->actingAs($this->user(UserRole::Tech))->get(route('people.index', ['tag' => [$a->id]]))
            ->assertSee('Bothtags')->assertSee('Onetag')->assertDontSee('Notags');
    }

    public function test_clients_filter_is_and_a_client_with_only_one_of_two_tags_is_excluded(): void
    {
        $both = $this->makeClient('Bothtags Client');
        $one = $this->makeClient('Onetag Client');
        $this->makeClient('Notags Client');
        $a = $this->makeTag('Synthetic Alpha');
        $b = $this->makeTag('Synthetic Bravo');
        $this->link($both, $a, $b);
        $this->link($one, $a);

        $this->actingAs($this->user(UserRole::Tech))->get(route('clients.index', ['tag' => [$a->id, $b->id]]))
            ->assertOk()->assertSee('Bothtags Client')->assertDontSee('Onetag Client')->assertDontSee('Notags Client');

        $this->actingAs($this->user(UserRole::Tech))->get(route('clients.index', ['tag' => [$a->id]]))
            ->assertSee('Bothtags Client')->assertSee('Onetag Client')->assertDontSee('Notags Client');
    }

    public function test_assets_filter_is_and_an_asset_with_only_one_of_two_tags_is_excluded(): void
    {
        $client = $this->makeClient();
        $both = $this->makeAsset($client, 'BOTHTAGS-01');
        $one = $this->makeAsset($client, 'ONETAG-01');
        $this->makeAsset($client, 'NOTAGS-01');
        $a = $this->makeTag('Synthetic Alpha');
        $b = $this->makeTag('Synthetic Bravo');
        $this->link($both, $a, $b);
        $this->link($one, $a);

        $this->actingAs($this->user(UserRole::Tech))->get(route('assets.index', ['tag' => [$a->id, $b->id]]))
            ->assertOk()->assertSee('BOTHTAGS-01')->assertDontSee('ONETAG-01')->assertDontSee('NOTAGS-01');

        $this->actingAs($this->user(UserRole::Tech))->get(route('assets.index', ['tag' => [$a->id]]))
            ->assertSee('BOTHTAGS-01')->assertSee('ONETAG-01')->assertDontSee('NOTAGS-01');
    }

    public function test_the_client_people_and_assets_tabs_apply_the_same_and_filter(): void
    {
        $client = $this->makeClient();
        $both = $this->makePerson($client, 'Bothtags', 'Sample');
        $this->makePerson($client, 'Onetag', 'Sample');
        $bothAsset = $this->makeAsset($client, 'BOTHTAGS-02');
        $oneAsset = $this->makeAsset($client, 'ONETAG-02');
        $a = $this->makeTag('Synthetic Alpha');
        $b = $this->makeTag('Synthetic Bravo');
        $this->link($both, $a, $b);
        $this->link($bothAsset, $a, $b);
        $this->link($oneAsset, $a);
        $tech = $this->user(UserRole::Tech);

        // The client page names its contacts elsewhere too, so read only the tab's list.
        $people = $this->pane($this->actingAs($tech)->get(route('clients.people', ['client' => $client, 'tag' => [$a->id, $b->id]]))->assertOk()->getContent(), 'people');
        $this->assertStringContainsString('Bothtags', $people);
        $this->assertStringNotContainsString('Onetag', $people);
        $assets = $this->pane($this->actingAs($tech)->get(route('clients.assets', ['client' => $client, 'tag' => [$a->id, $b->id]]))->assertOk()->getContent(), 'assets');
        $this->assertStringContainsString('BOTHTAGS-02', $assets);
        $this->assertStringNotContainsString('ONETAG-02', $assets);

        // Control: without the filter both show in the same panes.
        $people = $this->pane($this->actingAs($tech)->get(route('clients.people', ['client' => $client]))->getContent(), 'people');
        $this->assertStringContainsString('Onetag', $people);
        $assets = $this->pane($this->actingAs($tech)->get(route('clients.assets', ['client' => $client]))->getContent(), 'assets');
        $this->assertStringContainsString('ONETAG-02', $assets);
    }

    private function pane(string $html, string $id): string
    {
        $from = strpos($html, 'id="'.$id.'" role="tabpanel"');
        $this->assertNotFalse($from, "tab pane {$id} not found");
        $to = strpos($html, 'role="tabpanel"', $from + 20);

        return substr($html, $from, ($to === false ? strlen($html) : $to) - $from);
    }

    public function test_one_shared_filter_partial_is_included_by_all_three_lists(): void
    {
        foreach (['people/_list', 'clients/index', 'assets/_list'] as $view) {
            $source = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString("@include('tags._filter', ['part' => 'control'", $source, "{$view} does not include the shared tag filter control");
            $this->assertStringContainsString("@include('tags._filter', ['part' => 'chips'", $source, "{$view} does not include the shared tag filter chips");
        }
    }

    public function test_chips_remove_one_tag_each_and_clear_tags_keeps_the_other_filters(): void
    {
        $client = $this->makeClient();
        $a = $this->makeTag('Synthetic Alpha');
        $b = $this->makeTag('Synthetic Bravo');
        $this->link($this->makePerson($client), $a, $b);

        $html = $this->actingAs($this->user(UserRole::Tech))
            ->get(route('people.index', ['search' => 'Sample', 'status' => 'all', 'tag' => [$a->id, $b->id]]))
            ->assertOk()->getContent();

        $removeA = e(url('/people').'?'.http_build_query(['search' => 'Sample', 'status' => 'all', 'tag' => [$b->id]]));
        $removeB = e(url('/people').'?'.http_build_query(['search' => 'Sample', 'status' => 'all', 'tag' => [$a->id]]));
        $clear = e(url('/people').'?'.http_build_query(['search' => 'Sample', 'status' => 'all']));
        $this->assertStringContainsString('href="'.$removeA.'" aria-label="Remove tag Synthetic Alpha"', $html);
        $this->assertStringContainsString('href="'.$removeB.'" aria-label="Remove tag Synthetic Bravo"', $html);
        $this->assertStringContainsString('href="'.$clear.'" data-tag-clear', $html);
        $this->assertStringContainsString('Tagged with all of:', $html);
    }
}
