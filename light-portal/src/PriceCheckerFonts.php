<?php

declare(strict_types=1);

namespace LightPortal;

/**
 * Per-element font family and size for the local price-checker kiosk.
 * Size 0 keeps the current automatic size. An empty family keeps the current font.
 */
final class PriceCheckerFonts
{
    public const MIN_SIZE = 10;
    public const MAX_SIZE = 180;

    /**
     * @return array<string, array{label: string, group: string, selector: string, sample: string}>
     */
    public static function elements(): array
    {
        return [
            'product_name' => ['label' => 'اسم المنتج', 'group' => 'شاشة المنتج', 'selector' => '#product-badge-name', 'sample' => 'اسم المنتج'],
            'product_barcode' => ['label' => 'باركود المنتج ورمزه', 'group' => 'شاشة المنتج', 'selector' => '#product-barcode', 'sample' => '628100000001'],
            'syp_currency' => ['label' => 'شارة العملة السورية', 'group' => 'السعر السوري', 'selector' => '#price-card-sp .pc-price-card__currency', 'sample' => 'SYP'],
            'syp_unit_label' => ['label' => 'تسمية سعر القطعة السوري', 'group' => 'السعر السوري', 'selector' => '#price-card-sp .pc-price-stack__label', 'sample' => 'سعر القطعة'],
            'syp_unit_price' => ['label' => 'سعر القطعة السوري', 'group' => 'السعر السوري', 'selector' => '#price-sp-unit', 'sample' => '25,000'],
            'syp_unit_old' => ['label' => 'السعر السابق للقطعة السوري', 'group' => 'السعر السوري', 'selector' => '#price-sp-unit-old', 'sample' => '30,000 ل.س'],
            'syp_pack_label' => ['label' => 'تسمية سعر الطرد السوري', 'group' => 'السعر السوري', 'selector' => '#price-card-sp .pc-price-card__footer-label', 'sample' => 'سعر الطرد'],
            'syp_pack_price' => ['label' => 'سعر الطرد السوري', 'group' => 'السعر السوري', 'selector' => '#price-sp-box', 'sample' => '300,000 ل.س'],
            'syp_pack_old' => ['label' => 'السعر السابق للطرد السوري', 'group' => 'السعر السوري', 'selector' => '#price-sp-box-old', 'sample' => '360,000 ل.س'],
            'usd_currency' => ['label' => 'شارة العملة الدولارية', 'group' => 'السعر بالدولار', 'selector' => '#price-card-usd .pc-price-card__currency', 'sample' => 'USD'],
            'usd_unit_label' => ['label' => 'تسمية سعر القطعة بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-card-usd .pc-price-stack__label', 'sample' => 'سعر القطعة'],
            'usd_unit_price' => ['label' => 'سعر القطعة بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-usd-unit', 'sample' => '$2.50'],
            'usd_unit_old' => ['label' => 'السعر السابق للقطعة بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-usd-unit-old', 'sample' => '$3.00'],
            'usd_pack_label' => ['label' => 'تسمية سعر الطرد بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-card-usd .pc-price-card__footer-label', 'sample' => 'سعر الطرد'],
            'usd_pack_price' => ['label' => 'سعر الطرد بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-usd-box', 'sample' => '$30.00'],
            'usd_pack_old' => ['label' => 'السعر السابق للطرد بالدولار', 'group' => 'السعر بالدولار', 'selector' => '#price-usd-box-old', 'sample' => '$36.00'],
            'pack_fill_label' => ['label' => 'تسمية تعبئة الطرد', 'group' => 'بيانات إضافية', 'selector' => '#product-meta-row .pc-meta-card:not(.pc-meta-card--stock) .pc-meta-card__label', 'sample' => 'تعبئة الطرد'],
            'pack_fill_value' => ['label' => 'قيمة تعبئة الطرد', 'group' => 'بيانات إضافية', 'selector' => '#pcs-per-box', 'sample' => '12 قطعة'],
            'stock_label' => ['label' => 'تسمية المخزون', 'group' => 'بيانات إضافية', 'selector' => '#product-stock-card .pc-meta-card__label', 'sample' => 'المخزون'],
            'stock_value' => ['label' => 'قيمة المخزون', 'group' => 'بيانات إضافية', 'selector' => '#available-qty', 'sample' => '3 طرد + 2 قطعة'],
            'offer_discount' => ['label' => 'نسبة الخصم', 'group' => 'بيانات إضافية', 'selector' => '#product-offer-discount', 'sample' => '-15%'],
            'offer_badge' => ['label' => 'شارة العرض', 'group' => 'بيانات إضافية', 'selector' => '#product-offer-badge', 'sample' => 'عرض خاص'],
            'offer_title' => ['label' => 'عنوان العرض', 'group' => 'بيانات إضافية', 'selector' => '#product-offer-title', 'sample' => 'خصم نهاية الأسبوع'],
            'warehouse_button' => ['label' => 'زر معلومات المستودعات', 'group' => 'بيانات إضافية', 'selector' => '#product-info-btn', 'sample' => 'معلومات المستودعات'],
            'branch_name' => ['label' => 'اسم الفرع', 'group' => 'شاشة الانتظار', 'selector' => '.lp-pc-branch-name', 'sample' => 'الفرع الرئيسي'],
            'clock' => ['label' => 'الساعة والتاريخ', 'group' => 'شاشة الانتظار', 'selector' => '#clock', 'sample' => '12:30'],
            'scan_title' => ['label' => 'عنوان تعليمات المسح', 'group' => 'شاشة الانتظار', 'selector' => '.ss-scan-text h2', 'sample' => 'امسح الباركود لمعرفة السعر'],
            'scan_hint' => ['label' => 'نص تعليمات المسح', 'group' => 'شاشة الانتظار', 'selector' => '.ss-scan-text p', 'sample' => 'ضع المنتج أمام الماسح الضوئي'],
            'search_button' => ['label' => 'زر البحث', 'group' => 'شاشة الانتظار', 'selector' => '#open-search-btn', 'sample' => 'بحث'],
            'promo_heading' => ['label' => 'عنوان بطاقة الإعلان', 'group' => 'شاشة الانتظار', 'selector' => '#promo-card-header h2', 'sample' => 'عرض مميز'],
            'promo_manufacturer' => ['label' => 'الشركة المصنعة في الإعلان', 'group' => 'شاشة الانتظار', 'selector' => '#promo-manufacturer', 'sample' => 'الشركة'],
            'promo_name' => ['label' => 'اسم المنتج في الإعلان', 'group' => 'شاشة الانتظار', 'selector' => '#promo-name', 'sample' => 'اسم المنتج'],
            'promo_syp_label' => ['label' => 'تسمية سعر الإعلان بالليرة', 'group' => 'شاشة الانتظار', 'selector' => '#promo-price-sp-label', 'sample' => 'ل.س'],
            'promo_syp_price' => ['label' => 'سعر الإعلان بالليرة', 'group' => 'شاشة الانتظار', 'selector' => '#promo-price-sp', 'sample' => '25,000'],
            'promo_usd_label' => ['label' => 'تسمية سعر الإعلان بالدولار', 'group' => 'شاشة الانتظار', 'selector' => '#promo-price-usd-label', 'sample' => 'USD'],
            'promo_usd_price' => ['label' => 'سعر الإعلان بالدولار', 'group' => 'شاشة الانتظار', 'selector' => '#promo-price-usd', 'sample' => '$2.50'],
            'error_title' => ['label' => 'عنوان رسالة الخطأ', 'group' => 'رسالة الخطأ', 'selector' => '#error-title', 'sample' => 'الباركود خاطئ'],
            'error_message' => ['label' => 'نص رسالة الخطأ', 'group' => 'رسالة الخطأ', 'selector' => '#error-message', 'sample' => 'يرجى المحاولة مرة أخرى'],
            'error_barcode' => ['label' => 'الباركود في رسالة الخطأ', 'group' => 'رسالة الخطأ', 'selector' => '#error-barcode', 'sample' => '628100000001'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function families(): array
    {
        return [
            '' => 'الافتراضي',
            'Tahoma' => 'Tahoma',
            'Arial' => 'Arial',
            'Segoe UI' => 'Segoe UI',
            'Traditional Arabic' => 'Traditional Arabic',
            'Simplified Arabic' => 'Simplified Arabic',
            'Cairo' => 'Cairo',
            'Noto Sans Arabic' => 'Noto Sans Arabic',
            'Times New Roman' => 'Times New Roman',
            'Courier New' => 'Courier New',
        ];
    }

    /**
     * @return array<string, array{family: string, size: int}>
     */
    public static function defaults(): array
    {
        $out = [];
        foreach (array_keys(self::elements()) as $key) {
            $out[$key] = ['family' => '', 'size' => 0];
        }

        return $out;
    }

    /**
     * @return array<string, array{family: string, size: int}>
     */
    public static function normalize(mixed $raw): array
    {
        $out = self::defaults();
        if (!is_array($raw)) {
            return $out;
        }

        $families = self::families();
        foreach ($out as $key => $_) {
            $row = $raw[$key] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $family = trim((string) ($row['family'] ?? ''));
            if (!array_key_exists($family, $families)) {
                $family = '';
            }
            $size = 0;
            $sizeRaw = trim((string) ($row['size'] ?? ''));
            if ($sizeRaw !== '' && is_numeric($sizeRaw)) {
                $size = (int) $sizeRaw;
                if ($size < self::MIN_SIZE || $size > self::MAX_SIZE) {
                    $size = 0;
                }
            }
            $out[$key] = ['family' => $family, 'size' => $size];
        }

        return $out;
    }

    /**
     * @return array<string, array{family: string, size: int}>
     */
    public static function fromXml(mixed $node): array
    {
        if (!$node instanceof \SimpleXMLElement) {
            return self::defaults();
        }

        $raw = [];
        if (isset($node->item)) {
            foreach ($node->item as $item) {
                $key = trim((string) ($item['key'] ?? ''));
                if ($key === '') {
                    continue;
                }
                $raw[$key] = [
                    'family' => (string) ($item->family ?? ''),
                    'size' => (string) ($item->size ?? ''),
                ];
            }
        }

        return self::normalize($raw);
    }

    /**
     * @param array<string, array{family: string, size: int}> $fonts
     */
    public static function writeXml(\SimpleXMLElement $parent, array $fonts): void
    {
        $fonts = self::normalize($fonts);
        $node = $parent->addChild('fonts');
        foreach ($fonts as $key => $row) {
            if ($row['family'] === '' && $row['size'] === 0) {
                continue;
            }
            $item = $node->addChild('item');
            $item->addAttribute('key', $key);
            if ($row['family'] !== '') {
                $item->addChild('family', $row['family']);
            }
            if ($row['size'] > 0) {
                $item->addChild('size', (string) $row['size']);
            }
        }
    }

    /**
     * @param array<string, array{family: string, size: int}> $fonts
     */
    public static function stylesheetUrl(array $fonts): string
    {
        $families = [];
        foreach (self::normalize($fonts) as $row) {
            if ($row['family'] === 'Cairo' || $row['family'] === 'Noto Sans Arabic') {
                $families[$row['family']] = true;
            }
        }
        if ($families === []) {
            return '';
        }

        $parts = [];
        foreach (array_keys($families) as $family) {
            $parts[] = 'family=' . rawurlencode($family) . ':wght@400;600;700;800';
        }

        return 'https://fonts.googleapis.com/css2?' . implode('&', $parts) . '&display=swap';
    }

    /**
     * @param array<string, array{family: string, size: int}> $fonts
     */
    public static function css(array $fonts): string
    {
        $fonts = self::normalize($fonts);
        $rules = [];
        $customNameSize = false;

        foreach (self::elements() as $key => $element) {
            $row = $fonts[$key];
            $decls = [];
            if ($row['family'] !== '') {
                $decls[] = 'font-family:' . self::cssFamily($row['family']) . ' !important';
            }
            if ($row['size'] > 0) {
                $decls[] = 'font-size:' . $row['size'] . 'px !important';
                if ($key === 'product_name') {
                    $customNameSize = true;
                }
            }
            if ($decls === []) {
                continue;
            }
            $rules[] = $element['selector'] . '{' . implode(';', $decls) . '}';
        }

        if ($customNameSize) {
            $rules[] = '#state-product .pc-product-header{height:auto!important;min-height:clamp(4.25rem,12vh,7rem);padding-top:.45rem!important;padding-bottom:.7rem!important}';
        }

        return implode("\n", $rules);
    }

    public static function cssFamily(string $family): string
    {
        $quoted = '"' . str_replace(['"', '\\'], '', $family) . '"';
        if ($family === 'Cairo' || $family === 'Noto Sans Arabic') {
            return $quoted . ', Tahoma, sans-serif';
        }
        if ($family === 'Courier New') {
            return $quoted . ', ui-monospace, monospace';
        }

        return $quoted . ', Tahoma, sans-serif';
    }
}
