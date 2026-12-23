<?php

declare(strict_types=1);

/**
 * Applies incremental portal SQL migrations (docs/portal-migrations + standalone files).
 *
 * Usage:
 *   php scripts/run-migrations.php
 *   php scripts/run-migrations.php --list
 */

$base = dirname(__DIR__);
define('PORTAL_NO_SESSION', true);
require $base . '/bootstrap.php';

use Portal\Config;
use Portal\Database;

$configuredDocs = Config::get('PORTAL_REPO_DOCS_PATH', '') ?? '';
// Prefer docs bundled into the publish tree (publish.sh syncs them), then configured
// PORTAL_REPO_DOCS_PATH, then repo-relative ../docs for local checkouts.
$docsCandidates = [
    $base . '/docs',
];
if (is_string($configuredDocs) && trim($configuredDocs) !== '') {
    $docsCandidates[] = trim($configuredDocs);
}
$docsCandidates[] = $base . '/../docs';

$docs = null;
foreach ($docsCandidates as $candidate) {
    if (!preg_match('/^[A-Za-z]:[\/\\\\]/', $candidate) && !str_starts_with($candidate, '/') && !str_starts_with($candidate, '\\\\')) {
        $candidate = $base . '/' . ltrim($candidate, '/\\');
    }
    $resolved = realpath($candidate) ?: $candidate;
    if (is_dir($resolved . '/portal-migrations')) {
        $docs = $resolved;
        break;
    }
}
if ($docs === null) {
    $fallback = $docsCandidates[0] ?? ($base . '/../docs');
    if (!preg_match('/^[A-Za-z]:[\/\\\\]/', $fallback) && !str_starts_with($fallback, '/') && !str_starts_with($fallback, '\\\\')) {
        $fallback = $base . '/' . ltrim($fallback, '/\\');
    }
    $docs = realpath($fallback) ?: $fallback;
}

$migrationDir = $docs . '/portal-migrations';
$standalone = [
    $docs . '/portal-migration-order-item-edits.sql',
    $docs . '/portal-migration-special-offers.sql',
];

$ordered = [
    '001-site-media-assets.sql',
    '002-company-about-settings.sql',
    '002-material-image-sync-queue.sql',
    '003-material-images-local.sql',
    '003-ensure-content-permissions.sql',
    '004-material-image-sync-fingerprint.sql',
    '004-ensure-accounting-permissions.sql',
    '005-visitor-logs.sql',
    '006-notifications.sql',
    '007-notification-guests-audience.sql',
    '008-push-subscriptions.sql',
    '009-web-sessions-tracking.sql',
    '010-sessions-permission.sql',
    '011-portal-presence.sql',
    '007-staff-roles-reorganization.sql',
    '012-material-image-zip-jobs.sql',
    '013-orders-visitor-session.sql',
    '014-offer-per-material-discount.sql',
    '016-drop-material-card-templates.sql',
    '017-price-checker.sql',
    '018-price-checker-slideshow-filters.sql',
    '019-notification-reference.sql',
    '020-notification-dismissed.sql',
    '021-home-shop-blocks.sql',
    '022-store-seasons.sql',
    '023-home-layout.sql',
    '024-order-duplicate-guard.sql',
    '025-customer-shop-address.sql',
    '026-unavailable-prices.sql',
    '027-share-link-short-codes.sql',
    '028-catalog-filter-views.sql',
    '029-short-link-targets.sql',
    '030-store-staff-images-view.sql',
    '031-offer-qty-caps-and-analytics.sql',
    '032-material-image-assign-jobs.sql',
    '033-price-checker-branches.sql',
];

$files = [];
$seen = [];
foreach ($ordered as $name) {
    $path = $migrationDir . '/' . $name;
    if (is_file($path)) {
        $files[] = $path;
        $seen[$name] = true;
    }
}
// Safety net: numbered SQL files on disk but missing from $ordered still get applied
// (sorted) so a forgotten registry line cannot silently skip a migration like 031.
if (is_dir($migrationDir)) {
    $extras = [];
    foreach (scandir($migrationDir) ?: [] as $name) {
        if (!is_string($name) || !preg_match('/^\d{3}-.+\.sql$/', $name) || isset($seen[$name])) {
            continue;
        }
        $path = $migrationDir . '/' . $name;
        if (is_file($path)) {
            $extras[] = $path;
        }
    }
    sort($extras, SORT_STRING);
    foreach ($extras as $path) {
        $files[] = $path;
        fwrite(STDERR, 'تحذير: ترحيل غير مسجّل في القائمة سيُطبَّق: ' . basename($path) . "\n");
    }
}
foreach ($standalone as $path) {
    if (is_file($path)) {
        $files[] = $path;
    }
}

if ($argc > 1 && in_array($argv[1], ['--list', '-l'], true)) {
    foreach ($files as $file) {
        echo basename($file), PHP_EOL;
    }
    exit(0);
}

$host = Config::get('PORTAL_DB_HOST', '127.0.0.1');
$port = Config::get('PORTAL_DB_PORT', '5432');
$name = Config::get('PORTAL_DB_NAME', 'portal_db');
$user = Config::get('PORTAL_DB_USER', 'portal');
$password = Config::get('PORTAL_DB_PASSWORD', 'portal');
$psqlBin = Config::get('PORTAL_PSQL_BIN', 'psql') ?? 'psql';

$pdo = Database::pdo();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS portal_schema_migrations (
        filename VARCHAR(255) PRIMARY KEY,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
    )'
);

$appliedStmt = $pdo->prepare('SELECT 1 FROM portal_schema_migrations WHERE filename = :f LIMIT 1');
$insertStmt = $pdo->prepare('INSERT INTO portal_schema_migrations (filename) VALUES (:f) ON CONFLICT DO NOTHING');

putenv('PGPASSWORD=' . $password);
putenv('PGCLIENTENCODING=UTF8');
$psqlBase = sprintf(
    '%s -h %s -p %s -U %s -d %s',
    escapeshellarg($psqlBin),
    escapeshellarg($host),
    escapeshellarg($port),
    escapeshellarg($user),
    escapeshellarg($name)
);

$ran = 0;
$skipped = 0;

foreach ($files as $file) {
    $filename = basename($file);
    $appliedStmt->execute(['f' => $filename]);
    if ($appliedStmt->fetchColumn()) {
        echo "تخطي (مطبّق مسبقاً): $filename\n";
        $skipped++;
        continue;
    }

    echo "تطبيق: $filename ...\n";
    passthru("$psqlBase -f " . escapeshellarg($file), $code);
    if ($code !== 0) {
        fwrite(STDERR, "فشل تطبيق: $filename (رمز $code)\n");
        exit($code);
    }

    $insertStmt->execute(['f' => $filename]);
    $ran++;
}

echo "انتهى — طُبِّق $ran ملفاً، تُخطّى $skipped.\n";
exit(0);
