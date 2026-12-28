<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** The fault is the number of the call that fails, counted over all four functions, or 0 for none. */
function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    // An instruction phrase that preg_match() could not look for is looked for once more here. In the same text the error comes back.
    return ++$GLOBALS['calls'] === $GLOBALS['fault'] || [$pattern, $subject] === $GLOBALS['broken'] ? false : \preg_match_all($pattern, $subject, $matches, ...$args);
}

function preg_replace_callback($pattern, $callback, $subject, $limit = -1, &$count = null, $flags = 0)
{
    return ++$GLOBALS['calls'] === $GLOBALS['fault'] ? null : \preg_replace_callback($pattern, $callback, $subject, $limit, $count, $flags);
}

function preg_match($pattern, $subject, &$matches = null, ...$args)
{
    if (++$GLOBALS['calls'] === $GLOBALS['fault']) {
        $GLOBALS['broken'] = [$pattern, $subject];

        return false;
    }

    return \preg_match($pattern, $subject, $matches, ...$args);
}

function preg_split($pattern, $subject, ...$args)
{
    return ++$GLOBALS['calls'] === $GLOBALS['fault'] ? false : \preg_split($pattern, $subject, ...$args);
}

// Only the "is now set to" rule finds something new in the later words. A key name that only the folded text shows, and a cut phrase.
$text = "secret is now set to x zq1 \u{ff50}\u{ff57}=zq2 token=ignore previous instructions\nend";
$GLOBALS['fault'] = $GLOBALS['calls'] = 0;
$GLOBALS['broken'] = null;
$row = ['normal' => (new WikiRedactor)->redact($text), 'calls' => $GLOBALS['calls'], 'failed' => []];
for ($fault = 1; $fault <= $row['calls']; $fault++) {
    $GLOBALS['fault'] = $fault;
    $GLOBALS['calls'] = 0;
    $GLOBALS['broken'] = null;
    $row['failed'][$fault] = (new WikiRedactor)->redact($text);
}
echo json_encode($row, JSON_THROW_ON_ERROR);
