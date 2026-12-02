<?php
// consulta.php — Funciones compartidas del portal de consulta (Fase 4).
// Apoderado y estudiante ven solo sus datos: el apoderado, sus
// hijos vinculados en tb_apoderado_estudiante; el estudiante,
// solo los suyos. La consulta no se bloquea por bimestre
// cerrado o culminado: lee las notas y la asistencia tal como
// están registradas. Sin salida HTML.
require_once __DIR__ . '/academico_fase3.php';

// ¿La base ya tiene la tabla de solicitudes de matrícula (migración 07)?
function tieneSolicitudesMatricula($pdo) {
    static $tiene = null;
    if ($tiene === null) {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'tb_solicitud_matricula'");
            $tiene = (bool)$stmt->fetch();
        } catch (PDOException $e) {
            $tiene = false;
        }
    }
    return $tiene;
}

// Hijos vinculados a un apoderado, en orden alfabético.
function hijosDeApoderado($pdo, $id_apoderado) {
    $stmt = $pdo->prepare('SELECT e.id_estudiante, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, e.estado FROM tb_apoderado_estudiante ae JOIN tb_estudiante e ON e.id_estudiante = ae.id_estudiante WHERE ae.id_apoderado = ? ORDER BY e.ap_paterno, e.ap_materno, e.nombres');
    $stmt->execute([(int)$id_apoderado]);
    return $stmt->fetchAll();
}

