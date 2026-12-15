<?php
/**
 * Hosting, environment, session, user authentication, CSRF, and server readiness helpers.
 */

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

function app_db_path(): string
{
    $envPath = getenv('APP_DB_PATH');
    if ($envPath !== false && trim($envPath) !== '') {
        return trim($envPath);
    }
    $legacyEnv = getenv('DB_PATH');
    if ($legacyEnv !== false && trim($legacyEnv) !== '') {
        return trim($legacyEnv);
    }
    return __DIR__ . '/../inventory.db';
}

function app_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $fwdProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ($fwdProto === 'https') {
        return true;
    }
    return ((int)($_SERVER['SERVER_PORT'] ?? 0)) === 443;
}

function app_session_start(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    session_name('screenshop_sess');
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => app_is_https(),
    ]);
    session_start();
}

function app_csrf_token(): string
{
    if (PHP_SAPI === 'cli') {
        return 'cli-token';
    }
    app_session_start();
    if (empty($_SESSION['screenshop_csrf']) || !is_string($_SESSION['screenshop_csrf'])) {
        $_SESSION['screenshop_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['screenshop_csrf'];
}

function app_verify_csrf(?string $token): bool
{
    if ($token === null || $token === '') {
        return false;
    }
    return hash_equals(app_csrf_token(), $token);
}

function app_env_admin_user(): string
{
    $val = getenv('APP_ADMIN_USER');
    return ($val !== false && trim($val) !== '') ? trim($val) : 'admin';
}

function app_env_admin_password(): string
{
    $val = getenv('APP_ADMIN_PASSWORD');
    return $val !== false ? trim($val) : '';
}

function app_client_key(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return hash('sha256', $ip);
}

function app_auth_status(InventoryDatabase $db): array
{
    $envPassword = app_env_admin_password();
    $hasEnvAuth = $envPassword !== '';
    $userCount = $db->countUsers();

    // First-time setup required when no user account exists and no env override is configured
    if ($userCount === 0 && !$hasEnvAuth) {
        return [
            'authenticated' => false,
            'needs_setup' => true,
            'env_auth' => false,
            'current_user' => null,
        ];
    }

    $isAuthed = !empty($_SESSION['screenshop_authed']);
    $currentUser = null;

    if ($isAuthed) {
        if (!empty($_SESSION['screenshop_env_auth']) && $hasEnvAuth) {
            $currentUser = [
                'id' => 0,
                'username' => app_env_admin_user(),
                'display_name' => 'مدير النظام',
                'role' => 'admin',
            ];
        } elseif (!empty($_SESSION['screenshop_user_id'])) {
            $u = $db->getUserById((int)$_SESSION['screenshop_user_id'], true);
            $sessVer = (string)($_SESSION['screenshop_pw_ver'] ?? '');
            if ($u !== null && hash_equals((string)$u['pw_ver'], $sessVer)) {
                unset($u['pw_ver']);
                $currentUser = $u;
            } else {
                $isAuthed = false;
                unset(
                    $_SESSION['screenshop_authed'],
                    $_SESSION['screenshop_user_id'],
                    $_SESSION['screenshop_pw_ver'],
                    $_SESSION['screenshop_env_auth']
                );
            }
        } else {
            $isAuthed = false;
        }
    }

    return [
        'authenticated' => $isAuthed,
        'needs_setup' => false,
        'env_auth' => $hasEnvAuth,
        'current_user' => $currentUser,
    ];
}

function app_login_with_credentials(
    InventoryDatabase $db,
    string $username,
    string $password,
    bool $remember = false
): ?array {
    $envPw = app_env_admin_password();
    $envUser = app_env_admin_user();
    if ($envPw !== '' && strcasecmp(trim($username), $envUser) === 0 && hash_equals($envPw, $password)) {
        app_mark_user_authenticated([
            'id' => 0,
            'username' => $envUser,
            'display_name' => 'مدير النظام',
            'role' => 'admin',
            'pw_ver' => hash('sha256', $envPw),
        ], $remember, true);
        return [
            'id' => 0,
            'username' => $envUser,
            'display_name' => 'مدير النظام',
            'role' => 'admin',
        ];
    }

    $user = $db->authenticateUser($username, $password);
    if ($user === null) {
        return null;
    }

    app_mark_user_authenticated($user, $remember, false);
    unset($user['pw_ver']);
    return $user;
}

function app_mark_user_authenticated(array $user, bool $remember = false, bool $isEnvAuth = false): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            $lifetime = $remember ? (time() + 86400 * 30) : 0;
            setcookie(
                session_name(),
                session_id(),
                $lifetime,
                $params['path'],
                $params['domain'],
                (bool)$params['secure'],
                (bool)$params['httponly']
            );
        }
    }
    $_SESSION['screenshop_authed'] = true;
    $_SESSION['screenshop_user_id'] = (int)$user['id'];
    $_SESSION['screenshop_pw_ver'] = (string)($user['pw_ver'] ?? '');
    $_SESSION['screenshop_env_auth'] = $isEnvAuth;
}

function app_logout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool)$params['secure'],
            (bool)$params['httponly']
        );
    }
    session_destroy();
}

function app_environment_report(InventoryDatabase $db, BotProcessManager $botMgr): array
{
    $dbPath = $db->getDbPath();
    $dbDir = dirname($dbPath);
    $dbWritable = is_file($dbPath) ? is_writable($dbPath) : is_writable($dbDir);
    $execSupported = BotProcessManager::isBackgroundExecSupported();
    $workerPath = realpath(__DIR__ . '/../bot_worker.php') ?: (__DIR__ . '/../bot_worker.php');
    $phpCli = $botMgr->getPhpCliBinary();

    return [
        'php_version' => PHP_VERSION,
        'php_ok' => version_compare(PHP_VERSION, '8.1.0', '>='),
        'extensions' => [
            'pdo_sqlite' => extension_loaded('pdo_sqlite'),
            'curl' => extension_loaded('curl'),
            'mbstring' => extension_loaded('mbstring'),
            'openssl' => extension_loaded('openssl'),
            'session' => extension_loaded('session'),
            'json' => extension_loaded('json'),
        ],
        'db_path' => $dbPath,
        'db_writable' => $dbWritable,
        'background_exec_supported' => $execSupported,
        'cron_command' => "{$phpCli} \"{$workerPath}\" --once",
    ];
}


function app_uploads_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $guard = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($guard)) {
        @file_put_contents($guard, "php_flag engine off\nRemoveHandler .php .phtml\n<FilesMatch \"\\.(php|phtml|phar)$\">\n  Require all denied\n</FilesMatch>\n");
    }
    return $dir;
}
