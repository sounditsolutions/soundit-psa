<?php

namespace Tests\Feature\Tickets;

use App\Models\Asset;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Services\Ai\AiClient;
use App\Services\ReplyDraftService;
use App\Services\Tactical\TacticalClient;
use App\Services\Technician\TechnicianReplyDrafter;
use App\Services\TicketResolutionDrafter;
use App\Services\Triage\ContextBuilder;
use App\Services\Triage\TriageToolExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What a failing Tactical check printed must not reach a draft that can be sent to a client. */
class ReplyDraftCheckOutputTest extends TestCase
{
    use RefreshDatabase;

    private const OUTPUT = 'Login svc_backup / Example-Pass-1';

    private function ticket(string $stdout = self::OUTPUT): Ticket
    {
        Setting::setValue('tactical_api_url', 'https://tactical.example.com');
        Setting::setEncrypted('tactical_api_key', 'synthetic-test-key');
        Setting::setValue('ai_enabled', '1');
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'synthetic-test-key');

        $asset = Asset::factory()->create(['hostname' => 'PC-01']);
        $tactical = TacticalAsset::create([
            'asset_id' => $asset->id, 'agent_id' => 'agent-1', 'hostname' => 'PC-01',
            'status' => 'online', 'synced_at' => now(), 'last_seen_at' => now(),
        ]);
        $asset->update(['tactical_asset_id' => $tactical->id]);
        $ticket = Ticket::factory()->create(['client_id' => $asset->client_id]);
        $ticket->assets()->attach($asset->id);
        TicketNote::create([
            'ticket_id' => $ticket->id, 'author_name' => 'Tech', 'body' => 'Looked at the backup.',
            'note_type' => 'reply', 'noted_at' => now(),
        ]);

        $client = Mockery::mock(TacticalClient::class);
        $client->shouldReceive('getAgent')->andReturn(['status' => 'online', 'logged_in_username' => 'None']);
        $client->shouldReceive('getAgentChecks')->andReturn([
            ['name' => 'Backup login', 'check_result' => ['status' => 'failing', 'retcode' => 1, 'stdout' => $stdout]],
        ]);
        $this->app->instance(TacticalClient::class, $client);

        return $ticket->fresh();
    }

    /** Runs a drafter and returns the text its model was given. */
    private function promptGivenBy(callable $draft): string
    {
        $prompt = null;
        $ai = Mockery::mock(AiClient::class);
        $ai->shouldReceive('completeJson')->once()
            ->withArgs(function (string $system, string $user) use (&$prompt): bool {
                $prompt = $user;

                return true;
            })
            ->andReturn(['draft' => 'Hello', 'resolution' => 'Done']);
        $ai->shouldReceive('cumulativeInputTokens', 'cumulativeOutputTokens')->andReturn(1);
        $this->app->instance(AiClient::class, $ai);
        $draft();
        $this->assertIsString($prompt);

        return $prompt;
    }

    private function assertOutputWithheld(string $prompt): void
    {
        $this->assertStringNotContainsString('Example-Pass-1', $prompt);
        $this->assertStringNotContainsString('svc_backup', $prompt);
        $this->assertStringContainsString('Failing check: Backup login (rc=1) (output withheld)', $prompt);
    }

    public function test_the_technician_reply_drafter_is_not_given_check_output(): void
    {
        $ticket = $this->ticket();
        $this->assertOutputWithheld($this->promptGivenBy(
            fn () => app(TechnicianReplyDrafter::class)->draft($ticket, 'Tech')
        ));
    }

    public function test_the_staff_reply_draft_is_not_given_check_output(): void
    {
        $ticket = $this->ticket();
        $service = new class extends ReplyDraftService
        {
            protected function aiClient(): AiClient
            {
                return app(AiClient::class);
            }
        };
        $this->assertOutputWithheld($this->promptGivenBy(fn () => $service->generateDraft($ticket)));
    }

    public function test_a_resolution_proposed_to_the_client_is_not_given_check_output(): void
    {
        $ticket = $this->ticket();
        $this->assertOutputWithheld($this->promptGivenBy(
            fn () => app(TicketResolutionDrafter::class)->draft($ticket, 'technician')
        ));
    }

    #[DataProvider('internalDrafts')]
    public function test_an_internal_resolution_draft_is_unchanged(string $trigger): void
    {
        $ticket = $this->ticket();
        $this->assertStringContainsString('Failing check: Backup login (rc=1): '.self::OUTPUT, $this->promptGivenBy(
            fn () => app(TicketResolutionDrafter::class)->draft($ticket, $trigger)
        ));
    }

    public static function internalDrafts(): array
    {
        return ['manual' => ['manual'], 'auto' => ['auto']];
    }

    public function test_the_triage_context_is_unchanged(): void
    {
        $this->assertStringContainsString('Failing check: Backup login (rc=1): '.self::OUTPUT, ContextBuilder::buildForTicket($this->ticket()));
    }

    public function test_a_check_that_printed_nothing_is_not_marked_withheld(): void
    {
        $context = ContextBuilder::buildForTicket($this->ticket(''), skipNotes: true, withholdCheckOutput: true);
        $this->assertStringContainsString('Failing check: Backup login (rc=1)', $context);
        $this->assertStringNotContainsString('output withheld', $context);
    }

    public function test_triage_check_output_is_pattern_cleaned_before_it_is_cut(): void
    {
        // The secret straddles the 500-character cut.
        $ticket = $this->ticket('disk ok '.str_repeat('x ', 235).'password: Example-Pass-1-abcdefghijklmnop');
        $result = (new TriageToolExecutor($ticket))->execute('tactical_get_device_checks', ['hostname' => 'PC-01']);
        $stdout = $result['checks'][0]['stdout'];
        $this->assertStringStartsWith('disk ok', $stdout);
        $this->assertStringNotContainsString('Example', $stdout);
        $this->assertStringContainsString('[REDACTED', $stdout);
    }
}
