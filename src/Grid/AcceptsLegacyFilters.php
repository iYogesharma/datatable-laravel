<?php

namespace YS\Datatable\Grid;

/**
 * Opt-in (legacyFilters()): the `filters` request value datatable() reads, so a screen moved to grid mode keeps its
 * JS: {column: value} (an array or its JSON). A value is an exact match, null is IS NULL, a list is IN, and a list on a column named like a
 * date (_at, date, time) is BETWEEN its first two values, as datatable() does. Unlike datatable(), a key must name a
 * column the query selects (its name, alias or table.column) and the request doesn't mark `filterable: false`, so a
 * request can't filter on columns the grid doesn't show; any other key is returned for `filters_ignored`. Off, `filters`
 * is ignored.
 */
trait AcceptsLegacyFilters
{
    protected bool $legacyFilters = false;

    public function legacyFilters(bool $on = true): static
    {
        $this->legacyFilters = $on;

        return $this;
    }

    /** @return list<string> keys the query can't filter on */
    protected function applyLegacyFilters(): array
    {
        if (! $this->legacyFilters) {
            return [];
        }
        $filters = app('request')->input('filters');
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
        }
        if (! is_array($filters) || ! $filters) {
            return [];
        }

        $ignored = [];
        foreach (array_slice($filters, 0, GridRules::MAX_RULES, true) as $key => $value) {
            $key = (string) $key;
            $column = $this->legacyFilterColumn($key);
            if (! $column || ! $this->applyLegacyFilter($column, $key, $value)) {
                $ignored[] = $key;
            }
        }

        return $ignored;
    }

    /** False when the value can't be used (nested lists, too long, a range without two ends). */
    private function applyLegacyFilter(array $column, string $key, $value): bool
    {
        if ($value === null) {
            return $this->whereLegacy($column, '{e} IS NULL', []);
        }
        if (! is_array($value)) {
            $value = $this->legacyValue($value);

            return $value !== null && $this->whereLegacy($column, '{e} = ?', [$value]);
        }

        $values = array_map(fn ($v) => $this->legacyValue($v), array_values($value));
        if (! $values) {
            return true; // datatable() skips an empty list
        }
        if (count($values) > GridRules::MAX_LIST || in_array(null, $values, true)) {
            return false;
        }
        if (preg_match('/_at|date|time/', $key)) {
            return count($values) >= 2 && $this->whereLegacy($column, '{e} BETWEEN ? AND ?', array_slice($values, 0, 2));
        }

        return $this->whereLegacy($column, '{e} IN (' . implode(', ', array_fill(0, count($values), '?')) . ')', $values);
    }

    /** @return string|int|float|null null when it isn't a usable scalar */
    private function legacyValue($value)
    {
        if (is_bool($value)) {
            return (int) $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return is_string($value) && mb_strlen($value) <= GridRules::MAX_VALUE ? $value : null;
    }

    private function whereLegacy(array $column, string $template, array $values): bool
    {
        if ($column['kind'] === 'aggregate') {
            // Only an aliased aggregate has a name, so its HAVING form is the bare alias with no bindings of its own
            $this->query->havingRaw(str_replace('{e}', $column['having'], $template), $values);

            return true;
        }
        $this->whereTemplate($this->query, $template, $column, $values);

        return true;
    }

    /** The selected column a key names: its name or alias, or a selected table.column written out in full. */
    private function legacyFilterColumn(string $key): ?array
    {
        $column = $this->selected[$key] ?? null;
        if (! $column) {
            foreach ($this->selectedList as $candidate) {
                if ($candidate['kind'] === 'identifier' && str_replace('`', '', $candidate['expression']) === $key) {
                    $column = $candidate;
                    break;
                }
            }
        }

        if (! $column || $column['kind'] === 'skip') {
            return null;
        }
        // A column the client sends as not filterable stays so here too
        foreach ($this->requestColumns as $request) {
            if (array_key_exists('filterable', $request['raw']) && $request['raw']['filterable'] !== 'true'
                && ($this->selected[$request['data']] ?? null) === $column) {
                return null;
            }
        }

        return $column;
    }
}
