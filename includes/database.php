<?php
/**
 * CashuPayServer Database Module
 *
 * PDO wrapper for SQLite database operations.
 *
 * CUSTOM DATA PATH:
 * For better security, you can store data outside the web root.
 * Create a file at includes/config.local.php with:
 *
 *   <?php
 *   define('CASHUPAY_DATA_DIR', '/path/outside/webroot/cashupay-data');
 *
 * The directory will be created automatically with proper permissions.
 */

require_once __DIR__ . '/../cashu-wallet-php/CashuWallet.php';

// Load custom config if exists
if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

use Cashu\Wallet;
use Cashu\WalletStorage;

class Database {
    private const SCHEMA_VERSION = 15;

    /** Set when ensureCurrentSchema() failed, so callers can tell "broken" from "new". */
    private static ?string $migrationError = null;

    private static ?PDO $instance = null;
    private static ?string $dbPath = null;
    private static ?string $dataDir = null;

    /**
     * Get the data directory path
     */
    public static function getDataDir(): string {
        if (self::$dataDir === null) {
            // Check for custom path. On a WordPress multisite blog other than the
            // first, a wp-config CASHUPAY_DATA_DIR is the network's base and each
            // blog keeps its own wallet below it (wordpress/bootstrap.php).
            if (defined('CASHUPAY_DATA_DIR_FOR_SITE')) {
                self::$dataDir = rtrim(CASHUPAY_DATA_DIR_FOR_SITE, '/');
            } elseif (defined('CASHUPAY_DATA_DIR')) {
                self::$dataDir = rtrim(CASHUPAY_DATA_DIR, '/');
            } elseif (($moved = self::relocatedDataDir()) !== null) {
                self::$dataDir = $moved;
            } else {
                self::$dataDir = __DIR__ . '/../data';
            }
        }
        return self::$dataDir;
    }

    /** Where setup moved the data folder to (see relocateOutsideWebroot()), if it did. */
    private const LOCATION_FILE = __DIR__ . '/data-location.txt';

    /**
     * A second record of the moved location, inside the website's own data folder. An
     * upgrade replaces the program files but keeps data/, so this survives an operator
     * deleting and re-uploading the whole folder, which loses includes/ (A5, 2026-10-28).
     */
    private const WEB_DATA_MARKER = __DIR__ . '/../data/.cashupay-location';
    /** Inside a moved data folder: which installation it belongs to (its real path). */
    private const OWNER_FILE = '.cashupay-app';

    private static function relocatedDataDir(): ?string {
        foreach ([self::LOCATION_FILE, self::WEB_DATA_MARKER] as $record) {
            $path = @file_get_contents($record);
            if ($path === false) {
                continue;
            }
            $path = rtrim(trim($path), '/');
            if ($path !== '' && is_dir($path)) {
                self::rememberLocation($path);
                return $path;
            }
        }
        // Both records gone (the folder was replaced and data/ with it). Before this was
        // a fresh setup on an empty database that anyone could claim, while the wallet
        // sat untouched next to the website. Look for a moved folder that says it is ours.
        $found = self::findOwnMovedDataDir();
        if ($found !== null) {
            self::rememberLocation($found);
        }
        return $found;
    }

    /** The real path that identifies this installation in a moved folder's owner file. */
    private static function appIdentity(): string {
        return realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    }

    /** Write any missing record of a known moved location. Best effort, never fatal. */
    private static function rememberLocation(string $path): void {
        if (!is_file(self::LOCATION_FILE) && is_writable(__DIR__)) {
            @file_put_contents(self::LOCATION_FILE, $path . "\n");
        }
        $webData = dirname(self::WEB_DATA_MARKER);
        if (!is_file(self::WEB_DATA_MARKER) && is_dir($webData) && is_writable($webData)) {
            @file_put_contents(self::WEB_DATA_MARKER, $path . "\n");
        }
        $owner = $path . '/' . self::OWNER_FILE;
        if (!is_file($owner) && is_writable($path)) {
            @file_put_contents($owner, self::appIdentity() . "\n");
        }
    }

    /**
     * A cashupay-data* folder next to the website whose owner file names this install and
     * that holds a wallet database. Never another site's: the owner file must match.
     */
    private static function findOwnMovedDataDir(): ?string {
        if (is_file(__DIR__ . '/../data/cashupay.sqlite')) {
            return null;
        }
        $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $parents = array_unique(array_filter([$docRoot ? dirname($docRoot) : null, dirname(self::appIdentity())]));
        $me = self::appIdentity();
        foreach ($parents as $parent) {
            foreach (glob($parent . '/cashupay-data*', GLOB_ONLYDIR) ?: [] as $candidate) {
                $owner = trim((string)@file_get_contents($candidate . '/' . self::OWNER_FILE));
                if ($owner === $me && is_file($candidate . '/cashupay.sqlite')) {
                    error_log("CashuPayServer: found this installation's moved data folder at {$candidate}");
                    return $candidate;
                }
            }
        }
        return null;
    }

