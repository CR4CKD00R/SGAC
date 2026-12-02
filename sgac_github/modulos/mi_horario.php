<?php
// mi_horario.php — Portal de consulta: horario semanal (Fase 4).
// Parrilla de lunes a viernes con los bloques reales de la
// sección: 08:00-13:00 en la mañana y 13:30-18:30 en la tarde,
// con asignatura, docente y aula de la matrícula activa.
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
$horario = [];
if ($matricula !== null) {
    $horario = horarioDeSeccion($pdo, (int)$matricula['id_seccion']);
}

// Parrilla con los bloques reales del turno: la mañana es
// 08:00-13:00 y la tarde 13:30-18:30. Cada bloque se
// identifica por su hora de inicio.
$dias = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];
$bloques = $matricula !== null ? bloquesTurno($matricula['turno'] ?? '') : [];
$celdas = [];
$cursos_parrilla = [];
foreach ($horario as $fila) {
    if (!in_array($fila['dia'], $dias, true)) {
        continue;
    }
    $inicio_bloque = substr($fila['hora_inicio'], 0, 5);
    $celdas[$fila['dia']][$inicio_bloque][] = $fila;
    $cursos_parrilla[$fila['asignatura']] = claseColorCurso($fila['asignatura']);
}
ksort($cursos_parrilla);
$turno_matricula = $matricula !== null ? turnoTexto($matricula['turno'] ?? '') : '';
$rango_turno = $turno_matricula === 'Tarde' ? '13:30 a 18:30' : '08:00 a 13:00';

$estudiante_elegido = null;
foreach ($visibles as $v) {
    if ((int)$v['id_estudiante'] === $id_estudiante) {
        $estudiante_elegido = $v;
    }
}

$titulo_pagina = 'Mi horario';
$menu_activo = 'mi_horario';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Mi horario</h1>
<p class="text-muted">Horario semanal de lunes a viernes<?php if ($turno_matricula !== ''): ?>, turno <?= htmlspecialchars($turno_matricula) ?> (de <?= $rango_turno ?>)<?php endif; ?>, con asignatura, docente y aula.</p>

<?php if (empty($visibles)): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún estudiante. Pídele a Secretaría General que vincule tu cuenta.</div>
<?php else: ?>
<?php if (count($visibles) > 1): ?>
<form method="get" action="mi_horario.php" class="row g-2 mb-3 filtro-auto">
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
<div class="alert alert-warning">Sin matrícula activa en el año vigente: no hay horario para mostrar.</div>
<?php elseif (empty($horario)): ?>
<div class="alert alert-warning">La sección aún no tiene horario registrado.</div>
<?php else: ?>
<div class="tabla-scroll">
<table class="parrilla-horario">
    <thead>
        <tr><th>HORA</th><?php foreach ($dias as $d): ?><th><?= $d ?></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
        <?php $num_bloque = 0; ?>
        <?php foreach ($bloques as [$bi, $bf]): ?>
        <?php $num_bloque++; ?>
        <tr>
            <td class="hora"><?= $num_bloque ?>ª<br><?= $bi ?>–<?= $bf ?></td>
            <?php foreach ($dias as $d): ?>
            <?php $celdas_bloque = $celdas[$d][$bi] ?? []; ?>
            <?php if (empty($celdas_bloque)): ?>
            <td class="libre">Libre</td>
            <?php else: ?>
            <td class="<?= htmlspecialchars(claseColorCurso($celdas_bloque[0]['asignatura'])) ?>">
                <?php foreach ($celdas_bloque as $c): ?>
                <strong><?= htmlspecialchars(mb_strtoupper($c['asignatura'], 'UTF-8')) ?></strong><br>
                <span><?= htmlspecialchars(nombreCompletoFase3($c)) ?></span><br>
                <small><?= htmlspecialchars(aulaConPrefijo($c['aula_asignatura'] !== '' && $c['aula_asignatura'] !== null ? $c['aula_asignatura'] : $c['aula_seccion'])) ?></small><br>
                <?php endforeach; ?>
            </td>
            <?php endif; ?>
            <?php endforeach; ?>
        </tr>
        <?php if ($num_bloque === 2): ?>
        <tr class="recreo"><td colspan="6"><?= htmlspecialchars(recreoTurno($turno_matricula)) ?></td></tr>
        <?php endif; ?>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if (!empty($cursos_parrilla)): ?>
<div class="leyenda">
    <?php foreach ($cursos_parrilla as $nombre_curso => $clase_curso): ?>
    <span><i class="muestra <?= htmlspecialchars($clase_curso) ?>"></i><?= htmlspecialchars($nombre_curso) ?></span>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
