<?php
/**
 * SQLite repository for phone screen inventory, orders, invoices, sales, settings, and bot state.
 */

declare(strict_types=1);

require_once __DIR__ . '/Models.php';

class InventoryDatabase
{
    private string $dbPath;
    private ?PDO $pdo = null;

    public function __construct(?string $dbPath = null)
    {
        $this->dbPath = $dbPath ?? (function_exists('app_db_path') ? app_db_path() : (__DIR__ . '/../inventory.db'));
        $this->initSchema();
    }

    public function getDbPath(): string
    {
        return $this->dbPath;
    }

    private function connect(): PDO
    {
        if ($this->pdo === null) {
            $dir = dirname($this->dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            $pdo = new PDO('sqlite:' . $this->dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo = $pdo;
        }
        return $this->pdo;
    }

    private function initSchema(): void
    {
        $conn = $this->connect();
        $conn->exec("
            CREATE TABLE IF NOT EXISTS screens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                brand TEXT NOT NULL,
                model TEXT NOT NULL,
                quality TEXT NOT NULL,
                price_dzd INTEGER NOT NULL CHECK (price_dzd >= 0),
                cost_dzd INTEGER NOT NULL DEFAULT 0 CHECK (cost_dzd >= 0),
                quantity INTEGER NOT NULL DEFAULT 0 CHECK (quantity >= 0),
                notes TEXT NOT NULL DEFAULT '',
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $cols = [];
        foreach ($conn->query('PRAGMA table_info(screens)')->fetchAll() as $col) {
            $cols[(string)$col['name']] = true;
        }
        if (!isset($cols['cost_dzd'])) {
            $conn->exec('ALTER TABLE screens ADD COLUMN cost_dzd INTEGER NOT NULL DEFAULT 0');
        }

        $conn->exec("
            CREATE INDEX IF NOT EXISTS idx_screens_brand_model
            ON screens (brand, model)
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS settings (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS subscribers (
                chat_id INTEGER PRIMARY KEY,
                username TEXT NOT NULL DEFAULT '',
                first_name TEXT NOT NULL DEFAULT '',
                last_seen TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER,
                screen_name TEXT NOT NULL,
                quality TEXT NOT NULL DEFAULT '',
                price_dzd INTEGER NOT NULL CHECK (price_dzd >= 0),
                customer_chat_id INTEGER NOT NULL,
                customer_username TEXT NOT NULL DEFAULT '',
                customer_name TEXT NOT NULL DEFAULT '',
                customer_phone TEXT NOT NULL,
                customer_address TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS invoices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                invoice_number TEXT NOT NULL,
                invoice_type TEXT NOT NULL,
                party_name TEXT NOT NULL,
                party_phone TEXT NOT NULL DEFAULT '',
                notes TEXT NOT NULL DEFAULT '',
                total_amount_dzd INTEGER NOT NULL DEFAULT 0,
                total_cost_dzd INTEGER NOT NULL DEFAULT 0,
                total_profit_dzd INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS invoice_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                invoice_id INTEGER NOT NULL,
                screen_id INTEGER,
                screen_name TEXT NOT NULL,
                quality TEXT NOT NULL DEFAULT '',
                quantity INTEGER NOT NULL CHECK (quantity > 0),
                unit_cost_dzd INTEGER NOT NULL DEFAULT 0,
                unit_price_dzd INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS sales (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                screen_id INTEGER,
                screen_name TEXT NOT NULL,
                quantity INTEGER NOT NULL CHECK (quantity > 0),
                unit_cost_dzd INTEGER NOT NULL DEFAULT 0,
                unit_price_dzd INTEGER NOT NULL DEFAULT 0,
                profit_dzd INTEGER NOT NULL DEFAULT 0,
                source TEXT NOT NULL DEFAULT 'direct',
                invoice_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $salesCols = [];
        foreach ($conn->query('PRAGMA table_info(sales)')->fetchAll() as $col) {
            $salesCols[(string)$col['name']] = true;
        }
        if (!isset($salesCols['order_id'])) {
            $conn->exec('ALTER TABLE sales ADD COLUMN order_id INTEGER');
        }
        $conn->exec('CREATE INDEX IF NOT EXISTS idx_sales_order_id ON sales (order_id)');

        // Extra tables for PHP web bot runtime, logs, and persistent conversation state
        $conn->exec("
            CREATE TABLE IF NOT EXISTS bot_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS bot_state (
                chat_id INTEGER PRIMARY KEY,
                state_json TEXT NOT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS bot_runtime (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                running INTEGER NOT NULL DEFAULT 0,
                status_label TEXT NOT NULL DEFAULT 'متوقف',
                bot_username TEXT NOT NULL DEFAULT '',
                pid INTEGER DEFAULT NULL,
                stop_requested INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");
        $conn->exec("INSERT OR IGNORE INTO bot_runtime (id, running, status_label) VALUES (1, 0, 'متوقف')");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                display_name TEXT NOT NULL DEFAULT '',
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'admin',
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                last_login_at TEXT DEFAULT NULL
            )
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS login_attempts (
                client_key TEXT PRIMARY KEY,
                failures INTEGER NOT NULL DEFAULT 0,
                locked_until INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0
            )
        ");

        $screenCols2 = [];
        foreach ($conn->query('PRAGMA table_info(screens)')->fetchAll() as $col) {
            $screenCols2[(string)$col['name']] = true;
        }
        if (!isset($screenCols2['image_path'])) {
            $conn->exec("ALTER TABLE screens ADD COLUMN image_path TEXT NOT NULL DEFAULT ''");
        }

        $conn->exec("
            CREATE TABLE IF NOT EXISTS debts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                customer_name TEXT NOT NULL,
                customer_phone TEXT NOT NULL DEFAULT '',
                total_dzd INTEGER NOT NULL CHECK (total_dzd > 0),
                note TEXT NOT NULL DEFAULT '',
                screen_id INTEGER,
                screen_name TEXT NOT NULL DEFAULT '',
                quantity INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");
        $conn->exec("
            CREATE TABLE IF NOT EXISTS debt_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                debt_id INTEGER NOT NULL,
                amount_dzd INTEGER NOT NULL CHECK (amount_dzd > 0),
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE CASCADE
            )
        ");
        $conn->exec("
            CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL DEFAULT '',
                action TEXT NOT NULL,
                details TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");
        $conn->exec("
            CREATE TABLE IF NOT EXISTS meta (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
        ");
    }

    private static function validateScreenFields(
        string $brand,
        string $model,
        string $quality,
        int $priceDzd,
        int $quantity
    ): array {
        $cBrand = trim($brand);
        $cModel = trim($model);
        $cQuality = trim($quality);

        if ($cBrand === '') {
            throw new InvalidArgumentException('يرجى إدخال الماركة (Brand).');
        }
        if ($cModel === '') {
            throw new InvalidArgumentException('يرجى إدخال الموديل (Model).');
        }
        if ($cQuality === '') {
            throw new InvalidArgumentException('يرجى اختيار أو إدخال الجودة (Quality).');
        }
        if ($priceDzd < 0) {
            throw new InvalidArgumentException('السعر لا يمكن أن يكون سالباً.');
        }
        if ($quantity < 0) {
            throw new InvalidArgumentException('الكمية لا يمكن أن تكون سالبة.');
        }

        return [$cBrand, $cModel, $cQuality, $priceDzd, $quantity];
    }

    private static function rowToScreen(array $row): array
    {
        $price = (int)$row['price_dzd'];
        $cost = isset($row['cost_dzd']) ? (int)$row['cost_dzd'] : 0;
        $qty = (int)$row['quantity'];
        $brand = (string)$row['brand'];
        $model = (string)$row['model'];
        return [
            'id' => (int)$row['id'],
            'brand' => $brand,
            'model' => $model,
            'quality' => (string)$row['quality'],
            'price_dzd' => $price,
            'cost_dzd' => $cost,
            'quantity' => $qty,
            'notes' => (string)$row['notes'],
            'updated_at' => (string)$row['updated_at'],
            'is_available' => $qty > 0,
            'display_name' => trim($brand . ' ' . $model),
            'profit_per_unit' => $price - $cost,
            'image_path' => (string)($row['image_path'] ?? ''),
            'code' => 'SCR-' . (int)$row['id'],
        ];
    }

    public function addScreen(
        string $brand,
        string $model,
        string $quality,
        int $priceDzd,
        int $quantity,
        string $notes = '',
        int $costDzd = 0
    ): array {
        [$cBrand, $cModel, $cQuality, $cPrice, $cQty] = self::validateScreenFields(
            $brand,
            $model,
            $quality,
            $priceDzd,
            $quantity
        );
        if ($costDzd < 0) {
            throw new InvalidArgumentException('سعر الشراء لا يمكن أن يكون سالباً.');
        }
        $cNotes = trim($notes);
        $conn = $this->connect();
        $stmt = $conn->prepare("
            INSERT INTO screens (brand, model, quality, price_dzd, cost_dzd, quantity, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$cBrand, $cModel, $cQuality, $cPrice, $costDzd, $cQty, $cNotes]);
        $newId = (int)$conn->lastInsertId();
        $row = $this->getScreen($newId);
        assert($row !== null);
        return $row;
    }

    public function updateScreen(
        int $screenId,
        string $brand,
        string $model,
        string $quality,
        int $priceDzd,
        int $quantity,
        string $notes = '',
        int $costDzd = 0
    ): array {
        [$cBrand, $cModel, $cQuality, $cPrice, $cQty] = self::validateScreenFields(
            $brand,
            $model,
            $quality,
            $priceDzd,
            $quantity
        );
        if ($costDzd < 0) {
            throw new InvalidArgumentException('سعر الشراء لا يمكن أن يكون سالباً.');
        }
        $cNotes = trim($notes);
        $conn = $this->connect();
        $stmt = $conn->prepare("
            UPDATE screens
            SET brand = ?, model = ?, quality = ?, price_dzd = ?, cost_dzd = ?,
                quantity = ?, notes = ?, updated_at = datetime('now', 'localtime')
            WHERE id = ?
        ");
        $stmt->execute([$cBrand, $cModel, $cQuality, $cPrice, $costDzd, $cQty, $cNotes, $screenId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException("الشاشة رقم {$screenId} غير موجودة.");
        }
        $row = $this->getScreen($screenId);
        assert($row !== null);
        return $row;
    }

    public function adjustQuantity(int $screenId, int $delta): array
    {
        $conn = $this->connect();
        $existing = $this->getScreen($screenId);
        if ($existing === null) {
            throw new RuntimeException("الشاشة رقم {$screenId} غير موجودة.");
        }
        $newQty = max(0, (int)$existing['quantity'] + $delta);
        $stmt = $conn->prepare("
            UPDATE screens
            SET quantity = ?, updated_at = datetime('now', 'localtime')
            WHERE id = ?
        ");
        $stmt->execute([$newQty, $screenId]);
        $updated = $this->getScreen($screenId);
        assert($updated !== null);
        return $updated;
    }

    public function deleteScreen(int $screenId): bool
    {
        $stmt = $this->connect()->prepare('DELETE FROM screens WHERE id = ?');
        $stmt->execute([$screenId]);
        return $stmt->rowCount() > 0;
    }

    public function listRecentScreens(int $limit = 10, bool $onlyAvailable = true): array
    {
        $whereSql = $onlyAvailable ? 'WHERE quantity > 0' : '';
        $safeLimit = max(1, $limit);
        $stmt = $this->connect()->prepare("SELECT * FROM screens {$whereSql} ORDER BY id DESC LIMIT ?");
        $stmt->execute([$safeLimit]);
        return array_map([self::class, 'rowToScreen'], $stmt->fetchAll());
    }

    public function getScreen(int $screenId): ?array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM screens WHERE id = ?');
        $stmt->execute([$screenId]);
        $row = $stmt->fetch();
        return $row ? self::rowToScreen($row) : null;
    }

    public function listScreens(
        string $searchQuery = '',
        bool $onlyAvailable = false,
        string $brandFilter = ''
    ): array {
        $clauses = [];
        $params = [];

        if ($onlyAvailable) {
            $clauses[] = 'quantity > 0';
        }
        if (trim($brandFilter) !== '') {
            $clauses[] = 'LOWER(brand) = LOWER(?)';
            $params[] = trim($brandFilter);
        }

        $tokens = preg_split('/\s+/u', trim($searchQuery)) ?: [];
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $clauses[] = "LOWER(brand || ' ' || model || ' ' || quality || ' ' || notes) LIKE LOWER(?)";
            $params[] = "%{$token}%";
        }

        $whereSql = !empty($clauses) ? ('WHERE ' . implode(' AND ', $clauses)) : '';
        $sql = "
            SELECT * FROM screens
            {$whereSql}
            ORDER BY (quantity > 0) DESC, brand ASC, model ASC, price_dzd ASC
        ";
        $stmt = $this->connect()->prepare($sql);
        $stmt->execute($params);
        return array_map([self::class, 'rowToScreen'], $stmt->fetchAll());
    }

    public function getBrands(bool $onlyAvailable = false): array
    {
        $whereSql = $onlyAvailable ? 'WHERE quantity > 0' : '';
        $rows = $this->connect()->query("SELECT DISTINCT brand FROM screens {$whereSql} ORDER BY brand ASC")->fetchAll();
        return array_map(static fn(array $r): string => (string)$r['brand'], $rows);
    }

    public function getStats(): array
    {
        $row = $this->connect()->query("
            SELECT
                COUNT(*) AS total_skus,
                COALESCE(SUM(CASE WHEN quantity > 0 THEN 1 ELSE 0 END), 0) AS available_skus,
                COALESCE(SUM(CASE WHEN quantity = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_skus,
                COALESCE(SUM(quantity), 0) AS total_units
            FROM screens
        ")->fetch();
        return [
            'total_skus' => (int)$row['total_skus'],
            'available_skus' => (int)$row['available_skus'],
            'out_of_stock_skus' => (int)$row['out_of_stock_skus'],
            'total_units' => (int)$row['total_units'],
        ];
    }

    public function loadSettings(): array
    {
        $defaults = default_settings();
        $rows = $this->connect()->query('SELECT key, value FROM settings')->fetchAll();
        $data = [];
        foreach ($rows as $r) {
            $data[(string)$r['key']] = (string)$r['value'];
        }
        return [
            'bot_token' => $data['bot_token'] ?? $defaults['bot_token'],
            'channel_id' => $data['channel_id'] ?? $defaults['channel_id'],
            'shop_name' => $data['shop_name'] ?? $defaults['shop_name'],
            'contact_phone' => $data['contact_phone'] ?? $defaults['contact_phone'],
            'currency' => $data['currency'] ?? $defaults['currency'],
            'welcome_message' => $data['welcome_message'] ?? $defaults['welcome_message'],
            'auto_start_bot' => ($data['auto_start_bot'] ?? '1') === '1',
            'admin_chat_id' => $data['admin_chat_id'] ?? $defaults['admin_chat_id'],
            'low_stock_threshold' => max(0, (int)($data['low_stock_threshold'] ?? $defaults['low_stock_threshold'])),
            'notify_customer' => ($data['notify_customer'] ?? '1') === '1',
            'daily_backup' => ($data['daily_backup'] ?? '1') === '1',
        ];
    }

    public function saveSettings(array $settings): array
    {
        $defaults = default_settings();
        $pairs = [
            'bot_token' => trim((string)($settings['bot_token'] ?? '')),
            'channel_id' => trim((string)($settings['channel_id'] ?? '')),
            'shop_name' => trim((string)($settings['shop_name'] ?? '')) ?: $defaults['shop_name'],
            'contact_phone' => trim((string)($settings['contact_phone'] ?? '')),
            'currency' => trim((string)($settings['currency'] ?? '')) ?: 'دج',
            'welcome_message' => trim((string)($settings['welcome_message'] ?? '')) ?: $defaults['welcome_message'],
            'auto_start_bot' => !empty($settings['auto_start_bot']) ? '1' : '0',
            'admin_chat_id' => trim((string)($settings['admin_chat_id'] ?? '')),
            'low_stock_threshold' => (string)max(0, (int)($settings['low_stock_threshold'] ?? $defaults['low_stock_threshold'])),
            'notify_customer' => !empty($settings['notify_customer']) ? '1' : '0',
            'daily_backup' => !empty($settings['daily_backup']) ? '1' : '0',
        ];

        $conn = $this->connect();
        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare("
                INSERT INTO settings (key, value) VALUES (?, ?)
                ON CONFLICT(key) DO UPDATE SET value = excluded.value
            ");
            foreach ($pairs as $k => $v) {
                $stmt->execute([$k, $v]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        return $this->loadSettings();
    }

    public function hasAdminPassword(): bool
    {
        $stmt = $this->connect()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute(['admin_password_hash']);
        $val = $stmt->fetchColumn();
        return is_string($val) && trim($val) !== '';
    }

    public function getAdminPasswordVersion(): string
    {
        $stmt = $this->connect()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute(['admin_password_hash']);
        $val = $stmt->fetchColumn();
        return is_string($val) && $val !== '' ? hash('sha256', $val) : '';
    }

    public function setAdminPassword(string $password): void
    {
        $clean = trim($password);
        if (mb_strlen($clean, 'UTF-8') < 4) {
            throw new InvalidArgumentException('كلمة المرور يجب أن تتكون من 4 أحرف على الأقل.');
        }
        $hash = password_hash($clean, PASSWORD_DEFAULT);
        $stmt = $this->connect()->prepare("
            INSERT INTO settings (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ");
        $stmt->execute(['admin_password_hash', $hash]);
    }

    public function clearAdminPassword(): void
    {
        $stmt = $this->connect()->prepare('DELETE FROM settings WHERE key = ?');
        $stmt->execute(['admin_password_hash']);
    }

    public function verifyAdminPassword(string $password): bool
    {
        $stmt = $this->connect()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute(['admin_password_hash']);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || $hash === '') {
            return false;
        }
        return password_verify($password, $hash);
    }

    public function getBotUpdateOffset(): int
    {
        $stmt = $this->connect()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute(['bot_update_offset']);
        $val = $stmt->fetchColumn();
        return is_string($val) && is_numeric($val) ? max(0, (int)$val) : 0;
    }

    public function setBotUpdateOffset(int $offset): void
    {
        $stmt = $this->connect()->prepare("
            INSERT INTO settings (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ");
        $stmt->execute(['bot_update_offset', (string)max(0, $offset)]);
    }

    // --- Users & Login Security ---

    private static function rowToUser(array $row, bool $includePwVer = false): array
    {
        $out = [
            'id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'display_name' => (string)($row['display_name'] ?? ''),
            'role' => (string)($row['role'] ?? 'admin'),
            'created_at' => (string)($row['created_at'] ?? ''),
            'last_login_at' => (string)($row['last_login_at'] ?? ''),
        ];
        if ($includePwVer) {
            $out['pw_ver'] = hash('sha256', (string)$row['password_hash']);
        }
        return $out;
    }

    private static function validateUsername(string $username): string
    {
        $clean = trim($username);
        if (!preg_match('/^[a-zA-Z0-9_.\-@]{3,32}$/', $clean)) {
            throw new InvalidArgumentException(
                'اسم المستخدم يجب أن يتكون من 3 إلى 32 حرفاً (أحرف إنجليزية أو أرقام أو _ . - @ بدون مسافات).'
            );
        }
        return $clean;
    }

    public function countUsers(): int
    {
        return (int)$this->connect()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function listUsers(): array
    {
        $rows = $this->connect()->query('SELECT * FROM users ORDER BY id ASC')->fetchAll();
        return array_map(static fn(array $r): array => self::rowToUser($r), $rows);
    }

    public function getUserById(int $userId, bool $includePwVer = false): ?array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ? self::rowToUser($row, $includePwVer) : null;
    }

    public function createUser(
        string $username,
        string $password,
        string $displayName = '',
        string $role = 'admin'
    ): array {
        $cleanUser = self::validateUsername($username);
        $cleanPw = trim($password);
        if (mb_strlen($cleanPw, 'UTF-8') < 4) {
            throw new InvalidArgumentException('كلمة المرور يجب أن تتكون من 4 أحرف على الأقل.');
        }
        $cleanDisplay = trim($displayName);
        $cleanRole = in_array($role, ['admin', 'staff'], true) ? $role : 'admin';

        $conn = $this->connect();
        $dup = $conn->prepare('SELECT id FROM users WHERE username = ?');
        $dup->execute([$cleanUser]);
        if ($dup->fetchColumn() !== false) {
            throw new InvalidArgumentException("اسم المستخدم «{$cleanUser}» مستخدم مسبقاً.");
        }

        $hash = password_hash($cleanPw, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("
            INSERT INTO users (username, display_name, password_hash, role)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$cleanUser, $cleanDisplay !== '' ? $cleanDisplay : $cleanUser, $hash, $cleanRole]);
        $created = $this->getUserById((int)$conn->lastInsertId());
        assert($created !== null);
        return $created;
    }

    public function updateUserAccount(
        int $userId,
        string $username,
        string $displayName = '',
        string $newPassword = ''
    ): array {
        $existing = $this->getUserById($userId);
        if ($existing === null) {
            throw new RuntimeException('الحساب غير موجود.');
        }
        $cleanUser = self::validateUsername($username);
        $cleanDisplay = trim($displayName) !== '' ? trim($displayName) : $cleanUser;

        $conn = $this->connect();
        $dup = $conn->prepare('SELECT id FROM users WHERE username = ? AND id != ?');
        $dup->execute([$cleanUser, $userId]);
        if ($dup->fetchColumn() !== false) {
            throw new InvalidArgumentException("اسم المستخدم «{$cleanUser}» مستخدم مسبقاً.");
        }

        $cleanPw = trim($newPassword);
        if ($cleanPw !== '') {
            if (mb_strlen($cleanPw, 'UTF-8') < 4) {
                throw new InvalidArgumentException('كلمة المرور الجديدة يجب أن تتكون من 4 أحرف على الأقل.');
            }
            $hash = password_hash($cleanPw, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET username = ?, display_name = ?, password_hash = ? WHERE id = ?');
            $stmt->execute([$cleanUser, $cleanDisplay, $hash, $userId]);
        } else {
            $stmt = $conn->prepare('UPDATE users SET username = ?, display_name = ? WHERE id = ?');
            $stmt->execute([$cleanUser, $cleanDisplay, $userId]);
        }

        $updated = $this->getUserById($userId, true);
        assert($updated !== null);
        return $updated;
    }

    public function deleteUser(int $userId): bool
    {
        if ($this->countUsers() <= 1) {
            throw new InvalidArgumentException('لا يمكن حذف آخر حساب مدير في النظام.');
        }
        $stmt = $this->connect()->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->rowCount() > 0;
    }

    public function authenticateUser(string $username, string $password): ?array
    {
        $cleanUser = trim($username);
        if ($cleanUser === '' || $password === '') {
            return null;
        }
        $conn = $this->connect();
        $stmt = $conn->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$cleanUser]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            return null;
        }
        $conn->prepare("UPDATE users SET last_login_at = datetime('now', 'localtime') WHERE id = ?")
            ->execute([(int)$row['id']]);
        return $this->getUserById((int)$row['id'], true);
    }

    public function getLoginLockRemaining(string $clientKey): int
    {
        $stmt = $this->connect()->prepare('SELECT locked_until FROM login_attempts WHERE client_key = ?');
        $stmt->execute([$clientKey]);
        $lockedUntil = (int)$stmt->fetchColumn();
        $now = time();
        return $lockedUntil > $now ? ($lockedUntil - $now) : 0;
    }

    public function recordFailedLogin(string $clientKey, int $maxAttempts = 5, int $lockSeconds = 60): int
    {
        $now = time();
        $conn = $this->connect();
        $stmt = $conn->prepare('SELECT failures, updated_at FROM login_attempts WHERE client_key = ?');
        $stmt->execute([$clientKey]);
        $row = $stmt->fetch();
        $failures = ($row && ($now - (int)$row['updated_at']) < 900) ? ((int)$row['failures'] + 1) : 1;
        $lockedUntil = $failures >= $maxAttempts ? ($now + $lockSeconds) : 0;
        if ($failures >= $maxAttempts) {
            $failures = 0;
        }
        $conn->prepare("
            INSERT INTO login_attempts (client_key, failures, locked_until, updated_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT(client_key) DO UPDATE SET
                failures = excluded.failures,
                locked_until = excluded.locked_until,
                updated_at = excluded.updated_at
        ")->execute([$clientKey, $failures, $lockedUntil, $now]);
        return $lockedUntil > $now ? $lockSeconds : 0;
    }

    public function clearLoginFailures(string $clientKey): void
    {
        $this->connect()->prepare('DELETE FROM login_attempts WHERE client_key = ?')->execute([$clientKey]);
    }

    public function upsertSubscriber(int $chatId, string $username = '', string $firstName = ''): void
    {
        $stmt = $this->connect()->prepare("
            INSERT INTO subscribers (chat_id, username, first_name)
            VALUES (?, ?, ?)
            ON CONFLICT(chat_id) DO UPDATE SET
                username = excluded.username,
                first_name = excluded.first_name,
                last_seen = datetime('now', 'localtime')
        ");
        $stmt->execute([$chatId, trim($username), trim($firstName)]);
    }

    public function listSubscriberIds(): array
    {
        $rows = $this->connect()->query('SELECT chat_id FROM subscribers ORDER BY last_seen DESC')->fetchAll();
        return array_map(static fn(array $r): int => (int)$r['chat_id'], $rows);
    }

    public function getSubscriberCount(): int
    {
        $row = $this->connect()->query('SELECT COUNT(*) AS cnt FROM subscribers')->fetch();
        return (int)$row['cnt'];
    }

    private static function rowToOrder(array $row): array
    {
        $status = (string)$row['status'];
        return [
            'id' => (int)$row['id'],
            'screen_id' => $row['screen_id'] !== null ? (int)$row['screen_id'] : null,
            'screen_name' => (string)$row['screen_name'],
            'quality' => (string)$row['quality'],
            'price_dzd' => (int)$row['price_dzd'],
            'customer_chat_id' => (int)$row['customer_chat_id'],
            'customer_username' => (string)$row['customer_username'],
            'customer_name' => (string)$row['customer_name'],
            'customer_phone' => (string)$row['customer_phone'],
            'customer_address' => (string)$row['customer_address'],
            'status' => $status,
            'status_label' => ORDER_STATUS_LABELS[$status] ?? $status,
            'created_at' => (string)$row['created_at'],
        ];
    }

    public function createOrder(
        ?int $screenId,
        string $screenName,
        string $quality,
        int $priceDzd,
        int $customerChatId,
        string $customerPhone,
        string $customerUsername = '',
        string $customerName = '',
        string $customerAddress = ''
    ): array {
        $cleanName = trim($screenName);
        $cleanPhone = trim($customerPhone);
        if ($cleanName === '') {
            throw new InvalidArgumentException('اسم الشاشة مطلوب لإنشاء الطلب.');
        }
        if ($cleanPhone === '') {
            throw new InvalidArgumentException('رقم هاتف الزبون مطلوب لإنشاء الطلب.');
        }
        if ($priceDzd < 0) {
            throw new InvalidArgumentException('السعر لا يمكن أن يكون سالباً.');
        }

        $conn = $this->connect();
        $stmt = $conn->prepare("
            INSERT INTO orders (
                screen_id, screen_name, quality, price_dzd,
                customer_chat_id, customer_username, customer_name,
                customer_phone, customer_address, status
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $screenId,
            $cleanName,
            trim($quality),
            $priceDzd,
            $customerChatId,
            trim($customerUsername),
            trim($customerName),
            $cleanPhone,
            trim($customerAddress),
            ORDER_STATUS_PENDING,
        ]);
        $order = $this->getOrder((int)$conn->lastInsertId());
        assert($order !== null);
        return $order;
    }

    public function getOrder(int $orderId): ?array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row ? self::rowToOrder($row) : null;
    }

    public function listOrders(string $statusFilter = ''): array
    {
        $cleanStatus = trim($statusFilter);
        $conn = $this->connect();
        if ($cleanStatus !== '') {
            $stmt = $conn->prepare('SELECT * FROM orders WHERE status = ? ORDER BY id DESC');
            $stmt->execute([$cleanStatus]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $conn->query('SELECT * FROM orders ORDER BY id DESC')->fetchAll();
        }
        return array_map([self::class, 'rowToOrder'], $rows);
    }

    public function updateOrderStatus(int $orderId, string $status): ?array
    {
        $cleanStatus = trim($status);
        if (!array_key_exists($cleanStatus, ORDER_STATUS_LABELS)) {
            throw new InvalidArgumentException('حالة الطلب غير صالحة.');
        }
        $existing = $this->getOrder($orderId);
        if ($existing === null) {
            return null;
        }

        // A "committed" order (confirmed or delivered) has already taken one unit
        // out of stock and recorded its profit.
        $committed = [ORDER_STATUS_CONFIRMED, ORDER_STATUS_DELIVERED];
        $wasCommitted = in_array($existing['status'], $committed, true);
        $willBeCommitted = in_array($cleanStatus, $committed, true);

        if (!$wasCommitted && $willBeCommitted && $existing['screen_id'] !== null) {
            $stockScreen = $this->getScreen((int)$existing['screen_id']);
            if ($stockScreen !== null && (int)$stockScreen['quantity'] <= 0) {
                throw new InvalidArgumentException('لا يمكن قبول الطلب: الكمية غير متوفرة في المخزون.');
            }
        }

        $conn = $this->connect();
        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare('UPDATE orders SET status = ? WHERE id = ?');
            $stmt->execute([$cleanStatus, $orderId]);

            if (!$wasCommitted && $willBeCommitted) {
                $unitCost = 0;
                if ($existing['screen_id'] !== null) {
                    $screen = $this->getScreen((int)$existing['screen_id']);
                    if ($screen !== null) {
                        $unitCost = (int)$screen['cost_dzd'];
                        if ((int)$screen['quantity'] > 0) {
                            $this->adjustQuantity((int)$screen['id'], -1);
                        }
                    }
                }
                $this->recordSale(
                    $existing['screen_id'],
                    (string)$existing['screen_name'],
                    1,
                    $unitCost,
                    (int)$existing['price_dzd'],
                    'order',
                    null,
                    $orderId
                );
            } elseif ($wasCommitted && !$willBeCommitted) {
                // Cancelled or moved back to pending: undo the stock and profit.
                $del = $conn->prepare('DELETE FROM sales WHERE order_id = ?');
                $del->execute([$orderId]);
                if ($del->rowCount() > 0 && $existing['screen_id'] !== null
                    && $this->getScreen((int)$existing['screen_id']) !== null) {
                    $this->adjustQuantity((int)$existing['screen_id'], 1);
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }

        return $this->getOrder($orderId);
    }

    public function deleteOrder(int $orderId): bool
    {
        $stmt = $this->connect()->prepare('DELETE FROM orders WHERE id = ?');
        $stmt->execute([$orderId]);
        return $stmt->rowCount() > 0;
    }

    public function getPendingOrdersCount(): int
    {
        $stmt = $this->connect()->prepare('SELECT COUNT(*) AS cnt FROM orders WHERE status = ?');
        $stmt->execute([ORDER_STATUS_PENDING]);
        $row = $stmt->fetch();
        return (int)$row['cnt'];
    }

    private static function rowToInvoiceItem(array $row): array
    {
        $qty = (int)$row['quantity'];
        $cost = (int)$row['unit_cost_dzd'];
        $price = (int)$row['unit_price_dzd'];
        return [
            'id' => (int)$row['id'],
            'invoice_id' => (int)$row['invoice_id'],
            'screen_id' => $row['screen_id'] !== null ? (int)$row['screen_id'] : null,
            'screen_name' => (string)$row['screen_name'],
            'quality' => (string)$row['quality'],
            'quantity' => $qty,
            'unit_cost_dzd' => $cost,
            'unit_price_dzd' => $price,
            'line_total_dzd' => $price * $qty,
            'line_cost_dzd' => $cost * $qty,
            'line_profit_dzd' => ($price - $cost) * $qty,
        ];
    }

    private function rowToInvoice(array $row): array
    {
        $invId = (int)$row['id'];
        $stmt = $this->connect()->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC');
        $stmt->execute([$invId]);
        $items = array_map([self::class, 'rowToInvoiceItem'], $stmt->fetchAll());
        $type = (string)$row['invoice_type'];
        return [
            'id' => $invId,
            'invoice_number' => (string)$row['invoice_number'],
            'invoice_type' => $type,
            'type_label' => INVOICE_TYPE_LABELS[$type] ?? $type,
            'party_name' => (string)$row['party_name'],
            'party_phone' => (string)$row['party_phone'],
            'notes' => (string)$row['notes'],
            'total_amount_dzd' => (int)$row['total_amount_dzd'],
            'total_cost_dzd' => (int)$row['total_cost_dzd'],
            'total_profit_dzd' => (int)$row['total_profit_dzd'],
            'created_at' => (string)$row['created_at'],
            'items' => $items,
        ];
    }

    private static function rowToSale(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'screen_id' => $row['screen_id'] !== null ? (int)$row['screen_id'] : null,
            'screen_name' => (string)$row['screen_name'],
            'quantity' => (int)$row['quantity'],
            'unit_cost_dzd' => (int)$row['unit_cost_dzd'],
            'unit_price_dzd' => (int)$row['unit_price_dzd'],
            'profit_dzd' => (int)$row['profit_dzd'],
            'source' => (string)$row['source'],
            'invoice_id' => $row['invoice_id'] !== null ? (int)$row['invoice_id'] : null,
            'created_at' => (string)$row['created_at'],
        ];
    }

    public function recordSale(
        ?int $screenId,
        string $screenName,
        int $quantity,
        int $unitCostDzd,
        int $unitPriceDzd,
        string $source = 'direct',
        ?int $invoiceId = null,
        ?int $orderId = null
    ): array {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('الكمية المباعة يجب أن تكون أكبر من صفر.');
        }
        if ($unitCostDzd < 0 || $unitPriceDzd < 0) {
            throw new InvalidArgumentException('الأسعار لا يمكن أن تكون سالبة.');
        }
        $profit = ($unitPriceDzd - $unitCostDzd) * $quantity;
        $conn = $this->connect();
        $stmt = $conn->prepare("
            INSERT INTO sales (
                screen_id, screen_name, quantity, unit_cost_dzd,
                unit_price_dzd, profit_dzd, source, invoice_id, order_id
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $screenId,
            trim($screenName),
            $quantity,
            $unitCostDzd,
            $unitPriceDzd,
            $profit,
            trim($source) ?: 'direct',
            $invoiceId,
            $orderId,
        ]);
        $row = $conn->prepare('SELECT * FROM sales WHERE id = ?');
        $row->execute([(int)$conn->lastInsertId()]);
        return self::rowToSale($row->fetch());
    }

    public function createInvoice(
        string $invoiceType,
        string $partyName,
        array $items,
        string $invoiceNumber = '',
        string $partyPhone = '',
        string $notes = '',
        bool $updateInventory = true
    ): array {
        $cleanType = trim($invoiceType);
        if (!array_key_exists($cleanType, INVOICE_TYPE_LABELS)) {
            throw new InvalidArgumentException('نوع الفاتورة غير صالح.');
        }
        $cleanParty = trim($partyName);
        if ($cleanParty === '') {
            throw new InvalidArgumentException('يرجى إدخال اسم الزبون أو المورد.');
        }
        if (empty($items)) {
            throw new InvalidArgumentException('يجب إضافة شاشة واحدة على الأقل إلى الفاتورة.');
        }

        foreach ($items as $line) {
            $qty = (int)($line['quantity'] ?? 0);
            $cost = (int)($line['unit_cost_dzd'] ?? 0);
            $price = (int)($line['unit_price_dzd'] ?? 0);
            if ($qty <= 0) {
                throw new InvalidArgumentException('كمية كل صنف يجب أن تكون أكبر من صفر.');
            }
            if ($cost < 0 || $price < 0) {
                throw new InvalidArgumentException('الأسعار لا يمكن أن تكون سالبة.');
            }
        }

        $conn = $this->connect();
        $conn->beginTransaction();
        try {
            if ($cleanType === INVOICE_TYPE_SALE) {
                $totalAmount = 0;
                $totalCost = 0;
                foreach ($items as $line) {
                    $q = (int)$line['quantity'];
                    $totalAmount += ((int)$line['unit_price_dzd']) * $q;
                    $totalCost += ((int)$line['unit_cost_dzd']) * $q;
                }
                $totalProfit = $totalAmount - $totalCost;
            } else {
                $totalCost = 0;
                foreach ($items as $line) {
                    $totalCost += ((int)$line['unit_cost_dzd']) * ((int)$line['quantity']);
                }
                $totalAmount = $totalCost;
                $totalProfit = 0;
            }

            if ($updateInventory) {
                foreach ($items as $line) {
                    $sid = isset($line['screen_id']) && $line['screen_id'] !== '' ? (int)$line['screen_id'] : null;
                    if ($sid === null) {
                        continue;
                    }
                    $sStmt = $conn->prepare('SELECT * FROM screens WHERE id = ?');
                    $sStmt->execute([$sid]);
                    $sRow = $sStmt->fetch();
                    if (!$sRow) {
                        throw new RuntimeException("الشاشة رقم {$sid} غير موجودة.");
                    }
                    $currentQty = (int)$sRow['quantity'];
                    $lineQty = (int)$line['quantity'];
                    if ($cleanType === INVOICE_TYPE_SALE) {
                        if ($currentQty < $lineQty) {
                            $sName = (string)($line['screen_name'] ?? '');
                            throw new InvalidArgumentException(
                                "الكمية المتوفرة من {$sName} ({$currentQty}) غير كافية."
                            );
                        }
                        $uStmt = $conn->prepare(
                            "UPDATE screens SET quantity = ?, updated_at = datetime('now', 'localtime') WHERE id = ?"
                        );
                        $uStmt->execute([$currentQty - $lineQty, $sid]);
                    } else {
                        $newQty = $currentQty + $lineQty;
                        $unitPrice = (int)($line['unit_price_dzd'] ?? 0);
                        $newPrice = $unitPrice > 0 ? $unitPrice : (int)$sRow['price_dzd'];
                        $uStmt = $conn->prepare("
                            UPDATE screens
                            SET quantity = ?, cost_dzd = ?, price_dzd = ?,
                                updated_at = datetime('now', 'localtime')
                            WHERE id = ?
                        ");
                        $uStmt->execute([$newQty, (int)$line['unit_cost_dzd'], $newPrice, $sid]);
                    }
                }
            }

            $cleanNum = trim($invoiceNumber);
            $invStmt = $conn->prepare("
                INSERT INTO invoices (
                    invoice_number, invoice_type, party_name, party_phone,
                    notes, total_amount_dzd, total_cost_dzd, total_profit_dzd
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $invStmt->execute([
                $cleanNum !== '' ? $cleanNum : 'TEMP',
                $cleanType,
                $cleanParty,
                trim($partyPhone),
                trim($notes),
                $totalAmount,
                $totalCost,
                $totalProfit,
            ]);
            $invId = (int)$conn->lastInsertId();

            if ($cleanNum === '') {
                $prefix = $cleanType === INVOICE_TYPE_SALE ? 'SAL' : 'PUR';
                $cleanNum = sprintf('%s-%04d', $prefix, $invId);
                $conn->prepare('UPDATE invoices SET invoice_number = ? WHERE id = ?')->execute([$cleanNum, $invId]);
            }

            $itemStmt = $conn->prepare("
                INSERT INTO invoice_items (
                    invoice_id, screen_id, screen_name, quality,
                    quantity, unit_cost_dzd, unit_price_dzd
                )
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $saleStmt = $conn->prepare("
                INSERT INTO sales (
                    screen_id, screen_name, quantity, unit_cost_dzd,
                    unit_price_dzd, profit_dzd, source, invoice_id
                )
                VALUES (?, ?, ?, ?, ?, ?, 'invoice', ?)
            ");

            foreach ($items as $line) {
                $sid = isset($line['screen_id']) && $line['screen_id'] !== '' ? (int)$line['screen_id'] : null;
                $sName = trim((string)($line['screen_name'] ?? ''));
                $qual = trim((string)($line['quality'] ?? ''));
                $qty = (int)$line['quantity'];
                $uCost = (int)($line['unit_cost_dzd'] ?? 0);
                $uPrice = (int)($line['unit_price_dzd'] ?? 0);
                $itemStmt->execute([$invId, $sid, $sName, $qual, $qty, $uCost, $uPrice]);

                if ($cleanType === INVOICE_TYPE_SALE) {
                    $lineProfit = ($uPrice - $uCost) * $qty;
                    $saleStmt->execute([$sid, $sName, $qty, $uCost, $uPrice, $lineProfit, $invId]);
                }
            }

            $conn->commit();
            $created = $this->getInvoice($invId);
            assert($created !== null);
            return $created;
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function getInvoice(int $invoiceId): ?array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $row = $stmt->fetch();
        return $row ? $this->rowToInvoice($row) : null;
    }

    public function listInvoices(string $invoiceType = ''): array
    {
        $cleanType = trim($invoiceType);
        $conn = $this->connect();
        if ($cleanType !== '') {
            $stmt = $conn->prepare('SELECT * FROM invoices WHERE invoice_type = ? ORDER BY id DESC');
            $stmt->execute([$cleanType]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $conn->query('SELECT * FROM invoices ORDER BY id DESC')->fetchAll();
        }
        return array_map([$this, 'rowToInvoice'], $rows);
    }

    public function deleteInvoice(int $invoiceId): bool
    {
        $conn = $this->connect();
        $conn->beginTransaction();
        try {
            $conn->prepare('DELETE FROM sales WHERE invoice_id = ?')->execute([$invoiceId]);
            $conn->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$invoiceId]);
            $stmt = $conn->prepare('DELETE FROM invoices WHERE id = ?');
            $stmt->execute([$invoiceId]);
            $deleted = $stmt->rowCount() > 0;
            $conn->commit();
            return $deleted;
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function listSales(): array
    {
        $rows = $this->connect()->query('SELECT * FROM sales ORDER BY id DESC')->fetchAll();
        return array_map([self::class, 'rowToSale'], $rows);
    }

    public function getProfitStats(): array
    {
        $conn = $this->connect();
        $salesRow = $conn->query("
            SELECT
                COALESCE(SUM(unit_price_dzd * quantity), 0) AS revenue,
                COALESCE(SUM(unit_cost_dzd * quantity), 0) AS cost,
                COALESCE(SUM(profit_dzd), 0) AS profit,
                COALESCE(SUM(quantity), 0) AS units
            FROM sales
        ")->fetch();

        $purchStmt = $conn->prepare('SELECT COALESCE(SUM(total_cost_dzd), 0) AS purchases FROM invoices WHERE invoice_type = ?');
        $purchStmt->execute([INVOICE_TYPE_PURCHASE]);
        $purchRow = $purchStmt->fetch();

        $invRow = $conn->query("
            SELECT
                COALESCE(SUM(cost_dzd * quantity), 0) AS inv_cost,
                COALESCE(SUM(price_dzd * quantity), 0) AS inv_sale,
                COALESCE(SUM((price_dzd - cost_dzd) * quantity), 0) AS inv_profit
            FROM screens
        ")->fetch();

        return [
            'total_sales_revenue' => (int)$salesRow['revenue'],
            'total_sales_cost' => (int)$salesRow['cost'],
            'total_realized_profit' => (int)$salesRow['profit'],
            'total_sales_units' => (int)$salesRow['units'],
            'total_purchases' => (int)$purchRow['purchases'],
            'inventory_cost_value' => (int)$invRow['inv_cost'],
            'inventory_sale_value' => (int)$invRow['inv_sale'],
            'inventory_expected_profit' => (int)$invRow['inv_profit'],
        ];
    }

    // --- Bot logs, state & runtime helpers ---

    public function addLog(string $message): void
    {
        $stmt = $this->connect()->prepare('INSERT INTO bot_logs (message) VALUES (?)');
        $stmt->execute([$message]);
        // Keep last 300 log entries
        $this->connect()->exec('
            DELETE FROM bot_logs WHERE id NOT IN (
                SELECT id FROM bot_logs ORDER BY id DESC LIMIT 300
            )
        ');
    }

    public function getLogs(int $limit = 100): array
    {
        $stmt = $this->connect()->prepare('SELECT id, message, created_at FROM bot_logs ORDER BY id DESC LIMIT ?');
        $stmt->execute([max(1, $limit)]);
        return array_reverse($stmt->fetchAll());
    }

    public function clearLogs(): void
    {
        $this->connect()->exec('DELETE FROM bot_logs');
    }

    public function getBotState(int $chatId): ?array
    {
        $stmt = $this->connect()->prepare('SELECT state_json FROM bot_state WHERE chat_id = ?');
        $stmt->execute([$chatId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $decoded = json_decode((string)$row['state_json'], true);
        return is_array($decoded) ? $decoded : null;
    }

    public function setBotState(int $chatId, array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_UNICODE);
        $stmt = $this->connect()->prepare("
            INSERT INTO bot_state (chat_id, state_json, updated_at)
            VALUES (?, ?, datetime('now', 'localtime'))
            ON CONFLICT(chat_id) DO UPDATE SET
                state_json = excluded.state_json,
                updated_at = datetime('now', 'localtime')
        ");
        $stmt->execute([$chatId, $json]);
    }

    public function clearBotState(int $chatId): void
    {
        $this->connect()->prepare('DELETE FROM bot_state WHERE chat_id = ?')->execute([$chatId]);
    }

    public function getBotRuntime(): array
    {
        $row = $this->connect()->query('SELECT * FROM bot_runtime WHERE id = 1')->fetch();
        if (!$row) {
            return [
                'running' => false,
                'status_label' => 'متوقف',
                'bot_username' => '',
                'pid' => null,
                'stop_requested' => false,
                'updated_at' => '',
            ];
        }
        return [
            'running' => ((int)$row['running']) === 1,
            'status_label' => (string)$row['status_label'],
            'bot_username' => (string)$row['bot_username'],
            'pid' => $row['pid'] !== null ? (int)$row['pid'] : null,
            'stop_requested' => ((int)$row['stop_requested']) === 1,
            'updated_at' => (string)$row['updated_at'],
        ];
    }

    public function setBotRuntime(
        bool $running,
        string $statusLabel,
        string $botUsername = '',
        ?int $pid = null,
        bool $stopRequested = false
    ): void {
        $stmt = $this->connect()->prepare("
            INSERT INTO bot_runtime (id, running, status_label, bot_username, pid, stop_requested, updated_at)
            VALUES (1, ?, ?, ?, ?, ?, datetime('now', 'localtime'))
            ON CONFLICT(id) DO UPDATE SET
                running = excluded.running,
                status_label = excluded.status_label,
                bot_username = excluded.bot_username,
                pid = excluded.pid,
                stop_requested = excluded.stop_requested,
                updated_at = datetime('now', 'localtime')
        ");
        $stmt->execute([
            $running ? 1 : 0,
            $statusLabel,
            $botUsername,
            $pid,
            $stopRequested ? 1 : 0,
        ]);
    }

    public function requestBotStop(): void
    {
        $this->connect()->exec('UPDATE bot_runtime SET stop_requested = 1 WHERE id = 1');
    }

    // --- Meta key/value store (internal state such as alert flags) ---

    public function getMeta(string $key, string $default = ''): string
    {
        $stmt = $this->connect()->prepare('SELECT value FROM meta WHERE key = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? $default : (string)$v;
    }

    public function setMeta(string $key, string $value): void
    {
        $stmt = $this->connect()->prepare(
            'INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        $stmt->execute([$key, $value]);
    }

    // --- Screen images & codes ---

    public function setScreenImage(int $screenId, string $relativePath): array
    {
        $stmt = $this->connect()->prepare('UPDATE screens SET image_path = ? WHERE id = ?');
        $stmt->execute([$relativePath, $screenId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException("الشاشة رقم {$screenId} غير موجودة.");
        }
        $row = $this->getScreen($screenId);
        assert($row !== null);
        return $row;
    }

    /** Accepts "SCR-12", "scr12" or "12" (as scanned from a label) and returns the screen id. */
    public static function parseScreenCode(string $code): ?int
    {
        if (preg_match('/^\s*(?:SCR[-_ ]?)?(\d{1,9})\s*$/i', $code, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    // --- Low stock ---

    public function listLowStock(int $threshold): array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM screens WHERE quantity <= ? ORDER BY quantity ASC, brand, model');
        $stmt->execute([max(0, $threshold)]);
        return array_map([self::class, 'rowToScreen'], $stmt->fetchAll());
    }

    // --- Debts (credit sales) ---

    private function debtSelectSql(): string
    {
        return "SELECT d.*, COALESCE((SELECT SUM(amount_dzd) FROM debt_payments p WHERE p.debt_id = d.id), 0) AS paid_dzd
                FROM debts d";
    }

    private static function rowToDebt(array $row): array
    {
        $total = (int)$row['total_dzd'];
        $paid = (int)$row['paid_dzd'];
        return [
            'id' => (int)$row['id'],
            'customer_name' => (string)$row['customer_name'],
            'customer_phone' => (string)$row['customer_phone'],
            'total_dzd' => $total,
            'paid_dzd' => $paid,
            'remaining_dzd' => max(0, $total - $paid),
            'is_settled' => $paid >= $total,
            'note' => (string)$row['note'],
            'screen_id' => $row['screen_id'] !== null ? (int)$row['screen_id'] : null,
            'screen_name' => (string)$row['screen_name'],
            'quantity' => (int)$row['quantity'],
            'created_at' => (string)$row['created_at'],
        ];
    }

    public function getDebt(int $debtId): ?array
    {
        $stmt = $this->connect()->prepare($this->debtSelectSql() . ' WHERE d.id = ?');
        $stmt->execute([$debtId]);
        $row = $stmt->fetch();
        return $row ? self::rowToDebt($row) : null;
    }

    public function listDebts(bool $onlyOpen = false): array
    {
        $rows = $this->connect()->query($this->debtSelectSql() . ' ORDER BY d.id DESC')->fetchAll();
        $debts = array_map([self::class, 'rowToDebt'], $rows);
        if ($onlyOpen) {
            $debts = array_values(array_filter($debts, static fn(array $d): bool => !$d['is_settled']));
        }
        return $debts;
    }

    public function listDebtPayments(int $debtId): array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM debt_payments WHERE debt_id = ? ORDER BY id DESC');
        $stmt->execute([$debtId]);
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'debt_id' => (int)$r['debt_id'],
            'amount_dzd' => (int)$r['amount_dzd'],
            'created_at' => (string)$r['created_at'],
        ], $stmt->fetchAll());
    }

    public function getDebtStats(): array
    {
        $open = 0;
        $customers = [];
        foreach ($this->listDebts(true) as $d) {
            $open += $d['remaining_dzd'];
            $customers[mb_strtolower($d['customer_name'], 'UTF-8') . '|' . $d['customer_phone']] = true;
        }
        return ['total_outstanding_dzd' => $open, 'open_customers' => count($customers)];
    }

    /**
     * Records a credit sale / debt. When a screen is given, stock is deducted and
     * the sale (with profit) is recorded; $totalDzd is the full price for all units.
     */
    public function createDebt(
        string $customerName,
        string $customerPhone,
        int $totalDzd,
        int $paidDzd = 0,
        string $note = '',
        ?int $screenId = null,
        int $quantity = 1
    ): array {
        $name = trim($customerName);
        if ($name === '') {
            throw new InvalidArgumentException('يرجى إدخال اسم الزبون.');
        }
        if ($totalDzd <= 0) {
            throw new InvalidArgumentException('المبلغ الإجمالي يجب أن يكون أكبر من صفر.');
        }
        if ($paidDzd < 0 || $paidDzd > $totalDzd) {
            throw new InvalidArgumentException('المبلغ المدفوع غير صالح.');
        }
        if ($quantity <= 0) {
            throw new InvalidArgumentException('الكمية يجب أن تكون أكبر من صفر.');
        }

        $screen = null;
        if ($screenId !== null && $screenId > 0) {
            $screen = $this->getScreen($screenId);
            if ($screen === null) {
                throw new InvalidArgumentException('الشاشة المحددة غير موجودة.');
            }
            if ((int)$screen['quantity'] < $quantity) {
                throw new InvalidArgumentException('الكمية المطلوبة غير متوفرة في المخزون.');
            }
        }

        $conn = $this->connect();
        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare("
                INSERT INTO debts (customer_name, customer_phone, total_dzd, note, screen_id, screen_name, quantity)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $name,
                trim($customerPhone),
                $totalDzd,
                trim($note),
                $screen !== null ? (int)$screen['id'] : null,
                $screen !== null ? (string)$screen['display_name'] : '',
                $quantity,
            ]);
            $debtId = (int)$conn->lastInsertId();

            if ($screen !== null) {
                $this->adjustQuantity((int)$screen['id'], -$quantity);
                $this->recordSale(
                    (int)$screen['id'],
                    (string)$screen['display_name'],
                    $quantity,
                    (int)$screen['cost_dzd'],
                    intdiv($totalDzd, $quantity),
                    'credit'
                );
            }
            if ($paidDzd > 0) {
                $conn->prepare('INSERT INTO debt_payments (debt_id, amount_dzd) VALUES (?, ?)')
                    ->execute([$debtId, $paidDzd]);
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
        $debt = $this->getDebt($debtId);
        assert($debt !== null);
        return $debt;
    }

    public function addDebtPayment(int $debtId, int $amountDzd): array
    {
        $debt = $this->getDebt($debtId);
        if ($debt === null) {
            throw new RuntimeException('الدين غير موجود.');
        }
        if ($amountDzd <= 0) {
            throw new InvalidArgumentException('مبلغ الدفعة يجب أن يكون أكبر من صفر.');
        }
        if ($amountDzd > $debt['remaining_dzd']) {
            throw new InvalidArgumentException('المبلغ أكبر من المتبقي على الزبون (' . $debt['remaining_dzd'] . ').');
        }
        $this->connect()->prepare('INSERT INTO debt_payments (debt_id, amount_dzd) VALUES (?, ?)')
            ->execute([$debtId, $amountDzd]);
        $updated = $this->getDebt($debtId);
        assert($updated !== null);
        return $updated;
    }

    public function deleteDebt(int $debtId): bool
    {
        $stmt = $this->connect()->prepare('DELETE FROM debts WHERE id = ?');
        $stmt->execute([$debtId]);
        return $stmt->rowCount() > 0;
    }

    // --- Audit log ---

    public function addAudit(string $username, string $action, string $details = ''): void
    {
        $stmt = $this->connect()->prepare('INSERT INTO audit_log (username, action, details) VALUES (?, ?, ?)');
        $stmt->execute([$username, $action, mb_substr($details, 0, 1000, 'UTF-8')]);
        $this->connect()->exec('DELETE FROM audit_log WHERE id <= (SELECT MAX(id) FROM audit_log) - 5000');
    }

    public function listAudit(int $limit = 200): array
    {
        $stmt = $this->connect()->prepare('SELECT * FROM audit_log ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, max(1, min(1000, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'username' => (string)$r['username'],
            'action' => (string)$r['action'],
            'details' => (string)$r['details'],
            'created_at' => (string)$r['created_at'],
        ], $stmt->fetchAll());
    }

    // --- Reports ---

    /** Daily revenue/profit series for the last $days days (inclusive of today), plus top sellers. */
    public function getProfitReport(int $days = 30): array
    {
        $days = max(1, min(366, $days));
        $conn = $this->connect();
        $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));

        $stmt = $conn->prepare("
            SELECT date(created_at) AS d,
                   COALESCE(SUM(unit_price_dzd * quantity), 0) AS revenue,
                   COALESCE(SUM(profit_dzd), 0) AS profit,
                   COALESCE(SUM(quantity), 0) AS units
            FROM sales WHERE date(created_at) >= ?
            GROUP BY date(created_at)
        ");
        $stmt->execute([$since]);
        $byDay = [];
        foreach ($stmt->fetchAll() as $r) {
            $byDay[(string)$r['d']] = $r;
        }

        $series = [];
        $totRevenue = $totProfit = $totUnits = 0;
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $r = $byDay[$d] ?? null;
            $rev = $r ? (int)$r['revenue'] : 0;
            $pro = $r ? (int)$r['profit'] : 0;
            $uni = $r ? (int)$r['units'] : 0;
            $series[] = ['date' => $d, 'revenue_dzd' => $rev, 'profit_dzd' => $pro, 'units' => $uni];
            $totRevenue += $rev;
            $totProfit += $pro;
            $totUnits += $uni;
        }

        $top = $conn->prepare("
            SELECT screen_name,
                   SUM(quantity) AS units,
                   SUM(unit_price_dzd * quantity) AS revenue,
                   SUM(profit_dzd) AS profit
            FROM sales WHERE date(created_at) >= ?
            GROUP BY screen_name ORDER BY units DESC, profit DESC LIMIT 10
        ");
        $top->execute([$since]);

        return [
            'days' => $days,
            'from' => $since,
            'series' => $series,
            'totals' => ['revenue_dzd' => $totRevenue, 'profit_dzd' => $totProfit, 'units' => $totUnits],
            'top_screens' => array_map(static fn(array $r): array => [
                'screen_name' => (string)$r['screen_name'],
                'units' => (int)$r['units'],
                'revenue_dzd' => (int)$r['revenue'],
                'profit_dzd' => (int)$r['profit'],
            ], $top->fetchAll()),
        ];
    }

    /** Returns [filename, header[], rows[][]] for CSV export. */
    public function getExportTable(string $type): array
    {
        $conn = $this->connect();
        switch ($type) {
            case 'inventory':
                $rows = $conn->query('SELECT id, brand, model, quality, price_dzd, cost_dzd, quantity, notes, updated_at FROM screens ORDER BY brand, model')->fetchAll(PDO::FETCH_NUM);
                return ['inventory', ['ID', 'الماركة', 'الموديل', 'الجودة', 'سعر البيع', 'سعر الشراء', 'الكمية', 'ملاحظات', 'آخر تحديث'], $rows];
            case 'sales':
                $rows = $conn->query('SELECT id, created_at, screen_name, quantity, unit_cost_dzd, unit_price_dzd, profit_dzd, source FROM sales ORDER BY id DESC')->fetchAll(PDO::FETCH_NUM);
                return ['sales', ['ID', 'التاريخ', 'الشاشة', 'الكمية', 'سعر الشراء', 'سعر البيع', 'الفائدة', 'المصدر'], $rows];
            case 'orders':
                $rows = $conn->query('SELECT id, created_at, screen_name, price_dzd, customer_name, customer_phone, customer_address, status FROM orders ORDER BY id DESC')->fetchAll(PDO::FETCH_NUM);
                return ['orders', ['ID', 'التاريخ', 'الشاشة', 'السعر', 'الزبون', 'الهاتف', 'العنوان', 'الحالة'], $rows];
            case 'debts':
                $rows = array_map(static fn(array $d): array => [
                    $d['id'], $d['created_at'], $d['customer_name'], $d['customer_phone'], $d['screen_name'],
                    $d['total_dzd'], $d['paid_dzd'], $d['remaining_dzd'], $d['note'],
                ], $this->listDebts());
                return ['debts', ['ID', 'التاريخ', 'الزبون', 'الهاتف', 'الشاشة', 'الإجمالي', 'المدفوع', 'المتبقي', 'ملاحظة'], $rows];
        }
        throw new InvalidArgumentException('نوع التصدير غير معروف.');
    }

    // --- Backup ---

    /** Writes a consistent copy of the database to $targetPath and returns the path. */
    public function createBackupFile(?string $targetPath = null): string
    {
        $target = $targetPath ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'screenshop-backup-' . date('Y-m-d-His') . '.db');
        if (is_file($target)) {
            unlink($target);
        }
        try {
            $this->connect()->exec('VACUUM INTO ' . $this->connect()->quote($target));
        } catch (Throwable $e) {
            if (!copy($this->dbPath, $target)) {
                throw new RuntimeException('تعذر إنشاء النسخة الاحتياطية.');
            }
        }
        return $target;
    }
}
