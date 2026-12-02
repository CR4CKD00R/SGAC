<?php
// academico_fase3.php — Funciones compartidas de la Fase 3.
// Notas, asistencia y reportes usan las mismas reglas: nivel
// de la matrícula, equivalencia numérica a literal, promedios
// por asignatura y general, rendimiento, asignación del
// docente por horario y alerta de inasistencia mayor al 30 %.
// Sin salida HTML.

// Equivalencia numérica a literal (Secundaria), solo para
// mostrar: 18-20 AD, 14-17 A, 11-13 B, 0-10 C. El diccionario
// no trae otra equivalencia; para promediar Primaria usa la
// escala 1-4 (AD=4, A=3, B=2, C=1).
function literalDeNotaNum($num) {
    $num = (float)$num;
    if ($num >= 18) {
        return 'AD';
    }
    if ($num >= 14) {
        return 'A';
    }
    if ($num >= 11) {
        return 'B';
    }
    return 'C';
}

// Valor en escala 1-4 de una nota literal (Primaria).
function valorLiteral($literal) {
    $mapa = ['AD' => 4, 'A' => 3, 'B' => 2, 'C' => 1];
    return $mapa[$literal] ?? null;
}

// Literal de un valor en escala 1-4, redondeado al entero
// más cercano (4 AD, 3 A, 2 B, 1 C).
function literalDeValor($valor) {
    $entero = (int)round((float)$valor);
    if ($entero >= 4) {
        return 'AD';
    }
    if ($entero === 3) {
        return 'A';
    }
    if ($entero === 2) {
        return 'B';
    }
    return 'C';
}

// Nombre completo con apellidos primero, como en los registros.
function nombreCompletoFase3($fila) {
    return trim(($fila['ap_paterno'] ?? '') . ' ' . ($fila['ap_materno'] ?? '') . ', ' . ($fila['nombres'] ?? ''));
}

// Nivel de una matrícula: tb_matricula -> tb_seccion ->
// tb_grado -> tb_nivel. Devuelve el nombre ('Primaria' o
// 'Secundaria') o null si no se encuentra.
function nivelDeMatricula($pdo, $id_matricula) {
    $stmt = $pdo->prepare('SELECT n.nombre AS nivel FROM tb_matricula m JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel WHERE m.id_matricula = ? LIMIT 1');
    $stmt->execute([(int)$id_matricula]);
    $fila = $stmt->fetch();
    return $fila ? $fila['nivel'] : null;
}

// ¿El nivel es Primaria? La comparación ignora mayúsculas
// y tildes, por si el nombre se registró con otra forma.
function esPrimaria($nivel) {
    $n = mb_strtolower((string)$nivel, 'UTF-8');
    $n = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $n);
    return strpos($n, 'primaria') !== false;
}

