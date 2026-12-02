<?php
// habilitacion.php — Validación y Habilitación Académica (HU-06/07).
// Lista las matrículas pendientes de validar con el estudiante,
// su grado y sección, sus apoderados vinculados y sus
// antecedentes académicos. Secretaría General revisa cada una
// y la marca habilitada o no habilitada (con motivo obligatorio
// cuando es no habilitada), registrando quién y cuándo. El
// director solo ve. Docente, apoderado y estudiante no entran.
// Una matrícula no habilitada no recibe notas en Fase 3: eso
// lo decide matriculaHabilitada() de includes/habilitacion.php.
// La institución es fija (id 1) y sale de la sesión, nunca de
// la URL. Las columnas habilitacion, habilitacion_motivo,
// habilitacion_por y habilitacion_fecha de tb_matricula las
// crea el esquema de habilitación.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
exigirLogin();

// Función de habilitación para Fase 3, si ya existe.
if (file_exists($base_app . '/includes/habilitacion.php')) {
    require_once $base_app . '/includes/habilitacion.php';
}
// Respaldo local si includes/habilitacion.php aún no existe:
// habilitada es la matrícula activa con habilitacion = 'habilitado'.
if (!function_exists('matriculaHabilitada')) {
    function matriculaHabilitada($pdo, $id_matricula) {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_matricula WHERE id_matricula = ? AND estado = 'activa' AND habilitacion = 'habilitado'");
            $stmt->execute([(int)$id_matricula]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }
}

// ¿La matrícula puede recibir notas en Fase 3? Usa la función
// de habilitación cuando existe; si falla, usa el estado de la
// columna. Devuelve true, false o null (sin dato).
function aptaParaNotas($pdo, $id_matricula, $estado_columna) {
    if (function_exists('matriculaHabilitada')) {
        try {
            return (bool)matriculaHabilitada($pdo, (int)$id_matricula);
        } catch (Throwable $e) {
            // Sin la función, se usa el estado de la columna.
        }
    }
    if ($estado_columna === null || $estado_columna === '') {
        return null;
    }
    return $estado_columna === 'habilitado';
}

$pdo = conectarBD();
[$rol_sesion] = rolSesion($pdo);
$id_usuario_sesion = (int)($_SESSION['id_usuario'] ?? 0);

// Docente, apoderado y estudiante no entran a este módulo.
if (in_array($rol_sesion, ['docente', 'apoderado', 'estudiante'], true)) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}
// Permiso de ver o gestionar; mientras el catálogo de permisos
// no trae habilitacion.ver, el rol director y secretaría
// general entran por su rol. Gestionar es solo secretaría.
$puede_ver = tienePermiso($pdo, 'habilitacion.ver') || in_array($rol_sesion, ['director', 'secretaria_general'], true);
$puede_gestionar = tienePermiso($pdo, 'habilitacion.gestionar') || $rol_sesion === 'secretaria_general';
if (!$puede_ver) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Columnas de habilitación en tb_matricula (las crea el
// esquema de habilitación). Sin ellas la lista se muestra como
// pendiente y no se puede decidir.
$tiene_habilitacion = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM tb_matricula LIKE 'habilitacion'");
    $tiene_habilitacion = (bool)$stmt->fetch();
} catch (PDOException $e) {
    $tiene_habilitacion = false;
}

// Nombre completo con apellidos primero, como en los registros.
function nombreCompleto($fila) {
    return trim(($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? '') . ', ' . ($fila['nombres'] ?? ''));
}

// Apoderados vinculados al estudiante (tabla puente). El
// parentesco sale del vínculo cuando la columna existe.
function apoderadosDeEstudiante($pdo, $id_estudiante) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM tb_apoderado_estudiante LIKE 'parentesco'");
        $tiene_columna = (bool)$stmt->fetch();
    } catch (PDOException $e) {
        $tiene_columna = false;
    }
    $columna = $tiene_columna ? 'ae.parentesco' : 'a.parentesco';
    $stmt = $pdo->prepare("SELECT a.id_apoderado, a.ap_paterno, a.ap_materno, a.nombres, a.dni, $columna AS parentesco, a.telefono FROM tb_apoderado_estudiante ae JOIN tb_apoderado a ON a.id_apoderado = ae.id_apoderado WHERE ae.id_estudiante = ? AND a.estado = 1 ORDER BY a.ap_paterno, a.nombres");
    $stmt->execute([$id_estudiante]);
    return $stmt->fetchAll();
}

