<?php

namespace App\Services\Wiki;

use App\Enums\WikiAuthorType;
use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Client;
use App\Models\User;
use App\Models\WikiPage;
use App\Services\Wiki\Mining\RedactedText;
use App\Services\Wiki\Mining\WikiRedactor;
use App\Support\WikiConfig;
use Illuminate\Support\Facades\DB;

class WikiPageAuthoringTool
{
    private const MAX_BODY_LENGTH = 200000;

    private const AI_MARKER_PREFIX = '> AI-authored draft by ';

    private const REDACTION_MARK = '[REDACTED:credential]';

    private const MODE_REPLACE = 'replace';

    private const MODE_APPEND = 'append';

    private const CHANGED_DURING_CALL = 'The page changed during this call: another write landed between this append reading the page and writing it. Retry the append. Nothing was written; the page was not changed.';

    private const SCAN_WITHHELD = 'The append was refused: redaction returned a single redaction mark in place of the whole joined body. Either everything in the body had to be hidden, or a pattern-engine error meant that the body could not be checked in full. Storing it would replace the whole page with one mark. Nothing was written; the page was not changed.';

    private const APPEND_FAILED = 'The append failed with an error. The page may or may not have changed: if the error came while the change was being committed, the write may have gone through. Read the page back before you retry, or the piece may be stored twice.';

    private const TAIL_REFUSED = 'The append was refused: the last line of the stored page body holds a redacted value (a [REDACTED:credential] mark stands on it, or the body ends in one followed only by whitespace or slashes), and text appended there could be read as part of that value. Append refuses at that point whatever the text. To go on, use replace mode to send the whole body, so that no redaction mark stands on its last line and it does not end in one followed only by whitespace or slashes; appends then work again. Nothing was written; the page was not changed.';

    private const READBACK_NOTE = 'body_sha256 and body_bytes describe the page body as stored after redaction and the AI-draft marker, read back after the write. They will not match a copy of the text you sent if anything was redacted or the marker line was added or rewritten.';

    public function __construct(
        private readonly WikiPageService $pages,
        private readonly WikiRedactor $redactor,
    ) {}

    /** @return array<string, mixed> */
    public function create(array $input, ?int $clientId, ?int $userId): array
    {
        $base = $this->prepare($input, $clientId, $userId, 'wiki_create_page');
        if (isset($base['error'])) {
            return $base;
        }

        /** @var User $actor */
        $actor = $base['actor'];
        $body = $this->withAiMarker($base['body_md'], $actor);
        $meta = $this->aiMeta(null, $actor, 'wiki_create_page');
        $sourceRefs = $this->sourceRefs($actor, 'wiki_create_page', $clientId);
        $summary = $base['change_summary'] ?: 'Created by MCP wiki_create_page';

        try {
            $page = $this->pages->create([
                'scope' => $clientId === null ? WikiScope::Global : WikiScope::Client,
                'client_id' => $clientId,
                'slug' => $base['slug'],
                'title' => $base['title'],
                'kind' => WikiPageKind::Runbook,
                'parent_page_id' => null,
                'body_md' => $body,
                'meta' => $meta,
            ], WikiAuthorType::Ai, $actor->id, $summary, $sourceRefs);
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }

        return $this->result($page) + $this->readback($page) + $this->redactionReport($this->callRedactions($base, null));
    }

