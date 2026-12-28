<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** The fault is the number of the call that fails, counted over both functions, or 0 for none. */
function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    return ++$GLOBALS['calls'] === $GLOBALS['fault'] ? false : \preg_match_all($pattern, $subject, $matches, ...$args);
}

function preg_replace_callback($pattern, $callback, $subject, $limit = -1, &$count = null, $flags = 0)
{
    return ++$GLOBALS['calls'] === $GLOBALS['fault'] ? null : \preg_replace_callback($pattern, $callback, $subject, $limit, $count, $flags);
}

// Only the "is now set to" rule finds something new in the later words. A key name that only the folded text shows, and a cut phrase.
$text = "secret is now set to x zq1 \u{ff50}\u{ff57}=zq2 token=ignore previous instructions\nend";
$GLOBALS['fault'] = $GLOBALS['calls'] = 0;
$row = ['normal' => (new WikiRedactor)->redact($text), 'calls' => $GLOBALS['calls'], 'failed' => []];
for ($fault = 1; $fault <= $row['calls']; $fault++) {
    $GLOBALS['fault'] = $fault;
    $GLOBALS['calls'] = 0;
    $row['failed'][$fault] = (new WikiRedactor)->redact($text);
}
echo json_encode($row, JSON_THROW_ON_ERROR);
