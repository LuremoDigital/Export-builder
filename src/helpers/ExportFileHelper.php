<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\helpers;

use Craft;
use craft\helpers\FileHelper;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;

final class ExportFileHelper
{
    public static function getBaseExportPath(): string
    {
        $path = Craft::$app->getPath()->getStoragePath() . DIRECTORY_SEPARATOR . 'data-export-builder' . DIRECTORY_SEPARATOR . 'exports';
        FileHelper::createDirectory($path);

        return $path;
    }

    public static function sanitizeFileName(string $value): string
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9\\-_]+/', '-', strtolower(trim($value))) ?: 'export';

        return trim($sanitized, '-');
    }

    public static function buildFileName(ExportTemplate $template, ExportRun $run): string
    {
        $timestamp = date('Ymd-His');
        $base = self::sanitizeFileName($template->handle ?: $template->name);

        return sprintf('%s-%s-%d.%s', $base, $timestamp, $run->id ?? 0, ExportFormatHelper::extension($template->format));
    }

    /**
     * The name that the user chose for the file, or null for the default one. The file on this server
     * keeps its own name, because a chosen name can be the same for every run.
     */
    public static function customFileName(ExportTemplate $template, ExportRun $run): ?string
    {
        $pattern = trim((string)($template->settings['delivery']['fileName'] ?? ''));
        if ($pattern === '' || !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_DELIVERY)) {
            return null;
        }

        $name = strtr($pattern, [
            '{handle}' => self::sanitizeFileName($template->handle ?: $template->name),
            '{run}' => (string)($run->id ?? 0),
        ] + array_combine(
            ['{year}', '{month}', '{day}', '{hour}', '{minute}', '{second}'],
            explode(' ', date('Y m d H i s'))
        ));
        $extension = '.' . ExportFormatHelper::extension($template->format);

        return str_ends_with(strtolower($name), $extension) ? $name : $name . $extension;
    }

    /** Whether a file can have this name everywhere it may go. An unknown placeholder leaves its braces. */
    public static function isUsableFileName(string $name): bool
    {
        return preg_match('/^\.|[\/\\\\:*?"<>|{}\x00-\x1F\x7F]/u', $name) === 0 && strlen($name) <= 200;
    }

    public static function buildFilePath(ExportTemplate $template, ExportRun $run): string
    {
        return self::getBaseExportPath() . DIRECTORY_SEPARATOR . self::buildFileName($template, $run);
    }

    public static function fileMimeType(string $format): string
    {
        return ExportFormatHelper::mimeType($format);
    }

    public static function isInsideExportPath(string $path): bool
    {
        $realBase = realpath(self::getBaseExportPath());
        $realPath = realpath($path);

        return $realBase !== false
            && $realPath !== false
            && ($realPath === $realBase || str_starts_with($realPath, $realBase . DIRECTORY_SEPARATOR));
    }

    /**
     * Deletes an export file. A path outside the export folder is left alone, but counts as gone.
     */
    public static function deleteFile(string $path): bool
    {
        if (!is_file($path) || !self::isInsideExportPath($path)) {
            return true;
        }

        if (@unlink($path)) {
            return true;
        }

        Craft::warning(sprintf('Could not delete export file "%s".', $path), 'data-export-builder');

        return false;
    }
}
