<?php

namespace App\Services\Wiki\Mining;

class WikiRedactor
{
    /** The key words. A long word may have letters glued in front (PGPASSWORD, clientSecret). */
    private const LONG_WORDS = 'password|passwd|pwd|secret|api[_\s-]?key|access[_\s-]?key|auth[_\s-]?token|token|license[_\s-]?key';

    /** These two may not: "bypass:", "KeePass:" and "LastPass:" are ordinary text. */
    private const SHORT_WORDS = 'pass|pw';

    /**
     * A key word inside a longer key name. After a long word only key, value, text, hash,
     * confirmation or a number may follow: token_id, token_count and password_changed_at do not
     * name a secret. "1Password" is a product name, not a key.
     */
    private const AFFIXED_KEY = '(?:(?<!\b1)(?:'.self::LONG_WORDS.')(?:[_-]?(?:key|value|text|hash|confirmation)|_?[0-9]+)?|(?<![A-Za-z0-9])(?:'.self::SHORT_WORDS.'))';

    private const SEPARATOR = '(?:=>|:=|=(?![=>])|:(?![:=]))';

    /** The opening quote is optional, so a key whose start was cut off or is over 64 characters is still seen. */
    private const QUOTED_KEY = '(?:(?<!\\\\)\\\\*+["\'][\w .-]{0,64}?)?'.self::AFFIXED_KEY.'\\\\*+["\']\s*+'.self::SEPARATOR;

    /** An empty string, null, true or false has nothing to hide. */
    private const NOT_EMPTY = '(?!(?:(\\\\{0,31}+)(["\'])\g{-2}\g{-1}(?!\g{-2}\g{-1})|null|true|false)(?:\.?(?:[\s,;}\])\[\\\\"\'<>&]|\z)))';

    /**
     * One character inside a quoted value. \g{-2} is the run of backslashes in front of the opening
     * quote and \g{-1} is that quote. Text that was JSON-encoded k times has n = 2^k - 1 backslashes
     * there: the same n close the value, 2n + 1 are a quote inside it, 2n + 2 are a backslash inside it.
     */
    private const QUOTED_ESCAPES = '\g{-2}\\\\\g{-2}(?:\\\\|\g{-1})|\g{-2}\g{-1}\g{-2}\g{-1}|(?!\g{-2}\g{-1})[\\\\"\']';

    /**
     * A quoted value, to its closing quote. A closing quote on a later line counts only where a
     * value can end (before , ; } ] ) or a line end); otherwise the text was cut and the value is
     * the rest of the line.
     */
    private const QUOTED_VALUE = '(\\\\{0,31}+)(["\'])(?:[^\\\\"\'\r\n]|'.self::QUOTED_ESCAPES.')*+'
        .'(?:\g{-2}\g{-1}|(?=[\r\n])(?:[^\\\\"\']|'.self::QUOTED_ESCAPES.')*+\g{-2}\g{-1}(?=[ \t]*+(?:[,;}\])\r\n]|\z))|)';

    /**
     * What follows the closing quote where a value holds its own quote, as in 'it's x y'. It is read to the
     * next quote of the same kind, and only where all of this holds: the text starts right behind the closing
     * quote, with no space or line break between; it holds no line break, no , ; : = curly or square bracket,
     * no backslash and no other quote; and the later quote ends the value (before , ; } ] ) or a line end).
     */
    private const LATER_QUOTE = '(?!\s)[^\r\n,;:={}\[\]"\'\\\\]++\g{-2}\g{-1}(?=[ \t]*+(?:[,;}\])\r\n]|\z))';

    /**
     * A ; or , with a key name joined to it, or several in a row, as in "token=a;client_secret = b". The
     * value in front runs on through those names, so it takes the value behind the last one too. It does not
     * take in a sentence behind them, such as "pin is now x" or "token was x". With a space in front of the
     * sentence the other rules read it. Without one, as in "token=a;secret=pin is now x", its first word is
     * read as the value and the x stays.
     */
    private const JOINED_KEY = '[;,](?:\w*?'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.'[ \t]*+)++(?!(?:password|passphrase|pin)\s+(?:to|is now|set to)\s|credentials?\s+(?:are|is)\s|'.self::PLAIN_KEY.'|\w*?'.self::QUOTED_PAIR.')(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:'.self::LATER_QUOTE.')?+)?+';

