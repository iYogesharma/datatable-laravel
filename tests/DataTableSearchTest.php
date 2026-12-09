<?php

namespace YS\Datatable\Tests;

use Illuminate\Support\Facades\DB;
use YS\Datatable\Tests\Models\User;

class DataTableSearchTest extends TestCase
{
    private function search(string $value): array
    {
        request()->merge(['search' => ['value' => $value, 'regex' => 'false']]);

        return datatable(User::select('id', 'name', 'email'))->response();
    }

    private function countQueries(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();

        return collect(DB::getQueryLog())->filter(fn ($q) => stripos($q['query'], 'count(') !== false)->count();
    }

    public function test_totals_without_search()
    {
        $response = datatable(User::select('id', 'name'))->response();

        $this->assertSame(20, $response['recordsTotal']);
        $this->assertSame(20, $response['recordsFiltered']);
        $this->assertCount(10, $response['data']);
    }

    public function test_full_first_page_still_counts_the_matches()
    {
        $response = $this->search('Record-1'); // Record-1, Record-10 .. Record-19

        $this->assertSame(20, $response['recordsTotal']);
        $this->assertSame(11, $response['recordsFiltered']);
        $this->assertCount(10, $response['data']);
    }

    public function test_first_page_not_full_skips_the_filtered_count()
    {
        $response = null;
        $counts = $this->countQueries(function () use (&$response) {
            $response = $this->search('Record-2'); // Record-2, Record-20
        });

        $this->assertSame(20, $response['recordsTotal']);
        $this->assertSame(2, $response['recordsFiltered']);
        $this->assertSame(1, $counts);
    }

    public function test_later_page_counts_the_matches()
    {
        request()->merge(['start' => '10']);
        $response = $this->search('Record-1');

        $this->assertSame(11, $response['recordsFiltered']);
        $this->assertCount(1, $response['data']);
    }

    public function test_starts_with_mode_matches_from_the_start()
    {
        config(['datatable.search_mode' => 'starts_with']);

        $this->assertSame(0, $this->search('ecord-2')['recordsFiltered']);
        $this->assertSame(2, $this->search('Record-2')['recordsFiltered']);
    }

    public function test_contains_mode_matches_anywhere()
    {
        $this->assertSame(2, $this->search('ecord-2')['recordsFiltered']);
    }

    public function test_percent_in_search_is_literal()
    {
        $this->assertSame(0, $this->search('%')['recordsFiltered']);
    }

    /** A select with two raw columns, and a plain column after them that the search must still see. */
    private function twoRawColumns()
    {
        return User::select(DB::raw('UPPER(email) as upper_email'), 'id', DB::raw('LOWER(email) as lower_email'), 'name');
    }

    public function test_global_search_keeps_columns_after_two_raw_columns()
    {
        request()->merge(['search' => ['value' => 'Record-7', 'regex' => 'false']]);

        $this->assertSame(1, datatable($this->twoRawColumns())->response()['recordsFiltered']);
    }

    public function test_column_filter_keeps_columns_after_two_raw_columns()
    {
        $columns = request('columns');
        $columns[0]['search']['value'] = 'Record-7';
        request()->merge(['columns' => $columns]);

        $this->assertSame(1, datatable($this->twoRawColumns())->response()['recordsFiltered']);
    }
}
