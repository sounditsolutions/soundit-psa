<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * tactical_get_device_tasks shows what a task is and how it went, never what it
 * runs or prints. All values here are made up.
 */
class TacticalDeviceTasksWithholdTest extends TestCase
{
    use RefreshDatabase;

    private const WITHHELD_VALUE = 'MarkerValue-7f3a';

    private function task(): array
    {
        return [
            'id' => 21,
            'name' => 'Nightly cleanup',
            'agent' => 4,
            'policy' => null,
            'enabled' => true,
            'task_type' => 'daily',
            'schedule' => 'Daily at 02:00',
            'check_name' => null,
            'alert_severity' => 'warning',
            'actions' => [
                ['type' => 'cmd', 'shell' => 'powershell', 'command' => 'whoami', 'timeout' => 30],
                ['type' => 'script', 'script' => 9, 'name' => 'Deploy App', 'script_args' => ['-Fast', '-Quiet'], 'env_vars' => ['MODE=fast'], 'timeout' => 90],
            ],
            'task_result' => [
                'id' => 77,
                'retcode' => 0,
                'stdout' => 'done',
                'stderr' => '',
                'execution_time' => '1.2000',
                'last_run' => '2026-01-05T02:00:03Z',
                'status' => 'passing',
                'sync_status' => 'synced',
                'run_status' => 'completed',
            ],
        ];
    }

    private function clientWithDevice(): Client
    {
        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create([
            'asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online',
            'client_name' => 'Acme', 'site_name' => 'Main', 'synced_at' => now(),
        ]);

        return $client;
    }

    /** @return array<string, mixed> */
    private function read(array $task, string $tool = 'tactical_get_device_tasks', array $arguments = []): array
    {
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'secret');

