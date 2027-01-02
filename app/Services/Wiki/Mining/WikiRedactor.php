<?php

namespace App\Services\Wiki\Mining;

class WikiRedactor
{
    /**
     * Without the joined rules, the "is now" rule, the sentence forms or the "is now set to" rule only inside this
     * class, to read a text as it was read before them. What came after a rule that is left out is left out too.
     */
    public function __construct(private readonly bool $readsJoined = true, private readonly bool $readsIsNow = true, private readonly bool $readsForms = true, private readonly bool $readsSetTo = true) {}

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
     * sentence the other rules read it. Without one, as in "token=a;secret=pin is now x", JOINED_PATTERNS does.
     */
    private const JOINED_KEY = '[;,](?:\w*?'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.'[ \t]*+)++(?!(?:password|passphrase|pin)\s+(?:to|is now|set to)\s|credentials?\s+(?:are|is)\s|'.self::PLAIN_KEY.'|\w*?'.self::QUOTED_PAIR.')(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:'.self::LATER_QUOTE.')?+)?+';

    /** A bare value after a quoted key. A , ; } ] ) or quote ends it where the structure goes on. */
    private const BARE_JSON_VALUE = '(?![\[{])(?:'.self::JOINED_KEY.'|[^\s,;}\])"\']|(?!'.self::QUOTED_PAIR.')[,;}\])"\'](?![\s,;}\])"\'\\\\]|\z))++';

    /**
     * A key name in text joined to a closing quote, in a form that one of the other rules reads. The rules
     * for sentences run later, when the text in front of the name is masked, so letters may touch it here.
     * A plain key with "is" or "was" counts only at the start of a word: "'pw':'a'btoken is x" is left to
     * JOINED_PATTERNS.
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
     * may hold spaces. A pair that QUOTED_KEY reads only from a letter on is not seen here, as in
     * 'token=a,"wifi/password":"x y"' and 'token=a,secret":"x y"'. JOINED_PATTERNS reads its value.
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

    /** Secrets as scripts write them. These run on the text as it came in, apart from the other rules. */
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

    /** The start of a sentence that tells one value: "pin is now ", "token was ". */
    private const SENTENCE_START = '(?:(?:password|passphrase|pin)\s++(?:to|is now|set to)|'.self::AFFIXED_KEY.'\s++(?:is now|is|was))\s++';

    /** A value to the next space or key name. In quotes it runs to the closing quote and on from there. */
    private const SENTENCE_WORD = '(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:(?!'.self::KEY_AHEAD.')\S)*+|(?:(?!'.self::KEY_AHEAD.')\S)++)';

    /** The same, but to a slash at most: "credentials are a / b" holds two values. */
    private const CREDENTIAL_WORD = '(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:(?!'.self::KEY_AHEAD.')[^\s\/])*+|(?:(?!'.self::KEY_AHEAD.')[^\s\/])++)';

    /** The whole sentence. */
    private const SENTENCE = '(?:credentials?\s++(?:are|is)\s++'.self::CREDENTIAL_WORD.'(?:\s*+\/\s*+'.self::CREDENTIAL_WORD.')?+(?:(?!'.self::KEY_AHEAD.')\S)*+|'.self::SENTENCE_START.self::SENTENCE_WORD.')';

    /** A quote that opens a string. In front of a space, a sign that ends a value or another quote it closes one. */
    private const OPENING_QUOTE = '(?=\\\\{0,31}+["\'](?![\s,;:}\])<>"\'\\\\]|\z))';

    /** A string joined with . + & ~ or ||, also with names between, as in "a" & salt & "b". */
    private const TAIL_STRING = '\s*+(?:[.+&\x7e]|\|\|)\s*+(?:\$?\w++(?:(?:->|::)\$?\w++)*+\s*+(?:[.+&\x7e]|\|\|)\s*+)*+(?:[burfn]{1,2}|[@$]{1,2})?+'.self::OPENING_QUOTE.self::QUOTED_VALUE;

    /** A string right behind a quote and a sign, as in 'a'-' b c'. It may start with a space. */
    private const TAIL_TOUCHING = '(?<=["\'])(?:[.+*\/%^\x7e&-]|\|\|)(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE;

    /** An apostrophe inside a string for a shell, as in 'it'\''s x', and the string behind it. */
    private const TAIL_APOSTROPHE = '\'?+(?:\\\\{1,31}+\'|"\'")(?=\')'.self::QUOTED_VALUE;

    /** Text in brackets on one line, with one more level of the same brackets inside. */
    private const TAIL_BRACKETS = '(?:\((?:[^()\r\n]++|\([^()\r\n]*+\))*+\)|\[(?:[^\[\]\r\n]++|\[[^\[\]\r\n]*+\])*+\]|\{(?:[^{}\r\n]++|\{[^{}\r\n]*+\})*+\})';

    /**
     * A backslash in front of a letter or sign, as in 'a'\zb. In front of a character
     * that JSON escapes with it (\n, \/, \u and so on) it is not taken. Other escapes are, such as \x41.
     */
    private const TAIL_BACKSLASH = '\\\\(?=[^\s"\'\\\\\/bfnrtu])';

