<?php
// permisos.php — Catálogo y verificación de permisos.
// Los permisos van POR ROL, sin grupos: cada rol tiene su
// lista fija. Los permisos se cargan en la sesión al entrar.
// Si cambia el rol del usuario, cierra sesión y vuelve a
// entrar para que se recarguen.
function catalogoPermisos() {
    return [
        'Dashboard' => [
            'dashboard.ver' => 'Ver el dashboard',
        ],
        'Institución' => [
            'institucion.ver' => 'Ver los datos de la institución y el periodo',
            'institucion.editar' => 'Editar los datos de la institución y el periodo',
            'periodo.gestionar' => 'Gestionar el año escolar y sus periodos',
            'periodo.cerrar' => 'Cerrar y reabrir bimestres',
        ],
        'Usuarios' => [
            'usuarios.ver' => 'Ver usuarios',
            'usuarios.gestionar' => 'Crear y editar usuarios',
            'usuarios.restablecer' => 'Restablecer la clave de un usuario',
        ],
        'Estructura' => [
            'estructura.ver' => 'Ver niveles, grados y secciones',
            'estructura.gestionar' => 'Crear y editar niveles, grados y secciones',
        ],
        'Docentes' => [
            'docentes.ver' => 'Ver docentes',
            'docentes.gestionar' => 'Crear y editar docentes',
        ],
        'Asignaturas' => [
            'asignaturas.ver' => 'Ver asignaturas',
            'asignaturas.gestionar' => 'Crear y editar asignaturas',
            'horarios.ver' => 'Ver horarios',
            'horarios.gestionar' => 'Crear y editar horarios',
        ],
        'Estudiantes' => [
            'estudiantes.ver' => 'Ver estudiantes',
            'estudiantes.gestionar' => 'Crear y editar estudiantes',
        ],
        'Apoderados' => [
            'apoderados.ver' => 'Ver apoderados',
            'apoderados.gestionar' => 'Crear y editar apoderados',
        ],
        'Matrículas' => [
            'matriculas.ver' => 'Ver matrículas',
            'matriculas.gestionar' => 'Crear y anular matrículas',
            'constancia.ver' => 'Ver la constancia de matrícula',
        ],
        'Habilitación' => [
            'habilitacion.ver' => 'Ver el estado de habilitación de las matrículas',
            'habilitacion.gestionar' => 'Habilitar o no habilitar matrículas',
        ],
        'Notas' => [
            'notas.ver' => 'Ver notas',
            'notas.registrar' => 'Registrar notas',
            'cierre.cerrar' => 'Cerrar las notas registradas',
            'reapertura.solicitar' => 'Solicitar la reapertura de notas cerradas',
            'reapertura.ver' => 'Ver solicitudes de reapertura de notas',
            'reapertura.resolver' => 'Aprobar o rechazar solicitudes de reapertura',
        ],
        'Asistencia' => [
            'asistencia.ver' => 'Ver asistencia',
            'asistencia.registrar' => 'Registrar asistencia',
        ],
        'Consulta' => [
            'consulta.ver' => 'Ver mis notas, asistencia, horario y catálogo de cursos',
            'solicitud_matricula.solicitar' => 'Solicitar matrícula de un hijo',
            'solicitud_matricula.resolver' => 'Ver y resolver solicitudes de matrícula',
        ],
        'Reportes' => [
            'reportes.ver' => 'Ver reportes',
            'boleta.ver' => 'Ver la boleta de notas',
        ],
    ];
}

// Todos los códigos de permiso, en una sola lista.
function todosLosPermisos() {
    $todos = [];
    foreach (catalogoPermisos() as $modulo) {
        foreach ($modulo as $codigo => $texto) {
            $todos[] = $codigo;
        }
    }
    return $todos;
}

