# Changelog

## 4.27

Added, backward compatible: no existing class, helper, config, request key or response changes.

- `YS\Datatable\Grid\GridDatatable`, an opt-in grid mode (see [GRID.md](GRID.md)): search, column filters and the
  Advance filter ANDed; the user's sort first; `table.*`, multi-column `selectRaw` and bound expressions parsed.
- Options: `newestFirst`, `export`, `legacyFilters` (datatable()'s `filters`, limited to selected columns).
- Requires PHP 8.0+ for grid mode only; tested on Laravel 9, 10, 11 and 12.
