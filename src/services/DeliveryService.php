<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\models\VolumeFolder;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Luremo\DataExportBuilder\helpers\CapabilityHelper;
use Luremo\DataExportBuilder\helpers\WebhookUrlHelper;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use yii\base\Exception;
use yii\base\UserException;

final class DeliveryService extends Component
{
    /** Most mail servers refuse larger messages. */
    private const MAX_ATTACHMENT_BYTES = 15 * 1024 * 1024;

    /**
     * @return array{emailRecipients:array<int,string>,emailSubject:string,webhookUrl:string,webhookSecret:string,remoteVolumeUid:string,remoteSubpath:string,keepLocalCopy:bool,fileName:string,sftp:array<string, int|string>}
     */
    public function normalizeSettings(array $settings): array
    {
        $delivery = is_array($settings['delivery'] ?? null) ? $settings['delivery'] : [];

        return [
            'emailRecipients' => array_values(array_filter(array_map(
                static fn(mixed $value): string => trim((string)$value),
                is_array($delivery['emailRecipients'] ?? null) ? $delivery['emailRecipients'] : []
            ), static fn(string $value): bool => $value !== '')),
            'emailSubject' => trim((string)($delivery['emailSubject'] ?? '')),
            'webhookUrl' => trim((string)($delivery['webhookUrl'] ?? '')),
            'webhookSecret' => trim((string)($delivery['webhookSecret'] ?? '')),
            'remoteVolumeUid' => trim((string)($delivery['remoteVolumeUid'] ?? '')),
            'remoteSubpath' => trim((string)($delivery['remoteSubpath'] ?? '')),
            'keepLocalCopy' => (bool)($delivery['keepLocalCopy'] ?? true),
            'fileName' => trim((string)($delivery['fileName'] ?? '')),
            'sftp' => self::normalizeSftp($delivery['sftp'] ?? null),
        ];
    }

    /**
     * @return array{host:string,port:int,username:string,password:string,privateKey:string,fingerprint:string,folder:string}
     */
    public static function normalizeSftp(mixed $sftp): array
    {
        $text = static fn(string $key): string => is_array($sftp) && is_scalar($sftp[$key] ?? null) ? trim((string)$sftp[$key]) : '';

        return [
            'host' => $text('host'),
            'port' => $text('port') !== '' ? (int)$text('port') : 22,
            'username' => $text('username'),
            // Spaces around it can be part of the password.
            'password' => $text('password') !== '' ? (string)$sftp['password'] : '',
            'privateKey' => $text('privateKey'),
            'fingerprint' => $text('fingerprint'),
            'folder' => $text('folder'),
        ];
    }

