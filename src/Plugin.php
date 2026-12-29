<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder;

use Craft;
use craft\base\Element;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterElementExportersEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\services\Gc;
use craft\services\UserPermissions;
use Luremo\DataExportBuilder\elements\exporters\SavedTemplateExporter;
use Luremo\DataExportBuilder\elements\exporters\VisibleColumnsExporter;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\services\DownloadService;
use Luremo\DataExportBuilder\services\DeliveryService;
use Luremo\DataExportBuilder\services\ExportService;
use Luremo\DataExportBuilder\services\FieldDiscoveryService;
use Luremo\DataExportBuilder\services\PresetService;
use Luremo\DataExportBuilder\services\QueryService;
use Luremo\DataExportBuilder\services\ScheduleService;
use Luremo\DataExportBuilder\services\TemplateService;
use yii\base\Event;

final class Plugin extends BasePlugin
{
    public const TRANSLATION_CATEGORY = 'data-export-builder';
    // The handles have to be the ones in the Plugin Store, or Craft cannot match them with a license.
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public static Plugin $plugin;

    public bool $hasCpSection = true;
    public string $schemaVersion = '2.1.0';

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        Craft::setAlias('@luremo/dataexportbuilder', __DIR__);

        $this->setComponents([
            'templates' => TemplateService::class,
            'exports' => ExportService::class,
            'queries' => QueryService::class,
            'fieldDiscovery' => FieldDiscoveryService::class,
            'downloads' => DownloadService::class,
            'deliveries' => DeliveryService::class,
            'schedules' => ScheduleService::class,
            'presets' => PresetService::class,
        ]);

        $this->registerTemplateRoots();
        $this->registerCpRoutes();
        $this->registerPermissions();
        $this->registerElementExporters();
        $this->registerCleanup();
    }

    /**
     * Translates a message of this plugin.
     */
    public static function t(string $message, array $params = []): string
    {
        return Craft::t(self::TRANSLATION_CATEGORY, $message, $params);
    }

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser();
        if (!$user->checkPermission('manageDataExports') && !$user->checkPermission('runDataExports') && !$user->checkPermission('downloadDataExports')) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = self::t('Exports');
        $item['url'] = 'data-export-builder/exports';
        $item['badgeCount'] = $this->get('templates')->getFailedTemplateCount();

        return $item;
    }

    private function registerTemplateRoots(): void
    {
        Event::on(
            \craft\web\View::class,
            \craft\web\View::EVENT_REGISTER_CP_TEMPLATE_ROOTS,
            static function (RegisterTemplateRootsEvent $event): void {
                $event->roots['data-export-builder'] = __DIR__ . '/templates';
            }
        );
    }

    private function registerCpRoutes(): void
    {
        Event::on(
            \craft\web\UrlManager::class,
            \craft\web\UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function (RegisterUrlRulesEvent $event): void {
                $event->rules += [
                    'data-export-builder' => 'data-export-builder/templates/index',
                    'data-export-builder/exports' => 'data-export-builder/templates/index',
                    'data-export-builder/exports/new' => 'data-export-builder/templates/new',
                    'data-export-builder/exports/new/<elementType:[a-z\-]+>' => 'data-export-builder/templates/edit',
                    'data-export-builder/exports/<templateId:\d+>' => 'data-export-builder/templates/edit',
                    'data-export-builder/exports/<templateId:\d+>/export-config' => 'data-export-builder/templates/export-config',
                    'data-export-builder/exports/<templateId:\d+>/download/<runId:\d+>' => 'data-export-builder/export/download',
                ];
            }
        );
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function (RegisterUserPermissionsEvent $event): void {
                $event->permissions[] = [
                    'heading' => self::t('Export Builder'),
                    'permissions' => [
                        'manageDataExports' => [
                            'label' => self::t('Manage export templates'),
                        ],
                        'runDataExports' => [
                            'label' => self::t('Run exports'),
                        ],
                        'downloadDataExports' => [
                            'label' => self::t('Download export files'),
                        ],
                    ],
                ];
            }
        );
    }

    private function registerElementExporters(): void
    {
        foreach (CapabilityHelper::supportedElementTypes() as $handle => $type) {
            $elementClass = $type['class'] ?? null;
            if (!is_string($elementClass) || !is_subclass_of($elementClass, Element::class)) {
                continue;
            }

            Event::on(
                $elementClass,
                Element::EVENT_REGISTER_EXPORTERS,
                function (RegisterElementExportersEvent $event) use ($handle): void {
                    if (!Craft::$app->getUser()->checkPermission('runDataExports') || !Craft::$app->getUser()->checkPermission('downloadDataExports')) {
                        return;
                    }

                    $event->exporters[] = VisibleColumnsExporter::class;
                    foreach ($this->get('templates')->getTemplatesForElementType($handle) as $template) {
                        $event->exporters[] = SavedTemplateExporter::classForTemplate($template);
                    }
                }
            );
        }
    }

    /** Files also expire on sites that have no schedule, and so no cron job for it. */
    private function registerCleanup(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function (): void {
            $this->get('exports')->failStaleRuns();
            $this->get('exports')->cleanupExpiredFiles();
        });
    }
}
