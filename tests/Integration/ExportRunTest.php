<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use craft\elements\User;
use craft\helpers\Db;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\records\ExportRunRecord;
use Luremo\DataExportBuilder\records\ExportTemplateRecord;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;

final class ExportRunTest extends IntegrationTestCase
{
    /** @return array<string, array{string, string}> */
    public static function typesAndFormats(): array
    {
        $cases = [];
        foreach (['entries', 'users', 'categories', 'tags', 'assets', 'orders', 'products', 'variants'] as $type) {
            foreach (['csv', 'json', 'xlsx', 'xml'] as $format) {
                $cases["$type as $format"] = [$type, $format];
            }
        }

        return $cases;
    }

    /** Every field that the editor offers has to work in every format. */
    #[DataProvider('typesAndFormats')]
    public function testEveryFieldCanBeExported(string $elementType, string $format): void
    {
        if (!CapabilityHelper::supportsElementTypeHandle($elementType)) {
            self::markTestSkipped("$elementType is not available here.");
        }

        $fields = array_map(
            static fn(array $field): array => ['fieldPath' => $field['path'], 'columnLabel' => $field['label']],
            $this->plugin()->get('fieldDiscovery')->discoverFields($elementType)
        );
        $run = $this->runExport($this->template(compact('elementType', 'format', 'fields')));

        self::assertNull($run->errorMessage);
        self::assertSame($run->rowCount, match ($format) {
            'csv' => count($this->csvRows($run)) - 1,
            'json' => count(json_decode((string)file_get_contents((string)$run->filePath), true, 512, JSON_THROW_ON_ERROR)),
            'xml' => count(simplexml_load_file((string)$run->filePath)->children()),
            'xlsx' => $this->countXlsxRows((string)$run->filePath) - 1,
        });
    }

    /** @return array<string, array{array<int, array<string, string>>, callable(User): bool}> */
    public static function conditions(): array
    {
        $rule = static fn(string $field, string $operator, string $value = ''): array => compact('field', 'operator', 'value');

        return [
            'two conditions on one field' => [
                [$rule('username', 'contains', 'o'), $rule('username', 'neq', 'demo')],
                static fn(User $user): bool => stripos((string)$user->username, 'o') !== false && $user->username !== 'demo',
            ],
            'is not, with empty values' => [
                [$rule('fullName', 'neq', 'Mila Jansen')],
                static fn(User $user): bool => $user->fullName !== 'Mila Jansen',
            ],
            'two times is not, with empty values' => [
                [$rule('fullName', 'neq', 'Mila Jansen'), $rule('fullName', 'neq', 'Tom Becker')],
                static fn(User $user): bool => !in_array($user->fullName, ['Mila Jansen', 'Tom Becker'], true),
            ],
            'is, with a comma' => [
                [$rule('fullName', 'eq', 'Smith, John')],
                static fn(User $user): bool => $user->fullName === 'Smith, John',
            ],
            'is not, with a comma' => [
                [$rule('fullName', 'neq', 'Smith, John')],
                static fn(User $user): bool => $user->fullName !== 'Smith, John',
            ],
            'a value that starts with an operator' => [
                [$rule('fullName', 'eq', 'And Then'), $rule('username', 'neq', 'or else')],
                static fn(User $user): bool => $user->fullName === 'And Then',
            ],
        ];
    }

