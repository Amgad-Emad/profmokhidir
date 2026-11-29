<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Constants\Locales;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared admin helpers for every draft/published content type.
 *
 * @template TModel of Model
 *
 * @extends BaseRepositoryInterface<TModel>
 */
interface ContentRepositoryInterface extends BaseRepositoryInterface
{
    public const string SORT_ASC = 'asc';

    public const string SORT_DESC = 'desc';

    /** Pseudo filter for search(): true keeps records still holding Placeholders::MARKER. */
    public const string FILTER_PLACEHOLDER = 'placeholder';

    /** Pseudo filter for search(): true keeps records with a column filled in English but not in Arabic. */
    public const string FILTER_NEEDS_TRANSLATION = 'needs_translation';

    /**
     * Admin listing: optional free-text term over the type's search columns,
     * optional exact-match column filters (e.g. status, type, year; a list
     * matches any of its values), sorted by
     * one of sortableColumns() or, with no sort, in display order.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, TModel>
     */
    public function search(?string $term = null, array $filters = [], int $perPage = 20, ?string $sortBy = null, string $sortDirection = self::SORT_ASC): LengthAwarePaginator;

    /**
     * The ids of every record search() would list (whatever page the list is on), at most $limit.
     *
     * @param  array<string, mixed>  $filters
     * @return list<int>
     */
    public function matchingIds(?string $term = null, array $filters = [], int $limit = 1000): array;

    /**
     * Every record, those in the trash included, whose column holds the value.
     *
     * @return Collection<int, TModel>
     */
    public function allWhereWithTrashed(string $column, mixed $value): Collection;

    /**
     * How many records search() would find for the term and filters (a filter
     * value may be a list: any of them matches).
     *
     * @param  array<string, mixed>  $filters
     */
    public function count(?string $term = null, array $filters = []): int;

    /**
     * Records per value of one filter column, with the term and the other
     * filters applied (the counts beside a filter's options).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int> value => count
     */
    public function countBy(string $column, ?string $term = null, array $filters = []): array;

    /**
     * Columns search() accepts as sort keys.
     *
     * @return list<string>
     */
    public function sortableColumns(): array;

    /**
     * Columns search() accepts as exact-match filters.
     *
     * @return list<string>
     */
    public function filterColumns(): array;

    /**
     * Soft-deleted records, newest deletion first.
     *
     * @return LengthAwarePaginator<int, TModel>
     */
    public function trashed(?string $term = null, int $perPage = 20): LengthAwarePaginator;

    /**
     * @return TModel|null
     */
    public function findTrashed(int $id): ?Model;

    /**
     * @return TModel
     */
    public function restore(int $id): Model;

    /**
     * Delete a trashed record for good (its media goes with it).
     */
    public function forceDelete(int $id): void;

    public function countTrashed(): int;

    /**
     * Persist a new display order; ids are listed in their new order.
     *
     * @param  list<int>  $orderedIds
     */
    public function reorder(array $orderedIds): void;

    /**
     * Every (non-trashed) id in display order.
     *
     * @return list<int>
     */
    public function orderedIds(): array;

    /**
     * Distinct non-empty values of a column (for filter options), newest/highest first.
     *
     * @return list<int|string>
     */
    public function distinct(string $column): array;

    public function nextSortOrder(): int;

    public function countPublished(): int;

    /**
     * Records (trashed ones excluded) whose text still contains the given marker
     * in any searchable or placeholder column.
     */
    /**
     * Records holding the text (or any of several, e.g. Placeholders::markers()) in a searched or placeholder column.
     *
     * @param  string|list<string>  $needle
     */
    public function countContaining(string|array $needle): int;

    /**
     * Records (published or draft, not trashed) with a column filled in
     * English but empty in the language.
     */
    public function countNeedingTranslation(string $locale = Locales::AR): int;

    /**
     * Drafts last changed before the given moment, oldest first.
     *
     * @return Collection<int, TModel>
     */
    public function staleDrafts(DateTimeInterface $before, int $limit = 5): Collection;

    public function countStaleDrafts(DateTimeInterface $before): int;

    /**
     * Records whose ids are given (trashed ones excluded), in display order.
     *
     * @param  list<int>  $ids
     * @return Collection<int, TModel>
     */
    public function findMany(array $ids): Collection;
}
