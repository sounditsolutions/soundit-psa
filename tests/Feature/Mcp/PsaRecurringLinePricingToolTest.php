<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\McpAuditLog;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\BillingService;
use App\Support\McpConfig;
use App\Support\McpToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * set_recurring_profile_line_pricing (card peem3qD2, PR2): the staff MCP write
 * that sets one recurring line's pricing mode, tiers or flat price.
 *
 * Every money assertion is an exact figure from the design note's fictional
 * "Users Gold" card (A5): tiers 1@144, 2-4@96, 5-9@80, 10+@64.
 *   graduated 4 = 432.00, volume 4 = 384.00
 *   graduated 9 = 832.00, volume 9 = 720.00
 *   graduated 10 = 896.00, volume 10 = 640.00
 *
 * The two bars on the card are pinned here: a call that does not name
 * pricing_mode keeps the stored mode (even while the tiers change), and a tier
 * list with a repeated up_to bound is refused, never normalised.
 */
class PsaRecurringLinePricingToolTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'set_recurring_profile_line_pricing';

    /** @var array<int, array{up_to: int|null, unit_price: float}> */
    private const USERS_GOLD = [
        ['up_to' => 1, 'unit_price' => 144.0],
        ['up_to' => 4, 'unit_price' => 96.0],
        ['up_to' => 9, 'unit_price' => 80.0],
        ['up_to' => null, 'unit_price' => 64.0],
    ];

    /**
     * USERS_GOLD as it arrives over the MCP wire: the staff endpoint encodes
     * without JSON_PRESERVE_ZERO_FRACTION, so 144.0 reads back as 144.
     *
     * @var array<int, array{up_to: int|null, unit_price: int}>
     */
    private const USERS_GOLD_WIRE = [
        ['up_to' => 1, 'unit_price' => 144],
        ['up_to' => 4, 'unit_price' => 96],
        ['up_to' => 9, 'unit_price' => 80],
        ['up_to' => null, 'unit_price' => 64],
    ];

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = User::factory()->create(['name' => 'AI Actor']);
        Setting::setValue('triage_system_user_id', (string) $this->actor->id);
    }

    /** @param  array<int, string>  $tools */
    private function token(array $tools = [self::TOOL, 'get_recurring_profile', 'preview_recurring_invoice'], string $label = 'billing-writer'): string
    {
        return McpConfig::rotateStaffToken(allowedTools: $tools, label: $label);
    }

    /** @param  array<string, mixed>  $arguments */
    private function callTool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function tools(string $token): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => [],
            ])
            ->json('result.tools') ?? [];
    }

    /** @return array<string, mixed> */
    private function decoded(TestResponse $response): array
    {
        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }

    private function contract(Client $client): Contract
    {
        return Contract::create([
            'client_id' => $client->id,
            'name' => 'Managed Services Agreement',
            'type' => 'managed',
            'status' => 'active',
            'billing_source' => 'psa',
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 15,
            'start_date' => now()->subYear()->toDateString(),
        ]);
    }

    /** @param  array<string, mixed>  $line */
    private function line(Client $client, array $line = []): RecurringInvoiceProfileLine
    {
        $profile = RecurringInvoiceProfile::create([
            'contract_id' => $this->contract($client)->id,
            'name' => 'Monthly Managed',
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_day' => 1,
            'payment_terms_days' => 15,
            'next_run_date' => today()->toDateString(),
            'last_run_date' => today()->subMonth()->toDateString(),
        ]);

        return RecurringInvoiceProfileLine::create(array_merge([
            'profile_id' => $profile->id,
            'description' => 'Users Gold',
            'unit_price' => 144.00,
            'pricing_tiers' => self::USERS_GOLD,
            'pricing_mode' => 'graduated',
            'quantity_type' => 'fixed',
            'fixed_quantity' => 4,
            'is_taxable' => true,
            'sort_order' => 0,
        ], $line))->fresh();
    }

    /** @return array<string, mixed> */
    private function args(Client $client, RecurringInvoiceProfileLine $line, array $extra = []): array
    {
        return array_merge([
            'client_id' => $client->id,
            'profile_id' => $line->profile_id,
            'line_id' => $line->id,
            'expected_updated_at' => $line->updated_at->toIso8601String(),
            'reason' => 'contract rate card update',
        ], $extra);
    }

    /** The line's stored columns, read raw so nothing a cast does can hide a write. */
    private function stored(RecurringInvoiceProfileLine $line): array
    {
        return (array) DB::table('recurring_invoice_profile_lines')->where('id', $line->id)->first();
    }

    /** Assert a refusal that wrote nothing: the row is byte-identical and no audit row exists. */
    private function assertRefusedAndUntouched(TestResponse $response, array $storedBefore, RecurringInvoiceProfileLine $line, string $needle): void
    {
        $this->assertTrue((bool) $response->json('result.isError'), 'the call must be refused');
        $this->assertStringContainsString($needle, (string) $response->json('result.content.0.text'));
        $this->assertSame($storedBefore, $this->stored($line), 'a refused call must leave the stored line byte-identical');
        $this->assertSame(0, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count(), 'a refused call writes no audit row');
    }

    // ── grant: explicit only ───────────────────────────────────────────────────────

    public function test_the_tool_sits_in_its_own_sensitive_tier_and_never_on_the_client_tier(): void
    {
        $groups = McpToolRegistry::groups();

        $this->assertSame([self::TOOL], array_column($groups['billing_write']['tools'], 'name'));
        $this->assertTrue($groups['billing_write']['sensitive']);
        foreach ($groups as $key => $group) {
            if ($key !== 'billing_write') {
                $this->assertNotContains(self::TOOL, array_column($group['tools'], 'name'), "{$key} must not also carry the pricing write");
            }
        }
        $this->assertContains(self::TOOL, McpToolRegistry::allToolNames());
    }

    public function test_the_tool_is_not_usable_without_an_explicit_grant(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $arguments = $this->args($client, $line, ['pricing_mode' => 'volume']);

        $legacy = McpConfig::rotateStaffToken();
        $otherGrants = $this->token(['get_recurring_profile', 'preview_recurring_invoice']);

        foreach (['legacy full-surface token' => $legacy, 'token granted only the reads' => $otherGrants] as $label => $token) {
            $this->assertNotContains(self::TOOL, collect($this->tools($token))->pluck('name')->all(), "{$label} must not be shown the tool");

            $response = $this->callTool($token, self::TOOL, $arguments);
            $this->assertTrue((bool) $response->json('result.isError'), "{$label} must be refused");
            $this->assertStringContainsString('Tool not allowed for this token', (string) $response->json('result.content.0.text'));
        }
        $this->assertSame($storedBefore, $this->stored($line));
        $this->assertSame(0, TechnicianActionLog::query()->count());

        // Positive control: the same call with the grant by name writes.
        $granted = $this->token([self::TOOL]);
        $listed = collect($this->tools($granted))->keyBy('name');
        $this->assertTrue($listed->has(self::TOOL));
        $this->assertSame(
            ['client_id', 'profile_id', 'line_id', 'expected_updated_at', 'reason'],
            $listed[self::TOOL]['inputSchema']['required'],
        );
        $this->assertSame('volume', $this->decoded($this->callTool($granted, self::TOOL, $arguments))['after']['pricing_mode'] ?? null);
    }

    // ── client fence ───────────────────────────────────────────────────────────────

    /**
     * A line on another client's profile answers byte-for-byte as a line that
     * does not exist, so the tool cannot be used to probe other clients' ids.
     */
    public function test_another_clients_line_is_not_found_byte_identical_to_a_missing_line(): void
    {
        $mine = Client::factory()->create();
        $theirs = Client::factory()->create();
        $theirLine = $this->line($theirs);
        $storedBefore = $this->stored($theirLine);
        $token = $this->token();

        $crossClient = $this->callTool($token, self::TOOL, $this->args($mine, $theirLine, ['pricing_mode' => 'volume']));
        $missing = $this->callTool($token, self::TOOL, array_merge($this->args($mine, $theirLine, ['pricing_mode' => 'volume']), ['line_id' => $theirLine->id + 1000]));

        $this->assertSame('{"error":"Recurring profile line not found"}', $crossClient->json('result.content.0.text'));
        $this->assertSame($missing->json('result'), $crossClient->json('result'));
        $this->assertRefusedAndUntouched($crossClient, $storedBefore, $theirLine, 'Recurring profile line not found');

        // Positive control: the owning client's same call writes.
        $owned = $this->decoded($this->callTool($token, self::TOOL, $this->args($theirs, $theirLine, ['pricing_mode' => 'volume'])));
        $this->assertSame('volume', $owned['after']['pricing_mode'] ?? null);
    }

    public function test_a_line_from_another_profile_of_the_same_client_is_not_found(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $otherProfileLine = $this->line($client);
        $this->assertNotSame($line->profile_id, $otherProfileLine->profile_id);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'profile_id' => $otherProfileLine->profile_id,
            'pricing_mode' => 'volume',
        ]));

        $this->assertSame('{"error":"Recurring profile line not found"}', $response->json('result.content.0.text'));
        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'Recurring profile line not found');
    }

    public function test_a_missing_or_malformed_client_id_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $absent = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($absent['client_id']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $absent), $storedBefore, $line, 'client_id is required');
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, array_merge($absent, ['client_id' => 'abc'])),
            $storedBefore, $line, 'client_id is required',
        );
    }

    // ── concurrency, kill switch, keys, reason ────────────────────────────────────────

    public function test_a_stale_expected_updated_at_is_refused_and_writes_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $staleStamp = $line->updated_at->copy()->subMinute()->toIso8601String();
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $staleStamp,
            'pricing_mode' => 'volume',
        ]));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'changed since you read it');

        // The stamp is also REQUIRED: omitting it is refused, not treated as "no check".
        $withoutStamp = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($withoutStamp['expected_updated_at']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $withoutStamp), $storedBefore, $line, 'expected_updated_at is required');
    }

    /**
     * The stamp a write returns is the one the next write must send; the
     * pre-write stamp is stale from then on, even within the same second.
     */
    public function test_after_a_write_the_old_stamp_is_stale_and_the_returned_one_works(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();
        $oldStamp = $line->updated_at->toIso8601String();

        $first = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertTrue($first['success'] ?? false);
        $this->assertNotSame($oldStamp, $first['updated_at']);

        $storedAfterFirst = $this->stored($line);
        $replay = $this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $oldStamp,
            'pricing_mode' => 'graduated',
        ]));
        $this->assertTrue((bool) $replay->json('result.isError'));
        $this->assertStringContainsString('changed since you read it', (string) $replay->json('result.content.0.text'));
        $this->assertSame($storedAfterFirst, $this->stored($line));

        $second = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, [
            'expected_updated_at' => $first['updated_at'],
            'pricing_mode' => 'graduated',
        ])));
        $this->assertSame('graduated', $second['after']['pricing_mode'] ?? null);
        $this->assertSame(2, TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->count());
    }

    public function test_the_kill_switch_refuses_the_write(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();
        Setting::setValue('technician_kill_switch', '1');

        $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'kill-switch engaged');

        // Positive control: the same call goes through once the switch is off.
        Setting::setValue('technician_kill_switch', '0');
        $this->assertSame('volume', $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])))['after']['pricing_mode'] ?? null);
    }

    public function test_unknown_keys_are_refused_not_ignored(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        foreach ([
            'unknown top-level key' => [['pricing_mode' => 'volume', 'license_type_ids' => [1]], 'license_type_ids'],
            'staged is not a lane here' => [['pricing_mode' => 'volume', 'staged' => true], 'staged'],
            'unknown key inside a tier' => [['pricing_tiers' => [['up_to' => null, 'unit_price' => 96, 'label' => 'x']]], 'label'],
        ] as $label => [$extra, $needle]) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, $extra));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, $needle);
        }
    }

    public function test_a_missing_or_blank_reason_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $without = $this->args($client, $line, ['pricing_mode' => 'volume']);
        unset($without['reason']);
        $this->assertRefusedAndUntouched($this->callTool($token, self::TOOL, $without), $storedBefore, $line, 'reason is required');
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume', 'reason' => '   '])),
            $storedBefore, $line, 'reason is required',
        );
    }

    // ── tier lists: refused, never normalised (bar: Jeeves r2 diff:9) ───────────────────────

    /**
     * BAR. A repeated up_to bound is refused. normalize() would keep both
     * tiers and the second could never bill (4@96 then 4@80: the 80 never
     * applies), so the tool refuses rather than store a price nobody can pay.
     */
    public function test_a_tier_list_with_a_repeated_bound_is_refused_not_normalised(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_mode' => 'volume']);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        foreach (['volume', null] as $mode) {
            $extra = ['pricing_tiers' => [
                ['up_to' => 1, 'unit_price' => 144],
                ['up_to' => 4, 'unit_price' => 96],
                ['up_to' => 4, 'unit_price' => 80],
                ['up_to' => null, 'unit_price' => 64],
            ]];
            if ($mode !== null) {
                $extra['pricing_mode'] = $mode;
            }
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, $extra));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'repeats the bound up_to 4');
        }
    }

    /**
     * The web form still stores a repeated bound (ticket #8840). A mode-only
     * call on such a line would reprice a list nobody can bill as written, so
     * it is refused until the caller sends the whole list.
     * Stored 4@96 then 4@80: the second tier can never bill. After the
     * caller sends a clean list, volume 5 units bill 5 x 80 = 400.00.
     */
    public function test_a_mode_change_on_a_stored_list_with_a_repeated_bound_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['fixed_quantity' => 5, 'unit_price' => 96.00, 'pricing_tiers' => [
            ['up_to' => 4, 'unit_price' => 96.0],
            ['up_to' => 4, 'unit_price' => 80.0],
            ['up_to' => null, 'unit_price' => 80.0],
        ]]);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])),
            $storedBefore, $line, 'repeats the bound up_to 4',
        );

        // Sending a clean list with the mode is accepted.
        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, [
            'pricing_mode' => 'volume',
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 80]],
        ])));
        $this->assertSame('volume', $result['after']['pricing_mode']);
        $this->assertSame('400.00', $result['preview_line_total_after']);
    }

    public function test_more_than_one_unbounded_tier_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);

        $response = $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => [
            ['up_to' => 4, 'unit_price' => 96],
            ['up_to' => null, 'unit_price' => 80],
            ['up_to' => null, 'unit_price' => 64],
        ]]));

        $this->assertRefusedAndUntouched($response, $storedBefore, $line, 'more than one unbounded tier');
    }

    /**
     * Each shape normalize() would silently rewrite into different money is
     * refused with the reason.
     */
    public function test_lists_that_normalise_to_something_else_are_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $cases = [
            'out of order' => [[['up_to' => 9, 'unit_price' => 80], ['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'ascending up_to order'],
            'last tier bounded' => [[['up_to' => 4, 'unit_price' => 96], ['up_to' => 9, 'unit_price' => 80]], 'last tier must be unbounded'],
            'bounded after unbounded' => [[['up_to' => null, 'unit_price' => 64], ['up_to' => 4, 'unit_price' => 96]], 'bounded tier after the unbounded one'],
            'up_to zero' => [[['up_to' => 0, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'up_to fractional' => [[['up_to' => 4.5, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'up_to string' => [[['up_to' => '4', 'unit_price' => 96], ['up_to' => null, 'unit_price' => 64]], 'up_to must be a whole number >= 1'],
            'negative price' => [[['up_to' => null, 'unit_price' => -1]], 'unit_price must be a number >= 0'],
            'three decimals' => [[['up_to' => null, 'unit_price' => 96.005]], 'at most two decimals'],
            'missing price' => [[['up_to' => null]], 'needs both up_to'],
            'missing up_to' => [[['unit_price' => 96]], 'needs both up_to'],
            'not a list' => [['a' => ['up_to' => null, 'unit_price' => 96]], 'must be a list'],
        ];
        foreach ($cases as $label => [$tiers, $needle]) {
            $response = $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => $tiers]));
            $this->assertRefusedAndUntouched($response, $storedBefore, $line, $needle);
        }
    }

    public function test_volume_with_no_tiers_is_refused(): void
    {
        $client = Client::factory()->create();
        $flat = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);
        $storedBefore = $this->stored($flat);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $flat, ['pricing_mode' => 'volume'])),
            $storedBefore, $flat, 'Volume pricing needs at least one tier',
        );

        // Volume with tiers [] in the same call is the same refusal.
        $tiered = $this->line($client);
        $tieredBefore = $this->stored($tiered);
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $tiered, ['pricing_mode' => 'volume', 'pricing_tiers' => [], 'unit_price' => 96])),
            $tieredBefore, $tiered, 'Volume pricing needs at least one tier',
        );
    }

    public function test_unit_price_beside_tiers_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        // Sent with new tiers, and sent alone on a line that already has tiers.
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD, 'unit_price' => 96])),
            $storedBefore, $line, 'unit_price is refused on a tiered line',
        );
        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['unit_price' => 96])),
            $storedBefore, $line, 'unit_price is refused on a tiered line',
        );
    }

    public function test_empty_tiers_need_a_unit_price_and_then_make_the_line_flat_graduated(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => []])),
            $storedBefore, $line, 'needs unit_price in the same call',
        );

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96])));

        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame('432.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
        $stored = $this->stored($line);
        $this->assertNull($stored['pricing_tiers']);
        $this->assertSame('96.00', number_format((float) $stored['unit_price'], 2, '.', ''));
        $this->assertSame('graduated', $stored['pricing_mode']);
    }

    /** A volume line made flat must say graduated in the same call: an untiered line stores graduated. 5 users: volume 400.00, flat 5 x 96 = 480.00. */
    public function test_a_volume_line_made_flat_without_naming_the_mode_is_refused(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_mode' => 'volume', 'fixed_quantity' => 5]);
        $storedBefore = $this->stored($line);
        $token = $this->token();

        $this->assertRefusedAndUntouched(
            $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96])),
            $storedBefore, $line, 'needs pricing_mode graduated in the same call',
        );

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_tiers' => [], 'unit_price' => 96, 'pricing_mode' => 'graduated'])));
        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame('400.00', $result['preview_line_total_before']);
        $this->assertSame('480.00', $result['preview_line_total_after']);
    }

    // ── absent pricing_mode keeps the stored mode (bar: Forge 00:35Z, kept) ─────────────────

    /**
     * BAR. The web form's update() always sends pricing_mode; a tool caller
     * will not. A call that changes only the tiers must leave a volume line
     * volume. 10 users on Users Gold: volume 640.00, graduated would be 896.00.
     */
    public function test_absent_pricing_mode_keeps_a_volume_line_volume_while_the_tiers_change(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, [
            'pricing_mode' => 'volume',
            'fixed_quantity' => 10,
            'unit_price' => 96.00,
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]],
        ]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD])));

        $this->assertSame('volume', $result['before']['pricing_mode']);
        $this->assertSame('volume', $result['after']['pricing_mode']);
        $this->assertSame('volume', $this->stored($line)['pricing_mode']);
        $this->assertSame(['pricing_tiers', 'unit_price'], $result['changed']);
        $this->assertSame('800.00', $result['preview_line_total_before']);
        $this->assertSame('640.00', $result['preview_line_total_after']);
    }

    /** The same bar from the other side: a graduated line stays graduated. Users Gold at 4: 432.00 (volume would be 384.00). */
    public function test_absent_pricing_mode_keeps_a_graduated_line_graduated_while_the_tiers_change(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, [
            'pricing_mode' => 'graduated',
            'unit_price' => 96.00,
            'pricing_tiers' => [['up_to' => 4, 'unit_price' => 96.0], ['up_to' => null, 'unit_price' => 80.0]],
        ]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_tiers' => self::USERS_GOLD])));

        $this->assertSame('graduated', $result['after']['pricing_mode']);
        $this->assertSame('graduated', $this->stored($line)['pricing_mode']);
        $this->assertSame('384.00', $result['preview_line_total_before']);
        $this->assertSame('432.00', $result['preview_line_total_after']);
    }

    // ── the write: shape, money, audit, read-back ─────────────────────────────────────

    /**
     * graduated -> volume on Users Gold at the note's quantities. The totals
     * are this line's alone, though the profile has a second line.
     */
    public function test_before_and_after_shape_with_exact_preview_totals(): void
    {
        $client = Client::factory()->create();
        $token = $this->token();

        foreach ([4 => ['432.00', '384.00'], 9 => ['832.00', '720.00'], 10 => ['896.00', '640.00']] as $quantity => [$graduated, $volume]) {
            $line = $this->line($client, ['fixed_quantity' => $quantity]);
            RecurringInvoiceProfileLine::create([
                'profile_id' => $line->profile_id,
                'description' => 'Managed Workstation',
                'unit_price' => 80.00,
                'quantity_type' => 'fixed',
                'fixed_quantity' => 3,
                'sort_order' => 1,
            ]);

            $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));

            $this->assertSame(
                ['success', 'line_id', 'profile_id', 'client_id', 'before', 'after', 'changed', 'preview_line_total_before', 'preview_line_total_after', 'updated_at', 'message'],
                array_keys($result),
            );
            $this->assertSame($line->id, $result['line_id']);
            $this->assertSame($line->profile_id, $result['profile_id']);
            $this->assertSame($client->id, $result['client_id']);
            $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['before']);
            $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
            $this->assertSame(['pricing_mode'], $result['changed']);
            $this->assertSame($graduated, $result['preview_line_total_before'], "graduated total at {$quantity}");
            $this->assertSame($volume, $result['preview_line_total_after'], "volume total at {$quantity}");
        }
    }

    public function test_a_flat_line_unit_price_change_is_priced_before_and_after(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['unit_price' => 96])));

        $this->assertSame(['pricing_mode' => 'graduated', 'pricing_tiers' => [], 'unit_price' => '96.00'], $result['after']);
        $this->assertSame(['unit_price'], $result['changed']);
        $this->assertSame('320.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
    }

    /** A tiered line's unit price is its first tier's price, as the web form stores it. */
    public function test_new_tiers_set_the_unit_price_to_the_first_tier_price(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client, ['pricing_tiers' => null, 'unit_price' => 80.00]);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, [
            'pricing_tiers' => self::USERS_GOLD,
            'pricing_mode' => 'volume',
        ])));

        $this->assertSame(['pricing_mode' => 'volume', 'pricing_tiers' => self::USERS_GOLD_WIRE, 'unit_price' => '144.00'], $result['after']);
        $this->assertSame(['pricing_mode', 'pricing_tiers', 'unit_price'], $result['changed']);
        $this->assertSame('320.00', $result['preview_line_total_before']);
        $this->assertSame('384.00', $result['preview_line_total_after']);
    }

    public function test_an_audit_row_is_written_with_client_id_the_diff_and_the_reason(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);

        $this->callTool($this->token(label: 'billing-writer'), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $rows = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame($client->id, $row->client_id);
        $this->assertNull($row->ticket_id);
        $this->assertSame($this->actor->id, $row->actor_id);
        $this->assertSame('executed', $row->result_status);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row->content_hash);
        $this->assertSame(
            '[recurring_profile_line#'.$line->id.'] profile '.$line->profile_id.'. Reason: contract rate card update. Changes: pricing_mode: "graduated" -> "volume"',
            $row->summary,
        );

        // A tier change carries the rate cards (staff-only, ruled acceptable).
        $fresh = $line->fresh();
        $this->callTool($this->token(), self::TOOL, $this->args($client, $fresh, ['pricing_tiers' => [['up_to' => 4, 'unit_price' => 96], ['up_to' => null, 'unit_price' => 80]]]));
        $tierRow = TechnicianActionLog::query()->where('action_type', 'set_recurring_line_pricing')->latest('id')->first();
        $this->assertSame($client->id, $tierRow->client_id);
        $this->assertStringContainsString('pricing_tiers: [{"up_to":1,"unit_price":144},{"up_to":4,"unit_price":96},{"up_to":9,"unit_price":80},{"up_to":null,"unit_price":64}] -> [{"up_to":4,"unit_price":96},{"up_to":null,"unit_price":80}]', $tierRow->summary);
        $this->assertStringContainsString('unit_price: "144.00" -> "96.00"', $tierRow->summary);
        $this->assertNotSame($row->content_hash, $tierRow->content_hash);

        // The MCP request audit keeps ids, not the reason text or the rates.
        $mcp = McpAuditLog::query()->where('tool_name', self::TOOL)->latest('id')->first();
        $this->assertSame($client->id, $mcp->arguments['client_id']);
        $this->assertSame(2, $mcp->arguments['pricing_tiers_count']);
        $this->assertSame(mb_strlen('contract rate card update'), $mcp->arguments['reason_length']);
        $this->assertArrayNotHasKey('reason', $mcp->arguments);
        $this->assertArrayNotHasKey('pricing_tiers', $mcp->arguments);
    }

    public function test_a_call_that_changes_nothing_writes_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $storedBefore = $this->stored($line);

        $result = $this->decoded($this->callTool($this->token(), self::TOOL, $this->args($client, $line, [
            'pricing_mode' => 'graduated',
            'pricing_tiers' => self::USERS_GOLD,
        ])));

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['changed']);
        $this->assertSame($result['before'], $result['after']);
        $this->assertSame('432.00', $result['preview_line_total_before']);
        $this->assertSame('432.00', $result['preview_line_total_after']);
        $this->assertSame($storedBefore, $this->stored($line));
        $this->assertSame(0, TechnicianActionLog::query()->count());
    }

    /**
     * The read-back contract: what the tool reports is what get_recurring_profile
     * reads and what preview_recurring_invoice bills, in the same test.
     */
    public function test_read_back_through_get_recurring_profile_and_preview_recurring_invoice(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $token = $this->token();

        $result = $this->decoded($this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume'])));
        $this->assertSame('384.00', $result['preview_line_total_after']);

        $profile = $this->decoded($this->callTool($token, 'get_recurring_profile', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $read = collect($profile['lines'])->firstWhere('id', $line->id);
        $this->assertSame('volume', $read['pricing_mode']);
        $this->assertSame(self::USERS_GOLD_WIRE, $read['pricing_tiers']);
        $this->assertSame($result['updated_at'], $read['updated_at']);

        $preview = $this->decoded($this->callTool($token, 'preview_recurring_invoice', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $this->assertCount(1, $preview['lines'], 'a volume line previews as ONE row');
        $this->assertSame('Users Gold', $preview['lines'][0]['description']);
        $this->assertSame(4, $preview['lines'][0]['quantity']);
        $this->assertEquals(96.0, $preview['lines'][0]['unit_price']);
        $this->assertEquals(384.0, $preview['lines'][0]['amount']);
        $this->assertSame('[volume: 4 tiers, $96.00/unit]', $preview['lines'][0]['quantity_source']);
        $this->assertEquals(384.0, $preview['subtotal']);

        // And back to graduated with the returned stamp: two band rows, 432.00.
        $this->callTool($token, self::TOOL, $this->args($client, $line, ['pricing_mode' => 'graduated', 'expected_updated_at' => $result['updated_at']]));
        $preview = $this->decoded($this->callTool($token, 'preview_recurring_invoice', ['client_id' => $client->id, 'profile_id' => $line->profile_id]));
        $this->assertCount(2, $preview['lines']);
        $this->assertEquals(432.0, $preview['subtotal']);
    }

    /**
     * The two preview totals come from BillingService::previewInvoice(). It must
     * persist nothing: no invoice, no invoice line, no moved run date, and only
     * the one line the tool wrote changes.
     */
    public function test_the_preview_the_totals_come_from_persists_nothing(): void
    {
        $client = Client::factory()->create();
        $line = $this->line($client);
        $profile = RecurringInvoiceProfile::query()->findOrFail($line->profile_id);
        $profileRowBefore = (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first();

        $preview = app(BillingService::class)->previewInvoice($profile);
        $this->assertEquals(432.0, $preview['subtotal']);
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
        $this->assertSame($profileRowBefore, (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first());

        $this->callTool($this->token(), self::TOOL, $this->args($client, $line, ['pricing_mode' => 'volume']));

        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceLine::query()->count());
        $this->assertSame($profileRowBefore, (array) DB::table('recurring_invoice_profiles')->where('id', $profile->id)->first());
        $this->assertSame(1, RecurringInvoiceProfileLine::query()->count());
    }
}
