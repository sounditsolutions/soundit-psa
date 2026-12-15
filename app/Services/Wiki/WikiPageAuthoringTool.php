<?php

namespace App\Services\Wiki;

use App\Enums\WikiAuthorType;
use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\User;
use App\Models\WikiPage;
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

    private const SCAN_WITHHELD = 'The append was refused: the credential redactor returned a single redaction mark in place of the whole joined body. It does that when it hits a pattern-engine error (the body was then not scanned), and also when the whole joined body is one credential-shaped string (the body was scanned). Either way, storing it would replace the whole page with one mark. Nothing was written; the page was not changed.';

    private const APPEND_FAILED = 'The append failed with an error. The page may or may not have changed: if the error came while the change was being committed, the write may have gone through. Read the page back before you retry, or the piece may be stored twice.';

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
        $sourceRefs = $this->sourceRefs($actor, 'wiki_create_page');
        $summary = $base['change_summary'] ?: 'Created by MCP wiki_create_page';

        try {
            $page = $this->pages->create([
                'scope' => WikiScope::Global,
                'client_id' => null,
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

        $page = WikiPage::active()
            ->globalScope()
            ->where('slug', $base['slug'])
            ->first();

        $refusal = $this->updateRefusal($page, $base['slug']);
        if ($refusal !== null) {
            return ['error' => $refusal.$unchanged];
        }

        if ($mode === self::MODE_APPEND) {
            return $this->append($page, $base, $unchanged);
        }

        /** @var User $actor */
        $actor = $base['actor'];
        $body = $this->withAiMarker($base['body_md'], $actor);
        $meta = $this->aiMeta($page, $actor, 'wiki_update_page');
        $sourceRefs = $this->sourceRefs($actor, 'wiki_update_page');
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
     * body_md verbatim. The read, the join, the redaction, the size check and the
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
     * The redactor runs on the JOINED body, never on the piece alone. That catches a
     * credential split across two calls in two ways:
     * - split inside the keyword or before the value starts ("pass" + "word is X"):
     *   the redactor matches once the pieces are joined;
     * - split inside the value ("password is Hunt" + "er2 ..."): the first call
     *   already stored the mark, and the redactor cannot see that the next piece
     *   continues it. So the start of the piece is dropped into that mark and
     *   counted as a redaction, on three arms (see foldTailAfterMark()):
     *   - stored body ends in the bare mark: the piece's leading slash part
     *     (whitespace, slash, whitespace, value) or else its leading
     *     non-whitespace run, plus one more optional slash part after it;
     *   - stored body ends in the mark and a slash (whitespace allowed round the
     *     slash): the piece's leading whitespace and the value;
     *   - stored body ends in the mark and whitespace: only a slash-led piece's
     *     slash part.
     *   The slash arms are the two halves of a "credentials are user / pass" value.
     *   Whitespace round a slash may span a line break. A piece of only whitespace
     *   and slashes is kept, so the next call meets the slash arm. This fails
     *   closed: a piece that merely starts right after a mark (no whitespace), or
     *   after or with such a slash, loses its first word, and with it any blank
     *   line or heading marker between that slash and that word. A piece starting
     *   with whitespace and no slash after a bare mark is kept, and so is a piece
     *   with no leading slash after the mark and whitespace. A "user/ pass" value
     *   is left in clear by the redactor even in one call; this rule does not
     *   change that.
     * An earlier revision keeps what was stored at the time: the revision written by
     * the first call holds what that call stored (for a value split, the mark), and a
     * split this rule and the redactor do not catch stays in the revisions that hold it.
     *
     * The locked re-read uses the same active() scope as the first lookup, so a page
     * archived between that lookup and the lock is refused as not found.
     *
     * WikiRedactor::redact() returns the bare redaction mark for the WHOLE text when
     * a pattern hits a PCRE engine error. On the joined body that would replace the
     * whole page with one mark, so append refuses when the redacted result is the
     * bare mark and the joined input was not, before anything is written. A body
     * that is nothing but one credential-shaped string would be refused the same way
     * (fail closed).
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
                [$piece, $tail] = $this->foldTailAfterMark($existing, $base['raw_body_md']);
                $joined = $existing.$piece;
                $redacted = $this->redactor->redact($joined);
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
                    $this->sourceRefs($actor, 'wiki_update_page'),
                );

                return [
                    'page' => $saved,
                    // Read back while the row is still locked, so the hash is of this write.
                    'readback' => $this->readback($saved),
                    'body' => ['raw' => $joined, 'stored' => $redacted],
                    'stored_text' => $this->storedTextRedactions($existing, $piece, $joined, $redacted),
                    'tail' => $tail,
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
            + $this->redactionReport($this->callRedactions($base, $outcome['body']), $outcome['stored_text'], $outcome['tail']);
    }

    /**
     * Rule for a value split across two appends (see append()). The start of the
     * piece is dropped (folded into the mark that already ends the body) in exactly
     * these cases. "Whitespace" is \s, so it includes line breaks: whitespace round a
     * slash may span a line break, and a blank line or heading marker there is
     * dropped with the value.
     * 1. the stored body ends in the bare redaction mark: the piece's leading
     *    slash part (optional whitespace, a slash, optional whitespace and the
     *    non-whitespace run after it) or, failing that, its leading non-whitespace
     *    run; then, after either, one more optional slash part ("ad" then
     *    "min / value" drops "min / value"). Earlier revisions' case 2, the slash
     *    part after a bare mark, is now this case's first alternative;
     * 3. the stored body ends in the mark, optional whitespace, a slash and optional
     *    whitespace ("admin /" then "value"): the piece's optional leading
     *    whitespace and the non-whitespace run after it;
     * 4. the stored body ends in the mark and whitespace ("admin " then
     *    "/ value"): only a piece that starts with a slash part, and only that
     *    slash part.
     * On cases 1 and 4 a piece made only of whitespace and slashes is kept as sent,
     * so that the next call meets case 3. These are the slash-joined shapes of the
     * redactor's "credentials are user / pass" pattern, whose "/ pass" half is
     * optional. Nothing else is folded: after the mark and whitespace, a piece with
     * no leading slash keeps its words, and so does a piece starting with whitespace
     * and no slash after a bare mark. Not closed here: the redactor itself leaves
     * "user/ pass" in clear even in one call. Returns the piece to join and 1 when a
     * case fired (counted as a redaction), else the piece unchanged and 0.
     *
     * @return array{0: string, 1: int}
     */
    private function foldTailAfterMark(string $existing, string $piece): array
    {
        $mark = preg_quote(self::REDACTION_MARK, '/');

        // Case 3: mark, optional whitespace, slash, optional whitespace.
        if (preg_match('/'.$mark.'\s*\/\s*\z/', $existing) === 1) {
            return preg_match('/^\s*\S+/', $piece, $run) === 1
                ? [substr($piece, strlen($run[0])), 1]
                : [$piece, 0];
        }

        $bare = str_ends_with($existing, self::REDACTION_MARK);
        if (! $bare && preg_match('/'.$mark.'\s+\z/', $existing) !== 1) {
            return [$piece, 0];
        }

        // A slash-only piece is kept, so the next call meets case 3.
        if (preg_match('/^[\s\/]*\z/', $piece) === 1) {
            return [$piece, 0];
        }

        // Case 1 (bare mark): the slash part is tried before the run, otherwise
        // "/ value" would lose only its slash. Case 4 (mark and whitespace): only a
        // slash-led piece.
        $pattern = $bare
            ? '/^(?:\s*\/\s*\S+|\S+)(?:\s*\/\s*\S+)?/'
            : '/^\s*\/\s*\S+/';
        if (preg_match($pattern, $piece, $run) === 1) {
            return [substr($piece, strlen($run[0])), 1];
        }

        return [$piece, 0];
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

        if ($clientId !== null) {
            return ['error' => 'client_id must be omitted for wiki page authoring writes.'];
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
            'title' => $this->redactor->redact($title),
            'body_md' => $this->redactor->redact($body),
            'change_summary' => $this->redactor->redact($summary),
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
    private function sourceRefs(User $actor, string $tool): array
    {
        return [[
            'type' => 'mcp_staff',
            'tool' => $tool,
            'actor_user_id' => $actor->id,
            'scope' => WikiScope::Global->value,
            'client_id' => null,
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
    private function redactionReport(int $count, int $storedText = 0, int $tail = 0): array
    {
        $report = [];

        if ($count + $tail > 0) {
            $sentences = [];
            if ($count > 0) {
                $sentences[] = "Across title, body and change summary, the text this call stored has {$count} more [REDACTED:credential] mark(s) than the same text before redaction (in append mode, the joined body). That is a count of marks, not of credentials found: it is net of any marks already in the text that a new mark replaced, and one mark can also stand for a whole field the redactor could not scan.";
            }
            if ($tail > 0) {
                $sentences[] = 'The stored body ended in a [REDACTED:credential] mark, so the start of body_md may be the rest of a redacted value. After the bare mark, that start is a leading slash and the text after it up to the next whitespace, or else the text up to the first whitespace, plus one more slash and the text after it if one follows; after the mark and a slash, any leading whitespace and the text up to the next whitespace; after the mark and whitespace, only a leading slash and the text after it up to the next whitespace. Whitespace round a slash may include line breaks. This call\'s body_md started that way: it was dropped into that mark, not stored, and is counted as 1 redaction.';
            }
            $sentences[] = 'The redacted text is not returned.';
            $report['redactions'] = $count + $tail;
            $report['warning'] = implode(' ', $sentences);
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
