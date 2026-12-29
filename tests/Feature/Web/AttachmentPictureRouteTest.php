<?php

namespace Tests\Feature\Web;

use App\Helpers\StaffPagePictures;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Tests\TestCase;

/**
 * Staff pages and the editor's Preview load a picture from /attachments/<number>/<file name> on this site.
 * The browser sends a GET request for it when the page opens, so a GET route of that form must only read.
 * Before a second route is allowed here, check that opening it changes nothing.
 * Only routes that are registered when the tests run are seen.
 */
class AttachmentPictureRouteTest extends TestCase
{
    public function test_only_the_attachment_view_can_be_reached_by_a_picture_address(): void
    {
        $this->assertSame(['attachments.show'], $this->reachableRoutes());
    }

    public function test_the_picture_rule_keeps_the_address_of_that_route(): void
    {
        $html = '<img src="'.route('attachments.show', ['attachment' => 12, 'filename' => 'printer.png']).'">';

        $this->assertSame($html, StaffPagePictures::filter($html));
    }

    /** [address of the route, conditions on its parameters, a picture address that matches it] */
    public static function routesOfThatForm(): array
    {
        return [
            'fixed last part' => ['attachments/{attachment}/restore', [], '/attachments/1/restore'],
            'other parameter names' => ['attachments/{id}/{action}', ['action' => 'copy|move'], '/attachments/1/copy'],
            'fixed number' => ['attachments/1/{name}', [], '/attachments/1/a.png'],
            'optional last part' => ['attachments/{attachment}/{name?}', [], '/attachments/1/a.png'],
            'optional part after the file name' => ['attachments/{attachment}/{name}/{size?}', [], '/attachments/1/a.png'],
            'part of the file name' => ['attachments/{attachment}/{name}.png', [], '/attachments/1/a.png'],
            'one parameter for the rest' => ['attachments/{path}', ['path' => '.*'], '/attachments/1/a.png'],
            'condition with a dot on the file name' => ['attachments/{id}/{name}', ['name' => '.*'], '/attachments/1/a.png'],
            'rest with a written slash' => ['attachments/{path}', ['path' => '[0-9]+/copy'], '/attachments/1/copy'],
            'parameter first' => ['{area}/{id}/{name}', [], '/attachments/1/a.png'],
            'everything' => ['{path}', ['path' => '.*'], '/attachments/1/a.png'],
            'one parameter for the first two parts' => ['{path}/{name}', ['path' => '.*'], '/attachments/1/a.png'],
            'slash as any sign' => ['attachments/{path}', ['path' => '[0-9]+.restore'], '/attachments/1/restore'],
            'slash as a code' => ['attachments/{path}', ['path' => '\d+\x2Fcopy'], '/attachments/1/copy'],
            'slash in a range' => ['attachments/{path}', ['path' => '[.-9]+'], '/attachments/1/2'],
            'slash in a negated set' => ['attachments/{path}', ['path' => '[^.]+'], '/attachments/1/readme'],
            'slash in a negated set of letters' => ['attachments/{path}', ['path' => '[^a]+'], '/attachments/1/copy'],
            'slash in the first of two parameters' => ['attachments/{path}-{size}', ['path' => '.+', 'size' => '[0-9]+'], '/attachments/1/copy-2'],
            'slash in a negated class' => ['attachments/{path}', ['path' => '\d+\Wcopy'], '/attachments/1/copy'],
            'slash in a range from a hyphen' => ['attachments/{path}', ['path' => '[--9]+'], '/attachments/1/2'],
            'condition that closes its group' => ['attachments/{path}', ['path' => '[0-9]+)|(x'], '/attachments/1/copy'],
            'condition that ends the search' => ['attachments/{path}', ['path' => '[0-9]+(*ACCEPT)'], '/attachments/1/copy'],
            'condition that looks ahead' => ['{area}/{id}/{name}', ['area' => 'attachments(?=/)'], '/attachments/1/a.png'],
            'anchors at both ends, which Symfony removes' => ['a{area}/{id}/{name}', ['area' => '^ttachments$'], '/attachments/1/a.png'],
            'condition that closes its group after a fixed part' => ['files/{name}', ['name' => 'x)|(.*'], '/attachments/1/a.png'],
            'condition that closes its group after an escaped bracket' => ['files/{name}', ['name' => '\[x)|(.*|]d'], '/attachments/1/a.png'],
            'condition that closes its group after a set with a backslash' => ['files/{name}', ['name' => '[x\]([a])|(.*[\])[b]?'], '/attachments/1/a.png'],
            'condition that closes its group after a set with a bracket' => ['files/{name}', ['name' => '[[:alpha:](x[y])|(.*[[:alpha:])[z]'], '/attachments/1/a.png'],
            'condition that closes its group after a negated set that starts with "]"' => ['files/{name}', ['name' => '[^]([a])|(.*[^])[b]'], '/attachments/1/a.png'],
            'condition that closes its group after a set that starts with "]"' => ['files/{name}', ['name' => '[]([a])|(.*[])[g]'], '/attachments/1/a.png'],
            'condition that closes its group in a fourth part' => ['attachments/{attachment}/{name}/{size}', ['size' => 'x)|(.*'], '/attachments/1/a.png'],
            'condition that ends the search before a fourth part' => ['attachments/{attachment}/{name}/copy', ['name' => '\w+?(*ACCEPT)'], '/attachments/1/a.png'],
            'two optional parameters in a fourth part' => ['attachments/{attachment}/{name}/{size?}.{format?}', [], '/attachments/1/a.png'],
            'two optional parameters without a sign between them' => ['attachments/{attachment}/{name}/{size?}{format?}', [], '/attachments/1/a.png'],
            'condition with a tilde in a set' => ['{area}/{id}/{name}', ['area' => '[a~]ttachments'], '/attachments/1/a.png'],
            'condition in the address' => ['attachments/{path<.+>}', [], '/attachments/1/a.png'],
            '"!" before the name of a parameter with a condition' => ['attachments/{!path}', ['path' => '.*'], '/attachments/1/a.png'],
            'default in the address' => ['attachments/{attachment}/{name}/{size?full}', [], '/attachments/1/a.png'],
        ];
    }

