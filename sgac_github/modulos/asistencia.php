<?php
// asistencia.php — Control diario de asistencia (HU-10/11).
// Por fecha, sección y docente: lista de matriculados activos
// con estado por defecto asistio. Estados: asistio, tardanza,
// falta y justificada. Una sola asistencia por matrícula y
// fecha: al guardar de nuevo el mismo día se actualiza, no se
// duplica. Una falta puede justificarse después, con motivo y
// con quién la justifica. Alerta de inasistencia mayor al 30 %
// por estudiante en el bimestre: solo las faltas cuentan, una
// falta justificada no cuenta como inasistencia para la alerta.
// Solo el Docente registra, solo de sus secciones asignadas
// en su horario. Director, Secretaría General y Administrativo
// solo ven. Apoderado y estudiante no entran.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'asistencia.ver');
[$rol_sesion] = rolSesion($pdo);
$puede_registrar = tienePermiso($pdo, 'asistencia.registrar');
$id_usuario_sesion = (int)($_SESSION['id_usuario'] ?? 0);
$id_personal_propio = $rol_sesion === 'docente' ? idPersonalSesion($pdo) : 0;

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Estados de asistencia de la base.
function estadosAsistencia() {
    return ['asistio' => 'Asistió', 'tardanza' => 'Tardanza', 'falta' => 'Falta', 'justificada' => 'Justificada'];
}

$anio_vigente = anioVigenteSistema($pdo);
$periodos = $anio_vigente !== null ? periodosDeAnio($pdo, (int)$anio_vigente['id_anio']) : [];

// Vista de alerta del panel (?alerta=1): la lista directa de
// los estudiantes con más del 30 % de inasistencias en el año
// vigente, sin buscar sección. Es la misma lista que cuenta
// el panel.
$modo_alerta = isset($_GET['alerta']) && $_GET['alerta'] === '1';
$alerta_anio = $modo_alerta ? estudiantesEnAlertaAnio($pdo) : [];
$puede_ver_ficha = tienePermiso($pdo, 'estudiantes.ver');

// Secciones del año vigente: el docente solo las suyas.
if ($rol_sesion === 'docente') {
    $secciones = seccionesDocente($pdo, $id_personal_propio);
} else {
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.estado = 1 ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
    $stmt->execute([]);
    $secciones = $stmt->fetchAll();
}

$id_seccion = (int)($_GET['seccion'] ?? $_POST['seccion'] ?? 0);
$fecha = $_GET['fecha'] ?? $_POST['fecha'] ?? date('Y-m-d');
$d_fecha = DateTime::createFromFormat('Y-m-d', $fecha);
if (!$d_fecha || $d_fecha->format('Y-m-d') !== $fecha) {
    $fecha = date('Y-m-d');
}
$id_periodo_alerta = (int)($_GET['periodo'] ?? $_POST['periodo'] ?? 0);

// Datos de la sección elegida.
$seccion_elegida = null;
if ($id_seccion > 0) {
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, s.id_grado, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.id_seccion = ? LIMIT 1');
    $stmt->execute([$id_seccion]);
    $seccion_elegida = $stmt->fetch();
    if (!$seccion_elegida) {
        $id_seccion = 0;
    } elseif ($rol_sesion === 'docente' && !docenteEnSeccion($pdo, $id_personal_propio, $id_seccion)) {
        $error = 'Esa sección no está asignada a ti en el horario.';
        $id_seccion = 0;
        $seccion_elegida = null;
    }
}
$periodo_alerta = null;
foreach ($periodos as $p) {
    if ((int)$p['id_periodo'] === $id_periodo_alerta) {
        $periodo_alerta = $p;
    }
}
if ($periodo_alerta === null) {
    $id_periodo_alerta = 0;
}

