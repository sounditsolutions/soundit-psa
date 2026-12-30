<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** Fails only inside RedactedText::fold(), and only when the named method called that. */
function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    $trace = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3), 'function');
    if ($GLOBALS['faultCaller'] !== null && $trace[1] === 'fold' && ($trace[2] ?? null) === $GLOBALS['faultCaller']) {
        $GLOBALS['faults']++;

        return false;
    }

    return \preg_match_all($pattern, $subject, $matches, ...$args);
}

$rows = [];
foreach (['failsWithoutScriptRules' => 'client_secret is now: zq1 end', 'passesWhenFolded' => "pw\u{2060}:z"] as $caller => $text) {
    foreach ([null, $caller] as $fault) {
        $GLOBALS['faultCaller'] = $fault;
        $GLOBALS['faults'] = 0;
        $result = (new WikiRedactor)->failsWithoutScriptRules($text);
        $rows[$caller][] = ['fails' => $result, 'faults' => $GLOBALS['faults']];
    }
}
echo json_encode($rows, JSON_THROW_ON_ERROR);
