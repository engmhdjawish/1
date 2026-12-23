<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Database;
use PDO;

final class PriceCheckerBranchService
{
    public const PRICE_BOTH = 'both';
    public const PRICE_SYP = 'syp';
    public const PRICE_USD = 'usd';

    /** @var list<array<string, mixed>>|null */
    private static ?array $cache = null;

    /** @var array<string, mixed>|null */
    private static ?array $active = null;

    private static bool $resolved = false;

    public static function clearCache(): void
    {
        self::$cache = null;
        self::$active = null;
        self::$resolved = false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            $rows = Database::pdo()->query(
                'SELECT id::text AS id, slug, name_ar, price_display, store_guids, allowed_ips, sort_order, enabled
                 FROM price_checker_branches
                 ORDER BY sort_order ASC, name_ar ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            self::$cache = [];

            return self::$cache;
        }

        $branches = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $branches[] = self::normalizeRow($row);
        }
        self::$cache = $branches;

        return self::$cache;
    }

    /** @return list<array<string, mixed>> */
    public static function enabled(): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (array $branch): bool => !empty($branch['enabled'])
        ));
    }

    /**
     * Resolve the kiosk branch for this request.
     * A shop IP binds to its branch. A globally allowed preview IP may open ?branch=.
     *
     * @param list<string> $globalAllowedIps
     * @return array<string, mixed>|null
     */
    public static function resolveForRequest(array $globalAllowedIps, ?string $ip = null): ?array
    {
        if (self::$resolved) {
            return self::$active;
        }
        self::$resolved = true;

        $enabled = self::enabled();
        if ($enabled === []) {
            self::$active = null;

            return null;
        }

        $ip = trim($ip ?? PriceCheckerService::clientIp());
        $requested = strtolower(trim((string) ($_GET['branch'] ?? '')));
        $byIp = $ip !== '' ? self::findByIp($ip) : null;
        if ($byIp !== null) {
            self::$active = $byIp;

            return self::$active;
        }

        $globallyAllowed = $ip !== '' && in_array($ip, $globalAllowedIps, true);
        if ($globallyAllowed && $requested !== '') {
            $picked = self::findBySlug($requested);
            if ($picked !== null) {
                self::$active = $picked;

                return self::$active;
            }
        }

        if ($globallyAllowed) {
            self::$active = $enabled[0];

            return self::$active;
        }

        self::$active = null;

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function active(): ?array
    {
        return self::$active;
    }

    /** @return list<string> */
    public static function activeStoreGuids(): array
    {
        $branch = self::$active;
        if (!is_array($branch)) {
            return [];
        }
        $guids = $branch['store_guids'] ?? [];

        return is_array($guids) ? array_values(array_map('strval', $guids)) : [];
    }

    public static function activePriceDisplay(): string
    {
        $branch = self::$active;
        if (!is_array($branch)) {
            return self::PRICE_BOTH;
        }

        return self::normalizePriceDisplay($branch['price_display'] ?? self::PRICE_BOTH);
    }

    public static function ipBelongsToEnabledBranch(string $ip): bool
    {
        return self::findByIp($ip) !== null;
    }

    /** @return list<string> */
    public static function allBranchIps(): array
    {
        $ips = [];
        foreach (self::enabled() as $branch) {
            foreach (self::ipList((string) ($branch['allowed_ips'] ?? '')) as $ip) {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @param list<array<string, mixed>> $branches
     */
    public static function saveAll(array $branches): void
    {
        $normalized = [];
        $seenSlugs = [];
        $seenIps = [];
        foreach (array_values($branches) as $index => $row) {
            if (!is_array($row) || !empty($row['delete'])) {
                continue;
            }
            $branch = self::normalizeInput($row, $index);
            $baseSlug = $branch['slug'];
            $suffix = 2;
            while (isset($seenSlugs[$branch['slug']])) {
                $branch['slug'] = substr($baseSlug, 0, 36) . '-' . $suffix;
                $suffix++;
            }
            $seenSlugs[$branch['slug']] = true;
            foreach ($branch['ip_list'] as $ip) {
                if (isset($seenIps[$ip])) {
                    throw new \RuntimeException('عنوان IP ' . $ip . ' مربوط بأكثر من فرع.');
                }
                $seenIps[$ip] = true;
            }
            $normalized[] = $branch;
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM price_checker_branches');
            $stmt = $pdo->prepare(
                'INSERT INTO price_checker_branches (
                    id, slug, name_ar, price_display, store_guids, allowed_ips, sort_order, enabled, updated_at
                 ) VALUES (
                    :id, :slug, :name_ar, :price_display, CAST(:store_guids AS jsonb), :allowed_ips, :sort_order, :enabled, NOW()
                 )'
            );
            foreach ($normalized as $index => $branch) {
                $stmt->execute([
                    'id' => $branch['id'],
                    'slug' => $branch['slug'],
                    'name_ar' => $branch['name_ar'],
                    'price_display' => $branch['price_display'],
                    'store_guids' => json_encode($branch['store_guids'], JSON_UNESCAPED_UNICODE) ?: '[]',
                    'allowed_ips' => $branch['allowed_ips'],
                    'sort_order' => $index,
                    'enabled' => $branch['enabled'] ? 'true' : 'false',
                ]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        self::clearCache();
    }

    public static function normalizePriceDisplay(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, [self::PRICE_SYP, self::PRICE_USD, self::PRICE_BOTH], true)
            ? $value
            : self::PRICE_BOTH;
    }

    /** @return array<string, mixed>|null */
    private static function findByIp(string $ip): ?array
    {
        foreach (self::enabled() as $branch) {
            if (in_array($ip, $branch['ip_list'], true)) {
                return $branch;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function findBySlug(string $slug): ?array
    {
        foreach (self::enabled() as $branch) {
            if ((string) $branch['slug'] === $slug) {
                return $branch;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function normalizeRow(array $row): array
    {
        $storeGuids = self::decodeGuidList($row['store_guids'] ?? []);
        $ips = (string) ($row['allowed_ips'] ?? '');

        return [
            'id' => (string) ($row['id'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'name_ar' => (string) ($row['name_ar'] ?? ''),
            'price_display' => self::normalizePriceDisplay($row['price_display'] ?? self::PRICE_BOTH),
            'store_guids' => $storeGuids,
            'allowed_ips' => $ips,
            'ip_list' => self::ipList($ips),
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'enabled' => filter_var($row['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function normalizeInput(array $row, int $index): array
    {
        $name = trim((string) ($row['name_ar'] ?? $row['name'] ?? ''));
        if ($name === '') {
            $name = 'فرع ' . ($index + 1);
        }
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 120);
        } else {
            $name = substr($name, 0, 120);
        }

        $slug = strtolower(trim((string) ($row['slug'] ?? '')));
        if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug)) {
            $slug = 'branch-' . ($index + 1);
        }

        $id = trim((string) ($row['id'] ?? ''));
        if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            $id = self::uuid();
        }

        $ips = self::normalizeIpText((string) ($row['allowed_ips'] ?? ''));

        return [
            'id' => $id,
            'slug' => $slug,
            'name_ar' => $name,
            'price_display' => self::normalizePriceDisplay($row['price_display'] ?? self::PRICE_BOTH),
            'store_guids' => self::decodeGuidList($row['store_guids'] ?? []),
            'allowed_ips' => $ips,
            'ip_list' => self::ipList($ips),
            'enabled' => array_key_exists('enabled', $row) && filter_var($row['enabled'], FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** @return list<string> */
    private static function decodeGuidList(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : (preg_split('/[\s,]+/', $raw) ?: []);
        }
        if (!is_array($raw)) {
            return [];
        }
        $guids = [];
        foreach ($raw as $guid) {
            $guid = trim((string) $guid);
            if ($guid !== '' && preg_match('/^[0-9a-f-]{36}$/i', $guid)) {
                $guids[] = strtolower($guid);
            }
        }

        return array_values(array_unique($guids));
    }

    /** @return list<string> */
    private static function ipList(string $text): array
    {
        $ips = [];
        foreach (preg_split('/[\s,;]+/', $text) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part !== '' && filter_var($part, FILTER_VALIDATE_IP)) {
                $ips[] = $part;
            }
        }

        return array_values(array_unique($ips));
    }

    private static function normalizeIpText(string $text): string
    {
        return implode("\n", self::ipList($text));
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
