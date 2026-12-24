<?php

namespace Tests\Feature\Qbo;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Opening the page Intuit sends people to after a disconnect shows a text and writes nothing. */
class QboDisconnectedPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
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
            ->assertSee('QuickBooks reports that the connection was ended. Invoice sync stops until an administrator reconnects it in Integrations.')
            ->assertDontSee('has been removed');

        $this->assertSame($before, $this->settings());
        Http::assertNothingSent();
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
