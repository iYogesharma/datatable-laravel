<?php

namespace YS\Datatable\Tests;

use YS\Datatable\Tests\Models\User;

/** A select expression with its own ? bindings is left out of the search instead of breaking the query. */
class DataTableBoundExpressionSearchTest extends TestCase
{
    private function query()
    {
        return User::select('id', 'name')->selectRaw("CASE WHEN name = ? THEN 'yes' ELSE 'no' END as picked", ['Record-3']);
    }

    private function columns(array $search = []): array
    {
        return array_map(fn ($name) => [
            'data' => $name, 'name' => $name, 'searchable' => 'true', 'orderable' => 'true',
            'search' => ['value' => $search[$name] ?? '', 'regex' => 'false'],
        ], ['id', 'name', 'picked']);
    }

    public function test_global_search_skips_the_bound_expression_and_still_searches_the_rest()
    {
        request()->merge(['columns' => $this->columns(), 'search' => ['value' => 'Record-1', 'regex' => 'false']]);
        $answer = datatable($this->query())->response();

        // Record-1, Record-10 … Record-19
        $this->assertSame(11, $answer['recordsFiltered']);
        $this->assertSame('no', $answer['data'][0]->picked);
    }

    public function test_a_column_search_on_the_bound_expression_is_ignored()
    {
        request()->merge(['columns' => $this->columns(['picked' => 'yes']), 'operator' => 'and']);

        $this->assertSame(20, datatable($this->query())->response()['recordsFiltered']);
    }
}
