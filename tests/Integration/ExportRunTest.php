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
        foreach ([$extra, $empty] as $user) {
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
            foreach ([$extra, $empty] as $user) {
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
