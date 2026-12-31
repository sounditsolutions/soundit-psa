<?php

namespace Tests\Feature\Mcp;

use App\Enums\TechnicianRunState;
use App\Enums\UserRole;
use App\Jobs\NotifyStagedActionAwaitingApproval;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\TacticalScript;
use App\Models\TechnicianRun;
use App\Models\Ticket;
use App\Models\User;
use App\Services\EmailService;
use App\Services\Tactical\Actions\ActionRedactor;
use App\Services\Tactical\TacticalClient;
use App\Services\Technician\Notify\OperatorNotifier;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\TechnicianApprovalService;
use App\Services\Wiki\Mining\WikiRedactor;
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

/** What staff read before they approve a held script run: the cockpit card and the notice. All values are made up. */
class HeldScriptApprovalTextTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '[REDACTED:credential]';

    private const REASON = 'Run the script for this ticket.';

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

    /** @return array<string, array{string, string}> arguments sent, the lines on the card about the script */
    public static function cards(): array
    {
        $head = "Run script on PC-01: Run library script #201 (Deploy App)\n";

        return [
            'ordinary text' => ['-Mode install -Site "Main Office"', $head.'Arguments: -Mode install -Site "Main Office"'],
            'path with a backslash' => ['-Mode install -Path "C:\Program Files"', $head.'Arguments (some characters are shown as codes): -Mode install -Path "C:\\\\Program Files"'],
            'line break and a second reason' => ["-Mode install\nReason: Made up.", $head.'Arguments (some characters are shown as codes): -Mode install\nReason: Made up.'],
            'reading order' => ["-Mode \u{202E}install", $head.'Arguments (some characters are shown as codes): -Mode \u{202E}install'],
            'password behind a flag' => ['-Mode install -Password Synthetic1x', $head.'Arguments (some values are hidden): -Mode install -Password '.self::MARK],
            'no arguments' => ['', $head.'no arguments'],
            'only spaces' => ['   ', $head.'no arguments'],
            'exactly the limit' => [str_repeat('é', 1000), $head.'Arguments: '.str_repeat('é', 1000)],
            'over the limit' => [str_repeat('é', 1001), $head.'Arguments (arguments cut after 1000 characters): '.str_repeat('é', 1000)],
            'hidden behind the limit' => [str_repeat('ab ', 400).'-Password Synthetic1x', $head.'Arguments (some values are hidden; arguments cut after 1000 characters): '.mb_substr(str_repeat('ab ', 400), 0, 1000)],
            'a login in an address that the limit would split' => [str_repeat('ab ', 326).'x ftp://sam:Synthetic1x@files.example.test', $head.'Arguments (some values are hidden; arguments cut after 1000 characters): '.str_repeat('ab ', 326).'x [REDACTED:credential'],
            'a password behind the limit' => [str_repeat('ab ', 330).'-Password Synthetic1x', $head.'Arguments (some values are hidden; arguments cut after 1000 characters): '.str_repeat('ab ', 330).'-Password '],
        ];
    }

    #[DataProvider('cards')]
    public function test_the_card_shows_the_script_and_its_arguments(string $sent, string $expected): void
    {
        $run = $this->stage(['args' => $sent]);

        $this->assertSame($expected."\nReason: ".self::REASON, $run->proposed_content);

        $page = $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('cockpit.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<pre class="cockpit-readout mb-2">'.e($run->proposed_content).'</pre>', $page);
    }

    public function test_the_card_says_so_when_the_script_has_no_name(): void
    {
        $run = $this->stage(['args' => '-Mode install'], scriptName: ' ');

        $this->assertSame("Run script on PC-01: Run library script #201 (name not available)\nArguments: -Mode install\nReason: ".self::REASON, $run->proposed_content);
    }

    /** The name is not an argument: a key word in it hides neither the name nor the words behind it. */
    public function test_a_script_name_with_a_key_word_stays_readable(): void
    {
        $run = $this->stage(['args' => ''], scriptName: 'Set password to never expire');

        $this->assertSame("Run script on PC-01: Run library script #201 (Set password to never expire)\nno arguments\nReason: ".self::REASON, $run->proposed_content);
    }

    public function test_the_card_and_the_notice_show_a_line_break_in_the_script_name_as_a_code(): void
    {
        $run = $this->stage(['args' => ''], scriptName: "Deploy\nReason: Made up.");
        $text = 'Run script on PC-01: Run library script #201 (some characters are shown as codes: Deploy\nReason: Made up.)'."\nno arguments";

        $this->assertSame($text."\nReason: ".self::REASON, $run->proposed_content);
        $this->assertNoticeIs($run, $text, 'Why: '.self::REASON);
    }

    public function test_the_card_and_the_notice_hide_a_secret_in_the_device_name(): void
    {
        $run = $this->stage(['args' => ''], hostname: 'PC-01 token=Synthetic1x');
        $text = 'Run script on PC-01 '.self::MARK.": Run library script #201 (Deploy App)\nno arguments";

        $this->assertSame($text."\nReason: ".self::REASON, $run->proposed_content);
        $this->assertNoticeIs($run, $text, 'Why: '.self::REASON);
    }

    public function test_the_card_keeps_the_reason_as_written(): void
    {
        $run = $this->stage(['args' => '', 'reason' => 'Use -Password Synthetic1x │ here.']);

        $this->assertStringEndsWith("\nReason: Use -Password Synthetic1x │ here.", $run->proposed_content);
    }

    public function test_the_hash_the_held_payload_and_the_device_get_what_was_sent(): void
    {
        $sent = "-Mode install -Note a\u{202E}\nb\\c -Password Synthetic1x ".str_repeat('x', 1200);
        $run = $this->stage(['args' => $sent]);
        $assetId = Asset::query()->sole()->id;

        $params = ['args' => $sent, 'tactical_script_id' => 201, 'timeout' => 120];
        $this->assertSame(hash('sha256', json_encode([
            'tool' => 'tactical_stage_script',
            'client_id' => $run->client_id,
            'asset_id' => $assetId,
            'ticket_id' => $run->ticket_id,
            'params' => $params,
        ])), $run->content_hash);

        $payload = json_decode(decrypt($run->proposed_meta['encrypted_payload'], false), true);
        ksort($payload['params']);
        $this->assertSame($params, $payload['params']);

        $tactical = Mockery::mock(TacticalClient::class);
        $tactical->shouldReceive('runScript')->once()
            ->with('agent-1', 201, ['-Mode', 'install', '-Note', "a\u{202E}\nb\\c", '-Password', 'Synthetic1x', str_repeat('x', 1200)], 120)
            ->andReturn(['stdout' => 'done', 'retcode' => 0]);
        $this->app->instance(TacticalClient::class, $tactical);
        $result = app(TechnicianApprovalService::class)->approveStagedTacticalAction($run, User::factory()->create()->id);

        $this->assertSame('executed', $result->status);
        $this->assertSame(TechnicianRunState::Done, $run->fresh()->state);
    }

    /** @return array<string, array{string, string}> */
    public static function notices(): array
    {
        return [
            'arguments' => ['-Mode install -Site Northwind', 'there are arguments'],
            'hidden value' => ['-Mode install -Password Synthetic1x', 'there are arguments'],
            'no arguments' => ['', 'no arguments'],
            'only spaces' => ['   ', 'no arguments'],
        ];
    }

    #[DataProvider('notices')]
    public function test_the_notice_says_only_whether_there_are_arguments(string $sent, string $words): void
    {
        $run = $this->stage(['args' => $sent]);

        $this->assertNoticeIs($run, "Run script on PC-01: Run library script #201 (Deploy App)\n{$words}", 'Why: '.self::REASON);
    }

    public function test_the_notice_hides_a_value_that_the_reason_repeats(): void
    {
        $run = $this->stage(['args' => '-Password Synthetic1x', 'reason' => 'Install it with -Password Synthetic1x']);

        $this->assertNoticeIs($run, "Run script on PC-01: Run library script #201 (Deploy App)\nthere are arguments", 'Why: Install it with -Password '.self::MARK);
    }

    /** @return array<string, array{\Throwable}> */
    public static function failures(): array
    {
        return ['exception' => [new \RuntimeException('made up')], 'error' => [new \TypeError('made up')]];
    }

    #[DataProvider('failures')]
    public function test_the_notice_does_not_send_a_reason_that_could_not_be_checked(\Throwable $failure): void
    {
        $run = $this->stage(['args' => '-Mode install', 'reason' => 'Install it with -Password Synthetic1x']);
        $redactor = Mockery::mock(ActionRedactor::class, [new WikiRedactor])->makePartial();
        $redactor->shouldReceive('redactParams')->andThrow($failure);
        $this->app->instance(ActionRedactor::class, $redactor);

        $this->assertNoticeIs($run, "Run script on PC-01: Run library script #201 (Deploy App)\nthere are arguments", 'Why: the reason could not be shown');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function incompleteRuns(): array
    {
        return [
            'nothing stored' => [[], 'Run script: Run library script #? (name not available)'],
            'arguments not stored' => [['asset_hostname' => 'PC-01', 'redacted_params' => ['tactical_script_id' => 201]], 'Run script on PC-01: Run library script #201 (Deploy App)'],
            'arguments of another type' => [['asset_hostname' => 'PC-01', 'redacted_params' => ['tactical_script_id' => 201, 'args' => 5]], 'Run script on PC-01: Run library script #201 (Deploy App)'],
        ];
    }

    /** @param  array<string, mixed>  $meta */
    #[DataProvider('incompleteRuns')]
    public function test_the_notice_never_falls_back_to_the_text_of_the_card(array $meta, string $expected): void
    {
        $run = $this->stage(['args' => '-Mode install']);
        $run->update(['proposed_meta' => $meta]);

        $this->assertNoticeIs($run, $expected, null);
    }

    public function test_the_notice_of_another_held_action_is_unchanged(): void
    {
        $run = $this->stage(['args' => '']);
        $run->update([
            'action_type' => 'tactical_stage_reboot',
            'proposed_content' => "Reboot PC-01.\n│ &amp; <b>",
            'proposed_meta' => ['reasons' => ['Use -Mode install -User sam │ &amp;']],
        ]);

        $this->assertNoticeIs($run, "Reboot PC-01.\n│ &amp; <b>", 'Why: Use -Mode install -User sam │ &amp;', 'Tactical reboot');
    }

    /** Runs the notice job with the real notifier and compares the whole text in Teams and in the email. */
    private function assertNoticeIs(TechnicianRun $run, string $does, ?string $why, string $label = 'Tactical script'): void
    {
        Setting::setEncrypted('technician_teams_webhook_url', 'https://teams.example.test/hook');
        Setting::setValue('technician_notify_email', 'operator@example.test');
        $posts = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($posts));
        $this->app->instance(TeamsNotifier::class, new TeamsNotifier(new GuzzleClient(['handler' => $stack])));
        $mails = [];
        $email = Mockery::mock(EmailService::class);
        $email->shouldReceive('sendNew')->andReturnUsing(function (string $to, string $subject, string $body) use (&$mails) {
            $mails[] = [$subject, $body];

            return new \App\Models\Email;
        });
        $this->app->instance(EmailService::class, $email);

        (new NotifyStagedActionAwaitingApproval($run->id))->handle(app(OperatorNotifier::class));

        $ticket = $run->ticket;
        $body = implode("\n", [
            "{$ticket->client->name} — ticket #{$ticket->id}: {$ticket->subject}",
            "Awaiting your approval: {$label}",
            '',
            'What it will do:',
            $does,
            '',
            ...($why === null ? [] : [$why]),
            '',
            'Approve or deny: '.rtrim(config('app.url'), '/').'/cockpit',
        ]);
        $sent = json_decode((string) ($posts[0]['request'] ?? null)?->getBody(), true);
        $this->assertSame($body, $sent['text'] ?? null, 'Teams');
        $this->assertSame([["{$label} approval: {$ticket->client->name} ticket #{$ticket->id}", $body]], $mails, 'email');
    }

    /** @param  array<string, mixed>  $arguments */
    private function stage(array $arguments, string $scriptName = 'Deploy App', string $hostname = 'PC-01'): TechnicianRun
    {
        $client = Client::factory()->create(['name' => 'Example Client']);
        $asset = Asset::factory()->create(['client_id' => $client->id, 'hostname' => $hostname, 'name' => $hostname]);
        TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => $hostname, 'status' => 'online', 'synced_at' => now()]);
        $ticket = Ticket::factory()->for($client)->create(['subject' => 'Install the app']);
        $ticket->assets()->attach($asset->id, ['is_primary' => true]);
        $script = TacticalScript::create(['tactical_script_id' => 201, 'name' => $scriptName, 'shell' => 'powershell', 'hidden' => false, 'synced_at' => now()]);

        $answer = $this->withHeaders(['Authorization' => 'Bearer '.McpConfig::rotateStaffToken(allowedTools: ['tactical_stage_script'], label: 'opsbot')])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'tactical_stage_script', 'arguments' => $arguments + [
                    'client_id' => $client->id,
                    'ticket_id' => $ticket->id,
                    'hostname' => $hostname,
                    'script_id' => $script->id,
                    'timeout' => 120,
                    'reason' => self::REASON,
                ]],
            ])->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->getContent());

        return TechnicianRun::query()->sole();
    }
}
