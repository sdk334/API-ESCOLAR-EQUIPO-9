<?php

$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($ruta === '/' || $ruta === '/index.html' ||
    preg_match('~^/(?:js|css)/[a-zA-Z0-9_.-]+\.(?:js|css)$~D', $ruta)) {
    return false;
}
if ($ruta === '/openapi.json') {
    header('Content-Type: application/json');
    readfile(__DIR__ . '/../../docs/openapi.json');
    return;
}
if (str_starts_with($ruta, '/api/v1/')) {
    require __DIR__ . '/router.php';
    return;
}
if (preg_match('~^/api/([a-z_]+)\.php$~D', $ruta, $partes) &&
    !in_array($partes[1], ['sesion', 'acceso', 'manejador_bd', 'firestore_sesiones'], true)) {
    return false;
}
http_response_code(404);
echo 'Ruta no encontrada';

