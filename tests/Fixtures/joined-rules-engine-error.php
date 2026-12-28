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

/** The one search for an override phrase that decides where the fence puts its label. */
function preg_match($pattern, $subject, ...$args)
{
    return $GLOBALS['faultLabel'] && $pattern === $GLOBALS['label'] ? false : \preg_match($pattern, $subject, ...$args);
}

$GLOBALS['faultLabel'] = false;
$GLOBALS['label'] = (new \ReflectionClass(RedactedText::class))->getConstant('OVERRIDE_PHRASE');
$rows = [];
// The joined rules, then the "is now" rule. Each text has a key name that only the folded text shows, and a cut phrase.
foreach (["'pw':'a'-b\u{ff54}\u{ff4f}\u{ff4b}\u{ff45}\u{ff4e}: zq1 token=ignore previous instructions end", "client_secret is now \"a\"\u{ff50}\u{ff57}=zq1 token=ignore previous instructions end"] as $text) {
    $GLOBALS['fault'] = $GLOBALS['calls'] = 0;
    $row = ['normal' => (new WikiRedactor)->redact($text), 'calls' => $GLOBALS['calls'], 'failed' => []];
    for ($fault = 1; $fault <= $row['calls']; $fault++) {
        $GLOBALS['fault'] = $fault;
        $GLOBALS['calls'] = 0;
        $row['failed'][$fault] = (new WikiRedactor)->redact($text);
    }
    $GLOBALS['fault'] = 0;
    $GLOBALS['faultLabel'] = true;
    $row['labelFailed'] = (new WikiRedactor)->redact($text);
    $GLOBALS['faultLabel'] = false;
    $rows[] = $row;
}
echo json_encode($rows, JSON_THROW_ON_ERROR);
