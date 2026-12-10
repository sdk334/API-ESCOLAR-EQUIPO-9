<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('crear_usuario');
// api/create_user.php
// Endpoint para crear nuevos usuarios

header('Content-Type: application/json');
require_once 'manejador_bd.php';

// Permitir solicitudes CORS

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Leer datos de entrada
    $entrada = json_decode(file_get_contents('php://input'), true);

    if (($schoolhubRecurso ?? null) === '/api/v1/alumnos' && is_array($entrada)) {
        $entrada['role'] = 'alumno';
    }

    // Validación básica de campos requeridos
    if (!isset($entrada['username']) || !isset($entrada['password']) || !isset($entrada['role']) || !isset($entrada['name'])) {
        echo json_encode(['success' => false, 'error' => 'Datos incompletos']);
        exit;
    }


if (!contrasenaValida($entrada['password']) ||
        !in_array($entrada['role'], ['admin', 'docente', 'alumno', 'tutor'], true) ||
        !is_string($entrada['username']) || !is_string($entrada['name'])) {
        responder(400, 'Datos de usuario o contraseña inválidos');
    }
    unset($entrada['resetToken'], $entrada['resetTokenExpires'], $entrada['failedAttempts'], $entrada['lockoutUntil']);

    // Crear instancia de la base de datos
    $bd = new BD();
    $datos = $bd->obtenerDatos();
    $usuarios = &$datos['users'];

    // Verificar que el usuario no exista ya
    foreach ($usuarios as $usuario) {
        if ($usuario['username'] === $entrada['username']) {
            echo json_encode(['success' => false, 'error' => 'El nombre de usuario ya existe']);
            exit;
        }
        // RN-4: Verificar unicidad de boleta/ID
        if (isset($entrada['id']) && isset($usuario['id']) && $usuario['id'] === $entrada['id']) {
            echo json_encode(['success' => false, 'error' => 'El número de boleta/cuenta ya está registrado']);
            exit;
        }
        // Verificar correo electrónico único
        if (isset($entrada['email']) && isset($usuario['email']) && $usuario['email'] === $entrada['email']) {
            echo json_encode(['success' => false, 'error' => 'El correo electrónico ya está registrado']);
            exit;
        }
    }

    // Asignar ID único si no viene en la entrada
    $entrada['id'] = $entrada['id'] ?? uniqid('USR');
    $entrada['status'] = 'active'; // Estado activo por defecto

    $entrada['password'] = password_hash($entrada['password'], PASSWORD_ARGON2ID);

    // Agregar nuevo usuario al arreglo
    $usuarios[] = $entrada;

    // Guardar en la base de datos
    if ($bd->guardarDatos($datos)) {
        if (($schoolhubRecurso ?? null) === '/api/v1/alumnos') {
            http_response_code(201);
        }
        echo json_encode(['success' => true, 'user' => usuarioPublico($entrada)]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Error al guardar en la base de datos']);
    }

} else {
    echo json_encode(['success' => false, 'error' => 'Método no permitido']);
}
?>
