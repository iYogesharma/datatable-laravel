<?php

namespace YS\Datatable\Tests;

use YS\Datatable\Tests\Models\User;

/** `columns[i][search][op]`: each operator, joined by `operator`; no op (or an unknown one) is contains, as before. */
class DataTableColumnSearchOpsTest extends TestCase
{
    /**
     * Records 1-20 (name Record-N, email Email-N@example.com) filtered by the given column searches.
     *
     * @param array<string, array{0: string, 1?: string}> $search column => [value, op]
     */
    private function filtered(array $search, string $operator = 'and'): array
    {
        $columns = [];
        foreach (['name', 'email'] as $name) {
            $s = ['value' => $search[$name][0] ?? '', 'regex' => 'false'];
            if (isset($search[$name][1])) {
                $s['op'] = $search[$name][1];
            }
            $columns[] = ['data' => $name, 'name' => $name, 'searchable' => 'true', 'orderable' => 'true', 'search' => $s];
        }
        request()->merge(['columns' => $columns, 'operator' => $operator, 'length' => '50']);
        $answer = datatable(User::select('id', 'name', 'email'))->response();

        return array_map(fn ($row) => $row->name, $answer['data']->all());
    }

    public function test_each_operator()
    {
        $this->assertCount(11, $this->filtered(['name' => ['Record-1']]));
        $this->assertCount(11, $this->filtered(['name' => ['Record-1', 'contains']]));
        $this->assertCount(9, $this->filtered(['name' => ['Record-1', 'not_contains']]));
        $this->assertSame(['Record-3'], $this->filtered(['name' => ['Record-3', 'is']]));
        $this->assertCount(19, $this->filtered(['name' => ['Record-3', 'is_not']]));
        $this->assertEqualsCanonicalizing(['Record-2', 'Record-20'], $this->filtered(['name' => ['Record-2', 'starts']]));
        $this->assertSame(['Record-5'], $this->filtered(['name' => ['-5', 'ends']]));
        $this->assertCount(0, $this->filtered(['name' => ['', 'empty']]));
        $this->assertCount(20, $this->filtered(['name' => ['', 'not_empty']]));
    }

    public function test_an_unknown_operator_is_contains()
    {
        $this->assertCount(11, $this->filtered(['name' => ['Record-1', 'drop table']]));
    }

    public function test_a_value_is_needed_except_for_empty()
    {
        // contains with nothing typed is no search at all
        $this->assertCount(20, $this->filtered(['name' => ['', 'contains']]));
    }

    public function test_operators_join_with_and_or()
    {
        $search = ['name' => ['Record-1', 'starts'], 'email' => ['0@example.com', 'ends']];

        $this->assertSame(['Record-10'], $this->filtered($search, 'and'));
        // Record-1, 10-19 or Record-20
        $this->assertCount(12, $this->filtered($search, 'or'));
    }

    public function test_a_typed_percent_or_underscore_matches_literally()
    {
        $this->assertCount(0, $this->filtered(['name' => ['%', 'starts']]));
        $this->assertCount(0, $this->filtered(['name' => ['Record_1', 'contains']]));
    }
}
