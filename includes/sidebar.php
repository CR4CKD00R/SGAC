<?php
// sidebar.php — Menú lateral del sistema, por secciones.
// $menu_activo indica la opción marcada. Los enlaces usan
// rutas reales; el .htaccess ofrece además URLs limpias.
// Cada sección se abre y se cierra con su flecha; la sección
// de la página actual arranca abierta. Cada opción lleva el
// permiso que la muestra: sin ese permiso no se ve.
require_once __DIR__ . '/permisos.php';
if (!isset($pdo)) {
    try {
        require_once __DIR__ . '/../config/database.php';
        $pdo = conectarBD();
    } catch (Exception $e) {
        $pdo = null;
    }
}
$menu = [
    ['tipo' => 'enlace', 'url' => 'dashboard.php', 'texto' => 'Dashboard', 'clave' => 'inicio', 'icono' => 'bi-speedometer2', 'permiso' => 'dashboard.ver'],
    ['tipo' => 'grupo', 'titulo' => 'Consulta', 'icono' => 'bi-eye', 'opciones' => [
        ['url' => 'modulos/mis_hijos.php', 'texto' => (($_SESSION['rol'] ?? '') === 'estudiante' ? 'Mi información' : 'Mis hijos'), 'clave' => 'mis_hijos', 'icono' => 'bi-people', 'permiso' => 'consulta.ver'],
        ['url' => 'modulos/mis_notas.php', 'texto' => 'Mis notas', 'clave' => 'mis_notas', 'icono' => 'bi-journal-text', 'permiso' => 'consulta.ver'],
        ['url' => 'modulos/mi_asistencia.php', 'texto' => 'Mi asistencia', 'clave' => 'mi_asistencia', 'icono' => 'bi-check2-square', 'permiso' => 'consulta.ver'],
        ['url' => 'modulos/mi_horario.php', 'texto' => 'Mi horario', 'clave' => 'mi_horario', 'icono' => 'bi-calendar-week', 'permiso' => 'consulta.ver'],
        ['url' => 'modulos/catalogo_cursos.php', 'texto' => 'Catálogo de cursos', 'clave' => 'catalogo', 'icono' => 'bi-journal-bookmark', 'permiso' => 'consulta.ver'],
        ['url' => 'modulos/solicitar_matricula.php', 'texto' => 'Solicitar matrícula', 'clave' => 'solicitar_matricula', 'icono' => 'bi-journal-plus', 'permiso' => 'solicitud_matricula.solicitar'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Institución', 'icono' => 'bi-building', 'opciones' => [
        ['url' => 'modulos/institucion.php', 'texto' => 'Institución y Periodo', 'clave' => 'institucion', 'icono' => 'bi-building', 'permiso' => 'institucion.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Usuarios', 'icono' => 'bi-people', 'opciones' => [
        ['url' => 'modulos/usuarios.php', 'texto' => 'Usuarios', 'clave' => 'usuarios', 'icono' => 'bi-people', 'permiso' => 'usuarios.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Estructura', 'icono' => 'bi-diagram-3', 'opciones' => [
        ['url' => 'modulos/estructura.php', 'texto' => 'Estructura', 'clave' => 'estructura', 'icono' => 'bi-diagram-3', 'permiso' => 'estructura.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Docentes', 'icono' => 'bi-person-badge', 'opciones' => [
        ['url' => 'modulos/docentes.php', 'texto' => 'Docentes', 'clave' => 'docentes', 'icono' => 'bi-person-badge', 'permiso' => 'docentes.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Asignaturas', 'icono' => 'bi-journal-bookmark', 'opciones' => [
        ['url' => 'modulos/asignaturas.php', 'texto' => 'Asignaturas y Horarios', 'clave' => 'asignaturas', 'icono' => 'bi-journal-bookmark', 'permiso' => 'asignaturas.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Estudiantes', 'icono' => 'bi-mortarboard', 'opciones' => [
        ['url' => 'modulos/estudiantes.php', 'texto' => 'Estudiantes y Apoderados', 'clave' => 'estudiantes', 'icono' => 'bi-mortarboard', 'permiso' => 'estudiantes.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Matrículas', 'icono' => 'bi-journal-check', 'opciones' => [
        ['url' => 'modulos/matriculas.php', 'texto' => 'Matrículas', 'clave' => 'matriculas', 'icono' => 'bi-journal-check', 'permiso' => 'matriculas.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Solicitudes', 'icono' => 'bi-inbox', 'opciones' => [
        ['url' => 'modulos/solicitudes_matricula.php', 'texto' => 'Solicitudes de matrícula', 'clave' => 'solicitudes_matricula', 'icono' => 'bi-inbox', 'permiso' => 'solicitud_matricula.resolver', 'roles' => ['director']],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Validación y Habilitación', 'icono' => 'bi-patch-check', 'opciones' => [
        ['url' => 'modulos/habilitacion.php', 'texto' => 'Habilitación de Matrículas', 'clave' => 'habilitacion', 'icono' => 'bi-patch-check', 'permiso' => 'habilitacion.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Notas', 'icono' => 'bi-journal-text', 'opciones' => [
        ['url' => 'modulos/notas.php', 'texto' => 'Notas', 'clave' => 'notas', 'icono' => 'bi-journal-text', 'permiso' => 'notas.ver'],
        ['url' => 'modulos/reaperturas.php', 'texto' => 'Reapertura de Notas', 'clave' => 'reaperturas', 'icono' => 'bi-arrow-counterclockwise', 'permiso' => 'reapertura.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Asistencia', 'icono' => 'bi-check2-square', 'opciones' => [
        ['url' => 'modulos/asistencia.php', 'texto' => 'Asistencia', 'clave' => 'asistencia', 'icono' => 'bi-check2-square', 'permiso' => 'asistencia.ver'],
    ]],
    ['tipo' => 'grupo', 'titulo' => 'Reportes', 'icono' => 'bi-file-earmark-bar-graph', 'opciones' => [
        ['url' => 'modulos/reportes.php', 'texto' => 'Reportes', 'clave' => 'reportes', 'icono' => 'bi-file-earmark-bar-graph', 'permiso' => 'reportes.ver'],
    ]],
];
?>
<nav class="menu-lateral">
    <div class="menu-cabecera">
        <span class="menu-logo"><i class="bi bi-mortarboard-fill"></i></span>
        <span class="menu-titulo"><strong>Colegio 001</strong><small>José Lishner Tudela</small></span>
    </div>
    <p class="menu-etiqueta">Módulos autorizados</p>
<?php foreach ($menu as $item): ?>
    <?php if ($item['tipo'] === 'enlace'): ?>
        <?php if ($item['permiso'] === '' || tienePermiso($pdo, $item['permiso'])): ?>
    <a href="<?= BASE_URL . $item['url'] ?>" class="grupo-titulo<?= ($menu_activo ?? '') === $item['clave'] ? ' activo' : '' ?>"><i class="bi <?= $item['icono'] ?>"></i><span><?= strtoupper($item['texto']) ?></span></a>
        <?php endif; ?>
    <?php else: ?>
        <?php $opciones = []; $rol_menu = $_SESSION['rol'] ?? ''; foreach ($item['opciones'] as $opcion) { if ($opcion['permiso'] === '' || tienePermiso($pdo, $opcion['permiso']) || (!empty($opcion['roles']) && in_array($rol_menu, $opcion['roles'], true))) { $opciones[] = $opcion; } } ?>
        <?php if (!empty($opciones)): ?>
        <?php $abierto = false; foreach ($opciones as $opcion) { if (($menu_activo ?? '') === $opcion['clave']) { $abierto = true; } } ?>
    <div class="grupo-menu<?= $abierto ? ' abierto' : ' cerrado' ?>">
        <button type="button" class="grupo-titulo"><i class="bi <?= $item['icono'] ?>"></i><span><?= strtoupper($item['titulo']) ?></span><i class="bi bi-chevron-down flecha"></i></button>
        <div class="submenu">
            <?php foreach ($opciones as $opcion): ?>
            <a href="<?= BASE_URL . $opcion['url'] ?>" class="<?= ($menu_activo ?? '') === $opcion['clave'] ? 'activo' : '' ?>"><i class="bi <?= $opcion['icono'] ?>"></i><?= $opcion['texto'] ?></a>
            <?php endforeach; ?>
        </div>
    </div>
        <?php endif; ?>
    <?php endif; ?>
<?php endforeach; ?>
</nav>
<main class="contenido">
