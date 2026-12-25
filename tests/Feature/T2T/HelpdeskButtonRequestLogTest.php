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
 * The Helpdesk Button link's key and the Authorization header stay out of its log lines, at every level. The
 * address and the caller's IP address are logged, and those can come from the Host and X-Forwarded-For headers.
 */
class HelpdeskButtonRequestLogTest extends TestCase
{
    use RefreshDatabase;

    private const TICKETS = '/api/tier2tickets/v4_6_release/apis/3.0/service/tickets';

    private static function key(): string
    {
        return 'synthetic'.'-button-'.'key';
    }

    /** @return array<string, array{string, bool, int, array<string, array<string, string>>}> authorization header, key saved in settings, status, warnings */
    public static function requests(): array
    {
        $right = 'Basic '.base64_encode('Example+public:'.self::key());

        return [
            'accepted' => [$right, true, 200, []],
            'refused, another key' => ['Basic '.base64_encode('Example+public:'.self::key().'-old'), true, 401, ['[T2T] API key mismatch' => ['ip' => '127.0.0.1']]],
            'refused, not in the Basic form' => ['Bearer '.self::key(), true, 401, ['[T2T] Missing or invalid Authorization header' => ['ip' => '127.0.0.1']]],
            'refused, no key saved' => [$right, false, 401, ['[T2T] T2T API key not configured' => []]],
        ];
    }

    #[DataProvider('requests')]
    public function test_no_log_line_holds_the_key_or_the_authorization_header(string $authorization, bool $saved, int $status, array $warnings): void
    {
        Http::preventStrayRequests();
        if ($saved) {
            Setting::setEncrypted('t2t_api_key', self::key());
        }
        // The event is sent for every line, whatever level the log file starts at.
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
            $lines[] = $line;
        });

        $this->withHeaders(['Authorization' => $authorization, 'X-Example' => 'other-header-value'])
            ->getJson(self::TICKETS)->assertStatus($status);

        $incoming = array_values(array_filter($lines, fn (MessageLogged $line) => $line->message === '[T2T] Incoming request'));
        $this->assertCount(1, $incoming);
        $this->assertSame('debug', $incoming[0]->level);
        $this->assertSame(['method' => 'GET', 'url' => url(self::TICKETS), 'ip' => '127.0.0.1'], $incoming[0]->context);

        $refusals = array_filter($lines, fn (MessageLogged $line) => $line->level === 'warning');
        $this->assertSame($warnings, array_column($refusals, 'context', 'message'));

        $text = print_r(array_map(fn (MessageLogged $line) => [$line->message, $line->context], $lines), true);
        foreach ([self::key(), explode(' ', $authorization)[1], 'Example+public', 'other-header-value'] as $value) {
            $this->assertStringNotContainsString($value, $text);
        }
    }
}
