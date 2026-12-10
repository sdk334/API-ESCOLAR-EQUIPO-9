<?php

require __DIR__ . '/api/manejador_bd.php';

$secreto = getenv('DEMO_PASSWORD');
if (!$secreto || strlen($secreto) < 12) {
    throw new RuntimeException('DEMO_PASSWORD requiere 12 caracteres como mínimo');
}

$usuarios = [];
$hash = password_hash($secreto, PASSWORD_ARGON2ID);
foreach ([
    ['ADM9001', 'admin', 'admin', 'Administración Demo', []],
    ['DOC9001', 'docente', 'docente', 'Docente Demo', ['level' => 'Universidad']],
    ['ALU9001', 'alumno', 'alumno', 'Alumno Demo', ['level' => 'Universidad', 'group' => '1A']],
    ['ALU9002', 'alumno2', 'alumno', 'Alumno de Otro Grupo', ['level' => 'Universidad', 'group' => '1B']],
    ['TUT9001', 'tutor', 'tutor', 'Tutor Demo', ['students' => ['ALU9001']]],
] as [$id, $username, $rol, $nombre, $extra]) {
    $usuarios[] = $extra + [
        'id' => $id, 'username' => $username, 'role' => $rol, 'name' => $nombre,
        'email' => $username . '@example.invalid', 'status' => 'active', 'password' => $hash,
    ];
}
$datos = [
    'users' => $usuarios,
    'groups' => [
        ['id' => 'GRP9001', 'name' => '1A', 'level' => 'Universidad', 'grade' => '1',
            'section' => 'A', 'teacherId' => 'DOC9001', 'teacherName' => 'Docente Demo',
            'studentIds' => ['ALU9001'], 'schedule' => [], 'year' => 2026],
        ['id' => 'GRP9002', 'name' => '1B', 'level' => 'Universidad', 'grade' => '1',
            'section' => 'B', 'teacherId' => '', 'studentIds' => ['ALU9002'], 'schedule' => [], 'year' => 2026],
    ],
    'subjects' => [
        ['id' => 'MAT9001', 'name' => 'Sistemas Distribuidos', 'level' => 'Universidad',
            'credits' => 7, 'teacherId' => 'DOC9001'],
    ],
    'grades' => [
        ['studentId' => 'ALU9001', 'subject' => 'Sistemas Distribuidos', 'p1' => 8, 'p2' => 9, 'p3' => 10, 'average' => 9],
        ['studentId' => 'ALU9002', 'subject' => 'Sistemas Distribuidos', 'p1' => 7, 'p2' => 8, 'p3' => 9, 'average' => 8],
    ],
    'settings' => ['enrollmentPeriod' => 'active', 'enrollmentPeriodBasic' => 'active'],
    'calendar' => ['schoolYear' => '2026-2027', 'holidays' => [], 'periods' => [], 'events' => []],
];

$pdo = BD::conexion();
$pdo->beginTransaction();
$pdo->query('SELECT pg_advisory_xact_lock(912027)');
if ($pdo->query("SELECT jsonb_array_length(payload) FROM schoolhub.collections WHERE collection = 'users'")->fetchColumn()) {
    $pdo->rollBack();
    echo "Datos iniciales ya existentes.\n";
    exit;
}
$set = $pdo->prepare('UPDATE schoolhub.collections SET payload = CAST(:payload AS jsonb) WHERE collection = :collection');
foreach ($datos as $coleccion => $valor) {
    $set->execute(['collection' => $coleccion, 'payload' => json_encode($valor, JSON_THROW_ON_ERROR)]);
}
$pdo->commit();
echo "Datos ficticios inicializados.\n";

