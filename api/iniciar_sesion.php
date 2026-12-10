<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('iniciar_sesion');

require_once __DIR__ . '/sesion.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, 'Método no permitido');
}
$entrada = json_decode(file_get_contents('php://input'), true);
$nombre = $entrada['username'] ?? null;
$contrasena = $entrada['password'] ?? null;
if (!is_string($nombre) || !is_string($contrasena) || $nombre === '' ||
    strlen($nombre) > 254 || strlen($contrasena) > 256 || str_contains($contrasena, chr(0))) {
    responder(400, 'Credenciales inválidas');
}

$bd = new BD();
$datos = $bd->obtenerDatos();
foreach ($datos['users'] as &$usuario) {
    if ($usuario['username'] !== $nombre && ($usuario['email'] ?? null) !== $nombre) {
        continue;
    }
    $ahora = time();
    if (($usuario['lockoutUntil'] ?? 0) > $ahora) {
        responder(429, 'Cuenta bloqueada temporalmente');
    }
    $almacenada = $usuario['password'];
    $legado = !BD::distribuida() && !password_get_info($almacenada)['algo'];
    $valida = $legado ? hash_equals($almacenada, $contrasena) : password_verify($contrasena, $almacenada);
    if (!$valida || $usuario['status'] !== 'active') {
        $intentos = ($usuario['lockoutUntil'] ?? 0) > 0 ? 1 : ($usuario['failedAttempts'] ?? 0) + 1;
        $usuario['failedAttempts'] = $intentos;
        $usuario['lockoutUntil'] = $intentos >= 3 ? $ahora + 180 : 0;
        $bd->guardarDatos($datos);
        responder(401, 'Credenciales inválidas');
    }
    if ($legado || password_needs_rehash($almacenada, PASSWORD_ARGON2ID)) {
        $usuario['password'] = password_hash($contrasena, PASSWORD_ARGON2ID);
    }
    $usuario['failedAttempts'] = 0;
    $usuario['lockoutUntil'] = 0;
    $bd->guardarDatos($datos);
    iniciarSesionServidor($usuario['id']);
    echo json_encode(['success' => true, 'user' => usuarioPublico($usuario)]);
    exit;
}
responder(401, 'Credenciales inválidas');
