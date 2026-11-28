<?php

declare(strict_types=1);

namespace Portal\Services;

use Portal\Support\ArabicGdText;
use Portal\Config;
use Portal\Database;
use Throwable;

final class MaterialImageStorageService
{
    private const MAX_BYTES = 10_485_760; // 10 MB
    private const THUMB_MAX = 300;

    /** @var list<string> */
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** @var list<string> */
    private const LISTABLE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    private static bool $settingsReady = false;

    /** @var array<string, list<string>> */
    private static array $fileNameByGuid = [];

    /** @var array{unavailable: bool, message: string}|null */
    private static ?array $lastEnsureFailure = null;

    public static function ensureSettings(): void
    {
        if (self::$settingsReady) {
            return;
        }

        $stmt = Database::pdo()->prepare(
            'INSERT INTO company_settings (key, value_ar)
             VALUES (:key, :value_ar)
             ON CONFLICT (key) DO NOTHING'
        );
        foreach (['material_images_dir', 'material_thumbnails_dir'] as $key) {
            $stmt->execute(['key' => $key, 'value_ar' => '']);
        }

        self::$settingsReady = true;
    }

    /**
     * Ensure PHP and portal temp directories exist for uploads.
     *
     * @return array{configured: string, active: string, exists: bool, writable: bool, created: bool}
     */
    public static function ensurePhpUploadTempDir(): array
    {
        $configured = trim((string) ini_get('upload_tmp_dir'));
        $candidates = [];
        if ($configured !== '') {
            $candidates[] = $configured;
        }
        $candidates[] = rtrim(Config::storagePath(), '/\\') . DIRECTORY_SEPARATOR . 'php-upload-tmp';

        $created = false;
        $active = '';
        foreach ($candidates as $path) {
            if (!is_dir($path)) {
                if (@mkdir($path, 0775, true) && is_dir($path)) {
                    $created = true;
                }
            }
            if (is_dir($path) && is_writable($path)) {
                $active = $path;
                break;
            }
        }

        if ($active === '') {
            $active = $configured !== '' ? $configured : $candidates[count($candidates) - 1];
        }

        return [
            'configured' => $configured !== '' ? $configured : $active,
            'active' => $active,
            'exists' => is_dir($active),
            'writable' => is_dir($active) && is_writable($active),
            'created' => $created,
        ];
    }

    public static function writableTempDir(): string
    {
        $status = self::ensurePhpUploadTempDir();
        if ($status['writable']) {
            return $status['active'];
        }

        $fallback = sys_get_temp_dir();
        if (is_dir($fallback) && is_writable($fallback)) {
            return $fallback;
        }

        return $status['active'];
    }

    /** @return array{images_dir: string, thumbnails_dir: string} */
    public static function settings(): array
    {
        self::ensureSettings();
        $map = PortalSettingsService::companySettings();

        return [
            'images_dir' => self::resolveDirectory((string) ($map['material_images_dir'] ?? ''), 'material-images'),
            'thumbnails_dir' => self::resolveDirectory((string) ($map['material_thumbnails_dir'] ?? ''), 'material-images/thumbnails'),
        ];
    }

    /** @param array{material_images_dir?: string, material_thumbnails_dir?: string} $values */
    public static function saveSettings(array $values, ?string $updatedByUserId): void
    {
        $current = PortalSettingsService::companySettings();
        PortalSettingsService::saveCompanySettings([
            'company_name' => (string) ($current['company_name'] ?? ''),
            'company_phone' => (string) ($current['company_phone'] ?? ''),
            'company_mobile' => (string) ($current['company_mobile'] ?? ''),
            'company_whatsapp' => (string) ($current['company_whatsapp'] ?? ''),
            'company_email' => (string) ($current['company_email'] ?? ''),
            'company_address' => (string) ($current['company_address'] ?? ''),
            'company_logo' => (string) ($current['company_logo'] ?? ''),
            'about_us_title_ar' => (string) ($current['about_us_title_ar'] ?? ''),
            'about_us_ar' => (string) ($current['about_us_ar'] ?? ''),
            'material_images_dir' => trim((string) ($values['material_images_dir'] ?? '')),
            'material_thumbnails_dir' => trim((string) ($values['material_thumbnails_dir'] ?? '')),
        ], $updatedByUserId);
    }

    /**
     * @param array<string, mixed> $file single $_FILES entry
     * @return array{ok: bool, message: string, file_name?: string, replaced?: bool, local_path?: string}
     */
    public static function uploadSingleFromBinary(string $binary, string $originalName, ?string $uploadedByUserId = null): array
    {
        $settings = self::settings();
        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return ['ok' => false, 'message' => 'تعذر إنشاء مجلدات التخزين.'];
        }

