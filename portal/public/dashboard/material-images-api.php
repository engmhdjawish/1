<?php

declare(strict_types=1);

ob_start();

require dirname(__DIR__, 2) . '/bootstrap.php';

use Portal\Auth\WebSession;
use Portal\Services\MaterialImageAssignJobService;
use Portal\Services\MaterialImageBackgroundWorkerService;
use Portal\Services\MaterialImageLinkService;
use Portal\Services\MaterialImageOrphanCleanupService;
use Portal\Services\MaterialImageStorageService;
use Portal\Services\MaterialImageSyncService;
use Portal\Services\PortalSettingsService;
use Portal\Support\DashboardHttp;
use Portal\Support\SessionGate;
use Throwable;

/** @param array<string, mixed> $payload */
function materialImagesApiJson(array $payload, int $status = 200): never
{
    DashboardHttp::emitJson($payload, $status);
}

/** @return array{pending: int, syncing: int, synced: int, failed: int, total: int} */
function materialImagesSyncStatsSafe(): array
{
    try {
        return MaterialImageSyncService::stats();
    } catch (Throwable) {
        return [
            'pending' => 0,
            'syncing' => 0,
            'synced' => 0,
            'failed' => 0,
            'total' => 0,
        ];
    }
}

set_exception_handler(static function (Throwable $exception): void {
    materialImagesApiJson([
        'ok' => false,
        'message' => 'تعذر معالجة الطلب: ' . $exception->getMessage(),
    ], 500);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null) {
        return;
    }
    if (!in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    if (headers_sent()) {
        return;
    }
    materialImagesApiJson([
        'ok' => false,
        'message' => 'خطأ PHP: ' . (string) ($error['message'] ?? 'unknown'),
        'file' => basename((string) ($error['file'] ?? '')),
        'line' => (int) ($error['line'] ?? 0),
    ], 500);
});

try {
    WebSession::requireAnyPermission(['images.upload', 'images.view']);
    MaterialImageStorageService::ensureSettings();
    MaterialImageStorageService::ensurePhpUploadTempDir();

    $user = WebSession::user();
    $userId = isset($user['id']) ? (string) $user['id'] : null;

    SessionGate::release();

    MaterialImageSyncService::ensureTable();
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET') {
        MaterialImageSyncService::recoverStaleSyncing();
        MaterialImageSyncService::recoverSyncedWithoutGuid();
    }
    if (ob_get_length() > 0) {
        ob_clean();
    }

