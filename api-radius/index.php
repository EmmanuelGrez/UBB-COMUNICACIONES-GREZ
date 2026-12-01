<?php
/*
 * API RADIUS para UBB Pagos (v1).
 *
 *   GET  /api-radius/v1/salud
 *   GET  /api-radius/v1/servicios                 lista con estado (todos los relacionados, o ?ids=1,2,3)
 *   GET  /api-radius/v1/servicios/{id_servicio}     (DHCP o PPPoE; tipo DHCP|PPPOE, usuario en PPPoE)
 *   POST /api-radius/v1/servicios/{id_servicio}/suspender     (DHCP y PPPoE; en PPPoE se tira la sesión activa)
 *   POST /api-radius/v1/servicios/{id_servicio}/reactivar
 *   GET  /api-radius/v1/equipos/{nombre}          qué es un equipo según RADIUS: tipo DHCP|PPPOE, MAC, IP,
 *   GET  /api-radius/v1/equipos?mac=AA:BB:…        servidor DHCP, plan, estado y servicios donde está ligado
 *
 * Contrato: documento "API RADIUS para UBB Pagos: suspensiones y reactivaciones".
 * Usa exactamente las mismas funciones que los botones del panel (radius-dhcp-acciones.php),
 * con origen PAGOS en la bitácora. Tokens e IPs permitidas: /etc/ubb-panel/api-radius.json
 * (se administran con api-radius/tokens.php desde la terminal).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../planes-cliente/radius-dhcp-acciones.php';

date_default_timezone_set('America/Mexico_City');
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');

const API_CONFIG = '/etc/ubb-panel/api-radius.json';
const API_PREFIJO = '/api-radius/v1';
const API_ORIGEN = 'PAGOS';
const API_CREDENCIAL_JAMILETH = '/etc/ubb/jamileth.pass';

final class ApiError extends RuntimeException
{
    public function __construct(public int $http, public string $resultado, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

/* ---------- Respuesta y bitácora ---------- */

$apiContexto = [
    'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
    'metodo' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    'ruta' => '',
    'token' => '',
    'solicitud_id' => null,
    'id_servicio' => null,
];
$apiPdo = null;

function apiResponder(int $http, array $datos): never
{
    global $apiContexto, $apiPdo;
    $datos = ['ok' => $http < 400] + $datos + ['fecha' => date('c')];
    if ($apiPdo instanceof PDO) {
        try {
            $apiPdo->prepare('INSERT INTO ubb_api_bitacora (ip_origen, token, metodo, ruta, solicitud_id, id_servicio, http, resultado, mensaje)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    $apiContexto['ip'], $apiContexto['token'], $apiContexto['metodo'], substr($apiContexto['ruta'], 0, 120),
                    $apiContexto['solicitud_id'], $apiContexto['id_servicio'], $http,
                    (string) ($datos['resultado'] ?? ''), substr((string) ($datos['mensaje'] ?? ''), 0, 255),
                ]);
        } catch (Throwable $e) {
            error_log('API RADIUS: sin bitácora: ' . $e->getMessage());
        }
    }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/* ---------- Conexiones ---------- */