    /**
     * One other character. It stops in front of a key name or a sentence in plain letters, so that a caller that
     * redacts twice still finds the key. An ASCII space, a sign that ends a value, an ASCII quote, & and the start
     * of an HTML tag are not taken. A space or a quote outside ASCII is. A backslash is taken only as TAIL_BACKSLASH
     * says, and a backtick only in front of a word.
     */
    private const TAIL_CHARACTER = '(?!'.self::SENTENCE_START.'|'.self::KEY_AHEAD.')(?:[^\s,;}\])"\'\\\\&<`]|<(?![\/!a-z])|`(?=\w)|'.self::TAIL_BACKSLASH.')';

    /**
     * What may stand right behind the closing quote for the text there to belong to the value. Signs count only
     * in front of a word, a string, a bracket or any character outside ASCII: the full stop in '"x". Next' is no
     * part of it. Right behind the closing quote the characters U+00A0 to U+00BF, U+2000 to U+203F and U+3000 to
     * U+303F do not count: the usual typographic quotes, dashes and spaces, and others there, such as the micro sign.
     * Every other character outside ASCII does, also a rarer space or dash such as U+205F or U+2212. Behind a sign
     * they all count: '"x"-' and a dash are both taken.
     */
    private const TAIL_START = '(?=\w|[(\[{]|(?:[.+*\/%^\x7e@#$!?:=`-]|\|\|)++(?:[\w(\[{"\'\x80-\xff]|\\\\{1,31}+["\'])|<(?!\s)|'.self::TAIL_BACKSLASH.'|(?!\xe2\x80|\xc2[\xa0-\xbf]|\xe3\x80)[\x80-\xff])';

    /**
     * Text joined to a closing quote. Joined strings, and brackets as TAIL_BRACKETS reads them, are taken with the
     * spaces and sentences in them. Other text is taken one TAIL_CHARACTER at a time.
     */
    private const TAIL = '(?:'.self::TAIL_STRING.'|'.self::TAIL_TOUCHING.'|'.self::TAIL_APOSTROPHE.'|'.self::OPENING_QUOTE.self::QUOTED_VALUE.'|'.self::TAIL_START.'(?:'
        .self::TAIL_BRACKETS.'|'.self::TAIL_CHARACTER.')++)++';

    /** What stands in front of a value in the script rules. */
    private const SCRIPT_KEY = '(?:'.self::AFFIXED_KEY.'\\\\*+["\']\s*+\]\s*+(?:\?\?|\|\||[.+:])?+=\s*+'
        .'|define\s*+\(\s*+\K'.self::QUOTED_NAME.'\s*+,\s*+'
        .'|setx(?:\.exe)?+(?:[ \t]++/m)*+[ \t]++\K(?:'.self::QUOTED_NAME.'|\w*?'.self::AFFIXED_KEY.')[ \t]++(?:/m[ \t]++)*+'
        .'|ConvertTo-SecureString[ \t]++(?:'.self::SWITCH.')*+)(?:\(\s*+)?+(?:'.self::LEADING_PART.')*+(?:[burfn]{1,2}|[@$]{1,2})?+';

    /**
     * Values joined to other text. The set runs on the text as it came in, so a key inside a stretch that the
     * other sets read as the value of an earlier key is still seen. Within the set the second rule reads what the
     * first one left: in "pw=password is 'a'(x y)" the first takes the key, and "y)" stays.
     *
     * Still missed, among others: text behind a closing quote that starts with a comma, a semicolon, a closing
     * bracket, a >, a typographic sign, an HTML tag or an escape such as \n; and text behind a space, a | or an &,
     * unless a joining sign and a string follow.
     */
    private const JOINED_PATTERNS = [
        // secret: pin is now x, token=a;client_secret=pin is now x
        'sentence behind a key' => '~'.self::AFFIXED_KEY.'(?:(?:\\\\*+["\']\s*+|[ \t]*+)'.self::SEPARATOR.'\s*+|\s++(?:is|was)\s++)\(?+(?:'.self::SENTENCE.'|\w*?'.self::AFFIXED_KEY.'\s++(?:is now|is|was)\s++'.self::SENTENCE_WORD.')~i',
        // 'password' => 'a'-b, 'pw':'a'btoken is x, token=a,"wifi/password":"x y"
        'text joined to a quoted value' => '~(?:(?:'.self::QUOTED_KEY.'\s*+|'.self::AFFIXED_KEY.'[ \t]*+'.self::SEPARATOR.'[ \t]*+|'.self::PLAIN_KEY.')(?:'.self::LEADING_PART.')*+|'.self::SCRIPT_KEY.')'
            .'(?:'.self::NOT_EMPTY.'(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:'.self::TAIL.')?+|(\\\\{0,31}+)(["\'])\g{-2}\g{-1}'.self::TAIL.')'
            .self::SENTENCE.'?+~i',
    ];

    /** "is now" or "is now set to", up to the value. A colon or an equals sign may stand before and behind these words. */
    private const IS_NOW = '(?:\s*+'.self::SEPARATOR.'\s*+|\s++)is\s++now(?:\s++set\s++to)?(?:\s*+'.self::SEPARATOR.'\s*+|\s++)(?=\S)';

