<?php
// estudiantes.php — Estudiantes y apoderados de la institución.
// Directorio de estudiantes con ficha, registro de apoderados
// y vinculación entre ambos (un apoderado puede tener varios
// estudiantes y un estudiante varios apoderados). La institución
// siempre sale de la sesión. Las cuentas se generan con
// includes/cuentas.php y la clave temporal se muestra una sola vez.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/cuentas.php';
exigirLogin();

$pdo = conectarBD();
$puede_ver_est = tienePermiso($pdo, 'estudiantes.ver');
$puede_gestionar_est = tienePermiso($pdo, 'estudiantes.gestionar');
$puede_ver_apo = tienePermiso($pdo, 'apoderados.ver');
$puede_gestionar_apo = tienePermiso($pdo, 'apoderados.gestionar');
if (!$puede_ver_est && !$puede_ver_apo) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}

// Alcance propio: el estudiante solo se ve a sí mismo y el
// apoderado solo a sus hijos vinculados.
[$rol_sesion] = rolSesion($pdo);
$id_estudiante_propio = 0;
$id_apoderado_propio = 0;
if ($rol_sesion === 'estudiante' || $rol_sesion === 'apoderado') {
    $stmt = $pdo->prepare('SELECT id_estudiante, id_apoderado FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
    $vinculo = $stmt->fetch();
    $id_estudiante_propio = (int)($vinculo['id_estudiante'] ?? 0);
    $id_apoderado_propio = (int)($vinculo['id_apoderado'] ?? 0);
}

function estudianteEsVisible($pdo, $rol, $id_estudiante_propio, $id_apoderado_propio, $id_estudiante) {
    if ($rol === 'estudiante') {
        return $id_estudiante_propio > 0 && $id_estudiante === $id_estudiante_propio;
    }
    if ($rol === 'apoderado') {
        if ($id_apoderado_propio <= 0) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT 1 FROM tb_apoderado_estudiante WHERE id_apoderado = ? AND id_estudiante = ? LIMIT 1');
        $stmt->execute([$id_apoderado_propio, $id_estudiante]);
        return (bool)$stmt->fetch();
    }
    return true;
}

function apoderadoEsVisible($rol, $id_apoderado_propio, $id_apoderado) {
    if ($rol === 'apoderado') {
        return $id_apoderado_propio > 0 && $id_apoderado === $id_apoderado_propio;
    }
    if ($rol === 'estudiante') {
        return false;
    }
    return true;
}

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Cuenta generada en esta sesión, para mostrarla una sola vez.
$cuenta_mostrada = $_SESSION['cuenta_mostrada'] ?? null;
unset($_SESSION['cuenta_mostrada']);

$tipos_documento = ['DNI' => 'DNI', 'Carné de extranjería' => 'Carné de extranjería', 'Pasaporte' => 'Pasaporte'];
$parentescos = ['Padre', 'Madre', 'Hermano', 'Hermana', 'Abuelo', 'Abuela', 'Tío', 'Tía', 'Tutor legal', 'Otro'];

// Nombre completo con apellidos primero, como en los registros.
function nombreCompleto($fila) {
    return trim(($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? '') . ', ' . ($fila['nombres'] ?? ''));
}

// ¿La tabla puente ya tiene la columna parentesco (migración 07)?
// El parentesco es de CADA vínculo: un mismo apoderado puede
// ser Padre de un hijo y Tío de otro.
function tieneParentescoVinculo($pdo) {
    static $tiene = null;
    if ($tiene === null) {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM tb_apoderado_estudiante LIKE 'parentesco'");
            $tiene = (bool)$stmt->fetch();
        } catch (PDOException $e) {
            $tiene = false;
        }
    }
    return $tiene;
}

// Apellido normalizado para comparar: sin mayúsculas, sin
// espacios de más y sin tildes.
function apellidoNormalizado($apellido) {
    $a = mb_strtolower(trim((string)$apellido), 'UTF-8');
    $a = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ü'], ['a', 'e', 'i', 'o', 'u', 'u'], $a);
    return preg_replace('/\s+/', ' ', $a);
}

// ¿Los dos apellidos del estudiante coinciden con los del apoderado?
function apellidosCoinciden($est, $apo) {
    return apellidoNormalizado($est['ap_paterno'] ?? '') === apellidoNormalizado($apo['ap_paterno'] ?? '')
        && apellidoNormalizado($est['ap_materno'] ?? '') === apellidoNormalizado($apo['ap_materno'] ?? '');
}

// Cuenta de acceso de un estudiante, si ya tiene una.
function cuentaEstudiante($pdo, $id_estudiante) {
    $stmt = $pdo->prepare('SELECT id_usuario, username FROM tb_usuario WHERE id_estudiante = ? LIMIT 1');
    $stmt->execute([$id_estudiante]);
    return $stmt->fetch() ?: null;
}

// Cuenta de acceso de un apoderado, si ya tiene una.
function cuentaApoderado($pdo, $id_apoderado) {
    $stmt = $pdo->prepare('SELECT id_usuario, username FROM tb_usuario WHERE id_apoderado = ? LIMIT 1');
    $stmt->execute([$id_apoderado]);
    return $stmt->fetch() ?: null;
}

// Apoderados vinculados a un estudiante. El parentesco sale
// del vínculo (tabla puente) cuando la columna existe; si la
// base aún no tiene la migración 07, sale del apoderado.
function apoderadosDeEstudiante($pdo, $id_estudiante) {
    $columna = tieneParentescoVinculo($pdo) ? 'ae.parentesco' : 'a.parentesco';
    $stmt = $pdo->prepare("SELECT a.id_apoderado, a.ap_paterno, a.ap_materno, a.nombres, a.dni, $columna AS parentesco, a.telefono, a.email FROM tb_apoderado_estudiante ae JOIN tb_apoderado a ON a.id_apoderado = ae.id_apoderado WHERE ae.id_estudiante = ? ORDER BY a.ap_paterno, a.nombres");
    $stmt->execute([$id_estudiante]);
    return $stmt->fetchAll();
}

// Estudiantes vinculados a un apoderado, con el parentesco de
// cada vínculo cuando la columna existe.
function estudiantesDeApoderado($pdo, $id_apoderado) {
    $columna = tieneParentescoVinculo($pdo) ? ', ae.parentesco AS parentesco' : ', NULL AS parentesco';
    $stmt = $pdo->prepare("SELECT e.id_estudiante, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, e.estado$columna FROM tb_apoderado_estudiante ae JOIN tb_estudiante e ON e.id_estudiante = ae.id_estudiante WHERE ae.id_apoderado = ? ORDER BY e.ap_paterno, e.nombres");
    $stmt->execute([$id_apoderado]);
    return $stmt->fetchAll();
}

