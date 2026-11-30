<?php

namespace Tests\Feature\Tags;

use App\Enums\UserRole;
use App\Models\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * How tags render on staff pages: list pills (3 then +N, retired after active,
 * the +N title naming the hidden tags), entity pills and picker, the /tags and
 * /tags/{tag} pages per role, and the Manage sidebar entry.
 */
class TagDisplayTest extends TestCase
{
    use RefreshDatabase;
    use TagWebFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    /** data-tag-id values in document order within $html. @return list<int> */
    private function pillOrder(string $html): array
    {
        preg_match_all('/class="tag-pill[^"]*" data-tag-id="(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    private function rowHtml(string $html, string $marker): string
    {
        $from = strpos($html, $marker);
        $this->assertNotFalse($from, "row marker not found: {$marker}");
        $to = strpos($html, '</tr>', $from);

        return substr($html, $from, $to - $from);
    }

    public function test_list_rows_show_three_pills_retired_after_active_and_a_plus_n_title_naming_the_hidden_tags(): void
    {
        $client = $this->makeClient();
        $person = $this->makePerson($client, 'Rowcheck', 'Sample');
        // Names chosen so plain name order would put the retired tag first.
        $retired = $this->makeTag('Aaa Retired');
        $b = $this->makeTag('Bbb Active');
        $c = $this->makeTag('Ccc Active');
        $d = $this->makeTag('Ddd Active');
        $e = $this->makeTag('Eee Active');
        $this->link($person, $retired, $b, $c, $d, $e);
        $retired->update(['is_active' => false]);

        $html = $this->actingAs($this->user(UserRole::Tech))->get(route('people.index'))->assertOk()->getContent();
        $row = $this->rowHtml($html, 'Rowcheck');

        $this->assertSame([$b->id, $c->id, $d->id], $this->pillOrder($row));
        $this->assertStringContainsString('<span class="tag-more" title="Eee Active, Aaa Retired (retired)"', $row);
        $this->assertStringContainsString('>+2</span>', $row);
    }

    public function test_the_same_ordering_and_title_hold_on_the_clients_and_assets_lists(): void
    {
        $client = $this->makeClient('Rowcheck Client');
        $asset = $this->makeAsset($client, 'ROWCHECK-01');
        $retired = $this->makeTag('Aaa Retired');
        $active = [$this->makeTag('Bbb Active'), $this->makeTag('Ccc Active'), $this->makeTag('Ddd Active')];
        $this->link($client, $retired, ...$active);
        $this->link($asset, $retired, ...$active);
        $retired->update(['is_active' => false]);
        $tech = $this->user(UserRole::Tech);
        $expected = array_map(fn (Tag $t) => $t->id, $active);

        $clientRow = $this->rowHtml($this->actingAs($tech)->get(route('clients.index'))->getContent(), 'Rowcheck Client');
        $this->assertSame($expected, $this->pillOrder($clientRow));
        $this->assertStringContainsString('<span class="tag-more" title="Aaa Retired (retired)"', $clientRow);

        $assetRow = $this->rowHtml($this->actingAs($tech)->get(route('assets.index'))->getContent(), 'ROWCHECK-01');
        $this->assertSame($expected, $this->pillOrder($assetRow));
        $this->assertStringContainsString('<span class="tag-more" title="Aaa Retired (retired)"', $assetRow);
    }

    /**
     * A tag name is user text: in the pill and in the +N title it renders escaped,
     * so a name holding markup or quotes cannot inject script or break out of the
     * title attribute.
     */
    public function test_a_tag_name_with_markup_and_quotes_renders_escaped_in_the_pill_and_the_plus_n_title(): void
    {
        $person = $this->makePerson($this->makeClient(), 'Escapecheck', 'Sample');
        // Name order: the '<' name sorts first (shown as a pill), the 'Zzz' one last (hidden behind +1).
        $shown = $this->makeTag('<script>alert(1)</script>"q\'s');
        $hidden = $this->makeTag('Zzz <script>alert(2)</script>" onmouseover="x\'');
        $this->link($person, $shown, $this->makeTag('Bbb Plain'), $this->makeTag('Ccc Plain'), $hidden);

        $html = $this->actingAs($this->user(UserRole::Tech))->get(route('people.index'))->assertOk()->getContent();
        $row = $this->rowHtml($html, 'Escapecheck');

        $this->assertMatchesRegularExpression(
            '/data-tag-id="'.$shown->id.'"\s*>'.preg_quote('&lt;script&gt;alert(1)&lt;/script&gt;&quot;q&#039;s</span>', '/').'/', $row,
            'the pill name is not escaped');
        $this->assertStringContainsString(
            '<span class="tag-more" title="Zzz &lt;script&gt;alert(2)&lt;/script&gt;&quot; onmouseover=&quot;x&#039;"', $row,
            'the +N title is not escaped');
        $this->assertStringNotContainsString('<script>alert(', $html);
        $this->assertStringNotContainsString('" onmouseover="', $html);
    }

    public function test_three_or_fewer_tags_show_no_plus_n(): void
    {
        $person = $this->makePerson($this->makeClient(), 'Fewtags', 'Sample');
        $this->link($person, $this->makeTag('Synthetic One'), $this->makeTag('Synthetic Two'));

        $row = $this->rowHtml($this->actingAs($this->user(UserRole::Tech))->get(route('people.index'))->getContent(), 'Fewtags');
        $this->assertCount(2, $this->pillOrder($row));
        $this->assertStringNotContainsString('tag-more', $row);
    }

    public function test_entity_pages_show_pills_with_retired_outlined_and_labelled(): void
    {
        $client = $this->makeClient();
        $person = $this->makePerson($client);
        $asset = $this->makeAsset($client);
        $navy = $this->makeTag('Synthetic Buyer', ['color' => 'navy']);
        $retired = $this->makeTag('Synthetic Old');
        foreach ([$person, $client, $asset] as $entity) {
            $this->link($entity, $navy, $retired);
        }
        $retired->update(['is_active' => false]);
        $tech = $this->user(UserRole::Tech);

        foreach ([route('people.show', $person), route('clients.show', $client), route('assets.show', $asset)] as $url) {
            $html = $this->actingAs($tech)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('class="tag-pill tag-pill-navy" data-tag-id="'.$navy->id.'"', $html, $url);
            $this->assertStringContainsString('class="tag-pill tag-pill-retired" data-tag-id="'.$retired->id.'"', $html, $url);
            $this->assertStringContainsString('Synthetic Old <span class="tag-pill-flag">Retired</span>', $html, $url);
        }
    }

    public function test_the_picker_offers_only_active_tags_keeps_linked_retired_ones_checked_and_create_follows_the_role(): void
    {
        $person = $this->makePerson($this->makeClient());
        $linked = $this->makeTag('Synthetic Linked');
        $other = $this->makeTag('Synthetic Other');
        $retiredLinked = $this->makeTag('Synthetic Retired Linked');
        $retiredOther = $this->makeTag('Synthetic Retired Other', ['is_active' => false]);
        $this->link($person, $linked, $retiredLinked);
        $retiredLinked->update(['is_active' => false]);

        $html = $this->actingAs($this->user(UserRole::Tech))->get(route('people.show', $person))->getContent();
        $form = substr($html, strpos($html, 'data-tag-picker'), strpos($html, '</form>', strpos($html, 'data-tag-picker')) - strpos($html, 'data-tag-picker'));

        $this->assertMatchesRegularExpression('/name="tags\[\]" value="'.$linked->id.'"[^>]*\s+checked/', $form);
        $this->assertMatchesRegularExpression('/name="tags\[\]" value="'.$other->id.'"[^>]*>/', $form);
        $this->assertDoesNotMatchRegularExpression('/name="tags\[\]" value="'.$other->id.'"[^>]*checked/', $form);
        $this->assertMatchesRegularExpression('/name="tags\[\]" value="'.$retiredLinked->id.'"[^>]*checked/', $form);
        $this->assertStringNotContainsString('value="'.$retiredOther->id.'"', $form);
        $this->assertStringContainsString('name="create" value="1"', $form);
        $this->assertStringContainsString('0/'.Tag::NAME_MAX, $form);
        $this->assertStringContainsString('<form method="POST" action="'.route('people.tags.sync', $person).'" id="tagPicker-person-'.$person->id.'" data-tag-picker', $html);

        $billingHtml = $this->actingAs($this->user(UserRole::Billing))->get(route('people.show', $person))->getContent();
        $this->assertStringNotContainsString('data-tag-picker', $billingHtml);
        $this->assertStringNotContainsString('name="create" value="1"', $billingHtml);
    }

    /** @return array<string, array{0: UserRole, 1: bool}> */
    public static function editTagsMatrix(): array
    {
        return [
            'admin' => [UserRole::Admin, true],
            'tech' => [UserRole::Tech, true],
            'billing' => [UserRole::Billing, false],
            'contractor' => [UserRole::Contractor, false],
        ];
    }

    /**
     * The Edit tags button and its picker render only for the roles that may sync
     * (Admin, Tech). Billing and Contractor see the pills and nothing to edit them with.
     */
    #[DataProvider('editTagsMatrix')]
    public function test_the_edit_tags_button_and_picker_render_only_for_admin_and_tech(UserRole $role, bool $shown): void
    {
        $client = $this->makeClient();
        $person = $this->makePerson($client);
        $asset = $this->makeAsset($client);
        $tag = $this->makeTag('Synthetic Visible');
        foreach ([$person, $client, $asset] as $entity) {
            $this->link($entity, $tag);
        }
        $user = $this->user($role);

        foreach ([
            'person' => [route('people.show', $person), route('people.tags.sync', $person)],
            'client' => [route('clients.show', $client), route('clients.tags.sync', $client)],
            'asset' => [route('assets.show', $asset), route('assets.tags.sync', $asset)],
        ] as $noun => [$url, $syncUrl]) {
            $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
            // The pill shows for every role.
            $this->assertStringContainsString('data-tag-id="'.$tag->id.'"', $html, "{$noun} page has no pill for {$role->value}");
            foreach (['Edit tags', 'data-tag-picker', 'action="'.$syncUrl.'"', 'tagPicker-'.$noun.'-'] as $needle) {
                if ($shown) {
                    $this->assertStringContainsString($needle, $html, "{$noun} page lacks {$needle} for {$role->value}");
                } else {
                    $this->assertStringNotContainsString($needle, $html, "{$noun} page renders {$needle} for {$role->value}");
                }
            }
        }
    }

    public function test_the_tags_index_renders_admin_controls_for_admin_only_and_create_for_admin_and_tech(): void
    {
        $active = $this->makeTag('Synthetic Active');
        $retired = $this->makeTag('Synthetic Retired', ['is_active' => false]);

        $admin = $this->actingAs($this->user(UserRole::Admin))->get(route('tags.index'))->assertOk()->getContent();
        foreach (['data-tag-action="rename"', 'data-tag-action="retire"', 'data-tag-action="reactivate"', 'data-tag-action="delete"', 'data-tag-create-form'] as $control) {
            $this->assertStringContainsString($control, $admin, "Admin misses {$control}");
        }
        $this->assertStringContainsString('action="'.route('tags.recolour', $active).'"', $admin);

        $tech = $this->actingAs($this->user(UserRole::Tech))->get(route('tags.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-tag-create-form', $tech);
        $this->assertStringContainsString('Synthetic Active', $tech);
        $this->assertStringContainsString('Synthetic Retired', $tech);
        foreach (['data-tag-action=', route('tags.rename', $active), route('tags.recolour', $active), route('tags.retire', $active), route('tags.reactivate', $retired), 'name="confirm_name"'] as $control) {
            $this->assertStringNotContainsString($control, $tech, "Tech sees {$control}");
        }

        $billing = $this->actingAs($this->user(UserRole::Billing))->get(route('tags.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-tag-create-form', $billing);
        $this->assertStringNotContainsString('data-tag-action=', $billing);
    }

    public function test_the_tag_page_groups_records_links_prefiltered_lists_and_hides_admin_controls_from_tech(): void
    {
        $client = $this->makeClient('Grouped Client');
        $tag = $this->makeTag('Synthetic Group');
        $this->link($this->makePerson($client, 'Grouped', 'Person'), $tag);
        $this->link($client, $tag);
        $this->link($this->makeAsset($client, 'GROUPED-01'), $tag);

        $tech = $this->actingAs($this->user(UserRole::Tech))->get(route('tags.show', $tag))->assertOk();
        $tech->assertSee('People (1)')->assertSee('Clients (1)')->assertSee('Assets (1)')
            ->assertSee('Grouped Person')->assertSee('Grouped Client')->assertSee('GROUPED-01')
            ->assertSee('href="'.e(route('people.index', ['tag' => [$tag->id], 'status' => 'all'])).'"', false)
            ->assertSee('href="'.e(route('clients.index', ['tag' => [$tag->id]])).'"', false)
            ->assertSee('href="'.e(route('assets.index', ['tag' => [$tag->id], 'show_inactive' => 1])).'"', false);
        $this->assertStringNotContainsString('data-tag-action=', $tech->getContent());
        $this->assertStringNotContainsString(route('tags.retire', $tag), $tech->getContent());

        $admin = $this->actingAs($this->user(UserRole::Admin))->get(route('tags.show', $tag))->getContent();
        $this->assertStringContainsString('data-tag-action="rename"', $admin);
        $this->assertStringContainsString('data-tag-action="retire"', $admin);
    }

    /** The one <input> element in $html whose id is $id; fails if there is not exactly one. */
    private function inputWithId(string $html, string $id): string
    {
        $count = preg_match_all('/<input\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*>/', $html, $m);
        $this->assertSame(1, $count, "expected one input with id {$id}");

        return $m[0][0];
    }

    /**
     * The raw text of attribute $attr on the one <input> whose id is $id, read
     * up to its closing quote (not up to the first '>', which an unescaped
     * name would contain). The id comes before $attr in the tag page markup.
     */
    private function inputAttribute(string $html, string $id, string $attr): string
    {
        $count = preg_match_all('/<input\b[^>]*\bid="'.preg_quote($id, '/').'"[^>]*?\s'.preg_quote($attr, '/').'="([^"]*)"/', $html, $m);
        $this->assertSame(1, $count, "expected one {$attr} attribute on the input with id {$id}");

        return $m[1][0];
    }

    /**
     * A tag name is typed by a Tech, and an Admin opens the rename and delete
     * modals on the tag page. The name in the rename input's value and in the
     * delete confirmation's placeholder is escaped. Each attribute is checked on
     * its own input element, because the page heading escapes the name too.
     */
    public function test_the_admin_modals_escape_the_tag_name_in_the_rename_value_and_the_delete_placeholder(): void
    {
        $raw = '<b>"Q\'z</b>';
        $tag = $this->makeTag($raw);
        $this->assertSame($raw, $tag->fresh()->name);
        $escaped = e($raw);
        $this->assertSame('&lt;b&gt;&quot;Q&#039;z&lt;/b&gt;', $escaped);

        $html = $this->actingAs($this->user(UserRole::Admin))->get(route('tags.show', $tag))->assertOk()->getContent();

        $rename = $this->inputWithId($html, "tag-{$tag->id}-name");
        $this->assertStringContainsString('name="name"', $rename);
        $this->assertStringContainsString(' value="'.$escaped.'"', $rename, 'the rename input value is not the escaped name');
        $value = $this->inputAttribute($html, "tag-{$tag->id}-name", 'value');
        $this->assertSame($raw, html_entity_decode($value, ENT_QUOTES | ENT_HTML5), 'the rename value attribute does not hold the whole name');
        $this->assertStringNotContainsString('<', $value, 'the rename value attribute is not escaped');

        $confirm = $this->inputWithId($html, "tag-{$tag->id}-confirm");
        $this->assertStringContainsString('name="confirm_name"', $confirm);
        $this->assertStringContainsString(' placeholder="'.$escaped.'"', $confirm, 'the delete confirmation placeholder is not the escaped name');
        $placeholder = $this->inputAttribute($html, "tag-{$tag->id}-confirm", 'placeholder');
        $this->assertSame($raw, html_entity_decode($placeholder, ENT_QUOTES | ENT_HTML5), 'the delete placeholder attribute does not hold the whole name');
        $this->assertStringNotContainsString('<', $placeholder, 'the delete placeholder attribute is not escaped');
    }

    public function test_the_sidebar_lists_tags_under_manage_for_admin_and_tech(): void
    {
        foreach ([UserRole::Admin, UserRole::Tech] as $role) {
            $html = $this->actingAs($this->user($role))->get(route('people.index'))->getContent();
            $manage = strpos($html, '<div class="sidebar-group-label">Manage</div>');
            $service = strpos($html, '<div class="sidebar-group-label">Service</div>');
            $link = strpos($html, 'href="'.route('tags.index').'"');
            $this->assertNotFalse($manage);
            $this->assertNotFalse($link, "{$role->value} has no Tags link");
            $this->assertTrue($manage < $link && $link < $service, "{$role->value}: Tags link is not in the Manage group");
        }
    }
}
