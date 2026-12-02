<?php
// index.php — Punto de entrada del sistema.
// Redirige al dashboard si hay sesión, o al login si no la hay.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

if (usuarioAutenticado()) {
    header('Location: ' . BASE_URL . 'dashboard.php');
} else {
    header('Location: ' . BASE_URL . 'login.php');
}
exit;
