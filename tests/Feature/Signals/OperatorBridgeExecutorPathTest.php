<?php

namespace Tests\Feature\Signals;

use App\Models\Client as ClientModel;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Agent\Escalation\OperatorDelivery;
use App\Services\Chet\OperatorBridgeToolExecutor;
use App\Services\Chet\OperatorBridgeTools;
use App\Services\Graph\GraphClient;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\Notify\TeamsText;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #8676 (the #8616 r2 follow-ups), groups 4 and 5.
 *
 * Group 4: post_to_operator and teams_post_message run end to end through their
 * real executor with CRLF, tab and end-of-text whitespace bodies, and the text is
 * read as the vendor fake receives it (the Bot Framework activity).
 *
 * Group 5: the post_to_operator description clauses no other test pins: the
 * category label, the @mention that depends on the recipient lookup, the
 * characters that "become spaces", and the server-built email subject and
 * webhook card title and summary.
 *
 * Every transport is a fake. Bot Framework: an Http::fake() callback answers
 * every request, so no Http request reaches the network. It has four arms: the
 * login.microsoftonline.com token URL gets 200 with a token; a /members/ lookup
 * is recorded and gets 200 with the member while memberFound is true (404
 * otherwise); the /activities post is recorded and gets 201; any other URL gets
 * 404. Teams webhook and Graph
 * sendMail: the real TeamsNotifier and GraphClient on a Guzzle MockHandler that
 * records each request, with fixed response queues: 4 for the webhook, and 1
 * token response plus 8 sendMail responses for Graph. All data is synthetic.
 */
class OperatorBridgeExecutorPathTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICE_URL = 'https://smba.trafficmanager.net/amer/';

    private const CONVERSATION = '19:operator-chat@thread.v2';

    private const WEBHOOK_URL = 'https://hooks.example.test/operator';

    private const MAILBOX = 'psa@example.test';

    private User $operator;

    /** @var array<int, array<string, mixed>> Bot Framework activities, as posted. */
    private array $activities = [];

    /** @var array<int, string> Member lookup URLs, as requested. */
    private array $memberLookups = [];

    /** Whether the fake Bot Framework finds the operator in the conversation. */
    private bool $memberFound = true;

    /** @var \ArrayObject<int, array<string, mixed>> Teams webhook requests. */
    private \ArrayObject $webhook;

    /** @var \ArrayObject<int, array<string, mixed>> Graph requests (token and sendMail). */
    private \ArrayObject $graph;

    protected function setUp(): void
    {
        parent::setUp();
        // Load-path proof: these classes come from this tree, not a shared vendor's app/.
        foreach ([OperatorBridgeToolExecutor::class, OperatorDelivery::class, TeamsText::class, TeamsNotifier::class] as $class) {
            $this->assertStringStartsWith(base_path('app/'), (new \ReflectionClass($class))->getFileName());
        }

        // The production bot config: legacy bot off, Chet routing on, no persona.
        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '1');
        Setting::setValue('teams_bot_app_id', 'bot-app-id');
        Setting::setValue('teams_bot_tenant_id', 'tenant-1');
        Setting::setEncrypted('teams_bot_client_secret', 'synthetic-secret');
        Setting::setValue('teams_chet_conversation_id', self::CONVERSATION);
        Setting::setValue('teams_escalation_service_url', self::SERVICE_URL);
        Setting::setValue('graph_mailbox', self::MAILBOX);

        // The posting name is the AI actor's name: a synthetic "Chet".
        $actor = User::factory()->create(['name' => 'Chet', 'email' => 'actor@example.test']);
        Setting::setValue('triage_system_user_id', (string) $actor->id);
        $this->operator = User::factory()->create(['name' => 'Op Erator', 'email' => 'operator@example.test', 'microsoft_id' => 'oid-operator']);
        Setting::setValue('technician_escalation_judgment_user', (string) $this->operator->id);

        $this->fakeBotFramework();
        $this->webhook = $this->fakeTeamsWebhook();
        $this->graph = $this->fakeGraph();
    }

    private function fakeBotFramework(): void
    {
        $this->activities = [];
        $this->memberLookups = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://login.microsoftonline.com/')) {
                return Http::response(['access_token' => 'bf-token', 'expires_in' => 3600]);
            }
            if (str_contains($request->url(), '/members/')) {
                $this->memberLookups[] = $request->url();

                return $this->memberFound
                    ? Http::response(['id' => '29:member-operator', 'name' => 'Op Erator'])
                    : Http::response([], 404);
            }
            if (str_ends_with($request->url(), '/activities')) {
                $this->activities[] = ['url' => $request->url(), 'body' => $request->data()];

                return Http::response(['id' => '1727740000000'], 201);
            }

            return Http::response([], 404);
        });
    }

    /** The real TeamsNotifier on a Guzzle MockHandler that answers 200 and records each request. */
    private function fakeTeamsWebhook(): \ArrayObject
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 4, new Response(200))));
        $stack->push(Middleware::history($history));
        $this->app->instance(TeamsNotifier::class, new TeamsNotifier(new Client(['handler' => $stack])));

        return $history;
    }

    /** The real GraphClient (and so the real EmailService::sendNew) on a recording MockHandler. */
    private function fakeGraph(): \ArrayObject
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], (string) json_encode(['access_token' => 'graph-token', 'expires_in' => 3600])),
            ...array_fill(0, 8, new Response(202)),
        ]));
        $stack->push(Middleware::history($history));
        $this->app->instance(GraphClient::class, new GraphClient([
            'tenant_id' => 'tenant-1',
            'client_id' => 'graph-client',
            'client_secret' => 'synthetic-graph-secret',
            'request_timeout' => 5,
            'token_timeout' => 5,
            'handler' => $stack,
        ], new Repository(new ArrayStore)));

        return $history;
    }

    private function execute(string $tool, array $input): array
    {
        return app(OperatorBridgeToolExecutor::class)->execute($tool, $input);
    }

    /** The single Bot Framework activity this test posted. */
    private function onlyActivity(): array
    {
        $this->assertCount(1, $this->activities, 'exactly one Teams activity');

        return $this->activities[0]['body'];
    }

    /** @return array<int, array<string, mixed>> The JSON payloads of the Graph sendMail requests. */
    private function sentMail(): array
    {
        $mail = [];
        foreach ($this->graph as $entry) {
            if (str_ends_with($entry['request']->getUri()->getPath(), '/sendMail')) {
                $mail[] = json_decode((string) $entry['request']->getBody(), true);
            }
        }

        return $mail;
    }

    /** @return array<int, array<string, mixed>> The JSON payloads of the Teams webhook requests. */
    private function webhookCards(): array
    {
        return array_map(fn (array $entry) => json_decode((string) $entry['request']->getBody(), true), $this->webhook->getArrayCopy());
    }

    private function description(string $tool): string
    {
        return (string) collect(OperatorBridgeTools::definitions())->firstWhere('name', $tool)['description'];
    }

    /**
     * Group 4, post_to_operator: the whitespace rule through the executor. Category
     * reply has no prefix and no recipient, so the activity text is the escaped
     * message alone. Each case's body reaches the executor untrimmed (no HTTP
     * TrimStrings in between).
     *
     * @return array<string, array{string, string}>
     */
    public static function postToOperatorWhitespaceCases(): array
    {
        return [
            'single CRLF becomes a space' => ["First line\r\nSecond line", 'First line Second line'],
            'two CRLFs become one space' => ["First line\r\n\r\nSecond line", 'First line Second line'],
            'single LF is kept' => ["First line\nSecond line", "First line\nSecond line"],
            'single tab is kept' => ["a\tb", "a\tb"],
            'two tabs become one space' => ["a\t\tb", 'a b'],
            'space tab space becomes one space' => ["a \t b", 'a b'],
            'two vertical tabs become one space' => ["a\v\vb", 'a b'],
            'two form feeds become one space' => ["a\f\fb", 'a b'],
            'tab and CRLF at the end are removed' => ["Hello there\t\r\n", 'Hello there'],
            'spaces, tabs and NUL at both ends are removed' => [" \t\0Hello there \t\0", 'Hello there'],
            // The bracket becomes a space at the end, and the escape trims it.
            'a character that becomes a space at the end is trimmed' => ["Hello there (\t", 'Hello there'],
            'a CRLF sign-off is removed' => ["Thanks\r\n-- Chet\r\n", 'Thanks'],
            'a CR sign-off is removed' => ["Thanks\r-- Chet", 'Thanks'],
            'a tab-indented sign-off is removed' => ["Thanks\t\n\t-- Chet\t", 'Thanks'],
            'whitespace before the sign-off line is removed' => ["Thanks \t\r\n— chet!", 'Thanks'],
            // The message is trimmed before sign-offs are removed, so this one keeps its sign-off.
            'a sign-off preceded only by trimmed characters is kept' => ["\r\n\t-- Chet\r\n", '-- Chet'],
        ];
    }

    #[DataProvider('postToOperatorWhitespaceCases')]
    public function test_post_to_operator_applies_the_whitespace_and_sign_off_rules_on_the_posted_activity(string $message, string $expected): void
    {
        $out = $this->execute('post_to_operator', ['category' => 'reply', 'message' => $message]);

        $this->assertTrue($out['posted']);
        $activity = $this->onlyActivity();
        $this->assertSame($expected, $activity['text']);
        $this->assertStringContainsString(rawurlencode(self::CONVERSATION), $this->activities[0]['url']);
        // reply has no recipient: no lookup, no mention, no email.
        $this->assertArrayNotHasKey('entities', $activity);
        $this->assertSame([], $this->memberLookups);
        $this->assertSame([], $this->sentMail());
    }

    /**
     * Group 4, teams_post_message: the body is trimmed at both ends and the
     * sign-off rule applied; interior whitespace is posted as written (no escape).
     *
     * @return array<string, array{string, string}>
     */
    public static function teamsPostMessageWhitespaceCases(): array
    {
        return [
            'interior CRLF is kept' => ["First line\r\nSecond line", "First line\r\nSecond line"],
            'interior blank CRLF line is kept' => ["First line\r\n\r\nSecond line", "First line\r\n\r\nSecond line"],
            'interior tabs are kept' => ["a\t\tb", "a\t\tb"],
            'indentation is kept' => ["List:\n\t- one\n\t- two", "List:\n\t- one\n\t- two"],
            'whitespace at both ends is removed' => [" \t\r\nHello there \t\r\n", 'Hello there'],
            'NUL and vertical tab at the ends are removed' => ["\0\vHello there\v\0", 'Hello there'],
            'a CRLF sign-off is removed' => ["Thanks\r\n-- Chet\r\n", 'Thanks'],
            'a CR sign-off is removed' => ["Thanks\r-- Chet", 'Thanks'],
            'a tab-indented sign-off is removed' => ["Thanks\t\n\t-- Chet\t", 'Thanks'],
            // Removal cuts at the line break; the spaces and tab before it are then removed.
            'whitespace before the sign-off line is removed' => ["Thanks \t\r\n— chet!", 'Thanks'],
            'interior CRLF survives a sign-off removal' => ["One\r\n\tTwo\r\n-- Chet", "One\r\n\tTwo"],
            'a sign-off preceded only by trimmed characters is kept' => ["\r\n\t-- Chet\r\n", '-- Chet'],
        ];
    }

    #[DataProvider('teamsPostMessageWhitespaceCases')]
    public function test_teams_post_message_applies_the_trim_and_sign_off_rules_on_the_posted_activity(string $body, string $expected): void
    {
        $out = $this->execute('teams_post_message', ['chat_or_channel' => 'operator', 'body' => $body]);

        $this->assertTrue($out['posted']);
        $activity = $this->onlyActivity();
        $this->assertSame($expected, $activity['text']);
        $this->assertSame('markdown', $activity['textFormat']);
        $this->assertStringContainsString(rawurlencode(self::CONVERSATION), $this->activities[0]['url']);
        $this->assertSame([], $this->sentMail());
        $this->assertCount(0, $this->webhook);
    }

    /**
     * Group 5: "post_to_operator labels each post with its category (except reply)".
     * daily_report has no recipient, so the activity is the label and the message only.
     */
    public function test_each_category_except_reply_labels_the_post(): void
    {
        $this->assertStringContainsString('post_to_operator labels each post with its category (except reply)', $this->description('post_to_operator'));
        $this->assertStringContainsString('The server then adds the category prefix (none for reply)', $this->description('post_to_operator'));

        // Escalation and steer request are mentioned; the lookup is switched off here so
        // the activity shows the label alone (the mention is pinned below).
        $this->memberFound = false;
        $cases = [
            'escalation' => 'Escalation: Synthetic update.',
            'steer_request' => 'Steer request: Synthetic update.',
            'daily_report' => 'Daily report: Synthetic update.',
            'reply' => 'Synthetic update.',
        ];
        foreach ($cases as $category => $expected) {
            $this->activities = [];
            $out = $this->execute('post_to_operator', ['category' => $category, 'message' => 'Synthetic update.']);

            $this->assertTrue($out['posted'], $category);
            $this->assertSame($expected, $this->onlyActivity()['text'], $category);
        }
    }

    /** Group 5: the label sits before the ticket context, which reply carries alone. */
    public function test_the_category_label_precedes_the_ticket_context(): void
    {
        $this->memberFound = false;
        $ticket = $this->ticket();

        $this->execute('post_to_operator', ['category' => 'daily_report', 'message' => 'Synthetic update.', 'ticket_id' => $ticket->id]);
        $this->assertSame("Daily report on #{$ticket->id} (Fixture Client - Fixture subject): Synthetic update.", $this->onlyActivity()['text']);

        $this->activities = [];
        $this->execute('post_to_operator', ['category' => 'reply', 'message' => 'Synthetic update.', 'ticket_id' => $ticket->id]);
        $this->assertSame("#{$ticket->id} (Fixture Client - Fixture subject): Synthetic update.", $this->onlyActivity()['text']);
    }

    /**
     * Group 5: "@mentions the category recipient when the Teams bot can look them up".
     * With a resolvable recipient: the lookup is for the recipient's object id, and
     * the activity carries the <at> prefix and a matching server-built entity.
     */
    public function test_a_resolvable_recipient_is_mentioned(): void
    {
        $this->assertStringContainsString('@mentions the category recipient when the Teams bot can look them up, and also EMAILS them', $this->description('post_to_operator'));

        $out = $this->execute('post_to_operator', ['category' => 'escalation', 'message' => 'Need eyes.']);

        $this->assertTrue($out['posted']);
        $this->assertCount(1, $this->memberLookups);
        $this->assertStringEndsWith('/v3/conversations/'.rawurlencode(self::CONVERSATION).'/members/oid-operator', $this->memberLookups[0]);
        $activity = $this->onlyActivity();
        $this->assertSame('<at>Op Erator</at> Escalation: Need eyes.', $activity['text']);
        $this->assertSame([[
            'type' => 'mention',
            'mentioned' => ['id' => '29:member-operator', 'name' => 'Op Erator'],
            'text' => '<at>Op Erator</at>',
        ]], $activity['entities']);
        $this->assertSame(['operator@example.test'], $this->mailRecipients());
    }

    /** Group 5: the lookup finds nobody, so nobody is mentioned; the post and the email still go. */
    public function test_a_recipient_the_bot_cannot_look_up_is_not_mentioned(): void
    {
        $this->memberFound = false;

        $out = $this->execute('post_to_operator', ['category' => 'steer_request', 'message' => 'Need eyes.']);

        $this->assertTrue($out['posted']);
        $this->assertCount(1, $this->memberLookups);
        $activity = $this->onlyActivity();
        $this->assertSame('Steer request: Need eyes.', $activity['text']);
        $this->assertArrayNotHasKey('entities', $activity);
        $this->assertSame(['operator@example.test'], $this->mailRecipients());
    }

    /** Group 5: a recipient with no Entra object id cannot be looked up: no lookup, no mention. */
    public function test_a_recipient_without_an_object_id_is_not_looked_up_or_mentioned(): void
    {
        $this->operator->update(['microsoft_id' => null]);

        $this->execute('post_to_operator', ['category' => 'escalation', 'message' => 'Need eyes.']);

        $this->assertSame([], $this->memberLookups);
        $activity = $this->onlyActivity();
        $this->assertSame('Escalation: Need eyes.', $activity['text']);
        $this->assertArrayNotHasKey('entities', $activity);
        $this->assertSame(['operator@example.test'], $this->mailRecipients());
    }

    /** Group 5: daily_report and reply have no category recipient: no lookup, no mention, no email. */
    public function test_a_category_without_a_recipient_mentions_nobody(): void
    {
        foreach (['daily_report', 'reply'] as $category) {
            $this->activities = [];
            $this->execute('post_to_operator', ['category' => $category, 'message' => 'Need eyes.']);

            $activity = $this->onlyActivity();
            $this->assertStringNotContainsString('<at>', $activity['text'], $category);
            $this->assertArrayNotHasKey('entities', $activity, $category);
        }
        $this->assertSame([], $this->memberLookups);
        $this->assertSame([], $this->sentMail());
    }

    /** @return array<string, array{string}> */
    public static function becomeSpaceCharacters(): array
    {
        $cases = [];
        foreach (['<', '>', '[', ']', '(', ')', '*', '_', '`'] as $char) {
            $cases["'{$char}'"] = [$char];
        }

        return $cases;
    }

    /**
     * Group 5: "< > [ ] ( ) * _ and backticks become spaces". One character at a time
     * between two words, through the executor to the posted activity and the email.
     */
    #[DataProvider('becomeSpaceCharacters')]
    public function test_each_listed_character_becomes_a_space(string $char): void
    {
        $this->assertStringContainsString('< > [ ] ( ) * _ and backticks become spaces', $this->description('post_to_operator'));

        $this->execute('post_to_operator', ['category' => 'escalation', 'message' => "left{$char}right"]);

        $this->assertSame('<at>Op Erator</at> Escalation: left right', $this->onlyActivity()['text']);
        $this->assertStringContainsString('Escalation: left right', $this->sentMail()[0]['message']['body']['content']);
    }

    /** Group 5: the same characters, all at once and in their markdown shapes. */
    public function test_markdown_built_from_the_listed_characters_reaches_teams_as_plain_words(): void
    {
        $this->execute('post_to_operator', ['category' => 'reply', 'message' => '<b>bold</b> [link](https://example.test) *em* _u_ `code`']);

        $this->assertSame('b bold /b link https://example.test em u code', $this->onlyActivity()['text']);
    }

    /** @return array<string, array{string, bool, string}> */
    public static function subjectCases(): array
    {
        return [
            'escalation' => ['escalation', false, 'Chet - Escalation'],
            'escalation on a ticket' => ['escalation', true, 'Chet - Escalation - ticket #{id}'],
            'steer request on a ticket' => ['steer_request', true, 'Chet - Steer request - ticket #{id}'],
        ];
    }

    /**
     * Group 5: "builds the email subject ... itself (posting name, category and any
     * ticket number)". The subject Graph sendMail receives.
     */
    #[DataProvider('subjectCases')]
    public function test_the_server_builds_the_email_subject(string $category, bool $withTicket, string $expected): void
    {
        $this->assertStringContainsString('builds the email subject and the webhook card title and summary itself (posting name, category and any ticket number)', $this->description('post_to_operator'));
        $input = ['category' => $category, 'message' => 'Subject: caller text never becomes the subject'];
        if ($withTicket) {
            $input['ticket_id'] = $this->ticket()->id;
        }

        $this->execute('post_to_operator', $input);

        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame(str_replace('{id}', (string) ($input['ticket_id'] ?? ''), $expected), $mail[0]['message']['subject']);
        $this->assertSame('operator@example.test', $mail[0]['message']['toRecipients'][0]['emailAddress']['address']);
    }

    /** Group 5: the posting name in the subject is escaped like the rest of the post. */
    public function test_the_posting_name_in_the_subject_is_escaped(): void
    {
        User::query()->whereKey((int) Setting::getValue('triage_system_user_id'))->update(['name' => '[Chet](x) *AI*']);

        $this->execute('post_to_operator', ['category' => 'escalation', 'message' => 'Need eyes.']);

        $this->assertSame('Chet x AI - Escalation', $this->sentMail()[0]['message']['subject']);
    }

    /**
     * Group 5: "builds ... the webhook card title and summary itself". With no bot
     * lane and no conversation the post goes to the Teams webhook; the MessageCard
     * title and summary are the server-built subject, and the card text is the post.
     */
    #[DataProvider('subjectCases')]
    public function test_the_server_builds_the_webhook_card_title_and_summary(string $category, bool $withTicket, string $expected): void
    {
        Setting::setValue('teams_chet_routing_enabled', '0');
        Setting::setValue('teams_chet_conversation_id', '');
        Setting::setValue('technician_teams_webhook_url', self::WEBHOOK_URL);
        $input = ['category' => $category, 'message' => 'Synthetic update.'];
        $label = $category === 'escalation' ? 'Escalation' : 'Steer request';
        $prefix = $label.': ';
        if ($withTicket) {
            $ticket = $this->ticket();
            $input['ticket_id'] = $ticket->id;
            $prefix = "{$label} on #{$ticket->id} (Fixture Client - Fixture subject): ";
        }

        $out = $this->execute('post_to_operator', $input);

        $this->assertTrue($out['posted']);
        $this->assertSame([], $this->activities);
        $cards = $this->webhookCards();
        $this->assertCount(1, $cards);
        $this->assertSame(self::WEBHOOK_URL, (string) $this->webhook[0]['request']->getUri());
        $title = str_replace('{id}', (string) ($input['ticket_id'] ?? ''), $expected);
        $this->assertSame($title, $cards[0]['title']);
        $this->assertSame($title, $cards[0]['summary']);
        $this->assertSame($prefix.'Synthetic update.', $cards[0]['text']);
        $this->assertSame($title, $this->sentMail()[0]['message']['subject']);
    }

    private function ticket(): Ticket
    {
        $client = ClientModel::factory()->create(['name' => 'Fixture Client']);

        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'subject' => 'Fixture subject']);
        // Creating a ticket sends its own new-ticket notice; only what the tool sends is read.
        $this->graph->exchangeArray([]);
        $this->activities = [];

        return $ticket;
    }

    /** @return array<int, string> */
    private function mailRecipients(): array
    {
        return array_map(fn (array $m) => $m['message']['toRecipients'][0]['emailAddress']['address'], $this->sentMail());
    }
}
