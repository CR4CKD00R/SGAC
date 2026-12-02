<?php
// logout.php — Cierra la sesión y vuelve al login.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

$_SESSION = [];
session_destroy();
header('Location: ' . BASE_URL . 'login.php');
exit;