    /** The value behind it. In quotes to the closing quote, with the text joined to it. Else to the next space or key name. */
    private const IS_NOW_VALUE = '\(?+(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:'.self::LATER_QUOTE.')?+(?:'.self::TAIL.')?+)?+(?:(?!'.self::KEY_AHEAD.')\S)*+';

    /**
     * A key word, "is now" and a value, as in "password is now x", "pin is now set to: x" and "secret: is now 'x y'".
     * These run on the text as it came in, apart from the joined rules, so that neither takes a key from the other.
     * The value can end in a key word of its own, as in "secret is now xpin is now: y", so "is now" may follow again.
     * Letters, digits, + / _ - and characters outside ASCII joined to the front of the key word go with it: a long
     * value there is known by its length, and a caller that redacts twice would no longer find it.
     *
     * The first word of an ordinary sentence goes too, as in "the password is now required". Still missed, among
     * others: the later words of a value that is not in plain quotes. SENTENCE_FORMS reads words between the key
     * word and "is now", and the verbs "has been changed to", "set to", "is", "was" and "to". SET_TO_PATTERNS reads the
     * later words behind "is now set to".
     */
    private const IS_NOW_PATTERNS = [
        'key is now' => '~(?:(?<![\w+/\x80-\xff-])[\w+/\x80-\xff-]*?|)(?:'.self::AFFIXED_KEY.'|passphrase|(?<![A-Za-z0-9])pin)(?:\\\\*+["\'])?+(?:'.self::IS_NOW.self::IS_NOW_VALUE.')++(?:'.self::SENTENCE.')?+~i',
    ];

    /** A key word and "is now set to", up to the value, read as the "is now" rule reads them. */
    private const SET_TO_START = '(?:(?<![\w+/\x80-\xff-])[\w+/\x80-\xff-]*?|)(?:'.self::AFFIXED_KEY.'|passphrase|(?<![A-Za-z0-9])pin)(?:\\\\*+["\'])?+'
        .'(?:\s*+'.self::SEPARATOR.'\s*+|\s++)is\s++now\s++set\s++to(?:\s*+'.self::SEPARATOR.'\s*+|\s++)(?=\S)';

    /** Between the name of a field and its value, both in quotes: from the closing quote of the name on. */
    private const FIELD_COLON = '["\'][ \t]*+(?::|=>)[ \t]*+';

    /**
     * What stands behind the quote that closes the value of a field, with no space in front of it: a comma, a
     * semicolon, a } or a ]. After any more } and ], and the closing quote of a text that holds all of this, either
     * the line ends, also behind one comma or semicolon, or a comma and the name of another field in quotes follow.
     */
    private const FIELD_END = '(?=[,;}\]])[}\] \t]*+(?:\\\\{0,31}+["\'][}\] \t]*+)?+(?:[,;]?+[ \t]*+(?:[\r\n]|\z)|,[{\[ \t]*+\\\\{0,31}+["\'][^"\'\\\\\r\n]{1,64}+\\\\{0,31}+'.self::FIELD_COLON.')';

    /**
     * A key word, "is now set to" and all that follows on the line, as in "password is now set to Winter 2026 blue".
     * These run as a set of their own, each on the text as it came in: inside IS_NOW_PATTERNS they would take key
     * names by which the older rules find a value.
     *
     * The first one stops before the end of the line only where the sentence stands in the value of a field, as in
     * {"note":"password is now set to a b","id":5} or 'note' => 'password is now set to a b', and only at a quote
     * that can close this value: the same sign as the one that opened it, with as many backslashes, and FIELD_END
     * behind it. No other quote stops it. The first word of the value is read as the "is now" rule reads it, so a
     * closing quote joined to that word is taken with it, and then the rest of the line goes too.
     *
     * The second one stops at every quote in front of , ; : } ] or ). It is there for a second such sentence on the
     * line, whose value can stand on the next line: the first one can run over its key word.
     *
     * An ordinary sentence goes too, and so does the next one on the line. What withAdded() leaves stays readable
     * here as well: a key name that only the folded text shows, with its value, and a stretch with the @ of an address.
     */
    private const SET_TO_PATTERNS = [
        'to the end of the line or field' => '~'.self::FIELD_COLON.'(?<quote>\\\\{0,31}+["\'])(?:(?!'.self::SET_TO_START.'|'.self::FIELD_COLON.'\\\\{0,31}+["\']|(?<!\\\\)\k<quote>)[^\r\n])*+\K'
            .self::SET_TO_START.self::IS_NOW_VALUE.'(?:(?!(?<!\\\\)\k<quote>'.self::FIELD_END.')[^\r\n])*+'
            .'|'.self::SET_TO_START.self::IS_NOW_VALUE.'[^\r\n]*+~i',
        'each sentence' => '~'.self::SET_TO_START.self::IS_NOW_VALUE.'(?:(?!(?<!\\\\)\\\\*+["\'][,;:}\])])[^\r\n])*+~i',
    ];

