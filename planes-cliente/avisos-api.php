<?php
/*
 * Acceso a la API de la plataforma de Jamileth (avisos de equipos). Lo usan modulo-avisos.php y
 * "Actividad reciente" en Perfiles MikroTik. Llave: /etc/ubb-panel/jamileth-api.key (X-API-Key).
 */

const AV_API = 'http://192.168.100.221:8081/api/v1';
const AV_LLAVE = '/etc/ubb-panel/jamileth-api.key';
const AV_MODELOS = ['TP5', 'TP4', 'TPX', 'TPC', 'TPE', 'UAC'];

/** Llama a la API de la plataforma. Devuelve ['ok' => bool, 'datos' => array, 'error' => string]. */
function avApi(string $metodo, string $ruta, int $espera = 8): array
{
    $llave = trim((string) @file_get_contents(AV_LLAVE));
    if ($llave === '') {
        return ['ok' => false, 'datos' => [], 'error' => 'Falta la llave de la plataforma (' . AV_LLAVE . ').'];
    }
    $ctx = stream_context_create(['http' => [
        'method' => $metodo,
        'header' => "X-API-Key: $llave\r\nAccept: application/json\r\nContent-Length: 0\r\n",
        'timeout' => $espera,
        'ignore_errors' => true,
    ]]);
    $cuerpo = @file_get_contents(AV_API . $ruta, false, $ctx);
    if ($cuerpo === false) {
        return ['ok' => false, 'datos' => [], 'error' => 'No responde la plataforma (' . AV_API . ').'];
    }
    $datos = json_decode($cuerpo, true);
    if (!is_array($datos)) {
        return ['ok' => false, 'datos' => [], 'error' => 'La plataforma respondió algo que no se entiende.'];
    }
    if (($datos['ok'] ?? false) !== true) {
        return ['ok' => false, 'datos' => $datos, 'error' => (string) ($datos['mensaje'] ?? 'La plataforma respondió con error.')];
    }
    return ['ok' => true, 'datos' => $datos, 'error' => ''];
}

/** Saca MAC y nombre de red del aviso (campos propios si existen; si no, del texto del mensaje). */
function avDatosEquipo(array $a): array
{
    $msg = (string) ($a['mensaje'] ?? '');
    $cambio = ($a['tipo'] ?? '') === 'EQUIPO_CAMBIADO';
    // En un cambio de equipo importa el NUEVO (el mensaje trae primero la MAC anterior).
    $mac = (string) ($cambio ? ($a['mac_nueva'] ?? $a['mac'] ?? '') : ($a['mac'] ?? ''));
    if ($mac === '' && $cambio && preg_match('/MAC\s+nueva:?\s*([0-9A-F]{2}(?::[0-9A-F]{2}){5})/i', $msg, $m)) {
        $mac = $m[1];
    }
    if ($mac === '' && preg_match_all('/([0-9A-F]{2}(?::[0-9A-F]{2}){5})/i', $msg, $m)) {
        $mac = $cambio ? end($m[1]) : $m[1][0];
    }
    $nombre = (string) ($a['nombre_red'] ?? '');
    if ($nombre === '' && preg_match('/nombre de red\s+([A-Za-z0-9_-]+)/i', $msg, $m)) {
        $nombre = $m[1];
    }
    $modelo = '';
    if (preg_match('/^UBB-([A-Z0-9]{3})/i', $nombre, $m) && in_array(strtoupper($m[1]), AV_MODELOS, true)) {
        $modelo = strtoupper($m[1]);
    }
    return ['mac' => strtoupper($mac), 'nombre' => $nombre, 'modelo' => $modelo];
}

/**
 * ¿Está esta MAC en el inventario de la plataforma? Prueba la MAC tal cual y las vecinas (±1),
 * porque en los TP-Link la MAC de la etiqueta (LAN) y la que ve el router (WAN) difieren en 1.
 * estado: EN_INVENTARIO | NO_REGISTRADA | SIN_RESPUESTA (la plataforma no contestó: no se sabe).
 */
