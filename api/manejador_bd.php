<?php

final class BD
{
    private const RUTA = __DIR__ . '/../data/database.json';
    private static $conexion;
    private static $archivo;
    private static $datos;

    public static function distribuida()
    {
        return getenv('DB_HOST') !== false && getenv('DB_HOST') !== '';
    }

    public static function conexion()
    {
        if (!self::$conexion) {
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=schoolhub;connect_timeout=3;sslmode=%s',
                getenv('DB_HOST'),
                getenv('DB_PORT') ?: '5432',
                getenv('DB_SSLMODE') ?: 'require'
            );
            $archivoSecreto = getenv('DB_PASSWORD_FILE');
            $contrasena = $archivoSecreto ? rtrim(file_get_contents($archivoSecreto), "\r\n") : getenv('DB_PASSWORD');
            self::$conexion = new PDO($dsn, getenv('DB_USER'), $contrasena, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        }
        return self::$conexion;
    }

    public static function comprobarPostgreSQL()
    {
        self::conexion()->query('SELECT 1 FROM schoolhub.collections LIMIT 1');
    }

    public function obtenerDatos()
    {
        if (self::$datos !== null) {
            return self::$datos;
        }
        $escritura = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if (self::distribuida()) {
            $conexion = self::conexion();
            if ($escritura) {
                $conexion->beginTransaction();
                // Los endpoints heredados leen, modifican y guardan colecciones completas.
                $conexion->exec("SET LOCAL lock_timeout = '3s'");
                $conexion->query('SELECT pg_advisory_xact_lock(912027)');
            }
            $filas = $conexion->query('SELECT collection, payload FROM schoolhub.collections');
            self::$datos = [];
            foreach ($filas as $fila) {
                self::$datos[$fila['collection']] = json_decode($fila['payload'], true, 512, JSON_THROW_ON_ERROR);
            }
        } else {
            self::$archivo = fopen(self::RUTA, $escritura ? 'c+' : 'r');
            if (!self::$archivo || !flock(self::$archivo, $escritura ? LOCK_EX : LOCK_SH)) {
                throw new RuntimeException('No se pudo abrir la base de datos local');
            }
            $json = stream_get_contents(self::$archivo);
            self::$datos = $json === '' ? ['users' => [], 'absences' => []] :
                json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }
        return self::$datos;
    }

    public function guardarDatos($datos)
    {
        $original = $this->obtenerDatos();
        if (self::distribuida()) {
            $conexion = self::conexion();
            if (!$conexion->inTransaction()) {
                throw new LogicException('Se requiere una transacción para guardar');
            }
            $update = $conexion->prepare(
                'UPDATE schoolhub.collections SET payload = CAST(:payload AS jsonb) WHERE collection = :collection'
            );
            foreach ($datos as $coleccion => $valor) {
                if (array_key_exists($coleccion, $original) && $original[$coleccion] === $valor) {
                    continue;
                }
                $update->execute([
                    'collection' => $coleccion,
                    'payload' => json_encode($valor, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('La colección no se puede modificar desde este servicio');
                }
            }
            $conexion->commit();
        } else {
            $json = json_encode($datos, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            rewind(self::$archivo);
            if (!ftruncate(self::$archivo, 0) || fwrite(self::$archivo, $json) !== strlen($json) ||
                !fflush(self::$archivo)) {
                throw new RuntimeException('Error al guardar la base de datos local');
            }
        }
        self::$datos = $datos;
        return true;
    }

    public function obtenerUsuarios()
    {
        return $this->obtenerDatos()['users'] ?? [];
    }

    public function obtenerInasistencias()
    {
        return $this->obtenerDatos()['absences'] ?? [];
    }
}
