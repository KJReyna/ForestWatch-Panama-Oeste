'use strict';

function clamp(n, min, max) {
  return Math.min(max, Math.max(min, n));
}

function unavailableVerify() {
  return {
    ok: false,
    unavailable: true,
    areaHa: null,
    ndviBefore: null,
    ndviAfter: null,
    aiScore: null,
    source: 'sin-verificacion',
    reason: 'No hay credenciales de Sentinel Hub. El reporte queda pendiente de verificación satelital; no se generó una alerta automática.'
  };
}

let cachedToken = null;
let cachedTokenUntil = 0;

async function sentinelToken() {
  if (cachedToken && Date.now() < cachedTokenUntil) return cachedToken;
  const base = (process.env.SENTINEL_HUB_BASE || 'https://services.sentinel-hub.com').replace(/\/$/, '');
  const clientId = process.env.SENTINEL_HUB_CLIENT_ID;
  const clientSecret = process.env.SENTINEL_HUB_CLIENT_SECRET;
  if (!clientId || !clientSecret) throw new Error('Faltan credenciales de Sentinel Hub');
  const res = await fetch(`${base}/oauth/token`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
    body: new URLSearchParams({
      grant_type: 'client_credentials',
      client_id: clientId,
      client_secret: clientSecret
    })
  });
  if (!res.ok) throw new Error(`Sentinel Hub OAuth ${res.status}`);
  const json = await res.json();
  cachedToken = json.access_token;
  cachedTokenUntil = Date.now() + Math.max(60, (json.expires_in || 3600) - 120) * 1000;
  return cachedToken;
}

async function sentinelStats(lat, lng, from, to) {
  const base = (process.env.SENTINEL_HUB_BASE || 'https://services.sentinel-hub.com').replace(/\/$/, '');
  const token = await sentinelToken();
  const d = 0.005;
  const bbox = [lng - d, lat - d, lng + d, lat + d];
  const evalscript = `//VERSION=3
function setup() {
  return { input: ["B04", "B08", "dataMask"], output: { bands: 1, sampleType: "FLOAT32" } };
}
function evaluatePixel(s) {
  const ndvi = (s.B08 - s.B04) / (s.B08 + s.B04 + 1e-6);
  return [s.dataMask ? ndvi : NaN];
}`;
  const body = {
    input: {
      bounds: { bbox, properties: { crs: 'http://www.opengis.net/def/crs/EPSG/0/4326' } },
      data: [{
        type: 'sentinel-2-l2a',
        dataFilter: { timeRange: { from: `${from}T00:00:00Z`, to: `${to}T23:59:59Z` }, maxCloudCoverage: 40 }
      }]
    },
    aggregation: {
      timeRange: { from: `${from}T00:00:00Z`, to: `${to}T23:59:59Z` },
      aggregationInterval: { of: 'P30D' },
      evalscript,
      resx: 10,
      resy: 10
    },
    calculations: {
      default: { statistics: { default: { percentiles: { k: [50] } } } }
    }
  };
  const res = await fetch(`${base}/api/v1/statistics`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body)
  });
  if (!res.ok) throw new Error(`Sentinel Hub statistics ${res.status}`);
  const json = await res.json();
  const stats = json && json.data && json.data[0] && json.data[0].outputs && json.data[0].outputs.default
    && json.data[0].outputs.default.bands && json.data[0].outputs.default.bands.B0
    && json.data[0].outputs.default.bands.B0.stats;
  const mean = stats && (typeof stats.mean === 'number' ? stats.mean
    : stats.percentiles && typeof stats.percentiles['50.0'] === 'number' ? stats.percentiles['50.0']
    : null);
  if (mean === null || !Number.isFinite(mean)) throw new Error('Sentinel Hub no devolvió NDVI válido');
  return mean;
}

async function sentinelHubVerify(lat, lng) {
  const now = new Date();
  const to = now.toISOString().slice(0, 10);
  const from = new Date(now.getTime() - 90 * 86400000).toISOString().slice(0, 10);
  const prevTo = new Date(now.getTime() - 365 * 86400000).toISOString().slice(0, 10);
  const prevFrom = new Date(now.getTime() - 455 * 86400000).toISOString().slice(0, 10);
  const [before, after] = await Promise.all([
    sentinelStats(lat, lng, prevFrom, prevTo),
    sentinelStats(lat, lng, from, to)
  ]);
  const drop = before - after;
  const ok = drop >= 0.08;
  const areaHa = +clamp((drop / 0.2) * 5, 0.5, 18.5).toFixed(1);
  return {
    ok,
    areaHa,
    ndviBefore: +before.toFixed(2),
    ndviAfter: +after.toFixed(2),
    aiScore: +clamp(0.55 + drop * 1.2, 0.55, 0.95).toFixed(2),
    source: 'sentinel-2',
    reason: ok
      ? 'Caída de NDVI confirmada con Sentinel-2.'
      : 'Sin cambio significativo de NDVI con Sentinel-2; posible falsa alarma.'
  };
}

async function verifyReport(lat, lng) {
  const hasCreds = !!(process.env.SENTINEL_HUB_CLIENT_ID && process.env.SENTINEL_HUB_CLIENT_SECRET);
  if (hasCreds) {
    try {
      return await sentinelHubVerify(lat, lng);
    } catch (e) {
      console.error('Verificación Sentinel Hub falló:', e.message);
      const fallback = unavailableVerify();
      fallback.reason = 'No se pudo consultar Sentinel Hub. El reporte queda pendiente de verificación satelital.';
      return fallback;
    }
  }
  return unavailableVerify();
}

module.exports = { verifyReport, unavailableVerify, sentinelHubVerify };
