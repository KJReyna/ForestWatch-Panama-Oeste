<?php
declare(strict_types=1);

date_default_timezone_set('America/Panama');
require __DIR__ . '/db.php';

const DISTRICTS = ['Arraiján', 'Capira', 'La Chorrera', 'Chame', 'San Carlos'];
const REWARDS = [
    ['id' => 'cert', 'name' => 'Certificado digital de guardián forestal', 'cost' => 20],
    ['id' => 'tree', 'name' => 'Plantación de un árbol', 'cost' => 50],
    ['id' => 'voucher', 'name' => 'Cupón de descuento en vivero local', 'cost' => 30]
];

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
]);
session_start();

function out(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        out(400, ['error' => 'JSON inválido']);
    }
    return $data;
}

function origin_ok(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return true;
    }
    $parts = parse_url($origin);
    if (!is_array($parts)) {
        return false;
    }
    // Detrás de un proxy (Vercel, Cloudflare) el HTTPS llega en X-Forwarded-Proto.
    $forwarded = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
    $https = $forwarded === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $originHost = $parts['host'] ?? '';
    $originScheme = $parts['scheme'] ?? ($https ? 'https' : 'http');
    $originPort = $parts['port'] ?? ($originScheme === 'https' ? 443 : 80);
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $hostName = $host;
    $hostPort = $https ? 443 : 80;
    if (strpos($host, ':') !== false) {
        [$hostName, $port] = explode(':', $host, 2);
        $hostPort = (int)$port;
    }
    return strcasecmp($originHost, $hostName) === 0 && (int)$originPort === (int)$hostPort;
}

function current_user(PDO $db): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return null;
    }
    $stmt = $db->prepare('SELECT id, username, email, role, points, suspended, created_at FROM users WHERE id = ?');
    $stmt->execute([(int)$id]);
    $row = $stmt->fetch();
    return ($row && empty($row['suspended'])) ? $row : null;
}

function require_user(PDO $db): array
{
    $user = current_user($db);
    if (!$user) {
        out(401, ['error' => 'Debes iniciar sesión']);
    }
    return $user;
}

function require_admin(PDO $db): array
{
    $user = require_user($db);
    if ($user['role'] !== 'admin') {
        out(403, ['error' => 'Solo administradores']);
    }
    return $user;
}

function public_user(array $u): array
{
    return [
        'id' => (int)$u['id'],
        'username' => $u['username'],
        'email' => $u['email'],
        'role' => $u['role'],
        'points' => (int)$u['points'],
        'suspended' => (int)($u['suspended'] ?? 0)
    ];
}

