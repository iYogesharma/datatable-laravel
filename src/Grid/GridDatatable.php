<?php

namespace YS\Datatable\Grid;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use YS\Datatable\AbstractDatatable;
use YS\Datatable\DatatableExportHandler;
use YS\Datatable\Exceptions\IncorrectDataSourceException;

/**
 * Grid mode: a server-side grid that ANDs everything the user narrows by. Only server code turns it on, by using this
 * class (`GridDatatable::of($query)`); no request value switches it on or off, and datatable() is unchanged.
 *
 * Against datatable():
 *  - the global search (any searchable column matches) is ANDed with every column filter and the Advance filter;
 *  - column filters: text (columns[i][search][value]), eq, date, flag; the Advance filter `advanced`, with the
 *    columns it couldn't filter in `advanced_ignored` (see AppliesGridFilters);
 *  - filters only touch columns the query selects and the client marks filterable (searchable when filterable is
 *    missing), every value a binding;
 *  - one parser reads the select list: table.*, multi-column selectRaw, aggregates, expressions with ? bindings;
 *  - the user's sort goes before the query's own order; with none chosen the query's order stays first, then the
 *    first orderable column breaks ties; no orderable column, no added sort;
 *  - `operator` is ignored: column searches are always ANDed, which is what `operator=and` asked datatable() for;
 *  - opt-in: `filters` as datatable() reads it, limited to selected columns (`of($query, legacyFilters: true)`, see
 *    AcceptsLegacyFilters); off, it is ignored;
 *  - opt-in: newest rows first when no sort is chosen (`of($query, newestFirst: true)`, see OrdersNewestFirst);
 *  - opt-in: `export=1` downloads through the configured export class, as datatable() does (`of($query, export: true)`);
 *    off, a request can't turn a grid into a download.
 */
class GridDatatable extends AbstractDatatable
{
    use ParsesGridSelect;
    use AppliesGridFilters;
    use OrdersNewestFirst;
    use AcceptsLegacyFilters;

    /** Rows per page when the request sends no usable length. */
    private const DEFAULT_LENGTH = 10;

    /** @var list<array{data: string, searchable: bool, filterable: bool, orderable: bool, flag: bool, raw: array}> */
    protected array $requestColumns = [];

    /** @var list<string> Advance filter columns the query can't filter on */
    protected array $ignored = [];

    /** @var list<string> `filters` keys the query can't filter on */
    protected array $filtersIgnored = [];

    /** Whether `export=1` may download the grid (see exportable()). */
    protected bool $exportable = false;

    protected int $start = 0;

    /** Rows per page; -1 is every row. */
    protected int $length = self::DEFAULT_LENGTH;

    /**
     * @param Builder|EloquentBuilder $source
     * @param bool $newestFirst with no sort chosen, newest rows first (see OrdersNewestFirst)
     * @param bool $export let `export=1` download the query, as datatable() does; the result is then the handler
     * @param bool $legacyFilters apply datatable()'s `filters` request value (see AcceptsLegacyFilters)
     */
    public static function of($source, bool $newestFirst = false, bool $export = false, bool $legacyFilters = false): static|DatatableExportHandler
    {
        return (new static())->newestFirst($newestFirst)->exportable($export)->legacyFilters($legacyFilters)->datatable($source);
    }

    /** Opt-in: `export=1&ext=csv|xls|xlsx|json` downloads the source query through config('datatable.export'). */
    public function exportable(bool $on = true): static
    {
        $this->exportable = $on;

        return $this;
    }

    /**
     * Exports only when exportable() is on and `ext` names a configured exporter; otherwise the request gets the grid.
     *
     * @param Builder|EloquentBuilder $source
     */
    public function datatable($source, $json = false)
    {
        if (! $source instanceof Builder && ! $source instanceof EloquentBuilder) {
            throw new IncorrectDataSourceException('Grid source must be a query or Eloquent builder');
        }
        if ($this->exportable && $this->request->isForExport()) {
            $exporters = (array) config('datatable.export', []);
            $ext = app('request')->input('ext') ?? 'xlsx';
            $class = is_string($ext) ? ($exporters[strtolower($ext)] ?? null) : null;
            if (is_string($class) && class_exists($class)) {
                $handler = new DatatableExportHandler($class, $source);

                return $json ? $handler->response() : $handler;
            }
        }
        $this->boot($source);

        return $json ? $this->jsonResponse() : $this;
    }

