<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\Mcp\StaffTacticalAdminToolExecutor;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The read tools show a mark where a value is hidden. A write tool that is given
 * such a mark must refuse before it writes to Tactical, or the mark replaces the
 * real value there.
 */
class TacticalHiddenValueWriteBackTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '[REDACTED:credential]';

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'secret');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create(['name' => 'AI Actor'])->id);
    }

    private function callTool(string $name, array $arguments): TestResponse
    {
        $token = McpConfig::rotateStaffToken(allowedTools: [$name], label: 'opsbot');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments + ['reason' => 'Synthetic test call.']],
            ]);
    }

    private function text(TestResponse $response): string
    {
        return (string) $response->json('result.content.0.text');
    }

    /** @return array<string, mixed> */
    private function script(): array
    {
        return [
            'id' => 102,
            'name' => 'Deploy App',
            'description' => 'Uses password=synthetic-one',
            'script_type' => 'userdefined',
            'shell' => 'powershell',
            'args' => ['-Mode', 'install', '--token=synthetic-two'],
            'env_vars' => ['TOKEN=synthetic-three', 'MODE=fast'],
            'supported_platforms' => ['windows'],
            'script_body' => 'Write-Host ok',
        ];
    }

    /** A script update may look the script up. No other method of the Tactical client may be called, a read included. */
    private function forbidTacticalCallsFor(string $tool): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        if ($tool === 'tactical_update_script') {
            $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        }
        $this->app->instance(TacticalClient::class, $tactical);
    }

    private function assertTheRefusalIsLogged(string $tool): void
    {
        $logs = TechnicianActionLog::query()->where('action_type', $tool)->get();
        $this->assertCount(1, $logs, 'The refusal is not in the action log once.');
        $this->assertSame('rejected', $logs[0]->result_status);
        $this->assertStringContainsString('A mark that stands for a hidden value', $logs[0]->summary);
    }

    private function assertRefusedWithoutAWrite(string $tool, array $arguments, string $field, bool $update): void
    {
        $this->forbidTacticalCallsFor($tool);

        $response = $this->callTool($tool, $arguments);

        $this->assertTrue((bool) $response->json('result.isError'), $this->text($response));
        $this->assertStringContainsString("or text that looks like part of one, is in: {$field}. The read tools show such a mark instead of a real value.", $this->text($response));
        $this->assertStringContainsString($update ? 'Refused, and nothing was changed.' : 'Refused, and nothing was created.', $this->text($response));
        if ($update) {
            $this->assertStringContainsString("Writing it can overwrite the real value in Tactical. Leave out {$field} and Tactical keeps what it has", $this->text($response));
        } else {
            $this->assertStringNotContainsString('keeps what it has', $this->text($response));
            $this->assertStringNotContainsString('overwrite', $this->text($response));
        }
        $this->assertStringContainsString('has to be entered in Tactical itself', $this->text($response));

        $this->assertTheRefusalIsLogged($tool);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: bool}> */
    public static function markedWrites(): array
    {
        $create = ['name' => 'New', 'shell' => 'powershell', 'script_body' => 'Write-Host ok'];
        $update = ['script_name' => 'Deploy App'];
        $task = ['name' => 'Cleanup', 'task_type' => 'manual'];
        $cmd = fn (string $command): array => [['type' => 'cmd', 'shell' => 'powershell', 'command' => $command, 'timeout' => 30]];
        $script = fn (mixed $args): array => [['type' => 'script', 'script_name' => 'Deploy App', 'script_args' => $args, 'timeout' => 30]];
        $check = ['policy_id' => 7, 'confirm_policy_name' => 'Workstations', 'script_name' => 'Deploy App'];

        return [
            'update script, whole environment entry' => ['tactical_update_script', $update + ['env_vars' => ['MODE=fast', self::MARK]], 'env_vars', true],
            'update script, part of an environment entry' => ['tactical_update_script', $update + ['env_vars' => ['TOKEN='.self::MARK]], 'env_vars', true],
            'update script, whole argument' => ['tactical_update_script', $update + ['args' => ['-Password', self::MARK]], 'args', true],
            'update script, part of an argument' => ['tactical_update_script', $update + ['args' => ['--token='.self::MARK]], 'args', true],
            'update script, description' => ['tactical_update_script', $update + ['description' => 'Uses '.self::MARK.' to sign in'], 'description', true],
            'update script, start of a mark in another case' => ['tactical_update_script', $update + ['description' => 'Uses [reda to sign in'], 'description', true],
            'update script, short start of a mark in another case' => ['tactical_update_script', $update + ['description' => 'Uses [red'], 'description', true],
            'update script, argument with the mark in another case' => ['tactical_update_script', $update + ['args' => ['--token=[redacted:credential]']], 'args', true],
            'update script, argument with another label' => ['tactical_update_script', $update + ['args' => ['[REDACTED:bearer-token]']], 'args', true],
            'create script, a setting beside the mark' => ['tactical_create_script', $create + ['favorite' => true, 'env_vars' => [self::MARK]], 'env_vars', false],
            'update script, body' => ['tactical_update_script', $update + ['script_body' => '$t = "'.self::MARK.'"'], 'script_body', true],
            'update script, body shown as withheld' => ['tactical_update_script', $update + ['script_body' => '[script body withheld]'], 'script_body', true],
            'update script, field order does not matter' => ['tactical_update_script', $update + ['category' => 'Ops', 'args' => [self::MARK], 'default_timeout' => 30], 'args', true],
            'update script, name' => ['tactical_update_script', $update + ['name' => self::MARK], 'name', true],
            'update script, category' => ['tactical_update_script', $update + ['category' => self::MARK], 'category', true],
            'update script, syntax' => ['tactical_update_script', $update + ['syntax' => self::MARK], 'syntax', true],
            'update script, file name' => ['tactical_update_script', $update + ['filename' => self::MARK], 'filename', true],
            'update script, platforms' => ['tactical_update_script', $update + ['supported_platforms' => [self::MARK]], 'supported_platforms', true],
            'create check, name' => ['tactical_create_check', $check + ['name' => self::MARK], 'name', false],
            'update task, name' => ['tactical_update_task', ['task_id' => 21, 'name' => self::MARK], 'name', true],
            'update task, run time' => ['tactical_update_task', ['task_id' => 21, 'run_time_date' => self::MARK], 'run_time_date', true],
            'update task, end time' => ['tactical_update_task', ['task_id' => 21, 'expire_date' => self::MARK], 'expire_date', true],
            'create automation policy, name' => ['tactical_create_automation_policy', ['name' => self::MARK], 'name', false],
            'update automation policy, name' => ['tactical_update_automation_policy', ['policy_id' => 7, 'name' => self::MARK], 'name', true],
            'create script, environment' => ['tactical_create_script', $create + ['env_vars' => ['TOKEN='.self::MARK]], 'env_vars', false],
            'create script, arguments' => ['tactical_create_script', $create + ['args' => ['--token='.self::MARK]], 'args', false],
            'create script, description' => ['tactical_create_script', $create + ['description' => self::MARK], 'description', false],
            'create script, name' => ['tactical_create_script', ['name' => self::MARK] + $create, 'name', false],
            'create script, category' => ['tactical_create_script', $create + ['category' => self::MARK], 'category', false],
            'create script, syntax' => ['tactical_create_script', $create + ['syntax' => self::MARK], 'syntax', false],
            'create script, file name' => ['tactical_create_script', $create + ['filename' => self::MARK], 'filename', false],
            'create script, body shown as withheld' => ['tactical_create_script', ['script_body' => '[script body withheld]'] + $create, 'script_body', false],
            'create script, platforms' => ['tactical_create_script', $create + ['supported_platforms' => [self::MARK]], 'supported_platforms', false],
            'create script, description cut inside its mark' => ['tactical_create_script', $create + ['description' => 'Uses [REDAC'], 'description', false],
            'create script, description cut early in its mark' => ['tactical_create_script', $create + ['description' => 'Uses [RE'], 'description', false],
            'update script, start of a mark after the first 1000 characters' => ['tactical_update_script', $update + ['description' => str_repeat('x', 1200).' [REDAC, more'], 'description', true],
            'create policy task, name' => ['tactical_create_policy_task', ['name' => self::MARK, 'policy_id' => 7] + $task, 'name', false],
            'create policy task, run time' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'run_time_date' => self::MARK], 'run_time_date', false],
            'create policy task, end time' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'expire_date' => self::MARK], 'expire_date', false],
            'create policy check, arguments' => ['tactical_create_check', $check + ['script_args' => ['--token='.self::MARK]], 'script_args', false],
            'create policy check, environment' => ['tactical_create_check', $check + ['env_vars' => [self::MARK]], 'env_vars', false],
            'create policy task, script arguments' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'actions' => $script(['--token='.self::MARK])], 'actions', false],
            'create policy task, command' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'actions' => $cmd('[task command withheld]')], 'actions', false],
            'update task, script arguments' => ['tactical_update_task', ['task_id' => 21, 'actions' => $script([self::MARK])], 'actions', true],
            'update task, script arguments shown as withheld' => ['tactical_update_task', ['task_id' => 21, 'actions' => $script(['[task script args withheld]'])], 'actions', true],
            'update task, script arguments as the read shows them' => ['tactical_update_task', ['task_id' => 21, 'actions' => $script('[task script args withheld]')], 'actions', true],
            'update task, command shown as withheld' => ['tactical_update_task', ['task_id' => 21, 'actions' => $cmd('[task command withheld]')], 'actions', true],
            'update task, second action' => ['tactical_update_task', ['task_id' => 21, 'actions' => [...$cmd('whoami'), ...$cmd('run '.self::MARK)]], 'actions', true],
            'create automation policy, description' => ['tactical_create_automation_policy', ['name' => 'New', 'desc' => '[policy description withheld]'], 'desc', false],
            'update automation policy, description' => ['tactical_update_automation_policy', ['policy_id' => 7, 'desc' => '[policy description withheld]'], 'desc', true],
        ];
    }

    #[DataProvider('markedWrites')]
    public function test_a_write_holding_a_hidden_value_mark_is_refused_before_any_write(string $tool, array $arguments, string $field, bool $update): void
    {
        $this->assertRefusedWithoutAWrite($tool, $arguments, $field, $update);
    }

    public function test_a_check_or_a_task_for_one_device_is_refused_the_same_way(): void
    {
        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online', 'synced_at' => now()]);

        $this->assertRefusedWithoutAWrite('tactical_create_check', [
            'client_id' => $client->id,
            'hostname' => 'PC-01',
            'confirm_hostname' => 'PC-01',
            'script_name' => 'Deploy App',
            'env_vars' => ['TOKEN='.self::MARK],
        ], 'env_vars', false);
        $this->assertSame($client->id, TechnicianActionLog::query()->where('action_type', 'tactical_create_check')->sole()->client_id);

        $this->assertRefusedWithoutAWrite('tactical_create_agent_task', [
            'client_id' => $client->id,
            'hostname' => 'PC-01',
            'name' => 'Cleanup',
            'task_type' => 'manual',
            'actions' => [['type' => 'cmd', 'shell' => 'powershell', 'command' => 'run --token='.self::MARK, 'timeout' => 30]],
        ], 'actions', false);
        $this->assertSame($client->id, TechnicianActionLog::query()->where('action_type', 'tactical_create_agent_task')->sole()->client_id);

        foreach (['name', 'run_time_date', 'expire_date'] as $field) {
            TechnicianActionLog::query()->delete();
            $this->assertRefusedWithoutAWrite('tactical_create_agent_task', [
                ...['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'Cleanup', 'task_type' => 'manual'],
                $field => self::MARK,
            ], $field, false);
        }
    }

    /** Each field is copied from the read tool's own answer, so a change of the mark there fails here. */
    #[DataProvider('scriptFieldsThatAreRead')]
    public function test_what_the_script_read_tool_shows_cannot_be_written_back(string $field): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        $tactical->shouldReceive('getScriptDetail')->once()->with(102)->andReturn($this->script());
        $this->app->instance(TacticalClient::class, $tactical);

        $read = json_decode($this->text($this->callTool('tactical_get_script_detail', ['script_name' => 'Deploy App'])), true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('synthetic-', json_encode($read, JSON_THROW_ON_ERROR));

        $this->assertRefusedWithoutAWrite('tactical_update_script', ['script_name' => 'Deploy App', $field => $read[$field]], $field, true);
    }

    /** @return array<string, array{0: string}> */
    public static function scriptFieldsThatAreRead(): array
    {
        return ['arguments' => ['args'], 'environment' => ['env_vars'], 'description' => ['description'], 'body' => ['script_body']];
    }

    /** The marks are copied from the read tools' own answers, as for the script above. */
    public function test_what_the_task_and_policy_read_tools_show_cannot_be_written_back(): void
    {
        $task = ['id' => 21, 'name' => 'Cleanup', 'policy' => 7, 'actions' => [
            ['type' => 'cmd', 'shell' => 'powershell', 'command' => 'run synthetic-four', 'timeout' => 30],
            ['type' => 'script', 'script' => 102, 'name' => 'Deploy App', 'script_args' => ['synthetic-five'], 'timeout' => 30],
        ]];
        $policy = ['id' => 7, 'name' => 'Workstations', 'desc' => 'Uses synthetic-six'];
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getTasks')->andReturn([$task]);
        $tactical->shouldReceive('getTask')->with(21)->andReturn($task);
        $tactical->shouldReceive('getPolicies')->andReturn([$policy]);
        $this->app->instance(TacticalClient::class, $tactical);

        $readTask = json_decode($this->text($this->callTool('tactical_get_task', ['task_id' => 21])), true, flags: JSON_THROW_ON_ERROR)['task'];
        $readPolicy = json_decode($this->text($this->callTool('tactical_list_automation_policies', [])), true, flags: JSON_THROW_ON_ERROR)['policies'][0];
        $this->assertStringNotContainsString('synthetic-', json_encode([$readTask, $readPolicy], JSON_THROW_ON_ERROR));
        $this->assertCount(2, $readTask['actions']);

        foreach ($readTask['actions'] as $action) {
            TechnicianActionLog::query()->delete();
            $this->assertRefusedWithoutAWrite('tactical_update_task', ['task_id' => 21, 'actions' => [$action]], 'actions', true);
        }
        $this->assertRefusedWithoutAWrite('tactical_update_automation_policy', ['policy_id' => 7, 'desc' => $readPolicy['desc']], 'desc', true);
    }

    public function test_the_refusal_names_every_marked_field_and_no_other(): void
    {
        $this->forbidTacticalCallsFor('tactical_update_script');

        $text = $this->text($this->callTool('tactical_update_script', [
            'script_name' => 'Deploy App',
            'args' => [self::MARK],
            'category' => 'Ops',
            'env_vars' => ['TOKEN='.self::MARK],
        ]));

        $this->assertStringContainsString('is in: args, env_vars. The read', $text);
        $this->assertStringContainsString('Leave out args, env_vars and', $text);
        $this->assertStringNotContainsString('category', $text);
    }

    /** These arguments choose or confirm the target; they are not written, so the sentence about overwriting would be false. */
    #[DataProvider('argumentsThatAreNotWritten')]
    public function test_a_mark_in_an_argument_that_is_not_written_gets_the_usual_answer(string $tool, string $argument): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts', 'getPolicies', 'getTasks')->andReturn([]);
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool($tool, [$argument => self::MARK]);

        $this->assertNotSame('', $this->text($response));
        $this->assertStringNotContainsString('stands for a hidden value', $this->text($response));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function argumentsThatAreNotWritten(): array
    {
        return [
            'asset' => ['tactical_create_check', 'asset_id'],
            'hostname' => ['tactical_create_check', 'hostname'],
            'typed hostname' => ['tactical_create_check', 'confirm_hostname'],
            'typed policy name' => ['tactical_create_check', 'confirm_policy_name'],
            'policy' => ['tactical_update_automation_policy', 'policy_id'],
            'task' => ['tactical_update_task', 'task_id'],
            'script' => ['tactical_update_script', 'script_id'],
            'script name' => ['tactical_update_script', 'script_name'],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function scriptsPickedWithAMark(): array
    {
        return [
            'a script whose name holds a mark' => [['script_name' => self::MARK]],
            'a script id that is a mark, beside the name' => [['script_id' => self::MARK, 'script_name' => 'Deploy App']],
        ];
    }

    /** The script exists here, so the update reaches the check for marks. */
    #[DataProvider('scriptsPickedWithAMark')]
    public function test_a_mark_that_picks_an_existing_script_does_not_stop_the_update(array $picks): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([['name' => $picks['script_name']] + $this->script()]);
        $tactical->shouldReceive('updateScript')->once()->with(102, ['category' => 'Ops'])->andReturn('Deploy App was edited!');
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_update_script', $picks + ['category' => 'Ops']);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    public function test_leaving_the_marked_field_out_updates_the_rest_and_the_reason_may_name_the_mark(): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        $tactical->shouldReceive('updateScript')->once()->with(102, ['args' => ['-Mode', '[install]', 'redacted: no', '[RED'], 'category' => 'Ops [RED'])->andReturn('Deploy App was edited!');
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_update_script', [
            'script_name' => 'Deploy App',
            'args' => ['-Mode', '[install]', 'redacted: no', '[RED'],
            'category' => 'Ops [RED',
            'reason' => 'env_vars left out because it reads '.self::MARK,
        ]);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    /** A read that ends inside a mark: every cut, from the whole mark down to its first character. */
    public function test_a_description_cut_inside_its_mark_cannot_be_written_back(): void
    {
        foreach (range(1, strlen(self::MARK)) as $kept) {
            $row = ['description' => str_repeat('é', 999 - $kept).' password=synthetic-one and more'] + $this->script();
            $tactical = Mockery::mock(TacticalClient::class);
            $tactical->shouldReceive('getScripts')->andReturn([$row]);
            $tactical->shouldReceive('getScriptDetail')->andReturn($row);
            $this->app->instance(TacticalClient::class, $tactical);
            $read = json_decode($this->text($this->callTool('tactical_get_script_detail', ['script_name' => 'Deploy App'])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(' '.substr(self::MARK, 0, $kept), substr($read['description'], -$kept - 1));

            foreach (['', '.', ' Also checked.', "\nChecked [ok]."] as $added) {
                TechnicianActionLog::query()->delete();
                $this->assertRefusedWithoutAWrite('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $read['description'].$added], 'description', true);
            }
            TechnicianActionLog::query()->delete();
        }
    }

    /** Called without the HTTP layer, which trims the text before the tool sees it. */
    public function test_a_space_after_a_short_start_of_a_mark_does_not_hide_it(): void
    {
        $this->forbidTacticalCallsFor('tactical_update_script');

        $result = app(StaffTacticalAdminToolExecutor::class)->execute('tactical_update_script', ['script_name' => 'Deploy App', 'description' => 'Uses [RED ', 'reason' => 'Synthetic test call.'], null, 'opsbot');

        $this->assertStringContainsString('is in: description.', (string) ($result['error'] ?? ''));
    }

    public function test_brackets_in_an_ordinary_description_are_written(): void
    {
        $description = '[Red] and [Run] steps [R1], see [ref] [';
        $description .= str_repeat('x', 990 - strlen($description)).' [Restart] when done';
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        $tactical->shouldReceive('updateScript')->once()->with(102, ['description' => $description])->andReturn('Deploy App was edited!');
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $description]);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    /** None of these fields is written to a builtin or community script, so the sentence about overwriting would be false. */
    #[DataProvider('protectedScripts')]
    public function test_a_builtin_or_community_script_gets_the_usual_answer_when_a_mark_is_sent(string $type, string $field): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([['script_type' => $type] + $this->script()]);
        $this->app->instance(TacticalClient::class, $tactical);

        $value = in_array($field, ['args', 'env_vars'], true) ? [self::MARK] : self::MARK;
        $text = $this->text($this->callTool('tactical_update_script', ['script_name' => 'Deploy App', $field => $value]));

        $this->assertStringContainsString('builtin/community scripts can only change favorite or hidden.', $text);
        $this->assertStringNotContainsString('stands for a hidden value', $text);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function protectedScripts(): array
    {
        $cases = [];
        foreach (['builtin', 'community'] as $type) {
            foreach (['args', 'env_vars', 'description', 'script_body'] as $field) {
                $cases["{$type} with {$field}"] = [$type, $field];
            }
        }

        return $cases;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function toggles(): array
    {
        $cases = [];
        foreach (['favorite', 'hidden'] as $toggle) {
            foreach (['args', 'env_vars', 'description', 'script_body'] as $field) {
                $cases["{$toggle} with {$field}"] = [$toggle, $field];
            }
        }

        return $cases;
    }

    /** Only the toggle is sent for a builtin script, so a copied mark beside it reaches nothing. */
    #[DataProvider('toggles')]
    public function test_a_builtin_script_toggle_still_works_beside_copied_marks(string $toggle, string $field): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([['script_type' => 'builtin'] + $this->script()]);
        $tactical->shouldReceive('updateScript')->once()->with(102, [$toggle => true])->andReturn('Deploy App was edited!');
        $this->app->instance(TacticalClient::class, $tactical);

        $value = in_array($field, ['args', 'env_vars'], true) ? [self::MARK] : self::MARK;
        $response = $this->callTool('tactical_update_script', ['script_name' => 'Deploy App', $toggle => true, $field => $value]);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    /** The script has to be read first here; nothing may be written. */
    #[DataProvider('toggles')]
    public function test_a_user_defined_script_toggle_with_a_mark_is_refused_before_any_write(string $toggle, string $field): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        $tactical->shouldNotReceive('updateScript');
        $this->app->instance(TacticalClient::class, $tactical);

        $value = in_array($field, ['args', 'env_vars'], true) ? [self::MARK] : self::MARK;
        $response = $this->callTool('tactical_update_script', ['script_name' => 'Deploy App', $toggle => true, $field => $value]);

        $this->assertTrue((bool) $response->json('result.isError'));
        $this->assertStringContainsString("is in: {$field}. The", $this->text($response));
        $this->assertTheRefusalIsLogged('tactical_update_script');
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function marksThatAreNeverWritten(): array
    {
        $action = ['type' => 'script', 'script_name' => self::MARK, 'script_args' => [], 'timeout' => 30];

        return [
            'field the script tool does not have' => ['tactical_create_script', ['name' => 'New', 'shell' => 'powershell', 'script_body' => 'x', 'command' => '[task command withheld]'], 'Unsupported script fields: command.'],
            'policy to copy' => ['tactical_create_automation_policy', ['name' => 'New', 'copy_id' => self::MARK], 'copy_id must be a positive integer.'],
            'script an action picks' => ['tactical_update_task', ['task_id' => 21, 'actions' => [$action]], "Tactical script '".self::MARK."' was not found in getScripts."],
        ];
    }

    #[DataProvider('marksThatAreNeverWritten')]
    public function test_a_mark_that_is_never_written_gets_the_usual_answer(string $tool, array $arguments, string $answer): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->andReturn([]);
        $this->app->instance(TacticalClient::class, $tactical);

        $this->assertStringContainsString($answer, $this->text($this->callTool($tool, $arguments)));
    }
}
