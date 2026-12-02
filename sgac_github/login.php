<?php
// login.php — Inicio de sesión del sistema.
// Pide rol, usuario y clave. Al entrar, regenera el id de
// sesión y carga los permisos del rol.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/permisos.php';

if (usuarioAutenticado()) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}

$error = '';
$segundos_bloqueo = 0;
$rol = $_POST['rol'] ?? '';
$usuario = trim($_POST['usuario'] ?? '');
$nombre_institucion = '';

// Nombre de la institución para el título.
try {
    $pdo = conectarBD();
    $stmt = $pdo->prepare('SELECT nombre FROM tb_institucion LIMIT 1');
    $stmt->execute();
    $fila = $stmt->fetch();
    if ($fila) {
        $nombre_institucion = $fila['nombre'];
    }
} catch (PDOException $e) {
    $nombre_institucion = '';
}

// Cronómetro del bloqueo: si la IP está bloqueada, el login
// muestra cuánto falta para poder intentar de nuevo.
if (isset($pdo)) {
    $segundos_bloqueo = segundosBloqueoLogin($pdo, ipCliente());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Sesión no válida. Vuelve a intentarlo.';
    } elseif ($usuario === '' || ($_POST['clave'] ?? '') === '' || !isset(rolesSistema()[$rol])) {
        $error = 'Completa el rol, el usuario y la clave.';
    } else {
        $clave = $_POST['clave'];
        try {
            $pdo = conectarBD();
            $ip = ipCliente();
            if (intentoLoginBloqueado($pdo, $ip)) {
                $segundos_bloqueo = segundosBloqueoLogin($pdo, $ip);
            } else {
                $stmt = $pdo->prepare('SELECT id_usuario, username, nombres, clave_hash, rol, estado FROM tb_usuario WHERE username = ? AND rol = ? LIMIT 1');
                $stmt->execute([$usuario, $rol]);
                $fila = $stmt->fetch();
                if ($fila && (int)$fila['estado'] === 1 && password_verify($clave, $fila['clave_hash'])) {
                    registrarIntentoLogin($pdo, $ip, true);
                    session_regenerate_id(true);
                    $_SESSION['id_usuario'] = (int)$fila['id_usuario'];
                    $_SESSION['usuario'] = $fila['username'];
                    $_SESSION['nombres'] = trim((string)($fila['nombres'] ?? '')) !== '' ? $fila['nombres'] : $fila['username'];
                    $_SESSION['rol'] = $fila['rol'];
                    // Los permisos se recargan siempre al entrar:
                    // una sesión anterior con permisos de otro rol
                    // (o de una versión anterior) no se arrastra.
                    unset($_SESSION['permisos'], $_SESSION['permisos_rol']);
                    cargarPermisosSesion($pdo);
                    header('Location: ' . BASE_URL . 'dashboard.php');
                    exit;
                }
                registrarIntentoLogin($pdo, $ip, false);
                $segundos_bloqueo = segundosBloqueoLogin($pdo, $ip);
                $error = $segundos_bloqueo > 0 ? '' : 'Rol, usuario o clave incorrectos.';
            }
        } catch (PDOException $e) {
            $error = 'No se pudo conectar con la base de datos.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrar - <?= APP_NOMBRE_LARGO ?></title>
<link href="<?= BASE_URL ?>css/bootstrap.min.css" rel="stylesheet">
<link href="<?= BASE_URL ?>css/bootstrap-icons.min.css" rel="stylesheet">
<link rel="icon" type="image/png" href="<?= BASE_URL ?>img/favicon.png">
<link href="<?= BASE_URL ?>css/estilos.css<?= versionArchivo('css/estilos.css') ?>" rel="stylesheet">
</head>
<body>
<div class="login-pagina">
    <div class="login-doble">
        <div class="login-izq">
            <span class="escudo-pill"><img src="<?= BASE_URL ?>img/escudo.png" alt="Escudo de la institución"></span>
            <span class="login-insignia">I.E. N.º 001 • TUMBES</span>
            <h1><?= htmlspecialchars($nombre_institucion !== '' ? $nombre_institucion : APP_NOMBRE_LARGO) ?></h1>
            <p class="login-descripcion">Sistema de Gestión Académica y Administrativa (SGAC) para el control integral de matrícula, evaluación CNEB, asistencia y horarios escolares.</p>
            <div class="login-turnos">
                <div class="login-turno"><b>Turno Mañana</b><span>08:00–13:00 · Recreo 10:00–10:15</span></div>
                <div class="login-turno"><b>Turno Tarde</b><span>13:30–18:30 · Recreo 16:15–16:30</span></div>
            </div>
            <p class="login-pie-izq">Control por roles • PHP + MySQL • Año 2026</p>
        </div>
        <div class="login-der">
            <span class="login-ojo">Portal Institucional</span>
            <h2>Iniciar Sesión</h2>
            <p class="login-sub">Accede con tu perfil institucional</p>
            <div class="login-chips">
                <?php foreach (rolesSistema() as $valor => $etiqueta): ?>
                <button type="button" class="login-chip<?= $rol === $valor ? ' activo' : '' ?>" data-rol="<?= $valor ?>"><?= $etiqueta ?></button>
                <?php endforeach; ?>
            </div>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($segundos_bloqueo > 0): ?>
                <div class="alert alert-warning">Demasiados intentos. Podrás intentar de nuevo en <span id="cuenta-regresiva" data-segundos="<?= (int)$segundos_bloqueo ?>"><?= formatoCuentaRegresiva($segundos_bloqueo) ?></span>.</div>
            <?php endif; ?>
            <form method="post" action="login.php" id="form-login">
                <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                <div class="mb-3">
                    <label class="form-label" for="rol"><i class="bi bi-people"></i> Perfil de Acceso</label>
                    <select class="form-select" id="rol" name="rol" required autofocus>
                        <option value="">Elige tu rol</option>
                        <?php foreach (rolesSistema() as $valor => $etiqueta): ?>
                        <option value="<?= $valor ?>"<?= $rol === $valor ? ' selected' : '' ?>><?= $etiqueta ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="usuario"><i class="bi bi-person-badge"></i> Usuario o DNI</label>
                    <input class="form-control" type="text" id="usuario" name="usuario" value="<?= htmlspecialchars($usuario) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="clave"><i class="bi bi-lock"></i> Contraseña</label>
                    <div class="input-group">
                        <input class="form-control" type="password" id="clave" name="clave" required>
                        <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave" title="Mostrar clave">👁</button>
                    </div>
                </div>
                <button class="btn btn-primary w-100" type="submit"><i class="bi bi-box-arrow-in-right"></i> Ingresar al Portal</button>
            </form>
            <div class="login-pie-der"><span>Metodología XP • SGAC v2q</span><span><span class="en-linea">●</span> En línea</span></div>
        </div>
    </div>
</div>
<script src="<?= BASE_URL ?>js/app.js<?= versionArchivo('js/app.js') ?>"></script>
</body>
</html>
