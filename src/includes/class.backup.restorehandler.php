<?php declare(strict_types=1);

/*
    This file is a part of myTinyTodo.
    (C) Copyright 2026 Max Pozdeev <maxpozdeev@gmail.com>
    Licensed under the GNU GPL version 2 or any later. See file COPYRIGHT for details.
*/

namespace MTTBackup;

use MTTUpload\UploadContext;
use MTTUpload\UploadException;
use MTTUpload\UploadHandler;
use MTTUpload\UploadResult;
use MTTUpload\UploadSession;

require_once(MTTINC. 'class.upload.types.php');
require_once(MTTINC. 'class.backup.restore.php');

/**
 * Processes a chunked upload as a database backup restore.
 */
final class BackupRestoreUploadHandler implements UploadHandler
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

    public function handle(string $filePath, UploadSession $session): UploadResult
    {
        $restore = new Restore();
        if (!$restore->isLocal($filePath)) {
            return UploadResult::error($restore->lastErrorString ?? 'Backup file is not readable');
        }
        if (!$restore->restore()) {
            return UploadResult::error($restore->lastErrorString ?? 'Restore failed');
        }
        return UploadResult::success(__('backup.done'), get_mttinfo('url'));
    }
}
