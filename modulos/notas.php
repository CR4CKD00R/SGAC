<?php
// notas.php — Registro de notas por asignatura y bimestre (HU-08/09).
// Tipos de evaluación Práctica y Examen, como la pantalla 5.
// Primaria solo literal AD/A/B/C; Secundaria solo numérica
// 0-20, con su literal equivalente solo para mostrar. El
// promedio por asignatura y bimestre es el promedio de
// Práctica y Examen si hay ambas; si hay una sola, esa.
// Solo el Docente registra notas, solo de sus asignaturas y
// secciones asignadas en su horario, y solo de matrículas
// habilitadas y activas. Director, Secretaría General y
// Administrativo solo ven. Apoderado y estudiante no entran.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/habilitacion.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'notas.ver');
[$rol_sesion] = rolSesion($pdo);
$puede_registrar = tienePermiso($pdo, 'notas.registrar');
$id_personal_propio = $rol_sesion === 'docente' ? idPersonalSesion($pdo) : 0;

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
$errores_fila = $_SESSION['errores_fila'] ?? [];
unset($_SESSION['mensaje'], $_SESSION['error'], $_SESSION['errores_fila']);

// Tipos de evaluación de la pantalla 5.
function tiposEvaluacion() {
    return ['Práctica', 'Examen'];
}

$anio_vigente = anioVigenteSistema($pdo);
$periodos = $anio_vigente !== null ? periodosDeAnio($pdo, (int)$anio_vigente['id_anio']) : [];

// Secciones del año vigente: el docente solo las suyas.
if ($rol_sesion === 'docente') {
    $secciones = seccionesDocente($pdo, $id_personal_propio);
} else {
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.estado = 1 ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
    $stmt->execute([]);
    $secciones = $stmt->fetchAll();
}

$id_seccion = (int)($_GET['seccion'] ?? $_POST['seccion'] ?? 0);
$id_asignatura = (int)($_GET['asignatura'] ?? $_POST['asignatura'] ?? 0);
$id_periodo = (int)($_GET['periodo'] ?? $_POST['periodo'] ?? 0);

// Datos de la sección elegida (grado y nivel).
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

// Asignaturas de la sección elegida: el docente solo las
// que dicta en esa sección; los demás, las del grado.
$asignaturas = [];
if ($seccion_elegida !== null) {
    if ($rol_sesion === 'docente') {
        $asignaturas = asignaturasDocenteSeccion($pdo, $id_personal_propio, $id_seccion);
    } else {
        $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = ? AND estado = 1 ORDER BY nombre');
        $stmt->execute([(int)$seccion_elegida['id_grado']]);
        $asignaturas = $stmt->fetchAll();
    }
}

// Datos de la asignatura y del periodo elegidos.
$asignatura_elegida = null;
if ($id_asignatura > 0) {
    foreach ($asignaturas as $a) {
        if ((int)$a['id_asignatura'] === $id_asignatura) {
            $asignatura_elegida = $a;
        }
    }
    if ($asignatura_elegida === null) {
        $id_asignatura = 0;
    }
}
$periodo_elegido = null;
foreach ($periodos as $p) {
    if ((int)$p['id_periodo'] === $id_periodo) {
        $periodo_elegido = $p;
    }
}
if ($periodo_elegido === null) {
    $id_periodo = 0;
}

