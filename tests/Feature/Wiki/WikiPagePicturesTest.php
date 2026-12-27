<?php

namespace Tests\Feature\Wiki;

use App\Enums\WikiAuthorType;
use App\Enums\WikiFactSource;
use App\Enums\WikiFactStatus;
use App\Enums\WikiPageKind;
use App\Jobs\ComposeClientOverview;
use App\Jobs\MineTicketKnowledge;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WikiFact;
use App\Models\WikiPage;
use App\Services\Ai\AiClient;
use App\Services\Wiki\WikiOverviewComposer;
use App\Services\Wiki\WikiPageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Which pictures the wiki pages load. The rule itself: Tests\Unit\Helpers\StaffPagePicturesTest. */
class WikiPagePicturesTest extends TestCase
{
    use RefreshDatabase;

    private const LOGO = '![Outside logo](https://pictures.example.com/logo.png)';

    private const LOGO_LINK = '<a href="https://pictures.example.com/logo.png" target="_blank" rel="noopener noreferrer">Outside logo</a>';

    private const PIXEL = '<img src="https://pictures.example.com/open.gif?m=1" width="1" height="1" alt="">';

    private const PIXEL_LINK = '<a href="https://pictures.example.com/open.gif?m=1" target="_blank" rel="noopener noreferrer">[picture]</a>';

    private User $staff;

    private Client $client;

    /** @var list<string> The img tags of the empty search screen, read before a test stores a client or a wiki page. */
    private array $menuPictures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        Setting::setValue('wiki_enabled', '1');

