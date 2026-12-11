<?php declare(strict_types=1);

/*
    This file is a part of myTinyTodo.
    (C) Copyright 2026 Max Pozdeev <maxpozdeev@gmail.com>
    Licensed under the GNU GPL version 2 or any later. See file COPYRIGHT for details.
*/

require_once(MTTINC. 'class.upload.manager.php');
require_once(MTTINC. 'class.backup.restorehandler.php');
require_once(MTTINC. 'class.upload.types.php');

use MTTUpload\UploadContext;
use MTTUpload\UploadException;
use MTTUpload\UploadHandler;
use MTTUpload\UploadManager;

/**
 * Generic chunked upload API.
 */
class UploadsController extends ApiController
{
    private const UPLOAD_ERROR_NAMES = [
        UPLOAD_ERR_INI_SIZE => 'UPLOAD_ERR_INI_SIZE',
        UPLOAD_ERR_FORM_SIZE => 'UPLOAD_ERR_FORM_SIZE',
        UPLOAD_ERR_PARTIAL => 'UPLOAD_ERR_PARTIAL',
        UPLOAD_ERR_NO_FILE => 'UPLOAD_ERR_NO_FILE',
        UPLOAD_ERR_NO_TMP_DIR => 'UPLOAD_ERR_NO_TMP_DIR',
        UPLOAD_ERR_CANT_WRITE => 'UPLOAD_ERR_CANT_WRITE',
        UPLOAD_ERR_EXTENSION => 'UPLOAD_ERR_EXTENSION',
    ];

    private const UPLOAD_ERROR_STATUS = [
        UPLOAD_ERR_INI_SIZE => 413,
        UPLOAD_ERR_FORM_SIZE => 413,
        UPLOAD_ERR_PARTIAL => 400,
        UPLOAD_ERR_NO_FILE => 400,
        UPLOAD_ERR_NO_TMP_DIR => 500,
        UPLOAD_ERR_CANT_WRITE => 500,
        UPLOAD_ERR_EXTENSION => 500,
    ];

    protected function createUploadManager(): UploadManager
    {
        return new UploadManager();
    }

    /**
     * Upload handlers are hardcoded for now. If extensions or more upload
     * scenarios need their own purpose, we will create a registry or a similar
     * registration mechanism instead of extending this match.
     */
    protected function createUploadHandler(string $purpose): ?UploadHandler
    {
        return match ($purpose) {
            'backup.restore' => new \MTTBackup\BackupRestoreUploadHandler(),
            default => null,
        };
    }

    public function postStart(): void
    {
        $this->access->checkLoggedIn();

        $data = $this->jsonBody();
        $purpose = trim((string)($data['purpose'] ?? ''));
        $name = (string)($data['name'] ?? '');
        $size = (int)($data['size'] ?? 0);
        $extra = (isset($data['extra']) && is_array($data['extra'])) ? $data['extra'] : [];

        $handler = $this->createUploadHandler($purpose);
        if ($handler === null) {
            $this->fail('Unknown upload purpose', 'unknown_upload_purpose', 400);
            return;
        }

        $uploadContext = $this->uploadContext();
        try {
            $handler->authorize($uploadContext, $data);
        }
        catch (UploadException $e) {
            $this->failUploadException($e);
            return;
        }

        if ($size <= 0) {
            $this->fail('Invalid upload size', 'invalid_size', 400);
            return;
        }
        if ($size > UploadManager::MAX_UPLOAD_SIZE) {
            $this->fail('File is too large', 'size_too_large', 413);
            return;
        }

        $manager = $this->createUploadManager();
        $session = $manager->init($purpose, $name, $size, $uploadContext->userId, $extra);
        if ($session === null) {
            $this->failManager($manager);
            return;
        }

        try {
            $handler->validate($session);
        }
        catch (UploadException $e) {
            $manager->abort($session->id);
            $this->failUploadException($e);
            return;
        }

        $this->response->data = [
            'ok' => true,
            'uploadId' => $session->id,
            'chunkSize' => $session->chunkSize,
            'totalChunks' => $session->totalChunks,
            'size' => $session->size,
            'expiresIn' => UploadManager::SESSION_TTL,
        ];
    }

    public function postChunk(string $uploadId, string $index): void
    {
        $this->access->checkLoggedIn();

        $manager = $this->createUploadManager();
        $session = $manager->getSession($uploadId);
        if ($session === null) {
            $this->failManager($manager);
            return;
        }
        if ($session->userId !== ($this->context->viewerUserId() ?? 0)) {
            $this->fail('Access denied', 'access_denied', 403);
            return;
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            $this->failUploadError(UPLOAD_ERR_NO_FILE);
            return;
        }
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $this->failUploadError($error);
            return;
        }

