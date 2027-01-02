<?php

namespace Tests\Feature\Chet;

use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Services\EmailService;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingWikiRedactor;
use Tests\TestCase;

/**
 * An outbound message over 16,000 characters is not given to the redactor: not by the post, and
 * not by the audit row of a post_to_operator or teams_post_message call, wherever in its arguments
 * the text stands. The row keeps its length. All values are synthetic.
 */
class OperatorMessageLimitTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = 16000;

    private RecordingWikiRedactor $redactor;

    /** @var list<string> */
    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->redactor = new RecordingWikiRedactor;
        $this->app->instance(WikiRedactor::class, $this->redactor);
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->andReturnNull());
        $this->mock(TeamsNotifier::class, fn (MockInterface $m) => $m->shouldReceive('post')->andReturnUsing(function (string $subject, string $body): bool {
            $this->posts[] = $body;

            return true;
        }));
    }

    /** @return array<string, array{list<string>, string, string, int}> */
    public static function calls(): array
    {
        return [
            'posted' => [['post_to_operator'], 'reply', 'success', 2],
            'refused for its category' => [['post_to_operator'], 'nothing', 'error', 0],
            'refused for the token' => [['poll_operator_messages'], 'reply', 'error', 0],
        ];
    }

    /** @param  list<string>  $tools */
    #[DataProvider('calls')]
    public function test_a_message_over_the_limit_is_never_given_to_the_redactor(array $tools, string $category, string $status, int $posts): void
    {
        $message = RecordingWikiRedactor::text(20000);

        $audit = $this->callTool($tools, $category, $message);

        $this->assertSame($status, $audit->status);
        $this->assertCount($posts, $this->posts);
        // The category is given; the message is not.
        $this->assertSame(['redact' => [RecordingWikiRedactor::mark($category)]], $this->redactor->taken());
        $this->assertEquals(['category' => $category, 'message' => '[message detail withheld - too long to check]', 'message_length' => 20000], $audit->arguments);
    }

    /** @param  list<string>  $tools */
    #[DataProvider('calls')]
    public function test_a_message_of_16000_characters_and_more_bytes_is_at_the_limit_and_is_given(array $tools, string $category, string $status, int $posts): void
    {
        $message = RecordingWikiRedactor::text(self::LIMIT);
        $this->assertSame(self::LIMIT, mb_strlen($message));
        $this->assertGreaterThan(self::LIMIT, strlen($message));

        $audit = $this->callTool($tools, $category, $message);

        $this->assertSame($status, $audit->status);
        $this->assertArrayNotHasKey('message_length', $audit->arguments);
        $taken = $this->redactor->taken();
        $whole = RecordingWikiRedactor::mark($message);
        $this->assertContains($whole, $taken['redact']);
        $this->assertContains($whole, $taken['failsWithoutScriptRules']);
        // The check of the redacted copy cuts at 6,000.
        $this->assertSame(self::LIMIT, max(array_column([...$taken['redact'], ...$taken['scanInjectionAndMarkers'], ...$taken['failsWithoutScriptRules']], 0)));
    }

    /** @return array<string, array{string, array<string, mixed>, array<string, mixed>, string}> */
    public static function longTextsInRefusedCalls(): array
    {
        $long = RecordingWikiRedactor::text(20000);
        $withheld = '[message detail withheld - too long to check]';

        return [
            'body over its own limit' => ['teams_post_message', ['chat_or_channel' => 'operator', 'body' => $long], ['chat_or_channel' => 'operator', 'body' => $withheld, 'body_length' => 20000], 'body exceeds 12000 characters'],
            'body for an unknown target' => ['teams_post_message', ['chat_or_channel' => 'nowhere', 'body' => $long], ['chat_or_channel' => 'nowhere', 'body' => $withheld, 'body_length' => 20000], 'not an allowed Teams target'],
            'text as the target' => ['teams_post_message', ['chat_or_channel' => $long, 'body' => 'hi'], ['chat_or_channel' => $withheld, 'chat_or_channel_length' => 20000, 'body' => 'hi'], 'not an allowed Teams target'],
            'body under a wrong name' => ['teams_post_message', ['chat_or_channel' => 'operator', 'text' => $long], ['chat_or_channel' => 'operator', 'text' => $withheld, 'text_length' => 20000], 'Unsupported MCP argument(s): text'],
            'body in a list' => ['teams_post_message', ['chat_or_channel' => 'operator', 'body' => [$long]], ['chat_or_channel' => 'operator', 'body' => $withheld, 'body_length' => 20000], 'body is required'],
            'teams tool with a wrong capital' => ['Teams_post_message', ['chat_or_channel' => 'operator', 'body' => $long], ['chat_or_channel' => 'operator', 'body' => $withheld, 'body_length' => 20000], 'Tool not allowed'],
            'message under a wrong name' => ['post_to_operator', ['category' => 'reply', 'text' => $long], ['category' => 'reply', 'text' => $withheld, 'text_length' => 20000], 'Unsupported MCP argument(s): text'],
            'message as the category' => ['post_to_operator', ['category' => $long, 'message' => 'hi'], ['category' => $withheld, 'category_length' => 20000, 'message' => 'hi'], 'category'],
            'message in a list' => ['post_to_operator', ['category' => 'reply', 'message' => [$long]], ['category' => 'reply', 'message' => $withheld, 'message_length' => 20000], 'Array to string conversion'],
            // 4 and 5 are the names, which are counted with the texts under them.
            'message in an object in a list' => ['post_to_operator', ['category' => 'reply', 'message' => [['body' => ['parts' => $long]]]], ['category' => 'reply', 'message' => $withheld, 'message_length' => 20009], 'Array to string conversion'],
            'message in pieces under the limit' => ['post_to_operator', ['category' => 'reply', 'message' => [RecordingWikiRedactor::text(8000), RecordingWikiRedactor::text(8001)]], ['category' => 'reply', 'message' => $withheld, 'message_length' => 16001], 'Array to string conversion'],
            'text as the name of an entry' => ['post_to_operator', ['category' => 'reply', 'message' => [$long => 'hi']], ['category' => 'reply', 'message' => $withheld, 'message_length' => 20002], 'Array to string conversion'],
            'text as the name of an argument' => ['post_to_operator', ['category' => 'reply', $long => 'hi'], ['category' => 'reply', 'argument_with_a_long_name' => $withheld, 'argument_with_a_long_name_length' => 20002], 'Unsupported MCP argument(s): '],
            'text as the names of two arguments' => ['post_to_operator', ['category' => 'reply', $long => 'hi', 'x'.$long => 'hey'], ['category' => 'reply', 'argument_with_a_long_name' => $withheld, 'argument_with_a_long_name_length' => 20002, 'argument_with_a_long_name_2' => $withheld, 'argument_with_a_long_name_2_length' => 20004], 'Unsupported MCP argument(s): '],
            'text as a name beside an argument with the name used for it' => ['post_to_operator', ['category' => 'reply', $long => 'hi', 'argument_with_a_long_name' => 'short'], ['category' => 'reply', 'argument_with_a_long_name' => 'short', 'argument_with_a_long_name_2' => $withheld, 'argument_with_a_long_name_2_length' => 20002], 'Unsupported MCP argument(s): '],
            'text as a name beside an argument with the name used for its length' => ['post_to_operator', ['category' => 'reply', $long => 'hi', 'argument_with_a_long_name_length' => 'note'], ['category' => 'reply', 'argument_with_a_long_name_length' => 'note', 'argument_with_a_long_name_2' => $withheld, 'argument_with_a_long_name_2_length' => 20002], 'Unsupported MCP argument(s): '],
            'operator tool with a wrong capital' => ['Post_To_Operator', ['category' => 'reply', 'message' => $long], ['category' => 'reply', 'message' => $withheld, 'message_length' => 20000], 'Tool not allowed'],
            // The length of the first one takes the place of the fixed text of the second one.
            'two long texts, one named as the length of the other' => ['teams_post_message', ['chat_or_channel' => 'operator', 'body' => $long, 'body_length' => $long.'x'], ['chat_or_channel' => 'operator', 'body' => $withheld, 'body_length' => 20000, 'body_length_length' => 20001], 'Unsupported MCP argument(s): body_length'],
            'a name of 16000 characters keeps its place' => ['post_to_operator', ['category' => 'reply', str_repeat('n', 16000) => $long], ['category' => 'reply', str_repeat('n', 16000) => $withheld, str_repeat('n', 16000).'_length' => 20000], 'Unsupported MCP argument(s): '],
            'a name of 16000 characters and more bytes keeps its place' => ['post_to_operator', ['category' => 'reply', str_repeat("\u{e9}", 16000) => $long], ['category' => 'reply', str_repeat("\u{e9}", 16000) => $withheld, str_repeat("\u{e9}", 16000).'_length' => 20000], 'Unsupported MCP argument(s): '],
            'a length sent by the caller' => ['teams_post_message', ['chat_or_channel' => 'operator', 'body' => $long, 'body_length' => 5], ['chat_or_channel' => 'operator', 'body' => $withheld, 'body_length' => 20000], 'Unsupported MCP argument(s): body_length'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $kept
     */
    #[DataProvider('longTextsInRefusedCalls')]
    public function test_a_long_text_anywhere_in_a_refused_call_is_only_measured(string $tool, array $arguments, array $kept, string $refusal): void
    {
        $this->teamsTarget();
        $logged = [];
        Log::listen(function (MessageLogged $line) use (&$logged): void {
            $logged[] = $line->message.json_encode($line->context, JSON_UNESCAPED_UNICODE);
        });

        $audit = $this->callWith(['post_to_operator', 'teams_post_message'], $tool, $arguments);

        // 100, not the limit: a piece of the text would be a text of its own. Names and short values are given.
        $this->assertSame([], $this->redactor->taken(100));
        $this->assertEquals($kept, $audit->arguments);
        $this->assertSame(['error', 'mcp-staff:synthetic-limit'], [$audit->status, $audit->actor_label]);
        $this->assertStringContainsString($refusal, $audit->error_message);
        // The refusal of an unknown argument repeats its name, cut to 1,000 characters.
        if (! isset($kept['argument_with_a_long_name']) && ! isset($kept['argument_with_a_long_name_2'])) {
            $this->assertStringNotContainsString('pin is now', $audit->error_message);
        }
        $this->assertSame([], array_values(array_filter($logged, fn (string $line): bool => str_contains($line, 'pin is now'))));
        $this->assertSame([], $this->posts);
        Http::assertNothingSent();
    }

    public function test_a_list_of_16000_characters_is_at_the_limit_and_is_given(): void
    {
        $audit = $this->callWith(['post_to_operator'], 'post_to_operator', ['category' => 'reply', 'message' => [RecordingWikiRedactor::text(8000), RecordingWikiRedactor::text(8000)]]);

        $this->assertSame([8000, 8000], array_column($this->redactor->taken(100)['redact'], 0));
        $this->assertSame(['category', 'message'], array_keys($audit->arguments));
        $this->assertCount(2, $audit->arguments['message']);
    }

    public function test_a_posted_teams_message_of_12000_characters_is_given_once_and_only_for_the_audit_row(): void
    {
        $this->teamsTarget();
        $body = RecordingWikiRedactor::text(12000);

        $audit = $this->callWith(['teams_post_message'], 'teams_post_message', ['chat_or_channel' => 'operator', 'body' => $body]);

        $taken = $this->redactor->taken(100);
        $this->assertSame([RecordingWikiRedactor::mark($body)], $taken['redact']);
        $this->assertSame(12000, max(array_column(array_merge(...array_values($taken)), 0)));
        $this->assertSame('success', $audit->status);
        // The row holds the redacted text, so the one redact() was the audit row's.
        $this->assertEquals(['chat_or_channel' => 'operator', 'body' => (new WikiRedactor)->redact($body)], $audit->arguments);
        $this->assertNotSame($body, $audit->arguments['body']);
        $sent = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/activities'));
        $this->assertCount(1, $sent);
        $this->assertSame(hash('sha256', $body), hash('sha256', $sent->first()[0]['text']));
    }

    private function teamsTarget(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'synthetic', 'expires_in' => 3600]),
            'smba.trafficmanager.net/*' => Http::response(['id' => '1'], 201),
        ]);
        foreach (['teams_chet_routing_enabled' => '1', 'teams_bot_app_id' => 'app', 'teams_bot_tenant_id' => 'tenant', 'teams_chet_conversation_id' => '19:operator@thread.v2', 'teams_escalation_service_url' => 'https://smba.trafficmanager.net/amer/'] as $name => $value) {
            Setting::setValue($name, $value);
        }
        Setting::setEncrypted('teams_bot_client_secret', 'synthetic');
    }

    /** @param  list<string>  $tools */
    private function callTool(array $tools, string $category, string $message): McpAuditLog
    {
        return $this->callWith($tools, 'post_to_operator', ['category' => $category, 'message' => $message]);
    }

    /**
     * @param  list<string>  $tools
     * @param  array<string, mixed>  $arguments
     */
    private function callWith(array $tools, string $tool, array $arguments): McpAuditLog
    {
        $token = McpConfig::rotateStaffToken(allowedTools: $tools, label: 'synthetic-limit');
        $this->redactor->taken();
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk();

        return McpAuditLog::where('tool_name', $tool)->sole();
    }
}
