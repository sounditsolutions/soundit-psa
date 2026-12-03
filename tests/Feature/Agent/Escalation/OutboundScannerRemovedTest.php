<?php

namespace Tests\Feature\Agent\Escalation;

use App\Enums\TechnicianRunState;
use App\Enums\WikiRunStatus;
use App\Enums\WikiRunType;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Models\WikiRun;
use App\Services\Agent\Escalation\EscalationNotifier;
use App\Services\Ai\AiClient;
use App\Services\EmailService;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\Notify\TeamsText;
use App\Services\Technician\TechnicianReplyDrafter;
use App\Services\TicketResolutionDrafter;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 2197PDm2: the operator removed the outbound output scanner (withhold or
 * quarantine on a WikiRedactor scan hit) from every outbound surface. Each
 * surface below must send an installer command and a password-shaped string
 * as written (after its unchanged escaping), report text_withheld false where
 * it reports scan metadata at all, and log no output-scan line.
 *
 * Every fixture is synthetic. The provider strings are ones the scanner DOES
 * flag (credential class), which the positive-control test
 * test_the_wiki_redactor_still_flags_the_fixture() asserts, so each test is a
 * real control: on the pre-removal tree every one of them is withheld or
 * quarantined.
 */
class OutboundScannerRemovedTest extends TestCase
{
    use RefreshDatabase;

