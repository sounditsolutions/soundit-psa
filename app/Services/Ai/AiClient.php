<?php

namespace App\Services\Ai;

use App\Support\AiConfig;
use App\Support\ErrorSummary;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

class AiClient
{
    private GuzzleClient $http;

    private int $cumulativeInputTokens = 0;

    private int $cumulativeOutputTokens = 0;

    /**
     * $http is a test seam, mirroring TacticalClient: production always passes null
     * and gets the real client. It exists so the tool loop can be driven end-to-end
     * against a MockHandler — the schema-enforcement guard below is only meaningful
     * if a test can prove the executor was never REACHED, which needs the real loop.
     */
    public function __construct(?string $modelOverride = null, ?GuzzleClient $http = null)
    {
        $this->http = $http ?? new GuzzleClient(['timeout' => 120]);
        $this->modelOverride = $modelOverride;
    }

    private ?string $modelOverride;

    // ── Simple Completion ──

    /**
     * Send a simple completion request. Works with both Anthropic and OpenAI.
     * $userMessage can be a string or an array of Anthropic content blocks (for multimodal).
     */
    public function complete(string $system, string|array $userMessage, int $maxTokens = 4096): AiResponse
    {
        $provider = AiConfig::provider();
        $apiKey = AiConfig::get('api_key');
        $model = $this->modelOverride ?? AiConfig::model();

        if ($provider === 'anthropic') {
            return $this->callAnthropic($apiKey, $model, $system, [
                ['role' => 'user', 'content' => $userMessage],
            ], $maxTokens);
        }

        // OpenAI doesn't support image blocks — fall back to text only
        $text = is_array($userMessage)
            ? implode("\n", array_map(fn ($b) => $b['type'] === 'text' ? $b['text'] : '[image]', $userMessage))
            : $userMessage;

        return $this->callOpenAi($apiKey, $model, $system, [
            ['role' => 'user', 'content' => $text],
        ], $maxTokens);
    }

    /**
     * Complete and parse the response as JSON. Handles code fence stripping.
     *
     * @return array<string, mixed>
     *
     * @throws AiJsonException if parseJson() reads no JSON object or array from the answer
     */
    public function completeJson(string $system, string $userMessage, int $maxTokens = 2048): array
    {
        $response = $this->complete($system, $userMessage, $maxTokens);

        return $this->parseJson($response);
    }

    /**
     * Simple yes/no confirmation. Returns true if AI says YES.
     * Defaults to false on failure (safe side).
     */
    public function confirmYesNo(string $prompt): bool
    {
        try {
            $response = $this->complete(
                'You are a classification assistant. Respond with ONLY "YES" or "NO".',
                $prompt,
                10,
            );

            return str_starts_with(strtoupper(trim($response->text)), 'YES');
        } catch (\Throwable $e) {
            Log::warning('[AiClient] confirmYesNo failed, defaulting to NO', [
                'error' => ErrorSummary::of($e),
            ]);

            return false;
        }
    }

    // ── Agentic Tool Loop (Anthropic only) ──

    /**
     * Run an agentic tool-use loop with Claude (single user message).
     *
     * @param  string  $system  System prompt
     * @param  string|array  $userMessage  Initial user message (string or array of content blocks for multimodal)
     * @param  array  $tools  Claude tool_use format tool definitions
     * @param  callable  $executor  fn(string $toolName, array $input): mixed
     * @param  int  $maxRounds  Maximum tool-use rounds
     * @param  int  $maxTokenBudget  Max total tokens (input+output) across all rounds
     * @param  int  $wallClockSeconds  Max wall-clock time for the loop
     * @param  list<string>  $ignoreUndeclaredArgumentsFor  Caller-declared containment: strip unknown keys rather than refuse
     * @return AiResponse Final text response from the model
     */
    public function runToolLoop(
        string $system,
        string|array $userMessage,
        array $tools,
        callable $executor,
        int $maxRounds = 10,
        int $maxTokenBudget = 200_000,
        int $wallClockSeconds = 240,
        array $ignoreUndeclaredArgumentsFor = [],
    ): AiResponse {
        $messages = [['role' => 'user', 'content' => $userMessage]];

        return $this->executeToolLoop($system, $messages, $tools, $executor, $maxRounds, $maxTokenBudget, $wallClockSeconds, ignoreUndeclaredArgumentsFor: $ignoreUndeclaredArgumentsFor);
    }

