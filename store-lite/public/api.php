<?php

declare(strict_types=1);

/**
 * Thin Amine proxy for Store Lite — no database.
 * Keeps API credentials on the server; browser talks only to this file.
 */

header('Cache-Control: no-store');

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    jsonError(500, 'انسخ store-lite/config.example.php إلى store-lite/config.php وعدّل بيانات Amine.');
}

/** @var array<string, mixed> $config */
$config = require $configPath;
$base = rtrim((string) ($config['amine_api_base_url'] ?? ''), '/');
$user = (string) ($config['amine_api_username'] ?? '');
$pass = (string) ($config['amine_api_password'] ?? '');
if ($base === '' || $user === '' || $pass === '') {
    jsonError(500, 'إعدادات Amine غير مكتملة في config.php.');
}

$action = trim((string) ($_GET['action'] ?? 'materials'));

try {
    if ($action === 'meta') {
        jsonOk([
            'siteName' => (string) ($config['site_name'] ?? 'متجر محلي'),
            'pageSize' => (int) ($config['page_size'] ?? 24),
            'lite' => true,
            'ordersEnabled' => false,
        ]);
    }

    if ($action === 'materials') {
        $query = $_GET;
        unset($query['action']);
        if (!isset($query['pageSize'])) {
            $query['pageSize'] = (string) ((int) ($config['page_size'] ?? 24));
        }
        if (!isset($query['includeResultFilters'])) {
            $query['includeResultFilters'] = 'true';
        }
        if (!isset($query['includeTotalCount'])) {
            $query['includeTotalCount'] = 'true';
        }
        $data = amineGet($base, $user, $pass, '/api/materials', $query);
        jsonOk($data);
    }

    if ($action === 'material') {
        $guid = trim((string) ($_GET['guid'] ?? ''));
        if ($guid === '') {
            jsonError(400, 'guid مطلوب.');
        }
        $data = amineGet($base, $user, $pass, '/api/materials/' . rawurlencode($guid), []);
        jsonOk($data);
    }

    if ($action === 'image') {
        $guid = trim((string) ($_GET['guid'] ?? ''));
        if ($guid === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $guid)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'bad guid';
            exit;
        }
        $kind = (($_GET['thumb'] ?? '1') === '0') ? 'file' : 'thumbnail';
        streamAmineBinary($base, $user, $pass, '/api/material-images/' . rawurlencode($guid) . '/' . $kind);
        exit;
    }

    jsonError(400, 'إجراء غير معروف: ' . $action);
} catch (Throwable $e) {
    jsonError(502, $e->getMessage());
}

/** @param array<string, scalar|null> $query @return array<string, mixed> */
function amineGet(string $base, string $user, string $pass, string $path, array $query): array
{
    $token = accessToken($base, $user, $pass);
    $url = $base . $path;
    $parts = [];
    foreach ($query as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $parts[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
    }
    if ($parts !== []) {
        $url .= '?' . implode('&', $parts);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    if ($body === false) {
        throw new RuntimeException($error !== '' ? $error : 'فشل الاتصال بـ Amine API');
    }
    if ($status === 401) {
        clearToken();
        $token = accessToken($base, $user, $pass, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Amine API أعاد HTTP ' . $status);
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('استجابة Amine غير صالحة.');
    }

    return $decoded;
}

function streamAmineBinary(string $base, string $user, string $pass, string $path): void
{
    $token = accessToken($base, $user, $pass);
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: */*',
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    if ($body === false || $status < 200 || $status >= 300) {
        http_response_code($status > 0 ? $status : 502);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'image unavailable';
        return;
    }
    header('Content-Type: ' . ($contentType !== '' ? $contentType : 'image/jpeg'));
    header('Cache-Control: public, max-age=3600');
    echo $body;
}

function accessToken(string $base, string $user, string $pass, bool $force = false): string
{
    $cache = tokenPath();
    if (!$force && is_file($cache)) {
        $cached = json_decode((string) file_get_contents($cache), true);
        if (is_array($cached)
            && !empty($cached['access_token'])
            && (int) ($cached['expires_at'] ?? 0) > time() + 60
        ) {
            return (string) $cached['access_token'];
        }
    }

    $ch = curl_init($base . '/api/auth/login');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['userName' => $user, 'password' => $pass], JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false || $status !== 200) {
        throw new RuntimeException('فشل تسجيل الدخول إلى Amine API. تحقق من config.php والمنفذ.');
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data) || empty($data['accessToken'])) {
        throw new RuntimeException('استجابة تسجيل الدخول غير صالحة.');
    }
    $expiresAt = strtotime((string) ($data['accessTokenExpiresAt'] ?? '+25 minutes')) ?: (time() + 1500);
    file_put_contents($cache, json_encode([
        'access_token' => $data['accessToken'],
        'expires_at' => $expiresAt,
    ], JSON_PRETTY_PRINT));

    return (string) $data['accessToken'];
}

function tokenPath(): string
{
    return sys_get_temp_dir() . '/jawish-store-lite-token.json';
}

function clearToken(): void
{
    $path = tokenPath();
    if (is_file($path)) {
        @unlink($path);
    }
}

/** @param array<string, mixed> $data */
function jsonOk(array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}
