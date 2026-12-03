<?php

namespace App\Services\Agent\Escalation;

use App\Models\TeamsPersona;
use App\Models\User;
use App\Services\EmailService;
use App\Services\Teams\TeamsBotClient;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Services\Technician\Notify\TeamsText;
use App\Support\TeamsBotConfig;
use Illuminate\Support\Facades\Log;

class OperatorDelivery
{
    public const TEAMS_SAFE_TEXT_LIMIT = 12000;

    private const FRAGMENT_LIMIT = 500;

    private const CHUNK_HEADER_RESERVE = 64;

    private const MIN_CHUNK_TEXT_LIMIT = 1000;

    public function __construct(
        private readonly TeamsBotClient $bot,
        private readonly TeamsNotifier $teamsWebhook,
        private readonly EmailService $email,
    ) {}

    public function sanitize(string $fragment, string $placeholder = '[message detail withheld - see the cockpit]'): string
    {
        return $this->sanitizeWithMeta($fragment, $placeholder)['text'];
    }

    public function sanitizeMessage(string $message, string $placeholder = '[message detail withheld - see the cockpit]'): string
    {
        return $this->sanitizeMessageWithMeta($message, $placeholder)['text'];
    }

    /** @return array{text: string, meta: OperatorScanMetadata} */
    public function sanitizeWithMeta(string $fragment, string $placeholder = '[message detail withheld - see the cockpit]'): array
    {
        return $this->scanAndEscape(mb_substr($fragment, 0, self::FRAGMENT_LIMIT), $placeholder, 'Fragment', mb_strlen($fragment));
    }

    /** @return array{text: string, meta: OperatorScanMetadata} */
    public function sanitizeMessageWithMeta(string $message, string $placeholder = '[message detail withheld - see the cockpit]'): array
    {
        return $this->scanAndEscape($message, $placeholder, 'Message', mb_strlen($message));
    }

    /**
     * sanitizeMessageWithMeta() WITHOUT TeamsText::escape (teams_post_message,
     * card 5sALzgSC). The agent's own message is not untrusted interpolated data:
     * escaping it stripped its markdown, parentheses and blank lines (TeamsText's
     * docblock says it belongs at interpolation points, never across a whole
     * body). Markdown hardening is the caller's job (TeamsMarkdownPolicy): the
     * caller runs it first and passes its result as $sent. The returned text is
     * $sent, or $message when no $sent is given. text_total_chars and
     * text_truncated describe $message.
     *
     * The method name and $placeholder are kept so callers compile unchanged; the
     * placeholder is no longer used (see scanAndEscape()).
     *
     * @return array{text: string, meta: OperatorScanMetadata}
     */
    public function scanMessageWithMeta(string $message, string $placeholder = '[message detail withheld - see the cockpit]', ?string $sent = null): array
    {
        return $this->scanAndEscape($message, $placeholder, 'Message', mb_strlen($message), escape: false, sent: $sent);
    }

    /**
     * Escape (or not) the outbound text and describe it. There is no output scan:
     * the operator removed the withhold-on-scan-hit from every outbound surface
     * (card 2197PDm2), so the text is never replaced by $placeholder and
     * text_withheld is always false. The metadata keeps its shape for callers and
     * stored receipts; scan_classes is always empty. $placeholder and $label are
     * kept in the signature so the public wrappers stay source-compatible.
     *
     * @return array{text: string, meta: OperatorScanMetadata}
     */
    private function scanAndEscape(string $text, string $placeholder, string $label, int $totalChars, bool $escape = true, ?string $sent = null): array
    {
        $out = $sent ?? $text;

        return [
            'text' => $escape ? TeamsText::escape($out) : $out,
            'meta' => new OperatorScanMetadata(
                false,
                $totalChars > mb_strlen($text),
                $totalChars,
                [],
            ),
        ];
    }

