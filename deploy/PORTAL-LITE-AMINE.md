# المتجر المحلي على جهاز الأمين

> **المسار الموصى به الآن:** [`store-lite/README.md`](../store-lite/README.md)  
> متجر خفيف + فلاتر + سلة محلية **بدون PostgreSQL**.

---

# (قديم) Portal Lite الكامل على جهاز الأمين

نسخة من الموقع الكامل بوضع `PORTAL_LITE=1` — أثقل وتحتاج PostgreSQL. مذكورة للتوافق فقط.

| مسموح | ممنوع |
|--------|--------|
| تصفح، أسعار، كميات حية من Amine | إرسال الطلب |
| سلة للمراجعة | الاعتماد على `jawishco.sy` أو IP عام للـ API |
| برايس تشيكر (`/price-checker.php`) | |

الموقع العام على Linux **لا يتأثر** — Lite تثبيت منفصل بإعداد `PORTAL_LITE=1`.

---

## المتطلبات على جهاز الأمين

1. ExistingDb.Api يعمل محلياً (مثلاً `http://127.0.0.1:9090` أو `:5000`)
2. PostgreSQL لـ `portal_db` (انظر `WINDOWS-IIS-LOCAL.md`)
3. PHP + IIS يخدّم مجلد `portal/public` على منفذ LAN (مثلاً `8080`)

---

## إعداد `.env` (Lite)

```env
PORTAL_LITE=1
PORTAL_APP_URL=http://192.168.1.10:8080
AMINE_API_BASE_URL=http://127.0.0.1:9090
AMINE_API_USERNAME=portal-service
AMINE_API_PASSWORD=...
PORTAL_DB_HOST=127.0.0.1
PORTAL_DB_PORT=5432
PORTAL_DB_NAME=portal_db
PORTAL_DB_USER=portal
PORTAL_DB_PASSWORD=...
PORTAL_FORCE_HTTPS=
```

استبدل `192.168.1.10` بـ IP جهاز الأمين على الشبكة المحلية، ومنفذ API بالمنفذ الفعلي.

---

## النشر السريع

بعد تجهيز PostgreSQL و IIS حسب `WINDOWS-IIS-LOCAL.md`:

```powershell
cd C:\path\to\repo
git checkout main
git pull origin main

# انشر portal إلى مجلد IIS (مثال)
.\deploy\portal\publish.ps1
```

ثم عدّل `.env` في مجلد النشر كما فوق، وأعد تدوير PHP / IIS.

افتح من جهاز داخل الشبكة:

- المتجر: `http://192.168.1.10:8080/store.php`
- برايس تشيكر: `http://192.168.1.10:8080/price-checker.php`

---

## برايس تشيكر

1. من لوحة التحكم على نفس النسخة Lite: فعّل برايس تشيكر
2. أضف IPs أجهزة المسح/الكاشير إلى قائمة السماح (أو السياسة المعتمدة لديكم)
3. تأكد أن lookup يصل لـ Amine عبر `127.0.0.1`

---

## التحقق

1. تظهر شارة «نسخة محلية (Lite)» أعلى الصفحات
2. يمكن إضافة أصناف للسلة
3. إرسال الطلب مرفوض (رسالة Lite)
4. قطع الإنترنت عن الراوتر مع بقاء LAN → المتجر والبرايس تشيكر يعملان عبر IP المحلي

---

## ملاحظات المرحلة 1

- الكميات من Amine فقط (بدون خصم محجوز الموقع العام)
- السلة غير متزامنة مع `jawishco.sy`
- لا تفتح منفذ Lite على الإنترنت — اربطه على LAN فقط عبر الجدار الناري
