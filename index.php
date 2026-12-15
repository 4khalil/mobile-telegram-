<?php
/**
 * Main RTL Arabic Web Dashboard for Phone Screen Inventory, Orders, Invoices, and Telegram Bot.
 */

declare(strict_types=1);

require_once __DIR__ . '/php_src/Config.php';
require_once __DIR__ . '/php_src/BotProcessManager.php';

app_session_start();

$db = new InventoryDatabase();
$auth = app_auth_status($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['auth_action'] ?? '') === 'logout') {
    if (app_verify_csrf((string)($_POST['csrf_token'] ?? ''))) {
        app_logout();
    }
    header('Location: login.php');
    exit;
}

if (!$auth['authenticated']) {
    header('Location: login.php');
    exit;
}

$settings = $db->loadSettings();
$shopName = htmlspecialchars((string)$settings['shop_name'], ENT_QUOTES, 'UTF-8');
$csrfToken = htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8');
$currentUser = $auth['current_user'] ?? ['username' => 'admin', 'display_name' => 'المدير'];
$currentUserLabel = htmlspecialchars(
    trim((string)($currentUser['display_name'] ?? '')) ?: (string)($currentUser['username'] ?? 'admin'),
    ENT_QUOTES,
    'UTF-8'
);
$isStaffUser = (($currentUser['role'] ?? 'admin') !== 'admin');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="csrf-token" content="<?= $csrfToken ?>" />
  <title>نظام إدارة وبيع شاشات الهواتف — <?= $shopName ?></title>
  <link rel="stylesheet" href="assets/style.css" />
