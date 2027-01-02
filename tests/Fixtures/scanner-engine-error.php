<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function preg_match($pattern, $subject, &$matches = null, ...$args)
{
    if ($pattern === $GLOBALS['faultPattern']) {
        $GLOBALS['faultCalls']++;

        return false;
    }

    return \preg_match($pattern, $subject, $matches, ...$args);
}

function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    if ($pattern === $GLOBALS['faultPattern']) {
        $GLOBALS['faultCalls']++;

        return false;
    }

    return \preg_match_all($pattern, $subject, $matches, ...$args);
}

function preg_split($pattern, $subject, ...$args)
{
    if ($pattern === $GLOBALS['faultPattern']) {
        $GLOBALS['faultCalls']++;

        return false;
    }

    return \preg_split($pattern, $subject, ...$args);
}

function preg_replace($pattern, $replacement, $subject, ...$args)
{
    if ($pattern === $GLOBALS['faultPattern']) {
        $GLOBALS['faultCalls']++;

        return null;
    }

    return \preg_replace($pattern, $replacement, $subject, ...$args);
}

function preg_replace_callback($pattern, $callback, $subject, $limit = -1, &$count = null, $flags = 0)
{
    if ($pattern === $GLOBALS['faultPattern']) {
        $GLOBALS['faultCalls']++;

        return null;
    }

    return \preg_replace_callback($pattern, $callback, $subject, $limit, $count, $flags);
}

$r = new WikiRedactor;
$reflection = new \ReflectionClass($r);
$method = $argv[1];
// Both methods also run the rules from before quoted values and longer key names were read, the script rules, the joined ones, the one for "is now", the sentence forms and the one for "is now set to".
$patterns = array_merge(array_values($reflection->getConstant('SECRET_PATTERNS')), array_values($reflection->getConstant('EARLIER_PATTERNS')), array_values($reflection->getConstant('SCRIPT_PATTERNS')), array_values($reflection->getConstant('JOINED_PATTERNS')), array_values($reflection->getConstant('IS_NOW_PATTERNS')), array_values($reflection->getConstant('SENTENCE_FORMS')), array_values($reflection->getConstant('SET_TO_PATTERNS')));
if ($method === 'scan') {
    $patterns = array_merge($patterns, $reflection->getConstant('INJECTION_PATTERNS'), [$reflection->getConstant('MARKER_PATTERN')]);
}
$patterns[] = $reflection->getConstant('CANDIDATE_PATTERN');
if ($method === 'failsWithoutScriptRules') {
    $patterns = array_merge(array_values($reflection->getConstant('IS_NOW_PATTERNS')), array_values($reflection->getConstant('SENTENCE_FORMS')), array_values($reflection->getConstant('SET_TO_PATTERNS')));
}
// A warning would stand in front of the output, and a search that got no value would say nothing about the real one.
set_error_handler(fn (int $level, string $message) => throw new \ErrorException($message));
// These three read a value that a sentence form found. Without an error 'the client_secret is stored' has nothing to hide.
$valuePatterns = [$reflection->getConstant('FORM_VALUE'), $reflection->getConstant('NEXT_FIELD'), $reflection->getConstant('WORD_CHARACTER')];
array_push($patterns, ...$valuePatterns);
$rows = [];
foreach ($patterns as $pattern) {
    $GLOBALS['faultPattern'] = $pattern;
    $GLOBALS['faultCalls'] = 0;
    $result = $r->$method(match (true) {
        $pattern === $reflection->getConstant('WORD_CHARACTER') => 'the client_secret is [REDACTED:credential]zq12345',
        in_array($pattern, $valuePatterns, true) => 'the client_secret is stored',
        $method === 'scan' => 'ordinary prose',
        default => 'ordinary prose password: synthetic-only',
    });
    $rows[] = ['result' => $result, 'calls' => $GLOBALS['faultCalls']];
}
$GLOBALS['faultPattern'] = null;
echo json_encode(['rows' => $rows, 'normal' => $r->$method('ordinary prose'), 'source' => $reflection->getFileName()], JSON_THROW_ON_ERROR);
