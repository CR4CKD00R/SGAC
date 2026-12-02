<?php
// matriculas.php — Matrícula de estudiantes con su constancia.
// Solo se matricula en secciones del año escolar vigente y
// con vacantes. Una sola matrícula por estudiante y año: el
// módulo lo comprueba antes y el trigger de la base también
// lo rechaza (error 1644). Al matricular genera el código
// MAT-<año>-<consecutivo> y las cuentas del estudiante y de
// sus apoderados vinculados (tabla puente, sin id_apoderado en
// la matrícula). La institución es única e implícita: no hay
// columna ni código de institución. La lista muestra
// el estado de habilitación cuando la columna existe.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/cuentas.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'matriculas.ver');
$puede_gestionar = tienePermiso($pdo, 'matriculas.gestionar');

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Cuentas generadas al matricular, para mostrarlas una sola vez.
$cuentas_mostradas = $_SESSION['cuentas_mostradas'] ?? null;
unset($_SESSION['cuentas_mostradas']);

// Año escolar vigente de la institución (vigente = 1; si no
// hay ninguno marcado, el más reciente). Null si no hay años.
function anioVigente($pdo) {
    $stmt = $pdo->prepare('SELECT id_anio, anio FROM tb_anio_escolar WHERE vigente = 1 ORDER BY anio DESC LIMIT 1');
    $stmt->execute([]);
    $vigente = $stmt->fetch();
    if ($vigente) {
        return $vigente;
    }
    $stmt = $pdo->prepare('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC LIMIT 1');
    $stmt->execute([]);
    return $stmt->fetch() ?: null;
}

// Matrículas activas de una sección (las anuladas liberan la vacante).
function matriculadosSeccion($pdo, $id_seccion) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_matricula WHERE id_seccion = ? AND estado = 'activa'");
        $stmt->execute([$id_seccion]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        // Sin la columna estado (03_fase2.sql aún no aplicado),
        // se cuentan todas las matrículas de la sección.
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM tb_matricula WHERE id_seccion = ?');
        $stmt->execute([$id_seccion]);
        return (int)$stmt->fetchColumn();
    }
}

// Vacantes de una sección: capacidad menos matriculados
// activos, nunca negativas. Null si no tiene capacidad definida.
function vacantesSeccion($pdo, $id_seccion, $capacidad_max) {
    if ($capacidad_max === null || $capacidad_max === '') {
        return null;
    }
    return max(0, (int)$capacidad_max - matriculadosSeccion($pdo, $id_seccion));
}

// ¿El estudiante ya tiene matrícula (activa o anulada) en ese año?
// El trigger también lo impide, así que se comprueba antes para
// mostrar el error claro sin llegar a la base.
function tieneMatriculaEnAnio($pdo, $id_estudiante, $id_anio) {
    $stmt = $pdo->prepare('SELECT m.id_matricula FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion WHERE m.id_estudiante = ? AND s.id_anio = ? LIMIT 1');
    $stmt->execute([$id_estudiante, $id_anio]);
    return (bool)$stmt->fetch();
}

// Código de matrícula MAT-<año>-<consecutivo de 3 dígitos>,
// consecutivo por año. Se calcula dentro de la
// transacción; la clave única (codigo) lo respalda.
function generarCodigoMatricula($pdo, $anio) {
    $prefijo = 'MAT-' . (int)$anio . '-';
    $stmt = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(codigo, 10) AS UNSIGNED)) FROM tb_matricula WHERE codigo LIKE ?');
    $stmt->execute([$prefijo . '%']);
    $maximo = (int)$stmt->fetchColumn();
    return $prefijo . str_pad($maximo + 1, 3, '0', STR_PAD_LEFT);
}

// Nombre completo con apellidos primero, como en los registros.
function nombreCompleto($fila) {
    return trim(($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? '') . ', ' . ($fila['nombres'] ?? ''));
}

$anio_vigente = anioVigente($pdo);

// La columna habilitacion la crea el módulo de Habilitación;
// sin ella la lista no muestra ese estado.
$tiene_habilitacion = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM tb_matricula LIKE 'habilitacion'");
    $tiene_habilitacion = (bool)$stmt->fetch();
} catch (PDOException $e) {
    $tiene_habilitacion = false;
}
$columna_habilitacion = $tiene_habilitacion ? ', m.habilitacion' : '';

