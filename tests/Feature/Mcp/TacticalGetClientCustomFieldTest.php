<?php

namespace Tests\Feature\Mcp;

use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Models\TechnicianActionLog;
use App\Services\Tactical\TacticalClient;
use App\Support\ControlDConfig;
use App\Support\HuntressConfig;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\TestCase;

/**
 * tactical_get_client_custom_field. Tactical is a Guzzle mock whose requests are
 * recorded. A client record has the keys of Tactical's ClientSerializer that matter
 * here, a field row those of its ClientCustomFieldSerializer. All values are made up.
 */
class TacticalGetClientCustomFieldTest extends TestCase
{
    use RefreshDatabase;

    private const TOOL = 'tactical_get_client_custom_field';

    private const FIELD = 44;

    private const CONTROL_D_FIELD = 18;

    private const OTHER_FIELD = 55;

    private const KEY = 'example-org-key';

    private const CODE = 'made-up-enrolment-code';

    private const BODY = 'upstream text';

    private const READS = ['GET clients/', 'GET core/customfields/', 'GET clients/7/'];

    /** @var array<int, mixed> */
    private array $history = [];

    private string $logged = '';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        Log::listen(function (MessageLogged $entry): void {
            $this->logged .= $entry->message.json_encode($entry->context).$this->flat($entry->context);
        });

