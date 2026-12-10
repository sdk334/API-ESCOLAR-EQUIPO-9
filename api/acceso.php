<?php

require_once __DIR__ . '/sesion.php';

function datosEntrada()
{
    return json_decode(file_get_contents('php://input'), true);
}

function estudiantesVisibles(array $actor, array $datos)
{
    if ($actor['role'] === 'alumno') {
        return [$actor['id']];
    }
    if ($actor['role'] === 'tutor') {
        return $actor['students'] ?? [];
    }
    $ids = [];
    foreach ($datos['groups'] ?? [] as $grupo) {
        if (($grupo['teacherId'] ?? '') === $actor['id']) {
            array_push($ids, ...($grupo['studentIds'] ?? []));
        }
    }
    return $ids;
}

function registrosVisibles(array $registros, array $actor, array $datos)
{
    if ($actor['role'] === 'admin') {
        return $registros;
    }
    $ids = estudiantesVisibles($actor, $datos);
    return array_values(array_filter($registros, static function ($fila) use ($ids) {
        return in_array($fila['studentId'] ?? null, $ids, true);
    }));
}

function exigir($condicion)
{
    if (!$condicion) {
        responder(403, 'No tienes permiso para esta operación');
    }
}

function autorizar($endpoint)
{
    header('Cache-Control: no-store');
    $metodo = $_SERVER['REQUEST_METHOD'];
    if ($metodo === 'POST' && !is_array(datosEntrada())) {
        responder(400, 'Cuerpo JSON inválido');
    }
    if (!in_array($metodo, ['GET', 'POST'], true)) {
        responder(405, 'Método no permitido');
    }
    if ($metodo === 'POST' && strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        responder(415, 'Envía una solicitud application/json');
    }
    if (in_array($endpoint, ['iniciar_sesion', 'sesion_actual', 'recuperar_contrasena'], true)) {
        return;
    }

    $actor = usuarioSesion();
    if ($actor['role'] === 'admin') {
        return $actor;
    }

    if ($metodo === 'GET') {
        exigir(!in_array($endpoint, ['mantenimiento', 'crear_usuario', 'actualizar_usuario',
            'preferencias_docentes', 'asignar_materias'], true) ||
            (in_array($actor['role'], ['docente'], true) && in_array($endpoint,
                ['preferencias_docentes', 'asignar_materias'], true)));
        return $actor;
    }

    $entrada = datosEntrada();
    $accion = is_array($entrada) ? ($entrada['action'] ?? '') : '';
    $id = $actor['id'];
    if ($endpoint === 'notificaciones') {
        exigir($accion === 'markRead' || ($accion === 'markAllRead' && ($entrada['userId'] ?? '') === $id));
        return $actor;
    }

    if ($actor['role'] === 'alumno') {
        $permitida = match ($endpoint) {
            'actualizar_perfil' => ($entrada['userId'] ?? '') === $id,
            'inscripciones' => ($accion === 'enroll' && ($entrada['studentId'] ?? '') === $id) ||
                $accion === 'drop',
            'solicitudes_justificacion' => in_array($accion, ['', 'create'], true) &&
                ($entrada['studentId'] ?? '') === $id,
            'talleres' => $accion === 'verify',
            default => false,
        };
        exigir($permitida);
        return $actor;
    }

    exigir($actor['role'] === 'docente');
    if ($endpoint === 'preferencias_docentes') {
        exigir($accion === 'save' && ($entrada['teacherId'] ?? '') === $id);
        return $actor;
    }
    $datos = (new BD())->obtenerDatos();
    $ids = estudiantesVisibles($actor, $datos);
    if ($endpoint === 'guardar_calificaciones') {
        exigir(is_array($entrada) && array_is_list($entrada));
        foreach ($entrada as $fila) {
            exigir(in_array($fila['studentId'] ?? '', $ids, true));
        }
    } elseif ($endpoint === 'asistencias') {
        exigir(in_array($accion, ['register', 'updateSingle', 'getStats'], true));
        $grupoId = $entrada['groupId'] ?? '';
        $grupo = null;
        foreach ($datos['groups'] ?? [] as $candidato) {
            if ($candidato['id'] === $grupoId && ($candidato['teacherId'] ?? '') === $id) {
                $grupo = $candidato;
                break;
            }
        }
        exigir($grupo !== null);
        foreach ($entrada['records'] ?? [$entrada] as $fila) {
            exigir(($accion === 'getStats' && empty($fila['studentId'])) ||
                in_array($fila['studentId'] ?? '', $grupo['studentIds'] ?? [], true));
        }
    } elseif ($endpoint === 'incidencias') {
        exigir($accion === 'create' && in_array($entrada['studentId'] ?? '', $ids, true));
    } else {
        exigir(false);
    }
    return $actor;
}

