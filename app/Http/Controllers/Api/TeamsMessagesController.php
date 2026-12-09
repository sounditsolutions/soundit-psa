<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OperatorInbox;
use App\Models\TeamsPersona;
use App\Services\Chet\OperatorBridgeTextSanitizer;
use App\Services\Chet\TeamsMessageAttachments;
use App\Services\Teams\ResolvedSender;
use App\Services\Teams\TeamsAmbientService;
use App\Services\Teams\TeamsIdentityResolver;
use App\Services\Teams\TeamsReplyService;
use App\Support\TeamsBotConfig;
use App\Support\TeamsPersonaConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Inbound Bot Framework (Teams) receiver.
 *
 * E1 (the secure pipe): the JWT was already verified FAIL-CLOSED by
 * VerifyBotFrameworkJwt; here we resolve WHO sent the turn (the real PSA user,
 * never a shared account).
 *
 * E2a (the conversational REPLY loop): when the bridge is enabled AND the bot is
 * mentioned by a RESOLVED user AND the reply destination is pinned to the signed
 * serviceUrl claim, run the read-only conversational loop and reply. Everything
 * else just acks 200 (so the channel never retries) with no reply. Mention-only —
 * E2b adds the ambient Haiku-gated chiming-in. Read-only — E3 adds gated writes.
 */
