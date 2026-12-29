<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\elements\exporters;

use Craft;
use craft\base\ElementExporter;
use craft\elements\db\ElementQueryInterface;
use Luremo\DataExportBuilder\helpers\TableColumnHelper;
use Luremo\DataExportBuilder\Plugin;
use yii\web\ForbiddenHttpException;

/**
 * Exports the columns that an element list shows at this moment.
 */
final class VisibleColumnsExporter extends ElementExporter
{
    public static function displayName(): string
    {
        return Plugin::t('Export Builder: the columns you see now');
    }

    public function export(ElementQueryInterface $query): mixed
    {
        if (!Craft::$app->getUser()->checkPermission('runDataExports') || !Craft::$app->getUser()->checkPermission('downloadDataExports')) {
            throw new ForbiddenHttpException('You do not have permission to download exports.');
        }

        // The list sends its columns along, but only when someone changed them.
        $request = Craft::$app->getRequest();
        $attributes = $request->getBodyParam('viewState')['tableColumns'] ?? null;

        return Plugin::$plugin->get('exports')->exportTableColumns($query, TableColumnHelper::columns(
            $this->elementType,
            (string)$request->getBodyParam('source'),
            is_array($attributes) ? array_filter($attributes, is_string(...)) : null
        ));
    }
}
