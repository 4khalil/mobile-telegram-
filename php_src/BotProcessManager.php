<?php
/**
 * Cross-platform helper to start/stop and monitor the background PHP Telegram polling worker.
 */

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class BotProcessManager
{
    private InventoryDatabase $db;
    private string $workerScript;

    public function __construct(InventoryDatabase $db, ?string $workerScript = null)
    {
        $this->db = $db;
        $this->workerScript = $workerScript ?? (__DIR__ . '/../bot_worker.php');
    }

    public static function isFunctionAvailable(string $fn): bool
    {
        if (!function_exists($fn)) {
            return false;
        }
        $disabled = (string)ini_get('disable_functions');
        if ($disabled === '') {
            return true;
        }
        $list = array_map('trim', explode(',', strtolower($disabled)));
        return !in_array(strtolower($fn), $list, true);
    }

    public static function isBackgroundExecSupported(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return self::isFunctionAvailable('popen') && self::isFunctionAvailable('pclose');
        }
        return self::isFunctionAvailable('exec');
    }

    public function isPidAlive(?int $pid): bool
    {
        if ($pid === null || $pid <= 0) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            if (!self::isFunctionAvailable('exec')) {
                return false;
            }
            $out = [];
            @exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL', $out);
            foreach ($out as $line) {
                if (str_contains($line, '"' . $pid . '"')) {
                    return true;
                }
            }
            return false;
        }
        if (self::isFunctionAvailable('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        if (@is_dir('/proc') && @file_exists("/proc/{$pid}")) {
            return true;
        }
        if (self::isFunctionAvailable('exec')) {
            $out = [];
            $code = 1;
            @exec('kill -0 ' . (int)$pid . ' >/dev/null 2>&1', $out, $code);
            return $code === 0;
        }
        return false;
    }

    public function getStatus(): array
    {
        $runtime = $this->db->getBotRuntime();
        if ($runtime['running'] && $runtime['pid'] !== null) {
            if (!$this->isPidAlive((int)$runtime['pid'])) {
                $this->db->setBotRuntime(false, 'متوقف', '', null, false);
                $runtime = $this->db->getBotRuntime();
            }
        }
        return $runtime;
    }

    public function start(): array
    {
        $settings = $this->db->loadSettings();
        if (trim((string)$settings['bot_token']) === '') {
            throw new InvalidArgumentException('يرجى إدخال توكن البوت (Bot Token) أولاً في الإعدادات.');
        }

        $current = $this->getStatus();
        if ($current['running']) {
            return $current;
        }

        $script = realpath($this->workerScript) ?: $this->workerScript;
        $phpBin = $this->getPhpCliBinary();

        if (!self::isBackgroundExecSupported()) {
            throw new RuntimeException(
                'هذه الاستضافة تعطل تشغيل العمليات الخلفية (exec/popen). ' .
                "شغّل البوت عبر Cron Job كل دقيقة بالأمر: {$phpBin} \"{$script}\" --once"
            );
        }

        $this->db->setBotRuntime(true, 'جاري الاتصال بتيليقرام...', '', null, false);

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = 'start "" /B "' . $phpBin . '" "' . $script . '" > NUL 2>&1';
            $handle = @popen($cmd, 'r');
            if ($handle !== false) {
                @pclose($handle);
            } else {
                $this->db->setBotRuntime(false, 'متوقف', '', null, false);
                throw new RuntimeException('تعذر تشغيل عملية البوت في الخلفية.');
            }
        } else {
            $cmd = 'nohup ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' >/dev/null 2>&1 &';
            @exec($cmd);
        }

        // Wait briefly for worker to record its PID
        for ($i = 0; $i < 10; $i++) {
            usleep(150000);
            $st = $this->db->getBotRuntime();
            if ($st['pid'] !== null) {
                return $st;
            }
        }
        return $this->db->getBotRuntime();
    }

    public function stop(): array
    {
        $runtime = $this->getStatus();
        $this->db->requestBotStop();

        $pid = $runtime['pid'] ?? null;
        if ($pid !== null && $this->isPidAlive((int)$pid)) {
            // Give worker a brief window to stop gracefully
            for ($i = 0; $i < 8; $i++) {
                usleep(200000);
                if (!$this->isPidAlive((int)$pid)) {
                    break;
                }
            }
            if ($this->isPidAlive((int)$pid)) {
                if (PHP_OS_FAMILY === 'Windows') {
                    if (self::isFunctionAvailable('exec')) {
                        @exec('taskkill /F /PID ' . (int)$pid . ' > NUL 2>&1');
                    }
                } elseif (self::isFunctionAvailable('posix_kill')) {
                    @posix_kill((int)$pid, 15);
                } elseif (self::isFunctionAvailable('exec')) {
                    @exec('kill ' . (int)$pid . ' >/dev/null 2>&1');
                }
            }
        }

        $this->db->setBotRuntime(false, 'متوقف', '', null, false);
        $this->db->addLog('⏹ تم إيقاف البوت.');
        return $this->db->getBotRuntime();
    }

    public function getPhpCliBinary(): string
    {
        $candidate = PHP_BINARY;
        if (PHP_OS_FAMILY === 'Windows') {
            $dir = dirname($candidate);
            if (stripos(basename($candidate), 'php') === false || stripos(basename($candidate), 'cgi') !== false) {
                if (is_file($dir . DIRECTORY_SEPARATOR . 'php.exe')) {
                    return $dir . DIRECTORY_SEPARATOR . 'php.exe';
                }
                return 'php';
            }
            return $candidate ?: 'php';
        }

        // On Linux/macOS web servers (php-fpm, apache2, litespeed), PHP_BINARY may NOT be the CLI binary
        if (PHP_SAPI === 'cli' && $candidate !== '' && is_executable($candidate)) {
            return $candidate;
        }

        $candidates = [
            PHP_BINDIR . '/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
            '/bin/php',
        ];
        if (defined('PHP_MAJOR_VERSION') && defined('PHP_MINOR_VERSION')) {
            $ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            $candidates[] = "/usr/bin/php{$ver}";
            $candidates[] = "/usr/local/bin/php{$ver}";
        }

        foreach ($candidates as $path) {
            if ($path !== '' && @is_file($path) && @is_executable($path)) {
                return $path;
            }
        }

        if (self::isFunctionAvailable('exec')) {
            $out = [];
            $code = 1;
            @exec('command -v php 2>/dev/null', $out, $code);
            if ($code === 0 && !empty($out[0]) && @is_executable(trim($out[0]))) {
                return trim($out[0]);
            }
        }

        return 'php';
    }
}
