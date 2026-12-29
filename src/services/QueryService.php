<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use craft\errors\SiteNotFoundException;
use craft\helpers\Db;
use Luremo\DataExportBuilder\events\ExportQueryEvent;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\DateFilterHelper;
use Luremo\DataExportBuilder\helpers\FilterApplier;
use Luremo\DataExportBuilder\helpers\FilterSpecMapper;
use Luremo\DataExportBuilder\models\ExportField;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\records\ExportRunRecord;
use verbb\formie\elements\Form as FormieForm;
use verbb\formie\elements\Submission as FormieSubmission;
use wheelform\db\Form as WheelformForm;
use wheelform\db\Message as WheelformMessage;
use yii\base\UserException;

/**
 * Turns an export template into the query that selects its rows.
 *
 * A filter that no longer works (a deleted section, a renamed field) is an
 * error. Leaving it out would export more than the user asked for.
 */
final class QueryService extends Component
{
    /** Lets other code change which rows an export has. The preview and the count follow. */
    public const EVENT_DEFINE_QUERY = 'defineQuery';

    /**
     * @throws UserException if a filter cannot be applied as saved
     */
    public function build(ExportTemplate $template): mixed
    {
        $query = match ($template->elementType) {
            CapabilityHelper::ELEMENT_TYPE_WHEELFORM_SUBMISSIONS => $this->wheelformQuery($template),
            CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS => $this->formieQuery($template),
            default => $this->elementQuery($template),
        };

        $this->applyDates($query, $template);

        if ($query instanceof ElementQueryInterface) {
            $query->orderBy(['elements.dateCreated' => SORT_DESC, 'elements.id' => SORT_DESC, 'elements_sites.siteId' => SORT_ASC]);
            FilterApplier::applyTo($query, $this->filterPlan($template), $template->elementType);
        }

        if ($this->hasEventHandlers(self::EVENT_DEFINE_QUERY)) {
            $event = new ExportQueryEvent(['template' => $template, 'query' => $query]);
            $this->trigger(self::EVENT_DEFINE_QUERY, $event);
            $query = $event->query;
        }

        // Last, so that no other code can bring back rows that were already sent.
        if ($template->exportsOnlyNewRows()) {
            $this->leaveOutExportedRows($query, $template);
        }

        return $query;
    }

    /**
     * Loads related elements per batch instead of one by one.
     */
    public function eagerLoad(mixed $query, ExportTemplate $template): void
    {
        if (!$query instanceof ElementQueryInterface || $template->elementType === CapabilityHelper::ELEMENT_TYPE_FORMIE_SUBMISSIONS) {
            return;
        }

        $discovery = Plugin::$plugin->get('fieldDiscovery');
        $paths = $discovery->getEagerLoadPaths(
            array_merge(...array_map(static fn(ExportField $field): array => $field->getSourcePaths(), $template->getFieldsSorted())),
            $discovery->getEagerLoadableFields($template->elementType)
        );

        if (method_exists($query, 'withAll')) {
            // Orders: addresses, adjustments, customer, line items and transactions.
            $query->withAll();
            $paths = array_values(array_diff($paths, ['billingAddress', 'shippingAddress', 'customer', 'lineItems', 'transactions']));
        }

        foreach ($paths as $path) {
            $query->andWith($path);
        }
    }

    /**
     * @throws UserException
     */
    private function filterPlan(ExportTemplate $template): array
    {
        $discovery = Plugin::$plugin->get('fieldDiscovery');
        $sourceUid = $template->getSourceUid();
        $filterableFields = $discovery->getFilterableFields($template->elementType, $sourceUid);
        $relationFields = $discovery->getRelationFilterFields($template->elementType, $sourceUid);
        $statuses = $discovery->getStatusOptions($template->elementType);

        $plan = FilterSpecMapper::toPlan(
            $template->filters,
            $filterableFields,
            $relationFields,
            $statuses,
            $statuses !== [],
            $discovery->supportsKeywordFilter($template->elementType)
        );

        $unusable = FilterSpecMapper::unusable($template->filters, $plan, array_merge(
            array_column($filterableFields, 'label', 'handle'),
            array_column($relationFields, 'label', 'handle')
        ));
        if ($unusable !== []) {
            throw new UserException(Plugin::t('These filters are incomplete or no longer exist: {filters}. Change or remove them.', [
                'filters' => implode(', ', $unusable),
            ]));
        }

        return $plan;
    }