function apiPdoRadius(): PDO
{
    $host = trim((string) (getenv('DB_HOST') ?: ''));
    $socket = getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock';
    $dsn = $host !== ''
        ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
        : 'mysql:unix_socket=' . $socket . ';dbname=radius;charset=utf8mb4';
    return new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function apiPdoJamileth(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pass = rtrim((string) @file_get_contents(API_CREDENCIAL_JAMILETH), "\r\n");
    if ($pass === '') {
        throw new RuntimeException('No se puede leer la credencial de la base de UBB Pagos.');
    }
    return $pdo = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb', $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

/* ---------- Acceso: IP permitida + token ---------- */

function apiConfig(): array
{
    $cfg = json_decode((string) @file_get_contents(API_CONFIG), true);
    return is_array($cfg) ? $cfg : ['ips' => [], 'tokens' => []];
}

function apiTokenRecibido(): string
{
    $cabecera = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($cabecera === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $nombre => $valor) {
            if (strcasecmp((string) $nombre, 'Authorization') === 0) {
                $cabecera = (string) $valor;
            }
        }
    }
    return preg_match('/^Bearer\s+(\S+)$/i', trim($cabecera), $m) ? $m[1] : '';
}

/** Devuelve el token que coincide: ['nombre' => ..., 'servicios' => null|[ids]]. */
function apiAutenticar(): array
{
    global $apiContexto;
    $cfg = apiConfig();
    if (!in_array($apiContexto['ip'], (array) ($cfg['ips'] ?? []), true)) {
        throw new ApiError(401, 'NO_AUTORIZADO', 'Acceso no permitido desde esta IP.');
    }
    $token = apiTokenRecibido();
    if ($token !== '') {
        $hash = hash('sha256', $token);
        foreach ((array) ($cfg['tokens'] ?? []) as $t) {
            if (is_array($t) && isset($t['sha256']) && hash_equals((string) $t['sha256'], $hash)) {
                $apiContexto['token'] = (string) ($t['nombre'] ?? '');
                return $t;
            }
        }
    }
    throw new ApiError(401, 'NO_AUTORIZADO', 'Token ausente o incorrecto.');
}

/* ---------- id_servicio -> equipo en RADIUS ---------- */

/**
 * Busca el equipo DHCP de un servicio de UBB Pagos.
 * Devuelve ['mac', 'ip', 'lista', 'cfg' (VLAN), 'tipo' => 'DHCP'].
 */
/**
 * Respaldo: si integracion_winbox no tiene relación para el servicio, usar la asignación del inventario
 * (asignaciones_equipo, lo que Jamileth asigna a mano). PPPoE por nombre del módem; DHCP por MAC
 * (la del inventario o la que ve el router: +1, TPX +7). Solo si queda exactamente UN equipo en RADIUS.
 * Devuelve el equipo, o null si no hay asignación que se encuentre en RADIUS.
 */
function apiEquipoPorAsignacion(PDO $radius, PDO $jam, int $idServicio): ?array
{
    try {
        $st = $jam->prepare("SELECT e.uisp_nombre, e.mac FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                             WHERE a.id_servicio = ? AND a.fecha_retiro IS NULL");
        $st->execute([$idServicio]);
        $filas = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('API RADIUS: sin asignaciones del inventario: ' . $e->getMessage());
        return null;
    }
    $encontrados = [];
    foreach ($filas as $f) {
        $nombre = trim((string) $f['uisp_nombre']);
        if ($nombre !== '') {
            $st = $radius->prepare("SELECT username FROM radcheck WHERE LOWER(username) = ? AND attribute = 'Cleartext-Password'");
            $st->execute([strtolower($nombre)]);
            if ($st->fetchColumn() !== false) {
                $encontrados['PPPOE|' . strtolower($nombre)] = ['tipo' => 'PPPOE', 'cuenta' => $nombre];
                continue;
            }
        }
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $f['mac']));
        if (strlen($hex) !== 12) {
            continue;
        }
        $paso = preg_match('/^UBB[-_]TPX/i', $nombre) ? 7 : 1;
        foreach ([0, $paso] as $d) {
            $mac = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $d)), 12, '0', STR_PAD_LEFT), 2));
            $st = $radius->prepare("SELECT username FROM radcheck WHERE username = ? AND attribute = 'Auth-Type'");
            $st->execute([$mac]);
            if ($st->fetchColumn() !== false) {
                $encontrados['DHCP|' . $mac] = ['tipo' => 'DHCP', 'mac' => $mac];
                break;
            }
        }
    }
    if (count($encontrados) > 1) {
        throw new ApiError(409, 'SIN_RELACION', "El servicio $idServicio tiene varios equipos asignados en el inventario; no se hace nada para no afectar al equivocado.");
    }
    if (!$encontrados) {
        return null;
    }
    $e = reset($encontrados);
    if ($e['tipo'] === 'PPPOE') {
        return apiEquipoPppoe($radius, $idServicio, (string) $e['cuenta']);
    }
    $cliente = rdLeerCliente($radius, $e['mac']);
    foreach (rdVlans() as $vlan => $cfg) {
        if (strpos((string) $cliente['ip'], $cfg['prefijo']) === 0) {
            return ['mac' => $e['mac'], 'ip' => $cliente['ip'], 'lista' => $cliente['lista'], 'cfg' => $cfg + ['vlan' => (string) $vlan], 'tipo' => 'DHCP'];
        }
    }
    throw new ApiError(409, 'SIN_RELACION', "El equipo asignado al servicio $idServicio tiene una IP que no corresponde a ninguna VLAN migrada.");
}

/**
 * Equipo de un servicio. FUENTE PRINCIPAL: la asignación del inventario (asignaciones_equipo, la que Jamileth
 * actualiza a mano). integracion_winbox (tabla vieja) solo se usa:
 *   - como respaldo, si el servicio todavía no tiene asignación que esté en RADIUS;
 *   - como revisión: si las dos apuntan a equipos DISTINTOS, no se hace nada (409) para no afectar al equivocado.
 */
const API_FLAG_ASIGNACION = '/etc/ubb-panel/api-asignacion-activa';   // si existe: regla nueva (asignación primero)

function apiBuscarEquipo(PDO $radius, int $idServicio): array
{
    return is_file(API_FLAG_ASIGNACION)
        ? apiBuscarEquipoPorAsignacion($radius, $idServicio)
        : apiBuscarEquipoTablaVieja($radius, $idServicio);
}

function apiBuscarEquipoPorAsignacion(PDO $radius, int $idServicio): array
{
    try {
        $jam = apiPdoJamileth();
    } catch (Throwable $e) {
        error_log('API RADIUS: sin base de UBB Pagos: ' . $e->getMessage());
        throw new ApiError(500, 'ERROR_INTERNO', 'No se pudo consultar la base de UBB Pagos.');
    }
    $st = $jam->prepare('SELECT 1 FROM servicios WHERE id_servicio = ?');
    $st->execute([$idServicio]);
    if ($st->fetchColumn() === false) {
        throw new ApiError(404, 'NO_EXISTE', "El servicio $idServicio no existe.");
    }
    try {
        $porAsignacion = apiEquipoPorAsignacion($radius, $jam, $idServicio);   // 409 si tiene varios módems
    } catch (ApiError $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log("API RADIUS: asignación del servicio $idServicio: " . $e->getMessage());
        throw new ApiError(409, 'SIN_RELACION', "El equipo asignado al servicio $idServicio no tiene datos completos en RADIUS.");
    }
    $porTablaVieja = null;
    $errorTablaVieja = null;
    try {
        $porTablaVieja = apiBuscarEquipoTablaVieja($radius, $idServicio);
    } catch (ApiError $e) {
        if ($e->resultado !== 'SIN_RELACION') {
            throw $e;
        }
        $errorTablaVieja = $e;
    }
    $llave = fn (array $q) => ($q['tipo'] ?? '') === 'PPPOE' ? 'P|' . strtolower((string) $q['usuario']) : 'D|' . strtoupper((string) $q['mac']);
    if ($porAsignacion !== null) {
        if ($porTablaVieja !== null && $llave($porAsignacion) !== $llave($porTablaVieja)) {
            throw new ApiError(409, 'SIN_RELACION', "El servicio $idServicio tiene un equipo en la asignación del inventario y otro distinto en la relación vieja; no se hace nada para no afectar al equivocado.");
        }
        return $porAsignacion;
    }
    if ($porTablaVieja !== null) {
        return $porTablaVieja;   // respaldo mientras se completa la asignación
    }
    throw $errorTablaVieja ?? new ApiError(409, 'SIN_RELACION', "El servicio $idServicio no tiene un equipo relacionado.");
}