// ¿El docente puede registrar en esta combinación? Control
// SIAGIE: debe existir horario activo con su personal, la
// asignatura y la sección.
function puedeRegistrarAqui($pdo, $rol_sesion, $puede_registrar, $id_personal_propio, $id_asignatura, $id_seccion) {
    if (!$puede_registrar || $rol_sesion !== 'docente') {
        return false;
    }
    return docenteAsignado($pdo, $id_personal_propio, $id_asignatura, $id_seccion);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/notas.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'cerrar_notas') {
        $destino = BASE_URL . 'modulos/notas.php?seccion=' . $id_seccion . '&asignatura=' . $id_asignatura . '&periodo=' . $id_periodo;
        if ($rol_sesion !== 'docente' || !tienePermiso($pdo, 'cierre.cerrar')) {
            $_SESSION['error'] = 'Solo el docente de la asignatura puede cerrar sus notas.';
            header('Location: ' . $destino);
            exit;
        }
        if ($seccion_elegida === null || $asignatura_elegida === null || $periodo_elegido === null) {
            $_SESSION['error'] = 'Elige asignatura, sección y bimestre antes de cerrar las notas.';
            header('Location: ' . BASE_URL . 'modulos/notas.php');
            exit;
        }
        if (!docenteAsignado($pdo, $id_personal_propio, $id_asignatura, $id_seccion)) {
            $_SESSION['error'] = 'Esa asignatura y sección no están asignadas a ti en el horario. No puedes cerrar sus notas.';
            header('Location: ' . $destino);
            exit;
        }
        $estado_cerrar = infoEstadoPeriodo($pdo, $id_periodo);
        if ($estado_cerrar['estado'] !== 'abierto') {
            $_SESSION['error'] = 'El bimestre está ' . $estado_cerrar['estado'] . ': no se pueden cerrar notas en él.';
            header('Location: ' . $destino);
            exit;
        }
        if (!tieneCierreDocente($pdo)) {
            $_SESSION['error'] = 'La base de datos aún no tiene las tablas de cierre de notas del docente.';
            header('Location: ' . $destino);
            exit;
        }
        if (cierreDocenteActivo($pdo, $id_asignatura, $id_seccion, $id_periodo, $id_personal_propio) !== null) {
            $_SESSION['error'] = 'Estas notas ya están cerradas.';
            header('Location: ' . $destino);
            exit;
        }
        $stmt = $pdo->prepare("INSERT INTO tb_cierre_docente (id_asignatura, id_seccion, id_periodo, id_personal, cerrado_por, cerrado_fecha, estado) VALUES (?, ?, ?, ?, ?, NOW(), 'cerrado') ON DUPLICATE KEY UPDATE estado = 'cerrado', cerrado_por = VALUES(cerrado_por), cerrado_fecha = NOW()");
        $stmt->execute([$id_asignatura, $id_seccion, $id_periodo, $id_personal_propio, (int)($_SESSION['id_usuario'] ?? 0)]);
        $_SESSION['mensaje'] = 'Notas cerradas. Ya no se pueden modificar hasta que se apruebe su reapertura.';
        header('Location: ' . $destino);
        exit;
    }
    if (($_POST['op'] ?? '') === 'guardar') {
        $destino = BASE_URL . 'modulos/notas.php?seccion=' . $id_seccion . '&asignatura=' . $id_asignatura . '&periodo=' . $id_periodo;
        if (!$puede_registrar) {
            $_SESSION['error'] = 'No tienes permiso para registrar notas.';
            header('Location: ' . $destino);
            exit;
        }
        if ($seccion_elegida === null || $asignatura_elegida === null || $periodo_elegido === null) {
            if ($rol_sesion === 'docente' && ($id_seccion > 0 || $id_asignatura > 0) && ($seccion_elegida === null || $asignatura_elegida === null)) {
                $_SESSION['error'] = 'Esa asignatura y sección no están asignadas a ti en el horario. No puedes registrar notas de ellas.';
            } else {
                $_SESSION['error'] = 'Elige asignatura, sección y bimestre antes de guardar.';
            }
            header('Location: ' . BASE_URL . 'modulos/notas.php');
            exit;
        }
        if (!docenteAsignado($pdo, $id_personal_propio, $id_asignatura, $id_seccion)) {
            $_SESSION['error'] = 'Esa asignatura y sección no están asignadas a ti en el horario. No puedes registrar notas de ellas.';
            header('Location: ' . $destino);
            exit;
        }
        // Bimestre cerrado o culminado: las notas ya no se
        // pueden modificar. El control va en el servidor,
        // no solo en el formulario.
        $estado_guardar = infoEstadoPeriodo($pdo, $id_periodo);
        if ($estado_guardar['estado'] === 'cerrado') {
            $_SESSION['error'] = 'El bimestre está cerrado. Las notas ya no se pueden modificar.';
            header('Location: ' . $destino);
            exit;
        }
        if ($estado_guardar['estado'] === 'culminado') {
            $_SESSION['error'] = 'El bimestre está culminado. Las notas ya no se pueden modificar.';
            header('Location: ' . $destino);
            exit;
        }
        // Notas cerradas por el propio docente: tampoco se
        // pueden modificar hasta que se apruebe su reapertura.
        if ($rol_sesion === 'docente' && cierreDocenteActivo($pdo, $id_asignatura, $id_seccion, $id_periodo, $id_personal_propio) !== null) {
            $_SESSION['error'] = 'Estas notas están cerradas por ti. Solicita la reapertura para modificarlas.';
            header('Location: ' . $destino);
            exit;
        }
        // Matriculados activos de la sección, con su nivel.
        $stmt = $pdo->prepare("SELECT m.id_matricula, m.habilitacion, m.estado, e.ap_paterno, e.ap_materno, e.nombres FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_seccion = ? AND m.estado = 'activa' ORDER BY e.ap_paterno, e.ap_materno, e.nombres");
        $stmt->execute([$id_seccion]);
        $matriculados = $stmt->fetchAll();
        $nivel = $seccion_elegida['nivel'];
        $es_primaria = esPrimaria($nivel);
        $notas_post = $_POST['nota'] ?? [];
        $conclusiones_post = $_POST['conclusion'] ?? [];
        $validas = [];
        $errores = [];
        $bloqueadas = 0;
        foreach ($matriculados as $mat) {
            $id_mat = (int)$mat['id_matricula'];
            // Solo matrículas habilitadas y activas reciben notas.
            if (!matriculaHabilitada($pdo, $id_mat)) {
                $bloqueadas++;
                continue;
            }
            $conclusion = trim((string)($conclusiones_post[$id_mat] ?? ''));
            if (mb_strlen($conclusion) > 255) {
                $errores[$id_mat] = 'La conclusión descriptiva no puede pasar de 255 caracteres.';
                continue;
            }
            foreach (tiposEvaluacion() as $tipo) {
                $num_txt = trim((string)($notas_post[$id_mat][$tipo]['num'] ?? ''));
                $lit_txt = strtoupper(trim((string)($notas_post[$id_mat][$tipo]['lit'] ?? '')));
                if ($num_txt === '' && $lit_txt === '') {
                    continue;
                }
                if ($num_txt !== '' && $lit_txt !== '') {
                    $errores[$id_mat] = 'La nota numérica y la literal son excluyentes: registra solo una de las dos.';
                    continue 2;
                }
                if ($es_primaria) {
                    if ($num_txt !== '') {
                        $errores[$id_mat] = 'En Primaria la nota es solo literal (AD, A, B o C), no numérica.';
                        continue 2;
                    }
                    if (!in_array($lit_txt, ['AD', 'A', 'B', 'C'], true)) {
                        $errores[$id_mat] = 'La nota literal debe ser AD, A, B o C.';
                        continue 2;
                    }
                    $validas[] = ['id_matricula' => $id_mat, 'tipo' => $tipo, 'num' => null, 'lit' => $lit_txt, 'conclusion' => $conclusion !== '' ? $conclusion : null];
                } else {
                    if ($lit_txt !== '') {
                        $errores[$id_mat] = 'En Secundaria la nota es solo numérica de 0 a 20, no literal.';
                        continue 2;
                    }
                    $num_txt = str_replace(',', '.', $num_txt);
                    if (!is_numeric($num_txt)) {
                        $errores[$id_mat] = 'La nota numérica debe ser un número de 0 a 20.';
                        continue 2;
                    }
                    $num = (float)$num_txt;
                    if ($num < 0 || $num > 20) {
                        $errores[$id_mat] = 'La nota numérica debe estar entre 0 y 20.';
                        continue 2;
                    }
                    $validas[] = ['id_matricula' => $id_mat, 'tipo' => $tipo, 'num' => round($num, 2), 'lit' => null, 'conclusion' => $conclusion !== '' ? $conclusion : null];
                }
            }
        }
        if (!empty($errores)) {
            $_SESSION['errores_fila'] = $errores;
            $_SESSION['error'] = 'Hay notas con errores: corrígelas antes de guardar. No se guardó ninguna nota.';
            header('Location: ' . $destino);
            exit;
        }
        $guardadas = 0;
        try {
            $pdo->beginTransaction();
            foreach ($validas as $v) {
                $stmt = $pdo->prepare('INSERT INTO tb_nota (id_matricula, id_asignatura, id_periodo, tipo_evaluacion, nota_num, nota_literal, conclusion) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE nota_num = VALUES(nota_num), nota_literal = VALUES(nota_literal), conclusion = VALUES(conclusion)');
                $stmt->execute([$v['id_matricula'], $id_asignatura, $id_periodo, $v['tipo'], $v['num'], $v['lit'], $v['conclusion']]);
                $guardadas++;
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error'] = 'No se pudieron guardar las notas.';
            header('Location: ' . $destino);
            exit;
        }
        $_SESSION['mensaje'] = 'Notas guardadas: ' . $guardadas . ' registro' . ($guardadas === 1 ? '' : 's') . '.' . ($bloqueadas > 0 ? ' ' . $bloqueadas . ' estudiante' . ($bloqueadas === 1 ? '' : 's') . ' sin habilitar no recibieron notas.' : '');
        header('Location: ' . $destino);
        exit;
    }
}

