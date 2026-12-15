<?php
/**
 * Long-polling CLI worker for the Telegram Bot.
 * - Daemon mode (default): php bot_worker.php
 * - Single-pass Cron mode: php bot_worker.php --once
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/php_src/Config.php';
require_once __DIR__ . '/php_src/TelegramService.php';

$onceMode = in_array('--once', $argv ?? [], true);

set_time_limit($onceMode ? 55 : 0);
ignore_user_abort(true);

$dbPath = app_db_path();
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'screenshop_bot_' . md5($dbPath) . '.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp !== false) {
    if (!@flock($lockFp, LOCK_EX | LOCK_NB)) {
        // Another worker instance is already running
        fclose($lockFp);
        exit(0);
    }
    @ftruncate($lockFp, 0);
    @fwrite($lockFp, (string)(getmypid() ?: ''));
}

$db = new InventoryDatabase($dbPath);
$telegram = new TelegramService($db);
$pid = getmypid() ?: null;

$settings = $db->loadSettings();
if (trim((string)$settings['bot_token']) === '') {
    $db->setBotRuntime(false, 'متوقف', '', null, false);
    $db->addLog('⚠️ تعذر تشغيل البوت: لم يتم إدخال توكن البوت.');
    if ($lockFp !== false) {
        @flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    exit(1);
}

$db->setBotRuntime(true, 'جاري الاتصال بتيليقرام...', '', $pid, false);

$offset = $db->getBotUpdateOffset();

if ($onceMode) {
    try {
        $token = trim((string)$settings['bot_token']);
        try {
            $telegram->apiRequest($token, 'deleteWebhook', ['drop_pending_updates' => false], 15);
        } catch (Throwable) {
        }

        $meRes = $telegram->apiRequest($token, 'getMe', [], 15);
        $username = (string)($meRes['result']['username'] ?? '');
        $label = $username !== '' ? "متصل عبر Cron (@{$username})" : 'متصل عبر Cron';
        $db->setBotRuntime(true, $label, $username, $pid, false);

        $deadline = time() + 45;
        while (time() < $deadline) {
            $res = $telegram->apiRequest($token, 'getUpdates', [
                'offset' => $offset,
                'timeout' => 5,
                'allowed_updates' => ['message', 'callback_query', 'inline_query'],
            ], 15);
            $updates = $res['result'] ?? [];
            if (!is_array($updates) || empty($updates)) {
                break;
            }
            foreach ($updates as $update) {
                if (isset($update['update_id'])) {
                    $offset = max($offset, ((int)$update['update_id']) + 1);
                }
                try {
                    $telegram->handleUpdate($update);
                } catch (Throwable $inner) {
                    $db->addLog('⚠️ خطأ أثناء معالجة رسالة: ' . $inner->getMessage());
                }
            }
            $db->setBotUpdateOffset($offset);
        }
        $telegram->runPeriodicTasks();
    } catch (Throwable $exc) {
        $db->addLog("⚠️ خطأ في فحص البوت (Cron): {$exc->getMessage()}");
    }

    $db->setBotRuntime(false, 'متوقف', '', null, false);
    if ($lockFp !== false) {
        @flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    exit(0);
}

$lastPeriodic = 0;
while (true) {
    $runtime = $db->getBotRuntime();
    if (!empty($runtime['stop_requested'])) {
        break;
    }

    try {
        $settings = $db->loadSettings();
        $token = trim((string)$settings['bot_token']);
        if ($token === '') {
            throw new RuntimeException('توكن البوت غير موجود.');
        }

        // Ensure webhook is removed before polling
        try {
            $telegram->apiRequest($token, 'deleteWebhook', ['drop_pending_updates' => false], 15);
        } catch (Throwable) {
            // Continue even if deleteWebhook fails temporarily
        }

        $meRes = $telegram->apiRequest($token, 'getMe', [], 15);
        $username = (string)($meRes['result']['username'] ?? '');
        $label = $username !== '' ? "متصل (@{$username})" : 'متصل';
        $db->setBotRuntime(true, $label, $username, $pid, false);
        $db->addLog("✅ تم تشغيل البوت بنجاح: @{$username}");

        while (true) {
            $rt = $db->getBotRuntime();
            if (!empty($rt['stop_requested'])) {
                break 2;
            }

            $res = $telegram->apiRequest($token, 'getUpdates', [
                'offset' => $offset,
                'timeout' => 20,
                'allowed_updates' => ['message', 'callback_query', 'inline_query'],
            ], 30);

            $updates = $res['result'] ?? [];
            if (is_array($updates) && !empty($updates)) {
                foreach ($updates as $update) {
                    if (isset($update['update_id'])) {
                        $offset = max($offset, ((int)$update['update_id']) + 1);
                    }
                    try {
                        $telegram->handleUpdate($update);
                    } catch (Throwable $inner) {
                        $db->addLog('⚠️ خطأ أثناء معالجة رسالة: ' . $inner->getMessage());
                    }
                }
                $db->setBotUpdateOffset($offset);
            }

            if (time() - $lastPeriodic >= 300) {
                $lastPeriodic = time();
                $telegram->runPeriodicTasks();
            }
        }
    } catch (Throwable $exc) {
        $rt = $db->getBotRuntime();
        if (!empty($rt['stop_requested'])) {
            break;
        }
        $delayMin = max(1, (int)round(RECONNECT_DELAY_SECONDS / 60));
        $delayLabel = $delayMin === 1 ? 'دقيقة واحدة' : "{$delayMin} دقائق";
        $db->addLog(
            "⚠️ تعذر الاتصال بالإنترنت أو تيليقرام ({$exc->getMessage()}). " .
            "سيتم إعادة المحاولة تلقائياً بعد {$delayLabel}..."
        );
        $db->setBotRuntime(true, "بانتظار الإنترنت (إعادة بعد {$delayMin} د)", '', $pid, false);

        for ($sec = 0; $sec < RECONNECT_DELAY_SECONDS; $sec++) {
            sleep(1);
            $rtCheck = $db->getBotRuntime();
            if (!empty($rtCheck['stop_requested'])) {
                break 2;
            }
        }
        $db->addLog('🔄 جاري إعادة محاولة الاتصال بالبوت...');
    }
}

$db->setBotRuntime(false, 'متوقف', '', null, false);
$db->addLog('⏹ تم إيقاف البوت.');
if ($lockFp !== false) {
    @flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