function audit(PDO $db, ?array $user, string $action, string $detail): void
{
    $stmt = $db->prepare('INSERT INTO audit (user_id, username, action, detail, created_at) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$user ? (int)$user['id'] : null, $user ? $user['username'] : 'sistema', $action, $detail, date('c')]);
}


function add_case_note(PDO $db, array $user, string $kind, string $id, array $body): void
{
    $text = trim((string)($body['text'] ?? ''));
    if ($text === '' || mb_strlen($text) > 1000) {
        out(400, ['error' => 'Escribe una nota de 1 a 1000 caracteres.']);
    }
    $table = $kind === 'report' ? 'reports' : 'alerts';
    $stmt = $db->prepare("SELECT id FROM $table WHERE id = ?");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        out(404, ['error' => 'Caso no encontrado.']);
    }
    $stmt = $db->prepare('INSERT INTO case_notes (kind, ref_id, author, text, created_at) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$kind, $id, $user['username'], $text, date('c')]);
    audit($db, $user, 'nota', 'Nota en ' . $id . ': ' . mb_substr($text, 0, 120));
    out(201, ['ok' => true, 'id' => (int)$db->lastInsertId()]);
}

function serialize_redemption(array $r): array
{
    return [
        'id' => (int)$r['id'], 'userId' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
        'username' => $r['username'], 'rewardId' => $r['reward_id'], 'rewardName' => $r['reward_name'],
        'cost' => (int)$r['cost'], 'status' => $r['status'], 'createdAt' => $r['created_at'],
        'resolvedAt' => $r['resolved_at'] ?? null, 'resolvedBy' => $r['resolved_by'] ?? null
    ];
}

function serialize_password_request(array $r): array
{
    return [
        'id' => (int)$r['id'], 'userId' => (int)$r['user_id'], 'email' => $r['email'],
        'status' => $r['status'], 'requestedAt' => $r['requested_at'],
        'resolvedAt' => $r['resolved_at'] ?? null, 'resolvedBy' => $r['resolved_by'] ?? null
    ];
}

function notify(PDO $db, string $text): void
{
    $stmt = $db->prepare('INSERT INTO notifications (user_id, text, date, created_at) VALUES (NULL, ?, ?, ?)');
    $stmt->execute([$text, date('Y-m-d'), date('c')]);
}

function rate_limit(string $key, int $limit, int $window): bool
{
    $now = time();
    $bucket = $_SESSION['rl'][$key] ?? null;
    if (!is_array($bucket) || $now - (int)$bucket['start'] > $window) {
        $_SESSION['rl'][$key] = ['start' => $now, 'count' => 1];
        return true;
    }
    $_SESSION['rl'][$key]['count'] = (int)$bucket['count'] + 1;
    return $_SESSION['rl'][$key]['count'] <= $limit;
}

function next_report_id(PDO $db): string
{
    $ids = $db->query('SELECT id FROM reports')->fetchAll(PDO::FETCH_COLUMN);
    $used = array_flip($ids);
    $n = count($ids) + 1;
    while (isset($used[sprintf('R-%03d', $n)])) {
        $n++;
    }
    return sprintf('R-%03d', $n);
}

function alert_id_for_report(PDO $db, string $reportId): ?string
{
    $stmt = $db->prepare('SELECT id FROM alerts WHERE report_id = ? LIMIT 1');
    $stmt->execute([$reportId]);
    $row = $stmt->fetch();
    return $row ? (string)$row['id'] : null;
}

function create_alert_from_accepted_report(PDO $db, array $report, $user, string $how): ?string
{
    $reportId = (string)$report['id'];
    $existing = alert_id_for_report($db, $reportId);
    if ($existing !== null) {
        return $existing;
    }
    $lat = (float)$report['lat'];
    $lng = (float)$report['lng'];
    $d = 0.005;
    $coords = [[$lat + $d, $lng - $d], [$lat + $d, $lng + $d], [$lat - $d, $lng + $d], [$lat - $d, $lng - $d]];
    $areaHa = $report['area_ha'] !== null && (float)$report['area_ha'] > 0 ? (float)$report['area_ha'] : 1.0;
    $confidence = $report['ai_score'] !== null ? (float)$report['ai_score'] : 0.7;
    $alertId = next_citizen_alert_id($db);
    $db->prepare("INSERT INTO alerts (id, district, place, sector, area_ha, confidence, level, status, date, lat, lng, coords, report_id) VALUES (?, ?, ?, ?, ?, ?, 'media', 'pendiente', ?, ?, ?, ?, ?)")
        ->execute([$alertId, $report['district'], $report['place'] ?: $report['district'], $report['sector'] ?? null, $areaHa, $confidence, date('Y-m-d'), $lat, $lng, json_encode($coords), $reportId]);
    if ((int)$report['user_id'] > 0) {
        $points = min(150, max(10, (int)round($areaHa * 10)));
        $stmt = $db->prepare('SELECT points FROM users WHERE id = ?');
        $stmt->execute([(int)$report['user_id']]);
        $cur = $stmt->fetchColumn();
        if ($cur !== false) {
            $db->prepare('UPDATE users SET points = points + ? WHERE id = ?')->execute([$points, (int)$report['user_id']]);
        }
    }
    notify($db, 'Alerta creada desde ' . $reportId . ' (' . $alertId . '): ' . $how);
    audit($db, $user, 'alerta', 'Alerta ' . $alertId . ' creada desde reporte ' . $reportId . ' (' . $how . ')');
    return $alertId;
}

function next_citizen_alert_id(PDO $db): string
{
    $n = (int)$db->query('SELECT COUNT(*) FROM alerts WHERE report_id IS NOT NULL')->fetchColumn() + 1;
    $stmt = $db->prepare('SELECT id FROM alerts WHERE id = ?');
    while (true) {
        $id = sprintf('FW-C%03d', $n);
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            return $id;
        }
        $n++;
    }
}

function serialize_alert(array $row): array
{
    return [
        'id' => $row['id'],
        'district' => $row['district'],
        'place' => $row['place'] ?: $row['district'],
        'sector' => $row['sector'] ?? null,
        'areaHa' => (float)$row['area_ha'],
        'confidence' => (float)$row['confidence'],
        'level' => $row['level'],
        'status' => $row['status'],
        'date' => $row['date'],
        'lat' => (float)$row['lat'],
        'lng' => (float)$row['lng'],
        'coords' => json_decode($row['coords'], true),
        'report_id' => $row['report_id'],
        'source' => $row['source'] ?? null,
        'method' => $row['method'] ?? null,
        'period' => $row['period'] ?? null,
        'ndviBefore' => $row['ndvi_before'] !== null ? (float)$row['ndvi_before'] : null,
        'ndviAfter' => $row['ndvi_after'] !== null ? (float)$row['ndvi_after'] : null,
        'meanDrop' => isset($row['mean_drop']) && $row['mean_drop'] !== null ? (float)$row['mean_drop'] : null,
        'validFraction' => isset($row['valid_fraction']) && $row['valid_fraction'] !== null ? (float)$row['valid_fraction'] : null,
        'assignee' => $row['assignee'] ?? null,
        'dueDate' => $row['due_date'] ?? null,
        'scenes' => $row['scenes'] ?? null
    ];
}

function serialize_report(array $row, array $confirmations, array $user): array
{
    return [
        'id' => $row['id'],
        'district' => $row['district'],
        'place' => $row['place'],
        'sector' => $row['sector'] ?? null,
        'lat' => (float)$row['lat'],
        'lng' => (float)$row['lng'],
        'desc' => $row['description'],
        'date' => $row['date'],
        'status' => $row['status'],
        'reason' => $row['reason'],
        'areaHa' => $row['area_ha'] !== null ? (float)$row['area_ha'] : null,
        'owner' => $row['owner'],
        'assignee' => $row['assignee'] ?? null,
        'dueDate' => $row['due_date'] ?? null,
        'duplicateOf' => $row['duplicate_of'] ?? null,
        'createdAt' => $row['created_at'] ?? null,
        'mine' => (int)$row['user_id'] === (int)$user['id'],
        'confirmations' => $confirmations,
        'evidence' => [
            'ndviBefore' => $row['ndvi_before'] !== null ? (float)$row['ndvi_before'] : null,
            'ndviAfter' => $row['ndvi_after'] !== null ? (float)$row['ndvi_after'] : null,
            'aiScore' => $row['ai_score'] !== null ? (float)$row['ai_score'] : null,
            'date' => $row['date'],
            'photo' => $row['photo'] ?: '',
            'source' => $row['verification_source'] ?: ''
        ]
    ];
}

