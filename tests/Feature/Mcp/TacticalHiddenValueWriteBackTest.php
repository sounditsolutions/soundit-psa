<?php

namespace Tests\Feature\Mcp;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TechnicianActionLog;
use App\Models\User;
use App\Services\Tactical\TacticalClient;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The read tools show a mark where a value is hidden. A write tool that is given
 * such a mark must refuse before it calls Tactical, or the mark replaces the real
 * value there.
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

    /** No method of the Tactical client may be called, a read included. */
    private function forbidTacticalCalls(): void
    {
        $this->app->instance(TacticalClient::class, Mockery::mock(TacticalClient::class));
    }

    private function assertRefusedWithoutACall(string $tool, array $arguments, string $field, bool $update): void
    {
        $this->forbidTacticalCalls();

        $response = $this->callTool($tool, $arguments);

        $this->assertTrue((bool) $response->json('result.isError'), $this->text($response));
        $this->assertStringContainsString("is in: {$field} (whole or cut short). The read tools show such a mark instead of a real value.", $this->text($response));
        $this->assertStringContainsString($update ? 'Refused, and nothing was changed.' : 'Refused, and nothing was created.', $this->text($response));
        if ($update) {
            $this->assertStringContainsString("Writing it can overwrite the real value in Tactical. Leave out {$field} and Tactical keeps what it has", $this->text($response));
        } else {
            $this->assertStringNotContainsString('keeps what it has', $this->text($response));
            $this->assertStringNotContainsString('overwrite', $this->text($response));
        }
        $this->assertStringContainsString('has to be entered in Tactical itself', $this->text($response));

        $log = TechnicianActionLog::query()->where('action_type', $tool)->sole();
        $this->assertSame('rejected', $log->result_status);
        $this->assertStringContainsString('A mark that stands for a hidden value', $log->summary);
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
            'update script, mark cut short or in another case' => ['tactical_update_script', $update + ['description' => 'Uses [redacted:cred'], 'description', true],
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
            'create policy check, arguments' => ['tactical_create_check', $check + ['script_args' => ['--token='.self::MARK]], 'script_args', false],
            'create policy check, environment' => ['tactical_create_check', $check + ['env_vars' => [self::MARK]], 'env_vars', false],
            'create policy task, script arguments' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'actions' => $script(['--token='.self::MARK])], 'actions', false],
            'create policy task, command' => ['tactical_create_policy_task', $task + ['policy_id' => 7, 'actions' => $cmd('[task command withheld]')], 'actions', false],
            'update task, script arguments' => ['tactical_update_task', ['task_id' => 21, 'actions' => $script([self::MARK])], 'actions', true],
            'update task, script arguments shown as withheld' => ['tactical_update_task', ['task_id' => 21, 'actions' => $script(['[task script args withheld]'])], 'actions', true],
            'update task, command shown as withheld' => ['tactical_update_task', ['task_id' => 21, 'actions' => $cmd('[task command withheld]')], 'actions', true],
            'update task, second action' => ['tactical_update_task', ['task_id' => 21, 'actions' => [...$cmd('whoami'), ...$cmd('run '.self::MARK)]], 'actions', true],
            'create automation policy, description' => ['tactical_create_automation_policy', ['name' => 'New', 'desc' => '[policy description withheld]'], 'desc', false],
            'update automation policy, description' => ['tactical_update_automation_policy', ['policy_id' => 7, 'desc' => '[policy description withheld]'], 'desc', true],
        ];
    }

    #[DataProvider('markedWrites')]
    public function test_a_write_holding_a_hidden_value_mark_is_refused_before_any_tactical_call(string $tool, array $arguments, string $field, bool $update): void
    {
        $this->assertRefusedWithoutACall($tool, $arguments, $field, $update);
    }

    public function test_a_check_or_a_task_for_one_device_is_refused_the_same_way(): void
    {
        $client = Client::factory()->create(['tactical_site_id' => 'Acme|Main']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => 'PC-01', 'name' => 'PC-01']);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01', 'status' => 'online', 'synced_at' => now()]);

        $this->assertRefusedWithoutACall('tactical_create_check', [
            'client_id' => $client->id,
            'hostname' => 'PC-01',
            'confirm_hostname' => 'PC-01',
            'script_name' => 'Deploy App',
            'env_vars' => ['TOKEN='.self::MARK],
        ], 'env_vars', false);

        $this->assertRefusedWithoutACall('tactical_create_agent_task', [
            'client_id' => $client->id,
            'hostname' => 'PC-01',
            'name' => 'Cleanup',
            'task_type' => 'manual',
            'actions' => [['type' => 'cmd', 'shell' => 'powershell', 'command' => 'run --token='.self::MARK, 'timeout' => 30]],
        ], 'actions', false);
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

        $this->assertRefusedWithoutACall('tactical_update_script', ['script_name' => 'Deploy App', $field => $read[$field]], $field, true);
    }

    /** @return array<string, array{0: string}> */
    public static function scriptFieldsThatAreRead(): array
    {
        return ['arguments' => ['args'], 'environment' => ['env_vars'], 'description' => ['description'], 'body' => ['script_body']];
    }

    public function test_the_refusal_names_every_marked_field_and_no_other(): void
    {
        $this->forbidTacticalCalls();

        $text = $this->text($this->callTool('tactical_update_script', [
            'script_name' => 'Deploy App',
            'args' => [self::MARK],
            'category' => 'Ops',
            'env_vars' => ['TOKEN='.self::MARK],
        ]));

        $this->assertStringContainsString('is in: args, env_vars (whole or cut short). The read', $text);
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

    public function test_leaving_the_marked_field_out_updates_the_rest_and_the_reason_may_name_the_mark(): void
    {
        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('getScripts')->once()->andReturn([$this->script()]);
        $tactical->shouldReceive('updateScript')->once()->with(102, ['args' => ['-Mode', '[install]', 'redacted: no'], 'category' => 'Ops'])->andReturn('Deploy App was edited!');
        $this->app->instance(TacticalClient::class, $tactical);

        $response = $this->callTool('tactical_update_script', [
            'script_name' => 'Deploy App',
            'args' => ['-Mode', '[install]', 'redacted: no'],
            'category' => 'Ops',
            'reason' => 'env_vars left out because it reads '.self::MARK,
        ]);

        $this->assertFalse((bool) $response->json('result.isError'), $this->text($response));
    }

    /** A read that ends inside a mark: every cut, from the whole mark down to its first character. */
    public function test_a_description_cut_inside_its_mark_cannot_be_written_back(): void
    {
        foreach (range(1, strlen(self::MARK)) as $kept) {
            $row = ['description' => str_repeat('x', 999 - $kept).' password=synthetic-one and more'] + $this->script();
            $tactical = Mockery::mock(TacticalClient::class);
            $tactical->shouldReceive('getScripts')->andReturn([$row]);
            $tactical->shouldReceive('getScriptDetail')->andReturn($row);
            $this->app->instance(TacticalClient::class, $tactical);
            $read = json_decode($this->text($this->callTool('tactical_get_script_detail', ['script_name' => 'Deploy App'])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(' '.substr(self::MARK, 0, $kept), substr($read['description'], -$kept - 1));

            TechnicianActionLog::query()->delete();
            $this->assertRefusedWithoutACall('tactical_update_script', ['script_name' => 'Deploy App', 'description' => $read['description']], 'description', true);
            TechnicianActionLog::query()->delete();
        }
    }

    public function test_a_description_with_text_added_after_a_cut_mark_is_refused(): void
    {
        $this->assertRefusedWithoutACall('tactical_update_script', ['script_name' => 'Deploy App', 'description' => 'Uses [REDACTED and more'], 'description', true);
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
        $this->assertStringContainsString("is in: {$field} (whole", $this->text($response));
        $log = TechnicianActionLog::query()->where('action_type', 'tactical_update_script')->sole();
        $this->assertSame('rejected', $log->result_status);
        $this->assertStringContainsString('A mark that stands for a hidden value', $log->summary);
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
