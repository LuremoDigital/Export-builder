<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use craft\elements\User;
use Luremo\DataExportBuilder\events\ExportQueryEvent;
use Luremo\DataExportBuilder\events\ExportRowEvent;
use Luremo\DataExportBuilder\events\ExportRunEvent;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\services\ExportService;
use Luremo\DataExportBuilder\services\QueryService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use yii\base\Event;
use yii\base\UserException;

final class CustomColumnsAndEventsTest extends IntegrationTestCase
{
    private const FIELDS = [
        ['fieldPath' => 'username', 'columnLabel' => 'Username'],
        ['fieldPath' => 'custom:1', 'columnLabel' => 'Type', 'settings' => ['template' => 'webshop']],
        ['fieldPath' => 'custom:2', 'columnLabel' => 'Contact', 'settings' => ['template' => '{username} <{ email }>, {dateCreated}', 'dateFormat' => 'Y-m-d']],
        ['fieldPath' => 'custom:3', 'columnLabel' => 'Empty'],
    ];

    protected function tearDown(): void
    {
        Event::off(ExportService::class, ExportService::EVENT_DEFINE_ROW);
        Event::off(ExportService::class, ExportService::EVENT_AFTER_RUN);
        Event::off(QueryService::class, QueryService::EVENT_DEFINE_QUERY);
        $this->plugin()->edition = Plugin::EDITION_PRO;
        parent::tearDown();
    }

    public function testCustomColumnsInEveryFormat(): void
    {
        $user = User::find()->admin()->one();
        $contact = sprintf('%s <%s>, %s', $user->username, $user->email, $user->dateCreated->format('Y-m-d'));
        $payload = ['elementType' => 'users', 'fields' => self::FIELDS, 'filters' => ['fieldConditions' => [['field' => 'username', 'operator' => 'eq', 'value' => $user->username]]]];

        $template = $this->template($payload);
        self::assertSame([$user->username, 'webshop', $contact, ''], $this->plugin()->get('exports')->preview($template)['rows'][0]);
        self::assertSame([['Username', 'Type', 'Contact', 'Empty'], [$user->username, 'webshop', $contact, '']], $this->csvRows($this->runExport($template)));

        $json = json_decode((string)file_get_contents((string)$this->runExport($this->template(['format' => 'json'] + $payload))->filePath), true);
        self::assertSame(['Username' => $user->username, 'Type' => 'webshop', 'Contact' => $contact, 'Empty' => ''], $json[0]);

        $xml = simplexml_load_file((string)$this->runExport($this->template(['format' => 'xml'] + $payload))->filePath);
        self::assertSame($contact, (string)$xml->item[0]->contact);

        self::assertGreaterThan(0, $this->runExport($this->template(['format' => 'xlsx'] + $payload))->rowCount);
    }

    public function testAFieldThatDoesNotExistIsReported(): void
    {
        $run = $this->runExport($this->template(['elementType' => 'users', 'fields' => [
            ['fieldPath' => 'custom:1', 'columnLabel' => 'Code', 'settings' => ['template' => 'A{gone}B{gone.too}']],
        ]]));

        self::assertSame(['AB'], $this->csvRows($run)[1]);
        self::assertStringContainsString('“Code” is not complete', (string)$run->errorMessage);
    }

    public function testCustomColumnsNeedPro(): void
    {
        $template = $this->template(['elementType' => 'users', 'fields' => self::FIELDS]);
        $this->plugin()->edition = Plugin::EDITION_LITE;

        self::assertFalse($this->plugin()->get('templates')->saveTemplate($template));
        self::assertTrue($template->hasErrors('fields'));
        $this->expectException(UserException::class);
        $this->plugin()->get('exports')->runTemplate($template, null);
    }

    public function testOtherCodeCanChangeRowsAndTheirValues(): void
    {
        $admin = User::find()->admin()->one();
        Event::on(QueryService::class, QueryService::EVENT_DEFINE_QUERY, static function(ExportQueryEvent $event) use ($admin): void {
            self::assertSame('users', $event->template->elementType);
            $event->query->id($admin->id);
        });
        Event::on(ExportService::class, ExportService::EVENT_DEFINE_ROW, static function(ExportRowEvent $event) use ($admin): void {
            self::assertSame($admin->id, $event->element->id);
            $event->values['Type'] = strtoupper($event->values['Type']);
            $event->values['Empty'] = new \DateTime('2026-12-29 10:00');
            $event->values['Not a column'] = 'ignored';
        });

        $template = $this->template(['elementType' => 'users', 'fields' => self::FIELDS]);
        $preview = $this->plugin()->get('exports')->preview($template);
        $rows = $this->csvRows($this->runExport($template));

        self::assertSame(1, $preview['total']);
        self::assertSame($preview['rows'][0], $rows[1]);
        self::assertCount(2, $rows);
        self::assertSame([$admin->username, 'WEBSHOP', '2026-12-29 10:00:00'], [$rows[1][0], $rows[1][1], $rows[1][3]]);
    }

