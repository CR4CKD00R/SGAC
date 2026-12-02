<?php
// mis_notas.php — Portal de consulta: notas por bimestre (Fase 4).
// El apoderado ve las notas de cada uno de sus hijos y el
// estudiante solo las suyas. La consulta no se bloquea aunque
// el bimestre esté cerrado o culminado: solo lee tb_nota.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
require_once $base_app . '/includes/consulta.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'consulta.ver');

$visibles = estudiantesVisiblesConsulta($pdo);
$id_estudiante = (int)($_GET['hijo'] ?? 0);
if ($id_estudiante <= 0 || !estudianteVisibleConsulta($pdo, $id_estudiante)) {
    $id_estudiante = !empty($visibles) ? (int)$visibles[0]['id_estudiante'] : 0;
}

$periodos = periodosVigentesConsulta($pdo);
$matricula = $id_estudiante > 0 ? matriculaActivaVigente($pdo, $id_estudiante) : null;
$id_periodo = (int)($_GET['periodo'] ?? 0);
$periodo_elegido = null;
foreach ($periodos as $p) {
    if ((int)$p['id_periodo'] === $id_periodo) {
        $periodo_elegido = $p;
    }
}
if ($periodo_elegido === null) {
    if ($matricula !== null) {
        $ultimo = ultimoPeriodoConNotas($pdo, (int)$matricula['id_matricula']);
        if ($ultimo !== null) {
            $periodo_elegido = $ultimo;
            $id_periodo = (int)$ultimo['id_periodo'];
        }
    }
    if ($periodo_elegido === null && !empty($periodos)) {
        $periodo_elegido = $periodos[count($periodos) - 1];
        $id_periodo = (int)$periodo_elegido['id_periodo'];
    }
}

// Asignaturas del grado de la matrícula, con sus notas en el
// bimestre elegido (las sin notas muestran guion).
$asignaturas_grado = [];
$grupos_notas = [];
$promedio_general = null;
$estado_periodo = null;
if ($matricula !== null && $periodo_elegido !== null) {
    $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = ? AND id_anio = ? AND estado = 1 ORDER BY nombre');
    $stmt->execute([(int)$matricula['id_grado'], (int)$matricula['id_anio']]);
    $asignaturas_grado = $stmt->fetchAll();
    $grupos_notas = notasPorAsignatura($pdo, (int)$matricula['id_matricula'], $id_periodo);
    $promedio_general = promedioGeneralMatricula($pdo, (int)$matricula['id_matricula'], $id_periodo, $matricula['nivel']);
    $estado_periodo = infoEstadoPeriodo($pdo, $id_periodo);
}

// Texto de una nota (numérica o literal) para mostrar.
function textoNotaConsulta($fila) {
    if ($fila === null) {
        return '—';
    }
    if ($fila['nota_num'] !== null && $fila['nota_num'] !== '') {
        return number_format((float)$fila['nota_num'], 2);
    }
    return $fila['nota_literal'] ?? '—';
}

$estudiante_elegido = null;
foreach ($visibles as $v) {
    if ((int)$v['id_estudiante'] === $id_estudiante) {
        $estudiante_elegido = $v;
    }
}

$titulo_pagina = 'Mis notas';
$menu_activo = 'mis_notas';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Mis notas</h1>
<p class="text-muted">Notas por bimestre: asignatura, Práctica, Examen y promedio. La consulta sigue disponible aunque el bimestre esté cerrado o culminado.</p>

<?php if (empty($visibles)): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún estudiante. Pídele a Secretaría General que vincule tu cuenta.</div>
<?php else: ?>
<form method="get" action="mis_notas.php" class="row g-2 mb-3 filtro-auto">
    <?php if (count($visibles) > 1): ?>
    <div class="col-md-4">
        <label class="form-label" for="hijo">Estudiante</label>
        <select class="form-select" id="hijo" name="hijo">
            <?php foreach ($visibles as $v): ?>
            <option value="<?= (int)$v['id_estudiante'] ?>"<?= $id_estudiante === (int)$v['id_estudiante'] ? ' selected' : '' ?>><?= htmlspecialchars(nombreCompletoFase3($v)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>
    <div class="col-md-4">
        <label class="form-label" for="periodo">Bimestre</label>
        <select class="form-select" id="periodo" name="periodo">
            <?php foreach ($periodos as $p): ?>
            <option value="<?= (int)$p['id_periodo'] ?>"<?= $id_periodo === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre<?= !empty($p['nombre']) ? ' (' . htmlspecialchars($p['nombre']) . ')' : '' ?></option>
            <?php endforeach; ?>
        </select>
    </div>
</form>
<?php if ($estudiante_elegido !== null): ?>
<p><strong><?= htmlspecialchars(nombreCompletoFase3($estudiante_elegido)) ?></strong><?php if ($matricula !== null): ?> · <?= htmlspecialchars($matricula['nivel'] . ' - ' . $matricula['grado'] . ' ' . $matricula['seccion']) ?> · Matrícula <?= htmlspecialchars($matricula['codigo'] ?? '') ?><?php endif; ?></p>
<?php endif; ?>
<?php if ($matricula === null): ?>
<div class="alert alert-warning">Sin matrícula activa en el año vigente: no hay notas para mostrar.</div>
<?php elseif ($periodo_elegido === null): ?>
<div class="alert alert-warning">El año vigente aún no tiene bimestres.</div>
<?php else: ?>
<?php if ($estado_periodo !== null && $estado_periodo['estado'] !== 'abierto'): ?>
<div class="alert alert-info">Este bimestre está <?= htmlspecialchars($estado_periodo['estado']) ?>: las notas ya no se pueden modificar, pero la consulta sigue disponible.</div>
<?php endif; ?>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Asignatura</th><th>Práctica</th><th>Examen</th><th>Promedio</th></tr>
    </thead>
    <tbody>
        <?php foreach ($asignaturas_grado as $a): ?>
        <?php $g = $grupos_notas[(int)$a['id_asignatura']] ?? null; $filas = $g['filas'] ?? []; $practica = null; $examen = null; foreach ($filas as $f) { if ($f['tipo_evaluacion'] === 'Práctica') { $practica = $f; } if ($f['tipo_evaluacion'] === 'Examen') { $examen = $f; } } $prom = promedioAsignatura($filas, $matricula['nivel']); ?>
        <tr>
            <td><?= htmlspecialchars($a['codigo'] . ' - ' . $a['nombre']) ?></td>
            <td><?= textoNotaConsulta($practica) ?></td>
            <td><?= textoNotaConsulta($examen) ?></td>
            <td><?= $prom === null ? '—' : htmlspecialchars(number_format((float)$prom['num'], 2) . ' (' . $prom['literal'] . ')') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($asignaturas_grado)): ?>
        <tr><td colspan="4" class="text-muted">Sin asignaturas registradas para este grado.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<p><strong>Promedio general del bimestre: </strong><?= $promedio_general === null ? 'Sin notas registradas.' : htmlspecialchars(number_format((float)$promedio_general['num'], 2) . ' (' . $promedio_general['literal'] . ')') ?></p>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