    /** @return array<string, mixed> */
    public function update(array $input, ?int $clientId, ?int $userId): array
    {
        $mode = $this->mode($input);
        if ($mode === null) {
            return ['error' => 'mode must be "replace" or "append" when given. The page was not changed.'];
        }

        // Append-mode refusals all end by saying the page was not changed; replace
        // mode keeps its existing messages unchanged.
        $unchanged = $mode === self::MODE_APPEND ? ' Nothing was written; the page was not changed.' : '';

        $base = $this->prepare($input, $clientId, $userId, 'wiki_update_page');
        if (isset($base['error'])) {
            return ['error' => $base['error'].$unchanged];
        }

        // Append mode is for global pages only (client pages are written whole, in
        // replace mode). Refused before the page lookup: no page is read or written.
        // prepare() above has already read the client and actor rows.
        if ($mode === self::MODE_APPEND && $clientId !== null) {
            return ['error' => 'wiki_update_page append mode is for global pages only; use replace mode for a client page.'.$unchanged];
        }

        if ($clientId !== null) {
            // Client scope: (Client, client_id, slug) only. Never the global page or
            // another client's page with the same slug.
            $page = WikiPage::active()
                ->forClient($clientId)
                ->where('slug', $base['slug'])
                ->first();

            if (! $page) {
                return ['error' => "Wiki page '{$base['slug']}' not found in client {$clientId} scope."];
            }
        } else {
            $page = WikiPage::active()
                ->globalScope()
                ->where('slug', $base['slug'])
                ->first();

            if ($mode === self::MODE_APPEND) {
                $refusal = $this->updateRefusal($page, $base['slug']);
                if ($refusal !== null) {
                    return ['error' => $refusal.$unchanged];
                }

                return $this->append($page, $base, $unchanged);
            }

            if (! $page) {
                return ['error' => "Global wiki page '{$base['slug']}' not found."];
            }

            if ($page->client_id !== null || $page->scope !== WikiScope::Global) {
                return ['error' => 'wiki_update_page can only update global SOP/runbook pages.'];
            }
        }

        if ($page->kind !== WikiPageKind::Runbook) {
            return ['error' => 'wiki_update_page can only update runbook/SOP pages.'];
        }

        /** @var User $actor */
        $actor = $base['actor'];
        $body = $this->withAiMarker($base['body_md'], $actor);
        $meta = $this->aiMeta($page, $actor, 'wiki_update_page');
        $sourceRefs = $this->sourceRefs($actor, 'wiki_update_page', $clientId);
        $summary = $base['change_summary'] ?: 'Updated by MCP wiki_update_page';

        $page = $this->pages->updateContent(
            $page,
            $base['title'],
            $body,
            $meta,
            WikiAuthorType::Ai,
            $actor->id,
            $summary,
            $sourceRefs,
        );

        return $this->result($page) + $this->readback($page) + $this->redactionReport($this->callRedactions($base, null));
    }

    /**
     * Append mode: the stored body becomes the existing stored body followed by
     * body_md verbatim. Global pages only: update() refuses an append call that
     * carries a client_id before any page lookup, so a client page is never read or
     * written here (a client page is updated only in replace mode, with its client_id).
     * On a global page, the read, the join, the redaction, the size check and the
     * write all happen in one transaction with the page row locked, so two appends
     * cannot both read the same old body, and a refused or failed call writes nothing.
     *
     * The write is also a compare-and-swap: the UPDATE matches on the page id AND on
     * the exact body read under the lock (byte-exact, not updated_at, whose one-second
     * resolution lets two writes in the same second match). If no row matches, the
     * page changed after the read; the call refuses and the transaction rolls back.
     * So even if the row lock is not taken or not honoured, an append can be refused
     * but not lost to ANOTHER APPEND. That holds only between appends: other wiki
     * writers (wiki_add_fact and the fact composer, the web editor) read and write
     * without this lock or compare, and one of them can overwrite a committed append.
     *
     * The redactor runs on the JOINED body, never on the piece alone. A split made
     * before the first call stored any redaction mark ("pass" then "word is X": the
     * first piece alone holds nothing the redactor matches) is joined and caught,
     * provided the piece is joined at all: if the stored body is already in one of
     * the refused states below (for example a mark from an earlier call or the web
     * editor stands on its last line), the piece is refused instead. That pass runs over the whole joined body, so it can also change text stored
     * earlier (for example text saved through the web editor, which does not
     * redact); the response then says so (stored_text_redactions).
     *
     * A split made after the first call stored a mark is different: the mark has
     * already replaced the text the redactor would need to see that the next piece
     * continues a credential. That covers a split inside the value ("password is
     * Hunt" then "er2"), and also a split right after a mark that ate the start of
     * a phrase ("...are token i" stored as "[mark] i", then "s VALUE"; or "[mark]="
     * then "VALUE"). Append refuses, as read under the lock, in the two states
     * TAIL_REFUSED names: when a redaction mark stands anywhere on the stored body's
     * last line, whatever follows it on that line (see lastLineHoldsMark()), and
     * when the stored body ends in the redaction mark followed only by whitespace
     * and slashes, or by nothing (see endsInRedactedValue()). It refuses whatever
     * the piece is: nothing is written, no revision is added and the piece is not
     * echoed. The message says to use replace mode to send the whole body, so that
     * no mark stands on the last line and the body does not end in one followed
     * only by whitespace or slashes. No stored byte is moved and nothing is dropped
     * from a piece. Outside those states append joins the piece as sent, with one
     * more refusal: a pattern-engine error in the end-of-body check counts as the
     * end-of-body state, so the call refuses even when the only mark is on an
     * earlier line.
     *
     * Known limit: those two states do not cover every split made after a mark. A
     * mark on an EARLIER line is not refused. The redactor's patterns read across a
     * line break, so if that mark swallowed the start of a credential phrase and
     * the phrase goes on past a line break ("...are token is" and a line break,
     * stored as "[mark] is" and the break, then a piece that starts with the
     * value), the continuation in a later piece is stored as sent, where one call
     * would have redacted it. Advice to the caller, in the docs and the tool
     * description: never end a piece inside or right after a credential phrase;
     * send such a passage in one piece; when a call reports a redaction, read the
     * page back after the next piece.
     *
     * An earlier revision keeps what was stored at the time, and a split the
     * redactor does not catch stays in the revisions that hold it.
     *
     * The locked re-read uses the same active() scope as the first lookup, so a page
     * archived between that lookup and the lock is refused as not found.
     *
     * RedactedText::redact() returns the bare redaction mark for the WHOLE text when
     * a pattern hits a PCRE engine error. On the joined body that would replace the
     * whole page with one mark, so append refuses when the redacted result is the
     * bare mark and the joined input was not, before anything is written. A body in
     * which everything is hidden is refused the same way (fail closed): one
     * credential-shaped string, or a key with an instruction phrase or a wiki
     * marker as its value.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function append(WikiPage $page, array $base, string $unchanged): array
    {
        /** @var User $actor */
        $actor = $base['actor'];
        $changed = false;