    /**
     * @param array<int, array<string, string>> $conditions
     * @param callable(User): bool $matches
     */
    #[DataProvider('conditions')]
    public function testEveryConditionCounts(array $conditions, callable $matches): void
    {
        $extra = new User(['username' => 'or-user', 'email' => 'or@example.test', 'fullName' => 'And Then']);
        $empty = new User(['username' => 'nobody', 'email' => 'nobody@example.test']);
        $comma = new User(['username' => 'comma', 'email' => 'comma@example.test', 'fullName' => 'Smith, John']);
        foreach ([$extra, $empty, $comma] as $user) {
            self::assertTrue(\Craft::$app->getElements()->saveElement($user, false));
        }

        try {
            $rows = $this->csvRows($this->runExport($this->template([
                'elementType' => 'users',
                'filters' => ['fieldConditions' => $conditions],
                'fields' => [['fieldPath' => 'username']],
            ])));
            $actual = array_map(strval(...), array_column(array_slice($rows, 1), 0));
            $expected = array_values(array_map(
                static fn(User $user): string => (string)$user->username,
                array_filter(User::find()->status(null)->all(), $matches)
            ));
            sort($actual);
            sort($expected);
            self::assertSame($expected, $actual);
            self::assertNotSame([], $actual);
        } finally {
            foreach ([$extra, $empty, $comma] as $user) {
                \Craft::$app->getElements()->deleteElement($user, true);
            }
        }
    }

