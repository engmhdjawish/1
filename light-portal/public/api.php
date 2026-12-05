<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use LightPortal\CatalogService;
use LightPortal\StatusService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'catalog'));

try {
    if ($action === 'status') {
        echo json_encode(StatusService::snapshot(), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'catalog' || $action === '') {
        $query = $_GET;
        unset($query['action']);
        $catalog = CatalogService::catalogFromRequest($query);
        echo json_encode($catalog, JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'unknown action'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
        'products' => [],
        'apiError' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
