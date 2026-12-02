<?php
// dashboard.php — Pantalla inicial tras el login.
// Muestra los datos de la institución y sus indicadores.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/permisos.php';
require_once __DIR__ . '/includes/academico_fase3.php';
require_once __DIR__ . '/includes/consulta.php';
exigirLogin();

$pdo = conectarBD();

// Ejecuta un conteo y devuelve null si la consulta falla
// (por ejemplo, por una columna que aún no existe).
function contarSeguro($pdo, $sql, $params = []) {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }
}

$institucion = false;
try {
    $stmt = $pdo->prepare('SELECT codigo_modular, codigo_local, nombre, direccion, telefono, correo FROM tb_institucion LIMIT 1');
    $stmt->execute();
    $institucion = $stmt->fetch();
} catch (PDOException $e) {
    // Sin la columna codigo_local (base anterior a la v2l),
    // se muestra la tarjeta sin el código de local.
    try {
        $stmt = $pdo->prepare('SELECT codigo_modular, nombre, direccion, telefono, correo FROM tb_institucion LIMIT 1');
        $stmt->execute();
        $institucion = $stmt->fetch();
    } catch (PDOException $e) {
        $institucion = false;
    }
}

// Estudiantes matriculados: matrículas activas.
$matriculados = 0;
$total = contarSeguro($pdo, "SELECT COUNT(*) FROM tb_matricula WHERE estado = 'activa'");
$matriculados = (int)($total ?? 0);

// Docentes activos: usuarios con rol docente.
$docentes = 0;
$total = contarSeguro($pdo, "SELECT COUNT(*) FROM tb_usuario WHERE rol = 'docente' AND estado = 1");
$docentes = (int)($total ?? 0);

// Vacantes disponibles: capacidad total de las secciones menos
// los matriculados. Sin secciones, queda en 0.
$vacantes = 0;
$capacidad = contarSeguro($pdo, 'SELECT COALESCE(SUM(capacidad_max), 0) FROM tb_seccion');
if ($capacidad !== null) {
    $vacantes = max(0, (int)$capacidad - $matriculados);
}

// Asistencia de hoy: porcentaje de presentes sobre las
// asistencias registradas hoy. Sin datos, "Sin datos".
$asistencia_hoy = null;
$total = contarSeguro($pdo, 'SELECT COUNT(*) FROM tb_asistencia WHERE fecha = CURDATE()');
if ($total !== null && (int)$total > 0) {
    $presentes = contarSeguro($pdo, "SELECT COUNT(*) FROM tb_asistencia WHERE fecha = CURDATE() AND estado_asistencia = 'asistio'");
    if ($presentes !== null) {
        $asistencia_hoy = round(((int)$presentes / (int)$total) * 100);
    }
}

// Estudiantes en alerta de inasistencia mayor al 30 % en el
// año vigente: la misma lista que abre «Ver asistencia».
$estudiantes_alerta = 0;
if (tienePermiso($pdo, 'asistencia.ver')) {
    $estudiantes_alerta = count(estudiantesEnAlertaAnio($pdo));
}

// Bimestre en curso del año vigente, contra la fecha de hoy.
$bimestre_actual = bimestreActual($pdo);

// Matrículas pendientes de habilitación: activas y aún sin
// decisión de Secretaría General.
$pendientes_habilitacion = 0;
$total = contarSeguro($pdo, "SELECT COUNT(*) FROM tb_matricula WHERE estado = 'activa' AND habilitacion = 'pendiente'");
$pendientes_habilitacion = (int)($total ?? 0);

