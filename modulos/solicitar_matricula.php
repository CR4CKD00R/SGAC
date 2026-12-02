<?php
// solicitar_matricula.php — Portal de consulta: solicitar matrícula (Fase 4).
// El apoderado solicita la matrícula de uno de sus hijos sin
// matrícula activa en el año vigente, eligiendo grado y
// sección y con motivo. La solicitud queda pendiente hasta
// que Secretaría General la apruebe o la rechace.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
require_once $base_app . '/includes/consulta.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'solicitud_matricula.solicitar');

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

$id_apoderado = idApoderadoSesion($pdo);
$anio_vigente = anioVigenteSistema($pdo);
$tiene_tabla = tieneSolicitudesMatricula($pdo);

// Hijos sin matrícula activa en el año vigente y sin
// solicitud pendiente: los únicos que se pueden solicitar.
$hijos_solicitables = [];
if ($id_apoderado > 0 && $anio_vigente !== null) {
    foreach (hijosDeApoderado($pdo, $id_apoderado) as $h) {
        if (tieneMatriculaEnAnioConsulta($pdo, (int)$h['id_estudiante'], (int)$anio_vigente['id_anio'])) {
            continue;
        }
        if ($tiene_tabla) {
            $stmt = $pdo->prepare("SELECT id FROM tb_solicitud_matricula WHERE id_estudiante = ? AND estado = 'pendiente' LIMIT 1");
            $stmt->execute([(int)$h['id_estudiante']]);
            if ($stmt->fetch()) {
                continue;
            }
        }
        $hijos_solicitables[] = $h;
    }
}

// Grados y secciones del año vigente, para el formulario.
$grados = [];
$secciones_vigentes = [];
if ($anio_vigente !== null) {
    $stmt = $pdo->prepare('SELECT g.id_grado, g.nombre AS grado, n.nombre AS nivel FROM tb_grado g JOIN tb_nivel n ON n.id_nivel = g.id_nivel ORDER BY n.nombre, g.nombre');
    $stmt->execute([]);
    $grados = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre AS seccion, s.id_grado, s.capacidad_max, g.nombre AS grado, n.nombre AS nivel FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE s.id_anio = ? AND s.estado = 1 ORDER BY n.nombre, g.nombre, s.nombre');
    $stmt->execute([(int)$anio_vigente['id_anio']]);
    $secciones_vigentes = $stmt->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'solicitar') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/solicitar_matricula.php');
        exit;
    }
    $destino = BASE_URL . 'modulos/solicitar_matricula.php';
    if (!$tiene_tabla || $id_apoderado <= 0 || $anio_vigente === null) {
        $_SESSION['error'] = 'No se puede registrar la solicitud todavía.';
        header('Location: ' . $destino);
        exit;
    }
    $id_estudiante = (int)($_POST['id_estudiante'] ?? 0);
    $id_grado = (int)($_POST['id_grado'] ?? 0);
    $id_seccion = (int)($_POST['id_seccion'] ?? 0);
    $motivo = trim((string)($_POST['motivo'] ?? ''));
    $error_solicitud = '';
    $solicitable = false;
    foreach ($hijos_solicitables as $h) {
        if ((int)$h['id_estudiante'] === $id_estudiante) {
            $solicitable = true;
        }
    }
    if (!$solicitable) {
        $error_solicitud = 'Ese estudiante no se puede solicitar: no es tu hijo, ya tiene matrícula en el año vigente o ya tiene una solicitud pendiente.';
    }
    $seccion_elegida = null;
    if ($error_solicitud === '') {
        foreach ($secciones_vigentes as $s) {
            if ((int)$s['id_seccion'] === $id_seccion) {
                $seccion_elegida = $s;
            }
        }
        if ($seccion_elegida === null) {
            $error_solicitud = 'La sección no existe o no pertenece al año vigente.';
        } elseif ((int)$seccion_elegida['id_grado'] !== $id_grado) {
            $error_solicitud = 'La sección no pertenece al grado elegido.';
        }
    }
    if ($error_solicitud === '' && $motivo === '') {
        $error_solicitud = 'Escribe el motivo de la solicitud.';
    }
    if ($error_solicitud === '') {
        $stmt = $pdo->prepare('INSERT INTO tb_solicitud_matricula (id_estudiante, id_apoderado, id_grado, id_seccion, motivo) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$id_estudiante, $id_apoderado, $id_grado, $id_seccion, $motivo]);
        $_SESSION['mensaje'] = 'Solicitud registrada. Queda pendiente hasta que Secretaría General la revise.';
    } else {
        $_SESSION['error'] = $error_solicitud;
    }
    header('Location: ' . $destino);
    exit;
}