// Lista de estudiantes de la sección elegida, con sus notas
// ya registradas en esa asignatura y bimestre.
$estudiantes = [];
$notas_existentes = [];
if ($seccion_elegida !== null && $asignatura_elegida !== null && $periodo_elegido !== null) {
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.habilitacion, m.estado, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_seccion = ? AND m.estado = 'activa' ORDER BY e.ap_paterno, e.ap_materno, e.nombres");
    $stmt->execute([$id_seccion]);
    $estudiantes = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT id_matricula, tipo_evaluacion, nota_num, nota_literal, conclusion FROM tb_nota WHERE id_asignatura = ? AND id_periodo = ?');
    $stmt->execute([$id_asignatura, $id_periodo]);
    foreach ($stmt->fetchAll() as $n) {
        $notas_existentes[(int)$n['id_matricula']][$n['tipo_evaluacion']] = $n;
    }
}
$puede_aqui = $seccion_elegida !== null && $asignatura_elegida !== null && $periodo_elegido !== null
    && puedeRegistrarAqui($pdo, $rol_sesion, $puede_registrar, $id_personal_propio, $id_asignatura, $id_seccion);

// Estado del bimestre elegido: abierto, cerrado o culminado,
// con quién lo cerró y cuándo.
$estado_periodo = $periodo_elegido !== null ? infoEstadoPeriodo($pdo, $id_periodo) : ['estado' => 'abierto', 'cerrado' => false, 'culminado' => false, 'cerrado_por' => null, 'cerrado_fecha' => null];
$periodo_cerrado = $estado_periodo['estado'] !== 'abierto';

