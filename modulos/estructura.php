<?php
// estructura.php — Niveles, grados y secciones de la institución.
// Una sola página con los tres bloques, en ese orden. Solo
// Primaria (grados 1-6) y Secundaria (grados 1-5). Las vacantes
// salen de la capacidad menos los matriculados activos y nunca
// se muestran negativas. La capacidad no puede bajar de los
// matriculados actuales. Una sección con matrículas no se
// elimina: se desactiva.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'estructura.ver');
$puede_gestionar = tienePermiso($pdo, 'estructura.gestionar');

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Matriculados de una sección (0 si la tabla aún no tiene datos).
function matriculadosSeccion($pdo, $id_seccion) {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_matricula WHERE id_seccion = ? AND estado = 'activa'");
        $stmt->execute([$id_seccion]);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        // Sin la columna estado, se cuentan todas las matrículas.
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM tb_matricula WHERE id_seccion = ?');
            $stmt->execute([$id_seccion]);
            return (int)$stmt->fetchColumn();
        } catch (PDOException $e2) {
            return 0;
        }
    }
}

// Grados permitidos por nivel (EBR): Primaria 1-6, Secundaria 1-5.
// Acepta el número al inicio del nombre ("1.º", "1", "1er grado").
function gradoValidoParaNivel($nombre_nivel, $nombre_grado) {
    $maximo = $nombre_nivel === 'Primaria' ? 6 : ($nombre_nivel === 'Secundaria' ? 5 : 0);
    if ($maximo === 0) {
        return false;
    }
    if (!preg_match('/^(\d{1,2})/', trim($nombre_grado), $m)) {
        return false;
    }
    $numero = (int)$m[1];
    return $numero >= 1 && $numero <= $maximo;
}

// Nombre completo de un tutor por su id de personal.
function nombreTutor($pdo, $id_personal) {
    if ($id_personal <= 0) {
        return '';
    }
    try {
        $stmt = $pdo->prepare('SELECT nombres, ap_paterno, ap_materno FROM tb_personal WHERE id_personal = ? LIMIT 1');
        $stmt->execute([$id_personal]);
        $fila = $stmt->fetch();
        if (!$fila) {
            return '';
        }
        return trim($fila['nombres'] . ' ' . $fila['ap_paterno'] . ' ' . $fila['ap_materno']);
    } catch (PDOException $e) {
        return '';
    }
}

// Año escolar vigente (o el más reciente si no hay vigente marcado).
function anioVigente($pdo) {
    try {
        $stmt = $pdo->query('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC');
        $anios = $stmt->fetchAll();
    } catch (PDOException $e) {
        return null;
    }
    if (empty($anios)) {
        return null;
    }
    $tiene_vigente = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM tb_anio_escolar LIKE 'vigente'");
        $tiene_vigente = (bool)$stmt->fetch();
    } catch (PDOException $e) {
        $tiene_vigente = false;
    }
    if ($tiene_vigente) {
        try {
            $stmt = $pdo->query('SELECT id_anio, anio FROM tb_anio_escolar WHERE vigente = 1 LIMIT 1');
            $vigente = $stmt->fetch();
            if ($vigente) {
                return $vigente;
            }
        } catch (PDOException $e) {
            // Sin vigente, se usa el más reciente.
        }
    }
    return $anios[0];
}

$accion = $_GET['accion'] ?? 'lista';
$id = (int)($_GET['id'] ?? 0);