</head>
<body class="<?= $isStaffUser ? 'role-staff' : '' ?>">
  <div class="app-container">
    <!-- Header -->
    <header class="top-header">
      <div class="brand-title">
        <div class="brand-icon">📱</div>
        <div>
          <h1 id="header-shop-name">نظام إدارة وبيع شاشات الهواتف — <?= $shopName ?></h1>
          <div class="brand-subtitle">لوحة التحكم الكاملة للمخزون والطلبات والفواتير وبوت تيليقرام</div>
        </div>
      </div>
      <div class="header-actions">
        <span class="badge badge-avail" id="header-user-badge">👤 <?= $currentUserLabel ?></span>
        <button type="button" class="btn btn-secondary" id="btn-refresh-all">🔄 تحديث الكل</button>
        <form method="post" action="index.php" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="auth_action" value="logout" />
          <button type="submit" class="btn btn-secondary">🚪 تسجيل الخروج</button>
        </form>
      </div>
    </header>

    <!-- Top Stats Bar -->
    <section class="stats-grid" aria-label="إحصائيات المخزون">
      <div class="stat-card">
        <div class="stat-title">إجمالي الأنواع</div>
        <div class="stat-value" id="stat-total-skus">0</div>
      </div>
      <div class="stat-card">
        <div class="stat-title">شاشات متوفرة</div>
        <div class="stat-value" id="stat-available">0</div>
      </div>
      <div class="stat-card">
        <div class="stat-title">غير متوفرة</div>
        <div class="stat-value" id="stat-out">0</div>
      </div>
      <div class="stat-card">
        <div class="stat-title">إجمالي القطع</div>
        <div class="stat-value" id="stat-units">0</div>
      </div>
      <div class="stat-card">
        <div class="stat-title">حالة بوت تيليقرام</div>
        <div class="stat-value status-stopped" id="stat-bot">متوقف</div>
      </div>
    </section>

    <!-- Tabs Navigation -->
    <nav class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn active" data-tab="inventory">📦 مخزون الشاشات</button>
      <button type="button" class="tab-btn" data-tab="orders" id="tab-btn-orders">🛒 الطلبات</button>
      <button type="button" class="tab-btn" data-tab="debts">💳 الديون</button>
      <button type="button" class="tab-btn admin-only" data-tab="invoices">🧾 الفواتير والفوائد</button>
      <button type="button" class="tab-btn admin-only" data-tab="reports">📊 التقارير</button>
      <button type="button" class="tab-btn admin-only" data-tab="telegram">🤖 بوت وقناة تيليقرام</button>
      <button type="button" class="tab-btn admin-only" data-tab="audit">📜 سجل العمليات</button>
      <button type="button" class="tab-btn" data-tab="settings">⚙️ الإعدادات</button>
      </nav>

    <!-- TAB 1: INVENTORY -->
    <section id="tab-inventory" class="tab-panel active">
      <div class="card">
        <div class="toolbar">
          <input
            type="text"
            id="inv-search"
            class="grow"
            placeholder="🔎 ابحث باسم الهاتف أو الموديل أو الجودة (مثال: A52 أو iPhone 13)..."
          />
          <label for="inv-brand-filter" class="form-label">الماركة:</label>
          <select id="inv-brand-filter">
            <option value="">كل الماركات</option>
          </select>
          <label class="checkbox-label">
            <input type="checkbox" id="inv-only-avail" />
            المتوفرة فقط
          </label>
        </div>

        <div class="toolbar">
          <button type="button" class="btn btn-success" id="btn-add-screen">➕ إضافة شاشة</button>
          <button type="button" class="btn" id="btn-edit-selected">✏️ تعديل</button>
          <button type="button" class="btn btn-warning" id="btn-sell-selected">➖ بيع قطعة (-1)</button>
          <button type="button" class="btn btn-secondary" id="btn-restock-selected">➕ زيادة قطعة (+1)</button>
          <button type="button" class="btn" id="btn-publish-selected">📢 نشر في القناة</button>
          <button type="button" class="btn btn-success" id="btn-broadcast-selected">📣 إرسال للمشتركين</button>
          <button type="button" class="btn btn-danger admin-only" id="btn-delete-selected">🗑 حذف</button>
        </div>

        <div class="toolbar">
          <button type="button" class="btn" id="btn-scan-code">📷 مسح باركود / QR</button>
          <button type="button" class="btn" id="btn-image-selected">🖼 صورة للشاشة المحددة</button>
          <button type="button" class="btn" id="btn-label-selected">🏷 ملصق QR للمحددة</button>
          <button type="button" class="btn" id="btn-label-all">🏷 ملصقات كل الشاشات</button>
          <input type="file" id="image-file-input" accept="image/jpeg,image/png,image/webp" hidden />
        </div>

        <div id="low-stock-banner" class="low-stock-banner" hidden></div>

        <div class="table-wrap">
          <table id="inventory-table">
            <thead>
              <tr>
                <th class="text-center">المعرف</th>
                <th>الماركة</th>
                <th>الموديل</th>
                <th>الجودة</th>
                <th class="text-center">السعر</th>
                <th class="text-center">الكمية</th>
                <th class="text-center">الحالة</th>
                <th>ملاحظات</th>
                <th class="text-center">إجراءات سريعة</th>
              </tr>
            </thead>
            <tbody id="inventory-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB 2: ORDERS -->
    <section id="tab-orders" class="tab-panel">
      <div class="card">
        <div class="toolbar">
          <label for="order-status-filter" class="form-label">تصفية حسب الحالة:</label>
          <select id="order-status-filter">
            <option value="">كل الطلبات</option>
            <option value="pending">⏳ قيد الانتظار</option>
            <option value="confirmed">✅ مؤكد</option>
            <option value="delivered">📦 تم التسليم</option>
            <option value="cancelled">❌ ملغى</option>
          </select>
          <button type="button" class="btn btn-secondary" id="btn-refresh-orders">🔄 تحديث</button>
          <span class="spacer"></span>
          <button type="button" class="btn btn-success" id="btn-order-confirm">✅ تأكيد الطلب</button>
          <button type="button" class="btn" id="btn-order-deliver">📦 تم التسليم</button>
          <button type="button" class="btn btn-warning" id="btn-order-cancel">❌ إلغاء الطلب</button>
          <button type="button" class="btn btn-danger" id="btn-order-delete">🗑 حذف</button>
        </div>

        <div class="table-wrap">
          <table id="orders-table">
            <thead>
              <tr>
                <th class="text-center">رقم الطلب</th>
                <th class="text-center">التاريخ</th>
                <th>الشاشة</th>
                <th>الجودة</th>
                <th class="text-center">السعر</th>
                <th>الزبون</th>
                <th class="text-center">الهاتف</th>
                <th>العنوان</th>
                <th class="text-center">الحالة</th>
                <th class="text-center">إجراءات</th>
              </tr>
            </thead>
            <tbody id="orders-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB 3: INVOICES & PROFITS -->
    <section id="tab-invoices" class="tab-panel admin-only">
      <div class="stats-grid">
        <div class="stat-card">
          <div class="stat-title">إجمالي المبيعات</div>
          <div class="stat-value" id="prof-sales">0 دج</div>
        </div>
        <div class="stat-card">
          <div class="stat-title">صافي الفوائد المحققة</div>
          <div class="stat-value profit-positive" id="prof-realized">0 دج</div>
        </div>
        <div class="stat-card">
          <div class="stat-title">إجمالي فواتير الشراء</div>
          <div class="stat-value" id="prof-purchases">0 دج</div>
        </div>
        <div class="stat-card">
          <div class="stat-title">الفائدة المتوقعة بالمخزون</div>
          <div class="stat-value" id="prof-expected">0 دج</div>
        </div>
      </div>

      <div class="card">
        <div class="toolbar">
          <button type="button" class="btn btn-success" id="btn-new-sale-invoice">🧾 فاتورة بيع جديدة</button>
          <button type="button" class="btn" id="btn-new-purchase-invoice">📥 فاتورة شراء جديدة</button>
          <button type="button" class="btn btn-secondary" id="btn-view-invoice">👁 عرض التفاصيل</button>
          <button type="button" class="btn btn-success" id="btn-broadcast-invoice">📣 إرسال للبوت (سلع جديدة)</button>
          <button type="button" class="btn btn-danger" id="btn-delete-invoice">🗑 حذف الفاتورة</button>
          <span class="spacer"></span>
          <label for="invoice-type-filter" class="form-label">تصفية:</label>
          <select id="invoice-type-filter">
            <option value="">كل الفواتير</option>
            <option value="sale">🧾 فاتورة بيع</option>
            <option value="purchase">📥 فاتورة شراء</option>
          </select>
        </div>

        <div class="table-wrap">
          <table id="invoices-table">
            <thead>
              <tr>
                <th class="text-center">رقم الفاتورة</th>
                <th class="text-center">التاريخ</th>
                <th class="text-center">النوع</th>
                <th>الزبون / المورد</th>
                <th class="text-center">الهاتف</th>
                <th class="text-center">الأصناف</th>
                <th class="text-center">الإجمالي</th>
                <th class="text-center">الفائدة</th>
                <th class="text-center">إجراءات</th>
              </tr>
            </thead>
            <tbody id="invoices-tbody"></tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <h2 class="card-title">📊 سجل المبيعات المحققة (مباشر + فواتير + طلبات)</h2>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th class="text-center">#</th>
                <th class="text-center">التاريخ</th>
                <th>الشاشة</th>
                <th class="text-center">الكمية</th>
                <th class="text-center">التكلفة</th>
                <th class="text-center">سعر البيع</th>
                <th class="text-center">الفائدة</th>
                <th class="text-center">المصدر</th>
              </tr>
            </thead>
            <tbody id="sales-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB 4: TELEGRAM BOT & CHANNEL -->
    <!-- TAB: DEBTS -->
    <section id="tab-debts" class="tab-panel">
      <div class="card">
        <h2 class="card-title">💳 بيع بالآجل (ديون الزبائن)</h2>
        <div class="stats-grid" style="margin-bottom:12px;">
          <div class="stat-card"><div class="stat-title">إجمالي الديون المتبقية</div><div class="stat-value profit-negative" id="debt-total-outstanding">0 دج</div></div>
          <div class="stat-card"><div class="stat-title">زبائن عليهم ديون</div><div class="stat-value" id="debt-open-customers">0</div></div>
        </div>
        <form id="debt-form" class="form-grid">
          <label class="form-label" for="debt-name">اسم الزبون:</label>
          <input type="text" id="debt-name" required />
          <label class="form-label" for="debt-phone">الهاتف:</label>
          <input type="text" id="debt-phone" />
          <label class="form-label" for="debt-screen">الشاشة (اختياري):</label>
          <select id="debt-screen"><option value="">— دين بدون شاشة —</option></select>
          <label class="form-label" for="debt-qty">الكمية:</label>
          <input type="number" id="debt-qty" min="1" value="1" />
          <label class="form-label" for="debt-total">المبلغ الإجمالي:</label>
          <input type="number" id="debt-total" min="1" step="100" required />
          <label class="form-label" for="debt-paid">المدفوع الآن:</label>
          <input type="number" id="debt-paid" min="0" step="100" value="0" />
          <label class="form-label" for="debt-note">ملاحظة:</label>
          <input type="text" id="debt-note" />
          <div class="full-row" style="display:flex; justify-content:flex-end;">
            <button type="submit" class="btn btn-success">💾 تسجيل الدين</button>
          </div>
        </form>
        <p style="font-size:12px; color:var(--text-muted); margin:8px 0 0;">عند اختيار شاشة تُخصم الكمية من المخزون وتُسجَّل الفائدة مباشرة عند البيع.</p>
      </div>
      <div class="card">
        <div class="table-wrap">
          <table style="min-width:760px;">
            <thead><tr>
              <th>#</th><th>الزبون</th><th>الشاشة</th><th class="text-center">الإجمالي</th>
              <th class="text-center">المدفوع</th><th class="text-center">المتبقي</th><th class="text-center">التاريخ</th><th class="text-center">إجراء</th>
            </tr></thead>
            <tbody id="debts-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TAB: REPORTS -->
    <section id="tab-reports" class="tab-panel">
      <div class="card">
        <div class="toolbar">
          <h2 class="card-title" style="margin:0;">📊 تقارير المبيعات والأرباح</h2>
          <span class="spacer"></span>
          <select id="report-days">
            <option value="7">آخر 7 أيام</option>
            <option value="30" selected>آخر 30 يوماً</option>
            <option value="90">آخر 90 يوماً</option>
          </select>
        </div>
        <div class="stats-grid" style="margin:12px 0;">
          <div class="stat-card"><div class="stat-title">المبيعات</div><div class="stat-value" id="rep-revenue">0 دج</div></div>
          <div class="stat-card"><div class="stat-title">الفائدة</div><div class="stat-value profit-positive" id="rep-profit">0 دج</div></div>
          <div class="stat-card"><div class="stat-title">القطع المباعة</div><div class="stat-value" id="rep-units">0</div></div>
        </div>
        <div id="report-chart" class="report-chart"></div>
      </div>
      <div class="card">
        <h3 class="card-title">🏆 الأكثر مبيعاً</h3>
        <div class="table-wrap">
          <table style="min-width:480px;">
            <thead><tr><th>الشاشة</th><th class="text-center">القطع</th><th class="text-center">المبيعات</th><th class="text-center">الفائدة</th></tr></thead>
            <tbody id="top-screens-tbody"></tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <h3 class="card-title">⬇️ تصدير إلى Excel (CSV)</h3>
        <div class="toolbar">
          <a class="btn" href="api.php?action=export_csv&type=sales">المبيعات</a>
          <a class="btn" href="api.php?action=export_csv&type=inventory">المخزون</a>
          <a class="btn" href="api.php?action=export_csv&type=orders">الطلبات</a>
          <a class="btn" href="api.php?action=export_csv&type=debts">الديون</a>
        </div>
      </div>
    </section>

    <!-- TAB: AUDIT -->
    <section id="tab-audit" class="tab-panel">
      <div class="card">
        <div class="toolbar">
          <h2 class="card-title" style="margin:0;">📜 سجل العمليات</h2>
          <span class="spacer"></span>
          <button type="button" class="btn btn-secondary" id="btn-reload-audit">🔄 تحديث</button>
        </div>
        <div class="table-wrap">
          <table style="min-width:640px;">
            <thead><tr><th class="text-center">الوقت</th><th>المستخدم</th><th>العملية</th><th>التفاصيل</th></tr></thead>
            <tbody id="audit-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <section id="tab-telegram" class="tab-panel admin-only">
      <div class="card">
        <h2 class="card-title">التحكم في بوت الرد التلقائي للزبائن</h2>
        <div class="toolbar">
          <button type="button" class="btn btn-success" id="btn-start-bot">▶ تشغيل البوت (Polling)</button>
          <button type="button" class="btn btn-danger" id="btn-stop-bot" disabled>⏹ إيقاف البوت</button>
          <span id="bot-detail-lbl" style="font-weight:600; color: var(--text-muted);">
            الحالة: متوقف — اضغط تشغيل ليبدأ البوت بالرد على استفسارات الزبائن.
          </span>
        </div>
      </div>

      <div class="card">
        <h2 class="card-title">النشر في قناة تيليقرام</h2>
        <div class="toolbar">
          <button type="button" class="btn" id="btn-pub-avail">📢 نشر قائمة الشاشات المتوفرة في القناة</button>
          <button type="button" class="btn btn-secondary" id="btn-pub-all">📋 نشر كل القائمة (المتوفر وغير المتوفر)</button>
        </div>
      </div>

      <div class="card">
        <h2 class="card-title">📣 إرسال رسالة جماعية لجميع المشتركين</h2>
        <div style="margin-bottom: 10px;">
          <textarea
            id="broadcast-input"
            rows="3"
            style="width:100%;"
            placeholder="اكتب الرسالة هنا (مثلاً: وصول دفعة جديدة من شاشات Samsung و iPhone بأسعار خاصة)..."
          ></textarea>
        </div>
        <div class="toolbar" style="margin-bottom:0;">
          <span id="sub-count-lbl" style="font-weight:700;">المشتركون المسجلون في البوت: 0</span>
          <span class="spacer"></span>
          <label class="checkbox-label">
            <input type="checkbox" id="broadcast-channel-chk" />
            نشر نسخة في القناة أيضاً
          </label>
          <button type="button" class="btn" id="btn-broadcast-new">🆕 إرسال أحدث السلع للمشتركين</button>
          <button type="button" class="btn btn-success" id="btn-broadcast-msg">📣 إرسال للجميع</button>
        </div>
      </div>

      <div class="card">
        <div class="toolbar" style="margin-bottom:8px;">
          <h2 class="card-title" style="margin:0; border:none; padding:0;">سجل نشاط البوت والقناة (مباشر)</h2>
          <span class="spacer"></span>
          <button type="button" class="btn btn-sm btn-secondary" id="btn-clear-logs">🧹 مسح السجل</button>
        </div>
        <div class="log-box" id="bot-log-view">سيظهر هنا سجل استفسارات الزبائن ومنشورات القناة...</div>
      </div>
    </section>

    <!-- TAB 5: SETTINGS -->
    <section id="tab-settings" class="tab-panel">
      <div class="card admin-only">
        <h2 class="card-title">إعدادات الربط مع تيليقرام والمتجر</h2>
        <form id="settings-form" class="form-grid">
          <label class="form-label" for="set-bot-token">توكن البوت (Bot Token):</label>
          <div class="input-group">
            <input type="password" id="set-bot-token" placeholder="مثال: 123456789:ABCdefGHIjklMNOpqrSTUvwxYZ" />
            <label class="checkbox-label nowrap">
              <input type="checkbox" id="set-show-token" />
              إظهار التوكن
            </label>
          </div>

          <label class="form-label" for="set-channel-id">معرف القناة (Channel ID):</label>
          <input type="text" id="set-channel-id" placeholder="مثال: @my_screens_channel أو -1001234567890" />

          <label class="form-label" for="set-admin-chat-id">معرف المدير للإشعارات (Admin ID):</label>
          <input type="text" id="set-admin-chat-id" placeholder="اختياري: معرف حسابك على تيليقرام (Chat ID) لاستلام إشعارات الطلبات" />

          <label class="form-label" for="set-shop-name">اسم المتجر:</label>
          <input type="text" id="set-shop-name" />

          <label class="form-label" for="set-contact-phone">رقم الهاتف للطلب:</label>
          <input type="text" id="set-contact-phone" placeholder="مثال: 0555123456" />

          <label class="form-label" for="set-currency">العملة:</label>
          <input type="text" id="set-currency" placeholder="دج" />

          <label class="form-label" for="set-welcome-msg">رسالة الترحيب في البوت:</label>
          <textarea id="set-welcome-msg" rows="3"></textarea>

          <label class="form-label" for="set-low-stock">حد تنبيه نفاد المخزون (قطع):</label>
          <input type="number" id="set-low-stock" min="0" step="1" value="2" />

          <div></div>
          <label class="checkbox-label">
            <input type="checkbox" id="set-notify-customer" />
            إشعار الزبون على تيليقرام عند قبول طلبه أو إلغائه أو تسليمه
          </label>

          <div></div>
          <label class="checkbox-label">
            <input type="checkbox" id="set-daily-backup" />
            نسخة احتياطية يومية تلقائية إلى المدير على تيليقرام
          </label>

          <div></div>
          <label class="checkbox-label">
            <input type="checkbox" id="set-auto-start" />
            تشغيل البوت تلقائياً عند فتح الموقع / تشغيل الخادم
          </label>

          <div class="full-row" style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn" id="btn-check-low-stock">⚠️ فحص المخزون الآن</button>
            <button type="button" class="btn" id="btn-backup-now">💾 إرسال نسخة احتياطية الآن</button>
            <button type="submit" class="btn btn-success">💾 حفظ الإعدادات</button>
          </div>
        </form>
      </div>

      <div class="card">
        <h2 class="card-title">🔒 حساب الدخول والمستخدمون</h2>
        <p id="auth-status-lbl" style="margin:0 0 12px 0; color:var(--text-muted); font-size:13px;">
          جاري تحميل بيانات الحساب...
        </p>
        <form id="account-form" class="form-grid" style="margin-bottom:16px;">
          <label class="form-label" for="acc-username">اسم المستخدم:</label>
          <input type="text" id="acc-username" placeholder="مثال: admin" autocomplete="username" />

          <label class="form-label" for="acc-display-name">الاسم المعروض:</label>
          <input type="text" id="acc-display-name" placeholder="مثال: مدير المتجر" />

          <label class="form-label" for="acc-new-password">كلمة المرور الجديدة (اختياري):</label>
          <input type="password" id="acc-new-password" placeholder="اتركه فارغاً للإبقاء على الحالية" autocomplete="new-password" />

          <label class="form-label" for="acc-confirm-password">تأكيد كلمة المرور:</label>
          <input type="password" id="acc-confirm-password" placeholder="أعد كتابة كلمة المرور الجديدة" autocomplete="new-password" />

          <div class="full-row" style="display:flex; justify-content:flex-end;">
            <button type="submit" class="btn btn-success" id="btn-save-account">🔐 تحديث بيانات حسابي</button>
          </div>
        </form>

        <div id="users-management-box" class="admin-only" style="border-top:1px dashed var(--border); padding-top:14px;">
          <div style="font-weight:700; margin-bottom:10px;">👥 مستخدمو لوحة التحكم</div>
          <div class="toolbar" style="margin-bottom:10px;">
            <input type="text" id="new-user-username" placeholder="اسم المستخدم الجديد" style="min-width:150px;" />
            <input type="text" id="new-user-display" placeholder="الاسم المعروض" style="min-width:140px;" />
            <input type="password" id="new-user-password" placeholder="كلمة المرور (4+ أحرف)" style="min-width:150px;" />
            <select id="new-user-role">
              <option value="admin">مدير</option>
              <option value="staff">موظف</option>
            </select>
            <button type="button" class="btn" id="btn-add-user">➕ إضافة مستخدم</button>
          </div>
          <div class="table-wrap">
            <table style="min-width:520px;">
              <thead>
                <tr>
                  <th>اسم المستخدم</th>
                  <th>الاسم المعروض</th>
                  <th class="text-center">الصلاحية</th>
                  <th class="text-center">آخر دخول</th>
                  <th class="text-center">إجراء</th>
                </tr>
              </thead>
              <tbody id="users-tbody"></tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="card admin-only">
        <h2 class="card-title">🩺 جاهزية الاستضافة والخادم</h2>
        <div id="hosting-status-box" style="font-size:13px; line-height:1.9; color:var(--text-muted);">
          جاري فحص بيئة الخادم...
        </div>
      </div>

      <div class="card">
        <h2 class="card-title">خطوات الربط السريعة</h2>
        <ol style="margin:0; padding-right:20px; line-height:1.9;">
          <li>افتح <code>@BotFather</code> في تيليقرام وأنشئ بوتاً جديداً عبر الأمر <code>/newbot</code> واحصل على التوكن.</li>
          <li>أضف البوت كـ <b>مشرف (Admin)</b> في قناتك مع صلاحية نشر الرسائل.</li>
          <li>أدخل التوكن ومعرف القناة (مثل <code>@your_channel</code>) هنا ثم اضغط حفظ.</li>
          <li>من تبويب «بوت وقناة تيليقرام» اضغط <b>«تشغيل البوت»</b>، ثم اضغط <b>«نشر قائمة الشاشات»</b>.</li>
          <li>سيظهر زر أسفل المنشور في القناة ينقل الزبون مباشرة إلى البوت للبحث عن أي شاشة أو طلبها!</li>
        </ol>
      </div>
    </section>
  </div>

  <!-- MODAL: ADD / EDIT SCREEN -->
  <div class="modal-backdrop" id="screen-modal">
    <div class="modal">
      <div class="modal-header">
        <h3 id="screen-modal-title">إضافة شاشة جديدة</h3>
        <button type="button" class="modal-close" data-close-modal="screen-modal">&times;</button>
      </div>
      <form id="screen-form">
        <div class="modal-body">
          <input type="hidden" id="scr-id" />
          <div class="form-grid">
            <label class="form-label" for="scr-brand">الماركة:</label>
            <div>
              <input type="text" id="scr-brand" list="brand-datalist" style="width:100%;" required />
              <datalist id="brand-datalist"></datalist>
            </div>

            <label class="form-label" for="scr-model">الموديل:</label>
            <input type="text" id="scr-model" placeholder="مثال: Galaxy A52 أو 13 Pro Max" required />

            <label class="form-label" for="scr-quality">الجودة:</label>
            <div>
              <input type="text" id="scr-quality" list="quality-datalist" style="width:100%;" required />
              <datalist id="quality-datalist"></datalist>
            </div>

            <label class="form-label admin-only" for="scr-cost">سعر الشراء (التكلفة):</label>
            <input type="number" class="admin-only" id="scr-cost" min="0" step="100" value="0" />

            <label class="form-label" for="scr-price">سعر البيع:</label>
            <input type="number" id="scr-price" min="0" step="100" value="0" required />

            <span class="form-label admin-only">الفائدة للقطعة:</span>
            <div class="admin-only" id="scr-profit-preview" style="font-weight:700; color:var(--success);">0 دج</div>

            <label class="form-label" for="scr-qty">الكمية المتوفرة:</label>
            <input type="number" id="scr-qty" min="0" step="1" value="1" required />

            <label class="form-label" for="scr-notes">ملاحظات:</label>
            <input type="text" id="scr-notes" placeholder="اختياري: مع الإطار / ضمان / لون..." />
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success">💾 حفظ</button>
          <button type="button" class="btn btn-secondary" data-close-modal="screen-modal">إلغاء</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: CREATE INVOICE -->
  <div class="modal-backdrop" id="invoice-modal">
    <div class="modal modal-lg">
      <div class="modal-header">
        <h3>إنشاء فاتورة جديدة</h3>
        <button type="button" class="modal-close" data-close-modal="invoice-modal">&times;</button>
      </div>
      <div class="modal-body">
        <div class="form-grid" style="margin-bottom:14px;">
          <label class="form-label" for="inv-type">نوع الفاتورة:</label>
          <select id="inv-type">
            <option value="sale">🧾 فاتورة بيع</option>
            <option value="purchase">📥 فاتورة شراء</option>
          </select>

          <label class="form-label" for="inv-number">رقم الفاتورة:</label>
          <input type="text" id="inv-number" placeholder="اختياري: يولّد تلقائياً إذا ترك فارغاً" />

          <label class="form-label" for="inv-party">الزبون / المورد:</label>
          <input type="text" id="inv-party" placeholder="اسم الزبون أو المورد" />

          <label class="form-label" for="inv-phone">رقم الهاتف:</label>
          <input type="text" id="inv-phone" placeholder="اختياري: رقم الهاتف" />

          <label class="form-label" for="inv-notes">ملاحظات:</label>
          <input type="text" id="inv-notes" placeholder="ملاحظات إضافية على الفاتورة" />

          <div></div>
          <label class="checkbox-label">
            <input type="checkbox" id="inv-update-stock" checked />
            تحديث كميات المخزون تلقائياً
          </label>

          <div></div>
          <label class="checkbox-label">
            <input type="checkbox" id="inv-broadcast-on-save" />
            إرسال مدخلات الفاتورة للمشتركين في البوت كدخول سلع جديدة بعد الحفظ
          </label>
        </div>

        <div class="card" style="background:#f8fafc; margin-bottom:12px;">
          <div style="font-weight:700; margin-bottom:8px;">إضافة شاشات للفاتورة</div>
          <div class="toolbar" style="margin-bottom:0;">
            <select id="inv-line-screen" class="grow">
              <option value="">-- اختر شاشة أو اكتب اسماً مخصصاً --</option>
            </select>
            <input type="text" id="inv-line-custom" placeholder="أو اسم شاشة مخصص" style="min-width:150px;" />
            <input type="number" id="inv-line-qty" min="1" value="1" style="width:80px;" title="الكمية" />
            <input type="number" id="inv-line-cost" min="0" step="100" value="0" style="width:110px;" title="سعر الشراء" placeholder="الشراء" />
            <input type="number" id="inv-line-price" min="0" step="100" value="0" style="width:110px;" title="سعر البيع" placeholder="البيع" />
            <button type="button" class="btn btn-success" id="btn-add-invoice-line">➕ إضافة</button>
          </div>
        </div>

        <div class="table-wrap">
          <table style="min-width:540px;">
            <thead>
              <tr>
                <th>الشاشة</th>
                <th>الجودة</th>
                <th class="text-center">الكمية</th>
                <th class="text-center">سعر الشراء</th>
                <th class="text-center">سعر البيع</th>
                <th class="text-center">المجموع</th>
                <th class="text-center">إزالة</th>
              </tr>
            </thead>
            <tbody id="inv-lines-tbody"></tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <div id="inv-total-lbl" style="font-weight:700;">الإجمالي: 0 دج</div>
        <div id="inv-profit-lbl" style="font-weight:700; margin-right:12px;">الفائدة: 0 دج</div>
        <span class="spacer"></span>
        <button type="button" class="btn btn-success" id="btn-save-invoice">💾 حفظ الفاتورة</button>
        <button type="button" class="btn btn-secondary" data-close-modal="invoice-modal">إلغاء</button>
      </div>
    </div>
  </div>

  <!-- MODAL: INVOICE DETAILS / PRINT -->
  <div class="modal-backdrop" id="invoice-details-modal">
    <div class="modal modal-lg">
      <div class="modal-header no-print">
        <h3 id="inv-det-title">تفاصيل الفاتورة</h3>
        <button type="button" class="modal-close" data-close-modal="invoice-details-modal">&times;</button>
      </div>
      <div class="modal-body" id="invoice-print-area">
        <div id="inv-det-content"></div>
      </div>
      <div class="modal-footer no-print">
        <label class="checkbox-label">
          <input type="checkbox" id="inv-det-include-channel" />
          نشر في القناة أيضاً
        </label>
        <button type="button" class="btn btn-success" id="btn-inv-det-broadcast">🆕 إرسال للمشتركين (سلع جديدة)</button>
        <span class="spacer"></span>
        <button type="button" class="btn" onclick="window.print()">🖨️ طباعة الفاتورة</button>
        <button type="button" class="btn btn-secondary" data-close-modal="invoice-details-modal">إغلاق</button>
      </div>
    </div>
  </div>

  <!-- MODAL: SCAN CODE -->
  <div class="modal-backdrop" id="scan-modal">
    <div class="modal">
      <div class="modal-header">
        <h3>📷 مسح باركود / QR الشاشة</h3>
        <button type="button" class="modal-close" data-close-modal="scan-modal">&times;</button>
      </div>
      <div class="modal-body">
        <video id="scan-video" class="scan-video" playsinline muted hidden></video>
        <p id="scan-status" style="color:var(--text-muted); font-size:13px;">أدخل الرمز يدوياً (مثال: SCR-12) أو استعمل قارئ باركود، أو شغّل الكاميرا.</p>
        <div class="toolbar">
          <input type="text" id="scan-input" class="grow" placeholder="SCR-12" autocomplete="off" />
          <button type="button" class="btn btn-success" id="btn-scan-go">🔎 بحث</button>
          <button type="button" class="btn" id="btn-scan-camera">📷 تشغيل الكاميرا</button>
        </div>
      </div>
    </div>
  </div>

  <div class="toast-container" id="toast-container"></div>

  <script src="assets/app.js"></script>
</body>
</html>
