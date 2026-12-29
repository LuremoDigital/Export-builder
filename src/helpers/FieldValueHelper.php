<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\MoneyHelper;
use DateTimeInterface;
use Luremo\DataExportBuilder\models\ExportField;
use Money\Money;
use Stringable;
use Traversable;
use verbb\formie\base\FieldValueInterface as FormieFieldValueInterface;
use verbb\formie\elements\Submission as FormieSubmission;
use wheelform\db\Message as WheelformMessage;
use wheelform\db\MessageValue as WheelformMessageValue;
use yii\base\BaseObject;

final class FieldValueHelper
{
    public const DATE_FORMAT = 'Y-m-d H:i:s';
    public const DEFAULT_SEPARATOR = ', ';

    /** Selectable date formats => their Excel counterpart. */
    public const DATE_FORMATS = [
        self::DATE_FORMAT => 'yyyy-mm-dd hh:mm:ss',
        'Y-m-d' => 'yyyy-mm-dd',
        'd-m-Y' => 'dd-mm-yyyy',
        'd/m/Y' => 'dd/mm/yyyy',
        'm/d/Y' => 'mm/dd/yyyy',
        'd.m.Y' => 'dd.mm.yyyy',
        'd-m-Y H:i' => 'dd-mm-yyyy hh:mm',
        'c' => 'yyyy-mm-dd hh:mm:ss',
    ];

    /**
     * Named flat-text normalization mode used by XML: scalars stay scalar,
     * booleans become "true"/"false", null becomes "", and arrays/relations
     * flatten to human-readable comma-separated strings.
     *
     * Note: this constant names the existing default (non-JSON) behavior of
     * normalizeResolvedValue() — every branch below only distinguishes
     * `$format === 'json'`. It exists so XML callers state their intent
     * explicitly; if a format-specific branch is ever added, flatText must
     * keep this CSV-like flattening contract (see FieldValueHelperTest).
     */
    public const MODE_FLAT_TEXT = 'flatText';
    public const MODE_XLSX = 'xlsx';

    public static function resolveFieldValue(
        mixed $context,
        string $fieldPath,
        string $format = 'csv',
        string $arraySeparator = ', ',
        ?int $decimalPlaces = null,
        string $dateFormat = self::DATE_FORMAT
    ): mixed
    {
        if ($context instanceof FormieSubmission && self::formieSubmissionHasFieldPath($context, $fieldPath)) {
            return self::normalizeResolvedValue($context->getFieldValue($fieldPath), $format, $arraySeparator, $decimalPlaces, $dateFormat);
        }

        $segments = array_values(array_filter(explode('.', $fieldPath), static fn(string $segment): bool => $segment !== ''));
        $value = $context;

        foreach ($segments as $segment) {
            $value = self::drillInto($value, $segment);
        }

        return self::normalizeResolvedValue($value, $format, $arraySeparator, $decimalPlaces, $dateFormat);
    }

    /**
     * Finds the columns whose field was renamed or deleted. They would be empty without a reason.
     *
     * @param ExportField[] $fields
     * @param string[] $knownPaths the fields that the editor offers for this export
     * @return ExportField[]
     */
    public static function missingColumns(mixed $element, array $fields, array $knownPaths): array
    {
        if (!$element instanceof Element) {
            return [];
        }

        return array_values(array_filter($fields, static function(ExportField $field) use ($element, $knownPaths): bool {
            foreach ($field->getSourcePaths() as $path) {
                $name = explode('.', $path)[0];
                if (!$element->canGetProperty($name) && !$element->hasMethod($name)) {
                    return true;
                }
                // "author.email" can be empty for a good reason. A path that the editor does not know can still have a value.
                if ($name !== $path && !in_array($path, $knownPaths, true) && self::resolveFieldValue($element, $path) === '') {
                    return true;
                }
            }

            return false;
        }));
    }

