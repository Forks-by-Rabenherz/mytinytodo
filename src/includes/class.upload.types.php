<?php declare(strict_types=1);

/*
    This file is a part of myTinyTodo.
    (C) Copyright 2026 Max Pozdeev <maxpozdeev@gmail.com>
    Licensed under the GNU GPL version 2 or any later. See file COPYRIGHT for details.
*/

namespace MTTUpload;

/**
 * Metadata of a chunked upload session.
 */
final class UploadSession
{
    public string $id = '';
    public string $purpose = '';
    public int $userId = 0;
    public string $originalName = '';
    public int $size = 0;
    public int $chunkSize = 0;
    public int $totalChunks = 0;
    public int $createdAt = 0;
    public array $extra = [];

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'purpose' => $this->purpose,
            'userId' => $this->userId,
            'name' => $this->originalName,
            'size' => $this->size,
            'chunkSize' => $this->chunkSize,
            'totalChunks' => $this->totalChunks,
            'created' => $this->createdAt,
            'extra' => $this->extra,
        ];
    }

    public static function fromArray(array $data): self
    {
        $session = new self();
        $session->id = (string)($data['id'] ?? '');
        $session->purpose = (string)($data['purpose'] ?? '');
        $session->userId = (int)($data['userId'] ?? 0);
        $session->originalName = (string)($data['name'] ?? '');
        $session->size = (int)($data['size'] ?? 0);
        $session->chunkSize = (int)($data['chunkSize'] ?? 0);
        $session->totalChunks = (int)($data['totalChunks'] ?? 0);
        $session->createdAt = (int)($data['created'] ?? 0);
        $session->extra = (isset($data['extra']) && is_array($data['extra'])) ? $data['extra'] : [];
        return $session;
    }
}

/**
 * Error raised by an upload handler before or during upload processing.
 */
final class UploadException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400
    ) {
        parent::__construct($message);
    }
}

/**
 * Request context for an upload handler.
 */
final class UploadContext
{
    public function __construct(
        public readonly int $userId,
        public readonly bool $isAdmin,
        public readonly string $username = ''
    ) {
    }
}

/**
 * Scenario-specific upload policy.
 */
interface UploadPolicy
{
    /**
     * Checks permissions before an upload session is created.
     *
     * @param array $meta upload start metadata
     * @throws UploadException
     */
    public function authorize(UploadContext $context, array $meta): void;

    /**
     * Checks that the created session is allowed by this policy.
     *
     * @throws UploadException
     */
    public function validate(UploadSession $session): void;
}

/**
 * Upload policy for restoring a database backup.
 */
final class BackupRestoreUploadPolicy implements UploadPolicy
{
    public function authorize(UploadContext $context, array $meta): void
    {
        if (!$context->isAdmin) {
            throw new UploadException('access_denied', __('denied'), 403);
        }
    }

    public function validate(UploadSession $session): void
    {
        $extension = strtolower(pathinfo($session->originalName, PATHINFO_EXTENSION));
        if ($extension !== 'xml') {
            throw new UploadException('invalid_file_type', 'Invalid backup file extension', 400);
        }
    }
}
