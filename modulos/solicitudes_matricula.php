<?php
// solicitudes_matricula.php — Solicitudes de matrícula (Fase 4).
// Secretaría General las aprueba o las rechaza. Al aprobar se
// crea la matrícula MAT-<año>-<consecutivo> en PENDIENTE de
// habilitación, siguiendo el flujo actual, y se generan las
// cuentas del estudiante y de sus apoderados si aún no las
// tienen. El Director solo las ve en lectura.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
require_once $base_app . '/includes/consulta.php';
require_once $base_app . '/includes/cuentas.php';
exigirLogin();

$pdo = conectarBD();
[$rol_sesion] = rolSesion($pdo);
if (!tienePermiso($pdo, 'solicitud_matricula.resolver') && $rol_sesion !== 'director') {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}
$solo_lectura = $rol_sesion === 'director';
$puede_resolver = !$solo_lectura && $rol_sesion === 'secretaria_general';

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);
$cuentas_mostradas = $_SESSION['cuentas_mostradas'] ?? null;
unset($_SESSION['cuentas_mostradas']);

$tiene_tabla = tieneSolicitudesMatricula($pdo);
$anio_vigente = anioVigenteSistema($pdo);

// Nombre completo con apellidos primero, como en los registros.
function nombreCompletoSolicitud($fila) {
    return trim(($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? '') . ', ' . ($fila['nombres'] ?? ''));
}

// Código de matrícula MAT-<año>-<consecutivo de 3 dígitos>,
// consecutivo por año. Igual que en el módulo de Matrículas.
function generarCodigoMatriculaSolicitud($pdo, $anio) {
    $prefijo = 'MAT-' . (int)$anio . '-';
    $stmt = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(codigo, 10) AS UNSIGNED)) FROM tb_matricula WHERE codigo LIKE ?');
    $stmt->execute([$prefijo . '%']);
    $maximo = (int)$stmt->fetchColumn();
    return $prefijo . str_pad($maximo + 1, 3, '0', STR_PAD_LEFT);
}

