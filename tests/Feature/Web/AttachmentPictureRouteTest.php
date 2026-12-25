<?php

namespace Tests\Feature\Web;

use App\Helpers\StaffPagePictures;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Staff pages and the editor's Preview load a picture from /attachments/<number>/<file name> on this site.
 * The browser sends a GET request for it when the page opens, so a GET route of that form must only read.
 * Before a second route is allowed here, check that opening it changes nothing.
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

    /** [address of the route, conditions on its parameters, a picture address that it answers] */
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
            'rest with a written slash' => ['attachments/{path}', ['path' => '[0-9]+/copy'], '/attachments/1/copy'],
            'parameter first' => ['{area}/{id}/{name}', [], '/attachments/1/a.png'],
            'everything' => ['{path}', ['path' => '.*'], '/attachments/1/a.png'],
        ];
    }

    #[DataProvider('routesOfThatForm')]
    public function test_a_second_route_of_that_form_is_found(string $uri, array $where, string $address): void
    {
        $route = Route::get($uri, fn () => 'second')->where($where)->name('second');

        $this->assertTrue($route->matches(Request::create($address)), 'The example address does not reach the route.');
        $this->assertSame(['attachments.show', 'second'], $this->reachableRoutes());
    }

    public function test_a_route_without_a_name_or_for_any_method_is_found(): void
    {
        Route::any('attachments/{attachment}/restore', fn () => 'second');

        $this->assertSame(['attachments.show', 'attachments/{attachment}/restore'], $this->reachableRoutes());
    }

    public function test_routes_of_another_form_are_not_counted(): void
    {
        Route::post('attachments/{attachment}/{name}', fn () => '');
        Route::get('attachments/{attachment}', fn () => '');
        Route::get('attachments/{attachment}/{name}/copy', fn () => '');
        Route::get('attachments/list/{name}', fn () => '');
        Route::get('files/{id}/{name}', fn () => '');
        Route::get('{area}/{id}/{name}', fn () => '')->where('area', 'files|pictures');

        $this->assertSame(['attachments.show'], $this->reachableRoutes());
    }

    /** @return list<string> the name of each GET route, or its address when it has no name */
    private function reachableRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteItem $route) => in_array('GET', $route->methods(), true)
                && $this->reaches(explode('/', trim($route->uri(), '/')), $route->wheres, 0))
            ->map(fn (RouteItem $route) => $route->getName() ?? $route->uri())
            ->values()->all();
    }

    /**
     * Whether the parts of a route's address can fill "attachments", a number and a file name, from $filled on.
     * In doubt the answer is yes: a condition on a parameter is only read for "attachments" and for a slash.
     */
    private function reaches(array $parts, array $where, int $filled): bool
    {
        if ($parts === []) {
            return $filled === 3;
        }

        $part = array_shift($parts);
        if (str_ends_with($part, '?}') && $this->reaches($parts, $where, $filled)) {
            return true;
        }
        if ($filled === 3) {
            return false;
        }

        $pattern = '';
        $slash = false;
        foreach (preg_split('/(\{\w+\??\})/', $part, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece) {
            $condition = $where[trim($piece, '{?}')] ?? '[^/]+';
            $isParameter = str_starts_with($piece, '{');
            $pattern .= $isParameter ? '(?:'.$condition.')' : preg_quote($piece, '~');
            $slash = $slash || ($isParameter && $condition !== '[^/]+'
                && (str_contains($condition, '/') || preg_match('~^(?:'.$condition.')$~', 'attachments/1/a.png') || preg_match('~^(?:'.$condition.')$~', '1/a.png')));
        }

        $fits = match (true) {
            $filled === 0 => preg_match('~^'.$pattern.'$~', 'attachments') === 1,
            str_contains($part, '{') => true,
            default => $filled === 2 || ctype_digit($part),
        };
        if ($fits && $this->reaches($parts, $where, $filled + 1)) {
            return true;
        }

        // A parameter that accepts a slash can fill several parts.
        for ($next = $filled + 2; $slash && $next <= 3; $next++) {
            if ($this->reaches($parts, $where, $next)) {
                return true;
            }
        }

        return false;
    }
}
