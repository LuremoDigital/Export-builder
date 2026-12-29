<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\services\DeliveryService;
use phpseclib3\Net\SFTP;
use PHPUnit\Framework\TestCase;
use yii\base\Exception;

final class DeliveryServiceTest extends TestCase
{
    public function testWebhookRedirectResponsesFailDelivery(): void
    {
        $method = new \ReflectionMethod(DeliveryService::class, 'assertSuccessfulWebhookStatus');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The webhook answered with HTTP status 302.');
        $method->invoke(null, 302);
    }

    public function testSuccessfulWebhookResponsesAreAccepted(): void
    {
        $method = new \ReflectionMethod(DeliveryService::class, 'assertSuccessfulWebhookStatus');

        $method->invoke(null, 204);

        self::addToAssertionCount(1);
    }

    public function testTheFingerprintLooksLikeTheOneOfOpenSsh(): void
    {
        // Made with: ssh-keygen -lf key.pub
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPstqBC+iztqWCLw4u4Iq6tnuOTcQDgeh7l96uaQ4PHa';

        self::assertSame('SHA256:ixpm9VEvEAm1rP/CQqxYPiZiOrGxUXVYDEQnCqFYbaY', (new \ReflectionMethod(DeliveryService::class, 'fingerprint'))->invoke(null, $key));
    }

    public function testSftpSettingsKeepOneShape(): void
    {
        $empty = ['host' => '', 'port' => 22, 'username' => '', 'password' => '', 'privateKey' => '', 'fingerprint' => '', 'folder' => ''];

        self::assertSame($empty, DeliveryService::normalizeSftp(null));
        self::assertSame(['host' => 'sftp.example.com', 'port' => 2222] + $empty, DeliveryService::normalizeSftp([
            'host' => ' sftp.example.com ',
            'port' => '2222',
            'username' => ['nested'],
            'unknown' => 'x',
        ]));
    }

    public function testSpacesInAnSftpPasswordCount(): void
    {
        // It is also the password of a private key.
        foreach ([' example ' => ' example ', '$SFTP_PASSWORD' => '$SFTP_PASSWORD', '   ' => ''] as $posted => $expected) {
            self::assertSame($expected, DeliveryService::normalizeSftp(['password' => $posted, 'privateKey' => '/key'])['password']);
        }
    }

    public function testAServerThatCanReplaceInOneStepDoesSo(): void
    {
        $sftp = $this->createMock(SFTP::class);
        $sftp->method('getSupportedExtensions')->willReturn(['posix-rename@openssh.com' => '1']);
        $sftp->expects(self::once())->method('posix_rename')->with('a.csv.7.part', 'a.csv')->willReturn(false);
        $sftp->expects(self::never())->method('rename');
        $sftp->expects(self::never())->method('delete');

        self::assertFalse($this->replaceOnSftp($sftp));
    }

    public function testTheOldSftpFileComesBackWhenItCannotBeReplaced(): void
    {
        $files = ['a.csv' => 'old', 'a.csv.7.part' => 'new'];
        $refuseNewFile = true;
        $sftp = $this->createMock(SFTP::class);
        $sftp->method('getSupportedExtensions')->willReturn([]);
        $sftp->method('rename')->willReturnCallback(static function(string $from, string $to) use (&$files, &$refuseNewFile): bool {
            if (!isset($files[$from]) || isset($files[$to]) || ($refuseNewFile && $files[$from] === 'new')) {
                return false;
            }
            $files[$to] = $files[$from];
            unset($files[$from]);

            return true;
        });
        $sftp->method('delete')->willReturnCallback(static function(string $path) use (&$files): bool {
            unset($files[$path]);

            return true;
        });

        self::assertFalse($this->replaceOnSftp($sftp));
        self::assertSame('old', $files['a.csv']);

        $refuseNewFile = false;
        self::assertTrue($this->replaceOnSftp($sftp));
        self::assertSame(['a.csv' => 'new'], $files);
    }

    private function replaceOnSftp(SFTP $sftp): bool
    {
        return (new \ReflectionMethod(DeliveryService::class, 'replaceOnSftp'))->invoke(null, $sftp, 'a.csv.7.part', 'a.csv');
    }
}
