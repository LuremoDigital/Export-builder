<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\helpers\AdvancedFilterHelper;
use Luremo\DataExportBuilder\helpers\FilterApplier;
use Luremo\DataExportBuilder\helpers\FilterSpecMapper;
use PHPUnit\Framework\TestCase;

final class FilterSpecMapperTest extends TestCase
{
    public function testMapsSavedFiltersToSafeQueryPlan(): void
    {
        $plan = FilterSpecMapper::toPlan(
            [
                'statuses' => ['live', 'bogus'],
                'keyword' => '  accounting  ',
                'fieldConditions' => [
                    ['field' => 'title', 'operator' => 'contains', 'value' => 'spring'],
                    ['field' => 'limit', 'operator' => 'eq', 'value' => '100'],
                    ['field' => 'summary', 'operator' => 'contains', 'value' => 'a,b'],
                    ['field' => 'summary', 'operator' => 'notEmpty', 'value' => ''],
                ],
                'relations' => [
                    ['field' => 'topics', 'targetIds' => ['7', '7', 'nope', '9']],
                    ['field' => 'missing', 'targetIds' => ['12']],
                ],
            ],
            [
                ['handle' => 'title', 'operators' => [['value' => 'eq'], ['value' => 'contains'], ['value' => 'notEmpty']]],
                ['handle' => 'summary', 'operators' => [['value' => 'contains'], ['value' => 'notEmpty']]],
                ['handle' => 'limit', 'operators' => [['value' => 'eq']]],
            ],
            [
                ['handle' => 'topics'],
            ],
            [
                ['value' => 'live'],
                ['value' => 'disabled'],
            ]
        );

        self::assertSame(['live'], $plan['statuses']);
        self::assertSame('accounting', $plan['keyword']);
        self::assertSame([
            [
                'field' => 'title',
                'operator' => 'contains',
                'value' => 'spring',
                'param' => '*spring*',
            ],
            [
                'field' => 'summary',
                'operator' => 'contains',
                'value' => 'a,b',
                'param' => '*a\,b*',
            ],
            [
                'field' => 'summary',
                'operator' => 'notEmpty',
                'value' => '',
                'param' => ':notempty:',
            ],
        ], $plan['fieldConditions']);
        self::assertSame([
            [
                'field' => 'topics',
                'targetIds' => [7, 9],
            ],
        ], $plan['relations']);
    }

    public function testEmptyAllowedListsFailClosed(): void
    {
        $plan = FilterSpecMapper::toPlan(
            [
                'statuses' => ['live'],
                'keyword' => 'needle',
                'fieldConditions' => [
                    ['field' => 'title', 'operator' => 'eq', 'value' => 'Hello'],
                ],
                'relations' => [
                    ['field' => 'topics', 'targetIds' => ['7']],
                ],
            ],
            [],
            [],
            [],
            false,
            false
        );

        self::assertSame([], $plan['statuses']);
        self::assertSame('', $plan['keyword']);
        self::assertSame([], $plan['fieldConditions']);
        self::assertSame([], $plan['relations']);
    }

    public function testRelationFiltersAreNotSilentlyTruncated(): void
    {
        $relations = [];
        for ($index = 1; $index <= 6; $index++) {
            $relations[] = ['field' => 'topics', 'targetIds' => [(string)$index]];
        }

        $plan = FilterSpecMapper::toPlan(
            [
                'relations' => $relations,
            ],
            [],
            [
                ['handle' => 'topics'],
            ],
            []
        );

        self::assertCount(6, $plan['relations']);
        self::assertSame([6], $plan['relations'][5]['targetIds']);
    }

    public function testFiltersThatCannotBeAppliedAreNamed(): void
    {
        $filters = [
            'statuses' => ['live', 'archived'],
            'fieldConditions' => [
                ['field' => 'title', 'operator' => 'contains', 'value' => 'spring'],
                ['field' => 'title', 'operator' => 'contains', 'value' => ''],
                ['field' => 'gone', 'operator' => 'eq', 'value' => 'x'],
            ],
            'relations' => [
                ['field' => 'topics', 'targetIds' => [7]],
                ['field' => 'authors', 'targetIds' => []],
            ],
        ];
        $plan = FilterSpecMapper::toPlan(
            $filters,
            [['handle' => 'title', 'type' => 'text', 'operators' => [['value' => 'contains']]]],
            [['handle' => 'topics'], ['handle' => 'authors']],
            [['value' => 'live']]
        );

        self::assertSame(
            ['archived', 'Title', 'gone', 'Authors'],
            FilterSpecMapper::unusable($filters, $plan, ['title' => 'Title', 'topics' => 'Topics', 'authors' => 'Authors'])
        );
    }

    public function testValuesAreMatchedLiterally(): void
    {
        $param = AdvancedFilterHelper::queryParamForCondition(...);

        self::assertSame('not \*', $param('neq', '*'));
        self::assertSame('\not found', $param('eq', 'not found'));
        self::assertTrue($param('eq', '1', 'boolean'));
        self::assertFalse($param('eq', '0', 'boolean'));
        self::assertNull($param('eq', 'maybe', 'boolean'));
        self::assertNull($param('gt', 'ten', 'number'));
        self::assertSame(['and', '>= 2026-03-24 00:00:00', '<= 2026-03-24 23:59:59'], $param('eq', '2026-03-24', 'date'));
    }

    public function testACustomFieldIsNotMistakenForAColumnOfAnotherType(): void
    {
        $query = new class() {
            public ?string $reference = null;

            public function reference(string $value): void
            {
                $this->reference = $value;
            }
        };
        FilterApplier::applyTo($query, [
            'statuses' => [],
            'keyword' => '',
            'fieldConditions' => [['field' => 'reference', 'operator' => 'eq', 'param' => 'ABC']],
            'relations' => [],
        ], 'entries');

        self::assertSame('ABC', $query->reference);
    }

    public function testCombinesConditionsOnOneField(): void
    {
        self::assertSame('> 5', FilterApplier::combine(['> 5']));
        self::assertSame(['and', '> 5', '< 9'], FilterApplier::combine(['> 5', '< 9']));
        self::assertSame(['and', '>= a', '<= b', '< c'], FilterApplier::combine([['and', '>= a', '<= b'], '< c']));
        self::assertSame(['and', 'And then'], FilterApplier::combine(['And then']));
        self::assertSame(['and', '*Smith, John*', 'not Smith, Jane'], FilterApplier::combine(['*Smith\, John*', 'not Smith\, Jane']));
        self::assertTrue(FilterApplier::combine([true, true]));
        self::assertNull(FilterApplier::combine([true, false]));
    }
}
