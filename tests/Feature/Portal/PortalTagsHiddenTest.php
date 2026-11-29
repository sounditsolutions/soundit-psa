<?php

namespace Tests\Feature\Portal;

use App\Enums\PersonType;
use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use App\Services\TagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Tags are staff-internal: no portal page renders one. A tagged person's portal
 * pages and a tagged asset's portal pages must not contain any tag name.
 * Positive control: the same assertion, run on the staff pages for the same
 * records, finds the names, so the check can fail.
 */
class PortalTagsHiddenTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON_TAG = 'Qzpersontagname';

    private const ASSET_TAG = 'Qzassettagname';

    private const CLIENT_TAG = 'Qzclienttagname';

    private Person $person;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Setting::setValue('portal_enabled', '1');

        $client = Client::create(['name' => 'Synthetic Portal Co']);
        $this->person = Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Portal',
            'last_name' => 'Sample',
            'email' => 'portal-'.uniqid().'@example.test',
            'is_active' => true,
            'portal_enabled' => true,
            'company_wide_access' => true,
        ]);
        $this->asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'SYN-PORTAL-01', 'is_active' => true]);
        $this->asset->users()->attach($this->person->id);

        $service = app(TagService::class);
        $service->attach($this->person, Tag::create(['name' => self::PERSON_TAG]), null, 'system');
        $service->attach($this->asset, Tag::create(['name' => self::ASSET_TAG]), null, 'system');
        $service->attach($client, Tag::create(['name' => self::CLIENT_TAG]), null, 'system');
    }

    private function assertNoTagName(string $html, string $where): void
    {
        foreach ([self::PERSON_TAG, self::ASSET_TAG, self::CLIENT_TAG] as $name) {
            $this->assertStringNotContainsString($name, $html, "{$where} renders the tag {$name}");
        }
        $this->assertStringNotContainsString('tag-pill', $html, "{$where} renders a tag pill");
    }

    public function test_no_portal_page_for_a_tagged_person_or_asset_shows_a_tag(): void
    {
        $pages = [
            'portal.dashboard' => route('portal.dashboard'),
            'portal.account' => route('portal.account'),
            'portal.assets.index' => route('portal.assets.index'),
            'portal.assets.show' => route('portal.assets.show', $this->asset),
        ];
        foreach ($pages as $name => $url) {
            $response = $this->actingAs($this->person, 'portal')->get($url);
            $response->assertOk();
            $this->assertNoTagName($response->getContent(), $name);
        }

        // The asset page did render the asset itself, so the absence above is about tags.
        $this->actingAs($this->person, 'portal')->get(route('portal.assets.show', $this->asset))->assertSee('SYN-PORTAL-01');
    }

    public function test_positive_control_the_same_check_fails_on_the_staff_pages(): void
    {
        $staff = User::factory()->create(['role' => UserRole::Tech, 'is_active' => true]);

        foreach ([
            route('people.show', $this->person) => self::PERSON_TAG,
            route('assets.show', $this->asset) => self::ASSET_TAG,
        ] as $url => $name) {
            $html = $this->actingAs($staff)->get($url)->assertOk()->getContent();
            $failed = false;
            try {
                $this->assertNoTagName($html, $url);
            } catch (\PHPUnit\Framework\ExpectationFailedException $e) {
                $failed = true;
                $this->assertStringContainsString($name, $e->getMessage());
            }
            $this->assertTrue($failed, "the no-tag check passed on the staff page {$url}, so it cannot detect a tag");
        }
    }
}