/** Búsqueda anterior, por integracion_winbox (tabla vieja). Solo se usa desde apiBuscarEquipo(). */
function apiBuscarEquipoTablaVieja(PDO $radius, int $idServicio): array
{
    try {
        $jam = apiPdoJamileth();
    } catch (Throwable $e) {
        error_log('API RADIUS: sin base de UBB Pagos: ' . $e->getMessage());
        throw new ApiError(500, 'ERROR_INTERNO', 'No se pudo consultar la base de UBB Pagos.');
    }
    $st = $jam->prepare('SELECT id_servicio, id_cliente FROM servicios WHERE id_servicio = ?');
    $st->execute([$idServicio]);
    $servicio = $st->fetch();
    if (!$servicio) {
        throw new ApiError(404, 'NO_EXISTE', "El servicio $idServicio no existe.");
    }

    $st = $jam->prepare("SELECT mac, servidor_dhcp FROM integracion_winbox
                         WHERE id_servicio = ? AND id_cliente = ? AND tipo_fuente = 'DHCP'
                           AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%'
                           AND mac IS NOT NULL AND TRIM(mac) <> '' AND servidor_dhcp IS NOT NULL");
    $st->execute([$idServicio, $servicio['id_cliente']]);
    $equipos = [];
    foreach ($st->fetchAll() as $f) {
        $equipos[strtoupper(trim((string) $f['servidor_dhcp'])) . '|' . strtoupper(trim((string) $f['mac']))] = $f;
    }
    if (count($equipos) > 0) {
        // Si además tiene una cuenta PPPoE vigente, no adivinar cuál es la buena.
        $st = $jam->prepare("SELECT COUNT(*) FROM integracion_winbox
                             WHERE id_servicio = ? AND id_cliente = ? AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%'
                               AND pppoe_name IS NOT NULL AND TRIM(pppoe_name) <> ''");
        $st->execute([$idServicio, $servicio['id_cliente']]);
        if ((int) $st->fetchColumn() > 0) {
            throw new ApiError(409, 'SIN_RELACION', "El servicio $idServicio tiene varios equipos relacionados (DHCP y PPPoE); no se hace nada para no afectar al equivocado.");
        }
    }
    if (count($equipos) === 0) {
        // Sin equipo DHCP: ¿tiene cuenta PPPoE relacionada?
        $st = $jam->prepare("SELECT DISTINCT LOWER(TRIM(pppoe_name)) FROM integracion_winbox
                             WHERE id_servicio = ? AND id_cliente = ? AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%'
                               AND pppoe_name IS NOT NULL AND TRIM(pppoe_name) <> ''");
        $st->execute([$idServicio, $servicio['id_cliente']]);
        $cuentas = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($cuentas) === 1) {
            try {
                return apiEquipoPppoe($radius, $idServicio, (string) $cuentas[0]);
            } catch (ApiError $e) {
                // La cuenta que dice integracion_winbox no existe en RADIUS (p. ej. guardó el modelo en vez del usuario):
                // usar la asignación del inventario si apunta a un equipo que sí está en RADIUS.
                if ($e->resultado === 'SIN_RELACION' && ($porAsignacion = apiEquipoPorAsignacion($radius, $jam, $idServicio)) !== null) {
                    return $porAsignacion;
                }
                throw $e;
            }
        }
        if (count($cuentas) === 0 && ($porAsignacion = apiEquipoPorAsignacion($radius, $jam, $idServicio)) !== null) {
            return $porAsignacion;   // servicio nuevo: Jamileth ya lo asignó, aunque integracion_winbox aún no lo tenga
        }
        throw new ApiError(409, 'SIN_RELACION', count($cuentas) === 0
            ? "El servicio $idServicio no tiene un equipo relacionado (ni DHCP ni PPPoE)."
            : "El servicio $idServicio tiene varias cuentas PPPoE relacionadas; no se hace nada para no afectar al equivocado.");
    }
    if (count($equipos) !== 1) {
        throw new ApiError(409, 'SIN_RELACION', "El servicio $idServicio tiene varios equipos relacionados; no se hace nada para no afectar al equivocado.");
    }
    $fila = reset($equipos);
    $cfg = rdVlanPorServidor((string) $fila['servidor_dhcp']);
    if ($cfg === null) {
        throw new ApiError(409, 'SIN_RELACION', 'El servidor DHCP ' . $fila['servidor_dhcp'] . ' todavía no está migrado a RADIUS.');
    }
    try {
        $mac = rdNormalizarMac((string) $fila['mac']);
        $cliente = rdLeerCliente($radius, $mac);
    } catch (Throwable $e) {
        // La MAC de integracion_winbox no está en RADIUS: usar la asignación del inventario si sí lo está.
        if (($porAsignacion = apiEquipoPorAsignacion($radius, $jam, $idServicio)) !== null) {
            return $porAsignacion;
        }
        throw new ApiError(409, 'SIN_RELACION', "El equipo del servicio $idServicio no está dado de alta en RADIUS.");
    }
    if (strpos($cliente['ip'], $cfg['prefijo']) !== 0) {
        throw new ApiError(409, 'SIN_RELACION', "El equipo del servicio $idServicio tiene una IP que no corresponde a su VLAN.");
    }
    return ['mac' => $mac, 'ip' => $cliente['ip'], 'lista' => $cliente['lista'], 'cfg' => $cfg, 'tipo' => 'DHCP'];
}

/**
 * Cuenta PPPoE de un servicio (por su usuario en integracion_winbox). Devuelve lo mismo que un DHCP,
 * con 'tipo' => 'PPPOE', 'usuario', 'perfil' (Mikrotik-Group) y la última MAC con la que se conectó.
 */
function apiEquipoPppoe(PDO $radius, int $idServicio, string $cuenta): array
{
    $st = $radius->prepare("SELECT username FROM radcheck WHERE LOWER(username) = ? AND attribute = 'Cleartext-Password'");
    $st->execute([strtolower($cuenta)]);
    $usuarios = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($usuarios) !== 1) {
        throw new ApiError(409, 'SIN_RELACION', "La cuenta PPPoE del servicio $idServicio ($cuenta) no está dada de alta en RADIUS.");
    }
    $usuario = (string) $usuarios[0];
    $datos = [];
    $st = $radius->prepare("SELECT attribute, value FROM radreply WHERE username = ?");
    $st->execute([$usuario]);
    foreach ($st->fetchAll() as $f) {
        $datos[(string) $f['attribute']] = (string) $f['value'];
    }
    $st = $radius->prepare("SELECT callingstationid FROM radacct WHERE username = ? AND callingstationid <> '' ORDER BY radacctid DESC LIMIT 1");
    $st->execute([$usuario]);
    $mac = strtoupper(str_replace('-', ':', trim((string) $st->fetchColumn())));
    return [
        'tipo' => 'PPPOE',
        'usuario' => $usuario,
        'mac' => preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac) ? $mac : null,
        'ip' => $datos['Framed-IP-Address'] ?? null,
        'lista' => $datos['Mikrotik-Address-List'] ?? '',
        'perfil' => $datos['Mikrotik-Group'] ?? '',
        'cfg' => ['vlan' => null],
    ];
}

