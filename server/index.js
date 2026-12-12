'use strict';

const http = require('http');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const db = require('./db');
require('./seed');
const auth = require('./auth');
const { verifyReport } = require('./verify');

const ROOT = path.join(__dirname, '..');
const APP_FILE = path.join(ROOT, 'forestwatch', 'index.html');
const PORT = Number(process.argv[2] || process.env.PORT || 8000);
const HOST = process.env.HOST || '127.0.0.1';
const SECURE = process.env.NODE_ENV === 'production';
const DISTRICTS = ['Arraiján', 'Capira', 'La Chorrera', 'Chame', 'San Carlos'];
const REWARDS = [
  { id: 'cert', name: 'Certificado digital de guardián forestal', cost: 20 },
  { id: 'tree', name: 'Plantación de un árbol', cost: 50 },
  { id: 'voucher', name: 'Cupón de descuento en vivero local', cost: 30 }
];
const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon'
};

const buckets = new Map();

function rateLimit(key, limit, windowMs) {
  const now = Date.now();
  const bucket = buckets.get(key) || { start: now, count: 0 };
  if (now - bucket.start > windowMs) {
    bucket.start = now;
    bucket.count = 0;
  }
  bucket.count += 1;
  buckets.set(key, bucket);
  return bucket.count <= limit;
}

function clientIp(req) {
  return req.socket.remoteAddress || 'unknown';
}

function securityHeaders(res) {
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.setHeader('X-Frame-Options', 'DENY');
  res.setHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
  res.setHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
}

function send(res, status, body, contentType = 'application/json; charset=utf-8', extra = {}) {
  securityHeaders(res);
  res.writeHead(status, { 'Content-Type': contentType, ...extra });
  res.end(body);
}

function json(res, status, data, extra = {}) {
  send(res, status, JSON.stringify(data), 'application/json; charset=utf-8', { 'Cache-Control': 'no-store', ...extra });
}

