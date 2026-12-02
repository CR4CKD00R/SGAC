<?php
// institucion.php — Datos de la única institución, año
// escolar y periodos (bimestres 1-4). Solo se edita la
// institución existente: no se crea otra.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'institucion.ver');
$puede_editar = tienePermiso($pdo, 'institucion.editar');
$puede_periodo = tienePermiso($pdo, 'periodo.gestionar');
$puede_cerrar = tienePermiso($pdo, 'periodo.cerrar');

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// La columna vigente de tb_anio_escolar puede no existir aún
// en el esquema; sin ella el año vigente es el más reciente.
$tiene_vigente = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM tb_anio_escolar LIKE 'vigente'");
    $tiene_vigente = (bool)$stmt->fetch();
} catch (PDOException $e) {
    $tiene_vigente = false;
}

// La columna cerrado de tb_periodo puede no existir aún
// en el esquema; sin ella no se puede cerrar bimestres.
$tiene_cierre = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM tb_periodo LIKE 'cerrado'");
    $tiene_cierre = (bool)$stmt->fetch();
} catch (PDOException $e) {
    $tiene_cierre = false;
}

// Las columnas de reapertura del periodo (migración 06)
// pueden no existir aún; sin ellas un periodo culminado no
// se puede reabrir y solo cuenta el cierre manual.
$tiene_reapertura = false;
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM tb_periodo LIKE 'reabierto'");
    $tiene_reapertura = (bool)$stmt->fetch();
} catch (PDOException $e) {
    $tiene_reapertura = false;
}

// Las columnas nuevas de tb_institucion (v2l) pueden no
// existir aún; sin ellas el formulario no las muestra ni
// las guarda.
$tiene_codigo_local = false;
$tiene_director = false;
$tiene_ugel = false;
$tiene_gestion = false;
foreach (['codigo_local' => 'tiene_codigo_local', 'director' => 'tiene_director', 'ugel' => 'tiene_ugel', 'gestion' => 'tiene_gestion'] as $columna_inst => $variable_inst) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM tb_institucion LIKE '" . $columna_inst . "'");
        $$variable_inst = (bool)$stmt->fetch();
    } catch (PDOException $e) {
        $$variable_inst = false;
    }
}

$stmt = $pdo->query('SELECT nombre, codigo_modular' . ($tiene_codigo_local ? ', codigo_local' : '') . ($tiene_director ? ', director' : '') . ($tiene_ugel ? ', ugel' : '') . ($tiene_gestion ? ', gestion' : '') . ', modo_trabajo, direccion, telefono, correo, pagina_web FROM tb_institucion LIMIT 1');
$institucion = $stmt->fetch();
if (!$institucion) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}
$form = $institucion;
$etiqueta_periodo = 'Bimestre';

// Años escolares de la institución, del más reciente al más antiguo.
$columna_vigente = $tiene_vigente ? ', vigente' : ', 0 AS vigente';
$stmt = $pdo->query('SELECT id_anio, anio, fecha_inicio, fecha_fin' . $columna_vigente . ' FROM tb_anio_escolar ORDER BY anio DESC');
$anios = $stmt->fetchAll();
$anio_vigente = null;
foreach ($anios as $a) {
    if ((int)$a['vigente'] === 1) {
        $anio_vigente = $a;
        break;
    }
}
if ($anio_vigente === null && !empty($anios)) {
    $anio_vigente = $anios[0];
}