/** Tira la sesión PPPoE activa para que el cambio aplique de inmediato (igual que el panel). Devuelve si estaba conectado. */
function apiPpReconectar(\RouterOS\Client $router, string $usuario): bool
{
    $hubo = false;
    $activas = $router->query((new \RouterOS\Query('/ppp/active/print', ['=.proplist=.id']))->where('name', $usuario))->read();
    foreach ($activas as $a) {
        if (isset($a['.id'])) {
            $router->query((new \RouterOS\Query('/ppp/active/remove'))->equal('.id', (string) $a['.id']))->read();
            $hubo = true;
        }
    }
    return $hubo;
}

/** Suspende o reactiva una cuenta PPPoE en RADIUS con los mismos pasos que el botón del panel. */
function apiPpAplicar(PDO $radius, \RouterOS\Client $router, array $eq, string $accion): string
{
    $u = (string) $eq['usuario'];
    $ip = (string) ($eq['ip'] ?? '');
    if ($accion === 'suspender') {
        $radius->beginTransaction();
        $radius->prepare("REPLACE INTO ubb_suspensiones (username, lista_original, ip, origen) VALUES (?, ?, ?, ?)")
            ->execute([$u, 'perfil ' . $eq['perfil'], $ip, API_ORIGEN]);
        $radius->prepare("DELETE FROM radreply WHERE username = ? AND attribute = 'Mikrotik-Address-List'")->execute([$u]);
        $radius->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Address-List', ':=', ?)")
            ->execute([$u, RD_LISTA_DEUDORES]);
        $radius->commit();
        // Antes de tirar la sesión: el monitoreo lo cuenta como corte por pago y no como falla.
        rdAvisarMonitoreo($radius, 'BAJA_PAGO', ['usuario' => $u], 'Adeudo mensual', API_ORIGEN, $ip);
        $conectado = apiPpReconectar($router, $u);
        rdBitacora($radius, $u, $ip, 'suspender', 'PPPoE, estaba ' . $eq['perfil'], API_ORIGEN);
        return "Suspendido: $u ($ip). " . ($conectado ? 'Se tiró la sesión; al reconectarse ve la página de adeudo.' : 'No estaba conectado; al conectarse verá la página de adeudo.');
    }
    $radius->beginTransaction();
    $radius->prepare("DELETE FROM radreply WHERE username = ? AND attribute = 'Mikrotik-Address-List'")->execute([$u]);
    $radius->prepare("DELETE FROM ubb_suspensiones WHERE username = ?")->execute([$u]);
    $radius->commit();
    $conectado = apiPpReconectar($router, $u);
    rdBitacora($radius, $u, $ip, 'reactivar', 'PPPoE, vuelve a ' . $eq['perfil'], API_ORIGEN);
    rdAvisarMonitoreo($radius, 'REACTIVACION', ['usuario' => $u], 'Pago registrado', API_ORIGEN, $ip);
    return "Reactivado: $u ($ip) con su perfil " . $eq['perfil'] . '. ' . ($conectado ? 'Se reconectó.' : 'Tomará su plan al conectarse.');
}

/** Vuelve a leer la cuenta PPPoE después del cambio (lista y perfil). */
function apiPpReleer(PDO $radius, array $eq): array
{
    $st = $radius->prepare("SELECT attribute, value FROM radreply WHERE username = ?");
    $st->execute([$eq['usuario']]);
    $datos = [];
    foreach ($st->fetchAll() as $f) {
        $datos[(string) $f['attribute']] = (string) $f['value'];
    }
    return ['lista' => $datos['Mikrotik-Address-List'] ?? '', 'perfil' => $datos['Mikrotik-Group'] ?? $eq['perfil']] + $eq;
}

