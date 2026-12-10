<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('sesion_actual');

require_once __DIR__ . '/sesion.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'logout') {
    idSesion('cerrar');
    cookieSesion('', time() - 3600);
    echo json_encode(['success' => true]);
    exit;
}

$usuario = usuarioSesion($_SERVER['REQUEST_METHOD'] === 'POST' ? 'renovar' : 'leer');
echo json_encode(['success' => true, 'user' => $usuario]);