    /** A key word as the "is now" rule reads it, with the quote that may stand behind it. */
    private const FORM_KEY = '(?:'.self::AFFIXED_KEY.'|passphrase|(?<![A-Za-z0-9])pin)(?:\\\\*+["\'])?+';

    /** A word between the key word and "is now", to the next space. */
    private const FORM_WORD = '(?:\s++\S++)';

    /** The end of each sentence form: the place where the value starts. */
    private const VALUE_HERE = '(?<at>))~i';

    /**
     * The value as the "is now" rule reads it: a part in quotes, if there is one, and the rest to the next space or
     * key name. Then a sentence that is joined to it. Every part may be missing, so it matches where the search starts.
     */
    private const FORM_VALUE = '~(?<quoted>\(?+(?:(?=\\\\{0,31}+["\'])'.self::QUOTED_VALUE.'(?:'.self::LATER_QUOTE.')?+(?:'.self::TAIL.')?+)?+)'
        .'(?<rest>(?:(?!'.self::KEY_AHEAD.')\S)*+)(?<sentence>'.self::SENTENCE.')?+~i';

    /** Where the next field starts in the rest of a value, as in 'use the token to login","id":5'. */
    private const NEXT_FIELD = '~\\\\*+["\'][,;:}\])]~';

    /** Beside a mark, only a value with one of these holds something to hide. */
    private const WORD_CHARACTER = '/[\w\x80-\xff]/';

    /**
     * Other sentences that tell a value. Each pattern finds the place where a value starts, and its name says which
     * values are hidden there, see formValues(). The key word and the words behind it stay.
     *
     * Any value: "secret has been changed to x", "secret set to x", "passphrase is x", and one to five words as in
     * "password for the router is now x". With a digit: "pin is 4821". With a digit or of 16 characters or more:
     * "client_secret is x" and "secret to x". A key word alone in front of "is" or "was", and password, passphrase
     * and pin in front of "to", are read by SECRET_PATTERNS, which hide any value.
     *
     * An ordinary word goes too, as in "the password for the portal is now required". Still missed, by decision: a
     * pin without a digit behind "is" or "was", and a short value without a digit in the last two forms. Missed too are
     * other verbs, as in "client_secret was changed to x" and "client_secret was reset to x", and words in front of
     * "is" or "was" alone, as in "password for the router was x1".
     */
    private const SENTENCE_FORMS = [
        'any' => '~'.self::FORM_KEY.'(?=\s++(?:has\s++been\s++changed|set)\s++to\s++'.self::VALUE_HERE,
        'any, passphrase' => '~passphrase(?:\\\\*+["\'])?+(?=\s++(?:is|was)\s++'.self::VALUE_HERE,
        // One pattern for each number of words, so that each "is now" in reach is found.
        'any, 1 word' => '~'.self::FORM_KEY.'(?='.self::FORM_WORD.'{1}'.self::IS_NOW.self::VALUE_HERE,
        'any, 2 words' => '~'.self::FORM_KEY.'(?='.self::FORM_WORD.'{2}'.self::IS_NOW.self::VALUE_HERE,
        'any, 3 words' => '~'.self::FORM_KEY.'(?='.self::FORM_WORD.'{3}'.self::IS_NOW.self::VALUE_HERE,
        'any, 4 words' => '~'.self::FORM_KEY.'(?='.self::FORM_WORD.'{4}'.self::IS_NOW.self::VALUE_HERE,
        'any, 5 words' => '~'.self::FORM_KEY.'(?='.self::FORM_WORD.'{5}'.self::IS_NOW.self::VALUE_HERE,
        'digit' => '~(?<![A-Za-z0-9])pin(?:\\\\*+["\'])?+(?=\s++(?:is|was)\s++'.self::VALUE_HERE,
        'digit or long' => '~(?:'.self::AFFIXED_KEY.'(?:\\\\*+["\'])?+(?=\s++(?:is|was)\s)|'.self::FORM_KEY.'(?=\s++to\s))(?=\s++\w++\s++'.self::VALUE_HERE,
    ];

    /** From this many characters on, quotes and brackets counted, a value counts as long. */
    private const LONG_VALUE = 16;

    /**
     * A value that starts inside another one is read only in the last bytes of that one, for a key word there, as in
     * "secret to token to x1". In a long row of keys and quotes each value can run to the end of the text.
     */
    private const READ_AGAIN = 64;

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
     * Layer 1. A byte is hidden when the current, earlier, script, joined, "is now" or "is now set to" rules or the
     * sentence forms hide it, or when the second reading in withAdded() does; withAdded() also says what the last four of
     * these leave. Each hidden stretch becomes one mark. Engine errors explicitly withhold the WHOLE text, never a
     * partial result.
     *
     * The sentence forms and the "is now set to" rule can hide the word by which scan() flagged a value and leave the
     * value. A caller that scans a copy of the result would then store it. So the whole text is withheld where these
     * rules change the result and the result without them has a credential flag. Another flag in the new result does not
     * matter: the copy can be cut, or PromptFence can replace the flagged words. If the result without these rules has
     * only an instruction or marker flag, the text is withheld where the new result passes the scan. An engine error in
     * a scan made here withholds it too. A reader without the "is now set to" rule or an earlier one scans nothing here
     * and withholds only on an engine error while it looks for what to hide.
     */
    public function redact(string $text): string
    {
        $sets = $this->laterSets();
        $older = null;
        $changed = $this->hidden($text, $sets, $older);
        if ($changed === null) {
            return self::MARK;
        }
        $result = $this->withMarks($text, $changed);
        // Only for the reader with all rules: failsWithoutScriptRules() needs what the other ones leave.
        if ($older === null || ! in_array(self::SET_TO_PATTERNS, $sets, true)) {
            return $result;
        }
        $before = $this->withMarks($text, $older);
        if ($before === $result) {
            return $result;
        }
        $failed = false;
        $flags = array_column($this->scanWith($before, (new self(readsForms: false))->laterSets(), $failed), 'class');
        if ($failed || in_array('credential', $flags, true)) {
            return self::MARK;
        }
        $passes = $flags !== [] && $this->scanWith($result, $sets, $failed) === [];

        return $failed || $passes ? self::MARK : $result;
    }

