# Changelog

## 4.27

Added, backward compatible: with the defaults nothing changes.

- `request_filters` (config, default `true`): when `false`, a request's `filters` (where conditions on any column
  name it sends) are ignored.
- `request_export` (config, default `true`): when `false`, a request's `export=1` (download every row through the
  export drivers) is ignored and the request gets the normal datatable answer.
- Both can also be set with `DATATABLE_REQUEST_FILTERS` / `DATATABLE_REQUEST_EXPORT`.
- Column search operators: `columns[i][search][op]` = `contains` (default, as before), `not_contains`, `is`, `is_not`,
  `starts`, `ends`, `empty`, `not_empty` (the last two need no value), joined by `operator=and|or` as before. Left out
  or unknown: contains, so a plain DataTables request is unchanged.
- A select expression with its own `?` bindings is left out of the search instead of failing with SQLSTATE HY093.

The grid mode (`YS\Datatable\Grid\GridDatatable`) added on this branch before release was removed again: an app's
grids use the plain `datatable()` (search, column search with `operator=and|or`, order, paging).

Upgrading: no code change is needed. Only a subclass that overrides the protected `setWhereColumn()` must add the new
last parameter, or PHP stops with "Declaration ... must be compatible":

```php
protected function setWhereColumn($columnName, $search, $globalSearch = true, $op = 'contains')
```
