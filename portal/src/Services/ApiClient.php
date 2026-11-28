<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Config;

final class ApiClient
{
    private const TOKEN_FILE = 'amine-api-token.json';
    private const BASE_FILE = 'amine-api-base.json';
    private const BASE_STICKY_TTL = 45;

    private static ?string $runtimeBase = null;

    /**
     * Active Amine API base URL (public or LAN), with sticky preference after a successful probe.
     */
    public static function baseUrl(bool $forceProbe = false): string
    {
        if (!$forceProbe && self::$runtimeBase !== null && self::$runtimeBase !== '') {
            return self::$runtimeBase;
        }

        if (!$forceProbe) {
            $sticky = self::readStickyBase();
            if ($sticky !== null) {
                self::$runtimeBase = $sticky;

                return $sticky;
            }
        }

        $health = self::probeHealth($forceProbe);
        $base = rtrim((string) ($health['base_url'] ?? ''), '/');
        if ($base === '') {
            $candidates = self::candidateBaseUrls();
            $base = $candidates[0] ?? 'http://127.0.0.1:5000';
        }
        self::$runtimeBase = $base;

        return $base;
    }

    /**
     * Probe primary then LAN failover. Sticky on success.
     *
     * @return array{base_url: string, ok: bool, status: int, message: string, via: string}
     */
    public static function probeHealth(bool $force = false): array
    {
        $candidates = self::orderedBaseUrls(!$force);
        $errors = [];
        $lan = self::lanBaseUrl();

        foreach ($candidates as $base) {
            $result = self::probeBaseHealth($base);
            if ($result['ok']) {
                self::writeStickyBase($base);
                self::$runtimeBase = $base;
                $via = ($lan !== '' && strcasecmp($base, $lan) === 0) ? 'lan' : 'primary';
                $message = (string) $result['message'];
                if ($via === 'lan') {
                    $message = 'الاتصال عبر الشبكة المحلية يعمل.';
                }

                return [
                    'base_url' => $base,
                    'ok' => true,
                    'status' => (int) $result['status'],
                    'message' => $message,
                    'via' => $via,
                ];
            }
            $errors[] = $base . ' — ' . $result['message'];
        }

        $fallback = $candidates[0] ?? rtrim(Config::get('AMINE_API_BASE_URL', 'http://127.0.0.1:5000') ?? '', '/');

        return [
            'base_url' => $fallback,
            'ok' => false,
            'status' => 0,
            'message' => $errors !== []
                ? implode(' | ', $errors)
                : 'تعذر الاتصال بالـ API.',
            'via' => 'none',
        ];
    }

