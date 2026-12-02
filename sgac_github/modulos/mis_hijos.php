<?php
// mis_hijos.php — Portal de consulta: hijos vinculados (Fase 4).
// El apoderado ve TODOS sus hijos en una lista, cada uno con su
// grado, sección y turno, y desde ahí consulta las notas, la
// asistencia y el horario de cada uno, estén donde estén. Sin
// ninguna restricción por sección, grado o turno: cada hijo se
// consulta por su propia matrícula. El estudiante ve solo su
// propia fila.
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

$rol_sesion = $_SESSION['rol'] ?? '';
$visibles = estudiantesVisiblesConsulta($pdo);
$filas = [];
foreach ($visibles as $v) {
    $mat = matriculaActivaVigente($pdo, (int)$v['id_estudiante']);
    $filas[] = ['estudiante' => $v, 'matricula' => $mat];
}

$titulo_pagina = $rol_sesion === 'estudiante' ? 'Mi información' : 'Mis hijos';
$menu_activo = 'mis_hijos';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1><?= $rol_sesion === 'estudiante' ? 'Mi información' : 'Mis hijos' ?></h1>
<p class="text-muted"><?= $rol_sesion === 'estudiante' ? 'Tu matrícula vigente y tus consultas.' : 'Tus hijos vinculados, cada uno con su grado, sección y turno. Elige uno para consultar sus notas, su asistencia o su horario.' ?></p>

<?php if (empty($filas)): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún estudiante. Pídele a Secretaría General que vincule tu cuenta.</div>
<?php else: ?>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Estudiante</th><th>Grado</th><th>Sección</th><th>Turno</th><th>Matrícula</th><th>Consultar</th></tr>
    </thead>
    <tbody>
        <?php foreach ($filas as $f): ?>
        <?php $e = $f['estudiante']; $m = $f['matricula']; ?>
        <tr>
            <td><?= htmlspecialchars(nombreCompletoFase3($e)) ?><br><small class="text-muted"><?= htmlspecialchars($e['nro_documento']) ?></small></td>
            <td><?= $m === null ? '—' : htmlspecialchars($m['nivel'] . ' - ' . $m['grado']) ?></td>
            <td><?= $m === null ? '—' : htmlspecialchars($m['seccion']) ?></td>
            <td><?= $m === null ? '—' : htmlspecialchars(turnoTexto($m['turno'] ?? '')) ?></td>
            <td><?= $m === null ? '<span class="text-muted">Sin matrícula activa</span>' : htmlspecialchars($m['codigo'] ?? '') ?></td>
            <td>
                <?php if ($m !== null): ?>
                <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/mis_notas.php?hijo=<?= (int)$e['id_estudiante'] ?>">Notas</a>
                <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/mi_asistencia.php?hijo=<?= (int)$e['id_estudiante'] ?>">Asistencia</a>
                <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/mi_horario.php?hijo=<?= (int)$e['id_estudiante'] ?>">Horario</a>
                <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/catalogo_cursos.php?hijo=<?= (int)$e['id_estudiante'] ?>">Cursos</a>
                <?php else: ?>
                <span class="text-muted">Sin matrícula activa</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
