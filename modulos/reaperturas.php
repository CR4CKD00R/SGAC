<?php
// reaperturas.php — Solicitudes de reapertura de notas
// cerradas por el docente.
// El docente cierra sus notas en Notas y pide reabrirlas
// con un motivo obligatorio, justificando por qué reabre
// notas de un tiempo que ya terminó. Tiene 3 días hábiles
// desde el cierre para solicitarlo; fuera de ese plazo la
// solicitud queda marcada fuera de plazo y solo se aprueba
// como excepción expresa. La resuelven el Director o
// Secretaría General. El administrativo no ve ni resuelve
// solicitudes. La consulta de notas no se bloquea: solo su
// modificación.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'reapertura.ver');
[$rol_sesion] = rolSesion($pdo);
$puede_solicitar = tienePermiso($pdo, 'reapertura.solicitar');
$puede_resolver = tienePermiso($pdo, 'reapertura.resolver');
$id_personal_propio = $rol_sesion === 'docente' ? idPersonalSesion($pdo) : 0;
$id_usuario_sesion = (int)($_SESSION['id_usuario'] ?? 0);

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Sin las tablas de la migración 06 no hay cierres ni
// solicitudes: se avisa y no se hace nada más.
$tiene_tablas = tieneCierreDocente($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tiene_tablas) {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/reaperturas.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'solicitar') {
        $id_cierre = (int)($_POST['id_cierre'] ?? 0);
        $motivo = trim((string)($_POST['motivo'] ?? ''));
        if (!$puede_solicitar || $rol_sesion !== 'docente') {
            $_SESSION['error'] = 'Solo el docente puede solicitar la reapertura de sus notas.';
        } elseif ($motivo === '') {
            $_SESSION['error'] = 'El motivo es obligatorio: justifica por qué reabres notas de un tiempo que ya terminó.';
        } elseif (mb_strlen($motivo) > 500) {
            $_SESSION['error'] = 'El motivo no puede pasar de 500 caracteres.';
        } else {
            $stmt = $pdo->prepare('SELECT id_cierre, cerrado_fecha, estado FROM tb_cierre_docente WHERE id_cierre = ? AND id_personal = ? AND cerrado_por = ? LIMIT 1');
            $stmt->execute([$id_cierre, $id_personal_propio, $id_usuario_sesion]);
            $cierre = $stmt->fetch();
            if (!$cierre) {
                $_SESSION['error'] = 'Ese cierre no es tuyo o no existe.';
            } elseif ($cierre['estado'] !== 'cerrado') {
                $_SESSION['error'] = 'Esas notas ya están reabiertas.';
            } elseif (solicitudPendienteCierre($pdo, $id_cierre) !== null) {
                $_SESSION['error'] = 'Ya tienes una solicitud pendiente para esas notas.';
            } else {
                $fuera_plazo = cierreFueraDePlazo($cierre['cerrado_fecha']) ? 1 : 0;
                $stmt = $pdo->prepare('INSERT INTO tb_solicitud_reapertura (id_cierre, solicitado_por, motivo, fuera_plazo) VALUES (?, ?, ?, ?)');
                $stmt->execute([$id_cierre, $id_usuario_sesion, $motivo, $fuera_plazo]);
                $_SESSION['mensaje'] = $fuera_plazo ? 'Solicitud enviada. Está fuera de plazo (más de 3 días hábiles desde el cierre): solo se puede aprobar como excepción.' : 'Solicitud de reapertura enviada. Queda pendiente de autorización.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/reaperturas.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'resolver') {
        $id_solicitud = (int)($_POST['id_solicitud'] ?? 0);
        $decision = $_POST['decision'] ?? '';
        $excepcion = ($_POST['excepcion'] ?? '') === '1';
        if (!$puede_resolver) {
            $_SESSION['error'] = 'Solo el Director o Secretaría General resuelven las solicitudes.';
        } elseif (!in_array($decision, ['aprobar', 'rechazar'], true)) {
            $_SESSION['error'] = 'La decisión no es válida.';
        } else {
            $stmt = $pdo->prepare("SELECT s.id_solicitud, s.id_cierre, s.estado, s.fuera_plazo, c.estado AS estado_cierre FROM tb_solicitud_reapertura s JOIN tb_cierre_docente c ON c.id_cierre = s.id_cierre WHERE s.id_solicitud = ? LIMIT 1");
            $stmt->execute([$id_solicitud]);
            $solicitud = $stmt->fetch();
            if (!$solicitud) {
                $_SESSION['error'] = 'La solicitud no existe.';
            } elseif ($solicitud['estado'] !== 'pendiente') {
                $_SESSION['error'] = 'Esa solicitud ya está resuelta.';
            } elseif ($solicitud['estado_cierre'] !== 'cerrado') {
                $_SESSION['error'] = 'Esas notas ya están reabiertas.';
            } elseif ($decision === 'aprobar' && (int)$solicitud['fuera_plazo'] === 1 && !$excepcion) {
                $_SESSION['error'] = 'Esta solicitud está fuera de plazo: confirma que la autorizas como excepción.';
            } else {
                $pdo->beginTransaction();
                if ($decision === 'aprobar') {
                    $stmt = $pdo->prepare("UPDATE tb_cierre_docente SET estado = 'reabierto' WHERE id_cierre = ?");
                    $stmt->execute([(int)$solicitud['id_cierre']]);
                }
                $stmt = $pdo->prepare("UPDATE tb_solicitud_reapertura SET estado = ?, resuelto_por = ?, resuelto_fecha = NOW(), excepcion = ? WHERE id_solicitud = ?");
                $stmt->execute([$decision === 'aprobar' ? 'aprobada' : 'rechazada', $id_usuario_sesion, ($decision === 'aprobar' && (int)$solicitud['fuera_plazo'] === 1) ? 1 : 0, $id_solicitud]);
                $pdo->commit();
                $_SESSION['mensaje'] = $decision === 'aprobar' ? 'Solicitud aprobada. El docente puede modificar sus notas de nuevo.' : 'Solicitud rechazada. Las notas siguen cerradas.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/reaperturas.php');
        exit;
    }
}

// Solicitudes: el docente solo las suyas; el Director y
// Secretaría General, todas.
$sql_solicitudes = "SELECT s.id_solicitud, s.id_cierre, s.motivo, s.fecha_solicitud, s.fuera_plazo, s.estado, s.excepcion, s.resuelto_fecha, a.nombre AS asignatura, a.codigo AS codigo_asignatura, sec.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, p.bimestre, an.anio, per.ap_paterno, per.ap_materno, per.nombres AS nombres_docente, u.username AS solicitado_por, r.username AS resuelto_por FROM tb_solicitud_reapertura s JOIN tb_cierre_docente c ON c.id_cierre = s.id_cierre JOIN tb_asignatura a ON a.id_asignatura = c.id_asignatura JOIN tb_seccion sec ON sec.id_seccion = c.id_seccion JOIN tb_grado g ON g.id_grado = sec.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_periodo p ON p.id_periodo = c.id_periodo JOIN tb_anio_escolar an ON an.id_anio = p.id_anio JOIN tb_personal per ON per.id_personal = c.id_personal JOIN tb_usuario u ON u.id_usuario = s.solicitado_por LEFT JOIN tb_usuario r ON r.id_usuario = s.resuelto_por";
$params_solicitudes = [];
if ($rol_sesion === 'docente') {
    $sql_solicitudes .= ' WHERE s.solicitado_por = ?';
    $params_solicitudes[] = $id_usuario_sesion;
}
$sql_solicitudes .= " ORDER BY (s.estado = 'pendiente') DESC, s.fecha_solicitud DESC";
$solicitudes = [];
if ($tiene_tablas) {
    $stmt = $pdo->prepare($sql_solicitudes);
    $stmt->execute($params_solicitudes);
    $solicitudes = $stmt->fetchAll();
}

// Notas cerradas del docente en sesión, para pedir su
// reapertura cuando no tienen solicitud pendiente.
$mis_cierres = [];
if ($tiene_tablas && $rol_sesion === 'docente') {
    $stmt = $pdo->prepare("SELECT c.id_cierre, c.cerrado_fecha, a.nombre AS asignatura, a.codigo AS codigo_asignatura, sec.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, p.bimestre, an.anio, (SELECT s2.id_solicitud FROM tb_solicitud_reapertura s2 WHERE s2.id_cierre = c.id_cierre AND s2.estado = 'pendiente' LIMIT 1) AS solicitud_pendiente FROM tb_cierre_docente c JOIN tb_asignatura a ON a.id_asignatura = c.id_asignatura JOIN tb_seccion sec ON sec.id_seccion = c.id_seccion JOIN tb_grado g ON g.id_grado = sec.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_periodo p ON p.id_periodo = c.id_periodo JOIN tb_anio_escolar an ON an.id_anio = p.id_anio WHERE c.id_personal = ? AND c.estado = 'cerrado' ORDER BY c.cerrado_fecha DESC");
    $stmt->execute([$id_personal_propio]);
    $mis_cierres = $stmt->fetchAll();
}

$titulo_pagina = 'Reapertura de Notas';
$menu_activo = 'reaperturas';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Reapertura de Notas</h1>
<p class="text-muted">El docente cierra sus notas en Notas y pide reabrirlas con un motivo. Tiene 3 días hábiles desde el cierre para solicitarlo; fuera de ese plazo solo se aprueba como excepción. La resuelven el Director o Secretaría General.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$tiene_tablas): ?>
<div class="alert alert-warning">La base de datos aún no tiene las tablas de cierre de notas del docente: mientras tanto, no se pueden cerrar notas ni pedir reaperturas.</div>
<?php endif; ?>

<?php if ($rol_sesion === 'docente' && $tiene_tablas): ?>
<h2 class="h5">Mis notas cerradas</h2>
<?php if (empty($mis_cierres)): ?>
<p class="text-muted">No tienes notas cerradas.</p>
<?php else: ?>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Asignatura</th><th>Sección</th><th>Bimestre</th><th>Cerrada el</th><th>Días hábiles</th><th>Plazo</th><th>Solicitud</th></tr>
    </thead>
    <tbody>
        <?php foreach ($mis_cierres as $c): ?>
        <?php $dias_c = diasHabilesEntre($c['cerrado_fecha'], date('Y-m-d H:i:s')); $fuera_c = $dias_c > 3; ?>
        <tr>
            <td><?= htmlspecialchars($c['codigo_asignatura'] . ' - ' . $c['asignatura']) ?></td>
            <td><?= htmlspecialchars($c['nivel'] . ' - ' . $c['grado'] . ' ' . $c['seccion']) ?></td>
            <td><?= (int)$c['bimestre'] ?>.° (<?= (int)$c['anio'] ?>)</td>
            <td><?= htmlspecialchars($c['cerrado_fecha']) ?></td>
            <td><?= $dias_c ?></td>
            <td><?= $fuera_c ? '<span class="badge bg-danger">FUERA DE PLAZO</span>' : '<span class="badge bg-success">EN PLAZO</span>' ?></td>
            <td>
                <?php if (!empty($c['solicitud_pendiente'])): ?>
                <span class="badge bg-warning">SOLICITUD PENDIENTE</span>
                <?php else: ?>
                <form method="post" action="reaperturas.php">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="solicitar">
                    <input type="hidden" name="id_cierre" value="<?= (int)$c['id_cierre'] ?>">
                    <textarea class="form-control mb-2" name="motivo" rows="2" maxlength="500" required placeholder="Motivo: justifica por qué reabres notas de un tiempo que ya terminó"></textarea>
                    <button class="btn btn-sm btn-primary" type="submit">Solicitar reapertura</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>

<h2 class="h5"><?= $rol_sesion === 'docente' ? 'Mis solicitudes' : 'Solicitudes de reapertura' ?></h2>
<?php if (empty($solicitudes)): ?>
<p class="text-muted">No hay solicitudes.</p>
<?php else: ?>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Docente</th><th>Asignatura</th><th>Sección</th><th>Bimestre</th><th>Motivo</th><th>Solicitada el</th><th>Plazo</th><th>Estado</th><?php if ($puede_resolver): ?><th>Acciones</th><?php endif; ?></tr>
    </thead>
    <tbody>
        <?php foreach ($solicitudes as $s): ?>
        <tr>
            <td><?= htmlspecialchars(nombreCompletoFase3(['ap_paterno' => $s['ap_paterno'], 'ap_materno' => $s['ap_materno'], 'nombres' => $s['nombres_docente']])) ?></td>
            <td><?= htmlspecialchars($s['codigo_asignatura'] . ' - ' . $s['asignatura']) ?></td>
            <td><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['seccion']) ?></td>
            <td><?= (int)$s['bimestre'] ?>.° (<?= (int)$s['anio'] ?>)</td>
            <td><?= htmlspecialchars($s['motivo']) ?></td>
            <td><?= htmlspecialchars($s['fecha_solicitud']) ?></td>
            <td><?= (int)$s['fuera_plazo'] === 1 ? '<span class="badge bg-danger">FUERA DE PLAZO</span>' : '<span class="badge bg-success">EN PLAZO</span>' ?></td>
            <td>
                <?php if ($s['estado'] === 'pendiente'): ?>
                <span class="badge bg-warning">PENDIENTE</span>
                <?php elseif ($s['estado'] === 'aprobada'): ?>
                <span class="badge bg-success">APROBADA</span><?= (int)$s['excepcion'] === 1 ? ' <span class="badge bg-danger">EXCEPCIÓN</span>' : '' ?><br><small class="text-muted">Por <?= htmlspecialchars($s['resuelto_por'] ?? '') ?> · <?= htmlspecialchars($s['resuelto_fecha'] ?? '') ?></small>
                <?php else: ?>
                <span class="badge bg-danger">RECHAZADA</span><br><small class="text-muted">Por <?= htmlspecialchars($s['resuelto_por'] ?? '') ?> · <?= htmlspecialchars($s['resuelto_fecha'] ?? '') ?></small>
                <?php endif; ?>
            </td>
            <?php if ($puede_resolver): ?>
            <td>
                <?php if ($s['estado'] === 'pendiente'): ?>
                <form method="post" action="reaperturas.php" class="d-inline form-confirmar" data-mensaje="¿Aprobar esta reapertura? El docente podrá modificar sus notas de nuevo.">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="resolver">
                    <input type="hidden" name="id_solicitud" value="<?= (int)$s['id_solicitud'] ?>">
                    <input type="hidden" name="decision" value="aprobar">
                    <?php if ((int)$s['fuera_plazo'] === 1): ?>
                    <label class="d-block"><input type="checkbox" name="excepcion" value="1" required> La autorizo como excepción</label>
                    <?php endif; ?>
                    <button class="btn btn-sm btn-success" type="submit">Aprobar</button>
                </form>
                <form method="post" action="reaperturas.php" class="d-inline form-confirmar" data-mensaje="¿Rechazar esta solicitud? Las notas seguirán cerradas.">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="resolver">
                    <input type="hidden" name="id_solicitud" value="<?= (int)$s['id_solicitud'] ?>">
                    <input type="hidden" name="decision" value="rechazar">
                    <button class="btn btn-sm btn-danger" type="submit">Rechazar</button>
                </form>
                <?php endif; ?>
            </td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
