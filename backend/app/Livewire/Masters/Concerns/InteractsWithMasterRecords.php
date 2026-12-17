<?php

namespace App\Livewire\Masters\Concerns;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Shared behaviour for the read-only master record pages.
 *
 * Every master page is the same screen with a different query behind it, so the
 * search, page-reset and sort behaviour lives here rather than being copied
 * eight times. Subclasses supply the query through `masterQuery()` and the
 * `searchColumns()` / `sortableColumns()` allow-lists that `applySearchAndSort()`
 * filters and sorts against.
 *
 * The builders are typed against the query contract rather than the Eloquent
 * one so the zone→sector page can implement it over `DB::table()` like the rest.
 */
trait InteractsWithMasterRecords
{
    public string $search = '';

    /** @var array<string, 'asc'|'desc'> Column => direction, applied in insertion order. */
    public array $sorts = [];

    /**
     * The page's own base query, already eager-loaded and unsorted.
     *
     * Kept abstract rather than a property so each page can join or withCount
     * exactly what its table renders.
     */
    abstract public function masterQuery(): Builder;

    /**
     * Columns a search term is matched against.
     *
     * An explicit allow-list, not a wildcard over the table: search input is
     * user-supplied, and the values here are identifiers this app chose.
     *
     * @return list<string>
     */
    abstract public function searchColumns(): array;

    /**
     * Columns the client is allowed to sort by.
     *
     * `sorts` is a public Livewire property, so its keys arrive from the client
     * and must never reach `orderBy` without passing through this list.
     *
     * @return list<string>
     */
    abstract public function sortableColumns(): array;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Cycle a sort column through asc → desc → unsorted.
     *
     * Dropping the column entirely is what lets a table return to the order its
     * query defines, which is otherwise unreachable without a separate control.
     */
    public function sortBy(string $column): void
    {
        if (! in_array($column, $this->sortableColumns(), true)) {
            return;
        }

        if (! array_key_exists($column, $this->sorts)) {
            $this->sorts[$column] = 'asc';

            return;
        }

        if ($this->sorts[$column] === 'asc') {
            $this->sorts[$column] = 'desc';

            return;
        }

        unset($this->sorts[$column]);
        $this->resetPage();
    }

    /**
     * The direction currently applied to a column, for the header chevron.
     */
    public function sortDirection(string $column): ?string
    {
        return $this->sorts[$column] ?? null;
    }

    /**
     * Apply the search term and the client-side sort to a base query.
     */
    protected function applySearchAndSort(Builder $query): Builder
    {
        if ($this->search !== '') {
            $term = '%'.trim($this->search).'%';

            $query->where(function (Builder $inner) use ($term) {
                foreach ($this->searchColumns() as $column) {
                    $inner->orWhere($column, 'like', $term);
                }
            });
        }

        foreach ($this->sorts as $column => $direction) {
            if (! in_array($column, $this->sortableColumns(), true)) {
                continue;
            }

            $query->orderBy($this->resolveSortColumn($column), $direction === 'desc' ? 'desc' : 'asc');
        }

        return $query;
    }

    /**
     * Map a client-facing sort key to a fully qualified column when the page
     * joins another table (avoids "column name is ambiguous" errors).
     */
    protected function resolveSortColumn(string $column): string
    {
        return $column;
    }
}