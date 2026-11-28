<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Config;
use Portal\Database;
use PDO;
use Throwable;

final class MaterialImageSyncService
{
    public const BATCH_LOOKUP_SIZE = 50;
    public const SCAN_CHUNK_SIZE = 15;
    public const RECONCILE_CHUNK_SIZE = 15;

    public static function ensureTable(): void
    {
        Database::pdo()->exec(
            "DO $$
             BEGIN
                 IF NOT EXISTS (SELECT 1 FROM pg_type WHERE typname = 'material_image_sync_status') THEN
                     CREATE TYPE material_image_sync_status AS ENUM ('pending', 'syncing', 'synced', 'failed');
                 END IF;
             END $$"
        );

        Database::pdo()->exec(
            'CREATE TABLE IF NOT EXISTS material_image_sync_queue (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                file_name VARCHAR(255) NOT NULL,
                local_file_path VARCHAR(1000) NOT NULL,
                local_thumb_path VARCHAR(1000),
                local_size_bytes BIGINT,
                local_sha256 VARCHAR(64),
                amine_image_guid UUID,
                sync_status material_image_sync_status NOT NULL DEFAULT \'pending\',
                amine_sync_error_ar VARCHAR(500),
                synced_to_amine_at TIMESTAMPTZ,
                uploaded_by_web_user_id UUID REFERENCES web_users (id),
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
             )'
        );