// Matriculados activos de una sección (las anuladas liberan la vacante).
function matriculadosSeccionSolicitud($pdo, $id_seccion) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_matricula WHERE id_seccion = ? AND estado = 'activa'");
    $stmt->execute([(int)$id_seccion]);
    return (int)$stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tiene_tabla) {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/solicitudes_matricula.php');
        exit;
    }
    $destino = BASE_URL . 'modulos/solicitudes_matricula.php';
    if (!$puede_resolver) {
        $_SESSION['error'] = 'Solo Secretaría General resuelve las solicitudes de matrícula.';
        header('Location: ' . $destino);
        exit;
    }
    $id_solicitud = (int)($_POST['id'] ?? 0);
    $op = $_POST['op'] ?? '';
    $stmt = $pdo->prepare('SELECT s.*, sec.id_anio, sec.capacidad_max, sec.estado AS seccion_estado FROM tb_solicitud_matricula s JOIN tb_seccion sec ON sec.id_seccion = s.id_seccion WHERE s.id = ? LIMIT 1');
    $stmt->execute([$id_solicitud]);
    $sol = $stmt->fetch();
    if (!$sol) {
        $_SESSION['error'] = 'La solicitud no existe.';
        header('Location: ' . $destino);
        exit;
    }
    if ($sol['estado'] !== 'pendiente') {
        $_SESSION['error'] = 'La solicitud ya fue resuelta.';
        header('Location: ' . $destino);
        exit;
    }
    if ($op === 'aprobar') {
        $error_aprobar = '';
        if ($anio_vigente === null || (int)$sol['id_anio'] !== (int)$anio_vigente['id_anio']) {
            $error_aprobar = 'La sección no pertenece al año escolar vigente.';
        } elseif ((int)$sol['seccion_estado'] !== 1) {
            $error_aprobar = 'La sección está inactiva.';
        } elseif (tieneMatriculaEnAnioConsulta($pdo, (int)$sol['id_estudiante'], (int)$sol['id_anio'])) {
            $error_aprobar = 'El estudiante ya tiene matrícula en ese año.';
        } elseif ($sol['capacidad_max'] !== null && matriculadosSeccionSolicitud($pdo, (int)$sol['id_seccion']) >= (int)$sol['capacidad_max']) {
            $error_aprobar = 'La sección ya no tiene vacantes.';
        }
        if ($error_aprobar !== '') {
            $_SESSION['error'] = $error_aprobar;
            header('Location: ' . $destino);
            exit;
        }
        try {
            $pdo->beginTransaction();
            if (tieneMatriculaEnAnioConsulta($pdo, (int)$sol['id_estudiante'], (int)$sol['id_anio'])) {
                throw new RuntimeException('El estudiante ya tiene matrícula en ese año.');
            }
            $codigo = generarCodigoMatriculaSolicitud($pdo, (int)$anio_vigente['anio']);
            $stmt = $pdo->prepare("INSERT INTO tb_matricula (id_estudiante, id_seccion, codigo, fecha_matricula, estado) VALUES (?, ?, ?, ?, 'activa')");
            $stmt->execute([(int)$sol['id_estudiante'], (int)$sol['id_seccion'], $codigo, date('Y-m-d')]);
            $id_matricula = (int)$pdo->lastInsertId();
            $stmt = $pdo->prepare("UPDATE tb_solicitud_matricula SET estado = 'aprobada', resuelto_por = ?, resuelto_fecha = NOW(), id_matricula = ? WHERE id = ?");
            $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0), $id_matricula, $id_solicitud]);
            $cuentas = [];
            $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
            $stmt->execute([(int)$sol['id_estudiante']]);
            $est = $stmt->fetch();
            $cuenta_est = generarCuentaEstudiante($pdo, (int)$sol['id_estudiante']);
            if ($cuenta_est !== false) {
                $cuentas[] = ['tipo' => 'estudiante', 'nombre' => nombreCompletoSolicitud($est), 'usuario' => $cuenta_est['usuario'], 'clave' => $cuenta_est['clave_temporal']];
            }
            $stmt = $pdo->prepare('SELECT a.id_apoderado, a.ap_paterno, a.ap_materno, a.nombres FROM tb_apoderado_estudiante ae JOIN tb_apoderado a ON a.id_apoderado = ae.id_apoderado WHERE ae.id_estudiante = ? AND a.estado = 1');
            $stmt->execute([(int)$sol['id_estudiante']]);
            foreach ($stmt->fetchAll() as $apo) {
                $cuenta_apo = generarCuentaApoderado($pdo, (int)$apo['id_apoderado']);
                if ($cuenta_apo !== false) {
                    $cuentas[] = ['tipo' => 'apoderado', 'nombre' => nombreCompletoSolicitud($apo), 'usuario' => $cuenta_apo['usuario'], 'clave' => $cuenta_apo['clave_temporal']];
                }
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error'] = 'No se pudo crear la matrícula.';
            header('Location: ' . $destino);
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error'] = $e->getMessage();
            header('Location: ' . $destino);
            exit;
        }
        if (!empty($cuentas)) {
            $_SESSION['cuentas_mostradas'] = $cuentas;
        }
        $_SESSION['mensaje'] = 'Solicitud aprobada. Matrícula ' . $codigo . ' creada, pendiente de habilitación.' . (empty($cuentas) ? '' : ' Se generaron cuentas nuevas: entrégalas en persona, las claves solo se muestran una vez.');
        header('Location: ' . $destino);
        exit;
    }
    if ($op === 'rechazar') {
        $motivo_rechazo = trim((string)($_POST['motivo_rechazo'] ?? ''));
        if ($motivo_rechazo === '') {
            $_SESSION['error'] = 'Escribe el motivo del rechazo.';
            header('Location: ' . $destino);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE tb_solicitud_matricula SET estado = 'rechazada', resuelto_por = ?, resuelto_fecha = NOW(), motivo_rechazo = ? WHERE id = ?");
        $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0), $motivo_rechazo, $id_solicitud]);
        $_SESSION['mensaje'] = 'Solicitud rechazada con el motivo registrado.';
        header('Location: ' . $destino);
        exit;
    }
}

// Lista con filtro por estado.
$filtro_estado = $_GET['estado'] ?? '';
if (!in_array($filtro_estado, ['', 'pendiente', 'aprobada', 'rechazada'], true)) {
    $filtro_estado = '';
}
$solicitudes = [];
$pendientes = 0;
if ($tiene_tabla) {
    $condicion = $filtro_estado === '' ? '' : "WHERE s.estado = '" . $filtro_estado . "'";
    $stmt = $pdo->query("SELECT COUNT(*) FROM tb_solicitud_matricula s WHERE s.estado = 'pendiente'");
    $pendientes = (int)$stmt->fetchColumn();
    $stmt = $pdo->query('SELECT s.id, s.motivo, s.estado, s.fecha_solicitud, s.resuelto_fecha, s.motivo_rechazo, s.id_matricula, e.ap_paterno, e.ap_materno, e.nombres, a.ap_paterno AS apo_paterno, a.ap_materno AS apo_materno, a.nombres AS apo_nombres, a.dni AS apo_dni, g.nombre AS grado, n.nombre AS nivel, sec.nombre AS seccion, m.codigo AS codigo_matricula, u.username AS resuelto_por FROM tb_solicitud_matricula s JOIN tb_estudiante e ON e.id_estudiante = s.id_estudiante JOIN tb_apoderado a ON a.id_apoderado = s.id_apoderado JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_seccion sec ON sec.id_seccion = s.id_seccion LEFT JOIN tb_matricula m ON m.id_matricula = s.id_matricula LEFT JOIN tb_usuario u ON u.id_usuario = s.resuelto_por ' . $condicion . ' ORDER BY s.fecha_solicitud DESC, s.id DESC');
    $solicitudes = $stmt->fetchAll();
}

