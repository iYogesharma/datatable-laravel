<?php

namespace YS\Datatable\Grid;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Opt-in "newest first" (GridDatatable::of($query, newestFirst: true)): with no sort in the request, the base table's
 * key (else `id`, else `created_at`), highest first, goes in front of the query's own order, which then only breaks
 * ties. A grouped query orders by the group's newest key (MAX, valid under ONLY_FULL_GROUP_BY). Union queries, a
 * from that isn't a table name and tables with none of those columns keep their own order.
 */
trait OrdersNewestFirst
{
    protected bool $newestFirst = false;

    /** The model's key name when the source is an Eloquent builder. */
    protected ?string $modelKey = null;

    public function newestFirst(bool $on = true): static
    {
        $this->newestFirst = $on;

        return $this;
    }

    /** @param Builder|EloquentBuilder $source */
    protected function rememberModelKey($source): void
    {
        $key = $source instanceof EloquentBuilder ? $source->getModel()->getKeyName() : null;
        $this->modelKey = is_string($key) ? $key : null;
    }

    protected function applyNewestFirst(): void
    {
        $query = $this->query;
        if (! $this->newestFirst || app('request')->filled('order.0.column')
            || ! empty($query->unions) || ! is_string($query->from)) {
            return;
        }
        // "table as alias" orders by the alias; "db.table" names its own schema
        $parts = preg_split('/\s+as\s+/i', trim($query->from));
        $table = end($parts);
        $name = explode('.', str_replace('`', '', $parts[0]));

        try {
            $connection = $query->getConnection();
            $schema = count($name) > 1 ? $name[0] : $connection->getDatabaseName();
            $candidates = array_values(array_unique(array_filter([$this->modelKey, 'id', 'created_at'])));
            $column = $this->newestColumn($schema, end($name), $candidates);
            if (! $column) {
                return;
            }
            $qualified = $query->getGrammar()->wrap("{$table}.{$column}");
            $newest = empty($query->groups)
                ? ['column' => "{$table}.{$column}", 'direction' => 'desc']
                : ['type' => 'Raw', 'sql' => "MAX({$qualified}) desc"];
            $query->orders = array_merge([$newest], $query->orders ?? []);
        } catch (\Throwable $e) {
            // Unknown table shape: keep the query's own order
        }
    }

    /**
     * The first candidate the table really has (some models read a view with no id), or ''. A table's columns don't
     * change between requests, so information_schema is asked once a day per table.
     *
     * @param list<string> $candidates
     */
    protected function newestColumn(string $schema, string $table, array $candidates): string
    {
        $connection = $this->query->getConnection();

        return Cache::remember(
            'datatable_grid_newest_' . md5("{$schema}.{$table}|" . implode(',', $candidates)),
            now()->addDay(),
            function () use ($connection, $schema, $table, $candidates) {
                foreach ($candidates as $candidate) {
                    $has = $connection->selectOne(
                        'select 1 as found from information_schema.columns where table_schema = ? and table_name = ? and column_name = ? limit 1',
                        [$schema, $table, $candidate]
                    );
                    if ($has) {
                        return $candidate;
                    }
                }

                return '';
            }
        );
    }
}