    /**
     * A mark that changes with the places a file goes to. It is hashed, because a webhook URL can hold a key.
     */
    public function destinationMark(array $settings): string
    {
        $settings = $this->normalizeSettings($settings);
        $places = array_intersect_key($settings, array_flip(['emailRecipients', 'webhookUrl', 'remoteVolumeUid', 'remoteSubpath']));
        // Only when it is used, or runs that waited during the update would get another mark.
        if ($settings['sftp']['host'] !== '') {
            $places['sftp'] = array_intersect_key($settings['sftp'], array_flip(['host', 'port', 'username', 'folder']));
        }

        return hash_hmac('sha256', (string)json_encode($places), Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Fills in an environment variable. One that is missing must not look like a setting that was left empty.
     */
    private static function resolveEnv(string $value): string
    {
        $resolved = (string)App::parseEnv($value);
        if ($value !== '' && trim($resolved) === '') {
            throw new UserException(Plugin::t('The environment variable {name} is missing or empty on this server.', ['name' => $value]));
        }

        return $resolved;
    }

    /**
     * Fills in environment variables. One variable may hold several addresses.
     *
     * @param string[] $emails
     * @return string[]
     */
    public static function parseEmails(array $emails): array
    {
        $parsed = [];
        foreach ($emails as $email) {
            array_push($parsed, ...(preg_split('/[\s,;]+/', (string)App::parseEnv($email), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }

        return array_values(array_unique($parsed));
    }

    /**
     * @return array<int, array{label:string,value:string}>
     */
    public function getVolumeOptions(): array
    {
        $options = [['label' => Plugin::t('Do not copy to a volume'), 'value' => '']];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $options[] = [
                'label' => Craft::t('site', $volume->name),
                'value' => $volume->uid,
            ];
        }

        return $options;
    }

    /**
     * Sends the file everywhere it has to go. A channel that fails does not stop the others.
     *
     * @return array{storageType:string,keepLocalCopy:bool,errors:string[]}
     */
    public function deliverRun(ExportTemplate $template, ExportRun $run): array
    {
        $settings = $this->normalizeSettings($template->settings);
        $channels = array_filter([
            'webhook' => $settings['webhookUrl'] !== '' ? fn() => $this->sendWebhook($template, $run, $settings) : null,
            'email' => $settings['emailRecipients'] !== [] ? fn() => $this->sendEmail($template, $run, $settings) : null,
            'volume' => $settings['remoteVolumeUid'] !== ''
                ? fn() => $this->uploadToVolume($run, $settings['remoteVolumeUid'], $settings['remoteSubpath'])
                : null,
            'sftp' => $settings['sftp']['host'] !== '' ? fn() => $this->uploadToSftp($template, $run, $settings['sftp']) : null,
        ]);

        $errors = [];
        if ($channels !== [] && !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_DELIVERY)) {
            $errors[] = Plugin::t('Delivery by email, webhook, volume or SFTP needs the Pro edition.');
            $channels = [];
        }

        // The columns are those of when the run was started. New recipients may not be meant to see them.
        // Without any destination left, the rows would count as sent while nobody got them.
        $mark = $run->templateSnapshot['destinations'] ?? null;
        if ($errors === [] && $mark !== null && $mark !== $this->destinationMark($template->settings)) {
            $errors[] = Plugin::t('The delivery settings changed after this run was started, so the file was not sent. Check the file, then choose “Try again” to send it with the new settings.');
            $channels = [];
        }

        foreach ($channels as $name => $send) {
            try {
                $send();
            } catch (\Throwable $exception) {
                Craft::error($exception, 'data-export-builder');
                $errors[] = $exception instanceof UserException ? $exception->getMessage() : match ($name) {
                    'webhook' => Plugin::t('The webhook could not be called.'),
                    'email' => Plugin::t('The email could not be sent.'),
                    'sftp' => Plugin::t('The file could not be sent to the SFTP server.'),
                    default => Plugin::t('The file could not be copied to the volume.'),
                };
            }
        }

        $isRemote = $settings['remoteVolumeUid'] !== '' && $errors === [];

        return [
            'storageType' => $isRemote ? 'volume' : 'local',
            'keepLocalCopy' => $settings['keepLocalCopy'] || !$isRemote,
            'errors' => $errors,
        ];
    }

    /**
     * Tells the people who asked for it that a scheduled export failed.
     */
    public function notifyFailure(ExportTemplate $template, string $reason): void
    {
        $recipients = self::parseEmails(Plugin::$plugin->get('schedules')->normalizeSettings($template->settings)['notifyEmails']);
        if ($recipients === [] || !CapabilityHelper::hasFeature(CapabilityHelper::FEATURE_SCHEDULES)) {
            return;
        }

        try {
            Craft::$app->getMailer()->compose()
                ->setTo($recipients)
                ->setSubject(Plugin::t('Scheduled export failed: {name}', ['name' => $template->name]))
                ->setTextBody(implode("\n\n", [
                    Plugin::t('The scheduled export “{name}” failed.', ['name' => $template->name]),
                    $reason,
                    UrlHelper::cpUrl('data-export-builder/exports/' . $template->id),
                ]))
                ->send();
        } catch (\Throwable $exception) {
            Craft::error($exception, 'data-export-builder');
        }
    }

    /**
     * @param array{emailRecipients:array<int,string>,emailSubject:string} $settings
     */
    private function sendEmail(ExportTemplate $template, ExportRun $run, array $settings): void
    {
        if (filesize((string)$run->filePath) > self::MAX_ATTACHMENT_BYTES) {
            throw new UserException(Plugin::t('The file is too large to email. Use a webhook, a volume or SFTP instead.'));
        }

        $missing = array_filter($settings['emailRecipients'], static fn(string $email): bool => self::parseEmails([$email]) === []);
        $recipients = self::parseEmails($settings['emailRecipients']);
        if ($recipients === []) {
            self::resolveEnv((string)reset($missing));
        }

        $message = Craft::$app->getMailer()
            ->compose()
            ->setTo($recipients)
            ->setSubject($settings['emailSubject'] !== '' ? $settings['emailSubject'] : Plugin::t('Export ready: {name}', ['name' => $template->name]))
            ->setTextBody(Plugin::t('The export “{name}” is attached. It has {rows, plural, =1{1 row} other{# rows}}.', [
                'name' => $template->name,
                'rows' => (int)$run->rowCount,
            ]))
            ->attach((string)$run->filePath, ['fileName' => $run->fileName]);

        if (!$message->send()) {
            throw new UserException(Plugin::t('The email could not be sent.'));
        }

        // The others have their email. This still has to be known.
        array_map(self::resolveEnv(...), $missing);
    }

    /**
     * @param array{webhookUrl:string,webhookSecret:string} $settings
     */
    private function sendWebhook(ExportTemplate $template, ExportRun $run, array $settings): void
    {
        $settings['webhookUrl'] = trim(self::resolveEnv($settings['webhookUrl']));
        $settings['webhookSecret'] = self::resolveEnv($settings['webhookSecret']);
        $stream = null;
        try {
            $destination = WebhookUrlHelper::resolvePublicDestination($settings['webhookUrl']);
            if (!defined('CURLOPT_RESOLVE')) {
                throw new Exception('Webhook delivery requires the PHP cURL extension.');
            }
            $payload = json_encode([
                'templateId' => $template->id,
                'templateName' => $template->name,
                'templateHandle' => $template->handle,
                'runId' => $run->id,
                'format' => $run->format,
                'rowCount' => $run->rowCount,
                'fileName' => $run->fileName,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $timestamp = (string)time();
            $stream = fopen((string)$run->filePath, 'rb');
            if ($stream === false) {
                throw new Exception('Could not open export file for webhook delivery.');
            }

            $resolvedAddress = str_contains($destination['address'], ':')
                ? '[' . $destination['address'] . ']'
                : $destination['address'];

            $response = (new Client(['connect_timeout' => 10, 'timeout' => 180]))->post($settings['webhookUrl'], [
                'allow_redirects' => false,
                'http_errors' => false,
                'curl' => [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $destination['host'], $destination['port'], $resolvedAddress)]],
                'headers' => array_filter([
                    'X-Data-Export-Builder-Signature' => $settings['webhookSecret'] !== ''
                        ? WebhookUrlHelper::buildSignature($timestamp, $payload, (string)$run->filePath, $settings['webhookSecret'])
                        : null,
                    'X-Data-Export-Builder-Timestamp' => $timestamp,
                    'X-Data-Export-Builder-Idempotency-Key' => 'run-' . ($run->deliveryKey ?? (string)$run->id),
                ]),
                'multipart' => [
                    [
                        'name' => 'payload',
                        'contents' => $payload,
                        'headers' => ['Content-Type' => 'application/json'],
                    ],
                    [
                        'name' => 'file',
                        'contents' => $stream,
                        'filename' => $run->fileName ?? basename($run->filePath),
                    ],
                ],
            ]);

            self::assertSuccessfulWebhookStatus($response->getStatusCode());
        } catch (\InvalidArgumentException $exception) {
            throw new UserException($exception->getMessage(), 0, $exception);
        } catch (GuzzleException $exception) {
            throw new UserException(Plugin::t('The webhook could not be reached.'), 0, $exception);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private static function assertSuccessfulWebhookStatus(int $statusCode): void
    {
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new UserException(Plugin::t('The webhook answered with HTTP status {status}.', ['status' => $statusCode]));
        }
    }

    /**
     * @throws Exception
     */
    private function uploadToVolume(ExportRun $run, string $volumeUid, string $subpath): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeByUid($volumeUid);
        if ($volume === null) {
            throw new UserException(Plugin::t('The volume to copy the file to no longer exists.'));
        }

        $folder = Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id);
        if ($folder === null) {
            throw new Exception(sprintf('Volume "%s" does not have a root folder.', $volume->name));
        }

        if ($subpath !== '') {
            $folder = $this->ensureFolderPath($folder, $subpath);
        }

        // Not the name it is delivered with, which can be the same for two runs at the same time.
        $tempPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . basename((string)$run->filePath);
        FileHelper::createDirectory(dirname($tempPath));
        if (!copy($run->filePath, $tempPath)) {
            throw new Exception(sprintf('Could not stage export file "%s" for remote upload.', $run->filePath));
        }

        try {
            $asset = new Asset();
            $asset->tempFilePath = $tempPath;
            $asset->newFolderId = $folder->id;
            $asset->newFilename = $run->fileName ?? basename($run->filePath);
            $asset->avoidFilenameConflicts = true;
            $asset->setScenario(Asset::SCENARIO_CREATE);

            if (!Craft::$app->getElements()->saveElement($asset)) {
                throw new Exception('Could not save export file to the selected asset volume.');
            }
        } finally {
            if (is_file($tempPath)) {
                FileHelper::unlink($tempPath);
            }
        }
    }

    /**
     * @param array{host:string,port:int,username:string,password:string,privateKey:string,fingerprint:string,folder:string} $settings
     */
    private function uploadToSftp(ExportTemplate $template, ExportRun $run, array $settings): void
    {
        $port = $settings['port'];
        ['host' => $host, 'username' => $username, 'password' => $password, 'privateKey' => $privateKey, 'fingerprint' => $expected, 'folder' => $folder]
            = array_map(static fn(mixed $value): string => self::resolveEnv((string)$value), $settings);

        try {
            $sftp = new SFTP($host, $port, 10);
            // False when the server cannot prove that the key is its own.
            $hostKey = $sftp->getServerPublicHostKey() ?: throw new Exception('The signature of the host key is not valid.');
            $fingerprint = self::fingerprint($hostKey);
            $sftp->setTimeout(60);
        } catch (\Throwable $exception) {
            throw self::sftpFailure($exception, Plugin::t('The SFTP server could not be reached.'));
        }

        // This has to come before the login, or a server that pretends to be this one gets the password.
        if ($expected === '') {
            throw new UserException(Plugin::t('The SFTP server has the fingerprint {fingerprint}. Check with its owner that this is right, and fill it in at the delivery settings. Then choose “Try again”.', ['fingerprint' => $fingerprint]));
        }
        if ($fingerprint !== 'SHA256:' . rtrim((string)preg_replace('/^SHA256:/i', '', $expected), '=')) {
            throw new UserException(Plugin::t('Nothing was sent, because the SFTP server has another fingerprint than the one in the delivery settings: {fingerprint}. Check with its owner whether the server changed.', ['fingerprint' => $fingerprint]));
        }

        $credentials = $password;
        if ($privateKey !== '') {
            try {
                $credentials = PublicKeyLoader::loadPrivateKey((string)file_get_contents($privateKey), $password !== '' ? $password : false);
            } catch (\Throwable $exception) {
                throw self::sftpFailure($exception, Plugin::t('The private key for the SFTP server could not be read. Check its path and its password.'));
            }
        }

        $target = ($folder !== '' ? rtrim($folder, '/') . '/' : '') . $run->fileName;
        // Whoever picks up files may not find one that is only half there.
        $partial = sprintf('%s.%d.part', $target, $run->id);
        try {
            if (!$sftp->login($username, $credentials)) {
                throw new UserException(Plugin::t('The SFTP server refused the username, password or key.'));
            }

            $exists = $sftp->file_exists($target);
            if ($exists && $template->exportsOnlyNewRows()) {
                throw new UserException(Plugin::t('“{name}” is still on the SFTP server. It was not replaced, because this file does not hold the same rows. The rows come with the next run. Add the date and time to the file name to prevent this.', ['name' => $run->fileName]));
            }

            if (
                !$sftp->put($partial, (string)$run->filePath, SFTP::SOURCE_LOCAL_FILE)
                || !($exists ? self::replaceOnSftp($sftp, $partial, $target) : $sftp->rename($partial, $target))
            ) {
                Craft::error('SFTP: ' . $sftp->getLastSFTPError(), 'data-export-builder');
                $sftp->delete($partial, false);
                throw new UserException(Plugin::t('The file could not be saved on the SFTP server. Check that the folder exists, and that the user may write in it.'));
            }
        } catch (UserException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw self::sftpFailure($exception, Plugin::t('The connection with the SFTP server was lost.'));
        } finally {
            $sftp->disconnect();
        }
    }

    /** Replaces a file in one step, or else keeps the old one until the new one has its name. */
    private static function replaceOnSftp(SFTP $sftp, string $partial, string $target): bool
    {
        if (($sftp->getSupportedExtensions()['posix-rename@openssh.com'] ?? null) === '1') {
            return $sftp->posix_rename($partial, $target);
        }

        $old = $partial . '.old';
        if ($sftp->is_dir($target) || !$sftp->rename($target, $old)) {
            return false;
        }
        if (!$sftp->rename($partial, $target)) {
            $sftp->rename($old, $target);

            return false;
        }
        $sftp->delete($old, false);

        return true;
    }

    /** Written the way OpenSSH shows it. */
    private static function fingerprint(string $hostKey): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', (string)base64_decode(explode(' ', $hostKey)[1] ?? ''), true)), '=');
    }

    /** Logs only the message, because a stack trace can hold the password. */
    private static function sftpFailure(\Throwable $exception, string $message): UserException
    {
        Craft::error('SFTP: ' . $exception->getMessage(), 'data-export-builder');

        return new UserException($message);
    }

    /**
     * @throws Exception
     */
    private function ensureFolderPath(VolumeFolder $rootFolder, string $subpath): VolumeFolder
    {
        $assets = Craft::$app->getAssets();
        $folder = $rootFolder;

        foreach (array_values(array_filter(explode('/', str_replace('\\', '/', $subpath)))) as $segment) {
            $path = trim(($folder->path ? rtrim($folder->path, '/') . '/' : '') . $segment, '/') . '/';
            $existing = $assets->findFolder([
                'volumeId' => $folder->volumeId,
                'path' => $path,
            ]);

            if ($existing !== null) {
                $folder = $existing;
                continue;
            }

            $newFolder = new VolumeFolder([
                'parentId' => $folder->id,
                'volumeId' => $folder->volumeId,
                'name' => $segment,
                'path' => $path,
            ]);
            $assets->createFolder($newFolder);

            $folder = $assets->findFolder([
                'volumeId' => $rootFolder->volumeId,
                'path' => $path,
            ]) ?? throw new Exception(sprintf('Could not create export folder "%s".', $path));
        }

        return $folder;
    }
}