// Año escolar vigente, si ya hay periodo configurado.
$periodo_vigente = 'Sin periodo vigente';
$anio_vigente = contarSeguro($pdo, 'SELECT MAX(anio) FROM tb_anio_escolar WHERE vigente = 1');
if ($anio_vigente !== null) {
    $periodo_vigente = 'Año ' . $anio_vigente;
    $bimestres = contarSeguro($pdo, 'SELECT COUNT(*) FROM tb_periodo p JOIN tb_anio_escolar a ON a.id_anio = p.id_anio WHERE a.anio = ?', [$anio_vigente]);
    if ($bimestres !== null && (int)$bimestres > 0) {
        $periodo_vigente .= ' · ' . (int)$bimestres . ' bimestre' . ((int)$bimestres === 1 ? '' : 's');
    }
}

$rol = $_SESSION['rol'] ?? '';
$es_consulta = in_array($rol, ['apoderado', 'estudiante'], true);

// Rendimiento de cada hijo (apoderado) o propio (estudiante):
// promedio general del último bimestre con notas y porcentaje
// de asistencia del año vigente, por su matrícula activa.
$rendimiento_consulta = [];
if ($es_consulta) {
    try {
        foreach (estudiantesVisiblesConsulta($pdo) as $est_c) {
            $mat_c = matriculaActivaVigente($pdo, (int)$est_c['id_estudiante']);
            $prom_c = null;
            $periodo_prom_c = null;
            $asis_c = null;
            if ($mat_c !== null) {
                $ult_c = ultimoPeriodoConNotas($pdo, (int)$mat_c['id_matricula']);
                if ($ult_c !== null) {
                    $prom_c = promedioGeneralMatricula($pdo, (int)$mat_c['id_matricula'], (int)$ult_c['id_periodo'], $mat_c['nivel']);
                    $periodo_prom_c = $ult_c;
                }
                $asis_c = porcentajeAsistenciaMatricula($pdo, (int)$mat_c['id_matricula'], null);
            }
            $rendimiento_consulta[] = ['estudiante' => $est_c, 'matricula' => $mat_c, 'promedio' => $prom_c, 'periodo' => $periodo_prom_c, 'asistencia' => $asis_c];
        }
    } catch (PDOException $e) {
        $rendimiento_consulta = [];
    }
}

$titulo_pagina = 'Dashboard';
$menu_activo = 'inicio';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>
<h1>Panel Principal</h1>
<p class="texto-secundario">Bienvenido, <?= htmlspecialchars($_SESSION['nombres'] ?? '') ?>.</p>

<?php if ($institucion): ?>
<div class="card tarjeta-institucion"><div class="card-body">
    <h2 class="h5"><?= htmlspecialchars($institucion['nombre']) ?></h2>
    <p class="mb-1">Código modular: <strong><?= htmlspecialchars($institucion['codigo_modular']) ?></strong><?php if (!empty($institucion['codigo_local'])): ?> · Código de local: <strong><?= htmlspecialchars($institucion['codigo_local']) ?></strong><?php endif; ?> · Tumbes</p>
    <p class="mb-1">Periodo vigente: <strong><?= htmlspecialchars($periodo_vigente) ?></strong></p>
    <?php if ($bimestre_actual !== null): ?>
    <p class="mb-0"><?= $bimestre_actual['texto'] !== null ? htmlspecialchars($bimestre_actual['etiqueta']) . ': <strong>' . htmlspecialchars($bimestre_actual['texto']) . '</strong>' : '<strong>' . htmlspecialchars($bimestre_actual['etiqueta']) . '</strong>' ?></p>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<?php if (!$es_consulta): ?>
<div class="row g-3 indicadores">
    <div class="col-md-3 col-6">
        <div class="card tarjeta-indicador"><div class="card-body">
            <i class="bi bi-people indicador-icono"></i>
            <div class="indicador-numero"><?= $matriculados ?></div>
            <div class="indicador-etiqueta">Estudiantes matriculados</div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card tarjeta-indicador"><div class="card-body">
            <i class="bi bi-person-video3 indicador-icono"></i>
            <div class="indicador-numero"><?= $docentes ?></div>
            <div class="indicador-etiqueta">Docentes activos</div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card tarjeta-indicador"><div class="card-body">
            <i class="bi bi-door-open indicador-icono"></i>
            <div class="indicador-numero"><?= $vacantes ?></div>
            <div class="indicador-etiqueta">Vacantes disponibles</div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card tarjeta-indicador"><div class="card-body">
            <i class="bi bi-check2-square indicador-icono"></i>
            <div class="indicador-numero"><?= $asistencia_hoy === null ? 'Sin datos' : $asistencia_hoy . '%' ?></div>
            <div class="indicador-etiqueta">Asistencia de hoy</div>
        </div></div>
    </div>