function avInventario(string $mac): array
{
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    if (strlen($hex) !== 12) {
        return ['estado' => 'NO_REGISTRADA', 'mensaje' => 'MAC no válida.'];
    }
    $base = hexdec($hex);
    $sinRespuesta = '';
    foreach ([0, -1, 1, -7, 7] as $delta) {
        $h = str_pad(strtoupper(dechex($base + $delta)), 12, '0', STR_PAD_LEFT);
        $m = implode(':', str_split($h, 2));
        $r = avApi('GET', '/equipos.php?mac=' . rawurlencode($m), 5);
        if ($r['ok'] && !empty($r['datos']['equipo'])) {
            $eq = $r['datos']['equipo'];
            // ±7 solo vale para los TPX (su MAC WAN es la etiqueta +7); en otros sería otro equipo.
            if (abs($delta) === 7 && !preg_match('/^UBB[-_]TPX/i', (string) ($eq['nombre_red'] ?? ''))) {
                continue;
            }
            $serv = $r['datos']['servicio'] ?? null;
            return [
                'estado' => 'EN_INVENTARIO',
                'mac' => $m,
                'vecina' => $delta !== 0,
                'nombre_red' => (string) ($eq['nombre_red'] ?? ''),
                'estado_inventario' => (string) ($eq['estado_inventario'] ?? ''),
                'asignado' => (bool) ($r['datos']['asignado'] ?? false),
                'servicio' => is_array($serv)
                    ? trim(implode(' · ', array_filter([
                        (string) ($serv['codigo_servicio'] ?? $serv['codigo'] ?? $serv['id_servicio'] ?? ''),
                        (string) ($serv['cliente'] ?? ''),
                    ])))
                    : (string) ($serv ?? ''),
            ];
        }
        // Respondió "no está registrada" (ok=false con mensaje) vs. no respondió (sin datos).
        if (!$r['ok'] && $r['datos'] === []) {
            $sinRespuesta = $r['error'];
        }
    }
    if ($sinRespuesta !== '') {
        return ['estado' => 'SIN_RESPUESTA', 'mensaje' => $sinRespuesta];
    }
    return ['estado' => 'NO_REGISTRADA', 'mensaje' => 'La MAC no está registrada en el inventario de la plataforma.'];
}

/**
 * MAC de la etiqueta y la que verá el router en DHCP (etiqueta +1; TPX +7).
 * Regla acordada: el inventario guarda la MAC de la etiqueta. Los equipos importados de RADIUS traían la del router,
 * pero esos ya están dados de alta (el alta lo detecta y avisa).
 */
function avMacEtiquetaYRouter(string $mac, string $nombre): array
{
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    if (strlen($hex) !== 12) {
        return ['etiqueta' => '', 'router' => '', 'tipo' => '?'];
    }
    $fmt = fn (int $n) => implode(':', str_split(str_pad(strtoupper(dechex($n)), 12, '0', STR_PAD_LEFT), 2));
    // Revisado con revisar-macs.php (02/12/2026): ~95% de los módems se conectan con la MAC del inventario tal cual.
    // Se usa esa; la otra (+1, o +7 en TPX) queda solo como opción por si el módem no conecta.
    $paso = preg_match('/^UBB[-_]TPX/i', $nombre) ? 7 : 1;
    $base = hexdec($hex);
    return ['etiqueta' => $fmt($base), 'router' => $fmt($base), 'alterna' => $fmt($base + $paso),
            'paso' => $paso, 'tipo' => 'inventario'];
}

/**
 * Busca un módem en el inventario de la plataforma para dar de alta sin escribir la MAC a mano.
 * Acepta: nombre del módem (UBB-TP5E6C8A, columna equipos.uisp_nombre), número de servicio de UISP
 * (API /equipos.php?servicio=), o una MAC. La MAC del inventario es la que ve el router (no la etiqueta).
 * Devuelve ['ok' => bool, 'mensaje', 'mac', 'nombre', 'modelo', 'cliente', 'servicio_uisp', 'estado', 'fuente'].
 */
function avBuscarModem(string $entrada): array
{
    $r = avBuscarModemBase($entrada);
    if (!empty($r['ok'])) {
        $par = avMacEtiquetaYRouter((string) $r['mac'], (string) $r['nombre']);
        $r['mac_etiqueta'] = $par['etiqueta'];
        $r['mac_router'] = $par['router'];
        $r['mac_tipo'] = $par['tipo'];
        $r['mac_alterna'] = $par['alterna'] ?? '';
        $r['mac_paso'] = $par['paso'] ?? 1;
    }
    return $r;
}

