<?php
/**
 * Standalone PHP test suite verifying Database, Formatters, and TelegramService.
 * Run with: php tests_php/run_tests.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../php_src/Config.php';
require_once __DIR__ . '/../php_src/BotProcessManager.php';
require_once __DIR__ . '/../php_src/TelegramService.php';

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new AssertionError("Assertion failed: {$msg}");
    }
}

function assert_equals(mixed $expected, mixed $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new AssertionError(
            "Assertion failed ({$msg}): expected " . var_export($expected, true) .
            ', got ' . var_export($actual, true)
        );
    }
}

function make_temp_db(): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php_screens_test_' . uniqid('', true);
    mkdir($dir, 0777, true);
    $path = $dir . DIRECTORY_SEPARATOR . 'test_inventory.db';
    return [$dir, new InventoryDatabase($path)];
}

function cleanup_temp_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        @unlink($dir . DIRECTORY_SEPARATOR . $f);
    }
    @rmdir($dir);
}

$tests = [
    'test_add_and_get_screen' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $created = $db->addScreen('Samsung', 'A52', 'OLED', 8500, 4, 'مع الإطار');
            assert_true($created['id'] > 0, 'id positive');
            assert_equals('Samsung', $created['brand'], 'brand');
            assert_equals('A52', $created['model'], 'model');
            assert_true($created['is_available'], 'is_available');

            $fetched = $db->getScreen((int)$created['id']);
            assert_equals($created, $fetched, 'fetched matches created');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_token_search_and_filters' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $db->addScreen('Samsung', 'Galaxy A52', 'OLED', 8500, 3);
            $db->addScreen('Samsung', 'Galaxy A52', 'Incell', 4500, 0);
            $db->addScreen('iPhone', '13 Pro Max', 'OLED', 25000, 2);

            $allA52 = $db->listScreens('samsung a52');
            assert_equals(2, count($allA52), 'all a52 count');
            assert_equals(3, $allA52[0]['quantity'], 'available sorted first');

            $availA52 = $db->listScreens('a52', true);
            assert_equals(1, count($availA52), 'available a52 count');
            assert_equals('OLED', $availA52[0]['quality'], 'available quality');

            $byBrand = $db->listScreens('', false, 'iphone');
            assert_equals(1, count($byBrand), 'brand filter count');
            assert_equals('13 Pro Max', $byBrand[0]['model'], 'brand filter model');

            assert_equals(['Samsung', 'iPhone'], $db->getBrands(true), 'available brands');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_invoices_and_profit_calculations' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $s1 = $db->addScreen('Samsung', 'A52', 'OLED', 8500, 5, '', 6500);
            assert_equals(2000, $s1['profit_per_unit'], 'profit_per_unit');

            $pur = $db->createInvoice(INVOICE_TYPE_PURCHASE, 'مورد الجزائر', [[
                'screen_id' => $s1['id'],
                'screen_name' => $s1['display_name'],
                'quality' => $s1['quality'],
                'quantity' => 3,
                'unit_cost_dzd' => 6000,
                'unit_price_dzd' => 8500,
            ]]);
            assert_equals(18000, $pur['total_amount_dzd'], 'purchase total');
            assert_equals(0, $pur['total_profit_dzd'], 'purchase profit');

            $s1AfterPur = $db->getScreen((int)$s1['id']);
            assert_equals(8, $s1AfterPur['quantity'], 'stock after purchase');
            assert_equals(6000, $s1AfterPur['cost_dzd'], 'cost updated after purchase');

            $sale = $db->createInvoice(INVOICE_TYPE_SALE, 'محل السلام', [[
                'screen_id' => $s1['id'],
                'screen_name' => $s1['display_name'],
                'quality' => $s1['quality'],
                'quantity' => 2,
                'unit_cost_dzd' => 6000,
                'unit_price_dzd' => 8500,
            ]]);
            assert_equals(17000, $sale['total_amount_dzd'], 'sale total');
            assert_equals(5000, $sale['total_profit_dzd'], 'sale profit');

            $stats = $db->getProfitStats();
            assert_equals(17000, $stats['total_sales_revenue'], 'revenue');
            assert_equals(5000, $stats['total_realized_profit'], 'realized profit');
            assert_equals(18000, $stats['total_purchases'], 'purchases');
            assert_equals(15000, $stats['inventory_expected_profit'], 'expected profit');

            assert_true($db->deleteInvoice((int)$sale['id']), 'delete sale invoice');
            assert_equals(0, $db->getProfitStats()['total_realized_profit'], 'profit zeroed');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_formatters_and_quality_hiding' => static function (): void {
        assert_equals('8,500 دج', format_price(8500, 'دج'), 'format_price');
        $settings = default_settings();
        $items = [
            ['id' => 1, 'brand' => 'Oppo', 'model' => 'A15', 'quality' => 'TFT / عادي', 'price_dzd' => 2000, 'quantity' => 1, 'notes' => ''],
            ['id' => 2, 'brand' => 'Redmi', 'model' => 'Note 10', 'quality' => 'Incell', 'price_dzd' => 2350, 'quantity' => 1, 'notes' => ''],
        ];
        $reply = format_bot_search_reply('A15', $items, $settings);
        assert_true(!str_contains($reply, 'TFT / عادي'), 'hides default TFT quality');
        assert_true(str_contains($reply, 'الجودة: Incell'), 'shows Incell quality');
    },

    'test_telegram_order_flow_deeplink' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $db->saveSettings(['bot_token' => '123:ABC']);
            $screen = $db->addScreen('Samsung', 'A52', 'OLED', 8500, 2);

            $sentCalls = [];
            $service = new TelegramService($db, static function (string $token, string $method, array $params) use (&$sentCalls): array {
                $sentCalls[] = [$method, $params];
                return ['ok' => true, 'result' => ['username' => 'test_bot']];
            });

            $user = ['id' => 777, 'is_bot' => false, 'username' => 'buyer1', 'first_name' => 'Karim', 'last_name' => 'B'];

            // 1. /start order_<id>
            $service->handleUpdate([
                'message' => [
                    'chat' => ['id' => 777],
                    'from' => $user,
                    'text' => '/start order_' . $screen['id'],
                ],
            ]);
            assert_equals('phone', $db->getBotState(777)['step'], 'step moved to phone');

            // 2. Phone number
            $service->handleUpdate([
                'message' => [
                    'chat' => ['id' => 777],
                    'from' => $user,
                    'text' => '0555998877',
                ],
            ]);
            assert_equals('address', $db->getBotState(777)['step'], 'step moved to address');

            // 3. Address
            $service->handleUpdate([
                'message' => [
                    'chat' => ['id' => 777],
                    'from' => $user,
                    'text' => 'وهران',
                ],
            ]);
            assert_equals(null, $db->getBotState(777), 'bot state cleared');

            $orders = $db->listOrders();
            assert_equals(1, count($orders), 'one order created');
            assert_equals('Samsung A52', $orders[0]['screen_name'], 'order screen name');
            assert_equals('0555998877', $orders[0]['customer_phone'], 'order phone');
            assert_equals('وهران', $orders[0]['customer_address'], 'order address');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_order_confirmed_deducts_stock_and_records_sale' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $screen = $db->addScreen('Xiaomi', 'Note 12', 'AMOLED', 7200, 4, '', 5000);
            $order = $db->createOrder(
                (int)$screen['id'],
                $screen['display_name'],
                $screen['quality'],
                $screen['price_dzd'],
                5001,
                '0666112233',
                'mourad',
                'Mourad',
                'سطيف'
            );
            $updated = $db->updateOrderStatus((int)$order['id'], ORDER_STATUS_CONFIRMED);
            assert_equals(ORDER_STATUS_CONFIRMED, $updated['status'], 'status updated to confirmed');
            assert_equals(3, $db->getScreen((int)$screen['id'])['quantity'], 'stock decremented on confirmation');

            $pstats = $db->getProfitStats();
            assert_equals(7200, $pstats['total_sales_revenue'], 'sale revenue recorded');
            assert_equals(2200, $pstats['total_realized_profit'], 'sale profit recorded');

            // confirmed -> delivered must not count the sale twice
            $db->updateOrderStatus((int)$order['id'], ORDER_STATUS_DELIVERED);
            assert_equals(3, $db->getScreen((int)$screen['id'])['quantity'], 'no second deduction on delivery');
            assert_equals(2200, $db->getProfitStats()['total_realized_profit'], 'profit not double counted');

            // cancelling reverts stock and profit
            $db->updateOrderStatus((int)$order['id'], ORDER_STATUS_CANCELLED);
            assert_equals(4, $db->getScreen((int)$screen['id'])['quantity'], 'stock restored on cancel');
            assert_equals(0, $db->getProfitStats()['total_realized_profit'], 'profit removed on cancel');

            // re-confirming deducts again, exactly once
            $db->updateOrderStatus((int)$order['id'], ORDER_STATUS_CONFIRMED);
            $db->updateOrderStatus((int)$order['id'], ORDER_STATUS_CONFIRMED);
            assert_equals(3, $db->getScreen((int)$screen['id'])['quantity'], 'stock deducted once on re-confirm');
            assert_equals(2200, $db->getProfitStats()['total_realized_profit'], 'profit recorded once on re-confirm');

            // out of stock: confirming another order must be refused
            $db->adjustQuantity((int)$screen['id'], -10);
            $order2 = $db->createOrder((int)$screen['id'], $screen['display_name'], $screen['quality'], $screen['price_dzd'], 5002, '0666000000', 'u2', 'U2', 'x');
            $refused = false;
            try {
                $db->updateOrderStatus((int)$order2['id'], ORDER_STATUS_CONFIRMED);
            } catch (InvalidArgumentException $e) {
                $refused = true;
            }
            assert_equals(true, $refused, 'confirm refused when out of stock');
            assert_equals(ORDER_STATUS_PENDING, $db->getOrder((int)$order2['id'])['status'], 'order stays pending');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_settings_roundtrip_and_telegram_validations' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $saved = $db->saveSettings([
                'bot_token' => '123:ABC',
                'channel_id' => '@my_screens',
                'shop_name' => 'محل النور',
                'contact_phone' => '0555123456',
                'currency' => 'دج',
                'welcome_message' => 'أهلاً بكم',
                'auto_start_bot' => false,
                'admin_chat_id' => '999',
            ]);
            assert_equals('123:ABC', $saved['bot_token'], 'bot_token');
            assert_equals('@my_screens', $saved['channel_id'], 'channel_id');
            assert_equals(false, $saved['auto_start_bot'], 'auto_start_bot');
            assert_equals('999', $saved['admin_chat_id'], 'admin_chat_id');

            $service = new TelegramService($db);
            $threw = false;
            try {
                $service->broadcastMessage('');
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            assert_true($threw, 'empty broadcast rejected');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_broadcast_invoice_arrivals_to_subscribers' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $db->saveSettings(['bot_token' => '123:ABC', 'shop_name' => 'محل النور']);
            $db->upsertSubscriber(1001, 'sub1', 'Ali');
            $db->upsertSubscriber(1002, 'sub2', 'Sami');

            $s1 = $db->addScreen('Samsung', 'A52', 'OLED', 8500, 1);
            $s2 = $db->addScreen('iPhone', '13', 'أصلي (Original)', 0, 2);

            $invoice = $db->createInvoice(INVOICE_TYPE_PURCHASE, 'مورد الشرق', [
                [
                    'screen_id' => $s1['id'],
                    'screen_name' => $s1['display_name'],
                    'quality' => $s1['quality'],
                    'quantity' => 3,
                    'unit_cost_dzd' => 6000,
                    'unit_price_dzd' => 8500,
                ],
                [
                    'screen_id' => $s2['id'],
                    'screen_name' => $s2['display_name'],
                    'quality' => $s2['quality'],
                    'quantity' => 2,
                    'unit_cost_dzd' => 12000,
                    'unit_price_dzd' => 16000,
                ],
                [
                    'screen_id' => null,
                    'screen_name' => 'Xiaomi Note 12 Custom',
                    'quality' => 'Incell',
                    'quantity' => 4,
                    'unit_cost_dzd' => 3500,
                    'unit_price_dzd' => 5000,
                ],
            ]);

            $sentCalls = [];
            $service = new TelegramService($db, static function (string $token, string $method, array $params) use (&$sentCalls): array {
                $sentCalls[] = [$method, $params];
                return ['ok' => true, 'result' => []];
            });

            $res = $service->broadcastInvoiceArrivals($invoice, false);
            assert_equals(2, $res['sent'], 'sent to 2 subscribers');
            assert_equals(0, $res['failed'], 'no failures');
            assert_equals(2, count($sentCalls), '2 sendMessage calls');

            $firstParams = $sentCalls[0][1];
            assert_true(str_contains($firstParams['text'], 'وصول شاشات جديدة'), 'arrival title');
            assert_true(str_contains($firstParams['text'], 'Samsung A52'), 's1 name');
            assert_true(str_contains($firstParams['text'], '16,000 دج'), 's2 invoice selling price');
            assert_true(str_contains($firstParams['text'], 'Xiaomi Note 12 Custom'), 'custom item included');

            $kbRows = $firstParams['reply_markup']['inline_keyboard'] ?? [];
            assert_equals(2, count($kbRows), 'only 2 linked screens get order buttons');
            assert_equals('order:' . $s1['id'], $kbRows[0][0]['callback_data'], 's1 button');
            assert_equals('order:' . $s2['id'], $kbRows[1][0]['callback_data'], 's2 button');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_broadcast_invoice_arrivals_chunks_large_invoice' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $db->saveSettings(['bot_token' => '123:ABC']);
            $db->upsertSubscriber(2001, 'sub_big', 'Omar');

            $lines = [];
            for ($i = 1; $i <= 14; $i++) {
                $scr = $db->addScreen('Samsung', 'Model ' . $i, 'OLED', 5000 + $i * 100, 1);
                $lines[] = [
                    'screen_id' => $scr['id'],
                    'screen_name' => $scr['display_name'],
                    'quality' => $scr['quality'],
                    'quantity' => 2,
                    'unit_cost_dzd' => 3000,
                    'unit_price_dzd' => 5000 + $i * 100,
                ];
            }
            $invoice = $db->createInvoice(INVOICE_TYPE_PURCHASE, 'مورد الجملة', $lines);

            $sentCalls = [];
            $service = new TelegramService($db, static function (string $token, string $method, array $params) use (&$sentCalls): array {
                $sentCalls[] = [$method, $params];
                return ['ok' => true, 'result' => []];
            });

            $res = $service->broadcastInvoiceArrivals($invoice, false);
            assert_equals(1, $res['sent'], 'sent to 1 subscriber');
            assert_equals(2, count($sentCalls), '14 items split into 2 Telegram messages');
            assert_true(str_contains($sentCalls[0][1]['text'], 'Model 12'), 'first message has item 12');
            assert_true(str_contains($sentCalls[1][1]['text'], 'تابع الشاشات الجديدة'), 'second message has continuation header');
            assert_true(str_contains($sentCalls[1][1]['text'], 'Model 14'), 'second message has item 14');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_admin_password_and_hosting_helpers' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            assert_true(!$db->hasAdminPassword(), 'no password initially');
            $db->setAdminPassword('secret123');
            assert_true($db->hasAdminPassword(), 'password set');
            assert_true($db->verifyAdminPassword('secret123'), 'valid password passes');
            assert_true(!$db->verifyAdminPassword('wrong'), 'wrong password fails');

            $settings = $db->loadSettings();
            assert_true(!array_key_exists('admin_password_hash', $settings), 'password hash not exposed in loadSettings');

            $db->clearAdminPassword();
            assert_true(!$db->hasAdminPassword(), 'password cleared');

            assert_equals(0, $db->getBotUpdateOffset(), 'initial offset 0');
            $db->setBotUpdateOffset(4567);
            assert_equals(4567, $db->getBotUpdateOffset(), 'persisted offset');

            $mgr = new BotProcessManager($db);
            $report = app_environment_report($db, $mgr);
            assert_true($report['php_ok'], 'php version ok');
            assert_true($report['db_writable'], 'temp db writable');
            assert_true(str_contains($report['cron_command'], '--once'), 'cron command includes --once');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_users_login_and_rate_limiting' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            assert_equals(0, $db->countUsers(), 'no users initially');
            assert_true(app_auth_status($db)['needs_setup'], 'needs setup when empty');

            $admin = $db->createUser('admin', 'Pass1234', 'مدير المتجر', 'admin');
            assert_equals('admin', $admin['username'], 'created username');
            assert_equals(1, $db->countUsers(), 'one user');
            assert_true(!array_key_exists('password_hash', $admin), 'password_hash hidden');

            $authed = $db->authenticateUser('ADMIN', 'Pass1234');
            assert_true($authed !== null, 'case-insensitive username login');
            assert_true($db->authenticateUser('admin', 'wrong') === null, 'wrong password fails');

            $staff = $db->createUser('seller1', 'Sell5678', 'بائع 1', 'staff');
            $updated = $db->updateUserAccount((int)$staff['id'], 'seller_pro', 'بائع محترف', 'NewPass99');
            assert_equals('seller_pro', $updated['username'], 'updated username');
            assert_true($db->authenticateUser('seller_pro', 'NewPass99') !== null, 'new password works');

            assert_true($db->deleteUser((int)$staff['id']), 'staff user deleted');
            $threwLast = false;
            try {
                $db->deleteUser((int)$admin['id']);
            } catch (InvalidArgumentException) {
                $threwLast = true;
            }
            assert_true($threwLast, 'cannot delete last admin user');

            $key = 'test-client';
            assert_equals(0, $db->getLoginLockRemaining($key), 'not locked initially');
            for ($i = 0; $i < 4; $i++) {
                assert_equals(0, $db->recordFailedLogin($key, 5, 60), 'not locked before 5th fail');
            }
            assert_equals(60, $db->recordFailedLogin($key, 5, 60), 'locked on 5th fail');
            assert_true($db->getLoginLockRemaining($key) > 0, 'lock remaining > 0');
            $db->clearLoginFailures($key);
            assert_equals(0, $db->getLoginLockRemaining($key), 'lock cleared');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_credit_sale_debts_and_payments' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $s = $db->addScreen('Samsung', 'A52', 'OLED', 8000, 3, '', 5000);
            $debt = $db->createDebt('أحمد', '0550', 16000, 6000, 'آجل', (int)$s['id'], 2);
            assert_equals(10000, $debt['remaining_dzd'], 'remaining after partial payment');
            assert_equals(1, $db->getScreen((int)$s['id'])['quantity'], 'stock deducted for credit sale');
            $ps = $db->getProfitStats();
            assert_equals(16000, $ps['total_sales_revenue'], 'credit sale revenue');
            assert_equals(6000, $ps['total_realized_profit'], 'credit sale profit (8000-5000)*2');

            $over = false;
            try {
                $db->addDebtPayment((int)$debt['id'], 10001);
            } catch (InvalidArgumentException) {
                $over = true;
            }
            assert_true($over, 'overpayment refused');

            $db->addDebtPayment((int)$debt['id'], 4000);
            assert_equals(6000, $db->getDebtStats()['total_outstanding_dzd'], 'outstanding after payment');
            $settled = $db->addDebtPayment((int)$debt['id'], 6000);
            assert_true($settled['is_settled'], 'debt settled');
            assert_equals(0, $db->getDebtStats()['total_outstanding_dzd'], 'nothing outstanding');
            assert_equals(0, count($db->listDebts(true)), 'no open debts');

            $noStock = false;
            try {
                $db->createDebt('سمير', '', 9000, 0, '', (int)$s['id'], 5);
            } catch (InvalidArgumentException) {
                $noStock = true;
            }
            assert_true($noStock, 'credit sale refused without stock');
            assert_equals(1, $db->getScreen((int)$s['id'])['quantity'], 'stock untouched after refusal');

            $plain = $db->createDebt('خالد', '', 3000);
            assert_equals(3000, $plain['remaining_dzd'], 'plain debt without screen');
            assert_true($db->deleteDebt((int)$plain['id']), 'debt deleted');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_audit_codes_meta_and_settings' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $db->addAudit('ali', 'update_screen', 'السعر: 100 ← 120');
            $db->addAudit('sara', 'adjust_qty', 'x');
            $log = $db->listAudit(10);
            assert_equals(2, count($log), 'audit rows');
            assert_equals('sara', $log[0]['username'], 'newest first');

            assert_equals(12, InventoryDatabase::parseScreenCode('SCR-12'), 'code SCR-12');
            assert_equals(7, InventoryDatabase::parseScreenCode(' scr7 '), 'code scr7');
            assert_equals(5, InventoryDatabase::parseScreenCode('5'), 'bare number');
            assert_equals(null, InventoryDatabase::parseScreenCode('abc'), 'invalid code');

            assert_equals('d', $db->getMeta('missing', 'd'), 'meta default');
            $db->setMeta('k', 'v1');
            $db->setMeta('k', 'v2');
            assert_equals('v2', $db->getMeta('k'), 'meta upsert');

            $saved = $db->saveSettings(['low_stock_threshold' => 5, 'notify_customer' => false, 'daily_backup' => false]);
            assert_equals(5, $saved['low_stock_threshold'], 'threshold saved');
            assert_equals(false, $saved['notify_customer'], 'notify flag saved');
            assert_equals(false, $saved['daily_backup'], 'backup flag saved');
            $defaults = (new InventoryDatabase($dir . DIRECTORY_SEPARATOR . 'fresh.db'))->loadSettings();
            assert_equals(2, $defaults['low_stock_threshold'], 'default threshold');
            assert_equals(true, $defaults['notify_customer'], 'default notify');

            $s = $db->addScreen('Nokia', '3310', 'Original', 100, 1);
            $db->setScreenImage((int)$s['id'], 'uploads/abc.jpg');
            assert_equals('uploads/abc.jpg', $db->getScreen((int)$s['id'])['image_path'], 'image path stored');
            assert_equals('SCR-' . $s['id'], $db->getScreen((int)$s['id'])['code'], 'screen code');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_reports_exports_and_backup_file' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $s = $db->addScreen('Samsung', 'A52', 'OLED', 8000, 10, '', 5000);
            $db->recordSale((int)$s['id'], $s['display_name'], 2, 5000, 8000);
            $db->recordSale((int)$s['id'], $s['display_name'], 1, 5000, 8000);

            $rep = $db->getProfitReport(7);
            assert_equals(7, count($rep['series']), 'series length');
            assert_equals(date('Y-m-d'), $rep['series'][6]['date'], 'last day is today');
            assert_equals(24000, $rep['totals']['revenue_dzd'], 'report revenue');
            assert_equals(9000, $rep['totals']['profit_dzd'], 'report profit');
            assert_equals(3, $rep['totals']['units'], 'report units');
            assert_equals(3, $rep['top_screens'][0]['units'], 'top screen units');

            [$name, $header, $rows] = $db->getExportTable('sales');
            assert_equals('sales', $name, 'export name');
            assert_equals(2, count($rows), 'export rows');
            assert_equals(count($header), count($rows[0]), 'header/row width match');
            $threw = false;
            try {
                $db->getExportTable('nope');
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            assert_true($threw, 'unknown export type rejected');

            $backup = $db->createBackupFile($dir . DIRECTORY_SEPARATOR . 'copy.db');
            assert_true(is_file($backup), 'backup file exists');
            $copy = new InventoryDatabase($backup);
            assert_equals(1, count($copy->listScreens('', false, '')), 'backup contains screens');
            assert_equals(3, $copy->getProfitStats()['total_sales_units'], 'backup contains sales');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_low_stock_alert_once_and_rearm' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $sent = [];
            $service = new TelegramService($db, static function (string $t, string $m, array $p) use (&$sent): array {
                $sent[] = [$m, $p];
                return ['ok' => true, 'result' => []];
            });

            $s = $db->addScreen('Samsung', 'A52', 'OLED', 8000, 1);
            $db->saveSettings(['bot_token' => '1:A', 'low_stock_threshold' => 2]);
            assert_equals(0, $service->checkLowStock(), 'no admin id -> no alert');

            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777', 'low_stock_threshold' => 2]);
            assert_equals(1, $service->checkLowStock(), 'alert sent');
            assert_equals('777', (string)$sent[0][1]['chat_id'], 'alert goes to admin');
            assert_true(str_contains($sent[0][1]['text'], 'Samsung A52'), 'alert names the screen');

            assert_equals(0, $service->checkLowStock(), 'not repeated');
            assert_equals(1, count($sent), 'still one message');

            $db->adjustQuantity((int)$s['id'], 10);
            assert_equals(0, $service->checkLowStock(), 'restocked -> no alert, re-armed');
            $db->adjustQuantity((int)$s['id'], -10);
            assert_equals(1, $service->checkLowStock((int)$s['id']), 'alert again after re-arm');
            assert_equals(2, count($sent), 'second alert sent');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_admin_buttons_accept_reject_and_customer_notice' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $sent = [];
            $service = new TelegramService($db, static function (string $t, string $m, array $p) use (&$sent): array {
                $sent[] = [$m, $p];
                return ['ok' => true, 'result' => []];
            });
            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777', 'notify_customer' => true, 'low_stock_threshold' => 0]);
            $s = $db->addScreen('Samsung', 'A52', 'OLED', 8000, 1, '', 5000);
            $o1 = $db->createOrder((int)$s['id'], $s['display_name'], 'OLED', 8000, 4242, '0550', 'cust', 'Cust', 'addr');
            $o2 = $db->createOrder((int)$s['id'], $s['display_name'], 'OLED', 8000, 4243, '0551', 'cust2', 'Cust2', 'addr');

            $cb = static fn(int $fromId, string $data): array => ['callback_query' => [
                'id' => 'q', 'from' => ['id' => $fromId, 'first_name' => 'X'],
                'message' => ['message_id' => 9, 'chat' => ['id' => $fromId]], 'data' => $data,
            ]];

            // 1) non-admin is ignored
            $service->handleUpdate($cb(999, 'adm_ok:' . $o1['id']));
            assert_equals(ORDER_STATUS_PENDING, $db->getOrder((int)$o1['id'])['status'], 'non-admin cannot accept');
            assert_equals(1, $db->getScreen((int)$s['id'])['quantity'], 'stock untouched by non-admin');

            // 2) admin accepts: stock deducted, profit recorded, customer notified
            $sent = [];
            $service->handleUpdate($cb(777, 'adm_ok:' . $o1['id']));
            assert_equals(ORDER_STATUS_CONFIRMED, $db->getOrder((int)$o1['id'])['status'], 'admin accepted');
            assert_equals(0, $db->getScreen((int)$s['id'])['quantity'], 'stock deducted');
            assert_equals(3000, $db->getProfitStats()['total_realized_profit'], 'profit recorded');
            $toCustomer = array_values(array_filter($sent, static fn($c) => (string)($c[1]['chat_id'] ?? '') === '4242' && $c[0] === 'sendMessage'));
            assert_equals(1, count($toCustomer), 'customer notified once');
            assert_true(str_contains($toCustomer[0][1]['text'], 'تم قبول'), 'customer told accepted');
            assert_equals(1, count($db->listAudit(10)), 'telegram decision audited');

            // 3) second order cannot be accepted: out of stock, stays pending
            $sent = [];
            $service->handleUpdate($cb(777, 'adm_ok:' . $o2['id']));
            assert_equals(ORDER_STATUS_PENDING, $db->getOrder((int)$o2['id'])['status'], 'out-of-stock refused');
            assert_true(str_contains(end($sent)[1]['text'], 'الكمية غير متوفرة'), 'admin told why');

            // 4) reject with customer notice, then repeat press is a no-op
            $sent = [];
            $service->handleUpdate($cb(777, 'adm_no:' . $o2['id']));
            assert_equals(ORDER_STATUS_CANCELLED, $db->getOrder((int)$o2['id'])['status'], 'rejected');
            $notice = array_values(array_filter($sent, static fn($c) => (string)($c[1]['chat_id'] ?? '') === '4243'));
            assert_true(str_contains($notice[0][1]['text'], 'إلغاء'), 'customer told cancelled');
            $sent = [];
            $service->handleUpdate($cb(777, 'adm_ok:' . $o2['id']));
            assert_equals(ORDER_STATUS_CANCELLED, $db->getOrder((int)$o2['id'])['status'], 'already handled');

            // 5) notifications can be switched off
            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777', 'notify_customer' => false]);
            $sent = [];
            assert_equals(false, $service->notifyCustomerOrderStatus($db->getOrder((int)$o1['id'])), 'customer notice disabled');
            assert_equals(0, count($sent), 'nothing sent when disabled');

            // 6) the admin notification carries the buttons
            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777']);
            $o3 = $db->createOrder((int)$s['id'], $s['display_name'], 'OLED', 8000, 4244, '0552', 'c3', 'C3', '');
            $ref = new ReflectionMethod($service, 'notifyAdminOfOrder');
            $ref->setAccessible(true);
            $sent = [];
            $ref->invoke($service, '1:A', $db->loadSettings(), $o3);
            $kb = $sent[0][1]['reply_markup']['inline_keyboard'][0];
            assert_equals('adm_ok:' . $o3['id'], $kb[0]['callback_data'], 'accept button');
            assert_equals('adm_no:' . $o3['id'], $kb[1]['callback_data'], 'reject button');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_backup_to_telegram_and_daily_schedule' => static function (): void {
        [$dir, $db] = make_temp_db();
        try {
            $sent = [];
            $service = new TelegramService($db, static function (string $t, string $m, array $p) use (&$sent): array {
                if (($p['document'] ?? null) instanceof CURLFile) {
                    $p['_doc_size'] = filesize($p['document']->getFilename());
                }
                $sent[] = [$m, $p];
                return ['ok' => true, 'result' => []];
            });
            $threw = false;
            try {
                $service->sendBackup();
            } catch (TelegramApiException) {
                $threw = true;
            }
            assert_true($threw, 'backup needs token + admin id');

            $db->addScreen('Samsung', 'A52', 'OLED', 8000, 1);
            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777', 'daily_backup' => true]);
            assert_true($service->runDailyBackupIfDue(), 'daily backup runs first time');
            assert_equals('sendDocument', $sent[0][0], 'document sent');
            assert_true($sent[0][1]['document'] instanceof CURLFile, 'file is a CURLFile');
            assert_true($sent[0][1]['_doc_size'] > 0, 'backup file has content');
            assert_equals(date('Y-m-d'), $db->getMeta('last_backup_date'), 'backup date recorded');
            assert_equals(false, $service->runDailyBackupIfDue(), 'not repeated the same day');
            assert_equals(1, count($sent), 'only one backup sent');

            $db->saveSettings(['bot_token' => '1:A', 'admin_chat_id' => '777', 'daily_backup' => false]);
            $db->setMeta('last_backup_date', '2000-01-01');
            assert_equals(false, $service->runDailyBackupIfDue(), 'disabled backup does not run');
        } finally {
            cleanup_temp_dir($dir);
        }
    },

    'test_order_flow_sends_screen_photo' => static function (): void {
        [$dir, $db] = make_temp_db();
        $img = app_uploads_dir() . DIRECTORY_SEPARATOR . 'test-photo-' . uniqid() . '.jpg';
        try {
            file_put_contents($img, 'fakejpegdata');
            $sent = [];
            $service = new TelegramService($db, static function (string $t, string $m, array $p) use (&$sent): array {
                $sent[] = [$m, $p];
                return ['ok' => true, 'result' => []];
            });
            $db->saveSettings(['bot_token' => '1:A']);
            $s = $db->addScreen('Samsung', 'A52', 'OLED', 8000, 2);
            $update = ['callback_query' => [
                'id' => 'q', 'from' => ['id' => 55, 'first_name' => 'Z'],
                'message' => ['message_id' => 1, 'chat' => ['id' => 55]], 'data' => 'order:' . $s['id'],
            ]];

            $service->handleUpdate($update);
            assert_equals(0, count(array_filter($sent, static fn($c) => $c[0] === 'sendPhoto')), 'no photo without image');

            $db->setScreenImage((int)$s['id'], 'uploads/' . basename($img));
            $sent = [];
            $service->handleUpdate($update);
            $photos = array_values(array_filter($sent, static fn($c) => $c[0] === 'sendPhoto'));
            assert_equals(1, count($photos), 'photo sent with image');
            assert_true($photos[0][1]['photo'] instanceof CURLFile, 'photo is CURLFile');
        } finally {
            @unlink($img);
            cleanup_temp_dir($dir);
        }
    },
];

$passed = 0;
$failed = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
