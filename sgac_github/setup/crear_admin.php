<?php
// crear_admin.php — Crea el director.
// La institución ya viene precargada por 01_esquema_basico.sql
// (I.E. N.º 001 José Lishner Tudela); aquí solo se crea su
// cuenta de director. Usar una sola vez después de importar
// el esquema y luego eliminar la carpeta setup/ del servidor.
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$mensaje = '';
$error = '';
$usuario = '';
try {
    $pdo = conectarBD();
    $stmt = $pdo->prepare('SELECT nombre FROM tb_institucion LIMIT 1');
    $stmt->execute();
    $institucion = $stmt->fetch();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!validarCsrf($_POST['csrf_token'] ?? '')) {
            $error = 'Sesión no válida. Vuelve a intentarlo.';
        } else {
            $usuario = trim($_POST['usuario'] ?? '');
            $clave = $_POST['clave'] ?? '';
            if ($usuario === '' || strlen($clave) < 8) {
                $error = 'Completa el usuario. La clave debe tener 8 caracteres como mínimo.';
            } else {
                $stmt = $pdo->prepare('SELECT id_usuario FROM tb_usuario WHERE username = ? LIMIT 1');
                $stmt->execute([$usuario]);
                if ($stmt->fetch()) {
                    $error = 'Ese usuario ya existe.';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO tb_usuario (username, clave_hash, rol, estado) VALUES (?, ?, ?, 1)');
                    $stmt->execute([$usuario, password_hash($clave, PASSWORD_DEFAULT), 'director']);
                    $mensaje = 'Director creado. Ya puedes entrar con el login. Elimina la carpeta setup/ del servidor.';
                }
            }
        }
    }
} catch (PDOException $e) {
    $error = 'No se pudo conectar con la base de datos. Revisa config/database.php.';
}
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Crear director - <?= APP_NOMBRE ?></title>
<link href="../css/bootstrap.min.css" rel="stylesheet">
<link href="../css/bootstrap-icons.min.css" rel="stylesheet">
<link rel="icon" type="image/png" href="../img/favicon.png">
<link href="../css/estilos.css" rel="stylesheet">
</head>
<body>
<div class="login-pagina">
    <div class="card login-tarjeta">
        <div class="card-body">
            <h1 class="h4 text-center">Crear el director</h1>
            <?php if (isset($institucion['nombre'])): ?>
            <p class="text-center"><?= htmlspecialchars($institucion['nombre']) ?></p>
            <?php endif; ?>
            <?php if ($mensaje !== ''): ?>
                <div class="alert alert-success"><?= htmlspecialchars($mensaje) ?></div>
                <p>Usuario director: <strong><?= htmlspecialchars($usuario) ?></strong></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($mensaje === ''): ?>
            <form method="post" action="crear_admin.php">
                <input type="hidden" name="csrf_token" value="<?= tokenCsrf() ?>">
                <div class="mb-3">
                    <label class="form-label" for="usuario">Usuario director</label>
                    <input class="form-control" type="text" id="usuario" name="usuario" value="<?= htmlspecialchars($usuario) ?>" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="clave">Clave (8 caracteres como mínimo)</label>
                    <div class="input-group">
                        <input class="form-control" type="password" id="clave" name="clave" minlength="8" required>
                        <button class="btn btn-outline-secondary ver-clave" type="button" data-objetivo="clave" title="Mostrar clave">👁</button>
                    </div>
                </div>
                <button class="btn btn-primary w-100" type="submit">Crear</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="../js/app.js"></script>
</body>
</html>
