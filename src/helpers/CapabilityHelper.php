<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use Craft;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\Tag;
use craft\elements\User;
use Luremo\DataExportBuilder\Plugin;

final class CapabilityHelper
{
    public const FEATURE_COMMERCE_ORDERS = 'commerceOrders';
    public const FEATURE_ADVANCED_QUEUE = 'advancedQueue';
    public const FEATURE_XLSX = 'xlsx';
    public const FEATURE_SCHEDULES = 'schedules';
    public const FEATURE_DELIVERY = 'delivery';
    public const FEATURE_NEW_ROWS = 'newRows';
    public const FEATURE_CUSTOM_COLUMNS = 'customColumns';
    public const FEATURE_FORM_SUBMISSIONS = 'formSubmissions';
    public const ELEMENT_TYPE_WHEELFORM_SUBMISSIONS = 'wheelform-submissions';
    public const ELEMENT_TYPE_FORMIE_SUBMISSIONS = 'formie-submissions';
    public const ELEMENT_TYPE_PRODUCTS = 'products';
    public const ELEMENT_TYPE_VARIANTS = 'variants';

    public static function getEdition(): string
    {
        if (isset(Plugin::$plugin)) {
            foreach (array_reverse(Plugin::editions()) as $edition) {
                if (Plugin::$plugin->is($edition)) {
                    return $edition;
                }
            }
        }

        return Plugin::EDITION_LITE;
    }

    public static function isProEdition(): bool
    {
        return isset(Plugin::$plugin) && Plugin::$plugin->is(Plugin::EDITION_PRO);
    }

    public static function isCommerceInstalled(): bool
    {
        return class_exists(\craft\commerce\elements\Order::class) && self::isPluginEnabled('commerce');
    }

    public static function isWheelFormInstalled(): bool
    {
        return class_exists(\wheelform\db\Form::class)
            && class_exists(\wheelform\db\Message::class)
            && self::isPluginEnabled('wheelform');
    }

    public static function isFormieInstalled(): bool
    {
        return class_exists(\verbb\formie\elements\Form::class)
            && class_exists(\verbb\formie\elements\Submission::class)
            && self::isPluginEnabled('formie');
    }

    public static function hasFeature(string $feature): bool
    {
        return self::editionHasFeature(self::getEdition(), $feature);
    }

    public static function editionHasFeature(string $edition, string $feature): bool
    {
        return match ($feature) {
            self::FEATURE_COMMERCE_ORDERS,
            self::FEATURE_ADVANCED_QUEUE,
            self::FEATURE_XLSX,
            self::FEATURE_SCHEDULES,
            self::FEATURE_DELIVERY,
            self::FEATURE_NEW_ROWS,
            self::FEATURE_CUSTOM_COLUMNS,
            self::FEATURE_FORM_SUBMISSIONS => $edition === Plugin::EDITION_PRO,
            default => true,
        };
    }

    public static function supportsFormat(string $format): bool
    {
        return self::supportsFormatForEdition(self::getEdition(), $format);
    }

    public static function supportsFormatForEdition(string $edition, string $format): bool
    {
        return ExportFormatHelper::isAvailableForEdition($format, $edition);
    }

    public static function supportsElementTypeHandle(string $handle): bool
    {
        if (in_array($handle, ['orders', self::ELEMENT_TYPE_PRODUCTS, self::ELEMENT_TYPE_VARIANTS], true)) {
            return self::isCommerceInstalled() && self::hasFeature(self::FEATURE_COMMERCE_ORDERS);
        }

        if ($handle === self::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS) {
            return self::isWheelFormInstalled() && self::hasFeature(self::FEATURE_FORM_SUBMISSIONS);
        }

        if ($handle === self::ELEMENT_TYPE_FORMIE_SUBMISSIONS) {
            return self::isFormieInstalled() && self::hasFeature(self::FEATURE_FORM_SUBMISSIONS);
        }

        return in_array($handle, ['entries', 'users', 'categories', 'tags', 'assets'], true);
    }

    /**
     * The types of data that can be exported on this site with this edition.
     *
     * @return array<string, array{label:string,class:class-string}>
     */
    public static function supportedElementTypes(): array
    {
        $types = [];
        foreach (self::allElementTypes() as $type) {
            if ($type['available']) {
                $types[$type['handle']] = ['label' => $type['label'], 'class' => $type['class']];
            }
        }

        return $types;
    }

    /**
     * Every type of data that this site has, also if it needs the Pro edition.
     *
     * @return array<int, array{handle:string,label:string,class:class-string,available:bool}>
     */
    public static function allElementTypes(): array
    {
        $types = [
            'entries' => ['Entries', Entry::class],
            'users' => ['Users', User::class],
            'categories' => ['Categories', Category::class],
            'tags' => ['Tags', Tag::class],
            'assets' => ['Assets', Asset::class],
        ];

        if (self::isCommerceInstalled()) {
            $types['orders'] = ['Orders', \craft\commerce\elements\Order::class];
            $types[self::ELEMENT_TYPE_PRODUCTS] = ['Products', \craft\commerce\elements\Product::class];
            $types[self::ELEMENT_TYPE_VARIANTS] = ['Variants', \craft\commerce\elements\Variant::class];
        }

        if (self::isFormieInstalled()) {
            $types[self::ELEMENT_TYPE_FORMIE_SUBMISSIONS] = ['Formie submissions', \verbb\formie\elements\Submission::class];
        }

        if (self::isWheelFormInstalled()) {
            $types[self::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS] = ['Wheel Form submissions', \wheelform\db\Message::class];
        }

        return array_map(static fn(string $handle, array $type): array => [
            'handle' => $handle,
            'label' => Plugin::t($type[0]),
            'class' => $type[1],
            'available' => self::supportsElementTypeHandle($handle),
        ], array_keys($types), $types);
    }

    private static function isPluginEnabled(string $handle): bool
    {
        try {
            $plugins = Craft::$app->getPlugins();
            return $plugins->isPluginInstalled($handle) && $plugins->isPluginEnabled($handle);
        } catch (\Throwable) {
            return false;
        }
    }
}
