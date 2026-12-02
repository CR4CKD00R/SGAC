<?php
// auth.php — Control de sesión y seguridad.
// Inicia la sesión y exige login en las páginas protegidas.

// La cookie de sesión no se lee desde JavaScript, no se
// envía a otros sitios y no acepta identificadores ajenos.
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');

session_start();

function usuarioAutenticado() {
    return isset($_SESSION['id_usuario']);
}

function exigirLogin() {
    if (!usuarioAutenticado()) {
        header('Location: ' . BASE_URL . 'login.php');
        exit;
    }
}

// Dirección IP del visitante, validada: solo una IPv4 o
// IPv6 bien formada; cualquier otro valor se descarta.
function ipCliente() {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return '0.0.0.0';
    }
    return $ip;
}

// Límite de intentos de inicio de sesión, por IP: 3 fallos
// seguidos bloquean 1 minuto; 5 fallos, 15 minutos. El
// bloqueo se comprueba antes de validar las credenciales y
// es por IP, no por cuenta, para que nadie pueda bloquearle
// la cuenta a otro adivinando su nombre. Si la tabla aún no
// existe (base sin la migración que la crea), no se limita
// y el inicio de sesión sigue funcionando.
function intentoLoginBloqueado($pdo, $ip) {
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM tb_intento_login WHERE ip = ? AND bloqueado_hasta IS NOT NULL AND bloqueado_hasta > NOW() LIMIT 1');
        $stmt->execute([$ip]);
        if ($stmt->fetch()) {
            return true;
        }
        // El bloqueo ya venció: se levanta, pero el contador
        // se conserva: solo un inicio correcto lo resetea. Si
        // se pusiera a cero al vencer, nunca se llegaría a los
        // 5 fallos y el bloqueo de 15 minutos no existiría.
        $stmt = $pdo->prepare('UPDATE tb_intento_login SET bloqueado_hasta = NULL WHERE ip = ? AND bloqueado_hasta IS NOT NULL AND bloqueado_hasta <= NOW()');
        $stmt->execute([$ip]);
    } catch (PDOException $e) {
        return false;
    }
    return false;
}

// Segundos que faltan para que se levante el bloqueo de
// inicio de sesión de la IP (0 si no está bloqueada).
// Es el número que muestra el cronómetro del login. La
// diferencia se calcula en la base (TIMESTAMPDIFF), no en
// PHP, para que no dependa de la zona horaria de cada lado.
function segundosBloqueoLogin($pdo, $ip) {
    try {
        $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), bloqueado_hasta) AS restan FROM tb_intento_login WHERE ip = ? AND bloqueado_hasta IS NOT NULL AND bloqueado_hasta > NOW() LIMIT 1');
        $stmt->execute([$ip]);
        $fila = $stmt->fetch();
        if (!$fila || (int)$fila['restan'] <= 0) {
            return 0;
        }
        return (int)$fila['restan'];
    } catch (PDOException $e) {
        return 0;
    }
}

// Segundos en formato m:ss para el cronómetro (ej.: 0:45, 14:32).
function formatoCuentaRegresiva($segundos) {
    $minutos = (int)floor($segundos / 60);
    $resto = $segundos % 60;
    return $minutos . ':' . str_pad((string)$resto, 2, '0', STR_PAD_LEFT);
}

// Registra un intento de inicio de sesión de la IP. Un
// inicio correcto borra el contador; un fallo lo suma y,
// al llegar a 3 o a 5 fallos, fija el bloqueo de 1 o de
// 15 minutos. Solo se llama cuando se llegaron a comprobar
// credenciales: ni los formularios vacíos ni un CSRF
// inválido cuentan como fallos.
function registrarIntentoLogin($pdo, $ip, $acierto) {
    try {
        if ($acierto) {
            $stmt = $pdo->prepare('DELETE FROM tb_intento_login WHERE ip = ?');
            $stmt->execute([$ip]);
            return;
        }
        $stmt = $pdo->prepare('INSERT INTO tb_intento_login (ip, intentos, ultimo_intento, bloqueado_hasta) VALUES (?, 1, NOW(), NULL) ON DUPLICATE KEY UPDATE intentos = intentos + 1, ultimo_intento = NOW()');
        $stmt->execute([$ip]);
        $stmt = $pdo->prepare('UPDATE tb_intento_login SET bloqueado_hasta = CASE WHEN intentos >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHEN intentos >= 3 THEN DATE_ADD(NOW(), INTERVAL 1 MINUTE) ELSE NULL END WHERE ip = ?');
        $stmt->execute([$ip]);
    } catch (PDOException $e) {
        return;
    }
}

