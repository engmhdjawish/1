<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Config;
use Portal\Database;
use PDO;
use Throwable;

/**
 * Background queue for material image assign / reassign so the browser can close safely.
 */
final class MaterialImageAssignJobService
{
    public const MAX_PENDING_JOBS_PER_USER = 10;
    public const STALE_RUNNING_SECONDS = 900;
    public const STALE_QUEUED_SECONDS = 3600;

    public static function ensureTable(): void
    {
        Database::pdo()->exec(
            'CREATE TABLE IF NOT EXISTS material_image_assign_jobs (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                requested_by_web_user_id UUID REFERENCES web_users (id) ON DELETE SET NULL,
                mode VARCHAR(32) NOT NULL DEFAULT \'assign\',
                params JSONB NOT NULL DEFAULT \'{}\'::jsonb,
                status VARCHAR(32) NOT NULL DEFAULT \'queued\',
                progress_pct SMALLINT NOT NULL DEFAULT 0 CHECK (progress_pct >= 0 AND progress_pct <= 100),
                progress_message VARCHAR(500),
                result_json JSONB,
                error_message VARCHAR(500),
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                started_at TIMESTAMPTZ,
                finished_at TIMESTAMPTZ
            )'
        );
        Database::pdo()->exec(
            'CREATE INDEX IF NOT EXISTS ix_material_image_assign_jobs_status
                ON material_image_assign_jobs (status, created_at)'
        );
        Database::pdo()->exec(
            'CREATE INDEX IF NOT EXISTS ix_material_image_assign_jobs_user
                ON material_image_assign_jobs (requested_by_web_user_id, created_at DESC)'
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array{ok: bool, message: string, job_id?: string, queued?: bool}
     */
    public static function enqueue(string $mode, array $params, ?string $userId): array
    {
        self::ensureTable();
        self::recoverStaleJobs();

        $mode = trim($mode);
        if (!in_array($mode, ['assign', 'reassign'], true)) {
            return ['ok' => false, 'message' => 'نوع عملية الربط غير مدعوم.'];
        }

        $sourceFileName = basename(str_replace('\\', '/', trim((string) ($params['source_file_name'] ?? ''))));
        $materialGuids = is_array($params['material_guids'] ?? null) ? $params['material_guids'] : [];
        $materialGuids = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $materialGuids
        ))));

        if ($sourceFileName === '' || str_contains($sourceFileName, '..')) {
            return ['ok' => false, 'message' => 'اختر صورة أساسية صالحة.'];
        }
        if ($materialGuids === []) {
            return ['ok' => false, 'message' => 'اختر مادة واحدة على الأقل.'];
        }
        if (count($materialGuids) > 50) {
            return ['ok' => false, 'message' => 'الحد الأقصى 50 مادة في كل عملية ربط.'];
        }

        if ($userId !== null && $userId !== '') {
            $pendingStmt = Database::pdo()->prepare(
                'SELECT COUNT(*) FROM material_image_assign_jobs
                 WHERE requested_by_web_user_id = :user_id
                   AND status IN (\'queued\', \'running\')'
            );
            $pendingStmt->execute(['user_id' => $userId]);
            if ((int) $pendingStmt->fetchColumn() >= self::MAX_PENDING_JOBS_PER_USER) {
                return [
                    'ok' => false,
                    'message' => 'لديك عمليات ربط قيد التنفيذ. انتظر انتهاءها ثم حاول مجدداً.',
                ];
            }
        }

        $payload = [
            'source_file_name' => $sourceFileName,
            'material_guids' => $materialGuids,
            'amine_image_guid' => trim((string) ($params['amine_image_guid'] ?? '')),
            'image_guid' => trim((string) ($params['image_guid'] ?? '')),
            'material_guid' => trim((string) ($params['material_guid'] ?? '')),
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return ['ok' => false, 'message' => 'تعذر حفظ معلمات الربط.'];
        }

        $stmt = Database::pdo()->prepare(
            'INSERT INTO material_image_assign_jobs (
                requested_by_web_user_id, mode, params, status, progress_message
             ) VALUES (
                :user_id, :mode, CAST(:params AS jsonb), \'queued\', :progress_message
             )
             RETURNING id'
        );
        $stmt->execute([
            'user_id' => $userId !== null && $userId !== '' ? $userId : null,
            'mode' => $mode,
            'params' => $encoded,
            'progress_message' => 'في قائمة انتظار الربط...',
        ]);

        $jobId = trim((string) $stmt->fetchColumn());
        if ($jobId === '') {
            return ['ok' => false, 'message' => 'تعذر إنشاء مهمة الربط.'];
        }

        $spawned = self::spawnWorker(true);
        if (!$spawned && !self::isWorkerRunning()) {
            // Hosts that disable proc_open/exec still get the link done in this request.
            @set_time_limit(180);
            self::runWorker();
            $status = self::getStatus($jobId, $userId);
            if (!empty($status['done']) && is_array($status['result'] ?? null)) {
                return array_merge($status['result'], [
                    'queued' => false,
                    'job_id' => $jobId,
                ]);
            }
        }

        return [
            'ok' => true,
            'queued' => true,
            'job_id' => $jobId,
            'message' => 'بدأ الربط في الخلفية — يمكنك إغلاق الصفحة بأمان.',
            'linked' => 0,
            'failed' => 0,
            'items' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function getStatus(string $jobId, ?string $userId): array
    {
        self::ensureTable();
        self::recoverStaleJobs();

        $job = self::getJobForUser($jobId, $userId);
        if ($job === null) {
            return ['ok' => false, 'message' => 'مهمة الربط غير موجودة.'];
        }

        if (($job['status'] ?? '') === 'queued') {
            self::spawnWorker(false);
        }

        $result = is_array($job['result_json'] ?? null) ? $job['result_json'] : [];
        $status = (string) ($job['status'] ?? 'queued');

        return [
            'ok' => true,
            'job_id' => $job['id'],
            'status' => $status,
            'progress_pct' => (int) ($job['progress_pct'] ?? 0),
            'progress_message' => (string) ($job['progress_message'] ?? ''),
            'error_message' => (string) ($job['error_message'] ?? ''),
            'done' => in_array($status, ['done', 'failed'], true),
            'result' => $result,
        ];
    }

    public static function countQueuedOrRunning(): int
    {
        self::ensureTable();
        $stmt = Database::pdo()->query(
            "SELECT COUNT(*) FROM material_image_assign_jobs WHERE status IN ('queued', 'running')"
        );

        return (int) ($stmt?->fetchColumn() ?: 0);
    }

    public static function spawnWorker(bool $force = false): bool
    {
        if (!$force && !self::shouldAttemptSpawn()) {
            return false;
        }

        if (self::isWorkerRunning()) {
            return true;
        }

        $php = self::phpBinary();
        $script = self::workerScriptPath();
        if (!is_file($script)) {
            self::logSpawn('worker script missing: ' . $script);

            return false;
        }

        $logPath = self::jobsDir(true) . '/worker.log';
        $spawned = self::dispatchBackgroundProcess($php, $script, $logPath);
        self::logSpawn($spawned
            ? 'spawned assign worker with ' . $php
            : 'failed to spawn assign worker with ' . $php);

        return $spawned;
    }

    public static function runWorker(): void
    {
        self::ensureTable();
        self::recoverStaleJobs();

        if (self::countQueuedOrRunning() === 0) {
            return;
        }

        $lockPath = self::workerLockPath();
        $lockHandle = @fopen($lockPath, 'c+');
        if ($lockHandle === false) {
            return;
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);

            return;
        }

        ftruncate($lockHandle, 0);
        rewind($lockHandle);
        fwrite($lockHandle, (string) getmypid());
        fflush($lockHandle);

        try {
            while (true) {
                $job = self::claimNextQueuedJob();
                if ($job === null) {
                    break;
                }
                self::processJob($job);
            }
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Process up to $limit queued assign jobs (used by the sync cron as a safety net).
     */
    public static function processQueuedBatch(int $limit = 3): int
    {
        self::ensureTable();
        self::recoverStaleJobs();
        $limit = max(1, min(10, $limit));
        $processed = 0;

        for ($i = 0; $i < $limit; $i++) {
            if (self::isWorkerRunning()) {
                break;
            }
            $job = self::claimNextQueuedJob();
            if ($job === null) {
                break;
            }
            self::processJob($job);
            $processed++;
        }

        return $processed;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function claimNextQueuedJob(): ?array
    {
        $pdo = Database::pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $stmt = $pdo->query(
            'UPDATE material_image_assign_jobs
             SET status = \'running\',
                 started_at = NOW(),
                 updated_at = NOW(),
                 progress_pct = 5,
                 progress_message = \'جاري الربط على السيرفر...\'
             WHERE id = (
                 SELECT id FROM material_image_assign_jobs
                 WHERE status = \'queued\'
                 ORDER BY created_at ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED
             )
             RETURNING *'
        );
        $row = $stmt?->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalizeJobRow($row) : null;
    }

    /** @param array<string, mixed> $job */
    private static function processJob(array $job): void
    {
        $jobId = (string) ($job['id'] ?? '');
        $mode = (string) ($job['mode'] ?? 'assign');
        $params = is_array($job['params'] ?? null) ? $job['params'] : [];
        $userId = isset($job['requested_by_web_user_id']) ? trim((string) $job['requested_by_web_user_id']) : null;
        if ($userId === '') {
            $userId = null;
        }

        try {
            self::updateProgress($jobId, 20, 'جاري ربط الصور بالمواد...');

            $sourceFileName = (string) ($params['source_file_name'] ?? '');
            $materialGuids = is_array($params['material_guids'] ?? null) ? $params['material_guids'] : [];
            $amineGuid = trim((string) ($params['amine_image_guid'] ?? ''));
            $imageGuid = trim((string) ($params['image_guid'] ?? ''));
            $materialGuid = trim((string) ($params['material_guid'] ?? ''));

            if ($mode === 'reassign') {
                $result = MaterialImageLinkService::reassign(
                    $sourceFileName,
                    $amineGuid !== '' ? $amineGuid : $imageGuid,
                    $materialGuid !== '' ? $materialGuid : null,
                    $materialGuids,
                    $userId,
                    [],
                    false
                );
            } else {
                $result = MaterialImageLinkService::assign(
                    $sourceFileName,
                    $materialGuids,
                    $userId,
                    $amineGuid !== '' ? $amineGuid : null,
                    [],
                    false
                );
            }

            $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $ok = (bool) ($result['ok'] ?? false);
            $message = (string) ($result['message'] ?? ($ok ? 'اكتمل الربط.' : 'فشل الربط.'));

            $stmt = Database::pdo()->prepare(
                'UPDATE material_image_assign_jobs
                 SET status = :status,
                     progress_pct = 100,
                     progress_message = :progress_message,
                     result_json = CAST(:result_json AS jsonb),
                     error_message = :error_message,
                     finished_at = NOW(),
                     updated_at = NOW()
                 WHERE id = :id'
            );
            $stmt->execute([
                'status' => $ok ? 'done' : 'failed',
                'progress_message' => $message,
                'result_json' => $encoded !== false ? $encoded : '{}',
                'error_message' => $ok ? null : mb_substr($message, 0, 500),
                'id' => $jobId,
            ]);
        } catch (Throwable $exception) {
            $message = 'فشل الربط في الخلفية: ' . $exception->getMessage();
            $stmt = Database::pdo()->prepare(
                'UPDATE material_image_assign_jobs
                 SET status = \'failed\',
                     progress_pct = 100,
                     progress_message = :progress_message,
                     error_message = :error_message,
                     finished_at = NOW(),
                     updated_at = NOW()
                 WHERE id = :id'
            );
            $stmt->execute([
                'progress_message' => mb_substr($message, 0, 500),
                'error_message' => mb_substr($message, 0, 500),
                'id' => $jobId,
            ]);
        }
    }

    private static function updateProgress(string $jobId, int $pct, string $message): void
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE material_image_assign_jobs
             SET progress_pct = :pct,
                 progress_message = :message,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            'pct' => max(0, min(100, $pct)),
            'message' => mb_substr($message, 0, 500),
            'id' => $jobId,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function getJobForUser(string $jobId, ?string $userId): ?array
    {
        $jobId = trim($jobId);
        if ($jobId === '') {
            return null;
        }

        $sql = 'SELECT * FROM material_image_assign_jobs WHERE id = :id';
        $params = ['id' => $jobId];
        if ($userId !== null && $userId !== '') {
            $sql .= ' AND (requested_by_web_user_id = :user_id OR requested_by_web_user_id IS NULL)';
            $params['user_id'] = $userId;
        }

        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::normalizeJobRow($row) : null;
    }

    /** @param array<string, mixed> $row */
    private static function normalizeJobRow(array $row): array
    {
        $params = $row['params'] ?? null;
        if (is_string($params)) {
            $decoded = json_decode($params, true);
            $row['params'] = is_array($decoded) ? $decoded : [];
        }
        $result = $row['result_json'] ?? null;
        if (is_string($result)) {
            $decoded = json_decode($result, true);
            $row['result_json'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }

    private static function recoverStaleJobs(): void
    {
        Database::pdo()->exec(
            'UPDATE material_image_assign_jobs
             SET status = \'queued\',
                 progress_pct = 0,
                 progress_message = \'إعادة محاولة بعد انقطاع...\',
                 started_at = NULL,
                 updated_at = NOW()
             WHERE status = \'running\'
               AND started_at IS NOT NULL
               AND started_at < NOW() - INTERVAL \'' . self::STALE_RUNNING_SECONDS . ' seconds\''
        );
        Database::pdo()->exec(
            'UPDATE material_image_assign_jobs
             SET status = \'failed\',
                 progress_pct = 100,
                 progress_message = \'انتهت مهلة الانتظار دون تنفيذ.\',
                 error_message = \'انتهت مهلة الانتظار دون تنفيذ.\',
                 finished_at = NOW(),
                 updated_at = NOW()
             WHERE status = \'queued\'
               AND created_at < NOW() - INTERVAL \'' . self::STALE_QUEUED_SECONDS . ' seconds\''
        );
    }

    private static function shouldAttemptSpawn(): bool
    {
        $marker = self::jobsDir(true) . '/last-spawn.txt';
        $last = is_file($marker) ? (int) @file_get_contents($marker) : 0;
        if (time() - $last < 2) {
            return false;
        }
        @file_put_contents($marker, (string) time());

        return true;
    }

    private static function isWorkerRunning(): bool
    {
        $lockPath = self::workerLockPath();
        $lockHandle = @fopen($lockPath, 'c+');
        if ($lockHandle === false) {
            return false;
        }

        if (flock($lockHandle, LOCK_EX | LOCK_NB)) {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);

            return false;
        }

        fclose($lockHandle);
        $pid = (int) trim((string) @file_get_contents($lockPath));
        if ($pid > 0 && !self::isProcessAlive($pid)) {
            @unlink($lockPath);

            return false;
        }

        return true;
    }

    private static function isProcessAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return is_file('/proc/' . $pid . '/stat');
    }

    private static function dispatchBackgroundProcess(string $php, string $script, string $logPath): bool
    {
        $cwd = self::portalRoot();
        $shellCommand = sprintf(
            'cd %s && exec %s %s >> %s 2>&1',
            escapeshellarg($cwd),
            escapeshellarg($php),
            escapeshellarg($script),
            escapeshellarg($logPath)
        );
        $backgroundCommand = '/bin/bash -c ' . escapeshellarg($shellCommand . ' &');

        if (function_exists('proc_open') && !self::isFunctionDisabled('proc_open')) {
            $process = @proc_open(
                $backgroundCommand,
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ],
                $pipes,
                $cwd
            );
            if (is_resource($process)) {
                proc_close($process);

                return true;
            }
        }

        if (function_exists('exec') && !self::isFunctionDisabled('exec')) {
            exec($backgroundCommand);

            return true;
        }

        if (function_exists('shell_exec') && !self::isFunctionDisabled('shell_exec')) {
            shell_exec($backgroundCommand);

            return true;
        }

        return false;
    }

    private static function isFunctionDisabled(string $function): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return in_array($function, $disabled, true);
    }

    private static function logSpawn(string $message): void
    {
        $line = '[' . date('c') . '] ' . $message . PHP_EOL;
        @file_put_contents(self::jobsDir(true) . '/spawn.log', $line, FILE_APPEND);
    }

    private static function jobsDir(bool $create = false): string
    {
        $dir = rtrim(Config::storagePath(), '/\\') . '/assign-jobs';
        if ($create && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    private static function workerLockPath(): string
    {
        return self::jobsDir(true) . '/worker.lock';
    }

    private static function portalRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function workerScriptPath(): string
    {
        return self::portalRoot() . '/scripts/run-material-image-assign-worker.php';
    }

    private static function phpBinary(): string
    {
        $configured = Config::get('PORTAL_PHP_CLI_BIN');
        if ($configured !== null && trim($configured) !== '') {
            return trim($configured);
        }

        $candidates = [];
        if (defined('PHP_BINARY')) {
            $binary = (string) PHP_BINARY;
            if (str_contains($binary, 'php-fpm')) {
                $candidates[] = preg_replace('#php-fpm#', 'php', $binary) ?: '';
                $candidates[] = dirname($binary) . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            } elseif (str_contains($binary, 'php')) {
                $candidates[] = $binary;
            }
        }

        foreach (['8.5', '8.4', '8.3', '8.2', ''] as $suffix) {
            $candidates[] = $suffix === '' ? '/usr/bin/php' : '/usr/bin/php' . $suffix;
        }
        $candidates[] = 'php';

        foreach (array_unique(array_filter($candidates)) as $candidate) {
            if (str_contains($candidate, 'php-fpm')) {
                continue;
            }
            if ($candidate === 'php' || @is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'php';
    }
}