</div>
<?php if (tienePermiso($pdo, 'habilitacion.ver') && $pendientes_habilitacion > 0): ?>
<div class="alert alert-warning">Hay <strong><?= $pendientes_habilitacion ?></strong> matrícula<?= $pendientes_habilitacion === 1 ? '' : 's' ?> pendiente<?= $pendientes_habilitacion === 1 ? '' : 's' ?> de habilitación.</div>
<?php endif; ?>
<?php if (tienePermiso($pdo, 'asistencia.ver') && $estudiantes_alerta > 0): ?>
<div class="alert alert-danger">Hay <strong><?= $estudiantes_alerta ?></strong> estudiante<?= $estudiantes_alerta === 1 ? '' : 's' ?> con más del 30 % de inasistencias en el año vigente. <a href="<?= BASE_URL ?>modulos/asistencia.php?alerta=1">Ver asistencia</a></div>
<?php endif; ?>
<?php endif; ?>

<?php if ($es_consulta): ?>
<h2 class="h5 titulo-seccion">Mi rendimiento</h2>
<div class="row g-3">
    <?php foreach ($rendimiento_consulta as $rc): ?>
    <div class="col-md-6">
        <div class="card modulo-tarjeta"><div class="card-body">
            <h3 class="h5"><?= htmlspecialchars(nombreCompletoFase3($rc['estudiante'])) ?></h3>
            <?php if ($rc['matricula'] === null): ?>
            <p>Sin matrícula activa en el año vigente.</p>
            <?php else: ?>
            <p class="mb-1"><?= htmlspecialchars($rc['matricula']['nivel'] . ' - ' . $rc['matricula']['grado'] . ' ' . $rc['matricula']['seccion']) ?> · Matrícula <?= htmlspecialchars($rc['matricula']['codigo'] ?? '') ?></p>
            <p class="mb-1">Promedio general<?= $rc['periodo'] !== null ? ' (' . (int)$rc['periodo']['bimestre'] . '.° bimestre)' : '' ?>: <strong><?= $rc['promedio'] === null ? 'Sin notas registradas.' : htmlspecialchars(number_format((float)$rc['promedio']['num'], 2) . ' (' . $rc['promedio']['literal'] . ')') ?></strong></p>
            <p class="mb-0">Asistencia del año: <strong><?= $rc['asistencia'] === null || $rc['asistencia']['porcentaje'] === null ? 'Sin registros.' : htmlspecialchars(number_format((float)$rc['asistencia']['porcentaje'], 1) . '%') ?></strong><?php if ($rc['asistencia'] !== null && $rc['asistencia']['alerta']): ?> <span class="badge bg-danger">MÁS DEL 30 % DE FALTAS</span><?php endif; ?></p>
            <?php endif; ?>
        </div></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($rendimiento_consulta)): ?>
    <div class="col-12"><p class="text-muted">Tu cuenta no está vinculada a ningún estudiante.</p></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<h2 class="h5 titulo-seccion">Módulos</h2>
