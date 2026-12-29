<?php

declare(strict_types=1);

namespace Luremo\DataExportBuilder\controllers;

use Craft;
use craft\web\Controller;
use Luremo\DataExportBuilder\models\ExportRun;
use Luremo\DataExportBuilder\models\ExportTemplate;
use Luremo\DataExportBuilder\Plugin;
use yii\base\UserException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Runs exports and serves their files.
 */
final class ExportController extends Controller
{
    protected array|bool|int $allowAnonymous = false;

    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('runDataExports');
        $template = $this->findTemplate((int)$this->request->getRequiredBodyParam('templateId'));

        try {
            $run = Plugin::$plugin->get('exports')->runTemplate($template, (int)Craft::$app->getUser()->getId());
        } catch (UserException $exception) {
            return $this->asFailure($exception->getMessage()) ?? $this->redirect('data-export-builder/exports');
        }

        return $this->runResponse($run);
    }

    public function actionRetry(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('runDataExports');

        return $this->runResponse(Plugin::$plugin->get('exports')->retryRun(
            $this->findRun((int)$this->request->getRequiredBodyParam('runId')),
            (int)Craft::$app->getUser()->getId()
        ));
    }

    /**
     * The current state of a run, for the page that waits for it.
     */
    public function actionStatus(): Response
    {
        $this->requireAcceptsJson();
        $run = $this->findRun((int)$this->request->getRequiredQueryParam('runId'));
        if (!$this->can('manageDataExports') && !$this->can('runDataExports') && !$this->can('downloadDataExports')) {
            throw new ForbiddenHttpException('You do not have permission to see exports.');
        }

        return $this->runResponse($run);
    }

    /**
     * The first rows of the export as it is filled in now, without saving it.
     */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('manageDataExports');
        $template = Plugin::$plugin->get('templates')->createTemplateFromRequest($this->request->getBodyParams());
        // Which rows are new depends on the earlier runs of this export.
        $template->id = (int)$this->request->getBodyParam('templateId') ?: null;

        try {
            $preview = Plugin::$plugin->get('exports')->preview($template);
        } catch (UserException $exception) {
            return $this->asJson(['error' => $exception->getMessage()]);
        }

        // Someone who may not download the data may not read it here either.
        if (!$this->can('downloadDataExports')) {
            $preview['rows'] = null;
        }

        return $this->asJson($preview);
    }

    public function actionDownload(int $templateId, int $runId): Response
    {
        $run = $this->findRun($runId);
        if ($run->templateId !== $templateId) {
            throw new NotFoundHttpException('Export run not found.');
        }

        if (!Plugin::$plugin->get('downloads')->canDownload($run)) {
            throw new ForbiddenHttpException('You do not have permission to download this export.');
        }

        return Plugin::$plugin->get('downloads')->sendRunFile($run);
    }

    private function runResponse(ExportRun $run): Response
    {
        return $this->asJson([
            'run' => [
                'id' => $run->id,
                'templateId' => $run->templateId,
                'status' => $run->status,
                'active' => $run->isActive(),
                'progress' => $run->getProgress(),
                'downloadUrl' => $run->getDownloadUrl(),
                'message' => $run->errorMessage,
                'html' => $this->getView()->renderTemplate('data-export-builder/_cp/exports/_includes/run-status', ['run' => $run]),
            ],
        ]);
    }

    private function findTemplate(int $templateId): ExportTemplate
    {
        return Plugin::$plugin->get('templates')->getTemplateById($templateId)
            ?? throw new NotFoundHttpException('Export template not found.');
    }

    private function findRun(int $runId): ExportRun
    {
        return Plugin::$plugin->get('templates')->getRunById($runId)
            ?? throw new NotFoundHttpException('Export run not found.');
    }

    private function can(string $permission): bool
    {
        return Craft::$app->getUser()->checkPermission($permission);
    }
}
