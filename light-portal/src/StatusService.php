<?php

declare(strict_types=1);

namespace LightPortal;

final class StatusService
{
    /** @return array{amine_ok: bool, main_portal_ok: bool|null, catalog_only: true, mode: string, message: string} */
    public static function snapshot(): array
    {
        $amine = AmineClient::health();
        $amineOk = (bool) ($amine['ok'] ?? false);

        $mainUrl = trim((string) light_config('main_portal_url', ''));
        $mainOk = null;
        if ($mainUrl !== '') {
            $mainOk = self::probeUrl($mainUrl);
        }

        $mode = 'catalog_only';
        if (!$amineOk) {
            $message = 'الأمين غير متاح حالياً — تعذر تحديث الأسعار والكميات.';
        } elseif ($mainOk === false) {
            $message = 'وضع محلي: لا اتصال بالبورتال الرئيسي — تصفح واختيار فقط.';
        } else {
            $message = 'كتالوج المعرض — تصفح واختيار للمنتجات (بدون طلب عبر الموقع).';
        }

        return [
            'amine_ok' => $amineOk,
            'main_portal_ok' => $mainOk,
            'catalog_only' => true,
            'mode' => $mode,
            'message' => $message,
        ];
    }

    private static function probeUrl(string $url): bool
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return $status > 0 && $status < 500;
    }
}
