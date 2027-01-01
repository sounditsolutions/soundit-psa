<?php

namespace Tests\Feature\Settings;

use App\Models\Client;
use App\Models\ClientPowerdmarcDomain;
use App\Models\ClientPowerdmarcKey;
use App\Models\Setting;
use App\Models\User;
use App\Services\PowerDmarc\PowerDmarcClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * What the per-client PowerDMARC key test proves, and what the keys table shows.
 *
 * Verified follows the aggregate report read, the one the key exists for. An
 * empty report cannot decide on its own, a refusal takes the mark away, and any
 * other failure changes nothing. No reply says whose key it is.
 *
 * That PowerDMARC answers 401 or 403 to a token without the aggregate
 * permission is assumed from how a partner token behaves; it was not observed.
 */
class PowerDmarcClientKeyProofTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'client-jwt-7';

    private const STEPS = "To make a token: check that API access is active on the client's own PowerDMARC customer account, open API Settings in that account, create a new token, and select DMARC Aggregate Report while creating it. A permission added later does not take effect, so make a new token instead.";

    private const NO_ROWS = 'opened, but it had no rows (status compliant, 2026-12-16 to 2026-12-23)';

    private const EMPTY_LIMIT = ' This test saw no report data, and it cannot show which customer account the key was made in.';

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-23 12:00:00');
        Setting::setEncrypted('powerdmarc_api_key', 'account-key');
        Setting::setValue('powerdmarc_enabled', '1');
    }

    /** @param array<int, Response|\Throwable|callable> $queue */
    private function bindClientReturning(array $queue): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        $http = new GuzzleClient(['base_uri' => 'https://app.powerdmarc.com/', 'handler' => $stack]);

        $this->app->instance(PowerDmarcClient::class, new PowerDmarcClient([
            'api_key' => 'account-key',
            'mssp_base_url' => 'https://portal.example.com',
        ], $http));
    }

    private static function answer(string $kind): Response|\Throwable
    {
        $fixture = fn (string $name) => new Response(200, [], (string) file_get_contents(
            dirname(__DIR__, 2)."/Fixtures/powerdmarc/{$name}.json"
        ));

        return match ($kind) {
            'health' => $fixture('domain_health'),
            'rows' => $fixture('aggregate_per_sending_source'),
            'empty' => new Response(200, [], '{"data":[]}'),
            'null' => new Response(200, [], '{"data":null}'),
            'drift' => new Response(200, [], '{"message":"ok"}'),
            'object' => new Response(200, [], '{"data":{"error":{"code":1}}}'),
            'words' => new Response(200, [], '{"data":["denied"]}'),
            'blank rows' => new Response(200, [], '{"data":[{},{}]}'),
            'blank row last' => new Response(200, [], '{"data":[{"name":"a"},{}]}'),
            'blank row first' => new Response(200, [], '{"data":[{},{"name":"a"}]}'),
            'blank row second of three' => new Response(200, [], '{"data":[{"name":"a"},{},{"name":"b"}]}'),
            'blank row third of four' => new Response(200, [], '{"data":[{"name":"a"},{"name":"b"},{},{"name":"c"}]}'),
            'word second' => new Response(200, [], '{"data":[{"name":"a"},"denied"]}'),
            'other 403' => new \RuntimeException('not an answer from PowerDMARC', 403),
            '429' => new Response(429, ['Retry-After' => '0'], '{}'),
            'cut off' => new RequestException('transfer closed', new Request('GET', 'x'), new Response(200)),
            'timeout' => new ConnectException('timed out', new Request('GET', 'x')),
            default => new Response((int) $kind, [], '{"message":"no"}'),
        };
    }

    private function mappedClient(int $domainId = 7): Client
    {
        $client = Client::factory()->create(['name' => 'Acme Co']);
        ClientPowerdmarcDomain::create(['client_id' => $client->id, 'powerdmarc_domain_id' => $domainId, 'domain_name' => 'acme.example']);

        return $client;
    }

    private function storeKey(Client $client, ?string $verifiedAt = null): void
    {
        ClientPowerdmarcKey::create(['client_id' => $client->id, 'api_key' => self::KEY, 'verified_at' => $verifiedAt]);
    }

    private function verifiedAt(Client $client): ?string
    {
        return ClientPowerdmarcKey::where('client_id', $client->id)->firstOrFail()->verified_at?->toDateTimeString();
    }

    /** @return array{success: bool, message: string} */
    private function runTest(Client $client): array
    {
        return $this->actingAs(User::factory()->create())
            ->post(route('settings.powerdmarc-domains.keys.test', $client))
            ->assertOk()
            ->json();
    }

    // ── the two reads ──────────────────────────────────────────────────────────

    /** @return array<string, array{0: list<string>, 1: bool, 2: bool, 3: string}> */
    public static function outcomes(): array
    {
        $say = fn (string $verdict, string $aggregate, string $health, string $tail = '') => "{$verdict} DMARC aggregate report for acme.example: {$aggregate}. Domain health: {$health}.{$tail}";
        $kept = 'This test did not confirm the key. Its earlier Verified mark was kept.';
        $removed = 'Key not verified. Its earlier Verified mark was removed.';
        $unread = 'failed (no answer, or one that could not be read)';

        // [answers in call order, success, earlier mark survives a non-success, message]
        return [
            'rows, health passed' => [['health', 'rows'], true, true, $say('Key verified.', 'passed', 'passed')],
            'rows, health refused' => [['403', 'rows'], true, true, $say('Key verified.', 'passed', 'refused (HTTP 403)')],
            'rows, health failed' => [['500', 'rows'], true, true, $say('Key verified.', 'passed', 'failed (HTTP 500)')],
            'empty, health passed' => [['health', 'empty'], true, true, $say('Key verified.', self::NO_ROWS, 'passed', self::EMPTY_LIMIT)],
            'empty, health refused' => [['401', 'empty'], false, true, $say($kept, self::NO_ROWS, 'refused (HTTP 401)', self::EMPTY_LIMIT)],
            'empty, health failed' => [['500', 'empty'], false, true, $say($kept, self::NO_ROWS, 'failed (HTTP 500)', self::EMPTY_LIMIT)],
            'empty, health empty' => [['empty', 'empty'], false, true, $say($kept, self::NO_ROWS, 'opened, but it had no rows', self::EMPTY_LIMIT)],
            'refused 403, health passed' => [['health', '403'], false, false, $say($removed, 'refused (HTTP 403)', 'passed', ' '.self::STEPS)],
            'refused 401, health refused' => [['401', '401'], false, false, $say($removed, 'refused (HTTP 401)', 'refused (HTTP 401)', ' '.self::STEPS)],
            'server error' => [['health', '500'], false, true, $say($kept, 'failed (HTTP 500)', 'passed')],
            'not found' => [['health', '404'], false, true, $say($kept, 'failed (HTTP 404)', 'passed')],
            'not accepted as valid' => [['health', '422'], false, true, $say($kept, 'failed (HTTP 422)', 'passed')],
            'rate limited' => [['health', '429', '429', '429'], false, true, $say($kept, 'failed (HTTP 429)', 'passed')],
            'timeout' => [['health', 'timeout'], false, true, $say($kept, $unread, 'passed')],
            'cut off after a 200' => [['health', 'cut off'], false, true, $say($kept, 'failed (HTTP 200)', 'passed')],
            'no data key' => [['health', 'drift'], false, true, $say($kept, $unread, 'passed')],
            'null data' => [['health', 'null'], false, true, $say($kept, $unread, 'passed')],
            'data is an object' => [['health', 'object'], false, true, $say($kept, $unread, 'passed')],
            'data is a list of words' => [['health', 'words'], false, true, $say($kept, $unread, 'passed')],
            'rows without a field, health refused' => [['403', 'blank rows'], false, true, $say($kept, $unread, 'refused (HTTP 403)')],
            'rows without a field, health passed' => [['health', 'blank rows'], false, true, $say($kept, $unread, 'passed')],
            'last row without a field' => [['health', 'blank row last'], false, true, $say($kept, $unread, 'passed')],
            'first row without a field' => [['health', 'blank row first'], false, true, $say($kept, $unread, 'passed')],
            'second of three rows without a field' => [['health', 'blank row second of three'], false, true, $say($kept, $unread, 'passed')],
            'third of four rows without a field' => [['health', 'blank row third of four'], false, true, $say($kept, $unread, 'passed')],
            'second row is a word' => [['health', 'word second'], false, true, $say($kept, $unread, 'passed')],
            'empty, health rows without a field' => [['blank rows', 'empty'], false, true, $say($kept, self::NO_ROWS, $unread, self::EMPTY_LIMIT)],
            'an error with code 403 that is no answer' => [['health', 'other 403'], false, true, $say($kept, $unread, 'passed')],
        ];
    }

    /** @param list<string> $answers */
    #[DataProvider('outcomes')]
    public function test_the_aggregate_read_decides_and_the_reply_names_both_reads(array $answers, bool $success, bool $markSurvives, string $message): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client, '2026-11-01 08:00:00');
        $this->bindClientReturning(array_map(self::answer(...), $answers));

        $this->assertSame(['success' => $success, 'message' => $message], $this->runTest($client));

        $expected = $success ? '2026-12-23 12:00:00' : ($markSurvives ? '2026-11-01 08:00:00' : null);
        $this->assertSame($expected, $this->verifiedAt($client));

        // Domain health, then one small page of one status; the client's own key signs both.
        $this->assertCount(count($answers), $this->history);
        $aggregate = 'https://app.powerdmarc.com/api/v1/reports/aggregate/per-sending-source?from=2026-12-16&to=2026-12-23&status=compliant&domain_id=7&page=1&perPage=5';
        foreach ($this->history as $i => $entry) {
            $this->assertSame('GET', $entry['request']->getMethod());
            $this->assertSame($i === 0 ? 'https://app.powerdmarc.com/api/v1/customers/domain-health/7' : $aggregate, (string) $entry['request']->getUri());
            $this->assertSame('Bearer '.self::KEY, $entry['request']->getHeaderLine('Authorization'));
        }
    }

    /** @return array<string, array{0: list<string>, 1: string}> */
    public static function neverVerified(): array
    {
        return [
            'refused' => [['health', '403'], 'Key not verified. DMARC aggregate report for acme.example: refused (HTTP 403). Domain health: passed. '.self::STEPS],
            'empty' => [['403', 'empty'], 'This test did not confirm the key. DMARC aggregate report for acme.example: '.self::NO_ROWS.'. Domain health: refused (HTTP 403).'.self::EMPTY_LIMIT],
        ];
    }

    /** @param list<string> $answers */
    #[DataProvider('neverVerified')]
    public function test_a_key_that_was_never_verified_is_not_said_to_have_had_a_mark(array $answers, string $message): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client);
        $this->bindClientReturning(array_map(self::answer(...), $answers));

        $this->assertSame(['success' => false, 'message' => $message], $this->runTest($client));
        $this->assertNull($this->verifiedAt($client));
    }

    public function test_a_refusal_is_read_from_the_status_not_from_a_number_in_the_text(): void
    {
        // Domain id 403 puts "403" in the URL that the exception text quotes.
        $client = $this->mappedClient(403);
        $this->storeKey($client, '2026-11-01 08:00:00');
        $this->bindClientReturning([self::answer('500'), self::answer('500')]);

        $this->assertSame(
            'This test did not confirm the key. Its earlier Verified mark was kept. DMARC aggregate report for acme.example: failed (HTTP 500). Domain health: failed (HTTP 500).',
            $this->runTest($client)['message'],
        );
        $this->assertSame('2026-11-01 08:00:00', $this->verifiedAt($client));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function changedDuringTheTest(): array
    {
        return [
            'rows, new key saved' => ['rows', true],
            'refused, new key saved' => ['403', true],
            'failed, new key saved' => ['500', true],
            'rows, key removed' => ['rows', false],
        ];
    }

    #[DataProvider('changedDuringTheTest')]
    public function test_a_key_changed_during_the_test_gets_no_result_of_the_old_key(string $answer, bool $replaced): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client, '2026-11-01 08:00:00');
        $this->bindClientReturning([self::answer('health'), function () use ($client, $answer, $replaced) {
            $row = ClientPowerdmarcKey::where('client_id', $client->id)->firstOrFail();
            // The new key has a mark of its own, so a refusal of the old key has something to remove.
            $replaced ? $row->update(['api_key' => 'client-jwt-8', 'verified_at' => '2026-12-01 09:00:00']) : $row->delete();

            return self::answer($answer);
        }]);

        $this->assertSame(
            ['success' => false, 'message' => 'The key was changed while it was being tested, so nothing was recorded. Test again.'],
            $this->runTest($client),
        );
        $this->assertSame(
            $replaced ? [['client-jwt-8', '2026-12-01 09:00:00']] : [],
            ClientPowerdmarcKey::get()->map(fn ($row) => [$row->api_key, $row->verified_at?->toDateTimeString()])->all(),
        );
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: string, 3: string}> */
    public static function marksChangedDuringTheTest(): array
    {
        $mark = '2026-12-01 09:00:00';

        // [mark at the start, mark when the result is written, aggregate answer, start of the reply]
        return [
            'set, then refused' => [null, $mark, '403', 'Key not verified. Its earlier Verified mark was removed. DMARC '],
            'cleared, then refused' => [$mark, null, '403', 'Key not verified. DMARC '],
            'set, then failed' => [null, $mark, '500', 'This test did not confirm the key. Its earlier Verified mark was kept. DMARC '],
            'cleared, then failed' => [$mark, null, '500', 'This test did not confirm the key. DMARC '],
        ];
    }

    #[DataProvider('marksChangedDuringTheTest')]
    public function test_a_mark_changed_during_the_test_is_the_one_the_reply_speaks_of(?string $before, ?string $during, string $answer, string $reply): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client, $before);
        $this->bindClientReturning([self::answer('health'), function () use ($client, $during, $answer) {
            ClientPowerdmarcKey::where('client_id', $client->id)->firstOrFail()->update(['verified_at' => $during]);

            return self::answer($answer);
        }]);

        $this->assertStringStartsWith($reply, $this->runTest($client)['message']);
        $this->assertSame($answer === '403' ? null : $during, $this->verifiedAt($client));
    }

    public function test_the_row_is_locked_before_the_mark_is_written(): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client);
        $this->bindClientReturning([self::answer('health'), self::answer('rows')]);

        // SQLite has no row locks and drops the clause, so show it as a comment.
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        });
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (preg_match('/^(select|update)\b.*client_powerdmarc_keys/s', $query->sql, $m)) {
                $seen[] = $m[1].(str_contains($query->sql, 'for update') ? ' for update' : '').' in '.DB::transactionLevel();
            }
        });
        $level = DB::transactionLevel();

        $this->assertTrue($this->runTest($client)['success']);

        $this->assertSame(["select in {$level}", 'select for update in '.($level + 1), 'update in '.($level + 1)], $seen);
    }

    public function test_the_key_reaches_neither_the_reply_nor_the_log(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $client = $this->mappedClient();
        $this->storeKey($client);
        $this->bindClientReturning([self::answer('403'), self::answer('403')]);

        $this->assertStringNotContainsString(self::KEY, $this->runTest($client)['message']);
        $this->assertCount(2, array_filter($logged, fn ($line) => str_contains($line, '[PowerDmarcClient]')), 'both refusals must have been logged, or this proves nothing');
        $this->assertStringNotContainsString(self::KEY, implode("\n", $logged));
    }

    // ── no mapped domain ───────────────────────────────────────────────────────

    /** @return array<string, array{0: int, 1: bool, 2: string}> */
    public static function signInAnswers(): array
    {
        return [
            'accepted' => [200, true, 'PowerDMARC accepted the key on its sign-in check (/me). This client has no mapped domain, so the report permission was not tested. Map a domain, then test again.'],
            'not accepted' => [401, false, 'The PowerDMARC sign-in check (/me) did not pass: the key was refused or PowerDMARC did not answer properly. This client has no mapped domain, so the report permission was not tested.'],
        ];
    }

    #[DataProvider('signInAnswers')]
    public function test_without_a_mapped_domain_the_key_is_never_verified(int $status, bool $success, string $message): void
    {
        $client = Client::factory()->create();
        $this->storeKey($client);
        $this->bindClientReturning([new Response($status, [], '{"id":1}')]);

        $this->assertSame(['success' => $success, 'message' => $message], $this->runTest($client));
        $this->assertNull($this->verifiedAt($client));
        $this->assertCount(1, $this->history);
        $this->assertSame('https://app.powerdmarc.com/api/v1/me', (string) $this->history[0]['request']->getUri());
        $this->assertSame('Bearer '.self::KEY, $this->history[0]['request']->getHeaderLine('Authorization'));
    }

    // ── the page ───────────────────────────────────────────────────────────────

    private function page(bool $partner): \DOMXPath
    {
        Setting::setValue('powerdmarc_mssp_base_url', $partner ? 'https://portal.example.com' : '');
        $this->bindClientReturning([self::answer('403')]);
        $html = $this->actingAs(User::factory()->create())
            ->get(route('settings.powerdmarc-domains.index'))
            ->assertOk()
            ->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    private static function squash(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /** @return list<array{0: string, 1: string, 2: string}> name, badge, placeholder */
    private function keyRows(\DOMXPath $page): array
    {
        $rows = [];
        foreach ($page->query('//input[starts-with(@name, "keys[")]/ancestor::tr') as $tr) {
            $rows[] = [
                self::squash($page->evaluate('string(td[1])', $tr)),
                self::squash($page->evaluate('string(td[3])', $tr)),
                $page->evaluate('string(.//input[@type="password"]/@placeholder)', $tr),
            ];
        }

        return $rows;
    }

    /** @return list<string> the text of the section outside its form and heading: one entry per element, list step or bare text */
    private function sectionText(\DOMXPath $page): array
    {
        $out = [];
        $heading = '//h4[normalize-space()="Per-Client API Keys"]';
        $read = '[self::* or self::text()[normalize-space()]]';
        $after = "{$heading}/parent::div/following-sibling::node()";
        foreach ($page->query("{$heading}/following-sibling::node(){$read} | {$after}{$read}[not(self::form or self::ol)] | {$after}[self::ol]/node(){$read}") as $node) {
            $out[] = self::squash($node->textContent);
        }

        return $out;
    }

    private function seedTable(): void
    {
        $map = function (Client $client, int $domainId) {
            ClientPowerdmarcDomain::create(['client_id' => $client->id, 'powerdmarc_domain_id' => $domainId, 'domain_name' => "d{$domainId}.example"]);

            return $client;
        };

        Client::factory()->create(['name' => 'Alder']);
        $this->storeKey(Client::factory()->create(['name' => 'birch']));
        $zinnia = $map($map(Client::factory()->create(['name' => 'Zinnia']), 1), 2);
        $this->storeKey($map(Client::factory()->create(['name' => 'Yarrow']), 3), '2026-11-01 08:00:00');
        $map(Client::factory()->create(['name' => 'willow', 'is_active' => false]), 4);
        Client::factory()->create(['name' => 'Inactive And Unmapped', 'is_active' => false]);
        $trashed = Client::factory()->create(['name' => 'Offboarded']);
        $this->storeKey($trashed);
        $trashed->delete();
        $this->assertSame(2, $zinnia->powerdmarcDomains()->count());
    }

    public function test_mapped_clients_come_first_and_each_one_without_a_key_is_marked(): void
    {
        $this->seedTable();
        $stored = '••••••••';

        $this->assertSame([
            ['willow', 'Mapped — no key', 'No key stored'],
            ['Yarrow', 'Verified', $stored],
            ['Zinnia', 'Mapped — no key', 'No key stored'],
            ['Alder', 'Not set', 'No key stored'],
            ['birch', 'Set — not verified', $stored],
            ['Offboarded', 'Set — not verified', $stored],
        ], $this->keyRows($this->page(partner: true)));

        $direct = 'No key — uses the account-level key';
        $this->assertSame(
            [$direct, $stored, $direct, $direct, $stored, $stored],
            array_column($this->keyRows($this->page(partner: false)), 2),
        );
    }

    public function test_a_key_whose_test_was_refused_is_shown_as_not_verified(): void
    {
        $client = $this->mappedClient();
        $this->storeKey($client, '2026-11-01 08:00:00');
        $this->assertSame([['Acme Co', 'Verified', '••••••••']], $this->keyRows($this->page(partner: true)));

        $this->bindClientReturning([self::answer('health'), self::answer('403')]);
        $this->assertFalse($this->runTest($client)['success']);

        $this->assertSame([['Acme Co', 'Set — not verified', '••••••••']], $this->keyRows($this->page(partner: true)));
    }

    public function test_the_section_text_outside_the_keys_form_is_exact_on_a_partner_and_a_direct_account(): void
    {
        $this->seedTable();
        $intro = "The account-level key on the Integrations page lists the domains above. If it is a partner (MSSP) key, PowerDMARC does not let it read a customer's aggregate reports, so each client needs a token from its own PowerDMARC customer account. A client with a key below uses it for domain status, aggregate reports and the DNS timeline. ";
        $middle = [
            'Make sure API access is active on the customer account.',
            'In that account, open API Settings and create a new token.',
            'Select DMARC Aggregate Report while creating it. A permission added later does not take effect, so make a new token instead.',
            'Paste the token below, save, then press Test.',
            'DMARC Aggregate Report is the only permission PowerDMARC has named. What domain status and the DNS timeline need was not stated. Test reads the aggregate report and domain health for one mapped domain and says how each went. Verified means the aggregate report opened; if it was empty, domain health had to pass too. A mark from an older version of the PSA showed domain health only, so test those keys again. Neither read shows which customer account the key was made in.',
        ];

        $partner = $this->page(partner: true);
        $this->assertSame([
            $intro.'A client without one uses the account-level key for domain status and the DNS timeline only.',
            ...$middle,
            '2 mapped clients have no per-client API key. Their aggregate reports cannot be read with the account-level key.',
        ], $this->sectionText($partner));
        $this->assertSame(1, $partner->query('//th[normalize-space()="API Key (customer account token)"]')->length);

        $this->assertSame([
            $intro.'A client without one uses the account-level key.',
            ...$middle,
            '2 mapped clients have no per-client API key.',
        ], $this->sectionText($this->page(partner: false)));
    }

    public function test_the_count_line_is_singular_for_one_and_absent_for_none(): void
    {
        $client = $this->mappedClient();
        $lines = fn () => array_values(array_filter(
            $this->sectionText($this->page(partner: true)),
            fn ($text) => str_contains($text, 'per-client API key.'),
        ));

        $this->assertSame(['1 mapped client has no per-client API key. Its aggregate reports cannot be read with the account-level key.'], $lines());

        $this->storeKey($client);
        $this->assertSame([], $lines());
    }

    public function test_more_mapped_clients_do_not_cost_more_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page(partner: true);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->seedTable();
        $count(); // warm whatever the first request caches
        $before = $count();

        foreach (range(10, 17) as $domainId) {
            $client = Client::factory()->create(['is_active' => $domainId % 2 === 0]);
            ClientPowerdmarcDomain::create(['client_id' => $client->id, 'powerdmarc_domain_id' => $domainId, 'domain_name' => "d{$domainId}.example"]);
        }

        $this->assertSame($before, $count());
    }
}
