<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\migrations;

use craft\db\Migration;

final class Install extends Migration
{
    public function safeUp(): bool
    {
        $createTables = new m260318_133300_create_export_tables();
        $createTables->db = $this->db;
        $createTables->safeUp();

        $indexes = new m260318_133301_add_indexes_and_constraints();
        $indexes->db = $this->db;
        $indexes->safeUp();

        // Craft marks every migration as applied on a fresh install, so each one has to run here.
        $hardenRuns = new m260709_120000_harden_export_runs();
        $hardenRuns->db = $this->db;
        $hardenRuns->safeUp();

        $version2 = new m261228_120000_version_2();
        $version2->db = $this->db;
        $version2->safeUp();

        $exportedRows = new m261229_120000_exported_rows();
        $exportedRows->db = $this->db;
        $exportedRows->safeUp();

        return true;
    }

    public function safeDown(): bool
    {
        $exportedRows = new m261229_120000_exported_rows();
        $exportedRows->db = $this->db;
        $exportedRows->safeDown();

        $indexes = new m260318_133301_add_indexes_and_constraints();
        $indexes->db = $this->db;
        $indexes->safeDown();

        $createTables = new m260318_133300_create_export_tables();
        $createTables->db = $this->db;
        $createTables->safeDown();

        return true;
    }
}
