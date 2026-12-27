<?php

namespace Tests\Feature\Qbo;

use App\Models\Setting;
use App\Models\User;
use App\Services\Qbo\QboClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Opening the page Intuit sends people to after a disconnect shows a text and changes no setting. */
class QboDisconnectedPageTest extends TestCase
{
    use RefreshDatabase;

    private int $quickBooksReads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        // Integrations reads lists from QuickBooks while connected; this client is not behind the Http facade.
        $this->app->bind(QboClient::class, fn () => new QboClient(new HttpClient(['handler' => function () {
            $this->quickBooksReads++;

            return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], '{"QueryResponse":{}}'));
        }])));
        Setting::setEncrypted('qbo_access_token', 'synthetic-access');
        Setting::setEncrypted('qbo_refresh_token', 'synthetic-refresh');
        Setting::setValue('qbo_realm_id', 'synthetic-company');
        Setting::setValue('qbo_token_expires_at', '2030-01-01 00:00:00');
    }

    /** @return array<int, array<string, mixed>> */
    private function settings(): array
    {
        return Setting::orderBy('key')->get()->map(fn (Setting $setting) => $setting->getAttributes())->all();
    }

    /** @return array<string, array{?string}> */
    public static function visitors(): array
    {
        return ['signed out' => [null], 'ordinary user' => ['user'], 'admin' => ['admin']];
    }

    #[DataProvider('visitors')]
    public function test_opening_the_page_keeps_the_connection(?string $visitor): void
    {
        if ($visitor !== null) {
            $this->actingAs($visitor === 'admin' ? User::factory()->admin()->create() : User::factory()->create());
        }
        $before = $this->settings();
        $this->assertCount(4, array_filter($before, fn (array $row) => str_starts_with($row['key'], 'qbo_')));

        $this->get(route('auth.qbo.disconnected'))->assertOk()
            ->assertSee('If you ended the connection in QuickBooks, invoice sync stops. An administrator can connect it again: open Integrations, press Disconnect if QuickBooks still shows as connected there, then press Connect to QuickBooks.')
            ->assertDontSee('has been removed');

        $this->assertSame($before, $this->settings());
        Http::assertNothingSent();
        $this->assertSame(0, $this->quickBooksReads);
    }

    /** The steps the page gives are the ones Integrations offers. */
    public function test_integrations_offers_disconnect_and_then_connect(): void
    {
        Setting::setEncrypted('qbo_client_id', 'synthetic-client');
        $this->actingAs(User::factory()->admin()->create());
        $connect = '~<a href="'.preg_quote(route('auth.qbo'), '~').'"[^>]*>\s*<i[^>]*></i>Connect to QuickBooks\s*</a>~';

        $page = $this->get(route('settings.integrations'))->assertOk()->assertSee(route('settings.qbo.disconnect'));
        $this->assertDoesNotMatchRegularExpression($connect, $page->getContent());
        $this->assertGreaterThan(0, $this->quickBooksReads, 'The page read QuickBooks through the stand-in');

        $this->post(route('settings.qbo.disconnect'));
        $page = $this->get(route('settings.integrations'))->assertOk()->assertDontSee(route('settings.qbo.disconnect'));
        $this->assertMatchesRegularExpression($connect, $page->getContent());
    }

    public function test_the_disconnect_button_still_removes_the_connection(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('settings.qbo.disconnect'))
            ->assertRedirect(route('settings.integrations'))
            ->assertSessionHas('success', 'Disconnected from QuickBooks Online.');

        $this->assertSame(0, Setting::whereIn('key', ['qbo_access_token', 'qbo_refresh_token', 'qbo_realm_id', 'qbo_token_expires_at'])->count());
    }
}