        Setting::setValue('tactical_api_url', 'https://tactical.invalid');
        Setting::setEncrypted('tactical_api_key', 'test-key');
        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, (string) self::FIELD);
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, (string) self::CONTROL_D_FIELD);
    }

    /** Text and numbers in a value and in the arrays, exceptions and objects it holds, up to eight levels down. */
    private function flat(mixed $value, int $depth = 0): string
    {
        if ($depth > 8) {
            return '';
        }
        $text = $value instanceof \Stringable || is_scalar($value) ? (string) $value : '';
        foreach (is_array($value) || is_object($value) ? (array) $value : [] as $key => $inner) {
            $text .= ' '.$key.' '.$this->flat($inner, $depth + 1);
        }

        return $text;
    }

    /** @param  array<int, mixed>  $answers  bodies, or whole responses, in the order of READS */
    private function tactical(array $answers): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn (mixed $answer): Response => $answer instanceof Response ? $answer : new Response(200, [], json_encode($answer)),
            [...$answers, [], []],
        )));
        $stack->push(Middleware::history($this->history));
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://tactical.invalid/'])));
    }

    /** @return list<string> */
    private function requests(): array
    {
        return array_map(fn (array $sent): string => $sent['request']->getMethod().' '.ltrim($sent['request']->getUri()->getPath().rtrim('?'.$sent['request']->getUri()->getQuery(), '?'), '/'), $this->history);
    }

    /**
     * Tactical's client list has the same serializer as one record, so each row
     * carries that client's field values, the Control D code included.
     *
     * @return list<array<string, mixed>>
     */
    private function clients(string ...$names): array
    {
        return array_map(fn (string $name, int $i): array => ['id' => 7 + $i, 'name' => $name, 'sites' => [], 'custom_fields' => [
            ['client' => 7 + $i] + $this->row(self::CONTROL_D_FIELD, self::CODE),
            ['client' => 7 + $i] + $this->row(self::FIELD, self::KEY),
        ]], $names, array_keys($names));
    }

    /** @return list<array<string, mixed>> */
    private function definitions(array $change = []): array
    {
        return [
            ['id' => self::CONTROL_D_FIELD, 'name' => 'ControlDOrgCode', 'model' => 'client', 'type' => 'text'],
            array_merge(['id' => self::FIELD, 'name' => 'huntress_org_key', 'model' => 'client', 'type' => 'text'], $change),
        ];
    }

    /** @return array<string, mixed> */
    private function row(int $field, mixed $value): array
    {
        return ['id' => 900 + $field, 'field' => $field, 'client' => 7, 'value' => $value];
    }

    /** @return array<string, mixed> */
    private function record(array ...$rows): array
    {
        return ['id' => 7, 'name' => 'Example', 'custom_fields' => [$this->row(self::CONTROL_D_FIELD, self::CODE), ...$rows]];
    }

    private function mappedClient(?string $site = 'Example|Main'): Client
    {
        return Client::factory()->create(['name' => 'Example', 'tactical_site_id' => $site]);
    }

    private function read(Client $client, array $arguments = [], ?string $token = null): TestResponse
    {
        $token ??= McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'opsbot');

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => self::TOOL, 'arguments' => array_merge([
                'client_id' => $client->id, 'field_key' => 'huntress_org_key', 'reason' => 'Check the fill.',
            ], $arguments)],
        ]);
        $this->assertStringNotContainsString(self::CODE, (string) $response->getContent());

        return $response;
    }

    private function assertRefused(TestResponse $response, string $says): void
    {
        $this->assertTrue((bool) $response->json('result.isError'), (string) $response->getContent());
        $this->assertStringContainsString($says, (string) $response->json('result.content.0.text'));
        $this->assertStringNotContainsString(self::KEY, (string) $response->getContent());
        // The client list may have been read by now, and it holds values.
        $this->assertStringNotContainsString('value was read', (string) $response->getContent());
        $this->assertLogsHoldNoValue();
    }

    /** Neither field's value, nor the body of a failed answer, is in a log row or a log line. */
    private function assertLogsHoldNoValue(): void
    {
        foreach ([self::KEY, self::CODE, self::BODY] as $text) {
            $this->assertStringNotContainsString($text, $this->kept());
        }
    }

    /** The rows of both logs, and every log line so far. */
    private function kept(): string
    {
        return TechnicianActionLog::all()->toJson().McpAuditLog::all()->toJson().$this->logged;
    }

    /** @return array<string, mixed> */
    private function answer(TestResponse $response): array
    {
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->getContent());

        return json_decode((string) $response->json('result.content.0.text'), true);
    }

    public function test_it_returns_the_stored_value_with_reads_only_and_keeps_it_out_of_the_logs(): void
    {
        $client = $this->mappedClient();
        $this->tactical([$this->clients('Example', 'Other'), $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);

        $answer = $this->answer($this->read($client));

        $this->assertSame(
            ['success' => true, 'field_key' => 'huntress_org_key', 'tactical_client_name' => 'Example', 'result' => 'set', 'value' => self::KEY],
            array_intersect_key($answer, array_flip(['success', 'field_key', 'tactical_client_name', 'result', 'value'])),
        );
        $this->assertSame(self::READS, $this->requests());

        $log = TechnicianActionLog::sole();
        $this->assertSame([self::TOOL, 'executed', $client->id, 'mcp-staff:opsbot'], [$log->action_type, $log->result_status, $log->client_id, $log->actor_label]);
        $this->assertStringContainsString('a value is stored', $log->summary);
        $this->assertLogsHoldNoValue();
    }

    public function test_the_log_check_sees_text_inside_exceptions_and_objects(): void
    {
        $inner = new class(self::KEY)
        {
            public function __construct(private string $held) {}
        };
        $failure = new class('failed') extends \RuntimeException
        {
            private string $held = 'held by an exception';
        };
        $json = new class implements \JsonSerializable
        {
            public function jsonSerialize(): string
            {
                return 'made for json';
            }
        };
        Log::debug('one', ['exception' => new \RuntimeException('outer', 0, new \RuntimeException(self::BODY))]);
        Log::debug('two', ['deep' => ['object' => $inner]]);
        Log::debug('three', ['answer' => new Response(200, [], self::CODE)]);
        Log::debug('four', ['exception' => $failure, 'json' => $json]);
        Log::debug('five', [[[[[[[new ($inner::class)('eight levels down')]]]]]]]);

        foreach ([self::BODY, self::KEY, self::CODE, 'held by an exception', 'made for json', 'eight levels down'] as $text) {
            $this->assertStringContainsString($text, $this->logged);
        }
    }

    public function test_the_log_check_reads_messages_and_both_log_tables(): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);
        $this->answer($this->read($this->mappedClient()));
        $this->assertLogsHoldNoValue();

        Log::warning('in a message');
        $this->assertSame(1, TechnicianActionLog::query()->update(['summary' => 'in an action row']));
        $this->assertSame(1, McpAuditLog::query()->update(['error_message' => 'in an audit row']));
        foreach (['in a message', 'in an action row', 'in an audit row'] as $text) {
            $this->assertStringContainsString($text, $this->kept());
        }

        foreach ([self::KEY, self::CODE, self::BODY] as $text) {
            $this->logged = '';
            Log::warning($text);
            $failed = false;
            try {
                $this->assertLogsHoldNoValue();
            } catch (ExpectationFailedException) {
                $failed = true;
            }
            $this->assertTrue($failed, $text);
        }
    }

    public function test_the_action_log_row_does_not_change_with_the_stored_values(): void
    {
        $client = $this->mappedClient();
        foreach ([[self::KEY, self::CODE], ['a second made-up value', 'code-1']] as [$key, $code]) {
            $record = ['id' => 7, 'name' => 'Example', 'custom_fields' => [$this->row(self::CONTROL_D_FIELD, $code), $this->row(self::FIELD, $key)]];
            $this->tactical([[$record], $this->definitions(), $record]);
            $this->assertSame($key, $this->answer($this->read($client))['value']);
        }

        $rows = TechnicianActionLog::orderBy('id')->get()->map(fn (TechnicianActionLog $row): array => $row->makeHidden(['id', 'correlation_id', 'created_at'])->toArray())->all();
        $this->assertCount(2, $rows);
        $this->assertNotEmpty($rows[0]['content_hash']);
        $this->assertSame($rows[0], $rows[1]);
    }

    public function test_a_sound_row_of_another_field_does_not_stop_the_read(): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record($this->row(self::OTHER_FIELD, 'a third value'), $this->row(self::FIELD, self::KEY))]);

        $this->assertSame(self::KEY, $this->answer($this->read($this->mappedClient()))['value']);
    }

    /** @return array<string, array{list<array{int, mixed}>}> */
    public static function emptyFields(): array
    {
        return ['no row' => [[]], 'null' => [[[self::FIELD, null]]], 'empty text' => [[[self::FIELD, '']]]];
    }

    #[DataProvider('emptyFields')]
    public function test_a_client_without_a_value_reads_empty(array $rows): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record(...array_map(fn (array $row) => $this->row(...$row), $rows))]);

        $answer = $this->answer($this->read($this->mappedClient()));

        $this->assertSame('empty', $answer['result']);
        $this->assertNull($answer['value']);
        $this->assertStringContainsString(': empty', TechnicianActionLog::sole()->summary);
        $this->assertLogsHoldNoValue();
    }

    public function test_the_control_d_field_cannot_be_read_by_its_key(): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record()]);

        foreach (['controld_org_id', ' ControlD_Org_ID '] as $key) {
            $this->assertRefused($this->read($this->mappedClient(), ['field_key' => $key]), "The value of 'controld_org_id' cannot be read with this tool");
        }
        $this->assertSame([], $this->requests());
    }

    public function test_the_control_d_field_cannot_be_read_through_the_other_setting(): void
    {
        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, (string) self::CONTROL_D_FIELD);
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record()]);
        $this->assertRefused($this->read($this->mappedClient()), "The settings '".HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING."' and '".ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING."' hold the same field id, so at least one of them is wrong.");
        $this->assertSame([], $this->requests());

        // The Control D setting is empty, so only the field's own name tells.
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, '');
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record()]);
        $this->assertRefused($this->read($this->mappedClient()), 'could not be confirmed');
        $this->assertSame(['GET clients/', 'GET core/customfields/'], $this->requests());
    }

    /** @return array<string, array{mixed}> */
    public static function otherKeys(): array
    {
        return ['another field' => ['ControlDOrgCode'], 'an id' => [18], 'an agent field' => ['comet_install_token'], 'a list' => [['huntress_org_key']], 'none' => [null]];
    }

    #[DataProvider('otherKeys')]
    public function test_any_other_key_is_refused_before_a_read(mixed $key): void
    {
        $this->tactical([]);

        $this->assertRefused($this->read($this->mappedClient(), ['field_key' => $key]), 'field_key is not an allowlisted');
        $this->assertSame([], $this->requests());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function upstreamIds(): array
    {
        return ['field' => [['field_id' => 18]], 'custom field' => [['custom_field_id' => 18]], 'client' => [['tactical_client_id' => 8]]];
    }

    #[DataProvider('upstreamIds')]
    public function test_a_tactical_id_from_the_caller_is_refused_before_a_read(array $arguments): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);

        $response = $this->read($this->mappedClient(), $arguments);

        $this->assertRefused($response, 'Caller-supplied upstream Tactical identifiers are not accepted; provide PSA-facing selectors instead.');
        $this->assertSame([], $this->requests());
    }

    public function test_a_client_without_a_tactical_mapping_is_refused_with_a_fixed_sentence(): void
    {
        $this->tactical([]);

        $this->assertRefused($this->read($this->mappedClient(null)), 'Client has no Tactical site mapping; no upstream call was made.');
        $this->assertSame([], $this->requests());
        $this->assertSame('rejected', TechnicianActionLog::sole()->result_status);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function unusableNames(): array
    {
        return ['missing' => [['Other'], 'was not found; no custom-field value is returned.'], 'two' => [['EXAMPLE', 'example'], 'from the stored name pair; no custom-field value is returned.']];
    }

    #[DataProvider('unusableNames')]
    public function test_the_mapping_must_lead_to_exactly_one_tactical_client(array $names, string $says): void
    {
        $this->tactical([$this->clients(...$names), $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);

        $this->assertRefused($this->read($this->mappedClient()), $says);
        $this->assertSame(['GET clients/'], $this->requests());
    }

    public function test_a_client_without_a_numeric_id_is_refused(): void
    {
        $this->tactical([[['id' => null] + $this->clients('Example')[0]], $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);

        $this->assertRefused($this->read($this->mappedClient()), 'has no numeric id; no custom-field value is returned.');
        $this->assertSame(['GET clients/'], $this->requests());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function otherDefinitions(): array
    {
        return ['name' => [['name' => 'something_else']], 'model' => [['model' => 'agent']], 'type' => [['type' => 'checkbox']], 'id' => [['id' => 45]], 'id as text' => [['id' => (string) self::FIELD]], 'id true' => [['id' => true]]];
    }

    #[DataProvider('otherDefinitions')]
    public function test_the_configured_id_must_be_the_expected_field(array $change): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions($change), $this->record($this->row(self::FIELD, self::KEY))]);

        $this->assertRefused($this->read($this->mappedClient()), "'huntress_org_key'; no custom-field value is returned.");
        $this->assertSame(['GET clients/', 'GET core/customfields/'], $this->requests());
        $this->assertSame('rejected', TechnicianActionLog::sole()->result_status);
    }

    public function test_a_field_id_that_tactical_lists_twice_is_refused(): void
    {
        $other = ['id' => self::FIELD, 'name' => 'another_field', 'model' => 'client', 'type' => 'text'];
        foreach ([[...$this->definitions(), $other], [$other, ...$this->definitions()], [...$this->definitions(), $this->definitions()[1]]] as $twice) {
            $this->tactical([$this->clients('Example'), $twice, $this->record($this->row(self::FIELD, self::KEY))]);

            $this->assertRefused($this->read($this->mappedClient()), 'could not be confirmed');
            $this->assertSame(['GET clients/', 'GET core/customfields/'], $this->requests());
        }
    }

    public function test_a_name_with_the_same_capitals_wins_over_one_without(): void
    {
        $this->tactical([$this->clients('Example', 'EXAMPLE'), $this->definitions(), $this->record($this->row(self::FIELD, self::KEY))]);

        $this->assertSame('Example', $this->answer($this->read($this->mappedClient()))['tactical_client_name']);
        $this->assertSame(self::READS, $this->requests());
        $this->assertLogsHoldNoValue();
    }

    public function test_a_field_list_of_another_shape_is_an_error_and_blames_no_setting(): void
    {
        $this->tactical([$this->clients('Example'), ['count' => 2, 'results' => $this->definitions()], $this->record($this->row(self::FIELD, self::KEY))]);

        $this->assertRefused($this->read($this->mappedClient()), "Tactical's list of custom fields could not be understood; no custom-field value is returned.");
        $this->assertSame(['GET clients/', 'GET core/customfields/'], $this->requests());
        $this->assertSame('error', TechnicianActionLog::sole()->result_status);
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableRecords(): array
    {
        $row = ['id' => 1, 'field' => self::FIELD, 'client' => 7, 'value' => self::KEY];

        return [
            'another client' => [['id' => 8, 'custom_fields' => [$row]]],
            'no field list' => [['id' => 7]],
            'empty answer' => [[]],
            'a row that is not an object' => [['id' => 7, 'custom_fields' => ['x']]],
            'a row without its field' => [['id' => 7, 'custom_fields' => [['id' => 1, 'client' => 7, 'value' => 'x']]]],
            'a row whose field is not a number' => [['id' => 7, 'custom_fields' => [['field' => (string) self::FIELD] + $row]]],
            'a row of another client' => [['id' => 7, 'custom_fields' => [['client' => 8] + $row]]],
            'a row without a value key' => [['id' => 7, 'custom_fields' => [['id' => 1, 'client' => 7, 'field' => self::FIELD]]]],
            "another field's row of another client" => [['id' => 7, 'custom_fields' => [['id' => 2, 'field' => self::OTHER_FIELD, 'client' => 8] + $row, $row]]],
            "another field's row without a value key" => [['id' => 7, 'custom_fields' => [['id' => 2, 'client' => 7, 'field' => self::OTHER_FIELD], $row]]],
            "another field's row of another client, last" => [['id' => 7, 'custom_fields' => [$row, ['id' => 2, 'field' => self::OTHER_FIELD, 'client' => 8] + $row]]],
            "another field's row without a value key, last" => [['id' => 7, 'custom_fields' => [$row, ['id' => 2, 'client' => 7, 'field' => self::OTHER_FIELD]]]],
            "the Control D field's row of another client" => [['id' => 7, 'custom_fields' => [['id' => 2, 'field' => self::CONTROL_D_FIELD, 'client' => 8] + $row, $row]]],
            "the Control D field's row without a value key" => [['id' => 7, 'custom_fields' => [['id' => 2, 'client' => 7, 'field' => self::CONTROL_D_FIELD], $row]]],
            'the field twice' => [['id' => 7, 'custom_fields' => [$row, $row]]],
            'a value that is not text' => [['id' => 7, 'custom_fields' => [['value' => true] + $row]]],
        ];
    }

    #[DataProvider('unreadableRecords')]
    public function test_an_answer_of_another_shape_is_an_error_and_not_empty(array $record): void
    {
        $this->tactical([$this->clients('Example'), $this->definitions(), $record]);

        $this->assertRefused($this->read($this->mappedClient()), 'could not be understood');
        $this->assertSame(self::READS, $this->requests());
        $this->assertSame('error', TechnicianActionLog::sole()->result_status);
    }

    public function test_a_failed_read_names_the_status_and_not_the_body(): void
    {
        foreach ([0 => 'no custom-field value is returned', 1 => '(HTTP 503); no custom-field value is returned.', 2 => '(HTTP 503); no custom-field value is returned.'] as $at => $says) {
            $answers = [$this->clients('Example'), $this->definitions(), $this->record()];
            $answers[$at] = new Response(503, [], self::BODY);
            $this->tactical($answers);

            $response = $this->read($this->mappedClient());

            $this->assertRefused($response, $says);
            $this->assertStringNotContainsString(self::BODY, (string) $response->getContent());
            $this->assertCount($at + 1, $this->requests());
            $this->assertSame('error', TechnicianActionLog::latest('id')->first()->result_status);
        }
    }

    public function test_it_is_refused_before_a_read_when_switched_off_or_not_configured(): void
    {
        $client = $this->mappedClient();
        foreach ([
            ['huntress_enabled', '0', 'Huntress integration is disabled'],
            [HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, '', 'is not configured'],
            ['technician_kill_switch', '1', 'kill-switch'],
        ] as [$setting, $value, $says]) {
            $before = Setting::getValue($setting);
            Setting::setValue($setting, $value);
            $this->tactical([]);
            $this->assertRefused($this->read($client), $says);
            $this->assertSame([], $this->requests());
            Setting::setValue($setting, $before ?? ($setting === 'huntress_enabled' ? '1' : '0'));
        }

        $this->assertRefused($this->read($client, ['reason' => ' ']), 'reason is required');
        $this->assertSame([], $this->requests());
    }

    public function test_the_caller_must_name_the_client(): void
    {
        $this->tactical([]);
        $token = McpConfig::rotateStaffToken(allowedTools: [self::TOOL], label: 'opsbot');

        $tools = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []])
            ->json('result.tools');
        $tool = collect($tools)->firstWhere('name', self::TOOL);
        $this->assertEqualsCanonicalizing(['client_id', 'reason', 'field_key'], $tool['inputSchema']['required']);

        $response = $this->read($this->mappedClient(), ['client_id' => null], $token);
        $this->assertStringContainsString('client_id', (string) $response->getContent());
        $this->assertStringNotContainsString('Client not found', (string) $response->getContent());
        $this->assertSame([], $this->requests());
    }

    public function test_a_token_needs_the_grant_by_name(): void
    {
        $this->tactical([]);
        $client = $this->mappedClient();

        foreach ([McpConfig::rotateStaffToken(), McpConfig::rotateStaffToken(allowedTools: ['tactical_set_client_custom_field'], label: 'writer')] as $token) {
            $response = $this->read($client, token: $token);
            $this->assertTrue($response->json('error') !== null || (bool) $response->json('result.isError'), (string) $response->getContent());
        }
        $this->assertSame([], $this->requests());
        $this->assertSame(0, TechnicianActionLog::count());
    }
}