function avBuscarModemBase(string $entrada): array
{
    $e = trim($entrada);
    $res = ['ok' => false, 'mensaje' => '', 'mac' => '', 'nombre' => '', 'modelo' => '', 'cliente' => '',
        'servicio_uisp' => '', 'estado' => '', 'fuente' => ''];
    $modeloDe = function (string $n): string {
        return (preg_match('/^UBB[-_]([A-Z0-9]{3})/i', $n, $m) && in_array(strtoupper($m[1]), AV_MODELOS, true)) ? strtoupper($m[1]) : '';
    };
    if ($e === '') {
        return ['mensaje' => 'Escribe el nombre del módem (ej. UBB-TP5E6C8A) o el número de servicio de UISP.'] + $res;
    }
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $e));
    if (preg_match('/^([0-9A-F]{2}[:-]?){5}[0-9A-F]{2}$/i', $e) && strlen($hex) === 12) {
        $mac = implode(':', str_split($hex, 2));
        $inv = avInventario($mac);
        if ($inv['estado'] !== 'EN_INVENTARIO') {
            return ['mensaje' => "La MAC $mac no está en el inventario de la plataforma." . ($inv['estado'] === 'SIN_RESPUESTA' ? ' (' . $inv['mensaje'] . ')' : '')] + $res;
        }
        return ['ok' => true, 'mac' => $inv['mac'], 'nombre' => $inv['nombre_red'], 'modelo' => $modeloDe($inv['nombre_red']),
            'servicio_uisp' => $inv['servicio'], 'estado' => $inv['estado_inventario'], 'fuente' => 'MAC'] + $res;
    }
    if (ctype_digit($e)) {
        $r = avApi('GET', '/equipos.php?servicio=' . rawurlencode($e), 6);
        if (!$r['ok']) {
            return ['mensaje' => "Servicio de UISP $e: " . $r['error']] + $res;
        }
        $modems = array_values(array_filter((array) ($r['datos']['equipos'] ?? []), function ($q) {
            return stripos((string) ($q['articulo'] ?? ''), 'dem') !== false || preg_match('/^UBB[-_]/i', (string) ($q['nombre_red'] ?? ''));
        }));
        $cliente = (string) ($r['datos']['servicio']['cliente'] ?? '');
        if (count($modems) === 0) {
            return ['mensaje' => "El servicio de UISP $e ($cliente) no tiene módem asignado en la plataforma. Hay que asignárselo en la plataforma de servicios."] + $res;
        }
        if (count($modems) > 1) {
            return ['mensaje' => "El servicio de UISP $e ($cliente) tiene varios módems: "
                . implode(', ', array_map(fn ($q) => ($q['nombre_red'] ?? '?') . ' ' . ($q['mac'] ?? ''), $modems))
                . '. Escribe el nombre del que vas a dar de alta.'] + $res;
        }
        $q = $modems[0];
        $hexQ = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) ($q['mac'] ?? '')));
        if (strlen($hexQ) !== 12) {
            return ['mensaje' => 'El módem ' . ($q['nombre_red'] ?? '') . ' no tiene MAC en la plataforma. Hay que registrarla en la plataforma de servicios.'] + $res;
        }
        return ['ok' => true, 'mac' => implode(':', str_split($hexQ, 2)), 'nombre' => (string) ($q['nombre_red'] ?? ''),
            'modelo' => $modeloDe((string) ($q['nombre_red'] ?? '')), 'cliente' => $cliente, 'servicio_uisp' => $e,
            'estado' => (string) ($r['datos']['servicio']['estado'] ?? ''), 'fuente' => 'servicio de UISP'] + $res;
    }
    if (!preg_match('/^[A-Za-z0-9_-]{3,40}$/', $e)) {
        return ['mensaje' => 'Nombre no válido. Escribe el nombre del módem (ej. UBB-TP5E6C8A) o el número de servicio de UISP.'] + $res;
    }
    if (!function_exists('obtenerPDOJamileth')) {
        return ['mensaje' => 'No hay conexión con el inventario de la plataforma.'] + $res;
    }
    try {
        $st = obtenerPDOJamileth()->prepare("SELECT uisp_nombre, mac, estado, ubicacion FROM equipos
                                              WHERE UPPER(TRIM(uisp_nombre)) = UPPER(?) LIMIT 3");
        $st->execute([$e]);
        $filas = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('UBB panel: inventario por nombre: ' . $ex->getMessage());
        return ['mensaje' => 'No se pudo consultar el inventario de la plataforma. Intenta de nuevo.'] + $res;
    }
    if (!$filas && preg_match('/^UBB[-_][A-Z0-9]{3}([0-9A-F]{4,5})$/i', $e, $mm)) {
        // Registrado sin nombre: se busca por el final de la MAC de la etiqueta (o la del router, ±1 / +7 en TPX).
        $cola = strtoupper(substr($mm[1], -4));
        try {
            $st = obtenerPDOJamileth()->prepare("SELECT uisp_nombre, mac, estado, ubicacion FROM equipos
                WHERE (uisp_nombre IS NULL OR TRIM(uisp_nombre) = '') AND UPPER(REPLACE(REPLACE(mac, ':', ''), '-', '')) LIKE ? LIMIT 3");
            $st->execute(['%' . $cola]);
            $filas = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach ($filas as &$f) { $f['uisp_nombre'] = strtoupper($e); }
            unset($f);
        } catch (Throwable $ex) {
            error_log('UBB panel: inventario por final de MAC: ' . $ex->getMessage());
        }
    }
    if (!$filas) {
        return ['mensaje' => "El módem $e no está en el inventario de la plataforma. Hay que registrarlo en la plataforma de servicios."] + $res;
    }
    if (count($filas) > 1) {
        return ['mensaje' => "El nombre $e aparece " . count($filas) . ' veces en el inventario. Hay que corregirlo en la plataforma de servicios.'] + $res;
    }
    $hexF = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $filas[0]['mac']));
    if (strlen($hexF) !== 12) {
        return ['mensaje' => "El módem $e está en el inventario pero sin MAC. Hay que registrarla en la plataforma de servicios."] + $res;
    }
    $nombre = trim((string) $filas[0]['uisp_nombre']);
    return ['ok' => true, 'mac' => implode(':', str_split($hexF, 2)), 'nombre' => $nombre, 'modelo' => $modeloDe($nombre),
        'estado' => (string) $filas[0]['estado'], 'fuente' => 'nombre'] + $res;
}

