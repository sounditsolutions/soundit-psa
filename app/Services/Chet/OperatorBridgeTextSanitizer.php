<?php

namespace App\Services\Chet;

use App\Models\OperatorInbox;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\TeamsBotConfig;
use Illuminate\Support\Facades\Log;

class OperatorBridgeTextSanitizer
{
    /**
     * Presentation cap for text going into an agent prompt. Raised from 2000
     * after a silent mid-row cut of a pasted printer log produced a wrong
     * conclusion downstream (T-22782): the cap itself is fine, cutting
     * WITHOUT SAYING SO is not — pair any use of this cap with the
     * truncation metadata from sanitizeForPromptWithMeta().
     */
    public const MAX_TEXT_CHARS = 6000;

    /**
     * The one placeholder the withhold path emits. Named because readers
     * downstream must be able to recognise a withheld body as a placeholder
     * rather than a prefix — see MAX_STORAGE_BYTES and the poll tool.
     */
    public const WITHHELD_PLACEHOLDER = '[operator message withheld - unsafe content]';

    /**
     * Storage cap for operator_inbox.text, applied to the INPUT before
     * redaction. It bounds how much of a paste we keep; it does NOT bound
     * what we store, because redaction runs after it — see
     * MAX_STORAGE_BYTES, which is the guarantee the column actually needs.
     * Teams caps messages well below this, so in practice it never bites.
     * On the as-typed path (an allowlisted operator, no redaction) nothing
     * expands the capped text, so the byte ceiling below is a backstop there.
     */
    public const MAX_STORAGE_CHARS = 16000;

    /**
     * Hard byte ceiling for what is WRITTEN to operator_inbox.text. The
     * column is TEXT (65535 BYTES on MariaDB), and no character cap can
     * bound it: the cap runs before redaction, and redaction replaces each
     * matched token with a marker of unrelated (often greater) length, so a
     * capped-then-redacted string can be longer than the string that was
     * capped. The only measurement the column enforces is bytes on the
     * final string, so that is what sanitizeForStorage() measures and cuts.
     * Overflow here fails the webhook INSERT and loses the operator message
     * outright — and CI is sqlite, which has no such limit, so this edge is
     * never CI-proved. Do not relax it on green tests.
     */
    public const MAX_STORAGE_BYTES = 64000;

    public function __construct(
        private readonly WikiRedactor $redactor,
    ) {}

    /**
     * Card Hr8VvKkQ: inbound Teams text from a sender on the operator
     * allowlist (the authorized_steer test, TeamsBotConfig::isAllowlistedOperator)
     * is stored and delivered AS TYPED. It is not credential-redacted, and the
     * withhold scan it gets is WikiRedactor::scanInjectionAndMarkers(): the
     * injection and marker patterns, with every engine error a withhold. A
     * credential such a sender types is therefore stored in operator_inbox.text
     * and shown to the polling agent. Any other sender's row and every
     * agent-to-agent row get the full pipeline at store and at poll: cap,
     * redact, scan-or-withhold. A human row whose sender is null or not
     * numeric is not as typed, whatever the allowlist holds (0 included).
     *
     * A row stored as typed whose sender is later REMOVED from the allowlist
     * does not get the full pipeline. Nothing re-redacts it at rest: the
     * typed text, credentials included, stays in operator_inbox.text. Only
     * the poll and the attachment fetcher switch back to
     * sanitizeForPromptWithMeta(), which cuts the stored text to
     * MAX_TEXT_CHARS (6,000 characters) BEFORE it redacts. A credential that
     * straddles that cut can therefore reach the agent as a short unredacted
     * fragment that no redaction pattern matches.
     */
    public static function isAsTypedRow(?string $kind, mixed $senderUserId): bool
    {
        return $kind === 'human'
            && is_numeric($senderUserId)
            && TeamsBotConfig::isAllowlistedOperator((int) $senderUserId);
    }

    public function sanitizeForPrompt(string $text, string $placeholder = self::WITHHELD_PLACEHOLDER): string
    {
        return $this->sanitizeForPromptWithMeta($text, $placeholder)['text'];
    }

