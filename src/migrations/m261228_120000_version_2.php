<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\fields\Lightswitch;
use craft\helpers\Db;
use craft\helpers\Json;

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

        // Run history kept a copy of the webhook secret. The delivery settings now come from the template.
        foreach (Db::each((new Query())->select(['id', 'templateSnapshotJson'])->from(self::RUNS)->where(['not', ['templateSnapshotJson' => null]]), 100) as $run) {
            $snapshot = Json::decodeIfJson($run['templateSnapshotJson']);
            if (isset($snapshot['settings']['delivery'])) {
                unset($snapshot['settings']['delivery']);
                $this->update(self::RUNS, ['templateSnapshotJson' => $snapshot], ['id' => $run['id']], [], false);
            }
        }

        // A lightswitch could be compared with "is not empty". That is now "is", with yes or no.
        $lightswitches = ['isCompleted'];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof Lightswitch) {
                $lightswitches[] = $field->handle;
            }
        }

        foreach ((new Query())->select(['id', 'filtersJson'])->from(self::TEMPLATES)->all() as $template) {
            $filters = Json::decodeIfJson($template['filtersJson']);
            $changed = false;
            foreach ($filters['fieldConditions'] ?? [] as $index => $condition) {
                if (($condition['operator'] ?? '') === 'notEmpty' && in_array($condition['field'] ?? '', $lightswitches, true)) {
                    $filters['fieldConditions'][$index] = ['operator' => 'eq', 'value' => '1'] + $condition;
                    $changed = true;
                }
            }

            if ($changed) {
                $this->update(self::TEMPLATES, ['filtersJson' => $filters], ['id' => $template['id']], [], false);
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
}
