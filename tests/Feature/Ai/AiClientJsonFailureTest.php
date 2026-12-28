<?php

namespace Tests\Feature\Ai;

use App\Models\Setting;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiJsonException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiClientJsonFailureTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> answer, JSON error */
    public static function unreadableAnswers(): array
    {
        return [
            'cut off inside a string' => ['{"overview_md": "Two servers', 'Control character error, possibly incorrectly encoded'],
            'cut off after a value' => ['{"overview_md": "Two servers",', 'Syntax error'],
            // The whole answer is a syntax error; the text inside the fence is not.
            'the fenced part is the last one tried' => ["```json\n[\"a\nb\"]\n```", 'Control character error, possibly incorrectly encoded'],
            // The whole answer is a syntax error; the part between the braces is not.
            'the braced part is the last one tried' => ["Here it is: {\"a\": \"b\nc\"}", 'Control character error, possibly incorrectly encoded'],
            'valid JSON, but a number' => ['42', 'Not an object or array'],
            'empty' => ['', 'Syntax error'],
            // It holds an array, but outside a fence only braces are looked for.
            'an array after other text' => ['Here: ["a"]', 'Syntax error'],
        ];
    }

    #[DataProvider('unreadableAnswers')]
    public function test_the_exception_carries_the_facts_and_not_the_text(string $answer, string $jsonError): void
    {
        $e = $this->failure('anthropic', [
            'content' => [['type' => 'text', 'text' => "  {$answer}\n"]],
            'stop_reason' => 'max_tokens',
            'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
        ]);

        $this->assertSame(['stopReason' => 'max_tokens', 'jsonError' => $jsonError, 'answerLength' => strlen($answer)], get_object_vars($e));
        $this->assertSame('Failed to parse JSON from AI response', $e->getMessage());
        $this->assertNull($e->getPrevious());
        $this->assertInstanceOf(\RuntimeException::class, $e);
    }

    public function test_a_missing_stop_reason_is_unknown(): void
    {
        $this->assertSame('unknown', $this->failure('anthropic', ['content' => [['type' => 'text', 'text' => 'no']]])->stopReason);
        $this->assertSame('unknown', $this->failure('openai', ['choices' => [['message' => ['content' => 'no']]]])->stopReason);
    }

    /** @return array<string, array{string}> */
    public static function stopReasonsThatAreNotOneWord(): array
    {
        return ['with a colon' => ['stopped at: Two servers'], 'only letters and spaces' => ['Two servers'], '65 letters' => [str_repeat('a', 65)]];
    }

    #[DataProvider('stopReasonsThatAreNotOneWord')]
    public function test_a_stop_reason_that_is_not_one_word_is_unknown(string $sentence): void
    {
        $this->assertSame('unknown', $this->failure('anthropic', ['content' => [['type' => 'text', 'text' => 'no']], 'stop_reason' => $sentence])->stopReason);
        $this->assertSame('unknown', $this->failure('openai', ['choices' => [['message' => ['content' => 'no'], 'finish_reason' => $sentence]]])->stopReason);
    }

    public function test_the_other_provider_gives_its_finish_reason(): void
    {
        $e = $this->failure('openai', ['choices' => [['message' => ['content' => '{"a'], 'finish_reason' => 'length']]]);

        $this->assertSame('length', $e->stopReason);
    }

    private function failure(string $provider, array $body): AiJsonException
    {
        Setting::setValue('ai_provider', $provider);
        Setting::setEncrypted('ai_api_key', 'test-key');
        $http = new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], json_encode($body))]))]);

        try {
            (new AiClient(http: $http))->completeJson('system', 'question');
        } catch (AiJsonException $e) {
            return $e;
        }

        $this->fail('The answer was read as JSON.');
    }
}