// Estados de los bimestres del año vigente, para marcarlos
// en la lista: cerrado o culminado.
$estados_periodos = [];
if ($anio_vigente !== null) {
    foreach ($periodos as $p) {
        $estados_periodos[(int)$p['id_periodo']] = infoEstadoPeriodo($pdo, (int)$p['id_periodo'])['estado'];
    }
}
$cerrados = [];
foreach ($estados_periodos as $id_p => $est_p) {
    if ($est_p !== 'abierto') {
        $cerrados[] = $id_p;
    }
}

// Cierre del docente en esta combinación, si lo hay, y si ya
// pidió su reapertura.
$cierre_docente = null;
$solicitud_docente_pendiente = false;
if ($rol_sesion === 'docente' && $seccion_elegida !== null && $asignatura_elegida !== null && $periodo_elegido !== null) {
    $cierre_docente = cierreDocenteActivo($pdo, $id_asignatura, $id_seccion, $id_periodo, $id_personal_propio);
    if ($cierre_docente !== null) {
        $solicitud_docente_pendiente = solicitudPendienteCierre($pdo, (int)$cierre_docente['id_cierre']) !== null;
    }
}

$enlace_filtro = function ($sec, $asig, $per) {
    $q = [];
    if ($sec > 0) {
        $q['seccion'] = $sec;
    }
    if ($asig > 0) {
        $q['asignatura'] = $asig;
    }
    if ($per > 0) {
        $q['periodo'] = $per;
    }
    return BASE_URL . 'modulos/notas.php' . (empty($q) ? '' : '?' . http_build_query($q));
};