// Matrícula más reciente del estudiante, con preferencia por el año vigente.
function matriculaVigente($pdo, $id_estudiante) {
    try {
        $stmt = $pdo->prepare('SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio, a.vigente FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE m.id_estudiante = ? ORDER BY a.vigente DESC, a.anio DESC, m.fecha_matricula DESC LIMIT 1');
        $stmt->execute([$id_estudiante]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

// Fecha de nacimiento válida: formato de fecha, no futura y no anterior a 1900.
function fechaNacimientoValida($fecha) {
    if ($fecha === '') {
        return true;
    }
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$d || $d->format('Y-m-d') !== $fecha) {
        return false;
    }
    return $fecha >= '1900-01-01' && $fecha <= date('Y-m-d');
}

// Validación de los datos del estudiante. Devuelve el error o cadena vacía.
function validarEstudiante($f, $tipos_documento) {
    if ($f['nombres'] === '' || $f['ap_paterno'] === '' || $f['ap_materno'] === '') {
        return 'Completa los nombres y los dos apellidos.';
    }
    if (mb_strlen($f['nombres']) > 80 || mb_strlen($f['ap_paterno']) > 50 || mb_strlen($f['ap_materno']) > 50) {
        return 'Los nombres no pueden pasar de 80 caracteres ni los apellidos de 50.';
    }
    if ($f['sexo'] !== '' && !in_array($f['sexo'], ['M', 'F'], true)) {
        return 'El sexo debe ser Masculino o Femenino.';
    }
    if (!isset($tipos_documento[$f['tipo_documento']])) {
        return 'El tipo de documento no es válido.';
    }
    if ($f['nro_documento'] === '' || mb_strlen($f['nro_documento']) > 15 || !preg_match('/^[A-Za-z0-9\-]+$/', $f['nro_documento'])) {
        return 'El número de documento es obligatorio y solo admite letras, números y guion (máx. 15).';
    }
    if (!fechaNacimientoValida($f['fecha_nacimiento'])) {
        return 'La fecha de nacimiento no es válida.';
    }
    if (mb_strlen($f['telefono']) > 20 || mb_strlen($f['celular']) > 20) {
        return 'El teléfono y el celular no pueden pasar de 20 caracteres.';
    }
    if ($f['correo'] !== '' && (!filter_var($f['correo'], FILTER_VALIDATE_EMAIL) || mb_strlen($f['correo']) > 100)) {
        return 'El correo no es válido.';
    }
    if (mb_strlen($f['direccion']) > 200) {
        return 'La dirección no puede pasar de 200 caracteres.';
    }
    return '';
}

// Validación de los datos del apoderado. Devuelve el error o cadena vacía.
function validarApoderado($f, $parentescos) {
    if ($f['nombres'] === '' || $f['ap_paterno'] === '' || $f['ap_materno'] === '') {
        return 'Completa los nombres y los dos apellidos.';
    }
    if (mb_strlen($f['nombres']) > 80 || mb_strlen($f['ap_paterno']) > 50 || mb_strlen($f['ap_materno']) > 50) {
        return 'Los nombres no pueden pasar de 80 caracteres ni los apellidos de 50.';
    }
    if ($f['dni'] === '' || mb_strlen($f['dni']) > 15 || !preg_match('/^[A-Za-z0-9\-]+$/', $f['dni'])) {
        return 'El DNI es obligatorio y solo admite letras, números y guion (máx. 15).';
    }
    if ($f['parentesco'] !== '' && !in_array($f['parentesco'], $parentescos, true)) {
        return 'El parentesco no es válido.';
    }
    if (mb_strlen($f['domicilio']) > 200) {
        return 'El domicilio no puede pasar de 200 caracteres.';
    }
    if (mb_strlen($f['centro_trabajo']) > 150) {
        return 'El centro de trabajo no puede pasar de 150 caracteres.';
    }
    if (mb_strlen($f['telefono']) > 20) {
        return 'El teléfono no puede pasar de 20 caracteres.';
    }
    if ($f['email'] !== '' && (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($f['email']) > 100)) {
        return 'El correo no es válido.';
    }
    return '';
}

// Redirige a la lista conservando la vista actual.
function volverLista($vista) {
    header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=' . $vista);
    exit;
}

$vista = $_GET['vista'] ?? 'estudiantes';
if (!in_array($vista, ['estudiantes', 'apoderados'], true)) {
    $vista = 'estudiantes';
}
if ($vista === 'estudiantes' && !$puede_ver_est) {
    $vista = 'apoderados';
}
if ($vista === 'apoderados' && !$puede_ver_apo) {
    $vista = 'estudiantes';
}
if ($rol_sesion === 'estudiante') {
    $vista = 'estudiantes';
}
$accion = $_GET['accion'] ?? 'lista';
$id = (int)($_GET['id'] ?? 0);
if (($rol_sesion === 'estudiante' || $rol_sesion === 'apoderado') && in_array($accion, ['nuevo', 'editar', 'editar_apoderado'], true)) {
    volverLista($vista);
}

// Datos del formulario de estudiante (vacíos al crear, de la base al editar).
$form_est = ['id_estudiante' => 0, 'nombres' => '', 'ap_paterno' => '', 'ap_materno' => '', 'sexo' => '', 'tipo_documento' => 'DNI', 'nro_documento' => '', 'fecha_nacimiento' => '', 'telefono' => '', 'celular' => '', 'correo' => '', 'direccion' => '', 'estado' => 1];
$estudiante = null;
if (($accion === 'editar' || $accion === 'ficha') && $id > 0 && $puede_ver_est) {
    $stmt = $pdo->prepare('SELECT * FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
    $stmt->execute([$id]);
    $estudiante = $stmt->fetch();
    if (!$estudiante) {
        volverLista('estudiantes');
    }
    if (!estudianteEsVisible($pdo, $rol_sesion, $id_estudiante_propio, $id_apoderado_propio, (int)$estudiante['id_estudiante'])) {
        volverLista('estudiantes');
    }
    $form_est = array_merge($form_est, $estudiante);
}

// Datos del formulario de apoderado (vacíos al crear, de la base al editar).
$form_apo = ['id_apoderado' => 0, 'ap_paterno' => '', 'ap_materno' => '', 'nombres' => '', 'dni' => '', 'parentesco' => '', 'domicilio' => '', 'centro_trabajo' => '', 'telefono' => '', 'email' => '', 'estado' => 1];
$apoderado = null;
if (($accion === 'editar_apoderado' || $accion === 'ficha_apoderado') && $id > 0 && $puede_ver_apo) {
    $stmt = $pdo->prepare('SELECT * FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
    $stmt->execute([$id]);
    $apoderado = $stmt->fetch();
    if (!$apoderado) {
        volverLista('apoderados');
    }
    if (!apoderadoEsVisible($rol_sesion, $id_apoderado_propio, (int)$apoderado['id_apoderado'])) {
        volverLista('apoderados');
    }
    $form_apo = array_merge($form_apo, $apoderado);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        volverLista($vista);
    }
    $op = $_POST['op'] ?? '';
    if ($op === 'estudiante_guardar') {
        if (!$puede_gestionar_est) {
            $_SESSION['error'] = 'No tienes permiso para gestionar estudiantes.';
            volverLista('estudiantes');
        }
        $form_est['id_estudiante'] = (int)($_POST['id'] ?? 0);
        $form_est['nombres'] = trim($_POST['nombres'] ?? '');
        $form_est['ap_paterno'] = trim($_POST['ap_paterno'] ?? '');
        $form_est['ap_materno'] = trim($_POST['ap_materno'] ?? '');
        $form_est['sexo'] = $_POST['sexo'] ?? '';
        $form_est['tipo_documento'] = $_POST['tipo_documento'] ?? '';
        $form_est['nro_documento'] = trim($_POST['nro_documento'] ?? '');
        $form_est['fecha_nacimiento'] = $_POST['fecha_nacimiento'] ?? '';
        $form_est['telefono'] = trim($_POST['telefono'] ?? '');
        $form_est['celular'] = trim($_POST['celular'] ?? '');
        $form_est['correo'] = trim($_POST['correo'] ?? '');
        $form_est['direccion'] = trim($_POST['direccion'] ?? '');
        $form_est['estado'] = isset($_POST['estado']) ? 1 : 0;
        $error_guardar = validarEstudiante($form_est, $tipos_documento);
        if ($error_guardar === '' && $form_est['id_estudiante'] !== 0) {
            $stmt = $pdo->prepare('SELECT id_estudiante FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
            $stmt->execute([$form_est['id_estudiante']]);
            if (!$stmt->fetch()) {
                $error_guardar = 'El estudiante no existe.';
            }
        }
        if ($error_guardar !== '') {
            $error = $error_guardar;
            $accion = $form_est['id_estudiante'] === 0 ? 'nuevo' : 'editar';
            $id = $form_est['id_estudiante'];
            $vista = 'estudiantes';
        } else {
            try {
                if ($form_est['id_estudiante'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_estudiante (nombres, ap_paterno, ap_materno, sexo, tipo_documento, nro_documento, fecha_nacimiento, telefono, celular, correo, direccion, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$form_est['nombres'], $form_est['ap_paterno'], $form_est['ap_materno'], $form_est['sexo'] !== '' ? $form_est['sexo'] : null, $form_est['tipo_documento'], $form_est['nro_documento'], $form_est['fecha_nacimiento'] !== '' ? $form_est['fecha_nacimiento'] : null, $form_est['telefono'] !== '' ? $form_est['telefono'] : null, $form_est['celular'] !== '' ? $form_est['celular'] : null, $form_est['correo'] !== '' ? $form_est['correo'] : null, $form_est['direccion'] !== '' ? $form_est['direccion'] : null, $form_est['estado']]);
                    $_SESSION['mensaje'] = 'Estudiante registrado.';
                } else {
                    $stmt = $pdo->prepare('UPDATE tb_estudiante SET nombres = ?, ap_paterno = ?, ap_materno = ?, sexo = ?, tipo_documento = ?, nro_documento = ?, fecha_nacimiento = ?, telefono = ?, celular = ?, correo = ?, direccion = ?, estado = ? WHERE id_estudiante = ?');
                    $stmt->execute([$form_est['nombres'], $form_est['ap_paterno'], $form_est['ap_materno'], $form_est['sexo'] !== '' ? $form_est['sexo'] : null, $form_est['tipo_documento'], $form_est['nro_documento'], $form_est['fecha_nacimiento'] !== '' ? $form_est['fecha_nacimiento'] : null, $form_est['telefono'] !== '' ? $form_est['telefono'] : null, $form_est['celular'] !== '' ? $form_est['celular'] : null, $form_est['correo'] !== '' ? $form_est['correo'] : null, $form_est['direccion'] !== '' ? $form_est['direccion'] : null, $form_est['estado'], $form_est['id_estudiante']]);
                    $_SESSION['mensaje'] = 'Estudiante actualizado.';
                }
                volverLista('estudiantes');
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    $error = 'Ya existe un estudiante con ese documento en la institución.';
                } else {
                    $error = 'No se pudo guardar el estudiante.';
                }
                $accion = $form_est['id_estudiante'] === 0 ? 'nuevo' : 'editar';
                $id = $form_est['id_estudiante'];
                $vista = 'estudiantes';
            }
        }
    } elseif ($op === 'estudiante_estado') {
        if (!$puede_gestionar_est) {
            $_SESSION['error'] = 'No tienes permiso para gestionar estudiantes.';
            volverLista('estudiantes');
        }
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_estudiante SET estado = ? WHERE id_estudiante = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Estudiante activado.' : 'Estudiante desactivado.';
        }
        volverLista('estudiantes');
    } elseif ($op === 'generar_cuenta_estudiante') {
        if (!$puede_gestionar_est) {
            $_SESSION['error'] = 'No tienes permiso para generar cuentas.';
            volverLista('estudiantes');
        }
        $id_cuenta = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
        $stmt->execute([$id_cuenta]);
        $fila = $stmt->fetch();
        if (!$fila) {
            volverLista('estudiantes');
        }
        $cuenta = generarCuentaEstudiante($pdo, $id_cuenta);
        if ($cuenta === false) {
            $_SESSION['error'] = 'El estudiante ya tiene cuenta o su documento ya está en uso como usuario.';
        } else {
            $_SESSION['cuenta_mostrada'] = ['tipo' => 'estudiante', 'nombre' => nombreCompleto($fila), 'usuario' => $cuenta['usuario'], 'clave' => $cuenta['clave_temporal']];
            $_SESSION['mensaje'] = 'Cuenta generada. Entrégala en persona: la clave solo se muestra una vez.';
        }
        header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=' . $id_cuenta);
        exit;
    } elseif ($op === 'apoderado_guardar') {
        if (!$puede_gestionar_apo) {
            $_SESSION['error'] = 'No tienes permiso para gestionar apoderados.';
            volverLista('apoderados');
        }
        $form_apo['id_apoderado'] = (int)($_POST['id'] ?? 0);
        $form_apo['ap_paterno'] = trim($_POST['ap_paterno'] ?? '');
        $form_apo['ap_materno'] = trim($_POST['ap_materno'] ?? '');
        $form_apo['nombres'] = trim($_POST['nombres'] ?? '');
        $form_apo['dni'] = trim($_POST['dni'] ?? '');
        $form_apo['parentesco'] = $_POST['parentesco'] ?? '';
        $form_apo['domicilio'] = trim($_POST['domicilio'] ?? '');
        $form_apo['centro_trabajo'] = trim($_POST['centro_trabajo'] ?? '');
        $form_apo['telefono'] = trim($_POST['telefono'] ?? '');
        $form_apo['email'] = trim($_POST['email'] ?? '');
        $form_apo['estado'] = isset($_POST['estado']) ? 1 : 0;
        $error_guardar = validarApoderado($form_apo, $parentescos);
        if ($error_guardar === '' && $form_apo['id_apoderado'] !== 0) {
            $stmt = $pdo->prepare('SELECT id_apoderado FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
            $stmt->execute([$form_apo['id_apoderado']]);
            if (!$stmt->fetch()) {
                $error_guardar = 'El apoderado no existe.';
            }
        }
        if ($error_guardar !== '') {
            $error = $error_guardar;
            $accion = $form_apo['id_apoderado'] === 0 ? 'nuevo_apoderado' : 'editar_apoderado';
            $id = $form_apo['id_apoderado'];
            $vista = 'apoderados';
        } else {
            try {
                if ($form_apo['id_apoderado'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_apoderado (ap_paterno, ap_materno, nombres, dni, parentesco, domicilio, centro_trabajo, telefono, email, estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$form_apo['ap_paterno'], $form_apo['ap_materno'], $form_apo['nombres'], $form_apo['dni'], $form_apo['parentesco'] !== '' ? $form_apo['parentesco'] : null, $form_apo['domicilio'] !== '' ? $form_apo['domicilio'] : null, $form_apo['centro_trabajo'] !== '' ? $form_apo['centro_trabajo'] : null, $form_apo['telefono'] !== '' ? $form_apo['telefono'] : null, $form_apo['email'] !== '' ? $form_apo['email'] : null, $form_apo['estado']]);
                    $_SESSION['mensaje'] = 'Apoderado registrado.';
                } else {
                    $stmt = $pdo->prepare('UPDATE tb_apoderado SET ap_paterno = ?, ap_materno = ?, nombres = ?, dni = ?, parentesco = ?, domicilio = ?, centro_trabajo = ?, telefono = ?, email = ?, estado = ? WHERE id_apoderado = ?');
                    $stmt->execute([$form_apo['ap_paterno'], $form_apo['ap_materno'], $form_apo['nombres'], $form_apo['dni'], $form_apo['parentesco'] !== '' ? $form_apo['parentesco'] : null, $form_apo['domicilio'] !== '' ? $form_apo['domicilio'] : null, $form_apo['centro_trabajo'] !== '' ? $form_apo['centro_trabajo'] : null, $form_apo['telefono'] !== '' ? $form_apo['telefono'] : null, $form_apo['email'] !== '' ? $form_apo['email'] : null, $form_apo['estado'], $form_apo['id_apoderado']]);
                    $_SESSION['mensaje'] = 'Apoderado actualizado.';
                }
                volverLista('apoderados');
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    $error = 'Ya existe un apoderado con ese DNI en la institución.';
                } else {
                    $error = 'No se pudo guardar el apoderado.';
                }
                $accion = $form_apo['id_apoderado'] === 0 ? 'nuevo_apoderado' : 'editar_apoderado';
                $id = $form_apo['id_apoderado'];
                $vista = 'apoderados';
            }
        }
    } elseif ($op === 'apoderado_estado') {
        if (!$puede_gestionar_apo) {
            $_SESSION['error'] = 'No tienes permiso para gestionar apoderados.';
            volverLista('apoderados');
        }
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_apoderado SET estado = ? WHERE id_apoderado = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Apoderado activado.' : 'Apoderado desactivado.';
        }
        volverLista('apoderados');
    } elseif ($op === 'generar_cuenta_apoderado') {
        if (!$puede_gestionar_apo) {
            $_SESSION['error'] = 'No tienes permiso para generar cuentas.';
            volverLista('apoderados');
        }
        $id_cuenta = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
        $stmt->execute([$id_cuenta]);
        $fila = $stmt->fetch();
        if (!$fila) {
            volverLista('apoderados');
        }
        $cuenta = generarCuentaApoderado($pdo, $id_cuenta);
        if ($cuenta === false) {
            $_SESSION['error'] = 'El apoderado ya tiene cuenta o su DNI ya está en uso como usuario.';
        } else {
            $_SESSION['cuenta_mostrada'] = ['tipo' => 'apoderado', 'nombre' => nombreCompleto($fila), 'usuario' => $cuenta['usuario'], 'clave' => $cuenta['clave_temporal']];
            $_SESSION['mensaje'] = 'Cuenta generada. Entrégala en persona: la clave solo se muestra una vez.';
        }
        header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=' . $id_cuenta);
        exit;
    } elseif ($op === 'vincular') {
        // Vincula un apoderado con un estudiante, con el
        // parentesco de ESE vínculo. Si es Padre o Madre, los
        // apellidos del estudiante deben coincidir con los del
        // apoderado; si no, se rechaza con mensaje claro.
        $id_estudiante = (int)($_POST['id_estudiante'] ?? 0);
        $id_apoderado = (int)($_POST['id_apoderado'] ?? 0);
        $origen = $_POST['origen'] ?? 'estudiante';
        $parentesco_vinculo = $_POST['parentesco'] ?? '';
        if (!$puede_gestionar_est && !$puede_gestionar_apo) {
            $_SESSION['error'] = 'No tienes permiso para vincular apoderados.';
            volverLista($vista);
        }
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
        $stmt->execute([$id_estudiante]);
        $est = $stmt->fetch();
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
        $stmt->execute([$id_apoderado]);
        $apo = $stmt->fetch();
        if (!$est || !$apo) {
            $_SESSION['error'] = 'El estudiante o el apoderado no existe.';
        } elseif (!in_array($parentesco_vinculo, $parentescos, true)) {
            $_SESSION['error'] = 'Elige el parentesco de este vínculo.';
        } elseif (in_array($parentesco_vinculo, ['Padre', 'Madre'], true) && !apellidosCoinciden($est, $apo)) {
            $_SESSION['error'] = 'El parentesco es ' . $parentesco_vinculo . ' pero los apellidos del estudiante no coinciden con los del apoderado. Revisa los apellidos o elige otro parentesco.';
        } else {
            try {
                if (tieneParentescoVinculo($pdo)) {
                    $stmt = $pdo->prepare('INSERT INTO tb_apoderado_estudiante (id_apoderado, id_estudiante, parentesco) VALUES (?, ?, ?)');
                    $stmt->execute([$id_apoderado, $id_estudiante, $parentesco_vinculo]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO tb_apoderado_estudiante (id_apoderado, id_estudiante) VALUES (?, ?)');
                    $stmt->execute([$id_apoderado, $id_estudiante]);
                }
                $_SESSION['mensaje'] = 'Apoderado vinculado.';
            } catch (PDOException $e) {
                $_SESSION['error'] = 'Ese apoderado ya está vinculado a ese estudiante.';
            }
        }
        if ($origen === 'apoderado') {
            header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=' . $id_apoderado);
        } else {
            header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=' . $id_estudiante);
        }
        exit;
    } elseif ($op === 'desvincular') {
        $id_estudiante = (int)($_POST['id_estudiante'] ?? 0);
        $id_apoderado = (int)($_POST['id_apoderado'] ?? 0);
        $origen = $_POST['origen'] ?? 'estudiante';
        if (!$puede_gestionar_est && !$puede_gestionar_apo) {
            $_SESSION['error'] = 'No tienes permiso para desvincular apoderados.';
            volverLista($vista);
        }
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
        $stmt->execute([$id_estudiante]);
        $est = $stmt->fetch();
        $stmt = $pdo->prepare('SELECT ap_paterno, ap_materno, nombres FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
        $stmt->execute([$id_apoderado]);
        $apo = $stmt->fetch();
        if ($est && $apo) {
            $stmt = $pdo->prepare('DELETE FROM tb_apoderado_estudiante WHERE id_apoderado = ? AND id_estudiante = ?');
            $stmt->execute([$id_apoderado, $id_estudiante]);
            $_SESSION['mensaje'] = 'Apoderado desvinculado.';
        }
        if ($origen === 'apoderado') {
            header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=' . $id_apoderado);
        } else {
            header('Location: ' . BASE_URL . 'modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=' . $id_estudiante);
        }
        exit;
    }
}

// Listas con buscador, ver inactivos y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$ver_inactivos = isset($_GET['inactivos']);
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

$enlace_pagina = function ($p) use ($vista, $buscar, $ver_inactivos) {
    $q = ['vista' => $vista, 'pagina' => $p];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    if ($ver_inactivos) {
        $q['inactivos'] = 1;
    }
    return BASE_URL . 'modulos/estudiantes.php?' . http_build_query($q);
};

$estudiantes = [];
$total_paginas = 1;
$apoderados = [];
$total_paginas_apo = 1;
if ($vista === 'estudiantes' && $accion === 'lista') {
    $condiciones = [];
    $parametros = [];
    if ($rol_sesion === 'estudiante' && $id_estudiante_propio > 0) {
        $condiciones[] = 'e.id_estudiante = ?';
        $parametros[] = $id_estudiante_propio;
    } elseif ($rol_sesion === 'apoderado' && $id_apoderado_propio > 0) {
        $condiciones[] = 'e.id_estudiante IN (SELECT id_estudiante FROM tb_apoderado_estudiante WHERE id_apoderado = ?)';
        $parametros[] = $id_apoderado_propio;
    } elseif ($rol_sesion === 'estudiante' || $rol_sesion === 'apoderado') {
        $condiciones[] = '1 = 0';
    }
    if (!$ver_inactivos) {
        $condiciones[] = 'e.estado = 1';
    }
    if ($buscar !== '') {
        [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['e.nombres', 'e.ap_paterno', 'e.ap_materno', 'e.nro_documento'], $buscar);
        if ($condicion_buscar !== '') {
            $condiciones[] = $condicion_buscar;
            $parametros = array_merge($parametros, $parametros_buscar);
        }
    }
    $donde = empty($condiciones) ? '' : 'WHERE ' . implode(' AND ', $condiciones);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_estudiante e $donde");
    $stmt->execute($parametros);
    $total = (int)$stmt->fetchColumn();
    $total_paginas = max(1, (int)ceil($total / $por_pagina));
    if ($pagina > $total_paginas) {
        $pagina = $total_paginas;
    }
    $inicio = ($pagina - 1) * $por_pagina;
    $stmt = $pdo->prepare("SELECT e.*, u.username AS cuenta_usuario FROM tb_estudiante e LEFT JOIN tb_usuario u ON u.id_estudiante = e.id_estudiante $donde ORDER BY e.ap_paterno, e.ap_materno, e.nombres LIMIT $por_pagina OFFSET $inicio");
    $stmt->execute($parametros);
    $estudiantes = $stmt->fetchAll();
}
if ($vista === 'apoderados' && $accion === 'lista') {
    $condiciones = [];
    $parametros = [];
    if ($rol_sesion === 'apoderado' && $id_apoderado_propio > 0) {
        $condiciones[] = 'a.id_apoderado = ?';
        $parametros[] = $id_apoderado_propio;
    } elseif ($rol_sesion === 'estudiante' || $rol_sesion === 'apoderado') {
        $condiciones[] = '1 = 0';
    }
    if (!$ver_inactivos) {
        $condiciones[] = 'a.estado = 1';
    }
    if ($buscar !== '') {
        [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['a.nombres', 'a.ap_paterno', 'a.ap_materno', 'a.dni'], $buscar);
        if ($condicion_buscar !== '') {
            $condiciones[] = $condicion_buscar;
            $parametros = array_merge($parametros, $parametros_buscar);
        }
    }
    $donde = empty($condiciones) ? '' : 'WHERE ' . implode(' AND ', $condiciones);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM tb_apoderado a $donde");
    $stmt->execute($parametros);
    $total = (int)$stmt->fetchColumn();
    $total_paginas_apo = max(1, (int)ceil($total / $por_pagina));
    if ($pagina > $total_paginas_apo) {
        $pagina = $total_paginas_apo;
    }
    $inicio = ($pagina - 1) * $por_pagina;
    $stmt = $pdo->prepare("SELECT a.*, u.username AS cuenta_usuario, (SELECT COUNT(*) FROM tb_apoderado_estudiante ae WHERE ae.id_apoderado = a.id_apoderado) AS estudiantes_vinculados FROM tb_apoderado a LEFT JOIN tb_usuario u ON u.id_apoderado = a.id_apoderado $donde ORDER BY a.ap_paterno, a.ap_materno, a.nombres LIMIT $por_pagina OFFSET $inicio");
    $stmt->execute($parametros);
    $apoderados = $stmt->fetchAll();
}

// Datos de la ficha del estudiante.
$ficha_apoderados = [];
$ficha_matricula = null;
$ficha_cuenta = null;
$apoderados_disponibles = [];
if ($accion === 'ficha' && $estudiante) {
    $ficha_apoderados = apoderadosDeEstudiante($pdo, (int)$estudiante['id_estudiante']);
    $ficha_matricula = matriculaVigente($pdo, (int)$estudiante['id_estudiante']);
    $ficha_cuenta = cuentaEstudiante($pdo, (int)$estudiante['id_estudiante']);
    // Apoderados activos aún no vinculados a este estudiante.
    $stmt = $pdo->prepare('SELECT id_apoderado, ap_paterno, ap_materno, nombres, dni FROM tb_apoderado WHERE estado = 1 AND id_apoderado NOT IN (SELECT id_apoderado FROM tb_apoderado_estudiante WHERE id_estudiante = ?) ORDER BY ap_paterno, nombres');
    $stmt->execute([(int)$estudiante['id_estudiante']]);
    $apoderados_disponibles = $stmt->fetchAll();
}

// Datos de la ficha del apoderado.
$ficha_estudiantes = [];
$ficha_cuenta_apo = null;
$estudiantes_disponibles = [];
if ($accion === 'ficha_apoderado' && $apoderado) {
    $ficha_estudiantes = estudiantesDeApoderado($pdo, (int)$apoderado['id_apoderado']);
    $ficha_cuenta_apo = cuentaApoderado($pdo, (int)$apoderado['id_apoderado']);
    // Estudiantes activos aún no vinculados a este apoderado.
    $stmt = $pdo->prepare('SELECT id_estudiante, ap_paterno, ap_materno, nombres, nro_documento FROM tb_estudiante WHERE estado = 1 AND id_estudiante NOT IN (SELECT id_estudiante FROM tb_apoderado_estudiante WHERE id_apoderado = ?) ORDER BY ap_paterno, nombres');
    $stmt->execute([(int)$apoderado['id_apoderado']]);
    $estudiantes_disponibles = $stmt->fetchAll();
}

$titulo_pagina = 'Estudiantes';
$menu_activo = 'estudiantes';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Estudiantes y Apoderados</h1>
<p class="text-muted">El estudiante: la persona matriculada. El apoderado: quien responde por uno o más estudiantes.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($cuenta_mostrada !== null): ?>
<div class="alert alert-warning">
    <strong>Cuenta de <?= $cuenta_mostrada['tipo'] === 'apoderado' ? 'apoderado' : 'estudiante' ?> para <?= htmlspecialchars($cuenta_mostrada['nombre']) ?>:</strong><br>
    Usuario: <strong><?= htmlspecialchars($cuenta_mostrada['usuario']) ?></strong><br>
    Clave temporal: <span class="fs-5"><?= htmlspecialchars($cuenta_mostrada['clave']) ?></span><br>
    Entrégala en persona: no se volverá a mostrar. La clave debe cambiarse en el primer ingreso.
</div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3">
    <?php if ($puede_ver_est): ?>
    <li class="nav-item"><a class="nav-link<?= $vista === 'estudiantes' ? ' active' : '' ?>" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes">Estudiantes</a></li>
    <?php endif; ?>
    <?php if ($puede_ver_apo): ?>
    <li class="nav-item"><a class="nav-link<?= $vista === 'apoderados' ? ' active' : '' ?>" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados">Apoderados</a></li>
    <?php endif; ?>
</ul>

<?php if ($vista === 'estudiantes' && ($accion === 'nuevo' || $accion === 'editar')): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5"><?= $form_est['id_estudiante'] === 0 ? 'Nuevo estudiante' : 'Editar estudiante' ?></h2>
        <form method="post" action="estudiantes.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="estudiante_guardar">
            <input type="hidden" name="id" value="<?= (int)$form_est['id_estudiante'] ?>">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label" for="nombres">Nombres</label>
                    <input class="form-control" type="text" id="nombres" name="nombres" value="<?= htmlspecialchars($form_est['nombres']) ?>" required maxlength="80">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="ap_paterno">Apellido paterno</label>
                    <input class="form-control" type="text" id="ap_paterno" name="ap_paterno" value="<?= htmlspecialchars($form_est['ap_paterno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="ap_materno">Apellido materno</label>
                    <input class="form-control" type="text" id="ap_materno" name="ap_materno" value="<?= htmlspecialchars($form_est['ap_materno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sexo">Sexo</label>
                    <select class="form-select" id="sexo" name="sexo">
                        <option value="">Sin registrar</option>
                        <option value="M"<?= $form_est['sexo'] === 'M' ? ' selected' : '' ?>>Masculino</option>
                        <option value="F"<?= $form_est['sexo'] === 'F' ? ' selected' : '' ?>>Femenino</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="tipo_documento">Tipo de documento</label>
                    <select class="form-select" id="tipo_documento" name="tipo_documento" required>
                        <?php foreach ($tipos_documento as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= $form_est['tipo_documento'] === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="nro_documento">Número de documento</label>
                    <input class="form-control" type="text" id="nro_documento" name="nro_documento" value="<?= htmlspecialchars($form_est['nro_documento']) ?>" required maxlength="15">
                    <div class="form-text">Único dentro de la institución.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="fecha_nacimiento">Fecha de nacimiento</label>
                    <input class="form-control" type="date" id="fecha_nacimiento" name="fecha_nacimiento" value="<?= htmlspecialchars($form_est['fecha_nacimiento'] ?? '') ?>" min="1900-01-01" max="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="telefono">Teléfono</label>
                    <input class="form-control" type="text" id="telefono" name="telefono" value="<?= htmlspecialchars($form_est['telefono'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="celular">Celular</label>
                    <input class="form-control" type="text" id="celular" name="celular" value="<?= htmlspecialchars($form_est['celular'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="correo">Correo</label>
                    <input class="form-control" type="email" id="correo" name="correo" value="<?= htmlspecialchars($form_est['correo'] ?? '') ?>" maxlength="100">
                </div>
                <div class="col-md-12">
                    <label class="form-label" for="direccion">Dirección</label>
                    <input class="form-control" type="text" id="direccion" name="direccion" value="<?= htmlspecialchars($form_est['direccion'] ?? '') ?>" maxlength="200">
                </div>
            </div>
            <div class="mb-3 form-check mt-2">
                <input class="form-check-input" type="checkbox" id="estado" name="estado" value="1"<?= (int)$form_est['estado'] === 1 ? ' checked' : '' ?>>
                <label class="form-check-label" for="estado">Activo</label>
            </div>
            <button class="btn btn-primary" type="submit">Guardar</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes">Cancelar</a>
        </form>
    </div>
</div>

<?php elseif ($vista === 'estudiantes' && $accion === 'ficha' && $estudiante): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Ficha del estudiante</h2>
    <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes">Volver al directorio</a>
</div>
<div class="card mb-4">
    <div class="card-body">
        <h3 class="h5"><?= htmlspecialchars(nombreCompleto($estudiante)) ?></h3>
        <dl class="row mb-0">
            <dt class="col-sm-3">Documento</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($estudiante['tipo_documento']) ?> <?= htmlspecialchars($estudiante['nro_documento']) ?></dd>
            <dt class="col-sm-3">Sexo</dt>
            <dd class="col-sm-9"><?= $estudiante['sexo'] === 'M' ? 'Masculino' : ($estudiante['sexo'] === 'F' ? 'Femenino' : 'Sin registrar') ?></dd>
            <dt class="col-sm-3">Fecha de nacimiento</dt>
            <dd class="col-sm-9"><?= $estudiante['fecha_nacimiento'] !== null && $estudiante['fecha_nacimiento'] !== '' ? htmlspecialchars(date('d/m/Y', strtotime($estudiante['fecha_nacimiento']))) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Teléfono</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($estudiante['telefono'] ?? '') !== '' ? htmlspecialchars($estudiante['telefono']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Celular</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($estudiante['celular'] ?? '') !== '' ? htmlspecialchars($estudiante['celular']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Correo</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($estudiante['correo'] ?? '') !== '' ? htmlspecialchars($estudiante['correo']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Dirección</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($estudiante['direccion'] ?? '') !== '' ? htmlspecialchars($estudiante['direccion']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Estado</dt>
            <dd class="col-sm-9"><?= (int)$estudiante['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></dd>
            <dt class="col-sm-3">Cuenta de acceso</dt>
            <dd class="col-sm-9">
                <?php if ($ficha_cuenta): ?>
                Usuario: <strong><?= htmlspecialchars($ficha_cuenta['username']) ?></strong>
                <?php elseif ($puede_gestionar_est): ?>
                <form method="post" action="estudiantes.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="generar_cuenta_estudiante">
                    <input type="hidden" name="id" value="<?= (int)$estudiante['id_estudiante'] ?>">
                    <button class="btn btn-sm btn-primary" type="submit">Generar cuenta</button>
                </form>
                <span class="text-muted">Sin cuenta todavía.</span>
                <?php else: ?>
                <span class="text-muted">Sin cuenta todavía.</span>
                <?php endif; ?>
            </dd>
        </dl>
        <?php if ($puede_gestionar_est): ?>
        <a class="btn btn-sm btn-primary mt-2" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=editar&id=<?= (int)$estudiante['id_estudiante'] ?>">Editar datos</a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h3 class="h5">Matrícula vigente</h3>
        <?php if ($ficha_matricula): ?>
        <p class="mb-1">Código: <strong><?= htmlspecialchars($ficha_matricula['codigo'] ?? 'Sin código') ?></strong> · <?= htmlspecialchars($ficha_matricula['nivel'] . ' - ' . $ficha_matricula['grado'] . ' - Sección ' . $ficha_matricula['seccion']) ?> · Año <?= (int)$ficha_matricula['anio'] ?> · Fecha <?= htmlspecialchars(date('d/m/Y', strtotime($ficha_matricula['fecha_matricula']))) ?> · <?= $ficha_matricula['estado'] === 'anulada' ? '<span class="badge bg-secondary">ANULADA</span>' : '<span class="badge bg-success">ACTIVA</span>' ?></p>
        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/constancia.php?id=<?= (int)$ficha_matricula['id_matricula'] ?>">Ver constancia</a>
        <?php else: ?>
        <p class="text-muted mb-0">Sin matrícula registrada. Se registra desde el módulo de Matrículas.</p>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h3 class="h5">Apoderados vinculados</h3>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Apoderado</th><th>DNI</th><th>Parentesco</th><th>Teléfono</th><th>Correo</th><th>Cuenta</th><?php if ($puede_gestionar_est || $puede_gestionar_apo): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($ficha_apoderados as $a): ?>
                <?php $cuenta_a = cuentaApoderado($pdo, (int)$a['id_apoderado']); ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=<?= (int)$a['id_apoderado'] ?>"><?= htmlspecialchars(nombreCompleto($a)) ?></a></td>
                    <td><?= htmlspecialchars($a['dni']) ?></td>
                    <td><?= htmlspecialchars($a['parentesco'] ?? '') ?></td>
                    <td><?= htmlspecialchars($a['telefono'] ?? '') ?></td>
                    <td><?= htmlspecialchars($a['email'] ?? '') ?></td>
                    <td><?= $cuenta_a ? htmlspecialchars($cuenta_a['username']) : '<span class="text-muted">Sin cuenta</span>' ?></td>
                    <?php if ($puede_gestionar_est || $puede_gestionar_apo): ?>
                    <td>
                        <form method="post" action="estudiantes.php" class="d-inline form-confirmar" data-mensaje="¿Desvincular a <?= htmlspecialchars(nombreCompleto($a)) ?> de este estudiante?">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="desvincular">
                            <input type="hidden" name="origen" value="estudiante">
                            <input type="hidden" name="id_estudiante" value="<?= (int)$estudiante['id_estudiante'] ?>">
                            <input type="hidden" name="id_apoderado" value="<?= (int)$a['id_apoderado'] ?>">
                            <button class="btn btn-sm btn-warning" type="submit">Desvincular</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($ficha_apoderados)): ?>
                <tr><td colspan="7" class="text-muted">Sin apoderados vinculados.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if (($puede_gestionar_est || $puede_gestionar_apo) && !empty($apoderados_disponibles)): ?>
        <form method="post" action="estudiantes.php" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="vincular">
            <input type="hidden" name="origen" value="estudiante">
            <input type="hidden" name="id_estudiante" value="<?= (int)$estudiante['id_estudiante'] ?>">
            <div class="col-md-6">
                <label class="form-label" for="id_apoderado">Vincular apoderado existente</label>
                <select class="form-select" id="id_apoderado" name="id_apoderado" required>
                    <option value="">Elige un apoderado</option>
                    <?php foreach ($apoderados_disponibles as $a): ?>
                    <option value="<?= (int)$a['id_apoderado'] ?>"><?= htmlspecialchars(nombreCompleto($a) . ' (' . $a['dni'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="parentesco">Parentesco</label>
                <select class="form-select" id="parentesco" name="parentesco" required>
                    <option value="">Elige el parentesco</option>
                    <?php foreach ($parentescos as $par): ?>
                    <option value="<?= $par ?>"><?= $par ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Vincular</button>
            </div>
        </form>
        <?php elseif ($puede_gestionar_est || $puede_gestionar_apo): ?>
        <p class="text-muted mb-0">No hay apoderados activos sin vincular. Si el apoderado no existe, créalo en la pestaña Apoderados.</p>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($vista === 'estudiantes'): ?>
<?php if ($puede_gestionar_est): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Directorio de estudiantes</h2>
    <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=nuevo">+ Nuevo estudiante</a>
</div>
<?php else: ?>
<h2 class="h5 mb-3">Directorio de estudiantes</h2>
<?php endif; ?>
<form method="get" action="estudiantes.php" class="row g-2 mb-3">
    <input type="hidden" name="vista" value="estudiantes">
    <div class="col-md-5">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por nombres, apellidos o documento..." value="<?= htmlspecialchars($buscar) ?>">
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
        <tr><th>Documento</th><th>Estudiante</th><th>Sexo</th><th>Celular</th><th>Cuenta</th><th>Estado</th><th>Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($estudiantes as $e): ?>
        <tr>
            <td><?= htmlspecialchars($e['tipo_documento']) ?> <?= htmlspecialchars($e['nro_documento']) ?></td>
            <td><a href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=<?= (int)$e['id_estudiante'] ?>"><?= htmlspecialchars(nombreCompleto($e)) ?></a></td>
            <td><?= $e['sexo'] === 'M' ? 'M' : ($e['sexo'] === 'F' ? 'F' : '-') ?></td>
            <td><?= htmlspecialchars($e['celular'] ?? '') ?></td>
            <td><?= $e['cuenta_usuario'] ? htmlspecialchars($e['cuenta_usuario']) : '<span class="text-muted">Sin cuenta</span>' ?></td>
            <td><?= (int)$e['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
            <td>
                <a class="btn btn-sm btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=<?= (int)$e['id_estudiante'] ?>">Ficha</a>
                <?php if ($puede_gestionar_est): ?>
                <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=editar&id=<?= (int)$e['id_estudiante'] ?>">Editar</a>
                <?php if (!$e['cuenta_usuario']): ?>
                <form method="post" action="estudiantes.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="generar_cuenta_estudiante">
                    <input type="hidden" name="id" value="<?= (int)$e['id_estudiante'] ?>">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Generar cuenta</button>
                </form>
                <?php endif; ?>
                <form method="post" action="estudiantes.php" class="d-inline<?= (int)$e['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$e['estado'] === 1): ?> data-mensaje="¿Desactivar al estudiante <?= htmlspecialchars(nombreCompleto($e)) ?>? Podrás reactivarlo cuando lo necesites."<?php endif; ?>>
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="estudiante_estado">
                    <input type="hidden" name="id" value="<?= (int)$e['id_estudiante'] ?>">
                    <input type="hidden" name="estado" value="<?= (int)$e['estado'] === 1 ? 0 : 1 ?>">
                    <button class="btn btn-sm btn-<?= (int)$e['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$e['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($estudiantes)): ?>
        <tr><td colspan="7" class="text-muted">Sin estudiantes para este filtro.</td></tr>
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

<?php elseif ($vista === 'apoderados' && ($accion === 'nuevo_apoderado' || $accion === 'editar_apoderado')): ?>
<div class="card">
    <div class="card-body">
        <h2 class="h5"><?= $form_apo['id_apoderado'] === 0 ? 'Nuevo apoderado' : 'Editar apoderado' ?></h2>
        <form method="post" action="estudiantes.php">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="apoderado_guardar">
            <input type="hidden" name="id" value="<?= (int)$form_apo['id_apoderado'] ?>">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label" for="apo_nombres">Nombres</label>
                    <input class="form-control" type="text" id="apo_nombres" name="nombres" value="<?= htmlspecialchars($form_apo['nombres']) ?>" required maxlength="80">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="apo_ap_paterno">Apellido paterno</label>
                    <input class="form-control" type="text" id="apo_ap_paterno" name="ap_paterno" value="<?= htmlspecialchars($form_apo['ap_paterno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="apo_ap_materno">Apellido materno</label>
                    <input class="form-control" type="text" id="apo_ap_materno" name="ap_materno" value="<?= htmlspecialchars($form_apo['ap_materno']) ?>" required maxlength="50">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="dni">DNI</label>
                    <input class="form-control" type="text" id="dni" name="dni" value="<?= htmlspecialchars($form_apo['dni']) ?>" required maxlength="15">
                    <div class="form-text">Único dentro de la institución.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="parentesco">Parentesco</label>
                    <select class="form-select" id="parentesco" name="parentesco">
                        <option value="">Sin registrar</option>
                        <?php foreach ($parentescos as $par): ?>
                        <option value="<?= $par ?>"<?= $form_apo['parentesco'] === $par ? ' selected' : '' ?>><?= $par ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="apo_telefono">Teléfono</label>
                    <input class="form-control" type="text" id="apo_telefono" name="telefono" value="<?= htmlspecialchars($form_apo['telefono'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="email">Correo</label>
                    <input class="form-control" type="email" id="email" name="email" value="<?= htmlspecialchars($form_apo['email'] ?? '') ?>" maxlength="100">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="domicilio">Domicilio</label>
                    <input class="form-control" type="text" id="domicilio" name="domicilio" value="<?= htmlspecialchars($form_apo['domicilio'] ?? '') ?>" maxlength="200">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="centro_trabajo">Centro de trabajo</label>
                    <input class="form-control" type="text" id="centro_trabajo" name="centro_trabajo" value="<?= htmlspecialchars($form_apo['centro_trabajo'] ?? '') ?>" maxlength="150">
                </div>
            </div>
            <div class="mb-3 form-check mt-2">
                <input class="form-check-input" type="checkbox" id="apo_estado" name="estado" value="1"<?= (int)$form_apo['estado'] === 1 ? ' checked' : '' ?>>
                <label class="form-check-label" for="apo_estado">Activo</label>
            </div>
            <button class="btn btn-primary" type="submit">Guardar</button>
            <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados">Cancelar</a>
        </form>
    </div>
</div>

<?php elseif ($vista === 'apoderados' && $accion === 'ficha_apoderado' && $apoderado): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Ficha del apoderado</h2>
    <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados">Volver a apoderados</a>
</div>
<div class="card mb-4">
    <div class="card-body">
        <h3 class="h5"><?= htmlspecialchars(nombreCompleto($apoderado)) ?></h3>
        <dl class="row mb-0">
            <dt class="col-sm-3">DNI</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['dni']) ?></dd>
            <dt class="col-sm-3">Parentesco</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['parentesco'] ?? '') !== '' ? htmlspecialchars($apoderado['parentesco']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Domicilio</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['domicilio'] ?? '') !== '' ? htmlspecialchars($apoderado['domicilio']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Centro de trabajo</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['centro_trabajo'] ?? '') !== '' ? htmlspecialchars($apoderado['centro_trabajo']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Teléfono</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['telefono'] ?? '') !== '' ? htmlspecialchars($apoderado['telefono']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Correo</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($apoderado['email'] ?? '') !== '' ? htmlspecialchars($apoderado['email']) : 'Sin registrar' ?></dd>
            <dt class="col-sm-3">Estado</dt>
            <dd class="col-sm-9"><?= (int)$apoderado['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></dd>
            <dt class="col-sm-3">Cuenta de acceso</dt>
            <dd class="col-sm-9">
                <?php if ($ficha_cuenta_apo): ?>
                Usuario: <strong><?= htmlspecialchars($ficha_cuenta_apo['username']) ?></strong>
                <?php elseif ($puede_gestionar_apo): ?>
                <form method="post" action="estudiantes.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="generar_cuenta_apoderado">
                    <input type="hidden" name="id" value="<?= (int)$apoderado['id_apoderado'] ?>">
                    <button class="btn btn-sm btn-primary" type="submit">Generar cuenta</button>
                </form>
                <span class="text-muted">Sin cuenta todavía.</span>
                <?php else: ?>
                <span class="text-muted">Sin cuenta todavía.</span>
                <?php endif; ?>
            </dd>
        </dl>
        <?php if ($puede_gestionar_apo): ?>
        <a class="btn btn-sm btn-primary mt-2" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=editar_apoderado&id=<?= (int)$apoderado['id_apoderado'] ?>">Editar datos</a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h3 class="h5">Estudiantes a su cargo</h3>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Estudiante</th><th>Documento</th><th>Parentesco</th><th>Estado</th><?php if ($puede_gestionar_est || $puede_gestionar_apo): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($ficha_estudiantes as $e): ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>modulos/estudiantes.php?vista=estudiantes&accion=ficha&id=<?= (int)$e['id_estudiante'] ?>"><?= htmlspecialchars(nombreCompleto($e)) ?></a></td>
                    <td><?= htmlspecialchars($e['nro_documento']) ?></td>
                    <td><?= htmlspecialchars($e['parentesco'] ?? '') ?></td>
                    <td><?= (int)$e['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
                    <?php if ($puede_gestionar_est || $puede_gestionar_apo): ?>
                    <td>
                        <form method="post" action="estudiantes.php" class="d-inline form-confirmar" data-mensaje="¿Desvincular a <?= htmlspecialchars(nombreCompleto($e)) ?> de este apoderado?">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="desvincular">
                            <input type="hidden" name="origen" value="apoderado">
                            <input type="hidden" name="id_estudiante" value="<?= (int)$e['id_estudiante'] ?>">
                            <input type="hidden" name="id_apoderado" value="<?= (int)$apoderado['id_apoderado'] ?>">
                            <button class="btn btn-sm btn-warning" type="submit">Desvincular</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($ficha_estudiantes)): ?>
                <tr><td colspan="5" class="text-muted">Sin estudiantes vinculados.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if (($puede_gestionar_est || $puede_gestionar_apo) && !empty($estudiantes_disponibles)): ?>
        <form method="post" action="estudiantes.php" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="vincular">
            <input type="hidden" name="origen" value="apoderado">
            <input type="hidden" name="id_apoderado" value="<?= (int)$apoderado['id_apoderado'] ?>">
            <div class="col-md-6">
                <label class="form-label" for="id_estudiante">Vincular estudiante existente</label>
                <select class="form-select" id="id_estudiante" name="id_estudiante" required>
                    <option value="">Elige un estudiante</option>
                    <?php foreach ($estudiantes_disponibles as $e): ?>
                    <option value="<?= (int)$e['id_estudiante'] ?>"><?= htmlspecialchars(nombreCompleto($e) . ' (' . $e['nro_documento'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="parentesco">Parentesco</label>
                <select class="form-select" id="parentesco" name="parentesco" required>
                    <option value="">Elige el parentesco</option>
                    <?php foreach ($parentescos as $par): ?>
                    <option value="<?= $par ?>"><?= $par ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-primary" type="submit">Vincular</button>
            </div>
        </form>
        <?php elseif ($puede_gestionar_est || $puede_gestionar_apo): ?>
        <p class="text-muted mb-0">No hay estudiantes activos sin vincular. Si el estudiante no existe, créalo en la pestaña Estudiantes.</p>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($vista === 'apoderados'): ?>
<?php if ($puede_gestionar_apo): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="h5 mb-0">Apoderados registrados</h2>
    <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=nuevo_apoderado">+ Nuevo apoderado</a>
</div>
<?php else: ?>
<h2 class="h5 mb-3">Apoderados registrados</h2>
<?php endif; ?>
<form method="get" action="estudiantes.php" class="row g-2 mb-3">
    <input type="hidden" name="vista" value="apoderados">
    <div class="col-md-5">
        <input class="form-control" type="search" name="buscar" placeholder="Buscar por nombres, apellidos o DNI..." value="<?= htmlspecialchars($buscar) ?>">
    </div>
    <div class="col-md-3 form-check">
        <input class="form-check-input" type="checkbox" id="inactivos_apo" name="inactivos" value="1"<?= $ver_inactivos ? ' checked' : '' ?>>
        <label class="form-check-label" for="inactivos_apo">Ver inactivos</label>
    </div>
    <div class="col-md-2">
        <button class="btn btn-primary" type="submit">Buscar</button>
    </div>
</form>
<div class="tabla-scroll">
<table class="table table-striped">
    <thead>
        <tr><th>DNI</th><th>Apoderado</th><th>Parentesco</th><th>Teléfono</th><th>Estudiantes</th><th>Cuenta</th><th>Estado</th><th>Acciones</th></tr>
    </thead>
    <tbody>
        <?php foreach ($apoderados as $a): ?>
        <tr>
            <td><?= htmlspecialchars($a['dni']) ?></td>
            <td><a href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=<?= (int)$a['id_apoderado'] ?>"><?= htmlspecialchars(nombreCompleto($a)) ?></a></td>
            <td><?= htmlspecialchars($a['parentesco'] ?? '') ?></td>
            <td><?= htmlspecialchars($a['telefono'] ?? '') ?></td>
            <td><?= (int)$a['estudiantes_vinculados'] ?></td>
            <td><?= $a['cuenta_usuario'] ? htmlspecialchars($a['cuenta_usuario']) : '<span class="text-muted">Sin cuenta</span>' ?></td>
            <td><?= (int)$a['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
            <td>
                <a class="btn btn-sm btn-secondary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=ficha_apoderado&id=<?= (int)$a['id_apoderado'] ?>">Ficha</a>
                <?php if ($puede_gestionar_apo): ?>
                <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php?vista=apoderados&accion=editar_apoderado&id=<?= (int)$a['id_apoderado'] ?>">Editar</a>
                <?php if (!$a['cuenta_usuario']): ?>
                <form method="post" action="estudiantes.php" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="generar_cuenta_apoderado">
                    <input type="hidden" name="id" value="<?= (int)$a['id_apoderado'] ?>">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Generar cuenta</button>
                </form>
                <?php endif; ?>
                <form method="post" action="estudiantes.php" class="d-inline<?= (int)$a['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$a['estado'] === 1): ?> data-mensaje="¿Desactivar al apoderado <?= htmlspecialchars(nombreCompleto($a)) ?>? Podrás reactivarlo cuando lo necesites."<?php endif; ?>>
                    <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                    <input type="hidden" name="op" value="apoderado_estado">
                    <input type="hidden" name="id" value="<?= (int)$a['id_apoderado'] ?>">
                    <input type="hidden" name="estado" value="<?= (int)$a['estado'] === 1 ? 0 : 1 ?>">
                    <button class="btn btn-sm btn-<?= (int)$a['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$a['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($apoderados)): ?>
        <tr><td colspan="8" class="text-muted">Sin apoderados para este filtro.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>
<?php if ($total_paginas_apo > 1): ?>
<nav>
    <ul class="pagination">
        <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(1) ?>">Primera</a></li>
        <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(max(1, $pagina - 1)) ?>">Anterior</a></li>
        <?php foreach (paginasCompactas($pagina, $total_paginas_apo) as $p): ?>
        <?php if ($p === null): ?>
        <li class="page-item disabled"><span class="page-link">…</span></li>
        <?php else: ?>
        <li class="page-item<?= $p === $pagina ? ' active' : '' ?>"><a class="page-link" href="<?= $enlace_pagina($p) ?>"><?= $p ?></a></li>
        <?php endif; ?>
        <?php endforeach; ?>
        <li class="page-item<?= $pagina === $total_paginas_apo ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina(min($total_paginas_apo, $pagina + 1)) ?>">Siguiente</a></li>
        <li class="page-item<?= $pagina === $total_paginas_apo ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina($total_paginas_apo) ?>">Último</a></li>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