function readBody(req, max = 4 * 1024 * 1024) {
  return new Promise((resolve, reject) => {
    let size = 0;
    const chunks = [];
    req.on('data', chunk => {
      size += chunk.length;
      if (size > max) {
        reject(Object.assign(new Error('Cuerpo demasiado grande'), { status: 413 }));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    req.on('error', reject);
  });
}

async function readJson(req) {
  const raw = await readBody(req);
  if (!raw) return {};
  try {
    return JSON.parse(raw);
  } catch (e) {
    throw Object.assign(new Error('JSON inválido'), { status: 400 });
  }
}

function sameOrigin(req) {
  const origin = req.headers.origin;
  if (!origin) return true;
  try {
    return new URL(origin).host === req.headers.host;
  } catch (e) {
    return false;
  }
}

function getUser(req) {
  const cookies = auth.parseCookies(req.headers.cookie);
  return auth.getSessionUser(cookies[auth.COOKIE]);
}

function requireUser(req) {
  const user = getUser(req);
  if (!user) throw Object.assign(new Error('Debes iniciar sesión'), { status: 401 });
  return user;
}

function requireAdmin(req) {
  const user = requireUser(req);
  if (user.role !== 'admin') throw Object.assign(new Error('Solo administradores'), { status: 403 });
  return user;
}

function notify(text) {
  const now = new Date().toISOString();
  db.prepare('INSERT INTO notifications (user_id, text, date, created_at) VALUES (NULL, ?, ?, ?)')
    .run(text, now.slice(0, 10), now);
}

function audit(user, action, detail) {
  db.prepare('INSERT INTO audit (user_id, username, action, detail, created_at) VALUES (?, ?, ?, ?, ?)')
    .run(user ? user.id : null, user ? user.username : 'sistema', action, detail, new Date().toISOString());
}

function transaction(fn) {
  db.exec('BEGIN');
  try {
    const result = fn();
    db.exec('COMMIT');
    return result;
  } catch (e) {
    db.exec('ROLLBACK');
    throw e;
  }
}

function nextId(prefix, table) {
  const rows = db.prepare(`SELECT id FROM ${table}`).all();
  const used = new Set(rows.map(r => r.id));
  let n = rows.length + 1;
  while (used.has(prefix + String(n).padStart(3, '0'))) n++;
  return prefix + String(n).padStart(3, '0');
}

function alertIdForReport(reportId) {
  const row = db.prepare('SELECT id FROM alerts WHERE report_id = ? LIMIT 1').get(reportId);
  return row ? row.id : null;
}

function createAlertFromAcceptedReport(report, actor, how) {
  const existing = alertIdForReport(report.id);
  if (existing) return existing;
  const lat = Number(report.lat);
  const lng = Number(report.lng);
  const d = 0.005;
  const coords = [[lat + d, lng - d], [lat + d, lng + d], [lat - d, lng + d], [lat - d, lng - d]];
  const areaHa = report.area_ha != null && Number(report.area_ha) > 0 ? Number(report.area_ha) : 1.0;
  const confidence = report.ai_score != null ? Number(report.ai_score) : 0.7;
  const alertId = nextCitizenAlertId();
  db.prepare(`
    INSERT INTO alerts (id, district, place, sector, area_ha, confidence, level, status, date, lat, lng, coords, report_id)
    VALUES (?, ?, ?, ?, ?, ?, 'media', 'pendiente', ?, ?, ?, ?, ?)
  `).run(alertId, report.district, report.place || report.district, report.sector || null,
    areaHa, confidence, new Date().toISOString().slice(0, 10), lat, lng, JSON.stringify(coords), report.id);
  if (report.user_id) {
    const points = Math.min(150, Math.max(10, Math.round(areaHa * 10)));
    db.prepare('UPDATE users SET points = points + ? WHERE id = ?').run(points, report.user_id);
  }
  notify(`Alerta creada desde ${report.id} (${alertId}): ${how}`);
  audit(actor, 'alerta', `Alerta ${alertId} creada desde reporte ${report.id} (${how})`);
  return alertId;
}

function nextCitizenAlertId() {
  let n = db.prepare('SELECT COUNT(*) AS n FROM alerts WHERE report_id IS NOT NULL').get().n + 1;
  while (db.prepare('SELECT id FROM alerts WHERE id = ?').get('FW-C' + String(n).padStart(3, '0'))) n++;
  return 'FW-C' + String(n).padStart(3, '0');
}

function serializeAlert(row) {
  return {
    id: row.id,
    district: row.district,
    place: row.place || row.district,
    sector: row.sector || null,
    areaHa: row.area_ha,
    confidence: row.confidence,
    level: row.level,
    status: row.status,
    date: row.date,
    lat: row.lat,
    lng: row.lng,
    coords: JSON.parse(row.coords),
    report_id: row.report_id,
    source: row.source || null,
    method: row.method || null,
    period: row.period || null,
    ndviBefore: row.ndvi_before ?? null,
    ndviAfter: row.ndvi_after ?? null,
    meanDrop: row.mean_drop ?? null,
    validFraction: row.valid_fraction ?? null,
    scenes: row.scenes || null,
    assignee: row.assignee || null,
    dueDate: row.due_date || null
  };
}

function serializeReport(row, confirmations, user) {
  return {
    id: row.id,
    district: row.district,
    place: row.place,
    sector: row.sector || null,
    lat: row.lat,
    lng: row.lng,
    desc: row.description,
    date: row.date,
    status: row.status,
    reason: row.reason,
    areaHa: row.area_ha,
    owner: row.owner,
    assignee: row.assignee || null,
    dueDate: row.due_date || null,
    duplicateOf: row.duplicate_of || null,
    createdAt: row.created_at,
    mine: user ? row.user_id === user.id : false,
    confirmations,
    evidence: {
      ndviBefore: row.ndvi_before,
      ndviAfter: row.ndvi_after,
      aiScore: row.ai_score,
      date: row.date,
      photo: row.photo || '',
      source: row.verification_source || ''
    }
  };
}


function serializeRedemption(row) {
  return {
    id: row.id, userId: row.user_id ?? null, username: row.username,
    rewardId: row.reward_id, rewardName: row.reward_name, cost: row.cost,
    status: row.status, createdAt: row.created_at,
    resolvedAt: row.resolved_at || null, resolvedBy: row.resolved_by || null
  };
}

function serializePasswordRequest(row) {
  return {
    id: row.id, userId: row.user_id, email: row.email, status: row.status,
    requestedAt: row.requested_at, resolvedAt: row.resolved_at || null,
    resolvedBy: row.resolved_by || null
  };
}

function addCaseNote(user, kind, id, body) {
  const text = String(body.text || '').trim();
  if (!text || text.length > 1000) throw Object.assign(new Error('Escribe una nota de 1 a 1000 caracteres.'), { status: 400 });
  const table = kind === 'report' ? 'reports' : 'alerts';
  if (!db.prepare(`SELECT id FROM ${table} WHERE id = ?`).get(id)) throw Object.assign(new Error('Caso no encontrado.'), { status: 404 });
  const info = db.prepare('INSERT INTO case_notes (kind, ref_id, author, text, created_at) VALUES (?, ?, ?, ?, ?)')
    .run(kind, id, user.username, text, new Date().toISOString());
  audit(user, 'nota', `Nota en ${id}: ${text.slice(0, 120)}`);
  return Number(info.lastInsertRowid);
}

function getBootstrap(user) {
  const isAdmin = user.role === 'admin';
  const alertRows = db.prepare('SELECT * FROM alerts ORDER BY rowid DESC').all();
  const reportRows = isAdmin
    ? db.prepare('SELECT * FROM reports ORDER BY created_at DESC').all()
    : db.prepare('SELECT * FROM reports ORDER BY created_at DESC').all();
  const confirmationRows = db.prepare(`
    SELECT c.report_id, u.username
    FROM report_confirmations c JOIN users u ON u.id = c.user_id
    ORDER BY c.created_at ASC
  `).all();
  const confirmations = new Map();
  confirmationRows.forEach(r => {
    if (!confirmations.has(r.report_id)) confirmations.set(r.report_id, []);
    confirmations.get(r.report_id).push(r.username);
  });
  const ownReports = db.prepare('SELECT id FROM reports WHERE user_id = ? ORDER BY created_at DESC').all(user.id).map(r => r.id);
  const notifications = db.prepare('SELECT * FROM notifications ORDER BY id DESC LIMIT 8').all()
    .map(n => ({ text: n.text, date: n.date }));
  const auditLog = isAdmin
    ? db.prepare('SELECT * FROM audit ORDER BY id DESC LIMIT 100').all()
      .map(a => ({ date: a.created_at.slice(0, 16).replace('T', ' '), user: a.username, action: a.action, detail: a.detail }))
    : [];
  const auditFull = isAdmin ? auditLog : [];
  const caseNotes = isAdmin
    ? db.prepare('SELECT kind, ref_id, author, text, created_at FROM case_notes ORDER BY id ASC').all()
        .map(n => ({ kind: n.kind, refId: n.ref_id, author: n.author, text: n.text, createdAt: n.created_at }))
    : [];
  let adminData = null;
  if (isAdmin) {
    adminData = {
      users: db.prepare(`SELECT u.id, u.username, u.email, u.role, u.points, COALESCE(u.suspended, 0) AS suspended, u.created_at,
        (SELECT COUNT(*) FROM reports r WHERE r.user_id = u.id) AS reportCount,
        (SELECT COUNT(*) FROM redemptions rd WHERE rd.user_id = u.id) AS redemptionCount
        FROM users u ORDER BY u.id`).all().map(u => ({ id: u.id, username: u.username, email: u.email, role: u.role, points: u.points, suspended: u.suspended || 0, createdAt: u.created_at, reportCount: u.reportCount, redemptionCount: u.redemptionCount })),
      redemptions: db.prepare('SELECT * FROM redemptions ORDER BY id DESC').all().map(serializeRedemption),
      passwordRequests: db.prepare('SELECT * FROM password_requests ORDER BY id DESC').all().map(serializePasswordRequest)
    };
  }
  const ownRedemptions = db.prepare('SELECT * FROM redemptions WHERE user_id = ? ORDER BY id DESC LIMIT 20').all(user.id).map(serializeRedemption);
  const analyses = [];
  let analysis = null;
  try {
    const rows = db.prepare('SELECT * FROM analysis_runs ORDER BY id DESC').all();
    const seen = new Set();
    for (const row of rows) {
      const key = `${row.place}|${row.district}`;
      if (seen.has(key)) continue;
      seen.add(key);
      analyses.push({
        place: row.place,
        district: row.district,
        slug: row.slug || null,
        bbox: JSON.parse(row.bbox),
        areaHa: row.area_ha,
        lossHa: row.loss_ha,
        periodBefore: row.period_before,
        periodAfter: row.period_after,
        scenesBefore: row.scenes_before,
        scenesAfter: row.scenes_after,
        ndviBefore: row.ndvi_before,
        ndviAfter: row.ndvi_after,
        meanDrop: row.mean_drop,
        method: row.method,
        source: row.source,
        date: row.date || null,
        createdAt: row.created_at
      });
    }
    analysis = analyses[0] || null;
    analyses.reverse();
  } catch (e) {
    analysis = null;
  }
  return {
    user: auth.publicUser(user),
    account: {
      name: user.username,
      email: user.email,
      points: user.points,
      reports: ownReports,
      redemptions: ownRedemptions
    },
    alerts: alertRows.map(serializeAlert),
    analysis,
    analyses,
    reports: reportRows.map(r => serializeReport(r, confirmations.get(r.id) || [], user)),
    notifications,
    audit: auditFull,
    notes: caseNotes,
    admin: adminData,
    rewards: REWARDS
  };
}

function findReport(id) {
  return db.prepare('SELECT * FROM reports WHERE id = ?').get(id);
}

async function handleApi(req, res, url) {
  const method = req.method;
  const p = url.pathname;

  if (method !== 'GET' && method !== 'HEAD' && !sameOrigin(req)) {
    json(res, 403, { error: 'Origen no permitido' });
    return true;
  }

  if (p === '/api/health' && method === 'GET') {
    json(res, 200, { ok: true, service: 'forestwatch', date: new Date().toISOString() });
    return true;
  }

  if (p === '/api/auth/login' && method === 'POST') {
    if (!rateLimit('login:' + clientIp(req), 12, 60_000)) {
      json(res, 429, { error: 'Demasiados intentos. Espera un minuto.' });
      return true;
    }
    const body = await readJson(req);
    const username = String(body.username || '').trim();
    const password = String(body.password || '');
    if (!username || !password) {
      json(res, 400, { error: 'Usuario y contraseña son obligatorios.' });
      return true;
    }
    const row = db.prepare('SELECT * FROM users WHERE username = ?').get(username);
    if (!row || !auth.verifyPassword(password, row.password_hash)) {
      json(res, 401, { error: 'Usuario o contraseña incorrectos.' });
      return true;
    }
    if (row.suspended) {
      json(res, 403, { error: 'Esta cuenta está suspendida. Contacta a un administrador.' });
      return true;
    }
    const session = auth.createSession(row.id);
    audit(row, 'login', 'Inicio de sesión');
    json(res, 200, { user: auth.publicUser(row) }, {
      'Set-Cookie': auth.sessionCookie(session.token, SECURE)
    });
    return true;
  }

  if (p === '/api/auth/register' && method === 'POST') {
    if (!rateLimit('register:' + clientIp(req), 5, 60 * 60_000)) {
      json(res, 429, { error: 'Demasiados registros. Intenta más tarde.' });
      return true;
    }
    const body = await readJson(req);
    const username = String(body.username || '').trim();
    const email = String(body.email || '').trim().toLowerCase();
    const password = String(body.password || '');
    if (!/^[a-zA-Z0-9_]{3,32}$/.test(username)) {
      json(res, 400, { error: 'El usuario debe tener 3 a 32 letras, números o guion bajo.' });
      return true;
    }
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email) || email.length > 160) {
      json(res, 400, { error: 'Correo inválido.' });
      return true;
    }
    if (password.length < 8 || password.length > 128) {
      json(res, 400, { error: 'La contraseña debe tener al menos 8 caracteres.' });
      return true;
    }
    if (db.prepare('SELECT id FROM users WHERE username = ? OR email = ?').get(username, email)) {
      json(res, 409, { error: 'Ese usuario o correo ya existe.' });
      return true;
    }
    const now = new Date().toISOString();
    const info = db.prepare(`
      INSERT INTO users (username, email, password_hash, role, points, created_at)
      VALUES (?, ?, ?, 'user', 0, ?)
    `).run(username, email, auth.hashPassword(password), now);
    const row = db.prepare('SELECT * FROM users WHERE id = ?').get(info.lastInsertRowid);
    const session = auth.createSession(row.id);
    audit(row, 'registro', 'Cuenta creada');
    json(res, 201, { user: auth.publicUser(row) }, {
      'Set-Cookie': auth.sessionCookie(session.token, SECURE)
    });
    return true;
  }

  if (p === '/api/auth/forgot-password' && method === 'POST') {
    if (!rateLimit('forgot:' + clientIp(req), 5, 60 * 60_000)) {
      json(res, 429, { error: 'Demasiadas solicitudes. Espera un poco.' });
      return true;
    }
    const body = await readJson(req);
    const email = String(body.email || '').trim().toLowerCase();
    const msg = { ok: true, message: 'Si esa cuenta existe, un administrador podrá restablecer tu contraseña. No hay correo automático configurado.' };
    if (/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
      const row = db.prepare('SELECT * FROM users WHERE email = ?').get(email);
      if (row) {
        audit(row, 'recuperacion', `Solicitud de restablecimiento de contraseña (correo: ${email})`);
        db.prepare(`INSERT INTO password_requests (user_id, email, status, requested_at)
          SELECT ?, ?, 'pendiente', ? WHERE NOT EXISTS (SELECT 1 FROM password_requests WHERE user_id = ? AND status = 'pendiente')`)
          .run(row.id, email, new Date().toISOString(), row.id);
      }
    }
    json(res, 200, msg);
    return true;
  }

  if (p === '/api/auth/logout' && method === 'POST') {
    const cookies = auth.parseCookies(req.headers.cookie);
    const token = cookies[auth.COOKIE];
    const user = auth.getSessionUser(token);
    auth.deleteSession(token);
    if (user) audit(user, 'logout', 'Cierre de sesión');
    json(res, 200, { ok: true }, { 'Set-Cookie': auth.clearCookie(SECURE) });
    return true;
  }

  if (p === '/api/bootstrap' && method === 'GET') {
    const user = requireUser(req);
    json(res, 200, getBootstrap(user));
    return true;
  }

  if (p === '/api/reports' && method === 'POST') {
    const user = requireUser(req);
    if (user.role === 'admin') {
      json(res, 403, { error: 'El administrador no envía reportes ciudadanos. Solo administra.' });
      return true;
    }
    if (!rateLimit('report:' + user.id, 20, 60 * 60_000)) {
      json(res, 429, { error: 'Demasiados reportes. Espera un poco.' });
      return true;
    }
    const body = await readJson(req);
    const lat = Number(body.lat);
    const lng = Number(body.lng);
    const district = String(body.district || '').trim();
    const place = String(body.place || district).trim().slice(0, 120);
    const sector = String(body.sector || '').trim().slice(0, 120) || null;
    const description = String(body.description || '').trim().slice(0, 1000) || 'Sin descripción';
    const photo = typeof body.photo === 'string' ? body.photo : '';
    if (!DISTRICTS.includes(district)) {
      json(res, 400, { error: 'Distrito inválido.' });
      return true;
    }
    if (!Number.isFinite(lat) || lat < -90 || lat > 90 || !Number.isFinite(lng) || lng < -180 || lng > 180) {
      json(res, 400, { error: 'Coordenadas inválidas.' });
      return true;
    }
    if (photo && (!/^data:image\/(png|jpe?g|webp);base64,/.test(photo) || photo.length > 2_800_000)) {
      json(res, 400, { error: 'La foto debe ser PNG, JPG o WebP y pesar menos de 2 MB.' });
      return true;
    }

    const result = await verifyReport(lat, lng);
    const now = new Date();
    const date = now.toISOString().slice(0, 10);
    const reportId = nextId('R-', 'reports');
    const status = result.ok ? 'verificado' : (result.unavailable ? 'pendiente' : 'rechazado');
    const reason = result.reason;
    transaction(() => {
      db.prepare(`
        INSERT INTO reports (id, user_id, owner, district, place, sector, lat, lng, description, photo,
          ndvi_before, ndvi_after, ai_score, verification_source, status, reason, area_ha, date, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      `).run(reportId, user.id, user.username, district, place, sector, lat, lng, description, photo || null,
        result.ndviBefore, result.ndviAfter, result.aiScore, result.source, status, reason,
        result.ok ? result.areaHa : null, date, now.toISOString());

      if (result.ok) {
        const alertId = nextCitizenAlertId();
        const d = 0.005;
        const coords = [[lat + d, lng - d], [lat + d, lng + d], [lat - d, lng + d], [lat - d, lng - d]];
        db.prepare(`
          INSERT INTO alerts (id, district, place, sector, area_ha, confidence, level, status, date, lat, lng, coords, report_id)
          VALUES (?, ?, ?, ?, ?, ?, 'media', 'pendiente', ?, ?, ?, ?, ?)
        `).run(alertId, district, place, sector, result.areaHa, result.aiScore, date, lat, lng, JSON.stringify(coords), reportId);
        const points = Math.min(150, Math.max(10, Math.round(result.areaHa * 10)));
        db.prepare('UPDATE users SET points = points + ? WHERE id = ?').run(points, user.id);
        notify(`Alerta confirmada por IA: ${reportId} (${result.areaHa} ha)`);
        audit(user, 'verificacion', `Reporte ${reportId} verificado (${result.source})`);
      } else if (result.unavailable) {
        notify(`Reporte pendiente de verificación satelital: ${reportId}`);
        audit(user, 'verificacion', `Reporte ${reportId} pendiente: sin credenciales Sentinel Hub`);
      } else {
        notify(`Reporte rechazado por IA: ${reportId}`);
        audit(user, 'verificacion', `Reporte ${reportId} rechazado (${result.source})`);
      }
      notify(`Nuevo reporte ciudadano: ${reportId}`);
      audit(user, 'reporte', `Envío de reporte ${reportId}`);
    });
    json(res, 201, { id: reportId, status, source: result.source });
    return true;
  }

  const confirmMatch = p.match(/^\/api\/reports\/([^/]+)\/confirm$/);
  if (confirmMatch && method === 'POST') {
    const user = requireUser(req);
    const id = decodeURIComponent(confirmMatch[1]);
    const report = findReport(id);
    if (!report) {
      json(res, 404, { error: 'Reporte no encontrado.' });
      return true;
    }
    if (user.role === 'admin') {
      json(res, 403, { error: 'El administrador no confirma reportes como ciudadano. Usa Aceptar en la ficha del caso.' });
      return true;
    }
    if (report.user_id === user.id) {
      json(res, 400, { error: 'No puedes confirmar tu propio reporte.' });
      return true;
    }
    if (report.status === 'verificado') {
      json(res, 400, { error: 'El reporte ya está verificado.' });
      return true;
    }
    db.prepare('INSERT OR IGNORE INTO report_confirmations (report_id, user_id, created_at) VALUES (?, ?, ?)')
      .run(id, user.id, new Date().toISOString());
    const count = db.prepare('SELECT COUNT(*) AS n FROM report_confirmations WHERE report_id = ?').get(id).n;
    if (count >= 2 && report.status !== 'verificado') {
      transaction(() => {
        db.prepare("UPDATE reports SET status = 'verificado', reason = 'Validado por la comunidad.' WHERE id = ?").run(id);
        createAlertFromAcceptedReport(report, user, 'validado por la comunidad');
      });
      notify(`Reporte ${id} validado por la comunidad`);
      audit(user, 'validacion', `Reporte ${id} confirmado por comunidad`);
    } else {
      audit(user, 'confirmacion', `Confirmó el reporte ${id}`);
    }
    json(res, 200, { confirmations: count });
    return true;
  }

  const reportMatch = p.match(/^\/api\/reports\/([^/]+)$/);
  if (reportMatch && method === 'PATCH') {
    const user = requireAdmin(req);
    const id = decodeURIComponent(reportMatch[1]);
    const body = await readJson(req);
    const reportRow = findReport(id);
    if (!reportRow) {
      json(res, 404, { error: 'Reporte no encontrado.' });
      return true;
    }
    const sets = []; const params = []; const changes = [];
    let acceptReport = false;
    if ('status' in body) {
      const status = String(body.status || '');
      if (!['verificado', 'rechazado', 'pendiente'].includes(status)) {
        json(res, 400, { error: 'Estado inválido.' });
        return true;
      }
      sets.push('status = ?'); params.push(status);
      sets.push('reason = ?');
      params.push(status === 'verificado' ? 'Verificado manualmente por admin.'
        : status === 'rechazado' ? 'Rechazado manualmente por admin.' : 'Pendiente de revisión por administración.');
      changes.push('estado → ' + status);
      if (status === 'verificado' && reportRow.status !== 'verificado') acceptReport = true;
    }
    if ('assignee' in body) {
      const a = String(body.assignee || '').trim();
      if (a.length > 80) { json(res, 400, { error: 'Responsable demasiado largo.' }); return true; }
      sets.push('assignee = ?'); params.push(a === '' ? null : a);
      changes.push('responsable: ' + (a === '' ? 'sin asignar' : a));
    }
    if ('dueDate' in body) {
      const d = String(body.dueDate || '').trim();
      if (d !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(d)) { json(res, 400, { error: 'Fecha límite inválida (AAAA-MM-DD).' }); return true; }
      sets.push('due_date = ?'); params.push(d === '' ? null : d);
      changes.push('plazo: ' + (d === '' ? 'sin plazo' : d));
    }
    if ('duplicateOf' in body) {
      const dup = String(body.duplicateOf || '').trim();
      if (dup !== '') {
        if (dup === id) { json(res, 400, { error: 'Un reporte no puede ser duplicado de sí mismo.' }); return true; }
        if (!findReport(dup)) { json(res, 400, { error: 'Reporte principal no encontrado.' }); return true; }
      }
      sets.push('duplicate_of = ?'); params.push(dup === '' ? null : dup);
      changes.push('duplicado de: ' + (dup === '' ? 'ninguno' : dup));
    }
    if (!sets.length) { json(res, 400, { error: 'Sin cambios.' }); return true; }
    params.push(id);
    transaction(() => {
      db.prepare(`UPDATE reports SET ${sets.join(', ')} WHERE id = ?`).run(...params);
      if (acceptReport) {
        const createdAlertId = createAlertFromAcceptedReport(reportRow, user, 'aceptado por admin');
        changes.push('alerta creada: ' + createdAlertId);
      }
    });
    notify(`Reporte ${id} actualizado por administración`);
    audit(user, 'moderacion', `Reporte ${id}: ${changes.join('; ')}`);
    json(res, 200, { ok: true });
    return true;
  }

  const alertMatch = p.match(/^\/api\/alerts\/([^/]+)$/);
  if (alertMatch && method === 'PATCH') {
    const user = requireAdmin(req);
    const id = decodeURIComponent(alertMatch[1]);
    const body = await readJson(req);
    if (!db.prepare('SELECT id FROM alerts WHERE id = ?').get(id)) {
      json(res, 404, { error: 'Alerta no encontrada.' });
      return true;
    }
    const sets = []; const params = []; const changes = [];
    if ('status' in body) {
      const status = String(body.status || '');
      if (!['pendiente', 'en_revision', 'resuelta', 'falsa_alarma'].includes(status)) {
        json(res, 400, { error: 'Estado de alerta inválido.' });
        return true;
      }
      sets.push('status = ?'); params.push(status);
      changes.push('estado → ' + status);
    }
    if ('assignee' in body) {
      const a = String(body.assignee || '').trim();
      if (a.length > 80) { json(res, 400, { error: 'Responsable demasiado largo.' }); return true; }
      sets.push('assignee = ?'); params.push(a === '' ? null : a);
      changes.push('responsable: ' + (a === '' ? 'sin asignar' : a));
    }
    if ('dueDate' in body) {
      const d = String(body.dueDate || '').trim();
      if (d !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(d)) { json(res, 400, { error: 'Fecha límite inválida (AAAA-MM-DD).' }); return true; }
      sets.push('due_date = ?'); params.push(d === '' ? null : d);
      changes.push('plazo: ' + (d === '' ? 'sin plazo' : d));
    }
    if (!sets.length) { json(res, 400, { error: 'Sin cambios.' }); return true; }
    params.push(id);
    db.prepare(`UPDATE alerts SET ${sets.join(', ')} WHERE id = ?`).run(...params);
    audit(user, 'alerta', `Alerta ${id}: ${changes.join('; ')}`);
    json(res, 200, { ok: true });
    return true;
  }

  const reportNotesMatch = p.match(/^\/api\/reports\/([^/]+)\/notes$/);
  if (reportNotesMatch && method === 'POST') {
    const user = requireAdmin(req);
    const body = await readJson(req);
    const noteId = addCaseNote(user, 'report', decodeURIComponent(reportNotesMatch[1]), body);
    json(res, 201, { ok: true, id: noteId });
    return true;
  }

  const alertNotesMatch = p.match(/^\/api\/alerts\/([^/]+)\/notes$/);
  if (alertNotesMatch && method === 'POST') {
    const user = requireAdmin(req);
    const body = await readJson(req);
    const noteId = addCaseNote(user, 'alert', decodeURIComponent(alertNotesMatch[1]), body);
    json(res, 201, { ok: true, id: noteId });
    return true;
  }

  const adminUserMatch = p.match(/^\/api\/admin\/users\/(\d+)$/);
  if (adminUserMatch && method === 'PATCH') {
    const user = requireAdmin(req);
    const targetId = Number(adminUserMatch[1]);
    if (targetId === user.id) { json(res, 400, { error: 'No puedes suspender tu propia cuenta.' }); return true; }
    const body = await readJson(req);
    if (!('suspended' in body)) { json(res, 400, { error: 'Falta el campo suspended.' }); return true; }
    const suspended = (body.suspended === true || body.suspended === 1 || body.suspended === '1') ? 1 : 0;
    const target = db.prepare('SELECT * FROM users WHERE id = ?').get(targetId);
    if (!target) { json(res, 404, { error: 'Usuario no encontrado.' }); return true; }
    if (target.role === 'admin') { json(res, 400, { error: 'No se puede suspender a un administrador.' }); return true; }
    db.prepare('UPDATE users SET suspended = ? WHERE id = ?').run(suspended, targetId);
    audit(user, 'usuario', `Usuario ${target.username}${suspended ? ' suspendido' : ' reactivado'}`);
    json(res, 200, { ok: true });
    return true;
  }

  const adminRedemptionMatch = p.match(/^\/api\/admin\/redemptions\/(\d+)$/);
  if (adminRedemptionMatch && method === 'PATCH') {
    const user = requireAdmin(req);
    const rid = Number(adminRedemptionMatch[1]);
    const body = await readJson(req);
    const status = String(body.status || '');
    if (!['entregado', 'cancelado'].includes(status)) { json(res, 400, { error: 'Estado de canje inválido.' }); return true; }
    const red = db.prepare('SELECT * FROM redemptions WHERE id = ?').get(rid);
    if (!red) { json(res, 404, { error: 'Canje no encontrado.' }); return true; }
    if (red.status === 'cancelado' && status === 'entregado') { json(res, 400, { error: 'Un canje cancelado no se puede entregar.' }); return true; }
    transaction(() => {
      db.prepare('UPDATE redemptions SET status = ?, resolved_at = ?, resolved_by = ? WHERE id = ?')
        .run(status, new Date().toISOString(), user.username, rid);
      if (status === 'cancelado' && red.status !== 'cancelado' && red.user_id !== null) {
        db.prepare('UPDATE users SET points = points + ? WHERE id = ?').run(red.cost, red.user_id);
      }
      audit(user, 'canje', `Canje #${rid} (${red.reward_name}) → ${status}`);
    });
    json(res, 200, { ok: true });
    return true;
  }

  const adminResetMatch = p.match(/^\/api\/admin\/password-requests\/(\d+)\/reset$/);
  if (adminResetMatch && method === 'POST') {
    const user = requireAdmin(req);
    const pid = Number(adminResetMatch[1]);
    const body = await readJson(req);
    const password = String(body.password || '');
    if (password.length < 6 || password.length > 128) { json(res, 400, { error: 'La contraseña temporal debe tener entre 6 y 128 caracteres.' }); return true; }
    const reqRow = db.prepare('SELECT * FROM password_requests WHERE id = ?').get(pid);
    if (!reqRow) { json(res, 404, { error: 'Solicitud no encontrada.' }); return true; }
    transaction(() => {
      db.prepare('UPDATE users SET password_hash = ? WHERE id = ?').run(auth.hashPassword(password), reqRow.user_id);
      db.prepare("UPDATE password_requests SET status = 'atendida', resolved_at = ?, resolved_by = ? WHERE id = ?")
        .run(new Date().toISOString(), user.username, pid);
      audit(user, 'recuperacion', `Contraseña restablecida para solicitud #${pid}`);
    });
    json(res, 200, { ok: true });
    return true;
  }

  if (p === '/api/admin/backup' && method === 'GET') {
    const user = requireAdmin(req);
    const data = { exportedAt: new Date().toISOString(), exportedBy: user.username };
    for (const tbl of ['users', 'alerts', 'analysis_runs', 'reports', 'report_confirmations', 'notifications', 'audit', 'case_notes', 'redemptions', 'password_requests']) {
      data[tbl] = db.prepare(`SELECT * FROM ${tbl}`).all().map(r => {
        const row = { ...r };
        delete row.password_hash;
        if (row.photo) row.photo = '[foto omitida en la copia; está en la ficha del reporte]';
        return row;
      });
    }
    json(res, 200, data);
    return true;
  }

  if (p === '/api/rewards/redeem' && method === 'POST') {
    const user = requireUser(req);
    const body = await readJson(req);
    const reward = REWARDS.find(r => r.id === body.reward);
    if (!reward) {
      json(res, 400, { error: 'Recompensa inválida.' });
      return true;
    }
    if (user.points < reward.cost) {
      json(res, 400, { error: 'No tienes suficientes puntos.' });
      return true;
    }
    let redemptionId = null;
    transaction(() => {
      db.prepare('UPDATE users SET points = points - ? WHERE id = ?').run(reward.cost, user.id);
      const info = db.prepare('INSERT INTO redemptions (user_id, username, reward_id, reward_name, cost, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        .run(user.id, user.username, reward.id, reward.name, reward.cost, 'pendiente', new Date().toISOString());
      redemptionId = Number(info.lastInsertRowid);
      audit(user, 'canje', `Canjeó ${reward.name}`);
      notify(`${user.username} canjeó: ${reward.name}`);
    });
    json(res, 200, { ok: true, points: user.points - reward.cost, redemptionId });
    return true;
  }


  return false;
}

function serveStatic(req, res, url) {
  if (req.method !== 'GET' && req.method !== 'HEAD') {
    send(res, 405, 'Método no permitido', 'text/plain; charset=utf-8');
    return;
  }
  let p = decodeURIComponent(url.pathname);
  if (p === '/') p = '/forestwatch/index.html';
  if (p === '/favicon.ico') {
    res.writeHead(204);
    res.end();
    return;
  }
  if (!p.startsWith('/forestwatch/')) {
    send(res, 404, 'No encontrado', 'text/plain; charset=utf-8');
    return;
  }
  const file = path.normalize(path.join(ROOT, p));
  if (!file.startsWith(path.join(ROOT, 'forestwatch'))) {
    send(res, 403, 'Prohibido', 'text/plain; charset=utf-8');
    return;
  }
  fs.readFile(file, (err, data) => {
    if (err) {
      send(res, 404, 'No encontrado', 'text/plain; charset=utf-8');
      return;
    }
    securityHeaders(res);
    res.writeHead(200, {
      'Content-Type': MIME[path.extname(file).toLowerCase()] || 'application/octet-stream',
      'Cache-Control': path.extname(file) === '.html' ? 'no-store' : 'public, max-age=3600'
    });
    res.end(req.method === 'HEAD' ? undefined : data);
  });
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
  try {
    if (url.pathname.startsWith('/api/')) {
      const handled = await handleApi(req, res, url);
      if (!handled) json(res, 404, { error: 'Ruta no encontrada.' });
      return;
    }
    serveStatic(req, res, url);
  } catch (e) {
    const status = e.status || 500;
    if (status >= 500) console.error(e);
    json(res, status, { error: e.message || 'Error interno.' });
  }
});

server.listen(PORT, HOST, () => {
  console.log(`ForestWatch en http://${HOST}:${PORT}`);
  console.log(`Base de datos: ${process.env.FW_DB || path.join(__dirname, 'data', 'forestwatch.db')}`);
});
