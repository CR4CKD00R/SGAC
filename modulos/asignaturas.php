<?php
// asignaturas.php — Asignaturas y horarios de la institución.
// Un solo módulo con tres bloques: asignaturas por grado y
// año, horario semanal por sección (modelo SIAGIE) y, por
// docente, sus asignaturas y secciones asignadas. Al crear un
// horario se verifica que la asignatura sea del grado de la
// sección, que la hora de fin sea mayor que la de inicio y
// que no haya choques: ni el mismo docente ni la misma
// sección con otro horario que se solape el mismo día. El
// horario deja lista la estructura para que en la Fase 3 cada
// docente registre notas solo de sus asignaturas y secciones.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'asignaturas.ver');
$puede_gestionar_asig = tienePermiso($pdo, 'asignaturas.gestionar');
$puede_ver_horarios = tienePermiso($pdo, 'horarios.ver');
$puede_gestionar_hor = tienePermiso($pdo, 'horarios.gestionar');
[$rol_sesion] = rolSesion($pdo);

// Personal vinculado al usuario en sesión (para el docente
// que solo ve sus asignaturas, horarios y secciones).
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

// Días de clase, en el orden del horario semanal.
function diasSemana() {
    return ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
}

// Nombre completo de un personal.
function nombrePersonal($fila) {
    return trim(($fila['nombres'] ?? '') . ' ' . ($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? ''));
}

// ¿Es personal docente? La misma regla que el tutor de
// Estructura: personal activo sin ningún usuario de rol
// distinto de docente. El administrativo y Secretaría
// General quedan fuera.
function esDocente($pdo, $id_personal) {
    $stmt = $pdo->prepare("SELECT id_personal FROM tb_personal WHERE id_personal = ? AND estado = 1 AND NOT EXISTS (SELECT 1 FROM tb_usuario u WHERE u.id_personal = tb_personal.id_personal AND u.rol <> 'docente') LIMIT 1");
    $stmt->execute([(int)$id_personal]);
    return (bool)$stmt->fetch();
}

// ¿Existe un horario activo que se solape con este, para el
// mismo docente o para la misma sección, el mismo día?
// $campo es id_personal o id_seccion. Excluye el horario que
// se está editando. Dos horas se solapan cuando el inicio de
// una es anterior al fin de la otra, y viceversa.
function hayChoqueHorario($pdo, $campo, $id_campo, $dia, $hora_inicio, $hora_fin, $excluir_id = 0) {
    $stmt = $pdo->prepare("SELECT id_horario FROM tb_horario WHERE $campo = ? AND dia = ? AND estado = 1 AND hora_inicio < ? AND hora_fin > ? AND id_horario <> ? LIMIT 1");
    $stmt->execute([$id_campo, $dia, $hora_fin, $hora_inicio, $excluir_id]);
    return (bool)$stmt->fetch();
}

// ¿La asignatura tiene horarios o notas que impidan eliminarla?
function motivoNoEliminarAsignatura($pdo, $id_asignatura) {
    $revisiones = [
        ['SELECT COUNT(*) FROM tb_horario WHERE id_asignatura = ?', 'tiene horas en el horario'],
        ['SELECT COUNT(*) FROM tb_nota WHERE id_asignatura = ?', 'tiene notas registradas'],
    ];
    foreach ($revisiones as [$sql, $motivo]) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id_asignatura]);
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

