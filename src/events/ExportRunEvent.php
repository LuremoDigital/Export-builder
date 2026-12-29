<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\events;

use Luremo\DataExportBuilder\models\ExportRun;
use yii\base\Event;

final class ExportRunEvent extends Event
{
    public ExportRun $run;
}