    public static function normalizeResolvedValue(
        mixed $value,
        string $format = 'csv',
        string $arraySeparator = ', ',
        ?int $decimalPlaces = null,
        string $dateFormat = self::DATE_FORMAT
    ): mixed
    {
        // Excel gets real numbers, dates and booleans. Lists become text, like in CSV.
        if ($format === self::MODE_XLSX) {
            if (is_int($value) || is_float($value) || is_bool($value) || $value instanceof DateTimeInterface) {
                return $value;
            }

            $format = 'csv';
        }

        $structuredValues = $format === 'json';

        if ($value instanceof ElementQueryInterface) {
            $value = $value->all();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format($dateFormat);
        }

        if (is_bool($value)) {
            return $structuredValues ? $value : ($value ? 'true' : 'false');
        }

        if ($value === null) {
            return $structuredValues ? null : '';
        }

        if ($value instanceof Money) {
            $money = ['amount' => (string)MoneyHelper::toDecimal($value), 'currency' => $value->getCurrency()->getCode()];

            return $structuredValues ? $money : $money['currency'] . ' ' . $money['amount'];
        }

        if ($value instanceof ElementInterface) {
            return $structuredValues ? self::normalizeElementForJson($value) : self::labelElementForCsv($value);
        }

        if ($value instanceof Traversable) {
            $value = iterator_to_array($value, false);
        }

        if (is_array($value)) {
            $normalized = array_values(array_map(
                static fn(mixed $item): mixed => self::normalizeResolvedValue($item, $format, $arraySeparator, $decimalPlaces, $dateFormat),
                $value
            ));

            if ($structuredValues) {
                return $normalized;
            }

            $flattened = array_map(static function (mixed $item): string {
                if (is_array($item)) {
                    return json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                }

                return (string)$item;
            }, $normalized);

            $filled = array_filter($flattened, static fn(string $item): bool => $item !== '');
            // With its own separator, a list lines up with its neighbours: the second SKU
            // belongs to the second quantity, so a blank keeps its place.
            if ($filled === [] || $arraySeparator === self::DEFAULT_SEPARATOR) {
                $flattened = $filled;
            }

            return implode($arraySeparator, $flattened);
        }

        if ($value instanceof FormieFieldValueInterface) {
            if ($structuredValues) {
                return array_filter(
                    get_object_vars($value),
                    static fn(mixed $item): bool => $item !== null && $item !== '' && $item !== []
                );
            }

            return $value instanceof Stringable
                ? (string)$value
                : (json_encode(get_object_vars($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        }

        if ($value instanceof Stringable) {
            return (string)$value;
        }

        if ($format !== 'json' && $decimalPlaces !== null && (is_int($value) || is_float($value))) {
            return number_format((float)$value, $decimalPlaces, '.', '');
        }

        if (is_scalar($value)) {
            return $value;
        }

        if (is_object($value)) {
            if ($structuredValues) {
                return get_object_vars($value);
            }

            return method_exists($value, '__toString') ? (string)$value : json_encode(get_object_vars($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $structuredValues ? null : '';
    }

    private static function drillInto(mixed $context, string $segment): mixed
    {
        if ($context instanceof ElementQueryInterface) {
            $context = $context->all();
        }

        if ($context instanceof WheelformMessage) {
            $submissionValue = self::resolveWheelformMessageValue($context, $segment);
            if ($submissionValue !== null) {
                return $submissionValue;
            }
        }

        if ($context instanceof ElementInterface) {
            if (self::elementHasCustomField($context, $segment)) {
                return $context->getFieldValue($segment);
            }

            if ($segment === 'fullName') {
                $fallbackFullName = self::resolveFallbackFullName($context);
                if ($fallbackFullName !== null) {
                    return $fallbackFullName;
                }
            }

            foreach (self::elementGetterMap($context) as $key => $getter) {
                if ($key === $segment) {
                    return $getter();
                }
            }
        }

        if (is_object($context)) {
            if ($segment === 'fullName') {
                $fallbackFullName = self::resolveFallbackFullName($context);
                if ($fallbackFullName !== null) {
                    return $fallbackFullName;
                }
            }

            $getter = 'get' . ucfirst($segment);
            if (method_exists($context, $getter)) {
                return $context->{$getter}();
            }

            if ($context instanceof BaseObject && $context->canGetProperty($segment)) {
                return $context->{$segment};
            }

            if (property_exists($context, $segment)) {
                return $context->{$segment};
            }
        }

        if ($context instanceof Traversable) {
            $context = iterator_to_array($context, false);
        }

        if (is_array($context) && array_key_exists($segment, $context)) {
            return $context[$segment];
        }

        if (is_array($context)) {
            $filtered = array_values(array_filter($context, static fn(mixed $item): bool => self::matchesTypeHandle($item, $segment)));

            if ($filtered !== []) {
                return $filtered;
            }

            return array_values(array_map(
                static fn(mixed $item): mixed => self::drillInto($item, $segment),
                $context
            ));
        }

        return null;
    }

    private static function resolveFallbackFullName(object $context): ?string
    {
        $fullName = self::readObjectProperty($context, 'fullName');
        if (is_string($fullName) && trim($fullName) !== '') {
            return trim($fullName);
        }

        $firstName = self::readObjectProperty($context, 'firstName');
        $lastName = self::readObjectProperty($context, 'lastName');
        $combined = trim(implode(' ', array_filter([
            is_string($firstName) ? trim($firstName) : '',
            is_string($lastName) ? trim($lastName) : '',
        ])));

        if ($combined !== '') {
            return $combined;
        }

        foreach (['friendlyName', 'username', 'email'] as $property) {
            $value = self::readObjectProperty($context, $property);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private static function readObjectProperty(object $context, string $property): mixed
    {
        $getter = 'get' . ucfirst($property);
        if (method_exists($context, $getter)) {
            try {
                return $context->{$getter}();
            } catch (\Throwable) {
            }
        }

        if ($context instanceof BaseObject && $context->canGetProperty($property)) {
            try {
                return $context->{$property};
            } catch (\Throwable) {
            }
        }

        if (property_exists($context, $property)) {
            try {
                return $context->{$property};
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private static function formieSubmissionHasFieldPath(FormieSubmission $submission, string $fieldPath): bool
    {
        $firstSegment = explode('.', $fieldPath, 2)[0] ?? '';

        if ($firstSegment === '') {
            return false;
        }

        $form = $submission->getForm();
        if ($form === null) {
            return false;
        }

        foreach ($form->getPages() as $page) {
            foreach ($page->getRows() as $row) {
                foreach ($row->getFields() as $field) {
                    if (($field->handle ?? null) === $firstSegment) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function resolveWheelformMessageValue(WheelformMessage $message, string $segment): mixed
    {
        return match ($segment) {
            'formId' => $message->form_id,
            default => self::resolveWheelformFieldValue($message, $segment),
        };
    }

    private static function resolveWheelformFieldValue(WheelformMessage $message, string $segment): mixed
    {
        $values = $message->value ?? $message->getValue()->with('field')->all();
        foreach ($values as $value) {
            if (!$value instanceof WheelformMessageValue) {
                continue;
            }

            $field = $value->field;
            if ($field === null || (string)$field->name !== $segment) {
                continue;
            }

            return self::extractWheelformValue($value);
        }

        return null;
    }

    private static function extractWheelformValue(WheelformMessageValue $value): mixed
    {
        $field = $value->field;
        if ($field === null) {
            return $value->value;
        }

        if ($field->type === \wheelform\db\FormField::FILE_SCENARIO) {
            $file = json_decode((string)$value->value, true);

            if (!is_array($file)) {
                return (string)$value->value;
            }

            return (string)($file['assetUrl'] ?? $file['name'] ?? '');
        }

        if ($field->type === \wheelform\db\FormField::LIST_SCENARIO) {
            $decoded = json_decode((string)$value->value, true);

            return is_array($decoded) ? $decoded : (string)$value->value;
        }

        return $value->value;
    }

    private static function elementHasCustomField(ElementInterface $element, string $handle): bool
    {
        $layout = method_exists($element, 'getFieldLayout') ? $element->getFieldLayout() : null;

        return $layout !== null && method_exists($layout, 'getFieldByHandle') && $layout->getFieldByHandle($handle) !== null;
    }

    /**
     * @return array<string, callable(): mixed>
     */
    private static function elementGetterMap(ElementInterface $element): array
    {
        return [
            'author' => static fn(): mixed => method_exists($element, 'getAuthor') ? $element->getAuthor() : null,
            'site' => static fn(): mixed => method_exists($element, 'getSite') ? $element->getSite() : null,
            'section' => static fn(): mixed => method_exists($element, 'getSection') ? $element->getSection() : null,
            'type' => static fn(): mixed => method_exists($element, 'getType') ? $element->getType() : null,
            'folder' => static fn(): mixed => method_exists($element, 'getFolder') ? $element->getFolder() : null,
            'uploader' => static fn(): mixed => method_exists($element, 'getUploader') ? $element->getUploader() : null,
            'group' => static fn(): mixed => method_exists($element, 'getGroup') ? $element->getGroup() : null,
        ];
    }

    private static function matchesTypeHandle(mixed $item, string $segment): bool
    {
        if (!is_object($item)) {
            return false;
        }

        foreach (['type', 'status', 'typeHandle', 'handle'] as $property) {
            if (property_exists($item, $property) && $item->{$property} === $segment) {
                return true;
            }
        }

        if (method_exists($item, 'getType') && is_object($item->getType()) && property_exists($item->getType(), 'handle')) {
            return $item->getType()->handle === $segment;
        }

        return false;
    }

    private static function labelElementForCsv(ElementInterface $element): string
    {
        foreach (['title', 'fullName', 'email', 'username', 'filename', 'name'] as $property) {
            try {
                if (property_exists($element, $property) && $element->{$property}) {
                    return (string)$element->{$property};
                }

                if (method_exists($element, 'canGetProperty') && $element->canGetProperty($property) && $element->{$property}) {
                    return (string)$element->{$property};
                }
            } catch (\Throwable) {
            }
        }

        if (method_exists($element, 'getUrl')) {
            try {
                $url = $element->getUrl();
                if (is_string($url) && $url !== '') {
                    return $url;
                }
            } catch (\Throwable) {
            }
        }

        return sprintf('%s#%s', basename(str_replace('\\', '/', $element::class)), (string)($element->id ?? 'unknown'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeElementForJson(ElementInterface $element): array
    {
        $payload = [
            'id' => $element->id ?? null,
            'uid' => $element->uid ?? null,
            'type' => basename(str_replace('\\', '/', $element::class)),
            'label' => self::labelElementForCsv($element),
        ];

        foreach (['title', 'slug', 'uri', 'url', 'email', 'username', 'filename'] as $property) {
            try {
                if (method_exists($element, 'canGetProperty') && $element->canGetProperty($property)) {
                    $payload[$property] = $element->{$property};
                }
            } catch (\Throwable) {
            }
        }

        return array_filter($payload, static fn(mixed $value): bool => $value !== null && $value !== '');
    }
}