    /**
     * Same pipeline (cap → redact → scan-or-withhold; the injection and marker
     * patterns are also run on the capped text before redaction, which can hide
     * the first word of a phrase and leave the rest; and a message that would
     * fail the scan without the script rules is withheld too, see
     * WikiRedactor::failsWithoutScriptRules()) with the truncation
     * facts a caller needs to present honestly. `truncated` means "text is
     * an incomplete prefix of the input" — deliberately false on the
     * withheld-placeholder path, where nothing of the original is shown at
     * all — that path reports `withheld` instead, and the two are mutually
     * exclusive: a withheld body must never be presented as a prefix that
     * something could be appended to. `total_chars` is the character count
     * of the INPUT, before the cap and before redaction (redaction changes
     * length, so a stored length can never be compared to a redacted one to
     * detect a cut). `redacted` records a span replacement in this pass,
     * independently of truncation or whole-message withholding.
     *
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    public function sanitizeForPromptWithMeta(
        string $text,
        string $placeholder = self::WITHHELD_PLACEHOLDER,
        int $maxChars = self::MAX_TEXT_CHARS,
    ): array {
        $totalChars = mb_strlen($text);
        $capped = mb_substr($text, 0, $maxChars);
        $redacted = $this->redactor->redact($capped);

        if ($this->redactor->scanInjectionAndMarkers($capped) !== []
            || $this->redactor->scan($redacted) !== []
            || $this->redactor->failsWithoutScriptRules($capped)) {
            Log::warning('[OperatorBridge] Operator message failed prompt safety scan');

            return ['text' => $placeholder, 'truncated' => false, 'total_chars' => $totalChars, 'withheld' => true, 'redacted' => $redacted !== $capped];
        }

        return ['text' => $redacted, 'truncated' => $totalChars > $maxChars, 'total_chars' => $totalChars, 'withheld' => false, 'redacted' => $redacted !== $capped];
    }

    /**
     * The prompt meta for one operator_inbox row, with `withheld` meaning
     * what poll_operator_messages means by it: withheld at ingest (recorded
     * in text_withheld at write time) OR withheld now by this pipeline's
     * scan of the stored text. poll_operator_messages and
     * get_teams_message_attachment both call this (#4887), so the poll can
     * never offer a message that the fetcher treats as not withheld, or the
     * other way round.
     *
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    public function inboxRowPromptMeta(OperatorInbox $row): array
    {
        // The sender test is re-run here from the row's own kind and sender,
        // not read from a stored flag: for a sender removed from the
        // allowlist, rows stored before the removal take the cap-then-redact
        // prompt pipeline here (see isAsTypedRow for what that does not
        // cover). Three call sites must load kind and sender_user_id: the
        // poll in OperatorBridgeToolExecutor and the two row queries in
        // TeamsMessageAttachmentFetcher (linked and unlinked).
        $meta = self::isAsTypedRow($row->kind, $row->sender_user_id)
            ? $this->asTypedWithMeta((string) $row->text, self::WITHHELD_PLACEHOLDER, self::MAX_TEXT_CHARS)
            : $this->sanitizeForPromptWithMeta((string) $row->text);
        $meta['withheld'] = $meta['withheld'] || (bool) $row->text_withheld;

        return $meta;
    }

    /**
     * Ingest-side variant: identical pipeline at the storage cap, so the
     * inbox row keeps (nearly) the whole message and the 6000-char prompt
     * cap becomes presentation-only — the tail survives in the DB for any
     * reader that needs the full body.
     *
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    public function sanitizeForStorage(
        string $text,
        string $placeholder = self::WITHHELD_PLACEHOLDER,
    ): array {
        return $this->fitStorageBytes($this->sanitizeForPromptWithMeta($text, $placeholder, self::MAX_STORAGE_CHARS));
    }

    /**
     * The ingest entry point for one inbound human Teams message: as typed
     * for an allowlisted sender (see isAsTypedRow), otherwise exactly
     * sanitizeForStorage(). Same storage caps either way.
     *
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    public function sanitizeInboundForStorage(string $text, ?int $senderUserId): array
    {
        if (! self::isAsTypedRow('human', $senderUserId)) {
            return $this->sanitizeForStorage($text);
        }

        return $this->fitStorageBytes($this->asTypedWithMeta($text, self::WITHHELD_PLACEHOLDER, self::MAX_STORAGE_CHARS));
    }

    /**
     * Cap, then the injection/marker scan; no redaction. A violation (an
     * injection or marker pattern, or an engine error) withholds the whole
     * message: the placeholder is returned, so a credential typed beside an
     * injection pattern is never stored or shown. `redacted` is false: no
     * span was replaced. No message text is logged.
     *
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    private function asTypedWithMeta(string $text, string $placeholder, int $maxChars): array
    {
        $totalChars = mb_strlen($text);
        $capped = mb_substr($text, 0, $maxChars);

        if ($this->redactor->scanInjectionAndMarkers($capped) !== []) {
            Log::warning('[OperatorBridge] Operator message failed prompt safety scan');

            return ['text' => $placeholder, 'truncated' => false, 'total_chars' => $totalChars, 'withheld' => true, 'redacted' => false];
        }

        return ['text' => $capped, 'truncated' => $totalChars > $maxChars, 'total_chars' => $totalChars, 'withheld' => false, 'redacted' => false];
    }

    /**
     * @param  array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}  $meta
     * @return array{text: string, truncated: bool, total_chars: int, withheld: bool, redacted: bool}
     */
    private function fitStorageBytes(array $meta): array
    {
        // The char cap bounded the INPUT; the column enforces BYTES on the
        // post-redaction string we are about to write, and redaction can
        // make that longer than what was capped. So measure the string that
        // actually gets stored. mb_strcut spends a byte budget without
        // splitting a utf8mb4 sequence, and the result is a genuine prefix
        // of the redacted text — truncated in exactly the sense the flag
        // means. A withheld placeholder is short by construction and is
        // never re-cut, so it can never be relabelled as a prefix.
        if ($meta['withheld'] || strlen($meta['text']) <= self::MAX_STORAGE_BYTES) {
            return $meta;
        }

        return [
            'text' => mb_strcut($meta['text'], 0, self::MAX_STORAGE_BYTES),
            'truncated' => true,
            'total_chars' => $meta['total_chars'],
            'withheld' => false,
            'redacted' => $meta['redacted'],
        ];
    }
}
