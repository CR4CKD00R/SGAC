<?php
// habilitacion.php — Control de habilitación de matrículas.
// Una matrícula solo puede recibir notas cuando está habilitada
// y activa. La Fase 3 usa esta función antes de registrar notas.
// Sin salida HTML.

// ¿La matrícula está habilitada para recibir notas?
// Devuelve true solo si habilitacion = 'habilitado' y
// estado = 'activa'.
function matriculaHabilitada($pdo, $id_matricula) {
    $id_matricula = (int)$id_matricula;
    if ($id_matricula <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT habilitacion, estado FROM tb_matricula WHERE id_matricula = ? LIMIT 1');
    $stmt->execute([$id_matricula]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return false;
    }
    return $fila['habilitacion'] === 'habilitado' && $fila['estado'] === 'activa';
}
