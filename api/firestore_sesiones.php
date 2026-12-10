<?php

// Firestore almacena las sesiones en GCP mediante credenciales de la identidad de ejecución.
final class FirestoreSesiones
{
    private static $token;

    private static function token()
    {
        if (self::$token !== null) {
            return self::$token;
        }
        $contexto = stream_context_create(['http' => ['header' => "Metadata-Flavor: Google\r\n", 'timeout' => 3]]);
        $respuesta = file_get_contents(
            'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
            false,
            $contexto
        );
        $token = $respuesta ? json_decode($respuesta, true)['access_token'] ?? null : null;
        if (!$token) {
            throw new RuntimeException('No se obtuvo una credencial de Google Cloud');
        }
        return self::$token = $token;
    }

    private static function consultar($metodo, $id, $documento = null, $version = null)
    {
        $proyecto = rawurlencode(getenv('FIRESTORE_PROJECT'));
        $base = rawurlencode(getenv('FIRESTORE_DATABASE') ?: '(default)');
        $ruta = "https://firestore.googleapis.com/v1/projects/$proyecto/databases/$base/documents/schoolhub_sessions/" .
            rawurlencode($id);
        if ($version !== null) {
            $ruta .= '?currentDocument.updateTime=' . rawurlencode($version);
        }
        $contexto = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => 'Authorization: Bearer ' . self::token() . "\r\nContent-Type: application/json\r\n",
            'content' => $documento === null ? '' : json_encode($documento, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'timeout' => 4,
        ]]);
        $json = file_get_contents($ruta, false, $contexto);
        $codigo = (int) explode(' ', $http_response_header[0] ?? 'HTTP/1.1 503')[1];
        if (in_array($codigo, [404, 409, 412], true)) {
            return null;
        }
        if ($json === false || $codigo < 200 || $codigo >= 300) {
            throw new RuntimeException('Firestore temporalmente indisponible');
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function documento($digest)
    {
        return ['fields' => [
            'digest' => ['stringValue' => $digest],
            'expiresAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)],
        ]];
    }

    public static function crear($id)
    {
        $prefijo = rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
        $token = bin2hex(random_bytes(32));
        if (self::consultar('PATCH', $id, self::documento(hash('sha256', $token))) === null) {
            throw new RuntimeException('No se pudo registrar la sesión');
        }
        return "$prefijo.$token";
    }

    public static function comprobar($cookie, $accion)
    {
        if (!is_string($cookie) || !preg_match('/^([A-Za-z0-9_-]{1,256})\.([a-f0-9]{64})$/D', $cookie, $partes)) {
            return null;
        }
        $id = base64_decode(strtr($partes[1], '-_', '+/'), true);
        if (!$id || str_contains($id, '/') || $id === '.' || $id === '..') {
            return null;
        }
        $documento = self::consultar('GET', $id);
        $digest = hash('sha256', $partes[2]);
        if ($documento === null || !hash_equals($documento['fields']['digest']['stringValue'] ?? '', $digest) ||
            strtotime($documento['fields']['expiresAt']['timestampValue'] ?? '') <= time()) {
            return null;
        }
        // La precondición impide renovar o borrar una sesión que otro inicio ya reemplazó.
        if ($accion === 'renovar' && self::consultar('PATCH', $id, self::documento($digest), $documento['updateTime']) === null) {
            return null;
        }
        if ($accion === 'cerrar') {
            self::consultar('DELETE', $id, null, $documento['updateTime']);
        }
        return $id;
    }

    public static function revocar($id)
    {
        self::consultar('DELETE', $id);
    }
}