function serialize_analysis(array $row): array
{
    return [
        'place' => $row['place'],
        'district' => $row['district'],
        'slug' => $row['slug'] ?? null,
        'bbox' => json_decode($row['bbox'], true),
        'areaHa' => (float)$row['area_ha'],
        'lossHa' => (float)$row['loss_ha'],
        'periodBefore' => $row['period_before'],
        'periodAfter' => $row['period_after'],
        'scenesBefore' => (int)$row['scenes_before'],
        'scenesAfter' => (int)$row['scenes_after'],
        'ndviBefore' => (float)$row['ndvi_before'],
        'ndviAfter' => (float)$row['ndvi_after'],
        'meanDrop' => (float)$row['mean_drop'],
        'method' => $row['method'],
        'source' => $row['source'],
        'date' => $row['date'] ?? null,
        'createdAt' => $row['created_at']
    ];
}

function bootstrap(PDO $db, array $user): array
{
    $isAdmin = $user['role'] === 'admin';
    $alerts = $db->query('SELECT * FROM alerts ORDER BY rowid DESC')->fetchAll();
    $reports = $db->query('SELECT * FROM reports ORDER BY created_at DESC')->fetchAll();
    $confirmRows = $db->query('SELECT c.report_id, u.username FROM report_confirmations c JOIN users u ON u.id = c.user_id ORDER BY c.created_at ASC')->fetchAll();
    $confirmations = [];
    foreach ($confirmRows as $c) {
        $confirmations[$c['report_id']][] = $c['username'];
    }
    $ownStmt = $db->prepare('SELECT id FROM reports WHERE user_id = ? ORDER BY created_at DESC');
    $ownStmt->execute([(int)$user['id']]);
    $ownReports = $ownStmt->fetchAll(PDO::FETCH_COLUMN);
    $notifications = $db->query('SELECT text, date FROM notifications ORDER BY id DESC LIMIT 8')->fetchAll();
    $analyses = [];
    $analysis = null;
    try {
        $rows = $db->query('SELECT * FROM analysis_runs ORDER BY id DESC')->fetchAll();
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['place'] . '|' . $row['district'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $analyses[] = serialize_analysis($row);
        }
        $analysis = $analyses[0] ?? null;
        $analyses = array_reverse($analyses);
    } catch (Throwable $e) {
        $analyses = [];
        $analysis = null;
    }
    $audit = [];
    if ($isAdmin) {
        $rows = $db->query('SELECT username, action, detail, created_at FROM audit ORDER BY id DESC LIMIT 100')->fetchAll();
        foreach ($rows as $a) {
            $audit[] = [
                'date' => str_replace('T', ' ', substr($a['created_at'], 0, 16)),
                'user' => $a['username'],
                'action' => $a['action'],
                'detail' => $a['detail']
            ];
        }
    }
    $caseNotes = [];
    $adminData = null;
    if ($isAdmin) {
        foreach ($db->query('SELECT kind, ref_id, author, text, created_at FROM case_notes ORDER BY id ASC')->fetchAll() as $n) {
            $caseNotes[] = ['kind' => $n['kind'], 'refId' => $n['ref_id'], 'author' => $n['author'], 'text' => $n['text'], 'createdAt' => $n['created_at']];
        }
        $adminUsers = [];
        foreach ($db->query('SELECT u.id, u.username, u.email, u.role, u.points, u.suspended, u.created_at, (SELECT COUNT(*) FROM reports r WHERE r.user_id = u.id) AS report_count, (SELECT COUNT(*) FROM redemptions rd WHERE rd.user_id = u.id) AS redemption_count FROM users u ORDER BY u.id')->fetchAll() as $u) {
            $adminUsers[] = ['id' => (int)$u['id'], 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'], 'points' => (int)$u['points'], 'suspended' => (int)($u['suspended'] ?? 0), 'createdAt' => $u['created_at'], 'reportCount' => (int)$u['report_count'], 'redemptionCount' => (int)$u['redemption_count']];
        }
        $adminRedemptions = array_map('serialize_redemption', $db->query('SELECT * FROM redemptions ORDER BY id DESC')->fetchAll());
        $adminPasswordRequests = array_map('serialize_password_request', $db->query('SELECT * FROM password_requests ORDER BY id DESC')->fetchAll());
        $adminData = ['users' => $adminUsers, 'redemptions' => $adminRedemptions, 'passwordRequests' => $adminPasswordRequests];
    }
    $ownRedemptionStmt = $db->prepare('SELECT * FROM redemptions WHERE user_id = ? ORDER BY id DESC LIMIT 20');
    $ownRedemptionStmt->execute([(int)$user['id']]);
    $ownRedemptions = array_map('serialize_redemption', $ownRedemptionStmt->fetchAll());
    return [
        'user' => public_user($user),
        'account' => [
            'name' => $user['username'],
            'email' => $user['email'],
            'points' => (int)$user['points'],
            'reports' => $ownReports,
            'redemptions' => $ownRedemptions
        ],
        'alerts' => array_map('serialize_alert', $alerts),
        'analysis' => $analysis,
        'analyses' => $analyses,
        'reports' => array_map(fn($r) => serialize_report($r, $confirmations[$r['id']] ?? [], $user), $reports),
        'notifications' => $notifications,
        'audit' => $audit,
        'notes' => $caseNotes,
        'admin' => $adminData,
        'rewards' => REWARDS
    ];
}

function verify_unavailable(): array
{
    return [
        'ok' => false,
        'unavailable' => true,
        'areaHa' => null,
        'ndviBefore' => null,
        'ndviAfter' => null,
        'aiScore' => null,
        'source' => 'sin-verificacion',
        'reason' => 'No hay credenciales de Sentinel Hub. El reporte queda pendiente de verificación satelital; no se generó una alerta automática.'
    ];
}

function sentinel_token(): string
{
    static $token = null;
    static $until = 0;
    if ($token && time() < $until) {
        return $token;
    }
    $base = rtrim(getenv('SENTINEL_HUB_BASE') ?: 'https://services.sentinel-hub.com', '/');
    $id = getenv('SENTINEL_HUB_CLIENT_ID');
    $secret = getenv('SENTINEL_HUB_CLIENT_SECRET');
    if (!$id || !$secret) {
        throw new RuntimeException('Faltan credenciales de Sentinel Hub');
    }
    $ch = curl_init($base . '/oauth/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $id,
            'client_secret' => $secret
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_TIMEOUT => 15
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code >= 400) {
        throw new RuntimeException('Sentinel Hub OAuth ' . $code);
    }
    $json = json_decode($raw, true);
    if (!is_array($json) || empty($json['access_token'])) {
        throw new RuntimeException('Sentinel Hub no devolvió token');
    }
    $token = $json['access_token'];
    $until = time() + max(60, (int)($json['expires_in'] ?? 3600) - 120);
    return $token;
}

function sentinel_stats(float $lat, float $lng, string $from, string $to): float
{
    $base = rtrim(getenv('SENTINEL_HUB_BASE') ?: 'https://services.sentinel-hub.com', '/');
    $d = 0.005;
    $evalscript = "//VERSION=3\nfunction setup(){return {input:[\"B04\",\"B08\",\"dataMask\"],output:{bands:1,sampleType:\"FLOAT32\"}};}\nfunction evaluatePixel(s){const ndvi=(s.B08-s.B04)/(s.B08+s.B04+1e-6);return [s.dataMask?ndvi:NaN];}";
    $payload = [
        'input' => [
            'bounds' => ['bbox' => [$lng - $d, $lat - $d, $lng + $d, $lat + $d], 'properties' => ['crs' => 'http://www.opengis.net/def/crs/EPSG/0/4326']],
            'data' => [[
                'type' => 'sentinel-2-l2a',
                'dataFilter' => ['timeRange' => ['from' => $from . 'T00:00:00Z', 'to' => $to . 'T23:59:59Z'], 'maxCloudCoverage' => 40]
            ]]
        ],
        'aggregation' => [
            'timeRange' => ['from' => $from . 'T00:00:00Z', 'to' => $to . 'T23:59:59Z'],
            'aggregationInterval' => ['of' => 'P30D'],
            'evalscript' => $evalscript,
            'resx' => 10,
            'resy' => 10
        ],
        'calculations' => ['default' => ['statistics' => ['default' => ['percentiles' => ['k' => [50]]]]]]
    ];
    $ch = curl_init($base . '/api/v1/statistics');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . sentinel_token(), 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_TIMEOUT => 25
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code >= 400) {
        throw new RuntimeException('Sentinel Hub statistics ' . $code);
    }
    $json = json_decode($raw, true);
    $stats = $json['data'][0]['outputs']['default']['bands']['B0']['stats'] ?? null;
    $mean = $stats['mean'] ?? ($stats['percentiles']['50.0'] ?? null);
    if (!is_numeric($mean)) {
        throw new RuntimeException('Sentinel Hub no devolvió NDVI válido');
    }
    return (float)$mean;
}

