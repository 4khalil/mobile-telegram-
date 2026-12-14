# موقع إدارة وبيع شاشات الهواتف عبر تيليقرام (PHP)

تطبيق ويب متكامل بلغة **PHP 8.1+** مع قاعدة بيانات SQLite (`inventory.db`) لإدارة مخزون شاشات الهواتف، طلبات بوت تيليقرام، الفواتير والفوائد، جاهز للتشغيل محلياً أو الرفع على استضافة ويب.

## الملفات الرئيسية للمشروع
- `login.php` — واجهة تسجيل الدخول وإعداد حساب المدير لأول مرة (مع حماية CSRF وتقييد محاولات الدخول الخاطئة).
- `index.php` — لوحة التحكم الكاملة بواجهة عربية (RTL) محمية بتسجيل الدخول.
- `api.php` — واجهة البرمجة (JSON REST API) المحمية بالجلسات ورمز CSRF.
- `bot_worker.php` — عامل تشغيل بوت تيليقرام (يدعم التشغيل المستمر بالخلفية أو التشغيل بوضع `--once` عبر Cron Job).
- `php_src/` — الوحدات البرمجية (`Config.php`, `Models.php`, `Database.php`, `Formatters.php`, `TelegramService.php`, `BotProcessManager.php`).
- `assets/` — واجهة المستخدم (`app.js`, `style.css`).
- `.htaccess` و`php_src/.htaccess` و`tests_php/.htaccess` — حماية قاعدة البيانات والملفات الداخلية على Apache / LiteSpeed.
- `Dockerfile` و`docker-entrypoint.sh` و`composer.json` و`nginx.conf.example` و`.env.example` — ملفات جاهزة للاستضافات السحابية وVPS.

## المتطلبات
- **PHP 8.1 أو أحدث** مع تفعيل الإضافات التالية:
  - `pdo_sqlite`
  - `curl`
  - `mbstring`
  - `openssl`

## 1. التشغيل المحلي (Windows)
- شغّل `run_web.bat` (أو نفّذ `php -S 127.0.0.1:8000` ثم افتح `http://127.0.0.1:8000`).

## 2. الرفع على استضافة مشتركة (cPanel / Hostinger / Apache)
1. ارفع جميع الملفات مع `inventory.db` إلى مجلد الموقع (مثل `public_html`).
2. تأكد من أن مجلد الموقع وملف `inventory.db` قابلان للكتابة (تصريح `755` أو `775` للمجلد و`664` لـ `inventory.db`).
3. افتح رابط موقعك من المتصفح: سيطلب منك **تعيين كلمة مرور للمدير لأول مرة** لحماية لوحة التحكم.
4. لتشغيل بوت تيليقرام:
   - إذا كانت الاستضافة تسمح بالعمليات الخلفية (`exec`) يمكنك تشغيله مباشرة من زر **▶ تشغيل البوت (Polling)** في تبويب بوت تيليقرام.
   - إذا كانت الاستضافة تعطل `exec` (شائع في الاستضافات المشتركة)، أضف **Cron Job** كل دقيقة (`* * * * *`) بالأمر الظاهر في تبويب **⚙️ الإعدادات ← 🩺 جاهزية الاستضافة والخادم**:
     ```bash
     php /path/to/public_html/bot_worker.php --once >/dev/null 2>&1
     ```

## 3. الرفع على VPS (Apache أو Nginx)
- **Apache**: فعّل `mod_rewrite` و`AllowOverride All` لحماية ملفات `inventory.db` و`php_src/`.
- **Nginx**: استخدم الإعدادات المرفقة في `nginx.conf.example`.
- يمكنك تشغيل البوت تلقائياً من لوحة التحكم أو عبر `systemd` / `supervisor` بتنفيذ `php /var/www/screenshop/bot_worker.php`.

## 4. الرفع على استضافة حاويات (Docker / Railway / Render / Fly.io)
- المشروع مزود بملف `Dockerfile` و`docker-entrypoint.sh` يتعرف تلقائياً على متغير المنفذ `$PORT`.
- متغيرات البيئة الاختيارية:
  - `APP_DB_PATH`: مسار مخصص لقاعدة البيانات (مثلاً داخل مجلد التخزين الدائم `/data/inventory.db`).
  - `APP_ADMIN_USER` و`APP_ADMIN_PASSWORD`: اسم مستخدم وكلمة مرور ثابتة للوحة التحكم عبر متغيرات البيئة.

## تشغيل الاختبارات
```bash
php tests_php/run_tests.php
```
