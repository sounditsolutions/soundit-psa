<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Only an admin may save the AI triage settings. Other staff see the card and its state, not the form. */
class TriageSettingsAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const STORED = [
        'triage_enabled' => '',
        'triage_auto_new_tickets' => '1',
        'triage_auto_review' => '',
        'triage_review_frequency_minutes' => '45',
        'triage_review_auto_close' => '',
        'triage_review_auto_close_threshold' => '91',
        'triage_default_assignee_id' => '',
        'triage_system_user_id' => '',
        'triage_model' => 'stored-model',
        'triage_max_tokens_per_run' => '30000',
        'triage_daily_token_limit' => '300000',
        'triage_review_batch_size' => '7',
        'triage_stage_contact_resolution' => '0',
        'triage_stage_junk_filter' => '1',
        'triage_stage_classification' => '1',
        'triage_stage_asset_assignment' => '1',
        'triage_stage_technical_triage' => '1',
        'triage_stage_conversation_review' => '1',
    ];

    private const POSTED = [
        'triage_enabled' => '1',
        'triage_auto_review' => '1',
        'triage_review_frequency_minutes' => 15,
        'triage_review_auto_close' => '1',
        'triage_review_auto_close_threshold' => 60,
        'triage_model' => 'posted-model',
        'triage_max_tokens_per_run' => 50000,
        'triage_daily_token_limit' => 500000,
        'triage_review_batch_size' => 9,
        'triage_stage_contact_resolution' => '1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (self::STORED as $key => $value) {
            Setting::setValue($key, $value);
        }
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function stored(): array
    {
        return Setting::where('key', 'like', 'triage%')->orderBy('key')->pluck('value', 'key')->all();
    }

    public static function nonAdmins(): array
    {
        $roles = array_filter(UserRole::cases(), fn (UserRole $r) => $r !== UserRole::Admin);

        return array_combine(array_column($roles, 'value'), array_map(fn ($r) => [$r], $roles));
    }

    #[DataProvider('nonAdmins')]
    public function test_a_non_admin_post_is_refused_and_changes_no_setting(UserRole $role): void
    {
        $before = $this->stored();

        $this->actingAs($this->user($role))
            ->post(route('settings.integrations.triage.update'), self::POSTED)
            ->assertForbidden();

        $this->assertSame($before, $this->stored());
    }

    public function test_an_admin_post_saves_as_before(): void
    {
        $this->actingAs($this->user(UserRole::Admin))
            ->post(route('settings.integrations.triage.update'), self::POSTED)
            ->assertRedirect(route('settings.integrations'))
            ->assertSessionHas('success', 'AI Triage settings saved.');

        $expected = array_merge(self::STORED, array_map(strval(...), self::POSTED), [
            'triage_auto_new_tickets' => '',
            'triage_stage_junk_filter' => '0',
            'triage_stage_classification' => '0',
            'triage_stage_asset_assignment' => '0',
            'triage_stage_technical_triage' => '0',
            'triage_stage_conversation_review' => '0',
        ]);
        ksort($expected);
        $this->assertSame($expected, $this->stored());
    }

    #[DataProvider('nonAdmins')]
    public function test_the_page_shows_a_non_admin_the_state_but_not_the_form(UserRole $role): void
    {
        $user = $this->user($role);

        foreach (['' => 'Disabled', '1' => 'Enabled'] as $stored => $badge) {
            Setting::setValue('triage_enabled', (string) $stored);

            $html = $this->actingAs($user)->get(route('settings.integrations'))
                ->assertOk()
                ->assertSee('id="triage-admin-only"', false)
                ->assertDontSee(route('settings.integrations.triage.update', absolute: false), false)
                ->assertDontSee('name="triage_', false)
                ->getContent();

            $card = Str::before(Str::after($html, 'AI Ticket Triage'), 'id="triage-admin-only"');
            preg_match_all('/<span class="badge[^>]*>([^<]*)</', $card, $badges);
            $this->assertSame([$badge], $badges[1]);
        }
    }

    public function test_the_page_shows_an_admin_the_form(): void
    {
        $page = $this->actingAs($this->user(UserRole::Admin))->get(route('settings.integrations'))
            ->assertOk()
            ->assertSee(route('settings.integrations.triage.update'), false)
            ->assertDontSee('id="triage-admin-only"', false);

        foreach (array_keys(self::STORED) as $field) {
            $page->assertSee('name="'.$field.'"', false);
        }
    }
}