if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? 'stats'));

    if ($action === 'upload-check') {
        $settings = MaterialImageStorageService::settings();
        $imagesDir = (string) ($settings['images_dir'] ?? '');
        $thumbsDir = (string) ($settings['thumbnails_dir'] ?? '');
        $tmpStatus = MaterialImageStorageService::ensurePhpUploadTempDir();
        materialImagesApiJson([
            'ok' => true,
            'images_dir' => $imagesDir,
            'thumbnails_dir' => $thumbsDir,
            'images_dir_exists' => $imagesDir !== '' && is_dir($imagesDir),
            'thumbnails_dir_exists' => $thumbsDir !== '' && is_dir($thumbsDir),
            'images_dir_writable' => $imagesDir !== '' && is_dir($imagesDir) && is_writable($imagesDir),
            'thumbnails_dir_writable' => $thumbsDir !== '' && is_dir($thumbsDir) && is_writable($thumbsDir),
            'upload_tmp_dir' => $tmpStatus['configured'],
            'upload_tmp_dir_active' => $tmpStatus['active'],
            'upload_tmp_dir_exists' => $tmpStatus['exists'],
            'upload_tmp_dir_writable' => $tmpStatus['writable'],
            'upload_tmp_dir_created' => $tmpStatus['created'],
            'gd_loaded' => function_exists('imagecreatetruecolor'),
            'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            'post_max_size' => (string) ini_get('post_max_size'),
            'file_uploads' => (string) ini_get('file_uploads'),
            'sync' => materialImagesSyncStatsSafe(),
        ]);
    }

    if ($action === 'stats') {
        materialImagesApiJson([
            'ok' => true,
            'stats' => MaterialImageStorageService::stats(),
        ]);
    }

    if ($action === 'overview') {
        $queuePage = max(1, (int) ($_GET['queue_page'] ?? 1));
        $queuePageSize = max(5, min(50, (int) ($_GET['queue_page_size'] ?? 20)));
        $statusFilter = trim((string) ($_GET['queue_status'] ?? ''));
        $statusFilter = in_array($statusFilter, ['pending', 'syncing', 'synced', 'failed'], true) ? $statusFilter : null;
        materialImagesApiJson([
            'ok' => true,
            'local' => MaterialImageStorageService::stats(),
            'sync' => MaterialImageSyncService::stats(),
            'api' => PortalSettingsService::apiHealth(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize, $statusFilter),
            'pending_deletable' => MaterialImageSyncService::countDeletablePending(),
        ]);
    }

    if ($action === 'queue') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = max(5, min(100, (int) ($_GET['page_size'] ?? 20)));
        $statusFilter = trim((string) ($_GET['status'] ?? ''));
        $statusFilter = in_array($statusFilter, ['pending', 'syncing', 'synced', 'failed'], true) ? $statusFilter : null;
        echo json_encode(array_merge(
            ['ok' => true, 'sync' => MaterialImageSyncService::stats()],
            MaterialImageSyncService::listQueuePage($page, $pageSize, $statusFilter)
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'link-sources') {
        echo json_encode([
            'ok' => true,
            'items' => MaterialImageLinkService::listSources(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'link-sources-page') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = max(6, min(60, (int) ($_GET['page_size'] ?? 24)));
        $linkFilter = trim((string) ($_GET['link_filter'] ?? 'all'));
        if (!in_array($linkFilter, ['all', 'linked', 'unlinked'], true)) {
            $linkFilter = 'all';
        }
        $materialQuery = trim((string) ($_GET['material_query'] ?? ''));
        try {
            materialImagesApiJson(array_merge(
                ['ok' => true],
                MaterialImageLinkService::listSourcesPage($page, $pageSize, $linkFilter, $materialQuery)
            ));
        } catch (Throwable $exception) {
            materialImagesApiJson([
                'ok' => false,
                'message' => 'تعذر تحميل الصور: ' . $exception->getMessage(),
            ], 500);
        }
    }

    if ($action === 'material-search') {
        echo json_encode(MaterialImageLinkService::searchMaterials(
            (string) ($_GET['q'] ?? ''),
            max(10, min(60, (int) ($_GET['page_size'] ?? 40)))
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'worker-status') {
        materialImagesApiJson(array_merge(
            ['ok' => true],
            MaterialImageBackgroundWorkerService::dashboardSnapshot()
        ));
    }

    if ($action === 'browse') {
        $result = MaterialImageStorageService::browseMaterials([
            'page' => (int) ($_GET['page'] ?? 1),
            'page_size' => (int) ($_GET['page_size'] ?? 24),
            'search' => (string) ($_GET['search'] ?? ''),
            'material_types' => $_GET['material_types'] ?? ($_GET['material_types[]'] ?? null),
            'age_categories' => $_GET['age_categories'] ?? ($_GET['age_categories[]'] ?? null),
            'manufacturers' => $_GET['manufacturers'] ?? ($_GET['manufacturers[]'] ?? null),
            'size_ranges' => $_GET['size_ranges'] ?? ($_GET['size_ranges[]'] ?? null),
            'country_origins' => $_GET['country_origins'] ?? ($_GET['country_origins[]'] ?? null),
            'store_guids' => $_GET['store_guids'] ?? ($_GET['store_guids[]'] ?? null),
            'group_guids' => $_GET['group_guids'] ?? ($_GET['group_guids[]'] ?? null),
            'has_image' => $_GET['has_image'] ?? '1',
            'is_available' => $_GET['is_available'] ?? null,
            'local_status' => (string) ($_GET['local_status'] ?? 'all'),
        ]);

        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    materialImagesApiJson(['ok' => false, 'message' => 'إجراء غير معروف.'], 400);
}

if ($method === 'POST') {
    WebSession::requirePermission('images.upload');
    $action = trim((string) ($_POST['action'] ?? ($_GET['action'] ?? '')));
    $file = is_array($_FILES['file'] ?? null) ? $_FILES['file'] : [];
    $queuePage = max(1, (int) ($_POST['queue_page'] ?? $_GET['queue_page'] ?? 1));
    $queuePageSize = max(5, min(50, (int) ($_POST['queue_page_size'] ?? $_GET['queue_page_size'] ?? 20)));
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $isMultipart = str_contains($contentType, 'multipart/form-data');

    if ($action === '' && ($file !== [] || $isMultipart)) {
        $action = 'upload';
    }

    if ($action === 'upload' && ($file === [] || trim((string) ($file['tmp_name'] ?? '')) === '')) {
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $message = match ($uploadError) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم الملف أكبر من المسموح في PHP (upload_max_filesize / post_max_size).',
            UPLOAD_ERR_PARTIAL => 'وصل جزء من الملف فقط — أعد المحاولة.',
            UPLOAD_ERR_NO_TMP_DIR => 'مجلد الملفات المؤقتة لـ PHP غير موجود (upload_tmp_dir).',
            UPLOAD_ERR_CANT_WRITE => 'تعذر كتابة الملف المؤقت على القرص.',
            UPLOAD_ERR_EXTENSION => 'امتداد الملف مرفوض من إعدادات PHP.',
            UPLOAD_ERR_NO_FILE => $contentLength > 0
                ? 'لم يصل الملف إلى PHP رغم إرسال الطلب. تحقق من upload_tmp_dir وصلاحيات IIS على مجلد الرفع.'
                : 'لم يُرسل ملف.',
            default => 'تعذر استلام الملف على الخادم.',
        };
        materialImagesApiJson([
            'ok' => false,
            'message' => $message,
            'upload_error_code' => $uploadError,
            'content_length' => $contentLength,
        ], 400);
    }

    if ($action === 'upload') {
        try {
            $result = MaterialImageStorageService::uploadSingle($file, $userId);
            materialImagesApiJson([
                'ok' => (bool) ($result['ok'] ?? false),
                'message' => (string) ($result['message'] ?? ''),
                'file_name' => (string) ($result['file_name'] ?? ''),
                'replaced' => (bool) ($result['replaced'] ?? false),
                'sync' => materialImagesSyncStatsSafe(),
            ], ($result['ok'] ?? false) ? 200 : 400);
        } catch (Throwable $exception) {
            materialImagesApiJson([
                'ok' => false,
                'message' => 'تعذر رفع الصورة: ' . $exception->getMessage(),
                'sync' => materialImagesSyncStatsSafe(),
            ], 500);
        }
    }

    if ($action === 'upload-data') {
        $fileName = trim((string) ($_POST['file_name'] ?? ''));
        $encoded = (string) ($_POST['file_data'] ?? '');
        if ($encoded === '') {
            materialImagesApiJson(['ok' => false, 'message' => 'لم يُرسل محتوى الملف.'], 400);
        }

        $binary = base64_decode($encoded, true);
        if ($binary === false || $binary === '') {
            materialImagesApiJson(['ok' => false, 'message' => 'محتوى الملف غير صالح (base64).'], 400);
        }

        try {
            $result = MaterialImageStorageService::uploadSingleFromBinary($binary, $fileName, $userId);
            materialImagesApiJson([
                'ok' => (bool) ($result['ok'] ?? false),
                'message' => (string) ($result['message'] ?? ''),
                'file_name' => (string) ($result['file_name'] ?? ''),
                'replaced' => (bool) ($result['replaced'] ?? false),
                'sync' => materialImagesSyncStatsSafe(),
            ], ($result['ok'] ?? false) ? 200 : 400);
        } catch (Throwable $exception) {
            materialImagesApiJson([
                'ok' => false,
                'message' => 'تعذر رفع الصورة: ' . $exception->getMessage(),
                'sync' => materialImagesSyncStatsSafe(),
            ], 500);
        }
    }

    if ($action === 'sync-next') {
        $result = MaterialImageSyncService::syncNext();
        $payload = array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
        ]);
        if (trim((string) ($_POST['light'] ?? '')) !== '1') {
            $statusFilter = trim((string) ($_POST['queue_status'] ?? ''));
            $statusFilter = in_array($statusFilter, ['pending', 'syncing', 'synced', 'failed'], true) ? $statusFilter : null;
            $payload['queue'] = MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize, $statusFilter);
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'retry-failed') {
        $count = MaterialImageSyncService::resetFailedToPending();
        echo json_encode([
            'ok' => true,
            'message' => $count > 0 ? ('أُعيدت ' . $count . ' صورة للانتظار.') : 'لا توجد صور فاشلة.',
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'assign-materials') {
        $sourceFileName = trim((string) ($_POST['source_file_name'] ?? ''));
        $amineSourceGuid = trim((string) ($_POST['amine_image_guid'] ?? ''));
        $materialGuids = $_POST['material_guids'] ?? ($_POST['material_guids[]'] ?? []);
        if (!is_array($materialGuids)) {
            $materialGuids = [$materialGuids];
        }
        $syncNow = filter_var($_POST['sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $processed = MaterialImageLinkService::collectProcessedUploads(
            is_array($_FILES['processed_image'] ?? null) ? $_FILES['processed_image'] : null
        );

        // Processed image uploads still run inline (temp files would not survive a background worker).
        if ($syncNow || $processed !== []) {
            @set_time_limit(120);
            $result = MaterialImageLinkService::assignError('خطأ غير متوقع أثناء الربط.');
            try {
                $result = MaterialImageLinkService::assign(
                    $sourceFileName,
                    $materialGuids,
                    $userId,
                    $amineSourceGuid !== '' ? $amineSourceGuid : null,
                    $processed,
                    false
                );
            } catch (Throwable $exception) {
                $result = MaterialImageLinkService::assignError(
                    'خطأ أثناء الربط: ' . $exception->getMessage()
                );
            } finally {
                foreach ($processed as $path) {
                    MaterialImageStorageService::deleteTempProcessedFile($path);
                }
            }
            materialImagesApiJson(array_merge($result, [
                'sync' => MaterialImageSyncService::stats(),
            ]));
        }

        $result = MaterialImageAssignJobService::enqueue('assign', [
            'source_file_name' => $sourceFileName,
            'amine_image_guid' => $amineSourceGuid,
            'material_guids' => $materialGuids,
        ], $userId);
        materialImagesApiJson(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
        ]));
    }

    if ($action === 'assign-job-status') {
        $jobId = trim((string) ($_POST['job_id'] ?? $_GET['job_id'] ?? ''));
        materialImagesApiJson(MaterialImageAssignJobService::getStatus($jobId, $userId));
    }

    if ($action === 'unlink-image') {
        $imageGuid = trim((string) ($_POST['image_guid'] ?? ''));
        $materialGuid = trim((string) ($_POST['material_guid'] ?? ''));
        $result = MaterialImageLinkService::unlinkImage(
            $imageGuid,
            $materialGuid !== '' ? $materialGuid : null
        );
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-image') {
        $imageGuid = trim((string) ($_POST['image_guid'] ?? ''));
        $fileName = trim((string) ($_POST['file_name'] ?? ''));
        $materialGuid = trim((string) ($_POST['material_guid'] ?? ''));
        $result = MaterialImageLinkService::deleteImage(
            $imageGuid,
            $fileName,
            $materialGuid !== '' ? $materialGuid : null
        );
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-unlinked-batch') {
        @set_time_limit(300);
        $maxImages = max(1, min(500, (int) ($_POST['max_images'] ?? 200)));
        $result = MaterialImageLinkService::deleteAllUnlinked($maxImages);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-unlinked-next') {
        $imageGuid = trim((string) ($_POST['image_guid'] ?? ''));
        $fileName = trim((string) ($_POST['file_name'] ?? ''));
        if ($imageGuid !== '' || $fileName !== '') {
            $result = MaterialImageLinkService::deleteUnlinkedItem($imageGuid, $fileName);
        } else {
            $result = MaterialImageLinkService::deleteNextUnlinked();
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'reassign-materials') {
        $sourceFileName = trim((string) ($_POST['source_file_name'] ?? ''));
        $imageGuid = trim((string) ($_POST['image_guid'] ?? ''));
        $materialGuid = trim((string) ($_POST['material_guid'] ?? ''));
        $amineSourceGuid = trim((string) ($_POST['amine_image_guid'] ?? ''));
        $materialGuids = $_POST['material_guids'] ?? ($_POST['material_guids[]'] ?? []);
        if (!is_array($materialGuids)) {
            $materialGuids = [$materialGuids];
        }
        $syncNow = filter_var($_POST['sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $processed = MaterialImageLinkService::collectProcessedUploads(
            is_array($_FILES['processed_image'] ?? null) ? $_FILES['processed_image'] : null
        );

        if ($syncNow || $processed !== []) {
            @set_time_limit(120);
            $result = MaterialImageLinkService::assignError('خطأ غير متوقع أثناء الاستبدال.');
            try {
                $result = MaterialImageLinkService::reassign(
                    $sourceFileName,
                    $amineSourceGuid !== '' ? $amineSourceGuid : $imageGuid,
                    $materialGuid !== '' ? $materialGuid : null,
                    $materialGuids,
                    $userId,
                    $processed,
                    false
                );
            } catch (Throwable $exception) {
                $result = MaterialImageLinkService::assignError(
                    'خطأ أثناء الاستبدال: ' . $exception->getMessage()
                );
            } finally {
                foreach ($processed as $path) {
                    MaterialImageStorageService::deleteTempProcessedFile($path);
                }
            }
            materialImagesApiJson(array_merge($result, [
                'sync' => MaterialImageSyncService::stats(),
            ]));
        }

        $result = MaterialImageAssignJobService::enqueue('reassign', [
            'source_file_name' => $sourceFileName,
            'amine_image_guid' => $amineSourceGuid,
            'image_guid' => $imageGuid,
            'material_guid' => $materialGuid,
            'material_guids' => $materialGuids,
        ], $userId);
        materialImagesApiJson(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
        ]));
    }

    if ($action === 'scan-local-init') {
        @set_time_limit(60);
        $init = MaterialImageSyncService::scanLocalInit();
        echo json_encode([
            'ok' => !($init['offline'] ?? false),
            'message' => (string) ($init['message'] ?? ''),
            'init' => $init,
            'sync' => MaterialImageSyncService::stats(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'reconcile-queue-chunk') {
        @set_time_limit(60);
        $offset = max(0, (int) ($_POST['offset'] ?? 0));
        $chunkSize = max(5, min(30, (int) ($_POST['chunk_size'] ?? MaterialImageSyncService::RECONCILE_CHUNK_SIZE)));
        $reconcile = MaterialImageSyncService::reconcileQueueChunk($offset, $chunkSize);
        echo json_encode([
            'ok' => !($reconcile['offline'] ?? false),
            'message' => (string) ($reconcile['message'] ?? ''),
            'reconcile' => $reconcile,
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'scan-local-chunk') {
        @set_time_limit(60);
        $offset = max(0, (int) ($_POST['offset'] ?? 0));
        $chunkSize = max(5, min(30, (int) ($_POST['chunk_size'] ?? MaterialImageSyncService::SCAN_CHUNK_SIZE)));
        $scan = MaterialImageSyncService::scanLocalChunk($offset, $chunkSize, $userId);
        echo json_encode([
            'ok' => !($scan['offline'] ?? false),
            'message' => (string) ($scan['message'] ?? ''),
            'scan' => $scan,
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'scan-local-finish') {
        MaterialImageSyncService::clearScanCache();
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'scan-local') {
        @set_time_limit(0);
        $scan = MaterialImageSyncService::scanLocalFiles($userId);
        echo json_encode([
            'ok' => !($scan['offline'] ?? false),
            'message' => (string) ($scan['message'] ?? ''),
            'scan' => $scan,
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'reconcile-amine') {
        $reconcile = MaterialImageSyncService::reconcileQueueWithAmine();
        echo json_encode([
            'ok' => !($reconcile['offline'] ?? false),
            'message' => (string) ($reconcile['message'] ?? ''),
            'reconcile' => $reconcile,
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'pull-missing-locals') {
        @set_time_limit(180);
        $page = max(1, (int) ($_POST['page'] ?? $_GET['page'] ?? 1));
        $pageSize = max(1, min(30, (int) ($_POST['page_size'] ?? $_GET['page_size'] ?? 15)));
        $result = MaterialImageStorageService::pullMissingLocalsChunk($page, $pageSize);
        echo json_encode(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'reindex-local-paths') {
        $reindex = MaterialImageSyncService::reindexLocalPaths();
        echo json_encode([
            'ok' => true,
            'message' => (string) ($reindex['message'] ?? ''),
            'reindex' => $reindex,
            'sync' => MaterialImageSyncService::stats(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-pending-queue-item') {
        $queueId = trim((string) ($_POST['queue_id'] ?? ''));
        $result = MaterialImageSyncService::deletePendingQueueItem($queueId);
        echo json_encode(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
            'pending_deletable' => MaterialImageSyncService::countDeletablePending(),
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-pending-batch') {
        $ids = $_POST['queue_ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        $result = MaterialImageSyncService::deletePendingQueueItems($ids);
        echo json_encode(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
            'pending_deletable' => MaterialImageSyncService::countDeletablePending(),
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete-pending-next') {
        $result = MaterialImageSyncService::deleteNextPending();
        echo json_encode(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
            'pending_deletable' => MaterialImageSyncService::countDeletablePending(),
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'purge-orphan-queue') {
        $result = MaterialImageSyncService::purgeOrphanQueueRows();
        echo json_encode(array_merge($result, [
            'sync' => MaterialImageSyncService::stats(),
            'queue' => MaterialImageSyncService::listQueuePage($queuePage, $queuePageSize),
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'orphan-cleanup-init') {
        materialImagesApiJson(MaterialImageOrphanCleanupService::initScan());
    }

    if ($action === 'orphan-cleanup-load-registry') {
        @set_time_limit(300);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        materialImagesApiJson(MaterialImageOrphanCleanupService::loadRegistry($scanId));
    }

    if ($action === 'orphan-cleanup-registry-chunk') {
        @set_time_limit(180);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        materialImagesApiJson(MaterialImageOrphanCleanupService::scanRegistryChunk($scanId));
    }

    if ($action === 'orphan-cleanup-index-local') {
        @set_time_limit(300);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        materialImagesApiJson(MaterialImageOrphanCleanupService::indexLocalFiles($scanId));
    }

    if ($action === 'orphan-cleanup-scan-portal') {
        @set_time_limit(180);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        $chunkSize = max(20, min(120, (int) ($_POST['chunk_size'] ?? 80)));
        $batches = max(1, min(15, (int) ($_POST['batches'] ?? 10)));
        materialImagesApiJson(MaterialImageOrphanCleanupService::scanPortalChunk($scanId, $chunkSize, $batches));
    }

    if ($action === 'orphan-cleanup-scan-amine') {
        @set_time_limit(180);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        $limit = max(10, min(100, (int) ($_POST['limit'] ?? 80)));
        materialImagesApiJson(MaterialImageOrphanCleanupService::scanAmineChunk($scanId, $limit));
    }

    if ($action === 'orphan-cleanup-scan-queue') {
        @set_time_limit(120);
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        materialImagesApiJson(MaterialImageOrphanCleanupService::scanStaleQueue($scanId));
    }

    if ($action === 'orphan-cleanup-report') {
        $scanId = trim((string) ($_POST['scan_id'] ?? ($_GET['scan_id'] ?? '')));
        materialImagesApiJson(MaterialImageOrphanCleanupService::report($scanId));
    }

    if ($action === 'orphan-cleanup-purge') {
        $scanId = trim((string) ($_POST['scan_id'] ?? ''));
        $purgePortal = filter_var($_POST['purge_portal'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $purgeAmine = filter_var($_POST['purge_amine'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $purgeQueue = filter_var($_POST['purge_queue'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $dryRun = filter_var($_POST['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
        materialImagesApiJson(MaterialImageOrphanCleanupService::purge(
            $scanId,
            $purgePortal,
            $purgeAmine,
            $purgeQueue,
            $dryRun
        ));
    }

    materialImagesApiJson(['ok' => false, 'message' => 'إجراء غير معروف.'], 400);
}

http_response_code(405);
materialImagesApiJson(['ok' => false, 'message' => 'الطريقة غير مدعومة.'], 405);
} catch (Throwable $exception) {
    materialImagesApiJson([
        'ok' => false,
        'message' => 'تعذر معالجة الطلب: ' . $exception->getMessage(),
    ], 500);
}
