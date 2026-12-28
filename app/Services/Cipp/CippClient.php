<?php

namespace App\Services\Cipp;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Cache\Repository as CacheInterface;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;

class CippClient
{
    private Client $http;

    private const TOKEN_CACHE_KEY = 'cipp_oauth_token';

    /** The only CIPP endpoint this client POSTs to — see listMessageTrace(). */
    private const MESSAGE_TRACE_ENDPOINT = 'api/ListMessageTrace';

    public function __construct(
        private readonly array $config,
        private readonly CacheInterface $cache,
        ?Client $http = null,
    ) {
        $this->http = $http ?? new Client([
            'base_uri' => rtrim($this->config['api_url'] ?? '', '/').'/',
            'timeout' => 60,
        ]);
    }

    /**
     * Make an authenticated GET request to the CIPP API, returning decoded JSON.
     */
    public function get(string $endpoint, array $params = [], ?float $deadline = null): array
    {
        $response = $this->sendRequest('GET', $endpoint, ['query' => $params], 'application/json', deadline: $deadline);

        $data = json_decode((string) $response->getBody(), true) ?? [];

        if (is_array($data)) {
            // "Still loading" is not "nothing found" — see CippQueueGuard for the
            // vendor shapes and why this must throw rather than unwrap to [].
            CippQueueGuard::assertNotQueueBacked($data);
        }

        // CIPP wraps list results in {"Results": [...]} — unwrap
        if (is_array($data) && isset($data['Results'])) {
            return $data['Results'];
        }

        return $data;
    }

    /**
     * get() for a caller that judges the reply's shape itself: the body exactly as
     * CIPP sent it, not unwrapped, beside its JSON decoding (null when the body is
     * not JSON). The caller can tell a JSON list from an object with list-like
     * keys, which a decoded PHP array cannot. The queue guard still applies.
     * Opt-in; get() is unchanged.
     *
     * @return array{body: string, decoded: mixed}
     */
    public function getDecoded(string $endpoint, array $params = [], ?float $deadline = null): array
    {
        $response = $this->sendRequest('GET', $endpoint, ['query' => $params], 'application/json', deadline: $deadline);

        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if (is_array($data)) {
            CippQueueGuard::assertNotQueueBacked($data);
        }

        return ['body' => $body, 'decoded' => $data];
    }

    /**
     * Make an authenticated GET request and return the raw response bytes.
     *
     * Used for endpoints that return binary payloads (e.g. profile photos).
     * CIPP's api/ListUserPhoto returns raw image bytes when a photo exists, or a
     * JSON error object ({"error": {...}}) when it doesn't — the caller inspects
     * the content type / body to tell them apart.
     *
     * @return array{status: int, contentType: string, body: string}
     */
    public function getRaw(string $endpoint, array $params = [], string $accept = '*/*'): array
    {
        $response = $this->sendRequest('GET', $endpoint, ['query' => $params], $accept);

        return [
            'status' => $response->getStatusCode(),
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => (string) $response->getBody(),
        ];
    }

    /**
     * Fetch a user's M365 profile photo. Returns the raw response — image bytes
     * when a photo is set, or a JSON error payload when none exists.
     *
     * @return array{status: int, contentType: string, body: string}
     */
    public function getUserPhoto(string $tenantFilter, string $userId): array
    {
        return $this->getRaw('api/ListUserPhoto', [
            'TenantFilter' => $tenantFilter,
            'userId' => $userId,
        ]);
    }

    /**
     * Check if the CIPP API is reachable.
     */
    public function isHealthy(): bool
    {
        try {
            $this->get('api/ListTenants');

            return true;
        } catch (CippClientException) {
            return false;
        }
    }

    /**
     * List all tenants managed in CIPP.
     * Returns: [{customerId, defaultDomainName, displayName}, ...]
     */
    public function listTenants(): array
    {
        return $this->get('api/ListTenants');
    }

