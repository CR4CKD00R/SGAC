<?php
// catalogo_cursos.php — Portal de consulta: catálogo de cursos (Fase 4).
// Asignaturas del grado del estudiante, con su docente y sus
// horas semanales. El apoderado lo ve por cada uno de sus hijos.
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

$matricula = $id_estudiante > 0 ? matriculaActivaVigente($pdo, $id_estudiante) : null;
$cursos = [];
if ($matricula !== null) {
    $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = ? AND id_anio = ? AND estado = 1 ORDER BY nombre');
    $stmt->execute([(int)$matricula['id_grado'], (int)$matricula['id_anio']]);
    foreach ($stmt->fetchAll() as $a) {
        $a['docente'] = docenteDeAsignatura($pdo, (int)$a['id_asignatura'], (int)$matricula['id_seccion']);
        $a['horas'] = horasSemanalesAsignaturaSeccion($pdo, (int)$a['id_asignatura'], (int)$matricula['id_seccion']);
        $cursos[] = $a;
    }
}

$estudiante_elegido = null;
foreach ($visibles as $v) {
    if ((int)$v['id_estudiante'] === $id_estudiante) {
        $estudiante_elegido = $v;
    }
}

$titulo_pagina = 'Catálogo de cursos';
$menu_activo = 'catalogo';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Catálogo de cursos</h1>
<p class="text-muted">Asignaturas del grado del estudiante, con su docente y sus horas semanales.</p>

<?php if (empty($visibles)): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún estudiante. Pídele a Secretaría General que vincule tu cuenta.</div>
<?php else: ?>
<?php if (count($visibles) > 1): ?>
<form method="get" action="catalogo_cursos.php" class="row g-2 mb-3 filtro-auto">
    <div class="col-md-4">
        <label class="form-label" for="hijo">Estudiante</label>
        <select class="form-select" id="hijo" name="hijo">
            <?php foreach ($visibles as $v): ?>
            <option value="<?= (int)$v['id_estudiante'] ?>"<?= $id_estudiante === (int)$v['id_estudiante'] ? ' selected' : '' ?>><?= htmlspecialchars(nombreCompletoFase3($v)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
</form>
<?php endif; ?>
<?php if ($estudiante_elegido !== null): ?>
<p><strong><?= htmlspecialchars(nombreCompletoFase3($estudiante_elegido)) ?></strong><?php if ($matricula !== null): ?> · <?= htmlspecialchars($matricula['nivel'] . ' - ' . $matricula['grado'] . ' ' . $matricula['seccion']) ?> · Matrícula <?= htmlspecialchars($matricula['codigo'] ?? '') ?><?php endif; ?></p>
<?php endif; ?>
<?php if ($matricula === null): ?>
<div class="alert alert-warning">Sin matrícula activa en el año vigente: no hay catálogo para mostrar.</div>
<?php else: ?>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Código</th><th>Asignatura</th><th>Docente</th><th>Horas semanales</th></tr>
    </thead>
    <tbody>
        <?php foreach ($cursos as $c): ?>
        <tr>
            <td><?= htmlspecialchars($c['codigo']) ?></td>
            <td><?= htmlspecialchars($c['nombre']) ?></td>
            <td><?= $c['docente'] !== '' ? htmlspecialchars($c['docente']) : '<span class="text-muted">Sin asignar</span>' ?></td>
            <td><?= $c['horas'] > 0 ? htmlspecialchars(number_format((float)$c['horas'], 0)) : '—' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($cursos)): ?>
        <tr><td colspan="4" class="text-muted">Sin asignaturas registradas para este grado.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
