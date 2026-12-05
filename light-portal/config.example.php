<?php

declare(strict_types=1);

/**
 * انسخ هذا الملف إلى config.php وعدّل القيم على جهاز الأمين.
 * لا ترفع config.php إلى Git.
 */
return [
    // ExistingDb.Api على جهاز الأمين (عادة localhost)
    'amine_api_base_url' => 'http://127.0.0.1:5000',
    'amine_api_username' => 'portal-service',
    'amine_api_password' => 'change-me',

    // مجلد صور المواد على القرص المحلي (GUID.ext)
    // مثال Windows: C:\portal-data\material-images
    'material_images_dir' => __DIR__ . '/storage/material-images',

    // سحب الصورة من Amine عند غياب الملف المحلي
    'image_on_demand_pull' => true,

    // عنوان اختياري للبورتال الرئيسي — إن تعذّر الوصول يُعرض شريط «وضع محلي»
    'main_portal_url' => '',

    'app_name' => 'جاويش — كتالوج المعرض',
    'page_size' => 24,

    // قيم افتراضية لفاحص الأسعار — تُستبدل بما يُحفظ في storage/local-settings.xml من صفحة الإعدادات
    'price_checker' => [
        'enabled' => true,
        'page_title_ar' => 'فاحص الأسعار',
        'display_seconds' => 5,
        'error_display_seconds' => 5,
        'slideshow_enabled' => true,
        'slideshow_count' => 5,
        'slideshow_interval_ms' => 20000,
        'slideshow_show_price' => true,
        'show_product_image' => true,
    ],
];