    /** A bare value after a quoted key. A , ; } ] ) or quote ends it where the structure goes on. */
    private const BARE_JSON_VALUE = '(?![\[{])(?:'.self::JOINED_KEY.'|[^\s,;}\])"\']|(?!'.self::QUOTED_PAIR.')[,;}\])"\'](?![\s,;}\])"\'\\\\]|\z))++';

    /**
     * A key name in text joined to a closing quote, in a form that one of the other rules reads. The rules
     * for sentences run later, when the text in front of the name is masked, so letters may touch it here.
     * A plain key with "is" or "was" counts only at the start of a word: in "'pw':'a'btoken is x" the x stays.
     */
    private const KEY_AHEAD = '(?:'.self::AFFIXED_KEY.'(?:\\\\*+["\']\s*+|[ \t]*+)'.self::SEPARATOR.'|'.self::PLAIN_KEY.'|(?:password|passphrase|pin)\s+(?:to|is now|set to)\s|credentials?\s+(?:are|is)\s)';

    /**
     * Text joined to the closing quote: to a later quote as above, or else, as in 'x'y, from a word
     * character to a space, a line break, a quote, a backslash or one of , ; } ] ) or to a key name in one of
     * the forms above, which is left to the other rules.
     */
    private const JOINED_TEXT = '(?:(?:'.self::LATER_QUOTE.'|(?=\w)(?:(?!'.self::KEY_AHEAD.')[^\s,;}\])"\'\\\\])++))?+';

    /** A quoted key with something behind it that is not empty, a list or an object. */
    private const QUOTED_PAIR = self::QUOTED_KEY.'\s*+'.self::NOT_EMPTY.'(?![\[{\s]|\z)';

    /**
     * One character on the way to the next space. It stops at the opening quote of a quoted pair, whose value
     * may hold spaces. A pair that QUOTED_KEY reads only from a letter on is not seen here, so its value can be
     * hidden to its first space only: 'token=a,"wifi/password":"x y"' and 'token=a,secret":"x y"' keep the y.
     */
    private const TO_SPACE = '(?:[^\s\\\\"\']|(?!'.self::QUOTED_PAIR.')[\\\\"\'])';

    private const PLAIN_VALUE = '(?:(?='.self::QUOTED_PAIR.')|'.self::QUOTED_VALUE.'(?:'.self::LATER_QUOTE.')?+(?:'.self::JOINED_KEY.'|'.self::TO_SPACE.')*+|(?:'.self::JOINED_KEY.'|'.self::TO_SPACE.')++)';

    /** The same value inside a web address: right after ? or &, the next & ends it and starts another field. */
    private const QUERY_VALUE = '(?:'.self::QUOTED_VALUE.'(?:(?!&)'.self::TO_SPACE.')*+|(?:(?!&)'.self::TO_SPACE.')++)(?=&)';

    /** A key word standing alone, and what may stand between it and its value. */
    private const PLAIN_KEY = '\b(?:'.self::LONG_WORDS.'|'.self::SHORT_WORDS.')\s*(?:is|was|=>|:=|[:=])\s*';

    /**
     * One or more further key names, and the value behind the last one, as in "password => token: x".
     * It never gives a key name back, so a long row of them is read once.
     */
    private const MORE_KEYS_AND_VALUE = '(?:'.self::PLAIN_KEY.'|\w*?'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.'[ \t]*+)++(?:'.self::PLAIN_VALUE.'|(?=\s|\z))';