/** Estado y plan actuales del equipo (el plan de un suspendido es el que tenía guardado). */
function apiEstado(PDO $radius, array $eq): array
{
    if (($eq['tipo'] ?? '') === 'PPPOE') {
        $suspendido = $eq['lista'] === RD_LISTA_DEUDORES;
        $plan = $eq['perfil'];
        $origen = null;
        if ($suspendido) {
            $st = $radius->prepare('SELECT lista_original, origen FROM ubb_suspensiones WHERE username = ?');
            $st->execute([$eq['usuario']]);
            $s = $st->fetch() ?: [];
            $guardado = preg_replace('/^perfil\s+/i', '', (string) ($s['lista_original'] ?? ''));
            $plan = $guardado !== '' ? $guardado : $plan;
            $origen = strtoupper((string) ($s['origen'] ?? 'PANEL'));
        }
        return ['estado' => $suspendido ? 'SUSPENDIDO' : 'ACTIVO', 'plan' => $plan, 'suspendido_por' => $origen];
    }
    $suspendido = $eq['lista'] === RD_LISTA_DEUDORES;
    $plan = $eq['lista'];
    $origen = null;
    if ($suspendido) {
        $st = $radius->prepare('SELECT lista_original, origen FROM ubb_suspensiones WHERE username = ?');
        $st->execute([$eq['mac']]);
        $s = $st->fetch() ?: [];
        $plan = (string) ($s['lista_original'] ?? '') ?: $eq['cfg']['lista'];
        $origen = strtoupper((string) ($s['origen'] ?? 'PANEL'));
    }
    return [
        'estado' => $suspendido ? 'SUSPENDIDO' : 'ACTIVO',
        'plan' => $plan,
        'suspendido_por' => $origen,
    ];
}

/**
 * Qué es un equipo según RADIUS, buscado por MAC, por cuenta PPPoE o por el nombre que el módem
 * manda al router (host-name de DHCP, solo si está conectado). Solo lectura.
 */
function apiConsultarEquipo(PDO $radius, string $buscado): array
{
    $esMac = (bool) preg_match('/^(?:[0-9A-Fa-f]{2}[:\-]){5}[0-9A-Fa-f]{2}$/', $buscado);
    $mac = null;
    $servidorLease = null;
    if ($esMac) {
        $mac = rdNormalizarMac($buscado);
    } else {
        // ¿Cuenta PPPoE?
        $st = $radius->prepare("SELECT username FROM radcheck WHERE LOWER(username) = ? AND attribute = 'Cleartext-Password'");
        $st->execute([strtolower($buscado)]);
        $usuarios = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($usuarios) === 1) {
            $eq = apiEquipoPppoe($radius, 0, (string) $usuarios[0]);
            $estado = apiEstado($radius, $eq);
            return [
                'tipo' => 'PPPOE', 'nombre' => $eq['usuario'], 'usuario' => $eq['usuario'], 'mac' => $eq['mac'],
                'ip' => $eq['ip'], 'servidor_dhcp' => null, 'vlan' => null,
                'plan' => $estado['plan'], 'estado_actual' => $estado['estado'],
                'servicios_ligados' => apiServiciosDeEquipo(null, $eq['usuario']),
            ];
        }
        // ¿Módem DHCP conectado con ese nombre?
        try {
            $router = uispConectarRouter('10.0.1.6');
            foreach (array_unique([$buscado, strtoupper($buscado)]) as $nombre) {
                foreach (rdRouter($router, (new RouterOS\Query('/ip/dhcp-server/lease/print'))->where('host-name', $nombre)) as $l) {
                    if (!empty($l['mac-address'])) {
                        $mac = rdNormalizarMac((string) $l['mac-address']);
                        $servidorLease = (string) ($l['server'] ?? '');
                        break 2;
                    }
                }
            }
        } catch (Throwable $e) {
            throw new ApiError(502, 'ROUTER_SIN_RESPUESTA', 'No se pudo consultar el router para buscar el nombre del equipo; intenta con su MAC.');
        }
        if ($mac === null) {
            throw new ApiError(404, 'NO_EXISTE', "No hay cuenta PPPoE llamada $buscado ni un módem DHCP conectado con ese nombre. Si es DHCP y está apagado o tiene nombre de fábrica, consulta por su MAC.");
        }
    }
    $st = $radius->prepare('SELECT COUNT(*) FROM radcheck WHERE username = ?');
    $st->execute([$mac]);
    if ((int) $st->fetchColumn() === 0) {
        throw new ApiError(404, 'NO_EXISTE', "La MAC $mac no está dada de alta en RADIUS (DHCP).");
    }
    $cliente = rdLeerCliente($radius, $mac);
    $cfg = null;
    foreach (rdVlans() as $vlan => $c) {
        if ($cliente['ip'] !== '' && strpos($cliente['ip'], $c['prefijo']) === 0) {
            $cfg = $c + ['vlan' => (string) $vlan];
            break;
        }
    }
    $estado = apiEstado($radius, ['tipo' => 'DHCP', 'mac' => $mac, 'lista' => $cliente['lista'], 'cfg' => $cfg ?? ['lista' => '']]);
    return [
        'tipo' => 'DHCP', 'nombre' => $esMac ? null : $buscado, 'usuario' => null, 'mac' => $mac,
        'ip' => $cliente['ip'] !== '' ? $cliente['ip'] : null,
        'servidor_dhcp' => $cfg['servidor'] ?? ($servidorLease ?: null), 'vlan' => $cfg['vlan'] ?? null,
        'plan' => $estado['plan'], 'estado_actual' => $estado['estado'],
        'servicios_ligados' => apiServiciosDeEquipo($mac, null),
    ];
}