    /**
     * Move a fresh install's data folder out of the website, for operators whose
     * server serves it (typically nginx-based hosting, which ignores .htaccess).
     *
     * The folder goes next to the website folder (one level above the document root,
     * which shared hosting normally lets PHP write) and includes/data-location.txt
     * records where. Nothing for the operator to configure, and an upgrade keeps it:
     * the file is not in the release zip. Only offered before any store has a seed,
     * so nothing of value is in flight while files move.
     *
     * @return array{ok: bool, path?: string, error?: string}
     */
    public static function relocateOutsideWebroot(): array {
        if (defined('CASHUPAY_DATA_DIR') || self::relocatedDataDir() !== null) {
            return ['ok' => false, 'error' => 'The data folder location is already set by this installation.'];
        }
        $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if (!$docRoot) {
            return ['ok' => false, 'error' => 'The server did not say where the website folder is.'];
        }
        $old = self::getDataDir();
        try {
            if ((int)(self::getInstance()->query(
                "SELECT COUNT(*) FROM stores WHERE seed_phrase IS NOT NULL AND seed_phrase != ''"
            )->fetchColumn()) > 0) {
                return ['ok' => false, 'error' => 'This installation already holds a wallet, so its data is not moved automatically.'];
            }
        } catch (Throwable $e) {
            // No stores table yet: nothing has been set up, which is fine.
        }

        $parent = dirname($docRoot);
        $target = $parent . '/cashupay-data';
        for ($i = 0; file_exists($target) && $i < 5; $i++) {
            $target = $parent . '/cashupay-data-' . bin2hex(random_bytes(3));
        }
        if (file_exists($target) || !is_writable($parent)) {
            return ['ok' => false, 'error' => 'Your hosting does not let this app create a folder outside the website.'];
        }
        if (!is_writable(__DIR__)) {
            return ['ok' => false, 'error' => 'This app cannot write to its own includes folder to remember the new place.'];
        }

        if (!@mkdir($target, 0700, true)) {
            return ['ok' => false, 'error' => 'Your hosting does not let this app create a folder outside the website.'];
        }
        self::protectDataDirectory($target);

        try {
            // A consistent copy of a WAL database, sidecars included.
            if (file_exists(self::getDbPath())) {
                self::getInstance()->exec('VACUUM INTO ' . self::getInstance()->quote($target . '/cashupay.sqlite'));
                @chmod($target . '/cashupay.sqlite', 0600);
            }
            foreach (glob($old . '/setup-token*.txt') ?: [] as $file) {
                @copy($file, $target . '/' . basename($file));
                @chmod($target . '/' . basename($file), 0600);
            }
            if (is_dir($old . '/sessions')) {
                @mkdir($target . '/sessions', 0700);
                foreach (glob($old . '/sessions/*') ?: [] as $file) {
                    if (is_file($file)) {
                        @copy($file, $target . '/sessions/' . basename($file));
                    }
                }
            }
            // Mark the folder as this installation's before recording where it is, so
            // it can be found again if the records are lost (A5).
            @file_put_contents($target . '/' . self::OWNER_FILE, self::appIdentity() . "\n");
            $tmp = self::LOCATION_FILE . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $target . "\n") === false || !@rename($tmp, self::LOCATION_FILE)) {
                @unlink($tmp);
                throw new RuntimeException('could not record the new location');
            }
            if (is_dir($old) && is_writable($old)) {
                @file_put_contents($old . '/' . basename(self::WEB_DATA_MARKER), $target . "\n");
            }
        } catch (Throwable $e) {
            error_log('CashuPayServer: moving the data folder failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Moving the data folder did not work on this hosting.'];
        }

        // The old copies are what was downloadable; remove them.
        self::$instance = null;
        foreach (['cashupay.sqlite', 'cashupay.sqlite-wal', 'cashupay.sqlite-shm'] as $name) {
            @unlink($old . '/' . $name);
        }
        foreach (array_merge(glob($old . '/setup-token*.txt') ?: [], glob($old . '/sessions/*') ?: []) as $file) {
            @unlink($file);
        }
        self::$dataDir = null;
        self::$dbPath = null;
        error_log("CashuPayServer: data folder moved out of the website to {$target}");
        return ['ok' => true, 'path' => $target];
    }

    /**
     * Point this installation at a data folder that now holds its wallet (the dashboard's
     * "move the data folder", includes/data_folder.php): both records, rewritten even if
     * they name an older place, and the owner file in the new folder. True only when a
     * fresh lookup now finds $target.
     */
    public static function recordMovedLocation(string $target): bool {
        @file_put_contents($target . '/' . self::OWNER_FILE, self::appIdentity() . "\n");
        $written = false;
        foreach ([self::LOCATION_FILE, self::WEB_DATA_MARKER] as $record) {
            if (!is_dir(dirname($record)) || !is_writable(dirname($record))) {
                continue;
            }
            $tmp = $record . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $target . "\n") !== false && @rename($tmp, $record)) {
                $written = true;
            } else {
                @unlink($tmp);
            }
        }
        if (!$written) {
            return false;
        }
        // A record that could not be rewritten and still names the old place would win.
        $first = @file_get_contents(self::LOCATION_FILE);
        if ($first !== false && rtrim(trim($first), '/') !== rtrim($target, '/')) {
            return false;
        }
        self::forgetConnection();
        return self::relocatedDataDir() === rtrim($target, '/');
    }

    /** The schema version this code writes (PRAGMA user_version). */
    public static function schemaVersion(): int {
        return self::SCHEMA_VERSION;
    }

    /**
     * Drop the cached connection and location, so the next call opens whatever file and
     * folder are current (after a backup was put in place or the folder moved).
     */
    public static function forgetConnection(): void {
        self::$instance = null;
        self::$dataDir = null;
        self::$dbPath = null;
    }

    /**
     * Get the database file path
     */
    public static function getDbPath(): string {
        if (self::$dbPath === null) {
            self::$dbPath = self::getDataDir() . '/cashupay.sqlite';
        }
        return self::$dbPath;
    }

    /**
     * Check if data directory is outside document root (more secure)
     */
    public static function isDataDirOutsideWebroot(): bool {
        $dataDir = realpath(self::getDataDir()) ?: self::getDataDir();
        $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__ . '/..') ?: '';

        if (empty($docRoot)) {
            return false;
        }

        [$dataDir, $docRoot] = str_replace(DIRECTORY_SEPARATOR, '/', [$dataDir, $docRoot]); // Windows
        // Whole folder names: /home/me/cashupay-data is next to /home/me/cashupay, not in it.
        return !str_starts_with(rtrim($dataDir, '/') . '/', rtrim($docRoot, '/') . '/');
    }

    /**
     * Get PDO instance (singleton)
     */
    public static function getInstance(): PDO {
        if (self::$instance === null) {
            $pdo = self::connect();
            try {
                self::ensureCurrentSchema($pdo);
            } catch (Throwable $e) {
                // Do NOT cache a connection whose migration failed. Caching it first let
                // isInitialized() swallow the exception, return false, and hand a visitor
                // the setup wizard on a database that already has an owner — while a
                // second check reused the cached handle and found the config table.
                self::$migrationError = $e->getMessage();
                throw $e;
            }
            self::$migrationError = null;
            self::$instance = $pdo;
        }
        return self::$instance;
    }

    /** Message from the last failed migration, if any. */
    public static function getMigrationError(): ?string {
        return self::$migrationError;
    }

    /**
     * Create database connection
     */
    private static function connect(): PDO {
        $dir = self::getDataDir();
        if (!is_dir($dir)) {
            self::createDataDirectory($dir);
        } else {
            self::protectDataDirectory($dir);
        }

        // Whether this call is creating the database, decided before opening it.
        $creating = !file_exists(self::getDbPath());

        $pdo = new PDO('sqlite:' . self::getDbPath());
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // The wallet library keeps its own handle to this same file, so the two
        // connections serialize their writes. 15s absorbs a slow mint round-trip held
        // inside the other connection's transaction; at 5s ordinary contention surfaced
        // to the operator as "database is locked".
        $pdo->exec('PRAGMA busy_timeout = 15000');

        if ($creating) {
            // Created with the process umask, commonly 0644 — world-readable spend
            // credentials on shared hosting. Only at creation: a mode the operator
            // widened later (a deploy user and the web-server user sharing this file)
            // is a deliberate choice we must not undo on every request.
            self::restrictDatabaseModes();
        }

        return $pdo;
    }

    /** Remove group/other access from a freshly created database and its sidecars. */
    private static function restrictDatabaseModes(): void {
        $dbPath = self::getDbPath();
        foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mode = @fileperms($file);
            if ($mode === false || ($mode & 0077) === 0) {
                continue;
            }
            @chmod($file, $mode & 0777 & ~0077);
        }
    }

    /**
     * Effective permissions of the database and its WAL sidecars.
     *
     * Surfaced during setup and in the dashboard: the sidecars hold recently written
     * proofs, so a rule that protects only the main file protects nothing.
     *
     * @return array<int, array{path: string, mode: string, exposed: bool}>
     */
    public static function inspectStoragePermissions(): array {
        $dbPath = self::getDbPath();
        $result = [];
        foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm', self::getDataDir()] as $file) {
            if (!file_exists($file)) {
                continue;
            }
            $mode = @fileperms($file);
            if ($mode === false) {
                continue;
            }
            $result[] = [
                'path' => $file,
                'mode' => substr(sprintf('%o', $mode), -4),
                'exposed' => ($mode & 0007) !== 0, // world access is never intended
            ];
        }
        return $result;
    }

    /**
     * Create data directory with .htaccess protection
     */
    private static function createDataDirectory(string $dir): void {
        // 0700: the directory holds spendable ecash and the seed phrases that derive it.
        if (!mkdir($dir, 0700, true)) {
            throw new Exception("Failed to create data directory: $dir");
        }
        self::protectDataDirectory($dir);
    }

    private const DATA_HTACCESS = <<<'HTACCESS'
