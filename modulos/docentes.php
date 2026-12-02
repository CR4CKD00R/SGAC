<?php
// docentes.php — Personal docente de la institución.
// CRUD de tb_personal con buscador y paginación. El documento
// es único. Un personal tiene como máximo un usuario: el botón
// "Crear acceso" genera su cuenta de rol docente (usuario =
// nro_documento, clave temporal aleatoria) y la muestra una
// sola vez. En la ficha se ven las secciones de las que es
// tutor. El docente en sesión solo se ve a sí mismo; no gestiona.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/cuentas.php';
require_once $base_app . '/includes/cuentas_docente.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'docentes.ver');
$puede_gestionar = tienePermiso($pdo, 'docentes.gestionar');
[$rol_sesion] = rolSesion($pdo);

// Personal vinculado al usuario en sesión (para el docente
// que solo consulta sus propios datos).
$id_personal_propio = 0;
if ($rol_sesion === 'docente') {
    $stmt = $pdo->prepare('SELECT id_personal FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
    $fila_propia = $stmt->fetch();
    $id_personal_propio = (int)($fila_propia['id_personal'] ?? 0);
}

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Cuenta creada en esta sesión, para mostrarla una sola vez.
$cuenta_mostrada = $_SESSION['cuenta_creada'] ?? null;
unset($_SESSION['cuenta_creada']);

// Tipos de documento aceptados para el personal.
function tiposDocumentoPersonal() {
    return ['DNI' => 'DNI', 'CE' => 'Carnet de extranjería', 'Pasaporte' => 'Pasaporte'];
}

// Nombre completo de un personal.
function nombrePersonal($fila) {
    return trim(($fila['nombres'] ?? '') . ' ' . ($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? ''));
}

// Secciones de las que un personal es tutor.
function seccionesTutor($pdo, $id_personal) {
    $stmt = $pdo->prepare('SELECT s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.id_personal = ? ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
    $stmt->execute([$id_personal]);
    return $stmt->fetchAll();
}

// ¿El personal tiene asignaturas, horarios o usuario que
// impidan eliminarlo? Devuelve el primer motivo o cadena vacía.
function motivoNoEliminarDocente($pdo, $id_personal) {
    $revisiones = [
        ['SELECT COUNT(*) FROM tb_seccion WHERE id_personal = ?', 'es tutor de una sección'],
        ['SELECT COUNT(*) FROM tb_asignatura WHERE id_personal = ?', 'es responsable de una asignatura'],
        ['SELECT COUNT(*) FROM tb_horario WHERE id_personal = ?', 'tiene horas en el horario'],
        ['SELECT COUNT(*) FROM tb_usuario WHERE id_personal = ?', 'tiene una cuenta de acceso'],
    ];
    foreach ($revisiones as [$sql, $motivo]) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id_personal]);
            if ((int)$stmt->fetchColumn() > 0) {
                return $motivo;
            }
        } catch (PDOException $e) {
            // Si la tabla no existe, esa revisión no bloquea.
        }
    }
    return '';
}

$accion = $_GET['accion'] ?? 'lista';
$id = (int)($_GET['id'] ?? 0);