function verify_report(float $lat, float $lng): array
{
    $provider = getenv('VERIFY_PROVIDER') ?: 'auto';
    $hasCreds = getenv('SENTINEL_HUB_CLIENT_ID') && getenv('SENTINEL_HUB_CLIENT_SECRET');
    if ($provider !== 'simulated' && $hasCreds) {
        try {
            $to = date('Y-m-d');
            $from = date('Y-m-d', strtotime('-90 days'));
            $prevTo = date('Y-m-d', strtotime('-365 days'));
            $prevFrom = date('Y-m-d', strtotime('-455 days'));
            $before = sentinel_stats($lat, $lng, $prevFrom, $prevTo);
            $after = sentinel_stats($lat, $lng, $from, $to);
            $drop = $before - $after;
            $ok = $drop >= 0.08;
            return [
                'ok' => $ok,
                'areaHa' => round(min(18.5, max(0.5, ($drop / 0.2) * 5)), 1),
                'ndviBefore' => round($before, 2),
                'ndviAfter' => round($after, 2),
                'aiScore' => round(min(0.95, max(0.55, 0.55 + $drop * 1.2)), 2),
                'source' => 'sentinel-2',
                'reason' => $ok ? 'Caída de NDVI confirmada con Sentinel-2.' : 'Sin cambio significativo de NDVI con Sentinel-2; posible falsa alarma.'
            ];
        } catch (Throwable $e) {
            error_log('Sentinel Hub: ' . $e->getMessage());
            $fallback = verify_unavailable();
            $fallback['reason'] = 'No se pudo consultar Sentinel Hub. El reporte queda pendiente de verificación satelital.';
            return $fallback;
        }
    }
    return verify_unavailable();
}