    #[DataProvider('routesOfThatForm')]
    public function test_a_second_route_of_that_form_is_found(string $uri, array $where, string $address): void
    {
        $route = Route::get($uri, fn () => 'second')->where($where)->name('second');

        $picture = '<img src="'.$address.'">';
        $this->assertSame($picture, StaffPagePictures::filter($picture), 'The picture rule does not keep the example address.');
        $this->assertTrue($route->matches(Request::create($address)), 'The example address does not match the route.');
        $this->assertSame(['attachments.show', 'second'], $this->reachableRoutes());
    }

    public function test_a_route_without_a_name_or_for_any_method_is_found(): void
    {
        Route::any('attachments/{attachment}/restore', fn () => 'second');

        $this->assertSame(['attachments.show', 'attachments/{attachment}/restore'], $this->reachableRoutes());
    }

    public function test_other_routes_are_not_counted(): void
    {
        $others = [
            Route::post('attachments/{attachment}/{name}', fn () => ''),
            Route::get('attachments/{attachment}', fn () => ''),
            Route::get('attachments/{attachment}/{name}/copy', fn () => ''),
            Route::get('attachments/list/{name}', fn () => ''),
            Route::get('files/{id}/{name}', fn () => ''),
            Route::get('{area}/{id}/{name}', fn () => '')->where('area', 'files|pictures'),
            Route::get('files/{path}', fn () => '')->where('path', '.*'),
            Route::get('files/{name}', fn () => '')->where('name', '[^/]+'),
            Route::get('~files/{id}/{name}', fn () => ''),
            Route::get('attachments/{attachment}/{name}/{size}.{format?}', fn () => ''),
            Route::get('attachments/{attachment}/{name}/{!size?}', fn () => ''),
            Route::get('attachments/{id}', fn () => '')->where('id', '[0-9]+'),
            Route::get('attachments/{key}', fn () => '')->where('key', '(?:[A-Za-z0-9_-]{8,64}|\d+)'),
        ];

        foreach ($others as $route) {
            foreach (['a.png', 'copy', 'restore', '2'] as $name) {
                $this->assertFalse($route->matches(Request::create('/attachments/1/'.$name)), $route->uri().' matches '.$name);
            }
        }
        $this->assertSame(['attachments.show'], $this->reachableRoutes());
    }

