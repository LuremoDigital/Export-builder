<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Integration;

use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;

/**
 * Needs an SFTP server of which this machine can also read the folder:
 * SFTP_TEST_HOST, SFTP_TEST_USER, SFTP_TEST_PASSWORD, SFTP_TEST_KEY and SFTP_TEST_FOLDER.
 */
final class SftpDeliveryTest extends IntegrationTestCase
{
    private string $folder;
    private string $fingerprint;

    protected function setUp(): void
    {
        if (!getenv('SFTP_TEST_HOST')) {
            self::markTestSkipped('Set SFTP_TEST_HOST to test with an SFTP server.');
        }

        $this->folder = getenv('SFTP_TEST_FOLDER') . '/' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        chmod($this->folder, 0777);

        $error = (string)$this->send($this->sftpTemplate(['fingerprint' => '']))->errorMessage;
        self::assertSame([], $this->files(), 'Nothing is sent to a server that nobody checked.');
        self::assertSame(1, preg_match('#SHA256:[A-Za-z0-9+/]{43}#', $error, $match), $error);
        $this->fingerprint = $match[0];
    }

    public function testSendsTheFileUnderItsOwnName(): void
    {
        $run = $this->send($this->sftpTemplate(fileName: 'ORD_{year}{month}{day}_{run}'));

        self::assertSame(ExportRun::STATUS_COMPLETED, $run->status, (string)$run->errorMessage);
        self::assertSame(sprintf('ORD_%s_%d.csv', date('Ymd'), $run->id), $run->fileName);
        self::assertSame([$run->fileName], $this->files());
        self::assertFileEquals((string)$run->filePath, $this->folder . '/' . $run->fileName);
        self::assertTrue($run->isDownloadable());
    }

    public function testLogsInWithAKey(): void
    {
        $run = $this->send($this->sftpTemplate(['password' => '', 'privateKey' => '$SFTP_TEST_KEY']));

        self::assertSame(ExportRun::STATUS_COMPLETED, $run->status, (string)$run->errorMessage);
        self::assertCount(1, $this->files());
    }

    public function testAFixedNameIsReplaced(): void
    {
        $template = $this->sftpTemplate(fileName: 'users.csv');
        $this->send($template);
        file_put_contents($this->folder . '/users.csv', 'old');

        $run = $this->send($template);
        self::assertSame(ExportRun::STATUS_COMPLETED, $run->status, (string)$run->errorMessage);
        self::assertSame(['users.csv'], $this->files());
        self::assertFileEquals((string)$run->filePath, $this->folder . '/users.csv');
    }

    public function testNewRowsDoNotReplaceRowsThatNobodyPickedUp(): void
    {
        $template = $this->sftpTemplate(fileName: 'users.csv', filters: ['onlyNewRows' => '1']);
        self::assertSame(ExportRun::STATUS_COMPLETED, $this->send($template)->status);
        $first = file_get_contents($this->folder . '/users.csv');

        $run = $this->send($template);
        self::assertSame(ExportRun::STATUS_FAILED, $run->status);
        self::assertStringContainsString('still on the SFTP server', (string)$run->errorMessage);
        self::assertSame($first, file_get_contents($this->folder . '/users.csv'));
        self::assertSame(['users.csv'], $this->files());
    }

    public function testRowsStayNewWhenTheirOnlyDestinationIsRemoved(): void
    {
        $templates = $this->plugin()->get('templates');
        $exports = $this->plugin()->get('exports');
        $template = $this->sftpTemplate(filters: ['onlyNewRows' => '1']);
        $sftp = $template->settings['delivery']['sftp'];
        $run = $exports->runTemplate($template, 1, true);

        $template->settings['delivery']['sftp'] = ['host' => ''] + $sftp;
        self::assertTrue($templates->saveTemplate($template));
        $run = $exports->performRun((int)$run->id);
        self::assertSame(ExportRun::STATUS_FAILED, $run->status);
        self::assertStringContainsString('delivery settings changed', (string)$run->errorMessage);

        $template->settings['delivery']['sftp'] = $sftp;
        self::assertTrue($templates->saveTemplate($template));
        $next = $this->send($template);
        self::assertSame(ExportRun::STATUS_COMPLETED, $next->status, (string)$next->errorMessage);
        self::assertSame($run->rowCount, $next->rowCount);
        self::assertSame(0, $this->send($template)->rowCount);
    }

    public function testAFileThatCannotBeReplacedStays(): void
    {
        $template = $this->sftpTemplate(fileName: 'users.csv');
        // A folder with the name of the file stands for anything that refuses the last step.
        mkdir($this->folder . '/users.csv');

        self::assertSame(ExportRun::STATUS_FAILED, $this->send($template)->status);
        self::assertSame(['users.csv'], $this->files(), 'The temporary file is gone.');
    }

    public function testProblemsAreExplained(): void
    {
        foreach ([
            'another fingerprint' => ['fingerprint' => 'SHA256:' . str_repeat('A', 43)],
            'refused the username' => ['password' => 'wrong'],
            'private key' => ['privateKey' => '/no/such/key'],
            'folder exists' => ['folder' => $this->folder . '/missing'],
            'could not be reached' => ['port' => '1'],
            '$DEB_NO_PASSWORD' => ['password' => '$DEB_NO_PASSWORD'],
        ] as $message => $settings) {
            $run = $this->send($this->sftpTemplate($settings));

            self::assertSame(ExportRun::STATUS_FAILED, $run->status);
            self::assertStringContainsString($message, (string)$run->errorMessage);
            self::assertTrue($run->isDownloadable());
        }
        self::assertSame([], $this->files());
    }

    public function testIncompleteSettingsCannotBeSaved(): void
    {
        $template = $this->sftpTemplate();
        $template->settings['delivery']['fileName'] = '../{week}';
        $template->settings['delivery']['sftp'] = ['host' => 'sftp://example.com', 'port' => '99999'];

        self::assertFalse($this->plugin()->get('templates')->saveTemplate($template));
        self::assertEqualsCanonicalizing(['fileName', 'sftpHost', 'sftpPort', 'sftpUsername', 'sftpPassword'], array_keys($template->getErrors()));
    }

    /**
     * @param array<string, string> $sftp
     * @param array<string, string> $filters
     */
    private function sftpTemplate(array $sftp = [], string $fileName = '', array $filters = []): ExportTemplate
    {
        return $this->template([
            'elementType' => 'users',
            'fields' => [['fieldPath' => 'username']],
            'filters' => $filters,
            'settings' => ['delivery' => ['fileName' => $fileName, 'sftp' => $sftp + [
                'host' => '$SFTP_TEST_HOST',
                'username' => '$SFTP_TEST_USER',
                'password' => '$SFTP_TEST_PASSWORD',
                'fingerprint' => $this->fingerprint ?? '',
                'folder' => $this->folder,
            ]]],
        ]);
    }

    private function send(ExportTemplate $template): ExportRun
    {
        return $this->plugin()->get('exports')->runTemplate($template, 1);
    }

    /** @return string[] */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
    }
}