if (!origin_ok()) {
    out(403, ['error' => 'Origen no permitido']);
}

$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === '' && !empty($_SERVER['PATH_INFO'])) {
    $route = trim((string)$_SERVER['PATH_INFO'], '/');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($route === 'health' && $method === 'GET') {
    out(200, ['ok' => true, 'service' => 'forestwatch-php', 'date' => date('c')]);
}

if ($route === 'auth/login' && $method === 'POST') {
    if (!rate_limit('login', 12, 60)) {
        out(429, ['error' => 'Demasiados intentos. Espera un minuto.']);
    }
    $body = body_json();
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    if ($username === '' || $password === '') {
        out(400, ['error' => 'Usuario y contraseña son obligatorios.']);
    }
    $stmt = $db->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
        out(401, ['error' => 'Usuario o contraseña incorrectos.']);
    }
    if (!empty($row['suspended'])) {
        out(403, ['error' => 'Esta cuenta está suspendida. Contacta a un administrador.']);
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$row['id'];
    audit($db, $row, 'login', 'Inicio de sesión');
    out(200, ['user' => public_user($row)]);
}

if ($route === 'auth/register' && $method === 'POST') {
    if (!rate_limit('register', 5, 3600)) {
        out(429, ['error' => 'Demasiados registros. Intenta más tarde.']);
    }
    $body = body_json();
    $username = trim((string)($body['username'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9_]{3,32}$/', $username)) {
        out(400, ['error' => 'El usuario debe tener 3 a 32 letras, números o guion bajo.']);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 160) {
        out(400, ['error' => 'Correo inválido.']);
    }
    if (strlen($password) < 8 || strlen($password) > 128) {
        out(400, ['error' => 'La contraseña debe tener al menos 8 caracteres.']);
    }
    $stmt = $db->prepare('SELECT id FROM users WHERE username = ? OR email = ?');
    $stmt->execute([$username, $email]);
    if ($stmt->fetch()) {
        out(409, ['error' => 'Ese usuario o correo ya existe.']);
    }
    $stmt = $db->prepare('INSERT INTO users (username, email, password_hash, role, points, created_at) VALUES (?, ?, ?, \'user\', 0, ?)');
    $stmt->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT), date('c')]);
    $id = (int)$db->lastInsertId();
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $id;
    audit($db, $row, 'registro', 'Cuenta creada');
    out(201, ['user' => public_user($row)]);
}

if ($route === 'auth/forgot-password' && $method === 'POST') {
    if (!rate_limit('forgot', 5, 3600)) {
        out(429, ['error' => 'Demasiadas solicitudes. Espera un poco.']);
    }
    $body = body_json();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $msg = ['ok' => true, 'message' => 'Si esa cuenta existe, un administrador podrá restablecer tu contraseña. No hay correo automático configurado.'];
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if ($row) {
            audit($db, $row, 'recuperacion', 'Solicitud de restablecimiento de contraseña (correo: ' . $email . ')');
            $stmt2 = $db->prepare("INSERT INTO password_requests (user_id, email, status, requested_at) SELECT ?, ?, 'pendiente', ? WHERE NOT EXISTS (SELECT 1 FROM password_requests WHERE user_id = ? AND status = 'pendiente')");
            $stmt2->execute([(int)$row['id'], $email, date('c'), (int)$row['id']]);
        }
    }
    out(200, $msg);
}

if ($route === 'auth/logout' && $method === 'POST') {
    $user = current_user($db);
    if ($user) {
        audit($db, $user, 'logout', 'Cierre de sesión');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Strict'
        ]);
    }
    session_destroy();
    out(200, ['ok' => true]);
}

if ($route === 'bootstrap' && $method === 'GET') {
    $user = require_user($db);
    out(200, bootstrap($db, $user));
}

