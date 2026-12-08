<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

const SCHEMA_VERSION = 8;

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $isNew = !file_exists(DB_PATH);
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($isNew) {
            initSchema($pdo);
        } elseif ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < SCHEMA_VERSION) {
            // Erst sichern, dann alles in einer Transaktion umstellen:
            // Schlägt etwas fehl, bleibt die Datenbank wie sie war.
            backupBeforeMigration($pdo);
            $pdo->beginTransaction();
            try {
                migrate($pdo);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
    }
    return $pdo;
}

function initSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            is_admin INTEGER NOT NULL DEFAULT 0,
            role TEXT NOT NULL DEFAULT 'user',
            name TEXT NOT NULL DEFAULT '',
            daily_target_minutes INTEGER NOT NULL DEFAULT 480,
            balance_start_date TEXT NOT NULL DEFAULT (DATE('now')),
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE work_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            start_time TEXT NOT NULL,
            end_time TEXT,
            work_type TEXT NOT NULL DEFAULT '',
            pause_after INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX idx_work_user_start ON work_sessions(user_id, start_time);
        CREATE TABLE job_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            job_name TEXT NOT NULL,
            start_time TEXT NOT NULL,
            end_time TEXT,
            note TEXT NOT NULL DEFAULT '',
            is_recorded INTEGER NOT NULL DEFAULT 0,
            customer_id INTEGER REFERENCES customers(id) ON DELETE SET NULL,
            job_type TEXT NOT NULL DEFAULT '',
            travel TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX idx_job_user_start ON job_entries(user_id, start_time);
        CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_id INTEGER NOT NULL,
            target_user_id INTEGER NOT NULL,
            entity_type TEXT NOT NULL,
            entity_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            before_json TEXT,
            after_json TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX idx_audit_target ON audit_log(target_user_id, created_at);
        CREATE INDEX idx_audit_entity ON audit_log(entity_type, entity_id);
    ");
    createV3Tables($pdo);
    createV5Tables($pdo);
    createV8Tables($pdo);
    $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
}

