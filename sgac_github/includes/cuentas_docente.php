<?php
// cuentas_docente.php — Cuenta de acceso del docente.
// Reutiliza crearCuentaVinculada de cuentas.php: usuario =
// nro_documento, rol docente, vinculada por id_personal.
// Sin salida HTML. Devuelve los datos de la cuenta creada
// o false si el docente ya tiene cuenta o el usuario existe.
require_once __DIR__ . '/cuentas.php';

// Genera la cuenta del docente: usuario = nro_documento,
// rol docente, vinculada por id_personal.
function generarCuentaDocente($pdo, $id_personal) {
    $id_personal = (int)$id_personal;
    if ($id_personal <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT nro_documento FROM tb_personal WHERE id_personal = ? LIMIT 1');
    $stmt->execute([$id_personal]);
    $fila = $stmt->fetch();
    if (!$fila || trim((string)$fila['nro_documento']) === '') {
        return false;
    }
    return crearCuentaVinculada($pdo, $fila['nro_documento'], 'docente', 'id_personal', $id_personal);
}
