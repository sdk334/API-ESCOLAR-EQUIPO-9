<?php

require_once __DIR__ . '/acceso.php';
$actor = autorizar('mantenimiento');
/**
 * API: Mantenimiento del Sistema (RN-1 Admin)
 * Panel de logs, estado de servicios y alertas
 */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$dbPath = __DIR__ . '/../data/database.json';
$logPath = (getenv('APP_BACKUP_DIR') ?: sys_get_temp_dir()) . '/schoolhub-debug.log';

function leerBD()
{
    return (new BD())->obtenerDatos();
}

function guardarBD($data)
{
    (new BD())->guardarDatos($data);
}

function agregarLog($type, $message, $details = null)
{
    global $dbPath;
    $db = leerBD();

    if (!isset($db['systemLogs'])) {
        $db['systemLogs'] = [];
    }

    $log = [
        'id' => 'LOG' . uniqid(),
        'type' => $type, // info, warning, error, security
        'message' => $message,
        'details' => $details,
        'timestamp' => date('Y-m-d H:i:s'),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
    ];

    // Mantener solo los últimos 500 logs
    array_unshift($db['systemLogs'], $log);
    if (count($db['systemLogs']) > 500) {
        $db['systemLogs'] = array_slice($db['systemLogs'], 0, 500);
    }

    guardarBD($db);
    return $log;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET' && ($_GET['action'] ?? '') === 'health') {
    $usaPostgreSQL = BD::distribuida();
    $database = false;
    if ($usaPostgreSQL) {
        try {
            BD::comprobarPostgreSQL();
            $database = true;
        } catch (PDOException $error) {
            error_log('Health Check de PostgreSQL falló (SQLSTATE ' . $error->getCode() . ')');
        }
    } else {
        $database = is_file($dbPath) && is_readable($dbPath) && is_writable($dbPath);
    }

    $checks = [
        'database' => $database,
        'backupDir' => is_writable(dirname($logPath)),
        'php' => version_compare(PHP_VERSION, '7.0.0', '>='),
        'json' => function_exists('json_encode')
    ];
    echo json_encode([
        'success' => true,
        'healthy' => !in_array(false, $checks, true),
        'databaseEngine' => $usaPostgreSQL ? 'PostgreSQL' : 'JSON local',
        'checks' => $checks
    ]);
    return;
}

$db = leerBD();

if (!isset($db['systemLogs'])) {
    $db['systemLogs'] = [];
}

switch ($method) {
    case 'GET':
        $action = $_GET['action'] ?? 'status';

        switch ($action) {
            case 'status':
                // Estado general del sistema
                $dbSize = strlen(json_encode($db));
                $logSize = file_exists($logPath) ? filesize($logPath) : 0;

                // Contar registros
                $userCount = count($db['users'] ?? []);
                $studentCount = count(array_filter($db['users'] ?? [], function ($u) {
                    return $u['role'] === 'alumno';
                }));
                $teacherCount = count(array_filter($db['users'] ?? [], function ($u) {
                    return $u['role'] === 'docente';
                }));

                // Errores recientes
                $recentErrors = array_filter($db['systemLogs'] ?? [], function ($l) {
                    return $l['type'] === 'error';
                });
                $recentErrors = array_slice($recentErrors, 0, 5);

                echo json_encode([
                    'success' => true,
                    'data' => [
                        'status' => 'online',
                        'serverTime' => date('Y-m-d H:i:s'),
                        'phpVersion' => phpversion(),
                        'database' => [
                            'path' => BD::distribuida() ? 'PostgreSQL' : 'JSON local',
                            'size' => round($dbSize / 1024, 2) . ' KB',
                            'writable' => (BD::distribuida() || is_writable($dbPath))
                        ],
                        'statistics' => [
                            'totalUsers' => $userCount,
                            'students' => $studentCount,
                            'teachers' => $teacherCount,
                            'enrollments' => count($db['enrollments'] ?? []),
                            'incidents' => count($db['incidents'] ?? []),
                            'subjects' => count($db['subjects'] ?? [])
                        ],
                        'recentErrors' => $recentErrors,
                        'logCount' => count($db['systemLogs'] ?? [])
                    ]
                ]);
                break;

            case 'logs':
                // Obtener logs del sistema
                $type = $_GET['type'] ?? null;
                $limit = min((int) ($_GET['limit'] ?? 50), 200);

                $logs = $db['systemLogs'] ?? [];

                if ($type) {
                    $logs = array_filter($logs, function ($l) use ($type) {
                        return $l['type'] === $type;
                    });
                }

                echo json_encode([
                    'success' => true,
                    'data' => array_slice(array_values($logs), 0, $limit),
                    'total' => count($logs)
                ]);
                break;

            case 'debugLog':
                // Leer archivo de log de debug
                if (file_exists($logPath)) {
                    $content = file_get_contents($logPath);
                    $lines = explode("\n", $content);
                    $lines = array_slice($lines, -100); // Últimas 100 líneas
                    echo json_encode([
                        'success' => true,
                        'data' => implode("\n", $lines),
                        'size' => filesize($logPath)
                    ]);
                } else {
                    echo json_encode(['success' => true, 'data' => 'No hay logs de debug']);
                }
                break;

            default:
                echo json_encode(['success' => false, 'error' => 'Acción no válida']);
        }
        break;

    case 'POST':
        $input = json_decode(file_get_contents('php://input'), true);
        $action = $input['action'] ?? '';

        switch ($action) {
            case 'log':
                // Agregar log manualmente
                $type = $input['type'] ?? 'info';
                $message = $input['message'] ?? '';
                $details = $input['details'] ?? null;

                if (empty($message)) {
                    echo json_encode(['success' => false, 'error' => 'Mensaje requerido']);
                    exit;
                }

                $log = agregarLog($type, $message, $details);
                echo json_encode(['success' => true, 'log' => $log]);
                break;

            case 'clearLogs':
                // Limpiar logs (solo tipo específico o todos)
                $type = $input['type'] ?? null;

                if ($type) {
                    $db['systemLogs'] = array_filter($db['systemLogs'] ?? [], function ($l) use ($type) {
                        return $l['type'] !== $type;
                    });
                    $db['systemLogs'] = array_values($db['systemLogs']);
                } else {
                    $db['systemLogs'] = [];
                }

                guardarBD($db);
                echo json_encode(['success' => true, 'message' => 'Logs limpiados']);
                break;

            case 'clearDebugLog':
                // Limpiar archivo de debug
                if (file_exists($logPath)) {
                    file_put_contents($logPath, '');
                }
                echo json_encode(['success' => true, 'message' => 'Log de debug limpiado']);
                break;

            case 'backup':
                // Crear backup de la base de datos
                $backupPath = (getenv('APP_BACKUP_DIR') ?: sys_get_temp_dir()) . '/schoolhub-backup_' . bin2hex(random_bytes(8)) . '.json';
                if (file_put_contents($backupPath, json_encode($db, JSON_THROW_ON_ERROR), LOCK_EX) !== false) {
                    chmod($backupPath, 0600);
                    agregarLog('info', 'Backup creado', ['path' => $backupPath]);
                    echo json_encode([
                        'success' => true,
                        'message' => 'Backup creado',
                        'path' => $backupPath
                    ]);
                } else {
                    echo json_encode(['success' => false, 'error' => 'Error al crear backup']);
                }
                break;

            default:
                echo json_encode(['success' => false, 'error' => 'Acción no válida']);
        }
        break;

    default:
        echo json_encode(['error' => 'Método no permitido']);
}
?>