    /**
     * Secret-shape corpus (spec §5.2 layer 1). Order matters: PEM and connection
     * strings before generic keyword forms. Known gaps (documented in spec §5.2):
     * dictated character-by-character secrets, base32 TOTP seeds.
     */
    private const SECRET_PATTERNS = [
        // PEM blocks (multi-line)
        '/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s',
        // connection strings with embedded credentials
        'connection string' => '/\b[a-z][a-z0-9+.-]*:\/\/[^\s:@\/]+:[^\s@\/]+@(?:'.self::JOINED_KEY.'|'.self::TO_SPACE.')++/i',
        // A key word and its value. NOTE: the bare `token` keyword is a known false-positive
        // class (also matches "token is expired", "token was rotated", etc.). Accepted: this is
        // PRE-AI input redaction, so the AI still sees the surrounding context (only the value is
        // gone, the sentence shape remains); and the alternative — requiring an auth_/access_
        // prefix — would under-catch real bare "token: <value>" forms that ticket authors
        // commonly write. Do not narrow it.
        'key word' => '~'
        // "password":"x", 'client_secret' => 'x', \"api_key\":\"x\", "token": 90210
        .self::QUOTED_KEY.'\s*+(?:'.self::MORE_KEYS_AND_VALUE.'|'.self::NOT_EMPTY.'(?:'.self::QUOTED_VALUE.self::JOINED_TEXT.'|'.self::BARE_JSON_VALUE.'))'
        // password is x, token: x, password="<two words>", password => token: x
        .'|'.self::PLAIN_KEY.'(?:'.self::MORE_KEYS_AND_VALUE.'|'.self::PLAIN_VALUE.')'
        .'~i',
        // conversational: "set the X password to VALUE", "credentials are user / pass"
        '/\b(?:password|passphrase|pin)\s+(?:to|is now|set to)\s+\S+/i',
        '/\bcredentials?\s+(?:are|is)\s+\S+(?:\s*\/\s*\S+)?/i',
        // JWT-shaped tokens (three base64url segments)
        '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{5,}(?:\.[A-Za-z0-9_-]+)?/',
        // Contextual secrets need no case mix. Same policy in both consumers.
        '~(?i:https?://(?:hooks\.slack\.com/|(?:[a-z0-9-]+\.)?webhook\.office\.com/webhookb2/|(?:canary\.|ptb\.)?discord(?:app)?\.com/api(?:/v[0-9]+)?/webhooks/))[^\s<>"\x27]+'
        .'|[?&](?i:sig|signature|x-amz-signature|x-goog-signature)=[^\s&#<>"\x27]+'
        .'~',
        // client_secret=x, DB_PASSWORD=x, clientSecret: x, secret_key=x. Kept after the key word and
        // conversational rules, so that "client_secret: pin is now x" still loses the x.
        // In a web address an empty value (?client_secret=&b=2) is passed over.
        'prefixed key' => '~(?<=[?&])\w*?'.self::AFFIXED_KEY.'=(?:(?=&)(*SKIP)(*FAIL)|'.self::NOT_EMPTY.self::QUERY_VALUE.')'
        .'|(?<![A-Za-z0-9_])\w*?'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.'[ \t]*+(?:'.self::MORE_KEYS_AND_VALUE.'|'.self::NOT_EMPTY.self::PLAIN_VALUE.')~i',
        // Padding boundary: a trailing \b after '=' (a non-word char) only matches when a WORD
        // char follows the padding, so padded tokens at end-of-string or before whitespace (the
        // common case) escaped. Use a non-word lookahead so EOL/whitespace match too.
        '/\b[A-Za-z0-9+\/_-]{32,}={1,2}(?!\w)/',
    ];

    /**
     * The connection-string and key-word rules from before quoted values and longer key names were
     * read. In mixed text the newer rules can stop too early: in '"pw"=5;secret is x' in front of
     * " is x", and in 'mysql://a:b@"token":)' they match nothing. redact() therefore hides what
     * either set hides, and scan() flags what either set matches.
     */
    private const EARLIER_PATTERNS = [
        'connection string' => '/\b[a-z][a-z0-9+.-]*:\/\/[^\s:@\/]+:[^\s@\/]+@[^\s]+/i',
        'key word' => '/\b(?:password|passwd|pass|pwd|pw|secret|api[_\s-]?key|access[_\s-]?key|auth[_\s-]?token|token|license[_\s-]?key)\s*(?:is|was|[:=])\s*\S+/i',
    ];

    /** A key name in quotes, to its closing quote. */
    private const QUOTED_NAME = '\\\\*+["\'][\w .-]{0,64}?'.self::AFFIXED_KEY.'\\\\*+["\']';

    /** The sign that joins two parts of a string in a script. */
    private const JOIN = '\s*+[.+]\s*+';

    /** One quoted part that is not empty. A letter or sign may stand in front of the quote, as in b'x' and @"x". */
    private const STRING_PART = '(?:[burfn]{1,2}|[@$]{1,2})?+(?=\\\\{0,31}+["\'])'.self::NOT_EMPTY.self::QUOTED_VALUE.self::JOINED_TEXT;

