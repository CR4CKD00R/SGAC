<?php
// boleta.php — Boleta o libreta bimestral por estudiante (HU-12).
// Notas por asignatura con promedio y literal, conclusiones
// descriptivas, asistencia del bimestre y promedio general,
// con su marca de rendimiento (alto, buen o bajo). Imprimible en
// HTML, como la constancia de matrícula. Sin menú lateral.
// Acceso: Secretaría General y Director ven cualquier boleta;
// el Docente, solo las de sus secciones; el Administrativo
// solo ve. Apoderado y estudiante no entran (eso es Fase 4).
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'boleta.ver');
[$rol_sesion] = rolSesion($pdo);
$id_personal_propio = $rol_sesion === 'docente' ? idPersonalSesion($pdo) : 0;

$id_matricula = (int)($_GET['id'] ?? 0);
$id_periodo = (int)($_GET['periodo'] ?? 0);
$sin_acceso = false;
$matricula = null;
$institucion = null;
$periodo_elegido = null;
$filas_boleta = [];
$promedio_general = null;
$rendimiento = '';
$resumen = null;

if ($id_matricula > 0) {
    $stmt = $pdo->prepare('SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, m.habilitacion, m.id_estudiante, m.id_seccion, e.nombres, e.ap_paterno, e.ap_materno, e.tipo_documento, e.nro_documento, s.nombre AS seccion, s.aula, s.turno, s.id_anio, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE m.id_matricula = ? LIMIT 1');
    $stmt->execute([$id_matricula]);
    $matricula = $stmt->fetch();
    if (!$matricula) {
        $sin_acceso = true;
    } elseif ($rol_sesion === 'docente' && !docenteEnSeccion($pdo, $id_personal_propio, (int)$matricula['id_seccion'])) {
        $sin_acceso = true;
        $matricula = null;
    }
} else {
    $sin_acceso = true;
}

if ($matricula) {
    $periodos = periodosDeAnio($pdo, (int)$matricula['id_anio']);
    foreach ($periodos as $p) {
        if ((int)$p['id_periodo'] === $id_periodo) {
            $periodo_elegido = $p;
        }
    }
    // Sin bimestre elegido, se muestra el primero con notas
    // o el primer bimestre del año.
    if ($periodo_elegido === null) {
        $stmt = $pdo->prepare('SELECT DISTINCT id_periodo FROM tb_nota WHERE id_matricula = ? ORDER BY id_periodo LIMIT 1');
        $stmt->execute([$id_matricula]);
        $con_notas = $stmt->fetch();
        foreach ($periodos as $p) {
            if ($con_notas && (int)$p['id_periodo'] === (int)$con_notas['id_periodo']) {
                $periodo_elegido = $p;
            }
        }
        if ($periodo_elegido === null && !empty($periodos)) {
            $periodo_elegido = $periodos[0];
        }
    }
    $stmt = $pdo->prepare('SELECT nombre, codigo_modular, direccion, telefono, correo FROM tb_institucion LIMIT 1');
    $stmt->execute([]);
    $institucion = $stmt->fetch();

    if ($periodo_elegido !== null) {
        $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = (SELECT id_grado FROM tb_seccion WHERE id_seccion = ?) AND estado = 1 ORDER BY nombre');
        $stmt->execute([(int)$matricula['id_seccion']]);
        $asignaturas = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT id_asignatura, tipo_evaluacion, nota_num, nota_literal, conclusion FROM tb_nota WHERE id_matricula = ? AND id_periodo = ?');
        $stmt->execute([$id_matricula, (int)$periodo_elegido['id_periodo']]);
        $notas = [];
        foreach ($stmt->fetchAll() as $n) {
            $notas[(int)$n['id_asignatura']][] = $n;
        }
        $nivel = $matricula['nivel'];
        $promedios = [];
        foreach ($asignaturas as $asig) {
            $filas = $notas[(int)$asig['id_asignatura']] ?? [];
            $prom = promedioAsignatura($filas, $nivel);
            $promedios[] = $prom;
            $practica = null;
            $examen = null;
            $conclusion = '';
            foreach ($filas as $f) {
                if ($f['tipo_evaluacion'] === 'Práctica') {
                    $practica = $f;
                } elseif ($f['tipo_evaluacion'] === 'Examen') {
                    $examen = $f;
                }
                if (!empty($f['conclusion'])) {
                    $conclusion = $f['conclusion'];
                }
            }
            $filas_boleta[] = ['asignatura' => $asig, 'practica' => $practica, 'examen' => $examen, 'promedio' => $prom, 'conclusion' => $conclusion];
        }
        $promedio_general = promedioGeneral($promedios, $nivel);
        $rendimiento = rendimientoPromedio($promedio_general, $nivel);
        $resumen = resumenAsistencia($pdo, $id_matricula, $periodo_elegido);
    }
}

