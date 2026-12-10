<?php
declare(strict_types=1);

namespace HomeHistory;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct(string $path)
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS properties (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL DEFAULT 'My Home', address TEXT,
 tenancy_start_date TEXT, timezone TEXT NOT NULL DEFAULT 'Europe/London',
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS users (
 id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
 password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('admin','viewer')),
 active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS entries (
 id INTEGER PRIMARY KEY AUTOINCREMENT, reference TEXT UNIQUE, title TEXT NOT NULL,
 body TEXT NOT NULL, category TEXT NOT NULL, area TEXT NOT NULL, priority TEXT NOT NULL,
 status TEXT NOT NULL, action_text TEXT, visibility TEXT NOT NULL DEFAULT 'public',
 event_at TEXT NOT NULL, resolved_at TEXT, created_by INTEGER NOT NULL,
 archived_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(created_by) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS followups (
 id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER NOT NULL, body TEXT NOT NULL,
 event_at TEXT NOT NULL, status_change TEXT, created_by INTEGER NOT NULL,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(entry_id) REFERENCES entries(id) ON DELETE CASCADE,
 FOREIGN KEY(created_by) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS media (
 id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, followup_id INTEGER,
 document_id INTEGER, kind TEXT NOT NULL, title TEXT, caption TEXT, original_name TEXT,
 stored_name TEXT, mime_type TEXT, size INTEGER, checksum TEXT, external_url TEXT,
 sort_order INTEGER NOT NULL DEFAULT 0, visibility TEXT NOT NULL DEFAULT 'public',
 created_by INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(entry_id) REFERENCES entries(id) ON DELETE CASCADE,
 FOREIGN KEY(followup_id) REFERENCES followups(id) ON DELETE CASCADE,
 FOREIGN KEY(created_by) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS documents (
 id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, description TEXT,
 document_date TEXT, kind TEXT NOT NULL, external_url TEXT, original_name TEXT,
 stored_name TEXT, mime_type TEXT, size INTEGER, checksum TEXT,
 visibility TEXT NOT NULL DEFAULT 'public', created_by INTEGER NOT NULL,
 archived_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(created_by) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS audit_log (
 id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT NOT NULL,
 target_type TEXT, target_id INTEGER, summary TEXT, ip TEXT,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS login_attempts (
 id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL,
 attempted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_entries_filters ON entries(status, priority, area, category, event_at);
CREATE INDEX IF NOT EXISTS idx_entries_visibility ON entries(visibility, archived_at);
CREATE INDEX IF NOT EXISTS idx_followups_entry ON followups(entry_id, event_at);
INSERT OR IGNORE INTO properties(id, name, timezone) VALUES(1, 'My Home', 'Europe/London');
SQL);
    }
}

