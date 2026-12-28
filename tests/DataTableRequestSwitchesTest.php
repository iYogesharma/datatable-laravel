<?php

namespace YS\Datatable\Tests;

use YS\Datatable\AbstractDatatable;
use YS\Datatable\DatatableRequest;
use YS\Datatable\Tests\Models\User;

/** `request_filters` / `request_export` switch the request keys off; both are on by default. */
class DataTableRequestSwitchesTest extends TestCase
{
    public function test_filters_apply_by_default()
    {
        request()->merge(['filters' => ['name' => 'Record-3']]);

        $this->assertSame(1, datatable(User::select('id', 'name'))->response()['recordsTotal']);
    }

    public function test_filters_are_ignored_when_switched_off()
    {
        config(['datatable.request_filters' => false]);
        request()->merge(['filters' => ['name' => 'Record-3']]);

        $this->assertSame(20, datatable(User::select('id', 'name'))->response()['recordsTotal']);
    }

    public function test_export_is_read_by_default()
    {
        request()->merge(['export' => 1, 'ext' => 'json']);

        $this->assertTrue((new DatatableRequest())->isForExport());
    }

    public function test_export_is_ignored_when_switched_off()
    {
        config(['datatable.request_export' => false]);
        request()->merge(['export' => 1, 'ext' => 'json']);

        $this->assertFalse((new DatatableRequest())->isForExport());
        $table = datatable(User::select('id', 'name'));
        $this->assertInstanceOf(AbstractDatatable::class, $table);
        $this->assertSame(10, count($table->response()['data']));
    }
}
