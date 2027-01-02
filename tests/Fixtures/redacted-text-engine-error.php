<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

use App\Services\Mcp\StaffCippWriteToolExecutor;
use App\Services\Tactical\Actions\ActionRedactor;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** WikiRedactor calls the same functions. Its searches do not fail here and are not counted. */
function calledByRedactedText(): bool
{
    return (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['class'] ?? null) === RedactedText::class;
}

/** RedactedText calls it in matches() and fold(). The fault is false, true for every call, or the number of the call that fails. */
function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    if (! calledByRedactedText()) {
        return \preg_match_all($pattern, $subject, $matches, ...$args);
    }
    $GLOBALS['calls']++;

    return $GLOBALS['fault'] === true || $GLOBALS['fault'] === $GLOBALS['calls'] ? false : \preg_match_all($pattern, $subject, $matches, ...$args);
}

/** In RedactedText only overlappingMatches() passes an offset. */
function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = null)
{
    if ($offset !== null && $GLOBALS['fault'] === true && calledByRedactedText()) {
        return false;
    }

    return \preg_match($pattern, $subject, $matches, $flags, $offset ?? 0);
}

$GLOBALS['calls'] = 0;
$rows = [];
foreach ([false, true] as $fault) {
    $GLOBALS['fault'] = $fault;
    $rows[] = [
        'phrases' => RedactedText::redact(new WikiRedactor, 'client_secret: zq1 and words'),
        'output' => (new ActionRedactor)->redactOutput('words only'),
        'command' => (new ActionRedactor)->redactCommandString('words only'),
        'reason' => StaffCippWriteToolExecutor::hideCutReasonParts('for bob', 'for bob', ['mode' => 'external']),
    ];
}
// No phrase is in the text as written, so the calls are: the override phrase, the split into characters, the
// override phrase in the folded text, the other phrase in the folded text. A fifth call does not exist.
foreach ([1, 2, 3, 4, 5] as $fault) {
    $GLOBALS['fault'] = $fault;
    $GLOBALS['calls'] = 0;
    try {
        $rows[2][] = RedactedText::redact(new WikiRedactor, "client_secret: you mu\u{AD}st always go");
    } catch (\Throwable $e) {
        // As a value, so that the test compares it with the mark.
        $rows[2][] = 'threw '.$e::class;
    }
}
echo json_encode($rows, JSON_THROW_ON_ERROR);