$accion = $_GET['accion'] ?? 'lista';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/matriculas.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'matricular') {
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para registrar matrículas.';
            header('Location: ' . BASE_URL . 'modulos/matriculas.php');
            exit;
        }
        $id_estudiante = (int)($_POST['id_estudiante'] ?? 0);
        $id_seccion = (int)($_POST['id_seccion'] ?? 0);
        $fecha_matricula = $_POST['fecha_matricula'] ?? '';
        $error_matricula = '';
        // La fecha debe ser válida y no futura.
        $d = DateTime::createFromFormat('Y-m-d', $fecha_matricula);
        if (!$d || $d->format('Y-m-d') !== $fecha_matricula) {
            $error_matricula = 'La fecha de matrícula no es válida.';
        } elseif ($fecha_matricula > date('Y-m-d')) {
            $error_matricula = 'La fecha de matrícula no puede ser futura.';
        }
        // (a) Debe existir año escolar vigente.
        if ($error_matricula === '' && $anio_vigente === null) {
            $error_matricula = 'No hay año escolar vigente. Registra primero el año escolar para poder matricular.';
        }
        // El estudiante debe existir, estar activo y ser de la institución.
        $estudiante = null;
        if ($error_matricula === '') {
            $stmt = $pdo->prepare('SELECT id_estudiante, ap_paterno, ap_materno, nombres, estado FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
            $stmt->execute([$id_estudiante]);
            $estudiante = $stmt->fetch();
            if (!$estudiante) {
                $error_matricula = 'El estudiante no existe.';
            } elseif ((int)$estudiante['estado'] !== 1) {
                $error_matricula = 'El estudiante está inactivo.';
            }
        }
        // La sección debe existir, estar activa y ser del año vigente.
        $seccion = null;
        if ($error_matricula === '') {
            $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, s.capacidad_max, s.estado, s.id_anio, g.nombre AS grado, n.nombre AS nivel FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE s.id_seccion = ? LIMIT 1');
            $stmt->execute([$id_seccion]);
            $seccion = $stmt->fetch();
            if (!$seccion) {
                $error_matricula = 'La sección no existe.';
            } elseif ((int)$seccion['estado'] !== 1) {
                $error_matricula = 'La sección está inactiva.';
            } elseif ((int)$seccion['id_anio'] !== (int)$anio_vigente['id_anio']) {
                $error_matricula = 'La sección no pertenece al año escolar vigente.';
            }
        }
        // (c) Una sola matrícula por estudiante y año.
        if ($error_matricula === '' && tieneMatriculaEnAnio($pdo, $id_estudiante, (int)$anio_vigente['id_anio'])) {
            $error_matricula = 'El estudiante ya tiene matrícula en el año ' . (int)$anio_vigente['anio'] . '. Solo se permite una matrícula por estudiante y año.';
        }
        // (b) La sección debe tener vacantes.
        if ($error_matricula === '') {
            $vacantes = vacantesSeccion($pdo, $id_seccion, $seccion['capacidad_max']);
            if ($vacantes !== null && $vacantes <= 0) {
                $error_matricula = 'La sección ' . $seccion['nombre'] . ' (' . $seccion['nivel'] . ' - ' . $seccion['grado'] . ') no tiene vacantes.';
            }
        }
        if ($error_matricula !== '') {
            $_SESSION['error'] = $error_matricula;
            header('Location: ' . BASE_URL . 'modulos/matriculas.php?accion=nueva');
            exit;
        }
        // Alta en transacción: la sección se bloquea para que
        // dos matrículas a la vez no ocupen la última vacante.
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT capacidad_max FROM tb_seccion WHERE id_seccion = ? FOR UPDATE');
            $stmt->execute([$id_seccion]);
            $fila_bloqueada = $stmt->fetch();
            if (!$fila_bloqueada) {
                throw new RuntimeException('La sección no existe.');
            }
            $vacantes = vacantesSeccion($pdo, $id_seccion, $fila_bloqueada['capacidad_max']);
            if ($vacantes !== null && $vacantes <= 0) {
                throw new RuntimeException('La sección ya no tiene vacantes.');
            }
            if (tieneMatriculaEnAnio($pdo, $id_estudiante, (int)$anio_vigente['id_anio'])) {
                throw new RuntimeException('El estudiante ya tiene matrícula en el año ' . (int)$anio_vigente['anio'] . '. Solo se permite una matrícula por estudiante y año.');
            }
            // (e) Código de matrícula.
            $codigo = generarCodigoMatricula($pdo, (int)$anio_vigente['anio']);
            $stmt = $pdo->prepare("INSERT INTO tb_matricula (id_estudiante, id_seccion, codigo, fecha_matricula, estado) VALUES (?, ?, ?, ?, 'activa')");
            $stmt->execute([$id_estudiante, $id_seccion, $codigo, $fecha_matricula]);
            $id_matricula = (int)$pdo->lastInsertId();
            // (d) Cuentas del estudiante y de sus apoderados
            // vinculados, solo si aún no las tienen.
            $cuentas = [];
            $cuenta_est = generarCuentaEstudiante($pdo, $id_estudiante);
            if ($cuenta_est !== false) {
                $cuentas[] = ['tipo' => 'estudiante', 'nombre' => nombreCompleto($estudiante), 'usuario' => $cuenta_est['usuario'], 'clave' => $cuenta_est['clave_temporal']];
            }
            $stmt = $pdo->prepare('SELECT a.id_apoderado, a.ap_paterno, a.ap_materno, a.nombres FROM tb_apoderado_estudiante ae JOIN tb_apoderado a ON a.id_apoderado = ae.id_apoderado WHERE ae.id_estudiante = ? AND a.estado = 1');
            $stmt->execute([$id_estudiante]);
            $apoderados = $stmt->fetchAll();
            foreach ($apoderados as $apo) {
                $cuenta_apo = generarCuentaApoderado($pdo, (int)$apo['id_apoderado']);
                if ($cuenta_apo !== false) {
                    $cuentas[] = ['tipo' => 'apoderado', 'nombre' => nombreCompleto($apo), 'usuario' => $cuenta_apo['usuario'], 'clave' => $cuenta_apo['clave_temporal']];
                }
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // El trigger trg_matricula_unica_por_anio rechaza la
            // matrícula duplicada con el error 1644 (SQLSTATE 45000).
            $es_trigger = (int)($e->errorInfo[1] ?? 0) === 1644 || $e->getCode() === '45000' || stripos($e->getMessage(), 'ya tiene matricula') !== false;
            if ($es_trigger) {
                $_SESSION['error'] = 'El estudiante ya tiene matrícula en el año ' . (int)$anio_vigente['anio'] . '. Solo se permite una matrícula por estudiante y año.';
            } elseif ((int)($e->errorInfo[1] ?? 0) === 1062 && stripos($e->getMessage(), 'uq_matricula_institucion_codigo') !== false) {
                $_SESSION['error'] = 'El código de matrícula se generó duplicado. Vuelve a intentarlo.';
            } elseif ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $_SESSION['error'] = 'El estudiante ya tiene matrícula en esa sección.';
            } else {
                $_SESSION['error'] = 'No se pudo registrar la matrícula.';
            }
            header('Location: ' . BASE_URL . 'modulos/matriculas.php?accion=nueva');
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $_SESSION['error'] = $e->getMessage();
            header('Location: ' . BASE_URL . 'modulos/matriculas.php?accion=nueva');
            exit;
        }
        if (!empty($cuentas)) {
            $_SESSION['cuentas_mostradas'] = $cuentas;
        }
        $_SESSION['mensaje'] = 'Matrícula ' . $codigo . ' registrada.' . (empty($cuentas) ? '' : ' Se generaron cuentas nuevas: entrégalas en persona, las claves solo se muestran una vez.');
        header('Location: ' . BASE_URL . 'modulos/constancia.php?id=' . $id_matricula);
        exit;
    } elseif (($_POST['op'] ?? '') === 'anular') {
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para anular matrículas.';
            header('Location: ' . BASE_URL . 'modulos/matriculas.php');
            exit;
        }
        $id_matricula = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.estado, e.ap_paterno, e.ap_materno, e.nombres FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_matricula = ? LIMIT 1");
        $stmt->execute([$id_matricula]);
        $fila = $stmt->fetch();
        if (!$fila) {
            header('Location: ' . BASE_URL . 'modulos/matriculas.php');
            exit;
        }
        if ($fila['estado'] === 'anulada') {
            $_SESSION['error'] = 'La matrícula ya está anulada.';
        } else {
            $stmt = $pdo->prepare("UPDATE tb_matricula SET estado = 'anulada' WHERE id_matricula = ?");
            $stmt->execute([$id_matricula]);
            $_SESSION['mensaje'] = 'Matrícula anulada. La vacante queda libre, pero el estudiante no puede volver a matricularse en el mismo año.';
        }
        header('Location: ' . BASE_URL . 'modulos/matriculas.php');
        exit;
    }
}

