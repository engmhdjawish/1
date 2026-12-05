<?php

declare(strict_types=1);

namespace LightPortal;

final class AmineClient
{
    private const TOKEN_FILE = 'amine-api-token.json';

    /** @param array<string, scalar|null> $query */
    public static function buildQueryString(array $query): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $keyString = (string) $key;
            $valueString = is_scalar($value) ? (string) $value : '';
            if ($valueString === '') {
                continue;
            }
            if (self::isCsvGuidList($valueString)) {
                $encoded = [];
                foreach (preg_split('/\s*,\s*/', $valueString) ?: [] as $guid) {
                    $guid = trim((string) $guid);
                    if ($guid !== '') {
                        $encoded[] = rawurlencode($guid);
                    }
                }
                if ($encoded !== []) {
                    $parts[] = rawurlencode($keyString) . '=' . implode(',', $encoded);
                }
                continue;
            }
            $parts[] = rawurlencode($keyString) . '=' . rawurlencode($valueString);
        }

        return implode('&', $parts);
    }

    /** @param array<string, scalar|null> $query */
    public static function get(string $path, array $query = [], int $timeoutSeconds = 45): array
    {
        return self::request('GET', $path, null, $query, $timeoutSeconds);
    }

    /** @param array<string, scalar|null> $query */
    public static function getBinary(string $path, array $query = [], int $timeoutSeconds = 60): array
    {
        $base = rtrim((string) light_config('amine_api_base_url', 'http://127.0.0.1:5000'), '/');
        $url = $base . $path;
        if ($query !== []) {
            $url .= '?' . self::buildQueryString($query);
        }

        $token = self::accessToken();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: */*',
                'Authorization: Bearer ' . $token,
            ],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => max(15, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
        }
        if ($status === 401) {
            self::clearToken();
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
            'contentType' => $contentType !== '' ? $contentType : 'application/octet-stream',
        ];
    }

    public static function health(int $timeoutSeconds = 4): array
    {
        $base = rtrim((string) light_config('amine_api_base_url', 'http://127.0.0.1:5000'), '/');
        $ch = curl_init($base . '/api/health');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => max(2, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($response === false || $status < 200 || $status >= 300) {
            return ['ok' => false, 'status' => $status, 'error' => curl_error($ch) ?: 'Amine غير متاح'];
        }

        return ['ok' => true, 'status' => $status];
    }

    /** @param array<string, scalar|null> $query */
    private static function request(string $method, string $path, ?string $body, array $query, int $timeoutSeconds): array
    {
        $base = rtrim((string) light_config('amine_api_base_url', 'http://127.0.0.1:5000'), '/');
        $url = $base . $path;
        if ($query !== []) {
            $url .= '?' . self::buildQueryString($query);
        }

        $token = self::accessToken();
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => max(15, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($response === false) {
            return ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API', 'data' => null];
        }
        if ($status === 401) {
            self::clearToken();
        }
        $decoded = json_decode($response, true);

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'data' => $decoded,
            'error' => is_array($decoded) ? (string) ($decoded['message'] ?? '') : '',
        ];
    }

    private static function accessToken(): string
    {
        $cached = self::readTokenCache();
        if ($cached !== null && ($cached['expires_at'] ?? 0) > time() + 60) {
            return (string) $cached['access_token'];
        }
        if ($cached !== null && !empty($cached['refresh_token'])) {
            $refreshed = self::refreshToken((string) $cached['refresh_token']);
            if ($refreshed !== null) {
                return $refreshed;
            }
        }

        return self::login();
    }

    private static function login(): string
    {
        $base = rtrim((string) light_config('amine_api_base_url', 'http://127.0.0.1:5000'), '/');
        $user = (string) light_config('amine_api_username', '');
        $pass = (string) light_config('amine_api_password', '');
        $ch = curl_init($base . '/api/auth/login');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['userName' => $user, 'password' => $pass], JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($status !== 200 || $response === false) {
            throw new \RuntimeException('فشل تسجيل دخول حساب خدمة API. تحقق من amine_api_* في config.php');
        }
        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['accessToken'])) {
            throw new \RuntimeException('استجابة دخول API غير صالحة');
        }
        self::writeTokenCache($data);

        return (string) $data['accessToken'];
    }

    private static function refreshToken(string $refreshToken): ?string
    {
        $base = rtrim((string) light_config('amine_api_base_url', 'http://127.0.0.1:5000'), '/');
        $ch = curl_init($base . '/api/auth/refresh');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['refreshToken' => $refreshToken], JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($status !== 200 || $response === false) {
            return null;
        }
        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['accessToken'])) {
            return null;
        }
        self::writeTokenCache($data);

        return (string) $data['accessToken'];
    }

    private static function tokenPath(): string
    {
        return light_storage_path(self::TOKEN_FILE);
    }

    private static function readTokenCache(): ?array
    {
        $path = self::tokenPath();
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $authResponse */
    private static function writeTokenCache(array $authResponse): void
    {
        $expiresAt = strtotime((string) ($authResponse['accessTokenExpiresAt'] ?? '+25 minutes'));
        file_put_contents(self::tokenPath(), json_encode([
            'access_token' => $authResponse['accessToken'],
            'refresh_token' => $authResponse['refreshToken'] ?? '',
            'expires_at' => $expiresAt ?: time() + 1500,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private static function clearToken(): void
    {
        $path = self::tokenPath();
        if (is_file($path)) {
            unlink($path);
        }
    }

    private static function isCsvGuidList(string $value): bool
    {
        if (!str_contains($value, ',')) {
            return false;
        }
        foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $part)) {
                return false;
            }
        }

        return true;
    }
}
