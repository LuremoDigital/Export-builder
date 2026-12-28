<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

/**
 * Streams rows to one file, so memory use does not grow with the export.
 *
 * Every write is checked: a full disk has to fail the run, not leave a
 * truncated file that looks complete.
 */
interface ExportWriter
{
    public function open(): void;

    /**
     * @param array<int, mixed> $values one value per column, in column order
     */
    public function writeRow(array $values): void;

    /** Makes sure that everything written so far reached the disk. */
    public function flush(): void;

    public function close(): void;

    /** Stops after a failure and removes the unfinished file. */
    public function abort(): void;
}
