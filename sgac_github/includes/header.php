<?php
// header.php — Apertura del documento y barra superior.
// Recibe $titulo_pagina desde la página que lo incluye.
// El menú lateral arranca oculto (clase menu-oculto en el body)
// y se muestra con el botón de la barra superior.
?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($titulo_pagina ?? APP_NOMBRE_LARGO) ?> - <?= APP_NOMBRE ?></title>
<link href="<?= BASE_URL ?>css/bootstrap.min.css" rel="stylesheet">
<link href="<?= BASE_URL ?>css/bootstrap-icons.min.css" rel="stylesheet">
<link rel="icon" type="image/png" href="<?= BASE_URL ?>img/favicon.png">
<link href="<?= BASE_URL ?>css/estilos.css<?= versionArchivo('css/estilos.css') ?>" rel="stylesheet">
</head>
<body class="menu-oculto">
<header class="barra-superior">
    <span class="barra-izq">
        <button type="button" id="boton-menu" class="boton-menu" title="Mostrar u ocultar el menú"><i class="bi bi-grid-3x3-gap-fill"></i></button>
        <span class="marca"><span class="escudo-pill escudo-pill-barra"><img src="<?= BASE_URL ?>img/escudo.png" alt="Escudo de la institución"></span><i class="bi bi-mortarboard-fill"></i> <?= APP_NOMBRE ?></span>
    </span>
    <span class="usuario">
        <?= htmlspecialchars($_SESSION['nombres'] ?? '') ?>
        <?php if (!empty($_SESSION['rol'])): ?> · <?= htmlspecialchars(rolesSistema()[$_SESSION['rol']] ?? $_SESSION['rol']) ?><?php endif; ?> |
        <a href="<?= BASE_URL ?>logout.php" id="enlace-salir">Salir</a>
    </span>
</header>
<div class="contenedor">
