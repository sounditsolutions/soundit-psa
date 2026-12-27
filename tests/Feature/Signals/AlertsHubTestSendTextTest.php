<?php

namespace Tests\Feature\Signals;

use App\Enums\UserRole;
use App\Models\SignalDelivery;
use App\Models\SignalDestination;
use App\Models\User;
use App\Services\EmailService;
use App\Services\Signals\SignalDeliveryState;
use App\Services\Signals\Sinks\McpSink;
use App\Services\Signals\Sinks\WebhookSink;
use App\Services\Tactical\TacticalClientException;
use App\Support\McpConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Alerts Hub's test button stores a fixed text when the send fails. */
class AlertsHubTestSendTextTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'hooks.example.com';

    private const ADDRESS = 'https://hooks.example.com/in/private-aaaa-8888';

    private const WAKE_KEY = 'made-up-7777';

    /** Pieces of the example address, and the wake secret. None is in a fixed text. */
    private const PIECES = ['https://hooks', '/in/', 'private-', 'aaaa', self::WAKE_KEY];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $this->logged[] = $log->level.' '.$log->message.' '.json_encode($log->context, JSON_UNESCAPED_SLASHES);
        });
    }

    private static function curlError(string $text): RequestException
    {
        return new RequestException($text.' (see https://curl.se/libcurl/c/libcurl-errors.html) for '.self::ADDRESS, new Request('POST', self::ADDRESS));
    }

    /** The answer, the stored text, and the class in the log line (null: the sink stored the text and there is no line). */
    public static function webhookFailures(): array
    {
        $connect = new ConnectException('cURL error 7: Failed to connect for '.self::ADDRESS, new Request('POST', self::ADDRESS));

        return [
            'bad certificate' => [[self::curlError('cURL error 60: SSL certificate problem: certificate has expired')], 'delivery failed', RequestException::class],
            'answer cut off' => [[self::curlError('cURL error 18: transfer closed with 47 bytes remaining to read')], 'delivery failed', RequestException::class],
            'answer is not HTTP' => [[self::curlError('cURL error 1: Received HTTP/0.9 when not allowed')], 'delivery failed', RequestException::class],
            'any other error' => [[new \RuntimeException('no route to '.self::ADDRESS)], 'delivery failed', \RuntimeException::class],
            'no connection' => [[$connect, $connect], 'connect failed', null],
            'refused with a reason of its own' => [[new Response(403, [], null, '1.1', 'no private-aaaa-8888')], 'HTTP 403 Forbidden', null],
            'refused with a longer reason' => [[new Response(404, [], null, '1.1', 'not found '.self::ADDRESS)], 'HTTP 404 Not Found', null],
            'status without a standard name' => [[new Response(499, [], null, '1.1', 'private-aaaa')], 'HTTP 499', null],
        ];
    }

    #[DataProvider('webhookFailures')]
    public function test_a_failed_webhook_test_leaves_a_fixed_text(array $answers, string $text, ?string $class): void
    {
        $destination = SignalDestination::create(['label' => 'Hook', 'type' => 'webhook', 'address' => self::ADDRESS, 'enabled' => true]);
        $this->app->bind(WebhookSink::class, fn () => new WebhookSink(new Client(['handler' => HandlerStack::create(new MockHandler($answers))])));

        $this->assertFixedText($destination, $text, $class);
    }

    public function test_a_host_that_is_refused_before_the_send_leaves_a_fixed_text(): void
    {
        $destination = SignalDestination::create(['label' => 'Hook', 'type' => 'webhook', 'address' => self::ADDRESS, 'enabled' => true]);
        $this->app->bind(WebhookSink::class, fn () => new WebhookSink(null, fn () => ['127.0.0.1']));

        $this->assertFixedText($destination, 'delivery failed', TacticalClientException::class);
    }

    public function test_a_failed_email_test_leaves_a_fixed_text(): void
    {
        $destination = SignalDestination::create(['label' => 'Mail', 'type' => 'email', 'address' => 'aaaa.desk@hooks.example.com', 'enabled' => true]);
        $this->mock(EmailService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendNew')->once()
            ->andThrow(new \RuntimeException('mailbox aaaa.desk@hooks.example.com does not exist')));

        $this->assertFixedText($destination, 'email failed', null);
    }

    public function test_the_admin_sees_the_failure_when_the_log_cannot_be_written(): void
    {
        $destination = SignalDestination::create(['label' => 'Hook', 'type' => 'webhook', 'address' => self::ADDRESS, 'enabled' => true]);
        $this->app->bind(WebhookSink::class, fn () => new WebhookSink(new Client(['handler' => HandlerStack::create(new MockHandler([new \RuntimeException('no route')]))])));
        Exceptions::fake();
        // A path below a file: the log handler cannot open it.
        config(['logging.default' => 'broken', 'logging.channels.broken' => ['driver' => 'single', 'path' => __FILE__.'/none.log']]);

        $this->press($destination)->assertSessionHas('error', 'Test signal failed: delivery failed');

        $this->assertSame('failed', SignalDelivery::sole()->status);
        $this->assertSame('delivery failed', SignalDelivery::sole()->error);
        $this->assertSame('failed', $destination->fresh()->last_delivery_status);
        $this->assertSame('delivery failed', $destination->fresh()->last_error);
        $this->expectException(\UnexpectedValueException::class);
        Log::warning('control: this log cannot be written');
    }

    public static function wakeFailures(): array
    {
        return [
            'refused with a longer reason' => [new Response(500, [], null, '1.1', 'broken '.self::ADDRESS), 'doorbell: HTTP 500 Internal Server Error'],
            'bad certificate' => [self::curlError('cURL error 60: SSL certificate problem: certificate has expired'), 'doorbell: doorbell failed'],
        ];
    }

    /** The inbox row is delivered; only the wake call fails, and that is stored on the destination. */
    #[DataProvider('wakeFailures')]
    public function test_a_failed_wake_call_leaves_a_fixed_text(Response|\Throwable $answer, string $text): void
    {
        McpConfig::rotateStaffToken(['poll_signals'], 'desk');
        $destination = SignalDestination::create(['label' => 'Inbox', 'type' => 'mcp', 'mcp_token_label' => 'desk', 'wake_url' => self::ADDRESS, 'wake_secret' => self::WAKE_KEY, 'enabled' => true]);
        $this->app->bind(McpSink::class, fn () => new McpSink(new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))])));
        $hosts = $this->hostsOnTheOverview();

        $this->press($destination)->assertSessionHas('success', 'Test signal delivered.');

        $this->assertSame($text, $destination->fresh()->last_error);
        $this->assertNull(SignalDelivery::sole()->error);
        $this->assertSame('delivered', SignalDelivery::sole()->status);
        $this->assertPagesShowOnly($destination, $text, $hosts);
    }

    public static function texts(): array
    {
        return [
            'standard name' => ['HTTP 503 Service Unavailable', 'HTTP 503 Service Unavailable'],
            'number only' => ['HTTP 503', 'HTTP 503 Service Unavailable'],
            'other words' => ['HTTP 503 see private-aaaa', 'HTTP 503 Service Unavailable'],
            'number without a standard name' => ['HTTP 599 Something', 'HTTP 599'],
            'connect failed' => ['connect failed', 'connect failed'],
            'more after connect failed' => ['connect failed for private-aaaa', 'fallback'],
            'number runs on' => ['HTTP 5031', 'fallback'],
            'status later in the text' => ['private-aaaa HTTP 503', 'fallback'],
        ];
    }

    #[DataProvider('texts')]
    public function test_the_shared_text_rule_gives_a_fixed_text(string $error, string $text): void
    {
        $this->assertSame($text, SignalDeliveryState::safeFailureMessage($error, 'fallback'));
        $this->assertSame($text, SignalDeliveryState::safeFailureMessage(new \RuntimeException($error), 'fallback'));
    }

    private function signIn(UserRole $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));
    }

    private function press(SignalDestination $destination): TestResponse
    {
        $this->signIn(UserRole::Admin);

        return $this->post(route('settings.alerts.destinations.test', $destination))
            ->assertRedirect(route('settings.alerts.destinations.show', $destination));
    }

    /** How often the overview names the host before the send. */
    private function hostsOnTheOverview(): int
    {
        $this->signIn(UserRole::Tech);

        return substr_count($this->get(route('settings.alerts.index'))->assertOk()->getContent(), self::HOST);
    }

    private function assertFixedText(SignalDestination $destination, string $text, ?string $class): void
    {
        $hosts = $this->hostsOnTheOverview();

        $this->press($destination)->assertSessionHas('error', 'Test signal failed: '.$text);

        $this->assertSame($text, SignalDelivery::sole()->error);
        $this->assertSame('failed', SignalDelivery::sole()->status);
        $this->assertSame($text, $destination->fresh()->last_error);
        $this->assertSame('failed', $destination->fresh()->last_delivery_status);
        $sends = array_values(array_filter($this->logged, fn (string $line) => str_contains($line, '[Signals] Test send failed')));
        $this->assertSame($class === null ? [] : ['warning [Signals] Test send failed '.json_encode(['destination_id' => $destination->id, 'exception' => $class])], $sends);
        $this->assertPagesShowOnly($destination, $text, $hosts);
    }

    /** The overview holds the activity list too. */
    private function assertPagesShowOnly(SignalDestination $destination, string $text, int $hosts): void
    {
        $this->signIn(UserRole::Tech);
        $overview = $this->get(route('settings.alerts.index'))->assertOk()->getContent();
        $page = $this->get(route('settings.alerts.destinations.show', $destination))->assertOk()->getContent();

        foreach (['overview' => $overview, 'destination page' => $page, 'log' => implode("\n", $this->logged)] as $name => $content) {
            foreach (self::PIECES as $piece) {
                $this->assertStringNotContainsString($piece, $content, $name);
            }
        }
        $this->assertSame($hosts, substr_count($overview, self::HOST), 'the overview names the host as often as before the send');
        $this->assertStringNotContainsString(self::HOST, $page);
        // The overview marks a destination whose last delivery failed; a failed wake call alone is on its own page.
        $marked = $destination->fresh()->last_delivery_status === 'failed' ? 1 : 0;
        $this->assertSame($marked * 2, substr_count($overview, 'title="'.$text.'"'), 'the mark in the table and in the list for small screens');
        $this->assertStringContainsString($text.'</dd>', $page);
        $error = SignalDelivery::sole()->error;
        if ($error !== null) {
            $this->assertStringContainsString('<td class="small text-danger">'.$error.'</td>', $overview, 'activity list');
            $this->assertStringContainsString('<td class="small text-danger">'.$error.'</td>', $page, 'delivery list');
        }
    }
}
