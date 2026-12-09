<?php

// Separate process: namespace shims never affect another test or production.
// Card Hr8VvKkQ: every preg_match engine error inside
// WikiRedactor::scanInjectionAndMarkers() must be a violation, never clean.

namespace App\Services\Wiki\Mining;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$GLOBALS['faultPattern'] = null;
$GLOBALS['seen'] = [];

function preg_match($pattern, $subject, ...$args)
{
    $GLOBALS['seen'][] = $pattern;
    if ($pattern === $GLOBALS['faultPattern']) {
        return false;
    }

    return \preg_match($pattern, $subject, ...$args);
}

$r = new WikiRedactor;
$reflection = new \ReflectionClass($r);
$expected = array_merge($reflection->getConstant('INJECTION_PATTERNS'), [$reflection->getConstant('MARKER_PATTERN')]);

// Which patterns the variant runs on clean text, with no fault injected.
$normal = $r->scanInjectionAndMarkers('ordinary prose');
$ran = $GLOBALS['seen'];

$rows = [];
foreach ($expected as $pattern) {
    $GLOBALS['faultPattern'] = $pattern;
    $rows[] = $r->scanInjectionAndMarkers('ordinary prose');
}

echo json_encode([
    'normal' => $normal,
    'ran' => $ran,
    'expected' => $expected,
    'rows' => $rows,
    'source' => $reflection->getFileName(),
], JSON_THROW_ON_ERROR);