// Genera o devuelve el token CSRF de la sesión.
function tokenCsrf() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// Valida el token CSRF enviado por un formulario.
function validarCsrf($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)$token);
}

// Roles del sistema con su etiqueta visible.
function rolesSistema() {
    return [
        'director' => 'Director',
        'secretaria_general' => 'Secretaría General',
        'administrativo' => 'Administrativo',
        'docente' => 'Docente',
        'apoderado' => 'Apoderado',
        'estudiante' => 'Estudiante',
    ];
}

// ¿El personal es docente? El rol vive en tb_usuario: el
// personal vinculado a una cuenta de otro rol (Secretaría
// General, Administrativo, Director) no es docente. Sin
// cuenta vinculada, es docente en espera de acceso y sí
// cuenta como docente.
function esPersonalDocente($pdo, $id_personal) {
    if ((int)$id_personal <= 0) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM tb_usuario WHERE id_personal = ? AND rol <> 'docente' LIMIT 1");
    $stmt->execute([(int)$id_personal]);
    return !$stmt->fetch();
}

// Texto de aula para mostrar. La base puede guardar el aula
// con el prefijo ("Aula P1-B") o con su nombre propio ("Aula
// de Arte"). El prefijo solo se quita cuando lo que sigue es
// un código de sección (letra+número+guion, ej. P1-B, S1-A):
// los nombres propios se conservan enteros ("Aula de Arte",
// "Aula de Computo", "Aula de Ingles").
function aulaTexto($aula) {
    $aula = trim((string)($aula ?? ''));
    if (preg_match('/^aula\s+([A-Za-z]\d+-[A-Za-z0-9]+)$/i', $aula, $m)) {
        return $m[1];
    }
    return $aula;
}

// Texto de aula con el prefijo "Aula " incluido ("Aula P1-B",
// "Aula de Arte"). Para las frases que ya escriben "Aula"
// antes del valor: el código de sección lo recibe y los
// nombres propios ya lo traen.
function aulaConPrefijo($aula) {
    $texto = aulaTexto($aula);
    if ($texto === '') {
        return '';
    }
    if (preg_match('/^aula\s/i', $texto)) {
        return $texto;
    }
    return 'Aula ' . $texto;
}

// Texto de turno para mostrar: normaliza "Manana" (sin
// tilde, como quedó guardado) a "Mañana".
function turnoTexto($turno) {
    $turno = trim((string)($turno ?? ''));
    if ($turno === '') {
        return '';
    }
    if (mb_strtolower($turno, 'UTF-8') === 'tarde') {
        return 'Tarde';
    }
    return 'Mañana';
}

// Paginación compacta: la página actual con dos vecinas a
// cada lado, siempre la primera y la última, y puntos
// suspensivos (null) donde se salta un tramo. La fila nunca
// se sale de la tarjeta, por muchas páginas que haya.
function paginasCompactas($actual, $total) {
    $actual = max(1, min((int)$total, (int)$actual));
    $total = max(1, (int)$total);
    if ($total <= 7) {
        return range(1, $total);
    }
    $paginas = [1];
    $inicio = max(2, $actual - 2);
    $fin = min($total - 1, $actual + 2);
    if ($inicio > 2) {
        $paginas[] = null;
    }
    for ($p = $inicio; $p <= $fin; $p++) {
        $paginas[] = $p;
    }
    if ($fin < $total - 1) {
        $paginas[] = null;
    }
    $paginas[] = $total;
    return $paginas;
}

// Búsqueda por palabras: cada palabra del texto debe
// coincidir con alguna de las columnas (en cualquier orden),
// para que "Dominguez Blanco" encuentre a Victoria
// Dominguez Blanco aunque apellido y nombre vivan en
// columnas distintas. Devuelve [condición, parámetros] para
// añadir a $condiciones y $parametros; sin palabras, la
// condición es '' y no se añade nada.
function condicionBusquedaPalabras($columnas, $buscar) {
    $palabras = preg_split('/\s+/', trim((string)$buscar), -1, PREG_SPLIT_NO_EMPTY);
    if ($palabras === false || $palabras === []) {
        return ['', []];
    }
    $grupos = [];
    $parametros = [];
    foreach ($palabras as $palabra) {
        $palabra = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $palabra);
        $likes = [];
        foreach ($columnas as $columna) {
            $likes[] = $columna . ' LIKE ?';
            $parametros[] = '%' . $palabra . '%';
        }
        $grupos[] = '(' . implode(' OR ', $likes) . ')';
    }
    return ['(' . implode(' AND ', $grupos) . ')', $parametros];
}
