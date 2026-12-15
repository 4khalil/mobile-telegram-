<?php
/**
 * JSON REST API endpoint for the Phone Screen Inventory & Telegram Bot Web App.
 */

declare(strict_types=1);

require_once __DIR__ . '/php_src/Config.php';
require_once __DIR__ . '/php_src/TelegramService.php';
require_once __DIR__ . '/php_src/BotProcessManager.php';

app_session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

const STAFF_HIDDEN_KEYS = [
    'cost_dzd', 'profit_per_unit', 'profit_stats', 'total_cost_dzd', 'total_profit_dzd',
    'unit_cost_dzd', 'profit_dzd', 'bot_token', 'channel_id', 'admin_chat_id',
    'users', 'environment', 'logs', 'sales', 'invoices', 'bot_runtime', 'audit',
];

const ADMIN_ONLY_ACTIONS = [
    'save_settings', 'bot_start', 'bot_stop', 'bot_status', 'bot_logs', 'clear_logs',
    'publish_catalog', 'publish_screen', 'broadcast_message', 'broadcast_screen',
    'broadcast_new_screens', 'broadcast_invoice', 'create_user', 'delete_user',
    'delete_screen', 'delete_order', 'invoices', 'invoice', 'create_invoice',
    'delete_invoice', 'sales', 'report', 'export_csv', 'audit_log', 'backup_now',
    'delete_debt',
];

function strip_for_staff(array $data): array
{
    $out = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && in_array($key, STAFF_HIDDEN_KEYS, true)) {
            continue;
        }
        $out[$key] = is_array($value) ? strip_for_staff($value) : $value;
    }
    return $out;
}

function json_response(array $payload, int $status = 200): never
{
    $ctx = $GLOBALS['app_ctx'] ?? null;
    if ($ctx !== null && $status < 400 && !empty($payload['ok'])) {
        if (!empty($ctx['hook'])) {
            try {
                ($ctx['hook'])();
            } catch (Throwable $e) {
                error_log('screenshop audit error: ' . $e->getMessage());
            }
        }
        if (empty($ctx['is_admin'])) {
            $payload = strip_for_staff($payload);
        }
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Runs a Telegram side effect without ever failing the main request. */
function safe_telegram(callable $fn): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        error_log('screenshop telegram side-effect error: ' . $e->getMessage());
    }
}

function csv_cell(mixed $v): string
{
    $str = (string)$v;
    if ($str !== '' && !is_numeric($str) && preg_match('/^[=+\-@\t\r]/', $str)) {
        $str = "'" . $str; // neutralise spreadsheet formula injection
    }
    return '"' . str_replace('"', '""', $str) . '"';
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? ''));
if ($action === '') {
    json_response(['ok' => false, 'error' => 'لم يتم تحديد العملية المطلوبة (action).'], 400);
}

