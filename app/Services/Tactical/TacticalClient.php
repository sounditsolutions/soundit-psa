<?php

namespace App\Services\Tactical;

use App\Support\SafeUrlInspector;
use App\Support\TacticalConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

class TacticalClient
{
    /**
     * Cap on the transport diagnostic logged when a request never got a response
     * (psa-1355). Long enough for a cURL error in full — "cURL error 28:
     * Operation timed out after 30001 milliseconds with 0 bytes received" is
     * under 100 — short enough that nothing unbounded reaches the line.
     */
    private const MAX_REASON_BYTES = 300;

    /**
     * #3971: seconds added to a cmd() command timeout to form its HTTP budget,
     * covering Tactical's own `timeout + 2` NATS wait plus the round trip.
     */
    private const CMD_TIMEOUT_MARGIN_S = 15.0;

    /**
     * #3971: upper bound on a cmd() HTTP budget. The documented nginx configs
     * (docs/INSTALL.md §5, docker/nginx/default.conf) set no
     * fastcgi_read_timeout, so nginx's 60s default ends a web request that waits
     * longer: the caller gets a 504 before the outcome is classified and
     * audited. Capping below it lets this client's own timeout fire first, with
     * room left for the rest of the request. RunCommandAction accepts at most
     * 30s, so an accepted timeout plus the margin never exceeds this cap.
     */
    private const CMD_TIMEOUT_CAP_S = 45.0;

    /**
     * #8354: seconds one runScript() call may take in all: the first history
     * read, the POST and the later history reads. Under the 60s described above,
     * so the caller still has time to write its audit row.
     */
    private const SCRIPT_BUDGET_S = 55.0;

    /** #8354: part of the script budget the first history read leaves for the later ones. */
    private const SCRIPT_HISTORY_RESERVE_S = 5.0;

    /**
     * #8354: a later history read is not started with less than this left of the budget,
     * nor the old address before the POST with less than this left of the first read's time.
     */
    private const SCRIPT_HISTORY_MIN_S = 0.5;

    /** Rows asked for on a page of the paged history address (#8354). */
    private const SCRIPT_HISTORY_PAGE_SIZE = 25;

    /** #3971: connect budget applied beside a per-request POST timeout. */
    private const CONNECT_TIMEOUT_S = 10.0;

    private Client $http;

    /**
     * The Guzzle base_uri this client resolves relative endpoints against
     * (null when an injected client carries none). Captured ONCE at
     * construction from the same value Guzzle's own buildUri() consults, so
     * the check-creation guard below decides from the URL genuinely
     * requested — never a second derivation that could drift from it
     * (psa-uw2o's TOCTOU lesson; mirrors ServosityClient::$baseUri).
     */
    private readonly ?UriInterface $baseUri;

    /** #8354: seconds, monotonic; null reads hrtime(). */
    private ?\Closure $clock = null;