// Datos del formulario (vacíos al crear, de la base al editar o ver).
$form = ['id_personal' => 0, 'tipo_documento' => 'DNI', 'nro_documento' => '', 'ap_paterno' => '', 'ap_materno' => '', 'nombres' => '', 'sexo' => '', 'fecha_nacimiento' => '', 'nro_colegiatura' => '', 'especialidad' => '', 'telefono' => '', 'correo' => '', 'estado' => 1];
$objetivo = null;
if (($accion === 'editar' || $accion === 'ver') && $id > 0) {
    $stmt = $pdo->prepare('SELECT id_personal, tipo_documento, nro_documento, ap_paterno, ap_materno, nombres, sexo, fecha_nacimiento, nro_colegiatura, especialidad, telefono, correo, estado FROM tb_personal WHERE id_personal = ? LIMIT 1');
    $stmt->execute([$id]);
    $objetivo = $stmt->fetch();
    if (!$objetivo) {
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
    // El docente en sesión solo abre su propia ficha.
    if ($rol_sesion === 'docente' && $id_personal_propio !== (int)$objetivo['id_personal']) {
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
    $form = array_merge($form, $objetivo);
    $form['fecha_nacimiento'] = $objetivo['fecha_nacimiento'] ?? '';
    $form['sexo'] = $objetivo['sexo'] ?? '';
    // La ficha de docentes solo abre personal docente: el
    // personal con cuenta de otro rol no se gestiona aquí.
    if (!esPersonalDocente($pdo, (int)$objetivo['id_personal'])) {
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
}

// Valida los datos del formulario. Devuelve el primer error o ''.
function validarDocente($form) {
    if (!isset(tiposDocumentoPersonal()[$form['tipo_documento']])) {
        return 'El tipo de documento no es válido.';
    }
    if ($form['nro_documento'] === '') {
        return 'El número de documento es obligatorio.';
    }
    if (!preg_match('/^[A-Za-z0-9]{6,15}$/', $form['nro_documento'])) {
        return 'El número de documento debe tener de 6 a 15 caracteres (letras o números, sin espacios).';
    }
    if ($form['ap_paterno'] === '' || $form['ap_materno'] === '' || $form['nombres'] === '') {
        return 'Completa los apellidos y los nombres.';
    }
    if (mb_strlen($form['ap_paterno']) > 50 || mb_strlen($form['ap_materno']) > 50) {
        return 'Cada apellido no puede pasar de 50 caracteres.';
    }
    if (mb_strlen($form['nombres']) > 80) {
        return 'Los nombres no pueden pasar de 80 caracteres.';
    }
    if ($form['sexo'] !== '' && !in_array($form['sexo'], ['M', 'F'], true)) {
        return 'El sexo debe ser M o F.';
    }
    if ($form['fecha_nacimiento'] !== '') {
        $fecha = DateTime::createFromFormat('Y-m-d', $form['fecha_nacimiento']);
        if (!$fecha || $fecha->format('Y-m-d') !== $form['fecha_nacimiento']) {
            return 'La fecha de nacimiento no es válida.';
        }
        if ($form['fecha_nacimiento'] > date('Y-m-d')) {
            return 'La fecha de nacimiento no puede ser futura.';
        }
        if ($form['fecha_nacimiento'] < '1900-01-01') {
            return 'La fecha de nacimiento no es válida.';
        }
    }
    if (mb_strlen($form['nro_colegiatura']) > 20) {
        return 'El número de colegiatura no puede pasar de 20 caracteres.';
    }
    if (mb_strlen($form['especialidad']) > 100) {
        return 'La especialidad no puede pasar de 100 caracteres.';
    }
    if (mb_strlen($form['telefono']) > 20) {
        return 'El teléfono no puede pasar de 20 caracteres.';
    }
    if ($form['correo'] !== '' && !filter_var($form['correo'], FILTER_VALIDATE_EMAIL)) {
        return 'El correo no es válido.';
    }
    if (mb_strlen($form['correo']) > 100) {
        return 'El correo no puede pasar de 100 caracteres.';
    }
    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
    if (!$puede_gestionar) {
        $_SESSION['error'] = 'No tienes permiso para gestionar docentes.';
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
    // Las acciones solo tocan personal docente: el personal
    // con cuenta de otro rol no se gestiona aquí.
    $id_personal_op = (int)($_POST['id'] ?? 0);
    if ($id_personal_op > 0 && !esPersonalDocente($pdo, $id_personal_op)) {
        $_SESSION['error'] = 'Ese personal no es docente.';
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'guardar') {
        $form['id_personal'] = (int)($_POST['id'] ?? 0);
        $form['tipo_documento'] = $_POST['tipo_documento'] ?? '';
        $form['nro_documento'] = trim($_POST['nro_documento'] ?? '');
        $form['ap_paterno'] = trim($_POST['ap_paterno'] ?? '');
        $form['ap_materno'] = trim($_POST['ap_materno'] ?? '');
        $form['nombres'] = trim($_POST['nombres'] ?? '');
        $form['sexo'] = $_POST['sexo'] ?? '';
        $form['fecha_nacimiento'] = trim($_POST['fecha_nacimiento'] ?? '');
        $form['nro_colegiatura'] = trim($_POST['nro_colegiatura'] ?? '');
        $form['especialidad'] = trim($_POST['especialidad'] ?? '');
        $form['telefono'] = trim($_POST['telefono'] ?? '');
        $form['correo'] = trim($_POST['correo'] ?? '');
        $form['estado'] = isset($_POST['estado']) ? 1 : 0;
        $error_guardar = validarDocente($form);
        if ($error_guardar === '') {
            // El documento no se repite.
            $stmt = $pdo->prepare('SELECT id_personal FROM tb_personal WHERE nro_documento = ? AND id_personal <> ? LIMIT 1');
            $stmt->execute([$form['nro_documento'], $form['id_personal']]);
            if ($stmt->fetch()) {
                $error_guardar = 'Ya existe personal con ese número de documento en la institución.';
            }
        }
        if ($error_guardar !== '') {
            $error = $error_guardar;
            $accion = $form['id_personal'] === 0 ? 'nuevo' : 'editar';
            $id = $form['id_personal'];
        } else {
            try {
                $parametros = [$form['tipo_documento'], $form['nro_documento'], $form['ap_paterno'], $form['ap_materno'], $form['nombres'], $form['sexo'] !== '' ? $form['sexo'] : null, $form['fecha_nacimiento'] !== '' ? $form['fecha_nacimiento'] : null, $form['nro_colegiatura'] !== '' ? $form['nro_colegiatura'] : null, $form['especialidad'] !== '' ? $form['especialidad'] : null, $form['telefono'] !== '' ? $form['telefono'] : null, $form['correo'] !== '' ? $form['correo'] : null, $form['estado']];
                if ($form['id_personal'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_personal (tipo_documento, nro_documento, ap_paterno, ap_materno, nombres, sexo, fecha_nacimiento, nro_colegiatura, especialidad, telefono, correo, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Docente creado.';
                } else {
                    $parametros[] = $form['id_personal'];
                    $stmt = $pdo->prepare('UPDATE tb_personal SET tipo_documento = ?, nro_documento = ?, ap_paterno = ?, ap_materno = ?, nombres = ?, sexo = ?, fecha_nacimiento = ?, nro_colegiatura = ?, especialidad = ?, telefono = ?, correo = ?, estado = ? WHERE id_personal = ?');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Docente actualizado.';
                }
                header('Location: ' . BASE_URL . 'modulos/docentes.php');
                exit;
            } catch (PDOException $e) {
                $error = 'No se pudo guardar el docente.';
                $accion = $form['id_personal'] === 0 ? 'nuevo' : 'editar';
                $id = $form['id_personal'];
            }
        }
    } elseif (($_POST['op'] ?? '') === 'estado') {
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT nombres, ap_paterno, ap_materno, nro_documento FROM tb_personal WHERE id_personal = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_personal SET estado = ? WHERE id_personal = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Docente activado.' : 'Docente desactivado.';
        }
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'eliminar') {
        $id_eliminar = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT nombres, ap_paterno, ap_materno, nro_documento FROM tb_personal WHERE id_personal = ? LIMIT 1');
        $stmt->execute([$id_eliminar]);
        $fila = $stmt->fetch();
        if ($fila) {
            $motivo = motivoNoEliminarDocente($pdo, $id_eliminar);
            if ($motivo !== '') {
                // Con vínculos no se elimina: se desactiva.
                $stmt = $pdo->prepare('UPDATE tb_personal SET estado = 0 WHERE id_personal = ?');
                $stmt->execute([$id_eliminar]);
                $_SESSION['mensaje'] = 'El docente ' . $motivo . ': no se eliminó, se desactivó.';
            } else {
                $stmt = $pdo->prepare('DELETE FROM tb_personal WHERE id_personal = ?');
                $stmt->execute([$id_eliminar]);
                $_SESSION['mensaje'] = 'Docente eliminado.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'crear_acceso') {
        $id_acceso = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT nombres, ap_paterno, ap_materno, nro_documento FROM tb_personal WHERE id_personal = ? LIMIT 1');
        $stmt->execute([$id_acceso]);
        $fila = $stmt->fetch();
        if (!$fila) {
            header('Location: ' . BASE_URL . 'modulos/docentes.php');
            exit;
        }
        $cuenta = generarCuentaDocente($pdo, $id_acceso);
        if ($cuenta === false) {
            $_SESSION['error'] = 'El docente ya tiene una cuenta o su documento ya está en uso como usuario.';
        } else {
            $_SESSION['cuenta_creada'] = ['usuario' => $cuenta['usuario'], 'clave' => $cuenta['clave_temporal'], 'nombre' => nombrePersonal($fila)];
            $_SESSION['mensaje'] = 'Cuenta creada. Entrega la clave temporal en persona: solo se muestra una vez.';
        }
        header('Location: ' . BASE_URL . 'modulos/docentes.php');
        exit;
    }
}

// Lista con buscador, ver inactivos y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$ver_inactivos = isset($_GET['inactivos']);
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

$condiciones = [];
$parametros = [];
// La lista solo muestra docentes: fuera queda el personal
// con cuenta de otro rol (Secretaría General, Administrativo).
$condiciones[] = "NOT EXISTS (SELECT 1 FROM tb_usuario u2 WHERE u2.id_personal = p.id_personal AND u2.rol <> 'docente')";
if ($rol_sesion === 'docente') {
    $condiciones[] = 'p.id_personal = ?';
    $parametros[] = $id_personal_propio;
}
if (!$ver_inactivos) {
    $condiciones[] = 'p.estado = 1';
}
if ($buscar !== '') {
    [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['p.nombres', 'p.ap_paterno', 'p.ap_materno', 'p.nro_documento', 'p.especialidad'], $buscar);
    if ($condicion_buscar !== '') {
        $condiciones[] = $condicion_buscar;
        $parametros = array_merge($parametros, $parametros_buscar);
    }
}
$donde = $condiciones !== [] ? 'WHERE ' . implode(' AND ', $condiciones) : '';
$joins = 'FROM tb_personal p LEFT JOIN tb_usuario u ON u.id_personal = p.id_personal LEFT JOIN tb_seccion s ON s.id_personal = p.id_personal';

$stmt = $pdo->prepare("SELECT COUNT(DISTINCT p.id_personal) $joins $donde");
$stmt->execute($parametros);
$total = (int)$stmt->fetchColumn();
$total_paginas = max(1, (int)ceil($total / $por_pagina));
if ($pagina > $total_paginas) {
    $pagina = $total_paginas;
}
$inicio = ($pagina - 1) * $por_pagina;

$stmt = $pdo->prepare("SELECT p.id_personal, p.tipo_documento, p.nro_documento, p.ap_paterno, p.ap_materno, p.nombres, p.sexo, p.especialidad, p.telefono, p.correo, p.estado, u.username AS cuenta, GROUP_CONCAT(DISTINCT CONCAT(s.nombre, ' (', g2.nombre, ')') ORDER BY s.nombre SEPARATOR ', ') AS tutorias FROM tb_personal p LEFT JOIN tb_usuario u ON u.id_personal = p.id_personal LEFT JOIN tb_seccion s ON s.id_personal = p.id_personal LEFT JOIN tb_grado g2 ON g2.id_grado = s.id_grado $donde GROUP BY p.id_personal, p.tipo_documento, p.nro_documento, p.ap_paterno, p.ap_materno, p.nombres, p.sexo, p.especialidad, p.telefono, p.correo, p.estado, u.username ORDER BY p.ap_paterno, p.ap_materno, p.nombres LIMIT $por_pagina OFFSET $inicio");
$stmt->execute($parametros);
$docentes = $stmt->fetchAll();

// Secciones de tutoría de la ficha que se está viendo.
$secciones_tutor = [];
$asignaturas_responsable = [];
if ($accion === 'ver' && $objetivo) {
    $secciones_tutor = seccionesTutor($pdo, (int)$objetivo['id_personal']);
    $stmt = $pdo->prepare('SELECT a.codigo, a.nombre, g.nombre AS grado, n.nombre AS nivel, an.anio FROM tb_asignatura a JOIN tb_grado g ON g.id_grado = a.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar an ON an.id_anio = a.id_anio WHERE a.id_personal = ? ORDER BY an.anio DESC, n.nombre, g.nombre, a.nombre');
    $stmt->execute([(int)$objetivo['id_personal']]);
    $asignaturas_responsable = $stmt->fetchAll();
}

// Enlace de paginación conservando los filtros actuales.
$enlace_pagina = function ($p) use ($buscar, $ver_inactivos) {
    $q = ['pagina' => $p];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    if ($ver_inactivos) {
        $q['inactivos'] = 1;
    }
    return BASE_URL . 'modulos/docentes.php?' . http_build_query($q);
};

$titulo_pagina = 'Docentes';
$menu_activo = 'docentes';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Docentes</h1>
<p class="text-muted">Personal docente de la institución. Cada docente tiene como máximo una cuenta de acceso, con su número de documento como usuario.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($cuenta_mostrada !== null): ?>
<div class="alert alert-warning">
    <strong>Cuenta creada para <?= htmlspecialchars($cuenta_mostrada['nombre']) ?>:</strong><br>
    Usuario: <strong><?= htmlspecialchars($cuenta_mostrada['usuario']) ?></strong><br>
    Clave temporal: <span class="fs-4"><?= htmlspecialchars($cuenta_mostrada['clave']) ?></span><br>
    Entrégala en persona: no se volverá a mostrar. El docente debe cambiarla al entrar.
</div>
<?php endif; ?>

<?php if ($accion === 'nuevo' || $accion === 'editar'): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5"><?= $form['id_personal'] === 0 ? 'Nuevo docente' : 'Editar docente' ?></h2>
        <form method="post" action="docentes.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="guardar">
            <input type="hidden" name="id" value="<?= (int)$form['id_personal'] ?>">
            <div class="row g-2">
                <div class="col-md-3">
                    <label class="form-label" for="tipo_documento">Tipo de documento</label>
                    <select class="form-select" id="tipo_documento" name="tipo_documento" required>
                        <?php foreach (tiposDocumentoPersonal() as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= $form['tipo_documento'] === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="nro_documento">Número de documento</label>
                    <input class="form-control" type="text" id="nro_documento" name="nro_documento" value="<?= htmlspecialchars($form['nro_documento']) ?>" required maxlength="15">
                    <div class="form-text">Único. Será el usuario de su cuenta.</div>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="sexo">Sexo</label>
                    <select class="form-select" id="sexo" name="sexo">
                        <option value="">Sin indicar</option>
                        <option value="M"<?= $form['sexo'] === 'M' ? ' selected' : '' ?>>Masculino</option>
                        <option value="F"<?= $form['sexo'] === 'F' ? ' selected' : '' ?>>Femenino</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="fecha_nacimiento">Fecha de nacimiento</label>
                    <input class="form-control" type="date" id="fecha_nacimiento" name="fecha_nacimiento" value="<?= htmlspecialchars($form['fecha_nacimiento']) ?>" max="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="ap_paterno">Apellido paterno</label>
                    <input class="form-control" type="text" id="ap_paterno" name="ap_paterno" value="<?= htmlspecialchars($form['ap_paterno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="ap_materno">Apellido materno</label>
                    <input class="form-control" type="text" id="ap_materno" name="ap_materno" value="<?= htmlspecialchars($form['ap_materno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="nombres">Nombres</label>
                    <input class="form-control" type="text" id="nombres" name="nombres" value="<?= htmlspecialchars($form['nombres']) ?>" required maxlength="80">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="nro_colegiatura">Número de colegiatura</label>
                    <input class="form-control" type="text" id="nro_colegiatura" name="nro_colegiatura" value="<?= htmlspecialchars($form['nro_colegiatura']) ?>" maxlength="20">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="especialidad">Especialidad</label>
                    <input class="form-control" type="text" id="especialidad" name="especialidad" value="<?= htmlspecialchars($form['especialidad']) ?>" maxlength="100" placeholder="Matemática, Comunicación...">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="telefono">Teléfono</label>
                    <input class="form-control" type="text" id="telefono" name="telefono" value="<?= htmlspecialchars($form['telefono']) ?>" maxlength="20">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="correo">Correo</label>
                    <input class="form-control" type="email" id="correo" name="correo" value="<?= htmlspecialchars($form['correo']) ?>" maxlength="100">
                </div>
                <div class="col-md-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="estado" name="estado" value="1"<?= (int)$form['estado'] === 1 ? ' checked' : '' ?>>
                        <label class="form-check-label" for="estado">Activo</label>
                    </div>
                </div>
            </div>
            <div class="mt-3">
                <button class="btn btn-primary" type="submit">Guardar</button>
                <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/docentes.php">Cancelar</a>
            </div>
        </form>
    </div>
</div>

<?php elseif ($accion === 'ver' && $objetivo): ?>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5"><?= htmlspecialchars(nombrePersonal($objetivo)) ?></h2>
        <p class="mb-1"><?= htmlspecialchars($objetivo['tipo_documento']) ?>: <?= htmlspecialchars($objetivo['nro_documento']) ?><?= $objetivo['sexo'] !== '' ? ' · ' . ($objetivo['sexo'] === 'M' ? 'Masculino' : 'Femenino') : '' ?><?= !empty($objetivo['fecha_nacimiento']) ? ' · Nacido el ' . htmlspecialchars($objetivo['fecha_nacimiento']) : '' ?></p>
        <p class="mb-1"><?= !empty($objetivo['nro_colegiatura']) ? 'Colegiatura: ' . htmlspecialchars($objetivo['nro_colegiatura']) . ' · ' : '' ?><?= htmlspecialchars($objetivo['especialidad'] ?? '') ?></p>
        <p class="mb-1"><?= htmlspecialchars($objetivo['telefono'] ?? '') ?><?= !empty($objetivo['correo']) ? ' · ' . htmlspecialchars($objetivo['correo']) : '' ?></p>
        <p class="mb-0">Estado: <?= (int)$objetivo['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></p>
        <div class="mt-3">
            <?php if ($puede_gestionar): ?>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/docentes.php?accion=editar&id=<?= (int)$objetivo['id_personal'] ?>">Editar</a>
            <?php endif; ?>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/docentes.php">Volver a la lista</a>
        </div>
    </div>
</div>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Secciones de las que es tutor</h2>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead><tr><th>Sección</th><th>Grado</th><th>Nivel</th><th>Año</th></tr></thead>
            <tbody>
                <?php foreach ($secciones_tutor as $s): ?>
                <tr><td><?= htmlspecialchars($s['seccion']) ?></td><td><?= htmlspecialchars($s['grado']) ?></td><td><?= htmlspecialchars($s['nivel']) ?></td><td><?= (int)$s['anio'] ?></td></tr>
                <?php endforeach; ?>
                <?php if (empty($secciones_tutor)): ?>
                <tr><td colspan="4" class="text-muted">No es tutor de ninguna sección.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Asignaturas a su cargo</h2>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead><tr><th>Código</th><th>Asignatura</th><th>Grado</th><th>Nivel</th><th>Año</th></tr></thead>
            <tbody>
                <?php foreach ($asignaturas_responsable as $a): ?>
                <tr><td><?= htmlspecialchars($a['codigo']) ?></td><td><?= htmlspecialchars($a['nombre']) ?></td><td><?= htmlspecialchars($a['grado']) ?></td><td><?= htmlspecialchars($a['nivel']) ?></td><td><?= (int)$a['anio'] ?></td></tr>
                <?php endforeach; ?>
                <?php if (empty($asignaturas_responsable)): ?>
                <tr><td colspan="5" class="text-muted">No es responsable de ninguna asignatura.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php else: ?>
<?php if ($puede_gestionar): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Docentes registrados (<?= $total ?>)</h2>
    <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/docentes.php?accion=nuevo">+ Nuevo docente</a>
</div>
<?php else: ?>
<h2 class="h5 mb-3">Docentes registrados (<?= $total ?>)</h2>
<?php endif; ?>
<form method="get" action="docentes.php" class="row g-2 mb-3">
    <div class="col-md-5">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por nombres, apellidos, documento o especialidad..." value="<?= htmlspecialchars($buscar) ?>">
    </div>
    <div class="col-md-3 form-check">
        <input class="form-check-input" type="checkbox" id="inactivos" name="inactivos" value="1"<?= $ver_inactivos ? ' checked' : '' ?>>
        <label class="form-check-label" for="inactivos">Ver inactivos</label>
    </div>
    <div class="col-md-2">
        <button class="btn btn-primary" type="submit">Buscar</button>
    </div>
</form>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>Docente</th><th>Documento</th><th>Especialidad</th><th>Tutor de</th><th>Cuenta</th><th>Estado</th><th class="acciones">Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($docentes as $d): ?>
        <tr>
            <td><?= htmlspecialchars(nombrePersonal($d)) ?></td>
            <td><?= htmlspecialchars($d['nro_documento']) ?></td>
            <td><?= htmlspecialchars($d['especialidad'] ?? '') ?></td>
            <td><?= htmlspecialchars($d['tutorias'] ?? '') ?></td>
            <td><?= $d['cuenta'] !== null ? '<span class="badge bg-success">CREADA</span>' : '<span class="badge bg-secondary">SIN CUENTA</span>' ?></td>
            <td><?= (int)$d['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
            <td class="acciones">
                <a class="btn btn-sm btn-secondary" href="<?= BASE_URL ?>modulos/docentes.php?accion=ver&id=<?= (int)$d['id_personal'] ?>">Ver</a>
                <?php if ($puede_gestionar): ?>
                <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/docentes.php?accion=editar&id=<?= (int)$d['id_personal'] ?>">Editar</a>
                <?php if ($d['cuenta'] === null): ?>
                <form method="post" action="docentes.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="crear_acceso">
                    <input type="hidden" name="id" value="<?= (int)$d['id_personal'] ?>">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Crear acceso</button>
                </form>
                <?php endif; ?>
                <form method="post" action="docentes.php" class="d-inline<?= (int)$d['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$d['estado'] === 1): ?> data-mensaje="¿Desactivar al docente <?= htmlspecialchars(nombrePersonal($d)) ?>? Podrás reactivarlo cuando lo necesites."<?php endif; ?>>
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="estado">
                    <input type="hidden" name="id" value="<?= (int)$d['id_personal'] ?>">
                    <input type="hidden" name="estado" value="<?= (int)$d['estado'] === 1 ? 0 : 1 ?>">
                    <button class="btn btn-sm btn-<?= (int)$d['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$d['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                </form>
                <form method="post" action="docentes.php" class="d-inline form-confirmar" data-mensaje="¿Eliminar al docente <?= htmlspecialchars(nombrePersonal($d)) ?>? Si es tutor, responsable de asignaturas, tiene horas o cuenta, se desactivará en vez de eliminarse.">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="eliminar">
                    <input type="hidden" name="id" value="<?= (int)$d['id_personal'] ?>">
                    <button class="btn btn-sm btn-danger" type="submit">Eliminar</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($docentes)): ?>
        <tr><td colspan="7" class="text-muted">Sin docentes para este filtro.</td></tr>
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
