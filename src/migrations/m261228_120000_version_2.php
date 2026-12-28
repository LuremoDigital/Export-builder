<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\fields\Lightswitch;
use craft\helpers\Db;
use craft\helpers\Json;
use Luremo\DataExportBuilder\services\DeliveryService;

final class m261228_120000_version_2 extends Migration
{
    private const RUNS = '{{%dataexportbuilder_export_runs}}';
    private const TEMPLATES = '{{%dataexportbuilder_export_templates}}';

    public function safeUp(): bool
    {
        if (!$this->db->columnExists(self::RUNS, 'totalRows')) {
            $this->addColumn(self::RUNS, 'totalRows', $this->integer()->unsigned());
        }

        // A schedule that never ran would otherwise start right after the update.
        $this->update(self::TEMPLATES, ['lastScheduledSlot' => Db::prepareDateForDb(new \DateTime())], ['lastScheduledSlot' => null], [], false);

        $switches = ['isCompleted'];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof Lightswitch) {
                $switches[] = $field->handle;
            }
        }

        foreach ((new Query())->select(['id', 'filtersJson'])->from(self::TEMPLATES)->all() as $template) {
            $filters = Json::decodeIfJson($template['filtersJson']);
            $updated = $this->updateFilters($filters, $switches);
            if ($updated !== $filters) {
                $this->update(self::TEMPLATES, ['filtersJson' => $updated], ['id' => $template['id']], [], false);
            }
        }

        // Runs that wait in the queue, and "Try again", use the copy that is kept with the run.
        $deliveries = new DeliveryService();
        foreach (Db::each((new Query())->select(['id', 'templateSnapshotJson'])->from(self::RUNS)->where(['not', ['templateSnapshotJson' => null]]), 100) as $run) {
            $snapshot = Json::decodeIfJson($run['templateSnapshotJson']);
            if (!is_array($snapshot)) {
                continue;
            }

            $updated = $snapshot;
            $updated['filters'] = $this->updateFilters($snapshot['filters'] ?? [], $switches);
            if (isset($snapshot['settings']['delivery'])) {
                // This copy held the webhook secret. The delivery settings now come from the template.
                $updated['destinations'] = $deliveries->destinationMark($snapshot['settings']);
                unset($updated['settings']['delivery']);
            }

            if ($updated !== $snapshot) {
                $this->update(self::RUNS, ['templateSnapshotJson' => $updated], ['id' => $run['id']], [], false);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists(self::RUNS, 'totalRows')) {
            $this->dropColumn(self::RUNS, 'totalRows');
        }

        return true;
    }

    /**
     * A lightswitch could be compared with "is not empty". That is now "is", with yes or no.
     *
     * @param string[] $switches
     */
    private function updateFilters(mixed $filters, array $switches): mixed
    {
        if (!is_array($filters['fieldConditions'] ?? null)) {
            return $filters;
        }

        foreach ($filters['fieldConditions'] as $index => $condition) {
            if (($condition['operator'] ?? '') === 'notEmpty' && in_array($condition['field'] ?? '', $switches, true)) {
                $filters['fieldConditions'][$index] = ['operator' => 'eq', 'value' => '1'] + $condition;
            }
        }

        return $filters;
    }
}