    public function testANumberFromOtherCodeIsTextInACustomColumn(): void
    {
        Event::on(ExportService::class, ExportService::EVENT_DEFINE_ROW, static function(ExportRowEvent $event): void {
            $event->values['Weight in kg'] = 1750 / 1000;
            $event->values['ID'] = 2.5;
        });
        $payload = ['elementType' => 'users', 'fields' => [
            ['fieldPath' => 'id', 'columnLabel' => 'ID'],
            ['fieldPath' => 'custom:1', 'columnLabel' => 'Weight in kg'],
        ]];

        $json = json_decode((string)file_get_contents((string)$this->runExport($this->template(['format' => 'json'] + $payload))->filePath), true);
        self::assertSame(['ID' => 2.5, 'Weight in kg' => '1.75'], $json[0]);

        $sheet = (new XlsxReader())->load((string)$this->runExport($this->template(['format' => 'xlsx'] + $payload))->filePath)->getActiveSheet();
        self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A2')->getDataType());
        self::assertNotSame(DataType::TYPE_NUMERIC, $sheet->getCell('B2')->getDataType());
        self::assertSame('1.75', (string)$sheet->getCell('B2')->getValue());
    }

    public function testThePreviewAndTheCountFollowALimitFromOtherCode(): void
    {
        $users = [];
        try {
            for ($number = 1; $number <= 10; $number++) {
                $users[] = $user = new User(['username' => "limit-$number", 'email' => "limit-$number@example.test"]);
                self::assertTrue(\Craft::$app->getElements()->saveElement($user, false));
            }
            $ids = array_column($users, 'id');
            $template = $this->template(['elementType' => 'users', 'fields' => [['fieldPath' => 'username']], 'settings' => ['queueThreshold' => '2']]);

            // limit, offset => rows
            foreach ([[1, null, 1], [1, 9, 1], [2, 9, 1], [7, null, 7], [null, 4, 6], [3, 20, 0], [0, null, 0], [-1, null, 10]] as [$limit, $offset, $expected]) {
                Event::off(QueryService::class, QueryService::EVENT_DEFINE_QUERY);
                Event::on(QueryService::class, QueryService::EVENT_DEFINE_QUERY, static function(ExportQueryEvent $event) use ($ids, $limit, $offset): void {
                    $event->query->id($ids)->limit($limit)->offset($offset);
                });
                $case = json_encode([$limit, $offset]);
                $preview = $this->plugin()->get('exports')->preview($template);
                self::assertSame($expected, $preview['total'], $case);
                self::assertCount(min(5, $expected), $preview['rows'], $case);

                $run = $this->plugin()->get('exports')->runTemplate($template, null);
                self::assertSame($expected > 2 ? ExportRun::STATUS_QUEUED : ExportRun::STATUS_COMPLETED, $run->status, $case);
                $run = $expected > 2 ? $this->plugin()->get('exports')->performRun((int)$run->id) : $run;
                self::assertSame([$expected, $expected], [$run->rowCount, $run->totalRows], $case);
                self::assertSame($preview['rows'], array_slice($this->csvRows($run), 1, 5), $case);
            }
        } finally {
            array_map(static fn(User $user): bool => \Craft::$app->getElements()->deleteElement($user, true), $users);
        }
    }

    public function testOtherCodeHearsAboutEveryRun(): void
    {
        $runs = [];
        Event::on(ExportService::class, ExportService::EVENT_AFTER_RUN, static function(ExportRunEvent $event) use (&$runs): void {
            $runs[] = [$event->run->status, $event->run->finishedAt !== null, is_file((string)$event->run->filePath)];
            // A mistake in other code does not change the result.
            throw new \RuntimeException('Mistake in a listener');
        });

        $template = $this->template(['elementType' => 'users', 'fields' => self::FIELDS]);
        $this->runExport($template);

        Event::on(ExportService::class, ExportService::EVENT_DEFINE_ROW, static fn() => throw new \RuntimeException('Broken row'));
        $failed = $this->plugin()->get('exports')->runTemplate($template, null);

        self::assertSame(ExportRun::STATUS_FAILED, $failed->status);
        self::assertSame([[ExportRun::STATUS_COMPLETED, true, true], [ExportRun::STATUS_FAILED, true, false]], $runs);
    }
}