    /**
     * Whether the text would still fail scan() after redact() without the script rules and all later ones, or
     * without the joined rules and what came after them. If the "is now" rule finds something in the text, also whether
     * it would without that rule and what came after it; if the sentence forms do, also without them and the "is now
     * set to" rule; if that rule does, also without it alone. All but the first are asked for redact() and for
     * RedactedText::redact(). They are also asked for both results as PromptFence folds them, and there it counts only
     * if the folded result of all rules passes, or that without the sentence forms and the "is now set to" rule, or
     * that without this rule alone.
     * These rules hide a leftover such as PASSWORD=""."x" that made a caller withhold a text in which something else
     * can still be read. True on an engine error in the first search with the "is now" rule, the sentence forms or the
     * "is now set to" rule, and where a result cannot be folded here. An engine error in another search does not always
     * make this true.
     */
    public function failsWithoutScriptRules(string $text): bool
    {
        if ($this->scanWith($this->redactWith($text, []), []) !== []) {
            return true;
        }
        $readers = [new self(readsJoined: false)];
        // Where the "is now" rule finds nothing in the text, redact() gives the same without it.
        foreach (self::IS_NOW_PATTERNS as $pattern) {
            $found = preg_match($pattern, $text);
            if ($found === false) {
                return true;
            }
            if ($found === 1) {
                $readers[] = new self(readsIsNow: false);
            }
        }
        // The same for the sentence forms.
        $values = $this->allFormValues($text);
        if ($values === null) {
            return true;
        }
        if ($values !== []) {
            $readers[] = new self(readsForms: false);
        }
        // And for the "is now set to" rule.
        foreach (self::SET_TO_PATTERNS as $pattern) {
            $found = preg_match($pattern, $text);
            if ($found === false) {
                return true;
            }
            if ($found === 1) {
                $readers[] = new self(readsSetTo: false);
                break;
            }
        }
        // Whether the result of all rules, folded, passes the scan, or that without the sentence forms and what came after
        // them, or that without the "is now set to" rule: what only these flag there must not switch off the check that
        // was made before them.
        $passes = null;
        foreach ($readers as $before) {
            // Some callers hide the rest of a cut instruction phrase too. A scan of that also stands for a scan after one
            // more redact(): it finds nothing only where redact() changes nothing.
            $results = array_unique([$before->redact($text), RedactedText::redact($before, $text)]);
            foreach ($results as $result) {
                if ($before->scan($result) !== []) {
                    return true;
                }
            }
            foreach ($results as $result) {
                $folded = RedactedText::fold($result)[0] ?? null;
                if ($folded === null) {
                    return true;
                }
                if ($folded !== $result && $before->scan($folded) !== [] && ($passes ??= $this->passesWhenFolded($text) || (new self(readsForms: false))->passesWhenFolded($text) || (new self(readsSetTo: false))->passesWhenFolded($text))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether scan() finds nothing in the result of redact() or of RedactedText::redact() as PromptFence folds it.
     * True if a result cannot be folded. An engine error in scan() counts as something found.
     */
    private function passesWhenFolded(string $text): bool
    {
        foreach (array_unique([$this->redact($text), RedactedText::redact($this, $text)]) as $result) {
            $folded = RedactedText::fold($result)[0] ?? null;
            if ($folded === null || $this->scan($folded) === []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, string>> */
    private function laterSets(): array
    {
        return match (true) {
            ! $this->readsJoined => [self::SCRIPT_PATTERNS],
            ! $this->readsIsNow => [self::SCRIPT_PATTERNS, self::JOINED_PATTERNS],
            ! $this->readsForms => [self::SCRIPT_PATTERNS, self::JOINED_PATTERNS, self::IS_NOW_PATTERNS],
            ! $this->readsSetTo => [self::SCRIPT_PATTERNS, self::JOINED_PATTERNS, self::IS_NOW_PATTERNS, self::SENTENCE_FORMS],
            default => [self::SCRIPT_PATTERNS, self::JOINED_PATTERNS, self::IS_NOW_PATTERNS, self::SENTENCE_FORMS, self::SET_TO_PATTERNS],
        };
    }

    /** @param  list<array<string, string>>  $laterSets  each set is read on the text as it came in */
    private function redactWith(string $text, array $laterSets): string
    {
        $changed = $this->hidden($text, $laterSets);

        return $changed === null ? self::MARK : $this->withMarks($text, $changed);
    }

    /** The text with one mark in place of each hidden stretch. */
    private function withMarks(string $text, string $changed): string
    {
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
     * As long as the text, with a zero byte where all rules kept it. Null on an engine error.
     *
     * @param  list<array<string, string>>  $laterSets
     * @param  string|null  $beforeForms  set to the same without the sentence forms and what came after them, if they are read
     */
    private function hidden(string $text, array $laterSets, ?string &$beforeForms = null): ?string
    {
        $changed = $this->changed($text, [
            self::SECRET_PATTERNS,
            array_replace(array_diff_key(self::SECRET_PATTERNS, ['prefixed key' => '']), self::EARLIER_PATTERNS),
            ...array_filter($laterSets, fn (array $set): bool => $set === self::SCRIPT_PATTERNS),
        ]);
        if ($changed !== null && in_array(self::JOINED_PATTERNS, $laterSets, true)) {
            $changed = $this->withAdded($text, $changed, $this->changed($text, [self::JOINED_PATTERNS]), new self(readsJoined: false));
        }
        if ($changed !== null && in_array(self::IS_NOW_PATTERNS, $laterSets, true)) {
            $changed = $this->withAdded($text, $changed, $this->changed($text, [self::IS_NOW_PATTERNS]), new self(readsIsNow: false));
        }
        if ($changed !== null && in_array(self::SENTENCE_FORMS, $laterSets, true)) {
            $beforeForms = $changed;
            $changed = $this->withAdded($text, $changed, $this->changedByForms($text), new self(readsForms: false));
        }
        if ($changed !== null && in_array(self::SET_TO_PATTERNS, $laterSets, true)) {
            $changed = $this->withAdded($text, $changed, $this->changed($text, array_chunk(self::SET_TO_PATTERNS, 1)), new self(readsSetTo: false));
        }

        return $changed;
    }

    /**
     * As long as the text, with a zero byte where every set kept it. Null on an engine error.
     *
     * @param  list<array<string, string>>  $sets
     */
    private function changed(string $text, array $sets): ?string
    {
        $changed = str_repeat("\0", strlen($text));
        foreach ($sets as $patterns) {
            $hidden = $this->hide($text, $patterns);
            if ($hidden === null) {
                return null;
            }
            $changed |= $hidden ^ $text;
        }

        return $changed;
    }

    /**
     * Each stretch that one of the sentence forms hides, as [offset, length]. Null on an engine error.
     *
     * The digit and the length are looked for in the value alone, not in the next field behind it. A mark is no part
     * of the value: a text that was redacted must not fail the scan by it.
     *
     * @param  string  $name  the name of the pattern in SENTENCE_FORMS
     * @return list<array{int, int}>|null
     */
    private function formValues(string $name, string $text): ?array
    {
        if (preg_match_all(self::SENTENCE_FORMS[$name], $text, $places, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        $any = str_starts_with($name, 'any');
        $values = [];
        $from = 0;
        foreach ($places['at'] as [, $start]) {
            if ($start < $from) {
                continue;
            }
            if (preg_match(self::FORM_VALUE, $text, $match, 0, $start) !== 1) {
                return null;
            }
            $quoted = $match['quoted'];
            $rest = $match['rest'];
            $sentence = $match['sentence'] ?? '';
            $length = strlen($quoted.$rest);
            $from = $start + $length - self::READ_AGAIN;
            $value = $quoted.$rest;
            if (! $any) {
                $inQuotes = strpbrk($quoted, '"\'') !== false;
                $field = preg_split(self::NEXT_FIELD, $rest, 2);
                if ($field === false) {
                    return null;
                }
                $value = $quoted.($inQuotes && strspn($rest, ',;:}])') > 0 ? '' : $field[0]);
            }
            $left = str_replace(self::MARK, '', $value);
            if ($left === '' && ! ($any && $sentence !== '')) {
                continue;
            }
            if ($left !== $value) {
                $hasWord = preg_match(self::WORD_CHARACTER, $left);
                if ($hasWord === false) {
                    return null;
                }
                if ($hasWord === 0) {
                    continue;
                }
            }
            if ($any || strpbrk($left, '0123456789') !== false
                || ($name === 'digit or long' && mb_strlen($left, 'UTF-8') >= self::LONG_VALUE)) {
                $values[] = [$start, $length + strlen($sentence)];
            }
        }

        return $values;
    }

    /** @return list<array{int, int}>|null the same for all sentence forms */
    private function allFormValues(string $text): ?array
    {
        $values = [];
        foreach (array_keys(self::SENTENCE_FORMS) as $name) {
            $more = $this->formValues($name, $text);
            if ($more === null) {
                return null;
            }
            array_push($values, ...$more);
        }

        return $values;
    }

    /** As changed(), for the sentence forms. */
    private function changedByForms(string $text): ?string
    {
        $values = $this->allFormValues($text);
        if ($values === null) {
            return null;
        }
        sort($values);
        $changed = '';
        foreach ($values as [$start, $length]) {
            $changed = str_pad($changed, $start, "\0");
            $changed = str_pad($changed, $start + $length, "\xFF");
        }

        return str_pad($changed, strlen($text), "\0");
    }

    /**
     * Adds what one more set hides: the joined rules, the "is now" rule, the sentence forms or the "is now set to"
     * rule. The set can take a key name or an @ by which the rules before it find a value when a caller has them read
     * their own result. So where the set adds something, that second reading is made here, on the text as redact()
     * leaves it, as RedactedText leaves it, and as PromptFence leaves that, with its label in place of an override
     * phrase:
     * - what it finds is hidden at once;
     * - what it finds only after PromptFence has folded the text is left as the rules before the set leave it, key
     *   name and value. A caller that folds and redacts again hides it then, and one that folds and scans flags it.
     *   An instruction phrase or wiki marker that only the folded text shows is left in the same way.
     *   Where such a stretch overlaps one that is hidden at once, or the text joined to the @ of an address, it is
     *   hidden whole too: a rule for addresses can take the key name and leave the value.
     * Where the set would take an @ that can end the user part of an address, that whole stretch stays too: a caller
     * with rules of its own can hide the space in front of it, and only then do the rules before the set read an address.
     * What the set hides beside such a stretch can still change how the folded text reads. So the folded result is
     * read once more, and if a part of what was left is not found there, the set adds nothing to this text.
     * Null on an engine error, also one in RedactedText, and then the whole text is withheld.
     *
     * @param  string  $older  what the rules before the set hide
     * @param  string|null  $newer  what the set hides, null on an engine error
     * @param  self  $before  reads with the rules before the set
     */
    private function withAdded(string $text, string $older, ?string $newer, self $before): ?string
    {
        if ($newer === null) {
            return null;
        }
        $hidden = self::mask($older);
        if (self::mask($older | $newer) === $hidden) {
            return $older | $newer;
        }
        $masks = $before->masksCallersRead($text, $hidden);
        $signs = $this->addressSigns($text, $hidden);
        $taken = RedactedText::matches('/\xFF++/', self::mask($newer) & ~$hidden);
        if ($masks === null || $signs === null || $taken === null) {
            return null;
        }
        $withSign = array_filter($taken, fn (array $stretch): bool => strspn($signs, "\0", ...$stretch) < $stretch[1]);
        $newer &= ~self::mask(self::bytesAt($withSign, strlen($text)));
        $again = $folded = $phrases = str_repeat("\0", strlen($text));
        foreach ($masks as $mask) {
            $read = $this->withFillers($text, $mask);
            $found = $read === null ? null : $before->hidden($read, $before->laterSets());
            $foundFolded = $found === null ? null : $before->foundWhenFolded($read);
            if ($foundFolded === null) {
                return null;
            }
            $again |= $found;
            $folded |= $foundFolded[0];
            $phrases |= $foundFolded[1];
        }
        $stretches = RedactedText::matches('/[^\0]++/', $folded | $phrases);
        if ($stretches === null) {
            return null;
        }
        if ($stretches === []) {
            return $older | $again | $newer;
        }
        $taking = $again | $signs;
        $overlapping = array_filter($stretches, fn (array $stretch): bool => strspn($taking, "\0", ...$stretch) < $stretch[1]);
        $left = self::mask($folded | $phrases);
        $result = $older | $again | self::bytesAt($overlapping, strlen($text)) | ($newer & ~$left);
        $masks = $before->masksCallersRead($text, self::mask($result));
        if ($masks === null) {
            return null;
        }
        foreach ($masks as $mask) {
            $read = $this->withFillers($text, $mask);
            $found = $read === null ? null : $before->foundWhenFolded($read);
            if ($found === null) {
                return null;
            }
            if (trim($left & ~$mask & ~self::mask($found[0] | $found[1]), "\0") !== '') {
                return $older;
            }
        }

        return $result;
    }

    /**
     * What is hidden in the text when a caller reads it again: by redact(), by RedactedText::redact(), and by
     * PromptFence behind that, which puts a label in place of each override phrase. Each different one once, as long
     * as the text, 0xFF at a hidden byte and zero at a kept one. Null on an engine error.
     *
     * @return list<string>|null
     */
    private function masksCallersRead(string $text, string $mask): ?array
    {
        $hidden = RedactedText::hiddenBytes($this, $text, $this->withMarks($text, $mask), $mask);

        return $hidden === null ? null : array_values(array_unique([$mask, ...array_map(self::mask(...), $hidden)]));
    }

    /**
     * A one at each @ behind "://" with no other @ and no slash between, and at the text joined to it, up to the next
     * space; a zero at every other byte. Characters that PromptFence folds to these signs count as these signs. What is
     * hidden does not count as an @ or a slash. Null on an engine error.
     */
    private function addressSigns(string $text, string $mask): ?string
    {
        $read = $this->withFillers($text, $mask);
        $fold = $read === null ? null : RedactedText::fold($read);
        $signs = $fold === null ? null : RedactedText::matches('~://[^/@]*+\K@\S*+~', $fold[0]);
        if ($signs === null) {
            return null;
        }

        return self::bytesAt($fold[0] === $read ? $signs : RedactedText::unfold($signs, $fold[1]), strlen($text));
    }

    /**
     * What this reader hides in the text as PromptFence folds it, and the instruction phrases and wiki markers that
     * only the folded text shows, each at its place in the text itself: as long as the text, zero at the other bytes.
     * Null on an engine error.
     *
     * @return array{string, string}|null
     */
    private function foundWhenFolded(string $text): ?array
    {
        $none = str_repeat("\0", strlen($text));
        $fold = RedactedText::fold($text);
        if ($fold === null) {
            return null;
        }
        [$folded, $pieces] = $fold;
        if ($folded === $text) {
            return [$none, $none];
        }
        $hidden = $this->hidden($folded, $this->laterSets());
        $runs = $hidden === null ? null : RedactedText::matches('/[^\0]++/', $hidden);
        $phrases = RedactedText::phrases($this, $folded);
        if ($runs === null || $phrases === null) {
            return null;
        }
        $found = [];
        foreach ([$runs, $phrases] as $i => $matches) {
            $stretches = RedactedText::unfold($matches, $pieces);
            if ($i === 1) {
                $stretches = array_filter($stretches, fn (array $stretch, int $j): bool => substr($text, ...$stretch) !== substr($folded, ...$matches[$j]), ARRAY_FILTER_USE_BOTH);
            }
            $found[$i] = self::bytesAt($stretches, strlen($text));
        }

        return $found;
    }

    /**
     * A one at each byte of the stretches, and a zero at every other one.
     *
     * @param  array<int, array{int, int}>  $stretches  [offset, length], sorted by offset
     */
    private static function bytesAt(array $stretches, int $length): string
    {
        $bytes = '';
        foreach ($stretches as [$start, $size]) {
            // Added at the end only: str_pad() here would copy all of it for each stretch.
            $bytes .= str_repeat("\0", max(0, $start - strlen($bytes)));
            $bytes .= str_repeat("\1", max(0, $start + $size - strlen($bytes)));
        }

        return str_pad($bytes, $length, "\0");
    }

    /** 0xFF at each byte that is not zero. */
    private static function mask(string $bytes): string
    {
        static $everyByte = null;
        $everyByte ??= implode('', array_map(chr(...), range(1, 255)));

        return strtr($bytes, $everyByte, str_repeat("\xFF", 255));
    }

    /** The text with a filler in place of each hidden stretch, so that positions stay the same. Null on an engine error. */
    private function withFillers(string $text, string $mask): ?string
    {
        $fillers = preg_replace_callback('/\xFF++/', fn (array $match): string => $this->filler(substr($text, $match[0][1], strlen($match[0][0]))), $mask, -1, $count, PREG_OFFSET_CAPTURE);

        return $fillers === null ? null : $fillers | ($text & ~$mask);
    }

    /**
     * Layer 3 output guard. Every engine error is a credential violation, including
     * injection/marker patterns: inability to assess is never a clean result.
     *
     * One order of steps is not covered: a text that was redacted, then stored, then folded to plain letters
     * (PromptFence) and only then scanned. Such a text can pass here where it was flagged before the joined rules,
     * the "is now" rule, the sentence forms and the "is now set to" rule were added.
     *
     * @return array<int, array{class: string, pattern: string}>
     */
    public function scan(string $text): array
    {
        return $this->scanWith($text, $this->laterSets());
    }

    /**
     * @param  list<array<string, string>>  $laterSets
     * @param  bool  $failed  set to true on an engine error, which also counts as a violation
     * @return array<int, array{class: string, pattern: string}>
     */
    private function scanWith(string $text, array $laterSets, bool &$failed = false): array
    {
        $violations = [];
        $secrets = array_merge(array_values(self::SECRET_PATTERNS), array_values(self::EARLIER_PATTERNS), ...array_map(array_values(...), $laterSets));
        foreach (['credential' => $secrets, 'injection' => self::INJECTION_PATTERNS, 'marker' => [self::MARKER_PATTERN]] as $class => $patterns) {
            foreach ($patterns as $pattern) {
                $form = array_search($pattern, self::SENTENCE_FORMS, true);
                if ($form !== false) {
                    $values = $this->formValues($form, $text);
                    $result = $values === null ? false : (int) ($values !== []);
                } else {
                    $result = preg_match($pattern, $text);
                }
                if ($result === false) {
                    $failed = true;
                    $violations[] = ['class' => 'credential', 'pattern' => $pattern];
                } elseif ($result === 1) {
                    $violations[] = ['class' => $class, 'pattern' => $pattern];
                }
            }
        }
        $result = $this->hideDistinctive($text);
        if ($result === null) {
            $failed = true;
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
     * SCRIPT_PATTERNS, JOINED_PATTERNS, IS_NOW_PATTERNS, SENTENCE_FORMS, SET_TO_PATTERNS and the CANDIDATE check are the
     * credential rule, and that rule is exactly what such a message is no longer subject to. Every engine error is
     * still a violation (class engine_error), because inability to assess is never a clean result.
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