// Datos del formulario de asignatura.
$form_asig = ['id_asignatura' => 0, 'codigo' => '', 'nombre' => '', 'id_grado' => 0, 'id_personal' => 0, 'aula' => '', 'id_anio' => 0, 'estado' => 1];
if ($accion === 'editar_asig' && $id > 0) {
    $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre, id_grado, id_personal, aula, id_anio, estado FROM tb_asignatura WHERE id_asignatura = ? LIMIT 1');
    $stmt->execute([$id]);
    $fila_asig = $stmt->fetch();
    if (!$fila_asig) {
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
    if ($rol_sesion === 'docente' && (int)($fila_asig['id_personal'] ?? 0) !== $id_personal_propio) {
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
    $form_asig = $fila_asig;
}

// Datos del formulario de horario.
$form_hor = ['id_horario' => 0, 'id_seccion' => 0, 'id_asignatura' => 0, 'id_personal' => 0, 'dia' => 'Lunes', 'hora_inicio' => '', 'hora_fin' => '', 'estado' => 1];
if ($accion === 'editar_hor' && $id > 0) {
    $stmt = $pdo->prepare('SELECT id_horario, id_seccion, id_asignatura, id_personal, dia, hora_inicio, hora_fin, estado FROM tb_horario WHERE id_horario = ? LIMIT 1');
    $stmt->execute([$id]);
    $fila_hor = $stmt->fetch();
    if (!$fila_hor) {
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
    if ($rol_sesion === 'docente' && (int)$fila_hor['id_personal'] !== $id_personal_propio) {
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
    $form_hor = $fila_hor;
    $form_hor['hora_inicio'] = substr((string)$fila_hor['hora_inicio'], 0, 5);
    $form_hor['hora_fin'] = substr((string)$fila_hor['hora_fin'], 0, 5);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesión no válida. Vuelve a intentarlo.';
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
    if (($_POST['op'] ?? '') === 'asig_guardar') {
        if (!$puede_gestionar_asig) {
            $_SESSION['error'] = 'No tienes permiso para gestionar asignaturas.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $form_asig['id_asignatura'] = (int)($_POST['id'] ?? 0);
        $form_asig['codigo'] = trim($_POST['codigo'] ?? '');
        $form_asig['nombre'] = trim($_POST['nombre'] ?? '');
        $form_asig['id_grado'] = (int)($_POST['id_grado'] ?? 0);
        $form_asig['id_personal'] = (int)($_POST['id_personal'] ?? 0);
        $form_asig['aula'] = trim($_POST['aula'] ?? '');
        $form_asig['id_anio'] = (int)($_POST['id_anio'] ?? 0);
        $form_asig['estado'] = isset($_POST['estado']) ? 1 : 0;
        $error_asig = '';
        // El grado y el año deben existir.
        $stmt = $pdo->prepare('SELECT id_grado FROM tb_grado WHERE id_grado = ? LIMIT 1');
        $stmt->execute([$form_asig['id_grado']]);
        if (!$stmt->fetch()) {
            $error_asig = 'El grado no existe.';
        }
        if ($error_asig === '') {
            $stmt = $pdo->prepare('SELECT id_anio FROM tb_anio_escolar WHERE id_anio = ? LIMIT 1');
            $stmt->execute([$form_asig['id_anio']]);
            if (!$stmt->fetch()) {
                $error_asig = 'El año escolar no existe.';
            }
        }
        // El responsable, si se elige, debe ser personal docente.
        if ($error_asig === '' && $form_asig['id_personal'] > 0) {
            if (!esDocente($pdo, $form_asig['id_personal'])) {
                $error_asig = 'El docente responsable debe ser personal docente.';
            }
        }
        if ($error_asig === '') {
            if ($form_asig['codigo'] === '') {
                $error_asig = 'El código de la asignatura es obligatorio.';
            } elseif (mb_strlen($form_asig['codigo']) > 20) {
                $error_asig = 'El código no puede pasar de 20 caracteres.';
            } elseif ($form_asig['nombre'] === '') {
                $error_asig = 'El nombre de la asignatura es obligatorio.';
            } elseif (mb_strlen($form_asig['nombre']) > 100) {
                $error_asig = 'El nombre no puede pasar de 100 caracteres.';
            } elseif (mb_strlen($form_asig['aula']) > 20) {
                $error_asig = 'El aula no puede pasar de 20 caracteres.';
            }
        }
        if ($error_asig === '') {
            // El código no se repite.
            $stmt = $pdo->prepare('SELECT id_asignatura FROM tb_asignatura WHERE codigo = ? AND id_asignatura <> ? LIMIT 1');
            $stmt->execute([$form_asig['codigo'], $form_asig['id_asignatura']]);
            if ($stmt->fetch()) {
                $error_asig = 'Ya existe una asignatura con ese código en la institución.';
            }
        }
        if ($error_asig !== '') {
            $error = $error_asig;
            $accion = $form_asig['id_asignatura'] === 0 ? 'nueva_asig' : 'editar_asig';
            $id = $form_asig['id_asignatura'];
        } else {
            try {
                $parametros = [$form_asig['codigo'], $form_asig['nombre'], $form_asig['id_grado'], $form_asig['id_personal'] > 0 ? $form_asig['id_personal'] : null, $form_asig['aula'] !== '' ? $form_asig['aula'] : null, $form_asig['id_anio'], $form_asig['estado']];
                if ($form_asig['id_asignatura'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_asignatura (codigo, nombre, id_grado, id_personal, aula, id_anio, estado) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Asignatura creada.';
                } else {
                    $parametros[] = $form_asig['id_asignatura'];
                    $stmt = $pdo->prepare('UPDATE tb_asignatura SET codigo = ?, nombre = ?, id_grado = ?, id_personal = ?, aula = ?, id_anio = ?, estado = ? WHERE id_asignatura = ?');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Asignatura actualizada.';
                }
                header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
                exit;
            } catch (PDOException $e) {
                $error = 'No se pudo guardar la asignatura.';
                $accion = $form_asig['id_asignatura'] === 0 ? 'nueva_asig' : 'editar_asig';
                $id = $form_asig['id_asignatura'];
            }
        }
    } elseif (($_POST['op'] ?? '') === 'asig_estado') {
        if (!$puede_gestionar_asig) {
            $_SESSION['error'] = 'No tienes permiso para gestionar asignaturas.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT codigo, nombre FROM tb_asignatura WHERE id_asignatura = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_asignatura SET estado = ? WHERE id_asignatura = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Asignatura activada.' : 'Asignatura desactivada.';
        }
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'asig_eliminar') {
        if (!$puede_gestionar_asig) {
            $_SESSION['error'] = 'No tienes permiso para gestionar asignaturas.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $id_eliminar = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT codigo, nombre FROM tb_asignatura WHERE id_asignatura = ? LIMIT 1');
        $stmt->execute([$id_eliminar]);
        $fila = $stmt->fetch();
        if ($fila) {
            $motivo = motivoNoEliminarAsignatura($pdo, $id_eliminar);
            if ($motivo !== '') {
                // Con horarios o notas no se elimina: se desactiva.
                $stmt = $pdo->prepare('UPDATE tb_asignatura SET estado = 0 WHERE id_asignatura = ?');
                $stmt->execute([$id_eliminar]);
                $_SESSION['mensaje'] = 'La asignatura ' . $motivo . ': no se eliminó, se desactivó.';
            } else {
                $stmt = $pdo->prepare('DELETE FROM tb_asignatura WHERE id_asignatura = ?');
                $stmt->execute([$id_eliminar]);
                $_SESSION['mensaje'] = 'Asignatura eliminada.';
            }
        }
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'hor_guardar') {
        if (!$puede_gestionar_hor) {
            $_SESSION['error'] = 'No tienes permiso para gestionar horarios.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $form_hor['id_horario'] = (int)($_POST['id'] ?? 0);
        $form_hor['id_seccion'] = (int)($_POST['id_seccion'] ?? 0);
        $form_hor['id_asignatura'] = (int)($_POST['id_asignatura'] ?? 0);
        $form_hor['id_personal'] = (int)($_POST['id_personal'] ?? 0);
        $form_hor['dia'] = $_POST['dia'] ?? '';
        $form_hor['hora_inicio'] = trim($_POST['hora_inicio'] ?? '');
        $form_hor['hora_fin'] = trim($_POST['hora_fin'] ?? '');
        $form_hor['estado'] = isset($_POST['estado']) ? 1 : 0;
        $error_hor = '';
        // La sección, la asignatura y el docente deben existir;
        // el docente debe estar activo.
        $stmt = $pdo->prepare('SELECT id_seccion, id_grado, turno FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
        $stmt->execute([$form_hor['id_seccion']]);
        $seccion_hor = $stmt->fetch();
        if (!$seccion_hor) {
            $error_hor = 'La sección no existe.';
        }
        $asig_hor = null;
        if ($error_hor === '') {
            $stmt = $pdo->prepare('SELECT id_asignatura, id_grado, nombre FROM tb_asignatura WHERE id_asignatura = ? LIMIT 1');
            $stmt->execute([$form_hor['id_asignatura']]);
            $asig_hor = $stmt->fetch();
            if (!$asig_hor) {
                $error_hor = 'La asignatura no existe.';
            }
        }
        // El docente debe ser personal docente y estar activo.
        if ($error_hor === '') {
            if (!esDocente($pdo, $form_hor['id_personal'])) {
                $error_hor = 'El docente debe ser personal docente.';
            }
        }
        // La asignatura debe ser del grado de la sección.
        if ($error_hor === '' && (int)$asig_hor['id_grado'] !== (int)$seccion_hor['id_grado']) {
            $error_hor = 'La asignatura no pertenece al grado de esa sección.';
        }
        if ($error_hor === '') {
            if (!in_array($form_hor['dia'], diasSemana(), true)) {
                $error_hor = 'El día debe ser de lunes a sábado.';
            } elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $form_hor['hora_inicio']) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $form_hor['hora_fin'])) {
                $error_hor = 'Las horas deben tener el formato HH:MM.';
            } elseif ($form_hor['hora_fin'] <= $form_hor['hora_inicio']) {
                $error_hor = 'La hora de fin debe ser mayor que la hora de inicio.';
            } else {
                // Las horas deben estar dentro del turno de la
                // sección: Mañana 08:00–13:00, Tarde 13:30–18:30.
                [$turno_ini, $turno_fin] = limitesTurno($seccion_hor['turno'] ?? '');
                if ($form_hor['hora_inicio'] < $turno_ini || $form_hor['hora_fin'] > $turno_fin) {
                    $error_hor = 'La hora está fuera del turno de la sección (' . turnoTexto($seccion_hor['turno'] ?? '') . ' ' . $turno_ini . '–' . $turno_fin . ').';
                }
            }
        }
        // Sin choques: ni el docente ni la sección se solapan
        // con otro horario activo el mismo día. El mismo curso
        // a la misma hora en otra sección con otro docente sí
        // está permitido: el choque es por persona y por aula.
        if ($error_hor === '') {
            if (hayChoqueHorario($pdo, 'id_personal', $form_hor['id_personal'], $form_hor['dia'], $form_hor['hora_inicio'], $form_hor['hora_fin'], $form_hor['id_horario'])) {
                $error_hor = 'El docente ya tiene clase a esa hora ese día.';
            } elseif (hayChoqueHorario($pdo, 'id_seccion', $form_hor['id_seccion'], $form_hor['dia'], $form_hor['hora_inicio'], $form_hor['hora_fin'], $form_hor['id_horario'])) {
                $error_hor = 'La sección ya tiene clase a esa hora ese día.';
            }
        }
        if ($error_hor !== '') {
            $error = $error_hor;
            $accion = $form_hor['id_horario'] === 0 ? 'nuevo_hor' : 'editar_hor';
            $id = $form_hor['id_horario'];
        } else {
            // Una hora desactivada no bloquea el hueco: la
            // clave única de la sección (id_seccion, día,
            // hora_inicio) no distingue activas de inactivas,
            // así que la fila inactiva que ocupa ese inicio
            // se quita antes de guardar. La guía ya muestra
            // ese hueco como Libre.
            $stmt = $pdo->prepare('DELETE FROM tb_horario WHERE id_seccion = ? AND dia = ? AND hora_inicio = ? AND estado = 0 AND id_horario <> ?');
            $stmt->execute([$form_hor['id_seccion'], $form_hor['dia'], $form_hor['hora_inicio'] . ':00', $form_hor['id_horario']]);
            try {
                $parametros = [$form_hor['id_seccion'], $form_hor['id_asignatura'], $form_hor['id_personal'], $form_hor['dia'], $form_hor['hora_inicio'] . ':00', $form_hor['hora_fin'] . ':00', $form_hor['estado']];
                if ($form_hor['id_horario'] === 0) {
                    $stmt = $pdo->prepare('INSERT INTO tb_horario (id_seccion, id_asignatura, id_personal, dia, hora_inicio, hora_fin, estado) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Horario creado.';
                } else {
                    $parametros[] = $form_hor['id_horario'];
                    $stmt = $pdo->prepare('UPDATE tb_horario SET id_seccion = ?, id_asignatura = ?, id_personal = ?, dia = ?, hora_inicio = ?, hora_fin = ?, estado = ? WHERE id_horario = ?');
                    $stmt->execute($parametros);
                    $_SESSION['mensaje'] = 'Horario actualizado.';
                }
                header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
                exit;
            } catch (PDOException $e) {
                $error = 'No se pudo guardar el horario: la sección ya tiene una hora a esa hora ese día.';
                $accion = $form_hor['id_horario'] === 0 ? 'nuevo_hor' : 'editar_hor';
                $id = $form_hor['id_horario'];
            }
        }
    } elseif (($_POST['op'] ?? '') === 'hor_estado') {
        if (!$puede_gestionar_hor) {
            $_SESSION['error'] = 'No tienes permiso para gestionar horarios.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $id_estado = (int)($_POST['id'] ?? 0);
        $nuevo_estado = (int)($_POST['estado'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('SELECT h.id_horario, a.nombre AS asignatura FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura WHERE h.id_horario = ? LIMIT 1');
        $stmt->execute([$id_estado]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('UPDATE tb_horario SET estado = ? WHERE id_horario = ?');
            $stmt->execute([$nuevo_estado, $id_estado]);
            $_SESSION['mensaje'] = $nuevo_estado === 1 ? 'Horario activado.' : 'Horario desactivado.';
        }
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    } elseif (($_POST['op'] ?? '') === 'hor_eliminar') {
        if (!$puede_gestionar_hor) {
            $_SESSION['error'] = 'No tienes permiso para gestionar horarios.';
            header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
            exit;
        }
        $id_eliminar = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT h.id_horario, a.nombre AS asignatura FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura WHERE h.id_horario = ? LIMIT 1');
        $stmt->execute([$id_eliminar]);
        $fila = $stmt->fetch();
        if ($fila) {
            $stmt = $pdo->prepare('DELETE FROM tb_horario WHERE id_horario = ?');
            $stmt->execute([$id_eliminar]);
            $_SESSION['mensaje'] = 'Horario eliminado.';
        }
        header('Location: ' . BASE_URL . 'modulos/asignaturas.php');
        exit;
    }
}

// Listas para los formularios.
$stmt = $pdo->query('SELECT g.id_grado, g.nombre, n.nombre AS nivel FROM tb_grado g JOIN tb_nivel n ON n.id_nivel = g.id_nivel ORDER BY n.nombre, g.nombre');
$grados = $stmt->fetchAll();

$stmt = $pdo->query('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC');
$anios = $stmt->fetchAll();
$anio_defecto = $anios[0]['id_anio'] ?? 0;

// Solo personal docente (la misma regla que el tutor):
// el personal administrativo no es responsable de
// asignaturas ni de horarios.
$stmt = $pdo->query("SELECT id_personal, nombres, ap_paterno, ap_materno FROM tb_personal WHERE estado = 1 AND NOT EXISTS (SELECT 1 FROM tb_usuario u WHERE u.id_personal = tb_personal.id_personal AND u.rol <> 'docente') ORDER BY ap_paterno, nombres");
$personal = $stmt->fetchAll();

// Secciones con su grado y nivel, para el horario y la vista semanal.
$stmt = $pdo->query('SELECT s.id_seccion, s.nombre, s.id_grado, s.turno, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.estado = 1 ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
$secciones = $stmt->fetchAll();

// Asignaturas activas, para el formulario de horario.
$stmt = $pdo->query('SELECT a.id_asignatura, a.codigo, a.nombre, g.nombre AS grado, n.nombre AS nivel FROM tb_asignatura a JOIN tb_grado g ON g.id_grado = a.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE a.estado = 1 ORDER BY n.nombre, g.nombre, a.nombre');
$asignaturas_form = $stmt->fetchAll();

// Lista de asignaturas con buscador, filtro por grado y paginación.
$por_pagina = 10;
$buscar = trim($_GET['buscar'] ?? '');
$filtro_grado = (int)($_GET['grado'] ?? 0);
$ver_inactivos_asig = isset($_GET['inactivos']);
$pagina = max(1, (int)($_GET['pagina'] ?? 1));

$condiciones = [];
$parametros = [];
if ($rol_sesion === 'docente') {
    $condiciones[] = 'a.id_personal = ?';
    $parametros[] = $id_personal_propio;
}
if (!$ver_inactivos_asig) {
    $condiciones[] = 'a.estado = 1';
}
if ($filtro_grado > 0) {
    $condiciones[] = 'a.id_grado = ?';
    $parametros[] = $filtro_grado;
}
if ($buscar !== '') {
    [$condicion_buscar, $parametros_buscar] = condicionBusquedaPalabras(['a.codigo', 'a.nombre'], $buscar);
    if ($condicion_buscar !== '') {
        $condiciones[] = $condicion_buscar;
        $parametros = array_merge($parametros, $parametros_buscar);
    }
}
$donde_asig = $condiciones !== [] ? 'WHERE ' . implode(' AND ', $condiciones) : '';
$joins_asig = 'FROM tb_asignatura a JOIN tb_grado g ON g.id_grado = a.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar an ON an.id_anio = a.id_anio LEFT JOIN tb_personal p ON p.id_personal = a.id_personal';

$stmt = $pdo->prepare("SELECT COUNT(*) $joins_asig $donde_asig");
$stmt->execute($parametros);
$total_asig = (int)$stmt->fetchColumn();
$total_paginas_asig = max(1, (int)ceil($total_asig / $por_pagina));
if ($pagina > $total_paginas_asig) {
    $pagina = $total_paginas_asig;
}
$inicio = ($pagina - 1) * $por_pagina;

$stmt = $pdo->prepare("SELECT a.id_asignatura, a.codigo, a.nombre, a.aula, a.estado, g.nombre AS grado, n.nombre AS nivel, an.anio, p.nombres, p.ap_paterno, p.ap_materno $joins_asig $donde_asig ORDER BY an.anio DESC, n.nombre, g.nombre, a.nombre LIMIT $por_pagina OFFSET $inicio");
$stmt->execute($parametros);
$asignaturas = $stmt->fetchAll();

$enlace_pagina_asig = function ($p) use ($buscar, $filtro_grado, $ver_inactivos_asig) {
    $q = ['pagina' => $p];
    if ($buscar !== '') {
        $q['buscar'] = $buscar;
    }
    if ($filtro_grado > 0) {
        $q['grado'] = $filtro_grado;
    }
    if ($ver_inactivos_asig) {
        $q['inactivos'] = 1;
    }
    return BASE_URL . 'modulos/asignaturas.php?' . http_build_query($q);
};

// Lista de horarios con filtro por sección y paginación.
$filtro_seccion = (int)($_GET['seccion'] ?? 0);
$ver_inactivos_hor = isset($_GET['inactivos_hor']);
$pagina_hor = max(1, (int)($_GET['pagina_hor'] ?? 1));
$condiciones_hor = [];
$parametros_hor = [];
if ($rol_sesion === 'docente') {
    $condiciones_hor[] = 'h.id_personal = ?';
    $parametros_hor[] = $id_personal_propio;
}
if (!$ver_inactivos_hor) {
    $condiciones_hor[] = 'h.estado = 1';
}
if ($filtro_seccion > 0) {
    $condiciones_hor[] = 'h.id_seccion = ?';
    $parametros_hor[] = $filtro_seccion;
}
$donde_hor = $condiciones_hor !== [] ? 'WHERE ' . implode(' AND ', $condiciones_hor) : '';
$joins_hor = 'FROM tb_horario h JOIN tb_seccion s ON s.id_seccion = h.id_seccion JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_personal p ON p.id_personal = h.id_personal JOIN tb_grado g ON g.id_grado = s.id_grado';

$horarios = [];
$total_paginas_hor = 1;
if ($puede_ver_horarios) {
    $stmt = $pdo->prepare("SELECT COUNT(*) $joins_hor $donde_hor");
    $stmt->execute($parametros_hor);
    $total_hor = (int)$stmt->fetchColumn();
    $total_paginas_hor = max(1, (int)ceil($total_hor / $por_pagina));
    if ($pagina_hor > $total_paginas_hor) {
        $pagina_hor = $total_paginas_hor;
    }
    $inicio_hor = ($pagina_hor - 1) * $por_pagina;
    $stmt = $pdo->prepare("SELECT h.id_horario, h.dia, h.hora_inicio, h.hora_fin, h.estado, s.nombre AS seccion, g.nombre AS grado, a.codigo, a.nombre AS asignatura, p.nombres, p.ap_paterno, p.ap_materno $joins_hor $donde_hor ORDER BY h.dia, h.hora_inicio LIMIT $por_pagina OFFSET $inicio_hor");
    $stmt->execute($parametros_hor);
    $horarios = $stmt->fetchAll();
}

$enlace_pagina_hor = function ($p) use ($filtro_seccion, $ver_inactivos_hor) {
    $q = ['pagina_hor' => $p];
    if ($filtro_seccion > 0) {
        $q['seccion'] = $filtro_seccion;
    }
    if ($ver_inactivos_hor) {
        $q['inactivos_hor'] = 1;
    }
    return BASE_URL . 'modulos/asignaturas.php?' . http_build_query($q);
};

// Guía de horarios: parrilla semanal por docente o por
// sección, con las horas reales del turno. El docente solo
// ve su propia guía y las secciones donde enseña.
$dias_guia = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];
$guia_vista = $_GET['guia_vista'] ?? 'docente';
if (!in_array($guia_vista, ['docente', 'seccion'], true)) {
    $guia_vista = 'docente';
}
if ($rol_sesion === 'docente') {
    $guia_vista = 'docente';
}
$guia_turno = $_GET['guia_turno'] ?? 'Manana';
if (!in_array($guia_turno, ['Manana', 'Tarde'], true)) {
    $guia_turno = 'Manana';
}
$guia_docente = (int)($_GET['guia_docente'] ?? 0);
$guia_seccion = (int)($_GET['guia_seccion'] ?? 0);

// Secciones donde enseña el docente en sesión.
$secciones_docente_propio = [];
if ($rol_sesion === 'docente' && $id_personal_propio > 0) {
    $stmt = $pdo->prepare('SELECT DISTINCT id_seccion FROM tb_horario WHERE id_personal = ? AND estado = 1');
    $stmt->execute([$id_personal_propio]);
    $secciones_docente_propio = array_map('intval', array_column($stmt->fetchAll(), 'id_seccion'));
}

// Docente por defecto: el primero con horas en el horario.
if ($guia_docente <= 0) {
    $stmt = $pdo->query('SELECT DISTINCT h.id_personal FROM tb_horario h JOIN tb_personal p ON p.id_personal = h.id_personal WHERE h.estado = 1 AND p.estado = 1 ORDER BY p.ap_paterno, p.nombres LIMIT 1');
    $fila_def = $stmt->fetch();
    $guia_docente = (int)($fila_def['id_personal'] ?? 0);
}
if ($rol_sesion === 'docente') {
    $guia_docente = $id_personal_propio;
}
if ($guia_docente > 0 && !esDocente($pdo, $guia_docente)) {
    $guia_docente = 0;
}
// Sin turno explícito, se muestra el turno en que enseña
// ese docente (mañana si tiene alguna hora de mañana).
if (!isset($_GET['guia_turno']) && $guia_docente > 0) {
    $stmt = $pdo->prepare('SELECT MIN(hora_inicio) FROM tb_horario WHERE id_personal = ? AND estado = 1');
    $stmt->execute([$guia_docente]);
    $min_hora = $stmt->fetchColumn();
    $guia_turno = ($min_hora !== false && $min_hora !== null && substr((string)$min_hora, 0, 5) >= '13:00') ? 'Tarde' : 'Manana';
}

// Sección por defecto: la primera con horas en el horario.
if ($guia_seccion <= 0) {
    $stmt = $pdo->query('SELECT DISTINCT h.id_seccion FROM tb_horario h JOIN tb_seccion s ON s.id_seccion = h.id_seccion WHERE h.estado = 1 AND s.estado = 1 ORDER BY s.id_seccion LIMIT 1');
    $fila_def = $stmt->fetch();
    $guia_seccion = (int)($fila_def['id_seccion'] ?? 0);
}
if ($rol_sesion === 'docente' && !in_array($guia_seccion, $secciones_docente_propio, true)) {
    $guia_seccion = $secciones_docente_propio[0] ?? 0;
}

// Celdas de una parrilla a partir de sus filas y de los
// bloques del turno: solo entran las horas del turno.
function celdasParrilla($filas, $bloques, $dias) {
    $celdas = [];
    $cursos = [];
    foreach ($filas as $f) {
        $inicio = substr((string)$f['hora_inicio'], 0, 5);
        $fin = substr((string)$f['hora_fin'], 0, 5);
        $en_turno = false;
        foreach ($bloques as [$bi, $bf]) {
            if ($inicio === $bi && $fin === $bf) {
                $en_turno = true;
                break;
            }
        }
        if (!$en_turno || !in_array($f['dia'], $dias, true)) {
            continue;
        }
        $celdas[$f['dia']][$inicio] = $f;
        $cursos[$f['asignatura']] = claseColorCurso($f['asignatura']);
    }
    ksort($cursos);
    return [$celdas, $cursos];
}

// Imprime la parrilla semanal de la guía: horas en las
// filas, días en las columnas, color por curso y fila de
// recreo tras el segundo bloque. En la vista por docente la
// celda dice el curso y la sección; en la vista por sección,
// el curso y el docente.
function imprimirParrillaGuia($dias, $bloques, $celdas, $cursos, $turno, $vista) {
    echo '<div class="tabla-scroll"><table class="parrilla-horario"><thead><tr><th>HORA</th>';
    foreach ($dias as $d) {
        echo '<th>' . $d . '</th>';
    }
    echo '</tr></thead><tbody>';
    $num_bloque = 0;
    foreach ($bloques as [$bi, $bf]) {
        $num_bloque++;
        echo '<tr><td class="hora">' . $num_bloque . 'ª<br>' . $bi . '–' . $bf . '</td>';
        foreach ($dias as $d) {
            $celda = $celdas[$d][$bi] ?? null;
            if ($celda === null) {
                echo '<td class="libre">Libre</td>';
            } else {
                echo '<td class="' . htmlspecialchars(claseColorCurso($celda['asignatura'])) . '">';
                echo '<strong>' . htmlspecialchars(mb_strtoupper($celda['asignatura'], 'UTF-8')) . '</strong><br>';
                if ($vista === 'docente') {
                    echo '<span>' . htmlspecialchars($celda['grado'] . ' ' . $celda['seccion']) . '</span>';
                } else {
                    echo '<span>Prof. ' . htmlspecialchars(trim($celda['nombres'] . ' ' . mb_substr($celda['ap_paterno'] ?? '', 0, 1, 'UTF-8') . '.')) . '</span>';
                }
                echo '</td>';
            }
        }
        echo '</tr>';
        if ($num_bloque === 2) {
            echo '<tr class="recreo"><td colspan="6">' . htmlspecialchars(recreoTurno($turno)) . '</td></tr>';
        }
    }
    echo '</tbody></table></div>';
    if (!empty($cursos)) {
        echo '<div class="leyenda">';
        foreach ($cursos as $nombre_curso => $clase_curso) {
            echo '<span><i class="muestra ' . htmlspecialchars($clase_curso) . '"></i>' . htmlspecialchars($nombre_curso) . '</span>';
        }
        echo '<span class="leyenda-nota">Cada color es un curso. La celda vacía dice Libre.</span></div>';
    }
}

// Las dos vistas de la guía se calculan siempre, cada una
// con sus datos: al cambiar de pestaña la parrilla ya está
// lista y no hace falta otro clic. Antes solo se calculaba
// la vista de la URL y la otra pestaña mostraba la misma
// parrilla.
$filas_guia_docente = [];
$turno_guia_docente = $guia_turno;
if ($puede_ver_horarios && $guia_docente > 0) {
    $stmt = $pdo->prepare('SELECT h.dia, h.hora_inicio, h.hora_fin, a.id_asignatura, a.nombre AS asignatura, s.nombre AS seccion, g.nombre AS grado FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_seccion s ON s.id_seccion = h.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado WHERE h.id_personal = ? AND h.estado = 1 ORDER BY h.hora_inicio');
    $stmt->execute([$guia_docente]);
    $filas_guia_docente = $stmt->fetchAll();
}
$bloques_guia_docente = bloquesTurno($turno_guia_docente);
[$celdas_guia_docente, $cursos_guia_docente] = celdasParrilla($filas_guia_docente, $bloques_guia_docente, $dias_guia);

$filas_guia_seccion = [];
$turno_guia_seccion = $guia_turno;
$seccion_guia = null;
if ($puede_ver_horarios && $guia_seccion > 0) {
    if ($rol_sesion !== 'docente' || in_array($guia_seccion, $secciones_docente_propio, true)) {
        $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre AS seccion, s.turno, g.nombre AS grado, n.nombre AS nivel FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE s.id_seccion = ? LIMIT 1');
        $stmt->execute([$guia_seccion]);
        $seccion_guia = $stmt->fetch();
        if ($seccion_guia) {
            $turno_guia_seccion = turnoTexto($seccion_guia['turno'] ?? '');
            $stmt = $pdo->prepare('SELECT h.dia, h.hora_inicio, h.hora_fin, a.id_asignatura, a.nombre AS asignatura, p.nombres, p.ap_paterno FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_personal p ON p.id_personal = h.id_personal WHERE h.id_seccion = ? AND h.estado = 1 ORDER BY h.hora_inicio');
            $stmt->execute([$guia_seccion]);
            $filas_guia_seccion = $stmt->fetchAll();
        }
    }
}
$bloques_guia_seccion = bloquesTurno($turno_guia_seccion);
[$celdas_guia_seccion, $cursos_guia_seccion] = celdasParrilla($filas_guia_seccion, $bloques_guia_seccion, $dias_guia);

// Docentes del día: quiénes tienen clase ese día, sus
// horas y si están ocupados en el primer bloque.
$dia_hoy_num = (int)date('N');
$dia_por_defecto = ($dia_hoy_num >= 1 && $dia_hoy_num <= 5) ? $dias_guia[$dia_hoy_num - 1] : 'Lunes';
$dia_docentes = $_GET['dia_docentes'] ?? $dia_por_defecto;
if (!in_array($dia_docentes, $dias_guia, true)) {
    $dia_docentes = $dia_por_defecto;
}
$docentes_dia = [];
if ($puede_ver_horarios) {
    $stmt = $pdo->prepare('SELECT h.id_personal, h.hora_inicio, h.hora_fin, a.nombre AS asignatura, p.nombres, p.ap_paterno, p.ap_materno FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_personal p ON p.id_personal = h.id_personal WHERE h.dia = ? AND h.estado = 1 ORDER BY p.ap_paterno, p.nombres, h.hora_inicio');
    $stmt->execute([$dia_docentes]);
    foreach ($stmt->fetchAll() as $r) {
        $id_doc = (int)$r['id_personal'];
        if ($rol_sesion === 'docente' && $id_doc !== $id_personal_propio) {
            continue;
        }
        if (!isset($docentes_dia[$id_doc])) {
            $docentes_dia[$id_doc] = ['docente' => $r, 'filas' => []];
        }
        $docentes_dia[$id_doc]['filas'][] = $r;
    }
    foreach ($docentes_dia as $id_doc => &$dd) {
        $cursos = [];
        $bloques = [];
        foreach ($dd['filas'] as $r) {
            $cursos[$r['asignatura']] = true;
            $bloques[] = [substr((string)$r['hora_inicio'], 0, 5), substr((string)$r['hora_fin'], 0, 5)];
        }
        sort($bloques);
        $rangos = [];
        foreach ($bloques as [$bi, $bf]) {
            if (!empty($rangos) && end($rangos)[1] === $bi) {
                $rangos[count($rangos) - 1][1] = $bf;
            } else {
                $rangos[] = [$bi, $bf];
            }
        }
        $horas = 0;
        foreach ($bloques as [$bi, $bf]) {
            $horas += (strtotime($bf) - strtotime($bi)) / 3600;
        }
        $manana = false;
        foreach ($bloques as [$bi, $bf]) {
            if ($bi < '13:00') {
                $manana = true;
                break;
            }
        }
        $ref = $manana ? ['08:00', '09:00'] : ['13:30', '14:30'];
        $ocupado_ref = false;
        foreach ($bloques as [$bi, $bf]) {
            if ($bi < $ref[1] && $bf > $ref[0]) {
                $ocupado_ref = true;
                break;
            }
        }
        $dd['cursos'] = array_keys($cursos);
        $dd['rangos'] = $rangos;
        $dd['horas'] = $horas;
        $dd['ref'] = $ref;
        $dd['ocupado_ref'] = $ocupado_ref;
        $dd['turno'] = $manana ? 'Manana' : 'Tarde';
    }
    unset($dd);
}

// Ocupación de cada docente, para colorear el desplegable
// del formulario de horario sin consultas nuevas.
$ocupacion_docentes = [];
if ($puede_gestionar_hor) {
    $stmt = $pdo->query('SELECT h.id_horario, h.id_personal, h.dia, h.hora_inicio, h.hora_fin, a.nombre AS asignatura, s.nombre AS seccion, g.nombre AS grado FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_seccion s ON s.id_seccion = h.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado WHERE h.estado = 1 ORDER BY h.dia, h.hora_inicio');
    foreach ($stmt->fetchAll() as $o) {
        if ((int)$form_hor['id_horario'] > 0 && (int)$o['id_horario'] === (int)$form_hor['id_horario']) {
            continue;
        }
        $ocupacion_docentes[(int)$o['id_personal']][] = ['dia' => $o['dia'], 'inicio' => substr((string)$o['hora_inicio'], 0, 5), 'fin' => substr((string)$o['hora_fin'], 0, 5), 'curso' => $o['asignatura'], 'seccion' => $o['grado'] . ' ' . $o['seccion']];
    }
}

// Por docente: sus asignaturas como responsable y sus
// secciones asignadas en el horario. Base de la Fase 3: cada
// docente solo registra notas de estas asignaturas y secciones.
$por_docente = [];
$stmt = $pdo->query("SELECT p.id_personal, p.nombres, p.ap_paterno, p.ap_materno FROM tb_personal p WHERE p.estado = 1 AND NOT EXISTS (SELECT 1 FROM tb_usuario u WHERE u.id_personal = p.id_personal AND u.rol <> 'docente') ORDER BY p.ap_paterno, p.nombres");
$docentes_activos = $stmt->fetchAll();
foreach ($docentes_activos as $doc) {
    $id_doc = (int)$doc['id_personal'];
    if ($rol_sesion === 'docente' && $id_doc !== $id_personal_propio) {
        continue;
    }
    $stmt = $pdo->prepare('SELECT a.codigo, a.nombre, g.nombre AS grado FROM tb_asignatura a JOIN tb_grado g ON g.id_grado = a.id_grado WHERE a.id_personal = ? AND a.estado = 1 ORDER BY g.nombre, a.nombre');
    $stmt->execute([$id_doc]);
    $asigs_doc = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT DISTINCT s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel FROM tb_horario h JOIN tb_seccion s ON s.id_seccion = h.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE h.id_personal = ? AND h.estado = 1 ORDER BY n.nombre, g.nombre, s.nombre');
    $stmt->execute([$id_doc]);
    $secs_doc = $stmt->fetchAll();
    if (!empty($asigs_doc) || !empty($secs_doc)) {
        $por_docente[] = ['docente' => $doc, 'asignaturas' => $asigs_doc, 'secciones' => $secs_doc];
    }
}

$titulo_pagina = 'Asignaturas y Horarios';
$menu_activo = 'asignaturas';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<h1>Asignaturas y Horarios</h1>
<p class="text-muted">Asignaturas por grado y año, con su docente responsable, y el horario semanal por sección. El horario define qué asignaturas y secciones tiene cada docente.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Asignaturas</h2>
        <?php if ($accion === 'nueva_asig' || $accion === 'editar_asig'): ?>
        <form method="post" action="asignaturas.php" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="asig_guardar">
            <input type="hidden" name="id" value="<?= (int)$form_asig['id_asignatura'] ?>">
            <div class="col-md-2">
                <label class="form-label" for="codigo">Código</label>
                <input class="form-control" type="text" id="codigo" name="codigo" value="<?= htmlspecialchars($form_asig['codigo']) ?>" required maxlength="20" placeholder="MAT-1">
                <div class="form-text">Único.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="nombre_asig">Nombre</label>
                <input class="form-control" type="text" id="nombre_asig" name="nombre" value="<?= htmlspecialchars($form_asig['nombre']) ?>" required maxlength="100" placeholder="Matemática">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="id_grado_asig">Grado</label>
                <select class="form-select" id="id_grado_asig" name="id_grado" required>
                    <option value="">Elige un grado</option>
                    <?php foreach ($grados as $g): ?>
                    <option value="<?= (int)$g['id_grado'] ?>"<?= (int)$form_asig['id_grado'] === (int)$g['id_grado'] ? ' selected' : '' ?>><?= htmlspecialchars($g['nivel'] . ' - ' . $g['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="id_anio_asig">Año escolar</label>
                <select class="form-select" id="id_anio_asig" name="id_anio" required>
                    <option value="">Elige un año</option>
                    <?php foreach ($anios as $a): ?>
                    <option value="<?= (int)$a['id_anio'] ?>"<?= (int)$form_asig['id_anio'] === (int)$a['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="id_personal_asig">Docente responsable (opcional)</label>
                <select class="form-select" id="id_personal_asig" name="id_personal">
                    <option value="0">Sin responsable</option>
                    <?php foreach ($personal as $per): ?>
                    <option value="<?= (int)$per['id_personal'] ?>"<?= (int)$form_asig['id_personal'] === (int)$per['id_personal'] ? ' selected' : '' ?>><?= htmlspecialchars(nombrePersonal($per)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="aula_asig">Aula</label>
                <input class="form-control" type="text" id="aula_asig" name="aula" value="<?= htmlspecialchars($form_asig['aula'] ?? '') ?>" maxlength="20">
            </div>
            <div class="col-md-2 form-check d-flex align-items-end">
                <div>
                    <input class="form-check-input" type="checkbox" id="estado_asig" name="estado" value="1"<?= (int)$form_asig['estado'] === 1 ? ' checked' : '' ?>>
                    <label class="form-check-label" for="estado_asig">Activa</label>
                </div>
            </div>
            <div class="col-md-12">
                <button class="btn btn-primary" type="submit">Guardar</button>
                <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/asignaturas.php">Cancelar</a>
            </div>
        </form>
        <?php elseif ($puede_gestionar_asig): ?>
        <div class="mb-3">
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/asignaturas.php?accion=nueva_asig">+ Nueva asignatura</a>
        </div>
        <?php endif; ?>
        <form method="get" action="asignaturas.php" class="row g-2 mb-3">
            <div class="col-md-4">
                <input class="form-control" type="search" name="buscar" placeholder="Buscar por código o nombre..." value="<?= htmlspecialchars($buscar) ?>">
            </div>
            <div class="col-md-3">
                <select class="form-select" name="grado">
                    <option value="0">Grado: Todos</option>
                    <?php foreach ($grados as $g): ?>
                    <option value="<?= (int)$g['id_grado'] ?>"<?= $filtro_grado === (int)$g['id_grado'] ? ' selected' : '' ?>><?= htmlspecialchars($g['nivel'] . ' - ' . $g['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 form-check">
                <input class="form-check-input" type="checkbox" id="inactivos" name="inactivos" value="1"<?= $ver_inactivos_asig ? ' checked' : '' ?>>
                <label class="form-check-label" for="inactivos">Ver inactivas</label>
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary" type="submit">Buscar</button>
            </div>
        </form>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Código</th><th>Asignatura</th><th>Grado</th><th>Año</th><th>Docente responsable</th><th>Aula</th><th>Estado</th><?php if ($puede_gestionar_asig): ?><th>Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($asignaturas as $a): ?>
                <tr>
                    <td><?= htmlspecialchars($a['codigo']) ?></td>
                    <td><?= htmlspecialchars($a['nombre']) ?></td>
                    <td><?= htmlspecialchars($a['nivel'] . ' - ' . $a['grado']) ?></td>
                    <td><?= (int)$a['anio'] ?></td>
                    <td><?= htmlspecialchars(nombrePersonal($a)) ?></td>
                    <td><?= htmlspecialchars(aulaTexto($a['aula'] ?? '')) ?></td>
                    <td><?= (int)$a['estado'] === 1 ? '<span class="badge bg-success">ACTIVA</span>' : '<span class="badge bg-secondary">INACTIVA</span>' ?></td>
                    <?php if ($puede_gestionar_asig): ?>
                    <td>
                        <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/asignaturas.php?accion=editar_asig&id=<?= (int)$a['id_asignatura'] ?>">Editar</a>
                        <form method="post" action="asignaturas.php" class="d-inline<?= (int)$a['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$a['estado'] === 1): ?> data-mensaje="¿Desactivar la asignatura <?= htmlspecialchars($a['nombre']) ?>? Podrás reactivarla cuando lo necesites."<?php endif; ?>>
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="asig_estado">
                            <input type="hidden" name="id" value="<?= (int)$a['id_asignatura'] ?>">
                            <input type="hidden" name="estado" value="<?= (int)$a['estado'] === 1 ? 0 : 1 ?>">
                            <button class="btn btn-sm btn-<?= (int)$a['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$a['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                        </form>
                        <form method="post" action="asignaturas.php" class="d-inline form-confirmar" data-mensaje="¿Eliminar la asignatura <?= htmlspecialchars($a['nombre']) ?>? Si tiene horas o notas, se desactivará en vez de eliminarse.">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="asig_eliminar">
                            <input type="hidden" name="id" value="<?= (int)$a['id_asignatura'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Eliminar</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($asignaturas)): ?>
                <tr><td colspan="8" class="text-muted">Sin asignaturas para este filtro.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if ($total_paginas_asig > 1): ?>
        <nav>
            <ul class="pagination">
                <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_asig(1) ?>">Primera</a></li>
                <li class="page-item<?= $pagina === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_asig(max(1, $pagina - 1)) ?>">Anterior</a></li>
                <?php foreach (paginasCompactas($pagina, $total_paginas_asig) as $p): ?>
                <?php if ($p === null): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
                <?php else: ?>
                <li class="page-item<?= $p === $pagina ? ' active' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_asig($p) ?>"><?= $p ?></a></li>
                <?php endif; ?>
                <?php endforeach; ?>
                <li class="page-item<?= $pagina === $total_paginas_asig ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_asig(min($total_paginas_asig, $pagina + 1)) ?>">Siguiente</a></li>
                <li class="page-item<?= $pagina === $total_paginas_asig ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_asig($total_paginas_asig) ?>">Último</a></li>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
</div>

<?php if ($puede_ver_horarios): ?>
<div class="card mb-4" id="guia-horarios">
    <div class="card-body">
        <h2 class="h5">Guía de horarios</h2>
        <p class="text-muted">Antes de crear un horario, mira aquí quién está ocupado y dónde. Cada color es un curso; la celda vacía dice Libre.</p>
        <div class="guia-tabs">
            <button type="button" class="guia-tab<?= $guia_vista === 'docente' ? ' activo' : '' ?>" data-vista="docente">Por docente</button>
            <button type="button" class="guia-tab<?= $guia_vista === 'seccion' ? ' activo' : '' ?>" data-vista="seccion">Por sección</button>
        </div>

        <div id="guia-panel-docente"<?= $guia_vista === 'docente' ? '' : ' hidden' ?>>
            <form method="get" action="asignaturas.php" class="row g-2 mb-3 filtro-auto">
                <input type="hidden" name="guia_vista" value="docente">
                <div class="col-md-5">
                    <label class="form-label" for="guia_docente">Docente</label>
                    <select class="form-select" id="guia_docente" name="guia_docente">
                        <?php foreach ($personal as $per): ?>
                        <option value="<?= (int)$per['id_personal'] ?>"<?= $guia_docente === (int)$per['id_personal'] ? ' selected' : '' ?>><?= htmlspecialchars(nombrePersonal($per)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="guia_turno">Turno</label>
                    <select class="form-select" id="guia_turno" name="guia_turno">
                        <option value="Manana"<?= $guia_turno === 'Manana' ? ' selected' : '' ?>>Mañana · 08:00 – 13:00</option>
                        <option value="Tarde"<?= $guia_turno === 'Tarde' ? ' selected' : '' ?>>Tarde · 13:30 – 18:30</option>
                    </select>
                </div>
            </form>
            <?php if ($guia_docente <= 0): ?>
            <p class="text-muted">Aún no hay docentes con horas en el horario.</p>
            <?php else: ?>
            <?php imprimirParrillaGuia($dias_guia, $bloques_guia_docente, $celdas_guia_docente, $cursos_guia_docente, $turno_guia_docente, 'docente'); ?>
            <?php endif; ?>
        </div>

        <div id="guia-panel-seccion"<?= $guia_vista === 'seccion' ? '' : ' hidden' ?>>
            <form method="get" action="asignaturas.php" class="row g-2 mb-3 filtro-auto">
                <input type="hidden" name="guia_vista" value="seccion">
                <div class="col-md-5">
                    <label class="form-label" for="guia_seccion">Sección</label>
                    <select class="form-select" id="guia_seccion" name="guia_seccion">
                        <?php foreach ($secciones as $s): ?>
                        <?php if ($rol_sesion === 'docente' && !in_array((int)$s['id_seccion'], $secciones_docente_propio, true)) { continue; } ?>
                        <option value="<?= (int)$s['id_seccion'] ?>"<?= $guia_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($seccion_guia !== null): ?>
                <div class="col-md-4 d-flex align-items-end"><p class="text-muted mb-2">Turno <?= htmlspecialchars(turnoTexto($seccion_guia['turno'] ?? '')) ?> · <?= htmlspecialchars(implode(' – ', limitesTurno($seccion_guia['turno'] ?? ''))) ?></p></div>
                <?php endif; ?>
            </form>
            <?php if ($seccion_guia === null): ?>
            <p class="text-muted">Elige una sección para ver su semana.</p>
            <?php else: ?>
            <?php imprimirParrillaGuia($dias_guia, $bloques_guia_seccion, $celdas_guia_seccion, $cursos_guia_seccion, $turno_guia_seccion, 'seccion'); ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Docentes del día — <?= htmlspecialchars($dia_docentes) ?></h2>
        <p class="text-muted">Quiénes tienen clase hoy y a qué hora. El botón abre su parrilla completa de la semana.</p>
        <form method="get" action="asignaturas.php" class="row g-2 mb-3 filtro-auto">
            <input type="hidden" name="guia_vista" value="<?= htmlspecialchars($guia_vista) ?>">
            <input type="hidden" name="guia_docente" value="<?= $guia_docente ?>">
            <input type="hidden" name="guia_turno" value="<?= htmlspecialchars($guia_turno) ?>">
            <input type="hidden" name="guia_seccion" value="<?= $guia_seccion ?>">
            <div class="col-md-3">
                <label class="form-label" for="dia_docentes">Día</label>
                <select class="form-select" id="dia_docentes" name="dia_docentes">
                    <?php foreach ($dias_guia as $d): ?>
                    <option value="<?= $d ?>"<?= $dia_docentes === $d ? ' selected' : '' ?>><?= $d ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
        <?php if (empty($docentes_dia)): ?>
        <p class="text-muted">Ningún docente tiene clase el <?= htmlspecialchars($dia_docentes) ?>.</p>
        <?php else: ?>
        <?php foreach ($docentes_dia as $id_doc => $dd): ?>
        <div class="doc-dia">
            <div class="doc-avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($dd['docente']['nombres'], 0, 1, 'UTF-8') . mb_substr($dd['docente']['ap_paterno'] ?? '', 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
            <div>
                <div class="nombre"><?= htmlspecialchars(nombrePersonal($dd['docente'])) ?></div>
                <div class="meta"><?= htmlspecialchars(implode(', ', $dd['cursos'])) ?> · <?= ((float)$dd['horas'] == (int)$dd['horas'] ? (int)$dd['horas'] : $dd['horas']) ?> h hoy · <?= htmlspecialchars(implode(', ', array_map(function ($r) { return $r[0] . '–' . $r[1]; }, $dd['rangos']))) ?></div>
            </div>
            <div class="espacio"></div>
            <span class="pildora <?= $dd['ocupado_ref'] ? 'roja' : 'verde' ?>"><?= $dd['ocupado_ref'] ? 'Ocupado' : 'Libre' ?> <?= htmlspecialchars($dd['ref'][0] . '–' . $dd['ref'][1]) ?></span>
            <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>modulos/asignaturas.php?guia_vista=docente&guia_docente=<?= $id_doc ?>&guia_turno=<?= $dd['turno'] ?>#guia-horarios">Ver horario</a>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Horarios</h2>
        <?php if ($accion === 'nuevo_hor' || $accion === 'editar_hor'): ?>
        <form method="post" action="asignaturas.php" class="row g-2 mb-3" id="form-horario">
            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
            <input type="hidden" name="op" value="hor_guardar">
            <input type="hidden" name="id" value="<?= (int)$form_hor['id_horario'] ?>">
            <div class="col-md-3">
                <label class="form-label" for="id_seccion_hor">Sección</label>
                <select class="form-select" id="id_seccion_hor" name="id_seccion" required>
                    <option value="">Elige una sección</option>
                    <?php foreach ($secciones as $s): ?>
                    <option value="<?= (int)$s['id_seccion'] ?>" data-turno="<?= htmlspecialchars($s['turno'] ?? '') ?>"<?= (int)$form_hor['id_seccion'] === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Las horas van dentro del turno de la sección.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="id_asignatura_hor">Asignatura</label>
                <select class="form-select" id="id_asignatura_hor" name="id_asignatura" required>
                    <option value="">Elige una asignatura</option>
                    <?php foreach ($asignaturas_form as $af): ?>
                    <option value="<?= (int)$af['id_asignatura'] ?>"<?= (int)$form_hor['id_asignatura'] === (int)$af['id_asignatura'] ? ' selected' : '' ?>><?= htmlspecialchars($af['codigo'] . ' - ' . $af['nombre'] . ' (' . $af['nivel'] . ' - ' . $af['grado'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Solo valen las asignaturas del grado de la sección.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="id_personal_hor" id="etiqueta-docente-hor">Docente</label>
                <select class="form-select" id="id_personal_hor" name="id_personal" required>
                    <option value="">Elige un docente</option>
                    <?php foreach ($personal as $per): ?>
                    <option value="<?= (int)$per['id_personal'] ?>" data-nombre="<?= htmlspecialchars(nombrePersonal($per)) ?>" data-ocupado="<?= htmlspecialchars(json_encode($ocupacion_docentes[(int)$per['id_personal']] ?? [], JSON_UNESCAPED_UNICODE)) ?>"<?= (int)$form_hor['id_personal'] === (int)$per['id_personal'] ? ' selected' : '' ?>><?= htmlspecialchars(nombrePersonal($per)) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">En rojo, el docente ocupado ese día a esa hora; en verde, el libre. Elige primero el día y las horas.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="dia">Día</label>
                <select class="form-select" id="dia" name="dia" required>
                    <?php foreach (diasSemana() as $d): ?>
                    <option value="<?= $d ?>"<?= $form_hor['dia'] === $d ? ' selected' : '' ?>><?= $d ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="hora_inicio">Hora de inicio</label>
                <input class="form-control" type="time" id="hora_inicio" name="hora_inicio" value="<?= htmlspecialchars($form_hor['hora_inicio']) ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="hora_fin">Hora de fin</label>
                <input class="form-control" type="time" id="hora_fin" name="hora_fin" value="<?= htmlspecialchars($form_hor['hora_fin']) ?>" required>
            </div>
            <div class="col-md-2 form-check d-flex align-items-end">
                <div>
                    <input class="form-check-input" type="checkbox" id="estado_hor" name="estado" value="1"<?= (int)$form_hor['estado'] === 1 ? ' checked' : '' ?>>
                    <label class="form-check-label" for="estado_hor">Activo</label>
                </div>
            </div>
            <div class="col-md-12">
                <button class="btn btn-primary" type="submit">Guardar</button>
                <a class="btn btn-secondary" href="<?= BASE_URL ?>modulos/asignaturas.php">Cancelar</a>
            </div>
        </form>
        <?php elseif ($puede_gestionar_hor): ?>
        <div class="mb-3">
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/asignaturas.php?accion=nuevo_hor#form-horario">+ Nueva hora</a>
        </div>
        <?php endif; ?>
        <form method="get" action="asignaturas.php" class="row g-2 mb-3">
            <div class="col-md-4">
                <select class="form-select" name="seccion">
                    <option value="0">Sección: Todas</option>
                    <?php foreach ($secciones as $s): ?>
                    <option value="<?= (int)$s['id_seccion'] ?>"<?= $filtro_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 form-check">
                <input class="form-check-input" type="checkbox" id="inactivos_hor" name="inactivos_hor" value="1"<?= $ver_inactivos_hor ? ' checked' : '' ?>>
                <label class="form-check-label" for="inactivos_hor">Ver inactivos</label>
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary" type="submit">Filtrar</button>
            </div>
        </form>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Sección</th><th>Asignatura</th><th>Docente</th><th>Día</th><th>Hora</th><th>Estado</th><?php if ($puede_gestionar_hor): ?><th class="acciones">Acciones</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($horarios as $h): ?>
                <tr>
                    <td><?= htmlspecialchars($h['grado'] . ' ' . $h['seccion']) ?></td>
                    <td><?= htmlspecialchars($h['codigo'] . ' - ' . $h['asignatura']) ?></td>
                    <td><?= htmlspecialchars(nombrePersonal($h)) ?></td>
                    <td><?= htmlspecialchars($h['dia']) ?></td>
                    <td><?= htmlspecialchars(substr((string)$h['hora_inicio'], 0, 5) . ' - ' . substr((string)$h['hora_fin'], 0, 5)) ?></td>
                    <td><?= (int)$h['estado'] === 1 ? '<span class="badge bg-success">ACTIVO</span>' : '<span class="badge bg-secondary">INACTIVO</span>' ?></td>
                    <?php if ($puede_gestionar_hor): ?>
                    <td class="acciones">
                        <a class="btn btn-sm btn-primary" href="<?= BASE_URL ?>modulos/asignaturas.php?accion=editar_hor&id=<?= (int)$h['id_horario'] ?>#form-horario">Editar</a>
                        <form method="post" action="asignaturas.php" class="d-inline<?= (int)$h['estado'] === 1 ? ' form-confirmar' : '' ?>"<?php if ((int)$h['estado'] === 1): ?> data-mensaje="¿Desactivar esta hora del horario? Podrás reactivarla cuando lo necesites."<?php endif; ?>>
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="hor_estado">
                            <input type="hidden" name="id" value="<?= (int)$h['id_horario'] ?>">
                            <input type="hidden" name="estado" value="<?= (int)$h['estado'] === 1 ? 0 : 1 ?>">
                            <button class="btn btn-sm btn-<?= (int)$h['estado'] === 1 ? 'warning' : 'success' ?>" type="submit"><?= (int)$h['estado'] === 1 ? 'Desactivar' : 'Activar' ?></button>
                        </form>
                        <form method="post" action="asignaturas.php" class="d-inline form-confirmar" data-mensaje="¿Eliminar esta hora del horario?">
                            <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                            <input type="hidden" name="op" value="hor_eliminar">
                            <input type="hidden" name="id" value="<?= (int)$h['id_horario'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Eliminar</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($horarios)): ?>
                <tr><td colspan="7" class="text-muted">Sin horarios para este filtro.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if ($total_paginas_hor > 1): ?>
        <nav>
            <ul class="pagination">
                <li class="page-item<?= $pagina_hor === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_hor(1) ?>">Primera</a></li>
                <li class="page-item<?= $pagina_hor === 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_hor(max(1, $pagina_hor - 1)) ?>">Anterior</a></li>
                <?php foreach (paginasCompactas($pagina_hor, $total_paginas_hor) as $p): ?>
                <?php if ($p === null): ?>
                <li class="page-item disabled"><span class="page-link">…</span></li>
                <?php else: ?>
                <li class="page-item<?= $p === $pagina_hor ? ' active' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_hor($p) ?>"><?= $p ?></a></li>
                <?php endif; ?>
                <?php endforeach; ?>
                <li class="page-item<?= $pagina_hor === $total_paginas_hor ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_hor(min($total_paginas_hor, $pagina_hor + 1)) ?>">Siguiente</a></li>
                <li class="page-item<?= $pagina_hor === $total_paginas_hor ? ' disabled' : '' ?>"><a class="page-link" href="<?= $enlace_pagina_hor($total_paginas_hor) ?>">Último</a></li>
            </ul>
        </nav>
        <?php endif; ?>
    </div>
</div>

<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Asignaturas y secciones por docente</h2>
        <p class="text-muted">En la Fase 3 cada docente solo registra notas de estas asignaturas y secciones.</p>
        <div class="tabla-scroll">
        <table class="table table-striped">
            <thead>
                <tr><th>Docente</th><th>Asignaturas a su cargo</th><th>Secciones asignadas en el horario</th></tr>
            </thead>
            <tbody>
                <?php foreach ($por_docente as $pd): ?>
                <tr>
                    <td><?= htmlspecialchars(nombrePersonal($pd['docente'])) ?></td>
                    <td>
                        <?php foreach ($pd['asignaturas'] as $ad): ?>
                        <?= htmlspecialchars($ad['codigo'] . ' - ' . $ad['nombre'] . ' (' . $ad['grado'] . ')') ?><br>
                        <?php endforeach; ?>
                        <?php if (empty($pd['asignaturas'])): ?><span class="text-muted">Sin asignaturas a su cargo.</span><?php endif; ?>
                    </td>
                    <td>
                        <?php foreach ($pd['secciones'] as $sd): ?>
                        <?= htmlspecialchars($sd['nivel'] . ' - ' . $sd['grado'] . ' ' . $sd['seccion']) ?><br>
                        <?php endforeach; ?>
                        <?php if (empty($pd['secciones'])): ?><span class="text-muted">Sin secciones en el horario.</span><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($por_docente)): ?>
                <tr><td colspan="3" class="text-muted">Aún no hay docentes con asignaturas o secciones asignadas.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once $base_app . '/includes/footer.php'; ?>
