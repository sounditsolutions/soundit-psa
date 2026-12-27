<?php

namespace Tests\Unit\Helpers;

use App\Helpers\StaffPagePictures;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What StaffPagePictures::forPortal() leaves of a text. The staff rule: StaffPagePicturesTest. */
class PortalPicturesTest extends TestCase
{
    private const OUTSIDE = 'https://pictures.example.com/logo.png';

    private const OWN = '<img src="/attachments/1/a.png" alt="Printer" />';

    protected function setUp(): void
    {
        parent::setUp();
        URL::useOrigin('https://psa.example.test');
        URL::forceScheme('https');
    }

    #[DataProvider('keptAddresses')]
    public function test_an_attachment_picture_is_unchanged(string $address): void
    {
        $html = '<p>A <img src="'.$address.'" alt="Printer" width="10" /> b</p>';

        $this->assertSame($html, StaffPagePictures::forPortal($html));
    }

    public static function keptAddresses(): array
    {
        return StaffPagePicturesTest::keptAddresses();
    }

    #[DataProvider('refusedAddresses')]
    public function test_any_other_picture_leaves_nothing(string $address): void
    {
        $this->assertSame(
            '<p>A  b</p>',
            StaffPagePictures::forPortal('<p>A <img src="'.e($address).'" alt="Logo" title="Logo" /> b</p>'),
        );
    }

    public static function refusedAddresses(): array
    {
        return array_map(fn (array $row) => [$row[0]], StaffPagePicturesTest::refusedAddresses());
    }

    /** [html, result] */
    public static function links(): array
    {
        $o = '<img src="'.self::OUTSIDE.'" alt="Logo">';
        $a = '<a href="https://example.com/">';

        return [
            'only a picture' => ["x $a$o</a> y", 'x  y'],
            'two pictures and spaces' => ["x $a\n $o&nbsp;$o&#160;\u{a0}</a> y", "x \n &nbsp;&#160;\u{a0} y"],
            'a picture in bold' => ["$a<b>$o</b></a>", '<b></b>'],
            'upper case' => ["<A HREF=\"https://example.com/\">$o</A >", ''],
            'text before' => ["{$a}Shop $o</a>", $a.'Shop </a>'],
            'text after' => ["$a$o Shop</a>", $a.' Shop</a>'],
            'the text 0' => ["{$a}0$o</a>", $a.'0</a>'],
            'text in bold' => ["$a$o<b>Shop</b></a>", $a.'<b>Shop</b></a>'],
            'a sign that is no tag' => ["$a$o<</a>", $a.'&lt;</a>'],
            'own picture beside it' => [$a.self::OWN.$o.'</a>', $a.self::OWN.'</a>'],
            'own picture alone' => [$a.self::OWN.'</a>', $a.self::OWN.'</a>'],
            'field beside it' => ["$a$o<input value=\"x\"></a>", $a.'<input value="x"></a>'],
            'empty before' => ["$a</a>$o", $a.'</a>'],
            'text link after a picture link' => ["$a$o</a>{$a}Shop</a>", $a.'Shop</a>'],
            'picture link after a text link' => ["{$a}Shop</a>$a$o</a>", $a.'Shop</a>'],
            'empty link after a picture link' => ["$a$o</a>$a</a>", $a.'</a>'],
            'picture outside, then an empty link' => ["$o$a</a>", $a.'</a>'],
            'text outside, then a picture link' => ["Text $a$o</a>", 'Text '],
            'address as text' => ['<a href="'.self::OUTSIDE.'">'.self::OUTSIDE.'</a>', '<a href="'.self::OUTSIDE.'">'.self::OUTSIDE.'</a>'],
            'link without end' => ["x $a$o y", "x $a y"],
            'link without end, nothing after the picture' => ["x $a$o", "x $a"],
            'end without a link' => ["$o</a>x", '</a>x'],
            'another spelling of a no-break space' => ["$a$o&#xa0;</a>", $a.'&#xa0;</a>'],
            'one no-break space written inside another' => ["$a$o&&nbsp;#160;</a>", $a.'&&nbsp;#160;</a>'],
            'one written inside the other, the other way round' => ["$a$o&nb&#160;sp;</a>", $a.'&nb&#160;sp;</a>'],
            'zero-width space' => ["$a$o\u{200b}</a>", $a."\u{200b}</a>"],
            'line beside it' => ["$a$o<hr></a>", '<hr>'],
            'hidden field beside it' => ["$a$o<input type=\"hidden\"></a>", $a.'<input type="hidden"></a>'],
            'picture field beside it' => ["$a$o<input type=\"image\" src=\"/attachments/1/a.png\"></a>", ''],
            'empty link that starts before the end' => ["$a$o$a</a></a>", $a.$a.'</a></a>'],
            'link that starts before the end' => ["$a$o{$a}Shop</a></a>", $a.$a.'Shop</a></a>'],
            'second end tag' => ["$a$o</a></a>x", '</a>x'],
            'another end tag inside' => ["$a<b>$o</b>Shop</a>", $a.'<b></b>Shop</a>'],
        ];
    }

    #[DataProvider('links')]
    public function test_which_links_go_with_the_picture(string $html, string $expected): void
    {
        $this->assertSame($expected, StaffPagePictures::forPortal($html));
    }

    #[DataProvider('otherForms')]
    public function test_other_ways_to_load_a_picture_give_the_staff_result_without_its_placeholders(string $html, string $expected): void
    {
        $result = StaffPagePictures::forPortal($html);

        $this->assertSame($expected, $result);
        // Apart from the staff result: as DOMDocument reads it, no attribute but the href of an a tag holds the outside host.
        // It misses some forms, such as a slash or form feed before an attribute; for those only $expected counts.
        $this->assertSame([], self::attributesWithOutsideHost($result));
    }

    /** @return list<string> tag and attribute names */
    private static function attributesWithOutsideHost(string $html): array
    {
        $page = new \DOMDocument;
        $page->loadHTML('<html><body>'.$html.'</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);

        $found = [];
        foreach ((new \DOMXPath($page))->query('//@*[not(name() = "href" and name(..) = "a")]') as $attribute) {
            if (stripos($attribute->nodeValue, 'pictures.example.com') !== false) {
                $found[] = $attribute->parentNode->nodeName.' '.$attribute->nodeName;
            }
        }

        return $found;
    }

    public static function otherForms(): array
    {
        // In these rows a placeholder is a link as placeholder() writes it, "[picture]", or "Logo" as the whole result.
        return array_map(
            fn (array $row) => [$row[0], preg_replace('~<a href="[^"]*" target="_blank" rel="noopener noreferrer">[^<]*</a>|\[picture\]|^Logo$~', '', $row[1])],
            StaffPagePicturesTest::writtenForms(),
        );
    }

    #[DataProvider('unchanged')]
    public function test_html_without_a_picture_is_unchanged(string $html): void
    {
        $this->assertSame($html, StaffPagePictures::forPortal($html));
    }

    public static function unchanged(): array
    {
        return StaffPagePicturesTest::htmlWithoutPicture();
    }

    public function test_no_picture_survives_when_reading_fails(): void
    {
        $before = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');
        try {
            $result = StaffPagePictures::forPortal('<p>Text &amp; more</p><img src="'.self::OUTSIDE.'" alt="Logo">'.self::OWN);
        } finally {
            ini_set('pcre.backtrack_limit', $before);
            ini_set('pcre.jit', $jit);
        }

        $this->assertSame('Text &amp; more', $result);
    }

    public function test_null_is_an_empty_text(): void
    {
        $this->assertSame('', StaffPagePictures::forPortal(null));
    }
}
