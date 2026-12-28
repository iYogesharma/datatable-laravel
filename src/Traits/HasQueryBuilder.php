<?php

namespace YS\Datatable\Traits;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait HasQueryBuilder
{
    /**
     * Query to fetch data from storage
     *
     * @var mixed
     */
    protected $query;

    /**
     * Columns of table
     *
     * @var array
     */
    protected $columns = [];

    /**
     * Columns for where conditions
     *
     * @var array
     */
    protected $whereColumns = [];

    /**
     * Columns for having conditions
     *
     * @var array
     */
    protected $havingColumns = [];

    /**
     * Searchable Columns for where conditions
     *
     * @var array
     */
    protected $globalSearchColumns = [];
    
    /**
     * Searchable Columns for where conditions
     *
     * @var array
     */
    protected $searchColumns = [];

    /**
     * Operator of each column search (`columns[i][search][op]`), by column name; a column without one is "contains"
     *
     * @var array<string, string>
     */
    protected $searchOps = [];

    /**
     * Column search operators a request may send. Left out or unknown: contains, as a plain DataTables request.
     */
    public const SEARCH_OPS = ['contains', 'not_contains', 'is', 'is_not', 'starts', 'ends', 'empty', 'not_empty'];

    /**
     * Operators that need no value
     */
    public const VALUELESS_OPS = ['empty', 'not_empty'];

    private function identifyQueryColumns()
    {
        $skip  = config('datatable.skip') ?? [];

        $connection = $this->query->connection->getDatabaseName();

        if(  empty($this->query->columns)  || $this->query->columns[0] === '*' )
        {
            $from = strpos($this->query->from,'.') ? explode('.',$this->query->from)[1] : $this->query->from; 
           
            $this->query->columns = $this->getColumnListing( $connection, $from );
         
            !empty( $skip ) && delete_keys($this->query->columns,  $skip);
        }
        else
        {
            foreach ( $this->query->columns as $k => $c )
            {
                if( gettype($c) == 'string' && strpos($c,'.*'))
                {
                    unset($this->query->columns[$k]);
                    
                    $table = explode('.*',$c)[0];
                    
                    $columns = $this->getColumnListing( $connection, $table );
                    
                    !empty( $skip ) && delete_keys($columns, $skip);
                    
                    array_walk($columns, function(&$value)use($table) { $value = "{$table}.{$value}"; } );
                    
                    $this->query->columns = array_merge(
                        $this->query->columns,
                        $columns
                    );
                }
            }
        }

    }

    private function getColumnListing( string $connection, string $table)
    {
        $columnList = DB::select("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ?", [
            $table, // Table name
            $connection // Database name
        ]);
      
        return !empty( $columnList ) ?  array_map(fn($col) => $col->COLUMN_NAME, $columnList) : $columnList;
    }

    private function identifyGlobalSerachColumnNames() {

        foreach( $this->queryColumns() as $columnName )
        {
            $column = $this->describeColumn($columnName);

            // Plain columns without an alias whose name holds "_id" stay out, as before
            if ($column['kind'] === 'identifier' && $column['alias'] === null && strpos($column['expression'], '_id')) {
                continue;
            }
            $this->globalSearchColumns[] = $column['name'];
        }
    }

    /**
     * Set column names which are displayed on datatables
     *
     * @return void
     */
    protected function setColumns()
    {
        $this->identifyQueryColumns();

        if(empty($this->request->getColumns()))
        {
            $this->identifyGlobalSerachColumnNames();
            
            $this->columns  = $this->globalSearchColumns;
        }
        else
        {
            foreach ($this->request->getColumns() as $c) {
                $this->columns[] = $c['data'];
                if ($c['searchable'] == 'true') {
                    $this->globalSearchColumns[] = $c['data'];
                    $op = $c['search']['op'] ?? 'contains';
                    $op = in_array($op, self::SEARCH_OPS, true) ? $op : 'contains';
                    $value = $c['search']['value'] ?? '';
                    if( (is_string($value) || is_numeric($value)) && ($value != '' || in_array($op, self::VALUELESS_OPS, true)) ){
                        $this->searchColumns[$c['data']] = (string) $value;
                        $this->searchOps[$c['data']] = $op;
                    }
                }
            }
        }
    }

    /**
     * Aggregate functions: a column built on one can't go in WHERE, only in HAVING
     *
     * @var string
     */
    protected $aggregatePattern = '/\b(sum|count|avg|min|max|group_concat|std|stddev|stddev_pop|stddev_samp|var_pop|var_samp|variance|bit_and|bit_or|bit_xor|json_arrayagg|json_objectagg|string_agg|array_agg)\s*\(/i';

