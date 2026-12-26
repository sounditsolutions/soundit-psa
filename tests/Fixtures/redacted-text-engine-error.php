<?php

// Separate process: namespace shims never affect another test or production.

namespace App\Services\Wiki\Mining;

use App\Services\Mcp\StaffCippWriteToolExecutor;
use App\Services\Tactical\Actions\ActionRedactor;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** RedactedText::matches() is the only caller in this namespace. */
function preg_match_all($pattern, $subject, &$matches = null, ...$args)
{
    return $GLOBALS['fault'] ? false : \preg_match_all($pattern, $subject, $matches, ...$args);
}

/** Only RedactedText::overlappingMatches() passes an offset. */
function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = null)
{
    if ($offset !== null && $GLOBALS['fault']) {
        return false;
    }

    return \preg_match($pattern, $subject, $matches, $flags, $offset ?? 0);
}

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
echo json_encode($rows, JSON_THROW_ON_ERROR);
