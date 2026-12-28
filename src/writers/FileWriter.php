<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

use yii\base\Exception;

/** The plain-file part that the CSV and JSON writers share. */
abstract class FileWriter implements ExportWriter
{
    /** @var resource|null */
    protected $handle = null;

    public function __construct(protected readonly string $filePath)
    {
    }

    public function open(): void
    {
        $handle = fopen($this->filePath, 'wb');
        if ($handle === false) {
            throw new Exception(sprintf('Could not open export file "%s" for writing.', $this->filePath));
        }

        $this->handle = $handle;
    }

    public function flush(): void
    {
        $this->assertWritten(@fflush($this->handle));
    }

    public function close(): void
    {
        $this->flush();
        $this->assertWritten(fclose($this->handle));
        $this->handle = null;
    }

    public function abort(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->handle = null;
        if (is_file($this->filePath)) {
            @unlink($this->filePath);
        }
    }

    protected function write(string $contents): void
    {
        $this->assertWritten(@fwrite($this->handle, $contents) === strlen($contents));
    }

    protected function assertWritten(int|bool $result): void
    {
        if ($result === false) {
            throw new Exception(sprintf('Could not write to export file "%s".', $this->filePath));
        }
    }
}
