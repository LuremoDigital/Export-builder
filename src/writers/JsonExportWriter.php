<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\writers;

final class JsonExportWriter extends FileWriter
{
    private bool $isFirstRow = true;

    /**
     * @param string[] $columnLabels
     */
    public function __construct(string $filePath, private readonly array $columnLabels)
    {
        parent::__construct($filePath);
    }

    public function open(): void
    {
        parent::open();
        $this->write('[');
    }

    public function writeRow(array $values): void
    {
        $json = json_encode(
            array_combine($this->columnLabels, $values),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );

        $this->write(($this->isFirstRow ? "\n" : ",\n") . $json);
        $this->isFirstRow = false;
    }

    public function close(): void
    {
        $this->write($this->isFirstRow ? ']' : "\n]");
        parent::close();
    }
}