    public function testAColumnWithoutItsFieldIsReported(): void
    {
        $run = $this->runExport($this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username'], ['fieldPath' => 'goneField', 'columnLabel' => 'Department']],
        ]));

        self::assertStringContainsString('Department', (string)$run->errorMessage);
    }

    public function testAnExportThatIsDeletedWhileItRunsLeavesNoFile(): void
    {
        $template = $this->template(['elementType' => 'users', 'fields' => [['fieldPath' => 'username']], 'settings' => ['queueThreshold' => '0']]);
        $run = $this->plugin()->get('exports')->runTemplate($template, null);
        $path = \Luremo\DataExportBuilder\helpers\ExportFileHelper::buildFilePath($template, $run);

        try {
            $this->plugin()->get('exports')->performRun((int)$run->id, fn() => $this->plugin()->get('templates')->deleteTemplate((int)$template->id));
        } catch (\yii\base\Exception) {
            // The run is gone as well.
        }

        self::assertSame([], glob(dirname($path) . '/*-' . $run->id . '.csv'));
    }

    public function testAMissingSectionStopsTheExport(): void
    {
        $template = $this->template(['elementType' => 'entries', 'fields' => [['fieldPath' => 'title']]]);
        $template->filters['sourceUid'] = 'gone';
        self::assertFalse($this->plugin()->get('templates')->saveTemplate($template));
        self::assertTrue($template->hasErrors('filters'));

        $this->expectException(\yii\base\UserException::class);
        $this->plugin()->get('exports')->runTemplate($template, null);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unusablePeriods(): array
    {
        return [
            'no dates' => [['dateRange' => 'custom']],
            'a date that does not exist' => [['dateRange' => 'custom', 'dateFrom' => '2026-02-29']],
            'one good date' => [['dateFrom' => '2026-02-29', 'dateTo' => '2026-03-31']],
        ];
    }

    /** @param array<string, string> $filters */
    #[DataProvider('unusablePeriods')]
    public function testAPeriodWithoutAUsableDateDoesNotExportEverything(array $filters): void
    {
        $templates = $this->plugin()->get('templates');
        $config = ['name' => 'Period', 'elementType' => 'users', 'fields' => [['fieldPath' => 'username']], 'filters' => $filters];
        $template = $templates->createTemplateFromRequest($config);
        self::assertFalse($templates->saveTemplate($template));
        self::assertFalse($templates->saveTemplate($templates->createTemplateFromImport(['template' => $config]), false));

        $this->expectException(\yii\base\UserException::class);
        $this->plugin()->get('exports')->preview($template);
    }

    public function testAWaitingRunIsNotSentToNewRecipients(): void
    {
        $delivery = ['emailRecipients' => ['first@example.test']];
        $template = $this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'email']],
            'settings' => ['queueThreshold' => '0', 'delivery' => $delivery],
        ]);
        $exports = $this->plugin()->get('exports');
        $run = $exports->runTemplate($template, 1);

        $template->settings['delivery']['emailRecipients'] = ['second@example.test'];
        self::assertTrue($this->plugin()->get('templates')->saveTemplate($template));
        $sent = $this->mailTo(static fn() => $exports->performRun((int)$run->id));

        $finished = $this->plugin()->get('templates')->getRunById((int)$run->id);
        self::assertSame([], $sent);
        self::assertSame(ExportRun::STATUS_FAILED, $finished->status);
        self::assertStringContainsString('delivery settings changed', (string)$finished->errorMessage);
        self::assertTrue($finished->isDownloadable());

        // "Try again" is a choice for the new recipients.
        $retry = $exports->retryRun($finished, 1);
        self::assertSame(['second@example.test'], $this->mailTo(static fn() => $exports->performRun((int)$retry->id)));
        self::assertSame(ExportRun::STATUS_COMPLETED, $this->plugin()->get('templates')->getRunById((int)$retry->id)->status);
    }

    public function testAMissingEnvironmentVariableIsAFailedDelivery(): void
    {
        $template = $this->template(['elementType' => 'users', 'fields' => [['fieldPath' => 'email']]]);
        $run = $this->runExport($template);
        $deliver = function(array $delivery) use ($template, $run): array {
            $template->settings['delivery'] = $delivery;
            $run->templateSnapshot['destinations'] = null;
            $errors = [];
            $sent = $this->mailTo(function() use ($template, $run, &$errors): void {
                $errors = $this->plugin()->get('deliveries')->deliverRun($template, $run)['errors'];
            });

            return [$sent, implode(' ', $errors)];
        };

        [$sent, $errors] = $deliver(['webhookUrl' => '$DEB_NO_URL', 'emailRecipients' => ['$DEB_NO_MAIL', 'known@example.test']]);
        self::assertSame(['known@example.test'], $sent);
        self::assertStringContainsString('$DEB_NO_URL', $errors);
        self::assertStringContainsString('$DEB_NO_MAIL', $errors);

        self::assertStringContainsString('$DEB_NO_MAIL', $deliver(['emailRecipients' => ['$DEB_NO_MAIL']])[1]);
        self::assertStringContainsString('$DEB_NO_SECRET', $deliver(['webhookUrl' => 'https://example.com/', 'webhookSecret' => '$DEB_NO_SECRET'])[1]);
    }

    public function testTheUpdateFrom1ConvertsWaitingRunsToo(): void
    {
        $template = $this->template(['elementType' => 'users', 'fields' => [['fieldPath' => 'username']], 'settings' => ['queueThreshold' => '0']]);
        $run = $this->plugin()->get('exports')->runTemplate($template, null);
        ExportRunRecord::updateAll(['templateSnapshotJson' => [
            'filters' => ['fieldConditions' => [['field' => 'isCompleted', 'operator' => 'notEmpty', 'value' => '']]],
            'settings' => ['delivery' => ['webhookUrl' => 'https://example.com/', 'webhookSecret' => 'secret']],
        ]], ['id' => $run->id]);

        ob_start();
        (new \Luremo\DataExportBuilder\migrations\m261228_120000_version_2())->safeUp();
        ob_end_clean();

        $snapshot = $this->plugin()->get('templates')->getRunById((int)$run->id)->templateSnapshot;
        self::assertEquals([['field' => 'isCompleted', 'operator' => 'eq', 'value' => '1']], $snapshot['filters']['fieldConditions']);
        self::assertStringNotContainsString('secret', (string)json_encode($snapshot));
        self::assertNotEmpty($snapshot['destinations']);
    }

    public function testAnExportAboveTheThresholdRunsInTheQueue(): void
    {
        $template = $this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username']],
            'settings' => ['queueThreshold' => '0'],
        ]);
        $run = $this->plugin()->get('exports')->runTemplate($template, null);
        self::assertSame(ExportRun::STATUS_QUEUED, $run->status);

        $finished = $this->plugin()->get('exports')->performRun((int)$run->id);
        self::assertSame(ExportRun::STATUS_COMPLETED, $finished->status);
        self::assertSame((int)User::find()->status(null)->count(), $finished->rowCount);

        // A second worker must not make the file again.
        self::assertEquals($finished->finishedAt, $this->plugin()->get('exports')->performRun((int)$run->id)->finishedAt);
    }

    /** @return array<string, array{string}> */
    public static function craftFormats(): array
    {
        return ['csv' => ['csv'], 'xlsx' => ['xlsx'], 'json' => ['json'], 'xml' => ['xml']];
    }

    #[DataProvider('craftFormats')]
    public function testCraftsOwnExportButtonCanUseASavedExport(string $format): void
    {
        $template = $this->template(['elementType' => 'users', 'fields' => [['fieldPath' => 'username', 'columnLabel' => 'Login']]]);

        $response = new \craft\web\Response(['format' => $format, 'charset' => 'UTF-8']);
        $response->data = $this->plugin()->get('exports')->exportElementQuery(User::find()->status(null), $template);
        (new \ReflectionMethod($response, 'prepare'))->invoke($response);

        self::assertCount((int)User::find()->status(null)->count(), $response->data);
        self::assertStringContainsString($format === 'xlsx' ? 'PK' : (string)User::find()->status(null)->one()->username, (string)$response->content);
    }

    public function testADueScheduleStartsOnce(): void
    {
        $template = $this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username']],
            'settings' => ['schedule' => ['enabled' => '1', 'frequency' => 'hourly', 'minute' => '0']],
        ]);
        $runs = fn(): int => count($this->plugin()->get('templates')->getRunsForTemplate((int)$template->id));

        // Turning it on does not start it for a moment that has passed.
        $this->plugin()->get('schedules')->enqueueDueScheduledTemplates();
        self::assertSame(0, $runs());

        ExportTemplateRecord::updateAll(['lastScheduledSlot' => Db::prepareDateForDb(new \DateTime('-3 hours'))], ['id' => $template->id]);
        $this->plugin()->get('schedules')->enqueueDueScheduledTemplates();
        $this->plugin()->get('schedules')->enqueueDueScheduledTemplates();
        self::assertSame(1, $runs());
    }

    public function testExpiredFilesAreDeletedAndTheRunStays(): void
    {
        $run = $this->runExport($this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username']],
            'settings' => ['retentionDays' => '1'],
        ]));
        ExportRunRecord::updateAll(['finishedAt' => Db::prepareDateForDb(new \DateTime('-2 days'))], ['id' => $run->id]);

        $this->plugin()->get('exports')->cleanupExpiredFiles();

        self::assertFileDoesNotExist((string)$run->filePath);
        self::assertFalse($this->plugin()->get('templates')->getRunById((int)$run->id)?->isDownloadable());
    }

    /**
     * Writes the emails to a file instead of sending them.
     *
     * @return string[] the recipients
     */
    private function mailTo(callable $action): array
    {
        $recipients = [];
        $handler = static function(\yii\mail\MailEvent $event) use (&$recipients): void {
            array_push($recipients, ...array_keys((array)$event->message->getTo()));
        };
        $mailer = \Craft::$app->getMailer();
        $mailer->useFileTransport = true;
        $mailer->fileTransportPath = sys_get_temp_dir();
        $mailer->fileTransportCallback = static fn(): string => 'export-builder-test.eml';
        $mailer->on(\yii\mail\BaseMailer::EVENT_BEFORE_SEND, $handler);
        try {
            $action();
        } finally {
            $mailer->useFileTransport = false;
            $mailer->off(\yii\mail\BaseMailer::EVENT_BEFORE_SEND, $handler);
        }

        return $recipients;
    }

    private function countXlsxRows(string $path): int
    {
        $reader = new Reader();
        $reader->open($path);
        $count = 0;
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $count++;
            }
        }
        $reader->close();

        return $count;
    }
}
