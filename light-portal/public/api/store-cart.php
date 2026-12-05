<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use LightPortal\CartService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

CartService::boot();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    echo json_encode(CartService::state(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'طريقة غير مدعومة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
$input = is_array($json) ? $json : $_POST;
$action = trim((string) ($input['action'] ?? ''));
if ($action === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'الإجراء مطلوب.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$result = CartService::dispatch($action, $input);
http_response_code(($result['ok'] ?? false) ? 200 : 422);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