// Año seleccionado para ver sus periodos: el vigente, salvo
// que se pida otro año válido de la institución.
$anio_sel = (int)($_GET['anio'] ?? 0);
$anio_seleccionado = null;
foreach ($anios as $a) {
    if ((int)$a['id_anio'] === $anio_sel) {
        $anio_seleccionado = $a;
    }
}
if ($anio_seleccionado === null) {
    $anio_seleccionado = $anio_vigente;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
    } elseif (($_POST['op'] ?? '') === 'guardar_institucion') {
        if (!$puede_editar) {
            $_SESSION['error'] = 'No tienes permiso para editar la institución.';
        } else {
            $form['nombre'] = trim($_POST['nombre'] ?? '');
            $form['codigo_modular'] = trim($_POST['codigo_modular'] ?? '');
            $form['codigo_local'] = trim($_POST['codigo_local'] ?? '');
            $form['director'] = trim($_POST['director'] ?? '');
            $form['ugel'] = trim($_POST['ugel'] ?? '');
            $form['gestion'] = trim($_POST['gestion'] ?? '');
            $form['modo_trabajo'] = $_POST['modo_trabajo'] ?? '';
            $form['direccion'] = trim($_POST['direccion'] ?? '');
            $form['telefono'] = trim($_POST['telefono'] ?? '');
            $form['correo'] = trim($_POST['correo'] ?? '');
            $form['pagina_web'] = trim($_POST['pagina_web'] ?? '');
            if ($form['pagina_web'] !== '' && !preg_match('#^https?://#i', $form['pagina_web'])) {
                $form['pagina_web'] = 'https://' . $form['pagina_web'];
            }
            if ($form['nombre'] === '') {
                $_SESSION['error'] = 'El nombre es obligatorio.';
            } elseif (mb_strlen($form['nombre']) > 150) {
                $_SESSION['error'] = 'El nombre no puede pasar de 150 caracteres.';
            } elseif (mb_strlen($form['codigo_modular']) > 10) {
                $_SESSION['error'] = 'El código modular no puede pasar de 10 caracteres.';
            } elseif (mb_strlen($form['codigo_local']) > 10) {
                $_SESSION['error'] = 'El código de local no puede pasar de 10 caracteres.';
            } elseif (mb_strlen($form['director']) > 150) {
                $_SESSION['error'] = 'El director no puede pasar de 150 caracteres.';
            } elseif (mb_strlen($form['ugel']) > 100) {
                $_SESSION['error'] = 'La UGEL no puede pasar de 100 caracteres.';
            } elseif (mb_strlen($form['gestion']) > 100) {
                $_SESSION['error'] = 'La gestión no puede pasar de 100 caracteres.';
            } elseif (!in_array($form['modo_trabajo'], ['presencial', 'virtual', 'hibrido'], true)) {
                $_SESSION['error'] = 'El modo de trabajo no es válido.';
            } elseif (mb_strlen($form['direccion']) > 200) {
                $_SESSION['error'] = 'La dirección no puede pasar de 200 caracteres.';
            } elseif (mb_strlen($form['telefono']) > 20) {
                $_SESSION['error'] = 'El teléfono no puede pasar de 20 caracteres.';
            } elseif ($form['correo'] !== '' && !filter_var($form['correo'], FILTER_VALIDATE_EMAIL)) {
                $_SESSION['error'] = 'El correo no es válido.';
            } elseif (mb_strlen($form['correo']) > 100) {
                $_SESSION['error'] = 'El correo no puede pasar de 100 caracteres.';
            } elseif ($form['pagina_web'] !== '' && !filter_var($form['pagina_web'], FILTER_VALIDATE_URL)) {
                $_SESSION['error'] = 'La página web no es válida.';
            } elseif (mb_strlen($form['pagina_web']) > 150) {
                $_SESSION['error'] = 'La página web no puede pasar de 150 caracteres.';
            } else {
                // Solo se guardan las columnas que ya existen
                // en la base (las nuevas llegan con la v2l).
                $campos_inst = [
                    'nombre' => $form['nombre'],
                    'codigo_modular' => $form['codigo_modular'] !== '' ? $form['codigo_modular'] : null,
                    'modo_trabajo' => $form['modo_trabajo'],
                    'direccion' => $form['direccion'] !== '' ? $form['direccion'] : null,
                    'telefono' => $form['telefono'] !== '' ? $form['telefono'] : null,
                    'correo' => $form['correo'] !== '' ? $form['correo'] : null,
                    'pagina_web' => $form['pagina_web'] !== '' ? $form['pagina_web'] : null,
                ];
                if ($tiene_codigo_local) {
                    $campos_inst['codigo_local'] = $form['codigo_local'] !== '' ? $form['codigo_local'] : null;
                }
                if ($tiene_director) {
                    $campos_inst['director'] = $form['director'] !== '' ? $form['director'] : null;
                }
                if ($tiene_ugel) {
                    $campos_inst['ugel'] = $form['ugel'] !== '' ? $form['ugel'] : null;
                }
                if ($tiene_gestion) {
                    $campos_inst['gestion'] = $form['gestion'] !== '' ? $form['gestion'] : null;
                }
                $partes_set = [];
                $valores_set = [];
                foreach ($campos_inst as $columna_set => $valor_set) {
                    $partes_set[] = $columna_set . ' = ?';
                    $valores_set[] = $valor_set;
                }
                $stmt = $pdo->prepare('UPDATE tb_institucion SET ' . implode(', ', $partes_set) . ' LIMIT 1');
                $stmt->execute($valores_set);
                $_SESSION['mensaje'] = 'Datos guardados.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/institucion.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'anio_crear') {
        if (!$puede_periodo) {
            $_SESSION['error'] = 'No tienes permiso para gestionar el año escolar.';
        } else {
            $anio = (int)($_POST['anio'] ?? 0);
            $fecha_inicio = $_POST['fecha_inicio'] ?? '';
            $fecha_fin = $_POST['fecha_fin'] ?? '';
            if ($anio < 2000 || $anio > 2100) {
                $_SESSION['error'] = 'El año debe estar entre 2000 y 2100.';
            } elseif ($fecha_inicio === '' || $fecha_fin === '') {
                $_SESSION['error'] = 'Las fechas de inicio y fin son obligatorias.';
            } elseif ($fecha_fin < $fecha_inicio) {
                $_SESSION['error'] = 'La fecha de fin no puede ser anterior a la de inicio.';
            } else {
                try {
                    $stmt = $pdo->prepare('INSERT INTO tb_anio_escolar (anio, fecha_inicio, fecha_fin) VALUES (?, ?, ?)');
                    $stmt->execute([$anio, $fecha_inicio, $fecha_fin]);
                    $_SESSION['mensaje'] = 'Año escolar creado.';
                } catch (PDOException $e) {
                    $_SESSION['error'] = 'Ese año escolar ya existe.';
                }
            }
        }
        header('Location: ' . BASE_URL . 'modulos/institucion.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'anio_vigente') {
        if (!$puede_periodo) {
            $_SESSION['error'] = 'No tienes permiso para gestionar el año escolar.';
        } elseif (!$tiene_vigente) {
            $_SESSION['error'] = 'La base de datos aún no tiene la columna vigente en el año escolar.';
        } else {
            $id_anio = (int)($_POST['id_anio'] ?? 0);
            $stmt = $pdo->prepare('SELECT anio FROM tb_anio_escolar WHERE id_anio = ? LIMIT 1');
            $stmt->execute([$id_anio]);
            $fila_anio = $stmt->fetch();
            if (!$fila_anio) {
                $_SESSION['error'] = 'El año escolar no existe.';
            } else {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('UPDATE tb_anio_escolar SET vigente = 0');
                $stmt->execute();
                $stmt = $pdo->prepare('UPDATE tb_anio_escolar SET vigente = 1 WHERE id_anio = ?');
                $stmt->execute([$id_anio]);
                $pdo->commit();
                $_SESSION['mensaje'] = 'Año escolar ' . $fila_anio['anio'] . ' marcado como vigente.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/institucion.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'periodo_crear') {
        $id_anio = (int)($_POST['id_anio'] ?? 0);
        if (!$puede_periodo) {
            $_SESSION['error'] = 'No tienes permiso para gestionar los periodos.';
        } else {
            $nombre_periodo = trim($_POST['nombre'] ?? '');
            $bimestre = (int)($_POST['bimestre'] ?? 0);
            $fecha_inicio = $_POST['fecha_inicio'] ?? '';
            $fecha_fin = $_POST['fecha_fin'] ?? '';
            $anio_periodo = null;
            foreach ($anios as $a) {
                if ((int)$a['id_anio'] === $id_anio) {
                    $anio_periodo = $a;
                }
            }
            if ($anio_periodo === null) {
                $_SESSION['error'] = 'El año escolar no existe.';
            } elseif ($bimestre < 1 || $bimestre > 4) {
                $_SESSION['error'] = 'El ' . mb_strtolower($etiqueta_periodo) . ' debe estar entre 1 y 4.';
            } elseif (mb_strlen($nombre_periodo) > 50) {
                $_SESSION['error'] = 'El nombre no puede pasar de 50 caracteres.';
            } elseif ($fecha_inicio === '' || $fecha_fin === '') {
                $_SESSION['error'] = 'Las fechas de inicio y fin son obligatorias.';
            } elseif ($fecha_fin < $fecha_inicio) {
                $_SESSION['error'] = 'La fecha de fin no puede ser anterior a la de inicio.';
            } elseif ($fecha_inicio < $anio_periodo['fecha_inicio'] || $fecha_fin > $anio_periodo['fecha_fin']) {
                $_SESSION['error'] = 'Las fechas del periodo deben estar dentro del año escolar (' . $anio_periodo['fecha_inicio'] . ' a ' . $anio_periodo['fecha_fin'] . ').';
            } else {
                try {
                    $stmt = $pdo->prepare('INSERT INTO tb_periodo (id_anio, nombre, bimestre, fecha_inicio, fecha_fin) VALUES (?, ?, ?, ?, ?)');
                    $stmt->execute([$id_anio, $nombre_periodo !== '' ? $nombre_periodo : null, $bimestre, $fecha_inicio, $fecha_fin]);
                    $_SESSION['mensaje'] = $etiqueta_periodo . ' creado.';
                } catch (PDOException $e) {
                    $_SESSION['error'] = 'Ya existe un ' . mb_strtolower($etiqueta_periodo) . ' con ese número en ese año.';
                }
            }
        }
        $destino = BASE_URL . 'modulos/institucion.php';
        if ($id_anio > 0) {
            $destino .= '?anio=' . $id_anio;
        }
        header('Location: ' . $destino);
        exit;
    } elseif (($_POST['op'] ?? '') === 'periodo_cerrar' || ($_POST['op'] ?? '') === 'periodo_reabrir') {
        $cerrar = ($_POST['op'] ?? '') === 'periodo_cerrar';
        $id_periodo = (int)($_POST['id_periodo'] ?? 0);
        $id_anio = (int)($_POST['id_anio'] ?? 0);
        if (!$puede_cerrar) {
            $_SESSION['error'] = 'Solo el Director puede cerrar o reabrir bimestres.';
        } elseif (!$tiene_cierre) {
            $_SESSION['error'] = 'La base de datos aún no tiene las columnas de cierre de bimestre.';
        } else {
            $stmt = $pdo->prepare('SELECT bimestre FROM tb_periodo WHERE id_periodo = ? LIMIT 1');
            $stmt->execute([$id_periodo]);
            $fila_periodo = $stmt->fetch();
            if (!$fila_periodo) {
                $_SESSION['error'] = 'El bimestre no existe.';
            } else {
                $estado_periodo = infoEstadoPeriodo($pdo, $id_periodo);
                if ($cerrar && $estado_periodo['estado'] !== 'abierto') {
                    $_SESSION['error'] = 'Ese bimestre ya está ' . $estado_periodo['estado'] . '.';
                } elseif (!$cerrar && $estado_periodo['estado'] === 'abierto') {
                    $_SESSION['error'] = 'Ese bimestre ya está abierto.';
                } elseif (!$cerrar && !$estado_periodo['es_ultimo']) {
                    // Solo el último periodo se puede reabrir.
                    $_SESSION['error'] = 'Solo se puede reabrir el último periodo.';
                } else {
                    $id_usuario = (int)($_SESSION['id_usuario'] ?? 0);
                    if ($cerrar) {
                        // Al cerrar se limpia cualquier reapertura anterior.
                        if ($tiene_reapertura) {
                            $stmt = $pdo->prepare('UPDATE tb_periodo SET cerrado = 1, cerrado_por = ?, cerrado_fecha = ?, reabierto = 0, reabierto_por = NULL, reabierto_fecha = NULL WHERE id_periodo = ?');
                            $stmt->execute([$id_usuario, date('Y-m-d H:i:s'), $id_periodo]);
                        } else {
                            $stmt = $pdo->prepare('UPDATE tb_periodo SET cerrado = 1, cerrado_por = ?, cerrado_fecha = ? WHERE id_periodo = ?');
                            $stmt->execute([$id_usuario, date('Y-m-d H:i:s'), $id_periodo]);
                        }
                        $_SESSION['mensaje'] = 'Bimestre ' . (int)$fila_periodo['bimestre'] . '.º cerrado. Las notas ya no se pueden modificar.';
                    } else {
                        // Al reabrir queda ABIERTO aunque su fecha ya haya
                        // pasado; la reapertura queda registrada.
                        if ($tiene_reapertura) {
                            $stmt = $pdo->prepare('UPDATE tb_periodo SET cerrado = 0, cerrado_por = NULL, cerrado_fecha = NULL, reabierto = 1, reabierto_por = ?, reabierto_fecha = ? WHERE id_periodo = ?');
                            $stmt->execute([$id_usuario, date('Y-m-d H:i:s'), $id_periodo]);
                        } else {
                            $stmt = $pdo->prepare('UPDATE tb_periodo SET cerrado = 0, cerrado_por = NULL, cerrado_fecha = NULL WHERE id_periodo = ?');
                            $stmt->execute([$id_periodo]);
                        }
                        $_SESSION['mensaje'] = 'Bimestre ' . (int)$fila_periodo['bimestre'] . '.º reabierto. Las notas se pueden registrar de nuevo.';
                    }
                }
            }
        }
        $destino = BASE_URL . 'modulos/institucion.php';
        if ($id_anio > 0) {
            $destino .= '?anio=' . $id_anio;
        }
        header('Location: ' . $destino);
        exit;
    }
}

// Periodos del año seleccionado, en orden, con su estado
// de cierre y quién lo cerró (si la base ya tiene el cierre),
// y con su reapertura (si la base ya tiene la migración 06).
$periodos = [];
$id_ultimo_periodo = ultimoPeriodo($pdo);
if ($anio_seleccionado !== null) {
    $columnas_cierre = $tiene_cierre ? ', p.cerrado, u.username AS cerrado_por, p.cerrado_fecha' : ', 0 AS cerrado, NULL AS cerrado_por, NULL AS cerrado_fecha';
    $join_cierre = $tiene_cierre ? ' LEFT JOIN tb_usuario u ON u.id_usuario = p.cerrado_por' : '';
    if ($tiene_cierre && $tiene_reapertura) {
        $columnas_cierre .= ', p.reabierto, u2.username AS reabierto_por, p.reabierto_fecha';
        $join_cierre .= ' LEFT JOIN tb_usuario u2 ON u2.id_usuario = p.reabierto_por';
    } else {
        $columnas_cierre .= ', 0 AS reabierto, NULL AS reabierto_por, NULL AS reabierto_fecha';
    }
    $stmt = $pdo->prepare('SELECT p.id_periodo, p.nombre, p.bimestre, p.fecha_inicio, p.fecha_fin' . $columnas_cierre . ' FROM tb_periodo p' . $join_cierre . ' WHERE p.id_anio = ? ORDER BY p.bimestre');
    $stmt->execute([(int)$anio_seleccionado['id_anio']]);
    $periodos = $stmt->fetchAll();
}

$titulo_pagina = 'Institución y Periodo';
$menu_activo = 'institucion';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Institución y Periodo</h1>
<p class="text-muted">Datos de la institución, año escolar vigente y periodos (bimestres).</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if (!$tiene_vigente): ?>
<div class="alert alert-warning">La base de datos aún no tiene la columna <code>vigente</code> en el año escolar: mientras tanto, el año vigente es el más reciente y no se puede marcar otro.</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Datos de la institución</h2>
        <form method="post" action="institucion.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="guardar_institucion">
            <div class="form-seccion">Identificación</div>
            <div class="form-grid-2">
                <div class="ancho-completo">
                    <label class="form-label" for="nombre">Nombre</label>
                    <input class="form-control" type="text" id="nombre" name="nombre" value="<?= htmlspecialchars($form['nombre'] ?? '') ?>" required maxlength="150"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <div>
                    <label class="form-label" for="codigo_modular">Código modular</label>
                    <input class="form-control" type="text" id="codigo_modular" name="codigo_modular" value="<?= htmlspecialchars($form['codigo_modular'] ?? '') ?>" maxlength="10"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <?php if ($tiene_codigo_local): ?>
                <div>
                    <label class="form-label" for="codigo_local">Código de local</label>
                    <input class="form-control" type="text" id="codigo_local" name="codigo_local" value="<?= htmlspecialchars($form['codigo_local'] ?? '') ?>" maxlength="10"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <?php endif; ?>
                <div>
                    <label class="form-label" for="modo_trabajo">Modalidad</label>
                    <select class="form-select" id="modo_trabajo" name="modo_trabajo"<?= $puede_editar ? '' : ' disabled' ?>>
                        <?php foreach (['presencial' => 'Presencial', 'virtual' => 'Virtual', 'hibrido' => 'Híbrido'] as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= ($form['modo_trabajo'] ?? '') === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($tiene_director): ?>
                <div class="ancho-completo">
                    <label class="form-label" for="director">Director</label>
                    <input class="form-control" type="text" id="director" name="director" value="<?= htmlspecialchars($form['director'] ?? '') ?>" maxlength="150"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <?php endif; ?>
            </div>
            <?php if ($tiene_ugel || $tiene_gestion): ?>
            <div class="form-seccion">Gestión</div>
            <div class="form-grid-2">
                <?php if ($tiene_ugel): ?>
                <div>
                    <label class="form-label" for="ugel">UGEL</label>
                    <input class="form-control" type="text" id="ugel" name="ugel" value="<?= htmlspecialchars($form['ugel'] ?? '') ?>" maxlength="100"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <?php endif; ?>
                <?php if ($tiene_gestion): ?>
                <div>
                    <label class="form-label" for="gestion">Gestión</label>
                    <input class="form-control" type="text" id="gestion" name="gestion" value="<?= htmlspecialchars($form['gestion'] ?? '') ?>" maxlength="100"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="form-seccion">Ubicación</div>
            <div class="form-grid-2">
                <div class="ancho-completo">
                    <label class="form-label" for="direccion">Dirección</label>
                    <input class="form-control" type="text" id="direccion" name="direccion" value="<?= htmlspecialchars($form['direccion'] ?? '') ?>" maxlength="200"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
            </div>
            <div class="form-seccion">Contacto</div>
            <div class="form-grid-2">
                <div>
                    <label class="form-label" for="telefono">Teléfono</label>
                    <input class="form-control" type="text" id="telefono" name="telefono" value="<?= htmlspecialchars($form['telefono'] ?? '') ?>" maxlength="20"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <div>
                    <label class="form-label" for="correo">Correo</label>
                    <input class="form-control" type="email" id="correo" name="correo" value="<?= htmlspecialchars($form['correo'] ?? '') ?>" maxlength="100"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
                <div class="ancho-completo">
                    <label class="form-label" for="pagina_web">Página web</label>
                    <input class="form-control" type="text" id="pagina_web" name="pagina_web" value="<?= htmlspecialchars($form['pagina_web'] ?? '') ?>" maxlength="150" placeholder="https://www.ejemplo.edu.pe"<?= $puede_editar ? '' : ' disabled' ?>>
                </div>
            </div>
            <?php if ($puede_editar): ?>
            <button class="btn btn-primary" type="submit">Guardar</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Año escolar vigente</h2>
        <?php if ($anio_vigente !== null): ?>
        <p>Año vigente: <strong><?= (int)$anio_vigente['anio'] ?></strong> (<?= htmlspecialchars($anio_vigente['fecha_inicio']) ?> a <?= htmlspecialchars($anio_vigente['fecha_fin']) ?>).</p>
        <?php else: ?>
        <p class="text-muted">Aún no hay años escolares. Crea el primero para poder trabajar.</p>
        <?php endif; ?>
        <?php if ($puede_periodo): ?>
        <form method="post" action="institucion.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="anio_crear">
            <div class="col-md-2">
                <label class="form-label" for="anio">Año</label>
                <input class="form-control" type="number" id="anio" name="anio" min="2000" max="2100" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="fecha_inicio">Fecha de inicio</label>
                <input class="form-control" type="date" id="fecha_inicio" name="fecha_inicio" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="fecha_fin">Fecha de fin</label>
                <input class="form-control" type="date" id="fecha_fin" name="fecha_fin" required>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Crear año</button>
            </div>
        </form>
        <?php endif; ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Año</th><th>Inicio</th><th>Fin</th><th>Estado</th><?php if ($puede_periodo): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($anios as $a): ?>
                <tr>
                    <td><?= (int)$a['anio'] ?></td>
                    <td><?= htmlspecialchars($a['fecha_inicio']) ?></td>
                    <td><?= htmlspecialchars($a['fecha_fin']) ?></td>
                    <td><?= (int)$a['vigente'] === 1 ? '<span class="badge bg-success">VIGENTE</span>' : '<span class="badge bg-secondary">—</span>' ?></td>
                    <?php if ($puede_periodo): ?>
                    <td>
                        <?php if ((int)$a['vigente'] !== 1 && $tiene_vigente): ?>
                        <form method="post" action="institucion.php" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="anio_vigente">
                            <input type="hidden" name="id_anio" value="<?= (int)$a['id_anio'] ?>">
                            <button class="btn btn-sm btn-primary" type="submit">Marcar vigente</button>
                        </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($anios)): ?>
                <tr><td colspan="5" class="text-muted">Sin años escolares.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Periodos (bimestres)</h2>
        <?php if (!empty($anios)): ?>
        <form method="get" action="institucion.php" class="row g-2 mb-3 filtro-auto">
            <div class="col-md-4">
                <label class="form-label" for="anio">Año escolar</label>
                <select class="form-select" id="anio" name="anio">
                    <?php foreach ($anios as $a): ?>
                    <option value="<?= (int)$a['id_anio'] ?>"<?= $anio_seleccionado !== null && (int)$a['id_anio'] === (int)$anio_seleccionado['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?><?= (int)$a['vigente'] === 1 ? ' (vigente)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
        <?php endif; ?>
        <?php if ($puede_periodo && $anio_seleccionado !== null): ?>
        <form method="post" action="institucion.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="periodo_crear">
            <input type="hidden" name="id_anio" value="<?= (int)$anio_seleccionado['id_anio'] ?>">
            <div class="col-md-3">
                <label class="form-label" for="nombre_periodo">Nombre (opcional)</label>
                <input class="form-control" type="text" id="nombre_periodo" name="nombre" maxlength="50" placeholder="I Bimestre">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="bimestre">Bimestre (1-4)</label>
                <input class="form-control" type="number" id="bimestre" name="bimestre" min="1" max="4" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="periodo_inicio">Fecha de inicio</label>
                <input class="form-control" type="date" id="periodo_inicio" name="fecha_inicio" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="periodo_fin">Fecha de fin</label>
                <input class="form-control" type="date" id="periodo_fin" name="fecha_fin" required>
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Crear</button>
            </div>
        </form>
        <?php endif; ?>
<?php if (!$tiene_cierre): ?>
<div class="alert alert-warning">La base de datos aún no tiene las columnas de <code>cerrado</code> en el bimestre: mientras tanto, no se puede cerrar bimestres y las notas se pueden modificar siempre.</div>
<?php endif; ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th><?= $etiqueta_periodo ?></th><th>Nombre</th><th>Inicio</th><th>Fin</th><th>Estado</th><?php if ($puede_cerrar && $tiene_cierre): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($periodos as $p): ?>
                <?php $estado_p = 'abierto'; if ((int)$p['cerrado'] === 1) { $estado_p = 'cerrado'; } elseif ((int)($p['reabierto'] ?? 0) === 1) { $estado_p = 'abierto'; } elseif ($p['fecha_fin'] < date('Y-m-d')) { $estado_p = 'culminado'; } $es_ultimo_p = $id_ultimo_periodo !== null && (int)$p['id_periodo'] === $id_ultimo_periodo; ?>
                <tr>
                    <td><?= (int)$p['bimestre'] . '.º bimestre' ?></td>
                    <td><?= htmlspecialchars($p['nombre'] ?? '') ?></td>
                    <td><?= htmlspecialchars($p['fecha_inicio']) ?></td>
                    <td><?= htmlspecialchars($p['fecha_fin']) ?></td>
                    <td>
                        <?php if ($estado_p === 'cerrado'): ?>
                        <span class="badge bg-danger">CERRADO</span>
                        <?php if (!empty($p['cerrado_por'])): ?><br><small class="text-muted">Por <?= htmlspecialchars($p['cerrado_por']) ?><?php if (!empty($p['cerrado_fecha'])): ?> · <?= htmlspecialchars($p['cerrado_fecha']) ?><?php endif; ?></small><?php endif; ?>
                        <?php elseif ($estado_p === 'culminado'): ?>
                        <span class="badge bg-secondary">CULMINADO</span>
                        <?php else: ?>
                        <span class="badge bg-success">ABIERTO</span>
                        <?php if (!empty($p['reabierto_por'])): ?><br><small class="text-muted">Reabierto por <?= htmlspecialchars($p['reabierto_por']) ?><?php if (!empty($p['reabierto_fecha'])): ?> · <?= htmlspecialchars($p['reabierto_fecha']) ?><?php endif; ?></small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <?php if ($puede_cerrar && $tiene_cierre): ?>
                    <td>
                        <?php if ($estado_p === 'cerrado' || $estado_p === 'culminado'): ?>
                            <?php if ($es_ultimo_p): ?>
                        <form method="post" action="institucion.php" class="d-inline form-confirmar" data-mensaje="¿Reabrir el <?= (int)$p['bimestre'] ?>.º bimestre? Las notas se podrán modificar de nuevo.">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="periodo_reabrir">
                            <input type="hidden" name="id_periodo" value="<?= (int)$p['id_periodo'] ?>">
                            <input type="hidden" name="id_anio" value="<?= (int)$anio_seleccionado['id_anio'] ?>">
                            <button class="btn btn-sm btn-primary" type="submit">Reabrir</button>
                        </form>
                            <?php else: ?>
                        <small class="text-muted">Solo se reabre el último periodo.</small>
                            <?php endif; ?>
                        <?php else: ?>
                        <form method="post" action="institucion.php" class="d-inline form-confirmar" data-mensaje="¿Cerrar el <?= (int)$p['bimestre'] ?>.º bimestre? Las notas ya no se podrán modificar.">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="periodo_cerrar">
                            <input type="hidden" name="id_periodo" value="<?= (int)$p['id_periodo'] ?>">
                            <input type="hidden" name="id_anio" value="<?= (int)$anio_seleccionado['id_anio'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Cerrar</button>
                        </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($periodos)): ?>
                <tr><td colspan="<?= ($puede_cerrar && $tiene_cierre) ? 6 : 5 ?>" class="text-muted">Sin periodos para este año.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once $base_app . '/includes/footer.php'; ?>