$titulo_pagina = 'Notas';
$menu_activo = 'notas';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Notas</h1>
<p class="text-muted">Registro de notas por asignatura y bimestre. Primaria: solo literal (AD, A, B o C). Secundaria: solo numérica de 0 a 20.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$puede_registrar): ?>
<div class="alert alert-info">Solo ves las notas: registrarlas corresponde al docente de la asignatura.</div>
<?php endif; ?>
<?php if ($anio_vigente === null): ?>
<div class="alert alert-warning">No hay año escolar vigente.</div>
<?php elseif (empty($periodos)): ?>
<div class="alert alert-warning">El año <?= (int)$anio_vigente['anio'] ?> aún no tiene bimestres. Sin bimestres no se pueden registrar notas.
<?php if (tienePermiso($pdo, 'periodo.gestionar')): ?>
Créelos en <a href="<?= BASE_URL ?>modulos/institucion.php">Institución y Periodo</a>.
<?php else: ?>
Pídele al Director o a Secretaría General que los cree en Institución y Periodo.
<?php endif; ?>
</div>
<?php endif; ?>
<?php if ($rol_sesion === 'docente' && $id_personal_propio === 0): ?>
<div class="alert alert-warning">Tu cuenta no está vinculada a ningún docente, por eso no ves secciones ni puedes registrar notas. Pídele al Director o a Secretaría General que vincule tu cuenta a tu registro de Personal en Usuarios, o que te cree el acceso desde Docentes → Crear acceso.</div>
<?php elseif ($rol_sesion === 'docente' && empty($secciones)): ?>
<div class="alert alert-warning">Tu cuenta está vinculada, pero no tienes secciones asignadas en el horario. Pídele al Director o a Secretaría General que te asigne secciones en Asignaturas y Horarios.</div>
<?php endif; ?>

