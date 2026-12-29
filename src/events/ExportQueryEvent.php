<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\events;

use Luremo\DataExportBuilder\models\ExportTemplate;
use yii\base\Event;

final class ExportQueryEvent extends Event
{
    public ExportTemplate $template;

    /** An element query, or an ActiveQuery for Wheel Form submissions. */
    public mixed $query = null;
}
