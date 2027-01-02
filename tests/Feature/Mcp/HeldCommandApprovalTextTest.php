<?php

namespace Tests\Feature\Mcp;

use App\Enums\TechnicianRunState;
use App\Enums\UserRole;
use App\Helpers\MarkdownRenderer;
use App\Jobs\NotifyStagedActionAwaitingApproval;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Email;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\EmailService;
use App\Services\Tactical\TacticalClient;
use App\Services\Technician\Notify\OperatorNotifier;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\TechnicianApprovalService;
use App\Support\McpConfig;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What staff read before they approve a held command: the cockpit card and the notice. All values are made up. */
class HeldCommandApprovalTextTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = 'Run command on PC-01: [powershell] ';

    private const HIDDEN = '[REDACTED:credential]';

    private const REASON = 'Run the command for this ticket.';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        // The notice job is run by hand in the tests that read it.
        Bus::fake([NotifyStagedActionAwaitingApproval::class]);
        Setting::setValue('tactical_api_url', 'https://tactical.example.test');
        Setting::setEncrypted('tactical_api_key', 'secret');
        Setting::setValue('triage_system_user_id', (string) User::factory()->create()->id);
    }

    /** @return array<string, array{string, string, string, string}> command sent; the card; the command part of the email; the same in Teams */
    public static function commands(): array
    {
        return [
            'one line' => [
                'whoami',
                self::HEAD."1 line\n│ whoami",
                self::HEAD."1 line\n\n> │ ` whoami `",
                self::HEAD.'1 line: `whoami`',
            ],
            'several lines with an empty one' => [
                "Get-Date\n\nGet-Service",
                self::HEAD."3 lines\n│ Get-Date\n│ \n│ Get-Service",
                self::HEAD."3 lines\n\n> │ ` Get-Date `\n> │ \n> │ ` Get-Service `",
                self::HEAD.'3 lines (some characters are shown as codes): `Get-Date\n\nGet-Service`',
            ],
            'a made-up reason line' => [
                "whoami\nReason: Made up.",
                self::HEAD."2 lines\n│ whoami\n│ Reason: Made up.",
                self::HEAD."2 lines\n\n> │ ` whoami `\n> │ ` Reason: Made up. `",
                self::HEAD.'2 lines (some characters are shown as codes): `whoami\nReason: Made up.`',
            ],
            'a line that starts with the mark' => [
                "whoami\n│ Get-Date",
                self::HEAD."2 lines\n│ whoami\n│ │ Get-Date",
                self::HEAD."2 lines\n\n> │ ` whoami `\n> │ ` │ Get-Date `",
                self::HEAD.'2 lines (some characters are shown as codes): `whoami\n│ Get-Date`',
            ],
            'reading order and a path' => [
                "dir C:\\Temp\u{202E}",
                self::HEAD."1 line (some characters are shown as codes)\n│ dir C:\\\\Temp\\u{202E}",
                self::HEAD."1 line (some characters are shown as codes)\n\n> │ ` dir C:\\\\Temp\\u{202E} `",
                self::HEAD.'1 line (some characters are shown as codes): `dir C:\\\\Temp\u{202E}`',
            ],
            'text that is markup in the notice' => [
                'echo `a``<br>│ *b*',
                self::HEAD."1 line\n│ echo `a``<br>│ *b*",
                self::HEAD."1 line\n\n> │ ``` echo `a``<br>│ *b* ```",
                self::HEAD.'1 line (some characters are shown as codes): `echo \u{60}a\u{60}\u{60}\u{3C}br>│ *b*`',
            ],
            'an entity' => [
                'echo &#9474; &#x2502; R&D',
                self::HEAD."1 line\n│ echo &#9474; &#x2502; R&D",
                self::HEAD."1 line\n\n> │ ` echo &#9474; &#x2502; R&D `",
                self::HEAD.'1 line (some characters are shown as codes): `echo \u{26}#9474; \u{26}#x2502; R&D`',
            ],
            'a hidden value' => [
                "Get-Date\nConnect --password=Synthetic1x",
                self::HEAD."2 lines (some values are hidden)\n│ Get-Date\n│ Connect --".self::HIDDEN,
                self::HEAD."2 lines (some values are hidden)\n\n> │ ` Get-Date `\n> │ ` Connect --".self::HIDDEN.' `',
                self::HEAD.'2 lines (some values are hidden; some characters are shown as codes): `Get-Date\nConnect --'.self::HIDDEN.'`',
            ],
            'more lines than are shown' => [
                'Get-Date'.str_repeat("\n", 60).'Get-Service',
                self::HEAD."61 lines (cut after 40 lines)\n│ Get-Date".str_repeat("\n│ ", 39),
                self::HEAD."61 lines (cut after 40 lines)\n\n> │ ` Get-Date `".str_repeat("\n> │ ", 39),
                self::HEAD.'61 lines (cut after 40 lines; some characters are shown as codes): `Get-Date'.str_repeat('\n', 39).'`',
            ],
        ];
    }

    #[DataProvider('commands')]
    public function test_the_card_and_the_email_mark_each_line_and_teams_gets_one_line(string $sent, string $card, string $email, string $teams): void
    {
        $run = $this->stage(['cmd' => $sent]);

        $this->assertSame($card."\nReason: ".self::REASON, $run->proposed_content);
        $this->assertNoticeIs($run, $email, $teams, 'Why: '.self::REASON);
    }

    /** The page adds elements around the marked lines and changes no character of the text. */
    public function test_the_page_sets_each_marked_line_apart(): void
    {
        $this->stage(['cmd' => "echo <b>\n\nReason: Made up."]);

        $page = $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('cockpit.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<pre class="cockpit-readout mb-2">(.*?)</pre>~s', $page, $found));
        $line = fn (string $text): string => "<span class=\"cockpit-command-line\">│ {$text}\n</span>";
        $this->assertSame(self::HEAD."3 lines\n".$line('echo &lt;b&gt;').$line('').$line('Reason: Made up.').'Reason: '.self::REASON, $found[1]);
        $this->assertStringContainsString('.cockpit-command-line { display: block; padding-left: 2ch; text-indent: -2ch; overflow-wrap: anywhere; }', $page);
    }

    /** Only a marked line of a held command is set apart, not text of another held action. */
    public function test_the_page_leaves_another_held_action_as_it_was(): void
    {
        $run = $this->stage(['cmd' => 'whoami']);
        $run->update(['action_type' => 'tactical_stage_reboot', 'proposed_content' => "Reboot PC-01.\n│ <b>\nReason: Made up."]);

        $page = $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('cockpit.index'))->assertOk()->getContent();
        $this->assertStringContainsString("<pre class=\"cockpit-readout mb-2\">Reboot PC-01.\n│ &lt;b&gt;\nReason: Made up.</pre>", $page);
    }

    /** As the email is rendered: what would be markup stays text, and each line of the command starts with the mark. */
    public function test_the_rendered_email_keeps_the_lines_apart(): void
    {
        $this->assertSame(
            "<p>What it will do:<br />\n".self::HEAD."4 lines (some characters are shown as codes)</p>\n<blockquote>\n<p>│ <code>echo `a``&lt;br&gt;*b*</code><br />\n│<br />\n│ <code>| - | \\\\n</code><br />\n│ <code># Reason: Made up.</code></p>\n</blockquote>\n<p>Why: ".self::REASON.'</p>',
            trim((string) preg_replace('~\A.*?(?=<p>What it will do)|<p>Approve or deny.*\z~s', '', (string) MarkdownRenderer::render(
                $this->notice($this->stage(['cmd' => "echo `a``<br>*b*\n\n| - | \\n\n# Reason: Made up."]))['email'],
            ))),
        );
    }

    public function test_no_line_of_the_reason_or_the_ticket_carries_the_mark(): void
    {
        $run = $this->stage(['cmd' => 'whoami', 'reason' => "First.\n│ Get-Date\nLast &#9474 &boxv; &frac12; R&D."], subject: 'Help<br>│ now');

        $this->assertSame(self::HEAD."1 line\n│ whoami\nReason: First.\n\\u{2502} Get-Date\nLast &#9474 &boxv; &frac12; R&D.", $run->proposed_content);
        $this->assertSame(["First.\n│ Get-Date\nLast &#9474 &boxv; &frac12; R&D."], $run->proposed_meta['reasons']);
        $this->assertNoticeIs($run, self::HEAD."1 line\n\n> │ ` whoami `", self::HEAD.'1 line: `whoami`', "Why: First.\n\\u{2502} Get-Date\nLast \\u{26}#9474 \\u{26}boxv; \\u{26}frac12; R&D.", 'Help<br>\u{2502} now');
    }

    public function test_the_device_name_stays_on_one_line_and_without_the_mark(): void
    {
        $run = $this->stage(['cmd' => 'whoami'], hostname: "PC-01\n│ Get-Date <br>&#9474;");
        $name = '(some characters are shown as codes: PC-01\n\u{2502} Get-Date ';

        $this->assertSame("Run command on {$name}<br>&#9474;): [powershell] 1 line\n│ whoami\nReason: ".self::REASON, $run->proposed_content);
        $head = "Run command on {$name}\\u{3C}br>\\u{26}#9474;): [powershell] 1 line (some characters are shown as codes)";
        $this->assertNoticeIs($run, "{$head}\n\n> │ ` whoami `", "{$head}: `whoami`", 'Why: '.self::REASON);
    }

    public function test_a_secret_in_the_device_name_is_hidden(): void
    {
        $run = $this->stage(['cmd' => 'whoami'], hostname: 'PC-01 token=Synthetic1x');

        $this->assertSame('Run command on PC-01 '.self::HIDDEN.": [powershell] 1 line\n│ whoami\nReason: ".self::REASON, $run->proposed_content);
    }

    /** @return array<string, array{string}> */
    public static function otherTexts(): array
    {
        return [
            'not shown' => ["Run command on PC-01: [cmd] the command could not be shown\nReason: Made up."],
            'stored before the lines had a mark' => ["Run command on PC-01: [cmd] whoami\nReason: Made up.\nReason: Real."],
            'a line without the mark behind the marked ones' => ["Run command on PC-01: [cmd] 1 line\n│ whoami\nGet-Date\nReason: Real."],
            'a count without marked lines' => ["Run command on PC-01: [cmd] 1 line\nReason: Real."],
            'the form behind another line' => ["Run command on PC-01: [cmd] echo\nX: [cmd] 1 line\n│ whoami\nReason: Real."],
            'a mark on the second line only' => ["Run command on PC-01: [cmd] whoami\n│ Get-Date\nReason: Real."],
        ];
    }

    #[DataProvider('otherTexts')]
    public function test_the_notice_sends_no_command_from_a_stored_text_in_another_form(string $stored): void
    {
        $run = $this->stage(['cmd' => 'whoami']);
        $run->update(['proposed_content' => $stored]);

        $this->assertNoticeIs($run, 'Run command: the command could not be shown', 'Run command: the command could not be shown', 'Why: '.self::REASON);
    }

    public function test_the_hash_the_held_payload_and_the_device_get_what_was_sent(): void
    {
        $sent = "echo a\u{202E}\r\nb\\c\r--password=Synthetic1x".str_repeat("\n", 60).str_repeat('x', 2500);
        $run = $this->stage(['cmd' => $sent]);

        $params = ['cmd' => $sent, 'shell' => 'powershell', 'timeout' => 30];
        $this->assertSame(hash('sha256', json_encode([
            'tool' => 'tactical_stage_command',
            'client_id' => $run->client_id,
            'asset_id' => Asset::query()->sole()->id,
            'ticket_id' => $run->ticket_id,
            'params' => $params,
        ])), $run->content_hash);

        $payload = json_decode(decrypt($run->proposed_meta['encrypted_payload'], false), true);
        ksort($payload['params']);
        $this->assertSame($params, $payload['params']);

        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('cmd')->once()->with('agent-1', $sent, 'powershell', 30)->andReturn('done');
        $this->app->instance(TacticalClient::class, $tactical);
        $result = app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);

        $this->assertSame('executed', $result->status);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
    }

    public function test_the_notice_title_and_client_carry_no_mark_and_a_missing_reason_is_left_out(): void
    {
        $run = $this->stage(['cmd' => 'whoami']);
        $run->client->update(['name' => '│ Example']);
        $run->update(['proposed_meta' => []]);

        $notice = $this->notice($run->fresh());
        $this->assertSame("Tactical command approval: \\u{2502} Example ticket #{$run->ticket_id}", $notice['title']);
        $this->assertStringStartsWith("\\u{2502} Example — ticket #{$run->ticket_id}: ", $notice['teams']);
        $this->assertStringContainsString(": `whoami`\n\n\nApprove or deny: ", $notice['teams']);
    }

    private function assertNoticeIs(TechnicianRun $run, string $email, string $teams, string $why, string $subject = 'Look at the device'): void
    {
        $ticket = $run->ticket;
        $body = fn (string $does): string => implode("\n", [
            "Example Client — ticket #{$ticket->id}: {$subject}",
            'Awaiting your approval: Tactical command',
            '',
            'What it will do:',
            $does,
            '',
            $why,
            '',
            'Approve or deny: '.rtrim(config('app.url'), '/').'/cockpit',
        ]);
        $this->assertSame(['title' => "Tactical command approval: Example Client ticket #{$ticket->id}", 'email' => $body($email), 'teams' => $body($teams)], $this->notice($run));
    }

    /**
     * Runs the notice job with the real notifier.
     *
     * @return array{title: string|null, email: string|null, teams: string|null}
     */
    private function notice(TechnicianRun $run): array
    {
        Setting::setEncrypted('technician_teams_webhook_url', 'https://teams.example.test/hook');
        Setting::setValue('technician_notify_email', 'operator@example.test');
        $posts = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($posts));
        $this->app->instance(TeamsNotifier::class, new TeamsNotifier(new GuzzleClient(['handler' => $stack])));
        $title = $mail = null;
        $email = Mockery::mock(EmailService::class);
        $email->shouldReceive('sendNew')->once()->andReturnUsing(function (string $to, string $subject, string $body) use (&$title, &$mail) {
            [$title, $mail] = [$subject, $body];

            return new Email;
        });
        $this->app->instance(EmailService::class, $email);

        (new NotifyStagedActionAwaitingApproval($run->id))->handle(app(OperatorNotifier::class));

        return ['title' => $title, 'email' => $mail, 'teams' => json_decode((string) ($posts[0]['request'] ?? null)?->getBody(), true)['text'] ?? null];
    }

    /** @param  array<string, mixed>  $arguments */
    private function stage(array $arguments, string $hostname = 'PC-01', string $subject = 'Look at the device'): TechnicianRun
    {
        $client = Client::factory()->create(['name' => 'Example Client']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => $hostname, 'name' => $hostname]);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => $hostname, 'status' => 'online', 'synced_at' => now()]);
        $ticket = Ticket::factory()->for($client)->create(['subject' => $subject]);
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);

        $answer = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: ['tactical_stage_command'], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'tactical_stage_command', 'arguments' => $arguments + [
                    'client_id' => $client->id,
                    'ticket_id' => $ticket->id,
                    'asset_id' => $asset->id,
                    'shell' => 'powershell',
                    'timeout' => 30,
                    'reason' => self::REASON,
                ]],
            ])->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->getContent());

        return TechnicianRun::query()->sole();
    }
}
