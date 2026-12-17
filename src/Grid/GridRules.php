<?php

namespace YS\Datatable\Grid;

/**
 * Fixed lists and checks for grid filters. The lists are mirrored in the React data table (dateForms, TRUTHY,
 * FILTER_OPS); keep them in step.
 */
final class GridRules
{
    /** How a day is written in grid values. */
    public const DATE_FORMATS = ['Y-m-d', 'd-m-Y', 'd/m/Y', 'd M Y', 'd-M-Y'];

    /** DATE_FORMATS as MySQL STR_TO_DATE formats; ISO (and real date columns) fall through to DATE(). */
    public const SQL_DATE_FORMATS = ['%d-%m-%Y', '%d/%m/%Y', '%d %b %Y', '%d-%b-%Y'];

    /** How the true side of a yes/no column is written. */
    public const FLAG_TRUE = ['1', 'true', 'yes', 'active'];

    /** Advance filter operator => how many values it takes. */
    public const ADVANCED_OPS = [
        'contains' => 'one', 'not_contains' => 'one', 'is' => 'one', 'is_not' => 'one', 'starts' => 'one', 'ends' => 'one',
        'eq' => 'one', 'ne' => 'one', 'gt' => 'one', 'gte' => 'one', 'lt' => 'one', 'lte' => 'one', 'between' => 'two',
        'on' => 'one', 'before' => 'one', 'after' => 'one', 'date_between' => 'two',
        'any' => 'many', 'none' => 'many', 'empty' => 'none', 'not_empty' => 'none',
    ];

    public const NUMBER_OPS = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'between' => ''];

    public const DATE_OPS = ['on' => '=', 'before' => '<', 'after' => '>', 'date_between' => ''];

    public const MAX_RULES = 30;

    public const MAX_VALUE = 200;

    public const MAX_LIST = 100;

    /** A request value as trimmed text; anything not a scalar is no value. */
    public static function scalar($value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }

    /** % _ and \ typed by the user match literally. */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    public static function isTruthy(string $value): bool
    {
        return in_array(strtolower(trim($value)), self::FLAG_TRUE, true);
    }

    /**
     * A yes/no column held to one side. Only FLAG_TRUE reaches the SQL, never request input, and a NULL counts as
     * the false side rather than dropping out of both.
     */
    public static function flagTemplate(bool $truthy): string
    {
        $test = "LOWER(TRIM(COALESCE(CAST({e} AS CHAR), ''))) IN ('" . implode("', '", self::FLAG_TRUE) . "')";

        return $truthy ? $test : "NOT ({$test})";
    }

    /** A real yyyy-mm-dd day, or null. */
    public static function day(string $value): ?\DateTimeImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day && $day->format('Y-m-d') === $value ? $day : null;
    }

    public static function join($value): string
    {
        return $value === 'or' ? 'or' : 'and';
    }

    /**
     * An Advance filter rule with its operator and values checked, or null. Values are scalars of at most MAX_VALUE
     * characters: numbers for number operators, real yyyy-mm-dd days for date operators.
     *
     * @return ?array{column: array, op: string, values: list<string>, flag: bool}
     */
    public static function rule(array $column, array $rule, bool $flag): ?array
    {
        $op = is_string($rule['op'] ?? null) ? $rule['op'] : '';
        $arity = self::ADVANCED_OPS[$op] ?? null;
        if (! $arity) {
            return null;
        }

        $raw = $rule['value'] ?? null;
        $values = match ($arity) {
            'none' => [],
            'one' => [$raw],
            'two' => is_array($raw) && count($raw) === 2 ? array_values($raw) : null,
            'many' => is_array($raw) && count($raw) >= 1 && count($raw) <= self::MAX_LIST ? array_values($raw) : null,
        };
        if ($values === null) {
            return null;
        }

        $out = [];
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return null;
            }
            $value = trim((string) $value);
            if ($value === '' || mb_strlen($value) > self::MAX_VALUE) {
                return null;
            }
            if (isset(self::NUMBER_OPS[$op]) && ! is_numeric($value)) {
                return null;
            }
            if (isset(self::DATE_OPS[$op]) && ! self::day($value)) {
                return null;
            }
            $out[] = $value;
        }

        return ['column' => $column, 'op' => $op, 'values' => $out, 'flag' => $flag];
    }
}
