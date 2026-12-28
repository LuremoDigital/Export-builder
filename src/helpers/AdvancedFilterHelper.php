<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use craft\helpers\Db;

final class AdvancedFilterHelper
{
    public const OP_EQ = 'eq';
    public const OP_NOT_EQ = 'neq';
    public const OP_CONTAINS = 'contains';
    public const OP_GT = 'gt';
    public const OP_LT = 'lt';
    public const OP_EMPTY = 'empty';
    public const OP_NOT_EMPTY = 'notEmpty';

    /** Operators that need no value. */
    private const UNARY = [self::OP_EMPTY, self::OP_NOT_EMPTY];

    /**
     * @return array<int, array{value:string,label:string}>
     */
    public static function operatorsForType(string $type): array
    {
        return array_map(
            static fn(string $operator): array => [
                'value' => $operator,
                'label' => self::operatorLabel($operator, $type),
            ],
            self::operatorValuesForType($type)
        );
    }

    /**
     * @return string[]
     */
    public static function operatorValuesForType(string $type): array
    {
        return match ($type) {
            'text' => [self::OP_CONTAINS, self::OP_EQ, self::OP_NOT_EQ, self::OP_EMPTY, self::OP_NOT_EMPTY],
            'number', 'date' => [self::OP_EQ, self::OP_GT, self::OP_LT, self::OP_EMPTY, self::OP_NOT_EMPTY],
            'option' => [self::OP_EQ, self::OP_NOT_EQ, self::OP_EMPTY, self::OP_NOT_EMPTY],
            'field' => [self::OP_EQ, self::OP_EMPTY, self::OP_NOT_EMPTY],
            'boolean' => [self::OP_EQ],
            default => [],
        };
    }

    public static function operatorLabel(string $operator, string $type = 'text'): string
    {
        return match ($operator) {
            self::OP_EQ => $type === 'date' ? 'is on' : 'is',
            self::OP_NOT_EQ => 'is not',
            self::OP_CONTAINS => 'contains',
            self::OP_GT => $type === 'date' ? 'is after' : 'is greater than',
            self::OP_LT => $type === 'date' ? 'is before' : 'is less than',
            self::OP_EMPTY => 'is empty',
            self::OP_NOT_EMPTY => 'is not empty',
            default => $operator,
        };
    }

    public static function needsValue(string $operator): bool
    {
        return !in_array($operator, self::UNARY, true);
    }

    /**
     * Turns a condition into a Craft query param, or null if the value cannot be used with it.
     *
     * Values are escaped, so "Smith, John" or "not found" is matched literally
     * instead of being read as Craft query syntax.
     *
     * @return string|bool|array<int, string>|null
     */
    public static function queryParamForCondition(string $operator, string $value, string $type = 'text'): string|bool|array|null
    {
        if ($operator === self::OP_EMPTY || $operator === self::OP_NOT_EMPTY) {
            return $operator === self::OP_EMPTY ? ':empty:' : ':notempty:';
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return match ($type) {
            'boolean' => $operator === self::OP_EQ ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null,
            'number' => is_numeric($value) ? self::comparison($operator, $value) : null,
            'date' => self::dateParam($operator, DateFilterHelper::normalizeDateInput($value)),
            default => match ($operator) {
                self::OP_EQ => Db::escapeParam($value),
                self::OP_NOT_EQ => 'not ' . Db::escapeParam($value),
                self::OP_CONTAINS => '*' . Db::escapeParam($value) . '*',
                default => null,
            },
        };
    }

    public static function isSafeHandle(string $handle): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $handle) === 1
            && !in_array($handle, self::reservedQueryHandles(), true);
    }

    private static function comparison(string $operator, string $value): ?string
    {
        return match ($operator) {
            self::OP_EQ => $value,
            self::OP_GT => '> ' . $value,
            self::OP_LT => '< ' . $value,
            default => null,
        };
    }

    /**
     * @return string|array<int, string>|null
     */
    private static function dateParam(string $operator, ?string $date): string|array|null
    {
        if ($date === null) {
            return null;
        }

        return match ($operator) {
            self::OP_EQ => ['and', '>= ' . $date . ' 00:00:00', '<= ' . $date . ' 23:59:59'],
            self::OP_GT => '> ' . $date . ' 23:59:59',
            self::OP_LT => '< ' . $date . ' 00:00:00',
            default => null,
        };
    }

    /**
     * @return string[]
     */
    private static function reservedQueryHandles(): array
    {
        return [
            'andWhere',
            'anyStatus',
            'asArray',
            'batch',
            'cache',
            'count',
            'exists',
            'fixedOrder',
            'ids',
            'limit',
            'offset',
            'orderBy',
            'relatedTo',
            'search',
            'site',
            'status',
            'where',
            'with',
        ];
    }
}