// Etiqueta del estado de habilitación.
function etiquetaHabilitacion($estado) {
    if ($estado === 'habilitado') {
        return '<span class="badge bg-success">HABILITADO</span>';
    }
    if ($estado === 'no_habilitado') {
        return '<span class="badge bg-danger">NO HABILITADO</span>';
    }
    return '<span class="badge bg-warning text-dark">PENDIENTE</span>';
}

$accion = $_GET['accion'] ?? 'lista';
$id = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'decidir') {
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para validar matrículas.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
            exit;
        }
        if (!$tiene_habilitacion) {
            $_SESSION['error'] = 'La base de datos aún no tiene las columnas de habilitación en la matrícula.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
            exit;
        }
        $id_matricula = (int)($_POST['id'] ?? 0);
        $decision = $_POST['decision'] ?? '';
        $motivo = trim($_POST['motivo'] ?? '');
        if (!in_array($decision, ['habilitado', 'no_habilitado'], true)) {
            $_SESSION['error'] = 'La decisión no es válida.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php?accion=ficha&id=' . $id_matricula);
            exit;
        }
        if ($decision === 'no_habilitado' && $motivo === '') {
            $_SESSION['error'] = 'El motivo es obligatorio cuando la matrícula no se habilita.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php?accion=ficha&id=' . $id_matricula);
            exit;
        }
        if (mb_strlen($motivo) > 255) {
            $_SESSION['error'] = 'El motivo no puede pasar de 255 caracteres.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php?accion=ficha&id=' . $id_matricula);
            exit;
        }
        // Solo se decide una matrícula activa aún pendiente.
        $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, e.ap_paterno, e.ap_materno, e.nombres FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_matricula = ? AND m.estado = 'activa' AND m.habilitacion = 'pendiente' LIMIT 1");
        $stmt->execute([$id_matricula]);
        $fila = $stmt->fetch();
        if (!$fila) {
            $_SESSION['error'] = 'La matrícula no existe, está anulada o ya fue revisada.';
            header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
            exit;
        }
        $stmt = $pdo->prepare('UPDATE tb_matricula SET habilitacion = ?, habilitacion_motivo = ?, habilitacion_por = ?, habilitacion_fecha = NOW() WHERE id_matricula = ? AND habilitacion = ?');
        $stmt->execute([$decision, $motivo !== '' ? $motivo : null, $id_usuario_sesion, $id_matricula, 'pendiente']);
        if ($stmt->rowCount() === 0) {
            $_SESSION['error'] = 'La matrícula ya fue revisada por otra persona.';
        } else {
            $_SESSION['mensaje'] = $decision === 'habilitado' ? 'Matrícula habilitada.' : 'Matrícula marcada como no habilitada. No podrá recibir notas.';
        }
        header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
        exit;
    }
}

// Ficha de una matrícula: estudiante, grado y sección,
// apoderados vinculados y antecedentes académicos.
$matricula = null;
$apoderados = [];
$antecedentes = [];
$revisado_por = '';
if ($accion === 'ficha' && $id > 0) {
    $col_hab = $tiene_habilitacion ? ', m.habilitacion, m.habilitacion_motivo, m.habilitacion_por, m.habilitacion_fecha, u.username AS revisado_por' : ", 'pendiente' AS habilitacion, NULL AS habilitacion_motivo, NULL AS habilitacion_por, NULL AS habilitacion_fecha, NULL AS revisado_por";
    $join_hab = $tiene_habilitacion ? ' LEFT JOIN tb_usuario u ON u.id_usuario = m.habilitacion_por' : '';
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, m.id_estudiante, e.nombres, e.ap_paterno, e.ap_materno, e.tipo_documento, e.nro_documento, e.sexo, e.fecha_nacimiento, e.telefono, e.celular, e.correo, e.direccion, s.nombre AS seccion, s.aula, s.turno, g.nombre AS grado, n.nombre AS nivel, a.anio$col_hab FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio$join_hab WHERE m.id_matricula = ? LIMIT 1");
    $stmt->execute([$id]);
    $matricula = $stmt->fetch();
    if (!$matricula) {
        header('Location: ' . BASE_URL . 'modulos/habilitacion.php');
        exit;
    }
    $apoderados = apoderadosDeEstudiante($pdo, (int)$matricula['id_estudiante']);
    $revisado_por = $matricula['revisado_por'] ?? '';
    // Antecedentes: otras matrículas del mismo estudiante.
    $col_hab_ant = $tiene_habilitacion ? ', m2.habilitacion' : ", 'pendiente' AS habilitacion";
    $stmt = $pdo->prepare("SELECT m2.id_matricula, m2.codigo, m2.fecha_matricula, m2.estado$col_hab_ant, s2.nombre AS seccion, g2.nombre AS grado, n2.nombre AS nivel, a2.anio FROM tb_matricula m2 JOIN tb_seccion s2 ON s2.id_seccion = m2.id_seccion JOIN tb_grado g2 ON g2.id_grado = s2.id_grado JOIN tb_nivel n2 ON n2.id_nivel = g2.id_nivel JOIN tb_anio_escolar a2 ON a2.id_anio = s2.id_anio WHERE m2.id_estudiante = ? AND m2.id_matricula <> ? ORDER BY a2.anio DESC, m2.fecha_matricula DESC");
    $stmt->execute([(int)$matricula['id_estudiante'], $id]);
    $antecedentes = $stmt->fetchAll();
}