// Solicitudes propias, con su estado y su resolución.
$solicitudes = [];
if ($tiene_tabla && $id_apoderado > 0) {
    $stmt = $pdo->prepare('SELECT s.id, s.motivo, s.estado, s.fecha_solicitud, s.resuelto_fecha, s.motivo_rechazo, s.id_matricula, e.ap_paterno, e.ap_materno, e.nombres, g.nombre AS grado, n.nombre AS nivel, sec.nombre AS seccion, m.codigo AS codigo_matricula, u.username AS resuelto_por FROM tb_solicitud_matricula s JOIN tb_estudiante e ON e.id_estudiante = s.id_estudiante JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_seccion sec ON sec.id_seccion = s.id_seccion LEFT JOIN tb_matricula m ON m.id_matricula = s.id_matricula LEFT JOIN tb_usuario u ON u.id_usuario = s.resuelto_por WHERE s.id_apoderado = ? ORDER BY s.fecha_solicitud DESC, s.id DESC');
    $stmt->execute([$id_apoderado]);
    $solicitudes = $stmt->fetchAll();
}

$titulo_pagina = 'Solicitar matrícula';
$menu_activo = 'solicitar_matricula';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Solicitar matrícula</h1>
<p class="text-muted">Solicita la matrícula de uno de tus hijos sin matrícula activa en el año <?= $anio_vigente !== null ? (int)$anio_vigente['anio'] : '' ?>. Secretaría General la revisará y te avisará.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$tiene_tabla): ?>
<div class="alert alert-warning">La base aún no tiene el módulo de solicitudes de matrícula.</div>
<?php elseif ($anio_vigente === null): ?>
<div class="alert alert-warning">No hay año escolar vigente.</div>
<?php elseif (empty($hijos_solicitables)): ?>
<div class="alert alert-info">No tienes hijos sin matrícula activa en el año vigente para solicitar. Si ya enviaste una solicitud, espera su revisión.</div>
<?php else: ?>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Nueva solicitud</h2>
        <form method="post" action="solicitar_matricula.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="solicitar">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label" for="id_estudiante">Hijo</label>
                    <select class="form-select" id="id_estudiante" name="id_estudiante" required>
                        <option value="">Elige un hijo</option>
                        <?php foreach ($hijos_solicitables as $h): ?>
                        <option value="<?= (int)$h['id_estudiante'] ?>"><?= htmlspecialchars(nombreCompletoFase3($h)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="id_grado">Grado</label>
                    <select class="form-select" id="id_grado" name="id_grado" required>
                        <option value="">Elige un grado</option>
                        <?php foreach ($grados as $g): ?>
                        <option value="<?= (int)$g['id_grado'] ?>"><?= htmlspecialchars($g['nivel'] . ' - ' . $g['grado']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="id_seccion">Sección</label>
                    <select class="form-select" id="id_seccion" name="id_seccion" required>
                        <option value="">Elige una sección</option>
                        <?php foreach ($secciones_vigentes as $s): ?>
                        <option value="<?= (int)$s['id_seccion'] ?>" data-grado="<?= (int)$s['id_grado'] ?>"><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['seccion'] . ' (' . ($s['capacidad_max'] === null ? 'sin límite' : 'cap. ' . $s['capacidad_max']) . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="mt-2">
                <label class="form-label" for="motivo">Motivo</label>
                <textarea class="form-control" id="motivo" name="motivo" rows="2" maxlength="1000" required placeholder="¿Por qué solicitas la matrícula?"></textarea>
            </div>
            <button class="btn btn-primary mt-2" type="submit">Enviar solicitud</button>
        </form>
    </div>
</div>
<?php endif; ?>

<h2 class="h5 titulo-seccion">Mis solicitudes</h2>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Fecha</th><th>Estudiante</th><th>Grado y sección</th><th>Motivo</th><th>Estado</th><th>Resolución</th></tr>
    </thead>
    <tbody>
        <?php foreach ($solicitudes as $s): ?>
        <tr>
            <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime($s['fecha_solicitud']))) ?></td>
            <td><?= htmlspecialchars(nombreCompletoFase3($s)) ?></td>
            <td><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['seccion']) ?></td>
            <td><?= htmlspecialchars($s['motivo']) ?></td>
            <td><?= $s['estado'] === 'aprobada' ? '<span class="badge bg-success">APROBADA</span>' : ($s['estado'] === 'rechazada' ? '<span class="badge bg-danger">RECHAZADA</span>' : '<span class="badge bg-warning text-dark">PENDIENTE</span>') ?></td>
            <td>
                <?php if ($s['estado'] === 'aprobada'): ?>
                Matrícula <?= htmlspecialchars($s['codigo_matricula'] ?? '') ?>, pendiente de habilitación.
                <?php elseif ($s['estado'] === 'rechazada'): ?>
                Motivo: <?= htmlspecialchars($s['motivo_rechazo'] ?? '') ?>
                <?php else: ?>
                <span class="text-muted">En revisión.</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($solicitudes)): ?>
        <tr><td colspan="6" class="text-muted">Sin solicitudes registradas.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>

<?php require_once $base_app . '/includes/footer.php'; ?>
