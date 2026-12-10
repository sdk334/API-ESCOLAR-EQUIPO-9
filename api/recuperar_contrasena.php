<?php

require_once __DIR__ . '/acceso.php';
autorizar('recuperar_contrasena');
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, 'Método no permitido');
}
$entrada = datosEntrada();
$accion = $entrada['action'] ?? '';

if ($accion === 'request') {
    // Mesa escolar: la persona administradora verifica la identidad y entrega el código por un canal privado.
    exigir(usuarioSesion()['role'] === 'admin');
}

$bd = new BD();
$datos = $bd->obtenerDatos();

if ($accion === 'request') {
    foreach ($datos['users'] as &$usuario) {
        if (($usuario['email'] ?? '') === ($entrada['email'] ?? null)) {
            $token = bin2hex(random_bytes(32));
            $usuario['resetToken'] = hash('sha256', $token);
            $usuario['resetTokenExpires'] = time() + 900;
            $bd->guardarDatos($datos);
            echo json_encode(['success' => true, 'token' => $token, 'expiresInSeconds' => 900]);
            exit;
        }
    }
    responder(404, 'No se encontró la cuenta');
}

$token = $entrada['token'] ?? '';
if (!in_array($accion, ['validate', 'reset'], true) ||
    !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
    responder(400, 'Código de recuperación inválido');
}
foreach ($datos['users'] as &$usuario) {
    if (!hash_equals($usuario['resetToken'] ?? '', hash('sha256', $token)) ||
        (int) ($usuario['resetTokenExpires'] ?? 0) <= time()) {
        continue;
    }
    if ($accion === 'reset') {
        $nueva = $entrada['newPassword'] ?? '';
        if (!contrasenaValida($nueva)) {
            responder(400, 'Usa 9 a 256 caracteres con mayúscula, minúscula, número y símbolo');
        }
        $usuario['password'] = password_hash($nueva, PASSWORD_ARGON2ID);
        unset($usuario['resetToken'], $usuario['resetTokenExpires']);
        $usuario['failedAttempts'] = 0;
        $usuario['lockoutUntil'] = 0;
        if (getenv('FIRESTORE_PROJECT')) {
            FirestoreSesiones::revocar($usuario['id']);
        } elseif (BD::distribuida()) {
            $delete = BD::conexion()->prepare('DELETE FROM schoolhub.sessions WHERE user_id = :id');
            $delete->execute(['id' => $usuario['id']]);
        }
        $bd->guardarDatos($datos);
    }
    echo json_encode(['success' => true, 'valid' => true]);
    exit;
}
responder(400, 'Código de recuperación inválido o vencido');
