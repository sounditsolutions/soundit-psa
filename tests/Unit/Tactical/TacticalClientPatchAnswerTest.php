<?php

namespace Tests\Unit\Tactical;

use App\Services\Tactical\TacticalClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What TacticalClient::patch() gives its callers for a 2xx answer that is not a JSON list or object. */
class TacticalClientPatchAnswerTest extends TestCase
{
    private function patchAnswer(string $body): array
    {
        Http::fake();
        Http::preventStrayRequests();

        return (new TacticalClient(new GuzzleClient([
            'base_uri' => 'https://tactical.invalid/',
            'handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)])),
        ])))->patch('alerts/', []);
    }

    /** @return array<string, array{0: string, 1: array<array-key, mixed>}> */
    public static function answers(): array
    {
        return [
            'empty body' => ['', []],
            'blank body' => [" \n", []],
            'html' => ['<html>Sign in</html>', []],
            'plain text' => ['ok', []],
            'cut-off JSON' => ['[{"id":1}', []],
            'invalid UTF-8' => ["[\"\xff\"]", []],
            'null' => ['null', []],
            'empty object' => ['{}', []],
            'empty list' => ['[]', []],
            'list' => ['[{"id":1}]', [['id' => 1]]],
            'object' => ['{"a":{"b":null}}', ['a' => ['b' => null]]],
        ];
    }

    /** @param  array<array-key, mixed>  $expected */
    #[DataProvider('answers')]
    public function test_patch_answers_an_array(string $body, array $expected): void
    {
        $this->assertSame($expected, $this->patchAnswer($body));
    }

    public function test_a_json_scalar_is_a_type_error_not_an_empty_list(): void
    {
        foreach (['"ok"', '5', 'true', 'false'] as $body) {
            try {
                $this->patchAnswer($body);
                $this->fail("{$body} was accepted");
            } catch (\TypeError $e) {
                $this->assertStringContainsString('must be of type array', $e->getMessage(), $body);
            }
        }
    }
}