if ($route === 'reports' && $method === 'POST') {
    $user = require_user($db);
    if (($user['role'] ?? '') === 'admin') {
        out(403, ['error' => 'El administrador no envía reportes ciudadanos. Solo administra.']);
    }
    if (!rate_limit('report', 20, 3600)) {
        out(429, ['error' => 'Demasiados reportes. Espera un poco.']);
    }
    $body = body_json();
    $lat = (float)($body['lat'] ?? NAN);
    $lng = (float)($body['lng'] ?? NAN);
    $district = trim((string)($body['district'] ?? ''));
    $place = trim((string)($body['place'] ?? $district));
    $sector = trim((string)($body['sector'] ?? '')) ?: null;
    $description = trim((string)($body['description'] ?? '')) ?: 'Sin descripción';
    $photo = is_string($body['photo'] ?? null) ? $body['photo'] : '';
    if (!in_array($district, DISTRICTS, true)) {
        out(400, ['error' => 'Distrito inválido.']);
    }
    if (!is_finite($lat) || $lat < -90 || $lat > 90 || !is_finite($lng) || $lng < -180 || $lng > 180) {
        out(400, ['error' => 'Coordenadas inválidas.']);
    }
    if ($photo !== '' && (!preg_match('#^data:image/(png|jpe?g|webp);base64,#', $photo) || strlen($photo) > 2800000)) {
        out(400, ['error' => 'La foto debe ser PNG, JPG o WebP y pesar menos de 2 MB.']);
    }
    $place = mb_substr($place, 0, 120);
    $sector = $sector !== null ? mb_substr($sector, 0, 120) : null;
    $description = mb_substr($description, 0, 1000);
    $result = verify_report($lat, $lng);
    $reportId = next_report_id($db);
    $now = date('c');
    $date = date('Y-m-d');
    $status = $result['ok'] ? 'verificado' : (!empty($result['unavailable']) ? 'pendiente' : 'rechazado');
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('INSERT INTO reports (id, user_id, owner, district, place, sector, lat, lng, description, photo, ndvi_before, ndvi_after, ai_score, verification_source, status, reason, area_ha, date, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $reportId, (int)$user['id'], $user['username'], $district, $place, $sector, $lat, $lng, $description,
            $photo !== '' ? $photo : null, $result['ndviBefore'], $result['ndviAfter'], $result['aiScore'],
            $result['source'], $status, $result['reason'], $result['ok'] ? $result['areaHa'] : null, $date, $now
        ]);
        if ($result['ok']) {
            $alertId = next_citizen_alert_id($db);
            $d = 0.005;
            $coords = [[$lat + $d, $lng - $d], [$lat + $d, $lng + $d], [$lat - $d, $lng + $d], [$lat - $d, $lng - $d]];
            $stmt = $db->prepare('INSERT INTO alerts (id, district, place, sector, area_ha, confidence, level, status, date, lat, lng, coords, report_id) VALUES (?, ?, ?, ?, ?, ?, \'media\', \'pendiente\', ?, ?, ?, ?, ?)');
            $stmt->execute([$alertId, $district, $place, $sector, $result['areaHa'], $result['aiScore'], $date, $lat, $lng, json_encode($coords), $reportId]);
            $points = min(150, max(10, (int)round($result['areaHa'] * 10)));
            $stmt = $db->prepare('UPDATE users SET points = points + ? WHERE id = ?');
            $stmt->execute([$points, (int)$user['id']]);
            notify($db, 'Alerta confirmada por IA: ' . $reportId . ' (' . $result['areaHa'] . ' ha)');
            audit($db, $user, 'verificacion', 'Reporte ' . $reportId . ' verificado (' . $result['source'] . ')');
        } elseif (!empty($result['unavailable'])) {
            notify($db, 'Reporte pendiente de verificación satelital: ' . $reportId);
            audit($db, $user, 'verificacion', 'Reporte ' . $reportId . ' pendiente: sin credenciales Sentinel Hub');
        } else {
            notify($db, 'Reporte rechazado por IA: ' . $reportId);
            audit($db, $user, 'verificacion', 'Reporte ' . $reportId . ' rechazado (' . $result['source'] . ')');
        }
        notify($db, 'Nuevo reporte ciudadano: ' . $reportId);
        audit($db, $user, 'reporte', 'Envío de reporte ' . $reportId);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    out(201, ['id' => $reportId, 'status' => $status, 'source' => $result['source']]);
}

if (preg_match('#^reports/([^/]+)/confirm$#', $route, $m) && $method === 'POST') {
    $user = require_user($db);
    $id = urldecode($m[1]);
    $stmt = $db->prepare('SELECT * FROM reports WHERE id = ?');
    $stmt->execute([$id]);
    $report = $stmt->fetch();
    if (!$report) {
        out(404, ['error' => 'Reporte no encontrado.']);
    }
    if (($user['role'] ?? '') === 'admin') {
        out(403, ['error' => 'El administrador no confirma reportes como ciudadano. Usa Aceptar en la ficha del caso.']);
    }
    if ((int)$report['user_id'] === (int)$user['id']) {
        out(400, ['error' => 'No puedes confirmar tu propio reporte.']);
    }
    if ($report['status'] === 'verificado') {
        out(400, ['error' => 'El reporte ya está verificado.']);
    }
    $stmt = $db->prepare('INSERT OR IGNORE INTO report_confirmations (report_id, user_id, created_at) VALUES (?, ?, ?)');
    $stmt->execute([$id, (int)$user['id'], date('c')]);
    $stmt = $db->prepare('SELECT COUNT(*) FROM report_confirmations WHERE report_id = ?');
    $stmt->execute([$id]);
    $count = (int)$stmt->fetchColumn();
    if ($count >= 2 && $report['status'] !== 'verificado') {
        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE reports SET status = \'verificado\', reason = \'Validado por la comunidad.\' WHERE id = ?');
        $stmt->execute([$id]);
        create_alert_from_accepted_report($db, $report, $user, 'validado por la comunidad');
        $db->commit();
        notify($db, 'Reporte ' . $id . ' validado por la comunidad');
        audit($db, $user, 'validacion', 'Reporte ' . $id . ' confirmado por comunidad');
    } else {
        audit($db, $user, 'confirmacion', 'Confirmó el reporte ' . $id);
    }
    out(200, ['confirmations' => $count]);
}

