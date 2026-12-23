<?php

namespace YS\Datatable\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use YS\Datatable\DatatableExportHandler;
use YS\Datatable\Grid\GridDatatable;

/** Grid mode (GridDatatable) rule by rule, and datatable() left as it was. */
class GridDatatableTest extends TestCase
{
    /** id, sku, name, active, qty, made (text date, as many grids return it), grp */
    private const ROWS = [
        [1, 'AB-1', 'First box', 1, 5, '01-12-2026', 'x'],
        [2, 'AB-2', 'Second box', 0, 7, '02-12-2026', 'x'],
        [3, 'CD-3', 'Third box', 1, 9, '03-12-2026', 'y'],
        [4, 'CD-4', 'Fourth crate', null, 11, '04-12-2026', 'y'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $schema = $this->app['db']->connection()->getSchemaBuilder();
        $schema->create('items', function (Blueprint $table) {
            $table->integer('id');
            $table->string('sku');
            $table->string('name');
            $table->integer('active')->nullable();
            $table->integer('qty');
            $table->string('made');
            $table->string('grp');
        });
        foreach (self::ROWS as [$id, $sku, $name, $active, $qty, $made, $grp]) {
            DB::table('items')->insert(compact('id', 'sku', 'name', 'active', 'qty', 'made', 'grp'));
        }

        // MySQL's STR_TO_DATE for the date operators, on SQLite
        DB::connection()->getPdo()->sqliteCreateFunction('STR_TO_DATE', function ($value, $format) {
            $php = strtr((string) $format, ['%d' => 'd', '%m' => 'm', '%Y' => 'Y', '%b' => 'M']);
            $day = \DateTimeImmutable::createFromFormat('!' . $php, (string) $value);

            return $day && $day->format($php) === (string) $value ? $day->format('Y-m-d') : null;
        }, 2);
    }

    private function items()
    {
        return DB::table('items')->select(['items.id', 'items.sku', 'items.name', 'items.active', 'items.qty', 'items.made']);
    }

    /**
     * Request columns from name => options (filter, eq, date, flag, searchable, filterable, orderable).
     *
     * @param array<string, array> $columns
     */
    private function send(array $columns, array $input = []): void
    {
        $sent = [];
        foreach ($columns as $name => $c) {
            $column = [
                'data' => $name, 'name' => $name,
                'searchable' => ($c['searchable'] ?? true) ? 'true' : 'false',
                'orderable' => ($c['orderable'] ?? true) ? 'true' : 'false',
                'search' => ['value' => $c['filter'] ?? '', 'regex' => 'false'],
            ];
            if (array_key_exists('filterable', $c)) {
                $column['filterable'] = $c['filterable'] ? 'true' : 'false';
            }
            foreach (['eq', 'date', 'flag'] as $key) {
                if (isset($c[$key])) {
                    $column[$key] = $c[$key] === true ? 'true' : $c[$key];
                }
            }
            $sent[] = $column;
        }
        $this->app->instance('request', Request::create('/grid', 'POST', $input + [
            'draw' => 1, 'start' => 0, 'length' => 50, 'columns' => $sent, 'order' => [],
            'search' => ['value' => '', 'regex' => 'false'],
        ]));
    }

    private function grid($query, array $columns, array $input = [], bool $legacy = false): array
    {
        $this->send($columns, $input);

        // the grid adds its conditions to the builder it is given: a clone keeps each call separate
        return GridDatatable::of(clone $query, legacyFilters: $legacy)->response();
    }

    /** skus() with legacyFilters on. */
    private function legacy($query, array $columns, array $input = []): array
    {
        return collect($this->grid($query, $columns, $input, true)['data'])->pluck('sku')->all();
    }

    private function skus($query, array $columns, array $input = []): array
    {
        return collect($this->grid($query, $columns, $input)['data'])->pluck('sku')->all();
    }

    private const PLAIN = ['id' => [], 'sku' => [], 'name' => [], 'active' => [], 'qty' => [], 'made' => []];

    private function search(string $value): array
    {
        return ['search' => ['value' => $value, 'regex' => 'false']];
    }

    private function sortBy(int $column, string $dir = 'asc'): array
    {
        return ['order' => [['column' => $column, 'dir' => $dir]]];
    }

    /** Sort on a column by name, wherever it sits in $columns. */
    private function sortOn(array $columns, string $name, string $dir = 'asc'): array
    {
        return $this->sortBy(array_search($name, array_keys($columns), true), $dir);
    }

    // Search

    public function test_global_search_is_anded_with_a_column_filter()
    {
        $columns = ['sku' => ['filter' => 'AB']] + self::PLAIN;

        $this->assertSame(['AB-1'], $this->skus($this->items(), $columns, $this->search('First') + $this->sortBy(0)));
        $this->assertSame([], $this->skus($this->items(), ['sku' => ['filter' => 'CD']] + self::PLAIN, $this->search('First')));
    }

    public function test_two_column_filters_are_anded()
    {
        $columns = ['sku' => ['filter' => 'AB'], 'name' => ['filter' => 'Second']] + self::PLAIN;

        $this->assertSame(['AB-2'], $this->skus($this->items(), $columns));
    }

    public function test_global_search_matches_any_searchable_column_only()
    {
        $this->assertSame(['CD-4'], $this->skus($this->items(), self::PLAIN, $this->search('crate')));
        $columns = ['name' => ['searchable' => false]] + self::PLAIN;
        $this->assertSame([], $this->skus($this->items(), $columns, $this->search('crate')));
    }

    public function test_records_total_is_before_the_search_and_filtered_after()
    {
        $answer = $this->grid($this->items(), ['sku' => ['filter' => 'AB']] + self::PLAIN, $this->search('First'));

        $this->assertSame(2, $answer['recordsTotal']);
        $this->assertSame(1, $answer['recordsFiltered']);
    }

    // Filters

    public function test_text_filter_contains_and_eq_matches_exactly()
    {
        $this->assertSame(['AB-1', 'AB-2'], $this->skus($this->items(), ['sku' => ['filter' => 'ab']] + self::PLAIN, $this->sortBy(0)));
        $this->assertSame(['AB-2'], $this->skus($this->items(), ['sku' => ['eq' => 'AB-2']] + self::PLAIN));
        $this->assertSame([], $this->skus($this->items(), ['sku' => ['eq' => 'AB']] + self::PLAIN));
    }

    public function test_date_filter_matches_a_day_written_as_text()
    {
        $this->assertSame(['AB-2'], $this->skus($this->items(), ['made' => ['date' => '2026-12-02']] + self::PLAIN));
        // Not a real day: ignored
        $this->assertCount(4, $this->skus($this->items(), ['made' => ['date' => '2026-02-31']] + self::PLAIN));
    }

    public function test_flag_filter_picks_a_side_and_null_is_the_false_side()
    {
        $yes = ['active' => ['filter' => 'Yes', 'flag' => true]] + self::PLAIN;
        $no = ['active' => ['filter' => 'Inactive', 'flag' => true]] + self::PLAIN;
        $this->assertSame(['AB-1', 'CD-3'], $this->skus($this->items(), $yes, $this->sortOn($yes, 'sku')));
        $this->assertSame(['AB-2', 'CD-4'], $this->skus($this->items(), $no, $this->sortOn($no, 'sku')));
    }

    public function test_only_filterable_selected_columns_are_filtered()
    {
        // filterable false: ignored, even though searchable
        $this->assertCount(4, $this->skus($this->items(), ['sku' => ['filter' => 'AB', 'filterable' => false]] + self::PLAIN));
        // filterable missing: searchable decides
        $this->assertCount(4, $this->skus($this->items(), ['sku' => ['filter' => 'AB', 'searchable' => false]] + self::PLAIN));
        // filterable true wins over searchable false
        $this->assertCount(2, $this->skus($this->items(), ['sku' => ['filter' => 'AB', 'searchable' => false, 'filterable' => true]] + self::PLAIN));
        // a name the query doesn't select is ignored, never used as SQL
        $this->assertCount(4, $this->skus($this->items(), ['grp' => ['filter' => 'x'], 'sku' => []]));
    }

    public function test_filter_values_are_bindings()
    {
        $this->assertSame([], $this->skus($this->items(), ['sku' => ['filter' => "' OR 1=1 --"], 'name' => ['eq' => "x' OR '1'='1"]] + self::PLAIN));
        $this->assertCount(4, DB::table('items')->get());
    }

    public function test_advanced_filter_rules_and_groups()
    {
        $advanced = fn (array $tree) => ['advanced' => $tree] + $this->sortBy(0);

        $this->assertSame(['AB-1', 'CD-3'], $this->skus($this->items(), self::PLAIN, $advanced(['join' => 'or', 'items' => [
            ['col' => 'name', 'op' => 'starts', 'value' => 'First'],
            ['col' => 'name', 'op' => 'ends', 'value' => 'rd box'],
        ]])));
        $this->assertSame(['AB-2', 'CD-3'], $this->skus($this->items(), self::PLAIN, $advanced(['join' => 'and', 'items' => [
            ['col' => 'qty', 'op' => 'between', 'value' => ['10', '6']],
        ]])));
        $this->assertSame(['CD-3', 'CD-4'], $this->skus($this->items(), self::PLAIN, $advanced(['join' => 'and', 'items' => [
            ['col' => 'made', 'op' => 'after', 'value' => '2026-12-02'],
        ]])));
        // A group: sku AB AND (qty 5 OR qty 9)
        $this->assertSame(['AB-1'], $this->skus($this->items(), self::PLAIN, $advanced(['join' => 'and', 'items' => [
            ['col' => 'sku', 'op' => 'contains', 'value' => 'AB'],
            ['join' => 'or', 'rules' => [['col' => 'qty', 'op' => 'eq', 'value' => '5'], ['col' => 'qty', 'op' => 'eq', 'value' => '9']]],
        ]])));
        $flag = ['active' => ['flag' => true]] + self::PLAIN;
        $this->assertSame(['CD-4'], $this->skus($this->items(), $flag, $advanced(['join' => 'and', 'items' => [
            ['col' => 'active', 'op' => 'empty'],
        ]])));
        $this->assertSame(['AB-2', 'CD-4'], $this->skus($this->items(), $flag, ['advanced' => ['join' => 'and', 'items' => [
            ['col' => 'active', 'op' => 'is', 'value' => 'Inactive'],
        ]]] + $this->sortOn($flag, 'sku')));
    }

    public function test_advanced_filter_limits()
    {
        $one = fn (array $rule) => count($this->skus($this->items(), self::PLAIN, ['advanced' => ['join' => 'and', 'items' => [$rule]]]));

        // too long, too many values, not a number, not a day, unknown operator: the rule is dropped
        $this->assertSame(4, $one(['col' => 'sku', 'op' => 'contains', 'value' => str_repeat('A', 201)]));
        $this->assertSame(4, $one(['col' => 'sku', 'op' => 'any', 'value' => array_fill(0, 101, 'AB-1')]));
        $this->assertSame(4, $one(['col' => 'qty', 'op' => 'gt', 'value' => '5 OR 1=1']));
        $this->assertSame(4, $one(['col' => 'made', 'op' => 'on', 'value' => '2026-13-01']));
        $this->assertSame(4, $one(['col' => 'sku', 'op' => 'drop', 'value' => 'x']));
        // at most MAX_RULES rules: 31 "contains AB" plus a 31st that would empty the grid
        $rules = array_fill(0, 30, ['col' => 'sku', 'op' => 'contains', 'value' => 'AB']);
        $rules[] = ['col' => 'sku', 'op' => 'contains', 'value' => 'ZZ'];
        $this->assertCount(2, $this->skus($this->items(), self::PLAIN, ['advanced' => ['join' => 'and', 'items' => $rules]]));
    }

    public function test_advanced_filter_reports_columns_it_cannot_filter()
    {
        $query = DB::table('items')->select('items.grp')->selectRaw('SUM(items.qty) as total')->groupBy('items.grp');
        $answer = $this->grid($query, ['grp' => [], 'total' => []], ['advanced' => ['join' => 'and', 'items' => [
            ['col' => 'total', 'op' => 'gt', 'value' => '1'],
        ]]]);

        $this->assertSame(['total'], $answer['advanced_ignored']);
        $this->assertCount(2, $answer['data']);
        $this->assertArrayNotHasKey('advanced_ignored', $this->grid($this->items(), self::PLAIN));
    }

    // Parser

    public function test_a_star_that_cannot_be_listed_still_runs()
    {
        // No information_schema here, as for a derived table on MySQL: the star stays and the select runs
        $query = DB::table('items')->select('items.*');
        $answer = $this->grid($query, ['sku' => ['filter' => 'AB']] + self::PLAIN);

        $this->assertCount(4, $answer['data']);
    }

    public function test_second_column_of_a_multi_column_select_raw()
    {
        $query = DB::table('items')->selectRaw('items.sku as sku, items.name as name');

        $this->assertSame(['AB-2'], $this->skus($query, ['sku' => [], 'name' => ['filter' => 'Second']]));
    }

    public function test_an_aggregate_hides_no_other_column_and_is_filtered_in_having()
    {
        $query = DB::table('items')->selectRaw('items.grp, MIN(items.sku) as sku, SUM(items.qty) as total')->groupBy('items.grp');

        $this->assertSame(['AB-1'], $this->skus($query, ['grp' => ['filter' => 'x'], 'sku' => [], 'total' => []]));
        $this->assertSame(['CD-3'], $this->skus($query, ['grp' => [], 'sku' => [], 'total' => ['filter' => '20']]));
        $this->assertSame([], $this->skus($query, ['grp' => ['filter' => 'x'], 'sku' => [], 'total' => ['filter' => '20']]));
    }

    public function test_an_expression_with_a_binding_is_filtered_and_searched()
    {
        $query = DB::table('items')->select('items.sku')->selectRaw("CASE WHEN items.qty > ? THEN 'big' ELSE 'small' END as size", [8]);

        $this->assertSame(['CD-3', 'CD-4'], $this->skus($query, ['sku' => [], 'size' => ['filter' => 'big']], $this->sortBy(0)));
        $this->assertSame(['AB-1', 'AB-2'], $this->skus($query, ['sku' => [], 'size' => []], $this->search('small') + $this->sortBy(0)));
        $this->assertSame(['CD-4'], $this->skus($query, ['sku' => ['filter' => '4'], 'size' => ['eq' => 'big']]));
    }

    public function test_a_subquery_holding_an_aggregate_is_a_plain_expression()
    {
        $query = DB::table('items')->select('items.sku')
            ->selectRaw('(SELECT COUNT(*) FROM items i2 WHERE i2.grp = items.grp AND i2.qty > ?) as bigger', [6]);

        // SQLite won't compare the count with the text '2' (=), so the text filter stands in for eq here
        $this->assertSame(['CD-3', 'CD-4'], $this->skus($query, ['sku' => [], 'bigger' => ['filter' => '2']], $this->sortBy(0)));
    }

    // Sort

    public function test_the_users_sort_goes_before_the_querys_own_order()
    {
        $query = $this->items()->orderByDesc('items.id');

        $this->assertSame(['AB-1', 'CD-4', 'AB-2', 'CD-3'], $this->skus($query, self::PLAIN, $this->sortBy(2)));
        $this->assertSame(['CD-3', 'AB-2', 'CD-4', 'AB-1'], $this->skus($query, self::PLAIN, $this->sortBy(2, 'desc')));
    }

    public function test_without_a_sort_the_querys_own_order_stays_first_and_the_first_orderable_column_breaks_ties()
    {
        $this->assertSame(['CD-4', 'CD-3', 'AB-2', 'AB-1'], $this->skus($this->items()->orderByDesc('items.id'), ['sku' => [], 'name' => []]));
        // grp ties: x (AB-1, AB-2), y (CD-3, CD-4); name breaks them
        $this->assertSame(['CD-4', 'CD-3', 'AB-1', 'AB-2'], $this->skus($this->items()->orderByDesc('items.grp'), ['name' => [], 'sku' => []]));

        $this->send(['sku' => [], 'name' => []]);
        $orders = GridDatatable::of($this->items()->orderByDesc('items.id'))->getQuery()->orders;
        $this->assertSame(['items.id', 'items.sku'], array_column($orders, 'column'));
        $this->assertSame(['desc', 'asc'], array_column($orders, 'direction'));
    }

    public function test_without_any_order_the_first_orderable_column_sorts()
    {
        $columns = ['action' => ['orderable' => false, 'searchable' => false], 'name' => [], 'sku' => []];

        $this->assertSame(['AB-1', 'CD-4', 'AB-2', 'CD-3'], $this->skus($this->items(), $columns));
    }

    public function test_no_orderable_column_adds_no_sort()
    {
        $columns = ['action' => ['orderable' => false, 'searchable' => false], 'sku' => ['orderable' => false]];

        $this->assertCount(4, $this->skus($this->items(), $columns));
        $this->send($columns);
        $this->assertEmpty(GridDatatable::of($this->items())->getQuery()->orders);
    }

    public function test_a_sort_on_an_unsortable_column_is_ignored()
    {
        $query = $this->items()->orderByDesc('items.id');
        $columns = ['action' => ['orderable' => true], 'sku' => ['orderable' => false]] + self::PLAIN;

        // not a selected column, not orderable, out of range, a junk direction
        $this->assertSame('CD-4', $this->skus($query, $columns, $this->sortBy(0))[0]);
        $this->assertSame('CD-4', $this->skus($query, $columns, $this->sortBy(1))[0]);
        $this->assertSame('CD-4', $this->skus($query, $columns, $this->sortBy(99))[0]);
        $this->assertSame('AB-1', $this->skus($this->items(), self::PLAIN, ['order' => [['column' => 1, 'dir' => 'desc; drop table items']]])[0]);
    }

    // Newest first (opt-in)

    /** A grid whose table lookup answers `id` without information_schema (SQLite has none). */
    private function newest($query, array $columns, array $input = [], string $column = 'id'): array
    {
        $this->send($columns, $input);
        $grid = new class extends GridDatatable {
            public static string $column = 'id';

            protected function newestColumn(string $schema, string $table, array $candidates): string
            {
                return in_array(self::$column, $candidates, true) ? self::$column : '';
            }
        };
        $grid::$column = $column;

        return $grid->newestFirst()->datatable(clone $query)->response();
    }

    public function test_newest_first_is_off_unless_asked()
    {
        $this->assertSame(['AB-1', 'AB-2', 'CD-3', 'CD-4'], $this->skus($this->items(), ['sku' => [], 'name' => []]));
        $this->send(['sku' => [], 'name' => []]);
        $this->assertSame(['AB-1', 'AB-2', 'CD-3', 'CD-4'], collect(GridDatatable::of($this->items(), false)->response()['data'])->pluck('sku')->all());
    }

    public function test_newest_first_goes_before_the_querys_own_order()
    {
        $answer = $this->newest($this->items()->orderBy('items.grp'), ['sku' => [], 'name' => []]);

        $this->assertSame(['CD-4', 'CD-3', 'AB-2', 'AB-1'], collect($answer['data'])->pluck('sku')->all());
    }

    public function test_newest_first_steps_aside_for_the_users_sort()
    {
        $answer = $this->newest($this->items(), ['sku' => [], 'name' => []], $this->sortBy(1));

        $this->assertSame(['AB-1', 'CD-4', 'AB-2', 'CD-3'], collect($answer['data'])->pluck('sku')->all());
    }

    public function test_newest_first_on_a_grouped_query_uses_the_groups_newest_key()
    {
        $query = DB::table('items')->select('items.grp')->selectRaw('COUNT(*) as n')->groupBy('items.grp');
        $answer = $this->newest($query, ['grp' => [], 'n' => []]);

        $this->assertSame(['y', 'x'], collect($answer['data'])->pluck('grp')->all());
    }

    public function test_newest_first_leaves_tables_without_the_column_and_non_table_sources_alone()
    {
        $this->assertSame(['AB-1', 'AB-2', 'CD-3', 'CD-4'], collect($this->newest($this->items(), ['sku' => []], [], 'none')['data'])->pluck('sku')->all());

        $derived = DB::query()->fromSub(DB::table('items')->select('id', 'sku'), 'i')->select('i.id', 'i.sku');
        $this->assertSame(['AB-1', 'AB-2', 'CD-3', 'CD-4'], collect($this->newest($derived, ['sku' => []])['data'])->pluck('sku')->all());
    }

    // Page callback

    public function test_the_page_callback_runs_once_after_row_closures_and_changes_rows_in_place()
    {
        $this->send(self::PLAIN, $this->sortBy(0));
        $calls = 0;
        $answer = GridDatatable::of($this->items())
            ->addColumns(['label' => fn ($row) => "#{$row->sku}"])
            ->page(function ($rows) use (&$calls) {
                $calls++;
                foreach ($rows as $row) {
                    $row->label .= '!';
                }
            })
            ->response();

        $this->assertSame(1, $calls);
        $this->assertSame('#AB-1!', $answer['data'][0]->label);
    }

    // datatable()'s `filters`, `operator` and `export`

    public function test_legacy_filters_are_ignored_unless_asked()
    {
        $this->assertCount(4, $this->skus($this->items(), self::PLAIN, ['filters' => ['name' => 'Second box']]));
    }

    public function test_legacy_filters_respect_a_column_sent_as_not_filterable()
    {
        $columns = ['name' => ['filterable' => false]] + self::PLAIN;
        $answer = $this->grid($this->items(), $columns, ['filters' => ['name' => 'Second box']], true);

        $this->assertCount(4, $answer['data']);
        $this->assertSame(['name'], $answer['filters_ignored']);
    }

    public function test_legacy_filters_match_exactly_and_and_with_the_search()
    {
        $this->assertSame(['AB-2'], $this->legacy($this->items(), self::PLAIN, ['filters' => ['name' => 'Second box']]));
        $this->assertSame([], $this->legacy($this->items(), self::PLAIN, ['filters' => ['name' => 'Second box']] + $this->search('First')));
        $this->assertSame(['CD-3'], $this->legacy($this->items(), self::PLAIN, ['filters' => ['items.qty' => 9]]));
    }

    public function test_legacy_filters_take_json_lists_nulls_and_date_ranges()
    {
        $this->assertSame(['AB-1', 'CD-3'], $this->legacy($this->items(), self::PLAIN, ['filters' => '{"sku":["AB-1","CD-3"]}'] + $this->sortBy(0)));
        $this->assertSame(['CD-4'], $this->legacy($this->items(), self::PLAIN, ['filters' => '{"active":null}']));
        $this->assertCount(4, $this->legacy($this->items(), self::PLAIN, ['filters' => ['sku' => []]]));

        $dated = DB::table('items')->select(['items.id', 'items.sku', 'items.made as made_at']);
        $columns = ['id' => [], 'sku' => [], 'made_at' => []];
        $this->assertSame(['AB-2', 'CD-3'], $this->legacy($dated, $columns, ['filters' => ['made_at' => ['02-12-2026', '03-12-2026']]] + $this->sortBy(0)));
    }

    public function test_legacy_filters_on_an_aggregate_go_in_having()
    {
        $grouped = DB::table('items')->select('grp')->selectRaw('SUM(qty) as total')->groupBy('grp');
        $answer = $this->grid($grouped, ['grp' => [], 'total' => []], ['filters' => ['total' => 20]], true);

        $this->assertSame(['y'], collect($answer['data'])->pluck('grp')->all());
    }

    public function test_legacy_filter_keys_the_query_does_not_select_are_ignored_and_reported()
    {
        $answer = $this->grid($this->items(), self::PLAIN, ['filters' => [
            'grp' => 'x', "name = 'x' or 1=1 --" => 'a', 'sku' => [['nested']], 'name' => str_repeat('a', 201),
        ]], true);

        $this->assertCount(4, $answer['data']);
        $this->assertSame(['grp', "name = 'x' or 1=1 --", 'sku', 'name'], $answer['filters_ignored']);
        $this->assertArrayNotHasKey('filters_ignored', $this->grid($this->items(), self::PLAIN, [], true));
        $this->assertCount(4, $this->legacy($this->items(), self::PLAIN, ['filters' => '{bad']));
    }

    public function test_operator_is_ignored_as_column_searches_are_always_anded()
    {
        $this->assertSame(['AB-1'], $this->skus($this->items(), self::PLAIN, ['operator' => 'and'] + $this->search('First')));
        $this->assertSame(['AB-1'], $this->skus($this->items(), self::PLAIN, ['operator' => 'or'] + $this->search('First')));
    }

    public function test_export_is_off_unless_asked_and_then_uses_the_configured_exporter()
    {
        config(['datatable.export' => ['csv' => \stdClass::class]]);
        $this->assertCount(4, $this->skus($this->items(), self::PLAIN, ['export' => 'true', 'ext' => 'csv']));

        $this->send(self::PLAIN, ['export' => 'true', 'ext' => 'csv']);
        $this->assertInstanceOf(DatatableExportHandler::class, GridDatatable::of($this->items(), export: true));

        // an exporter that isn't configured gets the grid, not an error
        $this->send(self::PLAIN, ['export' => 'true', 'ext' => 'pdf']);
        $this->assertCount(4, GridDatatable::of($this->items(), export: true)->response()['data']);
    }

    public function test_malformed_request_values_fall_back_instead_of_failing()
    {
        $this->app->instance('request', Request::create('/grid', 'POST', [
            'columns' => ['junk', ['data' => ['x']], ['data' => 'sku', 'searchable' => 'true', 'search' => ['value' => ['a']], 'eq' => ['b'], 'date' => ['c']]],
            'start' => 'x', 'length' => ['y'], 'search' => ['value' => ['z']], 'order' => 'nope', 'advanced' => 'nope',
        ]));
        $answer = GridDatatable::of($this->items())->response();

        $this->assertCount(4, $answer['data']);
    }

    public function test_length_minus_one_is_every_row_and_paging_counts()
    {
        $this->assertCount(4, $this->skus($this->items(), self::PLAIN, ['length' => -1]));
        $answer = $this->grid($this->items(), self::PLAIN, ['length' => 2, 'start' => 2] + $this->sortBy(0));
        $this->assertSame(['CD-3', 'CD-4'], collect($answer['data'])->pluck('sku')->all());
        $this->assertSame(4, $answer['recordsFiltered']);
    }

    public function test_an_eloquent_source_works()
    {
        $this->send(['name' => ['filter' => 'Record-2']]);
        $answer = GridDatatable::of(Models\User::select('id', 'name'))->response();

        $this->assertSame(2, $answer['recordsFiltered']); // Record-2, Record-20
    }

    // datatable() unchanged

    public function test_datatable_still_ors_a_column_search_with_the_global_search()
    {
        $this->send(['sku' => ['filter' => 'AB']] + self::PLAIN, $this->search('First'));

        $this->assertCount(2, datatable($this->items())->response()['data']);
    }

    public function test_datatable_still_turns_export_into_an_export_handler()
    {
        config(['datatable.export' => ['csv' => \stdClass::class, 'xlsx' => \stdClass::class]]);
        $this->send(self::PLAIN, ['export' => 'true', 'ext' => 'csv']);

        $this->assertInstanceOf(DatatableExportHandler::class, datatable($this->items()));
    }

    public function test_datatable_still_reads_operator_and()
    {
        $this->send(self::PLAIN, ['operator' => 'and'] + $this->search('First'));

        $this->assertCount(0, datatable($this->items())->response()['data']);
    }
}
