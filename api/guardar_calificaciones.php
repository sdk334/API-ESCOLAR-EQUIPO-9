<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('guardar_calificaciones');
// api/save_grades.php
// Endpoint para guardar calificaciones

header('Content-Type: application/json');
require_once 'manejador_bd.php';

// Permitir solicitudes CORS

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Leer datos de entrada
    $entrada = json_decode(file_get_contents('php://input'), true);

    // Validar que sea un arreglo válido
    if (!is_array($entrada)) {
        echo json_encode(['success' => false, 'error' => 'Formato de datos inválido']);
        exit;
    }

    // Crear instancia de la base de datos
    $bd = new BD();
    $datos = $bd->obtenerDatos();

    // Asegurar que existe el arreglo de calificaciones
    if (!isset($datos['grades'])) {
        $datos['grades'] = [];
    }

    $calificaciones = &$datos['grades'];

    // Procesar cada calificación nueva
    foreach ($entrada as $nuevaCalificacion) {
        if (!is_array($nuevaCalificacion) || !is_string($nuevaCalificacion['studentId'] ?? null) ||
            !is_string($nuevaCalificacion['subject'] ?? null) || $nuevaCalificacion['subject'] === '') {
            responder(400, 'Cada calificación requiere alumno y materia');
        }
        foreach (['p1', 'p2', 'p3', 'average'] as $campo) {
            $nota = $nuevaCalificacion[$campo] ?? null;
            if ($nota !== null && $nota !== '' && (!is_numeric($nota) || $nota < 0 || $nota > 10)) {
                responder(400, 'Cada calificación debe estar entre 0 y 10');
            }
            $nuevaCalificacion[$campo] = $nota;
        }
        $encontrada = false;

        // Buscar si ya existe un registro para este estudiante y materia
        foreach ($calificaciones as &$calificacionExistente) {
            if (
                $calificacionExistente['studentId'] === $nuevaCalificacion['studentId'] &&
                $calificacionExistente['subject'] === $nuevaCalificacion['subject']
            ) {
                // Actualizar calificación existente
                $calificacionExistente['p1'] = $nuevaCalificacion['p1'];
                $calificacionExistente['p2'] = $nuevaCalificacion['p2'];
                $calificacionExistente['p3'] = $nuevaCalificacion['p3'];
                $calificacionExistente['average'] = $nuevaCalificacion['average'];
                $encontrada = true;
                break;
            }
        }

        unset($calificacionExistente);
        // Si no se encontró, agregar como nueva
        if (!$encontrada) {
            $calificaciones[] = $nuevaCalificacion;
        }
    }

    // Guardar en la base de datos
    if ($bd->guardarDatos($datos)) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Error al guardar en base de datos']);
    }

} else {
    echo json_encode(['success' => false, 'error' => 'Método no permitido']);
}
?>