// Secciones del año vigente, con grado, nivel y vacantes.
$secciones_vigentes = [];
if ($anio_vigente !== null) {
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, s.capacidad_max, s.estado, g.nombre AS grado, n.nombre AS nivel FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE s.id_anio = ? ORDER BY n.nombre, g.nombre, s.nombre');
    $stmt->execute([(int)$anio_vigente['id_anio']]);
    $secciones_vigentes = $stmt->fetchAll();
    foreach ($secciones_vigentes as &$s) {
        $s['vacantes'] = vacantesSeccion($pdo, (int)$s['id_seccion'], $s['capacidad_max']);
    }
    unset($s);
}

// Estudiantes activos sin matrícula en el año vigente (para el formulario).
$estudiantes_disponibles = [];
if ($anio_vigente !== null) {
    $stmt = $pdo->prepare('SELECT e.id_estudiante, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento FROM tb_estudiante e WHERE e.estado = 1 AND NOT EXISTS (SELECT 1 FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion WHERE m.id_estudiante = e.id_estudiante AND s.id_anio = ?) ORDER BY e.ap_paterno, e.ap_materno, e.nombres');
    $stmt->execute([(int)$anio_vigente['id_anio']]);
    $estudiantes_disponibles = $stmt->fetchAll();
}

