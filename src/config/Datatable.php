<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    |
    | Drivers specify various query methods used by users  for queries.
    | The instance returned by database query must match one of these classes
    | for datatable to work
    |
    */

    "drivers" => [

        '\Illuminate\Database\Eloquent\Builder' => "YS\Datatable\Eloquent",

        '\Illuminate\Database\Eloquent\Collection' => 'YS\Datatable\Collection',

        '\Illuminate\Database\Query\Builder' => 'YS\Datatable\QueryBuilder',

        '\Illuminate\Support\Collection' => 'YS\Datatable\Collection',
    ],


    /*
    |--------------------------------------------------------------------------
    | Skip
    |--------------------------------------------------------------------------
    |
    | The column names that you don't want to show in the exported file .
    | Default are active and id you can add more columns here or remove
    | if you want to show them on exported file
    |
    */
    
    "skip" => [
        'active',
        'password',
        'remember_token',
        'deleted_at',
        '_token',
        'api_token'
    ],

    /*
    |--------------------------------------------------------------------------
    | Search mode
    |--------------------------------------------------------------------------
    |
    | How a search value matches a column:
    | 'contains'    LIKE '%value%'  matches anywhere (default, reads every row)
    | 'starts_with' LIKE 'value%'   matches from the start, can use an index
    |
    */

    'search_mode' => env('DATATABLE_SEARCH_MODE', 'contains'),

    /*
    |--------------------------------------------------------------------------
    | Request filters and export
    |--------------------------------------------------------------------------
    |
    | Whether a request may send `filters` (where conditions on any column name
    | it chooses) and `export=1` (download every row of the query through the
    | export drivers below). Set false when the app's grids never send them, so
    | a crafted request can't use them either.
    |
    */

    'request_filters' => env('DATATABLE_REQUEST_FILTERS', true),

    'request_export' => env('DATATABLE_REQUEST_EXPORT', true),

    /*
    |--------------------------------------------------------------------------
    | Export
    |--------------------------------------------------------------------------
    |
    | Contains the drivers being used for exporting datatable data 
    | You can customize this array by specifying your own custom Drivers
    | 
    | Example 
    | in Request body/query-string you can pass export = true and ext=custom
    | and add a new key like   'custom' => Your custim class namespace here
    */

    'export' => [
        'csv' => \YS\Export\Csv::class,
        'xls' => \YS\Export\xls::class,
        'xlsx' => \YS\Export\xls::class,
        'json' => \YS\Export\Json::class
    ]
];
