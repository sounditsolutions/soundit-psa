<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Person;
use App\Models\Tag;
use Illuminate\Support\Collection;

/**
 * Read-only link counts for the tag vocabulary, and the display order of pills.
 *
 * A count here is the number of pivot rows (person_tag, client_tag, asset_tag).
 * That includes links held by a soft-deleted record, because those rows still
 * exist and a hard delete of the tag would cascade them away. The pivots are read
 * through each entity's tags() relation, never by table name, and nothing here
 * writes them; TagService remains their only writer.
 */
class TagUsage
{
    /** entity_type => model class, in display order. */
    public const TYPES = [
        'person' => Person::class,
        'client' => Client::class,
        'asset' => Asset::class,
    ];

    /**
     * Link counts per tag id: [tagId => ['person' => n, 'client' => n, 'asset' => n, 'total' => n]].
     * Pass one id to count a single tag; ids with no links are filled with zeros.
     *
     * @param  list<int>|null  $tagIds  null counts every tag
     * @return array<int, array{person: int, client: int, asset: int, total: int}>
     */
    public static function counts(?array $tagIds = null): array
    {
        $out = [];
        foreach (self::TYPES as $type => $class) {
            $relation = (new $class)->tags();
            $query = $relation->newPivotStatement()
                ->selectRaw($relation->getRelatedPivotKeyName().' as tag_id, count(*) as n')
                ->groupBy($relation->getRelatedPivotKeyName());
            if ($tagIds !== null) {
                $query->whereIn($relation->getRelatedPivotKeyName(), $tagIds);
            }
            foreach ($query->get() as $row) {
                $out[(int) $row->tag_id][$type] = (int) $row->n;
            }
        }

        foreach ($tagIds ?? array_keys($out) as $id) {
            $row = $out[$id] ?? [];
            $row = ['person' => $row['person'] ?? 0, 'client' => $row['client'] ?? 0, 'asset' => $row['asset'] ?? 0];
            $row['total'] = $row['person'] + $row['client'] + $row['asset'];
            $out[$id] = $row;
        }

        return $out;
    }

    /** @return array{person: int, client: int, asset: int, total: int} */
    public static function forTag(Tag $tag): array
    {
        return self::counts([(int) $tag->id])[(int) $tag->id];
    }

    /**
     * Pills in display order: active tags first, then retired ones, each by name
     * ignoring case. Lists show the first few, so a retired tag never takes the
     * place of an active one.
     *
     * @param  iterable<Tag>  $tags
     * @return Collection<int, Tag>
     */
    public static function ordered(iterable $tags): Collection
    {
        return collect($tags)->sortBy([
            fn (Tag $a, Tag $b) => (int) $b->is_active <=> (int) $a->is_active,
            fn (Tag $a, Tag $b) => strcmp((string) $a->name_key, (string) $b->name_key),
        ])->values();
    }
}