// Lista con filtro por estado, buscador y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$filtro = $_GET['filtro'] ?? 'pendientes';
if (!in_array($filtro, ['pendientes', 'revisadas', 'todas'], true)) {
    $filtro = 'pendientes';
}
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

$col_hab_lista = $tiene_habilitacion ? ', m.habilitacion' : ", 'pendiente' AS habilitacion";
$condiciones = ["m.estado = 'activa'"];
$parametros = [];
if ($filtro === 'pendientes' && $tiene_habilitacion) {
    $condiciones[] = "m.habilitacion = 'pendiente'";
} elseif ($filtro === 'revisadas' && $tiene_habilitacion) {
    $condiciones[] = "m.habilitacion <> 'pendiente'";
}
if ($buscar !== '') {
    [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['e.nombres', 'e.ap_paterno', 'e.ap_materno', 'e.nro_documento', 'm.codigo'], $buscar);
    if ($condicion_buscar !== '') {
        $condiciones[] = $condicion_buscar;
        $parametros = array_merge($parametros, $parametros_buscar);
    }
}
$donde = empty($condiciones) ? '' : 'WHERE ' . implode(' AND ', $condiciones);
$joins = 'FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio';

$stmt = $pdo->prepare("SELECT COUNT(*) $joins $donde");
$stmt->execute($parametros);
$total = (int)$stmt->fetchColumn();
$total_paginas = max(1, (int)ceil($total / $por_pagina));
if ($pagina > $total_paginas) {
    $pagina = $total_paginas;
}
$inicio = ($pagina - 1) * $por_pagina;

$stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado$col_hab_lista, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, e.id_estudiante, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio $joins $donde ORDER BY m.fecha_matricula DESC, m.id_matricula DESC LIMIT $por_pagina OFFSET $inicio");
$stmt->execute($parametros);
$matriculas = $stmt->fetchAll();
foreach ($matriculas as &$m) {
    $m['apoderados'] = apoderadosDeEstudiante($pdo, (int)$m['id_estudiante']);
    $m['apta_notas'] = aptaParaNotas($pdo, (int)$m['id_matricula'], $m['habilitacion'] ?? null);
}
unset($m);

$enlace_pagina = function ($p) use ($buscar, $filtro) {
    $q = ['pagina' => $p, 'filtro' => $filtro];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    return BASE_URL . 'modulos/habilitacion.php?' . http_build_query($q);
};
$enlace_filtro = function ($f) use ($buscar) {
    $q = ['filtro' => $f];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    return BASE_URL . 'modulos/habilitacion.php?' . http_build_query($q);
};

$titulo_pagina = 'Validación y Habilitación Académica';
$menu_activo = 'habilitacion';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Validación y Habilitación Académica</h1>
<p class="text-muted">Matrículas pendientes de validar. Secretaría General revisa cada una y la habilita o no; una matrícula no habilitada no podrá recibir notas.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$tiene_habilitacion): ?>
<div class="alert alert-warning">La base de datos aún no tiene las columnas de habilitación en la matrícula: mientras tanto, todas se muestran como pendientes y no se puede decidir.</div>
<?php endif; ?>
<?php if (!$puede_gestionar): ?>
<div class="alert alert-info">Solo ves las matrículas: validarlas corresponde a Secretaría General.</div>
<?php endif; ?>

