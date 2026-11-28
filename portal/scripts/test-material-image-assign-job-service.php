<?php

declare(strict_types=1);

/**
 * Smoke checks for MaterialImageAssignJobService (no Amine required).
 *
 * Usage: php scripts/test-material-image-assign-job-service.php
 */

$base = dirname(__DIR__);
define('PORTAL_NO_SESSION', true);
require $base . '/bootstrap.php';

use Portal\Services\MaterialImageAssignJobService;

$failed = 0;
$assert = static function (string $label, bool $ok) use (&$failed): void {
    if ($ok) {
        echo "OK  $label\n";
        return;
    }
    $failed++;
    echo "FAIL $label\n";
};

MaterialImageAssignJobService::ensureTable();
$assert('ensureTable runs', true);

$empty = MaterialImageAssignJobService::enqueue('assign', [
    'source_file_name' => '',
    'material_guids' => ['11111111-1111-1111-1111-111111111111'],
], null);
$assert('rejects empty source', ($empty['ok'] ?? true) === false);

$noMaterials = MaterialImageAssignJobService::enqueue('assign', [
    'source_file_name' => 'staging.jpg',
    'material_guids' => [],
], null);
$assert('rejects empty materials', ($noMaterials['ok'] ?? true) === false);

$badMode = MaterialImageAssignJobService::enqueue('nope', [
    'source_file_name' => 'staging.jpg',
    'material_guids' => ['11111111-1111-1111-1111-111111111111'],
], null);
$assert('rejects bad mode', ($badMode['ok'] ?? true) === false);

$missing = MaterialImageAssignJobService::getStatus('00000000-0000-0000-0000-000000000000', null);
$assert('missing job status', ($missing['ok'] ?? true) === false);

$assert('countQueuedOrRunning is int', is_int(MaterialImageAssignJobService::countQueuedOrRunning()));

exit($failed > 0 ? 1 : 0);
