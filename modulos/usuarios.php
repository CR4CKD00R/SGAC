<?php
// usuarios.php — Cuentas de acceso de la institución (6 roles).
// Lista paginada con buscador por usuario o nombres y filtro
// por rol. Crear, editar, activar/desactivar, cambiar clave
// y generar código de clave. El nombre visible sale de la
// persona vinculada (personal, estudiante o apoderado) o del
// usuario.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'usuarios.ver');
$puede_gestionar = tienePermiso($pdo, 'usuarios.gestionar');
$puede_restablecer = tienePermiso($pdo, 'usuarios.restablecer');
[$rol_sesion] = rolSesion($pdo);
$id_usuario_sesion = (int)($_SESSION['id_usuario'] ?? 0);
$roles = rolesSistema();

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Busca el id de un registro por su documento dentro de la
// institución. Devuelve 0 si no existe.
function buscarIdPorDocumento($pdo, $tabla, $columna_id, $columna_doc, $documento) {
    $stmt = $pdo->prepare("SELECT $columna_id FROM $tabla WHERE $columna_doc = ? LIMIT 1");
    $stmt->execute([$documento]);
    $fila = $stmt->fetch();
    return $fila ? (int)$fila[$columna_id] : 0;
}

// Documento de un registro vinculado, para rellenar el formulario.
function documentoVinculado($pdo, $tabla, $columna_id, $columna_doc, $id) {
    if ($id <= 0) {
        return '';
    }
    $stmt = $pdo->prepare("SELECT $columna_doc FROM $tabla WHERE $columna_id = ? LIMIT 1");
    $stmt->execute([$id]);
    $fila = $stmt->fetch();
    return $fila ? (string)$fila[$columna_doc] : '';
}

// Divide un nombre completo en nombres y apellidos: las dos
// últimas palabras son los apellidos, el resto los nombres.
// Con dos palabras, la primera es el nombre y la segunda el
// apellido paterno; el materno repite el paterno (se corrige
// en Docentes si hace falta). Con una sola palabra no se
// puede dividir y devuelve vacíos.
function dividirNombreCompleto($nombres) {
    $partes = preg_split('/\s+/', trim((string)$nombres));
    $partes = array_values(array_filter($partes, function ($p) { return $p !== ''; }));
    if (count($partes) >= 3) {
        $ap_materno = array_pop($partes);
        $ap_paterno = array_pop($partes);
        return [implode(' ', $partes), $ap_paterno, $ap_materno];
    }
    if (count($partes) === 2) {
        return [$partes[0], $partes[1], $partes[1]];
    }
    return ['', '', ''];
}

// Tipo de documento por el número: 8 dígitos DNI, 9 dígitos
// carnet de extranjería, el resto pasaporte.
function tipoDocumentoPorNumero($documento) {
    if (preg_match('/^\d{8}$/', $documento)) {
        return 'DNI';
    }
    if (preg_match('/^\d{9}$/', $documento)) {
        return 'CE';
    }
    return 'Pasaporte';
}

// Crea el registro de Personal con los datos del usuario
// (documento, nombre dividido y correo) y devuelve su id,
// o 0 si el nombre no se puede dividir en dos partes.
function crearPersonalDesdeUsuario($pdo, $form) {
    [$nombres, $ap_paterno, $ap_materno] = dividirNombreCompleto($form['nombres']);
    if ($nombres === '' || $ap_paterno === '') {
        return 0;
    }
    $stmt = $pdo->prepare('INSERT INTO tb_personal (tipo_documento, nro_documento, ap_paterno, ap_materno, nombres, correo, estado) VALUES (?, ?, ?, ?, ?, ?, 1)');
    $stmt->execute([tipoDocumentoPorNumero($form['doc_personal']), $form['doc_personal'], $ap_paterno, $ap_materno, $nombres, $form['correo'] !== '' ? $form['correo'] : null]);
    return (int)$pdo->lastInsertId();
}

// Personal activo sin cuenta de acceso, para vincularlo a
// un usuario docente. Al editar se incluye el ya vinculado.
function docentesSinCuenta($pdo, $id_usuario) {
    $stmt = $pdo->prepare('SELECT p.id_personal, p.nombres, p.ap_paterno, p.ap_materno, p.nro_documento FROM tb_personal p LEFT JOIN tb_usuario u ON u.id_personal = p.id_personal WHERE p.estado = 1 AND (u.id_usuario IS NULL OR u.id_usuario = ?) ORDER BY p.ap_paterno, p.ap_materno, p.nombres');
    $stmt->execute([(int)$id_usuario]);
    return $stmt->fetchAll();
}