// Años escolares, para el filtro de la lista.
$stmt = $pdo->prepare('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC');
$stmt->execute([]);
$anios = $stmt->fetchAll();

// Todas las secciones de la institución, para el filtro de la lista.
$stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
$stmt->execute([]);
$secciones_filtro = $stmt->fetchAll();

// Lista con buscador, filtro por sección y año, y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$filtro_seccion = (int)($_GET['seccion'] ?? 0);
$filtro_anio = (int)($_GET['anio'] ?? 0);
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

$condiciones = [];
$parametros = [];
if ($buscar !== '') {
    [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['e.nombres', 'e.ap_paterno', 'e.ap_materno', 'e.nro_documento', 'm.codigo'], $buscar);
    if ($condicion_buscar !== '') {
        $condiciones[] = $condicion_buscar;
        $parametros = array_merge($parametros, $parametros_buscar);
    }
}
if ($filtro_seccion > 0) {
    $condiciones[] = 'm.id_seccion = ?';
    $parametros[] = $filtro_seccion;
}
if ($filtro_anio > 0) {
    $condiciones[] = 's.id_anio = ?';
    $parametros[] = $filtro_anio;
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

$stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado$columna_habilitacion, e.ap_paterno, e.ap_materno, e.nombres, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio $donde ORDER BY m.fecha_matricula DESC, m.id_matricula DESC LIMIT $por_pagina OFFSET $inicio");
$stmt->execute($parametros);
$matriculas = $stmt->fetchAll();

$enlace_pagina = function ($p) use ($buscar, $filtro_seccion, $filtro_anio) {
    $q = ['pagina' => $p];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    if ($filtro_seccion > 0) {
        $q['seccion'] = $filtro_seccion;
    }
    if ($filtro_anio > 0) {
        $q['anio'] = $filtro_anio;
    }
    return BASE_URL . 'modulos/matriculas.php?' . http_build_query($q);
};

$titulo_pagina = 'Matrículas';
$menu_activo = 'matriculas';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Matrículas</h1>
<p class="text-muted">Una matrícula por estudiante y año escolar, solo en secciones del año vigente y con vacantes.</p>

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
<?php if ($anio_vigente === null): ?>
<div class="alert alert-warning">No hay año escolar vigente. Registra primero el año escolar para poder matricular.</div>
<?php endif; ?>

<?php if ($accion === 'nueva' && $puede_gestionar): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5">Nueva matrícula — Año <?= (int)($anio_vigente['anio'] ?? 0) ?></h2>
        <?php if ($anio_vigente === null): ?>
        <p class="text-muted">Sin año escolar vigente no se puede matricular.</p>
        <?php elseif (empty($estudiantes_disponibles)): ?>
        <p class="text-muted">No hay estudiantes activos sin matrícula en el año vigente. Registra primero al estudiante desde el módulo de Estudiantes.</p>
        <?php elseif (empty($secciones_vigentes)): ?>
        <p class="text-muted">No hay secciones en el año vigente. Créalas desde el módulo de Estructura.</p>
        <?php else: ?>
        <form method="post" action="matriculas.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="matricular">
            <div class="row g-2">
                <div class="col-md-6">
                    <label class="form-label" for="id_estudiante">Estudiante</label>
                    <select class="form-select" id="id_estudiante" name="id_estudiante" required>
                        <option value="">Elige un estudiante</option>
                        <?php foreach ($estudiantes_disponibles as $e): ?>
                        <option value="<?= (int)$e['id_estudiante'] ?>"><?= htmlspecialchars(nombreCompleto($e) . ' (' . $e['nro_documento'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Solo aparecen los estudiantes activos sin matrícula en el año vigente.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="id_seccion">Sección</label>
                    <select class="form-select" id="id_seccion" name="id_seccion" required>
                        <option value="">Elige una sección</option>
                        <?php foreach ($secciones_vigentes as $s): ?>
                        <?php $sin_vacantes = $s['vacantes'] !== null && $s['vacantes'] <= 0; ?>
                        <option value="<?= (int)$s['id_seccion'] ?>"<?= $sin_vacantes || (int)$s['estado'] !== 1 ? ' disabled' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' - Sección ' . $s['nombre'] . ' (vacantes: ' . ($s['vacantes'] === null ? 'sin límite' : $s['vacantes']) . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Solo secciones del año vigente. Las secciones sin vacantes no se pueden elegir.</div>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="fecha_matricula">Fecha de matrícula</label>
                    <input class="form-control" type="date" id="fecha_matricula" name="fecha_matricula" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                </div>
            </div>
            <p class="text-muted mt-2">Al matricular se genera el código de matrícula y, si aún no las tienen, las cuentas del estudiante y de sus apoderados vinculados. Las claves temporales se muestran una sola vez.</p>
            <button class="btn btn-primary" type="submit">Registrar matrícula</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/matriculas.php">Cancelar</a>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php else: ?>
<?php if ($puede_gestionar): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Matrículas registradas</h2>
    <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/matriculas.php?accion=nueva">+ Nueva matrícula</a>
</div>
<?php else: ?>
<h2 class="h5 mb-3">Matrículas registradas</h2>
<?php endif; ?>
<form method="get" action="matriculas.php" class="row g-2 mb-3">
    <div class="col-md-4">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por estudiante, documento o código..." value="<?= htmlspecialchars($buscar) ?>">
    </div>
    <div class="col-md-3">
        <select class="form-select" name="seccion">
            <option value="0">Sección: Todas</option>
            <?php foreach ($secciones_filtro as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $filtro_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' - ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2">
        <select class="form-select" name="anio">
            <option value="0">Año: Todos</option>
            <?php foreach ($anios as $a): ?>
            <option value="<?= (int)$a['id_anio'] ?>"<?= $filtro_anio === (int)$a['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2">
        <button class="btn btn-primary" type="submit">Buscar</button>
    </div>
</form>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Código</th><th>Estudiante</th><th>Sección</th><th>Año</th><th>Fecha</th><th>Estado</th><?php if ($tiene_habilitacion): ?><th>Habilitación</th><?php endif; ?><th>Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($matriculas as $m): ?>
        <tr>
            <td><?= htmlspecialchars($m['codigo'] ?? 'Sin código') ?></td>
            <td><?= htmlspecialchars(nombreCompleto($m)) ?></td>
            <td><?= htmlspecialchars($m['nivel'] . ' - ' . $m['grado'] . ' - ' . $m['seccion']) ?></td>
            <td><?= (int)$m['anio'] ?></td>
            <td><?= htmlspecialchars(date('d/m/Y', strtotime($m['fecha_matricula']))) ?></td>
            <td><?= $m['estado'] === 'anulada' ? '<span class="badge bg-secondary">ANULADA</span>' : '<span class="badge bg-success">ACTIVA</span>' ?></td>
            <?php if ($tiene_habilitacion): ?>
            <td><?= ($m['habilitacion'] ?? 'pendiente') === 'habilitado' ? '<span class="badge bg-success">HABILITADO</span>' : (($m['habilitacion'] ?? 'pendiente') === 'no_habilitado' ? '<span class="badge bg-danger">NO HABILITADO</span>' : '<span class="badge bg-warning text-dark">PENDIENTE</span>') ?></td>
            <?php endif; ?>
            <td>
                <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/constancia.php?id=<?= (int)$m['id_matricula'] ?>">Constancia</a>
                <?php if ($puede_gestionar && $m['estado'] !== 'anulada'): ?>
                <form method="post" action="matriculas.php" class="d-inline form-confirmar" data-mensaje="¿Anular la matrícula <?= htmlspecialchars($m['codigo'] ?? '') ?>? La vacante queda libre, pero el estudiante no podrá volver a matricularse en el mismo año.">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="anular">
                    <input type="hidden" name="id" value="<?= (int)$m['id_matricula'] ?>">
                    <button class="btn btn-sm btn-danger" type="submit">Anular</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($matriculas)): ?>
        <tr><td colspan="<?= $tiene_habilitacion ? 8 : 7 ?>" class="text-muted">Sin matrículas para este filtro.</td></tr>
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
