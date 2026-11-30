<?php

declare(strict_types=1);

namespace LightPortal;

final class ImageService
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public static function resolveLocalPath(string $imageGuid): ?string
    {
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || !preg_match('/^[0-9a-f-]{36}$/', $imageGuid)) {
            return null;
        }

        $dir = self::imagesDir();
        foreach (self::EXTENSIONS as $ext) {
            $path = $dir . DIRECTORY_SEPARATOR . $imageGuid . '.' . $ext;
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        // بعض النسخ تحفظ الملف بالـ GUID فقط بدون امتداد معروف مسبقاً
        $matches = glob($dir . DIRECTORY_SEPARATOR . $imageGuid . '.*') ?: [];
        foreach ($matches as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function ensureLocal(string $imageGuid): ?string
    {
        $local = self::resolveLocalPath($imageGuid);
        if ($local !== null) {
            return $local;
        }

        if (!(bool) light_config('image_on_demand_pull', true)) {
            return null;
        }

        return self::pullFromAmine($imageGuid);
    }

    private static function pullFromAmine(string $imageGuid): ?string
    {
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '') {
            return null;
        }

        try {
            $binary = AmineClient::getBinary('/api/material-images/' . rawurlencode($imageGuid) . '/file', [], 90);
        } catch (\Throwable) {
            return null;
        }
        if (!$binary['ok'] || !is_string($binary['body'] ?? null) || $binary['body'] === '') {
            return null;
        }

        $ext = self::extensionFromContentType((string) ($binary['contentType'] ?? ''));
        $dir = self::imagesDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $imageGuid . '.' . $ext;
        if (file_put_contents($path, $binary['body']) === false) {
            return null;
        }

        return $path;
    }

    private static function imagesDir(): string
    {
        $configured = trim((string) light_config('material_images_dir', ''));
        if ($configured !== '') {
            if (!is_dir($configured)) {
                @mkdir($configured, 0775, true);
            }

            return rtrim($configured, '/\\');
        }

        $fallback = light_storage_path('material-images');
        if (!is_dir($fallback)) {
            mkdir($fallback, 0775, true);
        }

        return $fallback;
    }

    private static function extensionFromContentType(string $contentType): string
    {
        $contentType = strtolower($contentType);
        if (str_contains($contentType, 'png')) {
            return 'png';
        }
        if (str_contains($contentType, 'webp')) {
            return 'webp';
        }
        if (str_contains($contentType, 'gif')) {
            return 'gif';
        }

        return 'jpg';
    }
}