    public function makeDatatable($source)
    {
        return $this->datatable($source, true);
    }

    /** Same as the Eloquent driver: the base query, so rows come back as plain objects. */
    public function setQuery($source)
    {
        $this->rememberModelKey($source);
        $this->query = $source instanceof EloquentBuilder ? $source->getQuery() : $source;
        $this->prepareQuery();
    }

    /** Paging and columns, checked; anything malformed falls back to a default instead of reaching SQL. */
    protected function setProperties()
    {
        $input = app('request');
        $start = $input->input('start');
        $this->start = is_numeric($start) ? max(0, (int) $start) : 0;
        $length = $input->input('length');
        $this->length = is_numeric($length) && ((int) $length === -1 || (int) $length > 0) ? (int) $length : self::DEFAULT_LENGTH;

        $this->requestColumns = [];
        foreach ((array) $input->input('columns', []) as $column) {
            if (! is_array($column) || ! is_string($column['data'] ?? null)) {
                // keeps column indexes in step with the request
                $this->requestColumns[] = ['data' => '', 'searchable' => false, 'filterable' => false, 'orderable' => false, 'flag' => false, 'raw' => []];
                continue;
            }
            $searchable = ($column['searchable'] ?? 'false') === 'true';
            $this->requestColumns[] = [
                'data' => $column['data'],
                'searchable' => $searchable,
                'filterable' => array_key_exists('filterable', $column) ? $column['filterable'] === 'true' : $searchable,
                'orderable' => ($column['orderable'] ?? 'false') === 'true',
                'flag' => ($column['flag'] ?? 'false') === 'true',
                'raw' => $column,
            ];
        }
        $this->columns = array_column($this->requestColumns, 'data');
    }

    protected function prepareQuery()
    {
        $this->parseSelect();
        $this->applyColumnFilters();
        $this->filtersIgnored = $this->applyLegacyFilters();
        $this->ignored = $this->applyAdvancedFilter();

        $search = $this->globalSearchValue();
        if ($search !== '') {
            // recordsTotal: every row the grid's filters leave, before the global search
            $this->totalData = $this->query->getCountForPagination();
            $this->applyGlobalSearch($search);
        }
        $this->applyOrder();

        $this->countQuery = clone $this->query;
        $this->preparePage();
        $this->setTotalDataAndFiltered();
        $this->countQuery = null;

        return true;
    }

    protected function preparePage()
    {
        $query = $this->length === -1 ? $this->query : $this->query->offset($this->start)->limit($this->length);
        $this->result = $query->get();
    }

    public function prepareQueryWithOffsetAndOrderBy()
    {
        $this->preparePage();
    }

    protected function prepareQueryWithoutOffset()
    {
        $this->result = $this->query->get();
    }

    /** As the parent, from the checked paging. */
    protected function countRows($query)
    {
        if ($this->result !== null && is_countable($this->result) && $this->start === 0) {
            $rows = count($this->result);
            if ($this->length === -1 || $rows < $this->length) {
                return $rows;
            }
        }

        return $query->getCountForPagination();
    }

    private function globalSearchValue(): string
    {
        $value = app('request')->input('search.value');

        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }

    /**
     * Any searchable column matches, as datatable() searches: the same columns (searchable in the request, `_id`
     * columns without an alias left out, constants and unnamed expressions skipped) and the same LIKE pattern. One
     * bracketed group, so it ANDs with the filters. With an aggregate among them the whole group goes in HAVING, as an
     * OR can't be split between WHERE and HAVING.
     */
    protected function applyGlobalSearch(string $search): void
    {
        $searchable = $this->requestColumns
            ? array_flip(array_column(array_filter($this->requestColumns, fn ($c) => $c['searchable']), 'data'))
            : null;

        $targets = [];
        $aggregate = false;
        foreach ($this->selectedList as $column) {
            if ($column['kind'] === 'skip' || ($column['kind'] !== 'identifier' && $column['alias'] === null)) {
                continue;
            }
            if ($column['kind'] === 'identifier' && $column['alias'] === null && strpos($column['expression'], '_id')) {
                continue;
            }
            if ($searchable !== null && ! isset($searchable[$column['name']])) {
                continue;
            }
            $targets[] = $column;
            $aggregate = $aggregate || $column['kind'] === 'aggregate';
        }
        if (! $targets) {
            return;
        }

        $like = $this->likeValue($search);
        if ($aggregate) {
            $sql = implode(' OR ', array_map(fn ($c) => "{$c['having']} LIKE ?", $targets));
            $this->query->havingRaw("({$sql})", array_fill(0, count($targets), $like));

            return;
        }

        $this->query->where(function ($q) use ($targets, $like) {
            foreach ($targets as $column) {
                if ($column['kind'] === 'identifier') {
                    $q->orWhere($column['expression'], 'LIKE', $like);
                } else {
                    $q->orWhereRaw("({$column['expression']}) LIKE ?", array_merge($column['bindings'], [$like]));
                }
            }
        });
    }

    /**
     * The user's sort, on a column the client marks orderable and the query selects, goes in front of the query's own
     * order. With none: the query's own order stays first and the first orderable selected column follows it as a
     * tie-breaker (alone when the query has no order); with no orderable column, no sort is added.
     */
    protected function applyOrder(): void
    {
        $this->applyNewestFirst();
        $orders = $this->query->unions ? 'unionOrders' : 'orders';
        $own = $this->query->{$orders} ?? [];

        $order = app('request')->input('order.0');
        if (is_array($order) && is_numeric($order['column'] ?? null)) {
            $column = $this->requestColumns[(int) $order['column']] ?? null;
            $target = $column && $column['orderable'] ? $this->orderTarget($column['data']) : null;
            if ($target) {
                $direction = strtolower((string) ($order['dir'] ?? '')) === 'desc' ? 'desc' : 'asc';
                $this->query->{$orders} = array_merge([$target + ['direction' => $direction]], $own);

                return;
            }
        }

        // The first orderable column, after the query's own order: it only breaks ties, as datatable() did
        foreach ($this->requestColumns as $column) {
            if ($column['orderable'] && ($target = $this->orderTarget($column['data']))) {
                $this->query->{$orders} = array_merge($own, [$target + ['direction' => 'asc']]);

                return;
            }
        }
    }

    /** How ORDER BY names a selected column: a plain column by itself, anything else by its alias. */
    private function orderTarget(string $name): ?array
    {
        $column = $this->selected[$name] ?? null;
        if (! $column || $column['kind'] === 'skip') {
            return null;
        }
        if ($column['kind'] === 'identifier') {
            return ['column' => str_replace('`', '', $column['alias'] === null ? $column['expression'] : $column['alias'])];
        }

        return $column['alias'] === null ? null : ['column' => $column['alias']];
    }

    /**
     * Runs once with the page's rows (after the row closures, when called after addColumns()); it changes them in
     * place, for values a per-row closure would have to query one row at a time.
     */
    public function page(?Closure $callback): static
    {
        if ($callback) {
            $callback($this->result);
        }

        return $this;
    }

    public function response()
    {
        $response = parent::response();
        if ($this->ignored) {
            $response['advanced_ignored'] = $this->ignored;
        }
        if ($this->filtersIgnored) {
            $response['filters_ignored'] = $this->filtersIgnored;
        }

        return $response;
    }

    /** @return list<string> */
    public function ignoredColumns(): array
    {
        return $this->ignored;
    }
}
