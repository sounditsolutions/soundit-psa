<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\EntityTagSyncRequest;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Tag;
use App\Services\TagService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The tag picker's Apply on a person, client or asset page. The posted set
 * replaces the record's tags (whole-set sync), through TagService with source
 * 'web' and the signed-in user as actor, so every change is logged.
 *
 * "Create" adds a new tag named after the search text first. That needs the
 * TagPolicy create ability (Admin, Tech). Setting tags on the record needs the
 * Admin or Tech role and the record's own update permission (EntityTagSyncRequest).
 */
class EntityTagController extends Controller
{
    public function __construct(private readonly TagService $tagService) {}

    public function person(EntityTagSyncRequest $request, Person $person): RedirectResponse
    {
        return $this->apply($request, $person, route('people.show', $person));
    }

    public function client(EntityTagSyncRequest $request, Client $client): RedirectResponse
    {
        return $this->apply($request, $client, route('clients.show', $client));
    }

    public function asset(EntityTagSyncRequest $request, Asset $asset): RedirectResponse
    {
        return $this->apply($request, $asset, route('assets.show', $asset));
    }

    private function apply(EntityTagSyncRequest $request, Model $entity, string $back): RedirectResponse
    {
        $ids = array_map('intval', $request->validated('tags') ?? []);

        if ($request->boolean('create')) {
            Gate::authorize('create', Tag::class);
            $name = Tag::normalizeName((string) $request->validated('q'));
            $tag = Tag::where('name_key', Tag::nameKey($name))->first();
            if ($tag === null) {
                try {
                    $tag = Tag::create(['name' => $name, 'created_by' => $request->user()->id]);
                } catch (InvalidArgumentException|QueryException $e) {
                    return redirect()->to($back)->with('error', $this->createError($e));
                }
            }
            $ids[] = (int) $tag->id;
        }

        try {
            $result = $this->tagService->sync($entity, $ids, $request->user(), 'web');
        } catch (InvalidArgumentException $e) {
            return redirect()->to($back)->with('error', 'Tags not saved: '.$e->getMessage());
        }

        $changed = count($result['attached']) + count($result['detached']);

        return redirect()->to($back)->with('success', $changed === 0 ? 'Tags unchanged.' : 'Tags saved.');
    }

    private function createError(\Throwable $e): string
    {
        return $e instanceof InvalidArgumentException
            ? 'Tag not created: '.$e->getMessage()
            : 'Tag not created: a tag with that name already exists.';
    }
}
