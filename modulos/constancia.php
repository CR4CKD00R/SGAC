<?php
// constancia.php — Constancia de matrícula imprimible.
// Muestra los datos de la institución, el código de matrícula,
// los datos del estudiante, grado, nivel, sección, año escolar
// y fecha de matrícula, con espacio de firma de Secretaría.
// Acceso: director y secretaría general ven cualquier
// constancia; el apoderado solo las de sus hijos vinculados y
// el estudiante solo la suya. Sin menú lateral: mismo encabezado
// con botón Imprimir.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'constancia.ver');
[$rol_sesion] = rolSesion($pdo);
$id_usuario_sesion = (int)($_SESSION['id_usuario'] ?? 0);

// Mensaje y cuentas generadas al matricular: se muestran una
// sola vez aquí, a donde llega la redirección tras matricular.
$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
$cuentas_mostradas = $_SESSION['cuentas_mostradas'] ?? null;
unset($_SESSION['mensaje'], $_SESSION['error'], $_SESSION['cuentas_mostradas']);

$id_matricula = (int)($_GET['id'] ?? 0);
$sin_acceso = false;
$matricula = null;
$institucion = null;

if ($id_matricula <= 0) {
    $sin_acceso = true;
} else {
    $stmt = $pdo->prepare('SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, m.id_estudiante, e.nombres, e.ap_paterno, e.ap_materno, e.tipo_documento, e.nro_documento, e.sexo, e.fecha_nacimiento, s.nombre AS seccion, s.aula, s.turno, g.nombre AS grado, n.nombre AS nivel, a.anio, a.fecha_inicio, a.fecha_fin FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE m.id_matricula = ? LIMIT 1');
    $stmt->execute([$id_matricula]);
    $matricula = $stmt->fetch();
    if (!$matricula) {
        $sin_acceso = true;
    } else {
        // Control de acceso por rol: el apoderado y el estudiante
        // solo ven la constancia si la matrícula es de su hijo
        // vinculado o suya. El vínculo sale de tb_usuario.
        if ($rol_sesion === 'apoderado' || $rol_sesion === 'estudiante') {
            $stmt = $pdo->prepare('SELECT id_apoderado, id_estudiante FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
            $stmt->execute([$id_usuario_sesion]);
            $vinculo = $stmt->fetch();
            $permitido = false;
            if ($vinculo) {
                if ($rol_sesion === 'estudiante' && (int)($vinculo['id_estudiante'] ?? 0) === (int)$matricula['id_estudiante']) {
                    $permitido = true;
                }
                if ($rol_sesion === 'apoderado' && (int)($vinculo['id_apoderado'] ?? 0) > 0) {
                    $stmt = $pdo->prepare('SELECT 1 FROM tb_apoderado_estudiante WHERE id_apoderado = ? AND id_estudiante = ? LIMIT 1');
                    $stmt->execute([(int)$vinculo['id_apoderado'], (int)$matricula['id_estudiante']]);
                    $permitido = (bool)$stmt->fetch();
                }
            }
            if (!$permitido) {
                $sin_acceso = true;
                $matricula = null;
            }
        } elseif ($rol_sesion !== 'director' && $rol_sesion !== 'secretaria_general') {
            $sin_acceso = true;
            $matricula = null;
        }
    }
}

if ($matricula) {
    $stmt = $pdo->prepare('SELECT nombre, codigo_modular, direccion, telefono, correo FROM tb_institucion LIMIT 1');
    $stmt->execute([]);
    $institucion = $stmt->fetch();
}

// Fecha en texto largo ("25 de noviembre de 2026").
function fechaLarga($fecha) {
    $meses = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    $partes = explode('-', $fecha);
    if (count($partes) !== 3) {
        return $fecha;
    }
    return (int)$partes[2] . ' de ' . $meses[(int)$partes[1]] . ' de ' . $partes[0];
}

$titulo_pagina = 'Constancia de matrícula';
$menu_activo = 'matriculas';
require_once $base_app . '/includes/header.php';
?>
<main class="contenido">

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success no-imprimir"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger no-imprimir"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($cuentas_mostradas !== null): ?>
<div class="alert alert-warning no-imprimir">
    <strong>Cuentas generadas con esta matrícula:</strong><br>
    <?php foreach ($cuentas_mostradas as $c): ?>
    <?= $c['tipo'] === 'apoderado' ? 'Apoderado' : 'Estudiante' ?> <?= htmlspecialchars($c['nombre']) ?> — Usuario: <strong><?= htmlspecialchars($c['usuario']) ?></strong>, clave temporal: <strong><?= htmlspecialchars($c['clave']) ?></strong><br>
    <?php endforeach; ?>
    Entrégalas en persona: no se volverán a mostrar.
</div>
<?php endif; ?>

<div class="no-imprimir d-flex justify-content-between align-items-center mb-3">
    <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/matriculas.php">Volver a matrículas</a>
    <button class="btn btn-primary boton-imprimir" type="button">Imprimir</button>
</div>

<?php if ($sin_acceso): ?>
<div class="alert alert-danger">No tienes acceso a esta constancia.</div>
<p><a class="btn btn-secondary" href="<?= BASE_URL ?>dashboard.php">Volver al Panel Principal</a></p>
<?php else: ?>
<div class="constancia">
    <div class="constancia-cabecera">
        <img class="escudo-doc" src="<?= BASE_URL ?>img/escudo.png" alt="Escudo de la institución">
        <div class="institucion"><?= htmlspecialchars($institucion['nombre'] ?? APP_NOMBRE) ?></div>
        <div class="datos-inst">
            <?php if (!empty($institucion['codigo_modular'])): ?>Código modular: <?= htmlspecialchars($institucion['codigo_modular']) ?> · <?php endif; ?>
            <?= htmlspecialchars($institucion['direccion'] ?? '') ?>
            <?php if (!empty($institucion['telefono'])): ?> · Tel. <?= htmlspecialchars($institucion['telefono']) ?><?php endif; ?>
            <?php if (!empty($institucion['correo'])): ?> · <?= htmlspecialchars($institucion['correo']) ?><?php endif; ?>
        </div>
    </div>
    <div class="constancia-titulo">CONSTANCIA DE MATRÍCULA</div>
    <div class="constancia-codigo">Código de matrícula: <strong><?= htmlspecialchars($matricula['codigo'] ?? 'Sin código') ?></strong></div>

    <p>La institución hace constar que el estudiante cuyos datos se detallan a continuación se encuentra matriculado en el año escolar <?= (int)$matricula['anio'] ?>:</p>

    <table class="constancia-datos">
        <tr><th>Estudiante</th><td><?= htmlspecialchars(trim($matricula['ap_paterno'] . ' ' . $matricula['ap_materno'] . ', ' . $matricula['nombres'])) ?></td></tr>
        <tr><th>Documento</th><td><?= htmlspecialchars($matricula['tipo_documento']) ?> <?= htmlspecialchars($matricula['nro_documento']) ?></td></tr>
        <tr><th>Sexo</th><td><?= $matricula['sexo'] === 'M' ? 'Masculino' : ($matricula['sexo'] === 'F' ? 'Femenino' : 'Sin registrar') ?></td></tr>
        <tr><th>Fecha de nacimiento</th><td><?= $matricula['fecha_nacimiento'] !== null && $matricula['fecha_nacimiento'] !== '' ? htmlspecialchars(fechaLarga($matricula['fecha_nacimiento'])) : 'Sin registrar' ?></td></tr>
        <tr><th>Nivel</th><td><?= htmlspecialchars($matricula['nivel']) ?></td></tr>
        <tr><th>Grado</th><td><?= htmlspecialchars($matricula['grado']) ?></td></tr>
        <tr><th>Sección</th><td><?= htmlspecialchars($matricula['seccion']) ?><?php if (!empty($matricula['turno'])): ?> (turno <?= htmlspecialchars(turnoTexto($matricula['turno'])) ?>)<?php endif; ?><?php if (!empty($matricula['aula'])): ?> · <?= htmlspecialchars(aulaConPrefijo($matricula['aula'])) ?><?php endif; ?></td></tr>
        <tr><th>Año escolar</th><td><?= (int)$matricula['anio'] ?> (<?= htmlspecialchars(fechaLarga($matricula['fecha_inicio'])) ?> al <?= htmlspecialchars(fechaLarga($matricula['fecha_fin'])) ?>)</td></tr>
        <tr><th>Fecha de matrícula</th><td><?= htmlspecialchars(fechaLarga($matricula['fecha_matricula'])) ?></td></tr>
        <tr><th>Estado de la matrícula</th><td><?= $matricula['estado'] === 'anulada' ? 'Anulada' : 'Activa' ?></td></tr>
    </table>

    <p>Se expide la presente constancia a solicitud del interesado, para los fines que estime convenientes.</p>
    <p><?= htmlspecialchars(fechaLarga(date('Y-m-d'))) ?>.</p>

    <div class="constancia-firmas">
        <div class="constancia-firma">
            <div class="linea">Secretaría</div>
        </div>
        <div class="constancia-firma">
            <div class="linea">Dirección</div>
        </div>
    </div>

    <div class="constancia-pie">Documento generado por el sistema el <?= htmlspecialchars(fechaLarga(date('Y-m-d'))) ?>. Código de matrícula <?= htmlspecialchars($matricula['codigo'] ?? 'Sin código') ?>.</div>
</div>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
