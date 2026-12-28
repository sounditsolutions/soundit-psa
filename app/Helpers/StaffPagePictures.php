<?php

namespace App\Helpers;

/**
 * Prepares stored or rendered HTML for a page: a picture stays only when its address is an
 * attachment of this site.
 *
 * filter() is for staff pages: any other picture becomes its alt text, or "[picture]".
 * placeholder() decides whether that text gets a link. forPortal() is for the client's ticket page:
 * any other picture is taken out, and nothing stands in its place.
 *
 * Called in the views, where the text is printed. Stored texts and outgoing mail do not use it.
 *
 * The HTML is read tag by tag. Pictures are replaced as above, attributes that load something are
 * left out, and style and script elements go with their text. Any other tag that is not copied (see
 * TAGS) goes and its text stays. Some comments and all declarations are left out. A tag, comment or
 * declaration without an end is shown as text.
 */
class StaffPagePictures
{
    /** Tags that are copied, but an input whose type this class reads as image is a picture. A name with a colon or a hyphen is copied too. */
    private const TAGS = [
        'a', 'abbr', 'acronym', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote',
        'body', 'br', 'button', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del',
        'details', 'dfn', 'div', 'dl', 'dt', 'em', 'fieldset', 'figcaption', 'figure', 'font', 'footer',
        'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'header', 'hr', 'html', 'i', 'input', 'ins',
        'kbd', 'label', 'legend', 'li', 'main', 'mark', 'nav', 'ol', 'optgroup', 'option', 'p', 'pre',
        'q', 's', 'samp', 'section', 'select', 'small', 'span', 'strike', 'strong', 'sub', 'summary',
        'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr',
    ];

    /**
     * Attributes that are left out of every copied start tag. The src of a kept picture is the exception.
     * A name that starts with "=" goes too: it could become the value of the attribute before it.
     */
    private const LOADING_ATTRIBUTES = '/^(?:=.*|src|srcset|srcdoc|lowsrc|dynsrc|poster|background|data|data-bs-.*|xlink:href|attributionsrc|on.*)$/s';

    /** A style value with one of these is left out. "&#" can be a character reference that was not decoded. */
    private const LOADING_STYLE = '/\\\\|&#|(?:url|src|image|image-set|cross-fade)\s*\(/i';

    /** One file name in the signs listed here. A percent-encoded slash, backslash, percent or ASCII control character is refused. */
    private const FILE_NAME = '(?!(?:\.|%2e)+$)(?:[a-z0-9._\~!$()*+,;=:@-]|%(?!2f|5c|25|7f|[01])[0-9a-f]{2})++';

    private const SPACE = '\t\n\f\r ';

    private const SPACE_SIGNS = "\t\n\f\r ";

    public static function filter(?string $html): string
    {
        return self::prepare($html, false);
    }

    /**
     * The same rule for a page that a client reads, but nothing stands in the place of a picture that
     * does not stay. The tags of a link around it go too, unless the link also holds text (see
     * isBlank()), a kept picture or an input tag that is no picture (see pictureAddress()). They stay
     * when the link has no end tag, or when another link starts before its end tag.
     */
    public static function forPortal(?string $html): string
    {
        return self::prepare($html, true);
    }

    private static function prepare(?string $html, bool $takeOut): string
    {
        $html = (string) $html;

        try {
            return self::rewrite($html, $takeOut);
        } catch (\Throwable) {
            // For example a limit of the regex engine: the tags of the text are removed, and each line break gets a br tag.
            return nl2br(e(strip_tags($html), false));
        }
    }

