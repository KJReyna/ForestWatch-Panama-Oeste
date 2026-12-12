<?php
// Solo para probar con el servidor integrado de PHP:
// php -S 127.0.0.1:8010 -t xampp/forestwatch xampp/forestwatch/router.php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if (preg_match('#^/api/(.*)$#', $uri, $m)) {
    $_GET['route'] = $m[1];
    require __DIR__ . '/api/index.php';
    return true;
}
return false;
