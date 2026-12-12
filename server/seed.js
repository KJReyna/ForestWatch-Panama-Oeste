'use strict';

const db = require('./db');
const { hashPassword } = require('./auth');

const now = new Date().toISOString();

function seedUsers() {
  const users = [
    { username: 'admin', email: 'admin@forestwatch.pa', password: 'admin', role: 'admin' },
    { username: 'usuario', email: 'usuario@forestwatch.pa', password: 'usuario', role: 'user' }
  ];
  for (const u of users) {
    db.prepare(`
      INSERT OR IGNORE INTO users (username, email, password_hash, role, points, created_at)
      VALUES (?, ?, ?, ?, 0, ?)
    `).run(u.username, u.email, hashPassword(u.password), u.role, now);
  }
}

seedUsers();

console.log('Usuarios de prueba listos. No se cargaron alertas ni datos de ejemplo.');