// Permisos de cada rol.
// La habilitación la gestiona Secretaría General; el director
// solo la ve; los demás roles no tienen permisos de habilitación.
// El año escolar y los bimestres los gestionan el director y
// Secretaría General; los datos de la institución, solo el
// director (institucion.editar). Cerrar y reabrir bimestres
// es solo del director (periodo.cerrar). Cerrar sus propias
// notas es solo del docente (cierre.cerrar); pedir que se
// reabran también (reapertura.solicitar). Resolver las
// solicitudes es del director y de Secretaría General
// (reapertura.resolver); el administrativo no ve ni resuelve
// solicitudes.
// Las notas y la asistencia las registra solo el docente; el
// director, Secretaría General y el administrativo solo las ven.
// Los reportes y la boleta los ven director, Secretaría General,
// administrativo y docente (el docente, solo sus secciones,
// controlado en el código de cada módulo). Apoderado y
// estudiante no tienen permisos de notas, asistencia ni
// reportes: su consulta es el portal de la Fase 4 (consulta.ver).
// Las solicitudes de matrícula las resuelve Secretaría General;
// el director las ve en solo lectura (el módulo lo controla
// por rol) y el apoderado solo solicita las de sus hijos.
function permisosPorRol($rol) {
    $mapa = [
        'director' => array_values(array_diff(todosLosPermisos(), ['habilitacion.gestionar', 'notas.registrar', 'asistencia.registrar', 'consulta.ver', 'solicitud_matricula.solicitar'])),
        'secretaria_general' => [
            'dashboard.ver',
            'institucion.ver',
            'periodo.gestionar',
            'usuarios.ver',
            'usuarios.gestionar',
            'usuarios.restablecer',
            'estructura.ver',
            'estructura.gestionar',
            'docentes.ver',
            'docentes.gestionar',
            'asignaturas.ver',
            'asignaturas.gestionar',
            'horarios.ver',
            'horarios.gestionar',
            'estudiantes.ver',
            'estudiantes.gestionar',
            'apoderados.ver',
            'apoderados.gestionar',
            'matriculas.ver',
            'matriculas.gestionar',
            'constancia.ver',
            'habilitacion.ver',
            'habilitacion.gestionar',
            'notas.ver',
            'reapertura.ver',
            'reapertura.resolver',
            'asistencia.ver',
            'solicitud_matricula.resolver',
            'reportes.ver',
            'boleta.ver',
        ],
        'administrativo' => [
            'dashboard.ver',
            'institucion.ver',
            'estructura.ver',
            'docentes.ver',
            'asignaturas.ver',
            'horarios.ver',
            'estudiantes.ver',
            'apoderados.ver',
            'matriculas.ver',
            'notas.ver',
            'asistencia.ver',
            'reportes.ver',
            'boleta.ver',
        ],
        'docente' => [
            'dashboard.ver',
            'docentes.ver',
            'asignaturas.ver',
            'horarios.ver',
            'notas.ver',
            'notas.registrar',
            'cierre.cerrar',
            'reapertura.solicitar',
            'reapertura.ver',
            'asistencia.ver',
            'asistencia.registrar',
            'reportes.ver',
            'boleta.ver',
        ],
        'apoderado' => [
            'dashboard.ver',
            'estudiantes.ver',
            'apoderados.ver',
            'constancia.ver',
            'consulta.ver',
            'solicitud_matricula.solicitar',
        ],
        'estudiante' => [
            'dashboard.ver',
            'estudiantes.ver',
            'constancia.ver',
            'consulta.ver',
        ],
    ];
    return $mapa[$rol] ?? ['dashboard.ver'];
}

// Permisos del usuario en sesión, cargados una vez desde su rol.
// Se vuelven a cargar si el rol en sesión cambió desde la
// última carga: con permisos obsoletos de otro rol, un director
// vería los campos de la institución bloqueados aunque su rol
// sí permite editarlos.
function cargarPermisosSesion($pdo) {
    $rol_actual = $_SESSION['rol'] ?? '';
    if (!isset($_SESSION['permisos']) || ($_SESSION['permisos_rol'] ?? null) !== $rol_actual) {
        $_SESSION['permisos'] = permisosPorRol($rol_actual);
        $_SESSION['permisos_rol'] = $rol_actual;
    }
    return $_SESSION['permisos'];
}

// ¿El rol en sesión permite hacer esto?
function tienePermiso($pdo, $permiso) {
    cargarPermisosSesion($pdo);
    return in_array($permiso, $_SESSION['permisos'] ?? [], true);
}

// Redirige al dashboard si el rol en sesión no tiene el permiso.
function exigirPermiso($pdo, $permiso) {
    if (!tienePermiso($pdo, $permiso)) {
        header('Location: ' . BASE_URL . 'dashboard.php');
        exit;
    }
}

// Rol de la sesión.
// El rol sale de la sesión, y si falta se lee una vez de la base.
function rolSesion($pdo) {
    $rol = $_SESSION['rol'] ?? '';
    if ($rol === '') {
        $stmt = $pdo->prepare('SELECT rol FROM tb_usuario WHERE id_usuario = ? LIMIT 1');
        $stmt->execute([(int)($_SESSION['id_usuario'] ?? 0)]);
        $fila = $stmt->fetch();
        if ($fila) {
            $rol = $fila['rol'] ?? $rol;
            $_SESSION['rol'] = $rol;
        }
    }
    return [$rol];
}