// Sin bimestre elegido, se usa el bimestre que contiene la
// fecha elegida, para que la lista cargue sola al abrir el día.
if ($periodo_alerta === null) {
    foreach ($periodos as $p) {
        if ($fecha >= $p['fecha_inicio'] && $fecha <= $p['fecha_fin']) {
            $periodo_alerta = $p;
            $id_periodo_alerta = (int)$p['id_periodo'];
            break;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/asistencia.php');
        exit;
    }
    $destino = BASE_URL . 'modulos/asistencia.php?seccion=' . $id_seccion . '&fecha=' . $fecha . ($id_periodo_alerta > 0 ? '&periodo=' . $id_periodo_alerta : '');
    if (($_POST['op'] ?? '') === 'guardar') {
        if (!$puede_registrar) {
            $_SESSION['error'] = 'No tienes permiso para registrar asistencia.';
            header('Location: ' . $destino);
            exit;
        }
        if ($seccion_elegida === null) {
            $_SESSION['error'] = 'Elige una sección antes de guardar.';
            header('Location: ' . BASE_URL . 'modulos/asistencia.php');
            exit;
        }
        if ($rol_sesion === 'docente' && !docenteEnSeccion($pdo, $id_personal_propio, $id_seccion)) {
            $_SESSION['error'] = 'Esa sección no está asignada a ti en el horario. No puedes registrar su asistencia.';
            header('Location: ' . $destino);
            exit;
        }
        if ($fecha > date('Y-m-d')) {
            $_SESSION['error'] = 'La fecha de asistencia no puede ser futura.';
            header('Location: ' . $destino);
            exit;
        }
        $estados_post = $_POST['estado'] ?? [];
        $obs_post = $_POST['observaciones'] ?? [];
        $stmt = $pdo->prepare("SELECT m.id_matricula FROM tb_matricula m WHERE m.id_seccion = ? AND m.estado = 'activa'");
        $stmt->execute([$id_seccion]);
        $matriculados = $stmt->fetchAll();
        $guardados = 0;
        $errores = [];
        try {
            $pdo->beginTransaction();
            foreach ($matriculados as $mat) {
                $id_mat = (int)$mat['id_matricula'];
                $estado = $estados_post[$id_mat] ?? 'asistio';
                if (!array_key_exists($estado, estadosAsistencia())) {
                    $errores[] = 'Estado no válido para una matrícula.';
                    continue;
                }
                $obs = trim((string)($obs_post[$id_mat] ?? ''));
                if (mb_strlen($obs) > 255) {
                    $errores[] = 'La observación no puede pasar de 255 caracteres.';
                    continue;
                }
                // Al guardar de nuevo el mismo día se actualiza
                // el registro, no se duplica (UNIQUE por matrícula
                // y fecha). Si el estado deja de ser justificada,
                // se limpian los datos de la justificación.
                if ($estado === 'justificada') {
                    $stmt = $pdo->prepare("INSERT INTO tb_asistencia (id_matricula, fecha, estado_asistencia, observaciones) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE estado_asistencia = VALUES(estado_asistencia), observaciones = VALUES(observaciones)");
                    $stmt->execute([$id_mat, $fecha, $estado, $obs !== '' ? $obs : null]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO tb_asistencia (id_matricula, fecha, estado_asistencia, observaciones) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE estado_asistencia = VALUES(estado_asistencia), observaciones = VALUES(observaciones), justificacion_motivo = NULL, justificacion_por = NULL, justificacion_fecha = NULL");
                    $stmt->execute([$id_mat, $fecha, $estado, $obs !== '' ? $obs : null]);
                }
                $guardados++;
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error'] = 'No se pudo guardar la asistencia.';
            header('Location: ' . $destino);
            exit;
        }
        if (!empty($errores)) {
            $_SESSION['error'] = 'Asistencia guardada en parte: ' . implode(' ', array_unique($errores));
        } else {
            $_SESSION['mensaje'] = 'Asistencia del ' . date('d/m/Y', strtotime($fecha)) . ' guardada: ' . $guardados . ' registro' . ($guardados === 1 ? '' : 's') . '.';
        }
        header('Location: ' . $destino);
        exit;
    } elseif (($_POST['op'] ?? '') === 'justificar') {
        // Justificar una falta: solo el docente de la sección,
        // Secretaría General o el director. Motivo obligatorio.
        $id_asistencia = (int)($_POST['id_asistencia'] ?? 0);
        $motivo = trim($_POST['motivo'] ?? '');
        if ($motivo === '') {
            $_SESSION['error'] = 'El motivo de la justificación es obligatorio.';
            header('Location: ' . $destino);
            exit;
        }
        if (mb_strlen($motivo) > 255) {
            $_SESSION['error'] = 'El motivo no puede pasar de 255 caracteres.';
            header('Location: ' . $destino);
            exit;
        }
        $stmt = $pdo->prepare("SELECT a.id_asistencia, a.id_matricula, a.estado_asistencia, a.fecha, m.id_seccion FROM tb_asistencia a JOIN tb_matricula m ON m.id_matricula = a.id_matricula WHERE a.id_asistencia = ? LIMIT 1");
        $stmt->execute([$id_asistencia]);
        $fila = $stmt->fetch();
        if (!$fila) {
            $_SESSION['error'] = 'El registro de asistencia no existe.';
            header('Location: ' . $destino);
            exit;
        }
        if ($fila['estado_asistencia'] !== 'falta') {
            $_SESSION['error'] = 'Solo se puede justificar una falta. Este registro está como ' . $fila['estado_asistencia'] . '.';
            header('Location: ' . $destino);
            exit;
        }
        $permitido = in_array($rol_sesion, ['secretaria_general', 'director'], true)
            || ($rol_sesion === 'docente' && docenteEnSeccion($pdo, $id_personal_propio, (int)$fila['id_seccion']));
        if (!$permitido) {
            $_SESSION['error'] = 'No tienes permiso para justificar faltas de esa sección.';
            header('Location: ' . $destino);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE tb_asistencia SET estado_asistencia = 'justificada', justificacion_motivo = ?, justificacion_por = ?, justificacion_fecha = NOW() WHERE id_asistencia = ? AND estado_asistencia = 'falta'");
        $stmt->execute([$motivo, $id_usuario_sesion, $id_asistencia]);
        if ($stmt->rowCount() === 0) {
            $_SESSION['error'] = 'La falta ya fue justificada por otra persona.';
        } else {
            $_SESSION['mensaje'] = 'Falta del ' . date('d/m/Y', strtotime($fila['fecha'])) . ' justificada.';
        }
        header('Location: ' . $destino);
        exit;
    }
}

// Lista de la sección elegida con su asistencia de la fecha.
$estudiantes = [];
$asistencia_fecha = [];
if ($seccion_elegida !== null) {
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_seccion = ? AND m.estado = 'activa' ORDER BY e.ap_paterno, e.ap_materno, e.nombres");
    $stmt->execute([$id_seccion]);
    $estudiantes = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT id_asistencia, id_matricula, estado_asistencia, observaciones, justificacion_motivo, justificacion_por, justificacion_fecha FROM tb_asistencia WHERE fecha = ?');
    $stmt->execute([$fecha]);
    foreach ($stmt->fetchAll() as $a) {
        $asistencia_fecha[(int)$a['id_matricula']] = $a;
    }
}
$puede_aqui = $seccion_elegida !== null && $puede_registrar
    && ($rol_sesion !== 'docente' || docenteEnSeccion($pdo, $id_personal_propio, $id_seccion));
// Justificar una falta: el docente de la sección, Secretaría
// General o el director. El administrativo solo ve.
$puede_justificar = in_array($rol_sesion, ['secretaria_general', 'director'], true)
    || ($rol_sesion === 'docente' && $id_seccion > 0 && docenteEnSeccion($pdo, $id_personal_propio, $id_seccion));
// Formularios de justificación por falta: se recogen en la
// tabla y se imprimen fuera del formulario principal.
$justificar_forms = [];

// Alerta de inasistencia mayor al 30 % en la sección y el
// bimestre elegidos (si hay bimestre elegido).
$alerta = null;
if ($seccion_elegida !== null && $periodo_alerta !== null) {
    $alerta = estudiantesEnAlerta($pdo, $id_seccion, $periodo_alerta);
}

// Quién justificó cada falta justificada (nombre de usuario).
$justificadores = [];
foreach ($asistencia_fecha as $a) {
    if (!empty($a['justificacion_por']) && !isset($justificadores[(int)$a['justificacion_por']])) {
        $stmt = $pdo->prepare('SELECT username FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
        $stmt->execute([(int)$a['justificacion_por']]);
        $f = $stmt->fetch();
        $justificadores[(int)$a['justificacion_por']] = $f ? $f['username'] : '';
    }
}

$titulo_pagina = 'Asistencia';
$menu_activo = 'asistencia';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Asistencia</h1>
<p class="text-muted">Control diario de asistencia por sección y fecha. Al guardar de nuevo el mismo día se actualiza el registro, no se duplica.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$puede_registrar): ?>
<div class="alert alert-info">Solo ves la asistencia: registrarla corresponde al docente de la sección.</div>
<?php endif; ?>
<?php if ($rol_sesion === 'docente' && $id_personal_propio === 0): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún docente, por eso no ves secciones ni puedes registrar asistencia. Pídele al Director o a Secretaría General que vincule tu cuenta a tu registro de Personal en Usuarios, o que te cree el acceso desde Docentes → Crear acceso.</div>
<?php elseif ($rol_sesion === 'docente' && empty($secciones)): ?>
<div class="alert alert-warning">Tu cuenta está vinculada, pero no tienes secciones asignadas en el horario. Pídele al Director o a Secretaría General que te asigne secciones en Asignaturas y Horarios.</div>
<?php endif; ?>

<?php if ($modo_alerta): ?>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Estudiantes con más del 30 % de inasistencias · Año vigente</h2>
        <p class="text-muted">La misma lista que cuenta el panel: cada estudiante una sola vez, con el bimestre en que superó el 30 % de inasistencias. Las faltas justificadas no cuentan como inasistencia para la alerta.</p>
        <?php if (empty($alerta_anio)): ?>
        <p class="text-muted">Ningún estudiante supera el 30 % de inasistencias en el año vigente.</p>
        <?php else: ?>
        <div class="alert alert-danger">Hay <strong><?= count($alerta_anio) ?></strong> estudiante<?= count($alerta_anio) === 1 ? '' : 's' ?> con más del 30 % de inasistencias en el año vigente.</div>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead><tr><th>Estudiante</th><th>Sección</th><th>Inasistencia</th><th>Bimestre</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($alerta_anio as $al): ?>
                <tr>
                    <td><?= htmlspecialchars(nombreCompletoFase3($al)) ?></td>
                    <td><?= htmlspecialchars($al['nivel'] . ' - ' . $al['grado'] . ' ' . $al['seccion']) ?></td>
                    <td><span class="badge bg-danger"><?= htmlspecialchars($al['porcentaje']) ?> %</span></td>
                    <td><?= (int)$al['bimestre'] ?>.° bimestre</td>
                    <td><?php if ($puede_ver_ficha): ?><a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=<?= (int)$al['id_estudiante'] ?>">Ver ficha</a><?php else: ?><a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/asistencia.php?seccion=<?= (int)$al['id_seccion'] ?>">Ver asistencia</a><?php endif; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/asistencia.php">Volver a Asistencia</a>
    </div>
</div>
<?php else: ?>
<form method="get" action="asistencia.php" class="row g-2 mb-3 filtro-auto">
    <div class="col-md-5">
        <label class="form-label" for="seccion">Sección</label>
        <select class="form-select" id="seccion" name="seccion">
            <option value="">Elige una sección</option>
            <?php foreach ($secciones as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $id_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="fecha">Fecha</label>
        <input class="form-control" type="date" id="fecha" name="fecha" value="<?= htmlspecialchars($fecha) ?>" max="<?= date('Y-m-d') ?>">
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Ver</button>
    </div>
</form>

<?php if ($seccion_elegida !== null): ?>
<p><strong><?= htmlspecialchars($seccion_elegida['nivel'] . ' - ' . $seccion_elegida['grado'] . ' ' . $seccion_elegida['nombre']) ?></strong> · <?= htmlspecialchars(date('d/m/Y', strtotime($fecha))) ?></p>
<form method="post" action="asistencia.php">
    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
    <input type="hidden" name="op" value="guardar">
    <input type="hidden" name="seccion" value="<?= $id_seccion ?>">
    <input type="hidden" name="fecha" value="<?= htmlspecialchars($fecha) ?>">
    <input type="hidden" name="periodo" value="<?= $id_periodo_alerta ?>">
    <div class="tabla-scroll">
    <table class="table table-striped">
        <thead>
            <tr><th>Estudiante</th><th>Estado</th><th>Observaciones</th><th>Justificación</th></tr>
        </thead>
        <tbody>
            <?php foreach ($estudiantes as $est): ?>
            <?php $id_mat = (int)$est['id_matricula']; $reg = $asistencia_fecha[$id_mat] ?? null; $estado_actual = $reg['estado_asistencia'] ?? 'asistio'; ?>
            <tr>
                <td><?= htmlspecialchars(nombreCompletoFase3($est)) ?><br><small class="text-muted"><?= htmlspecialchars($est['nro_documento']) ?></small></td>
                <td>
                    <select class="form-select" name="estado[<?= $id_mat ?>]"<?= !$puede_aqui ? ' disabled' : '' ?>>
                        <?php foreach (estadosAsistencia() as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= $estado_actual === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td><input class="form-control" type="text" name="observaciones[<?= $id_mat ?>]" maxlength="255" value="<?= htmlspecialchars($reg['observaciones'] ?? '') ?>"<?= !$puede_aqui ? ' disabled' : '' ?>></td>
                <td>
                    <?php if ($reg !== null && $reg['estado_asistencia'] === 'justificada'): ?>
                    <span class="badge bg-info text-dark">JUSTIFICADA</span><br>
                    <small><?= htmlspecialchars($reg['justificacion_motivo'] ?? '') ?></small>
                    <?php if (!empty($reg['justificacion_por'])): ?><br><small class="text-muted">Por <?= htmlspecialchars($justificadores[(int)$reg['justificacion_por']] ?? '') ?> · <?= htmlspecialchars($reg['justificacion_fecha'] ?? '') ?></small><?php endif; ?>
                    <?php elseif ($reg !== null && $reg['estado_asistencia'] === 'falta'): ?>
                    <?php if ($puede_justificar): ?>
                    <?php $justificar_forms[] = (int)$reg['id_asistencia']; ?>
                    <input class="form-control form-control-sm" type="text" name="motivo" form="form-justificar-<?= (int)$reg['id_asistencia'] ?>" maxlength="255" placeholder="Motivo de la justificación" required>
                    <button class="btn btn-sm btn-primary mt-1" type="submit" form="form-justificar-<?= (int)$reg['id_asistencia'] ?>">Guardar justificación</button>
                    <?php else: ?>
                    <span class="text-muted">—</span>
                    <?php endif; ?>
                    <?php else: ?>
                    <span class="text-muted">—</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($estudiantes)): ?>
            <tr><td colspan="4" class="text-muted">Sin estudiantes matriculados activos en esta sección.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php if ($puede_aqui): ?>
    <button class="btn btn-primary" type="submit">Guardar asistencia</button>
    <?php endif; ?>
</form>
<?php foreach ($justificar_forms as $id_just): ?>
<form id="form-justificar-<?= $id_just ?>" method="post" action="asistencia.php" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
    <input type="hidden" name="op" value="justificar">
    <input type="hidden" name="seccion" value="<?= $id_seccion ?>">
    <input type="hidden" name="fecha" value="<?= htmlspecialchars($fecha) ?>">
    <input type="hidden" name="periodo" value="<?= $id_periodo_alerta ?>">
    <input type="hidden" name="id_asistencia" value="<?= $id_just ?>">
</form>
<?php endforeach; ?>

<div class="card mt-4">
    <div class="card-body">
        <h2 class="h5">Alerta de inasistencia mayor al 30 %</h2>
        <form method="get" action="asistencia.php" class="row g-2 mb-3 filtro-auto">
            <input type="hidden" name="seccion" value="<?= $id_seccion ?>">
            <input type="hidden" name="fecha" value="<?= htmlspecialchars($fecha) ?>">
            <div class="col-md-4">
                <label class="form-label" for="periodo">Bimestre</label>
                <select class="form-select" id="periodo" name="periodo">
                    <option value="">Elige un bimestre</option>
                    <?php foreach ($periodos as $p): ?>
                    <option value="<?= (int)$p['id_periodo'] ?>"<?= $id_periodo_alerta === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Ver</button>
            </div>
        </form>
        <?php if ($alerta === null): ?>
        <p class="text-muted">Elige un bimestre para ver los estudiantes con más del 30 % de inasistencias en esta sección. Las faltas justificadas no cuentan como inasistencia para la alerta.</p>
        <?php elseif ($alerta['dias'] === 0): ?>
        <p class="text-muted">Aún no hay días de asistencia registrados en este bimestre para esta sección.</p>
        <?php elseif (empty($alerta['estudiantes'])): ?>
        <p class="text-muted">Ningún estudiante supera el 30 % de inasistencias en este bimestre (<?= (int)$alerta['dias'] ?> días registrados).</p>
        <?php else: ?>
        <div class="alert alert-danger">Hay <strong><?= count($alerta['estudiantes']) ?></strong> estudiante<?= count($alerta['estudiantes']) === 1 ? '' : 's' ?> con más del 30 % de inasistencias en el <?= (int)$periodo_alerta['bimestre'] ?>.° bimestre (<?= (int)$alerta['dias'] ?> días registrados).</div>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead><tr><th>Estudiante</th><th>Faltas</th><th>Días registrados</th><th>Inasistencia</th></tr></thead>
            <tbody>
                <?php foreach ($alerta['estudiantes'] as $al): ?>
                <tr>
                    <td><?= htmlspecialchars(nombreCompletoFase3($al)) ?></td>
                    <td><?= (int)$al['faltas'] ?></td>
                    <td><?= (int)$al['dias'] ?></td>
                    <td><span class="badge bg-danger"><?= htmlspecialchars($al['porcentaje']) ?> %</span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