    /**
     * Run an agentic tool-use loop with Claude using full conversation history.
     * Used for multi-turn chat (e.g., AI assistant).
     *
     * @param  string  $system  System prompt
     * @param  array  $messages  Full Anthropic-format conversation history
     * @param  array  $tools  Claude tool_use format tool definitions
     * @param  callable  $executor  fn(string $toolName, array $input): mixed
     * @param  int  $maxRounds  Maximum tool-use rounds
     * @param  int  $maxTokenBudget  Max total tokens (input+output) across all rounds
     * @param  int  $wallClockSeconds  Max wall-clock time for the loop
     * @param  callable|null  $onToolCall  fn(string $toolName): void — progress callback
     * @param  bool  $enableCaching  Whether to enable prompt caching for the system prompt
     * @param  list<string>  $ignoreUndeclaredArgumentsFor  Caller-declared containment: strip unknown keys rather than refuse
     */
    public function runChatWithTools(
        string $system,
        array $messages,
        array $tools,
        callable $executor,
        int $maxRounds = 10,
        int $maxTokenBudget = 200_000,
        int $wallClockSeconds = 120,
        ?callable $onToolCall = null,
        bool $enableCaching = false,
        array $ignoreUndeclaredArgumentsFor = [],
    ): AiResponse {
        return $this->executeToolLoop($system, $messages, $tools, $executor, $maxRounds, $maxTokenBudget, $wallClockSeconds, $onToolCall, $enableCaching, $ignoreUndeclaredArgumentsFor);
    }