function migrate(PDO $pdo): void {
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();

    if ($version < 2) {
        $cols = $pdo->query("PRAGMA table_info(users)")->fetchAll();
        $userCols = array_column($cols, 'name');
        if (!in_array('daily_target_minutes', $userCols, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN daily_target_minutes INTEGER NOT NULL DEFAULT 480');
        }
        if (!in_array('balance_start_date', $userCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN balance_start_date TEXT NOT NULL DEFAULT '2025-01-01'");
        }
        $jobCols = array_column($pdo->query("PRAGMA table_info(job_entries)")->fetchAll(), 'name');
        if (!in_array('is_recorded', $jobCols, true)) {
            $pdo->exec('ALTER TABLE job_entries ADD COLUMN is_recorded INTEGER NOT NULL DEFAULT 0');
        }
        $hasAudit = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='audit_log'")->fetch();
        if (!$hasAudit) {
            $pdo->exec("
                CREATE TABLE audit_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    actor_id INTEGER NOT NULL,
                    target_user_id INTEGER NOT NULL,
                    entity_type TEXT NOT NULL,
                    entity_id INTEGER NOT NULL,
                    action TEXT NOT NULL,
                    before_json TEXT,
                    after_json TEXT,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX idx_audit_target ON audit_log(target_user_id, created_at);
                CREATE INDEX idx_audit_entity ON audit_log(entity_type, entity_id);
            ");
        }
        $pdo->exec('PRAGMA user_version = 2');
    }

    if ($version < 3) {
        createV3Tables($pdo);
        $pdo->exec('PRAGMA user_version = 3');
    }

    if ($version < 4) {
        // Rollen statt Admin ja/nein; bisherige Admins werden zu "admin".
        $userCols = array_column($pdo->query("PRAGMA table_info(users)")->fetchAll(), 'name');
        if (!in_array('role', $userCols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'user'");
        }
        $pdo->exec("UPDATE users SET role = 'admin' WHERE is_admin = 1");
        $pdo->exec('PRAGMA user_version = 4');
    }

    if ($version < 5) {
        // Kunden, Material und Auftragsart; bestehende Aufträge bleiben ohne Kunde.
        createV5Tables($pdo);
        $jobCols = array_column($pdo->query("PRAGMA table_info(job_entries)")->fetchAll(), 'name');
        if (!in_array('customer_id', $jobCols, true)) {
            $pdo->exec('ALTER TABLE job_entries ADD COLUMN customer_id INTEGER REFERENCES customers(id) ON DELETE SET NULL');
        }
        if (!in_array('job_type', $jobCols, true)) {
            $pdo->exec("ALTER TABLE job_entries ADD COLUMN job_type TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_job_customer_start ON job_entries(customer_id, start_time)');
        $pdo->exec('PRAGMA user_version = 5');
    }

    if ($version < 6) {
        // Anzeigename, Art und Pause bei Arbeitszeit, Einkaufspreis bei Material.
        // Nur neue Spalten, bestehende Daten bleiben unverändert.
        addColumnIfMissing($pdo, 'users', 'name', "TEXT NOT NULL DEFAULT ''");
        addColumnIfMissing($pdo, 'work_sessions', 'work_type', "TEXT NOT NULL DEFAULT ''");
        addColumnIfMissing($pdo, 'work_sessions', 'pause_after', 'INTEGER NOT NULL DEFAULT 0');
        addColumnIfMissing($pdo, 'materials', 'purchase_price', 'REAL');
        $pdo->exec('PRAGMA user_version = 6');
    }

    if ($version < 7) {
        // Anfahrt bei Vor-Ort-Aufträgen. Nur eine neue Spalte.
        addColumnIfMissing($pdo, 'job_entries', 'travel', "TEXT NOT NULL DEFAULT ''");
        $pdo->exec('PRAGMA user_version = 7');
    }

    if ($version < 8) {
        // Planer (Tabs mit Kanban-Board oder To-do-Liste) und Push-Abos.
        // Nur neue Tabellen, bestehende Daten bleiben unverändert.
        createV8Tables($pdo);
        $pdo->exec('PRAGMA user_version = 8');
    }
}

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void {
    $cols = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    if (!in_array($column, $cols, true)) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    }
}

/**
 * Vor jeder Schema-Umstellung eine Kopie der Datenbank in data/backups/
 * ablegen (z.B. app-v5-2026-11-02_120000.sqlite).
 */
function backupBeforeMigration(PDO $pdo): void {
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version >= SCHEMA_VERSION) return;
    $dir = dirname(DB_PATH) . '/backups';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new RuntimeException('Backup-Ordner data/backups konnte nicht angelegt werden; Datenbank wird nicht umgestellt.');
    }
    $target = sprintf('%s/app-v%d-%s.sqlite', $dir, $version, date('Y-m-d_His'));
    if (!@copy(DB_PATH, $target)) {
        throw new RuntimeException('Backup der Datenbank fehlgeschlagen; Datenbank wird nicht umgestellt.');
    }
}

function createV5Tables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            customer_no TEXT NOT NULL DEFAULT '',
            address TEXT NOT NULL DEFAULT '',
            contact TEXT NOT NULL DEFAULT '',
            note TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS materials (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL REFERENCES customers(id),
            user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            used_on TEXT NOT NULL,
            description TEXT NOT NULL,
            quantity REAL NOT NULL DEFAULT 1,
            unit TEXT NOT NULL DEFAULT 'Stk',
            purchase_price REAL,
            note TEXT NOT NULL DEFAULT '',
            is_recorded INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_material_customer ON materials(customer_id, used_on);
    ");
}

function createV8Tables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS planner_boards (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT 'list',
            position INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_planner_boards_user ON planner_boards(user_id, position);
        CREATE TABLE IF NOT EXISTS planner_columns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            board_id INTEGER NOT NULL REFERENCES planner_boards(id) ON DELETE CASCADE,
            name TEXT NOT NULL,
            position INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_planner_columns_board ON planner_columns(board_id, position);
        CREATE TABLE IF NOT EXISTS planner_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            board_id INTEGER NOT NULL REFERENCES planner_boards(id) ON DELETE CASCADE,
            column_id INTEGER REFERENCES planner_columns(id) ON DELETE CASCADE,
            title TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            is_done INTEGER NOT NULL DEFAULT 0,
            due_date TEXT,
            remind_at TEXT,
            reminded_at TEXT,
            position INTEGER NOT NULL DEFAULT 0,
            done_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_planner_items_board ON planner_items(board_id, column_id, position);
        CREATE INDEX IF NOT EXISTS idx_planner_items_remind ON planner_items(remind_at) WHERE reminded_at IS NULL;
        CREATE TABLE IF NOT EXISTS push_subscriptions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            endpoint TEXT NOT NULL UNIQUE,
            p256dh TEXT NOT NULL,
            auth TEXT NOT NULL,
            user_agent TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_success_at TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_push_user ON push_subscriptions(user_id);
    ");
}

function createV3Tables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS absences (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            type TEXT NOT NULL,
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_absence_dates ON absences(start_date, end_date);
        CREATE INDEX IF NOT EXISTS idx_absence_user ON absences(user_id, start_date);
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );
    ");
}

function setting(string $key, string $default = ''): string {
    $stmt = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function setSetting(string $key, string $value): void {
    db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}
