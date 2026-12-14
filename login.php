<?php
/**
 * Dedicated RTL Arabic Login & First-Time Admin Account Setup Page.
 */

declare(strict_types=1);

require_once __DIR__ . '/php_src/Config.php';

app_session_start();

$db = new InventoryDatabase();
$auth = app_auth_status($db);

if ($auth['authenticated']) {
    header('Location: index.php');
    exit;
}

$error = '';
$usernameVal = trim((string)($_POST['username'] ?? ($auth['needs_setup'] ? 'admin' : '')));
$displayVal = trim((string)($_POST['display_name'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!app_verify_csrf($csrf)) {
        $error = 'انتهت صلاحية الجلسة، يرجى إعادة المحاولة.';
    } elseif ($auth['needs_setup'] && (string)($_POST['auth_action'] ?? '') === 'setup_admin') {
        $pw = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if ($pw !== $confirm) {
            $error = 'كلمتا المرور غير متطابقتين.';
        } else {
            try {
                $user = $db->createUser($usernameVal, $pw, $displayVal, 'admin');
                $userWithVer = $db->getUserById((int)$user['id'], true);
                if ($userWithVer !== null) {
                    app_mark_user_authenticated($userWithVer, true, false);
                }
                header('Location: index.php');
                exit;
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
    } else {
        $clientKey = app_client_key();
        $lockRemaining = $db->getLoginLockRemaining($clientKey);
        if ($lockRemaining > 0) {
            $error = "تم حظر المحاولات مؤقتاً لكثرة الأخطاء. يرجى الانتظار {$lockRemaining} ثانية.";
        } else {
            $pw = (string)($_POST['password'] ?? '');
            $remember = !empty($_POST['remember']);
            $user = app_login_with_credentials($db, $usernameVal, $pw, $remember);
            if ($user !== null) {
                $db->clearLoginFailures($clientKey);
                header('Location: index.php');
                exit;
            }
            $lockedFor = $db->recordFailedLogin($clientKey);
            $error = $lockedFor > 0
                ? "تم تجاوز عدد المحاولات المسموح. يرجى الانتظار {$lockedFor} ثانية."
                : 'اسم المستخدم أو كلمة المرور غير صحيحة.';
        }
    }
    $auth = app_auth_status($db);
}

$settings = $db->loadSettings();
$shopName = htmlspecialchars((string)$settings['shop_name'], ENT_QUOTES, 'UTF-8');
$csrfToken = htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8');
$dbPath = $db->getDbPath();
$dbWritable = is_file($dbPath) ? is_writable($dbPath) : is_writable(dirname($dbPath));
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= $auth['needs_setup'] ? 'إعداد حساب المدير' : 'تسجيل الدخول' ?> — <?= $shopName ?></title>
  <link rel="stylesheet" href="assets/style.css" />
</head>
<body class="login-body">
  <div class="login-wrapper">
    <div class="card login-card">
      <div class="login-header">
        <div class="brand-icon login-icon"><?= $auth['needs_setup'] ? '🛡️' : '🔒' ?></div>
        <h1><?= $auth['needs_setup'] ? 'إعداد حساب المدير لأول مرة' : 'تسجيل الدخول' ?></h1>
        <p class="login-subtitle">نظام إدارة وبيع شاشات الهواتف — <?= $shopName ?></p>
      </div>

      <?php if (!$dbWritable): ?>
        <div class="alert-box alert-warn">
          ⚠️ تنبيه: ملف قاعدة البيانات أو مجلده غير قابل للكتابة على الخادم. يرجى منح صلاحية الكتابة (`775` للمجلد و`664` لملف `inventory.db`).
        </div>
      <?php endif; ?>

      <?php if ($auth['needs_setup']): ?>
        <div class="alert-box alert-info">
          أنشئ اسم المستخدم وكلمة المرور لحماية لوحة التحكم والمخزون وإعدادات بوت تيليقرام.
        </div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert-box alert-error">
          <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <form method="post" action="login.php" class="login-form">
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
        <input type="hidden" name="auth_action" value="<?= $auth['needs_setup'] ? 'setup_admin' : 'login' ?>" />

        <div class="field-group">
          <label class="form-label" for="login-username">اسم المستخدم:</label>
          <input
            type="text"
            id="login-username"
            name="username"
            value="<?= htmlspecialchars($usernameVal, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="مثال: admin"
            autocomplete="username"
            required
            autofocus
          />
        </div>

        <?php if ($auth['needs_setup']): ?>
          <div class="field-group">
            <label class="form-label" for="login-display-name">الاسم المعروض (اختياري):</label>
            <input
              type="text"
              id="login-display-name"
              name="display_name"
              value="<?= htmlspecialchars($displayVal, ENT_QUOTES, 'UTF-8') ?>"
              placeholder="مثال: مدير المتجر"
            />
          </div>
        <?php endif; ?>

        <div class="field-group">
          <label class="form-label" for="login-password">كلمة المرور:</label>
          <div class="input-group">
            <input
              type="password"
              id="login-password"
              name="password"
              placeholder="<?= $auth['needs_setup'] ? '4 أحرف على الأقل' : 'أدخل كلمة المرور' ?>"
              autocomplete="<?= $auth['needs_setup'] ? 'new-password' : 'current-password' ?>"
              required
            />
            <button type="button" class="btn btn-secondary btn-sm" id="toggle-pw-btn" title="إظهار / إخفاء">👁</button>
          </div>
        </div>

        <?php if ($auth['needs_setup']): ?>
          <div class="field-group">
            <label class="form-label" for="login-confirm">تأكيد كلمة المرور:</label>
            <input
              type="password"
              id="login-confirm"
              name="confirm_password"
              placeholder="أعد كتابة كلمة المرور"
              autocomplete="new-password"
              required
            />
          </div>
        <?php else: ?>
          <label class="checkbox-label">
            <input type="checkbox" name="remember" value="1" checked />
            تذكرني على هذا المتصفح (30 يوماً)
          </label>
        <?php endif; ?>

        <button type="submit" class="btn btn-success login-submit-btn">
          <?= $auth['needs_setup'] ? '🔐 إنشاء الحساب والدخول' : '🔓 تسجيل الدخول' ?>
        </button>
      </form>
    </div>
  </div>

  <script>
    (() => {
      const btn = document.getElementById('toggle-pw-btn');
      const pw = document.getElementById('login-password');
      const confirmPw = document.getElementById('login-confirm');
      if (btn && pw) {
        btn.addEventListener('click', () => {
          const nextType = pw.type === 'password' ? 'text' : 'password';
          pw.type = nextType;
          if (confirmPw) confirmPw.type = nextType;
        });
      }
    })();
  </script>
</body>
</html>
