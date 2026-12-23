<?php

namespace Tests\Feature\Huntress;

use App\Models\Setting;
use App\Services\Tactical\TacticalClient;
use App\Support\ControlDConfig;
use App\Support\HuntressConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * huntress:setup-tactical-org-key-field. TacticalClient builds its own Guzzle client, so its
 * traffic is recorded with Guzzle's history middleware on an injected client; the mock queue
 * always holds spare answers, so an extra request would be recorded. Ids are synthetic.
 */
class SetupTacticalOrgKeyFieldTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = 'GET core/customfields/';

    private const CREATE = 'POST core/customfields/';

    /** @var array<int, mixed> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        Setting::setValue('tactical_api_url', 'https://tactical.invalid');
        Setting::setEncrypted('tactical_api_key', 'test-key');
    }

    public function test_the_dry_run_names_the_id_it_would_save_and_changes_nothing(): void
    {
        $this->tactical([$this->list([$this->field(57)])]);

        $this->assertRun(0, ['Saved field ID now: not set', 'would save field ID 57', 'Nothing was changed']);
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved(null);
    }

    public function test_the_dry_run_creates_nothing_when_the_field_is_missing(): void
    {
        $this->tactical([$this->list([])]);

        $this->assertRun(0, ['would create the client text field huntress_org_key', 'Nothing was changed']);
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved(null);
    }

    public function test_an_existing_field_is_used_and_not_created_again(): void
    {
        $this->tactical([$this->list([$this->field(57)])]);

        $this->assertRun(0, ['Saved field ID 57. Old value: not set.', '--clear --write'], ['--write' => true]);
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved('57');
        $this->assertSame(57, HuntressConfig::tacticalClientOrgKeyFieldId());
    }

    public function test_a_missing_field_is_created_once_and_its_id_is_read_back(): void
    {
        // Neither the same name on another model nor another spelling of it is this field.
        $others = [
            $this->field(3, ['model' => 'agent']), $this->field(4, ['model' => 'site']),
            $this->field(5, ['name' => 'Huntress_Org_Key']), $this->field(6, ['name' => 'huntress_org_key_old']),
        ];
        $this->tactical([$this->list($others), new Response(200, [], '"ok"'), $this->list([...$others, $this->field(58)])]);

        $this->assertRun(0, ['accepted the create call', 'Saved field ID 58'], ['--write' => true]);
        $this->assertSame([self::LIST, self::CREATE, self::LIST], $this->requests());
        $this->assertSame(
            ['model' => 'client', 'name' => 'huntress_org_key', 'type' => 'text'],
            json_decode((string) $this->history[1]['request']->getBody(), true),
        );
        $this->assertSaved('58');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, '57');
        $this->tactical([$this->list([$this->field(57)])]);

        $this->assertRun(0, ['Saved field ID now: 57', 'already saved'], ['--write' => true]);
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved('57');
    }

    #[DataProvider('refusedFields')]
    public function test_a_field_that_may_not_be_used_is_refused(array $rows, string $message, ?string $saved = null): void
    {
        if ($saved !== null) {
            Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, $saved);
        }
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, '61');

        foreach ([[], ['--write' => true]] as $options) {
            $this->tactical([$this->list(array_map(fn (array $r): array => $this->field(...$r), $rows))]);

            $this->assertRun(1, [$message], $options);
            $this->assertSame([self::LIST], $this->requests());
            $this->assertSaved($saved);
        }
    }

    public static function refusedFields(): array
    {
        return [
            'two matches' => [[[57], [58]], 'Tactical has 2 client fields'],
            'not a text field' => [[[57, ['type' => 'number']]], 'Field 57 is not a text field'],
            'id 18' => [[[18]], 'Field 18 is reserved for Control D'],
            'the configured Control D id' => [[[61]], 'Field 61 is reserved for Control D'],
            'id is not a number' => [[[57, ['id' => '57']]], 'no usable ID'],
            'id is zero' => [[[0]], 'no usable ID'],
            'another id is saved' => [[[57]], 'The field in Tactical is 57, but 44 is saved', '44'],
            'an unusable value is saved' => [[[57]], 'but 0x39 is saved', '0x39'],
            'missing while an id is saved' => [[], 'but a field ID is saved', '44'],
        ];
    }

    public function test_an_unreadable_field_list_creates_nothing(): void
    {
        foreach ([new Response(500), new Response(403), new Response(200, [], '{}'), new Response(200, [], '<html></html>'), $this->timeout('GET')] as $answer) {
            $this->tactical([$answer]);

            $this->assertRun(1, ['Nothing was changed'], ['--write' => true]);
            $this->assertSame([self::LIST], $this->requests());
            $this->assertSaved(null);
        }
    }

    public function test_an_unclear_create_answer_is_reported_and_never_repeated(): void
    {
        foreach ([$this->timeout('POST'), new Response(502), new Response(408), new Response(302), new Response(200, [], '<html></html>'), new Response(200, [], '')] as $answer) {
            $this->tactical([$this->list([]), $answer, $this->list([$this->field(58)])]);

            $this->assertRun(1, ['may or may not exist', 'the call was not repeated'], ['--write' => true]);
            $this->assertSame([self::LIST, self::CREATE], $this->requests());
            $this->assertSaved(null);
        }
    }

    public function test_a_refused_create_says_nothing_was_changed(): void
    {
        $this->tactical([$this->list([]), new Response(400, [], '{"name":["SENTINEL"]}')]);

        $output = $this->assertRun(1, ['refused to create the field (HTTP 400)', 'Nothing was changed'], ['--write' => true]);
        $this->assertStringNotContainsString('SENTINEL', $output);
        $this->assertSame([self::LIST, self::CREATE], $this->requests());
        $this->assertSaved(null);
    }

    public function test_a_created_field_that_cannot_be_read_back_saves_nothing(): void
    {
        foreach ([$this->list([]), new Response(500), new Response(200, [], '{}')] as $answer) {
            $this->tactical([$this->list([]), new Response(200, [], '"ok"'), $answer]);

            $this->assertRun(1, ['accepted the create call', 'could not be read back'], ['--write' => true]);
            $this->assertSame([self::LIST, self::CREATE, self::LIST], $this->requests());
            $this->assertSaved(null);
        }
    }

    public function test_the_rules_also_apply_to_a_field_it_just_created(): void
    {
        $this->tactical([$this->list([]), new Response(200, [], '"ok"'), $this->list([$this->field(18)])]);

        $output = $this->assertRun(1, ['Field 18 is reserved', 'The saved field ID was not changed'], ['--write' => true]);
        $this->assertStringNotContainsString('Nothing was changed', $output);
        $this->assertSaved(null);
    }

    public function test_clear_empties_the_saved_id_only_with_write_and_never_calls_tactical(): void
    {
        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, '57');
        $this->tactical([]);

        $this->assertRun(0, ['would clear the saved field ID 57', 'Nothing was changed'], ['--clear' => true]);
        $this->assertSaved('57');

        $this->assertRun(0, ['Old value: 57'], ['--clear' => true, '--write' => true]);
        $this->assertSaved('');
        $this->assertNull(HuntressConfig::tacticalClientOrgKeyFieldId());

        $this->assertRun(0, ['No field ID is saved'], ['--clear' => true, '--write' => true]);
        $this->assertSame([], $this->requests());
    }

    #[DataProvider('switches')]
    public function test_it_refuses_while_an_integration_is_off(string $key): void
    {
        Setting::setValue($key, $key === 'tactical_api_url' ? '' : '0');
        $this->tactical([$this->list([$this->field(57)])]);

        $this->assertRun(1, ['must be switched on'], ['--write' => true]);
        $this->assertSame([], $this->requests());
        $this->assertSaved(null);
    }

    public static function switches(): array
    {
        return [['huntress_enabled'], ['tactical_enabled'], ['tactical_api_url']];
    }

    private function assertRun(int $exit, array $texts, array $options = []): string
    {
        $actual = Artisan::call('huntress:setup-tactical-org-key-field', $options);
        $output = Artisan::output();
        $this->assertSame($exit, $actual, $output);
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $output);
        }

        return $output;
    }

    private function assertSaved(?string $value): void
    {
        $this->assertSame($value, Setting::getValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING));
    }

    private function tactical(array $queue): void
    {
        $this->history = [];
        $spare = array_fill(0, 3, $this->list([$this->field(99)]));
        $stack = HandlerStack::create(new MockHandler([...$queue, ...$spare]));
        $stack->push(Middleware::history($this->history));
        $this->app->instance(TacticalClient::class, new TacticalClient(new GuzzleClient([
            'handler' => $stack, 'base_uri' => 'https://tactical.invalid/', 'allow_redirects' => false,
        ])));
    }

    /** @return list<string> */
    private function requests(): array
    {
        return array_map(fn (array $t): string => $t['request']->getMethod().' '.ltrim($t['request']->getUri()->getPath(), '/'), $this->history);
    }

    private function field(int $id, array $overrides = []): array
    {
        return array_merge(['id' => $id, 'name' => 'huntress_org_key', 'model' => 'client', 'type' => 'text', 'options' => [], 'default_value_string' => ''], $overrides);
    }

    private function list(array $rows): Response
    {
        return new Response(200, [], json_encode($rows));
    }

    private function timeout(string $method): ConnectException
    {
        return new ConnectException('timed out', new Request($method, 'core/customfields/'));
    }
}
