# نشر Light Portal على جهاز الأمين

كتالوج معرض محلي **منفصل** عن البورتال الرئيسي. لا يحتاج PostgreSQL ولا يعدّل `portal/`.

| المكوّن | المطلوب |
|---------|---------|
| Light Portal | PHP 8.2+ (`curl`) على IIS أو `php -S` |
| Amine API | ExistingDb.Api على نفس الجهاز (عادة المنفذ `5000`) |
| الصور | مجلد محلي لملفات `{guid}.jpg` / `.png` / … |
| PostgreSQL | **غير مطلوب** |

---

## 1) جلب الكود

على جهاز الأمين (بعد دمج الـ PR أو من الفرع):

```powershell
cd C:\path\to\repo
git pull
```

المجلد: `light-portal\`

---

## 2) إعداد `config.php`

```powershell
cd light-portal
copy config.example.php config.php
notepad config.php
```

| المفتاح | القيمة |
|---------|--------|
| `amine_api_base_url` | `http://127.0.0.1:5000` |
| `amine_api_username` | حساب الخدمة (`portal-service` أو ما يعادله) |
| `amine_api_password` | كلمة مرور الحساب |
| `material_images_dir` | مسار صور المواد على القرص، مثل `D:\portal-data\material-images` |
| `image_on_demand_pull` | `true` لسحب الصورة من Amine عند غياب الملف المحلي |
| `main_portal_url` | اختياري — إن تعذّر الوصول يُعرض شريط «وضع محلي» |

صلاحيات حساب الخدمة: `materials.read` و `material-images.read`.

---

## 3) صلاحيات المجلدات

امنح هوية Application Pool في IIS (أو `IIS_IUSRS`) **قراءة وكتابة** على:

- `light-portal\storage`
- مجلد `material_images_dir`

---

## 4) نشر IIS (موصى به)

1. أنشئ **موقعًا جديدًا** منفصلًا عن البورتال الرئيسي.
2. **Physical path** = `...\light-portal\public`
3. اربط منفذًا محليًا، مثل `8090`.
4. تأكد أن PHP FastCGI يعمل لهذا الموقع (نفس أسلوب مواقع PHP الأخرى على السيرفر).
5. افتح من الشبكة الداخلية: `http://IP-الأمين:8090/store.php`  
   (الصفحة الرئيسية تحوّل إلى `store.php`)  
   فاحص الأسعار: `http://IP-الأمين:8090/price-checker.php`

ملف `light-portal\public\web.config` موجود كحد أدنى (صفحة افتراضية + تمرير أخطاء PHP).

---

## 5) تجربة سريعة بدون IIS

```powershell
cd light-portal\public
php -S 0.0.0.0:8090
```

ثم: `http://IP-الأمين:8090/`

---

## 6) التحقق

| فحص | المتوقع |
|------|---------|
| `http://IP-الأمين:8090/api.php?action=status` | JSON يوضح حالة Amine |
| الصفحة الرئيسية | شبكة مواد + فلاتر |
| `http://IP-الأمين:8090/price-checker.php` | شاشة فاحص الأسعار (مسح باركود + صورة) |
| `http://IP-الأمين:8090/price-checker-settings.php` | إعدادات محلية (XML): فروع، مستودعات كل فرع، السعر الظاهر، خط وحجم كل جزء، وخيارات الشاشة |
| `http://IP-الأمين:8090/price-checker.php?branch=branch-1` | شاشة فرع محدد |
| صورة مادة | تُحمَّل من القرص المحلي |
| إضافة للسلة | درج سلة للعرض أمام الموظف (بدون طلب) |

---

## ملاحظات

- السلة في `localStorage` بالمتصفح — للعرض فقط.
- لا تخلط جذر هذا الموقع مع جذر البورتال الرئيسي.
- التفاصيل المختصرة أيضاً في `light-portal/README.md`.
