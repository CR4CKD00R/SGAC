<?php
// cuentas.php — Generación de cuentas de estudiante y apoderado.
// La usa el módulo de Matrícula (Fase 2) al matricular: crea la
// cuenta con el documento como usuario y una clave temporal
// aleatoria. Sin salida HTML. Devuelve los datos de la cuenta
// creada o false si ya existe una cuenta para esa persona.

// Clave temporal aleatoria (10 caracteres, sin ambiguos).
function claveTemporalAleatoria($longitud = 10) {
    $alfabeto = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $clave = '';
    for ($i = 0; $i < $longitud; $i++) {
        $clave .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    return $clave;
}

// Crea la cuenta vinculada a una persona. Comprueba que no
// exista ya una cuenta para esa persona ni ese usuario.
// $columna_vinculo es id_estudiante o id_apoderado.
function crearCuentaVinculada($pdo, $documento, $rol, $columna_vinculo, $id_persona) {
    $id_persona = (int)$id_persona;
    $documento = trim((string)$documento);
    if ($id_persona <= 0 || $documento === '') {
        return false;
    }
    // Ya existe una cuenta para esta persona.
    $stmt = $pdo->prepare("SELECT id_usuario FROM tb_usuario WHERE $columna_vinculo = ? LIMIT 1");
    $stmt->execute([$id_persona]);
    if ($stmt->fetch()) {
        return false;
    }
    // El documento como usuario ya está en uso.
    $stmt = $pdo->prepare('SELECT id_usuario FROM tb_usuario WHERE username = ? LIMIT 1');
    $stmt->execute([$documento]);
    if ($stmt->fetch()) {
        return false;
    }
    $clave_temporal = claveTemporalAleatoria(10);
    $stmt = $pdo->prepare("INSERT INTO tb_usuario (username, clave_hash, rol, $columna_vinculo, estado) VALUES (?, ?, ?, ?, 1)");
    $stmt->execute([$documento, password_hash($clave_temporal, PASSWORD_DEFAULT), $rol, $id_persona]);
    return [
        'id_usuario' => (int)$pdo->lastInsertId(),
        'usuario' => $documento,
        'clave_temporal' => $clave_temporal,
    ];
}

// Genera la cuenta del estudiante: usuario = nro_documento,
// rol estudiante, vinculada por id_estudiante.
function generarCuentaEstudiante($pdo, $id_estudiante) {
    $id_estudiante = (int)$id_estudiante;
    if ($id_estudiante <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT nro_documento FROM tb_estudiante WHERE id_estudiante = ? LIMIT 1');
    $stmt->execute([$id_estudiante]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return false;
    }
    return crearCuentaVinculada($pdo, $fila['nro_documento'], 'estudiante', 'id_estudiante', $id_estudiante);
}

// Genera la cuenta del apoderado: usuario = dni, rol apoderado,
// vinculada por id_apoderado.
function generarCuentaApoderado($pdo, $id_apoderado) {
    $id_apoderado = (int)$id_apoderado;
    if ($id_apoderado <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT dni FROM tb_apoderado WHERE id_apoderado = ? LIMIT 1');
    $stmt->execute([$id_apoderado]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return false;
    }
    return crearCuentaVinculada($pdo, $fila['dni'], 'apoderado', 'id_apoderado', $id_apoderado);
}
