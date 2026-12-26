<?php

namespace Tests\Unit\Helpers;

use App\Helpers\HtmlSanitizer;
use App\Helpers\StaffPagePictures;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffPagePicturesTest extends TestCase
{
    private const OUTSIDE = 'https://pictures.example.com/logo.png';

    private const LINK = '<a href="https://pictures.example.com/logo.png" target="_blank" rel="noopener noreferrer">';

    protected function setUp(): void
    {
        parent::setUp();
        URL::useOrigin('https://psa.example.test');
        URL::forceScheme('https');
    }

    public static function keptAddresses(): array
    {
        return array_map(fn (string $address) => [$address], [
            'full' => 'https://psa.example.test/attachments/12/printer.png',
            'without host' => '/attachments/12/printer.png',
            'encoded space' => '/attachments/12/front%20desk.png',
            'encoded ampersand' => '/attachments/12/a%26b.png',
            'encoded letter' => '/attachments/12/caf%C3%A9.png',
            'two dots in the name' => '/attachments/12/a..b.png',
            'other signs' => '/attachments/12/a~b(1).png',
            'no extension' => '/attachments/12/3f2a-11',
        ]);
    }

    #[DataProvider('keptAddresses')]
    public function test_an_attachment_picture_is_unchanged(string $address): void
    {
        $html = '<p>A <img src="'.$address.'" alt="Printer" width="10" height="20" /> b</p>';

        $this->assertSame($html, StaffPagePictures::filter($html));
    }

    /** [address, the address of the link or null when there is none] */
    public static function refusedAddresses(): array
    {
        $own = 'https://psa.example.test';

        return [
            'outside https' => [self::OUTSIDE, self::OUTSIDE],
            'outside http' => ['http://pictures.example.com/a.png', 'http://pictures.example.com/a.png'],
            'outside without scheme' => ['//pictures.example.com/a.png', '//pictures.example.com/a.png'],
            'outside with query' => ['https://pictures.example.com/a?b=1&c=2', 'https://pictures.example.com/a?b=1&c=2'],
            'outside attachment path' => ['https://pictures.example.com/attachments/1/a.png', 'https://pictures.example.com/attachments/1/a.png'],
            'own host as the start of another' => ['https://psa.example.test.example.com/attachments/1/a.png', 'https://psa.example.test.example.com/attachments/1/a.png'],
            'own host as the end of another' => ['https://xpsa.example.test/attachments/1/a.png', 'https://xpsa.example.test/attachments/1/a.png'],
            'own host with another sign for a dot' => ['https://psaxexample.test/attachments/1/a.png', 'https://psaxexample.test/attachments/1/a.png'],
            'spaces around an outside address' => [' '.self::OUTSIDE.' ', self::OUTSIDE],
            'outside IPv4' => ['http://192.0.2.7/a.png', 'http://192.0.2.7/a.png'],

            'own page' => [$own.'/tickets/1', null],
            'own page without host' => ['/tickets/1', null],
            'own page, other scheme' => ['http://psa.example.test/tickets/1', null],
            'attachment, other scheme' => ['http://psa.example.test/attachments/1/a.png', null],
            'attachment, other port' => [$own.':8443/attachments/1/a.png', null],
            'attachment, usual port written out' => [$own.':443/attachments/1/a.png', null],
            'attachment, trailing dot in the host' => ['https://psa.example.test./attachments/1/a.png', null],
            'own page, trailing dot and port' => ['https://psa.example.test.:443/tickets/1', null],
            'attachment, host in upper case' => ['https://PSA.example.test/attachments/1/a.png', null],
            'own host without scheme' => ['//psa.example.test/attachments/1/a.png', null],
            'query' => ['/attachments/1/a.png?x=1', null],
            'empty query' => ['/attachments/1/a.png?', null],
            'fragment' => ['/attachments/1/a.png#x', null],
            'ampersand in the name' => ['/attachments/1/a.p&g', null],
            'encoded slash' => ['/attachments/1/a%2fb.png', null],
            'encoded slash, upper case' => ['/attachments/1/a%2Fb.png', null],
            'encoded backslash' => ['/attachments/1/a%5cb.png', null],
            'encoded backslash, upper case' => ['/attachments/1/a%5Cb.png', null],
            'encoded percent' => ['/attachments/1/a%252fb.png', null],
            'encoded control character' => ['/attachments/1/a%0ab.png', null],
            'encoded control character 10' => ['/attachments/1/a%10b.png', null],
            'encoded control character 1f' => ['/attachments/1/a%1Fb.png', null],
            'encoded DEL' => ['/attachments/1/a%7fb.png', null],
            'broken encoding' => ['/attachments/1/a%zz.png', null],
            'backslash' => ['/attachments/1/a\\b.png', null],
            'backslashes for slashes' => ['\\attachments\\1\\a.png', null],
            'tab inside' => ["/attachments/1/a\tb.png", null],
            'line feed at the end' => ["/attachments/1/a.png\n", null],
            'space before' => [' /attachments/1/a.png', null],
            'dot segment before' => ['/x/../attachments/1/a.png', null],
            'dot segment as the name' => ['/attachments/1/..', null],
            'one dot as the name' => ['/attachments/1/.', null],
            'encoded dot segment' => ['/attachments/1/%2e%2E', null],
            'half encoded dot segment' => ['/attachments/1/.%2e', null],
            'dot segment after' => ['/attachments/1/a.png/../../../tickets/1', null],
            'second part after the name' => ['/attachments/1/a.png/b', null],
            'slash after the name' => ['/attachments/1/a.png/', null],
            'no name' => ['/attachments/1/', null],
            'no number' => ['/attachments/a/a.png', null],
            'negative number' => ['/attachments/-1/a.png', null],
            'other digits' => ['/attachments/١/a.png', null],
            'raw letter outside ASCII' => ['/attachments/1/é.png', null],
            'other case' => ['/Attachments/1/a.png', null],
            'portal address' => ['/portal/attachments/1/a.png', null],
            'relative' => ['attachments/1/a.png', null],
            'double slash' => ['/attachments//1/a.png', null],
            'user name on the own host' => ['https://user@psa.example.test/attachments/1/a.png', null],
            'user name on an outside host' => ['https://user@pictures.example.com/a.png', null],
            'own host as the user name' => ['https://psa.example.test@pictures.example.com/a.png', null],
            'user name and password' => ['https://a:b@pictures.example.com/a.png', null],
            'backslash in an outside address' => ['https://pictures.example.com\\@psa.example.test/a.png', null],
            'backslashes before an outside host' => ['\\\\pictures.example.com/a.png', null],
            'one slash' => ['https:/pictures.example.com/a.png', null],
            'three slashes' => ['https:///pictures.example.com/a.png', null],
            'tab in the scheme' => ["ht\ttps://pictures.example.com/a.png", null],
            'line feed in an outside address' => ["https://pictures.example.com/a\nb.png", null],
            'port that is no number' => ['https://pictures.example.com:x/a.png', null],
            'encoded host' => ['https://%70sa.example.test/tickets/1', null],
            'host outside ASCII' => ['https://ｐsa.example.test/tickets/1', null],
            'number as host' => ['http://3221225991/a.png', null],
            'hexadecimal host' => ['http://0xc0000207/a.png', null],
            'short IPv4' => ['http://192.519/a.png', null],
            'IPv6' => ['http://[2001:db8::1]/a.png', null],
            'cid' => ['cid:logo@example', null],
            'data' => ['data:image/png;base64,AAAA', null],
            'javascript' => ['javascript:alert(1)', null],
            'ftp' => ['ftp://pictures.example.com/a.png', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_any_other_picture_becomes_text(string $address, ?string $link): void
    {
        $text = $link === null
            ? 'Logo &lt;1&gt;'
            : '<a href="'.e($link).'" target="_blank" rel="noopener noreferrer">Logo &lt;1&gt;</a>';

        $this->assertSame(
            '<p>A '.$text.' b</p>',
            StaffPagePictures::filter('<p>A <img src="'.e($address).'" alt="Logo &lt;1&gt;" /> b</p>'),
        );
    }

    public function test_an_install_below_a_folder(): void
    {
        URL::useOrigin('https://psa.example.test/desk');

        foreach (['https://psa.example.test/desk/attachments/1/a.png', '/desk/attachments/1/a.png'] as $address) {
            $this->assertSame('<img src="'.$address.'">', StaffPagePictures::filter('<img src="'.$address.'">'));
        }
        foreach (['https://psa.example.test/attachments/1/a.png', '/attachments/1/a.png', '/deskx/attachments/1/a.png'] as $address) {
            $this->assertSame('[picture]', StaffPagePictures::filter('<img src="'.$address.'">'));
        }
    }

    public function test_the_text_of_a_picture_without_alt_text(): void
    {
        foreach (['', ' alt=""', ' alt="  "', ' alt'] as $alt) {
            $this->assertSame(self::LINK.'[picture]</a>', StaffPagePictures::filter('<img src="'.self::OUTSIDE.'"'.$alt.'>'));
        }
        $this->assertSame('[picture]', StaffPagePictures::filter('<img>'));
        $this->assertSame(self::LINK.'0</a>', StaffPagePictures::filter('<img src="'.self::OUTSIDE.'" alt="0">'));
    }

    public function test_a_picture_inside_a_link_is_text_and_the_link_stays(): void
    {
        $this->assertSame(
            '<a href="https://example.com/">See <b>Logo</b></a> '.self::LINK.'Two</a>',
            StaffPagePictures::filter('<a href="https://example.com/">See <b><img src="'.self::OUTSIDE.'" alt="Logo"></b></a> <img src="'.self::OUTSIDE.'" alt="Two">'),
        );
        // The end tag of another element does not end the link.
        $this->assertSame(
            '<a href="https://example.com/">See <b>x</b> Logo</a>',
            StaffPagePictures::filter('<a href="https://example.com/">See <b>x</b> <img src="'.self::OUTSIDE.'" alt="Logo"></a>'),
        );
        $own = '<A HREF="https://example.com/"><img src="/attachments/1/a.png"></A>';
        $this->assertSame($own, StaffPagePictures::filter($own));
    }

    /** Ways to write a picture or another tag or attribute that loads something: [html, result] */
    public static function writtenForms(): array
    {
        $o = self::OUTSIDE;
        $logo = self::LINK.'Logo</a>';
        $none = self::LINK.'[picture]</a>';
        $own = '/attachments/1/a.png';

        return [
            'single quotes' => ["<img src='$o' alt='Logo'>", $logo],
            'no quotes' => ["<img src=$o alt=Logo>", $logo],
            'upper case' => ["<IMG SRC=\"$o\" ALT=\"Logo\">", $logo],
            'slash for a space' => ["<img/src=\"$o\"/alt=\"Logo\"/>", $logo],
            'no space between attributes' => ["<img src=\"$o\"alt=\"Logo\">", $logo],
            'line feeds' => ["<img\nsrc\n=\n\"$o\"\nalt=\"Logo\"\n>", $logo],
            'tab' => ["<img\tsrc=\"$o\"\talt=\"Logo\">", $logo],
            'form feed' => ["<img\fsrc=\"$o\"\falt=\"Logo\">", $logo],
            'carriage return' => ["<img\rsrc=\"$o\"\ralt=\"Logo\">", $logo],
            'entities' => ['<img src="&#104;ttps&colon;//pictures.example.com&sol;logo.png" alt="Logo">', $logo],
            'greater-than in alt' => ["<img alt=\"a > b\" src=\"$o\">", self::LINK.'a &gt; b</a>'],
            'first src counts' => ["<img src=\"$o\" src=\"$own\" alt=\"Logo\">", $logo],
            'quote in alt' => ["<img src=\"$o\" alt='\"&gt;&lt;img src=x&gt;'>", self::LINK.'&quot;&gt;&lt;img src=x&gt;</a>'],
            'old name image' => ["<image src=\"$o\" alt=\"Logo\">", $logo],
            'old name image, own address' => ["<image src=\"$own\" alt=\"Logo\">", 'Logo'],
            'input' => ["<input type=\"IMAGE\" src=\"$o\" alt=\"Logo\">", $logo],
            'input, own address' => ["<input type=image src=\"$own\" alt=\"Logo\">", 'Logo'],
            'input, type not decoded' => ["<input type=\"&#105mage\" src=\"$o\">", '<input type="&#105mage" >'],
            'video poster' => ["<video poster=\"$o\"></video>", $none],
            'video poster, own address' => ["<video poster=\"$own\"></video>", '[picture]'],
            'video and audio' => ["<video src=\"$o\">Film</video><audio src=\"$o\">Sound</audio>", 'FilmSound'],
            'srcset only' => ["<img srcset=\"$o 2x\" alt=\"Logo\">", 'Logo'],
            'srcset beside an own address' => ["<img src=\"$own\" srcset=\"$o 2x\" alt=\"Logo\">", "<img src=\"$own\"  alt=\"Logo\">"],
            'picture and source' => ["<picture><source srcset=\"$o\"><img src=\"$own\"></picture>", "<img src=\"$own\">"],
            'svg' => ["<svg><image href=\"$o\"/><text>T</text></svg>", '[picture]T'],
            'frames and objects' => ["<iframe src=\"$o\"></iframe><object data=\"$o\">x</object><embed src=\"$o\"><link rel=stylesheet href=\"$o\"><base href=\"$o\"><meta http-equiv=refresh content=\"0;url=$o\">", 'x'],
            'background attribute' => ["<table background=\"$o\"><tr><td BACKGROUND=$o>x</td></tr></table>", '<table ><tr><td >x</td></tr></table>'],
            'src on another tag' => ["<p src=\"$o\">x</p>", '<p >x</p>'],
            'other loading attributes' => ['<p srcdoc=x lowsrc=x dynsrc=x poster=x data=x xlink:href=x>x</p>', '<p      >x</p>'],
            'other loading styles' => ['<p style="a:src(x)">1</p><p style="a:image(x)">2</p><p style="a:cross-fade(x)">3</p>', '<p >1</p><p >2</p><p >3</p>'],
            'style url' => ["<div style=\"color:red;background:url($o)\">x</div>", '<div >x</div>'],
            'style url, upper case and entities' => ['<div style="background:URL&lpar;x)">x</div>', '<div >x</div>'],
            'style url, entity without end' => ['<div style="background:url&#40x)">x</div>', '<div >x</div>'],
            'style url, escaped' => ['<div style="background:u\\72l(x)">x</div>', '<div >x</div>'],
            'style image-set' => ["<div style='background:image-set(\"$o\" 1x)'>x</div>", '<div >x</div>'],
            'second style' => ['<div style="color:red" style="background:url(x)">x</div>', '<div style="color:red" >x</div>'],
            'equals sign before a name' => ['<p style src=x ="background:url(y)">x</p>', '<p style  >x</p>'],
            'style element' => ["<style>p{background:url($o)}</style><p>x</p>", '<p>x</p>'],
            'style element without end' => ['<p>x</p><style>p{background:url(x)}', '<p>x</p>'],
            'style element after a comment' => ['<p>w</p><!-- <b> --><style>p{}</style><p>x</p>', '<p>w</p><p>x</p>'],
            'script element' => ["<script>new Image().src='$o'</script >y", 'y'],
            'event attribute' => ["<p onclick=\"this.innerHTML='<img src=$o>'\">x</p>", '<p >x</p>'],
            'event attribute on a kept picture' => ["<img src=\"$own\" onerror=\"this.src='$o'\">", "<img src=\"$own\" >"],
            'second address on a kept picture' => ["<img src=\"$own\" AttributionSrc=\"$o\" alt=\"Logo\">", "<img src=\"$own\"  alt=\"Logo\">"],
            'second address on a link' => ["<a href=\"$o\" attributionsrc=\"$o\">x</a>", "<a href=\"$o\" >x</a>"],
            'page script attribute' => ['<p data-bs-toggle="tooltip" title="t">x</p>', '<p  title="t">x</p>'],
            'title and textarea' => ["<title><img src=\"$o\"></title><textarea><img src=\"$o\"></textarea>", $none.$none],
            'comment with a picture' => ["a<!-- <img src=\"$o\"> -->b", 'ab'],
            'short comment' => ["a<!--><img src=\"$o\">-->b", 'ab'],
            'conditional comment' => ["a<![if !vml]><img src=\"$o\"><![endif]>b", 'a'.$none.'b'],
            'tag joined after a tag that goes' => ["<<svg>img src=\"$o\">", "&lt;img src=\"$o\">"],
            'tag joined after a comment' => ["<<!-- > -->img src=\"$o\">", "&lt;img src=\"$o\">"],
            'tag without end' => ["a <img src=\"$o\"", 'a &lt;img src=&quot;'.$o.'&quot;'],
            'quote without end' => ["a <img src=\"$o>", 'a &lt;img src=&quot;'.$o.'&gt;'],
            'comment without end' => ["a <!-- <img src=$o>", "a &lt;!-- &lt;img src=$o&gt;"],
        ];
    }

    /** A browser reads the text of these elements in another way than this class does. */
    public function test_a_tag_that_changes_how_its_text_is_read_is_left_out(): void
    {
        foreach (['noscript', 'xmp', 'noembed', 'noframes', 'plaintext', 'template', 'math', 'svg', 'title', 'textarea', 'iframe'] as $tag) {
            $this->assertSame('<p title="t">x</p>', StaffPagePictures::filter("<$tag><p title=\"t\">x</p></$tag>"), $tag);
        }
    }

    #[DataProvider('writtenForms')]
    public function test_other_ways_to_load_a_picture(string $html, string $expected): void
    {
        $this->assertSame($expected, StaffPagePictures::filter($html));
    }

    public static function htmlWithoutPicture(): array
    {
        return array_map(fn (string $html) => [$html], [
            'empty' => '',
            'text' => "Grüße, 日本語 😀 & < 5 > 3 &amp; &nbsp;\u{a0}",
            'line breaks' => "<p>One<br />\nTwo<br>Three<BR/></p>\r\n",
            'table' => '<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>',
            'pre and code' => "<pre><code>  &lt;img src=\"x\"&gt;\n\n\tif (a &lt; b)</code></pre>",
            'style without address' => '<span style="color:#ff0000;background-color:#fff;">x</span>',
            'link' => '<a href="https://pictures.example.com/logo.png?a=1&amp;b=2">x</a>',
            'not closed' => '<div><p>x<ul><li>y</div>',
            'word processor tag' => '<o:p></o:p><p class=MsoNormal>x</p>',
            'comment' => '<!-- x --><p>y</p>',
            'broken UTF-8' => "<p>a\xff\xc3b</p>",
        ]);
    }

    #[DataProvider('htmlWithoutPicture')]
    public function test_html_without_a_picture_is_unchanged(string $html): void
    {
        $this->assertSame($html, StaffPagePictures::filter($html));
    }

    public function test_only_the_picture_changes_in_cleaned_html(): void
    {
        $html = (string) HtmlSanitizer::sanitize("<p>Grüße 😀<br>x</p><table><tr><td>1</td></tr></table><pre>  a\n\n b</pre><img src=\"".self::OUTSIDE.'" alt="Logo"><p>&lt;ende&gt;</p>');
        $picture = '<img src="'.self::OUTSIDE.'" alt="Logo" />';

        $this->assertStringContainsString($picture, $html);
        $this->assertSame(str_replace($picture, self::LINK.'Logo</a>', $html), StaffPagePictures::filter($html));
    }

    public function test_null_is_an_empty_text(): void
    {
        $this->assertSame('', StaffPagePictures::filter(null));
    }

    public function test_no_picture_survives_when_reading_fails(): void
    {
        $before = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');
        try {
            $result = StaffPagePictures::filter('<p>Text &amp; more, 1 < 2 & "3"</p><img src="'.self::OUTSIDE.'"><img src="/attachments/1/a.png">');
        } finally {
            ini_set('pcre.backtrack_limit', $before);
            ini_set('pcre.jit', $jit);
        }

        $this->assertSame('Text &amp; more, 1 &lt; 2 &amp; &quot;3&quot;', $result);
    }

    public function test_a_long_text_is_read(): void
    {
        $long = str_repeat('x', 2_000_000);

        $this->assertSame(
            "<p title=\"$long\">$long</p>".self::LINK.$long.'</a>',
            StaffPagePictures::filter("<p title=\"$long\">$long</p><img src=\"".self::OUTSIDE."\" alt=\"$long\">"),
        );
    }
}
