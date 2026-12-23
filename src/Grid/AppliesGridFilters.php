<?php

namespace YS\Datatable\Grid;

/**
 * The grid's column filters and Advance filter, ANDed with the query. The SQL only ever holds the query's own select
 * expressions and constants; every value from the request is a binding.
 *
 * Per column (columns[i]): search.value (contains; on a `flag` column the word picks a side), eq (exact), date (a
 * yyyy-mm-dd day matched in any of GridRules::DATE_FORMATS). A filter on an aggregate goes in HAVING (text only).
 *
 * `advanced`: {join: and|or, items: [rule | {join, rules: [rule]}]}, rule = {col, op, value}; columns it can't filter
 * (aggregates, names the query doesn't select) are returned for `advanced_ignored`.
 */
trait AppliesGridFilters
{
    protected function applyColumnFilters(): void
    {
        foreach ($this->requestColumns as $request) {
            $column = $request['filterable'] ? ($this->selected[$request['data']] ?? null) : null;
            if (! $column || $column['kind'] === 'skip') {
                continue;
            }
            $raw = $request['raw'];

            $value = GridRules::scalar($raw['search']['value'] ?? null);
            if ($value !== '') {
                $like = '%' . GridRules::escapeLike($value) . '%';
                if ($column['kind'] === 'aggregate') {
                    $this->query->havingRaw("{$column['having']} LIKE ?", [$like]);
                } elseif ($request['flag']) {
                    $this->whereTemplate($this->query, GridRules::flagTemplate(GridRules::isTruthy($value)), $column);
                } else {
                    $this->whereTemplate($this->query, '{e} LIKE ?', $column, [$like]);
                }
            }
            if ($column['kind'] === 'aggregate') {
                continue;
            }

            $exact = GridRules::scalar($raw['eq'] ?? null);
            if ($exact !== '') {
                $this->whereTemplate($this->query, '{e} = ?', $column, [$exact]);
            }

            $day = GridRules::day(GridRules::scalar($raw['date'] ?? null));
            if ($day) {
                $likes = array_map(fn ($format) => '%' . $day->format($format) . '%', GridRules::DATE_FORMATS);
                $this->whereTemplate($this->query, '(' . implode(' OR ', array_fill(0, count($likes), '{e} LIKE ?')) . ')', $column, $likes);
            }
        }
    }

    /**
     * The whole tree sits in one where() group, so an OR never reaches past the grid's own scope.
     *
     * @return list<string> filterable columns a rule named that the query can't filter on
     */
    protected function applyAdvancedFilter(): array
    {
        $filter = app('request')->input('advanced');
        if (! is_array($filter) || ! is_array($filter['items'] ?? null)) {
            return [];
        }

        $filterable = [];
        foreach ($this->requestColumns as $request) {
            if ($request['filterable'] && $request['data'] !== '') {
                $filterable[$request['data']] = $request['flag'];
            }
        }

        $ignored = [];
        $budget = GridRules::MAX_RULES;
        $prepare = function ($rule) use ($filterable, &$ignored, &$budget): ?array {
            if ($budget <= 0 || ! is_array($rule) || ! is_string($rule['col'] ?? null) || ! array_key_exists($rule['col'], $filterable)) {
                return null;
            }
            $column = $this->selected[$rule['col']] ?? null;
            if (! $column || in_array($column['kind'], ['aggregate', 'skip'], true)) {
                $ignored[] = $rule['col'];

                return null;
            }
            $prepared = GridRules::rule($column, $rule, $filterable[$rule['col']]);
            if ($prepared) {
                $budget--;
            }

            return $prepared;
        };

        $items = [];
        foreach (array_slice($filter['items'], 0, GridRules::MAX_RULES) as $item) {
            if (is_array($item) && array_key_exists('rules', $item)) {
                $rules = array_values(array_filter(array_map($prepare, array_slice((array) $item['rules'], 0, GridRules::MAX_RULES))));
                if ($rules) {
                    $items[] = ['join' => GridRules::join($item['join'] ?? null), 'rules' => $rules];
                }
            } elseif ($rule = $prepare($item)) {
                $items[] = $rule;
            }
        }

        if ($items) {
            $join = GridRules::join($filter['join'] ?? null);
            $this->query->where(function ($query) use ($items, $join) {
                foreach ($items as $item) {
                    $query->where(function ($w) use ($item) {
                        if (! isset($item['rules'])) {
                            $this->whereRule($w, $item);

                            return;
                        }
                        foreach ($item['rules'] as $rule) {
                            $w->where(fn ($r) => $this->whereRule($r, $rule), null, null, $item['join']);
                        }
                    }, null, null, $join);
                }
            });
        }

        return array_values(array_unique($ignored));
    }