    /**
     * The SQL with every quoted string and everything inside brackets replaced by '#', same length: what is left is
     * the top level, where commas split columns and the last AS names the alias.
     *
     * @param string $sql
     * @param bool $keepBrackets mask quoted strings only
     *
     * @return string
     */
    protected function maskSql(string $sql, bool $keepBrackets = false): string
    {
        $out = '';
        $depth = 0;
        $quote = null;
        $len = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $out .= '##';
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                $out .= '#';
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
                $out .= $char === '`' ? '`' : '#';
                if ($char === '`') {
                    // identifiers stay readable: copy up to the closing backtick
                    $end = strpos($sql, '`', $i + 1);
                    $end = $end === false ? $len - 1 : $end;
                    $out .= substr($sql, $i + 1, $end - $i);
                    $i = $end;
                    $quote = null;
                }
                continue;
            }
            if (!$keepBrackets) {
                if ($char === '(') {
                    $depth++;
                    $out .= '#';
                    continue;
                }
                if ($char === ')') {
                    $depth = max(0, $depth - 1);
                    $out .= '#';
                    continue;
                }
                if ($depth > 0) {
                    $out .= '#';
                    continue;
                }
            }
            $out .= $char;
        }

        return $out;
    }

    /**
     * The SQL without its subqueries ("(SELECT …)"): an aggregate inside one is computed per row and can go in WHERE
     *
     * @param string $sql
     *
     * @return string
     */
    protected function withoutSubqueries(string $sql): string
    {
        $masked = $this->maskSql($sql, true);
        while (preg_match('/\(\s*select\b/i', $masked, $m, PREG_OFFSET_CAPTURE)) {
            $start = $m[0][1];
            $depth = 0;
            $end = strlen($masked) - 1;
            for ($i = $start; $i < strlen($masked); $i++) {
                if ($masked[$i] === '(') {
                    $depth++;
                } elseif ($masked[$i] === ')' && --$depth === 0) {
                    $end = $i;
                    break;
                }
            }
            $masked = substr($masked, 0, $start) . substr($masked, $end + 1);
        }

        return $masked;
    }

    /**
     * [expression, alias] of a select column. The alias is the name after the last top-level AS (bare, `quoted`,
     * 'quoted' or "quoted"); MySQL also lets AS out, so a quoted name, or a bare one after a closing bracket, at the
     * end counts too ("SUM(qty) 'total'", "COUNT(*) total"). No alias: [sql, null].
     *
     * @param string $sql
     *
     * @return array
     */
    protected function splitAlias(string $sql): array
    {
        $masked = $this->maskSql($sql);
        if (preg_match('/\s+as\s+(#+|`[^`]+`|\w+)\s*$/i', $masked, $m, PREG_OFFSET_CAPTURE)) {
            $alias = trim(substr($sql, $m[1][1], strlen($m[1][0])), " `'\"");
            if ($alias !== '' && !preg_match('/[\'"`]/', $alias)) {
                return [trim(substr($sql, 0, $m[0][1])), $alias];
            }
        }

        // AS left out: a quoted name after the expression, or a bare name after its closing bracket
        $before = $alias = null;
        if (preg_match('/^(.*?[)\w`])\s*([\'"`])(\w+)\2\s*$/s', $sql, $m)) {
            [$before, $alias] = [$m[1], $m[3]];
        } elseif (preg_match('/^(.*\))\s+(\w+)\s*$/s', $sql, $m)) {
            [$before, $alias] = [$m[1], $m[2]];
        }

        $keywords = ['end', 'null', 'true', 'false', 'asc', 'desc', 'and', 'or', 'not', 'else', 'then', 'when', 'distinct'];
        if ($before !== null
            // the expression closes at the top level: a marker after it is neither quoted nor bracketed
            && substr($this->maskSql($before . ' @end@'), -6) === ' @end@'
            && !in_array(strtolower($alias), $keywords, true)
            // a plain column followed by a name is left as it was
            && !preg_match('/^(`[^`]+`|\w+)(\.(`[^`]+`|\w+))*$/', trim($before))) {
            return [trim($before), $alias];
        }

        return [$sql, null];
    }

    /**
     * What a select column is and how a search can use it:
     *  - expression: the SQL before the alias
     *  - alias: the name after the last top-level AS, or null
     *  - name: the column name the request uses (alias, else the last part of table.column, else the SQL)
     *  - kind: identifier (a plain column: where()), raw (an expression: whereRaw()), aggregate (HAVING only), or
     *          skip (a constant, the same on every row, or a window function, which neither WHERE nor HAVING takes)
     *  - having: how HAVING refers to the column (its alias, else the column itself)
     *
     * @param string|Expression $column
     *
     * @return array
     */
    protected function describeColumn($column): array
    {
        $sql = trim(is_object($column) ? (string) $column->getValue($this->query->grammar) : (string) $column);
        if (!is_object($column) && preg_match('/\s+as\s+/i', $sql)) {
            // A plain select string: split as Laravel does, on the first AS; the alias may hold spaces
            [$expression, $alias] = array_map('trim', preg_split('/\s+as\s+/i', $sql, 2));
        } else {
            [$expression, $alias] = $this->splitAlias($sql);
        }

        if (preg_match('/^(`[^`]+`|\w+)(\.(`[^`]+`|\w+))*$/', $expression)) {
            $parts = explode('.', $expression);
            $name = $alias ?? str_replace('`', '', end($parts));

            return [
                'expression' => $expression, 'alias' => $alias, 'name' => $name, 'kind' => 'identifier',
                'having' => $alias !== null ? $this->query->grammar->wrap($alias) : $this->query->grammar->wrap(str_replace('`', '', $expression)),
            ];
        }

        $flat = $this->withoutSubqueries($expression);
        $constant = preg_replace('/[\s()]+/', '', $this->maskSql($expression, true));
        if (preg_match('/\bover\s*[(\w]/i', $flat)) {
            $kind = 'skip';
        } elseif (preg_match($this->aggregatePattern, $flat)) {
            $kind = 'aggregate';
        } elseif (preg_match('/^(#*|[-+]?\d+(\.\d+)?|null|true|false)$/i', $constant)) {
            $kind = 'skip';
        } else {
            $kind = 'raw';
        }

        return [
            'expression' => $expression, 'alias' => $alias, 'name' => $alias ?? $expression, 'kind' => $kind,
            'having' => $alias !== null ? $this->query->grammar->wrap($alias) : "({$expression})",
        ];
    }

    /**
     * Convert Select Raq Query String TO array of column names/expression
     * @param string  querySelectString
     * */
    protected function extractColumnNamesFromSelectRawQuery($querySelectString) {
        $columns = [];
        $masked = $this->maskSql($querySelectString);
        $start = 0;
        $len = strlen($querySelectString);

        $processColumn = function($col) {
            $col = trim($col);
            if (stripos($col, 'CASE') !== false || (str_contains($col, '(') && str_contains($col, ')'))) {
                return new Expression($col);
            }
            return $col;
        };

        // Split on top-level commas only: not inside brackets or quoted strings
        for ($i = 0; $i <= $len; $i++) {
            if ($i === $len || $masked[$i] === ',') {
                $part = substr($querySelectString, $start, $i - $start);
                if (trim($part) !== '') {
                    $columns[] = $processColumn($part);
                }
                $start = $i + 1;
            }
        }

        return $columns;
    }

    /**
     * Try to parse queryBuilder object and list all possible column names in array
     * @return array
     * */
    protected function queryColumns()
    {
        $columns = [];

        foreach( $this->query->columns as $column )
        {
            if(gettype($column) === 'object')
            {
                array_push($columns, ...$this->extractColumnNamesFromSelectRawQuery($column->getValue($this->query->grammar)));
            }
            else
            {
                $columns[] = $column;
            }
        }

        return  $columns;
    }

    /**
     * Set column names to form the where conditions of query
     *
     * @return void
     */
    protected function setWhereColumns()
    {
        $columns = $this->queryColumns();

        if( !empty($this->globalSearchColumns) && $this->request->isSearchable())
        {
            $search = $this->request->getSearchString();

            foreach ($columns as $c)
            {
                $this->setWhereColumn( $c, $search );
            }
        }

        if( !empty($this->searchColumns))
        {
            $searchColumns = $this->searchColumns;
            $this->searchColumns = [];

            foreach( $columns as  $column )
            {
                $columnName  = $this->getColumnName($column);

                foreach ($searchColumns as  $key => $search)
                {
                    if ( $columnName ===  $key)
                    {
                        $this->searchColumns[] = ['name' => $column, 'search' => $search];
                        $this->setWhereColumn( $column,  $search, false, $this->searchOps[$key] ?? 'contains' );
                    }
                }
            }

            $searchColumns = null;
        }

    }

    protected function getColumnName(string|object $columnName):string
    {
        return $this->describeColumn($columnName)['name'];
    }

    /**
     * Add a column to the search: a plain column or expression to WHERE, an aggregate to HAVING. Constants and window
     * functions are left out (a constant matches every row or none; a window function can't be filtered here).
     *
     * whereColumns / havingColumns entries: [sql, search, isRaw, havingReference, op]
     *
     * @return void
     */
    protected function setWhereColumn($columnName, $search, $globalSearch = true, $op = 'contains')
    {
        $column = $this->describeColumn($columnName);

        if ($column['kind'] === 'skip') {
            return;
        }
        // An expression without an alias has no name the request can use, as before
        if ($column['kind'] !== 'identifier' && $column['alias'] === null) {
            return;
        }
        // A plain column without an alias whose name holds "_id" stays out, as before
        if ($column['kind'] === 'identifier' && $column['alias'] === null && strpos($column['expression'], '_id')) {
            return;
        }
        if ($globalSearch && !in_array($column['name'], $this->globalSearchColumns, true)) {
            return;
        }
        // An expression with its own ? bindings (selectRaw('... status != ?', [..])) can't be searched: its bindings
        // stay with the select, so in WHERE / HAVING the placeholders would not line up (SQLSTATE HY093)
        if ($column['kind'] !== 'identifier' && strpos($this->maskSql($column['expression'], true), '?') !== false) {
            return;
        }

        if ($column['kind'] === 'aggregate') {
            $this->havingColumns[] = [$column['having'], $search, true, $column['having'], $op];
            return;
        }

        $this->whereColumns[] = [$column['expression'], $search, $column['kind'] === 'raw', $column['having'], $op];
    }

    /**
     * One column search as SQL with its bindings. contains (default) / does not contain / is / is not / starts with /
     * ends with / is empty / is not empty; "not" ones and empty also match NULL, as a blank cell does on screen.
     *
     * @param string $sql column (wrapped) or expression
     * @param mixed $search
     * @param string $op
     *
     * @return array{0: string, 1: array}
     */
    protected function ruleSql(string $sql, $search, string $op): array
    {
        $value = addcslashes((string) $search, '%_\\');
        $blank = "COALESCE(CAST({$sql} AS CHAR), '')";

        switch ($op) {
            case 'not_contains':
                return ["({$sql} IS NULL OR {$sql} NOT LIKE ?)", ["%{$value}%"]];
            case 'is':
                return ["{$sql} = ?", [(string) $search]];
            case 'is_not':
                return ["({$sql} IS NULL OR {$sql} <> ?)", [(string) $search]];
            case 'starts':
                return ["{$sql} LIKE ?", ["{$value}%"]];
            case 'ends':
                return ["{$sql} LIKE ?", ["%{$value}"]];
            case 'empty':
                return ["{$blank} = ''", []];
            case 'not_empty':
                return ["{$blank} <> ''", []];
            default:
                return ["{$sql} LIKE ?", [$this->likeValue($search)]];
        }
    }

    /**
     * A whereColumns entry as SQL: a plain column wrapped as where() would, an expression as it is
     *
     * @return array{0: string, 1: array}
     */
    protected function whereEntrySql(array $entry): array
    {
        $isRaw = isset($entry[2]) && $entry[2] === true;
        $sql = $isRaw ? $entry[0] : $this->query->getGrammar()->wrap($entry[0]);

        return $this->ruleSql($sql, $entry[1], $entry[4] ?? 'contains');
    }

    /**
     * LIKE pattern for a search value: % _ and \ typed by the user match literally; config datatable.search_mode
     * 'starts_with' matches from the start (can use an index), default 'contains' matches anywhere.
     *
     * @param mixed $search
     *
     * @return string
     */
    protected function likeValue($search)
    {
        $value = addcslashes((string) $search, '%_\\');

        return config('datatable.search_mode', 'contains') === 'starts_with' ? "{$value}%" : "%{$value}%";
    }

    /**
     * Apply conditions on query
     * @param array $columns
     *
     * @return mixed
     */
    protected function condition( $columns )
    {
        return $this->query->where(function ($q) use ($columns) {
            [$sql, $bindings] = $this->whereEntrySql($columns[0]);
            $q->whereRaw($sql, $bindings);
            return $this->nestedWheres($q);
        });
    }

    /**
     * Search columns as one bracketed HAVING group, ORed (or ANDed for an AND search) inside it, so the query's own
     * HAVING still applies to every row
     *
     * @param array $columns whereColumns / havingColumns entries
     *
     * @return void
     */
    protected function havingCondition( $columns )
    {
        $glue = $this->request->isAnd() ? ' AND ' : ' OR ';
        $sql = [];
        $bindings = [];
        foreach ($columns as $column) {
            [$rule, $values] = $this->ruleSql($column[3], $column[1], $column[4] ?? 'contains');
            $sql[] = $rule;
            array_push($bindings, ...$values);
        }

        $this->query->havingRaw('(' . implode($glue, $sql) . ')', $bindings);
    }

    /**
     * Return all where conditions to be nested
     *
     * @param mixed $q
     *
     * @return \Illuminate\Database\Eloquent\Builder instance
     */
    protected function nestedWheres($q)
    {
        $andRequest = $this->request->isAnd();

        for ($i = 1; $i < count($this->whereColumns); $i++) {
            [$sql, $bindings] = $this->whereEntrySql($this->whereColumns[$i]);
            $andRequest ? $q->whereRaw($sql, $bindings) : $q->orWhereRaw($sql, $bindings);
        }
        return $q; 
    }

}