try {
    $db = new InventoryDatabase();
    $auth = app_auth_status($db);
    if (!$auth['authenticated']) {
        json_response([
            'ok' => false,
            'error' => 'يلزم تسجيل الدخول أولاً.',
            'auth_required' => true,
        ], 401);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $csrfHeader = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!app_verify_csrf($csrfHeader)) {
            json_response([
                'ok' => false,
                'error' => 'انتهت صلاحية الجلسة (CSRF). يرجى تحديث الصفحة.',
                'auth_required' => true,
            ], 403);
        }
    }

    $currentUser = $auth['current_user'] ?? [];
    $isAdmin = (($currentUser['role'] ?? 'admin') === 'admin');
    $actor = (string)($currentUser['username'] ?? '');
    $isPost = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');

    if (!$isAdmin && in_array($action, ADMIN_ONLY_ACTIONS, true)) {
        json_response(['ok' => false, 'error' => 'ليست لديك صلاحية لهذه العملية.'], 403);
    }

    $GLOBALS['audit_extra'] = '';
    $GLOBALS['app_ctx'] = [
        'is_admin' => $isAdmin,
        'hook' => function () use ($db, $action, $actor, $isPost): void {
            if (!$isPost || $action === 'logout') {
                return;
            }
            $details = (string)($GLOBALS['audit_extra'] ?? '');
            if ($details === '') {
                $body = read_json_body();
                foreach (['password', 'new_password', 'confirm_password', 'bot_token', 'csrf_token'] as $secret) {
                    unset($body[$secret]);
                }
                $details = json_encode($body, JSON_UNESCAPED_UNICODE) ?: '';
            }
            $db->addAudit($actor, $action, $details);
        },
    ];

    $telegram = new TelegramService($db);
    $botMgr = new BotProcessManager($db);

    switch ($action) {
        case 'bootstrap':
            $search = (string)($_GET['search'] ?? '');
            $onlyAvail = ((string)($_GET['only_available'] ?? '0')) === '1';
            $brand = (string)($_GET['brand'] ?? '');
            $orderStatus = (string)($_GET['order_status'] ?? '');
            $invoiceType = (string)($_GET['invoice_type'] ?? '');

            json_response([
                'ok' => true,
                'auth' => $auth,
                'users' => $db->listUsers(),
                'environment' => app_environment_report($db, $botMgr),
                'settings' => $db->loadSettings(),
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
                'brands' => $db->getBrands(),
                'available_brands' => $db->getBrands(true),
                'pending_orders_count' => $db->getPendingOrdersCount(),
                'subscriber_count' => $db->getSubscriberCount(),
                'bot_runtime' => $botMgr->getStatus(),
                'screens' => $db->listScreens($search, $onlyAvail, $brand),
                'orders' => $db->listOrders($orderStatus),
                'invoices' => $db->listInvoices($invoiceType),
                'sales' => $db->listSales(),
                'logs' => $db->getLogs(120),
                'debts' => $db->listDebts(),
                'debt_stats' => $db->getDebtStats(),
                'low_stock' => $db->listLowStock((int)$db->loadSettings()['low_stock_threshold']),
                'constants' => [
                    'quality_options' => QUALITY_OPTIONS,
                    'brand_suggestions' => BRAND_SUGGESTIONS,
                    'order_status_labels' => ORDER_STATUS_LABELS,
                    'invoice_type_labels' => INVOICE_TYPE_LABELS,
                ],
            ]);

        case 'screens':
            $search = (string)($_GET['search'] ?? '');
            $onlyAvail = ((string)($_GET['only_available'] ?? '0')) === '1';
            $brand = (string)($_GET['brand'] ?? '');
            json_response([
                'ok' => true,
                'screens' => $db->listScreens($search, $onlyAvail, $brand),
                'stats' => $db->getStats(),
                'brands' => $db->getBrands(),
            ]);

        case 'add_screen':
            $data = read_json_body();
            $item = $db->addScreen(
                (string)($data['brand'] ?? ''),
                (string)($data['model'] ?? ''),
                (string)($data['quality'] ?? ''),
                (int)($data['price_dzd'] ?? 0),
                (int)($data['quantity'] ?? 0),
                (string)($data['notes'] ?? ''),
                $isAdmin ? (int)($data['cost_dzd'] ?? 0) : 0
            );
            $GLOBALS['audit_extra'] = 'إضافة: ' . $item['display_name'] . ' | السعر ' . $item['price_dzd'] . ' | الكمية ' . $item['quantity'];
            json_response([
                'ok' => true,
                'screen' => $item,
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
                'brands' => $db->getBrands(),
            ]);

        case 'update_screen':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('معرف الشاشة غير صالح.');
            }
            $before = $db->getScreen($id);
            if ($before === null) {
                json_response(['ok' => false, 'error' => "الشاشة رقم {$id} غير موجودة."], 404);
            }
            $item = $db->updateScreen(
                $id,
                (string)($data['brand'] ?? ''),
                (string)($data['model'] ?? ''),
                (string)($data['quality'] ?? ''),
                (int)($data['price_dzd'] ?? 0),
                (int)($data['quantity'] ?? 0),
                (string)($data['notes'] ?? ''),
                $isAdmin ? (int)($data['cost_dzd'] ?? 0) : (int)$before['cost_dzd']
            );
            $changes = [];
            foreach (['price_dzd' => 'السعر', 'cost_dzd' => 'التكلفة', 'quantity' => 'الكمية', 'brand' => 'الماركة', 'model' => 'الموديل', 'quality' => 'الجودة', 'notes' => 'ملاحظات'] as $f => $label) {
                if ($before[$f] !== $item[$f]) {
                    $changes[] = "{$label}: {$before[$f]} ← {$item[$f]}";
                }
            }
            $GLOBALS['audit_extra'] = "تعديل #{$id} {$item['display_name']}: " . ($changes ? implode(' | ', $changes) : 'بدون تغيير');
            safe_telegram(fn() => $telegram->checkLowStock($id));
            json_response([
                'ok' => true,
                'screen' => $item,
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
                'brands' => $db->getBrands(),
            ]);

        case 'adjust_qty':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            $delta = (int)($data['delta'] ?? 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('معرف الشاشة غير صالح.');
            }
            $existing = $db->getScreen($id);
            if ($existing === null) {
                json_response(['ok' => false, 'error' => "الشاشة رقم {$id} غير موجودة."], 404);
            }
            $updated = $db->adjustQuantity($id, $delta);
            $GLOBALS['audit_extra'] = "كمية #{$id} {$existing['display_name']}: {$existing['quantity']} ← {$updated['quantity']}";
            safe_telegram(fn() => $telegram->checkLowStock($id));
            if ($delta < 0 && (int)$existing['quantity'] > 0) {
                $soldQty = min((int)$existing['quantity'], abs($delta));
                $db->recordSale(
                    (int)$existing['id'],
                    (string)$existing['display_name'],
                    $soldQty,
                    (int)$existing['cost_dzd'],
                    (int)$existing['price_dzd'],
                    'direct'
                );
            }
            json_response([
                'ok' => true,
                'screen' => $updated,
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'delete_screen':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('معرف الشاشة غير صالح.');
            }
            $deleted = $db->deleteScreen($id);
            json_response([
                'ok' => true,
                'deleted' => $deleted,
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
                'brands' => $db->getBrands(),
            ]);

        case 'orders':
            $status = (string)($_GET['status'] ?? '');
            json_response([
                'ok' => true,
                'orders' => $db->listOrders($status),
                'pending_orders_count' => $db->getPendingOrdersCount(),
            ]);

        case 'update_order_status':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            $status = (string)($data['status'] ?? '');
            $previous = $db->getOrder($id);
            $updated = $db->updateOrderStatus($id, $status);
            if ($updated === null) {
                json_response(['ok' => false, 'error' => 'الطلب غير موجود.'], 404);
            }
            $GLOBALS['audit_extra'] = "طلب #{$id}: {$previous['status']} ← {$updated['status']}";
            if ($previous['status'] !== $updated['status']) {
                safe_telegram(fn() => $telegram->notifyCustomerOrderStatus($updated));
                safe_telegram(fn() => $telegram->checkLowStock($updated['screen_id'] !== null ? (int)$updated['screen_id'] : null));
            }
            json_response([
                'ok' => true,
                'order' => $updated,
                'pending_orders_count' => $db->getPendingOrdersCount(),
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'delete_order':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            $deleted = $db->deleteOrder($id);
            json_response([
                'ok' => true,
                'deleted' => $deleted,
                'pending_orders_count' => $db->getPendingOrdersCount(),
            ]);

        case 'invoices':
            $type = (string)($_GET['type'] ?? '');
            json_response([
                'ok' => true,
                'invoices' => $db->listInvoices($type),
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'invoice':
            $id = (int)($_GET['id'] ?? 0);
            $inv = $db->getInvoice($id);
            if ($inv === null) {
                json_response(['ok' => false, 'error' => 'الفاتورة غير موجودة.'], 404);
            }
            json_response(['ok' => true, 'invoice' => $inv]);

        case 'create_invoice':
            $data = read_json_body();
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $inv = $db->createInvoice(
                (string)($data['invoice_type'] ?? ''),
                (string)($data['party_name'] ?? ''),
                $items,
                (string)($data['invoice_number'] ?? ''),
                (string)($data['party_phone'] ?? ''),
                (string)($data['notes'] ?? ''),
                !isset($data['update_inventory']) || filter_var($data['update_inventory'], FILTER_VALIDATE_BOOLEAN)
            );
            json_response([
                'ok' => true,
                'invoice' => $inv,
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'delete_invoice':
            $data = read_json_body();
            $id = (int)($data['id'] ?? 0);
            $deleted = $db->deleteInvoice($id);
            json_response([
                'ok' => true,
                'deleted' => $deleted,
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'sales':
            json_response([
                'ok' => true,
                'sales' => $db->listSales(),
                'profit_stats' => $db->getProfitStats(),
            ]);

        case 'save_settings':
            $data = read_json_body();
            $saved = $db->saveSettings($data);
            json_response([
                'ok' => true,
                'settings' => $saved,
            ]);

        case 'bot_start':
            $runtime = $botMgr->start();
            json_response(['ok' => true, 'bot_runtime' => $runtime]);

        case 'bot_stop':
            $runtime = $botMgr->stop();
            json_response(['ok' => true, 'bot_runtime' => $runtime]);

        case 'bot_status':
            json_response([
                'ok' => true,
                'bot_runtime' => $botMgr->getStatus(),
                'subscriber_count' => $db->getSubscriberCount(),
                'pending_orders_count' => $db->getPendingOrdersCount(),
                'logs' => $db->getLogs(120),
            ]);

        case 'bot_logs':
            json_response([
                'ok' => true,
                'logs' => $db->getLogs(120),
                'subscriber_count' => $db->getSubscriberCount(),
            ]);

        case 'clear_logs':
            $db->clearLogs();
            json_response(['ok' => true]);

        case 'publish_catalog':
            $data = read_json_body();
            $onlyAvailable = !isset($data['only_available']) || filter_var($data['only_available'], FILTER_VALIDATE_BOOLEAN);
            $count = $telegram->publishCatalog($onlyAvailable);
            json_response([
                'ok' => true,
                'count' => $count,
                'message' => "تم النشر في القناة بنجاح ({$count} منشور).",
            ]);

        case 'publish_screen':
            $data = read_json_body();
            $screenId = (int)($data['screen_id'] ?? 0);
            $item = $db->getScreen($screenId);
            if ($item === null) {
                json_response(['ok' => false, 'error' => 'الشاشة غير موجودة.'], 404);
            }
            $count = $telegram->publishScreen($item);
            json_response([
                'ok' => true,
                'count' => $count,
                'message' => "تم نشر الشاشة في القناة بنجاح ({$count} منشور).",
            ]);

        case 'broadcast_message':
            $data = read_json_body();
            $text = (string)($data['text'] ?? '');
            $includeChannel = !empty($data['include_channel']);
            $res = $telegram->broadcastMessage($text, $includeChannel);
            json_response([
                'ok' => true,
                'sent' => $res['sent'],
                'failed' => $res['failed'],
                'message' => "تم الإرسال بنجاح إلى {$res['sent']} (تعذر الإرسال لـ {$res['failed']}).",
            ]);

        case 'broadcast_screen':
            $data = read_json_body();
            $screenId = (int)($data['screen_id'] ?? 0);
            $includeChannel = !empty($data['include_channel']);
            $item = $db->getScreen($screenId);
            if ($item === null) {
                json_response(['ok' => false, 'error' => 'الشاشة غير موجودة.'], 404);
            }
            $res = $telegram->broadcastScreen($item, $includeChannel);
            json_response([
                'ok' => true,
                'sent' => $res['sent'],
                'failed' => $res['failed'],
                'message' => "تم الإرسال بنجاح إلى {$res['sent']} (تعذر الإرسال لـ {$res['failed']}).",
            ]);

        case 'broadcast_new_screens':
            $data = read_json_body();
            $includeChannel = !empty($data['include_channel']);
            $items = $db->listRecentScreens(10, true);
            $res = $telegram->broadcastNewScreens($items, $includeChannel);
            json_response([
                'ok' => true,
                'sent' => $res['sent'],
                'failed' => $res['failed'],
                'message' => "تم الإرسال بنجاح إلى {$res['sent']} (تعذر الإرسال لـ {$res['failed']}).",
            ]);

        case 'broadcast_invoice':
            $data = read_json_body();
            $invoiceId = (int)($data['invoice_id'] ?? 0);
            $includeChannel = !empty($data['include_channel']);
            $invoice = $db->getInvoice($invoiceId);
            if ($invoice === null) {
                json_response(['ok' => false, 'error' => 'الفاتورة غير موجودة.'], 404);
            }
            $res = $telegram->broadcastInvoiceArrivals($invoice, $includeChannel);
            json_response([
                'ok' => true,
                'sent' => $res['sent'],
                'failed' => $res['failed'],
                'message' => "تم إرسال مدخلات الفاتورة بنجاح إلى {$res['sent']} (تعذر الإرسال لـ {$res['failed']}).",
            ]);

        case 'update_my_account':
            if (!empty($auth['env_auth'])) {
                throw new InvalidArgumentException('الحساب الحالي مضبوط عبر متغيرات البيئة في الاستضافة.');
            }
            $data = read_json_body();
            $pw = (string)($data['new_password'] ?? '');
            $confirm = (string)($data['confirm_password'] ?? '');
            if ($pw !== '' && $pw !== $confirm) {
                throw new InvalidArgumentException('كلمتا المرور غير متطابقتين.');
            }
            $currentId = (int)($auth['current_user']['id'] ?? 0);
            $updatedUser = $db->updateUserAccount(
                $currentId,
                (string)($data['username'] ?? ''),
                (string)($data['display_name'] ?? ''),
                $pw
            );
            app_mark_user_authenticated($updatedUser, true, false);
            unset($updatedUser['pw_ver']);
            json_response([
                'ok' => true,
                'auth' => app_auth_status($db),
                'users' => $db->listUsers(),
                'message' => 'تم تحديث بيانات حسابك بنجاح.',
            ]);

        case 'create_user':
            $data = read_json_body();
            $createdUser = $db->createUser(
                (string)($data['username'] ?? ''),
                (string)($data['password'] ?? ''),
                (string)($data['display_name'] ?? ''),
                (string)($data['role'] ?? 'admin')
            );
            json_response([
                'ok' => true,
                'user' => $createdUser,
                'users' => $db->listUsers(),
                'message' => "تمت إضافة المستخدم ({$createdUser['username']}) بنجاح.",
            ]);

        case 'delete_user':
            $data = read_json_body();
            $targetId = (int)($data['id'] ?? 0);
            $currentId = (int)($auth['current_user']['id'] ?? 0);
            if ($targetId === $currentId) {
                throw new InvalidArgumentException('لا يمكنك حذف الحساب المسجل به حالياً.');
            }
            $deleted = $db->deleteUser($targetId);
            json_response([
                'ok' => true,
                'deleted' => $deleted,
                'users' => $db->listUsers(),
                'message' => 'تم حذف المستخدم.',
            ]);

        case 'find_screen':
            $code = (string)($_GET['code'] ?? '');
            $sid = InventoryDatabase::parseScreenCode($code);
            $found = $sid !== null ? $db->getScreen($sid) : null;
            if ($found === null) {
                json_response(['ok' => false, 'error' => 'لم يتم العثور على شاشة بهذا الرمز.'], 404);
            }
            json_response(['ok' => true, 'screen' => $found]);

        case 'upload_image':
            $id = (int)($_POST['id'] ?? 0);
            $existingScreen = $id > 0 ? $db->getScreen($id) : null;
            if ($existingScreen === null) {
                throw new InvalidArgumentException('الشاشة غير موجودة.');
            }
            $file = $_FILES['image'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
                throw new InvalidArgumentException('لم يتم رفع أي صورة صالحة.');
            }
            if ((int)$file['size'] > 3 * 1024 * 1024) {
                throw new InvalidArgumentException('حجم الصورة يجب ألا يتجاوز 3 ميغابايت.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
            $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($exts[$mime]) || @getimagesize((string)$file['tmp_name']) === false) {
                throw new InvalidArgumentException('الصيغ المسموحة: JPG أو PNG أو WEBP.');
            }
            $name = bin2hex(random_bytes(10)) . '.' . $exts[$mime];
            $dest = app_uploads_dir() . DIRECTORY_SEPARATOR . $name;
            if (!move_uploaded_file((string)$file['tmp_name'], $dest)) {
                throw new RuntimeException('تعذر حفظ الصورة على الخادم.');
            }
            $oldImage = (string)$existingScreen['image_path'];
            $updatedScreen = $db->setScreenImage($id, 'uploads/' . $name);
            if ($oldImage !== '') {
                @unlink(app_uploads_dir() . DIRECTORY_SEPARATOR . basename($oldImage));
            }
            $GLOBALS['audit_extra'] = "صورة #{$id} {$updatedScreen['display_name']}";
            json_response(['ok' => true, 'screen' => $updatedScreen]);

        case 'debts':
            json_response([
                'ok' => true,
                'debts' => $db->listDebts(((string)($_GET['only_open'] ?? '0')) === '1'),
                'debt_stats' => $db->getDebtStats(),
            ]);

        case 'debt_payments':
            json_response(['ok' => true, 'payments' => $db->listDebtPayments((int)($_GET['id'] ?? 0))]);

        case 'create_debt':
            $data = read_json_body();
            $sid = (int)($data['screen_id'] ?? 0);
            $debt = $db->createDebt(
                (string)($data['customer_name'] ?? ''),
                (string)($data['customer_phone'] ?? ''),
                (int)($data['total_dzd'] ?? 0),
                (int)($data['paid_dzd'] ?? 0),
                (string)($data['note'] ?? ''),
                $sid > 0 ? $sid : null,
                max(1, (int)($data['quantity'] ?? 1))
            );
            $GLOBALS['audit_extra'] = "دين #{$debt['id']} {$debt['customer_name']}: {$debt['total_dzd']} (مدفوع {$debt['paid_dzd']})";
            if ($debt['screen_id'] !== null) {
                safe_telegram(fn() => $telegram->checkLowStock((int)$debt['screen_id']));
            }
            json_response([
                'ok' => true,
                'debt' => $debt,
                'debts' => $db->listDebts(),
                'debt_stats' => $db->getDebtStats(),
                'stats' => $db->getStats(),
                'profit_stats' => $db->getProfitStats(),
                'screens' => $db->listScreens('', false, ''),
            ]);

        case 'add_debt_payment':
            $data = read_json_body();
            $debt = $db->addDebtPayment((int)($data['id'] ?? 0), (int)($data['amount_dzd'] ?? 0));
            $GLOBALS['audit_extra'] = "دفعة على دين #{$debt['id']} {$debt['customer_name']}: " . (int)($data['amount_dzd'] ?? 0) . " (المتبقي {$debt['remaining_dzd']})";
            json_response([
                'ok' => true,
                'debt' => $debt,
                'debts' => $db->listDebts(),
                'debt_stats' => $db->getDebtStats(),
            ]);

        case 'delete_debt':
            $data = read_json_body();
            $did = (int)($data['id'] ?? 0);
            $deleted = $db->deleteDebt($did);
            $GLOBALS['audit_extra'] = "حذف دين #{$did}";
            json_response([
                'ok' => true,
                'deleted' => $deleted,
                'debts' => $db->listDebts(),
                'debt_stats' => $db->getDebtStats(),
            ]);

        case 'report':
            json_response([
                'ok' => true,
                'report' => $db->getProfitReport((int)($_GET['days'] ?? 30)),
            ]);

        case 'export_csv':
            [$basename, $header, $rows] = $db->getExportTable((string)($_GET['type'] ?? ''));
            header_remove('Content-Type');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $basename . '-' . date('Y-m-d') . '.csv"');
            echo "\xEF\xBB\xBF"; // UTF-8 BOM so Excel shows Arabic correctly
            echo implode(',', array_map('csv_cell', $header)) . "\r\n";
            foreach ($rows as $row) {
                echo implode(',', array_map('csv_cell', $row)) . "\r\n";
            }
            exit;

        case 'audit_log':
            json_response(['ok' => true, 'audit' => $db->listAudit((int)($_GET['limit'] ?? 200))]);

        case 'backup_now':
            $telegram->sendBackup();
            json_response(['ok' => true, 'message' => 'تم إرسال النسخة الاحتياطية إلى المدير على تيليجرام.']);

        case 'check_low_stock':
            $sent = $telegram->checkLowStock();
            json_response([
                'ok' => true,
                'alerted' => $sent,
                'low_stock' => $db->listLowStock((int)$db->loadSettings()['low_stock_threshold']),
            ]);

        case 'logout':
            app_logout();
            json_response(['ok' => true]);

        default:
            json_response(['ok' => false, 'error' => "عملية غير معروفة: {$action}"], 400);
    }
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (PDOException $e) {
    error_log('screenshop db error: ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'حدث خطأ في قاعدة البيانات. يرجى المحاولة لاحقاً.'], 500);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 500);
}