// Datos del formulario de sección al editar.
$form_seccion = ['id_seccion' => 0, 'id_grado' => 0, 'id_anio' => 0, 'nombre' => '', 'aula' => '', 'turno' => 'mañana', 'capacidad_max' => 30, 'id_personal' => 0, 'estado' => 1];
if ($accion === 'editar_seccion' && $id > 0) {
    $stmt = $pdo->prepare('SELECT id_seccion, id_grado, id_anio, nombre, aula, turno, capacidad_max, id_personal, estado FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
    $stmt->execute([$id]);
    $fila_seccion = $stmt->fetch();
    if (!$fila_seccion) {
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    }
    $form_seccion = $fila_seccion;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    }
    if (!$puede_gestionar) {
        $_SESSION['error'] = 'No tienes permiso para gestionar la estructura.';
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'nivel_crear') {
        $nombre = trim($_POST['nombre'] ?? '');
        if ($nombre === '') {
            $_SESSION['error'] = 'El nombre del nivel es obligatorio.';
        } elseif (!in_array($nombre, ['Primaria', 'Secundaria'], true)) {
            $_SESSION['error'] = 'El nivel debe ser Primaria o Secundaria.';
        } elseif (mb_strlen($nombre) > 50) {
            $_SESSION['error'] = 'El nombre del nivel no puede pasar de 50 caracteres.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO tb_nivel (nombre) VALUES (?)');
                $stmt->execute([$nombre]);
                $_SESSION['mensaje'] = 'Nivel creado.';
            } catch (PDOException $e) {
                $_SESSION['error'] = 'Ese nivel ya existe.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'grado_crear') {
        $id_nivel = (int)($_POST['id_nivel'] ?? 0);
        $nombre = trim($_POST['nombre'] ?? '');
        $stmt = $pdo->prepare('SELECT id_nivel, nombre FROM tb_nivel WHERE id_nivel = ? LIMIT 1');
        $stmt->execute([$id_nivel]);
        $nivel = $stmt->fetch();
        if (!$nivel) {
            $_SESSION['error'] = 'El nivel no existe.';
        } elseif ($nombre === '') {
            $_SESSION['error'] = 'El nombre del grado es obligatorio.';
        } elseif (mb_strlen($nombre) > 20) {
            $_SESSION['error'] = 'El nombre del grado no puede pasar de 20 caracteres.';
        } elseif (!gradoValidoParaNivel($nivel['nombre'], $nombre)) {
            $_SESSION['error'] = 'El grado debe ser del 1 al 6 en Primaria o del 1 al 5 en Secundaria (ej. 1.º).';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO tb_grado (id_nivel, nombre) VALUES (?, ?)');
                $stmt->execute([$id_nivel, $nombre]);
                $_SESSION['mensaje'] = 'Grado creado.';
            } catch (PDOException $e) {
                $_SESSION['error'] = 'Ese grado ya existe en ese nivel.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'seccion_crear' || ($_POST['op'] ?? '') === 'seccion_guardar') {
        $es_edicion = ($_POST['op'] ?? '') === 'seccion_guardar';
        $form_seccion['id_seccion'] = (int)($_POST['id_seccion'] ?? 0);
        $form_seccion['id_grado'] = (int)($_POST['id_grado'] ?? 0);
        $form_seccion['id_anio'] = (int)($_POST['id_anio'] ?? 0);
        $form_seccion['nombre'] = trim($_POST['nombre'] ?? '');
        $form_seccion['aula'] = trim($_POST['aula'] ?? '');
        $form_seccion['turno'] = $_POST['turno'] ?? '';
        $form_seccion['capacidad_max'] = (int)($_POST['capacidad_max'] ?? 0);
        $form_seccion['id_personal'] = (int)($_POST['id_personal'] ?? 0);
        $error_seccion = '';
        // El grado y el año deben existir.
        $stmt = $pdo->prepare('SELECT id_grado FROM tb_grado WHERE id_grado = ? LIMIT 1');
        $stmt->execute([$form_seccion['id_grado']]);
        if (!$stmt->fetch()) {
            $error_seccion = 'El grado no existe.';
        }
        if ($error_seccion === '') {
            $stmt = $pdo->prepare('SELECT id_anio FROM tb_anio_escolar WHERE id_anio = ? LIMIT 1');
            $stmt->execute([$form_seccion['id_anio']]);
            if (!$stmt->fetch()) {
                $error_seccion = 'El año escolar no existe.';
            }
        }
        // El tutor, si se elige, debe ser personal registrado
        // y docente (sin cuenta de otro rol).
        if ($error_seccion === '' && $form_seccion['id_personal'] > 0) {
            $stmt = $pdo->prepare('SELECT id_personal FROM tb_personal WHERE id_personal = ? LIMIT 1');
            $stmt->execute([$form_seccion['id_personal']]);
            if (!$stmt->fetch()) {
                $error_seccion = 'El tutor no existe.';
            } elseif (!esPersonalDocente($pdo, $form_seccion['id_personal'])) {
                // Un tutor no docente asignado antes se puede
                // mantener; no se puede asignar uno nuevo.
                $tutor_actual = 0;
                if ($es_edicion && $form_seccion['id_seccion'] > 0) {
                    $stmt = $pdo->prepare('SELECT id_personal FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
                    $stmt->execute([$form_seccion['id_seccion']]);
                    $fila_seccion_actual = $stmt->fetch();
                    $tutor_actual = (int)($fila_seccion_actual['id_personal'] ?? 0);
                }
                if ($tutor_actual !== $form_seccion['id_personal']) {
                    $error_seccion = 'El tutor debe ser un docente.';
                }
            }
        }
        if ($error_seccion === '') {
            if ($form_seccion['nombre'] === '') {
                $error_seccion = 'El nombre de la sección es obligatorio.';
            } elseif (mb_strlen($form_seccion['nombre']) > 5) {
                $error_seccion = 'El nombre de la sección no puede pasar de 5 caracteres.';
            } elseif (mb_strlen($form_seccion['aula']) > 20) {
                $error_seccion = 'El aula no puede pasar de 20 caracteres.';
            } elseif (!in_array($form_seccion['turno'], ['mañana', 'tarde'], true)) {
                $error_seccion = 'El turno debe ser mañana o tarde.';
            } elseif ($form_seccion['capacidad_max'] <= 0) {
                $error_seccion = 'La capacidad debe ser mayor que cero.';
            }
        }
        // Al editar, la capacidad no baja de los matriculados.
        $matriculados_actuales = 0;
        if ($error_seccion === '' && $es_edicion && $form_seccion['id_seccion'] > 0) {
            $stmt = $pdo->prepare('SELECT id_seccion FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
            $stmt->execute([$form_seccion['id_seccion']]);
            if (!$stmt->fetch()) {
                $error_seccion = 'La sección no existe.';
            } else {
                $matriculados_actuales = matriculadosSeccion($pdo, $form_seccion['id_seccion']);
                if ($form_seccion['capacidad_max'] < $matriculados_actuales) {
                    $error_seccion = 'La capacidad no puede ser menor que los ' . $matriculados_actuales . ' matriculados actuales.';
                }
            }
        }
        if ($error_seccion !== '') {
            $_SESSION['error'] = $error_seccion;
            if ($es_edicion) {
                header('Location: ' . BASE_URL . 'modulos/estructura.php?accion=editar_seccion&id=' . $form_seccion['id_seccion']);
            } else {
                header('Location: ' . BASE_URL . 'modulos/estructura.php');
            }
            exit;
        }
        try {
            if ($es_edicion) {
                $stmt = $pdo->prepare('UPDATE tb_seccion SET id_grado = ?, id_anio = ?, nombre = ?, aula = ?, turno = ?, capacidad_max = ?, id_personal = ? WHERE id_seccion = ?');
                $stmt->execute([$form_seccion['id_grado'], $form_seccion['id_anio'], $form_seccion['nombre'], $form_seccion['aula'] !== '' ? $form_seccion['aula'] : null, $form_seccion['turno'], $form_seccion['capacidad_max'], $form_seccion['id_personal'] > 0 ? $form_seccion['id_personal'] : null, $form_seccion['id_seccion']]);
                $_SESSION['mensaje'] = 'Sección actualizada.';
            } else {
                $stmt = $pdo->prepare('INSERT INTO tb_seccion (id_grado, id_anio, nombre, id_personal, aula, capacidad_max, turno, estado) VALUES (?, ?, ?, ?, ?, ?, ?, 1)');
                $stmt->execute([$form_seccion['id_grado'], $form_seccion['id_anio'], $form_seccion['nombre'], $form_seccion['id_personal'] > 0 ? $form_seccion['id_personal'] : null, $form_seccion['aula'] !== '' ? $form_seccion['aula'] : null, $form_seccion['capacidad_max'], $form_seccion['turno']]);
                $_SESSION['mensaje'] = 'Sección creada.';
            }
        } catch (PDOException $e) {
            $_SESSION['error'] = 'Esa sección ya existe para ese grado y año.';
            if ($es_edicion) {
                header('Location: ' . BASE_URL . 'modulos/estructura.php?accion=editar_seccion&id=' . $form_seccion['id_seccion']);
                exit;
            }
        }
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'seccion_estado') {
        $id_seccion = (int)($_POST['id_seccion'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT nombre FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
        $stmt->execute([$id_seccion]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_seccion SET estado = ? WHERE id_seccion = ?');
            $stmt->execute([$nuevo_estado, $id_seccion]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Sección activada.' : 'Sección desactivada.';
        }
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'seccion_eliminar') {
        $id_seccion = (int)($_POST['id_seccion'] ?? 0);
        $stmt = $pdo->prepare('SELECT nombre FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
        $stmt->execute([$id_seccion]);
        $fila = $stmt->fetch();
        if ($fila) {
            $matriculados = matriculadosSeccion($pdo, $id_seccion);
            if ($matriculados > 0) {
                // Con matrículas no se elimina: se desactiva.
                $stmt = $pdo->prepare('UPDATE tb_seccion SET estado = 0 WHERE id_seccion = ?');
                $stmt->execute([$id_seccion]);
                $_SESSION['mensaje'] = 'La sección tiene ' . $matriculados . ' matriculados: no se eliminó, se desactivó.';
            } else {
                $stmt = $pdo->prepare('DELETE FROM tb_seccion WHERE id_seccion = ?');
                $stmt->execute([$id_seccion]);
                $_SESSION['mensaje'] = 'Sección eliminada.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/estructura.php');
        exit;
    }
}

// Listas.
$stmt = $pdo->query('SELECT n.id_nivel, n.nombre, COUNT(g.id_grado) AS grados FROM tb_nivel n LEFT JOIN tb_grado g ON g.id_nivel = n.id_nivel GROUP BY n.id_nivel, n.nombre ORDER BY n.nombre');
$niveles = $stmt->fetchAll();

$stmt = $pdo->query('SELECT g.id_grado, g.nombre, n.nombre AS nivel FROM tb_grado g JOIN tb_nivel n ON n.id_nivel = g.id_nivel ORDER BY n.nombre, g.nombre');
$grados = $stmt->fetchAll();

$stmt = $pdo->query('SELECT s.id_seccion, s.nombre, s.aula, s.turno, s.capacidad_max, s.estado, s.id_personal, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
$secciones = $stmt->fetchAll();
foreach ($secciones as &$s) {
    $s['matriculados'] = matriculadosSeccion($pdo, (int)$s['id_seccion']);
    $s['vacantes'] = max(0, (int)$s['capacidad_max'] - $s['matriculados']);
    $s['tutor'] = nombreTutor($pdo, (int)($s['id_personal'] ?? 0));
}
unset($s);

// Años escolares y personal docente, para los formularios.
// El desplegable de tutor solo lista docentes: el personal
// con cuenta de otro rol (Secretaría General, Administrativo)
// no aparece.
$stmt = $pdo->query('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC');
$anios = $stmt->fetchAll();
$anio_defecto = anioVigente($pdo);

$personal = [];
try {
    $stmt = $pdo->query("SELECT id_personal, nombres, ap_paterno, ap_materno FROM tb_personal WHERE estado = 1 AND NOT EXISTS (SELECT 1 FROM tb_usuario u WHERE u.id_personal = tb_personal.id_personal AND u.rol <> 'docente') ORDER BY ap_paterno, nombres");
    $personal = $stmt->fetchAll();
} catch (PDOException $e) {
    $personal = [];
}

$titulo_pagina = 'Estructura';
$menu_activo = 'estructura';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Estructura</h1>
<p class="text-muted">Niveles, grados y secciones de la institución, con capacidad y vacantes por sección.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Niveles</h2>
        <?php if ($puede_gestionar): ?>
        <form method="post" action="estructura.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="nivel_crear">
            <div class="col-md-6">
                <label class="form-label" for="nombre_nivel">Nombre del nivel</label>
                <select class="form-select" id="nombre_nivel" name="nombre" required>
                    <option value="">Elige un nivel</option>
                    <option value="Primaria">Primaria</option>
                    <option value="Secundaria">Secundaria</option>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Crear nivel</button>
            </div>
        </form>
        <?php endif; ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Nivel</th><th>Grados</th></tr>
            </thead>
            <tbody>
                <?php foreach ($niveles as $n): ?>
                <tr>
                    <td><?= htmlspecialchars($n['nombre']) ?></td>
                    <td><?= (int)$n['grados'] ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($niveles)): ?>
                <tr><td colspan="2" class="text-muted">Sin niveles. Solo Primaria y Secundaria.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Grados</h2>
        <?php if ($puede_gestionar): ?>
        <form method="post" action="estructura.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="grado_crear">
            <div class="col-md-4">
                <label class="form-label" for="id_nivel">Nivel</label>
                <select class="form-select" id="id_nivel" name="id_nivel" required>
                    <option value="">Elige un nivel</option>
                    <?php foreach ($niveles as $n): ?>
                    <option value="<?= (int)$n['id_nivel'] ?>"><?= htmlspecialchars($n['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="nombre_grado">Nombre del grado</label>
                <input class="form-control" type="text" id="nombre_grado" name="nombre" maxlength="20" required placeholder="1.º, 2.º...">
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Crear grado</button>
            </div>
        </form>
        <?php endif; ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Grado</th><th>Nivel</th></tr>
            </thead>
            <tbody>
                <?php foreach ($grados as $g): ?>
                <tr>
                    <td><?= htmlspecialchars($g['nombre']) ?></td>
                    <td><?= htmlspecialchars($g['nivel']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($grados)): ?>
                <tr><td colspan="2" class="text-muted">Sin grados. Crea primero un nivel.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Secciones</h2>
        <?php if ($accion === 'editar_seccion' && $puede_gestionar): ?>
        <form method="post" action="estructura.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="seccion_guardar">
            <input type="hidden" name="id_seccion" value="<?= (int)$form_seccion['id_seccion'] ?>">
            <div class="col-md-3">
                <label class="form-label" for="edit_id_grado">Grado</label>
                <select class="form-select" id="edit_id_grado" name="id_grado" required>
                    <?php foreach ($grados as $g): ?>
                    <option value="<?= (int)$g['id_grado'] ?>"<?= (int)$form_seccion['id_grado'] === (int)$g['id_grado'] ? ' selected' : '' ?>><?= htmlspecialchars($g['nivel'] . ' - ' . $g['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="edit_id_anio">Año escolar</label>
                <select class="form-select" id="edit_id_anio" name="id_anio" required>
                    <?php foreach ($anios as $a): ?>
                    <option value="<?= (int)$a['id_anio'] ?>"<?= (int)$form_seccion['id_anio'] === (int)$a['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="edit_nombre">Sección</label>
                <input class="form-control" type="text" id="edit_nombre" name="nombre" value="<?= htmlspecialchars($form_seccion['nombre']) ?>" maxlength="5" required>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="edit_aula">Aula</label>
                <input class="form-control" type="text" id="edit_aula" name="aula" value="<?= htmlspecialchars($form_seccion['aula'] ?? '') ?>" maxlength="20">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="edit_turno">Turno</label>
                <select class="form-select" id="edit_turno" name="turno" required>
                    <option value="mañana"<?= turnoTexto($form_seccion['turno']) === 'Mañana' ? ' selected' : '' ?>>Mañana</option>
                    <option value="tarde"<?= turnoTexto($form_seccion['turno']) === 'Tarde' ? ' selected' : '' ?>>Tarde</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="edit_capacidad">Capacidad máxima</label>
                <input class="form-control" type="number" id="edit_capacidad" name="capacidad_max" value="<?= (int)$form_seccion['capacidad_max'] ?>" min="1" required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="edit_tutor">Tutor (opcional)</label>
                <select class="form-select" id="edit_tutor" name="id_personal">
                    <option value="0">Sin tutor</option>
                    <?php foreach ($personal as $per): ?>
                    <option value="<?= (int)$per['id_personal'] ?>"<?= (int)$form_seccion['id_personal'] === (int)$per['id_personal'] ? ' selected' : '' ?>><?= htmlspecialchars(trim($per['nombres'] . ' ' . $per['ap_paterno'] . ' ' . $per['ap_materno'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-12">
                <button class="btn btn-primary" type="submit">Guardar cambios</button>
                <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/estructura.php">Cancelar</a>
            </div>
        </form>
        <?php elseif ($puede_gestionar): ?>
        <form method="post" action="estructura.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="seccion_crear">
            <div class="col-md-3">
                <label class="form-label" for="id_grado">Grado</label>
                <select class="form-select" id="id_grado" name="id_grado" required>
                    <option value="">Elige un grado</option>
                    <?php foreach ($grados as $g): ?>
                    <option value="<?= (int)$g['id_grado'] ?>"><?= htmlspecialchars($g['nivel'] . ' - ' . $g['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="id_anio">Año escolar</label>
                <select class="form-select" id="id_anio" name="id_anio" required>
                    <option value="">Elige un año</option>
                    <?php foreach ($anios as $a): ?>
                    <option value="<?= (int)$a['id_anio'] ?>"<?= $anio_defecto !== null && (int)$a['id_anio'] === (int)$anio_defecto['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="nombre_seccion">Sección</label>
                <input class="form-control" type="text" id="nombre_seccion" name="nombre" maxlength="5" required placeholder="A, B...">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="aula">Aula</label>
                <input class="form-control" type="text" id="aula" name="aula" maxlength="20">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="turno">Turno</label>
                <select class="form-select" id="turno" name="turno" required>
                    <option value="mañana">Mañana</option>
                    <option value="tarde">Tarde</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="capacidad_max">Capacidad máxima</label>
                <input class="form-control" type="number" id="capacidad_max" name="capacidad_max" min="1" value="30" required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="id_personal">Tutor (opcional)</label>
                <select class="form-select" id="id_personal" name="id_personal">
                    <option value="0">Sin tutor</option>
                    <?php foreach ($personal as $per): ?>
                    <option value="<?= (int)$per['id_personal'] ?>"><?= htmlspecialchars(trim($per['nombres'] . ' ' . $per['ap_paterno'] . ' ' . $per['ap_materno'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-12">
                <button class="btn btn-primary" type="submit">Crear sección</button>
            </div>
        </form>
        <?php endif; ?>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Sección</th><th>Grado</th><th>Año</th><th>Aula</th><th>Turno</th><th>Tutor</th><th>Capacidad</th><th>Matriculados</th><th>Vacantes</th><th>Estado</th><?php if ($puede_gestionar): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($secciones as $s): ?>
                <tr>
                    <td><?= htmlspecialchars($s['nombre']) ?></td>
                    <td><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado']) ?></td>
                    <td><?= (int)$s['anio'] ?></td>
                    <td><?= htmlspecialchars(aulaTexto($s['aula'] ?? '')) ?></td>
                    <td><?= htmlspecialchars(turnoTexto($s['turno'] ?? '')) ?></td>
                    <td><?= htmlspecialchars($s['tutor']) ?></td>
                    <td><?= (int)$s['capacidad_max'] ?></td>
                    <td><?= (int)$s['matriculados'] ?></td>
                    <td><?= (int)$s['vacantes'] ?></td>
                    <td><?= (int)$s['estado'] === 1 ? '<span class="badge bg-success">ACTIVA</span>' : '<span class="badge bg-secondary">INACTIVA</span>' ?></td>
                    <?php if ($puede_gestionar): ?>
                    <td>
                        <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/estructura.php?accion=editar_seccion&id=<?= (int)$s['id_seccion'] ?>">Editar</a>
                        <?php if ((int)$s['estado'] === 1): ?>
                        <form method="post" action="estructura.php" class="d-inline form-confirmar" data-mensaje="¿Desactivar la sección <?= htmlspecialchars($s['nombre']) ?>? Podrás reactivarla cuando lo necesites.">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="seccion_estado">
                            <input type="hidden" name="id_seccion" value="<?= (int)$s['id_seccion'] ?>">
                            <input type="hidden" name="estado" value="0">
                            <button class="btn btn-sm btn-warning" type="submit">Desactivar</button>
                        </form>
                        <?php else: ?>
                        <form method="post" action="estructura.php" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="seccion_estado">
                            <input type="hidden" name="id_seccion" value="<?= (int)$s['id_seccion'] ?>">
                            <input type="hidden" name="estado" value="1">
                            <button class="btn btn-sm btn-success" type="submit">Activar</button>
                        </form>
                        <?php endif; ?>
                        <form method="post" action="estructura.php" class="d-inline form-confirmar" data-mensaje="¿Eliminar la sección <?= htmlspecialchars($s['nombre']) ?>? Si tiene matriculados, se desactivará en vez de eliminarse.">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="seccion_eliminar">
                            <input type="hidden" name="id_seccion" value="<?= (int)$s['id_seccion'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Eliminar</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($secciones)): ?>
                <tr><td colspan="11" class="text-muted">Sin secciones. Crea primero un grado y un año escolar.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once $base_app . '/includes/footer.php'; ?>
