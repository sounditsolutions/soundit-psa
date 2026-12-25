<?php

namespace Tests\Feature\Portal;

use App\Enums\PersonType;
use App\Models\Client;
use App\Models\Person;
use App\Models\PortalChatConversation;
use App\Models\Setting;
use App\Services\Ai\AiClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A failed lookup and a failed AI call in the portal chat leave none of the
 * error's text in the log. Other failures there are not covered here.
 */
class PortalChatbotLogTextTest extends TestCase
{
    use RefreshDatabase;

    /** A computer name, a user name and a note, as an error could hold them. */
    private const TEXT = 'DANA-LAPTOP dana.field note about payroll';

    private Person $person;

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $log = [];

    /** @var array<int, array<string, mixed>> requests sent to the AI */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValue('portal_enabled', '1');
        Setting::setValue('portal_chatbot_enabled', '1');
        Setting::setValue('ai_provider', 'anthropic');
        Setting::setEncrypted('ai_api_key', 'fixture');
        $this->person = Person::create([
            'client_id' => Client::factory()->create()->id,
            'person_type' => PersonType::User,
            'first_name' => 'Pat',
            'last_name' => 'Portal',
            'email' => 'pat@example.test',
            'is_active' => true,
            'portal_enabled' => true,
            'company_wide_access' => true,
        ]);

        Log::listen(function ($m): void {
            $this->log[] = ['level' => $m->level, 'message' => $m->message, 'context' => $m->context];
        });
    }

    /** @return array<string, array{callable(string, array<mixed>): \Throwable, string}> what the lookup throws, what is logged */
    public static function toolErrors(): array
    {
        return [
            'database error: codes, no SQL and no bindings' => [
                function (string $sql, array $bindings): QueryException {
                    $cause = new \PDOException(self::TEXT);
                    $cause->errorInfo = ['42S22', 1054, self::TEXT];

                    return new QueryException('mysql', $sql, $bindings, $cause);
                },
                QueryException::class.' 42S22/1054',
            ],
            'other error: class' => [fn () => new \LogicException(self::TEXT), \LogicException::class],
        ];
    }

    #[DataProvider('toolErrors')]
    public function test_a_failed_lookup_logs_the_class_and_the_codes(callable $error, string $logged): void
    {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($error): void {
            if (preg_match('/from .assets./', $sql)) {
                throw $error($sql, $bindings);
            }
        });

        $this->chat(
            $this->answer(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'list_devices', 'input' => ['search' => 'DANA-LAPTOP']]),
            $this->answer(['type' => 'text', 'text' => 'I could not look that up.']),
        )->assertOk()->assertJson(['reply' => 'I could not look that up.']);

        $this->assertLine('warning', '[PortalChatbot] Tool execution failed', [
            'tool' => 'list_devices',
            'client_id' => $this->person->client_id,
            'error' => $logged,
        ]);
        $messages = json_decode((string) $this->sent[1]['request']->getBody(), true)['messages'];
        $this->assertSame(['error' => 'That lookup could not be completed.'], json_decode(end($messages)['content'][0]['content'], true));
    }

    /** @return array<string, array{Response|\Throwable, string}> what the AI service answers, what is logged */
    public static function aiErrors(): array
    {
        return [
            'refused: class and status' => [
                new Response(400, [], json_encode(['error' => ['type' => 'invalid_request_error', 'message' => self::TEXT]])),
                ClientException::class.' HTTP 400',
            ],
            'no answer: class' => [
                new ConnectException(self::TEXT, new Request('POST', 'https://ai.example.test'), new \RuntimeException(self::TEXT)),
                ConnectException::class,
            ],
            'other error: class' => [new \RuntimeException(self::TEXT), \RuntimeException::class],
        ];
    }

    #[DataProvider('aiErrors')]
    public function test_a_failed_ai_call_logs_the_class_and_the_status(Response|\Throwable $answer, string $logged): void
    {
        $this->chat($answer)
            ->assertStatus(422)
            ->assertExactJson(['error' => 'The assistant ran into a problem answering that. Please try again.']);

        $this->assertLine('error', '[PortalChatbot] AI call failed', [
            'conversation_id' => PortalChatConversation::sole()->id,
            'client_id' => $this->person->client_id,
            'error' => $logged,
        ]);
    }

    private function chat(Response|\Throwable ...$answers): TestResponse
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(AiClient::class, new AiClient(http: new GuzzleClient(['handler' => $stack])));
        $this->log = [];

        return $this->actingAs($this->person, 'portal')->postJson(route('portal.chatbot.send'), ['message' => 'is my computer known?']);
    }

    private function assertLine(string $level, string $message, array $context): void
    {
        $written = json_encode($this->log, JSON_THROW_ON_ERROR);
        foreach (['dana', 'payroll', 'select '] as $text) {
            $this->assertStringNotContainsStringIgnoringCase($text, $written);
        }
        $lines = array_values(array_filter($this->log, fn ($line) => $line['message'] === $message));
        $this->assertSame([['level' => $level, 'message' => $message, 'context' => $context]], $lines);
    }

    /** @param array<string, mixed> $block */
    private function answer(array $block): Response
    {
        return new Response(200, [], json_encode(['content' => [$block], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
    }
}