    /**
     * Shared tool loop implementation. Extracted from runToolLoop.
     */
    private function executeToolLoop(
        string $system,
        array $messages,
        array $tools,
        callable $executor,
        int $maxRounds,
        int $maxTokenBudget,
        int $wallClockSeconds,
        ?callable $onToolCall = null,
        bool $enableCaching = false,
        array $ignoreUndeclaredArgumentsFor = [],
    ): AiResponse {
        if (AiConfig::provider() !== 'anthropic') {
            throw new \RuntimeException('Tool loop is only supported with Anthropic provider');
        }

        $apiKey = AiConfig::get('api_key');
        $model = $this->modelOverride ?? AiConfig::model();
        $startTime = microtime(true);
        $loopTokens = 0;

        // psa-ejzjd — the ONLY names this loop may dispatch, derived from the schema
        // actually delivered to the model. Dispatch is BY NAME, so without this the
        // published schema is documentation rather than a boundary: a surface that
        // hardened itself by filtering its schema stayed fully exploitable through its
        // executor.
        //
        // SCOPE — this closes the FIVE lanes that pass through this loop: AI Technician
        // (psa-hbbuq), deterministic triage (psa-hryjm), Teams (psa-uw2o), the staff
        // Assistant (psa-o8w6t) and the portal chatbot. *** IT DOES NOT CLOSE STAFF MCP
        // (psa-vydpz) OR CHET. *** Those never reach AiClient — McpStaffController
        // constructs AssistantToolExecutor and calls execute() directly — so they remain
        // on their own controller/executor boundary with their own grant gates, and must
        // be fixed there. Do not read this guard as covering them.
        //
        // Computed ONCE, before the loop, from the same $tools array that is sent every
        // round: $tools is by-value and never mutated, so this cannot drift from what the
        // model was offered. Deriving it a second time from a live source is exactly the
        // TOCTOU that cost psa-uw2o four review rounds — do not "refresh" it per round.
        // The same snapshot also bounds top-level argument names. Missing/unusable
        // properties or an explicitly open schema are unknown/permissive (null);
        // an empty properties map is a known no-argument contract ([]).
        // Only the publishing caller may request strip-and-ignore containment.
        $publishedTools = array_column($tools, 'name');
        $acceptedKeys = [];
        foreach ($tools as $tool) {
            $schema = $tool['input_schema'] ?? null;
            $properties = is_array($schema) ? ($schema['properties'] ?? null) : null;
            $acceptedKeys[$tool['name']] = is_array($schema)
                && (! array_key_exists('additionalProperties', $schema) || $schema['additionalProperties'] === false)
                && (is_array($properties) || $properties instanceof \stdClass)
                && ! (is_array($properties) && $properties !== [] && array_is_list($properties))
                    ? array_keys((array) $properties)
                    : null;
        }
        // Redundant with the name guard + $tools-keyed $acceptedKeys today; retain if keys ever come from another source.
        $ignoreUndeclaredArgumentsFor = array_values(array_intersect($ignoreUndeclaredArgumentsFor, $publishedTools));

        $finalText = '';

        for ($round = 0; $round < $maxRounds; $round++) {
            // Check wall-clock timer
            $elapsed = microtime(true) - $startTime;
            if ($elapsed > $wallClockSeconds) {
                Log::warning('[AiClient] Tool loop wall-clock limit reached', [
                    'round' => $round,
                    'elapsed_seconds' => round($elapsed),
                ]);
                break;
            }

            // Check token budget
            if ($loopTokens > $maxTokenBudget) {
                Log::warning('[AiClient] Tool loop token budget exceeded', [
                    'round' => $round,
                    'tokens_used' => $loopTokens,
                    'budget' => $maxTokenBudget,
                ]);
                break;
            }

            $response = $this->callAnthropic($apiKey, $model, $system, $messages, 4096, $tools, $enableCaching);
            $loopTokens += $response->totalTokens();

            // Collect text from this response
            if ($response->text !== '') {
                $finalText .= ($finalText !== '' ? "\n" : '').$response->text;
            }

            // If no tool calls, we're done
            if (! $response->hasToolCalls()) {
                break;
            }

            // Build assistant message with all content blocks (text + tool_use)
            $assistantContent = $this->buildAssistantContent($response);
            $messages[] = ['role' => 'assistant', 'content' => $assistantContent];

            // Execute tools and build tool result message
            $toolResults = [];
            foreach ($response->toolCalls as $toolCall) {
                $toolName = $toolCall['name'];
                $toolInput = $toolCall['input'] ?? [];
                $toolId = $toolCall['id'];

                // psa-ejzjd — refuse anything this turn did not publish, BEFORE the
                // executor is reached. Fail-closed: the refusal goes back to the model as
                // a tool_result so the loop continues and it can correct itself, rather
                // than throwing, which would turn a hallucinated name into a failed turn.
                //
                // This is deliberately ABOVE $onToolCall: a refused tool never ran, so it
                // must not appear in the caller's progress UI as though it did.
                if (! in_array($toolName, $publishedTools, true)) {
                    // The guard deliberately does NOT know WHY a name is unpublished, so it
                    // cannot reproduce the specific reason an executor used to give. That
                    // costs real diagnosability in one known case and the log must carry the
                    // slack: with ControlD configured but its analytics token absent, the
                    // system prompt still advertises controld_dns_queries while the schema
                    // omits it, and the executor previously answered "Control D analytics is
                    // not configured" — actionable — where this now answers generically
                    // (psa-ejzjd.4). Hence 'likely_cause': an operator grepping logs needs
                    // the next step, not just the refusal. Operator-facing remediation at the
                    // settings surface is tracked separately.
                    Log::warning('[AiClient] Refused a tool that was not published to the model', [
                        'tool' => $toolName,
                        'round' => $round + 1,
                        'published_count' => count($publishedTools),
                        'likely_cause' => 'prompt/schema drift — the system prompt may advertise this tool while its integration is unconfigured; check the relevant integration settings before treating this as abuse',
                    ]);

                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolId,
                        // Phrased as availability, not as an accusation: the common cause is
                        // benign prompt/schema drift, not an attack. The "do not retry" is
                        // load-bearing — without it a model that was told in its system prompt
                        // to use this tool will burn rounds re-requesting it.
                        //
                        // It stays GENERIC on purpose: saying "exists but is disabled" would
                        // confirm which capabilities a deployment has to whoever can influence
                        // this loop, and the ticket body is untrusted client text.
                        'content' => json_encode([
                            'error' => "Tool '{$toolName}' is not available in this deployment. Do not retry it; continue without it and say plainly what you could not check.",
                        ]),
                    ];

                    continue;
                }

                if (! is_array($toolInput)) {
                    Log::warning('[AiClient] Refused non-object tool arguments', [
                        'tool' => $toolName,
                        'type' => get_debug_type($toolInput),
                    ]);
                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolId,
                        'content' => json_encode([
                            'error' => 'Tool arguments must be a JSON object. Call REFUSED; retry using the published arguments.',
                        ]),
                    ];

                    continue;
                }

                $keys = $acceptedKeys[$toolName] ?? null;
                $unknown = $keys === null ? [] : array_diff(array_keys($toolInput), $keys);
                if ($unknown !== []) {
                    sort($unknown, SORT_STRING);
                    $ignored = in_array($toolName, $ignoreUndeclaredArgumentsFor, true);
                    Log::warning('[AiClient] Undeclared tool arguments', [
                        'tool' => $toolName,
                        'keys' => array_slice($unknown, 0, 10),
                        'action' => $ignored ? 'ignored' : 'refused',
                    ]);
                    if ($ignored) {
                        $toolInput = array_intersect_key($toolInput, array_flip($keys));
                    } else {
                        sort($keys, SORT_STRING);
                        $accepted = $keys === [] ? 'no arguments' : 'only: '.implode(', ', $keys);
                        $toolResults[] = [
                            'type' => 'tool_result',
                            'tool_use_id' => $toolId,
                            'content' => json_encode([
                                'error' => 'Unsupported tool argument(s): '.implode(', ', array_slice($unknown, 0, 10)).". {$toolName} accepts {$accepted}. Call REFUSED, not ignored; retry using the published arguments.",
                            ]),
                        ];

                        continue;
                    }
                }

                Log::debug('[AiClient] Executing tool', [
                    'tool' => $toolName,
                    'round' => $round + 1,
                ]);

                if ($onToolCall) {
                    $onToolCall($toolName);
                }

                try {
                    $result = $executor($toolName, $toolInput);
                    $resultStr = is_string($result) ? $result : json_encode($result, JSON_PRETTY_PRINT);

                    // Truncate oversized results
                    if (strlen($resultStr) > 50_000) {
                        $resultStr = substr($resultStr, 0, 50_000)."\n\n[TRUNCATED — result exceeded 50,000 characters]";
                    }
                } catch (\Throwable $e) {
                    $resultStr = json_encode(['error' => ErrorSummary::forModel($toolName, $e)]);
                    Log::warning('[AiClient] Tool execution failed', [
                        'tool' => $toolName,
                        'error' => ErrorSummary::of($e),
                    ]);
                }

                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolId,
                    'content' => $resultStr,
                ];
            }

            $messages[] = ['role' => 'user', 'content' => $toolResults];
        }

        return new AiResponse(
            text: $finalText,
            inputTokens: $this->cumulativeInputTokens,
            outputTokens: $this->cumulativeOutputTokens,
            stopReason: 'end_turn',
        );
    }

    // ── Token Tracking ──

    public function cumulativeInputTokens(): int
    {
        return $this->cumulativeInputTokens;
    }

    public function cumulativeOutputTokens(): int
    {
        return $this->cumulativeOutputTokens;
    }

    public function cumulativeTotalTokens(): int
    {
        return $this->cumulativeInputTokens + $this->cumulativeOutputTokens;
    }

    public function resetTokenCounters(): void
    {
        $this->cumulativeInputTokens = 0;
        $this->cumulativeOutputTokens = 0;
    }

    // ── Provider-Specific Calls ──

    private function callAnthropic(
        string $apiKey,
        string $model,
        string $system,
        array $messages,
        int $maxTokens,
        array $tools = [],
        bool $enableCaching = false,
    ): AiResponse {
        // Sanitize inputs to prevent json_encode failures from malformed UTF-8
        $system = $this->sanitizeUtf8($system);
        $messages = $this->sanitizeMessages($messages);

        $body = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => $messages,
        ];

        // Prompt caching: format system as content block with cache_control
        if ($enableCaching) {
            $body['system'] = [
                ['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']],
            ];
        } else {
            $body['system'] = $system;
        }

        if ($tools) {
            $body['tools'] = $tools;
        }

        $headers = [
            'x-api-key' => $apiKey,
            'anthropic-version' => '2023-06-01',
            'Content-Type' => 'application/json',
        ];

        try {
            $response = $this->http->post('https://api.anthropic.com/v1/messages', [
                'headers' => $headers,
                'json' => $body,
            ]);
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $error = json_decode((string) $e->getResponse()->getBody(), true)['error'] ?? null;
            Log::error('[AiClient] Anthropic API error', [
                'status' => $e->getResponse()->getStatusCode(),
                'error_type' => self::errorWord($error['type'] ?? null),
                'error_code' => self::errorWord($error['code'] ?? null),
                'message_count' => count($messages),
                'tool_count' => count($tools),
            ]);

            throw $e;
        }

        $data = json_decode((string) $response->getBody(), true);

        $text = '';
        $toolCalls = [];

        foreach ($data['content'] ?? [] as $block) {
            if ($block['type'] === 'text') {
                $text .= $block['text'];
            } elseif ($block['type'] === 'tool_use') {
                $toolCalls[] = [
                    'id' => $block['id'],
                    'name' => $block['name'],
                    // Preserve as-is; buildAssistantContent forces object serialization
                    'input' => $block['input'] ?? [],
                ];
            }
        }

        $usage = $data['usage'] ?? [];
        $inputTokens = $usage['input_tokens'] ?? 0;
        $outputTokens = $usage['output_tokens'] ?? 0;

        $this->cumulativeInputTokens += $inputTokens;
        $this->cumulativeOutputTokens += $outputTokens;

        Log::debug('[AiClient] Anthropic call', [
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'stop_reason' => $data['stop_reason'] ?? 'unknown',
            'tool_calls' => count($toolCalls),
        ]);

        return new AiResponse(
            text: trim($text),
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            stopReason: $data['stop_reason'] ?? 'unknown',
            toolCalls: $toolCalls,
        );
    }

    /** A type, code or stop reason from the service, never a sentence: that can quote what we sent. */
    private static function errorWord(mixed $value): string|int|null
    {
        return is_int($value) || (is_string($value) && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $value)) ? $value : null;
    }

    private function callOpenAi(
        string $apiKey,
        string $model,
        string $system,
        array $messages,
        int $maxTokens,
    ): AiResponse {
        // Sanitize inputs to prevent json_encode failures from malformed UTF-8
        $system = $this->sanitizeUtf8($system);
        $messages = $this->sanitizeMessages($messages);

        $allMessages = array_merge(
            [['role' => 'system', 'content' => $system]],
            $messages,
        );

        $response = $this->http->post('https://api.openai.com/v1/chat/completions', [
            'headers' => [
                'Authorization' => "Bearer {$apiKey}",
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'messages' => $allMessages,
            ],
        ]);

        $data = json_decode((string) $response->getBody(), true);
        $text = $data['choices'][0]['message']['content'] ?? '';

        $usage = $data['usage'] ?? [];
        $inputTokens = $usage['prompt_tokens'] ?? 0;
        $outputTokens = $usage['completion_tokens'] ?? 0;

        $this->cumulativeInputTokens += $inputTokens;
        $this->cumulativeOutputTokens += $outputTokens;

        Log::debug('[AiClient] OpenAI call', [
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
        ]);

        return new AiResponse(
            text: trim($text),
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            stopReason: $data['choices'][0]['finish_reason'] ?? 'unknown',
        );
    }

    // ── UTF-8 Sanitization ──

    /**
     * Strip invalid UTF-8 byte sequences from text to prevent json_encode failures.
     */
    private function sanitizeUtf8(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * Recursively sanitize all string values in a messages array.
     */
    private function sanitizeMessages(array $messages): array
    {
        return array_map(function ($message) {
            if (is_array($message)) {
                return $this->sanitizeMessages($message);
            }

            return is_string($message) ? $this->sanitizeUtf8($message) : $message;
        }, $messages);
    }

    // ── JSON Parsing ──

    /**
     * Parse JSON from AI response text. Handles code fences and preamble text.
     *
     * Up to three texts are tried: the whole answer, the inside of a code fence, and
     * the part from the first { to the last }. The exception carries the error of the
     * last one tried. The last two are tried only if the answer has such a part.
     *
     * @return array<string, mixed>
     *
     * @throws AiJsonException
     */
    private function parseJson(AiResponse $response): array
    {
        $text = trim($response->text);

        // 1. Try raw decode first
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // 2. Strip markdown code fences
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/', $text, $matches)) {
            $decoded = json_decode(trim($matches[1]), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // 3. Try extracting first { ... } block
        $firstBrace = strpos($text, '{');
        $lastBrace = strrpos($text, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $jsonCandidate = substr($text, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($jsonCandidate, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // Read before anything else can call json_encode() or json_decode().
        $jsonError = json_last_error() === JSON_ERROR_NONE ? 'Not an object or array' : json_last_error_msg();

        Log::warning('[AiClient] Failed to parse JSON from AI response', [
            'response_length' => strlen($text),
        ]);

        throw new AiJsonException((string) (self::errorWord($response->stopReason) ?? 'unknown'), $jsonError, strlen($text));
    }

    // ── Helper: Build assistant content for tool loop ──

    private function buildAssistantContent(AiResponse $response): array
    {
        $content = [];

        if ($response->text !== '') {
            $content[] = ['type' => 'text', 'text' => $response->text];
        }

        foreach ($response->toolCalls as $toolCall) {
            $content[] = [
                'type' => 'tool_use',
                'id' => $toolCall['id'],
                'name' => $toolCall['name'],
                // Force object serialization — Anthropic rejects [] (array) for input
                'input' => $toolCall['input'] ?: (object) [],
            ];
        }

        return $content;
    }
}
