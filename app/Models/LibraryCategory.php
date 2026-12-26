<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A branch of the library's classification: at most three levels. It is stopped, never deleted. */
class LibraryCategory extends Model
{
    public const MAX_LEVEL = 3;

    protected $guarded = ['id'];

    protected $casts = ['parent_id' => 'integer', 'level' => 'integer', 'is_active' => 'boolean'];

    /** Every category in the order of the tree, each with `path` (names from the root) and `under` (its id and those below it). */
    public static function tree(): Collection
    {
        $children = self::query()->orderBy('id')->get()->groupBy(fn ($c) => $c->parent_id ?? 0);
        $out = collect();
        $walk = function (int $parent, string $path) use (&$walk, $children, $out): array {
            $ids = [];
            foreach ($children[$parent] ?? [] as $category) {
                $category->path = $path === '' ? $category->name : "{$path} / {$category->name}";
                $out->put($category->id, $category);
                $category->under = [$category->id, ...$walk($category->id, $category->path)];
                array_push($ids, ...$category->under);
            }

            return $ids;
        };
        $walk(0, '');

        return $out;
    }
}
