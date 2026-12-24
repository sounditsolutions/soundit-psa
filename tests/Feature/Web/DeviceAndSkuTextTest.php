<?php

namespace Tests\Feature\Web;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Contract;
use App\Models\LicenseType;
use App\Models\RecurringInvoiceProfile;
use App\Models\Sku;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Device data, SKU names and licence type names are escaped where a page script
 * joins them into HTML. Each test renders the page and reads the script line that
 * joins one value.
 */
class DeviceAndSkuTextTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Backup <b>"Pro"</b> & O\'Brien';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
    }

    private function page(string $url): string
    {
        return $this->actingAs(User::factory()->create())->get($url)->assertOk()->getContent();
    }

    private function assertEscHelperReturnsEscapedText(string $page, string $text = 'str'): void
    {
        $this->assertSame(1, preg_match_all('/function esc\(str\) \{(.*?)\n\s*\}/s', $page, $found));
        $this->assertSame(
            "if (!str) return ''; var div = document.createElement('div'); div.textContent = {$text}; return div.innerHTML;",
            trim(preg_replace('/\s+/', ' ', $found[1][0])),
        );
    }

    private function assertNeverJoinedRaw(string $value, string $page): void
    {
        $value = preg_quote($value, '/');
        $this->assertDoesNotMatchRegularExpression("/\\+\\s*{$value}(?![\\w.(])|(?<![\\w.]){$value}\\s*\\+/", $page);
    }

    private function contract(): Contract
    {
        return Contract::create([
            'client_id' => Client::factory()->create()->id,
            'name' => 'Agreement',
            'type' => 'managed',
            'status' => 'active',
            'billing_source' => 'psa',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'start_date' => '2026-01-01',
        ]);
    }

    private function sku(array $with = []): Sku
    {
        return Sku::create(['name' => self::NAME, 'sku_code' => 'SYN-1', 'unit_price' => 10, 'is_active' => true] + $with);
    }

    private function optionsInPage(string $variable, string $page): array
    {
        $this->assertSame(1, preg_match("/var {$variable} = (.*);\\n/", $page, $found), $variable);

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_network_speed_is_escaped(): void
    {
        $page = $this->page(route('assets.show', Asset::factory()->create()));

        $this->assertStringContainsString("+ '<td>' + esc(speed) + '</td></tr>';", $page);
        $this->assertNeverJoinedRaw('speed', $page);
        $this->assertEscHelperReturnsEscapedText($page, 'String(str)');
    }

    public function test_the_disk_temperature_is_escaped(): void
    {
        $page = $this->page(route('assets.show', Asset::factory()->create()));

        $this->assertStringContainsString("+ '<td>' + smartBadge + '</td><td>' + esc(temp) + '</td></tr>';", $page);
        $this->assertNeverJoinedRaw('temp', $page);
        $this->assertEscHelperReturnsEscapedText($page, 'String(str)');
    }

    private function pageWithQuickLook(): string
    {
        $client = Client::factory()->create();
        $ticket = Ticket::factory()->create(['client_id' => $client->id]);
        $ticket->assets()->attach(Asset::factory()->create(['client_id' => $client->id]));

        return $this->page(route('tickets.show', $ticket));
    }

    public function test_the_quick_look_link_is_escaped_for_an_attribute(): void
    {
        $page = $this->pageWithQuickLook();

        $this->assertStringContainsString("'<br><a href=\"' + escAttr(data.rmm_url) + '\" target=\"_blank\"", $page);
        $this->assertMatchesRegularExpression(
            '/function escAttr\(str\) \{\s*return esc\(str\)\.replace\(\/"\/g, \'&quot;\'\);\s*\}/',
            $page,
        );
        $this->assertEscHelperReturnsEscapedText($page);
    }

    public function test_the_quick_look_links_only_an_http_or_https_address(): void
    {
        $page = $this->pageWithQuickLook();

        $this->assertMatchesRegularExpression(
            '/if \(\/\^https\?:\\\\\/\\\\\/\/i\.test\(data\.rmm_url\)\) \{[^}]*escAttr\(data\.rmm_url\)[^}]*\}/',
            $page,
        );
        $this->assertSame(2, substr_count($page, 'data.rmm_url'));
    }

    public function test_the_sku_name_is_escaped_in_the_profile_bulk_edit(): void
    {
        $sku = $this->sku();
        RecurringInvoiceProfile::create([
            'contract_id' => $this->contract()->id,
            'name' => 'Monthly',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 30,
            'next_run_date' => '2027-01-01',
        ]);

        $page = $this->page(route('profiles.index'));

        $this->assertSame([['id' => $sku->id, 'name' => self::NAME]], $this->optionsInPage('skuOptions', $page));
        $this->assertStringContainsString("'<option value=\"' + s.id + '\">' + esc(s.name) + '</option>'", $page);
        $this->assertNeverJoinedRaw('s.name', $page);
        $this->assertEscHelperReturnsEscapedText($page);
    }

    public function test_the_sku_name_is_escaped_in_the_contract_bulk_edit(): void
    {
        $sku = $this->sku(['prepaid_time_minutes' => 60]);
        $this->contract();

        $page = $this->page(route('contracts.index-all'));

        $this->assertSame([['id' => $sku->id, 'name' => self::NAME]], $this->optionsInPage('prepaySkuOptions', $page));
        $this->assertStringContainsString("'<option value=\"' + s.id + '\">' + esc(s.name) + '</option>'", $page);
        $this->assertNeverJoinedRaw('s.name', $page);
        $this->assertEscHelperReturnsEscapedText($page);
    }

    public function test_the_licence_type_name_is_escaped_in_the_sku_bulk_edit(): void
    {
        $this->sku();
        $type = LicenseType::create(['name' => self::NAME, 'vendor' => 'synthetic', 'is_active' => true]);

        $page = $this->page(route('skus.index'));

        $this->assertSame([['id' => $type->id, 'name' => self::NAME]], $this->optionsInPage('licenseTypeOptions', $page));
        $this->assertStringContainsString("'<option value=\"' + lt.id + '\">' + esc(lt.name) + '</option>'", $page);
        $this->assertNeverJoinedRaw('lt.name', $page);
        $this->assertEscHelperReturnsEscapedText($page);
    }
}