    /**
     * List M365 license assignments for a tenant.
     *
     * CIPP's Get-CIPPLicenseOverview hand-builds each row (NOT raw Graph
     * subscribedSkus): [{skuId, skuPartNumber, License, CountUsed, CountAvailable,
     * TotalLicenses, TermInfo, ...}, ...], with the seat counts as STRINGS. There is
     * no consumedLicenses key at this layer (psa-d6mf, verified against CIPP-API).
     */
    public function listLicenses(string $tenantFilter): array
    {
        return $this->get('api/ListLicenses', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List all M365 users for a tenant.
     */
    public function listUsers(string $tenantFilter): array
    {
        return $this->get('api/ListUsers', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List all security/M365 groups for a tenant.
     */
    public function listGroups(string $tenantFilter): array
    {
        return $this->get('api/ListGroups', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List groups that a specific user belongs to.
     */
    public function listUserGroups(string $tenantFilter, string $userId): array
    {
        return $this->get('api/ListUserGroups', [
            'TenantFilter' => $tenantFilter,
            'userId' => $userId,
        ]);
    }

    /**
     * List Exchange mailboxes for a tenant.
     */
    public function listMailboxes(string $tenantFilter): array
    {
        return $this->get('api/ListMailboxes', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List per-user MFA registration status for a tenant.
     */
    public function listMFAUsers(string $tenantFilter): array
    {
        return $this->get('api/ListMFAUsers', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List Intune managed devices for a tenant.
     */
    public function listDevices(string $tenantFilter): array
    {
        return $this->get('api/ListDevices', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List Defender state for devices in a tenant.
     */
    public function listDefenderState(string $tenantFilter): array
    {
        return $this->get('api/ListDefenderState', ['TenantFilter' => $tenantFilter]);
    }

    public function listTransportRules(string $tenantFilter): array
    {
        return $this->get('api/ListTransportRules', ['TenantFilter' => $tenantFilter]);
    }

    public function listSafeLinksPolicy(string $tenantFilter): array
    {
        return $this->get('api/ListSafeLinksPolicy', ['TenantFilter' => $tenantFilter]);
    }

    public function listSafeAttachmentsFilters(string $tenantFilter): array
    {
        return $this->get('api/ListSafeAttachmentsFilters', ['TenantFilter' => $tenantFilter]);
    }

    public function listConditionalAccessPolicies(string $tenantFilter): array
    {
        return $this->get('api/ListConditionalAccessPolicies', ['TenantFilter' => $tenantFilter]);
    }

    public function listCompliancePolicies(string $tenantFilter): array
    {
        return $this->get('api/ListCompliancePolicies', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * List the accounts CIPP considers inactive, or NULL when the tenant was not read.
     *
     * The caller clears cipp_inactive client-wide before re-flagging, so it has to be
     * able to tell "CIPP says nobody is inactive" — which MUST clear stale flags —
     * from "CIPP said nothing", which must not touch them. get() collapses both to []
     * (json_decode(...) ?? []), so this endpoint reads through readList() instead.
     */
    public function listInactiveAccounts(string $tenantFilter): ?array
    {
        return $this->readList('api/ListInactiveAccounts', ['TenantFilter' => $tenantFilter]);
    }

    /**
     * GET a list endpoint, returning null — not [] — when the response is not a
     * readable list: an empty, null or unparseable body, or a JSON object that is not
     * a {"Results": [...]} envelope (an {"error": ...} payload, say) — including a bare
     * `{}`, and an envelope whose Results is a single row object rather than a list.
     *
     * A body that really parses to [] (or to {"Results": []}) returns [], and that IS
     * a genuine "nothing here" the caller may act on. Queue-backed answers throw
     * exactly as they do in get() — "still loading" is neither of the two.
     */
    private function readList(string $endpoint, array $params = []): ?array
    {
        $response = $this->sendRequest('GET', $endpoint, ['query' => $params], 'application/json');

        $body = (string) $response->getBody();

        // Decoded twice on purpose. The assoc view is what the queue guard and the
        // caller read, but assoc mode collapses JSON container identity: `{}` arrives
        // as `[]`, which array_is_list() then reports as a verified-empty list — and the
        // inactive pass acts on that by clearing cipp_inactive across the whole client.
        // The identity decode (objects → stdClass) is the only thing that can say "that
        // was an object" — the same reason ServosityClient::getJson() preserves it.
        $data = json_decode($body, true);
        $identity = json_decode($body);

        if (! is_array($data)) {
            Log::warning("[CippClient] {$endpoint} returned an unreadable body — treating as unread, not as empty");

            return null;
        }

        // "Still loading" is not "nothing found" — same guard, same reason, as get().
        CippQueueGuard::assertNotQueueBacked($data);

        if ($identity instanceof \stdClass) {
            // An object body carries rows only as a {"Results": [...]} envelope, and
            // Results must itself be a JSON array: PowerShell's ConvertTo-Json emits a
            // bare object for a one-element result, and one row is not a list of rows.
            if (! property_exists($identity, 'Results') || ! is_array($identity->Results)) {
                Log::warning("[CippClient] {$endpoint} returned an object that is not a Results list — treating as unread, not as empty");

                return null;
            }

            return $data['Results'];
        }

        return array_is_list($data) ? $data : null;
    }

    /**
     * Run a message trace: POST api/ListMessageTrace with a JSON body.
     *
     * This is the only POST to CIPP this client makes (getToken() also POSTs, to
     * the token endpoint), and it is a READ. The endpoint is
     * a constant, not a parameter, on purpose: a general POST would open CIPP's
     * write endpoints, and each of those needs its own ruling (card AsGVKuRa).
     * Do not add a caller for another endpoint here — writes go through
     * CippRestWriteClient.
     *
     * Why POST: CIPP-API Invoke-ListMessageTrace.ps1 (master b4ab8d9a) reads every
     * input from $Request.Body — tenantFilter (:68), days (:90), sender and
     * recipient (:112-113) — and nothing from $Request.Query. A GET with query
     * parameters reaches it with no tenant and no window and answers an empty
     * Results, which read as "no mail" for every tenant. CIPP's own UI POSTs the
     * same keys (CIPP src/pages/email/tools/message-trace/index.jsx:125-139).
     *
     * Same transport as get(): sendRequest() (401 token refresh, 429 backoff) and
     * CippQueueGuard. Unlike get(), it KEEPS Metadata, because for this endpoint
     * Metadata is the difference between an answer and a failure:
     *   - success :189-193  {Results: [...], Metadata: {Returned, Source, Note?}}
     *     where Source is 'Graph' or 'Get-MessageTraceV2' (the fallback);
     *   - failure :198-202  HTTP 500 {Results: [], Metadata: {Error: "..."}}.
     * An HTTP error throws inside sendRequest() like any other. When the error
     * response's body carries a non-empty Metadata.Error string, whatever its HTTP
     * status (not only the 500 above), it is returned as metadata (rows []) so the
     * caller can tell the failure from a silent 0. Beside it, status is the HTTP
     * status and signInCode the AADSTS code in Metadata.Error, if any: the rows can
     * hold one too, in a mail's subject. Any other failure rethrows unchanged.
     *
     * @return array{rows: array<int|string, mixed>, metadata: array<string, mixed>, status?: int, signInCode?: ?string}
     *
     * @throws CippClientException on transport failure, a queue-backed answer, or
     *                             a body that is not a readable Results envelope.
     */
    public function listMessageTrace(string $tenantFilter, int $days, ?string $sender = null, ?string $recipient = null, ?float $deadline = null): array
    {
        $body = ['tenantFilter' => $tenantFilter, 'days' => $days];
        foreach (['sender' => $sender, 'recipient' => $recipient] as $key => $value) {
            if ($value !== null && trim($value) !== '') {
                $body[$key] = trim($value);
            }
        }

        try {
            $response = $this->sendRequest('POST', self::MESSAGE_TRACE_ENDPOINT, ['json' => $body], 'application/json', deadline: $deadline);
        } catch (CippClientException $e) {
            $error = self::messageTraceError($e);
            if ($error === null) {
                throw $e;
            }

            return ['rows' => [], 'metadata' => $error, 'status' => $e->getCode(), 'signInCode' => self::signInErrorCode($error['Error'])];
        }

        // Decoded twice, for the reason readList() gives: assoc mode turns `{}` into
        // `[]`, which array_is_list() would pass as an empty list — the silent 0 this
        // method exists to end. Only the identity decode can say "that was an object".
        $raw = (string) $response->getBody();
        $data = json_decode($raw, true);
        $identity = json_decode($raw);
        if (! is_array($data)) {
            throw new CippClientException('CIPP message trace returned a body that is not a JSON object or array (empty, invalid JSON, a scalar or null)');
        }

        CippQueueGuard::assertNotQueueBacked($data);

        // Invoke-ListMessageTrace answers only with a {Results: [...], Metadata} object
        // (:189-193), so a bare list, `{}`, or a Results that is not a JSON array is not
        // an answer.
        if (! $identity instanceof \stdClass || ! property_exists($identity, 'Results') || ! is_array($identity->Results)) {
            throw new CippClientException('CIPP message trace returned a body that is not a Results envelope');
        }

        $metadata = $data['Metadata'] ?? $data['metadata'] ?? [];
        $error = is_array($metadata) ? ($metadata['Error'] ?? null) : null;

        return [
            'rows' => $data['Results'],
            'metadata' => is_array($metadata) ? $metadata : [],
            'signInCode' => is_string($error) ? self::signInErrorCode($error) : null,
        ];
    }

    /**
     * CIPP's Metadata from a failed message-trace response of any HTTP error status,
     * when its body carries a non-empty Metadata.Error string; null otherwise (the
     * caller rethrows). listMessageTrace() adds the status and the sign-in code.
     *
     * @return array<string, mixed>|null
     */
    private static function messageTraceError(CippClientException $e): ?array
    {
        $previous = $e->getPrevious();
        if (! $previous instanceof \GuzzleHttp\Exception\RequestException || ! $previous->getResponse()) {
            return null;
        }

        try {
            $stream = $previous->getResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $data = json_decode($stream->read(65536), true);
        } catch (\Throwable) {
            return null;
        }

        $metadata = is_array($data) ? ($data['Metadata'] ?? $data['metadata'] ?? null) : null;
        if (! is_array($metadata) || ! is_string($metadata['Error'] ?? null) || trim($metadata['Error']) === '') {
            return null;
        }

        return $metadata;
    }

    /** Single-send read retaining the envelope for composite completeness checks. */
    public function getRawOnce(string $endpoint, array $params, ?float $deadline = null): array
    {
        $response = $this->sendRequest('GET', $endpoint, ['query' => $params], 'application/json', 1, $deadline);

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }

    protected function tokenClient(): Client
    {
        return new Client(['timeout' => 15]);
    }

    /**
     * Get an OAuth2 access token via client_credentials flow.
     * Token is cached in Laravel Cache with a 55-minute TTL (tokens last 60 min).
     */
    private function getToken(?float $deadline = null, ?GuzzleException $lastError = null): string
    {
        $cached = $this->cache->get(self::TOKEN_CACHE_KEY);
        if ($cached) {
            return $cached;
        }

        $tenantId = $this->config['tenant_id'] ?? '';
        $clientId = $this->config['client_id'] ?? '';
        $clientSecret = $this->config['client_secret'] ?? '';
        $applicationId = $this->config['application_id'] ?? $clientId;

        $tokenUrl = "https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token";

        try {
            $tokenClient = $this->tokenClient();
            $response = $tokenClient->post($tokenUrl, $this->deadlineOptions($deadline, 15, $lastError) + [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'scope' => "api://{$applicationId}/.default",
                ],
            ]);
        } catch (GuzzleException $e) {
            if ($deadline !== null && $deadline - self::monotonicNow() < 0.001) {
                throw $this->deadlineFailure($lastError);
            }
            [$detail] = self::failureDetail($e);
            Log::error("[CippClient] Token request failed: {$detail}");
            throw new CippClientException("CIPP OAuth token request failed: {$detail}", $e->getCode(), $e, ownSignInFailed: true);
        }

        if ($deadline !== null && self::monotonicNow() >= $deadline) {
            throw $this->deadlineFailure($lastError);
        }
        $data = json_decode((string) $response->getBody(), true);
        $token = $data['access_token'] ?? null;

        if (! $token) {
            throw new CippClientException('CIPP OAuth response missing access_token', ownSignInFailed: true);
        }

        $expiresIn = (int) ($data['expires_in'] ?? 3600);
        // Cache with 5-minute buffer
        $this->cache->put(self::TOKEN_CACHE_KEY, $token, max(60, $expiresIn - 300));

        return $token;
    }

    /** The interactive read budget (#8355), in seconds. The one place the 20 s lives. */
    public const READ_BUDGET_SECONDS = 20;

    /** Test seam for the one monotonic clock; null is the real clock. */
    private static ?\Closure $clock = null;

    public function readDeadline(): float
    {
        return self::monotonicNow() + self::READ_BUDGET_SECONDS;
    }

    /**
     * The same deadline as readDeadline(), for when no CippClient can be built (a
     * cipp_client_secret that no longer decrypts): the MCP relay is still bounded.
     */
    public static function freshReadDeadline(): float
    {
        return self::monotonicNow() + self::READ_BUDGET_SECONDS;
    }

    /** The clock every CIPP read deadline is measured on (REST and MCP relay). */
    public static function monotonicNow(): float
    {
        return self::$clock !== null ? (float) (self::$clock)() : hrtime(true) / 1e9;
    }

    /** Tests only: drive monotonicNow(), the one clock seam. */
    public static function setClockForTesting(?callable $clock): void
    {
        self::$clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    private function deadlineOptions(?float $deadline, float $cap = 60, ?GuzzleException $lastError = null): array
    {
        if ($deadline === null) {
            return [];
        }
        $remaining = $deadline - self::monotonicNow();
        // Curl truncates sub-millisecond timeouts to zero (unbounded).
        if ($remaining < 0.001) {
            throw $this->deadlineFailure($lastError);
        }

        return ['timeout' => min($cap, $remaining), 'connect_timeout' => min($cap, $remaining)];
    }

    // Tag only locally created deadline failures, never vendor text. Weak keys
    // avoid retaining exceptions in long-lived workers.
    private static ?\WeakMap $deadlineFailures = null;

    public static function isDeadlineFailure(\Throwable $e): bool
    {
        return isset(self::$deadlineFailures[$e]);
    }

    private function deadlineFailure(?GuzzleException $e = null): CippClientException
    {
        $prefix = $e === null ? '' : 'CIPP API error: '.self::failureDetail($e)[0].'; ';

        return self::readDeadlineFailure($prefix, (int) ($e?->getCode() ?? 0), $e);
    }

    /**
     * The #8355 sentence, built in this one place for every site that states it
     * (readDeadlineFailure() and the tenant check's refusal). $budget defaults to
     * READ_BUDGET_SECONDS; it is a parameter so a test can tell the constant from
     * a literal.
     */
    public static function readDeadlineSentence(int $budget = self::READ_BUDGET_SECONDS): string
    {
        return 'CIPP did not answer within '.$budget.' s (upstream timeout; this read is safe to retry)';
    }

    /**
     * The #8355 sentence as a tagged failure (isDeadlineFailure()). Shared with the
     * MCP relay, which passes no prefix, so the message carries no vendor or cURL
     * text. A ConnectionException passed as $previous is kept only as the
     * exception's previous; the relay reads its class to pick its log line, and
     * its message is not logged.
     */
    public static function readDeadlineFailure(string $prefix = '', int $code = 0, ?\Throwable $previous = null): CippClientException
    {
        $failure = new CippClientException($prefix.self::readDeadlineSentence(), $code, $previous);
        self::$deadlineFailures ??= new \WeakMap;
        self::$deadlineFailures[$failure] = true;

        return $failure;
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /** A sign-in code that ends further into an answer than this, in bytes, is not used. */
    private const SIGN_IN_CODE_BOUND = 65536;

    /**
     * The first AADSTS code in a CIPP answer (REST or ExecMCP), without any other
     * part of the text. One that follows an ASCII letter, digit or underscore is
     * passed over. Null when there is none, or when the first one is not 4 to 16
     * digits, is followed by such a character, or ends past the bound.
     */
    public static function signInErrorCode(string $answer): ?string
    {
        return preg_match('/\bAADSTS\d+/', $answer, $match, PREG_OFFSET_CAPTURE)
            && strlen($match[0][0]) >= 10 && strlen($match[0][0]) <= 22
            && $match[0][1] + strlen($match[0][0]) <= self::SIGN_IN_CODE_BOUND
            && ! preg_match('/\w/', $answer[$match[0][1] + strlen($match[0][0])] ?? '')
                ? $match[0][0] : null;
    }

    /** @return array{string, ?string} status, class and codes as text; the sign-in code in the answer */
    private static function failureDetail(GuzzleException $e): array
    {
        $detail = $e->getCode().' '.class_basename($e);
        $signInCode = null;
        $bound = self::SIGN_IN_CODE_BOUND;
        if (method_exists($e, 'getResponse') && $e->getResponse()) {
            $prefix = '';
            $rewindFailed = false;
            try {
                $body = $e->getResponse()->getBody();
                if ($body->isSeekable()) {
                    $body->rewind();
                }
                // Read one byte past the bound to reject a code cut by it.
                while (strlen($prefix) < $bound + 1 && ! $body->eof()) {
                    $chunk = $body->read($bound + 1 - strlen($prefix));
                    if ($chunk === '') {
                        // A body that ends on a read boundary reports EOF only after this empty read.
                        if (! $body->eof()) {
                            throw new \RuntimeException('Stream made no progress');
                        }
                        break;
                    }
                    $prefix .= $chunk;
                }
            } catch (\Throwable) {
                return [$detail, null];
            } finally {
                try {
                    if (isset($body) && $body->isSeekable()) {
                        $body->rewind();
                    }
                } catch (\Throwable) {
                    $rewindFailed = true;
                }
            }
            if ($rewindFailed) {
                return [$detail, null];
            }
            $signInCode = self::signInErrorCode($prefix);
            if ($signInCode !== null) {
                $detail .= " ({$signInCode})";
            }
        }
        if (method_exists($e, 'getHandlerContext')) {
            $context = $e->getHandlerContext();
            if (is_int($context['errno'] ?? null) && $context['errno'] !== 0) {
                $detail .= " (curl {$context['errno']})";
            }
        }

        return [$detail, $signInCode];
    }

    /**
     * Internal request method with OAuth2 Bearer token. Returns the raw PSR-7
     * response so callers can decode JSON or read binary bytes as needed.
     * Auto-retries on 401 (token expired) and 429 (rate limited).
     */
    private function sendRequest(string $method, string $endpoint, array $options, string $accept, int $maxAttempts = 3, ?float $deadline = null): ResponseInterface
    {
        $attempts = 0;
        $lastError = null;

        while ($attempts < $maxAttempts) {
            $attempts++;

            if ($deadline !== null && self::monotonicNow() >= $deadline) {
                throw $this->deadlineFailure($lastError);
            }
            $token = $this->getToken($deadline, $lastError);
            $attemptOptions = $this->deadlineOptions($deadline, 60, $lastError) + $options;
            $attemptOptions['headers'] = [
                'Authorization' => "Bearer {$token}",
                'Accept' => $accept,
            ];

            try {
                $response = $this->http->request($method, $endpoint, $attemptOptions);
                if ($deadline !== null && self::monotonicNow() >= $deadline) {
                    throw $this->deadlineFailure($lastError);
                }

                return $response;
            } catch (GuzzleException $e) {
                $code = $e->getCode();
                $lastError = $e;
                if ($deadline !== null && self::monotonicNow() >= $deadline) {
                    throw $this->deadlineFailure($e);
                }
                $this->deadlineOptions($deadline, 60, $lastError);

                // On 401, clear cached token and retry once
                if ($code === 401 && $attempts < $maxAttempts) {
                    Log::info('[CippClient] 401 received, refreshing token and retrying');
                    $this->cache->forget(self::TOKEN_CACHE_KEY);

                    continue;
                }

                // On 429, wait and retry with exponential backoff
                if ($code === 429 && $attempts < $maxAttempts) {
                    $retryAfter = 2 ** $attempts; // 2s, 4s
                    if (method_exists($e, 'getResponse') && $e->getResponse()) {
                        $header = $e->getResponse()->getHeaderLine('Retry-After');
                        if ($deadline === null) {
                            $retryAfter = (int) ($header ?: $retryAfter);
                        } elseif (ctype_digit($header)) {
                            $retryAfter = (int) $header;
                        } elseif ($header !== '' && ($date = strtotime($header)) !== false) {
                            $retryAfter = max(0, $date - time());
                        }
                    }
                    if ($deadline !== null && $retryAfter >= $deadline - self::monotonicNow()) {
                        [$detail, $signInCode] = self::failureDetail($e);
                        throw new CippClientException('CIPP API error: '.$detail, $code, $e, signInCode: $signInCode);
                    }
                    Log::info("[CippClient] Rate limited on {$endpoint}, retrying in {$retryAfter}s");
                    $this->pause($retryAfter);

                    continue;
                }

                [$detail, $signInCode] = self::failureDetail($e);
                $message = 'CIPP API error: '.$detail;

                Log::error("[CippClient] {$method} {$endpoint} failed: {$message}");
                throw new CippClientException($message, $code, $e, signInCode: $signInCode);
            }
        }

        throw new CippClientException('CIPP request failed after max retries');
    }
}