if (preg_match('#^reports/([^/]+)$#', $route, $m) && $method === 'PATCH') {
    $user = require_admin($db);
    $id = urldecode($m[1]);
    $body = body_json();
    $stmt = $db->prepare('SELECT * FROM reports WHERE id = ?');
    $stmt->execute([$id]);
    $reportRow = $stmt->fetch();
    if (!$reportRow) {
        out(404, ['error' => 'Reporte no encontrado.']);
    }
    $sets = []; $params = []; $changes = [];
    $acceptReport = false;
    if (array_key_exists('status', $body)) {
        $status = (string)$body['status'];
        if (!in_array($status, ['verificado', 'rechazado', 'pendiente'], true)) {
            out(400, ['error' => 'Estado inválido.']);
        }
        $sets[] = 'status = ?'; $params[] = $status;
        $sets[] = 'reason = ?';
        $params[] = $status === 'verificado' ? 'Verificado manualmente por admin.'
            : ($status === 'rechazado' ? 'Rechazado manualmente por admin.' : 'Pendiente de revisión por administración.');
        $changes[] = 'estado → ' . $status;
        if ($status === 'verificado' && $reportRow['status'] !== 'verificado') $acceptReport = true;
    }
    if (array_key_exists('assignee', $body)) {
        $a = trim((string)($body['assignee'] ?? ''));
        if (mb_strlen($a) > 80) { out(400, ['error' => 'Responsable demasiado largo.']); }
        $sets[] = 'assignee = ?'; $params[] = $a === '' ? null : $a;
        $changes[] = 'responsable: ' . ($a === '' ? 'sin asignar' : $a);
    }
    if (array_key_exists('dueDate', $body)) {
        $d = trim((string)($body['dueDate'] ?? ''));
        if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { out(400, ['error' => 'Fecha límite inválida (AAAA-MM-DD).']); }
        $sets[] = 'due_date = ?'; $params[] = $d === '' ? null : $d;
        $changes[] = 'plazo: ' . ($d === '' ? 'sin plazo' : $d);
    }
    if (array_key_exists('duplicateOf', $body)) {
        $dup = trim((string)($body['duplicateOf'] ?? ''));
        if ($dup !== '') {
            if ($dup === $id) { out(400, ['error' => 'Un reporte no puede ser duplicado de sí mismo.']); }
            $stmt = $db->prepare('SELECT id FROM reports WHERE id = ?');
            $stmt->execute([$dup]);
            if (!$stmt->fetch()) { out(400, ['error' => 'Reporte principal no encontrado.']); }
        }
        $sets[] = 'duplicate_of = ?'; $params[] = $dup === '' ? null : $dup;
        $changes[] = 'duplicado de: ' . ($dup === '' ? 'ninguno' : $dup);
    }
    if (!$sets) { out(400, ['error' => 'Sin cambios.']); }
    $params[] = $id;
    $createdAlertId = null;
    $db->beginTransaction();
    $db->prepare('UPDATE reports SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    if ($acceptReport) {
        $createdAlertId = create_alert_from_accepted_report($db, $reportRow, $user, 'aceptado por admin');
        $changes[] = 'alerta creada: ' . $createdAlertId;
    }
    $db->commit();
    notify($db, 'Reporte ' . $id . ' actualizado por administración');
    audit($db, $user, 'moderacion', 'Reporte ' . $id . ': ' . implode('; ', $changes));
    out(200, ['ok' => true]);
}

if (preg_match('#^alerts/([^/]+)$#', $route, $m) && $method === 'PATCH') {
    $user = require_admin($db);
    $id = urldecode($m[1]);
    $body = body_json();
    $stmt = $db->prepare('SELECT id FROM alerts WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        out(404, ['error' => 'Alerta no encontrada.']);
    }
    $sets = []; $params = []; $changes = [];
    if (array_key_exists('status', $body)) {
        $status = (string)$body['status'];
        if (!in_array($status, ['pendiente', 'en_revision', 'resuelta', 'falsa_alarma'], true)) {
            out(400, ['error' => 'Estado de alerta inválido.']);
        }
        $sets[] = 'status = ?'; $params[] = $status;
        $changes[] = 'estado → ' . $status;
    }
    if (array_key_exists('assignee', $body)) {
        $a = trim((string)($body['assignee'] ?? ''));
        if (mb_strlen($a) > 80) { out(400, ['error' => 'Responsable demasiado largo.']); }
        $sets[] = 'assignee = ?'; $params[] = $a === '' ? null : $a;
        $changes[] = 'responsable: ' . ($a === '' ? 'sin asignar' : $a);
    }
    if (array_key_exists('dueDate', $body)) {
        $d = trim((string)($body['dueDate'] ?? ''));
        if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { out(400, ['error' => 'Fecha límite inválida (AAAA-MM-DD).']); }
        $sets[] = 'due_date = ?'; $params[] = $d === '' ? null : $d;
        $changes[] = 'plazo: ' . ($d === '' ? 'sin plazo' : $d);
    }
    if (!$sets) { out(400, ['error' => 'Sin cambios.']); }
    $params[] = $id;
    $db->prepare('UPDATE alerts SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    audit($db, $user, 'alerta', 'Alerta ' . $id . ': ' . implode('; ', $changes));
    out(200, ['ok' => true]);
}

if (preg_match('#^reports/([^/]+)/notes$#', $route, $m) && $method === 'POST') {
    $user = require_admin($db);
    add_case_note($db, $user, 'report', urldecode($m[1]), body_json());
}

if (preg_match('#^alerts/([^/]+)/notes$#', $route, $m) && $method === 'POST') {
    $user = require_admin($db);
    add_case_note($db, $user, 'alert', urldecode($m[1]), body_json());
}

if (preg_match('#^admin/users/(\d+)$#', $route, $m) && $method === 'PATCH') {
    $user = require_admin($db);
    $targetId = (int)$m[1];
    if ($targetId === (int)$user['id']) { out(400, ['error' => 'No puedes suspender tu propia cuenta.']); }
    $body = body_json();
    if (!array_key_exists('suspended', $body)) { out(400, ['error' => 'Falta el campo suspended.']); }
    $suspended = ($body['suspended'] === true || $body['suspended'] === 1 || $body['suspended'] === '1') ? 1 : 0;
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) { out(404, ['error' => 'Usuario no encontrado.']); }
    if ($target['role'] === 'admin') { out(400, ['error' => 'No se puede suspender a un administrador.']); }
    $db->prepare('UPDATE users SET suspended = ? WHERE id = ?')->execute([$suspended, $targetId]);
    audit($db, $user, 'usuario', 'Usuario ' . $target['username'] . ($suspended ? ' suspendido' : ' reactivado'));
    out(200, ['ok' => true]);
}