    public static function invalidateBaseSelection(): void
    {
        self::$runtimeBase = null;
        $path = self::basePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @return list<string>
     */
    public static function candidateBaseUrls(): array
    {
        $primary = rtrim((string) (Config::get('AMINE_API_BASE_URL', 'http://127.0.0.1:5000') ?? ''), '/');
        $lan = self::lanBaseUrl();
        $list = [];
        if ($primary !== '') {
            $list[] = $primary;
        }
        if ($lan !== '' && strcasecmp($lan, $primary) !== 0) {
            $list[] = $lan;
        }
        if ($list === []) {
            $list[] = 'http://127.0.0.1:5000';
        }

        return $list;
    }

    private static function lanBaseUrl(): string
    {
        return rtrim((string) (Config::get('AMINE_API_BASE_URL_LAN', '') ?? ''), '/');
    }

    /**
     * Prefer sticky base first, then remaining candidates.
     *
     * @return list<string>
     */
    private static function orderedBaseUrls(bool $preferSticky = true): array
    {
        $candidates = self::candidateBaseUrls();
        if (!$preferSticky) {
            return $candidates;
        }

        $sticky = self::readStickyBase(false);
        if ($sticky === null || $sticky === '') {
            return $candidates;
        }

        $ordered = [$sticky];
        foreach ($candidates as $base) {
            if (strcasecmp($base, $sticky) !== 0) {
                $ordered[] = $base;
            }
        }

        return $ordered;
    }

    /** @return array{ok: bool, status: int, message: string} */
    private static function probeBaseHealth(string $base): array
    {
        $url = rtrim($base, '/') . '/api/health';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($response === false) {
            return [
                'ok' => false,
                'status' => 0,
                'message' => $error !== '' ? $error : 'تعذر الاتصال بالـ API.',
            ];
        }

        if ($status >= 200 && $status < 300) {
            return [
                'ok' => true,
                'status' => $status,
                'message' => 'الاتصال بالـ API يعمل بشكل طبيعي.',
            ];
        }

        $bodyMessage = '';
        if (is_string($response) && $response !== '') {
            $decoded = json_decode($response, true);
            if (is_array($decoded)) {
                foreach (['message', 'title', 'detail'] as $field) {
                    $text = trim((string) ($decoded[$field] ?? ''));
                    if ($text !== '') {
                        $bodyMessage = $text;
                        break;
                    }
                }
            }
        }

        return [
            'ok' => false,
            'status' => $status,
            'message' => $bodyMessage !== '' ? $bodyMessage : ('رمز الاستجابة ' . $status),
        ];
    }

    private static function basePath(): string
    {
        $dir = Config::storagePath();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir . '/' . self::BASE_FILE;
    }

    private static function readStickyBase(bool $respectTtl = true): ?string
    {
        $path = self::basePath();
        if (!is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            return null;
        }

        $base = rtrim((string) ($data['base_url'] ?? ''), '/');
        if ($base === '') {
            return null;
        }

        $candidates = self::candidateBaseUrls();
        $allowed = false;
        foreach ($candidates as $candidate) {
            if (strcasecmp($candidate, $base) === 0) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return null;
        }

        if ($respectTtl) {
            $checkedAt = (int) ($data['checked_at'] ?? 0);
            if ($checkedAt + self::BASE_STICKY_TTL < time()) {
                return null;
            }
        }

        return $base;
    }

    private static function writeStickyBase(string $base): void
    {
        $base = rtrim($base, '/');
        if ($base === '') {
            return;
        }
        file_put_contents(self::basePath(), json_encode([
            'base_url' => $base,
            'checked_at' => time(),
        ], JSON_PRETTY_PRINT), LOCK_EX);
        self::$runtimeBase = $base;
    }

    private static function clearStickyIf(string $failedBase): void
    {
        $failedBase = rtrim($failedBase, '/');
        $sticky = self::readStickyBase(false);
        if ($sticky !== null && strcasecmp($sticky, $failedBase) === 0) {
            self::invalidateBaseSelection();
        } elseif (self::$runtimeBase !== null && strcasecmp(self::$runtimeBase, $failedBase) === 0) {
            self::$runtimeBase = null;
        }
    }

    /**
     * Build a query string without turning CSV GUID lists into a single unparsable value.
     *
     * PHP http_build_query() encodes commas as %2C. Some API hosts / proxies then fail to
     * decode before splitting, so storeGuids=a,b becomes one invalid token and StoreGuids
     * parses empty — falling back to total material.Qty (warehouse leak).
     *
     * @param array<string, scalar|null> $query
     */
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
                $encodedGuids = [];
                foreach (preg_split('/\s*,\s*/', $valueString) ?: [] as $guid) {
                    $guid = trim((string) $guid);
                    if ($guid === '') {
                        continue;
                    }
                    $encodedGuids[] = rawurlencode($guid);
                }
                if ($encodedGuids === []) {
                    continue;
                }
                $parts[] = rawurlencode($keyString) . '=' . implode(',', $encodedGuids);
                continue;
            }

