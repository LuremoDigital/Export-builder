<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\base\EagerLoadingFieldInterface;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\Tag;
use craft\elements\User;
use craft\fields\BaseOptionsField;
use craft\fields\BaseRelationField;
use craft\fields\Lightswitch;
use craft\fields\Matrix;
use Luremo\DataExportBuilder\helpers\AdvancedFilterHelper;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\Plugin;
use verbb\formie\base\CosmeticField as FormieCosmeticField;
use verbb\formie\base\FieldInterface as FormieFieldInterface;
use verbb\formie\base\MultiNestedFieldInterface as FormieMultiNestedFieldInterface;
use verbb\formie\base\SingleNestedFieldInterface as FormieSingleNestedFieldInterface;
use verbb\formie\elements\Form as FormieForm;
use verbb\formie\fields\Date as FormieDateField;
use verbb\formie\fields\Heading as FormieHeadingField;
use verbb\formie\fields\Html as FormieHtmlField;
use verbb\formie\fields\Section as FormieSectionField;
use verbb\formie\fields\Summary as FormieSummaryField;
use wheelform\db\Form as WheelformForm;
use wheelform\db\FormField as WheelformFormField;

final class FieldDiscoveryService extends Component
{
    /**
     * Everything that the editor needs to know about one type of data.
     *
     * @return array<string, mixed>
     */
    public function getDiscoveryPayload(string $elementType, ?string $sourceUid = null, ?int $formId = null): array
    {
        return [
            'elementType' => $elementType,
            'fields' => $this->discoverFields($elementType, $sourceUid, $formId),
            'presets' => Plugin::$plugin->get('presets')->getPresetsForElementType($elementType),
            'sourceLabel' => $this->getSourceLabel($elementType),
            'sources' => $this->getSourceOptions($elementType),
            'sites' => $this->supportsSiteFilter($elementType) ? $this->getSiteOptions() : [],
            'forms' => $this->getFormOptions($elementType),
            'dateFields' => $this->getDateFieldOptions($elementType),
            'statuses' => $this->getStatusOptions($elementType),
            'supportsCompletedFilter' => $elementType === 'orders',
            'supportsKeywordFilter' => $this->supportsKeywordFilter($elementType),
            'filterableFields' => $this->getFilterableFields($elementType, $sourceUid),
            'relationFields' => $this->getRelationFilterFields($elementType, $sourceUid),
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function discoverFields(string $elementType, ?string $sourceUid = null, ?int $formId = null): array
    {
        $definitions = [];

        foreach ($this->nativeFieldDefinitions($elementType) as $field) {
            $definitions[$field['path']] = $field;
        }

        foreach ($this->fieldLayoutsForElementType($elementType, $sourceUid) as $layout) {
            if ($layout === null || !method_exists($layout, 'getCustomFields')) {
                continue;
            }

            foreach ($layout->getCustomFields() as $field) {
                if (!$field instanceof FieldInterface) {
                    continue;
                }

                $this->appendCustomFieldDefinitions($definitions, $field);
            }
        }

        if ($elementType === CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS && $formId !== null && $formId > 0) {
            $this->appendWheelformFieldDefinitions($definitions, $formId);
        }

        if ($elementType === CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS && $formId !== null && $formId > 0) {
            $this->appendFormieFieldDefinitions($definitions, $formId);
        }

        return array_values($definitions);
    }

    /**
     * @param string[] $fieldPaths
     * @param array<string, bool> $customFields handle => whether Craft can eager-load it
     * @return string[]
     */
    public function getEagerLoadPaths(array $fieldPaths, array $customFields = []): array
    {
        $paths = [];

        foreach ($fieldPaths as $path) {
            [$handle, $property] = array_pad(explode('.', $path, 2), 2, null);

            // These are looked up in memory.
            if (in_array($handle, ['section', 'site', 'type', 'group', 'folder', 'orderStatus', 'gateway'], true)) {
                continue;
            }

            // Craft empties a field that is eager-loaded but does not support it.
            if ($customFields[$handle] ?? ($property !== null || $handle === 'author')) {
                $paths[] = $handle;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return array<string, bool> handle => whether Craft can eager-load it
     */
    public function getEagerLoadableFields(string $elementType): array
    {
        $fields = [];
        foreach ($this->fieldLayoutsForElementType($elementType) as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                $fields[$field->handle] = ($fields[$field->handle] ?? true) && $field instanceof EagerLoadingFieldInterface;
            }
        }

        return $fields;
    }

    /**
     * The section, group, volume or product type that an export can be limited to.
     */
    public function getSourceByUid(string $elementType, string $uid): ?object
    {
        foreach ($this->sources($elementType) as $source) {
            if ($source->uid === $uid) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    public function getSourceOptions(string $elementType): array
    {
        $sources = $this->sources($elementType);
        if ($sources === []) {
            return [];
        }

        return array_merge([['label' => Plugin::t('All'), 'value' => '']], array_map(
            static fn(object $source): array => ['label' => Craft::t('site', $source->name), 'value' => $source->uid],
            $sources
        ));
    }

    private function getSourceLabel(string $elementType): string
    {
        return match ($elementType) {
            'entries' => Plugin::t('Section'),
            'users' => Plugin::t('User group'),
            'categories' => Plugin::t('Category group'),
            'tags' => Plugin::t('Tag group'),
            'assets' => Plugin::t('Volume'),
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS, CapabilityHelper::ELEMENT_TYPE_VARIANTS => Plugin::t('Product type'),
            default => '',
        };
    }

    /**
     * @return object[]
     */
    private function sources(string $elementType): array
    {
        return array_values(match ($elementType) {
            'entries' => Craft::$app->getEntries()->getAllSections(),
            'users' => Craft::$app->getUserGroups()->getAllGroups(),
            'categories' => Craft::$app->getCategories()->getAllGroups(),
            'tags' => Craft::$app->getTags()->getAllTagGroups(),
            'assets' => Craft::$app->getVolumes()->getAllVolumes(),
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS, CapabilityHelper::ELEMENT_TYPE_VARIANTS => CapabilityHelper::isCommerceInstalled()
                ? \craft\commerce\Plugin::getInstance()?->getProductTypes()->getAllProductTypes() ?? []
                : [],
            default => [],
        });
    }

    /**
     * The dates that a period can filter on. The first one is the default.
     *
     * @return array<int, array{label:string,value:string}>
     */
    public function getDateFieldOptions(string $elementType): array
    {
        $dates = match ($elementType) {
            'entries' => ['dateCreated' => 'Date created', 'postDate' => 'Post date', 'dateUpdated' => 'Date updated'],
            'users' => ['dateCreated' => 'Date created', 'lastLoginDate' => 'Last login', 'dateUpdated' => 'Date updated'],
            'orders' => ['dateOrdered' => 'Date ordered', 'datePaid' => 'Date paid', 'dateCreated' => 'Date created', 'dateUpdated' => 'Date updated'],
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS => ['dateCreated' => 'Date created', 'postDate' => 'Post date', 'dateUpdated' => 'Date updated'],
            CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS => ['dateCreated' => 'Date submitted'],
            CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS => ['dateCreated' => 'Date submitted', 'dateUpdated' => 'Date updated'],
            default => ['dateCreated' => 'Date created', 'dateUpdated' => 'Date updated'],
        };

        return array_map(
            static fn(string $value, string $label): array => ['label' => Plugin::t($label), 'value' => $value],
            array_keys($dates),
            $dates
        );
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    public function getSiteOptions(): array
    {
        $options = [['label' => Plugin::t('All sites'), 'value' => '']];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = [
                'label' => Craft::t('site', $site->name),
                'value' => $site->uid,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    private function getWheelformFormOptions(): array
    {
        $options = [['label' => Plugin::t('Choose a form'), 'value' => '']];

        if (!CapabilityHelper::isWheelFormInstalled()) {
            return $options;
        }

        foreach (
            WheelformForm::find()
                ->where(['active' => 1, 'save_entry' => 1])
                ->orderBy(['name' => SORT_ASC])
                ->all() as $form
        ) {
            $options[] = [
                'label' => (string)$form->name,
                'value' => (string)$form->id,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    private function getFormieFormOptions(): array
    {
        $options = [['label' => Plugin::t('Choose a form'), 'value' => '']];

        if (!CapabilityHelper::isFormieInstalled()) {
            return $options;
        }

        foreach (FormieForm::find()->status(null)->orderBy(['title' => SORT_ASC])->all() as $form) {
            $options[] = [
                'label' => (string)$form->title,
                'value' => (string)$form->id,
            ];
        }

        return $options;
    }

    /**
     * @return array<int, mixed>
     */
    private function fieldLayoutsForElementType(string $elementType, ?string $sourceUid = null): array
    {
        $sources = $sourceUid !== null && $sourceUid !== ''
            ? array_filter([$this->getSourceByUid($elementType, $sourceUid)])
            : $this->sources($elementType);

        $layouts = match ($elementType) {
            'users' => [Craft::$app->getFields()->getLayoutByType(User::class)],
            'orders' => [Craft::$app->getFields()->getLayoutByType(\craft\commerce\elements\Order::class)],
            'entries' => array_merge(...array_map(
                static fn(object $section): array => array_map(
                    static fn(object $entryType): mixed => $entryType->getFieldLayout(),
                    $section->getEntryTypes()
                ),
                array_values($sources)
            )),
            CapabilityHelper::ELEMENT_TYPE_VARIANTS => array_map(static fn(object $type): mixed => $type->getVariantFieldLayout(), $sources),
            default => array_map(static fn(object $source): mixed => $source->getFieldLayout(), $sources),
        };

        return array_values(array_filter($layouts));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function nativeFieldDefinitions(string $elementType): array
    {
        if ($elementType === CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS) {
            return [
                ['path' => 'id', 'label' => 'Submission ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'formId', 'label' => 'Form ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'read', 'label' => 'Read', 'group' => 'Submission', 'type' => 'boolean'],
                ['path' => 'dateCreated', 'label' => 'Date Created', 'group' => 'Submission', 'type' => 'date'],
            ];
        }

        if ($elementType === CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS) {
            return [
                ['path' => 'id', 'label' => 'Submission ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'formId', 'label' => 'Form ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'status', 'label' => 'Status', 'group' => 'Submission', 'type' => 'text'],
                ['path' => 'statusId', 'label' => 'Status ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'userId', 'label' => 'User ID', 'group' => 'Submission', 'type' => 'number'],
                ['path' => 'ipAddress', 'label' => 'IP Address', 'group' => 'Submission', 'type' => 'text'],
                ['path' => 'isIncomplete', 'label' => 'Incomplete', 'group' => 'Submission', 'type' => 'boolean'],
                ['path' => 'isSpam', 'label' => 'Spam', 'group' => 'Submission', 'type' => 'boolean'],
                ['path' => 'spamReason', 'label' => 'Spam Reason', 'group' => 'Submission', 'type' => 'text'],
                ['path' => 'dateCreated', 'label' => 'Date Created', 'group' => 'Submission', 'type' => 'date'],
                ['path' => 'dateUpdated', 'label' => 'Date Updated', 'group' => 'Submission', 'type' => 'date'],
                ['path' => 'form.title', 'label' => 'Form Title', 'group' => 'Form', 'type' => 'text'],
                ['path' => 'form.handle', 'label' => 'Form Handle', 'group' => 'Form', 'type' => 'text'],
            ];
        }

        $definitions = [
            ['path' => 'id', 'label' => 'ID', 'group' => 'Core', 'type' => 'number'],
            ['path' => 'uid', 'label' => 'UID', 'group' => 'Core', 'type' => 'text'],
            ['path' => 'status', 'label' => 'Status', 'group' => 'Core', 'type' => 'text'],
            ['path' => 'enabled', 'label' => 'Enabled', 'group' => 'Core', 'type' => 'boolean'],
            ['path' => 'dateCreated', 'label' => 'Date Created', 'group' => 'Core', 'type' => 'date'],
            ['path' => 'dateUpdated', 'label' => 'Date Updated', 'group' => 'Core', 'type' => 'date'],
        ];

        return match ($elementType) {
            'entries' => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Entry', 'type' => 'text'],
                ['path' => 'slug', 'label' => 'Slug', 'group' => 'Entry', 'type' => 'text'],
                ['path' => 'uri', 'label' => 'URI', 'group' => 'Entry', 'type' => 'text'],
                ['path' => 'url', 'label' => 'URL', 'group' => 'Entry', 'type' => 'text'],
                ['path' => 'postDate', 'label' => 'Post Date', 'group' => 'Entry', 'type' => 'date'],
                ['path' => 'expiryDate', 'label' => 'Expiry Date', 'group' => 'Entry', 'type' => 'date'],
                ['path' => 'author', 'label' => 'Author', 'group' => 'Relations', 'type' => 'relation'],
                ['path' => 'author.fullName', 'label' => 'Author Full Name', 'group' => 'Relations', 'type' => 'relation'],
                ['path' => 'author.email', 'label' => 'Author Email', 'group' => 'Relations', 'type' => 'relation'],
                ['path' => 'section.name', 'label' => 'Section', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'type.name', 'label' => 'Entry Type', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'section.handle', 'label' => 'Section Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'type.handle', 'label' => 'Entry Type Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
            ]),
            'users' => array_merge($definitions, [
                ['path' => 'username', 'label' => 'Username', 'group' => 'User', 'type' => 'text'],
                ['path' => 'email', 'label' => 'Email', 'group' => 'User', 'type' => 'text'],
                ['path' => 'fullName', 'label' => 'Full Name', 'group' => 'User', 'type' => 'text'],
                ['path' => 'lastLoginDate', 'label' => 'Last Login Date', 'group' => 'User', 'type' => 'date'],
            ]),
            'categories' => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Category', 'type' => 'text'],
                ['path' => 'slug', 'label' => 'Slug', 'group' => 'Category', 'type' => 'text'],
                ['path' => 'uri', 'label' => 'URI', 'group' => 'Category', 'type' => 'text'],
                ['path' => 'url', 'label' => 'URL', 'group' => 'Category', 'type' => 'text'],
                ['path' => 'group.name', 'label' => 'Category Group', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'group.handle', 'label' => 'Category Group Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
            ]),
            'tags' => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Tag', 'type' => 'text'],
                ['path' => 'slug', 'label' => 'Slug', 'group' => 'Tag', 'type' => 'text'],
                ['path' => 'uri', 'label' => 'URI', 'group' => 'Tag', 'type' => 'text'],
                ['path' => 'group.name', 'label' => 'Tag Group', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'group.handle', 'label' => 'Tag Group Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
            ]),
            'assets' => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Asset', 'type' => 'text'],
                ['path' => 'filename', 'label' => 'Filename', 'group' => 'Asset', 'type' => 'text'],
                ['path' => 'kind', 'label' => 'Kind', 'group' => 'Asset', 'type' => 'text'],
                ['path' => 'mimeType', 'label' => 'MIME Type', 'group' => 'Asset', 'type' => 'text'],
                ['path' => 'size', 'label' => 'Size', 'group' => 'Asset', 'type' => 'number'],
                ['path' => 'url', 'label' => 'URL', 'group' => 'Asset', 'type' => 'text'],
                ['path' => 'folder.name', 'label' => 'Folder Name', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'uploader.email', 'label' => 'Uploader Email', 'group' => 'Relations', 'type' => 'relation'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
            ]),
            'orders' => array_merge($definitions, [
                ['path' => 'number', 'label' => 'Order Number', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'reference', 'label' => 'Reference', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'email', 'label' => 'Email', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'currency', 'label' => 'Currency', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'dateOrdered', 'label' => 'Date Ordered', 'group' => 'Order', 'type' => 'date'],
                ['path' => 'orderStatus.name', 'label' => 'Order Status', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'orderStatus.handle', 'label' => 'Order Status Handle', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'isCompleted', 'label' => 'Completed', 'group' => 'Order', 'type' => 'boolean'],
                ['path' => 'couponCode', 'label' => 'Coupon Code', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'shippingMethodName', 'label' => 'Shipping Method', 'group' => 'Order', 'type' => 'text'],
                ['path' => 'totalQty', 'label' => 'Total Quantity', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'itemSubtotal', 'label' => 'Item Subtotal', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'itemTotal', 'label' => 'Item Total', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalDiscount', 'label' => 'Total Discount', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalShippingCost', 'label' => 'Total Shipping', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalTax', 'label' => 'Total Tax', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalTaxIncluded', 'label' => 'Total Tax Included', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalPrice', 'label' => 'Total Price', 'group' => 'Totals', 'type' => 'number'],
                ['path' => 'totalPaid', 'label' => 'Total Paid', 'group' => 'Payment', 'type' => 'number'],
                ['path' => 'paidStatus', 'label' => 'Paid Status', 'group' => 'Payment', 'type' => 'text'],
                ['path' => 'datePaid', 'label' => 'Date Paid', 'group' => 'Payment', 'type' => 'date'],
                ['path' => 'paymentCurrency', 'label' => 'Payment Currency', 'group' => 'Payment', 'type' => 'text'],
                ['path' => 'gateway.name', 'label' => 'Gateway', 'group' => 'Payment', 'type' => 'text'],
                ['path' => 'lineItems.sku', 'label' => 'Line Item SKUs', 'group' => 'Line Items', 'type' => 'list'],
                ['path' => 'lineItems.description', 'label' => 'Line Item Descriptions', 'group' => 'Line Items', 'type' => 'list'],
                ['path' => 'lineItems.qty', 'label' => 'Line Item Quantities', 'group' => 'Line Items', 'type' => 'list'],
                ['path' => 'lineItems.salePrice', 'label' => 'Line Item Prices', 'group' => 'Line Items', 'type' => 'list'],
                ['path' => 'lineItems.total', 'label' => 'Line Item Totals', 'group' => 'Line Items', 'type' => 'list'],
                ['path' => 'transactions.refund.success.paymentAmount', 'label' => 'Refund Amounts', 'group' => 'Refunds', 'type' => 'list'],
                ['path' => 'transactions.refund.success.dateCreated', 'label' => 'Refund Dates', 'group' => 'Refunds', 'type' => 'list'],
                ['path' => 'transactions.refund.success.reference', 'label' => 'Refund References', 'group' => 'Refunds', 'type' => 'list'],
                ['path' => 'transactions.refund.success.paymentCurrency', 'label' => 'Refund Currencies', 'group' => 'Refunds', 'type' => 'list'],
                ['path' => 'site.handle', 'label' => 'Order Site Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'site.language', 'label' => 'Order Site Language', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'customer', 'label' => 'Customer', 'group' => 'Customer', 'type' => 'relation'],
                ['path' => 'customer.fullName', 'label' => 'Customer Full Name', 'group' => 'Customer', 'type' => 'relation'],
                ['path' => 'customer.email', 'label' => 'Customer Email', 'group' => 'Customer', 'type' => 'relation'],
                ['path' => 'customer.username', 'label' => 'Customer Username', 'group' => 'Customer', 'type' => 'relation'],
                ['path' => 'billingAddress.fullName', 'label' => 'Billing Full Name', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.organization', 'label' => 'Billing Organization', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.addressLine1', 'label' => 'Billing Address Line 1', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.addressLine2', 'label' => 'Billing Address Line 2', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.locality', 'label' => 'Billing City', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.administrativeArea', 'label' => 'Billing Region', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.postalCode', 'label' => 'Billing Postal Code', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'billingAddress.countryCode', 'label' => 'Billing Country Code', 'group' => 'Billing Address', 'type' => 'text'],
                ['path' => 'shippingAddress.fullName', 'label' => 'Shipping Full Name', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.organization', 'label' => 'Shipping Organization', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.addressLine1', 'label' => 'Shipping Address Line 1', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.addressLine2', 'label' => 'Shipping Address Line 2', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.locality', 'label' => 'Shipping City', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.administrativeArea', 'label' => 'Shipping Region', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.postalCode', 'label' => 'Shipping Postal Code', 'group' => 'Shipping Address', 'type' => 'text'],
                ['path' => 'shippingAddress.countryCode', 'label' => 'Shipping Country Code', 'group' => 'Shipping Address', 'type' => 'text'],
            ]),
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'slug', 'label' => 'Slug', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'uri', 'label' => 'URI', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'url', 'label' => 'URL', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'postDate', 'label' => 'Post Date', 'group' => 'Product', 'type' => 'date'],
                ['path' => 'expiryDate', 'label' => 'Expiry Date', 'group' => 'Product', 'type' => 'date'],
                ['path' => 'type.handle', 'label' => 'Product Type Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'type.name', 'label' => 'Product Type Name', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'defaultVariant.sku', 'label' => 'Default Variant SKU', 'group' => 'Variant', 'type' => 'text'],
                ['path' => 'defaultVariant.price', 'label' => 'Default Variant Price', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'defaultVariant.stock', 'label' => 'Default Variant Stock', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'defaultVariant.isAvailable', 'label' => 'Default Variant Available', 'group' => 'Variant', 'type' => 'boolean'],
            ]),
            CapabilityHelper::ELEMENT_TYPE_VARIANTS => array_merge($definitions, [
                ['path' => 'title', 'label' => 'Title', 'group' => 'Variant', 'type' => 'text'],
                ['path' => 'sku', 'label' => 'SKU', 'group' => 'Variant', 'type' => 'text'],
                ['path' => 'price', 'label' => 'Price', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'stock', 'label' => 'Stock', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'hasUnlimitedStock', 'label' => 'Unlimited Stock', 'group' => 'Variant', 'type' => 'boolean'],
                ['path' => 'minQty', 'label' => 'Min Qty', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'maxQty', 'label' => 'Max Qty', 'group' => 'Variant', 'type' => 'number'],
                ['path' => 'isDefault', 'label' => 'Default Variant', 'group' => 'Variant', 'type' => 'boolean'],
                ['path' => 'isAvailable', 'label' => 'Available', 'group' => 'Variant', 'type' => 'boolean'],
                ['path' => 'site.handle', 'label' => 'Site Handle', 'group' => 'Meta', 'type' => 'text'],
                ['path' => 'product.title', 'label' => 'Product Title', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'product.slug', 'label' => 'Product Slug', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'product.type.handle', 'label' => 'Product Type Handle', 'group' => 'Product', 'type' => 'text'],
                ['path' => 'product.site.handle', 'label' => 'Product Site Handle', 'group' => 'Product', 'type' => 'text'],
            ]),
            default => $definitions,
        };
    }

    /**
     * @param array<string, array<string, string>> $definitions
     */
    private function appendWheelformFieldDefinitions(array &$definitions, int $formId): void
    {
        if (!CapabilityHelper::isWheelFormInstalled()) {
            return;
        }

        $fields = WheelformFormField::find()
            ->where(['form_id' => $formId, 'active' => 1])
            ->orderBy(['order' => SORT_ASC])
            ->all();

        foreach ($fields as $field) {
            $path = (string)$field->name;
            if ($path === '') {
                continue;
            }

            $definitions[$path] = [
                'path' => $path,
                'label' => (string)$field->getLabel(),
                'group' => 'Form Fields',
                'type' => (string)$field->type,
            ];
        }
    }

    /**
     * @param array<string, array<string, string>> $definitions
     */
    private function appendFormieFieldDefinitions(array &$definitions, int $formId): void
    {
        if (!CapabilityHelper::isFormieInstalled()) {
            return;
        }

        $form = FormieForm::find()->status(null)->id($formId)->one();
        if ($form === null) {
            return;
        }

        foreach ($form->getPages() as $page) {
            foreach ($page->getRows() as $row) {
                foreach ($row->getFields() as $field) {
                    if (!$field instanceof FormieFieldInterface) {
                        continue;
                    }

                    $this->appendFormieFieldDefinition($definitions, $field);
                }
            }
        }
    }

    /**
     * @param array<string, array<string, string>> $definitions
     */
    private function appendFormieFieldDefinition(
        array &$definitions,
        FormieFieldInterface $field,
        string $prefix = '',
        string $labelPrefix = ''
    ): void
    {
        if (!$this->isExportableFormieField($field)) {
            return;
        }

        $path = ltrim($prefix . $field->handle, '.');
        if ($path === '') {
            return;
        }

        $definitions[$path] = [
            'path' => $path,
            'label' => $labelPrefix !== '' ? $labelPrefix . ' › ' . (string)$field->label : (string)$field->label,
            'group' => 'Form Fields',
            'type' => 'field',
        ];

        if (!$this->shouldRecurseFormieField($field)) {
            return;
        }

        foreach ($field->getFields() as $nestedField) {
            if (!$nestedField instanceof FormieFieldInterface) {
                continue;
            }

            $this->appendFormieFieldDefinition(
                $definitions,
                $nestedField,
                $path . '.',
                $labelPrefix !== '' ? $labelPrefix . ' › ' . (string)$field->label : (string)$field->label
            );
        }
    }

    private function isExportableFormieField(FormieFieldInterface $field): bool
    {
        if ($field instanceof FormieCosmeticField) {
            return false;
        }

        return !($field instanceof FormieHeadingField
            || $field instanceof FormieHtmlField
            || $field instanceof FormieSectionField
            || $field instanceof FormieSummaryField);
    }

    private function shouldRecurseFormieField(FormieFieldInterface $field): bool
    {
        if ($field instanceof FormieMultiNestedFieldInterface) {
            return false;
        }

        if (!$field instanceof FormieSingleNestedFieldInterface) {
            return false;
        }

        if ($field instanceof FormieDateField) {
            return in_array($field->displayType, ['dropdowns', 'inputs'], true);
        }

        return true;
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    private function getFormOptions(string $elementType): array
    {
        return match ($elementType) {
            CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS => $this->getWheelformFormOptions(),
            CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS => $this->getFormieFormOptions(),
            default => [],
        };
    }

    /**
     * @param array<string, array<string, string>> $definitions
     */
    private function appendCustomFieldDefinitions(array &$definitions, FieldInterface $field, string $prefix = ''): void
    {
        $path = ltrim($prefix . $field->handle, '.');
        $definitions[$path] = [
            'path' => $path,
            'label' => $field->name,
            'group' => 'Custom Fields',
            'type' => $this->detectFieldType($field),
        ];

        if ($field instanceof BaseRelationField) {
            foreach ($this->relationFieldPaths($field) as $relationPath => $label) {
                $definitions[$relationPath] = [
                    'path' => $relationPath,
                    'label' => $label,
                    'group' => 'Relations',
                    'type' => 'relation',
                ];
            }
        }

        if ($field instanceof Matrix && method_exists($field, 'getEntryTypes')) {
            foreach ($field->getEntryTypes() as $entryType) {
                $typeHandle = $entryType->handle ?? null;
                $typeName = $entryType->name ?? $typeHandle;
                $layout = method_exists($entryType, 'getFieldLayout') ? $entryType->getFieldLayout() : null;

                if ($typeHandle === null || $layout === null || !method_exists($layout, 'getCustomFields')) {
                    continue;
                }

                foreach ($layout->getCustomFields() as $subField) {
                    if (!$subField instanceof FieldInterface) {
                        continue;
                    }

                    $subPath = sprintf('%s.%s.%s', $field->handle, $typeHandle, $subField->handle);
                    $definitions[$subPath] = [
                        'path' => $subPath,
                        'label' => sprintf('%s › %s › %s', $field->name, $typeName, $subField->name),
                        'group' => 'Matrix',
                        'type' => $this->detectFieldType($subField),
                    ];
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function relationFieldPaths(BaseRelationField $field): array
    {
        $base = $field->handle;
        $paths = [
            $base => $field->name,
        ];

        $elementType = method_exists($field, 'elementType') ? $field->elementType() : ($field->elementType ?? null);
        $class = is_string($elementType) ? $elementType : null;

        if ($class === Entry::class || $class === Category::class) {
            $paths[$base . '.title'] = $field->name . ' Title';
            $paths[$base . '.slug'] = $field->name . ' Slug';
            $paths[$base . '.uri'] = $field->name . ' URI';
        }

        if ($class === Asset::class) {
            $paths[$base . '.filename'] = $field->name . ' Filename';
            $paths[$base . '.url'] = $field->name . ' URL';
        }

        if ($class === User::class) {
            $paths[$base . '.fullName'] = $field->name . ' Full Name';
            $paths[$base . '.email'] = $field->name . ' Email';
        }

        return $paths;
    }

    private function detectFieldType(FieldInterface $field): string
    {
        return match (true) {
            $field instanceof BaseRelationField => 'relation',
            $field instanceof Matrix => 'matrix',
            is_a($field, \craft\fields\PlainText::class) => 'text',
            is_a($field, \craft\fields\Email::class) => 'text',
            is_a($field, \craft\fields\Url::class) => 'text',
            is_a($field, \craft\fields\Color::class) => 'text',
            is_a($field, \craft\fields\Number::class), is_a($field, \craft\fields\Range::class) => 'number',
            is_a($field, \craft\fields\Money::class) => 'money',
            is_a($field, \craft\fields\Date::class) => 'date',
            $field instanceof Lightswitch => 'boolean',
            $field instanceof BaseOptionsField => 'option',
            default => 'field',
        };
    }

    private function supportsSiteFilter(string $elementType): bool
    {
        return Craft::$app->getIsMultiSite() && in_array($elementType, [
            'entries', 'categories', 'tags', 'assets',
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS, CapabilityHelper::ELEMENT_TYPE_VARIANTS,
        ], true);
    }

    public function supportsKeywordFilter(string $elementType): bool
    {
        return $elementType !== CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS;
    }

    private function isFormSubmission(string $elementType): bool
    {
        return in_array($elementType, [
            CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS,
            CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS,
        ], true);
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    public function getStatusOptions(string $elementType): array
    {
        if ($this->isFormSubmission($elementType)) {
            return [];
        }

        if ($elementType === 'orders') {
            return CapabilityHelper::isCommerceInstalled()
                ? array_values(\craft\commerce\Plugin::getInstance()?->getOrderStatuses()->getAllOrderStatuses()
                    ->map(static fn(object $status): array => ['label' => (string)$status->name, 'value' => (string)$status->handle])
                    ->all() ?? [])
                : [];
        }

        $statuses = match ($elementType) {
            'users' => ['active' => 'Active', 'pending' => 'Pending', 'suspended' => 'Suspended', 'inactive' => 'Inactive'],
            'entries', CapabilityHelper::ELEMENT_TYPE_PRODUCTS => ['live' => 'Live', 'pending' => 'Pending', 'expired' => 'Expired', 'disabled' => 'Disabled'],
            default => ['enabled' => 'Enabled', 'disabled' => 'Disabled'],
        };

        return array_map(
            static fn(string $value, string $label): array => ['label' => Craft::t('app', $label), 'value' => $value],
            array_keys($statuses),
            $statuses
        );
    }

    /**
     * @return array<int, array{handle:string,label:string,group:string,type:string,operators:array<int, array{value:string,label:string}>}>
     */
    public function getFilterableFields(string $elementType, ?string $sourceUid): array
    {
        if ($this->isFormSubmission($elementType)) {
            return [];
        }

        $definitions = [];
        foreach ($this->nativeFilterableFieldDefinitions($elementType) as $definition) {
            $definitions[$definition['handle']] = $definition;
        }

        foreach ($this->fieldLayoutsForElementType($elementType, $sourceUid) as $layout) {
            if ($layout === null || !method_exists($layout, 'getCustomFields')) {
                continue;
            }

            foreach ($layout->getCustomFields() as $field) {
                if (!$field instanceof FieldInterface) {
                    continue;
                }

                $type = $this->detectFieldType($field);
                $operators = AdvancedFilterHelper::operatorsForType($type);
                if ($operators === [] || !AdvancedFilterHelper::isSafeHandle($field->handle)) {
                    continue;
                }

                $definitions[$field->handle] = [
                    'handle' => $field->handle,
                    'label' => $field->name,
                    'group' => 'Custom Fields',
                    'type' => $type,
                    'operators' => $operators,
                    'options' => $this->filterOptions($field),
                ];
            }
        }

        return array_values($definitions);
    }

    /**
     * @return array<int, array{handle:string,label:string,group:string,type:string,operators:array<int, array{value:string,label:string}>}>
     */
    private function nativeFilterableFieldDefinitions(string $elementType): array
    {
        $allowedHandles = match ($elementType) {
            'entries' => ['title', 'slug', 'uri'],
            'users' => ['username', 'email', 'fullName'],
            'categories', 'tags' => ['title', 'slug', 'uri'],
            'assets' => ['title', 'filename', 'kind'],
            'orders' => ['number', 'reference', 'email', 'couponCode', 'totalPrice', 'totalPaid', 'totalQty', 'isCompleted'],
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS => ['title', 'slug', 'uri'],
            CapabilityHelper::ELEMENT_TYPE_VARIANTS => ['title', 'sku', 'price', 'stock'],
            default => [],
        };

        $definitions = [];
        foreach ($this->nativeFieldDefinitions($elementType) as $definition) {
            $handle = (string)($definition['path'] ?? '');
            $type = (string)($definition['type'] ?? 'field');
            if (!in_array($handle, $allowedHandles, true) || !AdvancedFilterHelper::isSafeHandle($handle)) {
                continue;
            }

            $operators = AdvancedFilterHelper::operatorsForType($type);
            if ($operators === []) {
                continue;
            }

            $definitions[] = [
                'handle' => $handle,
                'label' => (string)$definition['label'],
                'group' => (string)$definition['group'],
                'type' => $type,
                'operators' => $operators,
                'options' => $type === 'boolean' ? self::booleanOptions() : [],
            ];
        }

        return $definitions;
    }

    /**
     * The values to choose from in a condition, or nothing if any value is possible.
     *
     * @return array<int, array{value:string,label:string}>
     */
    private function filterOptions(FieldInterface $field): array
    {
        if ($field instanceof Lightswitch) {
            return self::booleanOptions();
        }

        if (!$field instanceof BaseOptionsField) {
            return [];
        }

        return array_values(array_map(
            static fn(array $option): array => ['value' => (string)$option['value'], 'label' => Craft::t('site', (string)$option['label'])],
            array_filter($field->options, static fn(array $option): bool => (string)($option['value'] ?? '') !== '')
        ));
    }

    /**
     * @return array<int, array{value:string,label:string}>
     */
    private static function booleanOptions(): array
    {
        return [
            ['value' => '1', 'label' => Craft::t('app', 'Yes')],
            ['value' => '0', 'label' => Craft::t('app', 'No')],
        ];
    }

    /**
     * @return array<int, array{handle:string,label:string,targetElementType:string}>
     */
    public function getRelationFilterFields(string $elementType, ?string $sourceUid): array
    {
        if ($this->isFormSubmission($elementType)) {
            return [];
        }

        $fields = [];
        foreach ($this->fieldLayoutsForElementType($elementType, $sourceUid) as $layout) {
            if ($layout === null || !method_exists($layout, 'getCustomFields')) {
                continue;
            }

            foreach ($layout->getCustomFields() as $field) {
                if (!$field instanceof BaseRelationField || !AdvancedFilterHelper::isSafeHandle($field->handle)) {
                    continue;
                }

                $elementTypeClass = method_exists($field, 'elementType') ? $field->elementType() : ($field->elementType ?? '');
                $fields[$field->handle] = [
                    'handle' => $field->handle,
                    'label' => $field->name,
                    'targetElementType' => is_string($elementTypeClass) ? $elementTypeClass : '',
                ];
            }
        }

        return array_values($fields);
    }
}