        Database::pdo()->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_material_image_sync_file ON material_image_sync_queue (file_name)'
        );
        Database::pdo()->exec(
            'CREATE INDEX IF NOT EXISTS ix_material_image_sync_status ON material_image_sync_queue (sync_status, created_at)'
        );
        Database::pdo()->exec(
            'ALTER TABLE material_image_sync_queue
                ADD COLUMN IF NOT EXISTS local_size_bytes BIGINT,
                ADD COLUMN IF NOT EXISTS local_sha256 VARCHAR(64),
                ADD COLUMN IF NOT EXISTS assigned_from_file_name VARCHAR(255)'
        );
    }

    public static function enqueue(
        string $fileName,
        string $localFilePath,
        ?string $localThumbPath,
        ?string $uploadedByUserId
    ): void {
        self::ensureTable();
        $fingerprint = self::fileFingerprint($localFilePath);

        // Same bytes already synced → keep synced. Re-pending caused a second Amine upload
        // (photo_1.jpg) and renamed the only local copy away from older Amine GUIDs.
        $stmt = Database::pdo()->prepare(
            'INSERT INTO material_image_sync_queue (
                file_name, local_file_path, local_thumb_path, local_size_bytes, local_sha256,
                uploaded_by_web_user_id, sync_status
             ) VALUES (
                :file_name, :local_file_path, :local_thumb_path, :local_size_bytes, :local_sha256,
                :uploaded_by_web_user_id, \'pending\'::material_image_sync_status
             )
             ON CONFLICT (file_name) DO UPDATE SET
                local_file_path = EXCLUDED.local_file_path,
                local_thumb_path = EXCLUDED.local_thumb_path,
                local_size_bytes = EXCLUDED.local_size_bytes,
                local_sha256 = EXCLUDED.local_sha256,
                sync_status = CASE
                    WHEN material_image_sync_queue.sync_status = \'synced\'::material_image_sync_status
                         AND material_image_sync_queue.amine_image_guid IS NOT NULL
                         AND material_image_sync_queue.local_sha256 IS NOT NULL
                         AND EXCLUDED.local_sha256 IS NOT NULL
                         AND material_image_sync_queue.local_sha256 = EXCLUDED.local_sha256
                    THEN material_image_sync_queue.sync_status
                    ELSE \'pending\'::material_image_sync_status
                END,
                amine_image_guid = CASE
                    WHEN material_image_sync_queue.local_sha256 IS NOT NULL
                         AND EXCLUDED.local_sha256 IS NOT NULL
                         AND material_image_sync_queue.local_sha256 = EXCLUDED.local_sha256
                         AND material_image_sync_queue.amine_image_guid IS NOT NULL
                    THEN material_image_sync_queue.amine_image_guid
                    ELSE NULL
                END,
                amine_sync_error_ar = CASE
                    WHEN material_image_sync_queue.sync_status = \'synced\'::material_image_sync_status
                         AND material_image_sync_queue.amine_image_guid IS NOT NULL
                         AND material_image_sync_queue.local_sha256 IS NOT NULL
                         AND EXCLUDED.local_sha256 IS NOT NULL
                         AND material_image_sync_queue.local_sha256 = EXCLUDED.local_sha256
                    THEN material_image_sync_queue.amine_sync_error_ar
                    ELSE NULL
                END,
                synced_to_amine_at = CASE
                    WHEN material_image_sync_queue.sync_status = \'synced\'::material_image_sync_status
                         AND material_image_sync_queue.amine_image_guid IS NOT NULL
                         AND material_image_sync_queue.local_sha256 IS NOT NULL
                         AND EXCLUDED.local_sha256 IS NOT NULL
                         AND material_image_sync_queue.local_sha256 = EXCLUDED.local_sha256
                    THEN material_image_sync_queue.synced_to_amine_at
                    ELSE NULL
                END,
                updated_at = NOW()'
        );
        $stmt->execute([
            'file_name' => $fileName,
            'local_file_path' => $localFilePath,
            'local_thumb_path' => $localThumbPath,
            'local_size_bytes' => $fingerprint['size_bytes'] ?? null,
            'local_sha256' => $fingerprint['sha256'] ?? null,
            'uploaded_by_web_user_id' => $uploadedByUserId !== null && $uploadedByUserId !== '' ? $uploadedByUserId : null,
        ]);
    }

    public static function findQueuedFileNameByHash(string $sha256): ?string
    {
        $reusable = self::findReusableStagingByHash($sha256);

        return $reusable['file_name'] ?? null;
    }

    /**
     * Same-bytes upload is reusable only while it is still an available staging image:
     * in-flight (pending/syncing) or synced+unlinked on Amine. After assign/delete the
     * user must be able to upload the same photo again and see it under «غير المرتبطة».
     *
     * @return array{file_name: string, sync_status: string, amine_image_guid: string}|null
     */
    public static function findReusableStagingByHash(string $sha256): ?array
    {
        self::ensureTable();
        $sha256 = strtolower(trim($sha256));
        if ($sha256 === '') {
            return null;
        }

        $stmt = Database::pdo()->prepare(
            "SELECT
                file_name,
                sync_status::text AS sync_status,
                amine_image_guid::text AS amine_image_guid,
                local_file_path
             FROM material_image_sync_queue
             WHERE local_sha256 = :sha256
               AND sync_status IN ('pending', 'syncing', 'synced')
             ORDER BY
                CASE sync_status
                    WHEN 'pending' THEN 0
                    WHEN 'syncing' THEN 1
                    ELSE 2
                END,
                updated_at DESC
             LIMIT 8"
        );
        $stmt->execute(['sha256' => $sha256]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($rows as $row) {
            $fileName = trim((string) ($row['file_name'] ?? ''));
            if ($fileName === '') {
                continue;
            }

            $localPath = trim((string) ($row['local_file_path'] ?? ''));
            if ($localPath === '' || !is_file($localPath)) {
                $resolved = MaterialImageStorageService::resolveLocalPath($fileName, false);
                if ($resolved === null || !is_file($resolved)) {
                    continue;
                }
            }

            $status = (string) ($row['sync_status'] ?? '');
            if (in_array($status, ['pending', 'syncing'], true)) {
                return [
                    'file_name' => $fileName,
                    'sync_status' => $status,
                    'amine_image_guid' => trim((string) ($row['amine_image_guid'] ?? '')),
                ];
            }

            $guid = trim((string) ($row['amine_image_guid'] ?? ''));
            if ($guid === '') {
                continue;
            }

            if (self::amineImageIsUnlinkedStaging($guid)) {
                return [
                    'file_name' => $fileName,
                    'sync_status' => $status,
                    'amine_image_guid' => $guid,
                ];
            }
        }

        return null;
    }

    private static function amineImageIsUnlinkedStaging(string $imageGuid): bool
    {
        $imageGuid = trim($imageGuid);
        if ($imageGuid === '') {
            return false;
        }

        try {
            $response = ApiClient::get('/api/material-images/' . rawurlencode($imageGuid));
        } catch (Throwable) {
            return false;
        }

        if (!($response['ok'] ?? false) || !is_array($response['data'] ?? null)) {
            return false;
        }

        $data = $response['data'];
        $materialGuid = trim((string) (
            $data['materialGuid']
            ?? $data['MaterialGuid']
            ?? ''
        ));

        return $materialGuid === '' || $materialGuid === '00000000-0000-0000-0000-000000000000';
    }

    /** @return array{pending: int, syncing: int, synced: int, failed: int, total: int} */
    public static function stats(): array
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            "SELECT sync_status::text AS status, COUNT(*)::int AS count
             FROM material_image_sync_queue
             GROUP BY sync_status"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $counts = ['pending' => 0, 'syncing' => 0, 'synced' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) ($row['count'] ?? 0);
            }
        }
        $counts['total'] = array_sum($counts);

        return $counts;
    }

    /**
     * @return array{
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   page_size: int,
     *   total_count: int,
     *   has_more: bool
     * }
     */
    public static function listQueuePage(int $page = 1, int $pageSize = 20, ?string $statusFilter = null): array
    {
        self::ensureTable();
        $page = max(1, $page);
        $pageSize = max(5, min(100, $pageSize));
        $offset = ($page - 1) * $pageSize;
        $statusFilter = $statusFilter !== null && in_array($statusFilter, ['pending', 'syncing', 'synced', 'failed'], true)
            ? $statusFilter
            : null;

        $where = $statusFilter !== null ? ' WHERE sync_status = :status::material_image_sync_status' : '';
        $pdo = Database::pdo();

        if ($statusFilter !== null) {
            $totalStmt = $pdo->prepare('SELECT COUNT(*)::int FROM material_image_sync_queue' . $where);
            $totalStmt->execute(['status' => $statusFilter]);
            $totalCount = (int) ($totalStmt->fetchColumn() ?: 0);
        } else {
            $totalCount = (int) ($pdo->query('SELECT COUNT(*)::int FROM material_image_sync_queue')->fetchColumn() ?: 0);
        }

        $stmt = $pdo->prepare(
            'SELECT
                id::text AS id,
                file_name,
                local_file_path,
                local_size_bytes,
                local_sha256,
                amine_image_guid::text AS amine_image_guid,
                sync_status::text AS sync_status,
                amine_sync_error_ar,
                synced_to_amine_at::text AS synced_to_amine_at,
                created_at::text AS created_at,
                updated_at::text AS updated_at
             FROM material_image_sync_queue'
             . $where
             . ' ORDER BY
                CASE sync_status
                    WHEN \'syncing\' THEN 0
                    WHEN \'pending\' THEN 1
                    WHEN \'failed\' THEN 2
                    ELSE 3
                END,
                created_at ASC
             LIMIT :limit OFFSET :offset'
        );
        if ($statusFilter !== null) {
            $stmt->bindValue('status', $statusFilter);
        }
        $stmt->bindValue('limit', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($items as &$item) {
            $fileName = trim((string) ($item['file_name'] ?? ''));
            $item['preview_url'] = $fileName !== '' ? MaterialImageStorageService::publicUrl($fileName, true) : '';
        }
        unset($item);

        return [
            'items' => $items,
            'page' => $page,
            'page_size' => $pageSize,
            'total_count' => $totalCount,
            'has_more' => ($offset + count($items)) < $totalCount,
            'status_filter' => $statusFilter,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function listQueue(int $limit = 80): array
    {
        return self::listQueuePage(1, max(1, min(200, $limit)))['items'];
    }

    /**
     * @return array{
     *   reconciled: int,
     *   content_changed: int,
     *   offline: bool,
     *   message: string
     * }
     */
    public static function reconcileQueueWithAmine(): array
    {
        self::ensureTable();
        if (!(PortalSettingsService::apiHealth()['ok'] ?? false)) {
            return [
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => true,
                'message' => 'الأمين غير متصل.',
            ];
        }

        $stmt = Database::pdo()->query(
            "SELECT
                id::text AS id,
                file_name,
                local_file_path,
                local_thumb_path,
                sync_status::text AS sync_status
             FROM material_image_sync_queue
             WHERE sync_status IN ('pending', 'failed', 'syncing')"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => false,
                'message' => 'لا تغييرات.',
            ];
        }

        return self::reconcileQueueRows($rows);
    }

    public static function countPendingQueue(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            "SELECT COUNT(*)::int
             FROM material_image_sync_queue
             WHERE sync_status IN ('pending', 'failed', 'syncing')"
        );

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /**
     * @return array{
     *   offset: int,
     *   processed: int,
     *   total_pending: int,
     *   done: bool,
     *   reconciled: int,
     *   content_changed: int,
     *   offline?: bool,
     *   message: string
     * }
     */
    public static function reconcileQueueChunk(int $offset, int $chunkSize): array
    {
        self::ensureTable();
        $offset = max(0, $offset);
        $chunkSize = max(5, min(30, $chunkSize > 0 ? $chunkSize : self::RECONCILE_CHUNK_SIZE));
        $totalPending = self::countPendingQueue();

        if (!(PortalSettingsService::apiHealth()['ok'] ?? false)) {
            return [
                'offset' => $offset,
                'processed' => 0,
                'total_pending' => $totalPending,
                'done' => true,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => true,
                'message' => 'الأمين غير متصل.',
            ];
        }

        if ($totalPending === 0 || $offset >= $totalPending) {
            return [
                'offset' => $totalPending,
                'processed' => 0,
                'total_pending' => $totalPending,
                'done' => true,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => false,
                'message' => 'لا عناصر معلّقة في الطابور.',
            ];
        }

        $stmt = Database::pdo()->prepare(
            "SELECT
                id::text AS id,
                file_name,
                local_file_path,
                local_thumb_path,
                sync_status::text AS sync_status
             FROM material_image_sync_queue
             WHERE sync_status IN ('pending', 'failed', 'syncing')
             ORDER BY created_at ASC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue('limit', $chunkSize, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [
                'offset' => $totalPending,
                'processed' => 0,
                'total_pending' => $totalPending,
                'done' => true,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => false,
                'message' => 'لا تغييرات.',
            ];
        }

        $result = self::reconcileQueueRows($rows);
        $processed = count($rows);
        $nextOffset = $offset + $processed;

        return array_merge($result, [
            'offset' => $nextOffset,
            'processed' => $processed,
            'total_pending' => $totalPending,
            'done' => $nextOffset >= $totalPending,
        ]);
    }

    /** @return array{total_files: int, chunk_size: int, pending_queue_count: int, offline?: bool, message: string} */
    public static function scanLocalInit(): array
    {
        self::ensureTable();
        if (!(PortalSettingsService::apiHealth()['ok'] ?? false)) {
            return [
                'total_files' => 0,
                'chunk_size' => self::SCAN_CHUNK_SIZE,
                'pending_queue_count' => self::countPendingQueue(),
                'offline' => true,
                'message' => 'الأمين غير متصل.',
            ];
        }

        $files = MaterialImageStorageService::listLocalFiles();
        self::writeScanCache($files);
        $totalFiles = count($files);
        $pendingQueueCount = self::countPendingQueue();

        return [
            'total_files' => $totalFiles,
            'chunk_size' => self::SCAN_CHUNK_SIZE,
            'pending_queue_count' => $pendingQueueCount,
            'offline' => false,
            'message' => $totalFiles > 0
                ? ('جاهز لفحص ' . $totalFiles . ' ملف على دفعات.')
                : 'لا توجد ملفات محلية للفحص.',
        ];
    }

    public static function clearScanCache(): void
    {
        $path = self::scanCachePath();
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * @return array{
     *   offset: int,
     *   processed: int,
     *   total_files: int,
     *   done: bool,
     *   added: int,
     *   skipped: int,
     *   reconciled: int,
     *   content_changed: int,
     *   offline?: bool,
     *   message: string
     * }
     */
    public static function scanLocalChunk(int $offset, int $chunkSize, ?string $uploadedByUserId = null): array
    {
        self::ensureTable();
        $offset = max(0, $offset);
        $chunkSize = max(5, min(30, $chunkSize > 0 ? $chunkSize : self::SCAN_CHUNK_SIZE));

        if (!(PortalSettingsService::apiHealth()['ok'] ?? false)) {
            return [
                'offset' => $offset,
                'processed' => 0,
                'total_files' => 0,
                'done' => true,
                'added' => 0,
                'skipped' => 0,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => true,
                'message' => 'الأمين غير متصل.',
            ];
        }

        $allFiles = self::readScanCache();
        if ($allFiles === null) {
            return [
                'offset' => $offset,
                'processed' => 0,
                'total_files' => 0,
                'done' => true,
                'added' => 0,
                'skipped' => 0,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => false,
                'message' => 'انتهت جلسة الفحص — أعد الضغط على «فحص الملفات المحلية».',
            ];
        }

        $totalFiles = count($allFiles);
        $slice = array_slice($allFiles, $offset, $chunkSize);
        if ($slice === []) {
            return [
                'offset' => $offset,
                'processed' => 0,
                'total_files' => $totalFiles,
                'done' => true,
                'added' => 0,
                'skipped' => 0,
                'reconciled' => 0,
                'content_changed' => 0,
                'message' => self::reconcileMessage(0, 0, 0, 0),
            ];
        }

        $fileNames = array_values(array_filter(array_map(
            static fn (array $file): string => (string) ($file['file_name'] ?? ''),
            $slice
        )));
        $queueMap = self::getQueueRowsByFileNames($fileNames);

        $lookupCandidates = [];
        $prepared = [];
        foreach ($slice as $file) {
            $fileName = (string) ($file['file_name'] ?? '');
            $localPath = (string) ($file['local_path'] ?? '');
            if ($fileName === '' || $localPath === '') {
                continue;
            }

            $existing = $queueMap[$fileName] ?? null;

            $fingerprint = self::fileFingerprint($localPath);
            if ($fingerprint === null) {
                continue;
            }

            $prepared[] = [
                'file_name' => $fileName,
                'local_path' => $localPath,
                'existing' => $existing,
                'fingerprint' => $fingerprint,
                'skip' => false,
            ];
            $lookupCandidates[] = [
                'file_name' => $fileName,
                'fingerprint' => $fingerprint,
            ];
        }

        $amineMap = self::lookupOnAmineBatch($lookupCandidates);
        $added = 0;
        $skipped = 0;
        $reconciled = 0;
        $contentChanged = 0;

        foreach ($prepared as $item) {
            $fileName = (string) $item['file_name'];
            $localPath = (string) $item['local_path'];
            /** @var array{size_bytes: int, sha256: string} $fingerprint */
            $fingerprint = $item['fingerprint'];
            $existing = $item['existing'];
            $amine = $amineMap[self::lookupKey($fileName)] ?? null;

            if ($existing !== null) {
                $outcome = self::applyAmineLookupToRow($existing, $fingerprint, $amine);
                if ($outcome === 'reconciled') {
                    $reconciled++;
                    $skipped++;
                    continue;
                }
                if ($outcome === 'content_changed' || $outcome === 'missing_on_amine') {
                    $contentChanged++;
                    continue;
                }
                $skipped++;
                continue;
            }

            if ($amine !== null && self::amineHasDbRecord($amine)) {
                $thumbPath = self::localThumbPathFor($fileName);
                if (self::fingerprintsMatch($fingerprint, $amine)) {
                    self::upsertSyncedMatch($fileName, $localPath, $thumbPath, $amine, $fingerprint, $uploadedByUserId);
                    $reconciled++;
                } else {
                    self::upsertLinkedByName($fileName, $localPath, $thumbPath, $amine, $fingerprint, $uploadedByUserId);
                    $contentChanged++;
                    $reconciled++;
                }
                continue;
            }

            if ($amine !== null) {
                $thumbPath = self::localThumbPathFor($fileName);
                self::enqueue($fileName, $localPath, $thumbPath, $uploadedByUserId);
                $contentChanged++;
                $added++;
                continue;
            }

            $thumbPath = self::localThumbPathFor($fileName);
            self::enqueue($fileName, $localPath, $thumbPath, $uploadedByUserId);
            $added++;
        }

        $processed = count($slice);
        $nextOffset = $offset + $processed;

        return [
            'offset' => $nextOffset,
            'processed' => $processed,
            'total_files' => $totalFiles,
            'done' => $nextOffset >= $totalFiles,
            'added' => $added,
            'skipped' => $skipped,
            'reconciled' => $reconciled,
            'content_changed' => $contentChanged,
            'message' => self::reconcileMessage($reconciled, $contentChanged, $added, $skipped),
        ];
    }

    /** @return array{added: int, skipped: int, reconciled: int, content_changed: int, offline?: bool, message: string} */
    public static function scanLocalFiles(?string $uploadedByUserId = null): array
    {
        $init = self::scanLocalInit();
        if ($init['offline'] ?? false) {
            return [
                'added' => 0,
                'skipped' => 0,
                'reconciled' => 0,
                'content_changed' => 0,
                'offline' => true,
                'message' => (string) ($init['message'] ?? 'الأمين غير متصل.'),
            ];
        }

        $totals = [
            'added' => 0,
            'skipped' => 0,
            'reconciled' => 0,
            'content_changed' => 0,
        ];
        $pendingTotal = (int) ($init['pending_queue_count'] ?? 0);
        $reconcileOffset = 0;
        while ($reconcileOffset < $pendingTotal) {
            $reconcile = self::reconcileQueueChunk($reconcileOffset, self::RECONCILE_CHUNK_SIZE);
            if ($reconcile['offline'] ?? false) {
                self::clearScanCache();

                return array_merge($totals, [
                    'offline' => true,
                    'message' => (string) ($reconcile['message'] ?? 'الأمين غير متصل.'),
                ]);
            }
            $totals['reconciled'] += (int) ($reconcile['reconciled'] ?? 0);
            $totals['content_changed'] += (int) ($reconcile['content_changed'] ?? 0);
            $reconcileOffset = (int) ($reconcile['offset'] ?? ($reconcileOffset + self::RECONCILE_CHUNK_SIZE));
            if ($reconcile['done'] ?? false) {
                break;
            }
        }

        $offset = 0;
        $chunkSize = self::SCAN_CHUNK_SIZE;
        $totalFiles = (int) ($init['total_files'] ?? 0);

        while ($offset < $totalFiles) {
            $chunk = self::scanLocalChunk($offset, $chunkSize, $uploadedByUserId);
            if ($chunk['offline'] ?? false) {
                self::clearScanCache();

                return array_merge($totals, [
                    'offline' => true,
                    'message' => (string) ($chunk['message'] ?? 'الأمين غير متصل.'),
                ]);
            }

            $totals['added'] += (int) ($chunk['added'] ?? 0);
            $totals['skipped'] += (int) ($chunk['skipped'] ?? 0);
            $totals['reconciled'] += (int) ($chunk['reconciled'] ?? 0);
            $totals['content_changed'] += (int) ($chunk['content_changed'] ?? 0);
            $offset = (int) ($chunk['offset'] ?? ($offset + $chunkSize));
            if ($chunk['done'] ?? false) {
                break;
            }
        }

        self::clearScanCache();

        return array_merge($totals, [
            'message' => self::reconcileMessage(
                $totals['reconciled'],
                $totals['content_changed'],
                $totals['added'],
                $totals['skipped']
            ),
        ]);
    }

    /**
     * @return array{
     *   reconciled: int,
     *   content_changed: int,
     *   offline: bool,
     *   message: string
     * }
     */
    private static function reconcileQueueRows(array $rows): array
    {
        $lookupCandidates = [];
        $prepared = [];
        foreach ($rows as $row) {
            $fileName = (string) ($row['file_name'] ?? '');
            $localPath = (string) ($row['local_file_path'] ?? '');
            if ($fileName === '' || $localPath === '' || !is_file($localPath)) {
                continue;
            }

            $fingerprint = self::fileFingerprint($localPath);
            if ($fingerprint === null) {
                continue;
            }

            $prepared[] = [
                'row' => $row,
                'fingerprint' => $fingerprint,
            ];
            $lookupCandidates[] = [
                'file_name' => $fileName,
                'fingerprint' => $fingerprint,
            ];
        }

        $amineMap = self::lookupOnAmineBatch($lookupCandidates);
        $reconciled = 0;
        $contentChanged = 0;

        foreach ($prepared as $item) {
            $row = $item['row'];
            $fileName = (string) ($row['file_name'] ?? '');
            /** @var array{size_bytes: int, sha256: string} $fingerprint */
            $fingerprint = $item['fingerprint'];
            $amine = $amineMap[self::lookupKey($fileName)] ?? null;
            $outcome = self::applyAmineLookupToRow($row, $fingerprint, $amine);
            if ($outcome === 'reconciled') {
                $reconciled++;
            } elseif ($outcome === 'content_changed' || $outcome === 'missing_on_amine') {
                $contentChanged++;
            }
        }

        return [
            'reconciled' => $reconciled,
            'content_changed' => $contentChanged,
            'offline' => false,
            'message' => self::reconcileMessage($reconciled, $contentChanged, 0, 0),
        ];
    }

    /** @return array{ok: bool, offline?: bool, done?: bool, skipped?: bool, message: string, item?: array<string, mixed>} */
    public static function syncNext(): array
    {
        self::ensureTable();
        self::recoverSyncedWithoutGuid();

        $health = PortalSettingsService::apiHealth();
        if (!$health['ok']) {
            return [
                'ok' => false,
                'offline' => true,
                'message' => 'الأمين غير متصل: ' . (string) ($health['message'] ?? ''),
            ];
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->query(
                "SELECT
                    id::text AS id,
                    file_name,
                    local_file_path,
                    local_thumb_path,
                    sync_status::text AS sync_status,
                    amine_image_guid::text AS amine_image_guid,
                    local_sha256
                 FROM material_image_sync_queue
                 WHERE sync_status IN ('pending', 'failed')
                 ORDER BY created_at ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED"
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $pdo->commit();

                return [
                    'ok' => true,
                    'done' => true,
                    'message' => 'لا توجد صور بانتظار المزامنة مع الأمين.',
                ];
            }

            $id = (string) ($row['id'] ?? '');
            $fileName = (string) ($row['file_name'] ?? '');
            $localPath = (string) ($row['local_file_path'] ?? '');
            $existingGuid = trim((string) ($row['amine_image_guid'] ?? ''));

            $update = $pdo->prepare(
                "UPDATE material_image_sync_queue
                 SET sync_status = 'syncing', amine_sync_error_ar = NULL, updated_at = NOW()
                 WHERE id = :id"
            );
            $update->execute(['id' => $id]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        if (!is_file($localPath)) {
            self::markFailed($id, 'الملف غير موجود على سيرفر الموقع.');

            return [
                'ok' => false,
                'message' => 'الملف غير موجود: ' . $fileName,
                'item' => self::getById($id),
            ];
        }

        $fingerprint = self::fileFingerprint($localPath);
        if ($fingerprint === null) {
            self::markFailed($id, 'تعذر قراءة بصمة الملف المحلي.');

            return [
                'ok' => false,
                'message' => 'تعذر قراءة بصمة الملف: ' . $fileName,
                'item' => self::getById($id),
            ];
        }

        // Reuse an existing Amine image with the same bytes instead of creating photo_N.jpg ghosts.
        $reused = self::tryReuseExistingAmineImage($id, $fileName, $fingerprint, $existingGuid);
        if ($reused !== null) {
            return $reused;
        }

        try {
            $response = ApiClient::postMultipart('/api/material-images', [], [[
                'name' => 'Files',
                'path' => $localPath,
                'mime' => MaterialImageStorageService::mimeForPath($localPath),
                'filename' => $fileName,
            ]]);
        } catch (Throwable $exception) {
            self::markFailed($id, $exception->getMessage());

            return [
                'ok' => false,
                'offline' => str_contains($exception->getMessage(), 'API'),
                'message' => $exception->getMessage(),
                'item' => self::getById($id),
            ];
        }

        if (!($response['ok'] ?? false)) {
            $message = (string) ($response['error'] ?? ($response['data']['message'] ?? 'فشل رفع الصورة للأمين.'));
            self::markFailed($id, $message);

            return [
                'ok' => false,
                'message' => $message,
                'item' => self::getById($id),
            ];
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $amineGuid = trim((string) ($data['id'] ?? $data['Id'] ?? ''));
        if ($amineGuid === '') {
            self::markFailed($id, 'لم يُرجع API معرف الصورة.');

            return [
                'ok' => false,
                'message' => 'لم يُرجع API معرف الصورة.',
                'item' => self::getById($id),
            ];
        }

        $storedFileName = trim((string) (
            $data['storedFileName']
            ?? $data['StoredFileName']
            ?? $data['fileName']
            ?? $data['FileName']
            ?? ''
        ));
        if ($storedFileName === '') {
            $storedFileName = $fileName;
        }

        if (strcasecmp($storedFileName, $fileName) !== 0) {
            MaterialImageStorageService::renameLocalCopy($fileName, $storedFileName);
        }

        self::markSyncedWithStoredName($id, $amineGuid, $fingerprint, $storedFileName, $localPath);

        $message = strcasecmp($storedFileName, $fileName) === 0
            ? 'تمت مزامنة ' . $fileName . ' مع الأمين.'
            : 'تمت مزامنة ' . $fileName . ' مع الأمين باسم «' . $storedFileName . '».';

        return [
            'ok' => true,
            'message' => $message,
            'item' => self::getById($id),
        ];
    }

    public static function resolveLocalPathByAmineGuid(string $amineImageGuid, bool $thumb = false, bool $requireSynced = true): ?string
    {
        $amineImageGuid = trim($amineImageGuid);
        if ($amineImageGuid === '') {
            return null;
        }

        self::ensureTable();
        $statusFilter = $requireSynced ? "AND sync_status = 'synced'::material_image_sync_status" : '';
        $stmt = Database::pdo()->prepare(
            "SELECT file_name, local_file_path, local_thumb_path
             FROM material_image_sync_queue
             WHERE amine_image_guid::text = :amine_image_guid
               {$statusFilter}
             ORDER BY
                CASE sync_status
                    WHEN 'synced' THEN 0
                    WHEN 'pending' THEN 1
                    WHEN 'syncing' THEN 2
                    ELSE 3
                END,
                synced_to_amine_at DESC NULLS LAST,
                updated_at DESC
             LIMIT 1"
        );
        $stmt->execute(['amine_image_guid' => $amineImageGuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $path = $thumb
            ? (string) ($row['local_thumb_path'] ?? '')
            : (string) ($row['local_file_path'] ?? '');
        if ($path !== '' && is_file($path)) {
            return $path;
        }

        $fileName = (string) ($row['file_name'] ?? '');
        if ($fileName === '') {
            return null;
        }

        // Thumbnail requests must not substitute the full original.
        return MaterialImageStorageService::resolveLocalPath($fileName, $thumb);
    }

    /** @return array{updated: int, missing: int, message: string} */
    public static function reindexLocalPaths(): array
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            'SELECT id::text AS id, file_name, local_file_path, local_thumb_path
             FROM material_image_sync_queue'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $updated = 0;
        $missing = 0;

        $update = Database::pdo()->prepare(
            'UPDATE material_image_sync_queue
             SET local_file_path = :local_file_path,
                 local_thumb_path = :local_thumb_path,
                 updated_at = NOW()
             WHERE id = :id'
        );

        foreach ($rows as $row) {
            $fileName = (string) ($row['file_name'] ?? '');
            if ($fileName === '') {
                continue;
            }

            $localPath = MaterialImageStorageService::resolveLocalPath($fileName, false);
            if ($localPath === null) {
                $missing++;
                continue;
            }

            $thumbPath = MaterialImageStorageService::resolveLocalPath($fileName, true);
            $currentPath = (string) ($row['local_file_path'] ?? '');
            $currentThumb = (string) ($row['local_thumb_path'] ?? '');
            if ($currentPath === $localPath && $currentThumb === (string) ($thumbPath ?? '')) {
                continue;
            }

            $update->execute([
                'id' => (string) ($row['id'] ?? ''),
                'local_file_path' => $localPath,
                'local_thumb_path' => $thumbPath,
            ]);
            $updated++;
        }

        return [
            'updated' => $updated,
            'missing' => $missing,
            'message' => 'تم تحديث ' . $updated . ' مساراً محلياً.' . ($missing > 0 ? (' (' . $missing . ' بدون ملف على الموقع)') : ''),
        ];
    }

    /**
     * Remove a pending/failed queue item and its local site copy only (does not touch bm000).
     *
     * @return array{ok: bool, message: string, file_name?: string}
     */
    public static function deletePendingQueueItem(string $id): array
    {
        self::ensureTable();
        $id = trim($id);
        if ($id === '') {
            return ['ok' => false, 'message' => 'معرف عنصر الطابور مطلوب.'];
        }

        $stmt = Database::pdo()->prepare(
            'SELECT
                id::text AS id,
                file_name,
                sync_status::text AS sync_status
             FROM material_image_sync_queue
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['ok' => false, 'message' => 'عنصر الطابور غير موجود.'];
        }

        $status = (string) ($row['sync_status'] ?? '');
        if (in_array($status, ['synced', 'syncing'], true)) {
            return [
                'ok' => false,
                'message' => 'الصورة متزامنة أو قيد المزامنة — استخدم «حذف الصورة» من تبويب الربط لحذفها من الموقع والأمين معاً.',
            ];
        }

        $fileName = (string) ($row['file_name'] ?? '');
        if ($fileName !== '') {
            MaterialImageStorageService::deleteLocalFile($fileName);
        }

        $delete = Database::pdo()->prepare('DELETE FROM material_image_sync_queue WHERE id = :id');
        $delete->execute(['id' => $id]);

        return [
            'ok' => true,
            'message' => $fileName !== ''
                ? ('تم حذف «' . $fileName . '» من مجلد الموقع وطابور المزامنة (لم يُمس سجل الأمين).')
                : 'تم حذف عنصر الطابور.',
            'file_name' => $fileName,
        ];
    }

    public static function countDeletablePending(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            "SELECT COUNT(*)::int
             FROM material_image_sync_queue
             WHERE sync_status IN ('pending', 'failed')"
        );

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /**
     * @param list<string> $ids
     * @return array{ok: bool, message: string, deleted: int, failed: int, items: list<array<string, mixed>>}
     */
    public static function deletePendingQueueItems(array $ids): array
    {
        $deleted = 0;
        $failed = 0;
        $items = [];

        foreach ($ids as $rawId) {
            $id = trim((string) $rawId);
            if ($id === '') {
                continue;
            }

            $result = self::deletePendingQueueItem($id);
            $items[] = array_merge($result, ['id' => $id]);
            if ($result['ok'] ?? false) {
                $deleted++;
            } else {
                $failed++;
            }
        }

        if ($deleted === 0 && $failed === 0) {
            return [
                'ok' => false,
                'message' => 'لم يُحدَّد أي عنصر للحذف.',
                'deleted' => 0,
                'failed' => 0,
                'items' => [],
            ];
        }

        return [
            'ok' => $deleted > 0,
            'message' => $deleted > 0
                ? ('تم حذف ' . $deleted . ' صورة من الموقع والطابور.' . ($failed > 0 ? (' فشل ' . $failed . '.') : ''))
                : 'لم يُحذف أي عنصر.',
            'deleted' => $deleted,
            'failed' => $failed,
            'items' => $items,
        ];
    }

    /**
     * @return array{
     *   ok: bool,
     *   done: bool,
     *   deleted: int,
     *   remaining: int,
     *   message: string,
     *   file_name?: string
     * }
     */
    public static function deleteNextPending(): array
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            "SELECT id::text AS id
             FROM material_image_sync_queue
             WHERE sync_status IN ('pending', 'failed')
             ORDER BY created_at ASC
             LIMIT 1"
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [
                'ok' => true,
                'done' => true,
                'deleted' => 0,
                'remaining' => 0,
                'message' => 'لا توجد صور غير مزامنة للحذف.',
            ];
        }

        $result = self::deletePendingQueueItem((string) ($row['id'] ?? ''));
        $remaining = self::countDeletablePending();

        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'done' => $remaining === 0,
            'deleted' => ($result['ok'] ?? false) ? 1 : 0,
            'remaining' => $remaining,
            'message' => (string) ($result['message'] ?? ''),
            'file_name' => (string) ($result['file_name'] ?? ''),
        ];
    }

    /**
     * Remove queue rows whose local site file is missing (pending/failed only).
     *
     * @return array{ok: bool, message: string, purged: int, skipped_synced: int}
     */
    public static function purgeOrphanQueueRows(): array
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            'SELECT
                id::text AS id,
                file_name,
                local_file_path,
                sync_status::text AS sync_status
             FROM material_image_sync_queue'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $purged = 0;
        $skippedSynced = 0;

        $delete = Database::pdo()->prepare('DELETE FROM material_image_sync_queue WHERE id = :id');

        foreach ($rows as $row) {
            $fileName = (string) ($row['file_name'] ?? '');
            $localPath = (string) ($row['local_file_path'] ?? '');
            $status = (string) ($row['sync_status'] ?? '');

            $exists = ($localPath !== '' && is_file($localPath))
                || ($fileName !== '' && MaterialImageStorageService::resolveLocalPath($fileName, false) !== null);
            if ($exists) {
                continue;
            }

            if ($status === 'synced') {
                $skippedSynced++;
                continue;
            }

            $delete->execute(['id' => (string) ($row['id'] ?? '')]);
            $purged++;
        }

        $message = $purged > 0
            ? ('تمت إزالة ' . $purged . ' سجلاً يتيمياً من الطابور (ملف الموقع مفقود).')
            : 'لا توجد سجلات يتيمة قابلة للتنظيف.';
        if ($skippedSynced > 0) {
            $message .= ' (' . $skippedSynced . ' متزامنة بلا ملف محلي — استخدم تبويب الربط.)';
        }

        return [
            'ok' => true,
            'message' => $message,
            'purged' => $purged,
            'skipped_synced' => $skippedSynced,
        ];
    }

    private static function localThumbPathFor(string $fileName): ?string
    {
        return MaterialImageStorageService::resolveLocalPath($fileName, true);
    }

    public static function resetFailedToPending(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'pending', amine_sync_error_ar = NULL, updated_at = NOW()
             WHERE sync_status = 'failed'"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    public static function recoverStaleSyncing(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'pending', updated_at = NOW()
             WHERE sync_status = 'syncing'
               AND updated_at < NOW() - INTERVAL '10 minutes'"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    public static function recoverSyncedWithoutGuid(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'pending',
                 amine_sync_error_ar = 'لا يوجد سجل bm000 — ستُعاد المزامنة.',
                 synced_to_amine_at = NULL,
                 updated_at = NOW()
             WHERE sync_status = 'synced'
               AND amine_image_guid IS NULL"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    public static function removeByFileNameOrGuid(string $fileName, string $amineImageGuid): void
    {
        self::purgeImageRecords($amineImageGuid, $fileName);
    }

    /**
     * Delete local files and all matching sync-queue rows for an Amine image.
     *
     * @return list<string> file names removed from disk
     */
    public static function purgeImageRecords(string $amineImageGuid, string $fileName = ''): array
    {
        self::ensureTable();
        $amineImageGuid = trim($amineImageGuid);
        $fileName = basename(str_replace('\\', '/', trim($fileName)));

        $conditions = [];
        $params = [];
        if ($amineImageGuid !== '') {
            $conditions[] = 'amine_image_guid::text = :amine_image_guid';
            $params['amine_image_guid'] = $amineImageGuid;
        }
        if ($fileName !== '' && !str_contains($fileName, '..')) {
            $conditions[] = 'file_name = :file_name';
            $params['file_name'] = $fileName;
        }
        if ($conditions === []) {
            return [];
        }

        $where = implode(' OR ', $conditions);
        $select = Database::pdo()->prepare(
            "SELECT file_name FROM material_image_sync_queue WHERE {$where}"
        );
        $select->execute($params);
        $fileNames = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $name = trim((string) ($row['file_name'] ?? ''));
            if ($name !== '') {
                $fileNames[] = $name;
            }
        }
        if ($fileName !== '' && !in_array($fileName, $fileNames, true)) {
            $fileNames[] = $fileName;
        }

        foreach ($fileNames as $name) {
            MaterialImageStorageService::deleteLocalFile($name);
        }

        $delete = Database::pdo()->prepare("DELETE FROM material_image_sync_queue WHERE {$where}");
        $delete->execute($params);

        return $fileNames;
    }

    /** Drop one queue row and its site file without touching other copies of the same image. */
    public static function forgetFileName(string $fileName): void
    {
        self::ensureTable();
        $fileName = basename(str_replace('\\', '/', trim($fileName)));
        if ($fileName === '' || str_contains($fileName, '..')) {
            return;
        }

        MaterialImageStorageService::deleteLocalFile($fileName);
        $delete = Database::pdo()->prepare(
            'DELETE FROM material_image_sync_queue WHERE file_name = :file_name'
        );
        $delete->execute(['file_name' => $fileName]);
    }

    public static function recordAssignedCopy(
        string $fileName,
        string $localPath,
        string $amineImageGuid,
        ?string $uploadedByUserId = null,
        ?string $assignedFromFileName = null
    ): void {
        self::ensureTable();
        $fingerprint = self::fileFingerprint($localPath);
        if ($fingerprint === null) {
            return;
        }

        $assignedFromFileName = basename(str_replace('\\', '/', trim((string) $assignedFromFileName)));
        if ($assignedFromFileName === '' || str_contains($assignedFromFileName, '..')) {
            $assignedFromFileName = null;
        }

        $thumbPath = MaterialImageStorageService::resolveLocalPath($fileName, true);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO material_image_sync_queue (
                file_name, local_file_path, local_thumb_path, local_size_bytes, local_sha256,
                amine_image_guid, uploaded_by_web_user_id, sync_status, synced_to_amine_at,
                assigned_from_file_name
             ) VALUES (
                :file_name, :local_file_path, :local_thumb_path, :local_size_bytes, :local_sha256,
                :amine_image_guid, :uploaded_by_web_user_id, \'synced\', NOW(),
                :assigned_from_file_name
             )
             ON CONFLICT (file_name) DO UPDATE SET
                local_file_path = EXCLUDED.local_file_path,
                local_thumb_path = COALESCE(EXCLUDED.local_thumb_path, material_image_sync_queue.local_thumb_path),
                local_size_bytes = EXCLUDED.local_size_bytes,
                local_sha256 = EXCLUDED.local_sha256,
                amine_image_guid = EXCLUDED.amine_image_guid,
                sync_status = \'synced\',
                amine_sync_error_ar = NULL,
                synced_to_amine_at = NOW(),
                assigned_from_file_name = COALESCE(EXCLUDED.assigned_from_file_name, material_image_sync_queue.assigned_from_file_name),
                updated_at = NOW()'
        );
        $stmt->execute([
            'file_name' => $fileName,
            'local_file_path' => $localPath,
            'local_thumb_path' => $thumbPath,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
            'amine_image_guid' => $amineImageGuid,
            'uploaded_by_web_user_id' => $uploadedByUserId !== null && $uploadedByUserId !== '' ? $uploadedByUserId : null,
            'assigned_from_file_name' => $assignedFromFileName,
        ]);
    }

    /** @return array{size_bytes: int, sha256: string}|null */
    public static function fileFingerprint(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || $hash === '') {
            return null;
        }

        return [
            'size_bytes' => (int) (filesize($path) ?: 0),
            'sha256' => strtolower($hash),
        ];
    }

    /**
     * @param list<array{file_name: string, fingerprint: ?array{size_bytes: int, sha256: string}}> $candidates
     * @return array<string, array<string, mixed>>
     */
    public static function lookupFilesOnAmine(array $candidates): array
    {
        return self::lookupOnAmineBatch($candidates);
    }

    /** @return array<string, mixed>|null */
    private static function lookupOnAmine(string $fileName): ?array
    {
        $map = self::lookupOnAmineBatch([
            ['file_name' => $fileName, 'fingerprint' => null],
        ]);

        return $map[self::lookupKey($fileName)] ?? null;
    }

    /**
     * @param list<array{file_name: string, fingerprint: ?array{size_bytes: int, sha256: string}}> $candidates
     * @return array<string, array<string, mixed>>
     */
    private static function lookupOnAmineBatch(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $results = [];
        foreach (array_chunk($candidates, self::BATCH_LOOKUP_SIZE) as $chunk) {
            $items = [];
            foreach ($chunk as $candidate) {
                $fileName = (string) ($candidate['file_name'] ?? '');
                if ($fileName === '') {
                    continue;
                }

                $fingerprint = $candidate['fingerprint'] ?? null;
                $items[] = [
                    'fileName' => $fileName,
                    'sha256' => is_array($fingerprint) ? ($fingerprint['sha256'] ?? null) : null,
                    'sizeBytes' => is_array($fingerprint) ? ($fingerprint['size_bytes'] ?? null) : null,
                ];
            }
            if ($items === []) {
                continue;
            }

            try {
                $response = ApiClient::postJson('/api/material-images/lookup-batch', ['items' => $items], 45);
                if (!($response['ok'] ?? false)) {
                    continue;
                }

                $data = is_array($response['data'] ?? null) ? $response['data'] : [];
                $batchItems = is_array($data['items'] ?? null)
                    ? $data['items']
                    : (is_array($data['Items'] ?? null) ? $data['Items'] : []);
                foreach ($batchItems as $item) {
                    if (!is_array($item)) {
                        continue;
                    }

                    $fileName = (string) ($item['fileName'] ?? $item['storedFileName'] ?? $item['StoredFileName'] ?? '');
                    if ($fileName === '') {
                        continue;
                    }

                    $normalized = self::normalizeAmineLookupItem($item);
                    if ($normalized !== null) {
                        $results[self::lookupKey($fileName)] = $normalized;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $results;
    }

    /** @return array<string, mixed>|null */
    private static function normalizeAmineLookupItem(array $item): ?array
    {
        $found = (bool) ($item['found'] ?? $item['Found'] ?? false);
        if (!$found) {
            return null;
        }

        return [
            'id' => $item['id'] ?? $item['Id'] ?? null,
            'fileExistsOnDisk' => (bool) ($item['fileExistsOnDisk'] ?? $item['FileExistsOnDisk'] ?? false),
            'sha256' => (string) ($item['sha256'] ?? $item['Sha256'] ?? ''),
            'sizeBytes' => (int) ($item['sizeBytes'] ?? $item['SizeBytes'] ?? 0),
            'materialGuid' => $item['materialGuid'] ?? $item['MaterialGuid'] ?? null,
            'materialName' => (string) ($item['materialName'] ?? $item['MaterialName'] ?? ''),
            'materialCode' => (string) ($item['materialCode'] ?? $item['MaterialCode'] ?? ''),
        ];
    }

    private static function lookupKey(string $fileName): string
    {
        return strtolower($fileName);
    }

    /** @param array<string, mixed> $row */
    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    /** @param array<string, mixed>|null $amine */
    private static function applyAmineLookupToRow(array $row, array $fingerprint, ?array $amine): ?string
    {
        $fileName = (string) ($row['file_name'] ?? '');
        $localPath = (string) ($row['local_file_path'] ?? '');
        $id = (string) ($row['id'] ?? '');
        if ($fileName === '' || $localPath === '') {
            return null;
        }

        if ($amine === null) {
            if ($id !== '') {
                self::markPendingWithFingerprint(
                    $id,
                    $fingerprint,
                    'الملف غير موجود في سجل الأمين — ستُعاد المزامنة.'
                );

                return 'missing_on_amine';
            }

            return null;
        }

        if (!self::amineHasDbRecord($amine)) {
            if ($id !== '') {
                self::markPendingWithFingerprint(
                    $id,
                    $fingerprint,
                    'الملف على الأمين بدون سجل bm000 — ستُعاد المزامنة.'
                );

                return 'missing_on_amine';
            }

            return null;
        }

        if (self::fingerprintsMatch($fingerprint, $amine) && self::amineFileExistsOnDisk($amine)) {
            if ($id !== '') {
                self::markSyncedFromMatch($id, $amine, $fingerprint);
            } else {
                self::upsertSyncedMatch(
                    $fileName,
                    $localPath,
                    isset($row['local_thumb_path']) ? (string) $row['local_thumb_path'] : null,
                    $amine,
                    $fingerprint,
                    null
                );
            }

            return 'reconciled';
        }

        if ($id !== '') {
            self::markLinkedByName($id, $amine, $fingerprint);
        } else {
            self::upsertLinkedByName(
                $fileName,
                $localPath,
                isset($row['local_thumb_path']) ? (string) $row['local_thumb_path'] : null,
                $amine,
                $fingerprint,
                null
            );
        }

        return 'content_changed';
    }

    /** @param array<string, mixed> $amine */
    private static function amineFileExistsOnDisk(array $amine): bool
    {
        return (bool) ($amine['fileExistsOnDisk'] ?? $amine['FileExistsOnDisk'] ?? false);
    }

    /** @param list<string> $fileNames */
    /** @return array<string, array<string, mixed>> */
    private static function getQueueRowsByFileNames(array $fileNames): array
    {
        $fileNames = array_values(array_filter(array_unique($fileNames)));
        if ($fileNames === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($fileNames as $index => $fileName) {
            $key = 'f' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $fileName;
        }

        $stmt = Database::pdo()->prepare(
            'SELECT
                id::text AS id,
                file_name,
                local_file_path,
                local_thumb_path,
                sync_status::text AS sync_status
             FROM material_image_sync_queue
             WHERE file_name IN (' . implode(', ', $placeholders) . ')'
        );
        $stmt->execute($params);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $map[(string) ($row['file_name'] ?? '')] = $row;
        }

        return $map;
    }

    /** @param array<string, mixed> $amine */
    private static function amineHasDbRecord(array $amine): bool
    {
        return self::normalizeAmineGuid($amine['id'] ?? $amine['Id'] ?? null) !== null;
    }

    /** @param array{size_bytes: int, sha256: string} $local */
    /** @param array<string, mixed> $amine */
    private static function fingerprintsMatch(array $local, array $amine): bool
    {
        $existsOnDisk = (bool) ($amine['fileExistsOnDisk'] ?? $amine['FileExistsOnDisk'] ?? false);
        if (!$existsOnDisk) {
            return false;
        }

        $localSha = strtolower(trim((string) ($local['sha256'] ?? '')));
        $amineSha = strtolower(trim((string) ($amine['sha256'] ?? $amine['Sha256'] ?? '')));
        if ($localSha !== '' && $amineSha !== '') {
            return hash_equals($amineSha, $localSha);
        }

        $localSize = (int) ($local['size_bytes'] ?? 0);
        $amineSize = (int) ($amine['sizeBytes'] ?? $amine['SizeBytes'] ?? 0);

        return $localSize > 0 && $localSize === $amineSize;
    }

    /** @param array<string, mixed> $amine */
    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    private static function upsertLinkedByName(
        string $fileName,
        string $localPath,
        ?string $localThumbPath,
        array $amine,
        array $fingerprint,
        ?string $uploadedByUserId
    ): void {
        $amineGuid = self::normalizeAmineGuid($amine['id'] ?? $amine['Id'] ?? null);

        $stmt = Database::pdo()->prepare(
            'INSERT INTO material_image_sync_queue (
                file_name, local_file_path, local_thumb_path, local_size_bytes, local_sha256,
                amine_image_guid, uploaded_by_web_user_id, sync_status
             ) VALUES (
                :file_name, :local_file_path, :local_thumb_path, :local_size_bytes, :local_sha256,
                :amine_image_guid, :uploaded_by_web_user_id, \'pending\'::material_image_sync_status
             )
             ON CONFLICT (file_name) DO UPDATE SET
                local_file_path = EXCLUDED.local_file_path,
                local_thumb_path = EXCLUDED.local_thumb_path,
                local_size_bytes = EXCLUDED.local_size_bytes,
                local_sha256 = EXCLUDED.local_sha256,
                amine_image_guid = EXCLUDED.amine_image_guid,
                sync_status = \'pending\'::material_image_sync_status,
                amine_sync_error_ar = \'نسخة الموقع أحدث — بانتظار رفعها للأمين.\',
                synced_to_amine_at = NULL,
                updated_at = NOW()'
        );
        $stmt->execute([
            'file_name' => $fileName,
            'local_file_path' => $localPath,
            'local_thumb_path' => $localThumbPath,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
            'amine_image_guid' => $amineGuid,
            'uploaded_by_web_user_id' => $uploadedByUserId !== null && $uploadedByUserId !== '' ? $uploadedByUserId : null,
        ]);
    }

    /** @param array<string, mixed> $amine */
    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    private static function markLinkedByName(string $id, array $amine, array $fingerprint): void
    {
        $amineGuid = self::normalizeAmineGuid($amine['id'] ?? $amine['Id'] ?? null);
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET amine_image_guid = :amine_image_guid,
                 local_size_bytes = :local_size_bytes,
                 local_sha256 = :local_sha256,
                 sync_status = 'pending',
                 amine_sync_error_ar = 'نسخة الموقع أحدث — بانتظار رفعها للأمين.',
                 synced_to_amine_at = NULL,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'amine_image_guid' => $amineGuid,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
        ]);
    }

    /** @param array<string, mixed> $amine */
    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    private static function upsertSyncedMatch(
        string $fileName,
        string $localPath,
        ?string $localThumbPath,
        array $amine,
        array $fingerprint,
        ?string $uploadedByUserId
    ): void {
        $amineGuid = self::normalizeAmineGuid($amine['id'] ?? $amine['Id'] ?? null);

        $stmt = Database::pdo()->prepare(
            'INSERT INTO material_image_sync_queue (
                file_name, local_file_path, local_thumb_path, local_size_bytes, local_sha256,
                amine_image_guid, uploaded_by_web_user_id, sync_status, synced_to_amine_at
             ) VALUES (
                :file_name, :local_file_path, :local_thumb_path, :local_size_bytes, :local_sha256,
                :amine_image_guid, :uploaded_by_web_user_id, \'synced\', NOW()
             )
             ON CONFLICT (file_name) DO UPDATE SET
                local_file_path = EXCLUDED.local_file_path,
                local_thumb_path = EXCLUDED.local_thumb_path,
                local_size_bytes = EXCLUDED.local_size_bytes,
                local_sha256 = EXCLUDED.local_sha256,
                amine_image_guid = EXCLUDED.amine_image_guid,
                sync_status = \'synced\',
                amine_sync_error_ar = NULL,
                synced_to_amine_at = NOW(),
                updated_at = NOW()'
        );
        $stmt->execute([
            'file_name' => $fileName,
            'local_file_path' => $localPath,
            'local_thumb_path' => $localThumbPath,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
            'amine_image_guid' => $amineGuid,
            'uploaded_by_web_user_id' => $uploadedByUserId !== null && $uploadedByUserId !== '' ? $uploadedByUserId : null,
        ]);
    }

    /**
     * Avoid uploading duplicate bytes that Amine already has under this file name (or a known GUID).
     *
     * @param array{size_bytes: int, sha256: string} $fingerprint
     * @return array{ok: bool, message: string, item?: array<string, mixed>}|null
     */
    private static function tryReuseExistingAmineImage(
        string $id,
        string $fileName,
        array $fingerprint,
        string $existingGuid
    ): ?array {
        if ($existingGuid !== '') {
            try {
                $response = ApiClient::get('/api/material-images/' . rawurlencode($existingGuid));
                if (($response['ok'] ?? false) && is_array($response['data'] ?? null)) {
                    self::markSynced($id, $existingGuid, $fingerprint);

                    return [
                        'ok' => true,
                        'message' => 'الصورة «' . $fileName . '» موجودة مسبقاً على الأمين — لم يُرفع نسخة مكررة.',
                        'item' => self::getById($id),
                    ];
                }
            } catch (Throwable) {
                // Fall through to filename lookup / upload.
            }
        }

        $amine = self::lookupOnAmineBatch([
            ['file_name' => $fileName, 'fingerprint' => $fingerprint],
        ])[self::lookupKey($fileName)] ?? null;

        if ($amine === null || !self::amineHasDbRecord($amine)) {
            return null;
        }

        if (!self::fingerprintsMatch($fingerprint, $amine) || !self::amineFileExistsOnDisk($amine)) {
            return null;
        }

        self::markSyncedFromMatch($id, $amine, $fingerprint);

        return [
            'ok' => true,
            'message' => 'الصورة «' . $fileName . '» مطابقة لما على الأمين — لم يُرفع نسخة مكررة.',
            'item' => self::getById($id),
        ];
    }

    /** @param array<string, mixed> $amine */
    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    private static function markSyncedFromMatch(string $id, array $amine, array $fingerprint): void
    {
        $amineGuid = self::normalizeAmineGuid($amine['id'] ?? $amine['Id'] ?? null);
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'synced',
                 amine_image_guid = :amine_image_guid,
                 local_size_bytes = :local_size_bytes,
                 local_sha256 = :local_sha256,
                 synced_to_amine_at = NOW(),
                 amine_sync_error_ar = NULL,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'amine_image_guid' => $amineGuid,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
        ]);
    }

    /** @param array{size_bytes: int, sha256: string}|null $fingerprint */
    private static function markSyncedWithStoredName(
        string $id,
        string $amineGuid,
        ?array $fingerprint,
        string $storedFileName,
        string $localFilePath
    ): void {
        $storedFileName = basename(str_replace('\\', '/', trim($storedFileName)));
        $resolvedLocal = MaterialImageStorageService::resolveLocalPath($storedFileName, false);
        $resolvedThumb = MaterialImageStorageService::resolveLocalPath($storedFileName, true);
        if ($resolvedLocal !== null) {
            $localFilePath = $resolvedLocal;
        }

        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'synced',
                 file_name = :file_name,
                 local_file_path = :local_file_path,
                 local_thumb_path = :local_thumb_path,
                 amine_image_guid = :amine_image_guid,
                 local_size_bytes = COALESCE(:local_size_bytes, local_size_bytes),
                 local_sha256 = COALESCE(:local_sha256, local_sha256),
                 synced_to_amine_at = NOW(),
                 amine_sync_error_ar = NULL,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'file_name' => $storedFileName,
            'local_file_path' => $localFilePath,
            'local_thumb_path' => $resolvedThumb,
            'amine_image_guid' => $amineGuid,
            'local_size_bytes' => $fingerprint['size_bytes'] ?? null,
            'local_sha256' => $fingerprint['sha256'] ?? null,
        ]);
    }

    /** @param array{size_bytes: int, sha256: string}|null $fingerprint */
    private static function markSynced(string $id, string $amineGuid, ?array $fingerprint = null): void
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'synced',
                 amine_image_guid = :amine_image_guid,
                 local_size_bytes = COALESCE(:local_size_bytes, local_size_bytes),
                 local_sha256 = COALESCE(:local_sha256, local_sha256),
                 synced_to_amine_at = NOW(),
                 amine_sync_error_ar = NULL,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'amine_image_guid' => $amineGuid,
            'local_size_bytes' => $fingerprint['size_bytes'] ?? null,
            'local_sha256' => $fingerprint['sha256'] ?? null,
        ]);
    }

    /** @param array{size_bytes: int, sha256: string} $fingerprint */
    private static function markPendingWithFingerprint(string $id, array $fingerprint, string $note): void
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'pending',
                 local_size_bytes = :local_size_bytes,
                 local_sha256 = :local_sha256,
                 amine_sync_error_ar = :note,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'local_size_bytes' => $fingerprint['size_bytes'],
            'local_sha256' => $fingerprint['sha256'],
            'note' => $note,
        ]);
    }

    private static function markFailed(string $id, string $error): void
    {
        $error = trim($error);
        if (strlen($error) > 480) {
            $error = substr($error, 0, 480) . '...';
        }

        $stmt = Database::pdo()->prepare(
            "UPDATE material_image_sync_queue
             SET sync_status = 'failed',
                 amine_sync_error_ar = :error,
                 updated_at = NOW()
             WHERE id = :id"
        );
        $stmt->execute([
            'id' => $id,
            'error' => $error !== '' ? $error : 'فشل غير معروف',
        ]);
    }

    /** @return array<string, mixed>|null */
    private static function getQueueRowByFileName(string $fileName): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT
                id::text AS id,
                file_name,
                local_file_path,
                local_thumb_path,
                sync_status::text AS sync_status
             FROM material_image_sync_queue
             WHERE file_name = :file_name
             LIMIT 1'
        );
        $stmt->execute(['file_name' => $fileName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    private static function getById(string $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT
                id::text AS id,
                file_name,
                amine_image_guid::text AS amine_image_guid,
                sync_status::text AS sync_status,
                amine_sync_error_ar,
                synced_to_amine_at::text AS synced_to_amine_at
             FROM material_image_sync_queue
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private static function scanCachePath(): string
    {
        $dir = Config::storagePath();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir . '/material-image-scan-cache.json';
    }

    /** @param list<array<string, mixed>> $files */
    private static function writeScanCache(array $files): void
    {
        $payload = array_values(array_map(static fn (array $file): array => [
            'file_name' => (string) ($file['file_name'] ?? ''),
            'local_path' => (string) ($file['local_path'] ?? ''),
        ], $files));

        file_put_contents(self::scanCachePath(), json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /** @return list<array{file_name: string, local_path: string}>|null */
    private static function readScanCache(): ?array
    {
        $path = self::scanCachePath();
        if (!is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return null;
        }

        $rows = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $fileName = (string) ($row['file_name'] ?? '');
            $localPath = (string) ($row['local_path'] ?? '');
            if ($fileName === '' || $localPath === '') {
                continue;
            }
            $rows[] = [
                'file_name' => $fileName,
                'local_path' => $localPath,
            ];
        }

        return $rows;
    }

    private static function normalizeAmineGuid(mixed $value): ?string
    {
        $guid = trim((string) $value);
        if ($guid === '' || strcasecmp($guid, '00000000-0000-0000-0000-000000000000') === 0) {
            return null;
        }

        return $guid;
    }

    private static function reconcileMessage(int $reconciled, int $contentChanged, int $added, int $skipped): string
    {
        $parts = [];
        if ($reconciled > 0) {
            $parts[] = 'تطابقت ' . $reconciled . ' صورة مع الأمين (بدون رفع)';
        }
        if ($added > 0) {
            $parts[] = 'أُضيف ' . $added . ' للطابور';
        }
        if ($contentChanged > 0) {
            $parts[] = $contentChanged . ' تحتاج إعادة مزامنة مع الأمين';
        }
        if ($skipped > 0) {
            $parts[] = 'تُخطّى ' . $skipped;
        }
        if ($parts === []) {
            return 'لا تغييرات.';
        }

        return implode('، ', $parts) . '.';
    }
}
