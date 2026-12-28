<?php

namespace Tests\Feature\ClientReport;

use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\User;
use App\Services\ClientReportService;
use App\Services\EmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The email button sends the report text that was on the page. The AI stand-in
 * gives a different answer on every call, so a report that is built again can
 * never equal the shown one.
 */
class ClientReportSendsShownTextTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = '2026-03-02';

    private const REPLACED = 'The report below was built just now. It is not the one from the email attempt.';

    private int $aiCalls = 0;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    private bool $mailFails = false;

    private User $user;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->user = User::factory()->create();
        $this->client = $this->clientWithContact('Acme Corp', 'pat@example.test');

        $this->partialMock(ClientReportService::class, function ($mock): void {
            $mock->shouldReceive('generateRecommendations')
                ->andReturnUsing(fn (): string => '- AI answer number '.(++$this->aiCalls).' for "R&D" <team>');
        });

        $mail = Mockery::mock(EmailService::class);
        $mail->shouldReceive('sendNew')->andReturnUsing(function (string $to, string $subject, string $body): Email {
            if ($this->mailFails) {
                throw new \RuntimeException('mailbox busy');
            }
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];

            return new Email;
        });
        $this->app->instance(EmailService::class, $mail);

        $this->actingAs($this->user);
    }

    private function clientWithContact(string $name, string $email): Client
    {
        $client = Client::create(['name' => $name]);
        Person::create([
            'client_id' => $client->id,
            'first_name' => 'Pat',
            'last_name' => 'Primary',
            'email' => $email,
            'is_primary' => true,
            'is_active' => true,
        ]);

        return $client;
    }

    private function open(?Client $client = null, string $week = self::WEEK): TestResponse
    {
        return $this->get(route('clients.weekly-report', ['client' => $client ?? $this->client, 'week' => $week]))->assertOk();
    }

    /** The report text as the page's HTML carries it. */
    private function pageText(TestResponse $page): string
    {
        $this->assertSame(1, preg_match('~<textarea id="report-markdown"[^>]*>(.*?)</textarea>~s', $page->getContent(), $m));

        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
    }

    /** The fields of the page's own email form. @return array<string, string> */
    private function form(TestResponse $page): array
    {
        preg_match_all('~<input type="hidden" name="(week|shown)" value="([^"]*)"~', $page->getContent(), $m);

        return array_combine($m[1], $m[2]);
    }

    /** @param array<string, mixed> $fields */
    private function press(array $fields, ?Client $client = null): TestResponse
    {
        return $this->post(route('clients.weekly-report.email', $client ?? $this->client), $fields);
    }

    private function assertNothingSent(TestResponse $response, int $aiCallsBefore): void
    {
        $response->assertRedirect();
        $this->assertStringStartsWith('Nothing was sent:', (string) session('error'));
        $response->assertSessionMissing('success');
        $this->assertSame([], $this->sent);
        $this->assertSame($aiCallsBefore, $this->aiCalls, 'The send request asked the AI.');
    }

    public function test_the_mail_is_the_text_on_the_page(): void
    {
        $page = $this->open();
        $shown = $this->pageText($page);
        $this->assertStringContainsString('AI answer number 1 for "R&D" <team>', $shown);

        $this->press($this->form($page))->assertSessionHas('success');

        $this->assertCount(1, $this->sent);
        $this->assertSame($shown, $this->sent[0]['body']);
        $this->assertSame('pat@example.test', $this->sent[0]['to']);
        $this->assertSame('Weekly Service Report — Mar 2–Mar 8, 2026', $this->sent[0]['subject']);
    }

    public function test_sending_and_the_page_after_it_do_not_ask_the_ai(): void
    {
        $page = $this->open();
        $this->assertSame(1, $this->aiCalls);

        $response = $this->press($this->form($page));
        $this->assertSame(1, $this->aiCalls, 'The send request asked the AI.');

        $after = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Weekly report emailed to pat@example.test.');
        $this->assertSame(1, $this->aiCalls, 'The page after the send asked the AI.');
        $this->assertSame($this->sent[0]['body'], $this->pageText($after));
        $after->assertDontSee(self::REPLACED);

        // A later visit is an ordinary one and builds a new report.
        $this->assertStringContainsString('AI answer number 2', $this->pageText($this->open()));
    }

    public function test_after_a_failed_send_the_same_text_can_be_sent_again(): void
    {
        $page = $this->open();
        $this->mailFails = true;
        $response = $this->press($this->form($page))->assertSessionHas('error', 'Email delivery failed: mailbox busy');
        $this->assertSame([], $this->sent);

        $this->mailFails = false;
        $after = $this->get($response->headers->get('Location'));
        $this->press($this->form($after))->assertSessionHas('success');

        $this->assertSame($this->pageText($page), $this->sent[0]['body']);
    }

    public function test_two_open_pages_each_send_their_own_text(): void
    {
        $first = $this->open();
        $second = $this->open();
        $this->assertNotSame($this->pageText($first), $this->pageText($second));

        $this->press($this->form($first));
        $this->press($this->form($second));

        $this->assertSame([$this->pageText($first), $this->pageText($second)], array_column($this->sent, 'body'));
    }

    public function test_nothing_is_sent_when_the_shown_text_is_gone(): void
    {
        $page = $this->open();
        Cache::flush();

        $response = $this->press($this->form($page));

        $this->assertNothingSent($response, 1);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('The report below was built just now and can differ from the one you saw. Read it, then email it.')
            ->assertDontSee(self::REPLACED);
    }

    public function test_the_shown_text_can_be_sent_for_thirty_minutes(): void
    {
        $this->freezeTime();
        $page = $this->open();
        $this->travel(29)->minutes();
        $this->press($this->form($page))->assertSessionHas('success');
        $this->assertCount(1, $this->sent);
        $this->sent = [];

        $this->travel(59)->seconds();
        $this->press($this->form($page))->assertSessionHas('success');
        $this->sent = [];

        $this->travel(1)->seconds();
        $this->assertNothingSent($this->press($this->form($page)), 1);
    }

    public function test_the_page_after_a_send_does_not_make_the_text_last_longer(): void
    {
        $this->freezeTime();
        $page = $this->open();
        $this->travel(29)->minutes();
        $after = $this->get($this->press($this->form($page))->headers->get('Location'))->assertOk();
        $this->assertSame($this->form($page), $this->form($after));
        $this->sent = [];

        $this->travel(1)->minutes();
        $this->assertNothingSent($this->press($this->form($after)), 1);
    }

    public function test_the_page_says_so_when_the_sent_text_is_gone_by_then(): void
    {
        $this->freezeTime();
        $page = $this->open();
        $this->travel(30 * 60 - 1)->seconds();
        $response = $this->press($this->form($page))->assertSessionHas('success');
        $this->travel(1)->seconds();

        $after = $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee('Weekly report emailed to pat@example.test.')
            ->assertSee(self::REPLACED);

        $this->assertNotSame($this->sent[0]['body'], $this->pageText($after));
        $this->press($this->form($after))->assertSessionHas('success');
        $this->assertSame($this->pageText($after), $this->sent[1]['body']);
    }

    public function test_the_button_sends_what_is_shown_when_another_page_opened_before_the_page_after_a_send(): void
    {
        $response = $this->press($this->form($this->open()))->assertSessionHas('success');
        $this->open($this->clientWithContact('Other Corp', 'other@example.test'));

        $after = $this->get($response->headers->get('Location'))->assertOk()->assertDontSee(self::REPLACED);

        // The button still sends what the page shows, not the earlier text.
        $this->assertStringContainsString('AI answer number 3 ', $this->pageText($after));
        $this->press($this->form($after))->assertSessionHas('success');
        $this->assertSame($this->pageText($after), $this->sent[1]['body']);
    }

    /** @return array<string, array{int, int}> */
    public static function pressOrders(): array
    {
        return ['older report last' => [1, 0], 'newer report last' => [0, 1]];
    }

    #[DataProvider('pressOrders')]
    public function test_after_two_email_attempts_the_page_shows_the_report_of_the_last_one(int $first, int $last): void
    {
        $pages = [$this->open(), $this->open()];
        $response = $this->press($this->form($pages[$first]))->assertSessionHas('success');
        $this->press($this->form($pages[$last]))->assertSessionHas('success');

        $after = $this->get($response->headers->get('Location'))->assertOk()->assertDontSee(self::REPLACED);

        $this->assertSame($this->pageText($pages[$last]), $this->pageText($after));
        $this->assertSame($this->form($pages[$last]), $this->form($after));
        $this->assertSame(2, $this->aiCalls);
    }

    public function test_the_page_shows_a_kept_text_only_for_its_own_client_and_week(): void
    {
        $id = $this->form($this->open())['shown'];
        $other = $this->clientWithContact('Other Corp', 'other@example.test');

        // The id in the session is not tied to a page, so these two pages show the notice too.
        $page = $this->withSession(['weekly_report_shown' => $id])->open($other);
        $this->assertStringContainsString('AI answer number 2 ', $this->pageText($page->assertSee(self::REPLACED)));

        $page = $this->withSession(['weekly_report_shown' => $id])->open(week: '2026-03-09');
        $this->assertStringContainsString('AI answer number 3 ', $this->pageText($page->assertSee(self::REPLACED)));

        $page = $this->withSession(['weekly_report_shown' => $id])->open();
        $this->assertStringContainsString('AI answer number 1 ', $this->pageText($page->assertDontSee(self::REPLACED)));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unusableWeeks(): array
    {
        return ['no week' => [[]], 'blank week' => [['week' => ' ']], 'a week that is not a date' => [['week' => 'not-a-date']]];
    }

    /** @param array<string, string> $query */
    #[DataProvider('unusableWeeks')]
    public function test_a_page_without_a_usable_week_shows_a_new_report_and_says_so_after_a_send(array $query): void
    {
        // The kept report is for the current week, which is also the week this page falls back to.
        $this->travelTo(self::WEEK.' 12:00:00');
        $page = $this->open();
        $this->press($this->form($page))->assertSessionHas('weekly_report_shown', $this->form($page)['shown']);

        $after = $this->get(route('clients.weekly-report', ['client' => $this->client] + $query))->assertOk()->assertSee(self::REPLACED);

        $this->assertSame(self::WEEK, $this->form($after)['week']);
        $this->assertStringContainsString('AI answer number 2 ', $this->pageText($after));
        $this->assertNotSame($this->form($page)['shown'], $this->form($after)['shown']);
    }

    public function test_the_cache_drops_the_kept_texts_after_thirty_minutes(): void
    {
        $this->freezeTime();
        $this->open();
        $key = 'client-weekly-reports-shown:'.$this->user->id;
        $this->assertCount(1, Cache::get($key));

        $this->travel(30 * 60 - 1)->seconds();
        $this->assertCount(1, Cache::get($key));

        $this->travel(1)->seconds();
        $this->assertNull(Cache::get($key));
    }

    public function test_a_later_page_does_not_make_an_older_one_last_longer(): void
    {
        $this->freezeTime();
        $page = $this->open();
        $this->travel(20)->minutes();
        $this->open();
        $this->travel(10)->minutes();

        $this->assertNothingSent($this->press($this->form($page)), 2);
    }

    public function test_the_last_ten_shown_reports_are_kept(): void
    {
        $forms = [];
        for ($i = 0; $i < 11; $i++) {
            $forms[] = $this->form($this->open());
        }

        $this->assertNothingSent($this->press($forms[0]), 11);
        $this->press($forms[1])->assertSessionHas('success');
        $this->assertStringContainsString('AI answer number 2 ', $this->sent[0]['body']);
    }

    public function test_nothing_is_sent_for_another_user(): void
    {
        $form = $this->form($this->open());

        $this->actingAs(User::factory()->create());

        $this->assertNothingSent($this->press($form), 1);
    }

    public function test_nothing_is_sent_for_another_client(): void
    {
        $form = $this->form($this->open());
        $other = $this->clientWithContact('Other Corp', 'other@example.test');

        $this->assertNothingSent($this->press($form, $other), 1);
    }

    public function test_nothing_is_sent_for_another_week(): void
    {
        $form = $this->form($this->open());

        $this->assertNothingSent($this->press(['week' => '2026-03-09'] + $form), 1);
        $this->assertNothingSent($this->press(['week' => '2026-02-23'] + $form), 1);
    }

    public function test_a_missing_week_is_not_read_as_the_current_one(): void
    {
        $form = $this->form($this->open(week: now()->toDateString()));

        $this->assertNothingSent($this->press(['shown' => $form['shown']]), 1);
    }

    public function test_nothing_is_sent_without_a_usable_week_or_id(): void
    {
        $form = $this->form($this->open());

        foreach ([
            ['week' => self::WEEK],
            ['shown' => $form['shown']],
            ['week' => 'not a date'] + $form,
            ['shown' => ''] + $form,
            ['shown' => [$form['shown']]] + $form,
            ['shown' => $form['shown'].'.'] + $form,
            ['shown' => str_repeat('a', 40)] + $form,
        ] as $fields) {
            $this->assertNothingSent($this->press($fields), 1);
        }
    }
}