    /**
     * $persona (Teams AI-Staff Personas P1): when non-null, the bot chunk send is
     * scoped to THAT persona's own bot credentials via TeamsBotClient::forPersona()
     * — and its mere presence is its own enabled-gate (the only two sources that
     * ever produce a non-null $persona here — TeamsPersonaConfig::byTokenLabel()/
     * byKey() — already filter to enabled()=true rows), independent of the global
     * teams_bot_enabled toggle.
     *
     * THE BOT LANE IS ENABLED BY ANY OF THREE INDEPENDENT SOURCES — a persona, the
     * legacy teams_bot_enabled toggle, or teams_chet_routing_enabled. That third one
     * was missing, and it is the one production actually runs: the PSA-native bot is
     * SUPERSEDED (teams_bot_enabled=0 deliberately) with ZERO personas, and Chet owns
     * its conversation via teams_chet_routing_enabled=1. So this gate was false for
     * every outbound post — post_to_operator, EscalationNotifier's flag_attention,
     * OperatorNotifier — which then fell through to an unconfigured webhook and
     * returned posted:false. In silence: no error, no warning, it just stopped doing
     * its job. Hence the fail-soft alarm in the else branch below.
     *
     * Do NOT "fix" this by flipping teams_bot_enabled back on — that resurrects the
     * deprecated bot. The toggle is off on purpose; honour chetRoutingEnabled instead.
     *
     * The INBOUND half had the identical bug one gate deeper and was fixed alongside
     * this one: TeamsMessagesController::handle() recognised a Chet-routed turn and
     * then discarded it against the same legacy toggle, so Chet could not hear either.
     * Both directions are now anchored by tests at the REAL production config
     * (teams_bot_enabled=0, zero personas, chet_routing_enabled=1) — see
     * OperatorDeliveryTest and ChetRoutingTest. Keep them that way: every bot-branch
     * test that predates this fix pins teams_bot_enabled='1', a config that does not
     * run in production, which is exactly how both halves shipped broken and green.
     */
    public function send(
        ?User $recipient,
        ?string $conversationId,
        ?string $serviceUrl,
        string $subject,
        string $body,
        ?TeamsPersona $persona = null,
        ?OperatorScanMetadata $scanMetadata = null,
    ): OperatorDeliveryResult {
        $postedToChat = false;
        $posted = false;

        if ($persona !== null && ($conversationId === null || $serviceUrl === null)) {
            // FAIL-CLOSED: an enabled persona with incomplete conversation_refs must
            // DROP, never fall through to the shared legacy webhook below — routing a
            // persona's message into an unrelated channel is a cross-channel misroute.
            // ($posted stays false; the trailing direct-to-user email fallback still runs.)
            Log::warning('[OperatorDelivery] Persona enabled but conversation_refs incomplete - message dropped', [
                'persona_key' => $persona->persona_key,
            ]);
        } elseif (($persona !== null || TeamsBotConfig::enabled() || TeamsBotConfig::chetRoutingEnabled()) && $conversationId !== null && $serviceUrl !== null) {
            try {
                // Conditional (rather than an unconditional ->forPersona($persona) call)
                // so the null-persona path never even touches forPersona() — byte-identical
                // interaction with $this->bot, not just byte-identical net behavior.
                $bot = $persona !== null ? $this->bot->forPersona($persona) : $this->bot;
                $mentions = [];
                $mentionPrefix = '';

                if ($recipient?->microsoft_id !== null) {
                    $member = $bot->getConversationMember($serviceUrl, $conversationId, $recipient->microsoft_id);
                    if ($member !== null && isset($member['id'])) {
                        $mentionName = TeamsText::escape($recipient->name);
                        $mentionName = $mentionName !== '' ? $mentionName : 'operator';
                        $mentions = [['mentionId' => $member['id'], 'name' => $mentionName]];
                        $mentionPrefix = "<at>{$mentionName}</at> ";
                    }
                }

                $postedToChat = $this->sendBotChunks($bot, $serviceUrl, $conversationId, $body, $mentions, $mentionPrefix);
                $posted = $postedToChat;
            } catch (\Throwable $e) {
                Log::warning('[OperatorDelivery] Bot send failed - falling back to email only', [
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            // FAIL-SOFT ALARM: we are declining to use a conversation we actually HAVE.
            // This branch dropping every operator post silently — no error, just
            // posted:false — is exactly how the outbound Chet lane stayed dead in
            // production. If a conversation is configured, saying nothing is not an
            // option: log which gate condition failed, loudly enough to diagnose.
            // (No conversation at all is a legitimate webhook-only deployment, not a
            // fault — hence the guard, so this never becomes background noise.)
            // NOTE: $persona is necessarily null here — a non-null persona is fully
            // handled by the two branches above — so the only gates left to report
            // are the two global toggles and the completeness of the target.
            if ($conversationId !== null) {
                Log::warning('[OperatorDelivery] Teams bot post skipped despite a configured conversation - falling back to the webhook', [
                    'reason' => $serviceUrl === null ? 'service_url_missing' : 'no_enabled_bot_lane',
                    'conversation_id' => $conversationId,
                    'has_service_url' => $serviceUrl !== null,
                    'teams_bot_enabled' => TeamsBotConfig::enabled(),
                    'chet_routing_enabled' => TeamsBotConfig::chetRoutingEnabled(),
                    'bot_configured' => TeamsBotConfig::configured(),
                ]);
            }

            try {
                $posted = $this->sendWebhookChunks($subject, $body);
            } catch (\Throwable $e) {
                Log::warning('[OperatorDelivery] Webhook post failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($recipient?->email !== null && $recipient->email !== '') {
            try {
                $this->email->sendNew($recipient->email, $subject, $body, null, null, null);
            } catch (\Throwable $e) {
                Log::warning('[OperatorDelivery] Email delivery failed', [
                    'user_id' => $recipient->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return new OperatorDeliveryResult(
            posted: $posted,
            postedToChat: $postedToChat,
            remoteMessageId: null,
            scanMetadata: $scanMetadata,
        );
    }

    /**
     * @param  array<int, array{mentionId: string, name: string}>  $mentions
     */
    private function sendBotChunks(
        TeamsBotClient $bot,
        string $serviceUrl,
        string $conversationId,
        string $body,
        array $mentions,
        string $mentionPrefix,
    ): bool {
        $posted = true;
        $postBodies = $this->postBodies($body, $mentionPrefix);

        foreach ($postBodies as $index => $postBody) {
            $posted = $bot->sendMessageWithMentions(
                $serviceUrl,
                $conversationId,
                $postBody,
                $index === 0 ? $mentions : [],
            ) && $posted;
        }

        return $posted;
    }

    private function sendWebhookChunks(string $subject, string $body): bool
    {
        $posted = true;

        foreach ($this->postBodies($body) as $postBody) {
            $posted = $this->teamsWebhook->post($subject, $postBody) && $posted;
        }

        return $posted;
    }

    /** @return array<int, string> */
    private function postBodies(string $body, string $firstPrefix = ''): array
    {
        $textLimit = max(
            self::MIN_CHUNK_TEXT_LIMIT,
            self::TEAMS_SAFE_TEXT_LIMIT - mb_strlen($firstPrefix) - self::CHUNK_HEADER_RESERVE,
        );
        $chunks = $this->splitText($body, $textLimit);
        $total = count($chunks);

        return array_map(
            fn (string $chunk, int $index): string => ($index === 0 ? $firstPrefix : '')
                .($total > 1 ? '['.($index + 1)."/{$total}] " : '')
                .$chunk,
            $chunks,
            array_keys($chunks),
        );
    }

    /** @return array<int, string> */
    private function splitText(string $text, int $limit): array
    {
        if (mb_strlen($text) <= $limit) {
            return [$text];
        }

        $chunks = [];
        $remaining = $text;

        while (mb_strlen($remaining) > $limit) {
            $window = mb_substr($remaining, 0, $limit + 1);
            $splitAt = $this->splitPosition($window, $limit);
            $chunk = mb_substr($remaining, 0, $splitAt);

            if ($chunk === '') {
                $chunk = mb_substr($remaining, 0, $limit);
                $splitAt = $limit;
            }

            $chunks[] = $chunk;
            $remaining = mb_substr($remaining, $splitAt);
        }

        if ($remaining !== '') {
            $chunks[] = $remaining;
        }

        return $chunks;
    }

    private function splitPosition(string $window, int $limit): int
    {
        $preferredFloor = (int) floor($limit * 0.6);

        foreach (["\n\n", "\n", '. ', '! ', '? ', '; ', ': ', ', '] as $boundary) {
            $position = mb_strrpos($window, $boundary);
            if ($position !== false && $position >= $preferredFloor && $position <= $limit) {
                return $position + mb_strlen($boundary);
            }
        }

        $position = mb_strrpos(mb_substr($window, 0, $limit), ' ');
        if ($position !== false && $position > 0) {
            return $position + 1;
        }

        return $limit;
    }
}
