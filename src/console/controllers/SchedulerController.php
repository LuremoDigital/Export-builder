<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use Luremo\DataExportBuilder\Plugin;
use yii\console\ExitCode;

/**
 * Starts scheduled exports.
 */
final class SchedulerController extends Controller
{
    /**
     * Queues every export that is due and deletes expired files. Run it from cron, for example every five minutes.
     */
    public function actionRun(): int
    {
        $exports = Plugin::$plugin->get('exports');
        $exports->failStaleRuns();

        $result = Plugin::$plugin->get('schedules')->enqueueDueScheduledTemplates();
        $this->stdout(sprintf("Queued %d scheduled export(s).\n", $result['queued']));
        $this->stdout(sprintf("Cleaned %d expired export file(s).\n", $exports->cleanupExpiredFiles()));

        if ($result['failed'] > 0) {
            $this->stderr(sprintf("%d export(s) could not be queued. See Craft's log.\n", $result['failed']), Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }
}