// Personal vinculado al usuario en sesión (docente).
function idPersonalSesion($pdo) {
    $stmt = $pdo->prepare('SELECT id_personal FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
    $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
    $fila = $stmt->fetch();
    return (int)($fila['id_personal'] ?? 0);
}

// ¿El docente tiene horario activo en esa asignatura y sección?
function docenteAsignado($pdo, $id_personal, $id_asignatura, $id_seccion) {
    if ((int)$id_personal <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT id_horario FROM tb_horario WHERE id_personal = ? AND id_asignatura = ? AND id_seccion = ? AND estado = 1 LIMIT 1');
    $stmt->execute([(int)$id_personal, (int)$id_asignatura, (int)$id_seccion]);
    return (bool)$stmt->fetch();
}

// ¿El docente tiene horario activo en esa sección (cualquier
// asignatura)? Control para asistencia y reportes.
function docenteEnSeccion($pdo, $id_personal, $id_seccion) {
    if ((int)$id_personal <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT id_horario FROM tb_horario WHERE id_personal = ? AND id_seccion = ? AND estado = 1 LIMIT 1');
    $stmt->execute([(int)$id_personal, (int)$id_seccion]);
    return (bool)$stmt->fetch();
}

// Secciones activas donde el docente tiene horario.
function seccionesDocente($pdo, $id_personal) {
    $stmt = $pdo->prepare('SELECT DISTINCT s.id_seccion, s.nombre, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_horario h JOIN tb_seccion s ON s.id_seccion = h.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE h.id_personal = ? AND h.estado = 1 AND s.estado = 1 ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
    $stmt->execute([(int)$id_personal]);
    return $stmt->fetchAll();
}

// Asignaturas que el docente dicta en una sección (por horario).
function asignaturasDocenteSeccion($pdo, $id_personal, $id_seccion) {
    $stmt = $pdo->prepare('SELECT DISTINCT a.id_asignatura, a.codigo, a.nombre FROM tb_horario h JOIN tb_asignatura a ON a.id_asignatura = h.id_asignatura WHERE h.id_personal = ? AND h.id_seccion = ? AND h.estado = 1 AND a.estado = 1 ORDER BY a.nombre');
    $stmt->execute([(int)$id_personal, (int)$id_seccion]);
    return $stmt->fetchAll();
}

// Año escolar vigente (vigente = 1; si no hay ninguno marcado,
// el más reciente). Null si no hay años.
function anioVigenteSistema($pdo) {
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

// Periodos (bimestres 1-4) de un año escolar, en orden.
function periodosDeAnio($pdo, $id_anio) {
    $stmt = $pdo->prepare('SELECT id_periodo, bimestre, nombre, fecha_inicio, fecha_fin FROM tb_periodo WHERE id_anio = ? ORDER BY bimestre');
    $stmt->execute([(int)$id_anio]);
    return $stmt->fetchAll();
}

// ¿La base ya tiene las columnas de cierre de bimestre
// (migración 05)? Se comprueba una sola vez por petición.
function tieneCierreBimestre($pdo) {
    static $tiene = null;
    if ($tiene === null) {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM tb_periodo LIKE 'cerrado'");
            $tiene = (bool)$stmt->fetch();
        } catch (PDOException $e) {
            $tiene = false;
        }
    }
    return $tiene;
}

// Datos de cierre de un bimestre: si está cerrado, quién lo
// cerró y cuándo. Sin las columnas de cierre (base sin la
// migración 05), el bimestre se considera abierto.
function infoCierrePeriodo($pdo, $id_periodo) {
    $info = ['cerrado' => false, 'cerrado_por' => null, 'cerrado_fecha' => null];
    if (!tieneCierreBimestre($pdo)) {
        return $info;
    }
    $stmt = $pdo->prepare('SELECT p.cerrado, u.username AS cerrado_por, p.cerrado_fecha FROM tb_periodo p LEFT JOIN tb_usuario u ON u.id_usuario = p.cerrado_por WHERE p.id_periodo = ? LIMIT 1');
    $stmt->execute([(int)$id_periodo]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return $info;
    }
    $info['cerrado'] = (int)$fila['cerrado'] === 1;
    $info['cerrado_por'] = $fila['cerrado_por'];
    $info['cerrado_fecha'] = $fila['cerrado_fecha'];
    return $info;
}

// ¿La base ya tiene las tablas de cierre del docente y de
// solicitudes de reapertura (migración 06)? Se comprueba una
// sola vez por petición.
function tieneCierreDocente($pdo) {
    static $tiene = null;
    if ($tiene === null) {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'tb_cierre_docente'");
            $tiene = (bool)$stmt->fetch();
        } catch (PDOException $e) {
            $tiene = false;
        }
    }
    return $tiene;
}

// Cierre activo de notas de un docente en una asignatura,
// sección y bimestre: la fila con quién cerró y cuándo, o
// null si no hay cierre activo. Sin las tablas de la
// migración 06, se considera que no hay cierre.
function cierreDocenteActivo($pdo, $id_asignatura, $id_seccion, $id_periodo, $id_personal) {
    if (!tieneCierreDocente($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT c.id_cierre, c.cerrado_fecha, u.username AS cerrado_por FROM tb_cierre_docente c LEFT JOIN tb_usuario u ON u.id_usuario = c.cerrado_por WHERE c.id_asignatura = ? AND c.id_seccion = ? AND c.id_periodo = ? AND c.id_personal = ? AND c.estado = 'cerrado' LIMIT 1");
    $stmt->execute([(int)$id_asignatura, (int)$id_seccion, (int)$id_periodo, (int)$id_personal]);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

// Días hábiles (lunes a viernes) entre dos fechas: los días
// posteriores a $desde hasta $hasta incluido. El mismo día
// son 0. Sin feriados: el sistema no guarda feriados.
function diasHabilesEntre($desde, $hasta) {
    $inicio = new DateTime(substr((string)$desde, 0, 10));
    $fin = new DateTime(substr((string)$hasta, 0, 10));
    if ($fin <= $inicio) {
        return 0;
    }
    $dias = 0;
    $d = clone $inicio;
    $d->modify('+1 day');
    while ($d <= $fin) {
        if ((int)$d->format('N') < 6) {
            $dias++;
        }
        $d->modify('+1 day');
    }
    return $dias;
}

// ¿Una fecha de cierre ya pasó el plazo de 3 días hábiles
// para solicitar la reapertura?
function cierreFueraDePlazo($fecha_cierre, $fecha_solicitud = null) {
    $hasta = $fecha_solicitud ?? date('Y-m-d H:i:s');
    return diasHabilesEntre($fecha_cierre, $hasta) > 3;
}

// ¿La base ya tiene las columnas de reapertura del periodo
// (migración 06)? Se comprueba una sola vez por petición.
function tieneReaperturaPeriodo($pdo) {
    static $tiene = null;
    if ($tiene === null) {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM tb_periodo LIKE 'reabierto'");
            $tiene = (bool)$stmt->fetch();
        } catch (PDOException $e) {
            $tiene = false;
        }
    }
    return $tiene;
}

// Último periodo cronológico del sistema: el de mayor año y
// bimestre. Solo ese se puede reabrir. Null si no hay periodos.
function ultimoPeriodo($pdo) {
    $stmt = $pdo->query('SELECT p.id_periodo FROM tb_periodo p JOIN tb_anio_escolar a ON a.id_anio = p.id_anio ORDER BY a.anio DESC, p.bimestre DESC LIMIT 1');
    $fila = $stmt->fetch();
    return $fila ? (int)$fila['id_periodo'] : null;
}

// Estado de un periodo para las notas: 'abierto', 'cerrado'
// o 'culminado'. Cerrado manual del Director: cerrado.
// Culminado: fecha_fin pasada y sin reapertura del Director.
// Reabierto por el Director: abierto aunque su fecha ya
// haya pasado. Sin las columnas de la migración 06, solo
// cuenta el cierre manual de la migración 05.
function infoEstadoPeriodo($pdo, $id_periodo) {
    $info = ['estado' => 'abierto', 'cerrado' => false, 'culminado' => false, 'reabierto' => false, 'cerrado_por' => null, 'cerrado_fecha' => null, 'reabierto_por' => null, 'reabierto_fecha' => null, 'fecha_fin' => null, 'es_ultimo' => false];
    $tiene_cierre = tieneCierreBimestre($pdo);
    $tiene_reapertura = tieneReaperturaPeriodo($pdo);
    if (!$tiene_cierre) {
        $columnas = '0 AS cerrado, p.fecha_fin, NULL AS cerrado_por, NULL AS cerrado_fecha, 0 AS reabierto, NULL AS reabierto_por, NULL AS reabierto_fecha';
        $join1 = '';
        $join2 = '';
    } else {
        $columnas = 'p.cerrado, p.fecha_fin, u.username AS cerrado_por, p.cerrado_fecha';
        $join1 = ' LEFT JOIN tb_usuario u ON u.id_usuario = p.cerrado_por';
        if ($tiene_reapertura) {
            $columnas .= ', p.reabierto, u2.username AS reabierto_por, p.reabierto_fecha';
            $join2 = ' LEFT JOIN tb_usuario u2 ON u2.id_usuario = p.reabierto_por';
        } else {
            $columnas .= ', 0 AS reabierto, NULL AS reabierto_por, NULL AS reabierto_fecha';
            $join2 = '';
        }
    }
    $stmt = $pdo->prepare('SELECT ' . $columnas . ' FROM tb_periodo p' . $join1 . $join2 . ' WHERE p.id_periodo = ? LIMIT 1');
    $stmt->execute([(int)$id_periodo]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return $info;
    }
    $info['cerrado'] = (int)($fila['cerrado'] ?? 0) === 1;
    $info['reabierto'] = (int)($fila['reabierto'] ?? 0) === 1;
    $info['cerrado_por'] = $fila['cerrado_por'];
    $info['cerrado_fecha'] = $fila['cerrado_fecha'];
    $info['reabierto_por'] = $fila['reabierto_por'];
    $info['reabierto_fecha'] = $fila['reabierto_fecha'];
    $info['fecha_fin'] = $fila['fecha_fin'];
    $info['es_ultimo'] = ultimoPeriodo($pdo) === (int)$id_periodo;
    if ($info['cerrado']) {
        $info['estado'] = 'cerrado';
    } elseif ($info['reabierto']) {
        $info['estado'] = 'abierto';
    } elseif (!empty($fila['fecha_fin']) && $fila['fecha_fin'] < date('Y-m-d')) {
        $info['estado'] = 'culminado';
        $info['culminado'] = true;
    } else {
        $info['estado'] = 'abierto';
    }
    return $info;
}

// Solicitud pendiente de un cierre, o null si no hay ninguna.
function solicitudPendienteCierre($pdo, $id_cierre) {
    if (!tieneCierreDocente($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id_solicitud FROM tb_solicitud_reapertura WHERE id_cierre = ? AND estado = 'pendiente' LIMIT 1");
    $stmt->execute([(int)$id_cierre]);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

// Promedio de una asignatura en un bimestre, a partir de sus
// filas de tb_nota (Práctica y/o Examen). Secundaria: promedio
// numérico 0-20 con su literal equivalente. Primaria: promedio
// en escala 1-4 con su literal. Devuelve null si no hay notas.
// Si hay una sola evaluación, el promedio es esa.
function promedioAsignatura($filas, $nivel) {
    if (empty($filas)) {
        return null;
    }
    if (esPrimaria($nivel)) {
        $suma = 0;
        $n = 0;
        foreach ($filas as $f) {
            $v = valorLiteral($f['nota_literal'] ?? '');
            if ($v !== null) {
                $suma += $v;
                $n++;
            }
        }
        if ($n === 0) {
            return null;
        }
        $prom = $suma / $n;
        return ['num' => round($prom, 2), 'literal' => literalDeValor($prom), 'escala' => '1-4'];
    }
    $suma = 0;
    $n = 0;
    foreach ($filas as $f) {
        if ($f['nota_num'] !== null && $f['nota_num'] !== '') {
            $suma += (float)$f['nota_num'];
            $n++;
        }
    }
    if ($n === 0) {
        return null;
    }
    $prom = $suma / $n;
    return ['num' => round($prom, 2), 'literal' => literalDeNotaNum($prom), 'escala' => '0-20'];
}

// Promedio general de un estudiante en un bimestre, a partir
// de sus promedios por asignatura (misma escala que
// promedioAsignatura). Devuelve null si no hay promedios.
function promedioGeneral($promedios_por_asignatura, $nivel) {
    $valores = [];
    foreach ($promedios_por_asignatura as $p) {
        if ($p !== null) {
            $valores[] = (float)$p['num'];
        }
    }
    if (empty($valores)) {
        return null;
    }
    $prom = array_sum($valores) / count($valores);
    if (esPrimaria($nivel)) {
        return ['num' => round($prom, 2), 'literal' => literalDeValor($prom), 'escala' => '1-4'];
    }
    return ['num' => round($prom, 2), 'literal' => literalDeNotaNum($prom), 'escala' => '0-20'];
}

// Rendimiento de un promedio: 'alto', 'buen', 'bajo' o ''.
// Secundaria: alto >= 18, buen 11-17, bajo < 11. Primaria:
// alto AD, buen A o B, bajo C (sobre el literal del promedio).
function rendimientoPromedio($promedio, $nivel) {
    if ($promedio === null) {
        return '';
    }
    if (esPrimaria($nivel)) {
        if ($promedio['literal'] === 'AD') {
            return 'alto';
        }
        if (in_array($promedio['literal'], ['A', 'B'], true)) {
            return 'buen';
        }
        return 'bajo';
    }
    if ((float)$promedio['num'] >= 18) {
        return 'alto';
    }
    if ((float)$promedio['num'] >= 11) {
        return 'buen';
    }
    return 'bajo';
}

// Etiqueta visible de rendimiento. Sin promedio (sin notas)
// la píldora dice SIN NOTAS: nunca queda vacía.
function etiquetaRendimiento($rendimiento) {
    if ($rendimiento === 'alto') {
        return '<span class="badge bg-success">ALTO RENDIMIENTO</span>';
    }
    if ($rendimiento === 'buen') {
        return '<span class="badge bg-primary">BUEN RENDIMIENTO</span>';
    }
    if ($rendimiento === 'bajo') {
        return '<span class="badge bg-danger">BAJO RENDIMIENTO</span>';
    }
    return '<span class="badge bg-secondary">SIN NOTAS</span>';
}

// Resumen de asistencia de una matrícula en un periodo:
// conteos por estado dentro de las fechas del periodo.
// Sin periodo (null), cuenta todas las fechas registradas.
function resumenAsistencia($pdo, $id_matricula, $periodo) {
    $sql = "SELECT estado_asistencia, COUNT(*) AS total FROM tb_asistencia WHERE id_matricula = ?";
    $params = [(int)$id_matricula];
    if ($periodo !== null) {
        $sql .= ' AND fecha BETWEEN ? AND ?';
        $params[] = $periodo['fecha_inicio'];
        $params[] = $periodo['fecha_fin'];
    }
    $sql .= ' GROUP BY estado_asistencia';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $resumen = ['asistio' => 0, 'tardanza' => 0, 'falta' => 0, 'justificada' => 0, 'total' => 0];
    foreach ($stmt->fetchAll() as $f) {
        $resumen[$f['estado_asistencia']] = (int)$f['total'];
        $resumen['total'] += (int)$f['total'];
    }
    return $resumen;
}

// Estudiantes en alerta de inasistencia mayor al 30 % en una
// sección y un periodo. Porcentaje = faltas / total de días
// registrados de la sección en el periodo. Una falta
// justificada NO cuenta como inasistencia para la alerta:
// solo el estado 'falta' suma. Sin días registrados no hay
// alerta. Devuelve filas con porcentaje y conteos.
function estudiantesEnAlerta($pdo, $id_seccion, $periodo) {
    // Días registrados de la sección dentro del periodo:
    // fechas distintas con al menos una asistencia de una
    // matrícula activa de la sección.
    $sql_dias = 'SELECT COUNT(DISTINCT a.fecha) FROM tb_asistencia a JOIN tb_matricula m ON m.id_matricula = a.id_matricula WHERE m.id_seccion = ? AND m.estado = ?';
    $params_dias = [(int)$id_seccion, 'activa'];
    if ($periodo !== null) {
        $sql_dias .= ' AND a.fecha BETWEEN ? AND ?';
        $params_dias[] = $periodo['fecha_inicio'];
        $params_dias[] = $periodo['fecha_fin'];
    }
    $stmt = $pdo->prepare($sql_dias);
    $stmt->execute($params_dias);
    $dias = (int)$stmt->fetchColumn();
    if ($dias === 0) {
        return ['dias' => 0, 'estudiantes' => []];
    }
    $sql = "SELECT m.id_matricula, e.id_estudiante, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, SUM(CASE WHEN a.estado_asistencia = 'falta' THEN 1 ELSE 0 END) AS faltas, COUNT(a.id_asistencia) AS registrados FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante LEFT JOIN tb_asistencia a ON a.id_matricula = m.id_matricula";
    $params = [];
    if ($periodo !== null) {
        $sql .= ' AND a.fecha BETWEEN ? AND ?';
        $params[] = $periodo['fecha_inicio'];
        $params[] = $periodo['fecha_fin'];
    }
    $sql .= ' WHERE m.id_seccion = ? AND m.estado = ? GROUP BY m.id_matricula, e.id_estudiante, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento ORDER BY e.ap_paterno, e.nombres';
    $params[] = (int)$id_seccion;
    $params[] = 'activa';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $alerta = [];
    foreach ($stmt->fetchAll() as $f) {
        $pct = ((int)$f['faltas'] / $dias) * 100;
        if ($pct > 30) {
            $f['porcentaje'] = round($pct, 1);
            $f['dias'] = $dias;
            $alerta[] = $f;
        }
    }
    return ['dias' => $dias, 'estudiantes' => $alerta];
}

// Estudiantes con más del 30 % de inasistencias en el año
// vigente: los mismos recorridos que el panel (bimestres por
// secciones del año vigente, cada matrícula una sola vez, con
// el bimestre en que se detectó primero). Cada fila trae la
// matrícula, el estudiante, su sección y su porcentaje.
function estudiantesEnAlertaAnio($pdo) {
    $alerta = [];
    $vistos = [];
    try {
        $stmt = $pdo->prepare('SELECT p.id_periodo, p.bimestre, p.fecha_inicio, p.fecha_fin FROM tb_periodo p JOIN tb_anio_escolar a ON a.id_anio = p.id_anio WHERE a.vigente = 1 ORDER BY p.bimestre');
        $stmt->execute();
        $periodos = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE a.vigente = 1 AND s.estado = 1');
        $stmt->execute();
        $secciones = $stmt->fetchAll();
        foreach ($periodos as $per) {
            foreach ($secciones as $sec) {
                $parcial = estudiantesEnAlerta($pdo, (int)$sec['id_seccion'], $per);
                foreach ($parcial['estudiantes'] as $est) {
                    $id_mat = (int)$est['id_matricula'];
                    if (isset($vistos[$id_mat])) {
                        continue;
                    }
                    $vistos[$id_mat] = true;
                    $est['id_seccion'] = (int)$sec['id_seccion'];
                    $est['seccion'] = $sec['seccion'];
                    $est['grado'] = $sec['grado'];
                    $est['nivel'] = $sec['nivel'];
                    $est['bimestre'] = (int)$per['bimestre'];
                    $alerta[] = $est;
                }
            }
        }
    } catch (PDOException $e) {
        return [];
    }
    return $alerta;
}

// Número romano de un bimestre (1-4).
function numeroRomano($n) {
    $mapa = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];
    return $mapa[(int)$n] ?? (string)(int)$n;
}

// Fecha corta en español: '12 oct'.
function fechaCortaEs($fecha) {
    $meses = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $d = DateTime::createFromFormat('Y-m-d', substr((string)$fecha, 0, 10));
    if (!$d) {
        return (string)$fecha;
    }
    return ((int)$d->format('j')) . ' ' . $meses[(int)$d->format('n')];
}

// Rango de un bimestre en español: '12 oct – 18 dic 2026'.
// Si cambia de año, el año va en cada extremo.
function rangoBimestreTexto($inicio, $fin) {
    $anio_ini = (int)substr((string)$inicio, 0, 4);
    $anio_fin = (int)substr((string)$fin, 0, 4);
    if ($anio_ini !== $anio_fin) {
        return fechaCortaEs($inicio) . ' ' . $anio_ini . ' – ' . fechaCortaEs($fin) . ' ' . $anio_fin;
    }
    return fechaCortaEs($inicio) . ' – ' . fechaCortaEs($fin) . ' ' . $anio_fin;
}

// Bimestre en curso del año vigente, contra la fecha de hoy.
// Devuelve la etiqueta ('Bimestre actual', 'Próximo bimestre'
// o 'Sin bimestre en curso'), el número y las fechas; null sin
// año vigente ni bimestres.
function bimestreActual($pdo, $hoy = null) {
    $hoy = $hoy ?? date('Y-m-d');
    $anio = anioVigenteSistema($pdo);
    if ($anio === null) {
        return null;
    }
    $periodos = periodosDeAnio($pdo, (int)$anio['id_anio']);
    if (empty($periodos)) {
        return null;
    }
    $proximo = null;
    foreach ($periodos as $p) {
        if ($hoy >= $p['fecha_inicio'] && $hoy <= $p['fecha_fin']) {
            return ['etiqueta' => 'Bimestre actual', 'bimestre' => (int)$p['bimestre'], 'fecha_inicio' => $p['fecha_inicio'], 'fecha_fin' => $p['fecha_fin'], 'texto' => numeroRomano((int)$p['bimestre']) . ' · ' . rangoBimestreTexto($p['fecha_inicio'], $p['fecha_fin'])];
        }
        if ($proximo === null && $p['fecha_inicio'] > $hoy) {
            $proximo = $p;
        }
    }
    if ($proximo !== null) {
        return ['etiqueta' => 'Próximo bimestre', 'bimestre' => (int)$proximo['bimestre'], 'fecha_inicio' => $proximo['fecha_inicio'], 'fecha_fin' => $proximo['fecha_fin'], 'texto' => numeroRomano((int)$proximo['bimestre']) . ' · ' . rangoBimestreTexto($proximo['fecha_inicio'], $proximo['fecha_fin'])];
    }
    return ['etiqueta' => 'Sin bimestre en curso', 'bimestre' => null, 'fecha_inicio' => null, 'fecha_fin' => null, 'texto' => null];
}

// Límites del turno de una sección: Mañana 08:00–13:00,
// Tarde 13:30–18:30. Sin turno válido, se toma la mañana.
function limitesTurno($turno) {
    if (turnoTexto($turno) === 'Tarde') {
        return ['13:30', '18:30'];
    }
    return ['08:00', '13:00'];
}

// Bloques de una hora del turno, en orden, para la parrilla
// semanal: cinco bloques de 08:00 a 13:00 en la mañana y de
// 13:30 a 18:30 en la tarde.
function bloquesTurno($turno) {
    if (turnoTexto($turno) === 'Tarde') {
        return [['13:30', '14:30'], ['14:30', '15:30'], ['15:30', '16:30'], ['16:30', '17:30'], ['17:30', '18:30']];
    }
    return [['08:00', '09:00'], ['09:00', '10:00'], ['10:00', '11:00'], ['11:00', '12:00'], ['12:00', '13:00']];
}

// Etiqueta de la fila de recreo de la parrilla, tras el
// segundo bloque: Mañana 10:00–10:15, Tarde 16:15–16:30.
function recreoTurno($turno) {
    if (turnoTexto($turno) === 'Tarde') {
        return 'RECREO · 16:15 – 16:30';
    }
    return 'RECREO · 10:00 – 10:15';
}

// Clase de color de un curso para la parrilla: el mismo curso
// lleva siempre el mismo color, en cualquier vista. Devuelve
// 'curso-0' a 'curso-9' según el nombre normalizado.
function claseColorCurso($nombre) {
    $n = mb_strtolower(trim((string)$nombre), 'UTF-8');
    $n = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ñ'], ['a', 'e', 'i', 'o', 'u', 'n'], $n);
    $n = preg_replace('/[^a-z0-9 ]/', '', $n);
    return 'curso-' . (crc32($n) % 10);
}