    private function elementQuery(ExportTemplate $template): ElementQueryInterface
    {
        $elementClass = CapabilityHelper::supportedElementTypes()[$template->elementType]['class'] ?? null;
        if ($elementClass === null || !is_subclass_of($elementClass, ElementInterface::class)) {
            throw new UserException(Plugin::t('This type of data is not available on this site.'));
        }

        $query = $elementClass::find()->status(null);

        if (!empty($template->filters['completedOnly']) && method_exists($query, 'isCompleted')) {
            $query->isCompleted(true);
        }

        $query->site('*');
        $siteUid = (string)($template->filters['siteUid'] ?? '');
        if ($siteUid !== '') {
            try {
                $query->siteId(Craft::$app->getSites()->getSiteByUid($siteUid)->id);
            } catch (SiteNotFoundException $exception) {
                throw new UserException(Plugin::t('The site of this export no longer exists. Choose another one.'), 0, $exception);
            }
        }

        $this->applySource($query, $template);

        return $query;
    }

    private function applySource(ElementQueryInterface $query, ExportTemplate $template): void
    {
        $uid = $template->getSourceUid();
        if ($uid === '') {
            if ($template->elementType === 'entries') {
                // Without this, every nested Matrix entry would be a row too.
                $query->section('*');
            }

            return;
        }

        $source = Plugin::$plugin->get('fieldDiscovery')->getSourceByUid($template->elementType, $uid)
            ?? throw new UserException(Plugin::t('The source of this export no longer exists. Choose another one.'));

        match ($template->elementType) {
            'entries' => $query->sectionId($source->id),
            'users', 'categories', 'tags' => $query->groupId($source->id),
            'assets' => $query->volumeId($source->id),
            CapabilityHelper::ELEMENT_TYPE_PRODUCTS, CapabilityHelper::ELEMENT_TYPE_VARIANTS => $query->typeId($source->id),
            default => null,
        };
    }

    private function applyDates(mixed $query, ExportTemplate $template): void
    {
        DateFilterHelper::assertUsable($template->filters);
        $dates = DateFilterHelper::resolveRange($template->filters);
        if ($dates['from'] === null && $dates['to'] === null) {
            return;
        }

        // Without 'and', Craft reads a list of values as "or", which matches almost everything.
        $range = array_values(array_filter([
            'and',
            $dates['from'] !== null ? '>= ' . $dates['from'] . ' 00:00:00' : null,
            $dates['to'] !== null ? '<= ' . $dates['to'] . ' 23:59:59' : null,
        ]));

        if (!$query instanceof ElementQueryInterface) {
            $query->andWhere(Db::parseDateParam('dateCreated', $range));

            return;
        }

        $dateFields = array_column(Plugin::$plugin->get('fieldDiscovery')->getDateFieldOptions($template->elementType), 'value');
        $dateField = $template->filters['dateField'] ?? null;
        $query->{in_array($dateField, $dateFields, true) ? $dateField : $dateFields[0]}($range);
    }

    /**
     * Looks at what was exported, not at dates: an order can be paid, or an entry published, long after it was made.
     */
    private function leaveOutExportedRows(mixed $query, ExportTemplate $template): void
    {
        // Without the check, a site that went back to Lite would send everything again.
        if (!CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_NEW_ROWS)) {
            throw new UserException(Plugin::t('Exporting only new rows needs the Pro edition.'));
        }

        [$id, $siteId] = $query instanceof ElementQueryInterface
            ? ['[[elements.id]]', '[[elements_sites.siteId]]']
            : [WheelformMessage::tableName() . '.[[id]]', '0'];

        $query->andWhere(['not exists', (new Query())
            ->from(['exported' => ExportRunRecord::ROWS_TABLE])
            ->innerJoin(['runs' => ExportRunRecord::tableName()], '[[runs.id]] = [[exported.runId]]')
            ->where(['runs.templateId' => $template->id, 'runs.status' => ExportRun::STATUS_COMPLETED])
            ->andWhere("[[exported.elementId]] = $id")
            ->andWhere("[[exported.siteId]] = $siteId"),
        ]);
    }

    private function wheelformQuery(ExportTemplate $template): mixed
    {
        if (!CapabilityHelper::isWheelFormInstalled()) {
            throw new UserException(Plugin::t('Wheel Form is not installed.'));
        }

        $formId = $this->formId($template);
        if (WheelformForm::findOne($formId) === null) {
            throw new UserException(Plugin::t('The form of this export no longer exists. Choose another one.'));
        }

        return WheelformMessage::find()
            ->where(['form_id' => $formId])
            ->with(['value.field', 'form'])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC]);
    }

    private function formieQuery(ExportTemplate $template): ElementQueryInterface
    {
        if (!CapabilityHelper::isFormieInstalled()) {
            throw new UserException(Plugin::t('Formie is not installed.'));
        }

        $formId = $this->formId($template);
        if (!FormieForm::find()->status(null)->id($formId)->exists()) {
            throw new UserException(Plugin::t('The form of this export no longer exists. Choose another one.'));
        }

        return FormieSubmission::find()->status(null)->formId($formId);
    }

    private function formId(ExportTemplate $template): int
    {
        $formId = (int)($template->filters['formId'] ?? 0);

        return $formId > 0 ? $formId : throw new UserException(Plugin::t('Choose a form.'));
    }
}
