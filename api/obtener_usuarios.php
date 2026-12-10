<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('obtener_usuarios');
// api/get_users.php
// Endpoint para obtener la lista de usuarios

header('Content-Type: application/json');
require_once 'manejador_bd.php';

// Permitir solicitudes CORS

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Crear instancia de la base de datos y retornar usuarios
    $bd = new BD();

$datos = $bd->obtenerDatos();
    $usuarios = [];
    $ids = $actor['role'] === 'admin' ? [] : estudiantesVisibles($actor, $datos);
    foreach ($datos['users'] as $usuario) {
        if ($actor['role'] === 'admin' || $usuario['id'] === $actor['id']) {
            $usuarios[] = usuarioPublico($usuario);
        } elseif ($usuario['role'] === 'docente' || in_array($usuario['id'], $ids, true)) {
            $usuarios[] = array_intersect_key($usuario, array_flip([
                'id', 'name', 'username', 'role', 'level', 'group', 'status', 'specialty',
            ]));
        }
    }
    if (($schoolhubRecurso ?? null) === '/api/v1/alumnos') {
        $usuarios = array_values(array_filter($usuarios, static fn($usuario) => $usuario['role'] === 'alumno'));
    }
    echo json_encode($usuarios);
} else {
    // Método no soportado, retornar arreglo vacío
    echo json_encode([]);
}
?>
