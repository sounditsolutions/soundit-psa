<?php

namespace Tests\Feature\ControlD;

use App\Models\Client;
use App\Models\ControlDOnboardingIntent;
use App\Models\Setting;
use App\Models\User;
use App\Services\ControlD\ControlDClient;
use App\Services\ControlD\ControlDClientException;
use App\Services\ControlD\ControlDOnboardingStaged;
use App\Services\ControlD\ControlDProvisioning;
use App\Services\ControlD\ControlDTacticalDeploy;
use App\Services\ControlD\ControlDWriteRejectedException;
use App\Support\ControlDConfig;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * AT1PIEoL: Control D issues provisioning codes of 31 characters as well as 32. The read-back
 * (create() and the in-app reconcile, both through confirmRow()) accepts the vendor's code shape
 * (ControlDProvisioning::isCodeShaped()), not exactly 32, and still refuses empty, short and
 * malformed codes. Redaction (ControlDClient::carriesCodeRun()) covers a 31-character code.
 * Every code here is synthetic. Every vendor exchange is a Guzzle MockHandler;
 * Http::fake() and Http::preventStrayRequests() guard the rest.
 */
class ControlDCode31Test extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'synthetic-key';

    private const ORG = 'testorg001';

    /** Synthetic: 31 letters and digits. */
    private const CODE31 = 'syn31abcdef0123456789ABCDEFGHIJ';

    /** Synthetic: the vendor's org-v1- prefix and a tail, 31 characters in all. */
    private const PREFIXED31 = 'org-v1-synth0123456789abcdefABC';

    /** Synthetic: 32 letters and digits (the length every earlier code had). */
    private const CODE32 = 'syn32abcdef0123456789ABCDEFGHIJK';

    private array $history = [];

    /** B3 refuses an ambient transaction; same construction as ControlDReconcileTest. */
    public function beginDatabaseTransaction(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('controld_enabled', '1');
        Setting::setEncrypted('controld_api_key', self::KEY);
        Setting::setValue('controld_stats_endpoint', 'synthetic-region');
        foreach (['tactical_client_field_id' => '18', 'default_profile_id' => 'testprofile01', 'code_profile_id' => '444444synthDD', 'code_expiry_days' => '7',
            'code_device_limit_headroom' => '2', 'code_analytics_level' => '0', 'code_intercept_mode' => 'standard'] as $key => $value) {
            Setting::setValue('controld_'.$key, $value);
        }
        Setting::setValue(ControlDConfig::ONBOARDING_ENABLED_SETTING, '1');
    }

    public function test_the_synthetic_codes_have_the_lengths_they_claim(): void
    {
        $this->assertSame([31, 31, 32], [strlen(self::CODE31), strlen(self::PREFIXED31), strlen(self::CODE32)]);
    }

    private function ok(array $body): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'body' => $body], JSON_THROW_ON_ERROR));
    }

    private function transport(array $responses): ControlDClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([...$responses, ...array_fill(0, 8, new Response(503))]));
        $stack->push(Middleware::history($this->history));

        return new ControlDClient(['api_key' => self::KEY, 'handler' => $stack]);
    }

    private function row(array $overrides = []): array
    {
        $row = json_decode(file_get_contents(base_path('tests/Fixtures/ControlD/provision.json')), true, flags: JSON_THROW_ON_ERROR);

        return array_merge($row, $overrides);
    }

    private function fields(): array
    {
        return array_intersect_key($this->row(), array_flip(['icon', 'profile_id', 'max', 'ts_exp', 'stats', 'intercept_mode']));
    }

    /** create(): preflight GETs, the POST, then the read-back GET carrying $row. */
    private function create(array $row): array
    {
        $preflight = [
            $this->ok(['types' => ['os' => ['icons' => ['desktop-windows' => ['name' => 'Windows']]]]]),
            $this->ok(['profiles' => [['PK' => 'testprofile01']]]),
        ];
        $service = new ControlDProvisioning($this->transport([...$preflight, $this->ok(['provision' => $row]), $this->ok(['provisions' => [$row]])]));

        return $service->create(self::ORG, $this->fields());
    }

    public static function acceptedCodes(): array
    {
        return [
            '31 letters and digits' => [self::CODE31],
            '31 with the org-v1- prefix' => [self::PREFIXED31],
            '32 letters and digits' => [self::CODE32],
            '64, the longest' => [str_repeat('a1', 32)],
        ];
    }

    #[DataProvider('acceptedCodes')]
    public function test_create_binds_a_code_of_the_vendors_shape(string $code): void
    {
        $this->assertSame(['PK' => 'fixture001', 'code' => $code, 'deactivation_pin' => null], $this->create($this->row(['code' => $code])));
        $this->assertSame(['GET', 'GET', 'POST', 'GET'], array_map(fn ($h) => $h['request']->getMethod(), $this->history));
    }

    public static function refusedCodes(): array
    {
        return [
            'absent' => ['__absent__'],
            'null' => [null],
            'integer' => [1234567890123456789],
            'empty' => [''],
            'short (30)' => [substr(self::CODE31, 0, 30)],
            'short prefixed (30)' => [substr(self::PREFIXED31, 0, 30)],
            'prefix only' => ['org-v1-'],
            'over-long (65)' => [str_repeat('a', 65)],
            'leading space' => [' '.substr(self::CODE32, 1)],
            'trailing newline' => [self::CODE31."\n"],
            'inner space' => [substr(self::CODE32, 0, 16).' '.substr(self::CODE32, 17)],
            'tab' => [substr(self::CODE32, 0, 16)."\t".substr(self::CODE32, 17)],
            'zero-width space' => [self::CODE31."\u{200B}"],
            'NUL' => [self::CODE31."\0"],
            'underscore' => [substr(self::CODE32, 0, 16).'_'.substr(self::CODE32, 17)],
            'slash' => ['../'.self::CODE31],
            'hyphen outside the prefix' => [substr(self::CODE32, 0, 16).'-'.substr(self::CODE32, 17)],
            'trailing hyphen' => [self::CODE31.'-'],
            'other prefix' => ['org-v2-'.substr(self::CODE32, 7)],
            // F1 (L1): the prefix is lower case; a case-insensitive match would accept these.
            'uppercase prefix' => ['ORG-V1-'.substr(self::CODE32, 7)],
            'mixed-case prefix' => ['Org-v1-'.substr(self::CODE32, 7)],
            // F1 (L2): the prefix appears at most once.
            'doubled prefix' => ['org-v1-org-v1-'.substr(self::CODE32, 0, 24)],
            'non-ASCII letter' => [substr(self::CODE32, 0, 31).'é'],
        ];
    }

    #[DataProvider('refusedCodes')]
    public function test_create_refuses_an_empty_short_or_malformed_code_as_uncertain(mixed $code): void
    {
        $row = $code === '__absent__' ? array_diff_key($this->row(), ['code' => true]) : $this->row(['code' => $code]);
        try {
            $this->create($row);
            $this->fail('Expected the read-back to refuse.');
        } catch (\App\Services\ControlD\ControlDWriteUncertainException $e) {
            $this->assertSame('read-back', $e->phase);
        }
    }

    #[DataProvider('refusedCodes')]
    public function test_the_shape_refuses_an_empty_short_or_malformed_code(mixed $code): void
    {
        $this->assertFalse(ControlDProvisioning::isCodeShaped($code === '__absent__' ? null : $code));
    }

    #[DataProvider('acceptedCodes')]
    public function test_the_shape_accepts_the_vendors_codes(string $code): void
    {
        $this->assertTrue(ControlDProvisioning::isCodeShaped($code));
    }

    /** A 31-character code is still refused when the row is not an active, unexpired code. */
    public function test_a_31_character_code_on_an_inactive_row_still_refuses(): void
    {
        foreach ([['status' => -1], ['status' => 0], ['expired' => 1], ['status' => '1']] as $drift) {
            $service = new ControlDProvisioning($this->transport([]));
            try {
                $service->confirmExisting((object) $this->row(['code' => self::CODE31] + $drift), 'fixture001', $this->fields());
                $this->fail('Expected a refusal: '.json_encode($drift));
            } catch (ControlDClientException $e) {
                $this->assertSame('Provisioning read-back is not an active usable code.', $e->getMessage());
            }
        }
        // Control: the same row active binds.
        $this->assertSame(self::CODE31, (new ControlDProvisioning($this->transport([])))->confirmExisting((object) $this->row(['code' => self::CODE31]), 'fixture001', $this->fields())['code']);
    }

    // ── reconcile ─────────────────────────────────────────────────────────────────

    private function codeIntent(Client $client): ControlDOnboardingIntent
    {
        $intent = new ControlDOnboardingIntent;
        $intent->forceFill(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'actor_id' => User::factory()->admin()->create()->id,
            'active_client_id' => $client->id, 'operation' => 'code', 'state' => 'uncertain', 'phase' => 'readback',
            'payload' => ['icon' => 'desktop-windows', 'pin' => null, 'name_prefix' => null, 'fields' => $this->fields()],
            'org_pk' => self::ORG, 'vendor_pk' => 'fixture001', 'reason' => 'outcome requires reconciliation; do not retry'])->saveOrFail();

        return $intent;
    }

    private function reconcileWith(string $code): array
    {
        $client = Client::factory()->create(['controld_org_id' => self::ORG]);
        $intent = $this->codeIntent($client);
        $transport = $this->transport([$this->ok(['provisions' => [$this->row(['PK' => 'fixture002', 'code' => self::CODE32]), $this->row(['code' => $code])]])]);
        $this->app->instance(ControlDOnboardingStaged::class, new ControlDOnboardingStaged($transport, new ControlDProvisioning($transport)));
        $response = $this->actingAs(User::factory()->admin()->create(['is_active' => true]))
            ->post(route('clients.controld.intent.reconcile', [$client, $intent->id]));
        foreach ($this->history as $exchange) {
            $this->assertSame('GET', $exchange['request']->getMethod(), 'reconcile sent a vendor write');
        }

        return [$response, $intent->fresh(), Client::findOrFail($client->id)];
    }

    /** An uncertain code intent whose vendor row carries a 31-character code binds. */
    public function test_reconcile_binds_an_uncertain_intent_whose_vendor_row_carries_a_31_character_code(): void
    {
        [$response, $intent, $client] = $this->reconcileWith(self::CODE31);
        $response->assertSessionHas('success');
        $this->assertSame(['bound', null, 'fixture001'], [$intent->state, $intent->active_client_id, $intent->vendor_pk]);
        $this->assertSame([self::CODE31, null], [$client->controld_provisioning_code, $client->controld_deactivation_pin]);
    }

    /** Control: the same reconcile with a 30-character code is refused and keeps the lock. */
    public function test_reconcile_still_refuses_a_short_code_and_keeps_the_lock(): void
    {
        [$response, $intent, $client] = $this->reconcileWith(substr(self::CODE31, 0, 30));
        $response->assertSessionHasErrors('controld_onboarding');
        $this->assertSame(['uncertain', (int) $client->id], [$intent->state, (int) $intent->active_client_id]);
        $this->assertNull($client->getRawOriginal('controld_provisioning_code'));
    }

    // ── redaction ─────────────────────────────────────────────────────────────────

    public static function codeRuns(): array
    {
        return [
            '31 letters and digits' => ['code '.self::CODE31.' exists'],
            'prefixed 31' => ['code '.self::PREFIXED31.' exists'],
            '31 split by a zero-width space' => ['code '.substr(self::CODE31, 0, 15)."\u{200B}".substr(self::CODE31, 15).' exists'],
            '31 split by a space' => ['code '.substr(self::CODE31, 0, 16).' '.substr(self::CODE31, 16).' exists'],
            '32 letters and digits' => ['code '.self::CODE32.' exists'],
        ];
    }

    #[DataProvider('codeRuns')]
    public function test_a_31_character_code_is_flagged_and_dropped_from_a_vendor_message(string $message): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun($message));
        $transport = $this->transport([new Response(400, [], json_encode(['body' => [], 'success' => false, 'error' => ['code' => 40003, 'message' => $message]]))]);
        try {
            $transport->requestForOrg('POST', 'provision', self::ORG, ['parent_profile' => 'testprofile01']);
            $this->fail('Expected a rejection.');
        } catch (ControlDWriteRejectedException $e) {
            $this->assertNull($e->vendorMessage);
        }
    }

    /**
     * F1: the vendor's code prefix (org-v, digits, a hyphen, any case) followed by 8 or more letters
     * and digits is flagged even when no run reaches 31: an 8-character tail, a 23-character tail,
     * a prefix arm whose first 12 tail characters stand before a space (the arm matches on those
     * 12; the split itself is not what flags it), an upper-case prefix and a version other than 1.
     * All synthetic.
     */
    public static function prefixRuns(): array
    {
        return [
            'prefix and an 8-character tail' => ['code org-v1-syn8abcd exists'],
            'prefix and a 23-character tail' => ['code org-v1-'.substr(self::CODE32, 0, 23).' exists'],
            'prefix arm with a 12-character tail before a space' => ['code '.substr(self::PREFIXED31, 0, 19).' '.substr(self::PREFIXED31, 19).' exists'],
            'upper-case prefix' => ['code ORG-V1-'.substr(self::CODE32, 0, 24).' exists'],
            'mixed-case prefix' => ['code Org-V1-'.substr(self::CODE32, 0, 12).' exists'],
            'version 2 prefix' => ['code org-v2-'.substr(self::CODE32, 0, 24).' exists'],
            'version 10 prefix, short tail' => ['code org-v10-syn8abcd exists'],
        ];
    }

    #[DataProvider('prefixRuns')]
    public function test_a_prefixed_run_is_flagged_and_dropped_from_a_vendor_message(string $message): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun($message), $message);
        $transport = $this->transport([new Response(400, [], json_encode(['body' => [], 'success' => false, 'error' => ['code' => 40003, 'message' => $message]]))]);
        try {
            $transport->requestForOrg('POST', 'provision', self::ORG, ['parent_profile' => 'testprofile01']);
            $this->fail('Expected a rejection.');
        } catch (ControlDWriteRejectedException $e) {
            $this->assertNull($e->vendorMessage);
        }
    }

    /**
     * F1 control: a prefix with a 7-character tail is kept. A 30-character tail split 7/23 by a
     * space is also kept: a known limit, not a guarantee (split-code ruling A). The 7 characters
     * after the prefix are under the arm's 8, and the 23 alone are under 31.
     */
    public function test_a_prefix_with_a_7_character_tail_is_not_flagged(): void
    {
        $this->assertFalse(ControlDClient::carriesCodeRun('code org-v1-syn7abc exists'));
        $this->assertFalse(ControlDClient::carriesCodeRun('code org-v1-syn7abc '.substr(self::CODE32, 0, 23).' exists'));
    }

    /**
     * F3 (Jeeves 08:1xZ 12/8): the prefix arm has no left boundary, so a prefix glued to a letter
     * or a digit (xorg-v1-, 9org-v1-) is flagged, as it was before F2. These were F2's near-miss
     * controls ("not flagged"); F3 flips them, because an escape that ends in a letter or digit
     * must not hide a code. All synthetic.
     */
    public static function gluedPrefixRuns(): array
    {
        return [
            'xorg-v1- and an 8-character tail is flagged' => ['code xorg-v1-syn8abcd exists'],
            'xorg-v1- and a 24-character tail is flagged' => ['code xorg-v1-'.substr(self::CODE32, 0, 24).' exists'],
            '9org-v1- and an 8-character tail is flagged' => ['code 9org-v1-syn8abcd exists'],
        ];
    }

    /**
     * F3: a prefixed 31-character code directly after punctuation, a quote, a JSON \u0027 escape,
     * a URL-encoded x%3D or an ANSI reset (ESC[0m) is flagged. The last three end in a letter or
     * digit; with F2's left boundary they hid the code. F4 (Jeeves 15:5xZ 12/8) adds `-`, `_` and
     * `.` straight before `org-v`: they pin that the arm has no hyphen guard.
     */
    public static function prefixAfterPunctuation(): array
    {
        $rows = [];
        foreach (['=' => '=', ':' => ':', '/' => '/', "'" => "'", '"' => '"', '-' => '-', '_' => '_', '.' => '.', '\u0027' => '\u0027', 'x%3D' => 'x%3D', 'ESC[0m' => "\e[0m"] as $name => $before) {
            $rows["after {$name} is flagged"] = ['code '.$before.self::PREFIXED31.' exists'];
        }

        return $rows;
    }

    #[DataProvider('gluedPrefixRuns')]
    #[DataProvider('prefixAfterPunctuation')]
    public function test_a_prefix_after_any_character_is_flagged_and_dropped_from_a_vendor_message(string $message): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun($message), $message);
        $transport = $this->transport([new Response(400, [], json_encode(['body' => [], 'success' => false, 'error' => ['code' => 40003, 'message' => $message]]))]);
        try {
            $transport->requestForOrg('POST', 'provision', self::ORG, ['parent_profile' => 'testprofile01']);
            $this->fail('Expected a rejection.');
        } catch (ControlDWriteRejectedException $e) {
            $this->assertNull($e->vendorMessage);
        }
    }

    /**
     * F3 rows: the empty version org-v- is not matched by the prefix arm (it needs one or more
     * digits), so org-v- with a tail under 31 is not flagged; with a tail of 31 or more it is
     * flagged by the contiguous 31 rule. A 31-or-more tail after org-v1- is flagged.
     */
    public function test_an_empty_version_is_not_the_prefix_arm_and_a_long_tail_is_flagged(): void
    {
        $this->assertFalse(ControlDClient::carriesCodeRun('code org-v-syn8abcd exists'));
        $this->assertFalse(ControlDClient::carriesCodeRun('code org-v-'.substr(self::CODE32, 0, 24).' exists'));
        $this->assertTrue(ControlDClient::carriesCodeRun('code org-v-'.self::CODE31.' exists'));
        $this->assertTrue(ControlDClient::carriesCodeRun('code org-v1-'.self::CODE32.' exists'));
    }

    /**
     * #8711: text that is not valid UTF-8 is flagged (fail closed), with or without a code in it;
     * valid text with no code (ASCII or accented) is still not flagged. Before the fix the strip returned null,
     * both arms ran on an empty string, and a prefixed code beside a stray byte passed. Synthetic.
     */
    public function test_text_that_is_not_valid_utf8_is_flagged(): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun("code \xC3org-v1-syn8abcdefgh exists"));
        $this->assertTrue(ControlDClient::carriesCodeRun("code \xC3 ".self::CODE31.' exists'));
        $this->assertTrue(ControlDClient::carriesCodeRun("plain words \xFF only"));
        $this->assertFalse(ControlDClient::carriesCodeRun('plain words only'));
        $this->assertFalse(ControlDClient::carriesCodeRun("plain words \u{00E9} only"));
    }

    /**
     * #8711 F1: long valid text that makes the strip hit a PCRE limit is flagged. This is the
     * branch production can reach (callers pass valid UTF-8 only). Synthetic.
     */
    public function test_valid_text_that_exhausts_the_strip_is_flagged(): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun(str_repeat("\u{200B}", 100000).'org-v1-syn8abcdefgh'));
    }

    /**
     * #8711 F1: long valid text that makes the split-code match hit a PCRE limit is flagged
     * rather than read as clean. Synthetic.
     */
    public function test_valid_text_that_exhausts_the_split_code_match_is_flagged(): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun(str_repeat('1 ', 100000).'syn31abcdef01234 56789ABCDEFGHIJ'));
    }

    /** Near-miss control (kept from F2): a v2- run without org- is not flagged. */
    public function test_a_v2_run_without_org_is_not_flagged(): void
    {
        $this->assertFalse(ControlDClient::carriesCodeRun('code v2-syn8abcdefgh exists'));
    }

    /**
     * F4: the prefix arm needs `org-v` and one or more digits. `abc-v1-` (another word before
     * -v1-) and `org-vx-` (a letter for the version) with an 8-or-more tail are not flagged.
     */
    public function test_a_prefix_without_org_or_without_a_version_digit_is_not_flagged(): void
    {
        $this->assertFalse(ControlDClient::carriesCodeRun('code abc-v1-syn8abcdefgh exists'));
        $this->assertFalse(ControlDClient::carriesCodeRun('code org-vx-syn8abcdefgh exists'));
        // Control: the same tails after org-v1- are flagged.
        $this->assertTrue(ControlDClient::carriesCodeRun('code org-v1-syn8abcdefgh exists'));
    }

    /**
     * F4: a zero-width space inside a prefixed code (in the prefix, or in an 8-character tail) is
     * removed before the prefix arm runs, so the code is flagged. Without the removal neither
     * text has `org-v` with 8 letters and digits after it, and no other rule flags it.
     */
    public function test_a_zero_width_character_inside_a_prefixed_code_is_flagged(): void
    {
        $this->assertTrue(ControlDClient::carriesCodeRun("code org-v1-syn8\u{200B}abcd exists"));
        $this->assertTrue(ControlDClient::carriesCodeRun("code or\u{200B}g-v1-syn8abcd exists"));
    }

    /** Controls: ordinary text, a 30-character run and a UUID are kept, so redaction did not become "drop everything". */
    public function test_ordinary_text_a_30_character_run_and_a_uuid_are_not_flagged(): void
    {
        foreach ([
            'This read-only token does not have access to this endpoint',
            'code '.substr(self::CODE31, 0, 30).' exists',
            'device 123e4567-e89b-12d3-a456-426614174000 is unknown',
            'the org-v1- prefix is expected',
        ] as $text) {
            $this->assertFalse(ControlDClient::carriesCodeRun($text), $text);
        }
    }

    // ── the deploy argument screen ────────────────────────────────────────────────

    public function test_the_deploy_argument_screen_refuses_a_31_character_code_shaped_run(): void
    {
        $p = ControlDTacticalDeploy::CODE_PLACEHOLDER;
        $this->assertSame(2, ControlDTacticalDeploy::codeShapedArgument([$p, '-Fallback='.self::CODE31]));
        $this->assertSame(2, ControlDTacticalDeploy::codeShapedArgument([$p, '-Fallback='.self::PREFIXED31]));
        $this->assertSame(1, ControlDTacticalDeploy::codeShapedArgument([$p.self::CODE31]));
        // Controls: the placeholder alone, a 30-character run and a GUID pass.
        $this->assertNull(ControlDTacticalDeploy::codeShapedArgument([$p, '-Quiet', substr(self::CODE31, 0, 30), '{2C2D9ABB-1234-4abc-9def-0123456789AB}']));
    }

    /** The words every refusal and the tool description use name the bound the screen applies. */
    public function test_the_shape_words_name_31(): void
    {
        $this->assertStringStartsWith('(31 or more letters and digits in one run', ControlDTacticalDeploy::CODE_SHAPE_WORDS);
        $this->assertStringNotContainsString('32', ControlDTacticalDeploy::CODE_SHAPE_WORDS);
        $description = \App\Services\Mcp\StaffControlDOnboardingToolExecutor::definitions()[0]['description'];
        $this->assertStringContainsString('still carries 31 or more letters and digits in one run', $description);
        $this->assertStringNotContainsString('32 or more', $description);
    }
}