<form method="get" action="notas.php" class="row g-2 mb-3 filtro-auto" id="filtro-notas">
    <div class="col-md-3">
        <label class="form-label" for="seccion">Sección</label>
        <select class="form-select" id="seccion" name="seccion">
            <option value="">Elige una sección</option>
            <?php foreach ($secciones as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $id_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="asignatura">Asignatura</label>
        <select class="form-select" id="asignatura" name="asignatura"<?= $seccion_elegida === null ? ' disabled' : '' ?>>
            <option value="">Elige una asignatura</option>
            <?php foreach ($asignaturas as $a): ?>
            <option value="<?= (int)$a['id_asignatura'] ?>"<?= $id_asignatura === (int)$a['id_asignatura'] ? ' selected' : '' ?>><?= htmlspecialchars($a['codigo'] . ' - ' . $a['nombre']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="periodo">Bimestre</label>
        <select class="form-select" id="periodo" name="periodo">
            <option value="">Elige un bimestre</option>
            <?php foreach ($periodos as $p): ?>
            <option value="<?= (int)$p['id_periodo'] ?>"<?= $id_periodo === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre<?= in_array((int)$p['id_periodo'], $cerrados, true) ? ' (' . ($estados_periodos[(int)$p['id_periodo']] ?? 'cerrado') . ')' : '' ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Ver</button>
    </div>
</form>

<?php if ($seccion_elegida !== null && $asignatura_elegida !== null && $periodo_elegido !== null): ?>
<?php $nivel_lista = $seccion_elegida['nivel']; $es_primaria_lista = esPrimaria($nivel_lista); ?>
<p><strong><?= htmlspecialchars($asignatura_elegida['nombre']) ?></strong> · <?= htmlspecialchars($nivel_lista . ' - ' . $seccion_elegida['grado'] . ' ' . $seccion_elegida['nombre']) ?> · <?= (int)$periodo_elegido['bimestre'] ?>.° bimestre · Nivel: <?= htmlspecialchars($nivel_lista) ?> (<?= $es_primaria_lista ? 'solo literal' : 'solo numérica 0-20' ?>)</p>
<?php if ($rol_sesion === 'docente' && !$puede_aqui): ?>
<div class="alert alert-danger">Esa asignatura y sección no están asignadas a ti en el horario. No puedes registrar notas de ellas.</div>
<?php endif; ?>
<?php if ($estado_periodo['estado'] === 'cerrado'): ?>
<div class="alert alert-warning">Este bimestre está cerrado: las notas ya no se pueden modificar.<?php if (!empty($estado_periodo['cerrado_por'])): ?> Lo cerró <?= htmlspecialchars($estado_periodo['cerrado_por']) ?><?php if (!empty($estado_periodo['cerrado_fecha'])): ?> el <?= htmlspecialchars($estado_periodo['cerrado_fecha']) ?><?php endif; ?>.<?php endif; ?></div>
<?php elseif ($estado_periodo['estado'] === 'culminado'): ?>
<div class="alert alert-warning">Este bimestre está culminado: su fecha de fin ya pasó y las notas ya no se pueden modificar.</div>
<?php endif; ?>
<?php if ($cierre_docente !== null): ?>
<div class="alert alert-warning">Cerraste estas notas el <?= htmlspecialchars($cierre_docente['cerrado_fecha']) ?>. Para modificarlas, solicita la reapertura.<?php if ($solicitud_docente_pendiente): ?> Ya tienes una solicitud de reapertura pendiente.<?php endif; ?> <a href="<?= BASE_URL ?>modulos/reaperturas.php">Ver solicitudes de reapertura</a>.</div>
<?php endif; ?>
<form method="post" action="notas.php">
    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
    <input type="hidden" name="op" value="guardar">
    <input type="hidden" name="seccion" value="<?= $id_seccion ?>">
    <input type="hidden" name="asignatura" value="<?= $id_asignatura ?>">
    <input type="hidden" name="periodo" value="<?= $id_periodo ?>">
    <div class="tabla-scroll">
    <table class="table table-striped">
        <thead>
            <tr><th>Estudiante</th><th>Habilitación</th><th>Práctica</th><th>Examen</th><th>Promedio</th><th>Conclusión descriptiva</th></tr>
        </thead>
        <tbody>
            <?php foreach ($estudiantes as $est): ?>
            <?php $id_mat = (int)$est['id_matricula']; $habilitada = matriculaHabilitada($pdo, $id_mat); $notas_est = $notas_existentes[$id_mat] ?? []; $prom = promedioAsignatura(array_values($notas_est), $nivel_lista); $conclusion_est = ''; foreach ($notas_est as $ne) { if (!empty($ne['conclusion'])) { $conclusion_est = $ne['conclusion']; break; } } ?>
            <tr>
                <td><?= htmlspecialchars(nombreCompletoFase3($est)) ?><br><small class="text-muted"><?= htmlspecialchars($est['nro_documento']) ?></small>
                    <?php if (isset($errores_fila[$id_mat])): ?><br><span class="text-danger"><?= htmlspecialchars($errores_fila[$id_mat]) ?></span><?php endif; ?>
                </td>
                <td><?= $habilitada ? '<span class="badge bg-success">HABILITADO</span>' : '<span class="badge bg-danger">NO HABILITADO</span>' ?></td>
                <?php foreach (tiposEvaluacion() as $tipo): ?>
                <?php $ex = $notas_est[$tipo] ?? null; ?>
                <td>
                    <?php if ($es_primaria_lista): ?>
                    <select class="form-select" name="nota[<?= $id_mat ?>][<?= $tipo ?>][lit]"<?= !$puede_aqui || !$habilitada || $periodo_cerrado || $cierre_docente !== null ? ' disabled' : '' ?>>
                        <option value="">—</option>
                        <?php foreach (['AD', 'A', 'B', 'C'] as $lit): ?>
                        <option value="<?= $lit ?>"<?= ($ex['nota_literal'] ?? '') === $lit ? ' selected' : '' ?>><?= $lit ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <input class="form-control" type="number" name="nota[<?= $id_mat ?>][<?= $tipo ?>][num]" min="0" max="20" step="0.01" value="<?= ($ex !== null && $ex['nota_num'] !== null) ? htmlspecialchars($ex['nota_num']) : '' ?>" placeholder="0-20"<?= !$puede_aqui || !$habilitada || $periodo_cerrado || $cierre_docente !== null ? ' disabled' : '' ?>>
                    <?php if ($ex !== null && $ex['nota_num'] !== null): ?><br><small class="text-muted">Literal: <?= literalDeNotaNum($ex['nota_num']) ?></small><?php endif; ?>
                    <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td><?= $prom === null ? '—' : htmlspecialchars(number_format((float)$prom['num'], 2) . ' (' . $prom['literal'] . ')') ?></td>
                <td><input class="form-control" type="text" name="conclusion[<?= $id_mat ?>]" maxlength="255" value="<?= htmlspecialchars($conclusion_est) ?>" placeholder="Conclusión descriptiva CNEB"<?= !$puede_aqui || !$habilitada || $periodo_cerrado || $cierre_docente !== null ? ' disabled' : '' ?>></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($estudiantes)): ?>
            <tr><td colspan="6" class="text-muted">Sin estudiantes matriculados activos en esta sección.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php if ($puede_aqui && !$periodo_cerrado && $cierre_docente === null): ?>
    <p class="text-muted">La nota numérica y la literal son excluyentes. Solo se guardan las filas con nota; las vacías quedan como están. Las matrículas no habilitadas no reciben notas.</p>
    <button class="btn btn-primary" type="submit">Guardar notas</button>
    <?php endif; ?>
</form>
<?php if ($puede_aqui && !$periodo_cerrado && $cierre_docente === null && $rol_sesion === 'docente' && tienePermiso($pdo, 'cierre.cerrar')): ?>
<form method="post" action="notas.php" class="mt-2" id="form-cerrar-notas">
    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
    <input type="hidden" name="op" value="cerrar_notas">
    <input type="hidden" name="seccion" value="<?= $id_seccion ?>">
    <input type="hidden" name="asignatura" value="<?= $id_asignatura ?>">
    <input type="hidden" name="periodo" value="<?= $id_periodo ?>">
    <button class="btn btn-danger" type="submit">Cerrar notas</button>
</form>
<div class="modal fade" id="modal-cerrar-notas" tabindex="-1" aria-labelledby="modal-cerrar-notas-titulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-cerrar-notas-titulo">¿Cerrar las notas?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p>Ya no podrás modificar estas notas hasta que se apruebe su reapertura.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-danger" id="confirmar-cerrar-notas">Sí, cerrar notas</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
<?php elseif ($seccion_elegida !== null || $id_asignatura > 0 || $id_periodo > 0): ?>
<p class="text-muted">Elige asignatura, sección y bimestre para ver la lista de estudiantes.</p>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
