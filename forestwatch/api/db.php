<?php
declare(strict_types=1);

$dataDir = __DIR__ . '/data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0775, true);
}
$dbPath = $dataDir . '/forestwatch.db';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');

$db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'user',
  points INTEGER NOT NULL DEFAULT 0,
  suspended INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS alerts (
  id TEXT PRIMARY KEY,
  district TEXT NOT NULL,
  place TEXT,
  sector TEXT,
  area_ha REAL NOT NULL DEFAULT 0,
  confidence REAL NOT NULL DEFAULT 0,
  level TEXT NOT NULL DEFAULT 'media',
  status TEXT NOT NULL DEFAULT 'pendiente',
  date TEXT NOT NULL,
  lat REAL NOT NULL,
  lng REAL NOT NULL,
  coords TEXT NOT NULL,
  report_id TEXT,
  source TEXT,
  method TEXT,
  period TEXT,
  ndvi_before REAL,
  ndvi_after REAL,
  mean_drop REAL,
  valid_fraction REAL,
  assignee TEXT,
  due_date TEXT,
  scenes TEXT
);

CREATE TABLE IF NOT EXISTS analysis_runs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  place TEXT NOT NULL,
  district TEXT NOT NULL,
  slug TEXT,
  bbox TEXT NOT NULL,
  area_ha REAL NOT NULL,
  loss_ha REAL NOT NULL,
  period_before TEXT NOT NULL,
  period_after TEXT NOT NULL,
  scenes_before INTEGER NOT NULL,
  scenes_after INTEGER NOT NULL,
  ndvi_before REAL NOT NULL,
  ndvi_after REAL NOT NULL,
  mean_drop REAL NOT NULL,
  method TEXT NOT NULL,
  source TEXT NOT NULL,
  date TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS reports (
  id TEXT PRIMARY KEY,
  user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  owner TEXT NOT NULL,
  district TEXT NOT NULL,
  place TEXT,
  sector TEXT,
  lat REAL NOT NULL,
  lng REAL NOT NULL,
  description TEXT NOT NULL,
  photo TEXT,
  ndvi_before REAL,
  ndvi_after REAL,
  ai_score REAL,
  verification_source TEXT,
  status TEXT NOT NULL DEFAULT 'pendiente',
  reason TEXT,
  area_ha REAL,
  assignee TEXT,
  due_date TEXT,
  duplicate_of TEXT,
  date TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS report_confirmations (
  report_id TEXT NOT NULL REFERENCES reports(id) ON DELETE CASCADE,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at TEXT NOT NULL,
  PRIMARY KEY (report_id, user_id)
);

CREATE TABLE IF NOT EXISTS notifications (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
  text TEXT NOT NULL,
  date TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS audit (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  username TEXT NOT NULL,
  action TEXT NOT NULL,
  detail TEXT NOT NULL,
  created_at TEXT NOT NULL
);


CREATE TABLE IF NOT EXISTS case_notes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  kind TEXT NOT NULL,
  ref_id TEXT NOT NULL,
  author TEXT NOT NULL,
  text TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS redemptions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
  username TEXT NOT NULL,
  reward_id TEXT NOT NULL,
  reward_name TEXT NOT NULL,
  cost INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'pendiente',
  created_at TEXT NOT NULL,
  resolved_at TEXT,
  resolved_by TEXT
);

CREATE TABLE IF NOT EXISTS password_requests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  email TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pendiente',
  requested_at TEXT NOT NULL,
  resolved_at TEXT,
  resolved_by TEXT
);

CREATE INDEX IF NOT EXISTS idx_reports_user ON reports(user_id);
CREATE INDEX IF NOT EXISTS idx_reports_created ON reports(created_at);
CREATE INDEX IF NOT EXISTS idx_notifications_created ON notifications(created_at);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit(created_at);
CREATE INDEX IF NOT EXISTS idx_notes_ref ON case_notes(kind, ref_id);
CREATE INDEX IF NOT EXISTS idx_redemptions_created ON redemptions(created_at);
SQL);

// Migración para bases existentes: caída media y fracción válida por alerta.
$alertCols = $db->query("PRAGMA table_info(alerts)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('mean_drop', $alertCols, true)) { $db->exec('ALTER TABLE alerts ADD COLUMN mean_drop REAL'); }
if (!in_array('valid_fraction', $alertCols, true)) { $db->exec('ALTER TABLE alerts ADD COLUMN valid_fraction REAL'); }
$reportCols = array_column($db->query("PRAGMA table_info(reports)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('sector', $reportCols, true)) { $db->exec('ALTER TABLE reports ADD COLUMN sector TEXT'); }

// Migración admin: responsable, plazo, duplicados, suspensión.
foreach (['users' => ['suspended' => 'INTEGER NOT NULL DEFAULT 0'],
          'alerts' => ['assignee' => 'TEXT', 'due_date' => 'TEXT'],
          'reports' => ['assignee' => 'TEXT', 'due_date' => 'TEXT', 'duplicate_of' => 'TEXT']] as $tbl => $cols) {
    $has = $db->query("PRAGMA table_info($tbl)")->fetchAll(PDO::FETCH_COLUMN, 1);
    foreach ($cols as $col => $type) {
        if (!in_array($col, $has, true)) { $db->exec("ALTER TABLE $tbl ADD COLUMN $col $type"); }
    }
}


$now = date('c');

$countUsers = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($countUsers === 0) {
    $stmt = $db->prepare('INSERT INTO users (username, email, password_hash, role, points, created_at) VALUES (?, ?, ?, ?, 0, ?)');
    $stmt->execute(['admin', 'admin@forestwatch.pa', password_hash('admin', PASSWORD_DEFAULT), 'admin', $now]);
    $stmt->execute(['usuario', 'usuario@forestwatch.pa', password_hash('usuario', PASSWORD_DEFAULT), 'user', $now]);
}
