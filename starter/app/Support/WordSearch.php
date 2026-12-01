<?php

namespace App\Support;

/**
 * Server-side half of the smart search: every word of the query has to match
 * at least one of the given columns, in any order ("hitam kaos" finds
 * "Kaos D'MASIV Hitam"). Typo tolerance happens in the browser.
 */
final class WordSearch
{
    /** @param callable(\Illuminate\Contracts\Database\Query\Builder, string): void $perWord */
    public static function apply($query, ?string $term, callable $perWord): void
    {
        $words = array_values(array_filter(preg_split('/\s+/', trim((string) $term)) ?: [], fn ($w) => $w !== ''));
        foreach (array_slice($words, 0, 6) as $word) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $word).'%';
            $query->where(fn ($q) => $perWord($q, $like));
        }
    }
}