    private static function rewrite(string $html, bool $takeOut): string
    {
        $out = '';
        $at = 0;
        $inLink = false;
        // The start tag of the open link in $out, as [position, length]; whether a picture was taken out of it, and whether it shows anything.
        $link = null;
        $lostPicture = $shows = false;

        while (($open = strpos($html, '<', $at)) !== false) {
            $text = substr($html, $at, $open - $at);
            $out .= $text;
            $shows = $shows || ! self::isBlank($text);

            if (self::match('~\G<(/?)([a-z][^'.self::SPACE.'/>]*)~i', $html, $open, $m)) {
                $name = strtolower($m[2]);
                [$attributes, $at] = self::attributes($html, $open + strlen($m[0]));
                if ($at === null) {
                    // The tag has no end: the rest is text.
                    return $out.e(substr($html, $open), false);
                }
                $copied = in_array($name, self::TAGS, true) || strpbrk($name, ':-') !== false;

                if ($m[1] === '/') {
                    if ($name === 'a' && $link !== null) {
                        [$from, $length] = $link;
                        $link = null;
                        if ($lostPicture && ! $shows) {
                            $out = substr_replace($out, '', $from, $length);

                            continue;
                        }
                    }
                    $out .= $copied ? substr($html, $open, $at - $open) : '';
                    $inLink = $inLink && $name !== 'a';

                    continue;
                }

                $address = self::pictureAddress($name, $attributes);
                $kept = $address !== null && $name === 'img' && self::isAttachment($address);
                if ($address !== null && ! $kept && $takeOut) {
                    $lostPicture = true;
                } elseif ($address !== null && ! $kept) {
                    $out .= self::placeholder($address, self::value($attributes, 'alt') ?? '', $inLink);
                } elseif ($kept || $copied) {
                    $tag = self::tag($html, $open, $at, $attributes, $kept);
                    if ($name === 'a') {
                        $link = [strlen($out), strlen($tag)];
                        $lostPicture = $shows = false;
                    }
                    $out .= $tag;
                    $shows = $shows || $kept || $name === 'input';
                    $inLink = $inLink || $name === 'a';
                } elseif ($name === 'style' || $name === 'script') {
                    $at = self::match('~</'.$name.'['.self::SPACE.'/>]~i', $html, $at, $m, $close) ? $close : strlen($html);
                }
            } elseif (self::match('~\G<!--[^<>]*-->~', $html, $open, $m)) {
                $out .= $m[0];
                $at = $open + strlen($m[0]);
            } elseif (self::match('~\G<(?:!--|[!?/])~', $html, $open, $m)) {
                // Any other comment, declaration or nameless end tag is left out, or shown as text when it has no end.
                $end = $m[0] === '<!--' ? '-->' : '>';
                $close = strpos($html, $end, $open + strlen($m[0]));
                if ($close === false) {
                    return $out.e(substr($html, $open), false);
                }
                $at = $close + strlen($end);
            } else {
                // Escaped before another "<", so that it cannot join the text after a tag that is left out.
                $at = $open + 1;
                $shows = true;
                $out .= ($html[$at] ?? '') === '<' ? '&lt;' : '<';
            }
        }

        return $out.substr($html, $at);
    }

    /**
     * Whether the text is empty or only spaces, tabs, line breaks, form feeds and no-break spaces, the
     * last written as the sign itself, &nbsp; or &#160;. Anything else counts as text, seen or not.
     */
    private static function isBlank(string $text): bool
    {
        return trim(strtr($text, ['&nbsp;' => '', '&#160;' => '', "\u{a0}" => '']), self::SPACE_SIGNS) === '';
    }

    /**
     * The attributes of the tag whose name ends at $at, as [name, value, start, end], and the
     * position after the tag; null as the position when the tag has no end.
     *
     * @return array{0: list<array{0: string, 1: string, 2: int, 3: int}>, 1: ?int}
     */
    private static function attributes(string $html, int $at): array
    {
        $s = self::SPACE;
        $attributes = [];

        while (true) {
            $start = $at;
            $at += strspn($html, "\t\n\f\r /", $at);
            if ($at >= strlen($html)) {
                return [$attributes, null];
            }
            if ($html[$at] === '>') {
                return [$attributes, $at + 1];
            }

            self::match("~\G(=?[^{$s}/>=]*+)(?:[{$s}]*+=[{$s}]*+(\"[^\"]*+\"?|'[^']*+'?|[^{$s}>]*+))?~", $html, $at, $m);
            $at += strlen($m[0]);
            $value = $m[2] ?? '';
            $quote = $value[0] ?? '';
            if ($quote === '"' || $quote === "'") {
                if (strlen($value) < 2 || ! str_ends_with($value, $quote)) {
                    return [$attributes, null];
                }
                $value = substr($value, 1, -1);
            }
            $attributes[] = [strtolower($m[1]), html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $start, $at];
        }
    }

