<?php

namespace YS\Datatable\Grid;

use Illuminate\Database\Query\Expression;

/**
 * One reading of the query's select list for every grid feature (filters, search, sort): each column's name, SQL,
 * kind (identifier / raw / aggregate / skip, from describeColumn()) and the ? bindings it carries.
 */
trait ParsesGridSelect
{
    /** @var array<string, array> column name the request uses => column; the last one wins, as in the row */
    protected array $selected = [];

    /** @var list<array> every select column in order, named or not */
    protected array $selectedList = [];

    /** @var array<string, list<string>> "schema.table" => its column names, for this request */
    private array $tableColumns = [];

    protected function parseSelect(): void
    {
        $this->selected = [];
        $this->selectedList = [];
        $this->expandStars();

        // Select bindings are stored in column order; each column takes as many as it has placeholders
        $bindings = array_values($this->query->bindings['select'] ?? []);
        $offset = 0;
        foreach ($this->query->columns ?? [] as $column) {
            if (! is_object($column)) {
                $this->addSelected((string) $column, [], false);
                continue;
            }
            foreach ($this->splitSelect((string) $column->getValue($this->query->grammar)) as $part) {
                $count = substr_count($this->maskSql($part, true), '?');
                $this->addSelected($part, array_slice($bindings, $offset, $count), true);
                $offset += $count;
            }
        }
    }

    private function addSelected(string $sql, array $bindings, bool $raw): void
    {
        $sql = trim($sql);
        if ($sql === '') {
            return;
        }
        // A star that couldn't be expanded names no column
        if ($sql === '*' || substr($sql, -2) === '.*') {
            $this->selectedList[] = ['expression' => $sql, 'alias' => null, 'name' => $sql, 'kind' => 'skip', 'having' => '', 'bindings' => []];

            return;
        }

        $expression = $raw && (strpos($sql, '(') !== false || stripos($sql, 'case') !== false) ? new Expression($sql) : $sql;
        $column = $this->describeColumn($expression);
        $column['bindings'] = $bindings;
        $this->selectedList[] = $column;

        // An expression without an alias has no name a request can use
        if ($column['kind'] === 'identifier' || $column['alias'] !== null) {
            $this->selected[$column['name']] = $column;
        }
    }

    /** A selectRaw's SQL split on its top-level commas (not inside brackets or quoted strings). */
    private function splitSelect(string $sql): array
    {
        $masked = $this->maskSql($sql);
        $parts = [];
        $start = 0;
        $length = strlen($sql);
        for ($i = 0; $i <= $length; $i++) {
            if ($i === $length || $masked[$i] === ',') {
                $parts[] = substr($sql, $start, $i - $start);
                $start = $i + 1;
            }
        }

        return $parts;
    }

    /**
     * `*` and `table.*` replaced by the table's columns, as datatable() does (same `datatable.skip` list, expanded
     * columns after the others), but reading the table's own schema and resolving aliases. A star whose table can't
     * be listed (a derived table, a view elsewhere) stays as it is, so the select still runs.
     */
    private function expandStars(): void
    {
        $columns = $this->query->columns;
        $skip = config('datatable.skip') ?? [];

        if (empty($columns) || $columns[0] === '*') {
            $table = is_string($this->query->from) ? $this->tableOf($this->query->from) : null;
            $listed = $table ? array_values(array_diff($this->columnsOf($table), $skip)) : [];
            if ($listed) {
                $this->query->columns = $listed;
            }

            return;
        }

        $kept = [];
        $added = [];
        foreach ($columns as $column) {
            if (is_string($column) && substr($column, -2) === '.*') {
                $prefix = substr($column, 0, -2);
                $table = $this->aliases()[str_replace('`', '', $prefix)] ?? null;
                $listed = $table ? array_values(array_diff($this->columnsOf($table), $skip)) : [];
                if ($listed) {
                    foreach ($listed as $name) {
                        $added[] = str_replace('`', '', $prefix) . '.' . $name;
                    }
                    continue;
                }
            }
            $kept[] = $column;
        }
        if ($added) {
            $this->query->columns = array_merge($kept, $added);
        }
    }

    /** @return array<string, string> name a select uses for a table (alias or table) => "schema.table" or "table" */
    private function aliases(): array
    {
        $sources = is_string($this->query->from) ? [$this->query->from] : [];
        foreach ($this->query->joins ?? [] as $join) {
            if (is_string($join->table)) {
                $sources[] = $join->table;
            }
        }

        $map = [];
        foreach ($sources as $source) {
            $parts = preg_split('/\s+as\s+/i', trim(str_replace('`', '', $source)));
            $table = $parts[0];
            $name = $parts[1] ?? $table;
            $map[$name] = $table;
            // "schema.table" without an alias is referred to by its table name too
            if (! isset($parts[1]) && strpos($table, '.') !== false) {
                $map[substr($table, strrpos($table, '.') + 1)] = $table;
            }
        }

        return $map;
    }

    /** "schema.table" or "table" of a from clause, alias dropped. */
    private function tableOf(string $from): string
    {
        return preg_split('/\s+as\s+/i', trim(str_replace('`', '', $from)))[0];
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        if (strpos($table, '.') !== false) {
            [$schema, $name] = explode('.', $table, 2);
        } else {
            [$schema, $name] = [$this->query->getConnection()->getDatabaseName(), $table];
        }
        $key = "{$schema}.{$name}";
        if (! isset($this->tableColumns[$key])) {
            try {
                $rows = $this->query->getConnection()->select(
                    'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ? ORDER BY ORDINAL_POSITION',
                    [$name, $schema]
                );
            } catch (\Throwable $e) {
                // No information_schema (SQLite): the star stays as written
                $rows = [];
            }
            $this->tableColumns[$key] = array_map(fn ($row) => $row->COLUMN_NAME, $rows);
        }

        return $this->tableColumns[$key];
    }
}
