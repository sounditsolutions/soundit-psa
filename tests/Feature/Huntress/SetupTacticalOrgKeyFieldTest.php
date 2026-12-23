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
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    private const BOTH_DEFAULTS = 'Field 57 has a default value. A script would get that default for every client without its own key. The field also holds a checkbox or list default, which Tactical\'s form does not show for a text field. Clear the text default in Tactical\'s form. If the field is marked Required, untick that too. Clear the other default with Tactical\'s API: PUT core/customfields/57/ with default_value_bool false and default_values_multiple []. Then run this again.';

    /** @var array<int, mixed> */
    private array $history = [];

    /** @var list<array{string, string, array<string, mixed>}> level, message and context of the command's own log lines */
    private array $logged = [];

    /** @var list<array{string, string, array<string, mixed>}> the same for every line written through Laravel's logger, whoever wrote it; a line written straight to Monolog is not seen */
    private array $everyLog = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        Log::listen(function (MessageLogged $event): void {
            $this->everyLog[] = [$event->level, $event->message, $event->context];
            if (str_starts_with($event->message, '[Huntress]')) {
                $this->logged[] = [$event->level, $event->message, $event->context];
            }
        });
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

        $this->assertRun(0, ['would create the client text field huntress_org_key', 'save its ID if it passes the same checks', 'Nothing was changed']);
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
        $this->assertSame([['info', '[Huntress] Tactical org key field ID saved', ['old' => null, 'new' => 57]]], $this->logged);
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
        $this->assertSame([
            ['info', '[Huntress] Create call for the Tactical org key field was accepted', ['name' => 'huntress_org_key']],
            ['info', '[Huntress] Tactical org key field ID saved', ['old' => null, 'new' => 58]],
        ], $this->logged);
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
        $this->assertSame([], $this->everyLog);
    }

    public static function refusedFields(): array
    {
        return [
            'two matches' => [[[57], [58]], 'Tactical has 2 client fields'],
            'a number field' => [[[57, ['type' => 'number']]], 'Field 57 is not a text field'],
            'a checkbox field' => [[[57, ['type' => 'checkbox']]], 'Field 57 is not a text field'],
            'no type shown' => [[[57, ['type' => null]]], 'Field 57 is not a text field'],
            'id 18' => [[[18]], 'Field 18 is reserved for Control D'],
            'id 18 with a default' => [[[18, ['default_value_string' => 'x']]], 'Field 18 is reserved for Control D'],
            'the configured Control D id' => [[[61]], 'Field 61 is reserved for Control D'],
            'id is not a number' => [[[57, ['id' => '57']]], 'no usable ID'],
            'id is zero' => [[[0]], 'no usable ID'],
            'id is negative' => [[[-57]], 'no usable ID'],
            'two matches, one of them saved' => [[[57], [58]], 'Tactical has 2 client fields', '57'],
            'a number field that is already saved' => [[[57, ['type' => 'number']]], 'Field 57 is not a text field', '57'],
            'id 18 that is already saved' => [[[18]], 'Field 18 is reserved for Control D', '18'],
            'the configured Control D id that is already saved' => [[[61]], 'Field 61 is reserved for Control D', '61'],
            'another id is saved' => [[[57]], 'The field in Tactical is 57, but 44 is saved', '44'],
            'an unusable value is saved' => [[[57]], 'but 0x39 is saved', '0x39'],
            'missing while an id is saved' => [[], 'but a field ID is saved', '44'],
        ];
    }

    public function test_another_saved_id_is_refused_and_the_message_says_the_saved_id_was_not_changed(): void
    {
        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, '44');

        foreach ([[], ['--write' => true]] as $options) {
            $this->tactical([$this->list([$this->field(57)])]);

            $output = $this->assertRun(1, [], $options);
            $this->assertSame([
                'Saved field ID now: 44',
                'The field in Tactical is 57, but 44 is saved. Check it, then clear it with --clear --write. The saved field ID was not changed.',
            ], explode("\n", trim($output)));
            $this->assertSame([self::LIST], $this->requests());
            $this->assertSaved('44');
        }
    }

    /** Each message belongs to one cause, so the whole output is compared. */
    #[DataProvider('defaults')]
    public function test_a_field_with_a_default_or_no_answer_about_one_is_refused(string $message, array $overrides, array $without = []): void
    {
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, '61');
        $message .= ' The saved field ID was not changed.';
        $row = array_diff_key($this->field(57, $overrides), array_flip($without));

        foreach ([[null, []], [null, ['--write' => true]], [(string) $row['id'], []], [(string) $row['id'], ['--write' => true]]] as [$saved, $options]) {
            Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, $saved);
            $this->tactical([$this->list([$row])]);

            $output = $this->assertRun(1, [], $options);
            $this->assertSame(['Saved field ID now: '.($saved ?? 'not set'), $message], explode("\n", trim($output)));
            $this->assertSame([self::LIST], $this->requests());
            $this->assertSaved($saved);
        }

        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, null);
        $this->tactical([$this->list([]), new Response(200, [], '"ok"'), $this->list([$row])]);
        $this->assertRefusedAfterCreate($message);
        $this->assertSame([self::LIST, self::CREATE, self::LIST], $this->requests());
        $this->assertSaved(null);
    }

    public static function defaults(): array
    {
        $text = 'Field 57 has a default value. A script would get that default for every client without its own key. Clear the field\'s default in Tactical. If the field is marked Required, untick that too. Then run this again.';
        $both = self::BOTH_DEFAULTS;
        $hidden = 'Field 57 is a text field but also holds a checkbox or list default. Tactical\'s form does not show that default for a text field. This command does not accept the field. Tactical\'s API can clear it: PUT core/customfields/57/ with default_value_bool false and default_values_multiple [].';
        $unclear = fn (string $why): string => "Tactical's answer did not show all three defaults of field 57 in the expected form ({$why}). This command cannot check the field, so it does not accept it.";
        $string = $unclear('unexpected value: default_value_string');
        $bool = $unclear('unexpected value: default_value_bool');
        $list = $unclear('unexpected value: default_values_multiple');

        return [
            'a text default' => [$text, ['default_value_string' => 'SENTINEL']],
            'a text default of 0' => [$text, ['default_value_string' => '0']],
            'a text default and a null list default' => [$text, ['default_value_string' => 'SENTINEL', 'default_values_multiple' => null]],
            'a text default and a checkbox default' => [$both, ['default_value_string' => 'SENTINEL', 'default_value_bool' => true]],
            'a text default, a checkbox default and a null list default' => [$both, ['default_value_string' => 'SENTINEL', 'default_value_bool' => true, 'default_values_multiple' => null]],
            'a text default and a list default' => [$both, ['default_value_string' => 'SENTINEL', 'default_values_multiple' => ['SENTINEL']]],
            'all three defaults' => [$both, ['default_value_string' => 'SENTINEL', 'default_value_bool' => true, 'default_values_multiple' => ['SENTINEL']]],
            'a checkbox default' => [$hidden, ['default_value_bool' => true]],
            'a checkbox default, the others null' => [$hidden, ['default_value_string' => null, 'default_value_bool' => true, 'default_values_multiple' => null]],
            'a list default' => [$hidden, ['default_values_multiple' => ['SENTINEL']]],
            'a list default and a null text default' => [$hidden, ['default_value_string' => null, 'default_values_multiple' => ['SENTINEL']]],
            'a checkbox default and a list default' => [$hidden, ['default_value_bool' => true, 'default_values_multiple' => ['SENTINEL']]],
            'text default not shown' => [$unclear('missing: default_value_string'), [], ['default_value_string']],
            'checkbox default not shown' => [$unclear('missing: default_value_bool'), [], ['default_value_bool']],
            'list default not shown' => [$unclear('missing: default_values_multiple'), [], ['default_values_multiple']],
            'a text default, but no checkbox default shown' => [$unclear('missing: default_value_bool'), ['default_value_string' => 'SENTINEL'], ['default_value_bool']],
            'no default shown' => [$unclear('missing: default_value_string, missing: default_value_bool, missing: default_values_multiple'), [], ['default_value_string', 'default_value_bool', 'default_values_multiple']],
            'one missing and one unexpected' => [$unclear('missing: default_value_bool, unexpected value: default_values_multiple'), ['default_values_multiple' => 'SENTINEL'], ['default_value_bool']],
            'one unexpected and one missing' => [$unclear('unexpected value: default_value_string, missing: default_values_multiple'), ['default_value_string' => ['SENTINEL']], ['default_values_multiple']],
            'text default is false' => [$string, ['default_value_string' => false]],
            'text default is a number' => [$string, ['default_value_string' => 5]],
            'text default is a list' => [$string, ['default_value_string' => ['SENTINEL']]],
            'checkbox default is null' => [$bool, ['default_value_bool' => null]],
            'checkbox default is a string' => [$bool, ['default_value_bool' => 'SENTINEL']],
            'list default is false' => [$list, ['default_values_multiple' => false]],
            'list default is a string' => [$list, ['default_values_multiple' => 'SENTINEL']],
            // The type is checked first, then the reserved ids, then the defaults.
            'a number field with a default' => ['Field 57 is not a text field.', ['type' => 'number', 'default_value_string' => '5']],
            'a checkbox field with a default' => ['Field 57 is not a text field.', ['type' => 'checkbox', 'default_value_bool' => true]],
            'id 18, not text, with a default' => ['Field 18 is not a text field.', ['id' => 18, 'type' => 'number', 'default_value_string' => '5']],
            'id 18 with a default' => ['Field 18 is reserved for Control D.', ['id' => 18, 'default_value_string' => 'SENTINEL']],
            'the configured Control D id, not text, with a default' => ['Field 61 is not a text field.', ['id' => 61, 'type' => 'multiple', 'default_values_multiple' => ['SENTINEL']]],
            'the configured Control D id with a default' => ['Field 61 is reserved for Control D.', ['id' => 61, 'default_value_string' => 'SENTINEL']],
            'a number field, checkbox default not shown' => ['Field 57 is not a text field.', ['type' => 'number'], ['default_value_bool']],
            'id 18, not text, list default not shown' => ['Field 18 is not a text field.', ['id' => 18, 'type' => 'number'], ['default_values_multiple']],
            'id 18, text default not shown' => ['Field 18 is reserved for Control D.', ['id' => 18], ['default_value_string']],
            'the configured Control D id, checkbox default not shown' => ['Field 61 is reserved for Control D.', ['id' => 61], ['default_value_bool']],
        ];
    }

    /** Both things the message names have to be cleared; clearing only one is refused again. */
    public function test_a_field_with_two_defaults_is_accepted_once_both_are_cleared_as_the_message_says(): void
    {
        $row = ['default_value_string' => 'SENTINEL', 'default_value_bool' => true, 'default_values_multiple' => ['SENTINEL']];
        $form = ['default_value_string' => ''];
        $put = ['default_value_bool' => false, 'default_values_multiple' => []];

        $this->tactical([$this->list([$this->field(57, $row)])]);
        $output = $this->assertRun(1, [], ['--write' => true]);
        $this->assertSame(['Saved field ID now: not set', self::BOTH_DEFAULTS.' The saved field ID was not changed.'], explode("\n", trim($output)));

        foreach ([$form, $put] as $onlyOne) {
            $this->tactical([$this->list([$this->field(57, [...$row, ...$onlyOne])])]);
            $this->assertRun(1, ['The saved field ID was not changed.'], ['--write' => true]);
            $this->assertSaved(null);
        }

        $this->tactical([$this->list([$this->field(57, [...$row, ...$form, ...$put])])]);
        $output = $this->assertRun(0, [], ['--write' => true]);
        $this->assertSame([
            'Saved field ID now: not set',
            'Saved field ID 57. Old value: not set.',
            'To undo the saved ID: php artisan huntress:setup-tactical-org-key-field --clear --write (the field stays in Tactical)',
        ], explode("\n", trim($output)));
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved('57');
    }

    /**
     * A default could be a real key. The capture covers lines written through Laravel's logger, from
     * any class and at any level the log channel accepts. A line written straight to Monolog is not seen.
     */
    #[DataProvider('refusedWithADefault')]
    public function test_no_log_line_carries_a_default_of_a_refused_field(array $rows, array $without = []): void
    {
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, '61');
        $rows = array_map(fn (array $r): array => array_diff_key(
            $this->field($r[0], ['default_value_string' => 'SENTINEL-TEXT', 'default_values_multiple' => ['SENTINEL-LIST'], ...($r[1] ?? [])]),
            array_flip($without),
        ), $rows);
        $accepted = ['info', '[Huntress] Create call for the Tactical org key field was accepted', ['name' => 'huntress_org_key']];

        foreach ([[null, []], [null, ['--write' => true]], ['57', []], ['57', ['--write' => true]]] as [$saved, $options]) {
            Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, $saved);
            $this->tactical([$this->list($rows)]);
            $this->assertStringNotContainsString('SENTINEL', $this->assertRun(1, [], $options));
        }
        $this->assertSame([], $this->everyLog);

        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, null);
        $this->tactical([$this->list([]), new Response(200, [], '"ok"'), $this->list($rows)]);
        $this->assertStringNotContainsString('SENTINEL', $this->assertRun(1, ['The field this run created is still in Tactical.'], ['--write' => true]));
        $this->assertSame([$accepted], $this->everyLog);

        // The capture does see such a line: lowest level, no prefix, value only in the context.
        Log::debug('control', ['field' => $rows[0]]);
        $this->assertCount(2, $this->everyLog);
        $this->assertStringContainsString('SENTINEL', json_encode($this->everyLog[1]));
    }

    public static function refusedWithADefault(): array
    {
        return [
            'two matches' => [[[57], [58]]],
            'no usable id' => [[[57, ['id' => '57']]]],
            'not a text field' => [[[57, ['type' => 'number']]]],
            'id 18' => [[[18]]],
            'the configured Control D id' => [[[61]]],
            'a text default' => [[[57, ['default_values_multiple' => []]]]],
            'a list default' => [[[57, ['default_value_string' => '']]]],
            'text and list defaults' => [[[57]]],
            'a key is missing' => [[[57]], ['default_value_bool']],
            'a value is unexpected' => [[[57, ['default_value_string' => ['SENTINEL-TEXT'], 'default_values_multiple' => 'SENTINEL-LIST']]]],
        ];
    }

    public function test_a_null_default_is_an_empty_default(): void
    {
        $this->tactical([$this->list([$this->field(57, ['default_value_string' => null, 'default_values_multiple' => null])])]);

        $this->assertRun(0, ['Saved field ID 57'], ['--write' => true]);
        $this->assertSaved('57');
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
        foreach ([$this->timeout('POST'), new Response(500), new Response(502), new Response(408), new Response(302), new Response(200, [], '<html></html>'), new Response(200, [], ''), new Response(200, [], '"created"')] as $answer) {
            $this->tactical([$this->list([]), $answer, $this->list([$this->field(58)])]);

            $output = $this->assertRun(1, ['may or may not exist', 'the call was not repeated', 'The next run reads the field list first'], ['--write' => true]);
            $this->assertStringNotContainsStringIgnoringCase('nothing was changed', $output);
            $this->assertSame([], $this->logged);
            $this->assertSame([self::LIST, self::CREATE], $this->requests());
            $this->assertSaved(null);
        }
    }

    public function test_a_refused_create_says_nothing_was_changed(): void
    {
        foreach ([400, 401, 403, 404, 429, 499] as $status) {
            $this->tactical([$this->list([]), new Response($status)]);

            $this->assertRun(1, ["refused to create the field (HTTP {$status})", 'Nothing was changed'], ['--write' => true]);
            $this->assertSame([self::LIST, self::CREATE], $this->requests());
            $this->assertSaved(null);
        }
        $this->assertSame([], $this->logged);
    }

    public function test_tacticals_reply_never_reaches_the_output_or_the_log(): void
    {
        $body = '{"name":["SENTINEL"]}';
        $empty = $this->list([]);
        $queues = [
            [new Response(500, [], $body)], [new Response(200, [], $body)],
            [$empty, new Response(400, [], $body)], [$empty, new Response(500, [], $body)], [$empty, new Response(200, [], $body)],
            [$empty, new Response(200, [], '"ok"'), new Response(500, [], $body)],
        ];
        foreach ($queues as $queue) {
            $this->tactical($queue);
            $output = $this->assertRun(1, [], ['--write' => true]);
            $this->assertCount(count($queue), $this->requests());
            $this->assertStringNotContainsString('SENTINEL', $output);
        }
        $this->assertStringNotContainsString('SENTINEL', json_encode($this->everyLog));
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

    /** The default messages after a create are in test_a_field_with_a_default_or_no_answer_about_one_is_refused. */
    #[DataProvider('refusedAfterCreate')]
    public function test_a_field_it_just_created_and_refuses_is_reported_as_still_in_tactical(array $rows, string $reason): void
    {
        Setting::setValue(ControlDConfig::TACTICAL_CLIENT_ORG_FIELD_SETTING, '61');
        $rows = array_map(fn (array $r): array => $this->field(...$r), $rows);
        $message = $reason.' The saved field ID was not changed.';

        $this->tactical([$this->list([]), new Response(200, [], '"ok"'), $this->list($rows)]);
        $this->assertRefusedAfterCreate($message);
        $this->assertSame([self::LIST, self::CREATE, self::LIST], $this->requests());
        $this->assertSaved(null);

        // The next run creates nothing, so the same refusal says nothing about a created field.
        $this->tactical([$this->list($rows)]);
        $output = $this->assertRun(1, [], ['--write' => true]);
        $this->assertSame(['Saved field ID now: not set', $message], explode("\n", trim($output)));
        $this->assertSame([self::LIST], $this->requests());
        $this->assertSaved(null);
    }

    public static function refusedAfterCreate(): array
    {
        return [
            'two matches' => [[[57], [58]], 'Tactical has 2 client fields named huntress_org_key.'],
            'no usable id' => [[[57, ['id' => '57']]], 'The field has no usable ID.'],
            'not a text field' => [[[57, ['type' => 'number']]], 'Field 57 is not a text field.'],
            'id 18' => [[[18]], 'Field 18 is reserved for Control D.'],
            'the configured Control D id' => [[[61]], 'Field 61 is reserved for Control D.'],
        ];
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
        $this->assertSame([['info', '[Huntress] Tactical org key field ID cleared', ['old' => '57', 'new' => null]]], $this->logged);
    }

    #[DataProvider('switches')]
    public function test_it_refuses_while_an_integration_is_off(string $key): void
    {
        Setting::setValue($key, str_starts_with($key, 'tactical_api_') ? null : '0');
        $this->tactical([$this->list([$this->field(57)])]);

        $this->assertRun(1, ['must be switched on'], ['--write' => true]);
        $this->assertSame([], $this->requests());
        $this->assertSaved(null);
    }

    public static function switches(): array
    {
        return [['huntress_enabled'], ['tactical_enabled'], ['tactical_api_url'], ['tactical_api_key']];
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

    /** The whole output of a run whose create call was accepted and whose field was then refused. */
    private function assertRefusedAfterCreate(string $message): void
    {
        $output = $this->assertRun(1, [], ['--write' => true]);
        $this->assertSame([
            'Saved field ID now: not set',
            'Tactical accepted the create call for the client text field huntress_org_key.',
            $message.' The field this run created is still in Tactical. This command does not delete it.',
        ], explode("\n", trim($output)));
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
        return array_merge(['id' => $id, 'name' => 'huntress_org_key', 'model' => 'client', 'type' => 'text', 'options' => [], 'default_value_string' => '', 'default_value_bool' => false, 'default_values_multiple' => []], $overrides);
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