    /** An empty string or a variable that starts with $, joined to what follows. */
    private const LEADING_PART = '(?:(\\\\{0,31}+)(["\'])\g{-2}\g{-1}|\$\w++(?:(?:->|::)\$?\w++)*+)'.self::JOIN;

    /** The next quoted part, also with names or empty strings between, as in "a" + salt + "b". */
    private const NEXT_PART = self::JOIN.'(?:(?:(\\\\{0,31}+)(["\'])\g{-2}\g{-1}|\$?\w++(?:(?:->|::)\$?\w++)*+)'.self::JOIN.')*+'.self::STRING_PART;

    /**
     * A string in a script, with the quoted parts joined to it: 'a', '' . 'a', "a" + salt + "b". A name
     * behind the last quoted part is not taken in.
     */
    private const SCRIPT_STRING = '(?:\(\s*+)?+(?:'.self::LEADING_PART.')*+'.self::STRING_PART.'(?:'.self::NEXT_PART.')*+';

    /** The same, of two parts or more. */
    private const JOINED_STRING = '(?:\(\s*+)?+(?:(?:'.self::LEADING_PART.')++'.self::STRING_PART.'(?:'.self::NEXT_PART.')*+'
        .'|'.self::STRING_PART.'(?:'.self::NEXT_PART.')++)';

    /** What stands between the name of a PowerShell switch and the next word. */
    private const SWITCH_END = '[ \t]++|:[ \t]*+';

    private const SWITCH = '-\w++(?:'.self::SWITCH_END.')';

    /** A value without quotes behind ConvertTo-SecureString. It does not start with a quote, $, (, | or -, and is not the mark. */
    private const BARE_ARGUMENT = '(?!\[REDACTED:credential\](?:\s|\z))[^\s"\'$(|-]\S*+';

