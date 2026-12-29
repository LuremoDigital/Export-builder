<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\events;

use Luremo\DataExportBuilder\models\ExportTemplate;
use yii\base\Event;

final class ExportRowEvent extends Event
{
    public ExportTemplate $template;

    /** The element of this row, or a Wheel Form message. */
    public mixed $element = null;

    /** The product of this row, in an export with a row for each product in an order. */
    public mixed $lineItem = null;

    /** @var array<string, mixed> column name => value. Changing a value works, adding a column does not. */
    public array $values = [];
}