        $size = strlen($binary);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            return ['ok' => false, 'message' => 'الحجم يجب أن يكون أقل من 10 ميجابايت.'];
        }

        $tmpPath = tempnam(self::writableTempDir(), 'miu_');
        if ($tmpPath === false) {
            return ['ok' => false, 'message' => 'تعذر إنشاء ملف مؤقت على الخادم.'];
        }

        if (@file_put_contents($tmpPath, $binary) === false) {
            @unlink($tmpPath);

            return ['ok' => false, 'message' => 'تعذر كتابة الملف المؤقت على الخادم.'];
        }

        $result = self::uploadOneFromTempPath(
            $tmpPath,
            $originalName,
            $size,
            $settings['images_dir'],
            $settings['thumbnails_dir'],
            false
        );
        if (!($result['ok'] ?? false)) {
            return $result;
        }

        return self::finalizeUploadedFile($result, $settings, $uploadedByUserId);
    }

    public static function uploadSingle(array $file, ?string $uploadedByUserId = null): array
    {
        $settings = self::settings();
        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return ['ok' => false, 'message' => 'تعذر إنشاء مجلدات التخزين.'];
        }

        $result = self::uploadOne($file, $settings['images_dir'], $settings['thumbnails_dir']);
        if (!($result['ok'] ?? false)) {
            return $result;
        }

        return self::finalizeUploadedFile($result, $settings, $uploadedByUserId);
    }

    /**
     * @param array{ok: bool, message: string, file_name?: string, replaced?: bool, renamed?: bool, requested_name?: string} $result
     * @param array{images_dir: string, thumbnails_dir: string} $settings
     * @return array{ok: bool, message: string, file_name?: string, replaced?: bool, renamed?: bool, requested_name?: string, local_path?: string}
     */
    private static function finalizeUploadedFile(array $result, array $settings, ?string $uploadedByUserId): array
    {
        $fileName = (string) ($result['file_name'] ?? '');
        $localPath = self::safeJoin($settings['images_dir'], $fileName) ?? '';
        $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);
        $alreadyExists = (bool) ($result['already_exists'] ?? false);

        try {
            MaterialImageSyncService::enqueue($fileName, $localPath, $thumbPath, $uploadedByUserId);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message' => 'تم حفظ الصورة محلياً لكن تعذر إضافتها لطابور المزامنة: ' . $exception->getMessage(),
                'file_name' => $fileName,
                'replaced' => (bool) ($result['replaced'] ?? false),
                'local_path' => $localPath,
            ];
        }

        if ($alreadyExists) {
            return [
                'ok' => true,
                'message' => 'الصورة موجودة مسبقاً بنفس المحتوى («' . $fileName . '») — لم تُنشأ نسخة مكررة على الأمين.',
                'file_name' => $fileName,
                'replaced' => false,
                'renamed' => (bool) ($result['renamed'] ?? false),
                'requested_name' => (string) ($result['requested_name'] ?? $fileName),
                'local_path' => $localPath,
                'already_exists' => true,
            ];
        }

        return [
            'ok' => true,
            'message' => ($result['renamed'] ?? false)
                ? ('تم حفظ الصورة باسم «' . $fileName . '» (تعارض الاسم) وإضافتها لطابور مزامنة الأمين.')
                : 'تم حفظ الصورة على الموقع وإضافتها لطابور مزامنة الأمين.',
            'file_name' => $fileName,
            'replaced' => false,
            'renamed' => (bool) ($result['renamed'] ?? false),
            'requested_name' => (string) ($result['requested_name'] ?? $fileName),
            'local_path' => $localPath,
        ];
    }

    /**
     * @param list<array<string, mixed>> $files from $_FILES['files']
     * @return array{ok: bool, message: string, uploaded: list<string>, replaced: list<string>, failed: list<string>}
     */
    public static function uploadMany(array $files, ?string $uploadedByUserId = null): array
    {
        $settings = self::settings();
        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return [
                'ok' => false,
                'message' => 'تعذر إنشاء مجلدات تخزين صور المواد. راجع المسارات في الإعدادات.',
                'uploaded' => [],
                'replaced' => [],
                'failed' => [],
            ];
        }

        $uploaded = [];
        $replaced = [];
        $failed = [];

        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }

            $result = self::uploadOne($file, $settings['images_dir'], $settings['thumbnails_dir']);
            if (!$result['ok']) {
                $failed[] = ((string) ($file['name'] ?? 'file')) . ': ' . $result['message'];
                continue;
            }

            $fileName = (string) ($result['file_name'] ?? '');
            $localPath = self::safeJoin($settings['images_dir'], $fileName) ?? '';
            $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);

            try {
                MaterialImageSyncService::enqueue($fileName, $localPath, $thumbPath, $uploadedByUserId);
            } catch (Throwable $exception) {
                $failed[] = $fileName . ': تعذر إضافة الصورة لطابور المزامنة: ' . $exception->getMessage();
                continue;
            }

            $uploaded[] = $fileName;
        }

        if ($uploaded === [] && $replaced === [] && $failed !== []) {
            return [
                'ok' => false,
                'message' => 'لم يُرفع أي ملف.',
                'uploaded' => [],
                'replaced' => [],
                'failed' => $failed,
            ];
        }

        $parts = [];
        if ($uploaded !== []) {
            $parts[] = count($uploaded) . ' ملف جديد';
        }
        if ($replaced !== []) {
            $parts[] = count($replaced) . ' ملف مستبدل';
        }
        if ($failed !== []) {
            $parts[] = count($failed) . ' فشل';
        }

        return [
            'ok' => true,
            'message' => 'تم الرفع: ' . implode('، ', $parts) . '.',
            'uploaded' => $uploaded,
            'replaced' => $replaced,
            'failed' => $failed,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function listLocalFiles(): array
    {
        $settings = self::settings();
        $dir = $settings['images_dir'];
        if (!is_dir($dir)) {
            return [];
        }

        $rows = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }
            if (!self::isListableFileName($entry)) {
                continue;
            }

            $thumbPath = self::findFileInDirectory($settings['thumbnails_dir'], $entry);
            $fullPreviewPath = self::findFileInDirectory($settings['images_dir'], $entry);
            $rows[] = [
                'file_name' => $entry,
                'local_path' => $path,
                'size_bytes' => filesize($path) ?: 0,
                'modified_at' => date('Y-m-d H:i:s', (int) filemtime($path)),
                'has_thumbnail' => $thumbPath !== null,
                'is_previewable' => $fullPreviewPath !== null,
                'preview_url' => self::publicUrl($entry, false),
                'preview_thumb_url' => self::publicUrl($entry, true),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['modified_at'], (string) $a['modified_at']));

        return $rows;
    }

    /**
     * Lightweight listing for orphan scan (no thumbnails/URLs).
     *
     * @return list<array{file_name: string, local_path: string}>
     */
    public static function listLocalImageEntriesForScan(): array
    {
        $settings = self::settings();
        $dir = $settings['images_dir'];
        if (!is_dir($dir)) {
            return [];
        }

        $rows = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }
            if (!self::isListableFileName($entry)) {
                continue;
            }
            $rows[] = [
                'file_name' => $entry,
                'local_path' => $path,
            ];
        }

        return $rows;
    }

    /**
     * @return array{ok: bool, message: string, file_name?: string}
     */
    public static function saveProcessedUpload(string $tmpPath, string $originalName = 'linked.jpg'): ?string
    {
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return null;
        }

        $mime = self::detectMime($tmpPath);
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        $settings = self::settings();
        $directory = $settings['images_dir'] . DIRECTORY_SEPARATOR . '_processed';
        if (!self::ensureDirectory($directory)) {
            return null;
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            $extension = 'jpg';
        }

        $dest = $directory . DIRECTORY_SEPARATOR . ('proc_' . bin2hex(random_bytes(8)) . '.' . $extension);
        if (is_uploaded_file($tmpPath)) {
            if (!@move_uploaded_file($tmpPath, $dest)) {
                return null;
            }
        } elseif (!@copy($tmpPath, $dest)) {
            return null;
        }

        return $dest;
    }

    public static function renderImageWithDetailsBanner(string $sourcePath, string $line1, string $line2): ?string
    {
        if (!is_file($sourcePath) || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            return null;
        }

        $font = self::resolveDetailsFontPath();
        if ($font === null) {
            return null;
        }

        $line1 = self::normalizeProductBannerLine($line1);
        $line2 = trim($line2);
        if ($line1 === '' && $line2 === '') {
            return null;
        }

        $image = self::loadGdImage($sourcePath);
        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= 0 || $height <= 0) {

            return null;
        }

        $titleSize = (float) max(17, min(28, (int) floor($width / 26)));
        $codeSize = (float) max(13, min(20, round($titleSize * 0.78)));
        $subtitleSize = (float) max(13, min(18, (int) floor($width / 34)));
        $paddingX = (int) max(18, min(30, (int) floor($width / 32)));
        $paddingY = (int) max(16, min(22, (int) floor($width / 40)));
        $lineGap = (int) max(6, min(10, (int) round($subtitleSize * 0.45)));
        $productParts = $line1 !== '' ? self::splitProductBannerLine($line1) : null;
        $branding = self::detailsBannerBranding();
        $brandNameSize = (float) max(13, min(22, $subtitleSize * 0.95));
        $brandPhoneSize = (float) max(12, min(19, $subtitleSize * 0.86));
        $brandBlockWidth = self::detailsBannerBrandColumnWidth($font, $brandNameSize, $brandPhoneSize, $branding, $width);
        $brandColumnRight = $paddingX + $brandBlockWidth;
        $contentLeft = $brandBlockWidth > 0 ? $brandColumnRight + 20 : $paddingX;
        $contentRight = $width - $paddingX;
        $contentWidth = max(120, $contentRight - $contentLeft);
        $brandNameLines = self::detailsBannerBrandNameLines($font, $brandNameSize, $branding, $brandBlockWidth);
        $titleLineStep = (int) round($titleSize * 1.22);
        $subtitleLineStep = (int) round($subtitleSize * 1.2);
        $codeFrameWidth = 0;
        if ($productParts !== null && $productParts['code'] !== '') {
            $codeFrameWidth = self::bannerFramedTextWidth($font, $codeSize, $productParts['code'], false);
        }

        $nameLines = [];
        if ($productParts !== null) {
            $nameWrapWidth = max(
                80,
                (int) round($contentWidth - $codeFrameWidth - ($codeFrameWidth > 0 ? 12 : 0))
            );
            $nameLines = self::wrapTtfTextLines(
                $font,
                $titleSize,
                $productParts['name'],
                $nameWrapWidth
            );
            if ($nameLines === []) {
                $nameLines = [$productParts['name']];
            }
        }

        $titleLineCount = $productParts !== null
            ? max(1, count($nameLines))
            : ($line1 !== '' ? count(self::wrapTtfTextLines($font, $titleSize, $line1, $contentWidth)) : 0);
        $subtitleLines = $line2 !== '' ? [$line2] : [];

        $brandBlockHeight = self::detailsBannerBrandBlockHeight($branding, $brandNameSize, $brandPhoneSize, $brandNameLines);
        $contentBlockHeight = 0;
        if ($titleLineCount > 0) {
            $contentBlockHeight += $titleLineCount * $titleLineStep;
        }
        if ($subtitleLines !== []) {
            if ($contentBlockHeight > 0) {
                $contentBlockHeight += $lineGap;
            }
            $contentBlockHeight += count($subtitleLines) * $subtitleLineStep;
        }
        $innerBlockHeight = max($brandBlockHeight, $contentBlockHeight, (int) round($titleSize * 1.1));
        $bannerHeight = $paddingY * 2 + $innerBlockHeight;
        if ($bannerHeight <= 0) {

            return null;
        }

        $canvas = imagecreatetruecolor($width, $height + $bannerHeight);
        if ($canvas === false) {

            return null;
        }

        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

        self::fillDetailsBannerBackground($canvas, 0, $height, $width, $bannerHeight);
        self::drawDetailsBannerHairline($canvas, 0, $height, $width);

        $footerTop = $height;
        $innerTop = $footerTop + $paddingY;
        $brandStartY = $innerTop + (int) floor(max(0, $innerBlockHeight - $brandBlockHeight) / 2);
        $contentStartY = $innerTop + (int) floor(max(0, $innerBlockHeight - $contentBlockHeight) / 2);

        if ($brandBlockWidth > 0) {
            self::drawDetailsBannerColumnDivider(
                $canvas,
                $brandColumnRight + 9,
                $innerTop,
                $innerTop + $innerBlockHeight
            );
        }

        self::drawDetailsBannerBranding(
            $canvas,
            $font,
            $branding,
            $brandNameSize,
            $brandPhoneSize,
            $paddingX,
            $brandStartY,
            $brandBlockWidth,
            $brandNameLines
        );

        $contentRowTop = $contentStartY;
        $drewProduct = false;
        if ($productParts !== null) {
            foreach ($nameLines as $index => $nameLine) {
                $productBaseline = $contentRowTop + (int) $titleSize;
                $nameRight = $index === 0 && $codeFrameWidth > 0
                    ? $contentRight - $codeFrameWidth - 10
                    : $contentRight;
                self::drawBannerColoredTextRight(
                    $canvas,
                    $font,
                    $titleSize,
                    $nameLine,
                    $contentLeft,
                    $nameRight,
                    $productBaseline,
                    245,
                    245,
                    247,
                    true,
                    true
                );
                if ($index === 0 && $productParts['code'] !== '') {
                    self::drawBannerSoftBadgeRight(
                        $canvas,
                        $font,
                        $codeSize,
                        $productParts['code'],
                        $contentLeft,
                        $contentRight,
                        $productBaseline
                    );
                }
                $contentRowTop += $titleLineStep;
                $drewProduct = true;
            }
        } elseif ($line1 !== '') {
            $titleLines = self::wrapTtfTextLines($font, $titleSize, $line1, $contentWidth);
            foreach ($titleLines as $line) {
                $productBaseline = $contentRowTop + (int) $titleSize;
                self::drawBannerColoredTextRight(
                    $canvas,
                    $font,
                    $titleSize,
                    $line,
                    $contentLeft,
                    $contentRight,
                    $productBaseline,
                    245,
                    245,
                    247,
                    true,
                    true
                );
                $contentRowTop += $titleLineStep;
                $drewProduct = true;
            }
        }

        if ($subtitleLines !== []) {
            if ($drewProduct) {
                $contentRowTop += $lineGap;
            }
            foreach ($subtitleLines as $line) {
                $packBaseline = $contentRowTop + (int) $subtitleSize;
                self::drawPackagingBannerLine(
                    $canvas,
                    $font,
                    $subtitleSize,
                    $line,
                    $contentLeft,
                    $contentRight,
                    $packBaseline
                );
                $contentRowTop += $subtitleLineStep;
            }
        }

        $settings = self::settings();
        $directory = $settings['images_dir'] . DIRECTORY_SEPARATOR . '_processed';
        if (!self::ensureDirectory($directory)) {

            return null;
        }

        $dest = $directory . DIRECTORY_SEPARATOR . ('detail_' . bin2hex(random_bytes(8)) . '.jpg');
        $saved = imagejpeg($canvas, $dest, 92);

        return $saved ? $dest : null;
    }

    public static function normalizeProductBannerLine(string $line): string
    {
        $line = trim($line);
        if ($line === '') {
            return '';
        }

        $line = preg_replace('/\s*[—–−]\s*/u', ' - ', $line) ?? $line;
        $line = preg_replace('/\s+-\s+/u', ' - ', $line) ?? $line;

        return trim($line);
    }

    /** @return array{code: string, name: string}|null */
    public static function splitProductBannerLine(string $line): ?array
    {
        $line = self::normalizeProductBannerLine($line);
        if ($line === '' || !str_contains($line, ' - ')) {
            return null;
        }

        [$name, $code] = explode(' - ', $line, 2);
        $name = trim($name);
        $code = trim($code);
        if ($name === '' || $code === '') {
            return null;
        }

        return ['name' => $name, 'code' => $code];
    }

    /** @return array{name: string, phone: string} */
    public static function detailsBannerBranding(): array
    {
        $company = PortalSettingsService::companySettings();
        $name = trim((string) ($company['company_name'] ?? ''));
        if ($name === '') {
            $name = 'جاويش للتجارة';
        }

        $phone = trim((string) ($company['company_mobile'] ?? ''));
        if ($phone === '') {
            $phone = trim((string) ($company['company_phone'] ?? ''));
        }

        return [
            'name' => $name,
            'phone' => $phone,
        ];
    }

    /** @param array{name: string, phone: string} $branding */
    private static function detailsBannerBrandColumnWidth(
        string $font,
        float $brandNameSize,
        float $brandPhoneSize,
        array $branding,
        int $canvasWidth
    ): int {
        if ($branding['name'] === '' && $branding['phone'] === '') {
            return 0;
        }

        $phoneWidth = $branding['phone'] !== ''
            ? self::ttfLineWidth($font, $brandPhoneSize, $branding['phone'])
            : 0.0;
        $maxColumn = (int) max(120, round($canvasWidth * 0.4));
        $minForPhone = (int) ceil($phoneWidth) + 12;

        return min($maxColumn, max(120, $minForPhone));
    }

    /**
     * @param array{name: string, phone: string} $branding
     * @return list<string>
     */
    private static function detailsBannerBrandNameLines(
        string $font,
        float $brandNameSize,
        array $branding,
        int $brandColumnWidth
    ): array {
        if ($branding['name'] === '' || $brandColumnWidth <= 0) {
            return [];
        }

        $wrapWidth = max(72, $brandColumnWidth - 8);
        $lines = self::wrapTtfTextLines($font, $brandNameSize, $branding['name'], $wrapWidth);

        return $lines !== [] ? $lines : [$branding['name']];
    }

    /**
     * @param array{name: string, phone: string} $branding
     * @param list<string> $brandNameLines
     */
    private static function detailsBannerBrandBlockHeight(
        array $branding,
        float $brandNameSize,
        float $brandPhoneSize,
        array $brandNameLines
    ): int {
        if ($branding['name'] === '' && $branding['phone'] === '') {
            return 0;
        }

        $lineHeight = (int) round($brandNameSize * 1.2);
        $height = $brandNameLines !== []
            ? $lineHeight * count($brandNameLines)
            : ($branding['name'] !== '' ? (int) round($brandNameSize * 1.35) : 0);

        if ($branding['phone'] !== '') {
            if ($height > 0) {
                $height += (int) round($brandNameSize * 0.2);
            }
            $height += (int) round($brandPhoneSize * 1.35);
        }

        return $height;
    }

    /**
     * @param array{name: string, phone: string} $branding
     * @param list<string> $brandNameLines
     */
    private static function drawDetailsBannerBranding(
        \GdImage $canvas,
        string $font,
        array $branding,
        float $brandNameSize,
        float $brandPhoneSize,
        int $paddingLeft,
        int $baseY,
        int $brandColumnWidth,
        array $brandNameLines
    ): void {
        $baseline = $baseY + (int) $brandNameSize;
        $lineStep = (int) round($brandNameSize * 1.2);

        if ($brandNameLines !== []) {
            foreach ($brandNameLines as $nameLine) {
                self::drawBannerColoredText(
                    $canvas,
                    $font,
                    $brandNameSize,
                    $nameLine,
                    $paddingLeft,
                    $baseline,
                    232,
                    62,
                    72,
                    true,
                    true
                );
                $baseline += $lineStep;
            }
        } elseif ($branding['name'] !== '') {
            self::drawBannerColoredText(
                $canvas,
                $font,
                $brandNameSize,
                $branding['name'],
                $paddingLeft,
                $baseline,
                232,
                62,
                72,
                true,
                true
            );
            $baseline += $lineStep;
        }

        if ($branding['phone'] !== '') {
            if ($brandNameLines !== [] || $branding['name'] !== '') {
                $baseline += (int) round($brandNameSize * 0.15);
            }
            self::drawBannerColoredText(
                $canvas,
                $font,
                $brandPhoneSize,
                $branding['phone'],
                $paddingLeft,
                $baseline + (int) $brandPhoneSize,
                210,
                58,
                66,
                false,
                false
            );
        }
    }

    private static function bannerFramePaddingX(float $fontSize): int
    {
        return (int) max(6, round($fontSize * 0.34));
    }

    private static function bannerFramePaddingY(float $fontSize): int
    {
        return (int) max(3, round($fontSize * 0.18));
    }

    private static function bannerFramedTextWidth(string $font, float $fontSize, string $text, bool $shapeArabic): int
    {
        $drawText = $shapeArabic && ArabicGdText::containsArabic($text)
            ? ArabicGdText::shape($text)
            : $text;

        return self::ttfLineWidth($font, $fontSize, $drawText) + self::bannerFramePaddingX($fontSize) * 2;
    }

    private static function fillBannerRoundedRect(
        \GdImage $canvas,
        int $left,
        int $top,
        int $right,
        int $bottom,
        int $color
    ): void {
        if ($right <= $left || $bottom <= $top) {
            return;
        }

        $radius = (int) max(2, floor(($bottom - $top) / 2));
        imagefilledrectangle($canvas, $left + $radius, $top, $right - $radius, $bottom, $color);
        imagefilledellipse($canvas, $left + $radius, (int) floor(($top + $bottom) / 2), $radius * 2, $bottom - $top, $color);
        imagefilledellipse($canvas, $right - $radius, (int) floor(($top + $bottom) / 2), $radius * 2, $bottom - $top, $color);
    }

    private static function drawBannerSoftBadgeRight(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $text,
        int $minX,
        int $maxRightX,
        int $baselineY
    ): int {
        return self::drawBannerFramedTextRight(
            $canvas,
            $font,
            $fontSize,
            $text,
            $minX,
            $maxRightX,
            $baselineY,
            52,
            54,
            60,
            255,
            255,
            255,
            216,
            25,
            33,
            false,
            true
        );
    }

    private static function drawBannerFramedTextRight(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $text,
        int $minX,
        int $maxRightX,
        int $baselineY,
        int $fillRed,
        int $fillGreen,
        int $fillBlue,
        int $textRed,
        int $textGreen,
        int $textBlue,
        int $borderRed,
        int $borderGreen,
        int $borderBlue,
        bool $shapeArabic,
        bool $boldText = true
    ): int {
        $drawText = $shapeArabic && ArabicGdText::containsArabic($text)
            ? ArabicGdText::shape($text)
            : $text;
        if ($drawText === '') {
            return 0;
        }

        $textWidth = self::ttfLineWidth($font, $fontSize, $drawText);
        $padX = self::bannerFramePaddingX($fontSize);
        $padY = self::bannerFramePaddingY($fontSize);
        $frameWidth = $textWidth + $padX * 2;
        $frameHeight = (int) round($fontSize * 1.12) + $padY * 2;
        $frameRight = $maxRightX;
        $frameLeft = max($minX, $frameRight - $frameWidth);
        $frameTop = $baselineY - (int) round($fontSize * 0.82) - $padY;
        $frameBottom = $frameTop + $frameHeight;

        $fill = imagecolorallocate($canvas, $fillRed, $fillGreen, $fillBlue);
        $border = imagecolorallocate($canvas, $borderRed, $borderGreen, $borderBlue);
        self::fillBannerRoundedRect($canvas, $frameLeft, $frameTop, $frameRight, $frameBottom, $fill);
        if ($borderRed !== $fillRed || $borderGreen !== $fillGreen || $borderBlue !== $fillBlue) {
            imagerectangle($canvas, $frameLeft, $frameTop, $frameRight, $frameBottom, $border);
        }

        self::drawBannerColoredText(
            $canvas,
            $font,
            $fontSize,
            $text,
            $frameLeft + $padX,
            $baselineY,
            $textRed,
            $textGreen,
            $textBlue,
            $boldText,
            $shapeArabic
        );

        return $frameRight - $frameLeft;
    }

    private static function drawDetailsBannerHairline(\GdImage $canvas, int $x, int $y, int $width): void
    {
        $line = imagecolorallocate($canvas, 228, 62, 72);
        imageline($canvas, $x, $y, $x + $width - 1, $y, $line);
    }

    private static function drawDetailsBannerColumnDivider(\GdImage $canvas, int $x, int $topY, int $bottomY): void
    {
        $divider = imagecolorallocate($canvas, 70, 71, 76);
        imageline($canvas, $x, $topY, $x, $bottomY, $divider);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function bannerAccentRgb(): array
    {
        return [232, 62, 72];
    }

    private static function drawBannerTextLeft(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $text,
        int $x,
        int $baselineY,
        bool $bold,
        bool $shapeArabic
    ): void {
        self::drawBannerColoredText(
            $canvas,
            $font,
            $fontSize,
            $text,
            $x,
            $baselineY,
            $bold ? 255 : 220,
            $bold ? 255 : 220,
            $bold ? 255 : 220,
            $bold,
            $shapeArabic
        );
    }

    private static function drawBannerColoredText(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $text,
        int $x,
        int $baselineY,
        int $red,
        int $green,
        int $blue,
        bool $bold,
        bool $shapeArabic
    ): void {
        $drawText = $shapeArabic && ArabicGdText::containsArabic($text)
            ? ArabicGdText::shape($text)
            : $text;
        $color = imagecolorallocate($canvas, $red, $green, $blue);

        if ($bold) {
            imagettftext($canvas, (int) $fontSize, 0, $x + 1, $baselineY, $color, $font, $drawText);
        }
        imagettftext($canvas, (int) $fontSize, 0, $x, $baselineY, $color, $font, $drawText);
    }

    private static function drawBannerColoredTextRight(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $text,
        int $minX,
        int $maxRightX,
        int $baselineY,
        int $red,
        int $green,
        int $blue,
        bool $bold,
        bool $shapeArabic
    ): void {
        $drawText = $shapeArabic && ArabicGdText::containsArabic($text)
            ? ArabicGdText::shape($text)
            : $text;
        $textWidth = self::ttfLineWidth($font, $fontSize, $drawText);
        $x = max($minX, $maxRightX - $textWidth);
        $color = imagecolorallocate($canvas, $red, $green, $blue);

        if ($bold) {
            imagettftext($canvas, (int) $fontSize, 0, $x + 1, $baselineY, $color, $font, $drawText);
        }
        imagettftext($canvas, (int) $fontSize, 0, $x, $baselineY, $color, $font, $drawText);
    }

    private static function fillDetailsBannerBackground(\GdImage $canvas, int $x, int $y, int $width, int $height): void
    {
        $fill = imagecolorallocate($canvas, 38, 39, 43);
        imagefilledrectangle($canvas, $x, $y, $x + $width - 1, $y + $height - 1, $fill);
    }

    /** @return array{label: string, value: string}|null */
    private static function splitPackagingBannerLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }

        if (preg_match('/^(التعبئة\s*:\s*)(.*)$/u', $line, $matches) === 1) {
            $value = trim((string) ($matches[2] ?? ''));
            if ($value === '') {
                return null;
            }

            return [
                'label' => 'التعبئة',
                'value' => $value,
            ];
        }

        return null;
    }

    private static function drawPackagingBannerLine(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $line,
        int $minX,
        int $maxRightX,
        int $baselineY
    ): void {
        $parts = self::splitPackagingBannerLine($line);
        if ($parts === null) {
            self::drawBannerColoredTextRight(
                $canvas,
                $font,
                $fontSize,
                $line,
                $minX,
                $maxRightX,
                $baselineY,
                228,
                228,
                228,
                false,
                true
            );

            return;
        }

        $maxWidth = max(80, $maxRightX - $minX);
        $label = $parts['label'];
        $value = $parts['value'];
        $shapedLabel = ArabicGdText::shape($label);
        $shapedValue = ArabicGdText::shape($value);
        $labelWidth = self::ttfLineWidth($font, $fontSize, $shapedLabel);
        $valueWidth = self::ttfLineWidth($font, $fontSize, $shapedValue);
        $gap = 8;
        $lineWidth = $valueWidth + $gap + $labelWidth;

        if ($lineWidth > $maxWidth) {
            $availableForValue = max(40, $maxWidth - $labelWidth - $gap);
            $wrappedValue = self::wrapTtfTextLines($font, $fontSize, $value, $availableForValue);
            $shapedValue = ArabicGdText::shape($wrappedValue[0] ?? $value);
            $valueWidth = self::ttfLineWidth($font, $fontSize, $shapedValue);
            $lineWidth = $valueWidth + $gap + $labelWidth;
        }

        $labelColor = imagecolorallocate($canvas, 216, 25, 33);
        $valueColor = imagecolorallocate($canvas, 196, 198, 206);
        $valueRight = max($minX + $valueWidth, $maxRightX - $labelWidth - $gap);
        $valueX = $valueRight - $valueWidth;
        $labelX = $maxRightX - $labelWidth;

        imagettftext($canvas, (int) $fontSize, 0, $valueX, $baselineY, $valueColor, $font, $shapedValue);
        imagettftext($canvas, (int) $fontSize, 0, $labelX, $baselineY, $labelColor, $font, $shapedLabel . ' :');
    }

    private static function drawDetailsBannerTextLine(
        \GdImage $canvas,
        string $font,
        float $fontSize,
        string $line,
        int $paddingLeft,
        int $textRight,
        int $baselineY,
        bool $bold
    ): void {
        $shaped = ArabicGdText::shape($line);
        $textWidth = self::ttfLineWidth($font, $fontSize, $shaped);
        $x = max($paddingLeft, $textRight - (int) round($textWidth));
        $color = $bold
            ? imagecolorallocate($canvas, 255, 255, 255)
            : imagecolorallocate($canvas, 228, 228, 228);

        if ($bold) {
            imagettftext($canvas, (int) $fontSize, 0, $x + 1, $baselineY, $color, $font, $shaped);
        }
        imagettftext($canvas, (int) $fontSize, 0, $x, $baselineY, $color, $font, $shaped);
    }

    public static function canRenderDetailsBanner(): bool
    {
        return self::detailsBannerRequirements()['ok'];
    }

    public static function canProcessImageDetails(): bool
    {
        return self::canRenderDetailsBanner();
    }

    /**
     * @return array{
     *   ok: bool,
     *   gd: bool,
     *   freetype: bool,
     *   mbstring: bool,
     *   font_path: string|null,
     *   message: string
     * }
     */
    public static function detailsBannerRequirements(): array
    {
        $gd = function_exists('imagecreatetruecolor');
        $freetype = function_exists('imagettftext');
        $fontPath = self::resolveDetailsFontPath();

        $missing = [];
        if (!$gd) {
            $missing[] = 'امتداد GD (imagecreatetruecolor)';
        }
        if (!$freetype) {
            $missing[] = 'GD مع دعم FreeType (imagettftext) — فعّل php_gd2 مع freetype في php.ini';
        }
        if ($fontPath === null) {
            $missing[] = 'خط TrueType readable من PHP — انسخ tahoma.ttf إلى portal/storage/fonts/ أو عيّن PORTAL_DETAILS_FONT_PATH';
        }

        $message = $missing === []
            ? 'جاهز'
            : ('البانر السفلي يتطلب: ' . implode('، ', $missing) . '.');

        return [
            'ok' => $gd && $freetype && $fontPath !== null,
            'gd' => $gd,
            'freetype' => $freetype,
            'mbstring' => function_exists('mb_strlen'),
            'font_path' => $fontPath,
            'message' => $message,
        ];
    }

    public static function resolveDetailsFontPath(): ?string
    {
        $configured = trim((string) (Config::get('PORTAL_DETAILS_FONT_PATH') ?? ''));
        if ($configured !== '' && is_file($configured) && is_readable($configured)) {
            return $configured;
        }

        $candidates = [];

        $storageFontsDir = rtrim(Config::storagePath(), '/\\') . DIRECTORY_SEPARATOR . 'fonts';
        foreach (['tahomabd.ttf', 'TahomaBd.ttf', 'tahoma.ttf', 'Tahoma.ttf', 'arialbd.ttf', 'arial.ttf', 'trado.ttf', 'DejaVuSans-Bold.ttf', 'DejaVuSans.ttf'] as $fileName) {
            $candidates[] = $storageFontsDir . DIRECTORY_SEPARATOR . $fileName;
        }

        $windowsFonts = self::windowsFontsDirectory();
        if ($windowsFonts !== null) {
            foreach (['tahomabd.ttf', 'TAHOMABD.TTF', 'tahoma.ttf', 'TAHOMA.TTF', 'arialbd.ttf', 'arial.ttf', 'trado.ttf'] as $fileName) {
                $candidates[] = $windowsFonts . DIRECTORY_SEPARATOR . $fileName;
            }
        }

        $candidates = array_merge($candidates, [
            'C:\\Windows\\Fonts\\tahomabd.ttf',
            'C:\\Windows\\Fonts\\TAHOMABD.TTF',
            'C:\\Windows\\Fonts\\tahoma.ttf',
            'C:\\Windows\\Fonts\\TAHOMA.TTF',
            'C:\\Windows\\Fonts\\arialbd.ttf',
            'C:\\Windows\\Fonts\\arial.ttf',
            'C:\\Windows\\Fonts\\trado.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        ]);

        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        if ($storageFontsDir !== '' && is_dir($storageFontsDir)) {
            $matches = glob($storageFontsDir . DIRECTORY_SEPARATOR . '*.ttf') ?: [];
            foreach ($matches as $path) {
                if (is_readable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    private static function windowsFontsDirectory(): ?string
    {
        $windir = trim((string) (getenv('WINDIR') ?: getenv('SystemRoot') ?: ''));
        if ($windir === '') {
            return null;
        }

        $dir = rtrim(str_replace('/', '\\', $windir), '\\') . '\\Fonts';

        return is_dir($dir) ? $dir : null;
    }

    /** @return \GdImage|false */
    public static function loadGdImagePublic(string $sourcePath)
    {
        return self::loadGdImage($sourcePath);
    }

    /** @return list<string> */
    public static function wrapTtfTextLinesPublic(string $font, float $fontSize, string $text, int $maxWidth): array
    {
        return self::wrapTtfTextLines($font, $fontSize, $text, $maxWidth);
    }

    /** @return list<string> */
    private static function wrapTtfTextLines(string $font, float $fontSize, string $text, int $maxWidth): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $words = preg_split('/\s+/u', $text) ?: [];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            $width = self::ttfLineWidth($font, $fontSize, ArabicGdText::shape($candidate));
            if ($width <= $maxWidth || $current === '') {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private static function ttfLineWidth(string $font, float $fontSize, string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $box = imagettfbbox($fontSize, 0, $font, $text) ?: [0, 0, 0, 0, 0, 0, 0, 0];

        return (int) abs($box[2] - $box[0]);
    }

    /** @return \GdImage|false */
    private static function loadGdImage(string $sourcePath)
    {
        $mime = self::detectMime($sourcePath);

        return match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/png' => @imagecreatefrompng($sourcePath),
            'image/gif' => @imagecreatefromgif($sourcePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default => false,
        };
    }

    public static function deleteTempProcessedFile(string $path): void
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || !str_contains($path, '/_processed/')) {
            return;
        }

        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @return array{ok: bool, message: string, file_name?: string}
     */
    public static function copyLocalFromSource(string $sourcePath, string $targetFileName): array
    {
        if (!is_file($sourcePath)) {
            return ['ok' => false, 'message' => 'الصورة المصدر غير موجودة على الموقع.'];
        }

        $settings = self::settings();
        $targetFileName = self::sanitizeFileName($targetFileName);
        if ($targetFileName === '' || !self::isAllowedFileName($targetFileName)) {
            return ['ok' => false, 'message' => 'اسم الملف المستهدف غير صالح.'];
        }

        $targetPath = self::safeJoin($settings['images_dir'], $targetFileName);
        $thumbPath = self::safeJoin($settings['thumbnails_dir'], $targetFileName);
        if ($targetPath === null || $thumbPath === null) {
            return ['ok' => false, 'message' => 'مسار الملف غير آمن.'];
        }

        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return ['ok' => false, 'message' => 'تعذر إنشاء مجلدات التخزين.'];
        }

        $sourceReal = realpath($sourcePath);
        $targetReal = realpath($targetPath);
        if ($sourceReal !== false && $targetReal !== false && $sourceReal === $targetReal) {
            if (!self::generateThumbnail($targetPath, $thumbPath)) {
                @copy($targetPath, $thumbPath);
            }

            return ['ok' => true, 'message' => 'تم', 'file_name' => $targetFileName];
        }

        if (is_file($targetPath) && ($sourceReal === false || $targetReal === false || $sourceReal !== $targetReal)) {
            @unlink($targetPath);
        }

        if (!@copy($sourcePath, $targetPath)) {
            return ['ok' => false, 'message' => 'تعذر نسخ الصورة محلياً.'];
        }

        if (!self::generateThumbnail($targetPath, $thumbPath)) {
            @copy($targetPath, $thumbPath);
        }

        return ['ok' => true, 'message' => 'تم', 'file_name' => $targetFileName];
    }

    public static function deleteLocalFile(string $fileName): void
    {
        $fileName = basename(str_replace('\\', '/', trim($fileName)));
        if ($fileName === '' || str_contains($fileName, '..')) {
            return;
        }

        foreach ([false, true] as $thumb) {
            $path = self::resolveLocalPath($fileName, $thumb);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
    }

    public static function imageGuidUrl(string $imageGuid, bool $thumb = true): string
    {
        $imageGuid = trim($imageGuid);
        if ($imageGuid === '') {
            return '';
        }

        return '/api/image.php?id=' . rawurlencode($imageGuid) . ($thumb ? '&thumb=1' : '&thumb=0');
    }

    public static function publicUrl(string $fileName, bool $thumb = true): string
    {
        return '/media/material.php?file=' . rawurlencode(self::lookupFileName($fileName))
            . ($thumb ? '&thumb=1' : '&thumb=0');
    }

    /**
     * Dashboard preview URLs from the site images folder only (/media/material.php).
     *
     * @return array{
     *   preview_url: string,
     *   preview_full_url: string,
     *   stored_file_name: string,
     *   has_local: bool,
     *   local_path: string
     * }
     */
    public static function resolveSitePreviewUrls(string $imageGuid, string $fileName): array
    {
        $empty = [
            'preview_url' => '',
            'preview_full_url' => '',
            'stored_file_name' => '',
            'has_local' => false,
            'local_path' => '',
        ];

        $seen = [];
        $candidates = [];
        $addCandidate = static function (string $value) use (&$candidates, &$seen): void {
            foreach (self::fileNameCandidates($value) as $candidate) {
                if ($candidate === '' || isset($seen[$candidate])) {
                    continue;
                }
                $seen[$candidate] = true;
                $candidates[] = $candidate;
            }
        };

        $addCandidate($fileName);

        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid !== '') {
            foreach (['.jpg', '.jpeg', '.png', '.webp'] as $extension) {
                $addCandidate($imageGuid . $extension);
            }

            $queuePath = MaterialImageSyncService::resolveLocalPathByAmineGuid($imageGuid, false, false);
            if ($queuePath !== null && is_file($queuePath)) {
                $addCandidate(basename($queuePath));
            }

            $resolvedPath = self::resolvePathForGuid($imageGuid, false, true);
            if ($resolvedPath === null) {
                $resolvedPath = self::resolvePathForGuid($imageGuid, false, false);
            }
            if ($resolvedPath !== null && is_file($resolvedPath)) {
                $addCandidate(basename($resolvedPath));
            }

            foreach (self::fileNamesFromAmineApi($imageGuid) as $candidate) {
                $addCandidate($candidate);
            }
        }

        foreach ($candidates as $candidate) {
            $localPath = self::resolveLocalPath($candidate, false);
            if ($localPath === null || !is_file($localPath)) {
                continue;
            }

            $stored = self::lookupFileName($candidate);
            if ($stored === '') {
                $stored = basename($localPath);
            }

            return [
                'preview_url' => self::publicUrl($stored, true),
                'preview_full_url' => self::publicUrl($stored, false),
                'stored_file_name' => $stored,
                'has_local' => true,
                'local_path' => $localPath,
            ];
        }

        // Older Amine GUID after a same-bytes re-upload may lack a local name match —
        // serve via GUID (pull-on-demand) so the card is not blank.
        if ($imageGuid !== '') {
            return [
                'preview_url' => self::imageGuidUrl($imageGuid, true),
                'preview_full_url' => self::imageGuidUrl($imageGuid, false),
                'stored_file_name' => '',
                'has_local' => false,
                'local_path' => '',
            ];
        }

        return $empty;
    }

    public static function resolveLocalSourcePath(string $imageGuid, string $fileName): ?string
    {
        $preview = self::resolveSitePreviewUrls($imageGuid, $fileName);
        $path = trim((string) ($preview['local_path'] ?? ''));

        return ($path !== '' && is_file($path)) ? $path : null;
    }

    public static function mimeForPath(string $path): string
    {
        return self::detectMime($path);
    }

    public static function resolveLocalPath(string $fileName, bool $thumb = false): ?string
    {
        $settings = self::settings();
        $directory = $thumb ? $settings['thumbnails_dir'] : $settings['images_dir'];

        foreach (self::fileNameCandidates($fileName) as $candidate) {
            $path = self::findFileInDirectory($directory, $candidate, !$thumb);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Build a real thumbnail (max 300px) from the local original and return its path.
     * Storefront cards call this when thumb=1 and no thumbnail file exists yet.
     */
    public static function ensureStoreThumbnail(string $imageGuid): ?string
    {
        $imageGuid = strtolower(trim($imageGuid));
        $existing = self::resolvePathForGuid($imageGuid, true, true);
        if ($existing !== null && is_readable($existing)) {
            return $existing;
        }

        $fullPath = self::resolvePathForGuid($imageGuid, false, true);
        if ($fullPath === null || !is_readable($fullPath)) {
            return null;
        }

        $settings = self::settings();
        if (!self::ensureDirectory($settings['thumbnails_dir'])) {
            return null;
        }

        $fileName = basename($fullPath);
        $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);
        if ($thumbPath === null) {
            return null;
        }

        if (is_file($thumbPath) && is_readable($thumbPath) && (int) filesize($thumbPath) > 0) {
            return $thumbPath;
        }

        $lockPath = $settings['thumbnails_dir'] . DIRECTORY_SEPARATOR . ('.thumb-' . $imageGuid . '.lock');
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            return self::writeStoreThumbnail($fullPath, $thumbPath) ? $thumbPath : $fullPath;
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                return null;
            }
            if (is_file($thumbPath) && is_readable($thumbPath) && (int) filesize($thumbPath) > 0) {
                return $thumbPath;
            }
            if (!self::writeStoreThumbnail($fullPath, $thumbPath)) {
                return $fullPath;
            }

            return is_readable($thumbPath) ? $thumbPath : null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($lockPath);
        }
    }

    private static function writeStoreThumbnail(string $fullPath, string $thumbPath): bool
    {
        if (self::generateThumbnail($fullPath, $thumbPath)) {
            return is_file($thumbPath);
        }

        return false;
    }

    public static function resolvePathForGuid(string $imageGuid, bool $thumb = false, bool $localOnly = false): ?string
    {
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
            return null;
        }

        // Prefer any local queue mapping (synced or not) — never block storefront on Amine.
        $fromQueue = MaterialImageSyncService::resolveLocalPathByAmineGuid($imageGuid, $thumb, false);
        if ($fromQueue !== null) {
            return $fromQueue;
        }

        // Common on-disk names after assign/pull (GUID as filename).
        foreach ([$imageGuid . '.jpg', $imageGuid . '.jpeg', $imageGuid . '.png', $imageGuid . '.webp', $imageGuid . '.gif'] as $guess) {
            $path = self::resolveLocalPath($guess, $thumb);
            if ($path !== null) {
                return $path;
            }
        }

        if ($localOnly) {
            return null;
        }

        // Optional: ask Amine for the stored file name, then look for that name on local disk only.
        // Does not download; used by admin/repair paths, not by storefront image.php.
        foreach (self::fileNamesFromAmineApi($imageGuid) as $fileName) {
            $path = self::resolveLocalPath($fileName, $thumb);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    private const STOREFRONT_PULL_FAILURE_TTL_SECONDS = 900;

    public static function storefrontOnDemandPullEnabled(): bool
    {
        $raw = Config::get('PORTAL_IMAGE_ON_DEMAND_PULL', '1');
        $value = strtolower(trim((string) $raw));

        return !in_array($value, ['0', 'false', 'no', 'off'], true);
    }

    public static function shouldAttemptStorefrontPull(string $imageGuid): bool
    {
        if (!self::storefrontOnDemandPullEnabled()) {
            return false;
        }

        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
            return false;
        }

        $marker = self::storefrontPullFailureMarkerPath($imageGuid);
        if ($marker === null || !is_file($marker)) {
            return true;
        }

        $age = time() - (int) (@filemtime($marker) ?: 0);

        return $age >= self::STOREFRONT_PULL_FAILURE_TTL_SECONDS;
    }

    public static function recordStorefrontPullFailure(string $imageGuid): void
    {
        $marker = self::storefrontPullFailureMarkerPath($imageGuid);
        if ($marker === null) {
            return;
        }

        $dir = dirname($marker);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @touch($marker);
    }

    public static function clearStorefrontPullFailure(string $imageGuid): void
    {
        $marker = self::storefrontPullFailureMarkerPath($imageGuid);
        if ($marker !== null && is_file($marker)) {
            @unlink($marker);
        }
    }

    private static function storefrontPullFailureMarkerPath(string $imageGuid): ?string
    {
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
            return null;
        }

        $dir = rtrim(Config::storagePath(), '/\\') . DIRECTORY_SEPARATOR . 'storefront-pull-failures';

        return $dir . DIRECTORY_SEPARATOR . $imageGuid;
    }

    /**
     * When Amine has the image linked but the portal disk copy is missing,
     * download once from the Amine API and register it as synced locally.
     *
     * Used by bulk repair (CLI / dashboard) and optional storefront on-demand pull.
     *
     * @param null|callable(string):void $onProgress
     */
    public static function ensureLocalCopyFromAmine(string $imageGuid, ?callable $onProgress = null): ?string
    {
        self::$lastEnsureFailure = null;
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
            return null;
        }

        $existing = self::resolvePathForGuid($imageGuid, false, true);
        if ($existing === null) {
            $existing = MaterialImageSyncService::resolveLocalPathByAmineGuid($imageGuid, false, false);
        }
        if ($existing !== null && is_readable($existing)) {
            self::clearStorefrontPullFailure($imageGuid);

            return $existing;
        }

        // Fast local guess by GUID filename — avoid an extra Amine meta round-trip before download.
        foreach ([$imageGuid . '.jpg', $imageGuid . '.jpeg', $imageGuid . '.png', $imageGuid . '.webp', $imageGuid . '.gif'] as $guess) {
            $path = self::resolveLocalPath($guess, false);
            if ($path !== null && is_readable($path)) {
                try {
                    MaterialImageSyncService::recordAssignedCopy($guess, $path, $imageGuid);
                } catch (Throwable) {
                }
                self::clearStorefrontPullFailure($imageGuid);

                return $path;
            }
        }

        $lockDir = rtrim(Config::storagePath(), '/\\') . DIRECTORY_SEPARATOR . 'locks';
        if (!self::ensureDirectory($lockDir)) {
            return null;
        }
        $lockPath = $lockDir . DIRECTORY_SEPARATOR . ('amine-image-pull-' . $imageGuid . '.lock');
        $lockHandle = @fopen($lockPath, 'c+');
        if ($lockHandle === false) {
            return null;
        }

        try {
            if ($onProgress !== null) {
                $onProgress('انتظار قفل السحب…');
            }
            $locked = false;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                if (flock($lockHandle, LOCK_EX | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                usleep(500000);
            }
            if (!$locked) {
                if ($onProgress !== null) {
                    $onProgress('تعذر الحصول على قفل السحب (عملية أخرى ما زالت تعمل؟).');
                }

                return null;
            }

            $existingAfterLock = self::resolvePathForGuid($imageGuid, false, true)
                ?? MaterialImageSyncService::resolveLocalPathByAmineGuid($imageGuid, false, false);
            if ($existingAfterLock !== null && is_readable($existingAfterLock)) {
                self::clearStorefrontPullFailure($imageGuid);

                return $existingAfterLock;
            }

            $path = self::downloadAmineImageToLocal($imageGuid, $onProgress);
            if ($path !== null) {
                self::clearStorefrontPullFailure($imageGuid);
            }

            return $path;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            @unlink($lockPath);
        }
    }

    /** @param null|callable(string):void $onProgress */
    private static function downloadAmineImageToLocal(string $imageGuid, ?callable $onProgress = null): ?string
    {
        $settings = self::settings();
        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return null;
        }

        if ($onProgress !== null) {
            $onProgress('طلب بيانات الصورة من الأمين…');
        }

        $meta = null;
        $aminePreferredExt = 'jpg';
        try {
            $response = ApiClient::get('/api/material-images/' . rawurlencode($imageGuid), [], 30);
            if (($response['ok'] ?? false) && is_array($response['data'] ?? null)) {
                $meta = $response['data'];
                $candidates = self::fileNameCandidates(
                    (string) ($meta['storedFileName'] ?? ''),
                    (string) ($meta['fileName'] ?? ''),
                    (string) ($meta['imagePath'] ?? ''),
                    (string) ($meta['thumbnailName'] ?? '')
                );
                if ($candidates !== []) {
                    self::$fileNameByGuid[$imageGuid] = $candidates;
                    foreach ($candidates as $candidate) {
                        $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
                        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                            $aminePreferredExt = $ext === 'jpeg' ? 'jpg' : $ext;
                            break;
                        }
                    }
                    // Reuse an existing on-disk file only when we can materialize a GUID-named
                    // copy (or it already is GUID-named). Otherwise the fast index never sees it
                    // and the next CLI run reports the same "missing" set again.
                    foreach ($candidates as $candidate) {
                        $path = self::resolveLocalPath($candidate, false);
                        if ($path === null || !is_readable($path)) {
                            continue;
                        }
                        if ($onProgress !== null) {
                            $onProgress('وُجد ملف محلي باسم الأمين — ضمان نسخة باسم GUID…');
                        }
                        $ensured = self::materializeGuidNamedLocalCopy($imageGuid, $path, $aminePreferredExt, $onProgress);
                        if ($ensured !== null) {
                            return $ensured;
                        }
                    }
                }
                $sizeRaw = $meta['sizeBytes'] ?? $meta['SizeBytes'] ?? null;
                if ($sizeRaw !== null && (int) $sizeRaw <= 0) {
                    self::rememberEnsureFailure(
                        true,
                        'ملف الصورة غير موجود في المحاسبة. أعد رفع الصورة لهذه المادة.'
                    );
                    if ($onProgress !== null) {
                        $onProgress('ملف الصورة غير موجود في المحاسبة.');
                    }

                    return null;
                }
            } elseif ((int) ($response['status'] ?? 0) === 404) {
                self::rememberEnsureFailure(
                    true,
                    'ملف الصورة غير موجود في المحاسبة. أعد رفع الصورة لهذه المادة.'
                );
                if ($onProgress !== null) {
                    $onProgress('سجل الصورة غير موجود في المحاسبة.');
                }

                return null;
            } elseif ($onProgress !== null) {
                $status = (int) ($response['status'] ?? 0);
                $onProgress('بيانات الصورة من الأمين فشلت (HTTP ' . $status . ') — المتابعة باسم افتراضي.');
            }
        } catch (Throwable $exception) {
            $meta = null;
            if ($onProgress !== null) {
                $onProgress('تعذر جلب بيانات الصورة: ' . $exception->getMessage());
            }
        }

        // Always store under {guid}.{ext} so localImageGuidIndex / storefront resolve work.
        $fileName = self::sanitizeFileName($imageGuid . '.' . $aminePreferredExt);
        if ($fileName === '' || !self::isAllowedFileName($fileName)) {
            $fileName = self::sanitizeFileName($imageGuid . '.jpg');
        }
        if ($fileName === '' || !self::isAllowedFileName($fileName)) {
            return null;
        }

        $targetPath = self::safeJoin($settings['images_dir'], $fileName);
        $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);
        if ($targetPath === null || $thumbPath === null) {
            return null;
        }

        if (is_file($targetPath) && is_readable($targetPath) && filesize($targetPath) > 0) {
            try {
                MaterialImageSyncService::recordAssignedCopy($fileName, $targetPath, $imageGuid);
            } catch (Throwable) {
            }
            self::$fileNameByGuid[$imageGuid] = array_values(array_unique(array_merge(
                self::$fileNameByGuid[$imageGuid] ?? [],
                [$fileName]
            )));

            return $targetPath;
        }

        $tmpPath = $settings['images_dir'] . DIRECTORY_SEPARATOR . ('.pull-' . $imageGuid . '.tmp');
        if ($onProgress !== null) {
            $onProgress('تنزيل الملف من الأمين (مهلة 60ث)…');
        }
        try {
            $download = ApiClient::downloadToFile(
                '/api/material-images/' . rawurlencode($imageGuid) . '/file',
                [],
                $tmpPath,
                60
            );
        } catch (Throwable $exception) {
            @unlink($tmpPath);
            if ($onProgress !== null) {
                $onProgress('فشل التنزيل: ' . $exception->getMessage());
            }

            return null;
        }

        if (!($download['ok'] ?? false) || !is_file($tmpPath) || filesize($tmpPath) === 0) {
            @unlink($tmpPath);
            $status = (int) ($download['status'] ?? 0);
            $missingInAccounting = $status === 404;
            self::rememberEnsureFailure(
                $missingInAccounting,
                $missingInAccounting
                    ? 'ملف الصورة غير موجود في المحاسبة. أعد رفع الصورة لهذه المادة.'
                    : 'تعذر سحب الملف من الأمين.'
            );
            if ($onProgress !== null) {
                $detail = trim((string) ($download['error'] ?? ''));
                $onProgress(
                    $missingInAccounting
                        ? 'ملف الصورة غير موجود في المحاسبة.'
                        : ('التنزيل فشل' . ($status > 0 ? (' HTTP ' . $status) : '') . ($detail !== '' ? (': ' . $detail) : '.'))
                );
            }

            return null;
        }

        if ($onProgress !== null) {
            $sizeKb = (int) round(((int) filesize($tmpPath)) / 1024);
            $onProgress("اكتمل التنزيل ({$sizeKb} ك.ب) — حفظ محلي…");
        }

        $detectedExt = self::extensionFromMime((string) ($download['contentType'] ?? ''));
        if ($detectedExt !== '') {
            $currentExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if ($currentExt === '' || ($currentExt === 'jpg' && $detectedExt !== 'jpg' && $detectedExt !== 'jpeg')) {
                $renamed = self::sanitizeFileName($imageGuid . '.' . $detectedExt);
                if ($renamed !== '' && self::isAllowedFileName($renamed)) {
                    $fileName = $renamed;
                    $targetPath = self::safeJoin($settings['images_dir'], $fileName);
                    $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);
                    if ($targetPath === null || $thumbPath === null) {
                        @unlink($tmpPath);

                        return null;
                    }
                }
            }
        }

        if (is_file($targetPath)) {
            @unlink($targetPath);
        }
        if (!@rename($tmpPath, $targetPath) && !@copy($tmpPath, $targetPath)) {
            @unlink($tmpPath);

            return null;
        }
        @unlink($tmpPath);

        if ($onProgress !== null) {
            $onProgress('توليد المصغّرة…');
        }
        if (!self::generateThumbnail($targetPath, $thumbPath)) {
            @copy($targetPath, $thumbPath);
        }

        try {
            MaterialImageSyncService::recordAssignedCopy($fileName, $targetPath, $imageGuid);
        } catch (Throwable) {
            // Local GUID-named file is enough for storefront + missing index.
        }

        self::$fileNameByGuid[$imageGuid] = array_values(array_unique(array_merge(
            self::$fileNameByGuid[$imageGuid] ?? [],
            [$fileName]
        )));

        return $targetPath;
    }

    /**
     * Public wrapper: ensure a readable {guid}.{ext} copy exists from an on-disk source.
     * Used after assign/pull so the missing-GUID index and local-only image.php stay reliable.
     *
     * @param null|callable(string):void $onProgress
     */
    public static function ensureGuidNamedLocalCopy(
        string $imageGuid,
        string $sourcePath,
        string $preferredExt = 'jpg',
        ?callable $onProgress = null
    ): ?string {
        return self::materializeGuidNamedLocalCopy($imageGuid, $sourcePath, $preferredExt, $onProgress);
    }

    /**
     * Ensure a readable copy exists as {guid}.{ext} (and queue row), from an existing local file.
     *
     * @param null|callable(string):void $onProgress
     */
    private static function materializeGuidNamedLocalCopy(
        string $imageGuid,
        string $sourcePath,
        string $preferredExt = 'jpg',
        ?callable $onProgress = null
    ): ?string {
        $imageGuid = strtolower(trim($imageGuid));
        if ($imageGuid === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            return null;
        }

        $settings = self::settings();
        if (!self::ensureDirectory($settings['images_dir']) || !self::ensureDirectory($settings['thumbnails_dir'])) {
            return null;
        }

        $sourceExt = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
        if (!in_array($sourceExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $sourceExt = in_array($preferredExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)
                ? ($preferredExt === 'jpeg' ? 'jpg' : $preferredExt)
                : 'jpg';
        }
        if ($sourceExt === 'jpeg') {
            $sourceExt = 'jpg';
        }

        $fileName = self::sanitizeFileName($imageGuid . '.' . $sourceExt);
        if ($fileName === '' || !self::isAllowedFileName($fileName)) {
            return null;
        }

        $targetPath = self::safeJoin($settings['images_dir'], $fileName);
        $thumbPath = self::safeJoin($settings['thumbnails_dir'], $fileName);
        if ($targetPath === null || $thumbPath === null) {
            return null;
        }

        $sourceReal = realpath($sourcePath) ?: $sourcePath;
        $targetReal = is_file($targetPath) ? (realpath($targetPath) ?: $targetPath) : '';
        if ($targetReal !== '' && strcasecmp($sourceReal, $targetReal) === 0) {
            try {
                MaterialImageSyncService::recordAssignedCopy($fileName, $targetPath, $imageGuid);
            } catch (Throwable) {
            }
            self::$fileNameByGuid[$imageGuid] = array_values(array_unique(array_merge(
                self::$fileNameByGuid[$imageGuid] ?? [],
                [$fileName]
            )));

            return $targetPath;
        }

        if (!is_file($targetPath) || filesize($targetPath) === 0) {
            if ($onProgress !== null) {
                $onProgress('نسخ إلى ' . $fileName . '…');
            }
            if (!@copy($sourcePath, $targetPath)) {
                return null;
            }
        }

        if (!is_file($thumbPath) || filesize($thumbPath) === 0) {
            if (!self::generateThumbnail($targetPath, $thumbPath)) {
                @copy($targetPath, $thumbPath);
            }
        }

        try {
            MaterialImageSyncService::recordAssignedCopy($fileName, $targetPath, $imageGuid);
        } catch (Throwable) {
        }

        self::$fileNameByGuid[$imageGuid] = array_values(array_unique(array_merge(
            self::$fileNameByGuid[$imageGuid] ?? [],
            [$fileName]
        )));

        return is_readable($targetPath) ? $targetPath : null;
    }

    private static function rememberEnsureFailure(bool $unavailable, string $message): void
    {
        self::$lastEnsureFailure = [
            'unavailable' => $unavailable,
            'message' => $message,
        ];
    }

    /**
     * Fast pull: build local GUID index once, page Amine for missing GUIDs, then download
     * each missing image once — no per-row disk resolve and no restart-from-page-1 loop.
     *
     * @param null|callable(string):void $onProgress
     * @return array{
     *   ok: bool,
     *   message: string,
     *   missing_found: int,
     *   scanned: int,
     *   pulled: int,
     *   failed: int,
     *   skipped_already_local: int,
     *   items: list<array{material_guid: string, material_code: string, image_guid: string, ok: bool, message: string}>
     * }
     */
    public static function pullAllMissingLocals(int $limit = 500, ?callable $onProgress = null): array
    {
        $limit = max(1, min(5000, $limit));
        $listed = self::listMissingLocalImageTargets($limit, $onProgress);
        if (!($listed['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => (string) ($listed['message'] ?? 'تعذر جمع الصور الناقصة.'),
                'missing_found' => 0,
                'scanned' => 0,
                'pulled' => 0,
                'failed' => 0,
                'skipped_already_local' => 0,
                'items' => [],
                'scan_complete' => false,
            ];
        }

        /** @var list<array{image_guid: string, material_guid: string, material_code: string}> $targets */
        $targets = is_array($listed['items'] ?? null) ? $listed['items'] : [];
        $missingFound = count($targets);
        if ($onProgress !== null) {
            $onProgress("بدء سحب {$missingFound} صورة ناقصة…");
        }

        $items = [];
        $pulled = 0;
        $failed = 0;
        $unavailableCount = 0;
        $skipped = 0;
        $index = 0;
        foreach ($targets as $target) {
            $imageGuid = (string) ($target['image_guid'] ?? '');
            $materialGuid = (string) ($target['material_guid'] ?? '');
            $code = (string) ($target['material_code'] ?? '');
            if ($imageGuid === '') {
                continue;
            }

            $index++;
            if ($onProgress !== null) {
                $label = $code !== '' ? $code : $imageGuid;
                $onProgress("[{$index}/{$missingFound}] سحب {$label}…");
            }

            // Skip if another process already wrote the file since the list was built.
            $already = self::resolvePathForGuid($imageGuid, false, true);
            if ($already !== null && is_readable($already)) {
                $skipped++;
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => true,
                    'message' => 'موجودة محلياً مسبقاً.',
                ];
                continue;
            }

            $path = self::ensureLocalCopyFromAmine(
                $imageGuid,
                $onProgress !== null
                    ? static function (string $message) use ($onProgress): void {
                        $onProgress('    ' . $message);
                    }
                    : null
            );
            // Require GUID-resolvable local file — otherwise the next run lists the same set.
            $verified = $path !== null && is_readable($path)
                ? self::resolvePathForGuid($imageGuid, false, true)
                : null;
            $ensureFailure = self::$lastEnsureFailure;
            $unavailable = is_array($ensureFailure) && !empty($ensureFailure['unavailable']);
            $failureMessage = is_array($ensureFailure)
                ? (string) ($ensureFailure['message'] ?? '')
                : '';
            if ($verified !== null && is_readable($verified)) {
                $pulled++;
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => true,
                    'unavailable' => false,
                    'message' => 'تم سحب النسخة إلى الموقع.',
                ];
            } elseif ($unavailable) {
                $unavailableCount++;
                if ($onProgress !== null) {
                    $onProgress('    ' . ($failureMessage !== '' ? $failureMessage : 'ملف الصورة غير موجود في المحاسبة.'));
                }
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => false,
                    'unavailable' => true,
                    'message' => $failureMessage !== ''
                        ? $failureMessage
                        : 'ملف الصورة غير موجود في المحاسبة. أعد رفع الصورة لهذه المادة.',
                ];
            } else {
                $failed++;
                if ($onProgress !== null) {
                    $onProgress('    فشل التحقق: لا يوجد ملف محلي باسم GUID بعد السحب.');
                }
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => false,
                    'unavailable' => false,
                    'message' => $failureMessage !== ''
                        ? $failureMessage
                        : ($path === null
                            ? 'تعذر سحب الملف من الأمين.'
                            : 'تعذر تثبيت نسخة محلية باسم GUID.'),
                ];
            }
        }

        $scanned = count($items);

        return [
            'ok' => $failed === 0 || $pulled > 0 || $scanned === 0,
            'message' => $scanned === 0
                ? 'لا توجد مواد بصورة أمين ناقصة على الموقع.'
                : ('سُحبت ' . $pulled . ' صورة.'
                    . ($skipped > 0 ? (' تخطّي ' . $skipped . ' موجودة.') : '')
                    . ($unavailableCount > 0 ? (' ملف غير موجود في المحاسبة: ' . $unavailableCount . '.') : '')
                    . ($failed > 0 ? (' فشل ' . $failed . '.') : '')),
            'missing_found' => $missingFound,
            'scanned' => $scanned,
            'pulled' => $pulled,
            'failed' => $failed,
            'unavailable' => $unavailableCount,
            'skipped_already_local' => $skipped,
            'items' => $items,
            'scan_complete' => (bool) ($listed['scan_complete'] ?? false),
        ];
    }

    /**
     * Collect Amine materials that have an image GUID not present in the local GUID index.
     * One directory/queue index + Amine pages — no per-row resolvePathForGuid.
     *
     * @param null|callable(string):void $onProgress
     * @return array{
     *   ok: bool,
     *   message: string,
     *   items: list<array{image_guid: string, material_guid: string, material_code: string}>,
     *   amine_with_image: int,
     *   local_guid_index_size: int,
     *   scan_complete: bool
     * }
     */
    public static function listMissingLocalImageTargets(int $limit = 500, ?callable $onProgress = null): array
    {
        $limit = max(1, min(5000, $limit));
        if ($onProgress !== null) {
            $onProgress('بناء فهرس الصور المحلية…');
        }
        $localGuids = self::localImageGuidIndex();
        $indexSize = count($localGuids);
        if ($onProgress !== null) {
            $onProgress("فهرس محلي: {$indexSize} معرّف. مسح أمين لجمع الناقص (حد {$limit})…");
        }

        /** @var array<string, array{image_guid: string, material_guid: string, material_code: string}> $missingByGuid */
        $missingByGuid = [];
        $amineWithImage = 0;
        $apiPage = 1;
        $apiPageSize = 200;
        $hasMoreApi = true;
        $scanComplete = false;

        while ($hasMoreApi && count($missingByGuid) < $limit && $apiPage <= 500) {
            try {
                $response = ApiClient::get('/api/materials', [
                    'hasImage' => 'true',
                    'page' => $apiPage,
                    'pageSize' => $apiPageSize,
                ], 45);
            } catch (Throwable $exception) {
                return [
                    'ok' => false,
                    'message' => 'تعذر الاتصال بـ API المواد: ' . $exception->getMessage(),
                    'items' => [],
                    'amine_with_image' => $amineWithImage,
                    'local_guid_index_size' => $indexSize,
                    'scan_complete' => false,
                ];
            }

            if (!($response['ok'] ?? false)) {
                return [
                    'ok' => false,
                    'message' => 'تعذر جلب المواد من API (رمز ' . (int) ($response['status'] ?? 0) . ').',
                    'items' => [],
                    'amine_with_image' => $amineWithImage,
                    'local_guid_index_size' => $indexSize,
                    'scan_complete' => false,
                ];
            }

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
            $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
            $hasMoreApi = ($apiPage * $apiPageSize) < $totalCount;

            $reachedLimit = false;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $imageGuid = strtolower(trim((string) ($row['productImageGuid'] ?? $row['ProductImageGuid'] ?? '')));
                if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
                    continue;
                }
                $amineWithImage++;
                if (isset($localGuids[$imageGuid]) || isset($missingByGuid[$imageGuid])) {
                    continue;
                }
                $missingByGuid[$imageGuid] = [
                    'image_guid' => $imageGuid,
                    'material_guid' => trim((string) ($row['materialGuid'] ?? $row['MaterialGuid'] ?? '')),
                    'material_code' => trim((string) ($row['materialCode'] ?? $row['MaterialCode'] ?? '')),
                ];
                if (count($missingByGuid) >= $limit) {
                    $reachedLimit = true;
                    break;
                }
            }

            if ($onProgress !== null) {
                $onProgress('صفحة أمين ' . $apiPage . ': ناقص مجمّع ' . count($missingByGuid) . ' / ب صورة ' . $amineWithImage);
            }

            if ($rows === [] || !$hasMoreApi) {
                $scanComplete = true;
                break;
            }
            if ($reachedLimit) {
                break;
            }
            $apiPage++;
        }
        if (!$hasMoreApi) {
            $scanComplete = true;
        }

        return [
            'ok' => true,
            'message' => '',
            'items' => array_values($missingByGuid),
            'amine_with_image' => $amineWithImage,
            'local_guid_index_size' => $indexSize,
            'scan_complete' => $scanComplete,
        ];
    }

    /**
     * Pull a page of materials that have an Amine image GUID but no local portal file.
     * Legacy chunk path (dashboard / --legacy CLI). Prefer pullAllMissingLocals for bulk repair.
     *
     * @param null|callable(string):void $onProgress
     * @return array{
     *   ok: bool,
     *   message: string,
     *   page: int,
     *   page_size: int,
     *   has_more: bool,
     *   scanned: int,
     *   pulled: int,
     *   failed: int,
     *   items: list<array{material_guid: string, material_code: string, image_guid: string, ok: bool, message: string}>
     * }
     */
    public static function pullMissingLocalsChunk(int $page = 1, int $pageSize = 15, ?callable $onProgress = null): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(30, $pageSize));
        if ($onProgress !== null) {
            $onProgress("جلب صفحة المواد الناقصة (page={$page}, size={$pageSize}) من API…");
        }

        $browse = self::browseMaterials([
            'page' => $page,
            'page_size' => $pageSize,
            'has_image' => '1',
            'local_status' => 'missing',
        ]);

        if (!($browse['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => (string) ($browse['message'] ?? 'تعذر جلب المواد الناقصة.'),
                'page' => $page,
                'page_size' => $pageSize,
                'has_more' => false,
                'scanned' => 0,
                'pulled' => 0,
                'failed' => 0,
                'items' => [],
            ];
        }

        $browseItems = is_array($browse['items'] ?? null) ? $browse['items'] : [];
        if ($onProgress !== null) {
            $onProgress('وُجدت ' . count($browseItems) . ' مادة ناقصة في هذه الدفعة — بدء السحب…');
        }

        $items = [];
        $pulled = 0;
        $failed = 0;
        $index = 0;
        foreach ($browseItems as $row) {
            if (!is_array($row)) {
                continue;
            }
            $imageGuid = trim((string) ($row['image_guid'] ?? ''));
            $materialGuid = trim((string) ($row['material_guid'] ?? ''));
            $code = trim((string) ($row['material_code'] ?? ''));
            if ($imageGuid === '') {
                continue;
            }

            $index++;
            if ($onProgress !== null) {
                $label = $code !== '' ? $code : $imageGuid;
                $onProgress("[{$index}/" . count($browseItems) . "] سحب {$label}…");
            }

            $path = self::ensureLocalCopyFromAmine(
                $imageGuid,
                $onProgress !== null
                    ? static function (string $message) use ($onProgress): void {
                        $onProgress('    ' . $message);
                    }
                    : null
            );
            if ($path !== null) {
                $pulled++;
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => true,
                    'message' => 'تم سحب النسخة إلى الموقع.',
                ];
            } else {
                $failed++;
                $items[] = [
                    'material_guid' => $materialGuid,
                    'material_code' => $code,
                    'image_guid' => $imageGuid,
                    'ok' => false,
                    'message' => 'تعذر سحب الملف من الأمين.',
                ];
            }
        }

        $scanned = count($items);
        $hasMore = (bool) ($browse['has_more'] ?? false);

        return [
            'ok' => $failed === 0 || $pulled > 0,
            'message' => $scanned === 0
                ? 'لا توجد مواد بصورة أمين ناقصة على الموقع في هذه الصفحة.'
                : ('سُحبت ' . $pulled . ' صورة.' . ($failed > 0 ? (' فشل ' . $failed . '.') : '')),
            'page' => $page,
            'page_size' => $pageSize,
            'has_more' => $hasMore,
            'scanned' => $scanned,
            'pulled' => $pulled,
            'failed' => $failed,
            'items' => $items,
        ];
    }

    private static function extensionFromMime(string $contentType): string
    {
        $contentType = strtolower(trim(explode(';', $contentType)[0] ?? ''));

        return match ($contentType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{
     *   ok: bool,
     *   message: string,
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   page_size: int,
     *   total_count: int|null,
     *   has_more: bool
     * }
     */
    public static function browseMaterials(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = max(1, min(48, (int) ($filters['page_size'] ?? 24)));
        $localStatus = (string) ($filters['local_status'] ?? 'all');
        if (!in_array($localStatus, ['all', 'on_site', 'missing'], true)) {
            $localStatus = 'all';
        }

        $apiQuery = self::buildMaterialsApiQuery($filters);
        if ($localStatus === 'all') {
            $apiQuery['page'] = $page;
            $apiQuery['pageSize'] = $pageSize;

            try {
                $response = ApiClient::get('/api/materials', $apiQuery);
            } catch (Throwable $exception) {
                return self::browseError('تعذر الاتصال بـ API المواد: ' . $exception->getMessage());
            }

            if (!($response['ok'] ?? false)) {
                return self::browseError('تعذر جلب المواد من API (رمز ' . (int) ($response['status'] ?? 0) . ').');
            }

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
            $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
            $items = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $items[] = self::mapBrowseRow($row);
            }

            return [
                'ok' => true,
                'message' => '',
                'items' => $items,
                'page' => $page,
                'page_size' => $pageSize,
                'total_count' => $totalCount,
                'has_more' => ($page * $pageSize) < $totalCount,
            ];
        }

        return self::browseMaterialsWithLocalFilter($apiQuery, $localStatus, $page, $pageSize);
    }

    /** @return array{local_count: int, thumbnail_count: int} */
    public static function stats(): array
    {
        $settings = self::settings();

        return [
            'local_count' => self::countListableFilesInDirectory($settings['images_dir']),
            'thumbnail_count' => self::countListableFilesInDirectory($settings['thumbnails_dir']),
        ];
    }

    /**
     * Fast missing-local count: one local GUID index + Amine pages (no per-row disk/DB resolve).
     *
     * @param null|callable(string):void $onProgress
     * @return array{
     *   ok: bool,
     *   message: string,
     *   amine_with_image: int,
     *   local_for_amine: int,
     *   missing: int,
     *   local_guid_index_size: int
     * }
     */
    public static function countMissingLocals(?callable $onProgress = null): array
    {
        if ($onProgress !== null) {
            $onProgress('بناء فهرس الصور المحلية…');
        }
        $localGuids = self::localImageGuidIndex();
        $indexSize = count($localGuids);
        if ($onProgress !== null) {
            $onProgress("فهرس محلي: {$indexSize} معرّف صورة.");
            $onProgress('مسح مواد الأمين ذات الصورة…');
        }

        $amineWithImage = 0;
        $localForAmine = 0;
        $missing = 0;
        $apiPage = 1;
        $apiPageSize = 100;
        $hasMoreApi = true;

        while ($hasMoreApi && $apiPage <= 500) {
            try {
                $response = ApiClient::get('/api/materials', [
                    'hasImage' => 'true',
                    'page' => $apiPage,
                    'pageSize' => $apiPageSize,
                ], 45);
            } catch (Throwable $exception) {
                return [
                    'ok' => false,
                    'message' => 'تعذر الاتصال بـ API المواد: ' . $exception->getMessage(),
                    'amine_with_image' => $amineWithImage,
                    'local_for_amine' => $localForAmine,
                    'missing' => $missing,
                    'local_guid_index_size' => $indexSize,
                ];
            }

            if (!($response['ok'] ?? false)) {
                return [
                    'ok' => false,
                    'message' => 'تعذر جلب المواد من API (رمز ' . (int) ($response['status'] ?? 0) . ').',
                    'amine_with_image' => $amineWithImage,
                    'local_for_amine' => $localForAmine,
                    'missing' => $missing,
                    'local_guid_index_size' => $indexSize,
                ];
            }

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
            $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
            $hasMoreApi = ($apiPage * $apiPageSize) < $totalCount;

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $imageGuid = strtolower(trim((string) ($row['productImageGuid'] ?? $row['ProductImageGuid'] ?? '')));
                if ($imageGuid === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $imageGuid) !== 1) {
                    continue;
                }
                $amineWithImage++;
                if (isset($localGuids[$imageGuid])) {
                    $localForAmine++;
                } else {
                    $missing++;
                }
            }

            if ($onProgress !== null) {
                $onProgress("صفحة أمين {$apiPage}: ناقص حتى الآن {$missing} / ب صورة {$amineWithImage}");
            }

            if ($rows === []) {
                break;
            }
            $apiPage++;
        }

        return [
            'ok' => true,
            'message' => 'تم الإحصاء.',
            'amine_with_image' => $amineWithImage,
            'local_for_amine' => $localForAmine,
            'missing' => $missing,
            'local_guid_index_size' => $indexSize,
        ];
    }

    /**
     * Lowercase image GUID keys present on portal disk (GUID-named files + queue paths).
     * Directory scan first; queue rows only fill gaps.
     *
     * @return array<string, true>
     */
    public static function localImageGuidIndex(): array
    {
        /** @var array<string, true> $index */
        $index = [];

        $settings = self::settings();
        $dir = $settings['images_dir'];
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (preg_match('/^([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\./', $entry, $m) !== 1) {
                    continue;
                }
                if (!is_file($dir . DIRECTORY_SEPARATOR . $entry)) {
                    continue;
                }
                $index[strtolower($m[1])] = true;
            }
        }

        try {
            MaterialImageSyncService::ensureTable();
            $stmt = Database::pdo()->query(
                "SELECT amine_image_guid::text AS amine_image_guid,
                        local_file_path,
                        file_name
                 FROM material_image_sync_queue
                 WHERE amine_image_guid IS NOT NULL"
            );
            $rows = $stmt !== false ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [];
            foreach ($rows as $row) {
                $guid = strtolower(trim((string) ($row['amine_image_guid'] ?? '')));
                if ($guid === '' || isset($index[$guid])) {
                    continue;
                }
                $path = trim((string) ($row['local_file_path'] ?? ''));
                if ($path !== '' && is_file($path)) {
                    $index[$guid] = true;
                    continue;
                }
                $fileName = trim((string) ($row['file_name'] ?? ''));
                if ($fileName !== '' && self::resolveLocalPath($fileName, false) !== null) {
                    $index[$guid] = true;
                }
            }
        } catch (Throwable) {
            // Queue table may be unavailable; directory scan is enough for GUID-named files.
        }

        return $index;
    }

    /**
     * @param array<string, mixed> $file
     * @return array{ok: bool, message: string, file_name?: string, replaced?: bool}
     */
    private static function uploadOne(array $file, string $imagesDir, string $thumbnailsDir): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'message' => self::uploadErrorMessage($error)];
        }

        return self::uploadOneFromTempPath(
            (string) ($file['tmp_name'] ?? ''),
            (string) ($file['name'] ?? ''),
            (int) ($file['size'] ?? 0),
            $imagesDir,
            $thumbnailsDir,
            true
        );
    }

    /**
     * @return array{ok: bool, message: string, file_name?: string, replaced?: bool, renamed?: bool, requested_name?: string}
     */
    private static function uploadOneFromTempPath(
        string $tmpPath,
        string $originalName,
        int $size,
        string $imagesDir,
        string $thumbnailsDir,
        bool $fromHttpUpload
    ): array {
        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            return ['ok' => false, 'message' => $fromHttpUpload
                ? 'ملف غير صالح (لم يصل الملف إلى PHP — تحقق من upload_tmp_dir وصلاحيات IIS).'
                : 'ملف غير صالح.'];
        }

        if ($size <= 0) {
            $size = (int) (filesize($tmpPath) ?: 0);
        }
        if ($size <= 0 || $size > self::MAX_BYTES) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'الحجم يجب أن يكون أقل من 10 ميجابايت.'];
        }

        $requestedName = self::sanitizeFileName($originalName);
        if ($requestedName === '' || !self::isAllowedFileName($requestedName)) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'اسم الملف أو الامتداد غير مدعوم.'];
        }

        if (!self::ensureDirectory($imagesDir) || !is_writable($imagesDir)) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'مجلد الصور غير قابل للكتابة — راجع صلاحيات: ' . $imagesDir];
        }
        if (!self::ensureDirectory($thumbnailsDir) || !is_writable($thumbnailsDir)) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'مجلد المصغّرات غير قابل للكتابة — راجع صلاحيات: ' . $thumbnailsDir];
        }

        $idempotent = self::resolveIdempotentUpload($tmpPath, $requestedName, $imagesDir, $thumbnailsDir, $fromHttpUpload);
        if ($idempotent !== null) {
            return $idempotent;
        }

        $fileName = self::availableFileName($imagesDir, $requestedName);
        $renamed = strcasecmp($fileName, $requestedName) !== 0;

        $targetPath = self::safeJoin($imagesDir, $fileName);
        $thumbPath = self::safeJoin($thumbnailsDir, $fileName);
        if ($targetPath === null || $thumbPath === null) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'مسار الملف غير آمن.'];
        }

        $saved = false;
        if ($fromHttpUpload && is_uploaded_file($tmpPath)) {
            $saved = @move_uploaded_file($tmpPath, $targetPath);
        }
        if (!$saved) {
            $saved = @copy($tmpPath, $targetPath);
            if ($saved && ($fromHttpUpload || is_file($tmpPath))) {
                @unlink($tmpPath);
            }
        }
        if (!$saved) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return ['ok' => false, 'message' => 'تعذر حفظ الملف.'];
        }

        if (!self::generateThumbnail($targetPath, $thumbPath)) {
            @copy($targetPath, $thumbPath);
        }

        return [
            'ok' => true,
            'message' => 'تم',
            'file_name' => $fileName,
            'replaced' => false,
            'renamed' => $renamed,
            'requested_name' => $requestedName,
        ];
    }

    /**
     * Skip saving when the same bytes are already on disk or in the sync queue (resume-safe).
     *
     * @return array{ok: bool, message: string, file_name?: string, replaced?: bool, renamed?: bool, requested_name?: string, already_exists?: bool}|null
     */
    private static function resolveIdempotentUpload(
        string $tmpPath,
        string $requestedName,
        string $imagesDir,
        string $thumbnailsDir,
        bool $fromHttpUpload
    ): ?array {
        $incomingHash = hash_file('sha256', $tmpPath);
        if (!is_string($incomingHash) || $incomingHash === '') {
            return null;
        }
        $incomingHash = strtolower($incomingHash);

        $existingPath = self::safeJoin($imagesDir, $requestedName);
        if ($existingPath !== null && is_file($existingPath)) {
            $existingHash = hash_file('sha256', $existingPath);
            if (is_string($existingHash) && strtolower($existingHash) === $incomingHash) {
                if (!$fromHttpUpload) {
                    @unlink($tmpPath);
                }
                self::ensureThumbnailForPath($existingPath, $requestedName, $thumbnailsDir);

                return [
                    'ok' => true,
                    'message' => 'تم',
                    'file_name' => $requestedName,
                    'replaced' => false,
                    'renamed' => false,
                    'requested_name' => $requestedName,
                    'already_exists' => true,
                ];
            }
        }

        $queuedName = MaterialImageSyncService::findQueuedFileNameByHash($incomingHash);
        if ($queuedName !== null) {
            $queuedPath = self::safeJoin($imagesDir, $queuedName);
            if ($queuedPath !== null && is_file($queuedPath)) {
                $queuedHash = hash_file('sha256', $queuedPath);
                if (is_string($queuedHash) && strtolower($queuedHash) === $incomingHash) {
                    if (!$fromHttpUpload) {
                        @unlink($tmpPath);
                    }

                    return [
                        'ok' => true,
                        'message' => 'تم',
                        'file_name' => $queuedName,
                        'replaced' => false,
                        'renamed' => strcasecmp($queuedName, $requestedName) !== 0,
                        'requested_name' => $requestedName,
                        'already_exists' => true,
                    ];
                }
            }
        }

        $localName = self::findLocalFileNameByHashNearName($imagesDir, $incomingHash, $requestedName);
        if ($localName !== null) {
            if (!$fromHttpUpload) {
                @unlink($tmpPath);
            }

            return [
                'ok' => true,
                'message' => 'تم',
                'file_name' => $localName,
                'replaced' => false,
                'renamed' => strcasecmp($localName, $requestedName) !== 0,
                'requested_name' => $requestedName,
                'already_exists' => true,
            ];
        }

        return null;
    }

    private static function findLocalFileNameByHashNearName(string $directory, string $sha256, string $requestedName): ?string
    {
        if (!is_dir($directory)) {
            return null;
        }

        $base = pathinfo($requestedName, PATHINFO_FILENAME);
        $extension = strtolower(pathinfo($requestedName, PATHINFO_EXTENSION));
        if ($base === '') {
            return null;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!self::isListableFileName($entry)) {
                continue;
            }
            if ($extension !== '' && strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== $extension) {
                continue;
            }
            $entryBase = pathinfo($entry, PATHINFO_FILENAME);
            if ($entryBase !== $base && !str_starts_with($entryBase, $base . '_')) {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }

            $hash = hash_file('sha256', $path);
            if (is_string($hash) && strtolower($hash) === $sha256) {
                return $entry;
            }
        }

        return null;
    }

    private static function ensureThumbnailForPath(string $sourcePath, string $fileName, string $thumbnailsDir): void
    {
        $thumbPath = self::safeJoin($thumbnailsDir, $fileName);
        if ($thumbPath === null || is_file($thumbPath)) {
            return;
        }

        try {
            if (!self::generateThumbnail($sourcePath, $thumbPath)) {
                @copy($sourcePath, $thumbPath);
            }
        } catch (Throwable) {
            @copy($sourcePath, $thumbPath);
        }
    }

    public static function renameLocalCopy(string $fromFileName, string $toFileName): bool
    {
        $fromFileName = self::sanitizeFileName($fromFileName);
        $toFileName = self::sanitizeFileName($toFileName);
        if ($fromFileName === '' || $toFileName === '' || strcasecmp($fromFileName, $toFileName) === 0) {
            return true;
        }

        $settings = self::settings();
        $ok = true;
        foreach ([
            [$settings['images_dir'], false],
            [$settings['thumbnails_dir'], true],
        ] as [$directory, $thumb]) {
            $fromPath = self::safeJoin($directory, $fromFileName);
            $toPath = self::safeJoin($directory, $toFileName);
            if ($fromPath === null || $toPath === null || !is_file($fromPath)) {
                continue;
            }
            if (is_file($toPath)) {
                continue;
            }
            if (!@rename($fromPath, $toPath)) {
                $ok = @copy($fromPath, $toPath) && @unlink($fromPath);
            }
        }

        return $ok;
    }

    private static function availableFileName(string $directory, string $fileName): string
    {
        $fileName = self::sanitizeFileName($fileName);
        if ($fileName === '') {
            return $fileName;
        }

        $base = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $candidate = $fileName;
        $counter = 1;

        while (true) {
            $path = self::safeJoin($directory, $candidate);
            if ($path === null || !is_file($path)) {
                return $candidate;
            }

            $suffix = '_' . $counter;
            $candidate = $extension !== ''
                ? $base . $suffix . '.' . $extension
                : $base . $suffix;
            $counter++;
        }
    }

    /** @return list<string> */
    private static function fileNamesFromAmineApi(string $imageGuid): array
    {
        if (isset(self::$fileNameByGuid[$imageGuid])) {
            return self::$fileNameByGuid[$imageGuid];
        }

        try {
            $response = ApiClient::get('/api/material-images/' . rawurlencode($imageGuid));
            if (!($response['ok'] ?? false)) {
                return [];
            }

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $candidates = self::fileNameCandidates(
                (string) ($data['storedFileName'] ?? ''),
                (string) ($data['fileName'] ?? ''),
                (string) ($data['imagePath'] ?? ''),
                (string) ($data['thumbnailName'] ?? '')
            );
            if ($candidates === []) {
                return [];
            }

            self::$fileNameByGuid[$imageGuid] = $candidates;

            return $candidates;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private static function fileNameCandidates(string ...$values): array
    {
        $candidates = [];
        foreach ($values as $value) {
            $lookup = self::lookupFileName($value);
            if ($lookup !== '') {
                $candidates[] = $lookup;
            }
            $sanitized = self::sanitizeFileName($value);
            if ($sanitized !== '' && $sanitized !== $lookup) {
                $candidates[] = $sanitized;
            }
        }

        return array_values(array_unique($candidates));
    }

    private static function lookupFileName(string $value): string
    {
        $value = str_replace('\\', '/', trim($value));
        $value = basename($value);
        if ($value === '' || str_contains($value, '..')) {
            return '';
        }

        return $value;
    }

    private static function findFileInDirectory(string $directory, string $fileName, bool $allowDirectoryScan = true): ?string
    {
        $fileName = self::lookupFileName($fileName);
        if ($fileName === '' || !is_dir($directory)) {
            return null;
        }

        $path = self::safeJoin($directory, $fileName);
        if ($path !== null && is_file($path)) {
            return $path;
        }

        if (!$allowDirectoryScan) {
            return null;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (strcasecmp($entry, $fileName) === 0) {
                $match = self::safeJoin($directory, $entry);
                if ($match !== null && is_file($match)) {
                    return $match;
                }
            }
        }

        return null;
    }

    private static function generateThumbnail(string $sourcePath, string $targetPath): bool
    {
        if (!function_exists('imagecreatetruecolor')) {
            return false;
        }

        $mime = self::detectMime($sourcePath);
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/png' => @imagecreatefrompng($sourcePath),
            'image/gif' => @imagecreatefromgif($sourcePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default => false,
        };

        if ($image === false) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width <= 0 || $height <= 0) {
            return false;
        }

        $ratio = min(self::THUMB_MAX / $width, self::THUMB_MAX / $height, 1.0);
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        $thumb = imagecreatetruecolor($newWidth, $newHeight);
        if ($thumb === false) {
            return false;
        }

        if ($mime === 'image/png' || $mime === 'image/gif') {
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
        }

        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $saved = match ($mime) {
            'image/jpeg' => imagejpeg($thumb, $targetPath, 85),
            'image/png' => imagepng($thumb, $targetPath),
            'image/gif' => imagegif($thumb, $targetPath),
            'image/webp' => function_exists('imagewebp') ? imagewebp($thumb, $targetPath, 85) : false,
            default => false,
        };

        return (bool) $saved;
    }

    private static function sanitizeFileName(string $fileName): string
    {
        $fileName = str_replace('\\', '/', trim($fileName));
        $fileName = basename($fileName);
        $fileName = preg_replace('/[^\w\-. \x{0600}-\x{06FF}]+/u', '_', $fileName) ?? '';

        return trim($fileName);
    }

    private static function isAllowedFileName(string $fileName): bool
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return in_array($extension, self::ALLOWED_EXTENSIONS, true);
    }

    private static function isListableFileName(string $fileName): bool
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return in_array($extension, self::LISTABLE_EXTENSIONS, true);
    }

    private static function thumbnailPath(string $fileName, string $thumbnailsDir): string
    {
        return $thumbnailsDir . DIRECTORY_SEPARATOR . self::sanitizeFileName($fileName);
    }

    private static function resolveDirectory(string $configured, string $defaultRelative): string
    {
        $configured = trim($configured);
        if ($configured !== '') {
            return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configured), DIRECTORY_SEPARATOR);
        }

        return rtrim(Config::storagePath(), '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $defaultRelative);
    }

    private static function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }

        return mkdir($directory, 0775, true) || is_dir($directory);
    }

    private static function safeJoin(string $directory, string $fileName): ?string
    {
        $directory = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $directory), DIRECTORY_SEPARATOR);
        $fileName = self::lookupFileName($fileName);
        if ($directory === '' || $fileName === '') {
            return null;
        }

        $full = $directory . DIRECTORY_SEPARATOR . $fileName;
        $realDir = realpath($directory);
        if ($realDir === false) {
            $realDir = $directory;
        }

        $realFull = realpath($full);
        if ($realFull === false) {
            $realFull = $full;
        }

        if (!str_starts_with(str_replace('\\', '/', $realFull), str_replace('\\', '/', $realDir))) {
            return null;
        }

        return $full;
    }

    private static function detectMime(string $path): string
    {
        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }

        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    private static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم الملف أكبر من المسموح.',
            UPLOAD_ERR_PARTIAL => 'رفع جزئي فقط.',
            UPLOAD_ERR_NO_FILE => 'لم يُرفع ملف.',
            default => 'فشل رفع الملف.',
        };
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, int|string|bool|null>
     */
    private static function buildMaterialsApiQuery(array $filters): array
    {
        $query = [];

        $search = trim((string) ($filters['search'] ?? ($filters['keyword'] ?? '')));
        if ($search !== '') {
            $query['keyword'] = $search;
        }

        foreach ([
            'material_types' => 'materialTypes',
            'age_categories' => 'ageCategories',
            'manufacturers' => 'manufacturers',
            'size_ranges' => 'sizeRanges',
            'country_origins' => 'countryOfOrigins',
            'store_guids' => 'storeGuids',
            'group_guids' => 'groupGuids',
        ] as $inputKey => $apiKey) {
            $values = self::normalizeFilterValues($filters[$inputKey] ?? null);
            if ($values !== []) {
                $query[$apiKey] = implode(',', $values);
            }
        }

        $hasImage = $filters['has_image'] ?? true;
        if ($hasImage === true || $hasImage === '1' || $hasImage === 1 || $hasImage === 'true') {
            $query['hasImage'] = 'true';
        } elseif ($hasImage === false || $hasImage === '0' || $hasImage === 0 || $hasImage === 'false') {
            $query['hasImage'] = 'false';
        }

        $isAvailable = $filters['is_available'] ?? null;
        if ($isAvailable === true || $isAvailable === '1' || $isAvailable === 1 || $isAvailable === 'true') {
            $query['isAvailable'] = 'true';
        } elseif ($isAvailable === false || $isAvailable === '0' || $isAvailable === 0 || $isAvailable === 'false') {
            $query['isAvailable'] = 'false';
        }

        return $query;
    }

    /**
     * @param array<string, int|string|bool|null> $apiQuery
     * @return array{
     *   ok: bool,
     *   message: string,
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   page_size: int,
     *   total_count: int|null,
     *   has_more: bool
     * }
     */
    private static function browseMaterialsWithLocalFilter(
        array $apiQuery,
        string $localStatus,
        int $page,
        int $pageSize
    ): array {
        $skip = ($page - 1) * $pageSize;
        $collected = [];
        $matchedIndex = 0;
        $apiPage = 1;
        $apiPageSize = 50;
        $hasMoreApi = true;
        $hasMore = false;

        while ($hasMoreApi && count($collected) < $pageSize && $apiPage <= 80) {
            $apiQuery['page'] = $apiPage;
            $apiQuery['pageSize'] = $apiPageSize;

            try {
                $response = ApiClient::get('/api/materials', $apiQuery, 45);
            } catch (Throwable $exception) {
                return self::browseError('تعذر الاتصال بـ API المواد: ' . $exception->getMessage());
            }

            if (!($response['ok'] ?? false)) {
                return self::browseError('تعذر جلب المواد من API (رمز ' . (int) ($response['status'] ?? 0) . ').');
            }

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
            $totalCount = max(0, (int) ($data['totalCount'] ?? $data['TotalCount'] ?? 0));
            $hasMoreApi = ($apiPage * $apiPageSize) < $totalCount;

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $mapped = self::mapBrowseRow($row);
                if (!self::matchesLocalStatus($mapped, $localStatus)) {
                    continue;
                }

                if ($matchedIndex >= $skip && count($collected) < $pageSize) {
                    $collected[] = $mapped;
                }
                $matchedIndex++;

                if (count($collected) === $pageSize) {
                    $hasMore = true;
                    break 2;
                }
            }

            $apiPage++;
        }

        return [
            'ok' => true,
            'message' => '',
            'items' => $collected,
            'page' => $page,
            'page_size' => $pageSize,
            'total_count' => null,
            'has_more' => $hasMore,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function mapBrowseRow(array $row): array
    {
        $materialGuid = trim((string) ($row['materialGuid'] ?? $row['MaterialGuid'] ?? ''));
        $imageGuid = trim((string) ($row['productImageGuid'] ?? $row['ProductImageGuid'] ?? ''));
        $name = trim((string) ($row['name'] ?? $row['Name'] ?? ''));
        $code = trim((string) ($row['materialCode'] ?? $row['MaterialCode'] ?? ''));
        $storedFileName = '';

        $localPath = null;
        if ($imageGuid !== '') {
            // Local-only: never call Amine per row here (browse/filter would hang for minutes).
            $localPath = self::resolvePathForGuid($imageGuid, false, true);
            $candidates = self::$fileNameByGuid[$imageGuid] ?? [];
            if ($candidates !== []) {
                $storedFileName = (string) $candidates[0];
            }
        }

        return [
            'material_guid' => $materialGuid,
            'image_guid' => $imageGuid,
            'name' => $name,
            'material_code' => $code,
            'material_type' => trim((string) ($row['materialType'] ?? $row['MaterialType'] ?? '')),
            'manufacturer' => trim((string) ($row['manufacturer'] ?? $row['Manufacturer'] ?? '')),
            'age_category' => trim((string) ($row['ageCategory'] ?? $row['AgeCategory'] ?? '')),
            'has_local' => $localPath !== null,
            'stored_file_name' => $storedFileName,
            'preview_url' => $imageGuid !== '' ? self::imageGuidUrl($imageGuid, true) : '',
            'local_preview_url' => $storedFileName !== '' ? self::publicUrl($storedFileName, true) : '',
        ];
    }

    /** @param array<string, mixed> $row */
    private static function matchesLocalStatus(array $row, string $localStatus): bool
    {
        return match ($localStatus) {
            'on_site' => !empty($row['has_local']),
            'missing' => !empty($row['image_guid']) && empty($row['has_local']),
            default => true,
        };
    }

    /** @return list<string> */
    private static function normalizeFilterValues(mixed $value): array
    {
        if (is_string($value)) {
            $parts = preg_split('/[,|\n]+/u', $value) ?: [];
        } elseif (is_array($value)) {
            $parts = $value;
        } else {
            return [];
        }

        $normalized = [];
        foreach ($parts as $part) {
            $item = trim((string) $part);
            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function countListableFilesInDirectory(string $directory): int
    {
        if (!is_dir($directory)) {
            return 0;
        }

        $count = 0;
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path) && self::isListableFileName($entry)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{
     *   ok: bool,
     *   message: string,
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   page_size: int,
     *   total_count: int|null,
     *   has_more: bool
     * }
     */
    private static function browseError(string $message): array
    {
        return [
            'ok' => false,
            'message' => $message,
            'items' => [],
            'page' => 1,
            'page_size' => 24,
            'total_count' => 0,
            'has_more' => false,
        ];
    }
}
