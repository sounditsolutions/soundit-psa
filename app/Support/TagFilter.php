<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The ?tag[]= filter shared by the People, Clients and Assets lists.
 *
 * Several tags combine with AND: a record is listed only when it carries every
 * selected tag. Each id gets its own whereHas, so a record with only some of
 * them is excluded.
 */
class TagFilter
{
    /**
     * The selected tag ids, as positive integers, de-duplicated, in request order.
     * A scalar ?tag=3 is accepted as one id.
     *
     * @return list<int>
     */
    public static function ids(Request $request): array
    {
        $raw = $request->query('tag', []);
        $raw = is_array($raw) ? $raw : [$raw];

        $ids = [];
        foreach ($raw as $value) {
            if (is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $tagIds
     */
    public static function apply(Builder $query, array $tagIds): Builder
    {
        foreach ($tagIds as $id) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('tags.id', $id));
        }

        return $query;
    }
}
