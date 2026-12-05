<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use LightPortal\PricePreference;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET') {
    $currency = PricePreference::current();
    echo json_encode([
        'ok' => true,
        'currency' => $currency,
        'price_mode' => $currency,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
$input = is_array($json) ? $json : $_POST;
$currency = strtolower(trim((string) ($input['currency'] ?? '')));
if ($currency !== PricePreference::SYP && $currency !== PricePreference::USD) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'message' => 'عملة غير صالحة'], JSON_UNESCAPED_UNICODE);
    exit;
}

$current = PricePreference::set($currency);
echo json_encode([
    'ok' => true,
    'currency' => $current,
    'price_mode' => $current,
], JSON_UNESCAPED_UNICODE);