if (preg_match('#^admin/redemptions/(\d+)$#', $route, $m) && $method === 'PATCH') {
    $user = require_admin($db);
    $rid = (int)$m[1];
    $body = body_json();
    $status = (string)($body['status'] ?? '');
    if (!in_array($status, ['entregado', 'cancelado'], true)) { out(400, ['error' => 'Estado de canje inválido.']); }
    $stmt = $db->prepare('SELECT * FROM redemptions WHERE id = ?');
    $stmt->execute([$rid]);
    $red = $stmt->fetch();
    if (!$red) { out(404, ['error' => 'Canje no encontrado.']); }
    if ($red['status'] === 'cancelado' && $status === 'entregado') { out(400, ['error' => 'Un canje cancelado no se puede entregar.']); }
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE redemptions SET status = ?, resolved_at = ?, resolved_by = ? WHERE id = ?')
            ->execute([$status, date('c'), $user['username'], $rid]);
        if ($status === 'cancelado' && $red['status'] !== 'cancelado' && $red['user_id'] !== null) {
            $db->prepare('UPDATE users SET points = points + ? WHERE id = ?')->execute([(int)$red['cost'], (int)$red['user_id']]);
        }
        audit($db, $user, 'canje', 'Canje #' . $rid . ' (' . $red['reward_name'] . ') → ' . $status);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    out(200, ['ok' => true]);
}

if (preg_match('#^admin/password-requests/(\d+)/reset$#', $route, $m) && $method === 'POST') {
    $user = require_admin($db);
    $pid = (int)$m[1];
    $body = body_json();
    $password = (string)($body['password'] ?? '');
    if (strlen($password) < 6 || strlen($password) > 128) { out(400, ['error' => 'La contraseña temporal debe tener entre 6 y 128 caracteres.']); }
    $stmt = $db->prepare('SELECT * FROM password_requests WHERE id = ?');
    $stmt->execute([$pid]);
    $req = $stmt->fetch();
    if (!$req) { out(404, ['error' => 'Solicitud no encontrada.']); }
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$req['user_id']]);
        $db->prepare("UPDATE password_requests SET status = 'atendida', resolved_at = ?, resolved_by = ? WHERE id = ?")
            ->execute([date('c'), $user['username'], $pid]);
        audit($db, $user, 'recuperacion', 'Contraseña restablecida para solicitud #' . $pid);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    out(200, ['ok' => true]);
}

if ($route === 'admin/backup' && $method === 'GET') {
    $user = require_admin($db);
    $data = ['exportedAt' => date('c'), 'exportedBy' => $user['username']];
    foreach (['users', 'alerts', 'analysis_runs', 'reports', 'report_confirmations', 'notifications', 'audit', 'case_notes', 'redemptions', 'password_requests'] as $tbl) {
        $rows = $db->query("SELECT * FROM $tbl")->fetchAll();
        foreach ($rows as &$row) {
            unset($row['password_hash']);
            if (!empty($row['photo'])) { $row['photo'] = '[foto omitida en la copia; está en la ficha del reporte]'; }
        }
        unset($row);
        $data[$tbl] = $rows;
    }
    out(200, $data);
}

if ($route === 'rewards/redeem' && $method === 'POST') {
    $user = require_user($db);
    $body = body_json();
    $reward = null;
    foreach (REWARDS as $r) {
        if ($r['id'] === ($body['reward'] ?? '')) {
            $reward = $r;
            break;
        }
    }
    if (!$reward) {
        out(400, ['error' => 'Recompensa inválida.']);
    }
    if ((int)$user['points'] < $reward['cost']) {
        out(400, ['error' => 'No tienes suficientes puntos.']);
    }
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('UPDATE users SET points = points - ? WHERE id = ?');
        $stmt->execute([$reward['cost'], (int)$user['id']]);
        $stmt = $db->prepare('INSERT INTO redemptions (user_id, username, reward_id, reward_name, cost, status, created_at) VALUES (?, ?, ?, ?, ?, \'pendiente\', ?)');
        $stmt->execute([(int)$user['id'], $user['username'], $reward['id'], $reward['name'], $reward['cost'], date('c')]);
        $redemptionId = (int)$db->lastInsertId();
        audit($db, $user, 'canje', 'Canjeó ' . $reward['name']);
        notify($db, $user['username'] . ' canjeó: ' . $reward['name']);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    out(200, ['ok' => true, 'points' => (int)$user['points'] - $reward['cost'], 'redemptionId' => $redemptionId]);
}


out(404, ['error' => 'Ruta no encontrada.']);