        $this->staff = User::factory()->create()->refresh();
        $this->menuPictures = $this->imgTags($this->show(route('wiki.search')));
        foreach ($this->menuPictures as $picture) {
            $this->assertMatchesRegularExpression('~\ssrc="'.preg_quote(asset('images'), '~').'/[^"]*"~', $picture, 'a menu picture is from the images folder');
            $this->assertStringNotContainsString('srcset', $picture, 'a menu picture has one address');
        }
        $this->app['auth']->forgetGuards();
        $this->client = Client::factory()->create();
    }

    // ── A stored page ──

    public function test_a_page_loads_no_picture_that_is_not_an_attachment_and_stays_as_stored(): void
    {
        $body = "## Notes\n\n".self::LOGO.' '.self::PIXEL.' ![Own page]('.url('/wiki').") end\n";
        $page = $this->wikiPage(['body_md' => $body]);

        $shown = $this->show(route('wiki.show', $page->slug));

        $this->assertStringContainsString('<p>'.self::LOGO_LINK.' '.self::PIXEL_LINK.' Own page end</p>', $shown);
        $this->assertNoPicture($shown);
        $this->assertSame($body, $page->fresh()->body_md);
    }

    public function test_an_uploaded_attachment_still_shows(): void
    {
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id]);
        $upload = $this->actingAs($this->staff)
            ->post(route('tickets.attachments.store', $ticket), ['file' => UploadedFile::fake()->image('Front desk (2).png', 4, 4)], ['Accept' => 'application/json'])
            ->assertOk();
        $page = $this->wikiPage(['body_md' => "## Rack\n\n".$upload->json('markdown')."\n"]);

        $this->assertStringContainsString('<img src="'.$upload->json('url').'"', $this->show(route('wiki.show', $page->slug)));
    }

    public function test_every_way_a_page_is_opened(): void
    {
        $global = $this->wikiPage(['slug' => 'runbooks/setup', 'kind' => WikiPageKind::Runbook, 'body_md' => "## Accounts\n\nGlobal text\n\n".self::LOGO."\n\n## Hardware\n\nLaptop.\n"]);
        $address = route('clients.wiki.show', [$this->client, 'runbooks/setup']);

        $this->assertFiltered(1, $this->show(route('wiki.show', 'runbooks/setup')), 'a global page');
        $this->assertFiltered(1, $this->show($address), 'a global page, opened at a client');

        $this->wikiPage([
            'slug' => 'runbooks/setup', 'kind' => WikiPageKind::Deviation, 'parent_page_id' => $global->id,
            'body_md' => "## Hardware\n\nClient text\n\n".self::LOGO."\n",
        ], $this->client);

        $this->assertFiltered(2, $this->show($address), 'the client page, merged with the global page');
        $alone = $this->show($address.'?merged=0');
        $this->assertFiltered(1, $alone, 'the client page alone');
        $this->assertStringContainsString("<p>Client text</p>\n<p>".self::LOGO_LINK.'</p>', $alone);
        $this->assertStringNotContainsString('Global text', $alone);
    }

    public function test_the_layout_of_a_page_stays(): void
    {
        $this->wikiPage(['slug' => 'network', 'title' => 'Network']);
        $global = $this->wikiPage(['slug' => 'runbooks/setup', 'kind' => WikiPageKind::Runbook, 'body_md' => implode("\n\n", [
            '## Accounts', '### Mail', 'Use `net user` and see [[network|the network]].',
            "```\nping <host>\n  two\n```", "| Port | Use |\n|---|---|\n| 1 | Uplink |", "- one\n- two", '## Hardware', 'Laptop.',
        ])."\n"]);
        $this->wikiPage([
            'slug' => 'runbooks/setup', 'kind' => WikiPageKind::Deviation, 'parent_page_id' => $global->id,
            'body_md' => "## Hardware\n\nDesktop.\n",
        ], $this->client);

        $address = route('clients.wiki.show', [$this->client, 'runbooks/setup']);
        $layout = [
            '<h2>Accounts</h2>', '<h3>Mail</h3>', '<h2>Hardware</h2>',
            '<code>net user</code>', '<a href="'.route('wiki.show', 'network').'">the network</a>',
            "ping &lt;host&gt;\n  two\n</code></pre>",
            '<table>', '<th>Port</th>', '<td>Uplink</td>', '</table>', '<li>two</li>',
        ];

        foreach ([
            'the global page' => [route('wiki.show', 'runbooks/setup'), [...$layout, '<p>Laptop.</p>'], '<p>Desktop.</p>'],
            'the client page, merged with the global page' => [$address, [...$layout, '<em>Client deviation</em>', '<p>Desktop.</p>'], '<p>Laptop.</p>'],
            'the client page alone' => [$address.'?merged=0', ['<h2>Hardware</h2>', '<p>Desktop.</p>'], '<h2>Accounts</h2>'],
        ] as $place => [$opened, $parts, $absent]) {
            $shown = $this->show($opened);
            foreach ($parts as $part) {
                $this->assertStringContainsString($part, $shown, $place);
            }
            $this->assertStringNotContainsString($absent, $shown, $place);
        }
    }

    // ── The ways a program writes a page ──

    public function test_a_mined_fact(): void
    {
        Bus::fake([ComposeClientOverview::class]);
        Setting::setValue('wiki_auto_mine', '1');
        Setting::setEncrypted('ai_api_key', 'test-key');
        $statement = 'The label printer is by the door '.self::LOGO.' '.self::PIXEL;
        $this->aiAnswers(['facts' => [[
            'page' => 'infrastructure', 'anchor' => 'assets', 'subject_key' => 'asset:label-printer',
            'statement' => $statement, 'volatility' => 'durable', 'confidence' => 0.9,
        ]]]);
        $ticket = Ticket::factory()->create(['client_id' => $this->client->id, 'resolution' => 'Moved the label printer.']);

        MineTicketKnowledge::dispatchSync($ticket->id);

        $this->assertSame($statement, WikiFact::sole()->statement);
        $page = WikiPage::forClient($this->client->id)->where('slug', 'infrastructure')->sole();
        $this->assertStringContainsString('- '.$statement, $page->body_md);

        $shown = $this->show(route('clients.wiki.show', [$this->client, 'infrastructure']));
        $this->assertStringContainsString('<li>The label printer is by the door '.self::LOGO_LINK.' '.self::PIXEL_LINK.'</li>', $shown);
        $this->assertNoPicture($shown);
    }

    public function test_the_overview_the_ai_writes(): void
    {
        $overview = $this->wikiPage(['slug' => 'overview', 'kind' => WikiPageKind::Overview], $this->client);
        $this->fact($overview, 'One server.');
        $this->aiAnswers(['overview_md' => "## Stack\n\n".self::LOGO]);

        app(WikiOverviewComposer::class)->compose($this->client);

        $this->assertStringContainsString(self::LOGO, $overview->fresh()->body_md);
        $this->assertFiltered(1, $this->show(route('clients.wiki.show', [$this->client, 'overview'])));
    }

    public function test_the_site_notes_import(): void
    {
        $this->client->forceFill(['site_notes' => "Gate code is with the front desk.\n\n".self::LOGO])->save();

        $this->artisan('wiki:import-site-notes')->assertSuccessful();

        $this->assertStringContainsString(self::LOGO, WikiPage::forClient($this->client->id)->where('slug', 'notes')->sole()->body_md);
        $this->assertFiltered(1, $this->show(route('clients.wiki.show', [$this->client, 'notes'])));
    }

    // ── The places that show the text itself ──

    public function test_the_fact_review_and_the_other_wiki_screens_show_a_picture_as_plain_text(): void
    {
        $page = $this->wikiPage(['slug' => 'infrastructure', 'title' => 'Door '.self::PIXEL], $this->client);
        $statement = 'Door printer '.self::PIXEL;
        $this->fact($page, $statement);
        $current = $this->fact($page, 'Current '.$statement, ['status' => WikiFactStatus::Disputed]);
        $this->fact($page, 'Suggested '.$statement, [
            'status' => WikiFactStatus::Disputed, 'disputed_with_fact_id' => $current->id, 'source_type' => WikiFactSource::Ticket,
        ]);
        $pages = app(WikiPageService::class);
        // In the history the picture is a line that was added, then unchanged, removed and added again.
        foreach ([self::PIXEL, self::PIXEL."\n\nMore", 'More', self::PIXEL] as $text) {
            $pages->updateBody($page->fresh(), "## Notes\n\n".$text."\n", WikiAuthorType::System, null, 'Changed '.self::PIXEL);
        }
        $linking = $this->wikiPage(['slug' => 'linking', 'title' => 'Linking '.self::PIXEL], $this->client);
        $pages->updateBody($linking, "## Notes\n\n[[infrastructure]]\n", WikiAuthorType::System, null, 'Linked');

        $screens = [
            'fact review' => [route('clients.wiki.show', [$this->client, 'infrastructure']), ['>Door printer ', 'Current: Current Door printer ', '<strong>Suggested Door printer ', 'Linking ']],
            'list' => [route('clients.wiki.index', $this->client), ['Door ']],
            'search' => [route('wiki.search', ['q' => 'Door', 'client_id' => $this->client->id]), ['Door ', 'Door printer ']],
            'edit' => [route('wiki.edit', $page), ["\n\n"]],
            'history' => [route('wiki.history', $page), ['>+ ', '>− ', '>  ', 'Changed ']],
        ];
        foreach ($screens as $name => [$address, $before]) {
            $shown = $this->show($address);
            $this->assertNoPicture($shown, $name);
            foreach ($before as $text) {
                $this->assertStringContainsString($text.e(self::PIXEL), $shown, $name);
            }
        }
        $history = $this->show(route('wiki.history', $page));
        $this->assertSame(2, substr_count($history, '>+ '.e(self::PIXEL)), 'both added lines of the history');
    }

    public function test_the_other_texts_around_a_page_show_a_picture_as_plain_text(): void
    {
        $this->client->update(['name' => 'Client '.self::PIXEL]);
        $slug = 'slug <img src=slug.png>';
        $anchor = 'part <img src=part.png>';
        $page = $this->wikiPage(['slug' => $slug, 'title' => 'Notes'], $this->client);
        $this->fact($page, 'One server.', ['section_anchor' => $anchor]);
        $this->wikiPage(['slug' => 'shared', 'title' => 'Shared']);
        $name = 'Client '.e(self::PIXEL);

        $shown = $this->show(route('clients.wiki.show', [$this->client, $slug]));
        $this->assertNoPicture($shown, 'client page');
        $this->assertStringContainsString($name.' — Wiki</a>', $shown);
        $this->assertStringContainsString(e($slug).' · '.$name, preg_replace('/\s+/', ' ', $shown));
        $this->assertStringContainsString('>'.e(Str::headline($anchor)).': 1 unverified<', $shown);

        foreach ([
            'global page, opened at a client' => [route('clients.wiki.show', [$this->client, 'shared']), [$name.' — Wiki</a>', '· '.$name, '· shared']],
            'list' => [route('clients.wiki.index', $this->client), ['>'.$name.' — Wiki</h1>', '>'.e($slug).'</span>']],
            'search' => [route('wiki.search', ['q' => 'Notes', 'client_id' => $this->client->id]), ['— '.$name.'</h1>', '>'.$name.' · '.e($slug).'</span>']],
            'new page' => [route('wiki.create', ['client_id' => $this->client->id]), [$name.'</h1>']],
        ] as $screen => [$address, $texts]) {
            $shown = $this->show($address);
            $this->assertNoPicture($shown, $screen);
            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $shown, $screen);
            }
        }
    }

    // ── Helpers ──

    private function wikiPage(array $values, ?Client $client = null): WikiPage
    {
        $factory = WikiPage::factory();

        return ($client ? $factory->forClient($client) : $factory)->create($values);
    }

    private function fact(WikiPage $page, string $statement, array $values = []): WikiFact
    {
        return WikiFact::factory()->create($values + [
            'scope' => $page->scope, 'client_id' => $page->client_id, 'page_id' => $page->id,
            'section_anchor' => 'assets', 'statement' => $statement, 'status' => WikiFactStatus::Unverified,
        ]);
    }

    private function aiAnswers(array $answer): void
    {
        $ai = $this->mock(AiClient::class);
        $ai->shouldReceive('completeJson')->once()->andReturn($answer);
        $ai->shouldReceive('cumulativeInputTokens')->andReturn(5);
        $ai->shouldReceive('cumulativeOutputTokens')->andReturn(5);
        $ai->shouldReceive('cumulativeTotalTokens')->andReturn(10);
    }

    private function show(string $address): string
    {
        return (string) $this->actingAs($this->staff)->get($address)->assertOk()->getContent();
    }

    private function assertFiltered(int $times, string $shown, string $place = ''): void
    {
        $this->assertSame($times, substr_count($shown, self::LOGO_LINK), $place);
        $this->assertNoPicture($shown, $place);
    }

    /** The page has the same img tags as $menuPictures. */
    private function assertNoPicture(string $shown, string $place = ''): void
    {
        $this->assertSame($this->menuPictures, $this->imgTags($shown), $place);
    }

    /** @return list<string> */
    private function imgTags(string $html): array
    {
        preg_match_all('~<img\b[^>]*~i', $html, $tags);

        return $tags[0];
    }
}
