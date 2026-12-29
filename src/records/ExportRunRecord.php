<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\records;

use craft\db\ActiveRecord;

final class ExportRunRecord extends ActiveRecord
{
    /** The rows that each run held. Only runs of exports that want new rows are in it. */
    public const ROWS_TABLE = '{{%dataexportbuilder_exported_rows}}';

    public static function tableName(): string
    {
        return '{{%dataexportbuilder_export_runs}}';
    }
}