        try {
            $outcome = DB::transaction(function () use ($page, $base, $actor, $unchanged, &$changed): array {
                $locked = WikiPage::query()->whereKey($page->id)->active()->lockForUpdate()->first();
                $refusal = $this->updateRefusal($locked, $base['slug']);
                if ($refusal !== null) {
                    return ['error' => $refusal.$unchanged];
                }

                $existing = (string) $locked->body_md;
                if ($this->endsInRedactedValue($existing) || $this->lastLineHoldsMark($existing)) {
                    return ['error' => self::TAIL_REFUSED];
                }
                $piece = $base['raw_body_md'];
                $joined = $existing.$piece;
                $redacted = RedactedText::redact($this->redactor, $joined);
                if ($redacted === self::REDACTION_MARK && $joined !== self::REDACTION_MARK) {
                    return ['error' => self::SCAN_WITHHELD];
                }
                $body = $this->withAiMarker($redacted, $actor);

                if (strlen($body) > self::MAX_BODY_LENGTH) {
                    return ['error' => 'The appended page body would be '.strlen($body).' bytes, over the '.self::MAX_BODY_LENGTH.'-byte limit (measured after redaction and the AI-draft marker). Nothing was written; the page was not changed.'];
                }

                // Compare-and-swap. When the new body is byte-identical to the stored
                // one there is nothing to swap: MySQL/MariaDB report 0 changed rows for
                // such an UPDATE, which would read as a false refusal, and the save
                // below does not write an unchanged body_md at all.
                if ($body !== $existing) {
                    if ($this->swapBody($locked, $existing, $body) !== 1) {
                        $changed = true;

                        throw new \RuntimeException('wiki append compare-and-swap matched no row');
                    }
                    // The body is now written; mark it clean so the save below writes
                    // title, meta and the revision without writing body_md again.
                    $locked->setAttribute('body_md', $body);
                    $locked->syncOriginalAttribute('body_md');
                }

                $saved = $this->pages->updateContent(
                    $locked,
                    $base['title'],
                    $body,
                    $this->aiMeta($locked, $actor, 'wiki_update_page'),
                    WikiAuthorType::Ai,
                    $actor->id,
                    $base['change_summary'] ?: 'Appended by MCP wiki_update_page (append mode)',
                    $this->sourceRefs($actor, 'wiki_update_page', null),
                );

                return [
                    'page' => $saved,
                    // Read back while the row is still locked, so the hash is of this write.
                    'readback' => $this->readback($saved),
                    'body' => ['raw' => $joined, 'stored' => $redacted],
                    'stored_text' => $this->storedTextRedactions($existing, $piece, $joined, $redacted),
                ];
            });
        } catch (\Throwable $e) {
            if ($changed) {
                return ['error' => self::CHANGED_DURING_CALL];
            }
            report($e);

            return ['error' => self::APPEND_FAILED];
        }