# Deny all access to this directory
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;

    /**
     * Write (or bring up to date) the data directory's web-server protection files.
     *
     * Runs on every connection, cheaply: older releases shipped a bare `deny from all`,
     * which Apache 2.4 without mod_access_compat rejects, and operators are told not to
     * re-upload the data folder on upgrade, so nothing else would ever replace it. A file
     * the operator wrote themselves (anything else) is left alone.
     */
    public static function protectDataDirectory(string $dir): void {
        $htaccess = $dir . '/.htaccess';
        $current = @file_get_contents($htaccess);
        if ($current === false || trim($current) === '' || strtolower(trim($current)) === 'deny from all') {
            @file_put_contents($htaccess, self::DATA_HTACCESS);
        }
        $indexPhp = $dir . '/index.php';
        if (!file_exists($indexPhp)) {
            @file_put_contents($indexPhp, "<?php http_response_code(403); exit('Forbidden');");
        }
    }

    /**
     * Check if database exists and has been initialized
     */
    public static function isInitialized(): bool {
        if (!file_exists(self::getDbPath())) {
            return false;
        }

        try {
            $pdo = self::getInstance();
            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='config'");
            return $stmt->fetch() !== false;
        } catch (Throwable $e) {
            // A database that exists but cannot be opened or migrated is not a fresh
            // install. Reporting it as one reopens setup on somebody else's data.
            return self::hasExistingInstallation();
        }
    }

    /**
     * Whether the database file already holds an installation, answered without going
     * through the cached connection or the migration path.
     */
    public static function hasExistingInstallation(): bool {
        if (!file_exists(self::getDbPath())) {
            return false;
        }
        try {
            $probe = new PDO('sqlite:' . self::getDbPath());
            $probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $stmt = $probe->query("SELECT name FROM sqlite_master WHERE type='table' AND name='config'");
            return $stmt->fetch() !== false;
        } catch (Throwable $e) {
            // Unreadable but present: assume it holds data, and fail closed.
            return true;
        }
    }

    /**
     * Ensure the database exists (creates directory, .htaccess, and empty DB)
     */
    public static function ensureExists(): void {
        $dir = self::getDataDir();
        if (!is_dir($dir)) {
            self::createDataDirectory($dir);
        }

        // Touch the database file to ensure it exists
        if (!file_exists(self::getDbPath())) {
            self::getInstance(); // This creates the DB
        }
    }

    /**
     * Initialize database schema
     */
    public static function initialize(): void {
        $pdo = self::getInstance();

        $schema = "
        -- Core configuration
        CREATE TABLE IF NOT EXISTS config (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL
        );

        -- Stores (per-store configuration with own mint and wallet)
        CREATE TABLE IF NOT EXISTS stores (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            internal_api_key TEXT,
            -- Mint configuration (required for store to be active)
            mint_url TEXT,
            mint_unit TEXT NOT NULL DEFAULT 'sat',
            seed_phrase TEXT,
            wallet_account_id TEXT,
            -- Exchange settings
            exchange_fee_percent REAL NOT NULL DEFAULT 0,
            price_provider_primary TEXT NOT NULL DEFAULT 'coingecko',
            price_provider_secondary TEXT DEFAULT 'binance',
            -- Fiat currency the dashboard shows the balance in (NULL: none). Display
            -- only: never used for invoices or anything the API returns.
            display_currency TEXT,
            -- Auto-withdraw settings (per-store)
            auto_melt_enabled INTEGER NOT NULL DEFAULT 0,
            auto_melt_address TEXT,
            auto_melt_threshold INTEGER NOT NULL DEFAULT 2000,
            -- Timestamps
            created_at INTEGER NOT NULL
        );

        -- API keys
        CREATE TABLE IF NOT EXISTS api_keys (
            id TEXT PRIMARY KEY,
            key_hash TEXT NOT NULL UNIQUE,
            store_id TEXT NOT NULL,
            label TEXT,
            permissions TEXT NOT NULL,
            application_identifier TEXT,
            redirect_host TEXT,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        );

        CREATE INDEX IF NOT EXISTS idx_api_keys_app_id
            ON api_keys(store_id, application_identifier, redirect_host);

        -- Invoices (BTCPay compatible)
        CREATE TABLE IF NOT EXISTS invoices (
            id TEXT PRIMARY KEY,
            store_id TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'New',
            additional_status TEXT DEFAULT 'None',
            amount TEXT NOT NULL,
            currency TEXT NOT NULL,
            amount_sats INTEGER,
            exchange_rate REAL,
            quote_id TEXT,
            bolt11 TEXT,
            mint_url TEXT,
            mint_unit TEXT,
            metadata TEXT,
            checkout_config TEXT,
            created_at INTEGER NOT NULL,
            expiration_time INTEGER NOT NULL,
            last_polled_at INTEGER DEFAULT NULL,
            last_poll_state TEXT,
            last_poll_error TEXT,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        );

        -- Webhooks
        CREATE TABLE IF NOT EXISTS webhooks (
            id TEXT PRIMARY KEY,
            store_id TEXT NOT NULL,
            url TEXT NOT NULL,
            secret TEXT NOT NULL,
            events TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            deleted_at INTEGER,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        );

        -- Webhook deliveries (for retry/debug)
        CREATE TABLE IF NOT EXISTS webhook_deliveries (
            id TEXT PRIMARY KEY,
            webhook_id TEXT NOT NULL,
            invoice_id TEXT,
            event_type TEXT NOT NULL,
            payload TEXT NOT NULL,
            status_code INTEGER,
            response TEXT,
            created_at INTEGER NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at INTEGER NOT NULL DEFAULT 0,
            leased_until INTEGER,
            lease_token TEXT,
            last_attempt_at INTEGER,
            delivered_at INTEGER,
            idempotency_key TEXT,
            target_url TEXT,
            signing_secret TEXT,
            FOREIGN KEY (webhook_id) REFERENCES webhooks(id) ON DELETE CASCADE
        );

        -- Per-store backup mints for failover
        CREATE TABLE IF NOT EXISTS store_mints (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            store_id TEXT NOT NULL,
            mint_url TEXT NOT NULL,
            unit TEXT NOT NULL DEFAULT 'sat',
            priority INTEGER NOT NULL DEFAULT 0,
            enabled INTEGER NOT NULL DEFAULT 1,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE,
            UNIQUE(store_id, mint_url)
        );

        -- Outgoing transfers ledger: Lightning withdrawals, auto-withdrawals,
        -- token exports and donations. Accountability record of funds leaving.
        CREATE TABLE IF NOT EXISTS transfers (
            id TEXT PRIMARY KEY,
            store_id TEXT NOT NULL,
            type TEXT NOT NULL,
            amount INTEGER NOT NULL,
            fee INTEGER NOT NULL DEFAULT 0,
            unit TEXT NOT NULL DEFAULT 'sat',
            mint_url TEXT,
            destination TEXT,
            status TEXT NOT NULL DEFAULT 'completed',
            detail TEXT,
            token TEXT,
            reference TEXT,
            updated_at INTEGER,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        );

        -- Indexes for performance
        CREATE TABLE IF NOT EXISTS payment_requests (
            id TEXT PRIMARY KEY,
            store_id TEXT NOT NULL,
            amount INTEGER NOT NULL,
            unit TEXT NOT NULL,
            mint_url TEXT NOT NULL,
            memo TEXT,
            status TEXT NOT NULL DEFAULT 'pending',
            received_amount INTEGER,
            received_at INTEGER,
            result TEXT,
            input_secrets TEXT,
            receiving_since INTEGER,
            swap_plan TEXT,
            expires_at INTEGER NOT NULL,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        );

        CREATE INDEX IF NOT EXISTS idx_payment_requests_store ON payment_requests(store_id, created_at);
        CREATE INDEX IF NOT EXISTS idx_transfers_status ON transfers(status, created_at);
        CREATE INDEX IF NOT EXISTS idx_invoices_store ON invoices(store_id);
        CREATE INDEX IF NOT EXISTS idx_invoices_status ON invoices(status);
        CREATE INDEX IF NOT EXISTS idx_invoices_quote ON invoices(quote_id);
        CREATE INDEX IF NOT EXISTS idx_api_keys_store ON api_keys(store_id);
        CREATE INDEX IF NOT EXISTS idx_webhooks_store ON webhooks(store_id);
        CREATE INDEX IF NOT EXISTS idx_store_mints_store ON store_mints(store_id);
        CREATE INDEX IF NOT EXISTS idx_store_mints_priority ON store_mints(store_id, priority);
        CREATE INDEX IF NOT EXISTS idx_transfers_store ON transfers(store_id, created_at);
        ";

        $pdo->exec($schema);

        // Initialize wallet storage schema (for cashu-wallet-php library)
        WalletStorage::initializeSchema($pdo);
        self::ensureCurrentSchema($pdo);
    }

    /**
     * Apply idempotent schema migrations for existing databases.
     */
    public static function ensureCurrentSchema(?\PDO $pdo = null): void {
        $pdo = $pdo ?? self::getInstance();

        // An empty database belongs to setup.php; do not make isInitialized() true here.
        $table = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'config'")->fetchColumn();
        if (!$table) {
            return;
        }
        $current = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($current > self::SCHEMA_VERSION) {
            throw new RuntimeException(
                "Database schema v{$current} is newer than this code (v" . self::SCHEMA_VERSION
                . '). Downgrading would corrupt it; restore the matching version.'
            );
        }
        if ($current === self::SCHEMA_VERSION) {
            return;
        }

        // Wallet tables must exist before the account-identity migration runs.
        WalletStorage::initializeSchema($pdo);
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
            if ($version < 1) {
                self::addColumnIfMissing($pdo, 'invoices', 'mint_url', 'TEXT');
                self::addColumnIfMissing($pdo, 'invoices', 'last_polled_at', 'INTEGER DEFAULT NULL');
                self::addColumnIfMissing($pdo, 'invoices', 'processing_since', 'INTEGER DEFAULT NULL');
                $pdo->exec('PRAGMA user_version = 1');
            }
            if ($version < 2) {
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'attempts', 'INTEGER NOT NULL DEFAULT 0');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'next_attempt_at', 'INTEGER NOT NULL DEFAULT 0');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'leased_until', 'INTEGER');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'lease_token', 'TEXT');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'last_attempt_at', 'INTEGER');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'delivered_at', 'INTEGER');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'idempotency_key', 'TEXT');
                // Rows from the old synchronous log are history, not pending outbox work.
                $pdo->exec("UPDATE webhook_deliveries SET delivered_at = created_at WHERE delivered_at IS NULL");
                $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_webhook_delivery_idempotency ON webhook_deliveries(idempotency_key) WHERE idempotency_key IS NOT NULL');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_webhook_outbox_due ON webhook_deliveries(delivered_at, next_attempt_at, leased_until)');
                $pdo->exec('PRAGMA user_version = 2');
            }
            if ($version < 3) {
                self::addColumnIfMissing($pdo, 'stores', 'wallet_account_id', 'TEXT');
                self::migrateWalletAccounts($pdo);
                $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_stores_wallet_account_id ON stores(wallet_account_id) WHERE wallet_account_id IS NOT NULL');
                $pdo->exec('PRAGMA user_version = 3');
            }
            if ($version < 4) {
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'target_url', 'TEXT');
                self::addColumnIfMissing($pdo, 'webhook_deliveries', 'signing_secret', 'TEXT');
                if (self::tableExists($pdo, 'webhooks')) {
                    $pdo->exec(
                        "UPDATE webhook_deliveries
                         SET target_url = (SELECT url FROM webhooks WHERE webhooks.id = webhook_deliveries.webhook_id),
                             signing_secret = (SELECT secret FROM webhooks WHERE webhooks.id = webhook_deliveries.webhook_id)
                         WHERE target_url IS NULL OR signing_secret IS NULL"
                    );
                }
                $pdo->exec('PRAGMA user_version = 4');
            }
            if ($version < 5) {
                if (self::tableExists($pdo, 'webhooks')) {
                    self::addColumnIfMissing($pdo, 'webhooks', 'deleted_at', 'INTEGER');
                }
                $pdo->exec('PRAGMA user_version = 5');
            }
            if ($version < 6) {
                // Outgoing-transfer ledger (Lightning/auto withdrawals, exports, donations).
                $pdo->exec("CREATE TABLE IF NOT EXISTS transfers (
                    id TEXT PRIMARY KEY,
                    store_id TEXT NOT NULL,
                    type TEXT NOT NULL,
                    amount INTEGER NOT NULL,
                    fee INTEGER NOT NULL DEFAULT 0,
                    unit TEXT NOT NULL DEFAULT 'sat',
                    destination TEXT,
                    status TEXT NOT NULL DEFAULT 'completed',
                    detail TEXT,
                    created_at INTEGER NOT NULL,
                    FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_transfers_store ON transfers(store_id, created_at)");
                $pdo->exec('PRAGMA user_version = 6');
            }
            if ($version < 7) {
                // Outgoing transfers become recoverable operations: the bearer token is
                // kept so an export can be re-displayed or reclaimed, and `reference`
                // links the row to the melt quote or proof set it owns.
                self::addColumnIfMissing($pdo, 'transfers', 'token', 'TEXT');
                self::addColumnIfMissing($pdo, 'transfers', 'reference', 'TEXT');
                self::addColumnIfMissing($pdo, 'transfers', 'updated_at', 'INTEGER');
                $pdo->exec('UPDATE transfers SET updated_at = created_at WHERE updated_at IS NULL');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_transfers_status ON transfers(status, created_at)');
                self::migrateExportedProofs($pdo);
                $pdo->exec('PRAGMA user_version = 7');
            }
            if ($version < 8) {
                // NUT-18 payment requests become real records: a receipt has to be bound
                // to the amount, unit and store that were actually requested, and a lost
                // response has to have something to return on retry.
                $pdo->exec("CREATE TABLE IF NOT EXISTS payment_requests (
                    id TEXT PRIMARY KEY,
                    store_id TEXT NOT NULL,
                    amount INTEGER NOT NULL,
                    unit TEXT NOT NULL,
                    mint_url TEXT NOT NULL,
                    memo TEXT,
                    status TEXT NOT NULL DEFAULT 'pending',
                    received_amount INTEGER,
                    received_at INTEGER,
                    result TEXT,
                    expires_at INTEGER NOT NULL,
                    created_at INTEGER NOT NULL,
                    FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_requests_store ON payment_requests(store_id, created_at)");
                $pdo->exec('PRAGMA user_version = 8');
            }
            if ($version < 9) {
                // What the mint last said about this invoice's quote, and why the last
                // check failed. "Why wasn't my order marked paid?" is the first question
                // an operator asks, and until now the only answer was in a PHP error log
                // most of them cannot read.
                self::addColumnIfMissing($pdo, 'invoices', 'last_poll_state', 'TEXT');
                self::addColumnIfMissing($pdo, 'invoices', 'last_poll_error', 'TEXT');
                $pdo->exec('PRAGMA user_version = 9');
            }
            if ($version < 10) {
                // The WooCommerce gateway accepts a key only if it holds exactly its
                // required permission set, which includes canviewstoresettings. Keys
                // made by setup's one-click WooCommerce configuration lacked it, so
                // saving the WooCommerce settings showed an error and skipped webhook
                // creation. Read-only store settings; nothing else changes.
                $keys = self::tableExists($pdo, 'api_keys') ? $pdo->query(
                    "SELECT id, permissions FROM api_keys WHERE application_identifier = 'woocommerce'"
                )->fetchAll(\PDO::FETCH_ASSOC) : [];
                foreach ($keys as $key) {
                    $perms = json_decode((string)$key['permissions'], true);
                    if (!is_array($perms) || in_array('*', $perms, true)
                        || in_array('btcpay.store.canviewstoresettings', $perms, true)) {
                        continue;
                    }
                    $perms[] = 'btcpay.store.canviewstoresettings';
                    $pdo->prepare('UPDATE api_keys SET permissions = ? WHERE id = ?')
                        ->execute([json_encode(array_values($perms)), $key['id']]);
                }
                $pdo->exec('PRAGMA user_version = 10');
            }
            if ($version < 11) {
                // A quote and a melt only mean something at the mint, and in the unit,
                // they were made in. Invoices and outgoing transfers recorded the mint
                // (or nothing) but read the unit and mint from the store's *current*
                // settings, so a unit or primary-mint change orphaned a paid quote or
                // left a withdrawal pending forever. NULL means "the store's settings
                // at the time", which is what every older row was made with.
                self::addColumnIfMissing($pdo, 'invoices', 'mint_unit', 'TEXT');
                self::addColumnIfMissing($pdo, 'transfers', 'mint_url', 'TEXT');
                $pdo->exec('PRAGMA user_version = 11');
            }
            if ($version < 12) {
                // A NUT-18 request is claimed together with the proofs paying it, so a
                // retry of the same token is answered from what happened to those
                // proofs, and a second token cannot pay the same request twice.
                if (self::tableExists($pdo, 'payment_requests')) {
                    self::addColumnIfMissing($pdo, 'payment_requests', 'input_secrets', 'TEXT');
                    self::addColumnIfMissing($pdo, 'payment_requests', 'receiving_since', 'INTEGER');
                }
                $pdo->exec('PRAGMA user_version = 12');
            }
            if ($version < 13) {
                // The output plan (keyset, counter range, amounts) of the swap paying a
                // claimed request, copied from the wallet's swap journal before any
                // background recovery may settle it. Inputs SPENT in our wallet do not
                // prove the swap credited us (the mint may have spent them for someone
                // else); the plan's outputs being in the wallet does (CPS-01).
                if (self::tableExists($pdo, 'payment_requests')) {
                    self::addColumnIfMissing($pdo, 'payment_requests', 'swap_plan', 'TEXT');
                }
                $pdo->exec('PRAGMA user_version = 13');
            }
            if ($version < 14) {
                // The fiat currency the dashboard shows a store's balance in. Admin
                // display only; invoice amounts and API responses never read it.
                self::addColumnIfMissing($pdo, 'stores', 'display_currency', 'TEXT');
                $pdo->exec('PRAGMA user_version = 14');
            }
            if ($version < 15) {
                // Keys made in the admin held `*`, which includes deleting the store
                // and creating stores over the API. Narrow them to what a shop uses
                // (Auth::SHOP_KEY_PERMISSIONS, spelled out so this step never changes).
                if (self::tableExists($pdo, 'api_keys')) {
                    $narrowed = json_encode([
                        'btcpay.store.canviewinvoices',
                        'btcpay.store.cancreateinvoice',
                        'btcpay.store.canviewstoresettings',
                        'btcpay.store.canmodifyinvoices',
                        'btcpay.store.webhooks.canmodifywebhooks',
                    ]);
                    $update = $pdo->prepare('UPDATE api_keys SET permissions = ? WHERE id = ?');
                    foreach ($pdo->query('SELECT id, permissions FROM api_keys')->fetchAll(\PDO::FETCH_ASSOC) as $key) {
                        $perms = json_decode((string)$key['permissions'], true);
                        if (is_array($perms) && in_array('*', $perms, true)) {
                            $update->execute([$narrowed, $key['id']]);
                        }
                    }
                }
                $pdo->exec('PRAGMA user_version = 15');
            }
            // The transaction was opened with exec('BEGIN IMMEDIATE'), which PDO's
            // internal transaction flag does not track before PHP 8.4 — commit()
            // and rollBack() would throw "There is no active transaction".
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $rollbackError) {
                // No transaction left to roll back (e.g. the failure was the COMMIT).
            }
            throw $e;
        }
    }

    /**
     * Reclassify proofs left PENDING by an earlier export.
     *
     * PENDING used to mean two different things: "reserved by an in-flight mint
     * operation" and "handed to someone as a token". Recovery code reads the first
     * meaning, so an unredeemed exported token was returned to the spendable pool and
     * could be exported a second time. Anything PENDING that no journal owns was an
     * export, and becomes EXPORTED — a state nothing reclaims automatically.
     */
    private static function migrateExportedProofs(\PDO $pdo): void {
        if (!self::tableExists($pdo, 'cashu_proofs') || !self::tableExists($pdo, 'cashu_pending_operations')) {
            return;
        }

        $reserved = [];
        $rows = $pdo->query("SELECT data FROM cashu_pending_operations")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($rows as $json) {
            $data = json_decode((string)$json, true);
            foreach ($data['input_secrets'] ?? [] as $secret) {
                $reserved[$secret] = true;
            }
        }

        $pending = $pdo->query(
            "SELECT secret FROM cashu_proofs WHERE state = 'PENDING'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $orphaned = array_values(array_filter($pending, fn($secret) => !isset($reserved[$secret])));
        if (empty($orphaned)) {
            return;
        }

        $update = $pdo->prepare("UPDATE cashu_proofs SET state = 'EXPORTED' WHERE secret = ? AND state = 'PENDING'");
        foreach ($orphaned as $secret) {
            $update->execute([$secret]);
        }
    }

    private static function addColumnIfMissing(\PDO $pdo, string $table, string $column, string $definition): void {
        if (!self::columnExists($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }

    private static function columnExists(\PDO $pdo, string $table, string $column): bool {
        $stmt = $pdo->query("PRAGMA table_info(" . $table . ")");
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (($row['name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    }

    private static function tableExists(\PDO $pdo, string $table): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Move legacy mint/unit namespaces to immutable per-store account namespaces.
     * Populated namespaces with multiple owners are not attributable safely, so abort.
     */
    private static function migrateWalletAccounts(\PDO $pdo): void {
        $stores = $pdo->query('SELECT id, name, mint_url, mint_unit, seed_phrase, wallet_account_id FROM stores')->fetchAll(\PDO::FETCH_ASSOC);
        $updateAccount = $pdo->prepare('UPDATE stores SET wallet_account_id = ? WHERE id = ?');
        foreach ($stores as &$store) {
            if (empty($store['wallet_account_id'])) {
                $store['wallet_account_id'] = self::generateWalletAccountId();
                $updateAccount->execute([$store['wallet_account_id'], $store['id']]);
            }
        }
        unset($store);

        $candidates = [];
        foreach ($stores as $store) {
            if (!empty($store['mint_url'])) {
                $candidates[] = [
                    'store' => $store,
                    'mint_url' => rtrim($store['mint_url'], '/'),
                    'unit' => strtolower($store['mint_unit'] ?: 'sat'),
                ];
            }
            $stmt = $pdo->prepare('SELECT mint_url, unit FROM store_mints WHERE store_id = ?');
            $stmt->execute([$store['id']]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $mint) {
                $candidates[] = [
                    'store' => $store,
                    'mint_url' => rtrim($mint['mint_url'], '/'),
                    'unit' => strtolower($mint['unit'] ?: 'sat'),
                ];
            }
        }

        $byLegacy = [];
        foreach ($candidates as $candidate) {
            $legacyId = WalletStorage::deriveWalletId($candidate['mint_url'], $candidate['unit']);
            $byLegacy[$legacyId][$candidate['store']['id']] = $candidate;
        }

        foreach ($byLegacy as $legacyId => $owners) {
            $hasData = self::walletNamespaceHasData($pdo, $legacyId);
            if ($hasData && count($owners) > 1) {
                $names = array_map(fn($owner) => $owner['store']['name'] . ' (' . $owner['store']['id'] . ')', array_values($owners));
                throw new RuntimeException(
                    'Wallet migration blocked: legacy wallet data is shared by multiple stores: ' . implode(', ', $names)
                );
            }

            foreach ($owners as $candidate) {
                $store = $candidate['store'];
                $newId = WalletStorage::deriveWalletId(
                    $candidate['mint_url'],
                    $candidate['unit'],
                    $store['wallet_account_id']
                );
                if ($hasData) {
                    if (self::walletNamespaceHasData($pdo, $newId)) {
                        throw new RuntimeException("Wallet migration blocked: destination namespace already contains data for store {$store['id']}");
                    }
                    foreach (['cashu_proofs', 'cashu_counters'] as $table) {
                        $stmt = $pdo->prepare("UPDATE {$table} SET wallet_id = ? WHERE wallet_id = ?");
                        $stmt->execute([$newId, $legacyId]);
                    }
                    $stmt = $pdo->prepare(
                        "UPDATE cashu_pending_operations
                         SET id = CASE WHEN id LIKE ? THEN ? || substr(id, ?) ELSE id END, wallet_id = ?
                         WHERE wallet_id = ?"
                    );
                    $stmt->execute([$legacyId . ':%', $newId . ':', strlen($legacyId) + 2, $newId, $legacyId]);
                    $stmt = $pdo->prepare('UPDATE cashu_wallet_metadata SET wallet_id = ? WHERE wallet_id = ?');
                    $stmt->execute([$newId, $legacyId]);
                }

                if (!empty($store['seed_phrase'])) {
                    $fingerprint = Wallet::calculateSeedFingerprint($store['seed_phrase']);
                    $stmt = $pdo->prepare(
                        'INSERT OR IGNORE INTO cashu_wallet_metadata (wallet_id, seed_fingerprint, ready, created_at) VALUES (?, ?, 1, ?)'
                    );
                    $stmt->execute([$newId, $fingerprint, time()]);
                    $existing = $pdo->prepare('SELECT seed_fingerprint FROM cashu_wallet_metadata WHERE wallet_id = ?');
                    $existing->execute([$newId]);
                    if (!hash_equals($fingerprint, (string)$existing->fetchColumn())) {
                        throw new RuntimeException("Wallet migration blocked: seed fingerprint mismatch for store {$store['id']}");
                    }
                }
            }
        }
    }

    private static function walletNamespaceHasData(\PDO $pdo, string $walletId): bool {
        foreach (['cashu_proofs', 'cashu_counters', 'cashu_pending_operations', 'cashu_wallet_metadata'] as $table) {
            $stmt = $pdo->prepare("SELECT 1 FROM {$table} WHERE wallet_id = ? LIMIT 1");
            $stmt->execute([$walletId]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Generate a unique ID
     */
    public static function generateId(string $prefix = ''): string {
        $bytes = random_bytes(12);
        $id = bin2hex($bytes);
        return $prefix ? $prefix . '_' . $id : $id;
    }

    public static function generateWalletAccountId(): string {
        return 'wa_' . bin2hex(random_bytes(16));
    }

    /**
     * Get current Unix timestamp
     */
    public static function timestamp(): int {
        return time();
    }

    /**
     * Begin transaction
     */
    public static function beginTransaction(): bool {
        return self::getInstance()->beginTransaction();
    }

    /**
     * Begin a transaction that holds the write lock from its first statement.
     *
     * PDO's BEGIN is DEFERRED: a transaction that reads first takes a snapshot, and if
     * another connection commits before its first write, SQLite fails the upgrade with
     * "database is locked" at once — busy_timeout does not apply. A no-op write up front
     * takes the lock (waiting on busy_timeout like any writer) before anything is read.
     */
    public static function beginWriteTransaction(): void {
        $pdo = self::getInstance();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM config WHERE 0');
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Commit transaction
     */
    public static function commit(): bool {
        return self::getInstance()->commit();
    }

    /**
     * Rollback transaction
     */
    public static function rollback(): bool {
        return self::getInstance()->rollBack();
    }

    /**
     * Execute query with parameters
     */
    public static function query(string $sql, array $params = []): PDOStatement {
        $stmt = self::getInstance()->prepare($sql);

        // Bind by type rather than letting PDO send everything as text. SQLite orders
        // values by storage class before value — every INTEGER is less than every TEXT —
        // so a comparison whose left side is an *expression* (no column affinity to
        // convert the parameter) silently inverts: `6 >= '5'` is false. That broke every
        // repeat poll of an invoice and stopped payments being marked paid.
        foreach (array_values($params) as $i => $value) {
            $type = match (true) {
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                is_null($value) => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($i + 1, $value, $type);
        }
        $stmt->execute();

        return $stmt;
    }

    /**
     * Fetch single row
     */
    public static function fetchOne(string $sql, array $params = []): ?array {
        $result = self::query($sql, $params)->fetch();
        return $result ?: null;
    }

    /**
     * Fetch all rows
     */
    public static function fetchAll(string $sql, array $params = []): array {
        return self::query($sql, $params)->fetchAll();
    }

    /**
     * Insert row and return ID
     */
    public static function insert(string $table, array $data): string|int {
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));

        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";
        self::query($sql, array_values($data));

        return self::getInstance()->lastInsertId();
    }

    /**
     * Update rows
     */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int {
        $set = implode(' = ?, ', array_keys($data)) . ' = ?';
        $sql = "UPDATE {$table} SET {$set} WHERE {$where}";

        $stmt = self::query($sql, array_merge(array_values($data), $whereParams));
        return $stmt->rowCount();
    }

    /**
     * Delete rows
     */
    public static function delete(string $table, string $where, array $params = []): int {
        $sql = "DELETE FROM {$table} WHERE {$where}";
        $stmt = self::query($sql, $params);
        return $stmt->rowCount();
    }
}
