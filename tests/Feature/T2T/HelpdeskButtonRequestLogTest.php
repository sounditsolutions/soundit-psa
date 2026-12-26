<?php

namespace Tests\Feature\T2T;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Helpdesk Button link's key and the Authorization header stay out of its log lines, from debug up.
 * Other logged values, such as the address and the caller's IP address, can come from request headers.
 */
class HelpdeskButtonRequestLogTest extends TestCase
{
    use RefreshDatabase;

    private const TICKETS = '/api/tier2tickets/v4_6_release/apis/3.0/service/tickets';

    private static function key(): string
    {
        return 'synthetic'.'-button-'.'key';
    }

    /** @return array<string, array{string, bool, int, list<array{string, string, array<string, mixed>}>}> authorization header, key saved in settings, status, the lines after the first */
    public static function requests(): array
    {
        $right = 'Basic '.base64_encode('Example+public:'.self::key());

        return [
            'accepted' => [$right, true, 200, [
                ['info', '[T2T] GET /service/tickets', ['query' => [], 'ip' => '127.0.0.1']],
                ['debug', '[T2T] Request body: GET /service/tickets', ['body' => []]],
            ]],
            'refused, another key' => ['Basic '.base64_encode('Example+public:'.self::key().'-old'), true, 401, [['warning', '[T2T] API key mismatch', ['ip' => '127.0.0.1']]]],
            'refused, not in the Basic form' => ['Bearer '.self::key(), true, 401, [['warning', '[T2T] Missing or invalid Authorization header', ['ip' => '127.0.0.1']]]],
            'refused, no key saved' => [$right, false, 401, [['warning', '[T2T] T2T API key not configured', []]]],
        ];
    }

    #[DataProvider('requests')]
    public function test_no_log_line_holds_the_key_or_the_authorization_header(string $authorization, bool $saved, int $status, array $after): void
    {
        Http::preventStrayRequests();
        if ($saved) {
            Setting::setEncrypted('t2t_api_key', self::key());
        }
        // A line below the log's level sends no event, so the test sets a log that takes every level.
        // With app.debug on, the controller logs the request body too.
        config(['logging.default' => 'null', 'app.debug' => true]);
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
            $lines[] = [$line->level, $line->message, $line->context];
        });

        $this->withHeaders(['Authorization' => $authorization, 'X-Example' => 'other-header-value'])
            ->getJson(self::TICKETS)->assertStatus($status);

        $first = ['debug', '[T2T] Incoming request', ['method' => 'GET', 'url' => url(self::TICKETS), 'ip' => '127.0.0.1']];
        $this->assertSame([$first, ...$after], $lines);

        $text = print_r($lines, true);
        foreach ([self::key(), explode(' ', $authorization)[1], 'Example+public', 'other-header-value'] as $value) {
            $this->assertStringNotContainsString($value, $text);
        }
    }
}