            $parts[] = rawurlencode($keyString) . '=' . rawurlencode($valueString);
        }

        return implode('&', $parts);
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

    public static function delete(string $path): array
    {
        return self::request('DELETE', $path);
    }

    public static function get(string $path, array $query = [], int $timeoutSeconds = 60): array
    {
        return self::request('GET', $path, null, $query, $timeoutSeconds);
    }

    /** Preload API auth token so the first user-facing request is faster. */
    public static function ensureToken(): void
    {
        self::accessToken();
    }

    /**
     * @param list<array{key: string, path: string, query?: array<string, scalar|null>}> $requests
     * @return array<string, array{ok: bool, status: int, data: mixed, error?: string}>
     */
    public static function getMany(array $requests, int $timeoutSeconds = 25): array
    {
        if ($requests === []) {
            return [];
        }

        $token = self::accessToken();
        $bases = self::orderedBaseUrls();
        $results = [];
        $connectionFailures = 0;

        foreach ($bases as $baseIndex => $base) {
            $multi = curl_multi_init();
            if ($multi === false) {
                return [];
            }

            /** @var array<string, \CurlHandle> $handles */
            $handles = [];

            foreach ($requests as $request) {
                $key = trim((string) ($request['key'] ?? ''));
                $path = (string) ($request['path'] ?? '');
                if ($key === '' || $path === '') {
                    continue;
                }

                $query = is_array($request['query'] ?? null) ? $request['query'] : [];
                $url = $base . $path;
                if ($query !== []) {
                    $url .= '?' . self::buildQueryString($query);
                }

                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => [
                        'Accept: application/json',
                        'Authorization: Bearer ' . $token,
                    ],
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => max(10, $timeoutSeconds),
                    CURLOPT_SSL_VERIFYPEER => false,
                ]);
                curl_multi_add_handle($multi, $ch);
                $handles[$key] = $ch;
            }

            $running = null;
            do {
                $status = curl_multi_exec($multi, $running);
                if ($running > 0) {
                    curl_multi_select($multi, 1.0);
                }
            } while ($running > 0 && $status === CURLM_OK);

            $batch = [];
            $batchConnectionFailures = 0;
            foreach ($handles as $key => $ch) {
                $response = curl_multi_getcontent($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                curl_multi_remove_handle($multi, $ch);

                if ($response === false || $status === 0) {
                    ++$batchConnectionFailures;
                    $batch[$key] = [
                        'ok' => false,
                        'status' => 0,
                        'data' => null,
                        'error' => $error !== '' ? $error : 'فشل الاتصال بالـ API',
                    ];
                    continue;
                }

                $decoded = json_decode($response, true);
                if ($status === 401) {
                    self::clearToken();
                }

                $batch[$key] = [
                    'ok' => $status >= 200 && $status < 300,
                    'status' => $status,
                    'data' => $decoded,
                    'error' => is_array($decoded) ? (string) ($decoded['message'] ?? '') : '',
                ];
            }

            curl_multi_close($multi);

            $results = $batch;
            $connectionFailures = $batchConnectionFailures;
            if ($connectionFailures === 0 || $baseIndex >= count($bases) - 1) {
                if ($connectionFailures === 0) {
                    self::writeStickyBase($base);
                }
                break;
            }

            self::clearStickyIf($base);
        }

        return $results;
    }

    public static function postJson(string $path, array $body = [], int $timeoutSeconds = 60): array
    {
        return self::request('POST', $path, json_encode($body, JSON_UNESCAPED_UNICODE), [], $timeoutSeconds);
    }

    public static function putJson(string $path, array $body = []): array
    {
        return self::request('PUT', $path, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, string> $fields
     * @param list<array{name?: string, path?: string, mime?: string, filename?: string}> $files
     */
    public static function postMultipart(string $path, array $fields, array $files): array
    {
        $token = self::accessToken();

        $postFields = $fields;
        foreach ($files as $file) {
            $fieldName = (string) ($file['name'] ?? 'Files');
            $filePath = (string) ($file['path'] ?? '');
            if ($filePath === '' || !is_file($filePath)) {
                return ['ok' => false, 'status' => 0, 'error' => 'ملف الرفع غير موجود على الخادم.'];
            }
            $postFields[$fieldName] = new \CURLFile(
                $filePath,
                (string) ($file['mime'] ?? 'application/octet-stream'),
                (string) ($file['filename'] ?? basename($filePath))
            );
        }

        $last = ['ok' => false, 'status' => 0, 'error' => 'فشل الاتصال بالـ API'];
        foreach (self::orderedBaseUrls() as $base) {
            $ch = curl_init($base . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Authorization: Bearer ' . $token,
                ],
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            if ($response === false || $status === 0) {
                self::clearStickyIf($base);
                $last = ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
                continue;
            }

            self::writeStickyBase($base);
            $decoded = json_decode($response, true);
            if ($status === 401) {
                self::clearToken();
            }

            return [
                'ok' => $status >= 200 && $status < 300,
                'status' => $status,
                'data' => is_array($decoded) ? $decoded : null,
                'raw' => $response,
                'error' => is_array($decoded) ? (string) ($decoded['message'] ?? '') : '',
            ];
        }

        return $last;
    }

    public static function getBinary(string $path, array $query = []): array
    {
        $querySuffix = $query !== [] ? ('?' . self::buildQueryString($query)) : '';
        $token = self::accessToken();
        $headers = [
            'Accept: */*',
            'Authorization: Bearer ' . $token,
        ];

        $last = ['ok' => false, 'status' => 0, 'error' => 'فشل الاتصال بالـ API'];
        foreach (self::orderedBaseUrls() as $base) {
            $ch = curl_init($base . $path . $querySuffix);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $error = curl_error($ch);
            if ($body === false || $status === 0) {
                self::clearStickyIf($base);
                $last = ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
                continue;
            }
            self::writeStickyBase($base);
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

        return $last;
    }

    /**
     * Download a binary API response to a local file (disk buffer, not PHP memory).
     *
     * @param array<string, scalar|null> $query
     * @return array{ok: bool, status: int, contentType?: string, error?: string}
     */
    public static function downloadToFile(string $path, array $query, string $targetPath, int $timeoutSeconds = 600): array
    {
        $querySuffix = $query !== [] ? ('?' . self::buildQueryString($query)) : '';
        $token = self::accessToken();
        $headers = [
            'Accept: */*',
            'Authorization: Bearer ' . $token,
        ];

        $last = ['ok' => false, 'status' => 0, 'error' => 'فشل الاتصال بالـ API'];
        foreach (self::orderedBaseUrls() as $base) {
            $responseHeaders = [];
            $handle = fopen($targetPath, 'wb');
            if ($handle === false) {
                return ['ok' => false, 'status' => 0, 'error' => 'تعذر إنشاء ملف التحميل المؤقت.'];
            }

            $ch = curl_init($base . $path . $querySuffix);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $handle,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => max(30, $timeoutSeconds),
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                    $length = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $name = strtolower(trim($parts[0]));
                        $value = trim($parts[1]);
                        if ($name !== '') {
                            $responseHeaders[$name] = $value;
                        }
                    }

                    return $length;
                },
            ]);

            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            fclose($handle);
            unset($ch);

            if ($ok === false || $status === 0) {
                self::clearStickyIf($base);
                @unlink($targetPath);
                $last = ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
                continue;
            }
            self::writeStickyBase($base);
            if ($status === 401) {
                self::clearToken();
            }

            return [
                'ok' => $status >= 200 && $status < 300,
                'status' => $status,
                'contentType' => (string) ($responseHeaders['content-type'] ?? 'application/octet-stream'),
                'error' => $status >= 400 ? 'رمز الاستجابة ' . $status : '',
            ];
        }

        return $last;
    }

    /**
     * Stream a binary API response directly to the client without buffering in PHP memory.
     *
     * @param array<string, scalar|null> $query
     * @return array{ok: bool, status: int, error?: string}
     */
    public static function streamGet(string $path, array $query = [], int $timeoutSeconds = 600): array
    {
        // Pick a reachable base before streaming (cannot safely failover mid-stream).
        $base = self::baseUrl(true);
        $url = $base . $path;
        if ($query !== []) {
            $url .= '?' . self::buildQueryString($query);
        }

        $token = self::accessToken();
        $headers = [
            'Accept: */*',
            'Authorization: Bearer ' . $token,
        ];

        $responseHeaders = [];
        $forwardedHeaders = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(30, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders, &$forwardedHeaders): int {
                $length = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    if ($name !== '') {
                        $responseHeaders[$name] = $value;
                    }
                    if (!$forwardedHeaders && !headers_sent()) {
                        if ($name === 'content-type' || $name === 'content-disposition' || $name === 'content-length') {
                            header($name . ': ' . $value, false);
                            if ($name === 'content-disposition') {
                                $forwardedHeaders = true;
                            }
                        }
                        if ($name === 'content-type' && str_starts_with(strtolower($value), 'application/zip')) {
                            $forwardedHeaders = true;
                        }
                    }
                } elseif (str_starts_with($headerLine, 'HTTP/')) {
                    if (preg_match('/\s(\d{3})\s/', $headerLine, $matches) === 1 && !headers_sent()) {
                        http_response_code((int) $matches[1]);
                    }
                }

                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk): int {
                echo $chunk;

                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if ($ok === false) {
            self::clearStickyIf($base);

            return ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
        }
        if ($status === 401) {
            self::clearToken();
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'contentType' => (string) ($responseHeaders['content-type'] ?? 'application/octet-stream'),
            'contentDisposition' => (string) ($responseHeaders['content-disposition'] ?? ''),
        ];
    }

    private static function request(string $method, string $path, ?string $body = null, array $query = [], int $timeoutSeconds = 60): array
    {
        $querySuffix = $query !== [] ? ('?' . self::buildQueryString($query)) : '';
        $token = self::accessToken();
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $last = ['ok' => false, 'status' => 0, 'error' => 'فشل الاتصال بالـ API'];
        foreach (self::orderedBaseUrls() as $base) {
            $ch = curl_init($base . $path . $querySuffix);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => max(15, $timeoutSeconds),
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            if ($response === false || $status === 0) {
                self::clearStickyIf($base);
                $last = ['ok' => false, 'status' => 0, 'error' => $error ?: 'فشل الاتصال بالـ API'];
                continue;
            }

            self::writeStickyBase($base);
            $decoded = json_decode($response, true);
            if ($status === 401) {
                self::clearToken();
            }

            return [
                'ok' => $status >= 200 && $status < 300,
                'status' => $status,
                'data' => $decoded,
                'raw' => $response,
            ];
        }

        return $last;
    }

    private static function accessToken(): string
    {
        $cached = self::readTokenCache();
        if ($cached !== null && ($cached['expires_at'] ?? 0) > time() + 60) {
            return $cached['access_token'];
        }

        if ($cached !== null && !empty($cached['refresh_token'])) {
            $refreshed = self::refreshToken($cached['refresh_token']);
            if ($refreshed !== null) {
                return $refreshed;
            }
        }

        return self::login();
    }

    private static function login(): string
    {
        $user = Config::get('AMINE_API_USERNAME', '');
        $pass = Config::get('AMINE_API_PASSWORD', '');
        $payload = json_encode(['userName' => $user, 'password' => $pass]);
        $lastError = 'فشل تسجيل دخول حساب خدمة API. تحقق من AMINE_API_* في .env';

        foreach (self::orderedBaseUrls() as $base) {
            $ch = curl_init($base . '/api/auth/login');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            if ($response === false || $status === 0) {
                self::clearStickyIf($base);
                $lastError = $error !== '' ? $error : $lastError;
                continue;
            }
            if ($status !== 200) {
                $lastError = 'فشل تسجيل دخول حساب خدمة API (HTTP ' . $status . '). تحقق من AMINE_API_* في .env';
                // Auth rejection is not a routing issue — do not try the other base as a different host
                // for wrong credentials; still try LAN if this was a dead public IP with a weird proxy code.
                if ($status >= 500 || $status === 404) {
                    self::clearStickyIf($base);
                    continue;
                }
                throw new \RuntimeException($lastError);
            }

            $data = json_decode($response, true);
            if (!is_array($data) || empty($data['accessToken'])) {
                throw new \RuntimeException($lastError);
            }
            self::writeStickyBase($base);
            self::writeTokenCache($data);

            return (string) $data['accessToken'];
        }

        throw new \RuntimeException($lastError);
    }

    private static function refreshToken(string $refreshToken): ?string
    {
        $payload = json_encode(['refreshToken' => $refreshToken]);
        foreach (self::orderedBaseUrls() as $base) {
            $ch = curl_init($base . '/api/auth/refresh');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($response === false || $status === 0) {
                self::clearStickyIf($base);
                continue;
            }
            if ($status !== 200) {
                return null;
            }

            $data = json_decode($response, true);
            if (!is_array($data)) {
                return null;
            }
            self::writeStickyBase($base);
            self::writeTokenCache($data);

            return $data['accessToken'] ?? null;
        }

        return null;
    }

    private static function tokenPath(): string
    {
        $dir = Config::storagePath();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir . '/' . self::TOKEN_FILE;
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
        $expiresAt = strtotime($authResponse['accessTokenExpiresAt'] ?? '+25 minutes');
        file_put_contents(self::tokenPath(), json_encode([
            'access_token' => $authResponse['accessToken'],
            'refresh_token' => $authResponse['refreshToken'] ?? '',
            'expires_at' => $expiresAt ?: time() + 1500,
        ], JSON_PRETTY_PRINT));
    }

    public static function invalidateToken(): void
    {
        self::clearToken();
        self::invalidateBaseSelection();
    }

    private static function clearToken(): void
    {
        $path = self::tokenPath();
        if (is_file($path)) {
            unlink($path);
        }
    }
}
