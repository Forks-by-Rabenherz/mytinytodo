<?php declare(strict_types=1);

/*
    This file is a part of myTinyTodo.
    (C) Copyright 2026 Max Pozdeev <maxpozdeev@gmail.com>
    Licensed under the GNU GPL version 2 or any later. See file COPYRIGHT for details.
*/

namespace MTTUpload;

require_once(MTTINC. 'class.upload.types.php');

/**
 * Stores chunks of an upload session and assembles them into a single file.
 */
final class UploadManager
{
    public const DEFAULT_CHUNK_SIZE = 750000;
    public const MIN_CHUNK_SIZE = 1024;
    public const MAX_UPLOAD_SIZE = 536870912; // 512 MiB
    public const SESSION_TTL = 3600;

    private const ID_PATTERN = '/^[a-f0-9]{32}$/';
    private const PURPOSE_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/i';
    private const META_FILE = 'meta.json';
    private const ASSEMBLED_FILE = 'assembled.bin';

    public ?string $lastErrorString = null;
    public ?string $lastErrorCode = null;

    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $defaultDir = defined('MTTPATH') ? MTTPATH. 'db/uploads' : dirname(__DIR__). '/db/uploads';
        $this->baseDir = rtrim($baseDir ?? $defaultDir, '/\\');
    }

    public function init(string $purpose, string $originalName, int $size, int $userId, array $extra = []): ?UploadSession
    {
        $this->resetError();

        $purpose = trim($purpose);
        if (preg_match(self::PURPOSE_PATTERN, $purpose) !== 1) {
            $this->fail('invalid_purpose', 'Invalid upload purpose');
            return null;
        }
        if ($size <= 0 || $size > self::MAX_UPLOAD_SIZE) {
            $this->fail('invalid_size', 'Invalid upload size');
            return null;
        }
        if ($userId <= 0) {
            $this->fail('invalid_user', 'Invalid user');
            return null;
        }

        $name = $this->normalizeName($originalName);
        if ($name === '') {
            $this->fail('invalid_name', 'Invalid file name');
            return null;
        }
        if (!$this->ensureBaseDir()) {
            return null;
        }
        $this->cleanupExpired();

        try {
            $uploadId = bin2hex(random_bytes(16));
        }
        catch (\Throwable $e) {
            $this->fail('random_failed', 'Failed to generate upload id');
            return null;
        }

        $dir = $this->sessionDir($uploadId);
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->fail('session_dir_failed', 'Failed to create upload session');
            return null;
        }

        $chunkSize = $this->calculateChunkSize();
        $session = new UploadSession();
        $session->id = $uploadId;
        $session->purpose = $purpose;
        $session->userId = $userId;
        $session->originalName = $name;
        $session->size = $size;
        $session->chunkSize = $chunkSize;
        $session->totalChunks = (int)ceil($size / $chunkSize);
        $session->createdAt = time();
        $session->extra = $extra;

        if (!$this->writeSession($session)) {
            $this->removeDirectory($dir);
            return null;
        }
        return $session;
    }

    private function normalizeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);
        if (strlen($name) > 255) {
            $name = substr($name, 0, 255);
        }
        return $name;
    }

    private function ensureBaseDir(): bool
    {
        if (!is_dir($this->baseDir)) {
            if (!@mkdir($this->baseDir, 0700, true) && !is_dir($this->baseDir)) {
                $this->fail('upload_dir_failed', 'Failed to create upload directory');
                return false;
            }
        }
        if (!is_writable($this->baseDir)) {
            $this->fail('upload_dir_unwritable', 'Upload directory is not writable');
            return false;
        }
        return true;
    }

    public function getSession(string $uploadId): ?UploadSession
    {
        $this->resetError();
        if (!$this->isValidId($uploadId)) {
            $this->fail('invalid_id', 'Invalid upload id');
            return null;
        }

        $path = $this->sessionDir($uploadId). '/'. self::META_FILE;
        if (!is_file($path) || !is_readable($path)) {
            $this->fail('session_not_found', 'Upload session not found');
            return null;
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            $this->fail('meta_read_failed', 'Failed to read upload metadata');
            return null;
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            $this->fail('meta_invalid', 'Invalid upload metadata');
            return null;
        }

        $session = UploadSession::fromArray($data);
        if ($session->id !== $uploadId || !$this->isValidSession($session)) {
            $this->fail('meta_invalid', 'Invalid upload metadata');
            return null;
        }
        return $session;
    }

    public function saveChunk(string $uploadId, int $index, string $tmpPath): bool
    {
        $this->resetError();
        $session = $this->getSession($uploadId);
        if ($session === null) {
            return false;
        }
        if ($index < 0 || $index >= $session->totalChunks) {
            $this->fail('invalid_chunk_index', 'Invalid chunk index');
            return false;
        }
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            $this->fail('chunk_not_readable', 'Chunk is not readable');
            return false;
        }

        $chunkSize = filesize($tmpPath);
        if ($chunkSize === false || $chunkSize <= 0 || $chunkSize > $session->chunkSize) {
            $this->fail('invalid_chunk_size', 'Invalid chunk size');
            return false;
        }

        $dest = $this->chunkPath($uploadId, $index);
        if (!@rename($tmpPath, $dest)) {
            if (!@copy($tmpPath, $dest)) {
                $this->fail('chunk_save_failed', 'Failed to save chunk');
                return false;
            }
            @unlink($tmpPath);
        }

        $savedSize = filesize($dest);
        if ($savedSize === false || $savedSize !== $chunkSize) {
            @unlink($dest);
            $this->fail('chunk_save_failed', 'Failed to save chunk');
            return false;
        }
        @touch($this->sessionDir($uploadId). '/'. self::META_FILE);
        return true;
    }

    public function assemble(string $uploadId): ?string
    {
        $this->resetError();
        $session = $this->getSession($uploadId);
        if ($session === null) {
            return null;
        }

        $dest = $this->sessionDir($uploadId). '/'. self::ASSEMBLED_FILE;
        if (is_file($dest) && is_readable($dest) && filesize($dest) === $session->size) {
            $this->removeChunks($uploadId, $session->totalChunks);
            return $dest;
        }

        $totalSize = 0;
        for ($i = 0; $i < $session->totalChunks; $i++) {
            $path = $this->chunkPath($uploadId, $i);
            if (!is_file($path) || !is_readable($path)) {
                $this->fail('chunk_missing', 'Chunk is missing: '. $i);
                return null;
            }
            $size = filesize($path);
            if ($size === false) {
                $this->fail('chunk_not_readable', 'Chunk is not readable: '. $i);
                return null;
            }
            $totalSize += $size;
        }
        if ($totalSize !== $session->size) {
            $this->fail('size_mismatch', 'Uploaded file size does not match');
            return null;
        }

        $dest = $this->sessionDir($uploadId). '/'. self::ASSEMBLED_FILE;
        $out = @fopen($dest, 'wb');
        if ($out === false) {
            $this->fail('assemble_failed', 'Failed to open assembled file');
            return null;
        }

        for ($i = 0; $i < $session->totalChunks; $i++) {
            $in = @fopen($this->chunkPath($uploadId, $i), 'rb');
            if ($in === false) {
                fclose($out);
                @unlink($dest);
                $this->fail('assemble_failed', 'Failed to open chunk: '. $i);
                return null;
            }
            $copied = stream_copy_to_stream($in, $out);
            fclose($in);
            if ($copied === false) {
                fclose($out);
                @unlink($dest);
                $this->fail('assemble_failed', 'Failed to copy chunk: '. $i);
                return null;
            }
        }
        fclose($out);

        $size = filesize($dest);
        if ($size === false || $size !== $session->size) {
            @unlink($dest);
            $this->fail('size_mismatch', 'Assembled file size does not match');
            return null;
        }
        $this->removeChunks($uploadId, $session->totalChunks);
        return $dest;
    }

    public function getAssembledPath(string $uploadId): ?string
    {
        $this->resetError();
        $session = $this->getSession($uploadId);
        if ($session === null) {
            return null;
        }

        $path = $this->sessionDir($uploadId). '/'. self::ASSEMBLED_FILE;
        if (!is_file($path) || !is_readable($path)) {
            $this->fail('assembled_not_found', 'Assembled file not found');
            return null;
        }

        $size = filesize($path);
        if ($size === false || $size !== $session->size) {
            $this->fail('assembled_size_mismatch', 'Assembled file size does not match');
            return null;
        }
        return $path;
    }

    public function abort(string $uploadId): void
    {
        $this->resetError();
        if (!$this->isValidId($uploadId)) {
            $this->fail('invalid_id', 'Invalid upload id');
            return;
        }
        $dir = $this->sessionDir($uploadId);
        if (is_dir($dir) && !$this->removeDirectory($dir)) {
            $this->fail('cleanup_failed', 'Failed to remove upload session');
        }
    }

    public function cleanupExpired(int $ttl = self::SESSION_TTL): int
    {
        $this->resetError();
        if ($ttl < 1) {
            $this->fail('invalid_ttl', 'Invalid TTL');
            return 0;
        }
        if (!is_dir($this->baseDir)) {
            return 0;
        }

        $removed = 0;
        $threshold = time() - $ttl;
        $dirs = glob($this->baseDir. '/*', GLOB_ONLYDIR);
        if ($dirs === false) {
            return 0;
        }
        foreach ($dirs as $dir) {
            if (is_link($dir) || !$this->isValidId(basename($dir))) {
                continue;
            }
            $meta = $dir. '/'. self::META_FILE;
            $mtime = is_file($meta) ? filemtime($meta) : filemtime($dir);
            if ($mtime !== false && $mtime < $threshold && $this->removeDirectory($dir)) {
                ++$removed;
            }
        }
        return $removed;
    }

    private function removeDirectory(string $dir): bool
    {
        if (is_link($dir)) {
            return @unlink($dir);
        }
        if (!is_dir($dir)) {
            return true;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir. '/'. $item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
            else if (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        return @rmdir($dir);
    }

    private function isValidId(string $uploadId): bool
    {
        return preg_match(self::ID_PATTERN, $uploadId) === 1;
    }

    private function isValidSession(UploadSession $session): bool
    {
        return $session->id !== ''
            && preg_match(self::PURPOSE_PATTERN, $session->purpose) === 1
            && $session->userId > 0
            && $session->size > 0
            && $session->chunkSize >= self::MIN_CHUNK_SIZE
            && $session->totalChunks > 0
            && (int)ceil($session->size / $session->chunkSize) === $session->totalChunks;
    }

    private function sessionDir(string $uploadId): string
    {
        return $this->baseDir. '/'. $uploadId;
    }

    private function chunkPath(string $uploadId, int $index): string
    {
        return $this->sessionDir($uploadId). '/'. sprintf('chunk-%06d.part', $index);
    }

    private function removeChunks(string $uploadId, int $totalChunks): void
    {
        for ($i = 0; $i < $totalChunks; $i++) {
            @unlink($this->chunkPath($uploadId, $i));
        }
    }

    private function writeSession(UploadSession $session): bool
    {
        $path = $this->sessionDir($session->id). '/'. self::META_FILE;
        $json = json_encode($session->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $this->fail('meta_encode_failed', 'Failed to encode upload metadata');
            return false;
        }

        $tmp = $path. '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            $this->fail('meta_write_failed', 'Failed to write upload metadata');
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $this->fail('meta_write_failed', 'Failed to write upload metadata');
            return false;
        }
        return true;
    }

    private function calculateChunkSize(): int
    {
        $size = self::DEFAULT_CHUNK_SIZE;
        $uploadMax = $this->iniSizeToBytes((string)ini_get('upload_max_filesize'));
        if ($uploadMax > 0) {
            $size = min($size, $uploadMax);
        }
        $postMax = $this->iniSizeToBytes((string)ini_get('post_max_size'));
        if ($postMax > 0) {
            $size = min($size, max(self::MIN_CHUNK_SIZE, $postMax - 65536));
        }
        return max(self::MIN_CHUNK_SIZE, $size);
    }

    private function iniSizeToBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0; // unlimited
        }
        $unit = strtolower(substr($value, -1));
        $bytes = (int)$value;
        if ($unit === 'g') {
            $bytes *= 1024;
            $unit = 'm';
        }
        if ($unit === 'm') {
            $bytes *= 1024;
            $unit = 'k';
        }
        if ($unit === 'k') {
            $bytes *= 1024;
        }
        return $bytes;
    }

    private function fail(string $code, string $message): void
    {
        $this->lastErrorCode = $code;
        $this->lastErrorString = $message;
    }

    private function resetError(): void
    {
        $this->lastErrorCode = null;
        $this->lastErrorString = null;
    }
}
