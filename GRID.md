# Grid mode (`GridDatatable`)

An opt-in server-side grid for apps that need the global search, column filters and an Advance filter to **narrow
together** (AND). It sits next to `datatable()`; nothing about `datatable()` changes.

Requires PHP 8.0+ (the rest of the package keeps its own requirements). The class only loads when you use it, so
projects on older PHP that never call it are unaffected.

## Upgrading

Upgrading to 4.27 needs **no code change**. `datatable()`, `Datatable::…`, the request keys it reads (`search`,
`columns`, `order`, `filters`, `operator`, `export`, `ext`) and its JSON response are exactly as in 4.26.

Grid mode is turned on per grid, in server code; no request value can switch it on.

```php
// before
return datatable($query)->addColumns($columns)->response();

// after: one line per grid
use YS\Datatable\Grid\GridDatatable;

return GridDatatable::of($query)->addColumns($columns)->response();
```

## What changes on a grid that opts in

| | `datatable()` | `GridDatatable` |
|---|---|---|
| Global search + column search | ORed (unless `operator=and`) | always ANDed |
| User's sort | after the query's own `orderBy` | before it; the query's order breaks ties |
| `filters` | any column name | opt-in `legacyFilters: true`; selected columns only |
| `export=1` | always exports | opt-in `export: true` |
| `operator` | `and` / `or` | ignored (always AND) |
| `table.*`, multi-column `selectRaw`, expressions with `?` bindings | partly | parsed and bound |
| Column filters `eq`, `date`, `flag`, Advance filter `advanced` | — | yes |

Response: same keys (`draw`, `recordsTotal`, `recordsFiltered`, `data`), plus `advanced_ignored` and
`filters_ignored` only when the request named columns the query can't filter on.

## Options

```php
GridDatatable::of(
    $query,
    newestFirst: true,     // no sort chosen: the table's key (else id, else created_at) newest first
    export: true,          // export=1&ext=csv|xls|xlsx|json downloads through config('datatable.export')
    legacyFilters: true,   // read datatable()'s `filters` value, so an existing screen's JS keeps working
);

GridDatatable::of($query)
    ->addColumns(['total' => fn ($row) => $row->qty * $row->rate])
    ->page(fn ($rows) => /* one query for the whole page */ null)
    ->response();
```

The same options can be set before `datatable()`:
`(new GridDatatable())->newestFirst()->exportable()->legacyFilters()->datatable($query)`.

## Moving an existing jQuery DataTables screen

1. Swap `datatable($query)` for `GridDatatable::of($query, export: true, legacyFilters: true)` if the screen uses
   export or `filters`.
2. The front end needs no change: `operator=and` already matches grid mode, and `filters` / `export` work as before.
3. Check the screen: searches that used to OR now AND, and the user's sort now wins over the query's `orderBy`.

## Request reference (grid mode)

- `columns[i]`: `data`, `searchable`, `orderable`, `filterable` (defaults to `searchable`), `search[value]`
  (contains), `eq` (exact), `date` (`yyyy-mm-dd`, matched in `Y-m-d`, `d-m-Y`, `d/m/Y`, `d M Y`, `d-M-Y`), `flag`
  (yes/no column).
- `advanced`: `{join: and|or, items: [rule | {join, rules: [rule]}]}`, rule `{col, op, value}`; operators in
  `GridRules::ADVANCED_OPS`; up to 30 rules, values up to 200 characters, lists up to 100.
- `filters` (with `legacyFilters`): `{column: value}` or its JSON; value = exact, `null` = IS NULL, list = IN, list on
  a column named `*_at`, `*date*`, `*time*` = BETWEEN its first two values.

Every value from the request is a binding, and only columns the query selects are filtered or sorted.
