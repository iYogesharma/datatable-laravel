<?php

namespace YS\Datatable\Tests;

use Illuminate\Support\Facades\DB;
use YS\Datatable\Tests\Models\User;

/** Search over selects that hold aggregates, constants and other raw expressions */
class DataTableAggregateSearchTest extends TestCase
{
    /** Request columns: each name searchable, in order */
    private function columns(array $names): void
    {
        request()->merge(['columns' => array_map(fn ($name) => [
            'data' => $name, 'name' => null, 'searchable' => 'true', 'orderable' => 'true',
            'search' => ['value' => null, 'regex' => 'false'],
        ], $names)]);
    }

    private function search($query, string $value, array $extra = []): array
    {
        request()->merge(['search' => ['value' => $value, 'regex' => 'false']] + $extra);

        // datatable() adds its conditions to the builder it is given: a clone keeps each search separate
        return datatable(clone $query)->response();
    }

    /** One row per name; total is COUNT(*), always 1 */
    private function grouped()
    {
        $this->columns(['name', 'total']);

        return User::select('name', DB::raw('COUNT(*) as total'))->groupBy('name');
    }

    public function test_aggregate_column_is_searched_in_having_not_where()
    {
        DB::enableQueryLog();
        $response = $this->search($this->grouped(), 'Record-2');

        $this->assertSame(2, $response['recordsFiltered']); // Record-2, Record-20
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        $this->assertStringNotContainsStringIgnoringCase('where COUNT', $sql);
        $this->assertStringContainsStringIgnoringCase('having', $sql);
    }

    public function test_aggregate_search_is_an_or_with_the_other_columns()
    {
        // every total is 1, so '1' matches every row through total, not only names holding a 1
        $this->assertSame(20, $this->search($this->grouped(), '1')['recordsFiltered']);
    }

    public function test_and_search_needs_every_column_to_match()
    {
        // names holding a 1 (Record-1, 10-19) and total 1
        $this->assertSame(11, $this->search($this->grouped(), '1', ['operator' => 'and'])['recordsFiltered']);
    }

    public function test_no_match_keeps_the_query_scope()
    {
        $this->columns(['name', 'total']);
        $query = User::select('name', DB::raw('COUNT(*) as total'))->where('id', '<=', 5)->groupBy('name');

        $response = $this->search($query, 'nothing-matches');

        $this->assertSame(5, $response['recordsTotal']);
        $this->assertSame(0, $response['recordsFiltered']);
        $this->assertCount(0, $response['data']);
    }

    public function test_query_having_still_applies_with_a_search()
    {
        $this->columns(['name', 'total']);
        $query = User::select('name', DB::raw('COUNT(*) as total'))->groupBy('name')->havingRaw('COUNT(*) > 1');

        $this->assertSame(0, $this->search($query, '1')['recordsFiltered']);
    }

    public function test_aggregate_column_filter()
    {
        $query = $this->grouped();
        $columns = request('columns');
        $columns[1]['search']['value'] = '1';
        request()->merge(['columns' => $columns]);

        $this->assertSame(20, datatable($query)->response()['recordsFiltered']);
    }

    public function test_constant_column_is_left_out()
    {
        $this->columns(['name', 'dash', 'zero']);
        $query = User::select('name', DB::raw('"-" as dash'), DB::raw('0 as zero'));

        $this->assertSame(2, $this->search($query, 'Record-2')['recordsFiltered']);
        $this->assertSame(0, $this->search($query, '-0')['recordsFiltered']);
    }

    public function test_arithmetic_without_brackets_is_an_expression()
    {
        $this->columns(['name', 'double_id']);
        $query = User::select('name', DB::raw('users.id * 2 as double_id'));

        $this->assertSame(1, $this->search($query, '38')['recordsFiltered']); // id 19
    }

    public function test_alias_is_the_last_as()
    {
        $this->columns(['name', 'id_text']);
        $query = User::select('name', DB::raw('CAST(users.id AS TEXT) as id_text'));

        $this->assertSame(1, $this->search($query, '17')['recordsFiltered']);
    }

    public function test_lowercase_case_expression()
    {
        $this->columns(['name', 'parity']);
        $query = User::select('name', DB::raw("case when users.id % 2 = 0 then 'even' else 'odd' end as parity"));

        $this->assertSame(10, $this->search($query, 'even')['recordsFiltered']);
    }

    public function test_comma_inside_quotes_does_not_split_the_select()
    {
        $this->columns(['label', 'email']);
        $query = User::selectRaw("name || ', ' || 'x' as label, email");

        $this->assertSame(1, $this->search($query, 'Record-2, x')['recordsFiltered']);
        $this->assertSame(1, $this->search($query, 'Email-7@')['recordsFiltered']);
    }

    public function test_aggregate_inside_a_subquery_stays_in_where()
    {
        $this->columns(['name', 'users_before']);
        $query = User::select('name', DB::raw('(SELECT COUNT(*) FROM users u2 WHERE u2.id < users.id) as users_before'));

        DB::enableQueryLog();
        $this->assertSame(2, $this->search($query, '19')['recordsFiltered']); // Record-19 by name, Record-20 has 19 before it
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        $this->assertStringNotContainsStringIgnoringCase('having', $sql);
    }

    public function test_window_function_is_left_out()
    {
        $this->columns(['name', 'position']);
        $query = User::select('name', DB::raw('ROW_NUMBER() OVER (ORDER BY users.id) as position'));

        $this->assertSame(2, $this->search($query, 'Record-2')['recordsFiltered']);
    }

    public function test_quoted_alias_after_as()
    {
        $this->columns(['name', 'total']);
        $query = User::select('name', DB::raw("COUNT(*) as 'total'"))->groupBy('name');

        $this->assertSame(20, $this->search($query, '1')['recordsFiltered']);
    }

    public function test_alias_without_as()
    {
        $this->columns(['name', 'total', 'shout']);
        $query = User::select('name', DB::raw("SUM( CASE WHEN users.id > 0 THEN 1 ELSE 0 END ) 'total'"), DB::raw('UPPER(name) shout'))
            ->groupBy('name');

        DB::enableQueryLog();
        $this->assertSame(20, $this->search($query, '1')['recordsFiltered']); // total is 1 on every row
        $this->assertSame(1, $this->search($query, 'RECORD-7')['recordsFiltered']);
        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        $this->assertStringContainsStringIgnoringCase('having', $sql);
    }

    public function test_sorting_by_an_alias_without_as()
    {
        request()->merge(['columns' => [], 'order' => [['column' => '1', 'dir' => 'desc']]]);
        $query = User::select('name', DB::raw("SUM(users.id) 'id_sum'"))->groupBy('name');

        $this->assertSame('Record-20', datatable($query)->response()['data'][0]->name);
    }

    public function test_plain_column_alias_with_spaces()
    {
        $this->columns(['Full Name', 'email']);
        $query = User::select('name as Full Name', 'email');

        $this->assertSame(2, $this->search($query, 'Record-2')['recordsFiltered']);
    }
}
