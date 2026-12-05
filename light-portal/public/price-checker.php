<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/views/helpers.php';

use LightPortal\PriceCheckerService;

$self = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'price-checker.php'));
$action = trim((string) ($_GET['action'] ?? ''));

if ($action !== '') {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}

$config = PriceCheckerService::config();

if ($action === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!(bool) ($config['enabled'] ?? true)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $barcode = trim((string) ($_GET['barcode'] ?? ''));
    if ($barcode === '') {
        http_response_code(400);
        echo json_encode(['error' => 'barcode_required'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $material = PriceCheckerService::lookupBarcode($barcode);
        if ($material === null) {
            http_response_code(404);
            echo json_encode(['error' => 'not_found', 'barcode' => $barcode], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode($material, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => 'api_error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'warmup') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        PriceCheckerService::warmConnection();
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    } catch (Throwable) {
        echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'slideshow') {
    header('Content-Type: application/json; charset=utf-8');
    $forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
    $excludeRaw = trim((string) ($_GET['exclude'] ?? ''));
    $excludeGuids = $excludeRaw !== ''
        ? array_values(array_filter(array_map('trim', explode(',', $excludeRaw))))
        : [];

    echo json_encode([
        'items' => PriceCheckerService::slideshowItems($forceRefresh, $excludeGuids),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'store-quantities') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!(bool) ($config['enabled'] ?? true)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $guid = trim((string) ($_GET['guid'] ?? ''));
    if ($guid === '') {
        http_response_code(400);
        echo json_encode(['error' => 'guid_required'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        echo json_encode([
            'items' => PriceCheckerService::storeQuantities($guid),
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => 'api_error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'search') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!(bool) ($config['enabled'] ?? true)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q === '') {
        echo json_encode(['items' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        echo json_encode([
            'items' => PriceCheckerService::searchMaterials($q, 12),
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => 'api_error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if ($action === 'lookup-guid') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!(bool) ($config['enabled'] ?? true)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $guid = trim((string) ($_GET['guid'] ?? ''));
    if ($guid === '') {
        http_response_code(400);
        echo json_encode(['error' => 'guid_required'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $material = PriceCheckerService::lookupByGuid($guid);
        if ($material === null) {
            http_response_code(404);
            echo json_encode(['error' => 'not_found'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode($material, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => 'api_error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (!(bool) ($config['enabled'] ?? true)) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html dir="rtl" lang="ar"><body style="font-family:sans-serif;text-align:center;padding:4rem">';
    echo '<h1>غير متاح</h1><p>فاحص الأسعار معطّل في الإعدادات.</p></body></html>';
    exit;
}

$siteName = PriceCheckerService::siteName();
$pageTitle = (string) $config['page_title_ar'];
$logoUrl = '';
$displaySec = (int) $config['display_seconds'];
$errorSec = (int) $config['error_display_seconds'];
$promoInterval = (int) $config['slideshow_interval_ms'];
$promoShowPrice = (bool) $config['slideshow_show_price'];
$slideshowEnabled = (bool) $config['slideshow_enabled'];
$showProductImage = (bool) ($config['show_product_image'] ?? true);
$catalogUrl = 'store.php';
$settingsUrl = 'price-checker-settings.php';

require dirname(__DIR__) . '/views/price-checker-kiosk.php';