        $tmpPath = $file['tmp_name'] ?? '';
        if (!is_string($tmpPath) || $tmpPath === '' || !is_file($tmpPath)) {
            $this->failUploadError(UPLOAD_ERR_NO_FILE);
            return;
        }

        if (!$manager->saveChunk($uploadId, (int)$index, $tmpPath)) {
            $this->failManager($manager);
            return;
        }

        $this->response->data = [
            'ok' => true,
            'received' => (int)$index,
        ];
    }

    public function postComplete(string $uploadId): void
    {
        $this->access->checkLoggedIn();

        $manager = $this->createUploadManager();
        $session = $manager->getSession($uploadId);
        if ($session === null) {
            $this->failManager($manager);
            return;
        }
        if ($session->userId !== ($this->context->viewerUserId() ?? 0)) {
            $this->fail('Access denied', 'access_denied', 403);
            return;
        }

        $handler = $this->createUploadHandler($session->purpose);
        if ($handler === null) {
            $manager->abort($uploadId);
            $this->fail('Unknown upload purpose', 'unknown_upload_purpose', 400);
            return;
        }

        $result = null;
        try {
            try {
                $handler->authorize($this->uploadContext(), $session->extra);
                $handler->validate($session);
            }
            catch (UploadException $e) {
                $this->failUploadException($e);
                return;
            }

            $filePath = $manager->assemble($uploadId);
            if ($filePath === null) {
                $this->failManager($manager);
                return;
            }
            $result = $handler->handle($filePath, $session);
        }
        finally {
            $manager->abort($uploadId);
        }

        if ($result === null) {
            return;
        }
        $this->response->data = [
            'ok' => $result->ok,
            'error' => $result->error,
            'msg' => $result->msg,
            'redirect' => $result->redirect,
            'data' => $result->data,
        ];
    }

    public function deleteUpload(string $uploadId): void
    {
        $this->access->checkLoggedIn();

        $manager = $this->createUploadManager();
        $session = $manager->getSession($uploadId);
        if ($session === null) {
            $this->response->data = ['ok' => true];
            return;
        }
        if ($session->userId !== ($this->context->viewerUserId() ?? 0)) {
            $this->fail('Access denied', 'access_denied', 403);
            return;
        }

        $manager->abort($uploadId);
        $this->response->data = ['ok' => true];
    }

    private function jsonBody(): array
    {
        $body = $this->req->jsonBody;
        if (!is_array($body)) {
            $body = $this->req->decodeJsonBody();
        }
        return is_array($body) ? $body : [];
    }

    private function uploadContext(): UploadContext
    {
        return new UploadContext(
            $this->context->viewerUserId() ?? 0,
            $this->context->isAdmin(),
            $this->context->viewerUsername() ?? ''
        );
    }

    private function fail(string $message, string $code, int $status): void
    {
        $this->response->code = $status;
        $this->response->data = [
            'ok' => false,
            'error' => $message,
            'code' => $code,
        ];
    }

    private function failUploadException(UploadException $e): void
    {
        $this->fail($e->getMessage(), $e->errorCode, $e->httpStatus);
    }

    private function failUploadError(int $error): void
    {
        $name = self::UPLOAD_ERROR_NAMES[$error] ?? (string)$error;
        $status = self::UPLOAD_ERROR_STATUS[$error] ?? 400;
        $this->fail(__('upload_error', false, $name), $name, $status);
    }

    private function failManager(UploadManager $manager): void
    {
        $code = $manager->lastErrorCode ?? 'upload_error';
        $message = $manager->lastErrorString ?? 'Upload error';
        $status = match ($code) {
            'invalid_id', 'session_not_found' => 404,
            'invalid_chunk_size' => 413,
            'invalid_purpose', 'invalid_size', 'invalid_user', 'invalid_name',
            'invalid_chunk_index', 'chunk_not_readable', 'chunk_missing', 'size_mismatch' => 400,
            'upload_dir_failed', 'upload_dir_unwritable', 'session_dir_failed',
            'meta_read_failed', 'meta_invalid', 'meta_encode_failed', 'meta_write_failed',
            'chunk_save_failed', 'assemble_failed', 'cleanup_failed' => 500,
            default => 400,
        };
        $this->fail($message, $code, $status);
    }
}
