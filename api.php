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

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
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
                (int)($data['cost_dzd'] ?? 0)
            );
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
            $item = $db->updateScreen(
                $id,
                (string)($data['brand'] ?? ''),
                (string)($data['model'] ?? ''),
                (string)($data['quality'] ?? ''),
                (int)($data['price_dzd'] ?? 0),
                (int)($data['quantity'] ?? 0),
                (string)($data['notes'] ?? ''),
                (int)($data['cost_dzd'] ?? 0)
            );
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
            $updated = $db->updateOrderStatus($id, $status);
            if ($updated === null) {
                json_response(['ok' => false, 'error' => 'الطلب غير موجود.'], 404);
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
