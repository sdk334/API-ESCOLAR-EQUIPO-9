<?php

require_once __DIR__ . '/manejador_bd.php';
require_once __DIR__ . '/firestore_sesiones.php';

const COOKIE_SESION = 'schoolhub_sid';
const INACTIVIDAD_SEGUNDOS = 300;

function responder($codigo, $error)
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

function cookieSesion($valor, $expira = 0)
{
    setcookie(COOKIE_SESION, $valor, [
        'expires' => $expira,
        'path' => '/',
        'secure' => getenv('APP_SECURE_COOKIE') === '1' || ($_SERVER['HTTPS'] ?? '') === 'on',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function iniciarSesionServidor($id)
{
    if (!BD::distribuida()) {
        session_name(COOKIE_SESION);
        session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
        ini_set('session.use_strict_mode', '1');
        session_start();
        session_regenerate_id(true);
        $_SESSION = ['id' => $id, 'seen' => time()];
        session_write_close();
        return;
    }
    if (getenv('FIRESTORE_PROJECT')) {
        cookieSesion(FirestoreSesiones::crear($id));
        return;
    }
    $token = bin2hex(random_bytes(32));
    $sql = BD::conexion()->prepare(
        "INSERT INTO schoolhub.sessions (user_id, digest, expires_at)
         VALUES (:id, :digest, now() + interval '5 minutes')
         ON CONFLICT (user_id) DO UPDATE SET digest = EXCLUDED.digest, expires_at = EXCLUDED.expires_at"
    );
    $sql->execute(['id' => $id, 'digest' => hash('sha256', $token)]);
    cookieSesion($token);
}

function idSesion($accion = 'leer')
{
    $token = $_COOKIE[COOKIE_SESION] ?? '';
    if (!BD::distribuida()) {
        if ($token === '') {
            return null;
        }
        session_name(COOKIE_SESION);
        ini_set('session.use_strict_mode', '1');
        session_start();
        $id = (time() - ($_SESSION['seen'] ?? 0)) < INACTIVIDAD_SEGUNDOS ? ($_SESSION['id'] ?? null) : null;
        if ($accion === 'cerrar' || $id === null) {
            $_SESSION = [];
            session_destroy();
        } else {
            if ($accion === 'renovar') {
                $_SESSION['seen'] = time();
            }
            session_write_close();
        }
        return $id;
    }
    if (getenv('FIRESTORE_PROJECT')) {
        return FirestoreSesiones::comprobar($token, $accion);
    }
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    $sql = [
        'leer' => 'SELECT user_id FROM schoolhub.sessions WHERE digest = :digest AND expires_at > now()',
        'renovar' => "UPDATE schoolhub.sessions SET expires_at = now() + interval '5 minutes'
                      WHERE digest = :digest AND expires_at > now() RETURNING user_id",
        'cerrar' => 'DELETE FROM schoolhub.sessions WHERE digest = :digest RETURNING user_id',
    ];
    $sentencia = BD::conexion()->prepare($sql[$accion]);
    $sentencia->execute(['digest' => hash('sha256', $token)]);
    return $sentencia->fetchColumn() ?: null;
}

function usuarioPublico(array $usuario)
{
    unset($usuario['password'], $usuario['resetToken'], $usuario['resetTokenExpires'],
        $usuario['failedAttempts'], $usuario['lockoutUntil']);
    return $usuario;
}

function usuarioSesion($accion = 'leer')
{
    $id = idSesion($accion);
    if ($id !== null) {
        foreach ((new BD())->obtenerUsuarios() as $usuario) {
            if ($usuario['id'] === $id && $usuario['status'] === 'active') {
                return usuarioPublico($usuario);
            }
        }
    }
    responder(401, 'Inicia sesión');
}


function contrasenaValida($valor)
{
    return is_string($valor) && strlen($valor) >= 9 && strlen($valor) <= 256 &&
        !str_contains($valor, chr(0)) && preg_match('/[a-z]/', $valor) &&
        preg_match('/[A-Z]/', $valor) && preg_match('/[0-9]/', $valor) &&
        preg_match('/[^[:alnum:][:space:]]/', $valor);
}