<?php if ($accion === 'ficha' && $matricula): ?>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Matrícula <?= htmlspecialchars($matricula['codigo'] ?? 'Sin código') ?> <?= etiquetaHabilitacion($matricula['habilitacion'] ?? 'pendiente') ?></h2>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <tbody>
                <tr><th>Estudiante</th><td><?= htmlspecialchars(nombreCompleto($matricula)) ?></td></tr>
                <tr><th>Documento</th><td><?= htmlspecialchars($matricula['tipo_documento']) ?> <?= htmlspecialchars($matricula['nro_documento']) ?></td></tr>
                <tr><th>Sexo</th><td><?= $matricula['sexo'] === 'M' ? 'Masculino' : ($matricula['sexo'] === 'F' ? 'Femenino' : 'Sin registrar') ?></td></tr>
                <tr><th>Fecha de nacimiento</th><td><?= htmlspecialchars($matricula['fecha_nacimiento'] ?? 'Sin registrar') ?></td></tr>
                <tr><th>Teléfono / Celular</th><td><?= htmlspecialchars(trim(($matricula['telefono'] ?? '') . ' / ' . ($matricula['celular'] ?? ''), ' /')) ?></td></tr>
                <tr><th>Correo</th><td><?= htmlspecialchars($matricula['correo'] ?? '') ?></td></tr>
                <tr><th>Dirección</th><td><?= htmlspecialchars($matricula['direccion'] ?? '') ?></td></tr>
                <tr><th>Nivel</th><td><?= htmlspecialchars($matricula['nivel']) ?></td></tr>
                <tr><th>Grado</th><td><?= htmlspecialchars($matricula['grado']) ?></td></tr>
                <tr><th>Sección</th><td><?= htmlspecialchars($matricula['seccion']) ?><?php if (!empty($matricula['turno'])): ?> (turno <?= htmlspecialchars(turnoTexto($matricula['turno'])) ?>)<?php endif; ?><?php if (!empty($matricula['aula'])): ?> · <?= htmlspecialchars(aulaConPrefijo($matricula['aula'])) ?><?php endif; ?></td></tr>
                <tr><th>Año escolar</th><td><?= (int)$matricula['anio'] ?></td></tr>
                <tr><th>Fecha de matrícula</th><td><?= htmlspecialchars($matricula['fecha_matricula']) ?></td></tr>
                <tr><th>Estado de la matrícula</th><td><?= $matricula['estado'] === 'anulada' ? 'Anulada' : 'Activa' ?></td></tr>
                <tr><th>Puede recibir notas</th><td><?= aptaParaNotas($pdo, (int)$matricula['id_matricula'], $matricula['habilitacion'] ?? null) === true ? '<span class="badge bg-success">SÍ</span>' : (aptaParaNotas($pdo, (int)$matricula['id_matricula'], $matricula['habilitacion'] ?? null) === false ? '<span class="badge bg-danger">NO</span>' : '<span class="badge bg-secondary">SIN DATO</span>') ?></td></tr>
                <?php if (($matricula['habilitacion'] ?? 'pendiente') !== 'pendiente'): ?>
                <tr><th>Revisado por</th><td><?= htmlspecialchars($revisado_por !== '' ? $revisado_por : 'Sin registrar') ?></td></tr>
                <tr><th>Fecha de revisión</th><td><?= htmlspecialchars($matricula['habilitacion_fecha'] ?? 'Sin registrar') ?></td></tr>
                <?php if (!empty($matricula['habilitacion_motivo'])): ?>
                <tr><th>Motivo</th><td><?= htmlspecialchars($matricula['habilitacion_motivo']) ?></td></tr>
                <?php endif; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>

        <h3 class="h6">Apoderados vinculados</h3>
        <?php if (empty($apoderados)): ?>
        <p class="text-muted">Sin apoderados vinculados.</p>
        <?php else: ?>
        <ul>
            <?php foreach ($apoderados as $a): ?>
            <li><?= htmlspecialchars(nombreCompleto($a)) ?> — DNI <?= htmlspecialchars($a['dni']) ?><?= !empty($a['parentesco']) ? ' · Parentesco: ' . htmlspecialchars($a['parentesco']) : '' ?><?= !empty($a['telefono']) ? ' · Tel. ' . htmlspecialchars($a['telefono']) : '' ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <h3 class="h6">Antecedentes académicos</h3>
        <?php if (empty($antecedentes)): ?>
        <p class="text-muted">Sin matrículas anteriores: es su primera matrícula registrada.</p>
        <?php else: ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Código</th><th>Año</th><th>Grado y sección</th><th>Fecha</th><th>Estado</th><th>Habilitación</th></tr>
            </thead>
            <tbody>
                <?php foreach ($antecedentes as $ant): ?>
                <tr>
                    <td><?= htmlspecialchars($ant['codigo'] ?? 'Sin código') ?></td>
                    <td><?= (int)$ant['anio'] ?></td>
                    <td><?= htmlspecialchars($ant['nivel'] . ' - ' . $ant['grado'] . ' - ' . $ant['seccion']) ?></td>
                    <td><?= htmlspecialchars($ant['fecha_matricula']) ?></td>
                    <td><?= $ant['estado'] === 'anulada' ? 'Anulada' : 'Activa' ?></td>
                    <td><?= etiquetaHabilitacion($ant['habilitacion'] ?? 'pendiente') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>

        <?php if ($puede_gestionar && ($matricula['habilitacion'] ?? 'pendiente') === 'pendiente' && $matricula['estado'] === 'activa'): ?>
        <h3 class="h6">Decisión</h3>
        <form method="post" action="habilitacion.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="decidir">
            <input type="hidden" name="id" value="<?= (int)$matricula['id_matricula'] ?>">
            <div class="mb-3">
                <label class="form-label" for="motivo">Motivo (obligatorio si no se habilita)</label>
                <textarea class="form-control" id="motivo" name="motivo" rows="2" maxlength="255" placeholder="Ej. documentación incompleta"></textarea>
            </div>
            <button class="btn btn-success" type="submit" name="decision" value="habilitado">Habilitar</button>
            <button class="btn btn-danger" type="submit" name="decision" value="no_habilitado" id="btn-no-habilitar">No habilitar</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/habilitacion.php">Volver</a>
        </form>
        <?php else: ?>
        <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/habilitacion.php">Volver a la lista</a>
        <?php endif; ?>
    </div>
