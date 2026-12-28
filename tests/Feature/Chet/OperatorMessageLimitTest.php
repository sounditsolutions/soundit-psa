<?php

namespace Tests\Feature\Chet;

use App\Models\McpAuditLog;
use App\Services\EmailService;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingWikiRedactor;
use Tests\TestCase;

/**
 * An outbound operator message over 16,000 characters is not given to the redactor: not by the
 * post, and not by the audit row of the call. Only the `message` argument of post_to_operator,
 * sent as text, is covered here. All values are synthetic.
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

    /** @param  list<string>  $tools */
    private function callTool(array $tools, string $category, string $message): McpAuditLog
    {
        $token = McpConfig::rotateStaffToken(allowedTools: $tools, label: 'synthetic-limit');
        $this->redactor->taken();
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'post_to_operator', 'arguments' => ['category' => $category, 'message' => $message]],
        ])->assertOk();

        return McpAuditLog::where('tool_name', 'post_to_operator')->sole();
    }
}