    /**
     * The GET routes that this search does not rule out for a picture address. The domain of a route is not
     * compared, but a condition on a parameter in it is read by hasOpenCondition() like any other.
     *
     * @return list<string> the name of each route, or its address when it has no name
     */
    private function reachableRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(function (RouteItem $route) {
                // The form Laravel matches with: conditions and defaults written in the address are read there too.
                $compiled = $route->toSymfonyRoute();

                return in_array('GET', $route->methods(), true)
                    && ($this->hasOpenCondition($compiled) || $this->reaches(explode('/', trim($compiled->getPath(), '/')), $compiled, 0));
            })
            ->map(fn (RouteItem $route) => $route->getName() ?? $route->uri())
            ->values()->all();
    }

    /**
     * Whether a condition may act outside its own parameter, as "x)|(.*" or "(*ACCEPT)" does. Such a route is
     * counted whatever its address is. A condition stays inside when it is plain (see isPlain) after a letter
     * takes the place of each dot and of each text from a "[" to the next "]" that has no other "[" and no
     * backslash in it. "[]" and "[^]" are left as they are: there the "]" belongs to the set and does not end it.
     * The word edges "[[:<:]]" and "[[:>:]]" pass as inside: a slash and the end of the text are the same to them.
     */
    private function hasOpenCondition(SymfonyRoute $route): bool
    {
        return collect($route->getRequirements())
            ->contains(fn (string $condition) => ! $this->isPlain(preg_replace('~\.|\[(?!\^\])[^][\\\\]+\]~', 'x', $condition)));
    }

    /**
     * Whether the parts of a route's address can fill "attachments", a number and a file name, from $filled on.
     * A parameter whose condition is not plain (see isPlain) is taken to accept a slash. A condition is tried
     * on a text only where a part has to give "attachments": a parameter for the number or the name is taken to fit.
     */
    private function reaches(array $parts, SymfonyRoute $route, int $filled): bool
    {
        if ($parts === []) {
            return $filled === 3;
        }

        $part = array_shift($parts);
        // Symfony can leave out last parts made of parameters with a default. This search leaves out any part whose
        // parameters all have a default, also where Symfony does not. "{!name}" is never left out.
        preg_match_all('/\{([^}]+)\}/', $part, $names);
        $isOptional = $names[1] !== [] && collect($names[1])->every(fn (string $name) => $route->hasDefault($name));
        if ($isOptional && $this->reaches($parts, $route, $filled)) {
            return true;
        }
        if ($filled === 3) {
            return false;
        }

        $pattern = '';
        $isPlain = true;
        foreach (preg_split('/(\{[^}]+\})/', $part, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece) {
            if (str_starts_with($piece, '{')) {
                $condition = $route->getRequirement(trim($piece, '{!}'));
                $isPlain = $isPlain && ($condition === null || $this->isPlain($condition));
                $pattern .= '(?:'.str_replace('~', '\~', $condition ?? '[^/]+').')';
            } else {
                $pattern .= preg_quote($piece, '~');
            }
        }

        $fits = match (true) {
            $filled === 0 => preg_match('~^'.$pattern.'$~', 'attachments') === 1,
            str_contains($part, '{') => true,
            default => $filled === 2 || ctype_digit($part),
        };
        if ($fits && $this->reaches($parts, $route, $filled + 1)) {
            return true;
        }

        // A parameter that may accept a slash can fill several parts.
        for ($next = $filled + 2; ! $isPlain && $next <= 3; $next++) {
            if ($this->reaches($parts, $route, $next)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a condition is made only of ASCII letters and digits, "_", "-", \d, \w, sets of these, "|", closed
     * groups that open with "(" or "(?:", and the repetitions "+", "*", "?", "{n}", "{n,}" and "{n,m}". None of
     * these accepts a slash. Any other condition may accept one. A set with "--" is not plain: the first "-" can
     * start a range that has the slash in it.
     */
    private function isPlain(string $condition): bool
    {
        return preg_match('~^((?:[\w|+*?-]|\\\\[dw]|\{\d+(?:,\d*)?\}|\[(?![^]]*--)(?:[\w-]|\\\\[dw])+\]|\((?:\?:|(?![?*]))(?1)\))*)$~D', $condition) === 1;
    }
}
