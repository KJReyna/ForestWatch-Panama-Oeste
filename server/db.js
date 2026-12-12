'use strict';

const fs = require('fs');
const path = require('path');
const { DatabaseSync } = require('node:sqlite');

const dataDir = path.join(__dirname, 'data');
fs.mkdirSync(dataDir, { recursive: true });

const dbPath = process.env.FW_DB || path.join(dataDir, 'forestwatch.db');
const db = new DatabaseSync(dbPath);

db.exec(`
PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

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

CREATE TABLE IF NOT EXISTS sessions (
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  expires_at TEXT NOT NULL,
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
`);

// Migración para bases existentes.
{
  const cols = db.pragma ? db.pragma('table_info(alerts)', { simple: true }).map(c => c.name) : [];
  // DatabaseSync no expone pragma en todos los builds: usar consulta directa.
  const names = db.prepare("PRAGMA table_info(alerts)").all().map(r => r.name);
  if (!names.includes('mean_drop')) db.exec('ALTER TABLE alerts ADD COLUMN mean_drop REAL');
  if (!names.includes('valid_fraction')) db.exec('ALTER TABLE alerts ADD COLUMN valid_fraction REAL');
}

// Migración admin: responsable, plazo, duplicados, suspensión.
for (const [tbl, cols] of Object.entries({
  users: { suspended: 'INTEGER NOT NULL DEFAULT 0' },
  alerts: { assignee: 'TEXT', due_date: 'TEXT' },
  reports: { assignee: 'TEXT', due_date: 'TEXT', duplicate_of: 'TEXT', sector: 'TEXT' }
})) {
  const has = db.prepare(`PRAGMA table_info(${tbl})`).all().map(r => r.name);
  for (const [col, type] of Object.entries(cols)) {
    if (!has.includes(col)) db.exec(`ALTER TABLE ${tbl} ADD COLUMN ${col} ${type}`);
  }
}


module.exports = db;
