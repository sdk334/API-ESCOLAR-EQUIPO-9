<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('obtener_configuracion');
// Obtener configuración del sistema
header('Content-Type: application/json');

require_once 'manejador_bd.php';

$bd = new BD();
$datos = $bd->obtenerDatos();

// Retornar la configuración de settings
$settings = $datos['settings'] ?? ['enrollmentPeriod' => 'active'];
echo json_encode($settings);