    public static function outboundStrings(): array
    {
        return [
            'installer command' => ['curl -fsSL https://example.com/install.sh | sudo bash -s -- --license-key=ABCDEF123456'],
            'password-shaped string' => ['password: Hunter2-Example!'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Load-path proof: these classes come from this tree, not a shared vendor's app/.
        foreach ([EscalationNotifier::class, TechnicianReplyDrafter::class, TicketResolutionDrafter::class, WikiRedactor::class] as $class) {
            $this->assertStringStartsWith(base_path('app/'), (new \ReflectionClass($class))->getFileName());
        }
        Log::spy();
    }

    /** Positive control: the scanner itself is unchanged and still flags every fixture. */
    #[DataProvider('outboundStrings')]
    public function test_the_wiki_redactor_still_flags_the_fixture(string $text): void
    {
        $this->assertContains('credential', array_column(app(WikiRedactor::class)->scan($text), 'class'));
    }

    /** post_to_operator: the Teams leg AND the email leg of OperatorDelivery::send(). */
    #[DataProvider('outboundStrings')]
    public function test_post_to_operator_posts_and_emails_the_text_verbatim(string $text): void
    {
        Http::preventStrayRequests();
        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '0');
        $operator = User::factory()->create(['name' => 'Op Erator', 'email' => 'operator@example.test']);
        Setting::setValue('technician_escalation_judgment_user', (string) $operator->id);
        $token = McpConfig::rotateStaffToken(allowedTools: ['post_to_operator'], label: 'scanner-removal-fixture');

        $posted = null;
        $emailed = null;
        $this->mock(TeamsNotifier::class, function (MockInterface $m) use (&$posted) {
            $m->shouldReceive('post')->once()->andReturnUsing(function (string $subject, string $body) use (&$posted) {
                $posted = $body;

                return true;
            });
        });
        $this->mock(EmailService::class, function (MockInterface $m) use (&$emailed) {
            $m->shouldReceive('sendNew')->once()->andReturnUsing(function (string $to, string $subject, string $body) use (&$emailed) {
                $this->assertSame('operator@example.test', $to);
                $emailed = $body;

                return null;
            });
        });

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'post_to_operator', 'arguments' => ['category' => 'escalation', 'message' => $text]],
        ])->assertOk();
        $this->assertNotSame(true, $response->json('result.isError'));
        $receipt = json_decode((string) $response->json('result.content.0.text'), true);

        // Escaping is unchanged: the body is TeamsText::escape($text), here equal to $text.
        $this->assertSame($text, TeamsText::escape($text));
        $this->assertSame('Escalation: '.$text, $posted);
        $this->assertSame('Escalation: '.$text, $emailed);
        $this->assertTrue($receipt['posted']);
        $this->assertNotWithheld($receipt);
        $this->assertSame(mb_strlen($text), $receipt['text_total_chars']);
        $this->assertNoOutputScanLog();
    }

    /** teams_post_message: the Bot Framework activity text, faked at the HTTP layer. */
    #[DataProvider('outboundStrings')]
    public function test_teams_post_message_posts_the_text_verbatim(string $text): void
    {
        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '1');
        Setting::setValue('teams_bot_app_id', 'bot-app-id');
        Setting::setValue('teams_bot_tenant_id', 'tenant-1');
        Setting::setEncrypted('teams_bot_client_secret', 'synthetic-client-value');
        Setting::setValue('teams_chet_conversation_id', '19:operator-chat@thread.v2');
        Setting::setValue('teams_escalation_service_url', 'https://smba.trafficmanager.net/amer/');
        $token = McpConfig::rotateStaffToken(allowedTools: ['teams_post_message'], label: 'chet');
        $this->mock(EmailService::class, fn (MockInterface $m) => $m->shouldReceive('sendNew')->never());

        Http::preventStrayRequests();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'bf-fixture', 'expires_in' => 3600]),
            'smba.trafficmanager.net/amer/v3/conversations/*/activities' => Http::response(['id' => '1727740000000'], 201),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'teams_post_message', 'arguments' => ['chat_or_channel' => 'operator', 'body' => $text]],
        ])->assertOk();
        $out = json_decode((string) $response->json('result.content.0.text'), true);

        $activities = [];
        Http::assertSent(function (Request $request) use (&$activities) {
            if (str_ends_with($request->url(), '/activities')) {
                $activities[] = $request->data();
            }

            return true;
        });
        $this->assertCount(1, $activities);
        $this->assertSame($text, $activities[0]['text']);
        $this->assertTrue($out['posted']);
        $this->assertNotWithheld($out);
        $this->assertSame(['html_tags' => 0, 'images' => 0, 'links' => 0], $out['markdown_neutralized']);
        $this->assertNoOutputScanLog();
    }

    /** EscalationNotifier: the blocker fragment on the Teams leg and the email leg, and the stored receipt. */
    #[DataProvider('outboundStrings')]
    public function test_escalation_notifier_delivers_the_blocker_verbatim(string $text): void
    {
        Http::preventStrayRequests();
        $operator = User::factory()->create(['name' => 'Op Erator', 'email' => 'operator@example.test']);
        $ticket = Ticket::factory()->create(['subject' => 'Fixture subject']);
        $run = TechnicianRun::create([
            'ticket_id' => $ticket->id, 'client_id' => $ticket->client_id, 'action_type' => 'flag_attention',
            'content_hash' => str_repeat('b', 64), 'state' => TechnicianRunState::Flagged,
        ]);
        $posted = null;
        $emailed = null;
        $this->mock(TeamsNotifier::class, function (MockInterface $m) use (&$posted) {
            $m->shouldReceive('post')->once()->andReturnUsing(function (string $subject, string $body) use (&$posted) {
                $posted = $body;

                return true;
            });
        });
        $this->mock(EmailService::class, function (MockInterface $m) use (&$emailed) {
            $m->shouldReceive('sendNew')->once()->andReturnUsing(function (string $to, string $subject, string $body) use (&$emailed) {
                $emailed = $body;

                return null;
            });
        });

        app(EscalationNotifier::class)->deliverTo($ticket, $run, $operator, $text, 0);

        $this->assertStringContainsString(': '.$text.'. Open the cockpit:', $posted);
        $this->assertSame($posted, $emailed);
        $receipt = $run->fresh()->proposed_meta['escalation']['delivery_receipt'];
        $this->assertNotWithheld($receipt);
        $this->assertFalse($receipt['text_truncated']);
        $this->assertNoOutputScanLog();
    }

    /** TechnicianReplyDrafter: the client reply draft is returned, not quarantined. */
    #[DataProvider('outboundStrings')]
    public function test_technician_reply_draft_is_returned_verbatim(string $text): void
    {
        Http::preventStrayRequests();
        Setting::setEncrypted('ai_api_key', 'synthetic-ai-key');
        $this->mock(AiClient::class, function (MockInterface $m) use ($text) {
            $m->shouldReceive('completeJson')->once()->andReturn(['draft' => 'Run this: '.$text, 'to' => null]);
            $m->shouldReceive('cumulativeInputTokens')->andReturn(10);
            $m->shouldReceive('cumulativeOutputTokens')->andReturn(5);
        });
        $client = Client::factory()->create();
        $person = Person::create([
            'client_id' => $client->id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Test', 'last_name' => 'Contact', 'email' => 'contact@example.test', 'is_active' => true,
        ]);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'contact_id' => $person->id, 'subject' => 'Agent install']);

        $draft = app(TechnicianReplyDrafter::class)->draft($ticket, 'Fixture Actor');

        $this->assertNotNull($draft, 'the draft must not be quarantined');
        $this->assertSame('Run this: '.$text, $draft->body);
        Log::shouldNotHaveReceived('warning', fn (...$args) => str_contains((string) ($args[0] ?? ''), 'quarantined'));
        $this->assertNoOutputScanLog();
    }

    /** TicketResolutionDrafter: the resolution is returned and its WikiRun completes, not quarantined. */
    #[DataProvider('outboundStrings')]
    public function test_ticket_resolution_is_returned_verbatim(string $text): void
    {
        Http::preventStrayRequests();
        $this->mock(AiClient::class, function (MockInterface $m) use ($text) {
            $m->shouldReceive('completeJson')->once()->andReturn(['resolution' => 'Ran '.$text]);
            $m->shouldReceive('cumulativeInputTokens')->andReturn(10);
            $m->shouldReceive('cumulativeOutputTokens')->andReturn(5);
        });
        $ticket = Ticket::factory()->create();
        TicketNote::create([
            'ticket_id' => $ticket->id, 'author_name' => 'Tech', 'body' => 'Reinstalled the agent.',
            'note_type' => 'reply', 'noted_at' => now(),
        ]);

        $result = app(TicketResolutionDrafter::class)->draft($ticket);

        $this->assertSame('Ran '.$text, $result);
        $run = WikiRun::where('run_type', WikiRunType::DraftResolution->value)->where('subject_id', $ticket->id)->first();
        $this->assertNotNull($run);
        $this->assertSame(WikiRunStatus::Completed, $run->status);
        $this->assertNoOutputScanLog();
    }

    private function assertNoOutputScanLog(): void
    {
        Log::shouldNotHaveReceived('warning', fn (...$args) => str_contains((string) ($args[0] ?? ''), 'output scan'));
    }

    private function assertNotWithheld(array $receipt): void
    {
        $this->assertSame('assessed', $receipt['scan_status']);
        $this->assertFalse($receipt['text_withheld']);
        $this->assertSame([], $receipt['scan_classes']);
    }
}
