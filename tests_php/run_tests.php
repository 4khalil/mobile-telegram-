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