/** Servicios de la plataforma donde el equipo está RELACIONADO (para detectar duplicados). */
function apiServiciosDeEquipo(?string $mac, ?string $usuario): array
{
    try {
        $jam = apiPdoJamileth();
        if ($mac !== null) {
            $st = $jam->prepare("SELECT DISTINCT id_servicio FROM integracion_winbox
                                 WHERE UPPER(TRIM(mac)) = ? AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL");
            $st->execute([$mac]);
        } else {
            $st = $jam->prepare("SELECT DISTINCT id_servicio FROM integracion_winbox
                                 WHERE LOWER(TRIM(pppoe_name)) = ? AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL");
            $st->execute([strtolower((string) $usuario)]);
        }
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

/* ---------- Programa ---------- */

// Desde la terminal, comparar-api.php carga solo las funciones (no atiende ninguna petición).
if (PHP_SAPI === 'cli' && defined('API_SOLO_FUNCIONES')) {
    return;
}

try {
    $ruta = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $apiContexto['ruta'] = $ruta;
    try {
        $apiPdo = apiPdoRadius();
    } catch (Throwable $e) {
        error_log('API RADIUS: sin base radius: ' . $e->getMessage());
        throw new ApiError(500, 'ERROR_INTERNO', 'No hay conexión con la base RADIUS.');
    }
    $token = apiAutenticar();

    if (strpos($ruta, API_PREFIJO) !== 0) {
        throw new ApiError(404, 'NO_EXISTE', 'Ruta no válida.');
    }
    $sub = rtrim(substr($ruta, strlen(API_PREFIJO)), '/');
    $metodo = $apiContexto['metodo'];

    /* --- GET /salud --- */
    if ($sub === '/salud' && $metodo === 'GET') {
        $partes = ['api' => true, 'radius' => true];
        try {
            apiPdoJamileth()->query('SELECT 1');
            $partes['base_ubb_pagos'] = true;
        } catch (Throwable $e) {
            $partes['base_ubb_pagos'] = false;
        }
        try {
            $router = uispConectarRouter('10.0.1.6');
            rdRouter($router, new RouterOS\Query('/system/identity/print'));
            $partes['router'] = true;
        } catch (Throwable $e) {
            $partes['router'] = false;
        }
        if (uispSyncActivo()) {
            try {
                $partes['uisp'] = isset($router) && uispPorRouter($router, 'GET', '/version')['ok'];
            } catch (Throwable $e) {
                $partes['uisp'] = false;
            }
        }
        $todo = !in_array(false, $partes, true);
        apiResponder($todo ? 200 : 502, [
            'resultado' => $todo ? 'OK' : 'DEGRADADO',
            'componentes' => $partes,
            'token' => $token['nombre'] ?? '',
            'mensaje' => $todo ? 'Todo responde.' : 'Algún componente no responde.',
        ]);
    }

    /* --- GET /servicios : estado de varios servicios en una sola petición (solo lectura) --- */
    if ($sub === '/servicios') {
        if ($metodo !== 'GET') {
            throw new ApiError(404, 'NO_EXISTE', 'Usa GET para listar servicios.');
        }
        $ids = [];
        $textoIds = trim((string) ($_GET['ids'] ?? ''));
        if ($textoIds !== '') {
            foreach (explode(',', $textoIds) as $i) {
                $i = trim($i);
                if (!ctype_digit($i) || strlen($i) > 10) {
                    throw new ApiError(400, 'DATOS_INVALIDOS', 'ids debe ser una lista de números separados por coma.');
                }
                $ids[(int) $i] = true;
            }
            $ids = array_keys($ids);
            if (count($ids) > 1000) {
                throw new ApiError(400, 'DATOS_INVALIDOS', 'Máximo 1000 ids por consulta.');
            }
        } else {
            try {
                $ids = array_map('intval', apiPdoJamileth()->query(
                    "SELECT id_servicio FROM integracion_winbox
                     WHERE UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL
                       AND (tipo_fuente = 'DHCP' OR (pppoe_name IS NOT NULL AND TRIM(pppoe_name) <> ''))
                     UNION
                     SELECT id_servicio FROM asignaciones_equipo WHERE fecha_retiro IS NULL AND id_servicio IS NOT NULL
                     ORDER BY id_servicio")->fetchAll(PDO::FETCH_COLUMN));
            } catch (Throwable $e) {
                error_log('API RADIUS: sin lista de UBB Pagos: ' . $e->getMessage());
                throw new ApiError(500, 'ERROR_INTERNO', 'No se pudo consultar la base de UBB Pagos.');
            }
        }
        if (isset($token['servicios']) && is_array($token['servicios'])) {
            $ids = array_values(array_intersect($ids, array_map('intval', $token['servicios'])));
        }
        $filtro = strtoupper(trim((string) ($_GET['estado'] ?? '')));
        if (!in_array($filtro, ['', 'ACTIVO', 'SUSPENDIDO'], true)) {
            throw new ApiError(400, 'DATOS_INVALIDOS', 'estado debe ser ACTIVO o SUSPENDIDO.');
        }
        @set_time_limit(120);
        $lista = [];
        $cuenta = ['ACTIVO' => 0, 'SUSPENDIDO' => 0, 'SIN_DATOS' => 0];
        foreach ($ids as $id) {
            try {
                $eq = apiBuscarEquipo($apiPdo, $id);
                $estado = apiEstado($apiPdo, $eq);
                $cuenta[$estado['estado']]++;
                if ($filtro !== '' && $estado['estado'] !== $filtro) {
                    continue;
                }
                $lista[] = [
                    'id_servicio' => $id,
                    'estado_actual' => $estado['estado'],
                    'suspendido_por' => $estado['suspendido_por'],
                    'tipo' => $eq['tipo'],
                    'ip' => $eq['ip'],
                    'mac' => $eq['mac'],
                    'usuario' => $eq['usuario'] ?? null,
                    'plan' => $estado['plan'],
                    'vlan' => $eq['cfg']['vlan'],
                ];
            } catch (ApiError $e) {
                if ($e->http >= 500) {
                    throw $e;
                }
                $cuenta['SIN_DATOS']++;
                if ($filtro === '') {
                    $lista[] = ['id_servicio' => $id, 'estado_actual' => null, 'error' => $e->resultado, 'mensaje' => $e->getMessage()];
                }
            }
        }
        apiResponder(200, [
            'resultado' => 'LISTA',
            'total' => count($lista),
            'resumen' => $cuenta,
            'servicios' => $lista,
            'mensaje' => 'Consulta sin cambios.',
        ]);
    }

    /* --- GET /equipos/{nombre} o /equipos?mac= : qué es un equipo según RADIUS (solo lectura) --- */
    if ($sub === '/equipos' || strpos($sub, '/equipos/') === 0) {
        if ($metodo !== 'GET') {
            throw new ApiError(404, 'NO_EXISTE', 'Usa GET para consultar equipos.');
        }
        if (isset($token['servicios']) && is_array($token['servicios'])) {
            throw new ApiError(401, 'NO_AUTORIZADO', 'Este token de pruebas no puede consultar equipos.');
        }
        $buscado = $sub === '/equipos' ? trim((string) ($_GET['mac'] ?? '')) : rawurldecode(substr($sub, strlen('/equipos/')));
        if ($buscado === '' || !preg_match('/^[A-Za-z0-9_.:\-]{1,64}$/', $buscado)) {
            throw new ApiError(400, 'DATOS_INVALIDOS', 'Indica el nombre del equipo (/equipos/UBB-…) o su MAC (/equipos?mac=AA:BB:…).');
        }
        apiResponder(200, ['resultado' => 'EQUIPO', 'mensaje' => 'Consulta sin cambios.'] + apiConsultarEquipo($apiPdo, $buscado));
    }

    if (!preg_match('#^/servicios/(\d{1,10})(?:/(suspender|reactivar))?$#', $sub, $m)) {
        throw new ApiError(404, 'NO_EXISTE', 'Ruta no válida.');
    }
    $idServicio = (int) $m[1];
    $accion = $m[2] ?? '';
    $apiContexto['id_servicio'] = $idServicio;

    // Token de pruebas: solo sus servicios.
    if (isset($token['servicios']) && is_array($token['servicios'])
        && !in_array($idServicio, array_map('intval', $token['servicios']), true)) {
        throw new ApiError(401, 'NO_AUTORIZADO', 'Este token no tiene permiso para este servicio.');
    }
    // Token de solo consulta: nunca suspende ni reactiva.
    if (!empty($token['solo_lectura']) && $accion !== '') {
        throw new ApiError(403, 'SOLO_LECTURA', 'Este token solo puede consultar estados; no puede suspender ni reactivar.');
    }

    /* --- GET /servicios/{id} --- */
    if ($accion === '') {
        if ($metodo !== 'GET') {
            throw new ApiError(404, 'NO_EXISTE', 'Ruta no válida para ' . $metodo . '.');
        }
        $eq = apiBuscarEquipo($apiPdo, $idServicio);
        $estado = apiEstado($apiPdo, $eq);
        apiResponder(200, [
            'resultado' => 'CONSULTA',
            'id_servicio' => $idServicio,
            'estado_actual' => $estado['estado'],
            'suspendido_por' => $estado['suspendido_por'],
            'tipo' => $eq['tipo'],
            'ip' => $eq['ip'],
            'mac' => $eq['mac'],
            'usuario' => $eq['usuario'] ?? null,
            'plan' => $estado['plan'],
            'vlan' => $eq['cfg']['vlan'],
            'mensaje' => 'Consulta sin cambios.',
        ]);
    }

    /* --- POST /servicios/{id}/suspender|reactivar --- */
    if ($metodo !== 'POST') {
        throw new ApiError(404, 'NO_EXISTE', 'Usa POST para ' . $accion . '.');
    }
    $cuerpo = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($cuerpo)) {
        throw new ApiError(400, 'DATOS_INVALIDOS', 'El cuerpo debe ser JSON.');
    }
    $solicitud = trim((string) ($cuerpo['solicitud_id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $solicitud)) {
        throw new ApiError(400, 'DATOS_INVALIDOS', 'Falta solicitud_id o tiene caracteres no permitidos (máx. 64: letras, números . _ : -).');
    }
    $apiContexto['solicitud_id'] = $solicitud;
    $motivo = substr(trim((string) ($cuerpo['motivo'] ?? '')), 0, 100);
    $referencia = substr(trim((string) ($cuerpo['referencia'] ?? '')), 0, 100);
    $simular = ($cuerpo['simular'] ?? false) === true;
    if (isset($cuerpo['simular']) && !is_bool($cuerpo['simular'])) {
        throw new ApiError(400, 'DATOS_INVALIDOS', 'simular debe ser true o false.');
    }

    // Un solicitud_id solo se procesa una vez (con candado para llamadas simultáneas).
    if (!$simular) {
        $apiPdo->query("SELECT GET_LOCK(" . $apiPdo->quote('api-radius:' . $solicitud) . ", 10)");
        $st = $apiPdo->prepare('SELECT id_servicio, accion, respuesta FROM ubb_api_solicitudes WHERE solicitud_id = ?');
        $st->execute([$solicitud]);
        if ($previa = $st->fetch()) {
            if ((int) $previa['id_servicio'] !== $idServicio || $previa['accion'] !== $accion) {
                throw new ApiError(400, 'DATOS_INVALIDOS', 'Ese solicitud_id ya se usó para otra operación.');
            }
            $original = json_decode((string) $previa['respuesta'], true) ?: [];
            apiResponder(200, ['resultado' => 'REPETIDO', 'resultado_original' => $original['resultado'] ?? null] + $original
                + ['mensaje' => 'Esta solicitud ya se había procesado; no se repitió la acción.']);
        }
    }

    $eq = apiBuscarEquipo($apiPdo, $idServicio);
    $antes = apiEstado($apiPdo, $eq);
    $quiere = $accion === 'suspender' ? 'SUSPENDIDO' : 'ACTIVO';
    $base = [
        'solicitud_id' => $solicitud,
        'id_servicio' => $idServicio,
        'accion' => $accion,
        'estado_anterior' => $antes['estado'],
        'tipo' => $eq['tipo'],
        'usuario' => $eq['usuario'] ?? null,
        'mac' => $eq['mac'] ?? null,
        'ip' => $eq['ip'],
        'plan' => $antes['plan'],
    ];

    // Lo que se cortó a mano desde el panel (p. ej. equipos pendientes de asignar) solo se reactiva desde el panel,
    // después de revisar a quién pertenece el módem. Pagos sí reactiva lo que cortó Pagos o UISP.
    if ($accion === 'reactivar' && $antes['estado'] === 'SUSPENDIDO' && strtoupper((string) ($antes['suspendido_por'] ?? 'PANEL')) === 'PANEL') {
        throw new ApiError(409, 'NO_APLICADO', 'Este servicio se suspendió desde el panel; se reactiva desde el panel después de revisar el módem. No se cambió nada.');
    }

    if ($antes['estado'] === $quiere) {
        $respuesta = ['resultado' => 'SIN_CAMBIOS', 'estado_actual' => $antes['estado']] + $base
            + ['mensaje' => 'El servicio ya estaba ' . strtolower($quiere) . '; no se cambió nada.'];
    } elseif ($simular) {
        apiResponder(200, ['resultado' => 'SIMULADO', 'estado_actual' => $antes['estado'], 'estado_si_se_aplica' => $quiere] + $base
            + ['mensaje' => 'Simulación: el servicio se ' . ($accion === 'suspender' ? 'suspendería' : 'reactivaría') . '. No se cambió nada.']);
    } else {
        try {
            $router = uispConectarRouter($eq['tipo'] === 'PPPOE' ? null : $eq['cfg']['router']);
            if ($eq['tipo'] === 'PPPOE') {
                $router->query(new \RouterOS\Query('/system/identity/print'))->read();   // el router responde
            } else {
                rdIdsLista($router, $eq['ip']);   // comprueba que el router responde antes de cambiar nada
            }
        } catch (Throwable $e) {
            error_log('API RADIUS: router sin respuesta: ' . $e->getMessage());
            throw new ApiError(502, 'ROUTER_SIN_RESPUESTA', 'El router no respondió; no se cambió nada. Se puede reintentar con el mismo solicitud_id.');
        }
        try {
            if ($eq['tipo'] === 'PPPOE') {
                $mensaje = apiPpAplicar($apiPdo, $router, $eq, $accion);
            } else {
                $mensaje = $accion === 'suspender'
                    ? rdSuspender($apiPdo, $router, $eq['mac'], API_ORIGEN)
                    : rdReactivar($apiPdo, $router, $eq['cfg'], $eq['mac'], API_ORIGEN);
            }
        } catch (RuntimeException $e) {
            // Solo las reglas del negocio (RuntimeException "simple", p. ej. una suspensión de UISP que no se
            // pudo quitar allá) se devuelven como 409: en esos casos no se cambió nada. Fallas de base de datos
            // o del router a medio camino se tratan como error interno.
            if (get_class($e) !== RuntimeException::class) {
                throw $e;
            }
            throw new ApiError(409, 'NO_APLICADO', $e->getMessage());
        }
        $quienBit = $eq['tipo'] === 'PPPOE' ? (string) $eq['usuario'] : (string) $eq['mac'];
        if ($motivo !== '' || $referencia !== '') {
            rdBitacora($apiPdo, $quienBit, (string) $eq['ip'], $accion . '-pagos', trim("solicitud $solicitud $motivo $referencia"), API_ORIGEN);
        }
        $despues = $eq['tipo'] === 'PPPOE'
            ? apiEstado($apiPdo, apiPpReleer($apiPdo, $eq))
            : apiEstado($apiPdo, ['lista' => rdLeerCliente($apiPdo, $eq['mac'])['lista']] + $eq);
        $respuesta = ['resultado' => 'APLICADO', 'estado_actual' => $despues['estado']] + $base
            + ['plan' => $despues['plan'], 'mensaje' => $mensaje];
    }

    if ($simular) {
        apiResponder(200, $respuesta);   // una simulación nunca deja el solicitud_id como usado
    }
    $guardar = ['ok' => true] + $respuesta + ['fecha' => date('c')];
    $apiPdo->prepare('INSERT INTO ubb_api_solicitudes (solicitud_id, id_servicio, accion, respuesta) VALUES (?, ?, ?, ?)')
        ->execute([$solicitud, $idServicio, $accion, json_encode($guardar, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    apiResponder(200, $respuesta);
} catch (ApiError $e) {
    apiResponder($e->http, ['resultado' => $e->resultado, 'solicitud_id' => $apiContexto['solicitud_id'], 'id_servicio' => $apiContexto['id_servicio'], 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('API RADIUS: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    apiResponder(500, ['resultado' => 'ERROR_INTERNO', 'solicitud_id' => $apiContexto['solicitud_id'], 'id_servicio' => $apiContexto['id_servicio'], 'mensaje' => 'Falla inesperada; quedó registrada.']);
}
