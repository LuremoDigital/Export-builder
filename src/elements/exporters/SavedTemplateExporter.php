<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\elements\exporters;

use Craft;
use craft\base\ElementExporter;
use craft\elements\db\ElementQueryInterface;
use Luremo\DataExportBuilder\helpers\ExportFileHelper;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

class SavedTemplateExporter extends ElementExporter
{
    protected const TEMPLATE_ID = 0;

    /** @var array<int, string> template ID => name, so that a list of exporters needs no query per item */
    private static array $names = [];

    public static function classForTemplate(ExportTemplate $template): string
    {
        $templateId = (int)$template->id;
        if ($templateId <= 0) {
            throw new \InvalidArgumentException('Saved template exporters require a template ID.');
        }

        self::$names[$templateId] = $template->name;
        $className = sprintf('SavedTemplateExporter_%d', $templateId);
        $class = __NAMESPACE__ . '\\' . $className;

        if (!class_exists($class, false)) {
            // Craft posts exporter class names only, so each template needs a
            // stable class name that can be resolved again on export requests.
            eval(sprintf(
                'namespace %s; final class %s extends SavedTemplateExporter { protected const TEMPLATE_ID = %d; }',
                __NAMESPACE__,
                $className,
                $templateId
            ));
        }

        return $class;
    }

    public static function displayName(): string
    {
        return Plugin::t('Export Builder: {name}', ['name' => self::$names[static::TEMPLATE_ID] ?? static::TEMPLATE_ID]);
    }

    public function getFilename(): string
    {
        $template = $this->template();

        return ExportFileHelper::sanitizeFileName($template->handle ?: $template->name);
    }

    public function export(ElementQueryInterface $query): mixed
    {
        if (!Craft::$app->getUser()->checkPermission('runDataExports') || !Craft::$app->getUser()->checkPermission('downloadDataExports')) {
            throw new ForbiddenHttpException('You do not have permission to download exports.');
        }

        $template = $this->template();

        return Plugin::$plugin->get('exports')->exportElementQuery($query, $template);
    }

    private function template(): ExportTemplate
    {
        $template = static::findTemplate();
        if ($template === null) {
            throw new NotFoundHttpException('Export template not found.');
        }

        return $template;
    }

    private static function findTemplate(): ?ExportTemplate
    {
        return Plugin::$plugin->get('templates')->getTemplateById(static::TEMPLATE_ID);
    }
}
