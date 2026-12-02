<?php
// config.php — Configuración general del sistema académico.
// Define el nombre de la aplicación y la URL base usada en los enlaces.
// Se carga antes que cualquier otro archivo del sistema.

define('APP_NOMBRE', 'SGAC');
define('APP_NOMBRE_LARGO', 'SGAC - Sistema de Gestión Académica');
// URL base: en local el sistema vive en /academico/ (carpeta
// academico de XAMPP). Si queda en la raíz del dominio,
// cambiar a '/'.
define('BASE_URL', '/academico/');

// Zona horaria de la aplicación.
date_default_timezone_set('America/Lima');

// versionArchivo() — Versión automática para CSS/JS propios.
// Devuelve "?v=<fecha de modificación>" para que el navegador
// descargue el archivo de nuevo cuando cambia. Si el archivo
// no existe, devuelve cadena vacía y la dirección queda igual.
function versionArchivo($rutaRelativa) {
    $ruta = __DIR__ . '/../' . ltrim($rutaRelativa, '/');
    $tiempo = @filemtime($ruta);
    return $tiempo === false ? '' : '?v=' . $tiempo;
}
