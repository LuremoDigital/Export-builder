<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\jobs;

use craft\i18n\Translation;
use craft\queue\BaseJob;
use Luremo\DataExportBuilder\Plugin;
use yii\queue\RetryableJobInterface;

final class RunExportJob extends BaseJob implements RetryableJobInterface
{
    public int $runId;

    public function execute($queue): void
    {
        Plugin::$plugin->get('exports')->performRun(
            $this->runId,
            function (int $processed, int $total) use ($queue): void {
                $this->setProgress(
                    $queue,
                    $total > 0 ? min(1, $processed / $total) : 1,
                    Translation::prep(Plugin::TRANSLATION_CATEGORY, '{done, number} of {total, number} rows', ['done' => $processed, 'total' => $total])
                );
            }
        );
    }

    /** Craft's default of five minutes is too short for a large export. */
    public function getTtr(): int
    {
        return 3600;
    }

    /** The run itself records why it failed, and can be retried from its history. */
    public function canRetry($attempt, $error): bool
    {
        return false;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep(Plugin::TRANSLATION_CATEGORY, 'Exporting data');
    }
}