    /**
     * @param  \GuzzleHttp\Client|null  $http  When null (the zero-arg
     *                                         AppServiceProvider singleton path), a config-driven client is built
     *                                         from the encrypted Settings (X-API-KEY, base_uri, 30s timeout) with
     *                                         redirect-following disabled (P2 §11/B2 outbound hardening: a followed
     *                                         redirect could exfiltrate the 2FA-bypassing key to a metadata host).
     *                                         When provided (the test/bus seam), it is used AS-IS — the injected
     *                                         client owns its own headers; config is NOT consulted.
     * @param  callable|null  $resolver  Host-resolution seam for the request-time
     *                                   SSRF pin (psa-rkf6): host => string[]|false.
     *                                   Defaults to gethostbynamel in production;
     *                                   injected by tests for determinism. Only
     *                                   consulted on the config-driven path.
     * @param  callable|null  $clock  () => float seconds, for the runScript() budget
     *                                (#8354). Defaults to hrtime(); injected by tests.
     */
    public function __construct(?Client $http = null, ?callable $resolver = null, ?callable $clock = null)
    {
        $this->clock = $clock !== null ? $clock(...) : null;

        if ($http !== null) {
            $this->http = $http;
            $base = $http->getConfig('base_uri');
            $this->baseUri = $base instanceof UriInterface
                ? $base
                : (is_string($base) && $base !== '' ? Utils::uriFor($base) : null);

            return;
        }

        $baseUrl = rtrim(TacticalConfig::apiUrl(), '/').'/';
        $this->baseUri = Utils::uriFor($baseUrl);

        // Request-time peer-IP pin (psa-rkf6): validate + pin the target IP on
        // every request, closing the DNS-rebinding TOCTOU the save-time
        // SafeUrlInspector check leaves open.
        $stack = HandlerStack::create();
        $stack->push(self::ssrfPinMiddleware($resolver ?? 'gethostbynamel'), 'tactical_ssrf_pin');

        $this->http = new Client([
            'base_uri' => $baseUrl,
            'handler' => $stack,
            'timeout' => 30,
            'allow_redirects' => false,
            'headers' => [
                'X-API-KEY' => TacticalConfig::get('api_key'),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * Guzzle middleware factory for the request-time SSRF pin (psa-rkf6).
     *
     * Before every outbound request it resolves the target host through
     * $resolver (host => string[] addresses, or false for NXDOMAIN), validates
     * that EVERY resolved address is public/routable via the shared
     * SafeUrlInspector::ipIsSafe() checker, and pins the connection to the
     * validated address(es) with CURLOPT_RESOLVE so curl performs no second DNS
     * lookup. Validate-and-pin are atomic, closing the DNS-rebinding TOCTOU the
     * save-time check cannot: a host that passed save-time validation can never
     * rebind to a private/metadata address at connect time. Fails CLOSED — an
     * unsafe or unresolvable host throws TacticalClientException before connect.
     *
     * Exposed (not private) so it is unit-testable against a mock transport with
     * an injected resolver; production wires it via the constructor above.
     */
    public static function ssrfPinMiddleware(callable $resolver): callable
    {
        return static function (callable $handler) use ($resolver): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $resolver) {
                $uri = $request->getUri();
                $host = $uri->getHost();
                $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

                // Throws (fail closed) before connect if any resolved IP is unsafe.
                $resolveLine = self::resolveAndPin($host, $port, $resolver);

                // Force CURLOPT_RESOLVE: a security control must not be
                // overridable by caller-supplied curl options.
                $curl = $options['curl'] ?? [];
                $curl[CURLOPT_RESOLVE] = $resolveLine;
                $options['curl'] = $curl;

                return $handler($request, $options);
            };
        };
    }

    /**
     * Resolve $host and return a single CURLOPT_RESOLVE entry
     * ("host:port:ip[,ip...]") pinning it to its validated address(es); throw
     * TacticalClientException when the host does not resolve or ANY resolved
     * address is private/reserved. Pre-connect — the request never leaves the
     * box when this throws.
     *
     * @return list<string>
     */
    private static function resolveAndPin(string $host, int $port, callable $resolver): array
    {
        $ips = $resolver($host);
        if ($ips === false || ! is_array($ips) || $ips === []) {
            Log::warning("[TacticalClient] SSRF pin: host '{$host}' did not resolve — refusing.");
            throw new TacticalClientException("Tactical API host '{$host}' did not resolve (refused for safety).");
        }

        foreach ($ips as $ip) {
            if (! SafeUrlInspector::ipIsSafe($ip)) {
                Log::warning("[TacticalClient] SSRF pin: host '{$host}' resolved to non-public {$ip} — refusing.");
                throw new TacticalClientException(
                    "Tactical API host '{$host}' resolved to a private or reserved address ({$ip}); refused."
                );
            }
        }

        return [$host.':'.$port.':'.implode(',', $ips)];
    }

    /**
     * GET a Tactical endpoint.
     *
     * `$timeout` (amendment C) is an optional per-request override in seconds,
     * merged into the Guzzle call — mirroring NinjaClient::getDevice(timeout:).
     * It exists for the cheap LIVE reads (status/checks/software/patches), which
     * want a short ~2-3s bound rather than the 30s client default the action
     * bus's NATS-blocking writes need. When null, no per-request option is set
     * and the client default governs (unchanged behaviour). NOTE: this method
     * still throws on any non-2xx / transport failure — the bound-and-degrade
     * classification lives in TacticalInsightService (the action bus depends on
     * get()/post() throwing), NOT here.
     */
    public function get(string $endpoint, int|float|null $timeout = null): array
    {
        return $this->getDecoded($endpoint, $timeout) ?? [];
    }

    /** get() without its return type: a JSON body can also be a string, a number or true. */
    private function getDecoded(string $endpoint, int|float|null $timeout): mixed
    {
        $options = $timeout !== null ? ['timeout' => $timeout] : [];

        try {
            $response = $this->http->request('GET', $endpoint, $options);
        } catch (GuzzleException $e) {
            Log::error("[TacticalClient] GET {$endpoint} failed", [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP GET {$endpoint})", $e);
        }

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * POST a Tactical endpoint.
     *
     * THE MANDATORY CHECK-CREATION PLATFORM GUARD IS ENFORCED HERE (psa-0pb9m
     * R5). Every POST whose endpoint resolves to the checks/ collection passes
     * TacticalCheckPlatformGuard::assertSafe() before any HTTP is attempted —
     * whichever wrapper, subclass, or future caller composed the request. R5
     * proved that guarding only the named createCheck() wrapper left this
     * generic transport as a second public write seam: a raw
     * post('checks/', …) reached HTTP with no catalog/platform evidence. The
     * transport is where every check-creating write CONVERGES (the psa-mocr
     * choke-point rule), so enforcing the invariant here is what makes
     * "a future caller cannot bypass it" mechanically true instead of a
     * caller convention. The guard call sits OUTSIDE the try block: a refusal
     * is a refusal, never re-wrapped as an HTTP failure.
     */
    public function post(string $endpoint, array $body = [], ?float $timeout = null): mixed
    {
        if ($this->targetsCheckCreation($endpoint)) {
            TacticalCheckPlatformGuard::assertSafe($body, $this);
        }

        // #3971: the patch() per-request seam, same finite-and-positive guard.
        if ($timeout !== null && (! is_finite($timeout) || $timeout <= 0)) {
            throw new \InvalidArgumentException(
                "Tactical POST {$endpoint}: per-request timeout must be a finite number greater than zero seconds."
            );
        }

        $options = ['json' => $body];

        if ($timeout !== null) {
            $options['timeout'] = $timeout;
            // A long read budget must not also become a long connect budget.
            $options['connect_timeout'] = min(self::CONNECT_TIMEOUT_S, $timeout);
        }

        try {
            $response = $this->http->request('POST', $endpoint, $options);
        } catch (GuzzleException $e) {
            Log::error("[TacticalClient] POST {$endpoint} failed", [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP POST {$endpoint})", $e);
        }

        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /**
     * Whether $endpoint resolves to Tactical's check-creation collection
     * endpoint (POST checks/), for the transport-seam platform guard above.
     *
     * TWO match levels, either sufficient (psa-ou9pe fix-forward — the
     * psa-0pb9m R5 raw-path matcher alone was bypassable):
     *
     *  1. SPELLING: the endpoint's own path normalizes to exactly `checks` —
     *     query/fragment stripped, dot segments removed, percent-encoding
     *     decoded, duplicate slashes collapsed, surrounding slashes trimmed —
     *     so relative spellings ('checks', '/checks/', 'checks/?dry=1',
     *     'foo/../checks/', '%63hecks/') cannot carry an unguarded creation
     *     past the seam regardless of base_uri.
     *  2. RESOLUTION: the endpoint resolved against the configured base_uri —
     *     the EXACT UriResolver::resolve() Guzzle's buildUri() applies when
     *     it builds the request — lands on the same normalized path as the
     *     resolved collection (base_uri + 'checks/'). This is what closes the
     *     psa-ou9pe.1 STILL-PRESENT bypass: with base_uri
     *     https://host/api/v3/, a fully-resolved
     *     https://host/api/v3/checks/ (or absolute-path /api/v3/checks/, or
     *     ../v3/checks/) has raw path api/v3/checks — no spelling match — yet
     *     Guzzle sends the POST to the checks collection.
     *
     * The resolution comparison deliberately ignores scheme/host/port: origin
     * comparison is the classic allowlist-bypass zoo (host casing, explicit
     * default ports, trailing-dot FQDNs, IP-literal aliases of the same
     * server), and every miss there is an unguarded write. Matching the
     * resolved PATH alone over-guards a same-path request aimed at a foreign
     * origin — fail-closed the cheap way round: no legitimate caller posts a
     * checks-collection path anywhere but the configured Tactical.
     *
     * The normalization (decode + slash-collapse) mirrors what the upstream
     * stack does before routing — WSGI PATH_INFO arrives percent-decoded and
     * fronting proxies merge duplicate slashes — so a spelling the SERVER
     * would route to the collection cannot read as a different path here.
     *
     * Sub-paths (checks/{id}/…) are not creation and do not match. An
     * endpoint neither parse_url nor PSR-7 can parse cannot resolve to
     * checks/ at all — and no request is buildable from it either, so
     * nothing unguarded can be sent.
     */
    private function targetsCheckCreation(string $endpoint): bool
    {
        $rawPath = parse_url($endpoint, PHP_URL_PATH);
        if (is_string($rawPath) && $rawPath !== '' && self::normalizedRequestPath($rawPath) === 'checks') {
            return true;
        }

        try {
            $endpointUri = Utils::uriFor($endpoint);
        } catch (\InvalidArgumentException) {
            return false; // unparseable: Guzzle cannot build a request from it either
        }

        if ($this->baseUri !== null) {
            $resolvedPath = self::normalizedRequestPath(
                UriResolver::resolve($this->baseUri, $endpointUri)->getPath()
            );
            $collectionPath = self::normalizedRequestPath(
                UriResolver::resolve($this->baseUri, new Uri('checks/'))->getPath()
            );
            if ($resolvedPath === $collectionPath) {
                return true;
            }

            // Collection-valued base_uri (psa-y9ae5.1): when the configured base
            // is ITSELF the checks collection, resolve(base, 'checks/') points at
            // a FICTITIOUS .../checks/checks child, so the comparison above misses
            // an empty / dot / query-only / absolute reference that resolves to the
            // base collection itself. Fail closed when the base's own path is the
            // checks collection and the request resolves to exactly it. Narrow by
            // construction: a normal API-root base has a non-checks base path, so
            // this branch cannot fire for it (the vendor check-CREATION aliases
            // under a normal base are a separate, latent concern — psa-yfegz).
            $basePath = self::normalizedRequestPath($this->baseUri->getPath());
            if (($basePath === 'checks' || str_ends_with($basePath, '/checks'))
                && $resolvedPath === $basePath) {
                return true;
            }

            return false;
        }

        // No configured base: the collection's absolute location is
        // unknowable, so an absolute endpoint whose path ENDS at the checks
        // collection segment is guarded (fail closed — only injected
        // clients can lack a base; the config path always sets one).
        if ($endpointUri->getHost() !== '') {
            $path = self::normalizedRequestPath($endpointUri->getPath());

            return $path === 'checks' || str_ends_with($path, '/checks');
        }

        return false;
    }

    /**
     * Normalize a URI path for the collection comparison above: RFC 3986
     * dot-segment removal (as the PSR-7 resolver applies when Guzzle builds
     * the request URI), percent-decoding and duplicate-slash collapsing (as
     * the upstream server stack applies before routing), a second dot-segment
     * pass (decoding can reveal new ones), then surrounding-slash trimming.
     */
    private static function normalizedRequestPath(string $path): string
    {
        $path = UriResolver::removeDotSegments($path);
        $path = rawurldecode($path);
        $path = preg_replace('#/{2,}#', '/', $path) ?? $path;
        $path = UriResolver::removeDotSegments($path);

        return trim($path, '/');
    }

    /**
     * PUT a Tactical endpoint. Returns the decoded response as-is (mixed).
     *
     * Several Tactical PUT endpoints (core/urlaction/{id}/, alerts/templates/{id}/,
     * and agent maintenance/custom-field endpoints) return the scalar "ok" rather
     * than an object — live-verified 2026-06-17. Return type is `mixed` to handle
     * both scalar and object responses; callers that need an array must guard
     * against a non-array return value themselves.
     */
    public function put(string $endpoint, array $body = []): mixed
    {
        try {
            $response = $this->http->request('PUT', $endpoint, [
                'json' => $body,
            ]);
        } catch (GuzzleException $e) {
            Log::error("[TacticalClient] PUT {$endpoint} failed", [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP PUT {$endpoint})", $e);
        }

        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /**
     * PATCH an endpoint, optionally allowing this ONE call more time than the
     * client's own default.
     *
     * psa-1355: `tactical:reconcile-alerts` PATCHes `alerts/` hourly and failed
     * on every run in the retained production window with `{"status":null}` —
     * no HTTP response at all. The endpoint is healthy; it answers that query in
     * 41-85s, against the 30s timeout the config-driven client is built with. A
     * per-request override lets the one slow analytical endpoint have the time it
     * needs without raising the ceiling for every other Tactical call, where 30s
     * is the right protection.
     *
     * The other verbs are deliberately unchanged: only this one has a caller that
     * needs it, and a seam added to five methods with one user is four untested
     * paths. The shape is here to copy if another endpoint earns it.
     *
     * @param  float|null  $timeout  Seconds for THIS request only, overriding the
     *                               client default. Null leaves the client's own
     *                               timeout in force. Must be a FINITE number
     *                               greater than zero — Guzzle reads 0 as "no
     *                               timeout", which is never what a caller asking
     *                               for a bound means, and NAN/INF both survive a
     *                               bare `<= 0` test (every NAN comparison is
     *                               false) only to reach cURL as that same
     *                               unbounded 0.
     *
     * @throws \InvalidArgumentException when $timeout is not a finite number greater than zero
     */
    public function patch(string $endpoint, array $body = [], ?float $timeout = null): array
    {
        return json_decode($this->patchRawBody($endpoint, $body, $timeout), true) ?? [];
    }

    /**
     * patch()'s transport, returning the raw body undecoded. patch() turns an
     * empty body, `null`, `{}` or a non-JSON page into []; a read that must tell
     * those apart from an empty list (the two log reads below) decodes for itself.
     */
    private function patchRawBody(string $endpoint, array $body, ?float $timeout): string
    {
        if ($timeout !== null && (! is_finite($timeout) || $timeout <= 0)) {
            throw new \InvalidArgumentException(
                "Tactical PATCH {$endpoint}: per-request timeout must be a finite number greater than zero seconds."
            );
        }

        $options = ['json' => $body];

        if ($timeout !== null) {
            $options['timeout'] = $timeout;
        }

        $startedAt = microtime(true);

        try {
            $response = $this->http->request('PATCH', $endpoint, $options);
        } catch (GuzzleException $e) {
            $responseCarrier = self::responseCarrier($e);

            Log::error("[TacticalClient] PATCH {$endpoint} failed", [
                'status' => $responseCarrier?->getResponse()?->getStatusCode(),
                // psa-1355: a null status said only "no response arrived" and the
                // line carried nothing else — no class, no reason, no timing — so
                // a connect failure, a TLS failure and a timeout were one
                // indistinguishable line repeating hourly.
                'exception' => $e::class,
                // The Guzzle message is logged ONLY when no response arrived.
                // With a response it is unsafe: Guzzle's BodySummarizer embeds a
                // ~120-byte summary of the RESPONSE BODY in the message, and a
                // Tactical validation-error body echoes rest_headers including
                // X-Webhook-Key (the reason TacticalClientException::fromGuzzle
                // refuses it too). With no response there is no body to summarize
                // and the text is the transport diagnostic this line was missing.
                //
                // "No response" is decided over the WHOLE cause chain, not just
                // $e — see responseCarrier().
                'reason' => $responseCarrier !== null ? null : self::boundedReason($e->getMessage()),
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                // What THIS call asked for; null means the client default applied.
                // Read beside elapsed_ms it answers the question the original line
                // could not: whether the bound that stopped the call was ours.
                'request_timeout_s' => $timeout,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP PATCH {$endpoint})", $e);
        }

        return (string) $response->getBody();
    }

    /**
     * The first exception in the cause chain that carries an HTTP response.
     *
     * The catch above is on the `GuzzleException` INTERFACE, which any class may
     * implement, and the no-body invariant on `reason` is what stops a response
     * body — `rest_headers` including X-Webhook-Key — reaching an hourly log
     * line. Testing only `$e` decides that invariant on the outermost wrapper:
     * Guzzle's own `RequestException::wrapException()` returns a RequestException
     * with a NULL response and the inner message copied verbatim, so a wrapping
     * middleware would present "no response" to the check while the message
     * still carries the BodySummarizer's summary of the body.
     *
     * Walking the chain decides it on the cause instead, which is where the
     * response actually is. Nothing on today's handler stack wraps like that —
     * this is the guard that keeps it true when something does. The hop cap is
     * against a self-referential chain, not against any real Guzzle shape.
     */
    private static function responseCarrier(\Throwable $e): ?\GuzzleHttp\Exception\RequestException
    {
        $current = $e;

        for ($hops = 0; $current !== null && $hops < 10; $hops++) {
            if ($current instanceof \GuzzleHttp\Exception\RequestException && $current->hasResponse()) {
                return $current;
            }

            $current = $current->getPrevious();
        }

        return null;
    }

    /**
     * A transport exception message, bounded for the log.
     *
     * Only ever called for a failure with NO HTTP response, so there is no body
     * in the text (see the call site). It is still bounded: a cURL message can
     * name the host and URL it failed against, and an unbounded stretch of
     * remote-influenced text does not belong in a log line. Bytes, not
     * characters — a formatter escapes what it is given, and 300 astral
     * characters are 1200 bytes.
     */
    private static function boundedReason(string $message): ?string
    {
        $message = trim($message);

        return $message === '' ? null : mb_strcut($message, 0, self::MAX_REASON_BYTES, 'UTF-8');
    }

    public function delete(string $endpoint): mixed
    {
        try {
            $response = $this->http->request('DELETE', $endpoint);
        } catch (GuzzleException $e) {
            Log::error("[TacticalClient] DELETE {$endpoint} failed", [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP DELETE {$endpoint})", $e);
        }

        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /**
     * Set a custom field value on an agent.
     */
    public function setAgentCustomField(string $agentId, int $fieldId, string $value): void
    {
        $this->put("agents/{$agentId}/", [
            'custom_fields' => [
                ['field' => $fieldId, 'string_value' => $value],
            ],
        ]);
    }

    /**
     * Set a custom field value on a CLIENT via PUT clients/{id}/.
     *
     * This is deliberately NOT updateClientPolicies() with an extra key. Upstream
     * (clients/views.py, GetUpdateDeleteClient::put) the client branch reads
     * `request.data["client"]` UNCONDITIONALLY, so the `client` key must be present
     * in every PUT even when nothing about the client itself is changing — an empty
     * object is the safe no-op, because ClientSerializer is instantiated with
     * partial=True. The `custom_fields` list is a SIBLING key, not nested inside
     * `client`: the view only touches custom fields when "custom_fields" is a
     * top-level key of request.data.
     *
     * Note the upstream asymmetry this shape has to live with: on the client branch
     * ClientCustomFieldSerializer is built WITHOUT partial=True on its update path
     * (the site branch does pass it), so each entry must carry the full field/value
     * pair rather than a partial patch.
     */
    public function setClientCustomField(int $clientId, int $fieldId, string $value): mixed
    {
        return $this->put("clients/{$clientId}/", [
            'client' => (object) [],
            'custom_fields' => [
                ['field' => $fieldId, 'string_value' => $value],
            ],
        ]);
    }

    public function getAgents(): array
    {
        return $this->get('agents/');
    }

    public function getAgent(string $agentId, ?int $timeout = null): array
    {
        return $this->get("agents/{$agentId}/", $timeout);
    }

    public function getClients(): array
    {
        return $this->get('clients/');
    }

    /**
     * Remove one agent via DELETE agents/{agent_id}/.
     *
     * This is NOT a record delete upstream. Tactical's GetUpdateDeleteAgent::delete()
     * sends an `uninstall` command to the agent over NATS fire-and-forget (wait=False),
     * deletes its own row, then removes the MeshCentral node BEST-EFFORT — a mesh
     * failure is only written to Tactical's DebugLog and never reaches this response.
     * The body is a plain string ("{hostname} will now be uninstalled."); it carries no
     * structured status, so success is not observable here and MUST be measured
     * separately with getAgent() (a 404 is the only proof).
     */
    public function deleteAgent(string $agentId): mixed
    {
        return $this->delete("agents/{$agentId}/");
    }

    /**
     * List all automation policies (used as workstation/server policy options
     * during client creation).
     */
    public function getPolicies(): array
    {
        return $this->get('automation/policies/');
    }

    public function createAutomationPolicy(array $body): mixed
    {
        return $this->post('automation/policies/', $body);
    }

    public function getAutomationPolicy(int $policyId): array
    {
        return $this->get("automation/policies/{$policyId}/");
    }

    public function updateAutomationPolicy(int $policyId, array $body): mixed
    {
        return $this->put("automation/policies/{$policyId}/", $body);
    }

    public function deleteAutomationPolicy(int $policyId): mixed
    {
        return $this->delete("automation/policies/{$policyId}/");
    }

    public function getAutomationPolicyRelated(int $policyId): array
    {
        return $this->get("automation/policies/{$policyId}/related/");
    }

    public function updateClientPolicies(int $clientId, array $body): mixed
    {
        return $this->put("clients/{$clientId}/", ['client' => $body]);
    }

    public function updateSitePolicies(int $siteId, array $body): mixed
    {
        return $this->put("clients/sites/{$siteId}/", ['site' => $body]);
    }

    public function updateAgentPolicy(string $agentId, array $body): mixed
    {
        return $this->put("agents/{$agentId}/", $body);
    }

    public function getTasks(): array
    {
        return $this->get('tasks/');
    }

    public function getPolicyTasks(int $policyId): array
    {
        return $this->get("automation/policies/{$policyId}/tasks/");
    }

    public function getPolicyChecks(int $policyId): array
    {
        return $this->get("automation/policies/{$policyId}/checks/");
    }

    /**
     * Create a Tactical check (POST checks/) — the named front door for the
     * MANDATORY platform guard (psa-0pb9m revise). Enforcement itself lives
     * one seam below, in post(): every POST that resolves to checks/ passes
     * TacticalCheckPlatformGuard::assertSafe() before any HTTP, so no route —
     * this wrapper, a future wrapper, or a raw post('checks/', …) — reaches
     * the upstream create without server-derived platform evidence (psa-0pb9m
     * R5: guarding only this wrapper left the generic transport as a second,
     * unguarded public write seam). What the guard refuses: unknown agent
     * platforms, scripts without verifiable platform metadata, dual
     * agent+policy targets, and provably incompatible scripts. A
     * platform-bound check on a POLICY target is allowed only on
     * server-derived membership proof (every current member agent on a
     * compatible platform, from a structurally complete membership read) —
     * there is no caller-assertable override, and deliberately no parameter
     * through which a caller can supply script metadata: the guard resolves
     * it itself from the synced catalog or a live getScripts read (psa-0pb9m
     * R3 — a caller claim is assertion, not evidence).
     *
     * @throws TacticalClientException when the guard refuses (nothing sent).
     */
    public function createCheck(array $body): mixed
    {
        return $this->post('checks/', $body);
    }

    public function createTask(array $body): mixed
    {
        return $this->post('tasks/', $body);
    }

    public function getTask(int $taskId): array
    {
        return $this->get("tasks/{$taskId}/");
    }

    public function updateTask(int $taskId, array $body): mixed
    {
        return $this->put("tasks/{$taskId}/", $body);
    }

    public function deleteTask(int $taskId): mixed
    {
        return $this->delete("tasks/{$taskId}/");
    }

    public function runTask(int $taskId, ?string $agentId = null): mixed
    {
        $body = $agentId !== null ? ['agent_id' => $agentId] : [];

        return $this->post("tasks/{$taskId}/run/", $body);
    }

    public function runPolicyTask(int $taskId): mixed
    {
        return $this->post("automation/tasks/{$taskId}/run/");
    }

    /**
     * Cached policy list for UI dropdowns. Returns an empty array if Tactical
     * is unreachable so the calling view can degrade gracefully.
     *
     * @return array<array{id:int,name:string}>
     */
    public static function cachedPolicies(): array
    {
        if (! TacticalConfig::isEnabled()) {
            return [];
        }

        try {
            return \Illuminate\Support\Facades\Cache::remember(
                'tactical:policies',
                300,
                fn () => (new self)->getPolicies(),
            );
        } catch (\Throwable $e) {
            Log::warning('[TacticalClient] cachedPolicies failed: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Create a new Tactical client with a single default site.
     *
     * TRMM accepts {"client": {...}, "site": {...}} on POST /clients/ and
     * creates both in one call (amidaware/tacticalrmm clients/views.py ::
     * GetAddClients.post). The response body is a plain JSON-encoded string
     * ("Client … was added") rather than an object, so we bypass the array-
     * typed post() helper and use the raw Guzzle call directly.
     *
     * `workstation_policy` and `server_policy` are TRMM policy IDs; pass null
     * to leave them unset (agent inherits global default behavior).
     *
     * @return array{client_name: string, site_name: string} The accepted
     *                                                       names, suitable for storing as tactical_site_id.
     */
    public function createClient(
        string $clientName,
        string $siteName = 'Main',
        ?int $workstationPolicyId = null,
        ?int $serverPolicyId = null,
    ): array {
        $clientBody = ['name' => $clientName];
        if ($workstationPolicyId !== null) {
            $clientBody['workstation_policy'] = $workstationPolicyId;
        }
        if ($serverPolicyId !== null) {
            $clientBody['server_policy'] = $serverPolicyId;
        }

        try {
            $this->http->request('POST', 'clients/', [
                'json' => [
                    'client' => $clientBody,
                    'site' => ['name' => $siteName],
                ],
            ]);
        } catch (GuzzleException $e) {
            Log::error('[TacticalClient] POST clients/ failed', [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle('Tactical API error (HTTP POST clients/)', $e);
        }

        return [
            'client_name' => $clientName,
            'site_name' => $siteName,
        ];
    }

    public function getScripts(?bool $showCommunityScripts = null, ?bool $showHiddenScripts = null): array
    {
        $query = [];
        if ($showCommunityScripts !== null) {
            $query['showCommunityScripts'] = $showCommunityScripts ? 'true' : 'false';
        }
        if ($showHiddenScripts !== null) {
            $query['showHiddenScripts'] = $showHiddenScripts ? 'true' : 'false';
        }

        return $this->get('scripts/'.($query !== [] ? '?'.http_build_query($query) : ''));
    }

    public function createScript(array $body): mixed
    {
        return $this->post('scripts/', $body);
    }

    public function getScriptDetail(int $scriptId): array
    {
        return $this->get("scripts/{$scriptId}/");
    }

    public function updateScript(int $scriptId, array $body): mixed
    {
        return $this->put("scripts/{$scriptId}/", $body);
    }

    public function deleteScript(int $scriptId): mixed
    {
        return $this->delete("scripts/{$scriptId}/");
    }

    public function downloadScript(int $scriptId, bool $withSnippets = true): array
    {
        $query = $withSnippets ? '' : '?with_snippets=false';

        return $this->get("scripts/{$scriptId}/download/{$query}");
    }

    /**
     * Run a curated script on an agent (sync `wait`). Tactical's wait endpoint
     * returns a legacy stdout/stderr string, then the agent patches the real
     * stdout/stderr/retcode to AgentHistory.script_results out-of-band. Keep
     * the normal script-run route for Tactical-side audit/history semantics,
     * then read the new history row to recover the true retcode when available.
     * The new row is the only row of this script on this agent whose id is higher
     * than the highest id read before the POST; two such rows give no return code.
     *
     * #8354: the POST waits min(timeout + 15, 45) seconds, like cmd(). All the
     * requests share SCRIPT_BUDGET_S: the first history read may use what the POST
     * and the reserve leave, and each later read may use what is still left. A
     * history read that fails or runs out of time never discards the POST's answer:
     * that answer is returned as it came.
     *
     * #9581: after a proxy's error answer to the POST the history is read by the same
     * rule. When it gives no result, the POST's exception is thrown.
     */
    public function runScript(string $agentId, int $scriptId, ?array $args = null, int $timeout = 120): mixed
    {
        $deadline = $this->clockSeconds() + self::SCRIPT_BUDGET_S;
        $postTimeout = min($timeout + self::CMD_TIMEOUT_MARGIN_S, self::CMD_TIMEOUT_CAP_S);

        $before = null;
        $paged = true;
        try {
            $firstReadTimeout = self::SCRIPT_BUDGET_S - $postTimeout - self::SCRIPT_HISTORY_RESERVE_S;
            $firstReadEnds = $this->clockSeconds() + $firstReadTimeout;
            try {
                $before = $this->newestHistoryRows($agentId, true, $firstReadTimeout);
            } catch (TacticalClientException $e) {
                // Only a 404 means this server has no paged address.
                if ($e->statusCode() !== 404) {
                    throw $e;
                }
                $paged = false;
                $left = $firstReadEnds - $this->clockSeconds();
                $before = $left < self::SCRIPT_HISTORY_MIN_S ? null : $this->newestHistoryRows($agentId, false, $left);
            }
        } catch (TacticalClientException) {
            // Older Tactical roles may lack AgentHistoryPerms. Preserve the run
            // path and fall back to the legacy immediate response below.
        }

        $body = [
            'output' => 'wait',
            'script' => $scriptId,
            'timeout' => $timeout,
            'args' => $args ?? [],
            'env_vars' => [],
            'run_as_user' => false,
            'emails' => [],
            'emailMode' => 'default',
            'custom_field' => null,
            'save_all_output' => false,
        ];

        // A host lookup is outside cURL's timeout, so the first read can overrun its
        // share. The POST then gets what is left, never less than one second.
        $postTimeout = min($postTimeout, max(1.0, $deadline - $this->clockSeconds()));

        $raw = null;
        $proxyError = null;
        try {
            $raw = $this->post("agents/{$agentId}/runscript/", $body, $postTimeout);
        } catch (TacticalClientException $e) {
            if (! $e->isProxyError()) {
                throw $e;
            }
            $proxyError = $e;
        }

        $result = null;
        if ($before !== null) {
            try {
                $result = $this->waitForScriptHistoryResult($agentId, $scriptId, $before['ids'] === [] ? 0 : max($before['ids']), $paged, $raw, $deadline);
            } catch (TacticalClientException) {
                // The POST's answer, or its error, stands.
            }
        }

        if ($result === null && $proxyError !== null) {
            throw $proxyError;
        }

        return $result ?? $raw;
    }

    /**
     * History rows with their ids: the newest page (`complete` is false when older rows
     * exist beyond it), or the whole history from the unpaged address. Null when the
     * decoded answer is not a list of rows that each have an id, when a page has no
     * integer as its count, or when a page that is not the whole history does not start
     * with a higher id than it ends with.
     *
     * @return array{rows: list<array<string, mixed>>, ids: list<int>, complete: bool}|null
     */
    private function newestHistoryRows(string $agentId, bool $paged, float $timeout): ?array
    {
        if ($paged) {
            $page = $this->getDecoded("agents/v2/{$agentId}/history/?page_size=".self::SCRIPT_HISTORY_PAGE_SIZE, $timeout);
            $rows = $page['results'] ?? null;
            $total = $page['count'] ?? null;
            if (! is_int($total)) {
                return null;
            }
        } else {
            $rows = $this->getDecoded("agents/{$agentId}/history/", $timeout);
            $total = is_array($rows) ? count($rows) : 0;
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? $this->positiveInteger($row['id'] ?? null) : null;
            if ($id === null) {
                return null;
            }
            $ids[] = $id;
        }

        $complete = $total <= count($rows);
        if (! $complete && ($ids === [] || $ids[0] <= $ids[array_key_last($ids)])) {
            return null;
        }

        return ['rows' => $rows, 'ids' => $ids, 'complete' => $complete];
    }

    private function clockSeconds(): float
    {
        return $this->clock !== null ? (float) ($this->clock)() : hrtime(true) / 1e9;
    }

    private function waitForScriptHistoryResult(string $agentId, int $scriptId, int $highestIdBefore, bool $paged, mixed $legacyResponse, float $deadline): ?array
    {
        $legacyOutput = is_scalar($legacyResponse) ? (string) $legacyResponse : null;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            if ($attempt > 0) {
                usleep(250_000);
            }

            $left = $deadline - $this->clockSeconds();
            if ($left < self::SCRIPT_HISTORY_MIN_S) {
                return null;
            }

            $history = $this->newestHistoryRows($agentId, $paged, $left);
            // A page that does not reach back to the first read can hide a new row.
            if ($history === null || (! $history['complete'] && min($history['ids']) > $highestIdBefore)) {
                return null;
            }

            $new = [];
            foreach ($history['rows'] as $i => $row) {
                if ($history['ids'][$i] > $highestIdBefore && $this->historyScriptId($row) === $scriptId) {
                    $new[] = $row;
                }
            }
            if (count($new) > 1) {
                return null;
            }

            $result = $new[0]['script_results'] ?? null;
            if (is_array($result) && $this->historyResultMatchesLegacyOutput($result, $legacyOutput)) {
                return $result;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $result */
    private function historyResultMatchesLegacyOutput(array $result, ?string $legacyOutput): bool
    {
        if ($legacyOutput === null) {
            return true;
        }

        $stdout = $result['stdout'] ?? '';
        $stderr = $result['stderr'] ?? '';
        if (! is_scalar($stdout) || ! is_scalar($stderr)) {
            return false;
        }

        return (string) $stdout.(string) $stderr === $legacyOutput;
    }

    /** @param array<string, mixed> $history */
    private function historyScriptId(array $history): ?int
    {
        $script = $history['script'] ?? null;
        if (is_array($script)) {
            return $this->positiveInteger($script['id'] ?? $script['pk'] ?? null);
        }

        return $this->positiveInteger($script);
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Fire-and-forget script execution. Doesn't wait for output.
     *
     * #8466: POST, like runScript(). Tactical's agents/{id}/runscript/ view
     * (agents/views.py run_script) accepts POST only, so the PUT this sent
     * before was answered 405 and no script ever started. Tactical uses the
     * args it receives, not the script's stored default arguments, so an empty
     * list stays empty. Before it hands them to the agent it replaces a
     * {{client.<Name>}} placeholder in an arg with the value of the client
     * custom field named <Name> (an arg is passed on unaltered when that
     * resolves to nothing). Inferred from Tactical's source (scripts/models.py
     * parse_script_args); to be verified at the #8466 production done-check.
     */
    public function runScriptAsync(string $agentId, int $scriptId, ?array $args = null, int $timeout = 120): void
    {
        $this->post("agents/{$agentId}/runscript/", [
            'output' => 'forget',
            'script' => $scriptId,
            'timeout' => $timeout,
            'args' => $args ?? [],
            'env_vars' => [],
            'run_as_user' => false,
        ]);
    }

    /**
     * Reboot an agent now (sync `rebootnow` over NATS).
     *
     * Endpoint per spec §3: POST /agents/{id}/reboot/. The exact response shape
     * and the offline/natsdown body MUST be confirmed against the live Vultr/
     * Tactical box (P2 gated note) — mocked until then. A non-2xx / connect
     * failure raises TacticalClientException, which the action bus catches and
     * classifies (transport => offline, HTTP error => error).
     */
    /** Scheduled-only single send: no redirect, retry, fallback or forgiving JSON decode. */
    public function submitScheduledOnce(string $type, string $agentId, array $params, ?callable $beforeSend = null): mixed
    {
        [$method, $path, $body] = \App\Services\Technician\Scheduled\TacticalPlan::wire($type, $agentId, $params);
        if ($beforeSend !== null && ! $beforeSend()) {
            throw new \App\Services\Technician\Scheduled\ScheduledNoSend;
        }
        $response = $this->http->request($method, $path, [
            'json' => $body, 'allow_redirects' => false, 'http_errors' => false,
            'connect_timeout' => 10, 'timeout' => min(\App\Services\Technician\Scheduled\ScheduledPolicy::MAX_TRANSPORT_SECONDS, ($params['timeout'] ?? 60) + 10),
        ]);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new \RuntimeException('scheduled_vendor_receipt_unknown');
        }

        return json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
    }

    public function reboot(string $agentId): mixed
    {
        // The reboot endpoint returns the JSON scalar "ok" (not an object), so the
        // response is intentionally typed mixed — any 2xx is success; non-2xx throws.
        return $this->post("agents/{$agentId}/reboot/", []);
    }

    /**
     * Run an ad-hoc command on an agent (sync over NATS). The most dangerous
     * capability in the integration (arbitrary RCE) — the request body is PINNED
     * here server-side (amendment C1): `custom_shell` is ALWAYS null (it would
     * specify an arbitrary interpreter path and bypass the shell allowlist),
     * `run_as_user` ALWAYS false, `env_vars` ALWAYS []. None of those is derived
     * from any caller input; this method takes no parameter for them by design.
     *
     * Endpoint per spec §3: POST /agents/{id}/cmd/. The endpoint returns the
     * command output as a bare JSON string (NOT an object), so the return is
     * typed `mixed` — RunCommandAction::execute normalizes it. The exact body is
     * merge-blocking-verified against the live box (a wrong body on an RCE
     * endpoint silently sends a malformed command).
     *
     * @param  string  $shell  Pre-validated allowlist value (cmd|powershell|shell)
     * @param  string  $cmd  The discrete command string — passed through verbatim,
     *                       NEVER shell-concatenated PSA-side
     */
    public function cmd(string $agentId, string $cmd, string $shell, int $timeout): mixed
    {
        return $this->post("agents/{$agentId}/cmd/", [
            'shell' => $shell,
            'cmd' => $cmd,
            'timeout' => $timeout,
            'custom_shell' => null,
            'run_as_user' => false,
            'env_vars' => [],
        ], self::cmdRequestTimeout($timeout));
    }

    /**
     * #3971: the HTTP budget for one cmd() call. Tactical answers only after the
     * agent replies: send_raw_cmd (amidaware/tacticalrmm,
     * api/tacticalrmm/agents/views.py) waits `timeout + 2` seconds on NATS. The
     * config-built client's 30s timeout therefore ended the wait for any
     * command still running at 30s.
     *
     * @throws \InvalidArgumentException when $commandTimeout is not a finite number greater than zero
     */
    private static function cmdRequestTimeout(float $commandTimeout): float
    {
        if (! is_finite($commandTimeout) || $commandTimeout <= 0) {
            throw new \InvalidArgumentException(
                'Tactical cmd: command timeout must be a finite number greater than zero seconds.'
            );
        }

        return min($commandTimeout + self::CMD_TIMEOUT_MARGIN_S, self::CMD_TIMEOUT_CAP_S);
    }

    /**
     * Shut an agent down (sync over NATS). Unlike reboot, the box stays OFF —
     * remote power-on is impossible (physical/IPMI only); the consequence copy
     * lives in ShutdownAction::summary().
     *
     * Endpoint per spec §3: POST /agents/{id}/shutdown/. Expects a scalar "ok"-
     * style body like reboot, so the return is typed `mixed`.
     */
    public function shutdown(string $agentId): mixed
    {
        return $this->post("agents/{$agentId}/shutdown/", []);
    }

    /**
     * Recover an agent's services. Endpoint per spec §3: POST
     * /agents/{id}/recover/ with body {mode}. `mode=mesh` is synchronous (P3 ships
     * mesh only — see RecoverAction); `tacagent` is async and deferred. Typed
     * `mixed` for shape-safety.
     */
    public function recover(string $agentId, string $mode): mixed
    {
        return $this->post("agents/{$agentId}/recover/", [
            'mode' => $mode,
        ]);
    }

    /**
     * Toggle an agent's maintenance mode (alert suppression). Amendment D3: a
     * PARTIAL PUT of {maintenance_mode: bool} to /agents/{id}/ — the same partial-
     * PUT shape proven by setAgentCustomField, NOT a read-modify-write of the full
     * agent object (which would risk clobbering concurrent field changes).
     */
    public function setMaintenance(string $agentId, bool $enabled): mixed
    {
        return $this->put("agents/{$agentId}/", [
            'maintenance_mode' => $enabled,
        ]);
    }

    public function getSoftware(string $agentId, ?int $timeout = null): array
    {
        return $this->get("software/{$agentId}/", $timeout);
    }

    public function getPatches(string $agentId, ?int $timeout = null): array
    {
        return $this->get("winupdate/{$agentId}/", $timeout);
    }

    public function scanPatches(string $agentId): mixed
    {
        return $this->post("winupdate/{$agentId}/scan/", []);
    }

    public function setPatchAction(int $patchId, string $action): mixed
    {
        return $this->put("winupdate/{$patchId}/", [
            'action' => $action,
        ]);
    }

    public function installApprovedPatches(string $agentId): mixed
    {
        return $this->post("winupdate/{$agentId}/install/", []);
    }

    public function createPatchPolicy(array $body): mixed
    {
        return $this->post('automation/patchpolicy/', $body);
    }

    public function updatePatchPolicy(int $patchPolicyId, array $body): mixed
    {
        return $this->put("automation/patchpolicy/{$patchPolicyId}/", $body);
    }

    public function deletePatchPolicy(int $patchPolicyId): mixed
    {
        return $this->delete("automation/patchpolicy/{$patchPolicyId}/");
    }

    public function resetPatchPolicies(array $body): mixed
    {
        return $this->post('automation/patchpolicy/reset/', $body);
    }

    public function getServices(string $agentId, ?int $timeout = null): array
    {
        return $this->get("services/{$agentId}/", $timeout);
    }

    public function controlService(string $agentId, string $serviceName, string $action): mixed
    {
        return $this->post("services/{$agentId}/{$this->pathSegment($serviceName)}/", [
            'sv_action' => $action,
        ]);
    }

    public function setServiceStartType(string $agentId, string $serviceName, string $startType): mixed
    {
        return $this->put("services/{$agentId}/{$this->pathSegment($serviceName)}/", [
            'startType' => $startType,
        ]);
    }

    public function getAgentChecks(string $agentId, ?int $timeout = null): array
    {
        return $this->get("agents/{$agentId}/checks/", $timeout);
    }

    /**
     * Mint MeshCentral remote-control deep-links for an agent.
     * Tokens are short-lived — callers MUST fetch at click-time and NEVER cache or log the URLs.
     *
     * Returns Tactical's decoded JSON: {hostname, control, terminal, file, status, client, site}
     * where control/terminal/file are absolute https:// URLs containing session tokens.
     *
     * @throws TacticalClientException
     */
    public function getMeshCentralLinks(string $agentId, ?int $timeout = null): array
    {
        return $this->get("agents/{$agentId}/meshcentral/", $timeout);
    }

    public function getAgentTasks(string $agentId): array
    {
        return $this->get("agents/{$agentId}/tasks/");
    }

    // ── Provisioning helpers (P7) ────────────────────────────────────────────

    /**
     * List all URL actions. GET core/urlaction/
     * Used after create to resolve the newly-created action's id (the POST
     * endpoint returns the scalar "ok", not an object with an id field —
     * live-verified 2026-06-17 against dev Tactical).
     *
     * @return list<array{id: int, name: string, ...}>
     */
    public function getUrlActions(): array
    {
        return $this->get('core/urlaction/');
    }

    /**
     * Create a URL action (webhook). POST core/urlaction/
     * Body is built by the provisioning service.
     *
     * NOTE: Tactical returns the scalar "ok" on success, not an object. The
     * provisioning service calls getUrlActions() immediately after to resolve
     * the new id by name.
     *
     * @return mixed Scalar "ok" on success.
     */
    public function createUrlAction(array $body): mixed
    {
        return $this->post('core/urlaction/', $body);
    }

    /**
     * Update an existing URL action. PUT core/urlaction/{id}/
     * Returns scalar "ok" on success (live-verified 2026-06-17).
     *
     * @return mixed Scalar "ok" on success.
     */
    public function updateUrlAction(int $id, array $body): mixed
    {
        return $this->put("core/urlaction/{$id}/", $body);
    }

    /**
     * List all alert templates. GET alerts/templates/
     * Used after create to resolve the newly-created template's id (the POST
     * endpoint returns the scalar "ok", not an object with an id field —
     * live-verified 2026-06-17 against dev Tactical).
     *
     * @return list<array{id: int, name: string, ...}>
     */
    public function getAlertTemplates(): array
    {
        return $this->get('alerts/templates/');
    }

    /**
     * Create an alert template. POST alerts/templates/
     *
     * NOTE: Tactical returns the scalar "ok" on success, not an object. The
     * provisioning service calls getAlertTemplates() immediately after to
     * resolve the new id by name.
     *
     * @return mixed Scalar "ok" on success.
     */
    public function createAlertTemplate(array $body): mixed
    {
        return $this->post('alerts/templates/', $body);
    }

    /**
     * Update an existing alert template. PUT alerts/templates/{id}/
     * Returns scalar "ok" on success (live-verified 2026-06-17).
     *
     * @return mixed Scalar "ok" on success.
     */
    public function updateAlertTemplate(int $id, array $body): mixed
    {
        return $this->put("alerts/templates/{$id}/", $body);
    }

    /**
     * Set the global default alert template. PUT core/settings/ {alert_template: id}
     * Only sends the alert_template field — not a read-modify-write of the full settings object.
     *
     * @return mixed Decoded response from Tactical (shape depends on Tactical version).
     */
    public function setDefaultAlertTemplate(int $templateId): mixed
    {
        return $this->put('core/settings/', ['alert_template' => $templateId]);
    }

    /**
     * Read the global core settings. GET core/settings/
     * Used by the provisioning service to check whether a default template is already set
     * before clobbering it.
     *
     * @return array Decoded settings object.
     */
    public function getCoreSettings(): array
    {
        return $this->get('core/settings/');
    }

    /**
     * List custom field definitions. GET core/customfields/
     *
     * Producer (tacticalrmm, api/tacticalrmm/core/views.py GetAddCustomFields.get):
     * CustomFieldSerializer(fields, many=True).data, a bare list of rows built with
     * fields="__all__" over core/models.py CustomField, so each row also carries
     * options, default values and audit columns. Callers project what they need.
     * Read permission is can_view_customfields (core/permissions.py CustomFieldPerms).
     *
     * Unlike get(), the body is not coerced: get() turns an empty body, `null`,
     * `{}` or a non-JSON page into [] and a JSON scalar into a TypeError. Here
     * the shape is decided on the non-assoc decode, where a JSON object stays an
     * object (an assoc decode would turn `{}` into [], the same as a JSON `[]`).
     * Only a top-level JSON array whose every element is a JSON object is
     * returned, assoc-decoded once that shape is established. The transport
     * and the non-2xx throw are get()'s, through getRawBody().
     *
     * @return list<array<array-key, mixed>>|null The rows, or null when the
     *                                            body's top-level JSON value is
     *                                            not an array of JSON objects.
     */
    public function getCustomFields(): ?array
    {
        $body = $this->getRawBody('core/customfields/');
        $decoded = json_decode($body);

        if (! is_array($decoded)) {
            return null;
        }
        foreach ($decoded as $row) {
            if (! is_object($row)) {
                return null;
            }
        }

        return json_decode($body, true);
    }

    /**
     * One page of Tactical's own audit log. A READ, although the verb is PATCH:
     * tacticalrmm@271759af logs/views.py GetAuditLogs.patch only filters and
     * paginates, and answers {"audit_logs": [...], "total": n}. The rows are
     * AuditLogSerializer (fields="__all__") and carry before_value, after_value
     * and debug_info, which can hold commands, scripts and secrets: the caller
     * must project them.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null audit_logs and total, or null when the body is not that object.
     */
    public function getAuditLogPage(array $body, ?float $timeout = null): ?array
    {
        $raw = $this->patchRawBody('logs/audit/', $body, $timeout);
        $decoded = json_decode($raw);

        if (! is_object($decoded)
            || ! self::isListOfObjects($decoded->audit_logs ?? null)
            || ! is_int($decoded->total ?? null)
            || $decoded->total < 0) {
            return null;
        }

        return json_decode($raw, true);
    }

    /**
     * Tactical's own debug log, newest 1000 rows at most. A READ, although the
     * verb is PATCH: tacticalrmm@271759af logs/views.py GetDebugLog.patch answers
     * a bare list of DebugLogSerializer rows cut at [0:1000], with no time filter
     * and no paging.
     *
     * @param  array<string, mixed>  $body
     * @return list<array<array-key, mixed>>|null Null when the body is not a JSON
     *                                            array of JSON objects.
     */
    public function getDebugLog(array $body, ?float $timeout = null): ?array
    {
        $raw = $this->patchRawBody('logs/debug/', $body, $timeout);

        return self::isListOfObjects(json_decode($raw)) ? json_decode($raw, true) : null;
    }

    /** Decided on a non-assoc decode, where a JSON `{}` is not the same as `[]`. */
    private static function isListOfObjects(mixed $decoded): bool
    {
        if (! is_array($decoded)) {
            return false;
        }
        foreach ($decoded as $row) {
            if (! is_object($row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * get()'s transport (same client, so the same auth, timeout and SSRF pin;
     * same log line and TacticalClientException on a non-2xx or transport
     * failure), returning the raw body undecoded. Used only by getCustomFields().
     */
    private function getRawBody(string $endpoint): string
    {
        try {
            $response = $this->http->request('GET', $endpoint, []);
        } catch (GuzzleException $e) {
            Log::error("[TacticalClient] GET {$endpoint} failed", [
                'status' => ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse())
                    ? $e->getResponse()->getStatusCode()
                    : null,
            ]);
            throw TacticalClientException::fromGuzzle("Tactical API error (HTTP GET {$endpoint})", $e);
        }

        return (string) $response->getBody();
    }

    public function isHealthy(): bool
    {
        try {
            $this->getAgents();

            return true;
        } catch (TacticalClientException) {
            return false;
        }
    }

    /**
     * Get installer info for a Tactical site. TRMM deployment tokens have an
     * expiry; we request 7 days so the URL stays valid for a reasonable
     * window for an end user to click through the portal download page.
     *
     * Source: tacticalrmm 1e786d37 agents/views.py and agents/utils.py:
     *   - Endpoint: POST /agents/installer/ (amidaware/tacticalrmm agents/views.py :: install_agent)
     *   - Required body: installMethod, expires, client, site, goarch, plat, api, agenttype, rdp, ping, power
     *   - For installMethod in {"manual", "mac"}, the server returns JSON {"cmd": ..., "url": ...}
     *     where "url" is the signed agent URL when the signing token is valid,
     *     or the public release URL otherwise (get_agent_url).
     *   - installMethod "exe" returns a generated .exe (FileResponse) rather than JSON.
     *   - installMethod "bash" returns a generated .sh script (FileResponse).
     *   - We pick "manual" for Windows and "mac" for mac/linux so we always get JSON back.
     *     Both return the same shape; the "cmd" differs by platform.
     *
     * #841: "url" ALONE DOES NOT INSTALL ANYTHING. It is TRMM's get_agent_url() —
     * the bare agent binary. Running it opens a status dialog ("Agent: Not Installed")
     * and exits. Registration lives entirely in "cmd", which this method used to
     * discard while telling the user the download would self-register:
     *   - windows ("manual"): the Inno silent-install invocation for the downloaded
     *     file, then `ping 127.0.0.1 -n 7`, then the installed binary with
     *     `-m install --api ... --client-id ... --site-id ... --agent-type ... --auth <token>`.
     *     Upstream assumes the named file is already in the working directory.
     *     We translate this strict grammar into a self-downloading PowerShell command.
     *   - mac/linux ("mac"): self-contained — `curl -L -o <file> '<url>' && chmod +x
     *     <file> && sudo ./<file> -m install ...` — so it carries its own download.
     * InstallerInfo::$installScript carries the composed PowerShell for Windows
     * or the original self-contained command for mac/linux; check-in is not implied.
     *
     * "cmd" CARRIES A LIVE ENROLMENT TOKEN (`--auth`). Treat it exactly like the
     * signed URL: hand it to the caller once, never log it, never persist it.
     *
     * @param  string  $siteId  Format: "ClientName|SiteName" from clients.tactical_site_id
     * @param  string  $platform  One of: 'windows', 'mac', 'linux'
     */
    public function getInstallerInfo(string $siteId, string $platform, string $goarch = 'amd64'): ?\App\Services\Portal\InstallerInfo
    {
        $target = $this->parseInstallTarget($siteId, $platform);
        $architectures = $platform === 'windows' ? ['amd64', '386'] : ['amd64', 'arm64'];
        if ($target === null || ! in_array($goarch, $architectures, true)) {
            return null;
        }

        try {
            $ids = $this->lookupSiteIds($target['client'], $target['site']);
            if ($ids === null) {
                return null;
            }

            $installMethod = $target['plat'] === 'windows' ? 'manual' : 'mac';

            $deployment = $this->post('agents/installer/', [
                'installMethod' => $installMethod,
                'client' => $ids['client'],
                'site' => $ids['site'],
                'expires' => 168,                // hours (7 days)
                'agenttype' => 'workstation',
                'power' => 0,
                'ping' => 0,
                'rdp' => 0,
                'goarch' => $goarch,
                'api' => \App\Support\TacticalConfig::apiUrl(),
                'plat' => $target['plat'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[TacticalClient] installer fetch failed', [
                'site_id' => $siteId,
                'platform' => $platform,
            ]);

            return null;
        }

        $url = $deployment['url'] ?? $deployment['download_url'] ?? null;
        if (! $url) {
            return null;
        }

        // Never log $command and never fold it into an error string: it holds --auth.
        $command = $this->installerCommand($deployment['cmd'] ?? null);

        $windows = $platform === 'windows' && $command !== null
            ? WindowsInstallerCommand::build($command, $url, $goarch) : null;
        if ($platform === 'windows') {
            $command = $windows['script'] ?? null;
        }

        return new \App\Services\Portal\InstallerInfo(
            downloadUrl: $url,
            installScript: $command,
            instructions: $platform === 'windows' && $command !== null
                ? 'Open PowerShell as Administrator and paste the command. It downloads the exact installer into a new temporary folder before installing and enrolling. A download alone does not register the computer; ask us to verify check-in.'
                : self::installerInstructions($target['plat'], $command !== null),
            expectedFilename: $windows['filename'] ?? null,
        );
    }

    /**
     * Generate an enrollment-bearing Windows wrapper. Memory-only bounded sink:
     * Guzzle's default php://temp can spill secrets to disk. Never retry a mint.
     * Source: tacticalrmm 1e786d37, agents/views.py and tacticalrmm/utils.py.
     */
    public function generateWindowsInstaller(string $siteId, string $goarch): string
    {
        if (! in_array($goarch, ['amd64', '386'], true)) {
            throw new TacticalClientException('Choose a supported Windows architecture.');
        }
        $sink = fopen('php://memory', 'w+b');
        try {
            $target = $this->parseInstallTarget($siteId, 'windows');
            $ids = $target !== null ? $this->lookupSiteIds($target['client'], $target['site']) : null;
            if ($target === null || $ids === null) {
                throw new InstallerGenerationException('Installer site is unavailable. Contact us.');
            }
            $response = $this->http->request('POST', 'agents/installer/', [
                'json' => [
                    // `plat` is required by install_agent for EVERY installMethod:
                    // it is read from request.data before the method branch, so
                    // omitting it 500s upstream on the primary EXE path.
                    'installMethod' => 'exe', 'fileName' => 'workstation-setup.exe',
                    'client' => $ids['client'], 'site' => $ids['site'],
                    'expires' => 168, 'agenttype' => 'workstation',
                    'power' => 0, 'ping' => 0, 'rdp' => 0,
                    'goarch' => $goarch, 'plat' => $target['plat'],
                    'api' => TacticalConfig::apiUrl(),
                ],
                'sink' => $sink,
                'timeout' => 120, 'connect_timeout' => 10,
                'http_errors' => false, 'allow_redirects' => false,
                // DRF negotiates its JSON renderer before the view returns FileResponse.
                // An octet-stream-only Accept causes HTTP 406 before generation.
                'headers' => ['Accept' => '*/*'],
                'progress' => static function ($total, $downloaded): void {
                    if ($total > 32 * 1024 * 1024 || $downloaded > 32 * 1024 * 1024) {
                        throw new \RuntimeException('Installer exceeds size limit.');
                    }
                },
            ]);
            $body = (string) $response->getBody();
            $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
            // Only exact, source-verified public diagnostics can leave this layer.
            // Arbitrary vendor text may contain credentials, command lines or HTML.
            $error = json_decode($body, true);
            $message = is_string($error) ? $error : null;
            if (is_array($error) && array_key_exists('ret', $error)) {
                throw new InstallerGenerationException('The upstream installer service could not generate the guided setup. Use the manual fallback or contact us.');
            }
            if ($response->getStatusCode() === 406) {
                throw new InstallerGenerationException('The upstream installer request was not accepted. Use the manual fallback or contact us.');
            }
            if (in_array($message, [
                "Not available in insecure mode. Please use the 'Manual' method.",
                'Something went wrong. Check debug error log for exact error message',
            ], true)) {
                throw new InstallerGenerationException($message);
            }
            if ($response->getStatusCode() !== 200
                || ! in_array($type, ['application/octet-stream', 'application/x-msdownload', 'application/x-msdos-program', 'application/vnd.microsoft.portable-executable'], true)
                || strlen($body) < 1024 || strlen($body) > 32 * 1024 * 1024
                || ! str_starts_with($body, 'MZ')) {
                throw new InstallerGenerationException('The installer could not be validated. Use the manual fallback or contact us.');
            }

            return $body;
        } catch (InstallerGenerationException $e) {
            throw $e;
        } catch (\Throwable) {
            // No raw transport message, response or chained exception: token-bearing.
            throw new InstallerGenerationException('The installer could not be prepared. Use the manual fallback or contact us.');
        } finally {
            if (is_resource($sink)) {
                fclose($sink);
            }
        }
    }

    /**
     * Whether an installer could be minted for this site/platform, WITHOUT
     * minting one (#857). Answers from the same read-only clients/ lookup
     * getInstallerInfo() uses to resolve names to ids; the POST that creates
     * a live enrolment credential never happens here.
     */
    public function supportsInstall(string $siteId, string $platform): bool
    {
        $target = $this->parseInstallTarget($siteId, $platform);
        if ($target === null) {
            return false;
        }

        try {
            return $this->lookupSiteIds($target['client'], $target['site']) !== null;
        } catch (\Throwable $e) {
            Log::warning('[TacticalClient] installer availability check failed', [
                'site_id' => $siteId,
                'platform' => $platform,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Resolve a stored "ClientName|SiteName" mapping to TRMM's numeric site FK,
     * off the same read-only clients/ listing installs use. Agent payloads carry
     * that FK, never the names, so evidence has to resolve it before comparing.
     * Null means the mapping names no live client/site; throws propagate.
     */
    public function resolveSiteId(string $siteId): ?int
    {
        if (! str_contains($siteId, '|')) {
            return null;
        }

        [$clientName, $siteName] = array_map('trim', explode('|', $siteId, 2));

        if ($clientName === '' || $siteName === '') {
            return null;
        }

        return $this->lookupSiteIds($clientName, $siteName)['site'] ?? null;
    }

    /**
     * Validate the "ClientName|SiteName" mapping and map our platform slug to
     * TRMM's. Pure parsing — no network.
     *
     * @return array{client: string, site: string, plat: string}|null
     */
    private function parseInstallTarget(string $siteId, string $platform): ?array
    {
        if (empty($siteId) || ! str_contains($siteId, '|')) {
            return null;
        }

        [$clientName, $siteName] = explode('|', $siteId, 2);
        $clientName = trim($clientName);
        $siteName = trim($siteName);

        if ($clientName === '' || $siteName === '') {
            return null;
        }

        $tacticalPlatform = match ($platform) {
            'windows' => 'windows',
            'mac' => 'darwin',
            'linux' => 'linux',
            default => null,
        };

        if ($tacticalPlatform === null) {
            return null;
        }

        return ['client' => $clientName, 'site' => $siteName, 'plat' => $tacticalPlatform];
    }

    /**
     * TRMM requires numeric client/site IDs; we only store names. Resolve them
     * off the read-only clients/ listing. Throws propagate to the caller.
     *
     * @return array{client: int, site: int}|null
     */
    private function lookupSiteIds(string $clientName, string $siteName): ?array
    {
        $clients = $this->getClients();
        $tacticalClient = collect($clients)->firstWhere('name', $clientName);
        if (! $tacticalClient || empty($tacticalClient['id'])) {
            return null;
        }

        $site = collect($tacticalClient['sites'] ?? [])->firstWhere('name', $siteName);
        if (! $site || empty($site['id'])) {
            return null;
        }

        return ['client' => (int) $tacticalClient['id'], 'site' => (int) $site['id']];
    }

    /**
     * Normalise TRMM's "cmd" for display. Returns null when the field is absent,
     * not a string, blank, or carries anything a one-line command block cannot
     * hold — a truncated or mangled install command is worse than no command,
     * because the user runs it and it half-succeeds.
     *
     * Deliberately NOT length-capped downward: the Windows command is long by
     * construction and silently trimming it would produce exactly the class of
     * failure #841 is about. The upper bound only rejects an implausible payload.
     */
    private function installerCommand(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $command = trim($raw);
        if ($command === '' || mb_strlen($command) > 4000) {
            return null;
        }

        // Control characters (including CR/LF) would break the copy-to-clipboard
        // block into something the user pastes as several commands.
        if (preg_match('/[\x00-\x1F\x7F]/', $command) === 1) {
            return null;
        }

        return $command;
    }

    /**
     * Platform-accurate instructions. The windows command needs the downloaded
     * file beside it; the mac/linux command downloads for itself. When TRMM gave
     * us no usable command we say plainly that the download is not enough,
     * rather than repeating the old self-registration promise.
     */
    private static function installerInstructions(string $tacticalPlatform, bool $hasCommand): string
    {
        if (! $hasCommand) {
            return 'Download the installer, then contact us to complete '
                .'enrollment — this download does not register the device on its own.';
        }

        if ($tacticalPlatform === 'windows') {
            // The TRMM command is cmd.exe syntax: `&&` chaining, a bare executable
            // name resolved from the working directory, and a quoted path in command
            // position. Windows PowerShell 5.1 — the default shell on Windows 10/11 —
            // rejects `&&` outright, and PowerShell 7 would run the silent install
            // while treating the quoted registering step as a string literal, leaving
            // a downloaded-but-unenrolled agent. So name Command Prompt, and say
            // plainly that PowerShell is not it.
            return 'Two steps: download the installer below, then open Command Prompt as '
                .'Administrator (not PowerShell — this command uses Command Prompt syntax) '
                .'in the folder you saved it to and run the command shown. The download on '
                .'its own does not register your device.';
        }

        return 'Open Terminal and run the command shown. It downloads and installs the '
            .'agent, and will ask for your password.';
    }

    private function pathSegment(string $value): string
    {
        return rawurlencode($value);
    }
}