</div>

<?php else: ?>
<div class="mb-3">
    <a class="btn <?= $filtro === 'pendientes' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $enlace_filtro('pendientes') ?>">Pendientes</a>
    <a class="btn <?= $filtro === 'revisadas' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $enlace_filtro('revisadas') ?>">Revisadas</a>
    <a class="btn <?= $filtro === 'todas' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $enlace_filtro('todas') ?>">Todas</a>
</div>
<form method="get" action="habilitacion.php" class="row g-2 mb-3">
    <input type="hidden" name="filtro" value="<?= htmlspecialchars($filtro) ?>">
    <div class="col-md-6">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por estudiante, documento o código..." value="<?= htmlspecialchars($buscar) ?>">
    </div>
    <div class="col-md-2">
        <button class="btn btn-primary" type="submit">Buscar</button>
    </div>
</form>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Código</th><th>Estudiante</th><th>Grado y sección</th><th>Año</th><th>Apoderados</th><th>Habilitación</th><th>Notas</th><th>Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($matriculas as $m): ?>
        <tr>
            <td><?= htmlspecialchars($m['codigo'] ?? 'Sin código') ?></td>
            <td><?= htmlspecialchars(nombreCompleto($m)) ?><br><small class="text-muted"><?= htmlspecialchars($m['nro_documento']) ?></small></td>
            <td><?= htmlspecialchars($m['nivel'] . ' - ' . $m['grado'] . ' - ' . $m['seccion']) ?></td>
            <td><?= (int)$m['anio'] ?></td>
            <td>
                <?php if (empty($m['apoderados'])): ?>
                <span class="text-muted">Sin apoderados</span>
                <?php else: ?>
                <?php foreach ($m['apoderados'] as $a): ?>
                <?= htmlspecialchars(nombreCompleto($a)) ?><br>
                <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <td><?= etiquetaHabilitacion($m['habilitacion'] ?? 'pendiente') ?></td>
            <td><?= $m['apta_notas'] === true ? '<span class="badge bg-success">SÍ</span>' : ($m['apta_notas'] === false ? '<span class="badge bg-danger">NO</span>' : '<span class="badge bg-secondary">—</span>') ?></td>
            <td><a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/habilitacion.php?accion=ficha&id=<?= (int)$m['id_matricula'] ?>">Revisar</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($matriculas)): ?>
        <tr><td colspan="8" class="text-muted">Sin matrículas para este filtro.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php if ($total_paginas > 1): ?>
<nav>
    <ul class="pagination">
        <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(1) ?>">Primera</a></li>
        <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(max(1, $pagina - 1)) ?>">Anterior</a></li>
        <?php foreach (paginasCompactas($pagina, $total_paginas) as $p): ?>
        <?php if ($p === null): ?>
        <li class="page-item disabled"><span class="page-link">…</span></li>
        <?php else: ?>
        <li class="page-item<?= $p === $pagina ? ' active' : '' ?>"><a class="page-link" href="<?= $enlace_pagina($p) ?>"><?= $p ?></a></li>
        <?php endif; ?>
        <?php endforeach; ?>
        <li class="page-item<?= $pagina === $total_paginas ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(min($total_paginas, $pagina + 1)) ?>">Siguiente</a></li>
        <li class="page-item<?= $pagina === $total_paginas ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina($total_paginas) ?>">Último</a></li>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
