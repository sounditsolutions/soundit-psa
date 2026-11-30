<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Tag;
use App\Support\TagUsage;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The tag vocabulary: /tags (list, create, and the Admin-only rename, recolour,
 * retire, reactivate and delete) and /tags/{tag} (the records carrying a tag).
 *
 * These routes sit outside the admin middleware group; TagPolicy decides each
 * action. Every write goes through the Tag model, whose saving hook normalises
 * the name and refuses a bad one. Links are never written here: deleting a tag
 * is allowed only when it has no links at all, so no pivot row is ever removed
 * by this controller (the FK cascade has nothing to remove).
 */
class TagController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Tag::class);

        $status = in_array($request->query('status'), ['active', 'retired'], true) ? $request->query('status') : 'all';
        $search = trim((string) $request->query('q', ''));

        $query = Tag::with('creator:id,name')->orderBy('name_key');
        if ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        if ($search !== '') {
            $query->where('name_key', 'like', '%'.addcslashes(Tag::nameKey($search), '%_\\').'%');
        }
        $tags = $query->get();

        return view('tags.index', [
            'tags' => $tags,
            'counts' => TagUsage::counts($tags->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'status' => $status,
            'search' => $search,
        ]);
    }

    public function show(Request $request, Tag $tag)
    {
        Gate::authorize('view', $tag);

        $people = Person::whereHas('tags', fn ($q) => $q->where('tags.id', $tag->id))
            ->with('client:id,name')->orderBy('last_name')->orderBy('first_name')
            ->paginate(25, ['*'], 'people_page')->withQueryString();
        $clients = Client::whereHas('tags', fn ($q) => $q->where('tags.id', $tag->id))
            ->withCount('people')->orderBy('name')
            ->paginate(25, ['*'], 'clients_page')->withQueryString();
        $assets = Asset::whereHas('tags', fn ($q) => $q->where('tags.id', $tag->id))
            ->with('client:id,name')->orderBy('hostname')->orderBy('name')
            ->paginate(25, ['*'], 'assets_page')->withQueryString();

        return view('tags.show', [
            'tag' => $tag->load('creator:id,name'),
            'people' => $people,
            'clients' => $clients,
            'assets' => $assets,
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Tag::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'color' => ['nullable', 'string', Rule::in(Tag::COLORS)],
        ]);

        return $this->saved(fn () => Tag::create([
            'name' => $data['name'],
            'color' => $data['color'] ?? Tag::DEFAULT_COLOR,
            'created_by' => $request->user()->id,
        ]), 'Tag created.');
    }

    public function rename(Request $request, Tag $tag)
    {
        Gate::authorize('rename', $tag);

        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);

        return $this->saved(function () use ($tag, $data) {
            $tag->name = $data['name'];
            $tag->save();

            return $tag;
        }, 'Tag renamed.');
    }

    public function recolour(Request $request, Tag $tag)
    {
        Gate::authorize('recolour', $tag);

        $data = $request->validate(['color' => ['required', 'string', Rule::in(Tag::COLORS)]]);

        return $this->saved(function () use ($tag, $data) {
            $tag->color = $data['color'];
            $tag->save();

            return $tag;
        }, 'Tag colour changed.');
    }

    public function retire(Tag $tag)
    {
        Gate::authorize('retire', $tag);

        $tag->is_active = false;
        $tag->save();

        return back()->with('success', 'Tag retired. It stays on its records and can no longer be added.');
    }

    public function reactivate(Tag $tag)
    {
        Gate::authorize('reactivate', $tag);

        $tag->is_active = true;
        $tag->save();

        return back()->with('success', 'Tag reactivated.');
    }

    /**
     * Hard delete, only at zero links. A tag still on any person, client or asset
     * answers 409 and nothing is deleted; retiring is the way to stop its use.
     * At zero links the typed name must match the tag's name (ignoring case and spacing).
     */
    public function destroy(Request $request, Tag $tag)
    {
        Gate::authorize('delete', $tag);

        $outcome = DB::transaction(function () use ($request, $tag) {
            $locked = Tag::whereKey($tag->id)->lockForUpdate()->firstOrFail();
            $counts = TagUsage::forTag($locked);
            if ($counts['total'] > 0) {
                return $counts;
            }
            if (Tag::nameKey((string) $request->input('confirm_name')) !== $locked->name_key) {
                return 'mismatch';
            }
            $locked->delete();

            return 'deleted';
        });

        if (is_array($outcome)) {
            $message = 'This tag is in use on '.$outcome['total'].' '.($outcome['total'] === 1 ? 'record' : 'records')
                .' and cannot be deleted. Retire it instead.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'counts' => $outcome], 409);
            }

            return response()->view('tags.in-use', ['tag' => $tag, 'counts' => $outcome, 'message' => $message], 409);
        }

        if ($outcome === 'mismatch') {
            return back()->with('error', 'Tag not deleted: the name you typed does not match.');
        }

        return redirect()->route('tags.index')->with('success', 'Tag deleted.');
    }

    /** Run a model write and turn the model's refusals into a readable error. */
    private function saved(callable $write, string $success)
    {
        try {
            $write();
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', 'Tag not saved: '.$e->getMessage());
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            return back()->withInput()->with('error', 'Tag not saved: a tag with that name already exists (names ignore case).');
        }

        return back()->with('success', $success);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? $e->getCode());

        return $code === '23000' || $code === '23505' || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