    /** The address of the picture this tag shows, '' when it has none; null when the tag is no picture. */
    private static function pictureAddress(string $name, array $attributes): ?string
    {
        if ($name === 'video') {
            return self::value($attributes, 'poster');
        }

        $isPicture = $name === 'img' || $name === 'image'
            || ($name === 'input' && strtolower(self::value($attributes, 'type') ?? '') === 'image');

        return $isPicture ? self::value($attributes, 'src') ?? '' : null;
    }

    /** The first attribute of that name counts, as in a browser. */
    private static function value(array $attributes, string $name): ?string
    {
        foreach ($attributes as $attribute) {
            if ($attribute[0] === $name) {
                return $attribute[1];
            }
        }

        return null;
    }

    /** The tag as it stands, without the attributes that load something. */
    private static function tag(string $html, int $open, int $end, array $attributes, bool $keepSrc): string
    {
        $out = '';
        foreach ($attributes as [$name, $value, $from, $to]) {
            $loads = $name === 'style'
                ? self::match(self::LOADING_STYLE, $value)
                : self::match(self::LOADING_ATTRIBUTES, $name) && ! ($keepSrc && $name === 'src');
            if ($loads) {
                $out .= substr($html, $open, $from - $open).' ';
                $open = $to;
            }
        }

        return $out.substr($html, $open, $end - $open);
    }

    private static function isAttachment(string $address): bool
    {
        $base = rtrim(url('/'), '/');
        $path = rtrim((string) parse_url($base, PHP_URL_PATH), '/');

        return self::match(
            '~^(?:'.preg_quote($base, '~').'|'.preg_quote($path, '~').')/attachments/[0-9]+/(?i:'.self::FILE_NAME.')$~D',
            $address,
        );
    }

    private static function placeholder(string $address, string $alt, bool $inLink): string
    {
        $text = e(trim($alt) === '' ? '[picture]' : $alt);
        $address = trim($address, "\t\n\f\r ");

        return $inLink || ! self::isOutside($address)
            ? $text
            : '<a href="'.e($address).'" target="_blank" rel="noopener noreferrer">'.$text.'</a>';
    }

    /** Whether the address is http, https or //, on a readable host name that is not this site's. */
    private static function isOutside(string $address): bool
    {
        if (! self::match('~^(?:https?:)?//((?:[a-z0-9_-]+\.)*[a-z0-9_-]+)\.?(?::[0-9]{1,5})?(?:[/?#][^\x00-\x20\x7f\\\\]*)?$~iD', $address, 0, $m)) {
            return false;
        }

        $host = strtolower($m[1]);
        // A last part that is a number makes the whole host an IPv4 address: only the usual form is read.
        if (self::match('~(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$~D', $host) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return $host !== rtrim(strtolower((string) parse_url(url('/'), PHP_URL_HOST)), '.');
    }

    /** preg_match that throws when the search itself fails. */
    private static function match(string $pattern, string $text, int $from = 0, ?array &$m = null, ?int &$at = null): bool
    {
        $found = preg_match($pattern, $text, $hit, PREG_OFFSET_CAPTURE, $from);
        if ($found === false) {
            throw new \RuntimeException(preg_last_error_msg());
        }
        $m = array_column($hit, 0);
        $at = $hit[0][1] ?? null;

        return $found === 1;
    }
}
