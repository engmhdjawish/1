<?php

declare(strict_types=1);

/**
 * Background worker for material image assign / reassign jobs.
 *
 * Usage: php scripts/run-material-image-assign-worker.php
 */

$base = dirname(__DIR__);
$logDir = $base . '/storage/assign-jobs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$logPath = $logDir . '/worker.log';
@file_put_contents($logPath, '[' . date('c') . '] worker invoked' . PHP_EOL, FILE_APPEND);

define('PORTAL_NO_SESSION', true);

if (function_exists('proc_nice')) {
    @proc_nice(10);
}

@set_time_limit(0);

try {
    require $base . '/bootstrap.php';
} catch (Throwable $exception) {
    @file_put_contents(
        $logPath,
        '[' . date('c') . '] bootstrap failed: ' . $exception->getMessage() . PHP_EOL,
        FILE_APPEND
    );
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

use Portal\Services\MaterialImageAssignJobService;

$log = static function (string $message) use ($logPath): void {
    @file_put_contents($logPath, '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND);
};

try {
    $log('worker bootstrap ok');
    MaterialImageAssignJobService::runWorker();
    $log('worker finished (remaining=' . MaterialImageAssignJobService::countQueuedOrRunning() . ')');
} catch (Throwable $exception) {
    $log('worker failed: ' . $exception->getMessage());
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