class TeamsMessagesController extends Controller
{
    public function __construct(
        private readonly TeamsIdentityResolver $resolver,
        private readonly TeamsReplyService $replyService,
        private readonly TeamsAmbientService $ambient,
        private readonly OperatorBridgeTextSanitizer $textSanitizer,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $activity = $request->json()->all();
        $activity = is_array($activity) ? $activity : [];

        // Per-person identity. Null (unknown / deactivated / cross-tenant / a
        // signed-aud-vs-recipient mismatch) is already audited inside the resolver; we
        // never act on an unresolved sender. The validated aud (P1 — Teams AI-Staff
        // Personas) is threaded through so the resolver can bind persona/routing
        // resolution to the SIGNED claim rather than the activity body.
        $sender = $this->resolver->resolve($activity, $request->attributes->get('teams_bot_app_id'));

        // Auto-capture (P2 hardening item 8): on a resolved persona's FIRST inbound
        // turn, self-bind its operator-lane conversation from this already aud-
        // verified + serviceUrl-pinned activity. Must run BEFORE routedToPersona()
        // below so that very first turn is also correctly recognised as its own —
        // see captureConversationRefs()'s docblock for the full interaction note.
        if ($sender !== null) {
            $this->captureConversationRefs($sender, $activity, $request);
        }

        // A resolved, ENABLED persona is its own gate everywhere below — the shared
        // teams_bot_enabled toggle only governs the legacy single-bot path (mirrors
        // OperatorDelivery::send()'s persona-is-its-own-gate rule, Task 3 Cluster B).
        $personaActive = $sender?->personaKey !== null;

        if ($this->routedToPersona($sender, $activity)) {
            // A ROUTED TURN IS BY CONSTRUCTION ALREADY ON AN ENABLED LANE, so there is
            // deliberately no enablement gate here. routedToPersona() returns true only
            // via (a) an ACTIVE persona whose own conversation_refs match — persona is
            // its own gate — or (b) chetRoutingEnabled() && the conversation IS Chet's.
            // So `$personaActive || TeamsBotConfig::chetRoutingEnabled()` is a tautology
            // inside this block. The old guard here instead demanded the LEGACY toggle
            // (`$personaActive || TeamsBotConfig::enabled()`), which is off in production
            // because the PSA-native bot is SUPERSEDED — so every Chet turn was
            // recognised and then binned at info level, and Chet could not hear a word.
            // Re-adding an enablement check here would only reintroduce that bug: to turn
            // this lane off, turn OFF teams_chet_routing_enabled. (The legacy teammate
            // reply loop below is a different lane and stays gated by the legacy toggle —
            // honouring chet routing there would resurrect the deprecated bot.)
            //
            // Every remaining exit is a LOST OPERATOR TURN, and each already warns:
            // the unresolved sender below, and the serviceUrl pin inside
            // serviceUrlPinned() itself. Deleting the bogus "bot is disabled" info
            // branch is what makes them reachable — at the production config it
            // short-circuited first, so a dropped turn was only ever whispered.
            if ($sender === null) {
                Log::warning('[Teams Bot] Chet-routed turn from unresolved sender dropped', [
                    'conversation_id' => $activity['conversation']['id'] ?? null,
                ]);
            } elseif ($this->serviceUrlPinned($request, $activity)) {
                $this->enqueueOperatorMessage($sender, $activity);
            }

            return response()->json(['status' => 'ok']);
        }

        if (($personaActive || TeamsBotConfig::enabled())
            && $sender !== null
            && $this->serviceUrlPinned($request, $activity)
        ) {
            $text = $this->stripMention((string) ($activity['text'] ?? ''));
            if ($text !== '' && $this->shouldReply($sender, $text, $activity)) {
                // Run as the resolved user; the reply service is fail-soft (never throws).
                $this->replyService->reply($sender, $text, (string) config('app.name', 'our team'));
            }
        } elseif ($sender !== null) {
            Log::info('[Teams Bot] Authenticated turn received (no reply)', [
                'user_id' => $sender->user->id,
                'conversation_id' => $sender->conversationId,
                'enabled' => TeamsBotConfig::enabled(),
                'persona_active' => $personaActive,
            ]);
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Auto-bind a resolved persona's operator-lane conversation on first contact
     * (P2 hardening item 8). Guarded so it only ever WRITES once per persona:
     * $sender must carry a personaKey (never fires for the legacy single-bot
     * path), the serviceUrl must be pinned to the signed JWT claim (so the value
     * captured is never attacker-influenceable), the activity must carry a
     * non-empty conversation id, and the persona must not already have one bound
     * — an existing binding is NEVER overwritten by a later turn. Fail-soft: a
     * save failure is logged and swallowed, never turning an inbound ack into a
     * 500. Decision (documented for the PR): this binds the persona to its
     * (already aud-verified, hence safe) bot conversation on first contact so its
     * subsequent DMs route consistently to its own operator lane, without a
     * per-persona provisioning wizard. Interaction with item 3: because this runs
     * BEFORE routedToPersona() below, the very first turn both captures AND is
     * itself routed to the operator lane; the persona-is-its-own-gate reply path
     * is reached only once a persona is already bound elsewhere and is mentioned
     * from a different conversation — see PersonaReplyGateTest.
     *
     * Operator-allowlist guarded: the bind above is PERMANENT with no reset
     * path, so an unguarded capture would let whoever DMs the bot first claim
     * the persona's operator lane in both directions ("first sender wins").
     * When TeamsBotConfig::operatorAllowlistUserIds() is NON-EMPTY, only an
     * allowlisted sender's first turn may bind; a non-allowlisted sender's
     * turn is a silent no-op (never captured, never routed to the persona
     * lane either). Fails OPEN — captures regardless of sender — when the
     * allowlist is empty/unconfigured, so hand-registered P2 bring-up still
     * self-establishes with zero setup. Mirrors enqueueOperatorMessage()'s
     * authorized_steer check below.
     */
    private function captureConversationRefs(ResolvedSender $sender, array $activity, Request $request): void
    {
        if ($sender->personaKey === null || ! $this->serviceUrlPinned($request, $activity)) {
            return;
        }

        $conversationId = $activity['conversation']['id'] ?? null;
        if (! is_string($conversationId) || $conversationId === '') {
            return;
        }

        $persona = TeamsPersonaConfig::byKey($sender->personaKey);
        if ($persona === null || (($persona->conversation_refs ?? [])['conversation_id'] ?? null) !== null) {
            return;
        }

        $allowlist = TeamsBotConfig::operatorAllowlistUserIds();
        if ($allowlist !== [] && ! in_array($sender->user->id, $allowlist, true)) {
            return;
        }

        try {
            // Atomic write-once bind. whereNull('conversation_refs') makes concurrent
            // / Bot-Framework-redelivered first-contact turns race-safe — only the
            // first writer matches a row, preserving the "first sender wins" backstop.
            // Updating via the query builder (NOT forceFill on the byKey() instance,
            // which the enabled()/active() memo holds a reference to) means a failure
            // here can never leave a phantom in-memory conversation_id that this same
            // request's routedToPersona() would mis-route into the operator lane.
            $bound = TeamsPersona::whereKey($persona->id)
                ->whereNull('conversation_refs')
                ->update([
                    'conversation_refs' => [
                        'conversation_id' => $conversationId,
                        'service_url' => $request->attributes->get('teams_bot_service_url'),
                    ],
                ]);

            // Query-builder updates fire no model events, so the enabled()/active()
            // memo is not auto-busted — flush explicitly on a successful bind so this
            // same turn's routedToPersona() re-reads the freshly-persisted binding.
            if ($bound === 1) {
                TeamsPersonaConfig::flush();
            }
        } catch (\Throwable $e) {
            Log::info('[Teams Bot] Persona conversation auto-capture failed (fail-soft)', [
                'persona_key' => $sender->personaKey,
                'conversation_id' => $conversationId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * True iff this activity belongs in an OPERATOR lane — either a resolved
     * persona's OWN operator conversation, or (no persona) the shared legacy
     * Chet conversation. Symmetric with Task 3's outbound fail-closed rule
     * (postToOperator(): an ENABLED persona with incomplete/mismatched targets
     * DROPS rather than falling back to the shared legacy lane) — a resolved
     * persona whose conversation doesn't match returns false outright here
     * too, it never falls through to the legacy check below.
     */
    private function routedToPersona(?ResolvedSender $sender, array $activity): bool
    {
        $conversationId = $activity['conversation']['id'] ?? null;
        if (! is_string($conversationId) || $conversationId === '') {
            return false;
        }

        if ($sender?->personaKey !== null) {
            $persona = TeamsPersonaConfig::byKey($sender->personaKey);

            return $persona !== null
                && (($persona->conversation_refs ?? [])['conversation_id'] ?? null) === $conversationId;
        }

        return TeamsBotConfig::chetRoutingEnabled()
            && TeamsBotConfig::chetConversationId() !== null
            && $conversationId === TeamsBotConfig::chetConversationId();
    }

    private function enqueueOperatorMessage(ResolvedSender $sender, array $activity): void
    {
        $senderUserId = $sender->user->id;

        // Store at the STORAGE cap (16000 chars), not the prompt cap: the
        // row keeps the whole message and the poll tool's prompt cap becomes
        // presentation-only, with text_chars preserving the true original
        // length so a capped delivery can say so. An allowlisted sender's
        // text is stored as typed (card Hr8VvKkQ): no credential redaction,
        // injection/marker withhold only; see sanitizeInboundForStorage().
        $stored = $this->textSanitizer->sanitizeInboundForStorage(
            $this->stripMention((string) ($activity['text'] ?? '')),
            $senderUserId,
        );

        $attributes = [
            'conversation_id' => (string) ($activity['conversation']['id'] ?? ''),
            'persona' => $sender->personaKey,
            'kind' => 'human',
            'sender_user_id' => $senderUserId,
            'sender_persona' => null,
            'text' => $stored['text'],
            'text_chars' => $stored['total_chars'],
            // The withhold is a DELIVERY FACT and is recorded here, beside
            // the row, not left to be recognised in the body later: the
            // placeholder is a public literal an operator can send verbatim,
            // so a reader matching on it would call a delivered message
            // withheld and tell the agent there is nothing to recover.
            'text_withheld' => $stored['withheld'],
            'text_redacted' => $stored['redacted'],
            'ts' => $this->activityTimestamp($activity),
            'direct_mention' => $this->botMentioned($activity),
            'authorized_steer' => TeamsBotConfig::isAllowlistedOperator($senderUserId),
            'delivered_at' => null,
            // Card 2Cj3kOsy: activity.text carries no trace of a pasted image or
            // a shared file, so keep metadata refs (never URLs or bytes) and the
            // message id the poll hands to get_teams_message_attachment.
            'attachments' => TeamsMessageAttachments::fromActivity($activity),
            'activity_id' => is_string($activity['id'] ?? null) && preg_match('/^[0-9]{1,32}$/', $activity['id'])
                ? $activity['id']
                : null,
        ];

        // A failed insert must not carry the message into the log (card
        // Hr8VvKkQ, contract:9). QueryException's message interpolates every
        // binding into the SQL, and for an allowlisted sender the bound text
        // is the message as typed, credentials included. So: one fixed log
        // line (exception class and SQLSTATE only, never getMessage(), never
        // bindings), then a fresh exception with a fixed message and NO
        // previous exception, because the handler would otherwise log the
        // chained QueryException's message as well. The request still fails
        // as it did before this catch existed.
        try {
            OperatorInbox::create($attributes);
        } catch (\Throwable $e) {
            // QueryException extends PDOException; its code is the SQLSTATE.
            $sqlState = $e instanceof \PDOException ? (string) $e->getCode() : '';
            Log::error('[Teams Bot] Operator inbox insert failed', [
                'exception_class' => $e::class,
                'sqlstate' => $sqlState !== '' && $sqlState !== '0' ? $sqlState : null,
            ]);

            throw new \RuntimeException('Operator inbox insert failed; the message text is not reproduced here.');
        }
    }

    private function activityTimestamp(array $activity): Carbon
    {
        $ts = $activity['timestamp'] ?? null;
        if (is_string($ts) && $ts !== '') {
            try {
                return Carbon::parse($ts);
            } catch (\Throwable) {
                // Use the receive time when Teams sends a malformed timestamp.
            }
        }

        return now();
    }

    /**
     * An @mention always replies (E2a) — no gate. A non-mention replies only when the
     * E2b ambient service decides to chime in (its own double-dormancy flag + cooldown
     * + the conservative Haiku gate). Short-circuit: an @mention never runs the gate.
     */
    private function shouldReply(ResolvedSender $sender, string $text, array $activity): bool
    {
        return $this->botMentioned($activity) || $this->ambient->shouldChimeIn($sender, $text);
    }

    /** True iff the activity @mentions THIS bot (its recipient.id). */
    private function botMentioned(array $activity): bool
    {
        $botId = $activity['recipient']['id'] ?? null;
        if ($botId === null) {
            return false;
        }

        foreach ($activity['entities'] ?? [] as $entity) {
            if (is_array($entity)
                && ($entity['type'] ?? '') === 'mention'
                && ($entity['mentioned']['id'] ?? null) === $botId) {
                return true;
            }
        }

        return false;
    }

    /** Strip the <at>…</at> mention markup so the model sees just the user's words. */
    private function stripMention(string $text): string
    {
        return trim((string) preg_replace('/<at\b[^>]*>.*?<\/at>/is', '', $text));
    }

    /**
     * Pin the reply destination to the VALIDATED serviceUrl claim (surfaced by the JWT
     * middleware) === the activity's serviceUrl. Fail-closed: a missing or mismatched
     * claim means no reply (defence in depth with TeamsBotClient's host allowlist).
     */
    private function serviceUrlPinned(Request $request, array $activity): bool
    {
        $claim = $request->attributes->get('teams_bot_service_url');
        $activityUrl = $activity['serviceUrl'] ?? null;

        // A trailing slash on the serviceUrl is not security-relevant (same host +
        // path); normalise it away so an inconsequential "/" difference between the
        // signed claim and the activity body can't fail the pin closed.
        $matches = is_string($claim) && $claim !== '' && is_string($activityUrl)
            && rtrim($claim, '/') === rtrim($activityUrl, '/');

        if (! $matches) {
            // serviceUrls are not secrets — log both so a residual mismatch is
            // self-diagnosing instead of needing another live round-trip.
            Log::warning('[Teams Bot] serviceUrl not pinned to the signed claim — not replying', [
                'conversation_id' => $activity['conversation']['id'] ?? null,
                'claim' => is_string($claim) ? $claim : '(missing)',
                'activity_service_url' => is_string($activityUrl) ? $activityUrl : '(missing)',
            ]);

            return false;
        }

        return true;
    }
}
