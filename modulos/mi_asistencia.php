<?php
// mi_asistencia.php — Portal de consulta: asistencia por periodo (Fase 4).
// El apoderado ve la asistencia de cada uno de sus hijos y el
// estudiante solo la suya. Solo la falta cuenta como
// inasistencia: la alerta salta si supera el 30 % de faltas.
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

// Resumen del periodo elegido (o de todo el año si es 0).
$resumen_elegido = null;
$detalle = [];
if ($matricula !== null) {
    $resumen_elegido = porcentajeAsistenciaMatricula($pdo, (int)$matricula['id_matricula'], $periodo_elegido);
    if ($periodo_elegido !== null) {
        $stmt = $pdo->prepare('SELECT fecha, estado_asistencia, justificacion_motivo FROM tb_asistencia WHERE id_matricula = ? AND fecha BETWEEN ? AND ? ORDER BY fecha DESC');
        $stmt->execute([(int)$matricula['id_matricula'], $periodo_elegido['fecha_inicio'], $periodo_elegido['fecha_fin']]);
        $detalle = $stmt->fetchAll();
    }
}

// Resumen por bimestre del año vigente, para la tabla.
$resumenes_periodo = [];
if ($matricula !== null) {
    foreach ($periodos as $p) {
        $resumenes_periodo[] = ['periodo' => $p, 'datos' => porcentajeAsistenciaMatricula($pdo, (int)$matricula['id_matricula'], $p)];
    }
}

$estudiante_elegido = null;
foreach ($visibles as $v) {
    if ((int)$v['id_estudiante'] === $id_estudiante) {
        $estudiante_elegido = $v;
    }
}

$titulo_pagina = 'Mi asistencia';
$menu_activo = 'mi_asistencia';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Mi asistencia</h1>
<p class="text-muted">Asistencias, tardanzas, faltas y justificadas por bimestre, con el porcentaje de asistencia. Solo la falta cuenta como inasistencia para la alerta del 30 %.</p>

<?php if (empty($visibles)): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún estudiante. Pídele a Secretaría General que vincule tu cuenta.</div>
<?php else: ?>
<form method="get" action="mi_asistencia.php" class="row g-2 mb-3 filtro-auto">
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
            <option value="0"<?= $id_periodo === 0 ? ' selected' : '' ?>>Todo el año</option>
            <?php foreach ($periodos as $p): ?>
            <option value="<?= (int)$p['id_periodo'] ?>"<?= $id_periodo === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre</option>
            <?php endforeach; ?>
        </select>
    </div>
</form>
<?php if ($estudiante_elegido !== null): ?>
<p><strong><?= htmlspecialchars(nombreCompletoFase3($estudiante_elegido)) ?></strong><?php if ($matricula !== null): ?> · <?= htmlspecialchars($matricula['nivel'] . ' - ' . $matricula['grado'] . ' ' . $matricula['seccion']) ?> · Matrícula <?= htmlspecialchars($matricula['codigo'] ?? '') ?><?php endif; ?></p>
<?php endif; ?>
<?php if ($matricula === null): ?>
<div class="alert alert-warning">Sin matrícula activa en el año vigente: no hay asistencia para mostrar.</div>
<?php elseif ($resumen_elegido === null): ?>
<div class="alert alert-warning">El año vigente aún no tiene bimestres.</div>
<?php else: ?>
<?php $r = $resumen_elegido['resumen']; ?>
<div class="row g-3 indicadores mb-3">
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= (int)$r['asistio'] ?></div><div class="indicador-etiqueta">Asistencias</div></div></div></div>
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= (int)$r['tardanza'] ?></div><div class="indicador-etiqueta">Tardanzas</div></div></div></div>
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= (int)$r['falta'] ?></div><div class="indicador-etiqueta">Faltas</div></div></div></div>
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= (int)$r['justificada'] ?></div><div class="indicador-etiqueta">Justificadas</div></div></div></div>
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= $resumen_elegido['porcentaje'] === null ? '—' : number_format((float)$resumen_elegido['porcentaje'], 1) . '%' ?></div><div class="indicador-etiqueta">Asistencia<?= $periodo_elegido === null ? ' (año)' : '' ?></div></div></div></div>
    <div class="col-md-2 col-6"><div class="card tarjeta-indicador"><div class="card-body"><div class="indicador-numero"><?= (int)$r['total'] ?></div><div class="indicador-etiqueta">Días registrados</div></div></div></div>
</div>
<?php if ($resumen_elegido['alerta']): ?>
<div class="alert alert-danger">Alerta: más del 30 % de faltas en este periodo. Acércate a Secretaría General para regularizar la asistencia.</div>
<?php endif; ?>
<h2 class="h5 titulo-seccion">Por bimestre</h2>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Bimestre</th><th>Asistencias</th><th>Tardanzas</th><th>Faltas</th><th>Justificadas</th><th>Total</th><th>% asistencia</th><th>Alerta</th></tr>
    </thead>
    <tbody>
        <?php foreach ($resumenes_periodo as $rp): ?>
        <?php $rr = $rp['datos']['resumen']; ?>
        <tr>
            <td><?= (int)$rp['periodo']['bimestre'] ?>.° bimestre</td>
            <td><?= (int)$rr['asistio'] ?></td>
            <td><?= (int)$rr['tardanza'] ?></td>
            <td><?= (int)$rr['falta'] ?></td>
            <td><?= (int)$rr['justificada'] ?></td>
            <td><?= (int)$rr['total'] ?></td>
            <td><?= $rp['datos']['porcentaje'] === null ? '—' : number_format((float)$rp['datos']['porcentaje'], 1) . '%' ?></td>
            <td><?= $rp['datos']['alerta'] ? '<span class="badge bg-danger">MÁS DEL 30 %</span>' : '<span class="badge bg-success">SIN ALERTA</span>' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($resumenes_periodo)): ?>
        <tr><td colspan="8" class="text-muted">Sin bimestres en el año vigente.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php if ($periodo_elegido !== null): ?>
<h2 class="h5 titulo-seccion">Detalle del <?= (int)$periodo_elegido['bimestre'] ?>.° bimestre</h2>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Fecha</th><th>Estado</th><th>Justificación</th></tr>
    </thead>
    <tbody>
        <?php foreach ($detalle as $d): ?>
        <tr>
            <td><?= htmlspecialchars(date('d/m/Y', strtotime($d['fecha']))) ?></td>
            <td><?= htmlspecialchars($d['estado_asistencia']) ?></td>
            <td><?= htmlspecialchars($d['justificacion_motivo'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($detalle)): ?>
        <tr><td colspan="3" class="text-muted">Sin registros de asistencia en este bimestre.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