/**
 * Contraseña WiFi del módem en el inventario (decisión del ingeniero: la contraseña PPPoE es la misma).
 * Se busca por nombre del módem y, si no, por MAC (la del inventario, o ±1 / ±7). Solo lee. null si no hay.
 */
function avContrasenaWifi(string $nombre, string $mac): ?string
{
    if (!function_exists('obtenerPDOJamileth')) {
        return null;
    }
    $pdo = obtenerPDOJamileth();
    if (trim($nombre) !== '') {
        $st = $pdo->prepare("SELECT contrasena_wifi FROM equipos WHERE UPPER(TRIM(uisp_nombre)) = UPPER(?) AND contrasena_wifi IS NOT NULL AND TRIM(contrasena_wifi) <> '' LIMIT 2");
        $st->execute([trim($nombre)]);
        $r = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($r) === 1) {
            return trim((string) $r[0]);
        }
    }
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    if (strlen($hex) === 12) {
        foreach ([0, -1, 1, -7, 7] as $d) {
            $m = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $d)), 12, '0', STR_PAD_LEFT), 2));
            $st = $pdo->prepare("SELECT contrasena_wifi FROM equipos WHERE UPPER(REPLACE(REPLACE(mac, '-', ':'), ' ', '')) = ? AND contrasena_wifi IS NOT NULL AND TRIM(contrasena_wifi) <> '' LIMIT 2");
            $st->execute([$m]);
            $r = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($r) === 1) {
                return trim((string) $r[0]);
            }
        }
    }
    return null;
}

/** Respuesta JSON del buscador de módems del alta (pantallas DHCP y PPPoE). */
function avResponderBusquedaModem(string $entrada): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(avBuscarModem($entrada), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Revisa el inventario antes de un alta. Lanza error si la MAC no está; devuelve una nota para el mensaje final. */
function avExigirInventario(string $mac): string
{
    $inv = avInventario($mac);
    if ($inv['estado'] === 'NO_REGISTRADA') {
        throw new RuntimeException("La MAC $mac no está en el inventario de la plataforma (tampoco como MAC de la etiqueta). "
            . 'Primero hay que registrar el equipo en la plataforma de servicios. No se dio de alta.');
    }
    if ($inv['estado'] === 'SIN_RESPUESTA') {
        return ' OJO: no se pudo revisar el inventario de la plataforma (' . $inv['mensaje'] . '); confírmalo en la plataforma de servicios.';
    }
    return ' Inventario: ' . ($inv['nombre_red'] ?: 'sin nombre de red') . ' (' . $inv['mac'] . ($inv['vecina'] ? ', MAC de la etiqueta' : '') . ')'
        . ($inv['asignado'] ? ', asignado' . ($inv['servicio'] !== '' ? ' al servicio ' . $inv['servicio'] : '') : ', todavía sin asignar a un servicio') . '.';
}

