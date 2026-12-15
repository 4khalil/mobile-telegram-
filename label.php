<?php
/**
 * Printable QR labels for screens: label.php?id=12 or label.php?all=1
 */

declare(strict_types=1);

require_once __DIR__ . '/php_src/Config.php';

app_session_start();
$db = new InventoryDatabase();
$auth = app_auth_status($db);
if (!$auth['authenticated']) {
    header('Location: login.php');
    exit;
}

$all = ((string)($_GET['all'] ?? '')) === '1';
$id = (int)($_GET['id'] ?? 0);
$screens = $all ? $db->listScreens('', false, '') : array_filter([$id > 0 ? $db->getScreen($id) : null]);
$settings = $db->loadSettings();
$shop = htmlspecialchars((string)$settings['shop_name'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>ملصقات QR — <?= $shop ?></title>
  <style>
    body { font-family: Tahoma, Arial, sans-serif; margin: 16px; background: #fff; color: #111; }
    .bar { margin-bottom: 16px; display: flex; gap: 8px; align-items: center; }
    .bar button { padding: 8px 14px; font-size: 14px; cursor: pointer; }
    .grid { display: grid; grid-template-columns: repeat(auto-fill, 190px); gap: 10px; }
    .label { border: 1px dashed #888; border-radius: 6px; padding: 8px; text-align: center; page-break-inside: avoid; }
    .label svg { width: 120px; height: 120px; }
    .name { font-weight: 700; font-size: 13px; margin-top: 4px; }
    .code { font-family: monospace; font-size: 12px; letter-spacing: 1px; direction: ltr; }
    .shop { font-size: 10px; color: #555; }
    @media print { .bar { display: none; } body { margin: 0; } }
  </style>
</head>
<body>
  <div class="bar">
    <button type="button" onclick="window.print()">🖨️ طباعة الملصقات</button>
    <span><?= count($screens) ?> ملصق — امسح الرمز من لوحة التحكم عبر «📷 مسح باركود / QR».</span>
  </div>
  <div class="grid">
    <?php foreach ($screens as $s): ?>
      <div class="label">
        <div class="qr" data-code="<?= htmlspecialchars((string)$s['code'], ENT_QUOTES, 'UTF-8') ?>"></div>
        <div class="name"><?= htmlspecialchars((string)$s['display_name'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string)$s['quality'], ENT_QUOTES, 'UTF-8') ?></div>
        <div class="code"><?= htmlspecialchars((string)$s['code'], ENT_QUOTES, 'UTF-8') ?></div>
        <div class="shop"><?= $shop ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if (!$screens): ?><p>لا توجد شاشات.</p><?php endif; ?>
  <script src="assets/qrcode.js"></script>
  <script>
    document.querySelectorAll('.qr').forEach(function (el) {
      var qr = qrcode(0, 'M');
      qr.addData(el.getAttribute('data-code'));
      qr.make();
      el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
    });
  </script>
</body>
</html>