<div class="row g-3">
    <?php if (tienePermiso($pdo, 'consulta.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-blue"><i class="bi bi-people"></i></span>
            <h3 class="h5"><?= $rol === 'estudiante' ? 'Mi información' : 'Mis hijos' ?></h3>
            <p><?= $rol === 'estudiante' ? 'Tu matrícula vigente y tus consultas.' : 'Tus hijos vinculados, con su grado, sección y turno.' ?></p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/mis_hijos.php">Abrir</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-purple"><i class="bi bi-journal-text"></i></span>
            <h3 class="h5">Mis notas</h3>
            <p>Notas por bimestre, con promedios por asignatura.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/mis_notas.php">Abrir</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-green"><i class="bi bi-check2-square"></i></span>
            <h3 class="h5">Mi asistencia</h3>
            <p>Asistencia por bimestre y alerta de inasistencia.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/mi_asistencia.php">Abrir</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-amber"><i class="bi bi-calendar-week"></i></span>
            <h3 class="h5">Mi horario</h3>
            <p>Horario semanal de lunes a viernes, según el turno de tu sección.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/mi_horario.php">Abrir</a>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-slate"><i class="bi bi-journal-bookmark"></i></span>
            <h3 class="h5">Catálogo de cursos</h3>
            <p>Asignaturas del grado, con docente y horas semanales.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/catalogo_cursos.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'solicitud_matricula.solicitar')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-red"><i class="bi bi-journal-plus"></i></span>
            <h3 class="h5">Solicitar matrícula</h3>
            <p>Solicita la matrícula de un hijo sin matrícula activa.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/solicitar_matricula.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'solicitud_matricula.resolver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-amber"><i class="bi bi-inbox"></i></span>
            <h3 class="h5">Solicitudes de matrícula</h3>
            <p>Solicitudes de los apoderados, para aprobar o rechazar.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/solicitudes_matricula.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'institucion.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-blue"><i class="bi bi-building"></i></span>
            <h3 class="h5">Institución y Periodo</h3>
            <p>Datos de la institución, año escolar y bimestres.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/institucion.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'usuarios.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-purple"><i class="bi bi-people"></i></span>
            <h3 class="h5">Usuarios</h3>
            <p>Cuentas de acceso de los 6 roles de la institución.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/usuarios.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'estructura.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-slate"><i class="bi bi-diagram-3"></i></span>
            <h3 class="h5">Estructura</h3>
            <p>Niveles, grados y secciones con su capacidad máxima.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/estructura.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'docentes.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-green"><i class="bi bi-person-badge"></i></span>
            <h3 class="h5">Docentes</h3>
            <p>Personal docente y su cuenta de acceso.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/docentes.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'asignaturas.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-amber"><i class="bi bi-journal-bookmark"></i></span>
            <h3 class="h5">Asignaturas y Horarios</h3>
            <p>Asignaturas por grado y horario semanal por sección.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/asignaturas.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'estudiantes.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-blue"><i class="bi bi-mortarboard"></i></span>
            <h3 class="h5">Estudiantes y Apoderados</h3>
            <p>Directorio de estudiantes y registro de apoderados.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/estudiantes.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'matriculas.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-red"><i class="bi bi-journal-check"></i></span>
            <h3 class="h5">Matrículas</h3>
            <p>Matrícula por estudiante y año, con su constancia.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/matriculas.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'notas.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-purple"><i class="bi bi-journal-text"></i></span>
            <h3 class="h5">Notas</h3>
            <p>Notas por asignatura y bimestre, con promedios y conclusiones descriptivas.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/notas.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'asistencia.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-green"><i class="bi bi-check2-square"></i></span>
            <h3 class="h5">Asistencia</h3>
            <p>Control diario de asistencia y alerta de inasistencia mayor al 30 %.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/asistencia.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if (tienePermiso($pdo, 'reportes.ver')): ?>
    <div class="col-md-4">
        <div class="card modulo-tarjeta"><div class="card-body">
            <span class="modulo-icono ic-amber"><i class="bi bi-file-earmark-bar-graph"></i></span>
            <h3 class="h5">Reportes</h3>
            <p>Boleta bimestral, consolidado, historial, orden de mérito y nómina.</p>
            <a class="btn btn-primary" href="<?= BASE_URL ?>modulos/reportes.php">Abrir</a>
        </div></div>
    </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
