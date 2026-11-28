<?php

declare(strict_types=1);

namespace Portal\Support;

use Portal\Config;

/**
 * LAN-only Portal Lite (typically on the Amine Windows host).
 * Browse + prices + qty + cart + price checker; order submit is disabled.
 */
final class PortalLite
{
    public static function isEnabled(): bool
    {
        $raw = Config::get('PORTAL_LITE', '0');
        $value = strtolower(trim((string) $raw));

        return $value !== '' && !in_array($value, ['0', 'false', 'no', 'off'], true);
    }

    public static function orderBlockedMessage(): string
    {
        return 'نسخة محلية (Lite) — التصفح والسلة متاحان، ولا يمكن إرسال الطلبات.';
    }

    public static function bannerMessage(): string
    {
        return 'تعمل على الشبكة المحلية فقط. الأسعار والكميات من الأمين مباشرة، والسلة للمراجعة دون إرسال طلب.';
    }

    /**
     * @param array<string, mixed> $display
     * @return array<string, mixed>
     */
    public static function applyDisplayOptions(array $display): array
    {
        if (self::isEnabled()) {
            $display['allow_order'] = false;
        }

        return $display;
    }
}
