<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\migrations;

use craft\db\Migration;

/**
 * Remembers which rows a run held, for exports that only want new ones.
 */
final class m261229_120000_exported_rows extends Migration
{
    private const TABLE = '{{%dataexportbuilder_exported_rows}}';

    public function safeUp(): bool
    {
        if ($this->db->tableExists(self::TABLE)) {
            return true;
        }

        // No foreign key for elementId: a Wheel Form message is not an element.
        $this->createTable(self::TABLE, [
            'elementId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'runId' => $this->integer()->notNull(),
            'PRIMARY KEY([[elementId]], [[siteId]], [[runId]])',
        ]);
        $this->createIndex('idx_deb_rows_run', self::TABLE, 'runId');
        $this->addForeignKey('fk_deb_rows_run', self::TABLE, 'runId', '{{%dataexportbuilder_export_runs}}', 'id', 'CASCADE', 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);

        return true;
    }
}
