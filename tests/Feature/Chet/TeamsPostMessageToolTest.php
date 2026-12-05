<?php

namespace Tests\Feature\Chet;

use App\Models\Client;
use App\Models\Setting;
use App\Models\TeamsPersona;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Agent\Escalation\OperatorDelivery;
use App\Services\Chet\OperatorBridgeToolExecutor;
use App\Services\Chet\TeamsMarkdownPolicy;
use App\Services\EmailService;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Support\McpConfig;
use App\Support\TeamsPersonaConfig;
use App\Support\TechnicianConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * teams_post_message (card 5sALzgSC) at the REAL production config:
 * teams_bot_enabled=0, zero personas, teams_chet_routing_enabled=1.
 * Bot Framework is faked at the HTTP layer, so assertions read the activity
 * exactly as it would leave the box. All message text is synthetic.
 */
class TeamsPostMessageToolTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICE_URL = 'https://smba.trafficmanager.net/amer/';

    private string $token;

    private User $operator;

    /** @var array<int, array<string, mixed>> */
    private array $activities = [];

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '1');
        Setting::setValue('teams_bot_app_id', 'bot-app-id');
        Setting::setValue('teams_bot_tenant_id', 'tenant-1');
        Setting::setEncrypted('teams_bot_client_secret', 'synthetic-secret');
        Setting::setValue('teams_chet_conversation_id', '19:operator-chat@thread.v2');
        Setting::setValue('teams_escalation_conversation_id', '19:day-to-day@thread.v2');
        Setting::setValue('teams_escalation_service_url', self::SERVICE_URL);

        $this->operator = User::factory()->create(['name' => 'Op Erator', 'email' => 'operator@example.test', 'microsoft_id' => 'oid-operator']);
        Setting::setValue('technician_escalation_judgment_user', (string) $this->operator->id);

        $this->token = McpConfig::rotateStaffToken(allowedTools: ['teams_post_message', 'post_to_operator'], label: 'chet');

        $this->activities = [];
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'bf-token', 'expires_in' => 3600]);
            }
            if (str_contains($request->url(), '/members/')) {
                return Http::response(['id' => '29:member-operator', 'name' => 'Op Erator']);
            }
            if (str_ends_with($request->url(), '/activities')) {
                $this->activities[] = ['url' => $request->url(), 'body' => $request->data()];

                return Http::response(['id' => '1727740000000'], 201);
            }

            return Http::response([], 404);
        });

        Mail::fake();
        // OperatorDelivery's email leg is EmailService::sendNew (Graph sendMail), not
        // Laravel Mail, so both are pinned: neither may be reached.
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->never());
        $this->mock(TeamsNotifier::class, fn (MockInterface $m) => $m->shouldReceive('post')->never());
    }

    private function postTool(array $args, ?string $token = null): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'teams_post_message', 'arguments' => $args],
            ]);
    }

    private function decoded(TestResponse $r): array
    {
        $r->assertOk();

        return json_decode((string) $r->json('result.content.0.text'), true) ?? [];
    }

    private function onlyActivity(): array
    {
        $this->assertCount(1, $this->activities, 'exactly one Teams activity');

        return $this->activities[0]['body'];
    }

    public function test_markdown_list_link_and_blank_line_reach_the_teams_payload_verbatim(): void
    {
        $body = "Done with the synthetic printer check.\n\n- **step one** (ok)\n- step_two `code`\n\nDetails: [the runbook](https://example.test/runbook)";

        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => $body]));

        $this->assertTrue($out['posted']);
        $this->assertSame('1727740000000', $out['remote_message_id']);
        $activity = $this->onlyActivity();
        $this->assertSame($body, $activity['text']);
        $this->assertStringContainsString("\n\n- **step one** (ok)\n", $activity['text']);
        $this->assertStringContainsString('[the runbook](https://example.test/runbook)', $activity['text']);
        $this->assertSame('markdown', $activity['textFormat']);
        $this->assertStringContainsString(rawurlencode('19:operator-chat@thread.v2'), $this->activities[0]['url']);
    }

    public function test_no_email_is_dispatched_and_no_category_prefix_is_added(): void
    {
        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => 'Plain synthetic update.']));

        $this->assertTrue($out['posted']);
        $this->assertSame('Plain synthetic update.', $this->onlyActivity()['text']);
        foreach (['Escalation', 'Steer request', 'Daily report', 'Reply'] as $label) {
            $this->assertStringNotContainsString($label, $this->onlyActivity()['text']);
        }
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_mention_is_off_by_default(): void
    {
        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => 'No ping please.']));

        $this->assertFalse($out['mentioned']);
        $activity = $this->onlyActivity();
        $this->assertArrayNotHasKey('entities', $activity);
        $this->assertStringNotContainsString('<at>', $activity['text']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/members/'));
    }

    public function test_mention_true_mentions_the_operator_with_a_server_built_entity(): void
    {
        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => 'Need eyes.', 'mention' => true]));

        $this->assertTrue($out['mentioned']);
        $activity = $this->onlyActivity();
        $this->assertSame('<at>Op Erator</at> Need eyes.', $activity['text']);
        $this->assertSame([[
            'type' => 'mention',
            'mentioned' => ['id' => '29:member-operator', 'name' => 'Op Erator'],
            'text' => '<at>Op Erator</at>',
        ]], $activity['entities']);
    }

    public function test_scanner_flagged_body_is_posted_with_only_the_policy_neutralization(): void
    {
        // Card 2197PDm2: no outbound output scan. The body is posted, with only the
        // unchanged markdown neutralization applied.
        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "Status: <b>down</b>\n\npassword: synthetic-fixture-value"]));

        $this->assertFalse($out['text_withheld']);
        $this->assertSame([], $out['scan_classes']);
        $this->assertSame("Status: \u{FF1C}b>down\u{FF1C}/b>\n\npassword: synthetic-fixture-value", $this->onlyActivity()['text']);
        $this->assertSame(['html_tags' => 2, 'images' => 0, 'links' => 0], $out['markdown_neutralized']);
    }

    public function test_the_sent_text_is_returned_unscanned(): void
    {
        $delivery = app(OperatorDelivery::class);

        $flagged = $delivery->scanMessageWithMeta('Plain synthetic update.', sent: 'password: synthetic-fixture-value');
        $this->assertFalse($flagged['meta']->withheld);
        $this->assertSame('password: synthetic-fixture-value', $flagged['text']);

        $clean = $delivery->scanMessageWithMeta('a <b>', sent: "a \u{FF1C}b>");
        $this->assertFalse($clean['meta']->withheld);
        $this->assertSame("a \u{FF1C}b>", $clean['text']);
    }

    public function test_neutralization_never_reassembles_text_the_scan_passed(): void
    {
        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => 'password[](ftp:x): synthetic-fixture-value']));

        $this->assertFalse($out['text_withheld']);
        $this->assertSame("password[]\u{FF08}ftp:x): synthetic-fixture-value", $this->onlyActivity()['text']);
        $this->assertSame(1, $out['markdown_neutralized']['links']);
    }

    /**
     * Review round 1: link text with nested/escaped brackets or a line break,
     * reference and shortcut images, definitions inside containers or with the
     * target on the next line, and prose that only looks like a definition.
     * The expected text is exact: only the one neutralized character changes.
     */
    public function test_policy_neutralizes_every_link_and_image_form_without_losing_text(): void
    {
        $lt = TeamsMarkdownPolicy::FULLWIDTH_LT;
        $lp = TeamsMarkdownPolicy::FULLWIDTH_LPAREN;
        $colon = TeamsMarkdownPolicy::FULLWIDTH_COLON;
        // Kept: http(s) targets, including after one line break, and bare comparisons.
        $kept = "[ok](\nhttps://example.test/) [up]( HTTPS://example.test/a 't')\n\n[2]: https://example.test/b if x<5 or a < b";
        $cases = [
            ["![s][1]\n\n[1]: https://example.test/p.png", "[s][1]\n\n[1]: https://example.test/p.png", [0, 1, 0]],
            ['![1]', '[1]', [0, 1, 0]],
            ['![a [b] c](https://example.test/p.png)', '[a [b] c](https://example.test/p.png)', [0, 1, 0]],
            ["![a\nb](https://example.test/p.png)", "[a\nb](https://example.test/p.png)", [0, 1, 0]],
            // Review round 1: a run of '!' is dropped whole, so removing one cannot expose another.
            ['!![s](https://example.test/p.png)', '[s](https://example.test/p.png)', [0, 1, 0]],
            ["!!![x][1]\n\n[1]: https://example.test/p.png", "[x][1]\n\n[1]: https://example.test/p.png", [0, 1, 0]],
            ['Done!! [ok](https://example.test/)', 'Done!! [ok](https://example.test/)', [0, 0, 0]],
            ['[a [b] c](file://host.example/share)', "[a [b] c]{$lp}file://host.example/share)", [0, 0, 1]],
            ['[a\\]b](msteams:/l/chat/0/0?users=x)', "[a\\]b]{$lp}msteams:/l/chat/0/0?users=x)", [0, 0, 1]],
            ["[click\nhere](tel:+15550100)", "[click\nhere]{$lp}tel:+15550100)", [0, 0, 1]],
            ["[x](javascript:y 't\nu')", "[x]{$lp}javascript:y 't\nu')", [0, 0, 1]],
            ["See [doc][1]\n\n> [1]: file://host.example/x", "See [doc][1]\n\n> [1]{$colon} file://host.example/x", [0, 0, 1]],
            ['- [1]: javascript:alert(1)', "- [1]{$colon} javascript:alert(1)", [0, 0, 1]],
            ["[1]:\n   javascript:alert(1)", "[1]{$colon}\n   javascript:alert(1)", [0, 0, 1]],
            ['[a\\]b]: data:text/html,x', "[a\\]b]{$colon} data:text/html,x", [0, 0, 1]],
            ['[Status]: done, rebooted the spooler', "[Status]{$colon} done, rebooted the spooler", [0, 0, 1]],
            ['[note](see below)', "[note]{$lp}see below)", [0, 0, 1]],
            ["[two](\n\nhttps://example.test/)", "[two]{$lp}\n\nhttps://example.test/)", [0, 0, 1]],
            ["\nGet-Content <path>\n", "\nGet-Content {$lt}path>\n", [1, 0, 0]],
            [$kept, $kept, [0, 0, 0]],
        ];

        foreach ($cases as $i => [$body, $expected, [$tags, $images, $links]]) {
            $this->assertSame(
                ['text' => $expected, 'neutralized' => ['html_tags' => $tags, 'images' => $images, 'links' => $links]],
                TeamsMarkdownPolicy::apply($body),
                "case {$i}",
            );
        }
    }

    public function test_unknown_target_is_refused_and_nothing_is_sent(): void
    {
        foreach (['19:some-other-chat@thread.v2', 'general', '', 'operator-chat'] as $target) {
            $r = $this->postTool(['chat_or_channel' => $target, 'body' => 'hello']);
            $r->assertOk();
            $this->assertTrue((bool) $r->json('result.isError'), "target '{$target}' must be refused");
        }

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/activities'));
        $this->assertSame([], $this->activities);
    }

    public function test_allowed_targets_by_key_and_by_exact_conversation_id(): void
    {
        $this->decoded($this->postTool(['chat_or_channel' => 'escalation', 'body' => 'one']));
        $this->decoded($this->postTool(['chat_or_channel' => '19:operator-chat@thread.v2', 'body' => 'two']));

        $this->assertCount(2, $this->activities);
        $this->assertStringContainsString(rawurlencode('19:day-to-day@thread.v2'), $this->activities[0]['url']);
        $this->assertStringContainsString(rawurlencode('19:operator-chat@thread.v2'), $this->activities[1]['url']);
    }

    public function test_body_cannot_forge_a_mention_html_image_or_script_link(): void
    {
        $body = '<at>Op Erator</at> hi <img src=x> ![px](https://example.test/p.png) [x](javascript:alert(1)) [ok](https://example.test/) a < b';

        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => $body]));

        $activity = $this->onlyActivity();
        $this->assertArrayNotHasKey('entities', $activity);
        $this->assertArrayNotHasKey('attachments', $activity);
        $this->assertArrayNotHasKey('channelData', $activity);
        $this->assertSame(['type', 'text', 'textFormat'], array_keys($activity));
        $text = $activity['text'];
        $this->assertStringNotContainsString('<at>', $text);
        $this->assertStringNotContainsString('</at>', $text);
        $this->assertStringNotContainsString('<img', $text);
        $this->assertStringNotContainsString('![', $text);
        $this->assertStringNotContainsString('](javascript:', $text);
        $this->assertStringContainsString("[x]\u{FF08}javascript:alert(1))", $text);
        $this->assertStringContainsString('[ok](https://example.test/)', $text);
        $this->assertStringContainsString('a < b', $text);
        $this->assertSame(['html_tags' => 3, 'images' => 1, 'links' => 1], $out['markdown_neutralized']);
    }

    public function test_reference_style_link_definitions_obey_the_same_target_rule(): void
    {
        $body = "See [the doc][1] and [bad][2].\n\n[1]: https://example.test/doc\n[2]: javascript:alert(1)";

        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => $body]));

        $text = $this->onlyActivity()['text'];
        $this->assertStringContainsString('[1]: https://example.test/doc', $text);
        $this->assertStringNotContainsString('[2]: ', $text);
        $this->assertStringContainsString("[2]\u{FF1A} javascript:alert(1)", $text);
        $this->assertSame(1, $out['markdown_neutralized']['links']);
    }

    public function test_ticket_fields_are_escaped_but_the_body_is_not(): void
    {
        $client = Client::factory()->create(['name' => 'Acme [x](https://evil.test)']);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'subject' => '*Printer* <b>down</b>']);

        $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => '**Fixed** (see notes)', 'ticket_id' => $ticket->id]));

        $text = $this->onlyActivity()['text'];
        $this->assertStringStartsWith('**Fixed** (see notes)', $text);
        $this->assertStringEndsWith("\n\nTicket #{$ticket->id} (Acme x https://evil.test - Printer b down /b)", $text);
    }

    public function test_tool_is_not_callable_without_an_explicit_grant(): void
    {
        $legacy = McpConfig::rotateStaffToken();
        $r = $this->postTool(['chat_or_channel' => 'operator', 'body' => 'hi'], $legacy);
        $r->assertOk();
        $this->assertTrue((bool) $r->json('result.isError'));
        $this->assertSame([], $this->activities);
    }

    /**
     * Issue #8627: the trailing sign-off is removed inside the executor, so these
     * go through the MCP endpoint. No persona is configured here, so the name
     * stripped is the global actor name, read rather than hard-coded.
     */
    public function test_trailing_sign_off_is_removed_from_the_sent_activity(): void
    {
        $name = TechnicianConfig::aiActorName();

        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "Hello there\n-- {$name}"]));

        $this->assertTrue($out['posted']);
        $this->assertSame('Hello there', $this->onlyActivity()['text']);
        // The result carries no text field; its character count is of the text after the sign-off is removed.
        $this->assertSame(mb_strlen('Hello there'), $out['text_total_chars']);
    }

    /**
     * TrimStrings trims this body before the executor sees it, so this checks only
     * the end-to-end result; it cannot tell whether the executor trims first.
     * test_executor_trims_before_it_removes_the_sign_off pins that order.
     */
    public function test_untrimmed_body_through_the_endpoint_loses_its_sign_off(): void
    {
        $name = TechnicianConfig::aiActorName();

        $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "  \n Hello there\n-- {$name}\n  "]));

        $this->assertSame('Hello there', $this->onlyActivity()['text']);
    }

    public function test_a_body_that_is_only_the_sign_off_keeps_it(): void
    {
        $name = TechnicianConfig::aiActorName();

        // The second body has surrounding whitespace. TrimStrings removes it before
        // the executor runs, so through the endpoint it checks only that the kept
        // sign-off is sent trimmed; the executor's own trim order is pinned by
        // test_executor_trims_before_it_removes_the_sign_off.
        foreach (["-- {$name}", "  \n-- {$name}\n "] as $body) {
            $this->activities = [];
            $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => $body]));

            $this->assertSame("-- {$name}", $this->onlyActivity()['text'], json_encode($body));
        }
    }

    /**
     * The HTTP kernel's TrimStrings middleware trims the JSON body's strings before
     * the executor runs, so through the endpoint the executor's own trim cannot be
     * seen. These bodies go to the executor directly to pin trim-then-strip there.
     */
    public function test_executor_trims_before_it_removes_the_sign_off(): void
    {
        $name = TechnicianConfig::aiActorName();
        $cases = [
            "  \n Hello there\n-- {$name}\n  " => 'Hello there',
            "  \n-- {$name}\n " => "-- {$name}",
        ];

        foreach ($cases as $body => $expected) {
            $this->activities = [];
            $out = app(OperatorBridgeToolExecutor::class)->execute('teams_post_message', ['chat_or_channel' => 'operator', 'body' => $body]);

            $this->assertTrue($out['posted'], json_encode($body));
            $this->assertSame($expected, $this->onlyActivity()['text'], json_encode($body));
        }
    }

    /**
     * Issue #8627 r1: with an active persona token the sign-off removed is the
     * persona's display_name, not the global actor name. The name differs from
     * aiActorName() and carries regex metacharacters, so the test also fails if
     * the name is put into the pattern unquoted. Synthetic persona and token.
     */
    private function personaToken(): array
    {
        // TeamsPersonaConfig memoizes enabled() in a static that RefreshDatabase does not reset.
        TeamsPersonaConfig::flush();
        $token = McpConfig::rotateStaffToken(allowedTools: ['teams_post_message'], label: 'gus-mcp');
        $persona = TeamsPersona::create([
            'persona_key' => 'gus',
            'display_name' => 'Gus (AI)',
            'bot_app_id' => 'persona-app-id',
            'tenant_id' => 'persona-tenant-id',
            'bot_client_secret' => 'persona-secret',
            'enabled' => true,
            'mcp_token_label' => 'gus-mcp',
            'conversation_refs' => [
                'conversation_id' => '19:gus-chat@thread.v2',
                'service_url' => self::SERVICE_URL,
            ],
        ]);
        TeamsPersonaConfig::flush();

        $this->assertSame($persona->id, TeamsPersonaConfig::byTokenLabel('gus-mcp')?->id, 'the persona is active for its token');
        $this->assertNotSame(TechnicianConfig::aiActorName(), $persona->display_name);

        return [$token, $persona->display_name];
    }

    public function test_a_persona_token_removes_the_persona_sign_off(): void
    {
        [$token, $name] = $this->personaToken();

        try {
            $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "Hello there\n-- {$name}"], $token));

            $this->assertTrue($out['posted']);
            $activity = $this->onlyActivity();
            $this->assertSame('Hello there', $activity['text']);
            $this->assertStringContainsString(rawurlencode('19:gus-chat@thread.v2'), $this->activities[0]['url']);
        } finally {
            TeamsPersonaConfig::flush();
        }
    }

    public function test_a_persona_token_keeps_the_global_name_sign_off(): void
    {
        [$token] = $this->personaToken();
        $global = TechnicianConfig::aiActorName();

        try {
            $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "Hello there\n-- {$global}"], $token));

            $this->assertTrue($out['posted']);
            $activity = $this->onlyActivity();
            $this->assertSame("Hello there\n-- {$global}", $activity['text']);
            $this->assertStringContainsString(rawurlencode('19:gus-chat@thread.v2'), $this->activities[0]['url']);
        } finally {
            TeamsPersonaConfig::flush();
        }
    }

    public function test_a_sign_off_on_the_same_line_as_text_is_kept(): void
    {
        $name = TechnicianConfig::aiActorName();

        $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "Hello -- {$name}"]));

        $this->assertSame("Hello -- {$name}", $this->onlyActivity()['text']);
    }

    /**
     * Issue #8625 (and #8628 review diff:3): removal cases of the sign-off strip
     * (em dash, trailing period or exclamation, case, stacked, CRLF), through the
     * executor, so the activity sent is what is checked. The bodies
     * go to the executor directly, skipping the HTTP layer; the executor trims
     * each body itself before removing the sign-off, as on the endpoint path.
     */
    public function test_executor_removes_every_form_of_trailing_sign_off(): void
    {
        $name = TechnicianConfig::aiActorName();
        $upper = mb_strtoupper($name);
        $lower = mb_strtolower($name);
        $cases = [
            'em dash' => "Hello there\n— {$name}",
            'em dash, no space' => "Hello there\n—{$name}",
            'trailing period' => "Hello there\n-- {$name}.",
            'trailing exclamation' => "Hello there\n-- {$name}!",
            'upper case' => "Hello there\n-- {$upper}",
            'lower case' => "Hello there\n-- {$lower}",
            'stacked' => "Hello there\n\n-- {$name}\n— {$upper}!\n-- {$lower}.",
            'CRLF' => "Hello there\r\n-- {$name}\r\n",
            'CRLF stacked' => "Hello there\r\n\r\n-- {$name}\r\n— {$name}.",
        ];

        foreach ($cases as $label => $body) {
            $this->activities = [];
            $out = app(OperatorBridgeToolExecutor::class)->execute('teams_post_message', ['chat_or_channel' => 'operator', 'body' => $body]);

            $this->assertTrue($out['posted'], $label);
            $this->assertSame('Hello there', $this->onlyActivity()['text'], $label);
        }
    }

    /**
     * Issue #8625: the old pattern gave up on a long run of line breaks between
     * pieces of text, and the sign-off was posted. Through the real endpoint.
     */
    public function test_a_long_run_of_line_breaks_through_the_endpoint_still_loses_its_sign_off(): void
    {
        $name = TechnicianConfig::aiActorName();
        $text = 'Hello'.str_repeat("\n", 500).'there';

        $out = $this->decoded($this->postTool(['chat_or_channel' => 'operator', 'body' => "{$text}\n-- {$name}"]));

        $this->assertTrue($out['posted']);
        $this->assertSame($text, $this->onlyActivity()['text']);
    }

    public function test_post_to_operator_still_emails_and_prefixes(): void
    {
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->once()->andReturnNull());

        $r = $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'post_to_operator', 'arguments' => ['category' => 'escalation', 'message' => 'Urgent synthetic thing']],
        ]);
        $r->assertOk();

        $this->assertStringContainsString('Escalation: Urgent synthetic thing', $this->onlyActivity()['text']);
    }
}