// Fecha en texto largo ("25 de noviembre de 2026").
function fechaLargaBoleta($fecha) {
    $meses = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
        5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
        9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    $partes = explode('-', $fecha);
    if (count($partes) !== 3) {
        return $fecha;
    }
    return (int)$partes[2] . ' de ' . $meses[(int)$partes[1]] . ' de ' . $partes[0];
}

// Una nota para mostrar: número con literal, o literal solo.
function textoNota($fila) {
    if ($fila === null) {
        return '—';
    }
    if ($fila['nota_num'] !== null && $fila['nota_num'] !== '') {
        return number_format((float)$fila['nota_num'], 2) . ' (' . literalDeNotaNum($fila['nota_num']) . ')';
    }
    return (string)($fila['nota_literal'] ?? '—');
}

$titulo_pagina = 'Boleta de notas';
$menu_activo = 'reportes';
require_once $base_app . '/includes/header.php';
?>
<main class="contenido">

<div class="no-imprimir d-flex justify-content-between align-items-center mb-3">
    <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/reportes.php">Volver a reportes</a>
    <button class="btn btn-primary boton-imprimir" type="button">Imprimir</button>
</div>

<?php if ($sin_acceso || !$matricula): ?>
<div class="alert alert-danger">No tienes acceso a esta boleta.</div>
<p><a class="btn btn-secondary" href="<?= BASE_URL ?>dashboard.php">Volver al Panel Principal</a></p>
<?php elseif ($periodo_elegido === null): ?>
<div class="alert alert-warning">El año escolar aún no tiene bimestres. Créelos desde el módulo de Institución y Periodo.</div>
<?php else: ?>
<div class="no-imprimir mb-3">
    <form method="get" action="boleta.php" class="row g-2 filtro-auto">
        <input type="hidden" name="id" value="<?= (int)$matricula['id_matricula'] ?>">
        <div class="col-md-4">
            <label class="form-label" for="periodo">Bimestre</label>
            <select class="form-select" id="periodo" name="periodo">
                <?php foreach ($periodos as $p): ?>
                <option value="<?= (int)$p['id_periodo'] ?>"<?= (int)$periodo_elegido['id_periodo'] === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre</option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>
