<?php

$inicio = hrtime(true);
$dominio = getenv('APP_DOMAIN') ?: 'all';
$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$endpoints = [
    'identidad' => ['iniciar_sesion', 'sesion_actual', 'recuperar_contrasena', 'obtener_usuarios',
        'crear_usuario', 'actualizar_usuario', 'actualizar_perfil'],
    'catalogo' => ['grupos', 'materias', 'horarios', 'talleres', 'asignar_materias',
        'preferencias_docentes', 'calendario', 'obtener_configuracion', 'alternar_inscripcion'],
    'expedientes' => ['obtener_calificaciones', 'guardar_calificaciones', 'asistencias',
        'faltas', 'incidencias', 'inscripciones', 'solicitudes_justificacion'],
    'operaciones' => ['mantenimiento', 'notificaciones'],
];

register_shutdown_function(static function () use ($inicio, $dominio, $ruta) {
    error_log(json_encode([
        'service' => $dominio,
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => $ruta,
        'status' => http_response_code(),
        'duration_ms' => round((hrtime(true) - $inicio) / 1e6, 2),
    ], JSON_UNESCAPED_SLASHES));
});

define('SCHOOLHUB_API_DIR', is_dir(__DIR__ . '/api') ? __DIR__ . '/api' : __DIR__ . '/../../api');
require_once SCHOOLHUB_API_DIR . '/acceso.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-SchoolHub-Service: ' . $dominio);
header('X-SchoolHub-Instance: ' . gethostname());

try {
    if ($ruta === '/healthz' || $ruta === '/readyz') {
        if ($ruta === '/readyz') {
            BD::comprobarPostgreSQL();
        }
        echo json_encode(['status' => 'ok', 'service' => $dominio]);
        return;
    }

    $metodo = $_SERVER['REQUEST_METHOD'];
    $recursos = [
        '/api/v1/alumnos' => ['GET' => 'obtener_usuarios', 'POST' => 'crear_usuario'],
        '/api/v1/grupos' => ['GET' => 'grupos', 'POST' => 'grupos'],
        '/api/v1/calificaciones' => ['GET' => 'obtener_calificaciones', 'PUT' => 'guardar_calificaciones'],
    ];
    $schoolhubRecurso = isset($recursos[$ruta]) ? $ruta : null;
    if ($schoolhubRecurso !== null) {
        $endpoint = $recursos[$ruta][$metodo] ?? null;
        if ($endpoint === null) {
            header('Allow: ' . implode(', ', array_keys($recursos[$ruta])));
            responder(405, 'Método no permitido');
        }
        if ($metodo === 'PUT') {
            $_SERVER['REQUEST_METHOD'] = 'POST';
        }
        $ruta = '/api/' . $endpoint . '.php';
    }

    if (!preg_match('~^/api/([a-z_]+)\.php$~D', $ruta, $partes) ||
        !in_array($partes[1], $dominio === 'all' ? array_merge(...array_values($endpoints)) : ($endpoints[$dominio] ?? []), true)) {
        responder(404, 'Ruta de API no encontrada');
    }
    require SCHOOLHUB_API_DIR . '/' . $partes[1] . '.php';
} catch (PDOException $error) {
    error_log(json_encode(['service' => $dominio, 'event' => 'database_error', 'sqlstate' => $error->getCode()]));
    responder(503, 'Almacenamiento temporalmente indisponible');
} catch (Throwable $error) {
    error_log(json_encode(['service' => $dominio, 'event' => 'app_error', 'type' => get_class($error),
        'file' => basename($error->getFile()), 'line' => $error->getLine()]));
    responder(500, 'Error interno');
}

