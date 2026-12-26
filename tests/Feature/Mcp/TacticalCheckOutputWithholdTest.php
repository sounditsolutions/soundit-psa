<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalActionLog;
use App\Models\TacticalAsset;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalReadOnlyToolset;
use App\Services\Triage\TriageToolDefinitions;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The text of a check or an action is never shown by these four reads. A flag
 * says whether there was any, for a check on its standard output only. All values here are made up.
 */
class TacticalCheckOutputWithholdTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKS = 'tactical_get_device_checks';

    private const ACTIONS = 'tactical_list_recent_actions';

    private const DIAGNOSIS = 'tactical_diagnose_device';

    private const INSIGHT = 'tactical_get_endpoint_insight';

    /** A form the credential patterns do not catch. */
    private const PRINTED = 'Login svc_backup / Example-Pass-1';

    /** @return array<string, mixed> */
    private function read(string $tool, array $checkResult = [], array $action = []): array
    {
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'example');

        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create([
            'asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online',
            'client_name' => 'Acme', 'site_name' => 'Main', 'synced_at' => now(),
        ]);
        TacticalActionLog::create($action + [
            'actor_label' => 'tech-one', 'action_key' => 'run_script', 'agent_id' => 'agent-1', 'asset_id' => $asset->id,
            'target_label' => 'PC-01', 'params' => [], 'result_status' => 'failed', 'retcode' => 3, 'correlation_id' => 'c-1',
        ]);

        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getAgentChecks')->andReturn([[
            'name' => 'Disk check',
            'check_type' => 'script',
            'check_result' => $checkResult + ['status' => 'failing', 'retcode' => 7, 'last_run' => '2026-01-05T02:00:03Z'],
        ]]);
        $tactical->shouldReceive('getPatches', 'getAgentTasks')->andReturn([]);
        $tactical->shouldReceive('getAgent')->andReturn(['hostname' => 'PC-01', 'status' => 'online']);
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => ['client_id' => $client->id, 'hostname' => 'PC-01']],
            ])->assertOk();
        $this->assertNotTrue($response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode((string) $response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> tool, field, path of the row */
    public static function withheldPlaces(): array
    {
        return [
            'device checks: output' => [self::CHECKS, 'stdout', 'checks.0'],
            'diagnosis: failing check output' => [self::DIAGNOSIS, 'stdout', 'insight.failing_checks.0'],
            'endpoint insight: failing check output' => [self::INSIGHT, 'stdout', 'insight.failing_checks.0'],
            'recent actions: message' => [self::ACTIONS, 'message', 'actions.0'],
            'recent actions: output' => [self::ACTIONS, 'output', 'actions.0'],
            'diagnosis: action message' => [self::DIAGNOSIS, 'message', 'recent_actions.actions.0'],
            'diagnosis: action output' => [self::DIAGNOSIS, 'output', 'recent_actions.actions.0'],
        ];
    }

    #[DataProvider('withheldPlaces')]
    public function test_the_text_in_this_place_never_reaches_the_caller(string $tool, string $field, string $row): void
    {
        $values = [$field => self::PRINTED];
        $answer = $field === 'stdout' ? $this->read($tool, $values) : $this->read($tool, action: $values);

        $this->assertStringNotContainsString('Example-Pass-1', json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('svc_backup', json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertTrue(data_get($answer, $row.'.'.$field.'_withheld'));
        $this->assertArrayNotHasKey($field, data_get($answer, $row));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: mixed, 4: bool}> */
    public static function flagValues(): iterable
    {
        foreach (self::withheldPlaces() as $place => $case) {
            yield $place.', null' => [...$case, null, false];
            yield $place.', empty' => [...$case, '', false];
            yield $place.', the text 0' => [...$case, '0', true];
            yield $place.', a line break' => [...$case, "\n", true];
        }
    }

    #[DataProvider('flagValues')]
    public function test_the_flag_says_whether_there_was_any(string $tool, string $field, string $row, mixed $value, bool $expected): void
    {
        $values = [$field => $value];
        $answer = $field === 'stdout' ? $this->read($tool, $values) : $this->read($tool, action: $values);

        $this->assertSame($expected, data_get($answer, $row.'.'.$field.'_withheld'));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: array<string, string>}> */
    public static function textElsewhere(): iterable
    {
        foreach (self::withheldPlaces() as $place => [$tool, $field, $row]) {
            if ($field === 'stdout') {
                yield $place.', standard output empty' => [$tool, $row, ['stdout' => '']];
                yield $place.', standard output missing' => [$tool, $row, []];
            }
        }
    }

    #[DataProvider('textElsewhere')]
    public function test_error_output_and_other_details_are_neither_shown_nor_flagged(string $tool, string $row, array $stdout): void
    {
        $answer = $this->read($tool, $stdout + ['stderr' => self::PRINTED, 'more_info' => self::PRINTED, 'extra_details' => ['note' => self::PRINTED]]);

        $this->assertFalse(data_get($answer, $row.'.stdout_withheld'));
        $this->assertStringNotContainsString('Example-Pass-1', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function test_a_check_that_never_reported_has_no_output(): void
    {
        $this->assertFalse($this->read(self::CHECKS)['checks'][0]['stdout_withheld']);
    }

    public function test_a_number_nought_counts_as_output(): void
    {
        $this->assertTrue($this->read(self::CHECKS, ['stdout' => 0])['checks'][0]['stdout_withheld']);
    }

    public function test_the_kept_fields_of_a_check_are_still_shown(): void
    {
        $check = $this->read(self::CHECKS, ['stdout' => self::PRINTED])['checks'][0];

        $this->assertSame('Disk check', $check['name']);
        $this->assertSame('script', $check['check_type']);
        $this->assertSame('failing', $check['status']);
        $this->assertSame(7, $check['retcode']);
        $this->assertSame('2026-01-05T02:00:03Z', $check['last_run']);
        $this->assertArrayHasKey('platform_mismatch', $check);
        $this->assertArrayHasKey('platform_mismatch_reason', $check);
    }

    public function test_the_kept_fields_of_an_action_are_still_shown(): void
    {
        $action = $this->read(self::ACTIONS, action: ['message' => self::PRINTED])['actions'][0];

        $this->assertSame('run_script', $action['action']);
        $this->assertSame('tech-one', $action['actor']);
        $this->assertSame('failed', $action['result_status']);
        $this->assertSame(3, $action['retcode']);
        $this->assertStringContainsString('PC-01', $action['target_label']);
        $this->assertNotNull($action['created_at']);
        $this->assertArrayHasKey('id', $action);
        $this->assertArrayHasKey('ticket_id', $action);
    }

    public function test_the_kept_fields_of_the_diagnosis_are_still_shown(): void
    {
        $answer = $this->read(self::DIAGNOSIS, ['stdout' => self::PRINTED]);

        $this->assertSame(
            ['name' => 'Disk check', 'status' => 'failing', 'retcode' => 7, 'stdout_withheld' => true],
            $answer['insight']['failing_checks'][0],
        );
        $this->assertSame('failed', $answer['recent_actions']['actions'][0]['result_status']);
        foreach (['insight', 'patches', 'tasks', 'recent_actions'] as $part) {
            $this->assertArrayHasKey($part, $answer);
            $this->assertArrayNotHasKey('error', $answer[$part], $part);
        }
    }

    public function test_the_actions_in_the_endpoint_insight_hold_no_text(): void
    {
        $answer = $this->read(self::INSIGHT, action: ['message' => self::PRINTED, 'output' => self::PRINTED]);

        $this->assertSame('run_script', $answer['insight']['recent_actions'][0]['action']);
        $this->assertStringNotContainsString('Example-Pass-1', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function test_the_descriptions_say_the_flag_covers_standard_output_only(): void
    {
        $text = array_column(TacticalReadOnlyToolset::definitions(), 'description', 'name');

        $this->assertStringContainsString('stdout_withheld (whether the check wrote anything to standard output; the text is withheld)', $text[self::CHECKS]);
        $this->assertStringContainsString(' Error output and other check details are neither shown nor flagged.', $text[self::CHECKS]);
        foreach ([self::INSIGHT, self::DIAGNOSIS] as $tool) {
            $this->assertStringContainsString('insight.failing_checks shows name, status and retcode of each failing check, but only when the live checks read succeeded (insight.checks_state "live"). When it failed, that list is empty, and insight.checks_failing is the count from the last sync ("snapshot"), or null when none is stored ("unavailable"): an empty list then does not mean that no check is failing. The text of a failing check is withheld: stdout_withheld says whether it wrote anything to standard output, and its error output and other details are neither shown nor flagged.', $text[$tool], $tool);
        }
        // The name of the flag is in each description once. What else a description says is not checked here.
        foreach ([self::CHECKS, self::INSIGHT, self::DIAGNOSIS] as $tool) {
            $this->assertSame(1, substr_count($text[$tool], 'stdout_withheld'), $tool);
        }
    }

    public function test_only_the_three_check_tools_speak_of_the_flag(): void
    {
        $text = array_column(TacticalReadOnlyToolset::definitions(), 'description', 'name');
        $this->assertGreaterThan(4, count($text));

        foreach (['stdout_withheld', 'neither shown nor flagged'] as $words) {
            $this->assertEqualsCanonicalizing(
                [self::CHECKS, self::INSIGHT, self::DIAGNOSIS],
                array_keys(array_filter($text, fn (string $one): bool => str_contains($one, $words))),
            );
        }
    }

    public function test_the_triage_loop_keeps_its_own_description(): void
    {
        $text = array_column(TriageToolDefinitions::tacticalTools(), 'description', 'name')[self::CHECKS];

        $this->assertStringContainsString('and output, plus', $text);
        $this->assertStringNotContainsString('stdout_withheld', $text);
    }

    public function test_the_tool_descriptions_say_the_text_is_withheld(): void
    {
        $text = array_column(TacticalReadOnlyToolset::definitions(), 'description', 'name');

        $this->assertStringContainsString('stdout_withheld', $text[self::CHECKS]);
        $this->assertStringNotContainsString('and output, plus', $text[self::CHECKS]);
        $this->assertStringContainsString('stdout_withheld', $text[self::INSIGHT]);
        $this->assertStringContainsString('The text of a row\'s message and output is withheld: message_withheld and output_withheld say whether there was any.', $text[self::ACTIONS]);
        $this->assertStringContainsString('In recent_actions.actions, the text of a row\'s message and output is withheld: message_withheld and output_withheld say whether there was any.', $text[self::DIAGNOSIS]);
    }
}