</div>
<div class="boleta">
    <div class="boleta-cabecera">
        <img class="escudo-doc" src="<?= BASE_URL ?>img/escudo.png" alt="Escudo de la institución">
        <div class="institucion"><?= htmlspecialchars($institucion['nombre'] ?? APP_NOMBRE) ?></div>
        <div class="datos-inst">
            <?php if (!empty($institucion['codigo_modular'])): ?>Código modular: <?= htmlspecialchars($institucion['codigo_modular']) ?> · <?php endif; ?>
            <?= htmlspecialchars($institucion['direccion'] ?? '') ?>
            <?php if (!empty($institucion['telefono'])): ?> · Tel. <?= htmlspecialchars($institucion['telefono']) ?><?php endif; ?>
            <?php if (!empty($institucion['correo'])): ?> · <?= htmlspecialchars($institucion['correo']) ?><?php endif; ?>
        </div>
    </div>
    <div class="boleta-titulo">BOLETA DE NOTAS — <?= (int)$periodo_elegido['bimestre'] ?>.° BIMESTRE</div>
    <p class="boleta-resumen">Año escolar <?= (int)$matricula['anio'] ?> · Código de matrícula: <strong><?= htmlspecialchars($matricula['codigo'] ?? 'Sin código') ?></strong> · <?= etiquetaRendimiento($rendimiento) ?></p>

    <table class="boleta-datos">
        <tr><th>Estudiante</th><td><?= htmlspecialchars(trim($matricula['ap_paterno'] . ' ' . $matricula['ap_materno'] . ', ' . $matricula['nombres'])) ?></td></tr>
        <tr><th>Documento</th><td><?= htmlspecialchars($matricula['tipo_documento']) ?> <?= htmlspecialchars($matricula['nro_documento']) ?></td></tr>
        <tr><th>Nivel</th><td><?= htmlspecialchars($matricula['nivel']) ?></td></tr>
        <tr><th>Grado</th><td><?= htmlspecialchars($matricula['grado']) ?></td></tr>
        <tr><th>Sección</th><td><?= htmlspecialchars($matricula['seccion']) ?><?php if (!empty($matricula['turno'])): ?> (turno <?= htmlspecialchars(turnoTexto($matricula['turno'])) ?>)<?php endif; ?><?php if (!empty($matricula['aula'])): ?> · <?= htmlspecialchars(aulaConPrefijo($matricula['aula'])) ?><?php endif; ?></td></tr>
        <tr><th>Fecha de matrícula</th><td><?= htmlspecialchars(fechaLargaBoleta($matricula['fecha_matricula'])) ?></td></tr>
    </table>

    <table class="boleta-notas">
        <thead>
            <tr><th>Asignatura</th><th>Práctica</th><th>Examen</th><th>Promedio</th><th>Situación</th><th>Conclusión descriptiva</th></tr>
        </thead>
        <tbody>
            <?php foreach ($filas_boleta as $fila): ?>
            <?php $prom = $fila['promedio']; $aprobada = $prom === null ? null : (esPrimaria($matricula['nivel']) ? in_array($prom['literal'], ['AD', 'A', 'B'], true) : (float)$prom['num'] >= 11); ?>
            <tr>
                <td><?= htmlspecialchars($fila['asignatura']['nombre']) ?></td>
                <td><?= textoNota($fila['practica']) ?></td>
                <td><?= textoNota($fila['examen']) ?></td>
                <td><?= $prom === null ? '—' : htmlspecialchars(number_format((float)$prom['num'], 2) . ' (' . $prom['literal'] . ')') ?></td>
                <td><?= $aprobada === null ? '—' : ($aprobada ? 'Aprobada' : 'Desaprobada') ?></td>
                <td><?= htmlspecialchars($fila['conclusion'] !== '' ? $fila['conclusion'] : '—') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($filas_boleta)): ?>
            <tr><td colspan="6">Sin asignaturas registradas para este grado.</td></tr>
            <?php endif; ?>
            <tr>
                <td><strong>Promedio general del bimestre</strong></td>
                <td colspan="2"></td>
                <td><strong><?= $promedio_general === null ? '—' : htmlspecialchars(number_format((float)$promedio_general['num'], 2) . ' (' . $promedio_general['literal'] . ')') ?></strong></td>
                <td colspan="2"><?= etiquetaRendimiento($rendimiento) ?></td>
            </tr>
        </tbody>
    </table>

    <h3 class="boleta-asistencia-titulo">Asistencia del bimestre</h3>
    <?php if ($resumen !== null): ?>
    <p>Asistió: <?= (int)$resumen['asistio'] ?> · Tardanzas: <?= (int)$resumen['tardanza'] ?> · Faltas: <?= (int)$resumen['falta'] ?> · Justificadas: <?= (int)$resumen['justificada'] ?> · Días registrados: <?= (int)$resumen['total'] ?><?php if ((int)$resumen['total'] > 0): ?> · Inasistencia: <?= htmlspecialchars(round(((int)$resumen['falta'] / (int)$resumen['total']) * 100, 1)) ?> %<?php if (((int)$resumen['falta'] / (int)$resumen['total']) * 100 > 30): ?> <span class="badge bg-danger">ALERTA: MÁS DEL 30 % DE INASISTENCIAS</span><?php endif; ?><?php endif; ?></p>
    <?php endif; ?>

    <p><?= htmlspecialchars(fechaLargaBoleta(date('Y-m-d'))) ?>.</p>

    <div class="boleta-firmas">
        <div class="boleta-firma">
            <div class="linea">Docente / Tutor</div>
        </div>
        <div class="boleta-firma">
            <div class="linea">Dirección</div>
        </div>
    </div>

    <div class="boleta-pie">Documento generado por el sistema el <?= htmlspecialchars(fechaLargaBoleta(date('Y-m-d'))) ?>. Código de matrícula <?= htmlspecialchars($matricula['codigo'] ?? 'Sin código') ?>.</div>
</div>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
