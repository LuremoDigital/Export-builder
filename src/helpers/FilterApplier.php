<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use craft\helpers\Db;

final class FilterApplier
{
    /**
     * Craft's own setters for these compare in ways that do not fit every operator:
     * an order number only matches as a whole, and "is not" leaves out empty values.
     */
    private const COLUMNS = [
        'title' => 'elements_sites.title',
        'slug' => 'elements_sites.slug',
        'uri' => 'elements_sites.uri',
        'username' => 'users.username',
        'fullName' => 'users.fullName',
        'number' => 'commerce_orders.number',
        'reference' => 'commerce_orders.reference',
        'couponCode' => 'commerce_orders.couponCode',
    ];

    /**
     * @param array{
     *     statuses:string[],
     *     keyword:string,
     *     fieldConditions:array<int, array{field:string,param:string|bool|array}>,
     *     relations:array<int, array{field:string,targetIds:int[]}>
     * } $plan
     */
    public static function applyTo(mixed $query, array $plan, string $elementType): void
    {
        if ($plan['statuses'] !== []) {
            self::applyStatuses($query, $plan['statuses'], $elementType);
        }

        if ($plan['keyword'] !== '' && method_exists($query, 'search')) {
            $query->search($plan['keyword']);
        }

        self::applyConditions($query, $plan['fieldConditions']);

        foreach ($plan['relations'] as $index => $relation) {
            $criteria = [
                'field' => $relation['field'],
                'targetElement' => $relation['targetIds'],
            ];

            if ($index === 0 && method_exists($query, 'relatedTo')) {
                $query->relatedTo($criteria);
                continue;
            }

            if (method_exists($query, 'andRelatedTo')) {
                $query->andRelatedTo($criteria);
            }
        }
    }

    /**
     * @param array<int, array{field:string,operator:string,param:string|bool|array}> $conditions
     */
    private static function applyConditions(mixed $query, array $conditions): void
    {
        $params = [];
        foreach ($conditions as $condition) {
            $handle = $condition['field'];
            if (!AdvancedFilterHelper::isSafeHandle($handle)) {
                continue;
            }

            if (!isset(self::COLUMNS[$handle])) {
                $params[$handle][] = $condition['param'];
                continue;
            }

            $column = self::COLUMNS[$handle];
            // In an array, a value that starts with "and" or "or" is not read as an operator.
            $where = Db::parseParam($column, ['and', $condition['param']], caseInsensitive: true);
            $query->andWhere($condition['operator'] === AdvancedFilterHelper::OP_NOT_EQ ? ['or', [$column => null], $where] : $where);
        }

        foreach ($params as $handle => $values) {
            $param = self::combine($values);
            if ($param === null) {
                $query->andWhere('0=1');
            } else {
                $query->{$handle}($param);
            }
        }
    }

    /**
     * A field has one setter, and a second call would replace the first condition.
     *
     * @param array<int, string|bool|array<int, string>> $params
     * @return string|bool|array<int, string>|null null if no value can match every condition
     */
    public static function combine(array $params): string|bool|array|null
    {
        $first = $params[0];
        if (is_bool($first)) {
            return array_unique($params, SORT_REGULAR) === [$first] ? $first : null;
        }

        if (count($params) === 1 && (!is_string($first) || preg_match('/^(and|or)\s/i', $first) !== 1)) {
            return $first;
        }

        $combined = ['and'];
        foreach ($params as $param) {
            array_push($combined, ...(is_array($param) ? array_slice($param, 1) : [$param]));
        }

        return $combined;
    }

    /**
     * @param string[] $statuses
     */
    private static function applyStatuses(mixed $query, array $statuses, string $elementType): void
    {
        if ($elementType === 'orders' && method_exists($query, 'orderStatus')) {
            $query->orderStatus($statuses);

            return;
        }

        if (method_exists($query, 'status')) {
            $query->status($statuses);
        }
    }
}
