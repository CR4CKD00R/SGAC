<?php
// reportes.php — Reportes académicos (HU-12 a HU-15).
// Consolidado de notas por sección y bimestre, historial del
// estudiante, orden de mérito por sección y bimestre, nómina
// de matrícula y consulta de matrículas por año, grado y
// sección. La boleta bimestral por estudiante vive en
// boleta.php. Todo se imprime en HTML con el botón Imprimir.
// Rendimiento: en Secundaria, alto >= 18, buen 11-17, bajo
// < 11; en Primaria, alto AD, buen A o B, bajo C.
// reportes; el Docente ve los de sus secciones; el
// Administrativo solo ve. Apoderado y estudiante no entran.
$base_app = is_dir(__DIR__ . '/../app/config') ? __DIR__ . '/../app' : __DIR__ . '/..';
require_once $base_app . '/config/config.php';
require_once $base_app . '/config/database.php';
require_once $base_app . '/includes/auth.php';
require_once $base_app . '/includes/permisos.php';
require_once $base_app . '/includes/academico_fase3.php';
exigirLogin();

$pdo = conectarBD();
exigirPermiso($pdo, 'reportes.ver');
[$rol_sesion] = rolSesion($pdo);
$id_personal_propio = $rol_sesion === 'docente' ? idPersonalSesion($pdo) : 0;

$mensaje = $_SESSION['mensaje'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['mensaje'], $_SESSION['error']);

// Tipos de reporte.
function tiposReporte() {
    return [
        'consolidado' => 'Consolidado de notas',
        'historial' => 'Historial del estudiante',
        'merito' => 'Orden de mérito',
        'nomina' => 'Nómina de matrícula',
        'matriculas' => 'Consulta de matrículas',
    ];
}

$tipo = $_GET['tipo'] ?? 'consolidado';
if (!array_key_exists($tipo, tiposReporte())) {
    $tipo = 'consolidado';
}
$anio_vigente = anioVigenteSistema($pdo);
$periodos = $anio_vigente !== null ? periodosDeAnio($pdo, (int)$anio_vigente['id_anio']) : [];

// Secciones: el docente solo las suyas.
if ($rol_sesion === 'docente') {
    $secciones = seccionesDocente($pdo, $id_personal_propio);
} else {
    $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.estado = 1 ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre');
    $stmt->execute([]);
    $secciones = $stmt->fetchAll();
}
$ids_secciones_permitidas = array_map(function ($s) { return (int)$s['id_seccion']; }, $secciones);

$id_seccion = (int)($_GET['seccion'] ?? 0);
$id_periodo = (int)($_GET['periodo'] ?? 0);
$id_matricula = (int)($_GET['matricula'] ?? 0);
$id_anio_filtro = (int)($_GET['anio'] ?? 0);
$id_grado_filtro = (int)($_GET['grado'] ?? 0);