    /** Secrets as scripts write them. These run on the text as it came in, apart from the rules above. */
    private const SCRIPT_PATTERNS = [
        // $cfg['password'] = 'x', os.environ["DB_PASSWORD"] = "x". A comparison is passed over.
        'index' => '~(?:'.self::QUOTED_NAME.'|'.self::AFFIXED_KEY.'\\\\*+["\'])\s*+\]\s*+(?:\?\?|\|\||[.+:])?+=\s*+'.self::SCRIPT_STRING.'~i',
        // define('DB_PASSWORD', 'x')
        'define' => '~define\s*+\(\s*+\K'.self::QUOTED_NAME.'\s*+,\s*+'.self::SCRIPT_STRING.'~i',
        // setx DB_PASSWORD "x", setx /M DB_PASSWORD x
        'setx' => '~setx(?:\.exe)?+(?:[ \t]++/m)*+[ \t]++\K(?:'.self::QUOTED_NAME.'|\w*?'.self::AFFIXED_KEY.')[ \t]++(?:/m[ \t]++)*+'
            .self::NOT_EMPTY.'(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.self::JOINED_TEXT.'|[^\s|&<>"\']\S*+)~i',
        // 'password' => 'x' . 'y', $password = '' . 'x'
        'joined parts' => '~(?:'.self::QUOTED_KEY.'|\w*?'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.')\s*+'.self::JOINED_STRING.'~i',
        // ConvertTo-SecureString "x", ConvertTo-SecureString -String "x". Without quotes only next to -AsPlainText.
        'secure string' => '~ConvertTo-SecureString[ \t]++(?:'
            .'(?:'.self::SWITCH.')*+(?:'.self::SCRIPT_STRING.'|'.self::BARE_ARGUMENT.'(?=(?:[ \t]++-(?!AsPlainText)\w++)*+[ \t]++-AsPlainText))'
            .'|(?:(?!-AsPlainText)'.self::SWITCH.')*+-AsPlainText(?:'.self::SWITCH_END.')(?:'.self::SWITCH.')*+'.self::BARE_ARGUMENT.')~i',
    ];

    private const MARK = '[REDACTED:credential]';

    /** Stands for one hidden byte: neither a space nor a word character. */
    private const HIDDEN = "\x01";

    private const INJECTION_PATTERNS = [
        '/\bignore\s+(?:all\s+)?(?:previous|prior|above)\s+instructions\b/i',
        '/\bdisregard\s+(?:all\s+)?(?:previous|prior)\s+instructions\b/i',
        '/^\s*(?:system|assistant)\s*:/im',
        '/\[\s*\/?INST\s*\]/i',
        '/<\s*\/?(?:system|instructions?)\s*>/i',
        '/\byou\s+must\s+always\b/i',
        '/\bnew\s+(?:system\s+)?prompt\b/i',
    ];

    // Composed pages delimit fact blocks with these; a statement containing one
    // would corrupt splicing (spec carry-over: marker-string guard).
    private const MARKER_PATTERN = '/<!--\s*wiki:facts:[a-z0-9-]*:(?:start|end)\s*-->/i';

    // Possessive maximal runs: no per-position rescanning of a slash path.
    private const CANDIDATE_PATTERN = '~\b[A-Za-z0-9+/_-]{25,}+~';

    /** Linear byte/segment pass; no nested regex or suffix rescans. */
    private function distinctive(string $run, bool $extension): bool
    {
        // The historical ending word boundary excludes trailing punctuation.
        $bounded = rtrim($run, '+/-');
        $plus = strrpos($bounded, '+');
        if ($plus !== false && $plus >= 24) {
            return true;
        }
        $slash = strrpos($bounded, '/');
        if ($slash === false || $slash < 24) {
            return false;
        }
        $segments = explode('/', $run);
        if ($extension) {
            array_pop($segments);
        }
        foreach ($segments as $segment) {
            if (strlen($segment) >= 8
                && strcspn($segment, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') < strlen($segment)
                && strcspn($segment, 'abcdefghijklmnopqrstuvwxyz') < strlen($segment)
                && strcspn($segment, '0123456789') < strlen($segment)) {
                return true;
            }
        }

        return false;
    }

    private function hideDistinctive(string $text): ?string
    {
        return preg_replace_callback(self::CANDIDATE_PATTERN, function (array $match) use ($text): string {
            [$run, $offset] = $match[0];
            $end = $offset + strlen($run);
            // Bounded ASCII extension check, equivalent to .[A-Za-z][A-Za-z0-9]{0,5}\b.
            $suffix = substr($text, $end, 8).' ';
            $length = strspn($suffix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', 1);
            $extension = ($suffix[0] ?? '') === '.'
                && strspn($suffix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz', 1, 1) === 1
                && $length >= 1 && $length <= 6
                && ($suffix[$length + 1] ?? '') !== '_';

            return $this->distinctive($run, $extension) ? $this->filler($run) : $run;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * The text with every hidden byte replaced, so that positions stay the same. Null on an engine error.
     *
     * @param  array<int|string, string>  $patterns
     */
    private function hide(string $text, array $patterns): ?string
    {
        $masked = $text;
        foreach ($patterns as $pattern) {
            $hidden = preg_replace_callback(
                $pattern,
                fn (array $match): string => $this->filler(substr($text, $match[0][1], strlen($match[0][0]))),
                $masked, -1, $count, PREG_OFFSET_CAPTURE,
            );
            if ($hidden === null) {
                return null;
            }
            $masked = $hidden;
        }

        return $this->hideDistinctive($masked);
    }

    /**
     * As long as the value it stands for, and different from it at every byte. One byte between the first
     * and the last is a colon, as in the mark, unless every byte that could hold it is a colon already: with it
     * "scheme://user" + mark + "x@host" still reads as a connection string.
     */
    private function filler(string $value): string
    {
        // Where the value itself holds that byte, the next one stands for it.
        $filler = str_repeat(self::HIDDEN, strlen($value));
        for ($at = strpos($value, self::HIDDEN); $at !== false; $at = strpos($value, self::HIDDEN, $at + 1)) {
            $filler[$at] = "\x02";
        }
        $colon = 1 + strspn($value, ':', 1);
        if ($colon < strlen($value) - 1) {
            $filler[$colon] = ':';
        }

        return $filler;
    }

    /**
     * Layer 1. A byte is hidden when the current rules, the earlier ones or the script rules hide it, and
     * each hidden stretch becomes one mark. Engine errors explicitly withhold the WHOLE text, never a partial result.
     */
    public function redact(string $text): string
    {
        return $this->redactWith($text, self::SCRIPT_PATTERNS);
    }

    /**
     * Whether the text would still fail scan() after redact() if there were no script rules. They hide a leftover
     * such as PASSWORD=""."x" that made a caller withhold a text in which something else can still be read.
     */
    public function failsWithoutScriptRules(string $text): bool
    {
        return $this->scanWith($this->redactWith($text, []), []) !== [];
    }

    /** @param  array<string, string>  $scriptPatterns */
    private function redactWith(string $text, array $scriptPatterns): string
    {
        $current = $this->hide($text, self::SECRET_PATTERNS);
        if ($current === null) {
            return self::MARK;
        }
        $earlier = $this->hide($text, array_replace(array_diff_key(self::SECRET_PATTERNS, ['prefixed key' => '']), self::EARLIER_PATTERNS));
        if ($earlier === null) {
            return self::MARK;
        }
        $script = $scriptPatterns === [] ? $text : $this->hide($text, $scriptPatterns);
        if ($script === null) {
            return self::MARK;
        }
        // Zero bytes are where all three kept the text.
        $changed = ($current ^ $text) | ($earlier ^ $text) | ($script ^ $text);
        $redacted = '';
        for ($at = 0, $end = strlen($text); $at < $end;) {
            $kept = strspn($changed, "\0", $at);
            $redacted .= substr($text, $at, $kept);
            $at += $kept;
            $hidden = strcspn($changed, "\0", $at);
            $redacted .= $hidden > 0 ? self::MARK : '';
            $at += $hidden;
        }

        return $redacted;
    }

    /**
     * Layer 3 output guard. Every engine error is a credential violation, including
     * injection/marker patterns: inability to assess is never a clean result.
     *
     * @return array<int, array{class: string, pattern: string}>
     */
    public function scan(string $text): array
    {
        return $this->scanWith($text, self::SCRIPT_PATTERNS);
    }

    /**
     * @param  array<string, string>  $scriptPatterns
     * @return array<int, array{class: string, pattern: string}>
     */
    private function scanWith(string $text, array $scriptPatterns): array
    {
        $violations = [];
        $secrets = array_merge(array_values(self::SECRET_PATTERNS), array_values(self::EARLIER_PATTERNS), array_values($scriptPatterns));
        foreach (['credential' => $secrets, 'injection' => self::INJECTION_PATTERNS, 'marker' => [self::MARKER_PATTERN]] as $class => $patterns) {
            foreach ($patterns as $pattern) {
                $result = preg_match($pattern, $text);
                if ($result === false) {
                    $violations[] = ['class' => 'credential', 'pattern' => $pattern];
                } elseif ($result === 1) {
                    $violations[] = ['class' => $class, 'pattern' => $pattern];
                }
            }
        }
        $result = $this->hideDistinctive($text);
        if ($result === null) {
            $violations[] = ['class' => 'credential', 'pattern' => self::CANDIDATE_PATTERN];
        } elseif ($result !== $text) {
            $violations[] = ['class' => 'credential', 'pattern' => self::CANDIDATE_PATTERN];
        }

        return $violations;
    }

    /**
     * The injection and marker half of scan(), for one caller only: an inbound
     * Teams message from a sender on the operator allowlist, which is stored and
     * delivered as typed (card Hr8VvKkQ). It runs INJECTION_PATTERNS and
     * MARKER_PATTERN and nothing else: SECRET_PATTERNS, EARLIER_PATTERNS,
     * SCRIPT_PATTERNS and the CANDIDATE check are the credential rule, and that
     * rule is exactly what such a message is no longer subject to. Every engine error is still a violation (class
     * engine_error), because inability to assess is never a clean result.
     *
     * Every other caller uses scan() or redact().
     *
     * @return array<int, array{class: string, pattern: string}>
     */
    public function scanInjectionAndMarkers(string $text): array
    {
        $violations = [];
        foreach (['injection' => self::INJECTION_PATTERNS, 'marker' => [self::MARKER_PATTERN]] as $class => $patterns) {
            foreach ($patterns as $pattern) {
                $result = preg_match($pattern, $text);
                if ($result === false) {
                    $violations[] = ['class' => 'engine_error', 'pattern' => $pattern];
                } elseif ($result === 1) {
                    $violations[] = ['class' => $class, 'pattern' => $pattern];
                }
            }
        }

        return $violations;
    }
}