        $client = Client::firstWhere('tactical_site_id', 'Acme|Main') ?? $this->clientWithDevice();

        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getAgentTasks')->with('agent-1')->andReturn([$task]);
        $tactical->shouldReceive('getTasks')->andReturn([$task]);
        $tactical->shouldReceive('getTask')->with(21)->andReturn($task);
        $tactical->shouldReceive('getAgentPatches', 'getAgentChecks')->andReturn([]);
        $tactical->shouldReceive('getAgent')->andReturn(['hostname' => 'PC-01', 'status' => 'online']);
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: [$tool], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => $arguments ?: ['client_id' => $client->id, 'hostname' => 'PC-01']],
            ])->assertOk();
        $this->assertNotTrue($response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode((string) $response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function hiddenPlaces(): array
    {
        return [
            'command' => ['actions.0.command', 'net use /user:x '.self::WITHHELD_VALUE],
            'command that is not a text' => ['actions.0.command', [self::WITHHELD_VALUE]],
            'script argument' => ['actions.1.script_args', ['-Password', self::WITHHELD_VALUE]],
            'script arguments that are not a list' => ['actions.1.script_args', self::WITHHELD_VALUE],
            'environment values that are not a list' => ['actions.1.env_vars', self::WITHHELD_VALUE],
            'environment value' => ['actions.1.env_vars', ['API_VALUE='.self::WITHHELD_VALUE]],
            'task output' => ['task_result.stdout', 'signed in with '.self::WITHHELD_VALUE],
            'task error output' => ['task_result.stderr', 'failed for '.self::WITHHELD_VALUE],
            'field this read does not know' => ['new_field', self::WITHHELD_VALUE],
            'action field this read does not know' => ['actions.0.new_field', self::WITHHELD_VALUE],
            'script action field this read does not know' => ['actions.1.new_field', self::WITHHELD_VALUE],
            'result field this read does not know' => ['task_result.new_field', self::WITHHELD_VALUE],
            'action of another type' => ['actions.2', ['type' => self::WITHHELD_VALUE, 'command' => self::WITHHELD_VALUE]],
            'action that is not an object' => ['actions.2', self::WITHHELD_VALUE],
            'action with a type that is not a text' => ['actions.2', ['type' => [self::WITHHELD_VALUE], 'command' => self::WITHHELD_VALUE]],
            'action without a type' => ['actions.2', ['command' => self::WITHHELD_VALUE]],
            'action with this field name' => ['actions.2', ['type' => 'other', self::WITHHELD_VALUE => 'x']],
            'known field holding a list' => ['schedule', [self::WITHHELD_VALUE]],
            'shell holding a list' => ['actions.0.shell', [self::WITHHELD_VALUE]],
            'script name holding a list' => ['actions.1.name', [self::WITHHELD_VALUE]],
            'result field holding a list' => ['task_result.status', [self::WITHHELD_VALUE]],
            'actions that are not a list' => ['actions', self::WITHHELD_VALUE],
            'result that is not an object' => ['task_result', self::WITHHELD_VALUE],
        ];
    }

    #[DataProvider('hiddenPlaces')]
    public function test_a_value_in_this_place_never_reaches_the_caller(string $place, mixed $value): void
    {
        $task = $this->task();
        data_set($task, $place, $value);

        $answer = $this->read($task);

        $this->assertSame('Nightly cleanup', $answer['tasks'][0]['name']);
        $this->assertStringNotContainsStringIgnoringCase(self::WITHHELD_VALUE, json_encode($answer, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('hiddenPlaces')]
    public function test_the_diagnosis_withholds_the_same_values(string $place, mixed $value): void
    {
        $task = $this->task();
        data_set($task, $place, $value);

        $answer = $this->read($task, 'tactical_diagnose_device');

        $this->assertSame('Nightly cleanup', $answer['tasks']['tasks'][0]['name']);
        $this->assertStringNotContainsStringIgnoringCase(self::WITHHELD_VALUE, json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function test_the_name_schedule_and_state_are_shown_as_tactical_sent_them(): void
    {
        $sent = $this->task();
        $shown = $this->read($sent)['tasks'][0];

        foreach (['id', 'name', 'schedule', 'enabled', 'task_type', 'alert_severity'] as $field) {
            $this->assertSame($sent[$field], $shown[$field], $field);
        }
        foreach (['status', 'run_status', 'sync_status', 'retcode', 'last_run'] as $field) {
            $this->assertSame($sent['task_result'][$field], $shown['task_result'][$field], $field);
        }
    }

    public function test_the_whole_row_holds_these_fields_and_no_other(): void
    {
        $this->assertSame([
            'id' => 21,
            'name' => 'Nightly cleanup',
            'agent' => 4,
            'policy' => null,
            'enabled' => true,
            'task_type' => 'daily',
            'schedule' => 'Daily at 02:00',
            'check_name' => null,
            'alert_severity' => 'warning',
            'actions_count' => 2,
            'actions' => [
                ['type' => 'cmd', 'shell' => 'powershell', 'timeout' => 30, 'command' => '[task command withheld]'],
                ['type' => 'script', 'script' => 9, 'name' => 'Deploy App', 'timeout' => 90, 'script_args' => '[task script args withheld]', 'script_args_count' => 2, 'env_vars_count' => 1],
            ],
            'task_result' => [
                'id' => 77,
                'retcode' => 0,
                'execution_time' => '1.2000',
                'last_run' => '2026-01-05T02:00:03Z',
                'status' => 'passing',
                'sync_status' => 'synced',
                'run_status' => 'completed',
                'stdout_withheld' => true,
                'stderr_withheld' => false,
            ],
        ], $this->read($this->task())['tasks'][0]);
    }

    /** The task write tools have to recognise one mark for each value, whichever read it came from. */
    public function test_the_marks_are_the_ones_the_single_task_read_shows(): void
    {
        $here = $this->read($this->task())['tasks'][0]['actions'];
        $there = $this->read($this->task(), 'tactical_get_task', ['task_id' => 21, 'reason' => 'compare the marks'])['task']['actions'];

        $this->assertSame($there[0]['command'], $here[0]['command']);
        $this->assertSame($there[1]['script_args'], $here[1]['script_args']);
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function streams(): array
    {
        return [
            'null, as before a first run' => [null, false],
            'empty' => ['', false],
            'some output' => ['done', true],
            'the digit nought' => ['0', true],
            'a line ending only' => ["\r\n", true],
        ];
    }

    #[DataProvider('streams')]
    public function test_each_output_flag_says_whether_there_was_output(mixed $sent, bool $flag): void
    {
        foreach (['stdout', 'stderr'] as $stream) {
            $task = $this->task();
            $task['task_result'][$stream] = $sent;
            $result = $this->read($task)['tasks'][0]['task_result'];

            $this->assertArrayHasKey($stream.'_withheld', $result);
            $this->assertSame($flag, $result[$stream.'_withheld']);
        }
    }

    public function test_a_result_without_an_output_field_has_no_flag_for_it(): void
    {
        $task = $this->task();
        unset($task['task_result']['stdout']);
        $result = $this->read($task)['tasks'][0]['task_result'];

        $this->assertArrayNotHasKey('stdout_withheld', $result);
        $this->assertFalse($result['stderr_withheld']);
    }

    public function test_the_keys_of_an_actions_object_never_reach_the_caller(): void
    {
        $task = $this->task();
        $task['actions'] = [self::WITHHELD_VALUE => $task['actions'][0]];

        $answer = $this->read($task);

        $this->assertSame('cmd', $answer['tasks'][0]['actions'][0]['type']);
        $this->assertStringNotContainsStringIgnoringCase(self::WITHHELD_VALUE, json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function test_an_action_type_in_capitals_is_recognised(): void
    {
        $task = $this->task();
        $task['actions'][0]['type'] = 'CMD';
        $task['actions'][1]['type'] = 'Script';

        $this->assertSame(['cmd', 'script'], array_column($this->read($task)['tasks'][0]['actions'], 'type'));
    }

    public function test_every_listed_field_is_shown(): void
    {
        $task = $this->task();
        $fields = [
            'id',
            'name',
            'status',
            'agent',
            'policy',
            'custom_field',
            'assigned_check',
            'check_name',
            'enabled',
            'continue_on_error',
            'collector_all_output',
            'alert_severity',
            'email_alert',
            'text_alert',
            'dashboard_alert',
            'task_type',
            'win_task_name',
            'schedule',
            'run_time_date',
            'expire_date',
            'daily_interval',
            'run_time_bit_weekdays',
            'weekly_interval',
            'run_time_minute',
            'monthly_days_of_month',
            'monthly_months_of_year',
            'monthly_weeks_of_month',
            'task_repetition_duration',
            'task_repetition_interval',
            'stop_task_at_duration_end',
            'random_task_delay',
            'remove_if_not_scheduled',
            'run_asap_after_missed',
            'task_instance_policy',
            'created_by',
            'created_time',
            'modified_by',
            'modified_time',
        ];
        $resultFields = [
            'id',
            'agent',
            'task',
            'retcode',
            'execution_time',
            'last_run',
            'status',
            'sync_status',
            'run_status',
            'locked_at',
        ];
        foreach ($fields as $i => $field) {
            $task[$field] = 1000 + $i;
        }
        foreach ($resultFields as $i => $field) {
            $task['task_result'][$field] = 2000 + $i;
        }

        $shown = $this->read($task)['tasks'][0];

        foreach ($fields as $i => $field) {
            $this->assertSame(1000 + $i, $shown[$field] ?? null, $field);
        }
        foreach ($resultFields as $i => $field) {
            $this->assertSame(2000 + $i, $shown['task_result'][$field] ?? null, $field);
        }
    }

    /**
     * Known and harmless: the marks do not say whether there was a value, and a
     * null count can mean a missing field or one that is not a list.
     */
    public function test_a_mark_and_a_null_count_do_not_say_whether_there_was_a_value(): void
    {
        $task = $this->task();
        $task['actions'][0]['command'] = '';
        $task['actions'][1]['script_args'] = 'not a list';
        unset($task['actions'][1]['env_vars']);

        [$command, $script] = $this->read($task)['tasks'][0]['actions'];

        $this->assertSame('[task command withheld]', $command['command']);
        $this->assertSame('[task script args withheld]', $script['script_args']);
        $this->assertNull($script['script_args_count']);
        $this->assertNull($script['env_vars_count']);
    }
}