// La sección elegida debe estar entre las permitidas.
$seccion_elegida = null;
if ($id_seccion > 0) {
    if (!in_array($id_seccion, $ids_secciones_permitidas, true)) {
        $error = 'Esa sección no está entre las que puedes ver.';
        $id_seccion = 0;
    } else {
        $stmt = $pdo->prepare('SELECT s.id_seccion, s.nombre, s.id_grado, g.nombre AS grado, n.nombre AS nivel, a.anio, a.id_anio FROM tb_seccion s JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE s.id_seccion = ? LIMIT 1');
        $stmt->execute([$id_seccion]);
        $seccion_elegida = $stmt->fetch();
        if (!$seccion_elegida) {
            $id_seccion = 0;
        }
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

// Años y grados, para los filtros de nómina y de consulta.
$stmt = $pdo->prepare('SELECT id_anio, anio FROM tb_anio_escolar ORDER BY anio DESC');
$stmt->execute([]);
$anios = $stmt->fetchAll();
$stmt = $pdo->prepare('SELECT g.id_grado, g.nombre, n.nombre AS nivel FROM tb_grado g JOIN tb_nivel n ON n.id_nivel = g.id_nivel ORDER BY n.nombre, g.nombre');
$stmt->execute([]);
$grados = $stmt->fetchAll();

// Notas de una sección y un periodo, agrupadas por matrícula
// y asignatura: [id_matricula][id_asignatura] = filas.
function notasSeccionPeriodo($pdo, $id_seccion, $id_periodo) {
    $stmt = $pdo->prepare('SELECT n.id_matricula, n.id_asignatura, n.tipo_evaluacion, n.nota_num, n.nota_literal, n.conclusion FROM tb_nota n JOIN tb_matricula m ON m.id_matricula = n.id_matricula WHERE m.id_seccion = ? AND n.id_periodo = ?');
    $stmt->execute([$id_seccion, $id_periodo]);
    $agrupadas = [];
    foreach ($stmt->fetchAll() as $n) {
        $agrupadas[(int)$n['id_matricula']][(int)$n['id_asignatura']][] = $n;
    }
    return $agrupadas;
}

// Estudiantes con matrícula activa de una sección.
function estudiantesSeccion($pdo, $id_seccion) {
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_seccion = ? AND m.estado = 'activa' ORDER BY e.ap_paterno, e.ap_materno, e.nombres");
    $stmt->execute([$id_seccion]);
    return $stmt->fetchAll();
}

// Datos según el tipo de reporte elegido.
$consolidado = null;
$historial = null;
$matricula_historial = null;
$merito = null;
$nomina = null;
$consulta = null;

if (($tipo === 'consolidado' || $tipo === 'merito') && $seccion_elegida !== null && $periodo_elegido !== null) {
    $nivel = $seccion_elegida['nivel'];
    $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = ? AND estado = 1 ORDER BY nombre');
    $stmt->execute([(int)$seccion_elegida['id_grado']]);
    $asignaturas_grado = $stmt->fetchAll();
    $estudiantes = estudiantesSeccion($pdo, $id_seccion);
    $notas = notasSeccionPeriodo($pdo, $id_seccion, $id_periodo);
    $filas = [];
    foreach ($estudiantes as $est) {
        $id_mat = (int)$est['id_matricula'];
        $promedios = [];
        foreach ($asignaturas_grado as $asig) {
            $promedios[(int)$asig['id_asignatura']] = promedioAsignatura($notas[$id_mat][(int)$asig['id_asignatura']] ?? [], $nivel);
        }
        $general = promedioGeneral(array_values($promedios), $nivel);
        $filas[] = ['estudiante' => $est, 'promedios' => $promedios, 'general' => $general, 'rendimiento' => rendimientoPromedio($general, $nivel)];
    }
    if ($tipo === 'consolidado') {
        $consolidado = ['asignaturas' => $asignaturas_grado, 'filas' => $filas, 'nivel' => $nivel];
    } else {
        usort($filas, function ($a, $b) {
            $na = $a['general'] === null ? -1 : (float)$a['general']['num'];
            $nb = $b['general'] === null ? -1 : (float)$b['general']['num'];
            if ($na === $nb) {
                return strcmp(nombreCompletoFase3($a['estudiante']), nombreCompletoFase3($b['estudiante']));
            }
            return $nb <=> $na;
        });
        // Puestos compartidos (ranking de competición): los
        // promedios iguales comparten el mismo puesto y el
        // siguiente puesto salta los empatados (dos 2.° y el
        // siguiente es 4.°). Sin notas, sin puesto.
        $puesto = 0;
        $promedio_anterior = null;
        foreach ($filas as $i => &$f) {
            if ($f['general'] === null) {
                $f['puesto'] = null;
                continue;
            }
            $num = (float)$f['general']['num'];
            if ($promedio_anterior === null || $num !== $promedio_anterior) {
                $puesto = $i + 1;
                $promedio_anterior = $num;
            }
            $f['puesto'] = $puesto;
        }
        unset($f);
        $merito = ['filas' => $filas, 'nivel' => $nivel];
    }
}

if ($tipo === 'historial') {
    // Matrículas para el selector: solo de secciones permitidas.
    $placeholders = empty($ids_secciones_permitidas) ? '0' : implode(',', array_fill(0, count($ids_secciones_permitidas), '?'));
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.id_seccion, e.ap_paterno, e.ap_materno, e.nombres, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio WHERE m.id_seccion IN ($placeholders) AND m.estado = 'activa' ORDER BY a.anio DESC, e.ap_paterno, e.nombres");
    $stmt->execute($ids_secciones_permitidas);
    $matriculas_historial = $stmt->fetchAll();
    if ($id_matricula > 0) {
        $permitida = false;
        foreach ($matriculas_historial as $mh) {
            if ((int)$mh['id_matricula'] === $id_matricula) {
                $matricula_historial = $mh;
                $permitida = true;
            }
        }
        if (!$permitida) {
            $error = 'Esa matrícula no está entre las que puedes ver.';
            $id_matricula = 0;
        } else {
            // Periodos del año de esa matrícula.
            $stmt = $pdo->prepare('SELECT id_anio FROM tb_seccion WHERE id_seccion = ? LIMIT 1');
            $stmt->execute([(int)$matricula_historial['id_seccion']]);
            $fila_sec = $stmt->fetch();
            $periodos_hist = periodosDeAnio($pdo, (int)($fila_sec['id_anio'] ?? 0));
            // Asignaturas del grado de la sección de la matrícula.
            $stmt = $pdo->prepare('SELECT s.id_grado FROM tb_seccion s WHERE s.id_seccion = ? LIMIT 1');
            $stmt->execute([(int)$matricula_historial['id_seccion']]);
            $fila_grado = $stmt->fetch();
            $stmt = $pdo->prepare('SELECT id_asignatura, codigo, nombre FROM tb_asignatura WHERE id_grado = ? AND estado = 1 ORDER BY nombre');
            $stmt->execute([(int)($fila_grado['id_grado'] ?? 0)]);
            $asignaturas_hist = $stmt->fetchAll();
            $stmt = $pdo->prepare('SELECT id_asignatura, id_periodo, tipo_evaluacion, nota_num, nota_literal, conclusion FROM tb_nota WHERE id_matricula = ?');
            $stmt->execute([$id_matricula]);
            $notas_hist = [];
            foreach ($stmt->fetchAll() as $n) {
                $notas_hist[(int)$n['id_periodo']][(int)$n['id_asignatura']][] = $n;
            }
            $nivel_hist = $matricula_historial['nivel'];
            $bloques = [];
            foreach ($periodos_hist as $per) {
                $promedios = [];
                foreach ($asignaturas_hist as $asig) {
                    $promedios[(int)$asig['id_asignatura']] = promedioAsignatura($notas_hist[(int)$per['id_periodo']][(int)$asig['id_asignatura']] ?? [], $nivel_hist);
                }
                $bloques[] = [
                    'periodo' => $per,
                    'promedios' => $promedios,
                    'general' => promedioGeneral(array_values($promedios), $nivel_hist),
                    'asistencia' => resumenAsistencia($pdo, $id_matricula, $per),
                ];
            }
            $historial = ['asignaturas' => $asignaturas_hist, 'bloques' => $bloques, 'nivel' => $nivel_hist];
        }
    }
}

if ($tipo === 'nomina' && $id_seccion > 0 && $seccion_elegida !== null) {
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, m.habilitacion, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, e.sexo FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante WHERE m.id_seccion = ? AND m.estado = 'activa' ORDER BY e.ap_paterno, e.ap_materno, e.nombres");
    $stmt->execute([$id_seccion]);
    $nomina = $stmt->fetchAll();
}

if ($tipo === 'matriculas') {
    $condiciones = [];
    $parametros = [];
    if ($id_anio_filtro > 0) {
        $condiciones[] = 's.id_anio = ?';
        $parametros[] = $id_anio_filtro;
    }
    if ($id_grado_filtro > 0) {
        $condiciones[] = 's.id_grado = ?';
        $parametros[] = $id_grado_filtro;
    }
    if ($id_seccion > 0 && $seccion_elegida !== null) {
        $condiciones[] = 'm.id_seccion = ?';
        $parametros[] = $id_seccion;
    } elseif ($rol_sesion === 'docente') {
        // El docente solo consulta matrículas de sus secciones.
        $placeholders = empty($ids_secciones_permitidas) ? '0' : implode(',', array_fill(0, count($ids_secciones_permitidas), '?'));
        $condiciones[] = "m.id_seccion IN ($placeholders)";
        $parametros = array_merge($parametros, $ids_secciones_permitidas);
    }
    $donde = empty($condiciones) ? '' : 'WHERE ' . implode(' AND ', $condiciones);
    $stmt = $pdo->prepare("SELECT m.id_matricula, m.codigo, m.fecha_matricula, m.estado, m.habilitacion, e.ap_paterno, e.ap_materno, e.nombres, e.nro_documento, s.nombre AS seccion, g.nombre AS grado, n.nombre AS nivel, a.anio FROM tb_matricula m JOIN tb_estudiante e ON e.id_estudiante = m.id_estudiante JOIN tb_seccion s ON s.id_seccion = m.id_seccion JOIN tb_grado g ON g.id_grado = s.id_grado JOIN tb_nivel n ON n.id_nivel = g.id_nivel JOIN tb_anio_escolar a ON a.id_anio = s.id_anio $donde ORDER BY a.anio DESC, n.nombre, g.nombre, s.nombre, e.ap_paterno, e.nombres");
    $stmt->execute($parametros);
    $consulta = $stmt->fetchAll();
    // Secciones para el filtro: solo las permitidas al docente.
    if ($rol_sesion === 'docente') {
        $secciones_filtro = $secciones;
    } else {
        $secciones_filtro = $secciones;
    }
} else {
    $secciones_filtro = $secciones;
}

// Cambiar de tipo de reporte conserva la sección, el
// bimestre, la matrícula y los filtros de año y grado que ya
// se eligieron: sin ellos, al cambiar de tipo se comparaba
// otro informe con otros datos.
$enlace_tipo = function ($t) use ($id_seccion, $id_periodo, $id_matricula, $id_anio_filtro, $id_grado_filtro) {
    $parametros = ['tipo' => $t];
    if ($id_seccion > 0) {
        $parametros['seccion'] = $id_seccion;
    }
    if ($id_periodo > 0) {
        $parametros['periodo'] = $id_periodo;
    }
    if ($id_matricula > 0) {
        $parametros['matricula'] = $id_matricula;
    }
    if ($id_anio_filtro > 0) {
        $parametros['anio'] = $id_anio_filtro;
    }
    if ($id_grado_filtro > 0) {
        $parametros['grado'] = $id_grado_filtro;
    }
    return BASE_URL . 'modulos/reportes.php?' . http_build_query($parametros);
};

$titulo_pagina = 'Reportes';
$menu_activo = 'reportes';
require_once $base_app . '/includes/header.php';
require_once $base_app . '/includes/sidebar.php';
?>
<style>
/* Documento claro sobre fondo oscuro en pantalla y hoja
   blanca al imprimir, como la constancia de matrícula. */
.documento {
    background: #ffffff;
    color: #111827;
    border: 1px solid #334155;
    border-radius: 6px;
    padding: 28px 32px;
}
.documento h2, .documento h3 { color: #111827; }
.documento table th, .documento table td { color: #111827; }
@media print {
    body { background: #ffffff; }
    .barra-superior, .menu-lateral, .no-imprimir { display: none !important; }
    .contenedor { display: block; }
    .contenido { padding: 0; background: #ffffff; }
    .documento { border: none; border-radius: 0; padding: 0; }
}
</style>
<h1>Reportes</h1>
<p class="text-muted">Boleta bimestral, consolidado de notas, historial del estudiante, orden de mérito, nómina de matrícula y consulta de matrículas.</p>

<?php if ($mensaje !== ''): ?>
<div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="mb-3 no-imprimir">
    <?php foreach (tiposReporte() as $clave => $etiqueta): ?>
    <a class="btn <?= $tipo === $clave ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $enlace_tipo($clave) ?>"><?= $etiqueta ?></a>
    <?php endforeach; ?>
    <button class="btn btn-secondary boton-imprimir" type="button">Imprimir</button>
</div>

<?php if ($tipo === 'consolidado' || $tipo === 'merito'): ?>
<form method="get" action="reportes.php" class="row g-2 mb-3 no-imprimir filtro-auto">
    <input type="hidden" name="tipo" value="<?= $tipo ?>">
    <div class="col-md-5">
        <label class="form-label" for="seccion">Sección</label>
        <select class="form-select" id="seccion" name="seccion">
            <option value="">Elige una sección</option>
            <?php foreach ($secciones as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $id_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="periodo">Bimestre</label>
        <select class="form-select" id="periodo" name="periodo">
            <option value="">Elige un bimestre</option>
            <?php foreach ($periodos as $p): ?>
            <option value="<?= (int)$p['id_periodo'] ?>"<?= $id_periodo === (int)$p['id_periodo'] ? ' selected' : '' ?>><?= (int)$p['bimestre'] ?>.° bimestre</option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Ver</button>
    </div>
</form>
<?php endif; ?>

<?php if ($tipo === 'consolidado' && $consolidado !== null): ?>
<div class="documento">
    <h2 class="h5">Consolidado de notas — <?= htmlspecialchars($seccion_elegida['nivel'] . ' - ' . $seccion_elegida['grado'] . ' ' . $seccion_elegida['nombre']) ?> · <?= (int)$periodo_elegido['bimestre'] ?>.° bimestre <?= (int)$seccion_elegida['anio'] ?></h2>
    <?php $es_primaria_consolidado = $consolidado['nivel'] === 'Primaria' || esPrimaria($consolidado['nivel']); ?>
    <p class="text-muted">Escala: <?= $es_primaria_consolidado ? 'literal, promedio en escala 1-4 (AD=4, A=3, B=2, C=1). Alto rendimiento: promedio AD. Buen rendimiento: promedio A o B. Bajo rendimiento: promedio C.' : 'numérica 0-20. Alto rendimiento: promedio &gt;= 18. Buen rendimiento: promedio 11-17. Bajo rendimiento: promedio &lt; 11.' ?></p>
    <div class="tabla-scroll">
    <table class="table table-striped table-bordered">
        <thead>
            <tr><th>Estudiante</th><?php foreach ($consolidado['asignaturas'] as $asig): ?><th><?= htmlspecialchars($asig['nombre']) ?></th><?php endforeach; ?><th>Promedio general</th><th>Rendimiento</th><th>Boleta</th></tr>
        </thead>
        <tbody>
            <?php foreach ($consolidado['filas'] as $f): ?>
            <tr>
                <td><?= htmlspecialchars(nombreCompletoFase3($f['estudiante'])) ?></td>
                <?php foreach ($consolidado['asignaturas'] as $asig): ?>
                <?php $p = $f['promedios'][(int)$asig['id_asignatura']]; ?>
                <td><?= $p === null ? '—' : htmlspecialchars(number_format((float)$p['num'], 2) . ' (' . $p['literal'] . ')') ?></td>
                <?php endforeach; ?>
                <td><?= $f['general'] === null ? '—' : htmlspecialchars(number_format((float)$f['general']['num'], 2) . ' (' . $f['general']['literal'] . ')') ?></td>
                <td><?= etiquetaRendimiento($f['rendimiento']) ?></td>
                <td class="no-imprimir"><a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/boleta.php?id=<?= (int)$f['estudiante']['id_matricula'] ?>&periodo=<?= $id_periodo ?>">Ver boleta</a></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($consolidado['filas'])): ?>
            <tr><td colspan="<?= count($consolidado['asignaturas']) + 4 ?>" class="text-muted">Sin estudiantes matriculados activos en esta sección.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
<?php elseif ($tipo === 'consolidado'): ?>
<p class="text-muted">Elige sección y bimestre para ver el consolidado de notas.</p>
<?php endif; ?>

<?php if ($tipo === 'merito' && $merito !== null): ?>
<div class="documento">
    <h2 class="h5">Orden de mérito — <?= htmlspecialchars($seccion_elegida['nivel'] . ' - ' . $seccion_elegida['grado'] . ' ' . $seccion_elegida['nombre']) ?> · <?= (int)$periodo_elegido['bimestre'] ?>.° bimestre <?= (int)$seccion_elegida['anio'] ?></h2>
    <p class="text-muted">Promedio general ordenado de mayor a menor. Los promedios iguales comparten el mismo puesto y el siguiente puesto salta los empatados. Los estudiantes sin notas quedan al final, sin puesto.</p>
    <div class="tabla-scroll">
    <table class="table table-striped table-bordered">
        <thead><tr><th>Puesto</th><th>Estudiante</th><th>Promedio general</th><th>Rendimiento</th></tr></thead>
        <tbody>
            <?php foreach ($merito['filas'] as $f): ?>
            <tr>
                <td><?= $f['puesto'] === null ? '—' : (int)$f['puesto'] ?></td>
                <td><?= htmlspecialchars(nombreCompletoFase3($f['estudiante'])) ?></td>
                <td><?= $f['general'] === null ? '—' : htmlspecialchars(number_format((float)$f['general']['num'], 2) . ' (' . $f['general']['literal'] . ')') ?></td>
                <td><?= etiquetaRendimiento($f['rendimiento']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($merito['filas'])): ?>
            <tr><td colspan="4" class="text-muted">Sin estudiantes matriculados activos en esta sección.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
<?php elseif ($tipo === 'merito'): ?>
<p class="text-muted">Elige sección y bimestre para ver el orden de mérito.</p>
<?php endif; ?>

<?php if ($tipo === 'historial'): ?>
<form method="get" action="reportes.php" class="row g-2 mb-3 no-imprimir filtro-auto">
    <input type="hidden" name="tipo" value="historial">
    <div class="col-md-6">
        <label class="form-label" for="matricula">Estudiante</label>
        <select class="form-select" id="matricula" name="matricula">
            <option value="">Elige un estudiante</option>
            <?php foreach ($matriculas_historial as $mh): ?>
            <option value="<?= (int)$mh['id_matricula'] ?>"<?= $id_matricula === (int)$mh['id_matricula'] ? ' selected' : '' ?>><?= htmlspecialchars(nombreCompletoFase3($mh) . ' — ' . $mh['nivel'] . ' ' . $mh['grado'] . ' ' . $mh['seccion'] . ' (' . $mh['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Ver</button>
    </div>
</form>
<?php if ($historial !== null && $matricula_historial !== null): ?>
<div class="documento">
    <h2 class="h5">Historial del estudiante</h2>
    <p><strong><?= htmlspecialchars(nombreCompletoFase3($matricula_historial)) ?></strong> · <?= htmlspecialchars($matricula_historial['nivel'] . ' - ' . $matricula_historial['grado'] . ' ' . $matricula_historial['seccion']) ?> · Año <?= (int)$matricula_historial['anio'] ?> · Código <?= htmlspecialchars($matricula_historial['codigo'] ?? 'Sin código') ?></p>
    <?php foreach ($historial['bloques'] as $bloque): ?>
    <h3 class="h6"><?= (int)$bloque['periodo']['bimestre'] ?>.° bimestre</h3>
    <div class="tabla-scroll">
    <table class="table table-striped table-bordered">
        <thead><tr><th>Asignatura</th><th>Promedio</th><th>Rendimiento</th></tr></thead>
        <tbody>
            <?php foreach ($historial['asignaturas'] as $asig): ?>
            <?php $p = $bloque['promedios'][(int)$asig['id_asignatura']]; ?>
            <tr>
                <td><?= htmlspecialchars($asig['nombre']) ?></td>
                <td><?= $p === null ? '—' : htmlspecialchars(number_format((float)$p['num'], 2) . ' (' . $p['literal'] . ')') ?></td>
                <td><?= etiquetaRendimiento(rendimientoPromedio($p, $historial['nivel'])) ?></td>
            </tr>
            <?php endforeach; ?>
            <tr><td><strong>Promedio general del bimestre</strong></td><td><strong><?= $bloque['general'] === null ? '—' : htmlspecialchars(number_format((float)$bloque['general']['num'], 2) . ' (' . $bloque['general']['literal'] . ')') ?></strong></td><td><?= etiquetaRendimiento(rendimientoPromedio($bloque['general'], $historial['nivel'])) ?></td></tr>
        </tbody>
    </table>
    </div>
    <p class="text-muted">Asistencia del bimestre: asistió <?= (int)$bloque['asistencia']['asistio'] ?>, tardanzas <?= (int)$bloque['asistencia']['tardanza'] ?>, faltas <?= (int)$bloque['asistencia']['falta'] ?>, justificadas <?= (int)$bloque['asistencia']['justificada'] ?> (<?= (int)$bloque['asistencia']['total'] ?> días registrados).</p>
    <?php endforeach; ?>
</div>
<?php elseif ($id_matricula > 0): ?>
<p class="text-muted">Elige un estudiante para ver su historial.</p>
<?php endif; ?>
<?php endif; ?>

<?php if ($tipo === 'nomina'): ?>
<form method="get" action="reportes.php" class="row g-2 mb-3 no-imprimir filtro-auto">
    <input type="hidden" name="tipo" value="nomina">
    <div class="col-md-5">
        <label class="form-label" for="seccion-nomina">Sección</label>
        <select class="form-select" id="seccion-nomina" name="seccion">
            <option value="">Elige una sección</option>
            <?php foreach ($secciones as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $id_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Ver</button>
    </div>
</form>
<?php if ($nomina !== null && $seccion_elegida !== null): ?>
<div class="documento">
    <h2 class="h5">Nómina de matrícula — <?= htmlspecialchars($seccion_elegida['nivel'] . ' - ' . $seccion_elegida['grado'] . ' ' . $seccion_elegida['nombre']) ?> · Año <?= (int)$seccion_elegida['anio'] ?></h2>
    <p class="text-muted"><?= count($nomina) ?> estudiante<?= count($nomina) === 1 ? '' : 's' ?> con matrícula activa.</p>
    <div class="tabla-scroll">
    <table class="table table-striped table-bordered">
        <thead><tr><th>N.°</th><th>Estudiante</th><th>Documento</th><th>Sexo</th><th>Código de matrícula</th><th>Fecha</th><th>Habilitación</th></tr></thead>
        <tbody>
            <?php $n = 0; foreach ($nomina as $row): $n++; ?>
            <tr>
                <td><?= $n ?></td>
                <td><?= htmlspecialchars(nombreCompletoFase3($row)) ?></td>
                <td><?= htmlspecialchars($row['nro_documento']) ?></td>
                <td><?= $row['sexo'] === 'M' ? 'Masculino' : ($row['sexo'] === 'F' ? 'Femenino' : '—') ?></td>
                <td><?= htmlspecialchars($row['codigo'] ?? 'Sin código') ?></td>
                <td><?= htmlspecialchars(date('d/m/Y', strtotime($row['fecha_matricula']))) ?></td>
                <td><?= ($row['habilitacion'] ?? 'pendiente') === 'habilitado' ? 'Habilitado' : (($row['habilitacion'] ?? 'pendiente') === 'no_habilitado' ? 'No habilitado' : 'Pendiente') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($nomina)): ?>
            <tr><td colspan="7" class="text-muted">Sin matrículas activas en esta sección.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
<?php elseif ($id_seccion > 0): ?>
<p class="text-muted">Elige una sección para ver su nómina de matrícula.</p>
<?php endif; ?>
<?php endif; ?>

<?php if ($tipo === 'matriculas'): ?>
<form method="get" action="reportes.php" class="row g-2 mb-3 no-imprimir">
    <input type="hidden" name="tipo" value="matriculas">
    <div class="col-md-2">
        <label class="form-label" for="anio">Año</label>
        <select class="form-select" id="anio" name="anio">
            <option value="0">Todos</option>
            <?php foreach ($anios as $a): ?>
            <option value="<?= (int)$a['id_anio'] ?>"<?= $id_anio_filtro === (int)$a['id_anio'] ? ' selected' : '' ?>><?= (int)$a['anio'] ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="grado">Grado</label>
        <select class="form-select" id="grado" name="grado">
            <option value="0">Todos</option>
            <?php foreach ($grados as $g): ?>
            <option value="<?= (int)$g['id_grado'] ?>"<?= $id_grado_filtro === (int)$g['id_grado'] ? ' selected' : '' ?>><?= htmlspecialchars($g['nivel'] . ' - ' . $g['nombre']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="seccion-consulta">Sección</label>
        <select class="form-select" id="seccion-consulta" name="seccion">
            <option value="0">Todas</option>
            <?php foreach ($secciones_filtro as $s): ?>
            <option value="<?= (int)$s['id_seccion'] ?>"<?= $id_seccion === (int)$s['id_seccion'] ? ' selected' : '' ?>><?= htmlspecialchars($s['nivel'] . ' - ' . $s['grado'] . ' ' . $s['nombre'] . ' (' . $s['anio'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2 d-flex align-items-end">
        <button class="btn btn-primary" type="submit">Buscar</button>
    </div>
</form>
<?php if ($consulta !== null): ?>
<div class="documento">
    <h2 class="h5">Consulta de matrículas</h2>
    <p class="text-muted"><?= count($consulta) ?> matrícula<?= count($consulta) === 1 ? '' : 's' ?> para estos filtros.</p>
    <div class="tabla-scroll">
    <table class="table table-striped table-bordered">
        <thead><tr><th>Código</th><th>Estudiante</th><th>Grado y sección</th><th>Año</th><th>Fecha</th><th>Estado</th><th>Habilitación</th><th>Boleta</th></tr></thead>
        <tbody>
            <?php foreach ($consulta as $row): ?>
            <tr>
                <td><?= htmlspecialchars($row['codigo'] ?? 'Sin código') ?></td>
                <td><?= htmlspecialchars(nombreCompletoFase3($row)) ?><br><small class="text-muted"><?= htmlspecialchars($row['nro_documento']) ?></small></td>
                <td><?= htmlspecialchars($row['nivel'] . ' - ' . $row['grado'] . ' ' . $row['seccion']) ?></td>
                <td><?= (int)$row['anio'] ?></td>
                <td><?= htmlspecialchars(date('d/m/Y', strtotime($row['fecha_matricula']))) ?></td>
                <td><?= $row['estado'] === 'anulada' ? 'Anulada' : 'Activa' ?></td>
                <td><?= ($row['habilitacion'] ?? 'pendiente') === 'habilitado' ? 'Habilitado' : (($row['habilitacion'] ?? 'pendiente') === 'no_habilitado' ? 'No habilitado' : 'Pendiente') ?></td>
                <td class="no-imprimir"><a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>modulos/boleta.php?id=<?= (int)$row['id_matricula'] ?>">Ver boleta</a></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($consulta)): ?>
            <tr><td colspan="8" class="text-muted">Sin matrículas para estos filtros.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php require_once $base_app . '/includes/footer.php'; ?>
