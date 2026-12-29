<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\errors\FieldNotFoundException;
use craft\events\ElementIndexTableAttributeEvent;
use craft\fieldlayoutelements\CustomField;
use DateTimeInterface;
use Luremo\DataExportBuilder\models\ExportField;
use yii\base\Event;
use yii\base\InvalidCallException;
use yii\base\UnknownPropertyException;

/**
 * Reads the columns of Craft's own element lists.
 */
final class TableColumnHelper
{
    /** @var array<string, FieldInterface|false> element class and layout element uid => its field */
    private static array $fields = [];

    /**
     * The columns of a list, as Craft shows them. Craft leaves out what this user may not see.
     *
     * @param class-string<ElementInterface> $elementType
     * @param string[]|null $attributes the columns that the user chose, or null for the default ones
     * @return ExportField[]
     */
    public static function columns(string $elementType, string $source, ?array $attributes): array
    {
        return array_map(
            static fn(array $column): ExportField => new ExportField([
                'fieldPath' => $column[0],
                'columnLabel' => (string)($column[1]['label'] ?? '') ?: $column[0],
            ]),
            Craft::$app->getElementSources()->getTableAttributes($elementType, $source, $attributes)
        );
    }

    /**
     * Has related elements loaded per batch, the way the list itself does it.
     *
     * @param ExportField[] $columns
     */
    public static function prepareQuery(ElementQueryInterface $query, array $columns): void
    {
        $elementType = $query->elementType;
        // Craft only lets element types call this, and there is no public way to it.
        $prepare = \Closure::bind(
            static fn(string $attribute) => $elementType::prepElementQueryForTableAttribute($query, $attribute),
            null,
            $elementType
        );

        foreach ($columns as $column) {
            $event = new ElementIndexTableAttributeEvent(['query' => $query, 'attribute' => $column->fieldPath]);
            Event::trigger($elementType, Element::EVENT_PREP_QUERY_FOR_TABLE_ATTRIBUTE, $event);
            if (!$event->handled) {
                $prepare($column->fieldPath);
            }
            // Craft skips a field with its own handle in one entry type. In an export that is a query for every row.
            if (str_starts_with($column->fieldPath, 'fieldInstance:')) {
                self::fieldInstance($elementType, substr($column->fieldPath, strlen('fieldInstance:')))?->modifyElementIndexQuery($query);
            }
        }
    }

    /**
     * The value of a cell: real numbers, dates and complete lists where Craft has them, or else the text in the list.
     */
    public static function value(ElementInterface $element, string $attribute): mixed
    {
        if (preg_match('/^(field|fieldInstance|contentBlock):([^.]+)(?:\.(.+))?$/', $attribute, $matches)) {
            $handle = self::fieldHandle($element, $matches[1], $matches[2]);
            if ($handle === null) {
                return '';
            }

            $value = $element->hasEagerLoadedElements($handle) ? $element->getEagerLoadedElements($handle) : $element->getFieldValue($handle);

            if (isset($matches[3])) {
                return $value instanceof ElementInterface ? self::value($value, $matches[3]) : '';
            }

            return self::normalize($value);
        }

        // These cells only have an icon, or an address with line breaks in it.
        switch ($attribute) {
            case 'title':
                return $element->getUiLabel();
            case 'link':
                return (string)$element->getUrl();
            case 'uri':
                return (string)$element->uri;
            case 'is2faEnabled':
                return FieldValueHelper::normalizeResolvedValue(Craft::$app->getAuth()->hasActiveMethod($element));
        }

        try {
            $value = $element->$attribute;
        } catch (UnknownPropertyException|InvalidCallException) {
            // Only the list knows this column. canGetProperty() is not always right about that.
            $value = null;
        }

        return self::isData($value) ? self::normalize($value) : self::text($element->getAttributeHtml($attribute));
    }

    public static function text(string $html): string
    {
        // An icon can hold a title or initials.
        $html = (string)preg_replace('/<svg\b.*?<\/svg>/is', '', $html);
        $text = strip_tags((string)preg_replace('/<(?:br|\/(?:li|p|div|t[dhr]|d[dt]))\b/i', ' $0', $html));

        return trim((string)preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** Elements get the name that the list shows, which can be another one than in a saved export. */
    private static function normalize(mixed $value): mixed
    {
        $elements = match (true) {
            $value instanceof ElementInterface => [$value],
            $value instanceof ElementQueryInterface, $value instanceof ElementCollection => $value->all(),
            is_array($value) && reset($value) instanceof ElementInterface => $value,
            default => null,
        };

        return $elements !== null
            ? implode(FieldValueHelper::DEFAULT_SEPARATOR, array_map(static fn(ElementInterface $element): string => $element->getUiLabel(), $elements))
            : FieldValueHelper::normalizeResolvedValue($value);
    }

    private static function isData(mixed $value): bool
    {
        return is_int($value) || is_float($value) || is_bool($value)
            || $value instanceof DateTimeInterface
            || $value instanceof ElementInterface
            || $value instanceof ElementQueryInterface
            || $value instanceof ElementCollection
            || (is_array($value) && reset($value) instanceof ElementInterface);
    }

    /**
     * The handle that a column has in this element, or null when the element does not have that field.
     */
    private static function fieldHandle(ElementInterface $element, string $type, string $uid): ?string
    {
        $handle = ($type === 'field' ? Craft::$app->getFields()->getFieldByUid($uid) : self::fieldInstance($element::class, $uid))?->handle;

        // Entry types can share a handle for different fields. The list then shows both in one column.
        return $handle !== null && $element->getFieldLayout()?->getFieldByHandle($handle) !== null ? $handle : null;
    }

    /** @param class-string<ElementInterface> $elementType */
    private static function fieldInstance(string $elementType, string $uid): ?FieldInterface
    {
        return (self::$fields["$elementType $uid"] ??= (static function() use ($elementType, $uid): FieldInterface|false {
            foreach (Craft::$app->getFields()->getLayoutsByType($elementType) as $layout) {
                $element = $layout->getElementByUid($uid);
                if ($element instanceof CustomField) {
                    try {
                        return $element->getField();
                    } catch (FieldNotFoundException) {
                    }
                }
            }

            return false;
        })()) ?: null;
    }
}