$titulo_pagina = 'Solicitudes de matrícula';
$menu_activo = 'solicitudes_matricula';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Solicitudes de matrícula</h1>
<p class="text-muted">Solicitudes de los apoderados. Al aprobar se crea la matrícula en pendiente de habilitación; al rechazar queda registrado el motivo.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($cuentas_mostradas !== null): ?>
<div class="alert alert-warning">
    <strong>Cuentas generadas con esta matrícula:</strong><br>
    <?php foreach ($cuentas_mostradas as $c): ?>
    <?= $c['tipo'] === 'apoderado' ? 'Apoderado' : 'Estudiante' ?> <?= htmlspecialchars($c['nombre']) ?> — Usuario: <strong><?= htmlspecialchars($c['usuario']) ?></strong>, clave temporal: <strong><?= htmlspecialchars($c['clave']) ?></strong><br>
    <?php endforeach; ?>
    Entrégalas en persona: no se volverán a mostrar.
</div>
<?php endif; ?>
<?php if ($solo_lectura): ?>
<div class="alert alert-info">Solo lectura: la resolución de solicitudes corresponde a Secretaría General.</div>
<?php endif; ?>
<?php if (!$tiene_tabla): ?>
<div class="alert alert-warning">La base aún no tiene el módulo de solicitudes de matrícula.</div>
<?php else: ?>
<?php if ($pendientes > 0): ?>
<div class="alert alert-warning">Hay <strong><?= $pendientes ?></strong> solicitud<?= $pendientes === 1 ? '' : 'es' ?> pendiente<?= $pendientes === 1 ? '' : 's' ?> de resolver.</div>
<?php endif; ?>
<form method="get" action="solicitudes_matricula.php" class="row g-2 mb-3">
    <div class="col-md-3">
        <label class="form-label" for="estado">Estado</label>
        <select class="form-select" id="estado" name="estado">
            <option value=""<?= $filtro_estado === '' ? ' selected' : '' ?>>Todas</option>
            <option value="pendiente"<?= $filtro_estado === 'pendiente' ? ' selected' : '' ?>>Pendientes</option>
            <option value="aprobada"<?= $filtro_estado === 'aprobada' ? ' selected' : '' ?>>Aprobadas</option>
            <option value="rechazada"<?= $filtro_estado === 'rechazada' ? ' selected' : '' ?>>Rechazadas</option>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Filtrar</button>
    </div>
</form>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Fecha</th><th>Estudiante</th><th>Apoderado</th><th>Grado y sección</th><th>Motivo</th><th>Estado</th><th>Resolución</th><?php if ($puede_resolver): ?><th>Acciones</th><?php endif; ?></tr>
    </thead>
    <tbody>
        <?php foreach ($solicitudes as $s): ?>
        <tr>
            <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime($s['fecha_solicitud']))) ?></td>
            <td><?= htmlspecialchars(nombreCompletoSolicitud($s)) ?></td>
            <td><?= htmlspecialchars(trim(($s['apo_paterno'] ?? '') . ' ' . ($s['apo_materno'] ?? '') . ', ' . ($s['apo_nombres'] ?? ''))) ?><br><small class="text-muted"><?= htmlspecialchars($s['apo_dni']) ?></small></td>
            <td><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['seccion']) ?></td>
            <td><?= htmlspecialchars($s['motivo']) ?></td>
            <td><?= $s['estado'] === 'aprobada' ? '<span class="badge bg-success">APROBADA</span>' : ($s['estado'] === 'rechazada' ? '<span class="badge bg-danger">RECHAZADA</span>' : '<span class="badge bg-warning text-dark">PENDIENTE</span>') ?></td>
            <td>
                <?php if ($s['estado'] === 'aprobada'): ?>
                Matrícula <?= htmlspecialchars($s['codigo_matricula'] ?? '') ?>.<br><small class="text-muted"><?= htmlspecialchars($s['resuelto_por'] ?? '') ?> · <?= htmlspecialchars($s['resuelto_fecha'] ?? '') ?></small>
                <?php elseif ($s['estado'] === 'rechazada'): ?>
                Motivo: <?= htmlspecialchars($s['motivo_rechazo'] ?? '') ?><br><small class="text-muted"><?= htmlspecialchars($s['resuelto_por'] ?? '') ?> · <?= htmlspecialchars($s['resuelto_fecha'] ?? '') ?></small>
                <?php else: ?>
                <span class="text-muted">Pendiente.</span>
                <?php endif; ?>
            </td>
            <?php if ($puede_resolver): ?>
            <td>
                <?php if ($s['estado'] === 'pendiente'): ?>
                <form method="post" action="solicitudes_matricula.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="aprobar">
                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <button class="btn btn-sm btn-success" type="submit">Aprobar</button>
                </form>
                <form method="post" action="solicitudes_matricula.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="rechazar">
                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <input class="form-control form-control-sm d-inline w-auto" type="text" name="motivo_rechazo" placeholder="Motivo del rechazo" maxlength="500" required>
                    <button class="btn btn-sm btn-danger" type="submit">Rechazar</button>
                </form>
                <?php endif; ?>
            </td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($solicitudes)): ?>
        <tr><td colspan="<?= $puede_resolver ? 8 : 7 ?>" class="text-muted">Sin solicitudes para este filtro.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
