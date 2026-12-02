<?php
// database.php — Conexión a la base de datos MySQL con PDO.
// Usa consultas preparadas para que ningún dato del usuario
// se mezcle con el SQL. Las credenciales se completan con
// los datos de la base creada en el servidor.

// Datos de conexión (en local XAMPP: usuario root, clave vacía;
// en el servidor se completan con los de su panel).
define('DB_HOST', 'localhost');
define('DB_NOMBRE', 'sgac_db');
define('DB_USUARIO', 'root');
define('DB_CLAVE', '');

function conectarBD() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NOMBRE . ';charset=utf8mb4';
    $opciones = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $pdo = new PDO($dsn, DB_USUARIO, DB_CLAVE, $opciones);
    return $pdo;
}