// Estudiante vinculado a la cuenta en sesión (0 si no hay vínculo).
function idEstudianteSesion($pdo) {
    $stmt = $pdo->prepare('SELECT id_estudiante FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
    $fila = $stmt->fetch();
    return (int)($fila['id_estudiante'] ?? 0);
}

// Apoderado vinculado a la cuenta en sesión (0 si no hay vínculo).
function idApoderadoSesion($pdo) {
    $stmt = $pdo->prepare('SELECT id_apoderado FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
    $fila = $stmt->fetch();
    return (int)($fila['id_apoderado'] ?? 0);
}

// Estudiantes que la sesión puede consultar: el propio si es
// estudiante, los hijos vinculados si es apoderado. Otros
// roles no ven ninguno.
function estudiantesVisiblesConsulta($pdo) {
    $rol = $_SESSION['rol'] ?? '';
    if ($rol === 'estudiante') {
        $id = idEstudianteSesion($pdo);
        if ($id <= 0) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT id_estudiante, ap_paterno, ap_materno, nombres, nro_documento, estado FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
        $stmt->execute([$id]);
        $fila = $stmt->fetch();
        return $fila ? [$fila] : [];
    }
    if ($rol === 'apoderado') {
        return hijosDeApoderado($pdo, idApoderadoSesion($pdo));
    }
    return [];
}

// ¿El estudiante es visible para la sesión?
function estudianteVisibleConsulta($pdo, $id_estudiante) {
    foreach (estudiantesVisiblesConsulta($pdo) as $e) {
        if ((int)$e['id_estudiante'] === (int)$id_estudiante) {
            return true;
        }
    }
    return false;
}

// Matrícula activa de un estudiante en el año vigente, con su
// sección, grado y nivel. Null si no tiene matrícula activa.
function matriculaActivaVigente($pdo, $id_estudiante) {
    $stmt = $pdo->prepare('SELECT m.id_matricula, m.codigo, m.habilitacion, m.estado, s.id_seccion, s.nombre AS seccion, s.aula AS aula_seccion, s.turno AS turno, g.id_grado, g.nombre AS grado, n.nombre AS nivel, a.id_anio, a.anio FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE m.id_estudiante = ? AND m.estado = ? AND a.vigente = 1 ORDER BY m.fecha_matricula DESC, m.id_matricula DESC LIMIT 1');
    $stmt->execute([(int)$id_estudiante, 'activa']);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

// ¿El estudiante ya tiene matrícula (activa o anulada) en ese año?
function tieneMatriculaEnAnioConsulta($pdo, $id_estudiante, $id_anio) {
    $stmt = $pdo->prepare('SELECT m.id_matricula FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion WHERE m.id_estudiante = ? AND s.id_anio = ? LIMIT 1');
    $stmt->execute([(int)$id_estudiante, (int)$id_anio]);
    return (bool)$stmt->fetch();
}

// Periodos del año vigente, en orden de bimestre.
function periodosVigentesConsulta($pdo) {
    $anio = anioVigenteSistema($pdo);
    if ($anio === null) {
        return [];
    }
    return periodosDeAnio($pdo, (int)$anio['id_anio']);
}

// Último periodo (por año y bimestre) con notas de una matrícula.
function ultimoPeriodoConNotas($pdo, $id_matricula) {
    $stmt = $pdo->prepare('SELECT p.id_periodo, p.bimestre, p.nombre, p.fecha_inicio, p.fecha_fin FROM tb_nota n JOIN tb_periodo p ON p.id_periodo = n.id_periodo JOIN tb_anio_escolar a ON a.id_anio = p.id_anio WHERE n.id_matricula = ? ORDER BY a.anio DESC, p.bimestre DESC LIMIT 1');
    $stmt->execute([(int)$id_matricula]);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

// Notas de una matrícula en un periodo, agrupadas por asignatura:
// cada entrada trae la asignatura y sus filas de tb_nota
// (Práctica y Examen). Solo lectura: no importa si el
// bimestre está cerrado o culminado.
function notasPorAsignatura($pdo, $id_matricula, $id_periodo) {
    $stmt = $pdo->prepare('SELECT a.id_asignatura, a.codigo, a.nombre AS asignatura, n.tipo_evaluacion, n.nota_num, n.nota_literal, n.conclusion FROM tb_nota n JOIN tb_asignatura a ON a.id_asignatura = n.id_asignatura WHERE n.id_matricula = ? AND n.id_periodo = ? ORDER BY a.nombre, n.tipo_evaluacion');
    $stmt->execute([(int)$id_matricula, (int)$id_periodo]);
    $grupos = [];
    foreach ($stmt->fetchAll() as $f) {
        $id = (int)$f['id_asignatura'];
        if (!isset($grupos[$id])) {
            $grupos[$id] = ['id_asignatura' => $id, 'codigo' => $f['codigo'], 'nombre' => $f['asignatura'], 'filas' => []];
        }
        $grupos[$id]['filas'][] = $f;
    }
    return $grupos;
}

// Promedio general de una matrícula en un periodo, a partir de
// los promedios por asignatura con notas. Null si no hay notas.
function promedioGeneralMatricula($pdo, $id_matricula, $id_periodo, $nivel) {
    $promedios = [];
    foreach (notasPorAsignatura($pdo, $id_matricula, $id_periodo) as $g) {
        $promedios[] = promedioAsignatura($g['filas'], $nivel);
    }
    return promedioGeneral($promedios, $nivel);
}

// Porcentaje de asistencia de una matrícula en un periodo (o en
// todo el año si el periodo es null): solo la falta cuenta
// como inasistencia, igual que en la alerta del 30 %. Devuelve
// el porcentaje (null sin registros), el resumen y si hay alerta.
function porcentajeAsistenciaMatricula($pdo, $id_matricula, $periodo) {
    $resumen = resumenAsistencia($pdo, (int)$id_matricula, $periodo);
    $total = (int)$resumen['total'];
    if ($total === 0) {
        return ['porcentaje' => null, 'resumen' => $resumen, 'alerta' => false];
    }
    $faltas = (int)$resumen['falta'];
    $porcentaje = round((($total - $faltas) / $total) * 100, 1);
    return ['porcentaje' => $porcentaje, 'resumen' => $resumen, 'alerta' => ($faltas / $total) * 100 > 30];
}

// Horario semanal de una sección: día, horas, asignatura,
// docente y aula. El aula sale de la asignatura o, si no
// tiene, de la sección.
function horarioDeSeccion($pdo, $id_seccion) {
    $stmt = $pdo->prepare("SELECT h.dia, h.hora_inicio, h.hora_fin, a.id_asignatura, a.codigo, a.nombre AS asignatura, a.aula AS aula_asignatura, s.aula AS aula_seccion, p.ap_paterno, p.ap_materno, p.nombres FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura JOIN tb_seccion s ON s.id_seccion = h.id_seccion LEFT JOIN tb_personal p ON p.id_personal = h.id_personal WHERE h.id_seccion = ? AND h.estado = 1 ORDER BY FIELD(h.dia, 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'), h.hora_inicio");
    $stmt->execute([(int)$id_seccion]);
    return $stmt->fetchAll();
}

// Horas semanales de una asignatura en una sección: suma de
// sus bloques de horario en esa sección.
function horasSemanalesAsignaturaSeccion($pdo, $id_asignatura, $id_seccion) {
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(TIME_TO_SEC(hora_fin) - TIME_TO_SEC(hora_inicio)), 0) / 3600 FROM tb_horario WHERE id_asignatura = ? AND id_seccion = ? AND estado = 1');
    $stmt->execute([(int)$id_asignatura, (int)$id_seccion]);
    return (float)$stmt->fetchColumn();
}

// Horas semanales de una asignatura en un grado y año, sin
// sección concreta: bloques distintos (día y horas) entre
// las secciones del grado, para no multiplicar por sección.
function horasSemanalesAsignaturaGrado($pdo, $id_asignatura, $id_grado, $id_anio) {
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(TIME_TO_SEC(hora_fin) - TIME_TO_SEC(hora_inicio)), 0) / 3600 FROM (SELECT DISTINCT h.dia, h.hora_inicio, h.hora_fin FROM tb_horario h JOIN tb_seccion s ON s.id_seccion = h.id_seccion WHERE h.id_asignatura = ? AND s.id_grado = ? AND s.id_anio = ? AND h.estado = 1) AS bloques');
    $stmt->execute([(int)$id_asignatura, (int)$id_grado, (int)$id_anio]);
    return (float)$stmt->fetchColumn();
}

// Docente de una asignatura: el responsable registrado en la
// asignatura o, si no tiene, el primero de su horario en la
// sección. Devuelve el nombre completo o cadena vacía.
function docenteDeAsignatura($pdo, $id_asignatura, $id_seccion = 0) {
    $stmt = $pdo->prepare('SELECT p.ap_paterno, p.ap_materno, p.nombres FROM tb_asignatura a LEFT JOIN tb_personal p ON p.id_personal = a.id_personal WHERE a.id_asignatura = ? LIMIT 1');
    $stmt->execute([(int)$id_asignatura]);
    $fila = $stmt->fetch();
    if ($fila && trim((string)($fila['nombres'] ?? '')) !== '') {
        return nombreCompletoFase3($fila);
    }
    if ((int)$id_seccion > 0) {
        $stmt = $pdo->prepare('SELECT p.ap_paterno, p.ap_materno, p.nombres FROM tb_horario h JOIN tb_personal p ON p.id_personal = h.id_personal WHERE h.id_asignatura = ? AND h.id_seccion = ? AND h.estado = 1 ORDER BY h.dia, h.hora_inicio LIMIT 1');
        $stmt->execute([(int)$id_asignatura, (int)$id_seccion]);
        $fila = $stmt->fetch();
        if ($fila) {
            return nombreCompletoFase3($fila);
        }
    }
    return '';
}