    /** One checked rule as bound SQL. */
    private function whereRule($query, array $rule): void
    {
        ['column' => $column, 'op' => $op, 'values' => $v] = $rule;

        // A yes/no column: the chosen words are the shown ones, so each stands for a side
        if ($rule['flag'] && in_array($op, ['is', 'is_not', 'any', 'none'], true)) {
            $negate = $op === 'is_not' || $op === 'none';
            $sides = array_values(array_unique(array_map(fn ($value) => GridRules::isTruthy($value), $v)));
            if (count($sides) === 2) {
                // Both sides picked: every row, or (negated) none
                $query->whereRaw($negate ? '1 = 0' : '1 = 1');
            } else {
                $this->whereTemplate($query, GridRules::flagTemplate($negate ? ! $sides[0] : $sides[0]), $column);
            }

            return;
        }

        if (isset(GridRules::NUMBER_OPS[$op])) {
            // Blank cells are NULL, not 0; figures shown with thousands commas still compare as numbers
            $n = "CAST(NULLIF(REPLACE(TRIM({e}), ',', ''), '') AS DECIMAL(20,4))";
            if ($op === 'between') {
                sort($v, SORT_NUMERIC);
                $this->whereTemplate($query, "{$n} BETWEEN ? AND ?", $column, $v);
            } else {
                $this->whereTemplate($query, "{$n} " . GridRules::NUMBER_OPS[$op] . ' ?', $column, $v);
            }

            return;
        }

        if (isset(GridRules::DATE_OPS[$op])) {
            $parts = array_map(fn ($f) => "STR_TO_DATE({e}, '{$f}')", GridRules::SQL_DATE_FORMATS);
            $d = 'COALESCE(' . implode(', ', $parts) . ', DATE({e}))';
            if ($op === 'date_between') {
                sort($v);
                $this->whereTemplate($query, "{$d} BETWEEN ? AND ?", $column, $v);
            } else {
                $this->whereTemplate($query, "{$d} " . GridRules::DATE_OPS[$op] . ' ?', $column, $v);
            }

            return;
        }

        $like = fn (string $s) => GridRules::escapeLike($s);
        $marks = implode(', ', array_fill(0, count($v), '?'));
        [$template, $values] = match ($op) {
            'contains' => ['{e} LIKE ?', ['%' . $like($v[0]) . '%']],
            'not_contains' => ["COALESCE({e}, '') NOT LIKE ?", ['%' . $like($v[0]) . '%']],
            'starts' => ['{e} LIKE ?', [$like($v[0]) . '%']],
            'ends' => ['{e} LIKE ?', ['%' . $like($v[0])]],
            'is' => ['{e} = ?', $v],
            'is_not' => ["COALESCE({e}, '') <> ?", $v],
            'any' => ["{e} IN ({$marks})", $v],
            'none' => ["COALESCE({e}, '') NOT IN ({$marks})", $v],
            'empty' => ["COALESCE(CAST({e} AS CHAR), '') = ''", []],
            'not_empty' => ["COALESCE(CAST({e} AS CHAR), '') <> ''", []],
        };
        $this->whereTemplate($query, $template, $column, $values);
    }

    /**
     * whereRaw() of a template: each {e} becomes the column's SQL (an expression bracketed, with its own bindings),
     * each ? the next value, bindings in the order they appear.
     */
    private function whereTemplate($query, string $template, array $column, array $values = []): void
    {
        $raw = $column['kind'] !== 'identifier';
        $expression = $raw ? "({$column['expression']})" : $column['expression'];

        $sql = '';
        $bindings = [];
        $next = 0;
        foreach (preg_split('/(\{e\}|\?)/', $template, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece) {
            if ($piece === '{e}') {
                $sql .= $expression;
                if ($raw) {
                    array_push($bindings, ...$column['bindings']);
                }
            } elseif ($piece === '?') {
                $sql .= '?';
                $bindings[] = $values[$next++];
            } else {
                $sql .= $piece;
            }
        }
        $query->whereRaw($sql, $bindings);
    }
}
