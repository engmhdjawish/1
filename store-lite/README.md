# Store Lite — متجر محلي خفيف على جهاز الأمين

تطبيق صغير مستقل عن Portal الكامل:

- متجر + فلاتر + أسعار وكميات حية من Amine
- سلة في المتصفح (`localStorage`)
- **لا إرسال طلب**
- **لا PostgreSQL**

يتكون من ملفات ثابتة + ملف PHP واحد (`api.php`) كبروكسي لتسجيل الدخول إلى Amine وإخفاء كلمة المرور عن المتصفح.

---

## المتطلبات على جهاز الأمين

1. ExistingDb.Api يعمل محلياً (مثال `http://127.0.0.1:9090`)
2. PHP مربوط بـ IIS (FastCGI) — يكفي لتشغيل `api.php`
3. حساب خدمة Amine بصلاحية قراءة المواد

لا حاجة لقاعدة portal_db.

---

## الإعداد

```powershell
cd C:\path\to\repo\store-lite
copy config.example.php config.php
notepad config.php
```

عدّل:

```php
'amine_api_base_url' => 'http://127.0.0.1:9090',
'amine_api_username' => 'portal-service',
'amine_api_password' => '...',
```

---

## نشر IIS

1. IIS Manager → Add Website  
   - Name: `StoreLite`  
   - Physical path: `...\store-lite\public`  
   - Binding: `http` على IP الشبكة المحلية + منفذ (مثال `8088`)
2. تأكد أن Handler `*.php` يعمل على هذا الموقع (نفس ربط PHP السابق)
3. افتح من جهاز على الشبكة:

`http://IP-الأمين:8088/`

---

## التحقق

1. تظهر المواد والأسعار من الأمين
2. الفلاتر تعمل
3. الإضافة للسلة تُحفظ بعد تحديث الصفحة
4. زر إرسال الطلب معطّل
5. قطع الإنترنت عن الراوتر مع بقاء LAN → الصفحة تعمل عبر IP المحلي

---

## ملاحظة عن Portal Lite القديم

وضع `PORTAL_LITE` داخل Portal الكامل أثقل (يحتاج PostgreSQL).  
**Store Lite** هو المسار الموصى به للتجربة السريعة عند انقطاع الإنترنت.
