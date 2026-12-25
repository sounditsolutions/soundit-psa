<?php

namespace Tests\Feature\Portal;

use App\Enums\AlertSeverity;
use App\Enums\AlertSource;
use App\Enums\AlertStatus;
use App\Enums\PersonType;
use App\Helpers\MarkdownRenderer;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Setting;
use App\Models\Ticket;
use App\Services\AlertService;
use App\Services\Mcp\PortalMcpToolExecutor;
use App\Services\Portal\PortalChatbotToolExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What a Tactical check printed is left out of an alert ticket at every place a client reads it. */
class PortalCheckOutputTest extends TestCase
{
    use RefreshDatabase;

    private const OUTPUT = 'Login svc_backup / Example-Pass-1';

    private Client $client;

    private Person $person;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        Setting::setValue('portal_enabled', '1');
        $this->client = Client::create(['name' => 'Synthetic Portal Co']);
        $this->person = Person::create([
            'client_id' => $this->client->id, 'person_type' => PersonType::User,
            'first_name' => 'Portal', 'last_name' => 'Sample', 'email' => 'portal@example.test',
            'is_active' => true, 'portal_enabled' => true, 'company_wide_access' => true,
        ]);
    }

    private static function description(string $output = self::OUTPUT): string
    {
        return "**Tactical RMM Alert**\n- Device: PC-01\n- Severity: Critical\n- Alert: ERROR - Backup login on PC-01\n\n"
            ."**Details:**\n```\nAlert type: check\nCheck: Backup login\nMessage: Backup login failed\n\nCheck Output:\n{$output}\n```";
    }

    private function ticket(array $attributes = []): Ticket
    {
        return Ticket::factory()->create($attributes + [
            'client_id' => $this->client->id, 'contact_id' => $this->person->id, 'status' => 'in_progress', 'closed_at' => null,
            'subject' => 'Backup alert', 'source' => 'alert', 'description' => self::description(),
        ]);
    }

    /** What each client reader gives for the ticket. */
    private function readers(Ticket $ticket): array
    {
        return ['page' => $this->page($ticket), 'chatbot' => $this->chatbot($ticket), 'mcp' => $this->mcp($ticket)];
    }

    private function page(Ticket $ticket): string
    {
        return $this->actingAs($this->person, 'portal')->get(route('portal.tickets.show', $ticket))->assertOk()->getContent();
    }

    private function chatbot(Ticket $ticket): string
    {
        $result = (new PortalChatbotToolExecutor($this->client->id, true, $this->person->id))->execute('get_ticket', ['ticket_id' => $ticket->id]);

        return $this->onlyInDescription($result);
    }

    private function mcp(Ticket $ticket): string
    {
        return $this->onlyInDescription((new PortalMcpToolExecutor($this->person))->execute('get_my_ticket', ['ticket_id' => $ticket->id]));
    }

    /** The description a tool gives, after checking that none of its other fields holds the output. */
    private function onlyInDescription(array $result): string
    {
        $this->assertStringNotContainsString('Example-Pass-1', json_encode(array_diff_key($result, ['description' => 1]), JSON_THROW_ON_ERROR));

        return $result['description'];
    }

    /** @return list<int> */
    private function found(string $term): array
    {
        $result = (new PortalMcpToolExecutor($this->person))->execute('search_my_tickets', ['query' => $term]);
        $this->assertArrayHasKey('tickets', $result, json_encode($result));
        $this->assertSame(count($result['tickets']), $result['pagination']['total']);
        $this->assertStringNotContainsString('Example-Pass-1', json_encode($result, JSON_THROW_ON_ERROR));

        return array_column($result['tickets'], 'id');
    }

    private function assertWithheld(string $text, string $where): void
    {
        foreach (['Example-Pass-1', 'svc_backup', 'Check Output', 'withheld'] as $gone) {
            $this->assertStringNotContainsStringIgnoringCase($gone, $text, "{$where} gives: {$gone}");
        }
    }

    private function assertKept(string $text, string $where): void
    {
        foreach (['Device: PC-01', 'Severity: Critical', 'Alert: ERROR - Backup login on PC-01', 'Message: Backup login failed'] as $kept) {
            $this->assertStringContainsString($kept, $text, "{$where} lost: {$kept}");
        }
    }

    public static function places(): array
    {
        $places = [];
        foreach (['alert', 'tactical_rmm'] as $source) {
            foreach (['page', 'chatbot', 'mcp'] as $reader) {
                foreach (['markdown' => false, 'html' => true] as $form => $html) {
                    $places["{$source} {$reader} {$form}"] = [$source, $reader, $html];
                }
            }
        }

        return $places;
    }

    #[DataProvider('places')]
    public function test_a_client_reader_leaves_the_output_out(string $source, string $reader, bool $html): void
    {
        $ticket = $this->ticket(['source' => $source, 'description_html' => $html ? MarkdownRenderer::render(self::description()) : null]);
        $text = $this->{$reader}($ticket);
        $this->assertWithheld($text, $reader);
        $this->assertKept($text, $reader);
        $this->assertSame(self::description(), $ticket->fresh()->description);
    }

    public function test_a_ticket_made_by_hand_from_an_alert_is_covered(): void
    {
        $asset = Asset::factory()->create(['client_id' => $this->client->id, 'hostname' => 'PC-01']);
        $alert = Alert::create([
            'source' => AlertSource::Tactical, 'source_alert_id' => '1', 'severity' => AlertSeverity::Critical,
            'status' => AlertStatus::Active, 'title' => 'ERROR - Backup login on PC-01', 'hostname' => 'PC-01',
            'client_id' => $this->client->id, 'asset_id' => $asset->id, 'fired_at' => now(),
            'message' => "Check: Backup login\nMessage: Backup login failed\n\nCheck Output:\n".self::OUTPUT,
        ]);
        $ticket = app(AlertService::class)->createTicket($alert)->fresh();
        $this->assertStringContainsString(self::OUTPUT, $ticket->description);

        foreach ($this->readers($ticket) as $where => $text) {
            $this->assertWithheld($text, $where);
            $this->assertKept($text, $where);
        }
        $this->assertSame([], $this->found('svc_backup'));
        $this->assertSame([$ticket->id], $this->found('Severity'));
    }

    public function test_output_with_its_own_fence_and_label_is_left_out_whole(): void
    {
        $ticket = $this->ticket(['description' => self::description("first\n```\nCheck Output:\n".self::OUTPUT."\n```\nlast words")]);
        foreach ($this->readers($ticket) as $where => $text) {
            $this->assertWithheld($text, $where);
            $this->assertStringNotContainsString('last words', $text, $where);
            $this->assertKept($text, $where);
        }
    }

    public function test_the_page_keeps_one_whole_code_block(): void
    {
        $page = $this->page($this->ticket());
        $this->assertSame(1, substr_count($page, '<pre>'));
        $this->assertMatchesRegularExpression('~Message: Backup login failed\s*</code></pre>~', $page);
        $this->assertStringEndsWith('Message: Backup login failed ```', $this->mcp($this->ticket()));
    }

    /** The two columns disagree: the plain one has no label to cut at, so nothing of it is shown. */
    public function test_output_that_cannot_be_separated_is_never_shown(): void
    {
        $ticket = $this->ticket(['description' => 'Printed: '.self::OUTPUT, 'description_html' => '<p>Check Output:</p><p>'.self::OUTPUT.'</p>']);
        foreach ($this->readers($ticket) as $where => $text) {
            $this->assertWithheld($text, $where);
        }
        $this->assertStringNotContainsString('note-client', $this->page($ticket), 'an entry with no text is not shown');
        $this->assertSame([], $this->found('svc_backup'));

        // The other way round: the rendering has no label, the plain text does.
        $ticket = $this->ticket(['description_html' => '<p>Printed: '.self::OUTPUT.'</p>']);
        foreach ($this->readers($ticket) as $where => $text) {
            $this->assertWithheld($text, $where);
            $this->assertKept($text, $where);
        }
    }

    #[DataProvider('unchangedTickets')]
    public function test_a_ticket_with_nothing_to_withhold_is_unchanged(string $source, string $description): void
    {
        $html = '<p>'.nl2br(e($description)).'</p>';
        $flat = trim(preg_replace('/\s+/', ' ', $description));

        $ticket = $this->ticket(['source' => $source, 'description' => $description]);
        $this->assertSame($flat, $this->chatbot($ticket));
        $this->assertSame($flat, $this->mcp($ticket));
        $this->assertStringContainsString(MarkdownRenderer::render($description), $this->page($ticket));
        $this->assertSame([$ticket->id], $this->found('svc_backup'));

        $ticket->update(['description_html' => $html]);
        $this->assertStringContainsString($html, $this->page($ticket->fresh()));
    }

    public static function unchangedTickets(): array
    {
        $typed = "I ran it again.\nCheck Output:\n".self::OUTPUT;

        return [
            'typed in the portal' => ['portal', $typed],
            'sent by email' => ['email', $typed],
            'made by staff' => ['manual', $typed],
            'an alert with no output' => ['alert', 'Message: svc_backup could not sign in'],
        ];
    }

    #[DataProvider('alertSources')]
    public function test_portal_search_does_not_confirm_the_output(string $source): void
    {
        $ticket = $this->ticket(['source' => $source, 'search_keywords' => 'svc_backup backup']);
        $this->assertSame([], $this->found('svc_backup'));
        $this->assertSame([], $this->found('Example-Pass-1'));
        $this->assertSame([], $this->found('Severity svc_backup'));
        $this->assertSame([$ticket->id], $this->found('Severity'));
        $this->assertSame([$ticket->id], $this->found('T-'.$ticket->id));
    }

    public static function alertSources(): array
    {
        return ['alert' => ['alert'], 'tactical_rmm' => ['tactical_rmm']];
    }

    /** Forms of the label that the description is cut at but SQL does not place. */
    public function test_portal_search_skips_a_description_whose_output_it_cannot_place(): void
    {
        $this->ticket(['description' => "Message: quasar\n**Check** Output:\n".self::OUTPUT]);
        $this->ticket(['description' => "Message: quasar\n**Check** Output:\n".self::OUTPUT."\nCheck Output:\nmore"]);
        $this->assertSame([], $this->found('svc_backup'));
        $this->assertSame([], $this->found('quasar'));
        $this->assertCount(2, $this->found('Backup alert'));
    }

    /** The keywords are written from the whole description. */
    public function test_a_space_before_the_colon_does_not_open_the_keywords_to_search(): void
    {
        $ticket = $this->ticket(['description' => "Message: offline\n\nCheck Output :\n".self::OUTPUT, 'search_keywords' => 'svc_backup lexmark']);
        $this->assertSame([], $this->found('svc_backup'));
        $this->assertSame([], $this->found('lexmark'));
        $this->assertSame([$ticket->id], $this->found('Backup alert'));
    }

    public function test_no_portal_tool_hands_out_the_search_keywords(): void
    {
        $ticket = $this->ticket(['search_keywords' => 'lexmark']);
        $mcp = new PortalMcpToolExecutor($this->person);
        $chatbot = new PortalChatbotToolExecutor($this->client->id, true, $this->person->id);
        $answers = [
            'mcp list' => $mcp->execute('list_my_open_tickets', []),
            'mcp search' => $mcp->execute('search_my_tickets', ['query' => 'Backup']),
            'mcp ticket' => $mcp->execute('get_my_ticket', ['ticket_id' => $ticket->id]),
            'chatbot list' => $chatbot->execute('list_tickets', []),
            'chatbot ticket' => $chatbot->execute('get_ticket', ['ticket_id' => $ticket->id]),
        ];
        foreach ($answers as $where => $answer) {
            $json = json_encode($answer, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Backup alert', $json, $where);
            $this->assertStringNotContainsString('lexmark', $json, $where);
        }
    }

    public function test_portal_search_still_uses_the_keywords_of_other_tickets(): void
    {
        $mine = $this->ticket(['source' => 'portal', 'description' => 'The printed output is blank', 'search_keywords' => 'lexmark']);
        $alert = $this->ticket(['description' => 'Message: offline', 'search_keywords' => 'lexmark']);
        $this->assertEqualsCanonicalizing([$mine->id, $alert->id], $this->found('lexmark'));
    }

    public function test_staff_search_still_matches_the_output(): void
    {
        $ticket = $this->ticket();
        $this->assertSame([$ticket->id], Ticket::search('svc_backup')->pluck('id')->all());
        $this->assertStringContainsString(self::OUTPUT, $ticket->rendered_description);
    }
}