// Clave temporal aleatoria (10 caracteres, sin caracteres
// ambiguos). Solo se guarda su hash en el usuario.
function generarClaveTemporal($longitud = 10) {
    $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $clave = '';
    for ($i = 0; $i < $longitud; $i++) {
        $clave .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    return $clave;
}

// Código generado en esta sesión, para mostrarlo una sola vez.
$codigo_mostrado = $_SESSION['codigo_mostrado'] ?? null;
unset($_SESSION['codigo_mostrado']);

$accion = $_GET['accion'] ?? 'lista';
$id = (int)($_GET['id'] ?? 0);

// Datos del formulario (vacíos al crear, de la base al editar).
$form = ['id_usuario' => 0, 'username' => '', 'nombres' => '', 'correo' => '', 'rol' => 'docente', 'estado' => 1, 'id_personal' => 0, 'id_apoderado' => 0, 'id_estudiante' => 0, 'id_personal_docente' => 0, 'doc_personal' => '', 'doc_apoderado' => '', 'doc_estudiante' => ''];
$objetivo = null;
if (($accion === 'editar' || $accion === 'clave') && $id > 0) {
    $stmt = $pdo->prepare('SELECT id_usuario, username, nombres, correo, rol, id_personal, id_apoderado, id_estudiante, estado FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([$id]);
    $objetivo = $stmt->fetch();
    if (!$objetivo) {
        header('Location: ' . BASE_URL . 'modulos/usuarios.php');
        exit;
    }
    $form = array_merge($form, $objetivo);
    $form['id_personal_docente'] = (int)($objetivo['id_personal'] ?? 0);
    $form['doc_personal'] = documentoVinculado($pdo, 'tb_personal', 'id_personal', 'nro_documento', (int)($objetivo['id_personal'] ?? 0));
    $form['doc_apoderado'] = documentoVinculado($pdo, 'tb_apoderado', 'id_apoderado', 'dni', (int)($objetivo['id_apoderado'] ?? 0));
    $form['doc_estudiante'] = documentoVinculado($pdo, 'tb_estudiante', 'id_estudiante', 'nro_documento', (int)($objetivo['id_estudiante'] ?? 0));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/usuarios.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'guardar') {
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para gestionar usuarios.';
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        $form['id_usuario'] = (int)($_POST['id'] ?? 0);
        $form['username'] = trim($_POST['username'] ?? '');
        $form['nombres'] = trim($_POST['nombres'] ?? '');
        $form['correo'] = trim($_POST['correo'] ?? '');
        $form['rol'] = $_POST['rol'] ?? '';
        $form['estado'] = isset($_POST['estado']) ? 1 : 0;
        $clave = $_POST['clave'] ?? '';
        $clave_confirmar = $_POST['clave_confirmar'] ?? '';
        $form['doc_personal'] = trim($_POST['doc_personal'] ?? '');
        $form['doc_apoderado'] = trim($_POST['doc_apoderado'] ?? '');
        $form['doc_estudiante'] = trim($_POST['doc_estudiante'] ?? '');
        $form['id_personal_docente'] = (int)($_POST['id_personal_docente'] ?? 0);
        $form['id_personal'] = 0;
        $form['id_apoderado'] = 0;
        $form['id_estudiante'] = 0;
        $error_guardar = '';
        $crear_personal = false;
        // Vinculación del docente: el selector elige un registro
        // de Personal sin cuenta; si se elige, manda sobre el
        // documento escrito.
        if ($form['rol'] === 'docente' && $form['id_personal_docente'] > 0) {
            $stmt = $pdo->prepare('SELECT id_personal FROM tb_personal WHERE id_personal = ? AND estado = 1 LIMIT 1');
            $stmt->execute([$form['id_personal_docente']]);
            if (!$stmt->fetch()) {
                $error_guardar = 'El docente elegido no existe o no está activo.';
            } else {
                $stmt = $pdo->prepare('SELECT id_usuario FROM tb_usuario WHERE id_personal = ? AND id_usuario <> ? LIMIT 1');
                $stmt->execute([$form['id_personal_docente'], $form['id_usuario']]);
                if ($stmt->fetch()) {
                    $error_guardar = 'El docente elegido ya tiene una cuenta de acceso.';
                } else {
                    $form['id_personal'] = $form['id_personal_docente'];
                }
            }
        } elseif ($form['doc_personal'] !== '') {
            $form['id_personal'] = buscarIdPorDocumento($pdo, 'tb_personal', 'id_personal', 'nro_documento', $form['doc_personal']);
            if ($form['id_personal'] === 0) {
                // El documento no existe en Personal: el registro
                // se crea con los datos del usuario al guardar,
                // y queda vinculado.
                $crear_personal = true;
                [$nombres_div, $ap_div] = dividirNombreCompleto($form['nombres']);
                if ($nombres_div === '' || $ap_div === '') {
                    $error_guardar = 'Escribe los nombres y los dos apellidos para crear el registro de personal con ese documento.';
                }
            }
        }
        if ($error_guardar === '' && $form['doc_apoderado'] !== '') {
            $form['id_apoderado'] = buscarIdPorDocumento($pdo, 'tb_apoderado', 'id_apoderado', 'dni', $form['doc_apoderado']);
            if ($form['id_apoderado'] === 0) {
                $error_guardar = 'No existe apoderado con ese DNI en la institución.';
            }
        }
        if ($error_guardar === '' && $form['doc_estudiante'] !== '') {
            $form['id_estudiante'] = buscarIdPorDocumento($pdo, 'tb_estudiante', 'id_estudiante', 'nro_documento', $form['doc_estudiante']);
            if ($form['id_estudiante'] === 0) {
                $error_guardar = 'No existe estudiante con ese documento en la institución.';
            }
        }
        $es_yo = $form['id_usuario'] !== 0 && $form['id_usuario'] === $id_usuario_sesion;
        if ($error_guardar === '') {
            if ($form['username'] === '' || $form['nombres'] === '') {
                $error_guardar = 'Completa el usuario y los nombres.';
            } elseif (!preg_match('/^[A-Za-z0-9_.\-]{3,50}$/', $form['username'])) {
                $error_guardar = 'El usuario debe tener de 3 a 50 caracteres (letras, números, punto, guion o guion bajo).';
            } elseif (!isset($roles[$form['rol']])) {
                $error_guardar = 'El rol no es válido.';
            } elseif ($form['correo'] !== '' && !filter_var($form['correo'], FILTER_VALIDATE_EMAIL)) {
                $error_guardar = 'El correo no es válido.';
            } elseif (mb_strlen($form['correo']) > 100) {
                $error_guardar = 'El correo no puede pasar de 100 caracteres.';
            } elseif ($form['id_usuario'] === 0 && strlen($clave) < 8) {
                $error_guardar = 'La clave debe tener 8 caracteres como mínimo.';
            } elseif ($form['id_usuario'] === 0 && $clave !== $clave_confirmar) {
                $error_guardar = 'Las claves no coinciden.';
            } elseif ($es_yo && $form['estado'] === 0) {
                $error_guardar = 'No puedes desactivarte a ti mismo.';
            }
        }
        if ($error_guardar === '') {
            // El usuario no se repite.
            $stmt = $pdo->prepare('SELECT id_usuario FROM tb_usuario WHERE username = ? AND id_usuario <> ? LIMIT 1');
            $stmt->execute([$form['username'], $form['id_usuario']]);
            if ($stmt->fetch()) {
                $error_guardar = 'Ese usuario ya existe. Elige otro.';
            }
        }
        if ($error_guardar !== '') {
            // Se vuelve a mostrar el formulario con los datos
            // escritos, sin redirigir.
            $error = $error_guardar;
            $accion = $form['id_usuario'] === 0 ? 'nuevo' : 'editar';
            $id = $form['id_usuario'];
        } else {
            $guardado = false;
            $personal_creado = false;
            try {
                $pdo->beginTransaction();
                if ($crear_personal) {
                    $nuevo_personal = crearPersonalDesdeUsuario($pdo, $form);
                    if ($nuevo_personal === 0) {
                        throw new PDOException('No se pudo crear el registro de personal.');
                    }
                    $form['id_personal'] = $nuevo_personal;
                    $personal_creado = true;
                }
                if ($form['id_usuario'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_usuario (username, nombres, clave_hash, correo, rol, id_personal, id_apoderado, id_estudiante, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$form['username'], $form['nombres'], password_hash($clave, PASSWORD_DEFAULT), $form['correo'] !== '' ? $form['correo'] : null, $form['rol'], $form['id_personal'] > 0 ? $form['id_personal'] : null, $form['id_apoderado'] > 0 ? $form['id_apoderado'] : null, $form['id_estudiante'] > 0 ? $form['id_estudiante'] : null, $form['estado']]);
                    $_SESSION['mensaje'] = 'Usuario creado.' . ($personal_creado ? ' Registro de personal creado con ese documento y vinculado.' : '');
                } else {
                    $stmt = $pdo->prepare('UPDATE tb_usuario SET username = ?, nombres = ?, correo = ?, rol = ?, id_personal = ?, id_apoderado = ?, id_estudiante = ?, estado = ? WHERE id_usuario = ?');
                    $stmt->execute([$form['username'], $form['nombres'], $form['correo'] !== '' ? $form['correo'] : null, $form['rol'], $form['id_personal'] > 0 ? $form['id_personal'] : null, $form['id_apoderado'] > 0 ? $form['id_apoderado'] : null, $form['id_estudiante'] > 0 ? $form['id_estudiante'] : null, $form['estado'], $form['id_usuario']]);
                    $_SESSION['mensaje'] = 'Usuario actualizado.' . ($personal_creado ? ' Registro de personal creado con ese documento y vinculado.' : '');
                }
                $pdo->commit();
                $guardado = true;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'No se pudo guardar el usuario.';
                $accion = $form['id_usuario'] === 0 ? 'nuevo' : 'editar';
                $id = $form['id_usuario'];
            }
            if ($guardado) {
                header('Location: ' . BASE_URL . 'modulos/usuarios.php');
                exit;
            }
        }
    } elseif (($_POST['op'] ?? '') === 'clave') {
        $id_clave = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id_usuario, username FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
        $stmt->execute([$id_clave]);
        $objetivo = $stmt->fetch();
        if (!$objetivo) {
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para cambiar claves.';
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        $nueva = $_POST['clave_nueva'] ?? '';
        $confirmar = $_POST['clave_confirmar'] ?? '';
        if (strlen($nueva) < 8) {
            $error = 'La clave debe tener 8 caracteres como mínimo.';
            $accion = 'clave';
            $id = $id_clave;
        } elseif ($nueva !== $confirmar) {
            $error = 'Las claves no coinciden.';
            $accion = 'clave';
            $id = $id_clave;
        } else {
            $stmt = $pdo->prepare('UPDATE tb_usuario SET clave_hash = ? WHERE id_usuario = ?');
            $stmt->execute([password_hash($nueva, PASSWORD_DEFAULT), $id_clave]);
            $_SESSION['mensaje'] = 'Clave cambiada.';
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
    } elseif (($_POST['op'] ?? '') === 'estado') {
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT id_usuario, username, rol FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $objetivo = $stmt->fetch();
        if (!$objetivo) {
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        if (!$puede_gestionar) {
            $_SESSION['error'] = 'No tienes permiso para gestionar usuarios.';
        } elseif ($id_estado === $id_usuario_sesion && $nuevo_estado === 0) {
            $_SESSION['error'] = 'No puedes desactivarte a ti mismo.';
        } else {
            $stmt = $pdo->prepare('UPDATE tb_usuario SET estado = ? WHERE id_usuario = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Usuario activado.' : 'Usuario desactivado.';
        }
        header('Location: ' . BASE_URL . 'modulos/usuarios.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'restablecer') {
        $id_rest = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id_usuario, username FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
        $stmt->execute([$id_rest]);
        $objetivo = $stmt->fetch();
        if (!$objetivo) {
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        if (!$puede_restablecer) {
            $_SESSION['error'] = 'No tienes permiso para restablecer claves.';
            header('Location: ' . BASE_URL . 'modulos/usuarios.php');
            exit;
        }
        $codigo = generarClaveTemporal();
        $stmt = $pdo->prepare('UPDATE tb_usuario SET clave_hash = ? WHERE id_usuario = ?');
        $stmt->execute([password_hash($codigo, PASSWORD_DEFAULT), $id_rest]);
        $_SESSION['codigo_mostrado'] = ['usuario' => $objetivo['username'], 'codigo' => $codigo];
        $_SESSION['mensaje'] = 'Clave temporal generada. Entrégala en persona: solo se muestra una vez.';
        header('Location: ' . BASE_URL . 'modulos/usuarios.php');
        exit;
    }
}

// Lista con buscador, filtro por rol, ver inactivos y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$filtro_rol = $_GET['rol'] ?? '';
if (!isset($roles[$filtro_rol])) {
    $filtro_rol = '';
}
$ver_inactivos = isset($_GET['inactivos']);
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

// El nombre visible: nombres propios, si no el de la persona
// vinculada, y si no hay vínculo el usuario.
$expr_vinculado = "COALESCE(NULLIF(CONCAT_WS(' ', p.nombres, p.ap_paterno, p.ap_materno), ''), NULLIF(CONCAT_WS(' ', e.nombres, e.ap_paterno, e.ap_materno), ''), NULLIF(CONCAT_WS(' ', a.nombres, a.ap_paterno, a.ap_materno), ''))";
$columna_nombre_lista = "COALESCE(NULLIF(u.nombres, ''), $expr_vinculado, u.username) AS nombres";

$condiciones = [];
$parametros = [];
if (!$ver_inactivos) {
    $condiciones[] = 'u.estado = 1';
}
if ($buscar !== '') {
    [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['u.username', 'u.nombres', 'p.nombres', 'p.ap_paterno', 'e.nombres', 'e.ap_paterno', 'a.nombres', 'a.ap_paterno'], $buscar);
    if ($condicion_buscar !== '') {
        $condiciones[] = $condicion_buscar;
        $parametros = array_merge($parametros, $parametros_buscar);
    }
}
if ($filtro_rol !== '') {
    $condiciones[] = 'u.rol = ?';
    $parametros[] = $filtro_rol;
}
$donde = $condiciones !== [] ? 'WHERE ' . implode(' AND ', $condiciones) : '';
$joins = 'FROM tb_usuario u LEFT JOIN tb_personal p ON p.id_personal = u.id_personal LEFT JOIN tb_estudiante e ON e.id_estudiante = u.id_estudiante LEFT JOIN tb_apoderado a ON a.id_apoderado = u.id_apoderado';

$stmt = $pdo->prepare("SELECT COUNT(*) $joins $donde");
$stmt->execute($parametros);
$total = (int)$stmt->fetchColumn();
$total_paginas = max(1, (int)ceil($total / $por_pagina));
if ($pagina > $total_paginas) {
    $pagina = $total_paginas;
}
$inicio = ($pagina - 1) * $por_pagina;

$stmt = $pdo->prepare("SELECT u.id_usuario, u.username, u.correo, u.rol, u.estado, u.fecha_registro, $columna_nombre_lista FROM tb_usuario u LEFT JOIN tb_personal p ON p.id_personal = u.id_personal LEFT JOIN tb_estudiante e ON e.id_estudiante = u.id_estudiante LEFT JOIN tb_apoderado a ON a.id_apoderado = u.id_apoderado $donde ORDER BY u.username LIMIT $por_pagina OFFSET $inicio");
$stmt->execute($parametros);
$usuarios = $stmt->fetchAll();

// Enlace de paginación conservando los filtros actuales.
$enlace_pagina = function ($p) use ($buscar, $filtro_rol, $ver_inactivos) {
    $q = ['pagina' => $p];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    if ($filtro_rol !== '') {
        $q['rol'] = $filtro_rol;
    }
    if ($ver_inactivos) {
        $q['inactivos'] = 1;
    }
    return BASE_URL . 'modulos/usuarios.php?' . http_build_query($q);
};

// Personal sin cuenta, para el selector de vinculación del
// docente en el formulario.
$docentes_sin_cuenta = ($accion === 'nuevo' || $accion === 'editar') ? docentesSinCuenta($pdo, $form['id_usuario']) : [];

$titulo_pagina = 'Usuarios';
$menu_activo = 'usuarios';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Usuarios</h1>
<p class="text-muted">El usuario: la cuenta para entrar al sistema (usuario y clave). Solo el director y secretaría general gestionan cuentas.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($codigo_mostrado !== null): ?>
<div class="alert alert-warning">
    <strong>Clave temporal para <?= htmlspecialchars($codigo_mostrado['usuario']) ?>:</strong>
    <span class="fs-4"><?= htmlspecialchars($codigo_mostrado['codigo']) ?></span><br>
    Entrégala en persona: no se volverá a mostrar. El usuario debe cambiarla al entrar.
</div>
<?php endif; ?>

<?php if ($accion === 'nuevo' || $accion === 'editar'): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5"><?= $form['id_usuario'] === 0 ? 'Nuevo usuario' : 'Editar usuario' ?></h2>
        <form method="post" action="usuarios.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="guardar">
            <input type="hidden" name="id" value="<?= (int)$form['id_usuario'] ?>">
            <div class="form-grid-2">
                <div>
                    <label class="form-label" for="username">Usuario</label>
                    <input class="form-control" type="text" id="username" name="username" value="<?= htmlspecialchars($form['username']) ?>" required maxlength="50">
                    <div class="form-text">Único. De 3 a 50 caracteres.</div>
                </div>
                <div>
                    <label class="form-label" for="nombres">Nombres</label>
                    <input class="form-control" type="text" id="nombres" name="nombres" value="<?= htmlspecialchars($form['nombres']) ?>" required maxlength="120">
                </div>
                <div>
                    <label class="form-label" for="correo">Correo (opcional)</label>
                    <input class="form-control" type="email" id="correo" name="correo" value="<?= htmlspecialchars($form['correo']) ?>" maxlength="100">
                </div>
                <div>
                    <label class="form-label" for="rol">Rol</label>
                    <select class="form-select" id="rol" name="rol" required>
                        <?php foreach ($roles as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= $form['rol'] === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <?php if ($form['id_usuario'] === 0): ?>
            <div class="form-grid-2">
                <div>
                    <label class="form-label" for="clave">Clave</label>
                    <div class="input-group">
                        <input class="form-control" type="password" id="clave" name="clave" required minlength="8">
                        <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave" title="Mostrar clave">👁</button>
                    </div>
                </div>
                <div>
                    <label class="form-label" for="clave_confirmar">Confirmar clave</label>
                    <div class="input-group">
                        <input class="form-control" type="password" id="clave_confirmar" name="clave_confirmar" required minlength="8">
                        <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave_confirmar" title="Mostrar clave">👁</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="form-seccion">Vinculación (opcional)</div>
            <p class="text-muted">Vincula la cuenta con una persona de la institución escribiendo su documento. Si el documento no existe en Personal, se crea el registro de personal con los datos del usuario y queda vinculado.</p>
            <div class="mb-3" id="bloque-docente"<?= $form['rol'] === 'docente' ? '' : ' style="display:none;"' ?>>
                <label class="form-label" for="id_personal_docente">Docente vinculado (Personal)</label>
                <select class="form-select" id="id_personal_docente" name="id_personal_docente">
                    <option value="">Sin vincular</option>
                    <?php foreach ($docentes_sin_cuenta as $d): ?>
                    <option value="<?= (int)$d['id_personal'] ?>"<?= (int)$form['id_personal_docente'] === (int)$d['id_personal'] ? ' selected' : '' ?>><?= htmlspecialchars($d['ap_paterno'] . ' ' . $d['ap_materno'] . ', ' . $d['nombres'] . ' (' . $d['nro_documento'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Elige el docente de Personal al que pertenece esta cuenta. Si no aparece, créalo primero en Docentes. Si eliges uno, el documento escrito abajo no se usa.</div>
            </div>
            <div class="form-grid-2">
                <div id="bloque-doc-personal">
                    <label class="form-label" for="doc_personal">Documento del personal</label>
                    <input class="form-control" type="text" id="doc_personal" name="doc_personal" value="<?= htmlspecialchars($form['doc_personal']) ?>" maxlength="15">
                </div>
                <div>
                    <label class="form-label" for="doc_apoderado">DNI del apoderado</label>
                    <input class="form-control" type="text" id="doc_apoderado" name="doc_apoderado" value="<?= htmlspecialchars($form['doc_apoderado']) ?>" maxlength="15">
                </div>
                <div>
                    <label class="form-label" for="doc_estudiante">Documento del estudiante</label>
                    <input class="form-control" type="text" id="doc_estudiante" name="doc_estudiante" value="<?= htmlspecialchars($form['doc_estudiante']) ?>" maxlength="15">
                </div>
            </div>
            <div class="mb-3 form-check">
                <input class="form-check-input" type="checkbox" id="estado" name="estado" value="1"<?= (int)$form['estado'] === 1 ? ' checked' : '' ?>>
                <label class="form-check-label" for="estado">Activo</label>
            </div>
            <button class="btn btn-primary" type="submit">Guardar</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/usuarios.php">Cancelar</a>
        </form>
    </div>
</div>

<?php elseif ($accion === 'clave' && $objetivo): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5">Cambiar clave de <?= htmlspecialchars($objetivo['username']) ?></h2>
        <form method="post" action="usuarios.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="clave">
            <input type="hidden" name="id" value="<?= (int)$objetivo['id_usuario'] ?>">
            <div class="mb-3">
                <label class="form-label" for="clave_nueva">Clave nueva</label>
                <div class="input-group">
                    <input class="form-control" type="password" id="clave_nueva" name="clave_nueva" required minlength="8">
                    <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave_nueva" title="Mostrar clave">👁</button>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="clave_confirmar">Confirmar clave</label>
                <div class="input-group">
                    <input class="form-control" type="password" id="clave_confirmar" name="clave_confirmar" required minlength="8">
                    <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave_confirmar" title="Mostrar clave">👁</button>
                </div>
            </div>
            <button class="btn btn-primary" type="submit">Cambiar clave</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/usuarios.php">Cancelar</a>
        </form>
    </div>
</div>

<?php else: ?>
<?php if ($puede_gestionar): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Usuarios registrados</h2>
    <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/usuarios.php?accion=nuevo">+ Nuevo usuario</a>
</div>
<?php else: ?>
<h2 class="h5 mb-3">Usuarios registrados</h2>
<?php endif; ?>
<form method="get" action="usuarios.php" class="row g-2 mb-3">
    <div class="col-md-4">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por usuario o nombres..." value="<?= htmlspecialchars($buscar) ?>">
    </div>
    <div class="col-md-3">
        <select class="form-select" name="rol">
            <option value="">Rol: Todos</option>
            <?php foreach ($roles as $valor => $etiqueta): ?>
            <option value="<?= $valor ?>"<?= $filtro_rol === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
            <?php endforeach; ?>
        </select>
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
        <tr><th>Usuario</th><th>Nombres</th><th>Rol</th><th>Correo</th><th>Estado</th><th>Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($usuarios as $u): ?>
        <tr>
            <td><?= htmlspecialchars($u['username']) ?></td>
            <td><?= htmlspecialchars($u['nombres'] ?? $u['username']) ?></td>
            <td><?= htmlspecialchars($roles[$u['rol']] ?? $u['rol']) ?></td>
            <td><?= htmlspecialchars($u['correo'] ?? '') ?></td>
            <td><?= (int)$u['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
            <td>
                <?php if ($puede_gestionar): ?>
                <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/usuarios.php?accion=editar&id=<?= (int)$u['id_usuario'] ?>">Editar</a>
                <a class="btn btn-sm btn-secondary" href="<?= BASE_URL ?>modulos/usuarios.php?accion=clave&id=<?= (int)$u['id_usuario'] ?>">Cambiar clave</a>
                <?php if ((int)$u['id_usuario'] !== $id_usuario_sesion): ?>
                <form method="post" action="usuarios.php" class="d-inline<?= (int)$u['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$u['estado'] === 1): ?> data-mensaje="¿Desactivar al usuario <?= htmlspecialchars($u['nombres'] ?? $u['username']) ?>? Podrás reactivarlo cuando lo necesites."<?php endif; ?>>
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="estado">
                    <input type="hidden" name="id" value="<?= (int)$u['id_usuario'] ?>">
                    <input type="hidden" name="estado" value="<?= (int)$u['estado'] === 1 ? 0 : 1 ?>">
                    <button class="btn btn-sm btn-<?= (int)$u['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$u['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                </form>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($puede_restablecer): ?>
                <form method="post" action="usuarios.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="restablecer">
                    <input type="hidden" name="id" value="<?= (int)$u['id_usuario'] ?>">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Generar código</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($usuarios)): ?>
        <tr><td colspan="6" class="text-muted">Sin usuarios para este filtro.</td></tr>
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
