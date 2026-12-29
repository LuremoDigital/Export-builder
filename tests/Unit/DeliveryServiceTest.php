<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\Tests\Unit;

use Luremo\DataExportBuilder\services\DeliveryService;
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
}
