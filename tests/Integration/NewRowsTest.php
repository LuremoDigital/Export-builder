<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use Craft;
use craft\db\Query;
use craft\elements\User;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use Luremo\DataExportBuilder\records\ExportRunRecord;
use Luremo\DataExportBuilder\records\ExportTemplateRecord;

final class NewRowsTest extends IntegrationTestCase
{
    /** @var User[] */
    private array $users = [];

    protected function tearDown(): void
    {
        foreach ($this->users as $user) {
            Craft::$app->getElements()->deleteElement($user, true);
        }

        parent::tearDown();
    }

    public function testARowIsExportedOnce(): void
    {
        $this->user('first');
        $template = $this->newRowsTemplate();

        self::assertContains('first', $this->names($this->runExport($template)));
        self::assertSame([], $this->names($this->runExport($template)));

        $this->user('second');
        self::assertSame(1, $this->plugin()->get('exports')->preview($template)['total']);
        self::assertSame(['second'], $this->names($this->runExport($template)));
        self::assertSame([], $this->names($this->runExport($template)));
    }

    public function testEachExportHasItsOwnMemory(): void
    {
        $this->user('first');
        $template = $this->newRowsTemplate();
        $this->runExport($template);

        self::assertContains('first', $this->names($this->runExport($this->newRowsTemplate())));

        $copy = $this->plugin()->get('templates')->duplicateTemplate($template, 1);
        self::assertContains('first', $this->names($this->runExport($copy)));
        $this->plugin()->get('templates')->deleteTemplate((int)$copy->id);
    }

    public function testARowThatMatchesLaterIsNew(): void
    {
        $user = $this->user('late');
        $template = $this->newRowsTemplate(['fieldConditions' => [['field' => 'fullName', 'operator' => 'eq', 'value' => 'Ready']]]);
        self::assertSame([], $this->names($this->runExport($template)));

        $user->fullName = 'Ready';
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        self::assertSame(['late'], $this->names($this->runExport($template)));
    }

    public function testTheRowsOfAFailedRunStayNew(): void
    {
        $this->user('first');
        $template = $this->newRowsTemplate();
        $template->settings['delivery']['webhookUrl'] = '$DEB_NO_URL';
        ExportTemplateRecord::updateAll(['settingsJson' => $template->settings], ['id' => $template->id]);

        $exports = $this->plugin()->get('exports');
        $failed = $exports->runTemplate($template, 1);
        self::assertSame(ExportRun::STATUS_FAILED, $failed->status);
        self::assertContains('first', $this->names($failed));
        self::assertSame(0, (int)(new Query())->from(ExportRunRecord::ROWS_TABLE)->where(['runId' => $failed->id])->count());

        $template->settings['delivery']['webhookUrl'] = '';
        self::assertTrue($this->plugin()->get('templates')->saveTemplate($template));
        $this->user('second');
        $retry = $exports->retryRun($failed, 1);
        self::assertNotSame($failed->deliveryKey, $retry->deliveryKey, 'The file holds more, so it is not the same delivery.');
        $names = $this->names($exports->performRun((int)$retry->id));
        self::assertContains('first', $names);
        self::assertContains('second', $names);
        self::assertSame([], $this->names($this->runExport($template)));

        // Its rows were delivered by the other run.
        self::assertSame([], $this->names($exports->performRun((int)$exports->retryRun($failed, 1)->id)));
    }

    public function testTheLockIsGivenBack(): void
    {
        $template = $this->newRowsTemplate();
        $this->runExport($template);

        self::assertFalse(Craft::$app->getMutex()->isAcquired('data-export-builder-' . $template->id));
    }

    public function testLiteDoesNotSendEverythingAgain(): void
    {
        $template = $this->newRowsTemplate();
        $this->runExport($template);

        $this->plugin()->edition = Plugin::EDITION_LITE;
        try {
            $this->expectException(\yii\base\UserException::class);
            $this->expectExceptionMessage('Pro edition');
            $this->plugin()->get('exports')->runTemplate($template, null);
        } finally {
            $this->plugin()->edition = Plugin::EDITION_PRO;
        }
    }

    public function testAnEditInLiteKeepsWhatWasSetUpWithPro(): void
    {
        $templates = $this->plugin()->get('templates');
        $payload = ['name' => 'Renamed', 'elementType' => 'users', 'fields' => [['fieldPath' => 'username']]];
        $template = $this->template(['filters' => ['onlyNewRows' => '1'], 'settings' => [
            'queueThreshold' => '50',
            'schedule' => ['enabled' => '1', 'frequency' => 'hourly'],
            'delivery' => ['sftp' => ['host' => 'sftp.example.test', 'username' => 'me', 'password' => 'secret']],
        ]] + $payload);
        $before = $templates->getTemplateById((int)$template->id);

        $this->plugin()->edition = Plugin::EDITION_LITE;
        try {
            $edited = $templates->createTemplateFromRequest($payload, $templates->getTemplateById((int)$template->id));
            self::assertTrue($templates->saveTemplate($edited), json_encode($edited->getErrors()) ?: '');
            $after = $templates->getTemplateById((int)$template->id);
            self::assertSame('Renamed', $after->name);
            self::assertSame($before->settings, $after->settings);
            self::assertTrue($after->exportsOnlyNewRows());

            // Lite still cannot set these up.
            $edited->settings['delivery']['sftp']['host'] = 'other.example.test';
            $edited->settings['queueThreshold'] = 60;
            self::assertFalse($templates->saveTemplate($edited));
            self::assertEqualsCanonicalizing(['delivery', 'queueThreshold'], array_keys($edited->getErrors()));
            $new = $templates->createTemplateFromRequest(['filters' => ['onlyNewRows' => '1']] + $payload);
            self::assertFalse($templates->saveTemplate($new));

            $this->expectException(\yii\base\UserException::class);
            $this->expectExceptionMessage('Pro edition');
            $this->plugin()->get('exports')->runTemplate($after, null);
        } finally {
            $this->plugin()->edition = Plugin::EDITION_PRO;
        }
    }

    private function user(string $name): User
    {
        $user = new User(['username' => $name, 'email' => $name . '@example.test']);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));

        return $this->users[] = $user;
    }

    /** @param array<string, mixed> $filters */
    private function newRowsTemplate(array $filters = []): ExportTemplate
    {
        return $this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username']],
            'filters' => $filters + ['onlyNewRows' => '1'],
        ]);
    }

    /** @return string[] */
    private function names(ExportRun $run): array
    {
        return array_map(strval(...), array_column(array_slice($this->csvRows($run), 1), 0));
    }
}