        if (isset($outcome['error'])) {
            return ['error' => $outcome['error']];
        }

        return $this->result($outcome['page'])
            + ['mode' => self::MODE_APPEND]
            + $outcome['readback']
            + $this->redactionReport($this->callRedactions($base, $outcome['body']), $outcome['stored_text']);
    }

    /**
     * True when the stored body ends in the redaction mark followed only by
     * whitespace and slashes, or by nothing: text appended there could be read as
     * the rest of the redacted value, so append refuses (see append()). A regex
     * engine error also counts as true, so the call refuses rather than appends.
     */
    private function endsInRedactedValue(string $existing): bool
    {
        return preg_match('/'.preg_quote(self::REDACTION_MARK, '/').'[\s\/]*\z/', $existing) !== 0;
    }

    /**
     * True when the redaction mark stands anywhere after the last line break of
     * the stored body (\n and \r both count; with no line break the whole body is
     * the last line), whatever follows it on that line. The first call's mark may
     * have eaten text the redactor needs ("[mark] i" then "s VALUE"), so append
     * refuses (see append()). A mark on an earlier line is not seen here; see the
     * known limit in append(). Plain string search: no pattern engine, so no engine
     * error to fail open on.
     */
    private function lastLineHoldsMark(string $existing): bool
    {
        $start = 0;
        foreach (["\n", "\r"] as $break) {
            $at = strrpos($existing, $break);
            if ($at !== false && $at + 1 > $start) {
                $start = $at + 1;
            }
        }

        return strpos($existing, self::REDACTION_MARK, $start) !== false;
    }

    /**
     * UPDATE wiki_pages SET body_md = new WHERE id = ? AND body_md = <body read under
     * the lock>. Returns the affected row count. On MySQL/MariaDB the compare is
     * binary: the column's case-insensitive, PAD SPACE collation would otherwise
     * treat a body that changed only in letter case or trailing spaces as unchanged.
     */
    private function swapBody(WikiPage $page, string $expected, string $body): int
    {
        $query = WikiPage::query()->whereKey($page->id);
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereRaw('CAST(`body_md` AS BINARY) = CAST(? AS BINARY)', [$expected]);
        } else {
            $query->where('body_md', $expected);
        }

        return $query->update(['body_md' => $body]);
    }

    /** @return string|null  null when mode is invalid */
    private function mode(array $input): ?string
    {
        if (! array_key_exists('mode', $input)) {
            return self::MODE_REPLACE;
        }

        $mode = $input['mode'];

        return in_array($mode, [self::MODE_REPLACE, self::MODE_APPEND], true) ? $mode : null;
    }

    private function updateRefusal(?WikiPage $page, string $slug): ?string
    {
        if (! $page) {
            return "Global wiki page '{$slug}' not found.";
        }

        if ($page->client_id !== null || $page->scope !== WikiScope::Global) {
            return 'wiki_update_page can only update global SOP/runbook pages.';
        }

        if ($page->kind !== WikiPageKind::Runbook) {
            return 'wiki_update_page can only update runbook/SOP pages.';
        }

        return null;
    }

    /**
     * @return array{actor: User, slug: string, title: string, body_md: string, change_summary: string, raw_title: string, raw_body_md: string, raw_change_summary: string}|array{error: string}
     */
    private function prepare(array $input, ?int $clientId, ?int $userId, string $tool): array
    {
        if (! WikiConfig::isEnabled()) {
            return ['error' => 'The wiki is not enabled.'];
        }

        // Optional client scope: null keeps the global path. A supplied id must name
        // an existing (not deleted) client. Staff MCP tokens are not bound to a client
        // (docs/mcp-token-trust.md), so existence is the whole client check here.
        if ($clientId !== null && Client::find($clientId) === null) {
            return ['error' => "Client {$clientId} not found for {$tool}."];
        }

        $actor = $userId !== null ? User::find($userId) : null;
        if ($actor === null) {
            return ['error' => "AI actor user is required for {$tool}."];
        }

        $slug = trim((string) ($input['slug'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $body = (string) ($input['body_md'] ?? '');
        $summary = trim((string) ($input['change_summary'] ?? ''));

        $validationError = $this->validateInput($slug, $title, $body, $summary);
        if ($validationError !== null) {
            return ['error' => $validationError];
        }

        // Credential-shaped strings in runbook/SOP prose are scrubbed to
        // [REDACTED:credential] here (psa-tk87) — the secret value never reaches storage,
        // the surrounding prose is preserved. The injection/marker content-safety
        // hard-block that used to run before this point was REMOVED per psa-fctq (Charlie
        // full-off): it was false-positiving legit staff runbooks. Injection is still
        // covered downstream (wrap-as-data + the AI-context scan in ContextBuilder).
        return [
            'actor' => $actor,
            'slug' => $slug,
            'title' => RedactedText::redact($this->redactor, $title),
            'body_md' => RedactedText::redact($this->redactor, $body),
            'change_summary' => RedactedText::redact($this->redactor, $summary),
            'raw_title' => $title,
            'raw_body_md' => $body,
            'raw_change_summary' => $summary,
        ];
    }

    private function validateInput(string $slug, string $title, string $body, string $summary): ?string
    {
        if ($slug === '' || strlen($slug) > 255 || preg_match('/^[a-z0-9][a-z0-9\/-]*$/', $slug) !== 1) {
            return 'slug must be a lowercase wiki slug under runbooks/ or sops/.';
        }

        if (! preg_match('/^(?:runbooks|sops)\/[a-z0-9](?:[a-z0-9\/-]*[a-z0-9])?$/', $slug) || str_contains($slug, '//')) {
            return 'slug must start with runbooks/ or sops/ and include a page name.';
        }

        if ($title === '' || strlen($title) > 255) {
            return 'title is required and must be 255 characters or fewer.';
        }

        if (trim($body) === '' || strlen($body) > self::MAX_BODY_LENGTH) {
            return 'body_md is required and must be 200000 characters or fewer.';
        }

        if (strlen($summary) > 255) {
            return 'change_summary must be 255 characters or fewer.';
        }

        return null;
    }

    private function withAiMarker(string $body, User $actor): string
    {
        $body = preg_replace('/^\s*>\s*AI-authored draft by [^\r\n]+\.\s*(?:\r?\n){1,2}/', '', $body) ?? $body;

        return self::AI_MARKER_PREFIX.$this->actorName($actor).".\n\n".$body;
    }

    private function actorName(User $actor): string
    {
        $name = trim((string) $actor->name);
        $name = preg_replace('/[^A-Za-z0-9 ._-]+/', '', $name) ?? '';

        return $name !== '' ? $name : 'AI actor';
    }

    /** @return array<string, mixed> */
    private function aiMeta(?WikiPage $page, User $actor, string $tool): array
    {
        return [
            ...($page->meta ?? []),
            'ai_authored' => true,
            'ai_author_user_id' => $actor->id,
            'ai_author_name' => $this->actorName($actor),
            'ai_author_tool' => $tool,
            'ai_authored_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function sourceRefs(User $actor, string $tool, ?int $clientId): array
    {
        return [[
            'type' => 'mcp_staff',
            'tool' => $tool,
            'actor_user_id' => $actor->id,
            'scope' => ($clientId === null ? WikiScope::Global : WikiScope::Client)->value,
            'client_id' => $clientId,
            'submitted_at' => now()->toIso8601String(),
        ]];
    }

    /**
     * Readback of the stored body, read from the database after the write.
     *
     * @return array{body_sha256: string, body_bytes: int, readback_note: string}
     */
    private function readback(WikiPage $page): array
    {
        $stored = (string) WikiPage::query()->whereKey($page->id)->value('body_md');

        return [
            'body_sha256' => hash('sha256', $stored),
            'body_bytes' => strlen($stored),
            'readback_note' => self::READBACK_NOTE,
        ];
    }

    /**
     * New [REDACTED:credential] occurrences this call introduced across title, body
     * and change_summary. $body carries the raw and redacted JOINED body in append
     * mode; null means the body is this call's body_md alone.
     *
     * @param  array<string, mixed>  $base
     * @param  array{raw: string, stored: string}|null  $body
     */
    private function callRedactions(array $base, ?array $body): int
    {
        $body ??= ['raw' => $base['raw_body_md'], 'stored' => $base['body_md']];

        return $this->newMarks($base['raw_title'], $base['title'])
            + $this->newMarks($body['raw'], $body['stored'])
            + $this->newMarks($base['raw_change_summary'], $base['change_summary']);
    }

    private function newMarks(string $raw, string $redacted): int
    {
        return max(0, substr_count($redacted, self::REDACTION_MARK) - substr_count($raw, self::REDACTION_MARK));
    }

    /**
     * Count of this call's redactions that changed text already stored on the page
     * before the call (bar: an append must not change old text silently). The
     * redactor only replaces spans with the mark, so the redacted body is aligned
     * back onto the joined input; a new redaction whose span starts inside the old
     * body changed stored text. If the alignment cannot be made, every new
     * redaction is counted as touching stored text, which over-reports rather than
     * hides.
     */
    private function storedTextRedactions(string $existing, string $piece, string $joined, string $redacted): int
    {
        if (str_starts_with($redacted, $existing)) {
            return 0;
        }

        $spans = $this->redactedSpans($joined, $redacted);
        if ($spans === null) {
            return max(1, $this->newMarks($joined, $redacted));
        }

        $touched = 0;
        foreach ($spans as [$start, $end]) {
            if ($start < strlen($existing) && substr($joined, $start, $end - $start) !== self::REDACTION_MARK) {
                $touched++;
            }
        }

        return max(1, $touched);
    }

    /** @return array<int, array{0: int, 1: int}>|null  input spans replaced by each mark in $out */
    private function redactedSpans(string $in, string $out): ?array
    {
        $segments = explode(self::REDACTION_MARK, $out);
        $last = count($segments) - 1;
        if ($last === 0) {
            return [];
        }
        if (! str_starts_with($in, $segments[0]) || ! str_ends_with($in, $segments[$last])) {
            return null;
        }

        $tail = strlen($in) - strlen($segments[$last]);
        $cursor = strlen($segments[0]);
        $spans = [];
        for ($i = 1; $i < $last; $i++) {
            $at = $cursor + 1 <= $tail ? strpos($in, $segments[$i], $cursor + 1) : false;
            if ($at === false || $at + strlen($segments[$i]) > $tail) {
                return null;
            }
            $spans[] = [$cursor, $at];
            $cursor = $at + strlen($segments[$i]);
        }
        if ($cursor > $tail) {
            return null;
        }
        $spans[] = [$cursor, $tail];

        return $spans;
    }

    /** @return array<string, mixed> */
    private function redactionReport(int $count, int $storedText = 0): array
    {
        $report = [];

        if ($count > 0) {
            $report['redactions'] = $count;
            $report['warning'] = "Across title, body and change summary, the text this call stored has {$count} more [REDACTED:credential] mark(s) than the same text before redaction (in append mode, the joined body). That is a count of marks, not of credentials found: it is net of any marks already in the text that a new mark replaced, and one mark can also stand for a whole field the redactor could not scan. The redacted text is not returned.";
        }

        if ($storedText > 0) {
            $report['stored_text_redactions'] = $storedText;
            $report['stored_text_warning'] = "Up to {$storedText} redaction(s) in this call changed text that was already stored on the page before this call, for example a credential split across two appends, or text saved through the web editor, which does not redact. The redacted text is not returned.";
        }

        return $report;
    }

    /** @return array<string, mixed> */
    private function result(WikiPage $page): array
    {
        $revision = $page->revisions()->first();

        return [
            'page_id' => $page->id,
            'revision_id' => $revision?->id,
            'scope' => $page->scope->value,
            'client_id' => $page->client_id,
            'slug' => $page->slug,
            'title' => $page->title,
            'kind' => $page->kind->value,
            'ai_authored' => (bool) ($page->meta['ai_authored'] ?? false),
        ];
    }
}
