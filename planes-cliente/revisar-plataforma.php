<?php
/*
 * SOLO LECTURA. Revisa que los datos de la plataforma de Jamileth (inventario y servicios) estén bien
 * armados, porque de ahí sale el nombre del cliente, el equipo de cada servicio y a quién corta la API.
 *
 *   php revisar-plataforma.php              resumen con 5 ejemplos por problema
 *   php revisar-plataforma.php --todo       todos los casos
 *   php revisar-plataforma.php --csv        todo en CSV (para pasárselo a Jamileth)
 *
 * No escribe nada en ninguna base.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$todo = in_array('--todo', $argv, true);
$csv = in_array('--csv', $argv, true);

$host = trim((string) (getenv('DB_HOST') ?: ''));
$dsn = $host !== ''
    ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
    : 'mysql:unix_socket=' . (getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock') . ';dbname=radius;charset=utf8mb4';
$opc = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$radius = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), $opc);
$jam = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
    rtrim((string) file_get_contents('/etc/ubb/jamileth.pass'), "\r\n"), $opc);

$hex = fn ($m) => strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $m));
$fmt = fn ($n) => implode(':', str_split(str_pad(strtoupper(dechex($n)), 12, '0', STR_PAD_LEFT), 2));

/* ---------- Datos ---------- */
$equipos = $jam->query("SELECT id_equipo, TRIM(COALESCE(uisp_nombre,'')) nombre, TRIM(COALESCE(mac,'')) mac, estado FROM equipos")->fetchAll();
$sqlAsig = "SELECT a.id_asignacion, a.id_servicio, a.id_equipo, e.id_equipo existe, e.uisp_nombre nombre, e.mac, ar.nombre articulo
            FROM asignaciones_equipo a LEFT JOIN equipos e ON e.id_equipo = a.id_equipo
            LEFT JOIN articulos_inventario ar ON ar.id_articulo = e.id_articulo
            WHERE a.fecha_retiro IS NULL";
try {
    $asig = $jam->query($sqlAsig)->fetchAll();
} catch (Throwable $e) {
    $asig = $jam->query(str_replace(['LEFT JOIN articulos_inventario ar ON ar.id_articulo = e.id_articulo', ', ar.nombre articulo'], ['', ', NULL articulo'], $sqlAsig))->fetchAll();
}
/* Módem = artículo con "dem" o nombre UBB-/UAC_. Las antenas (LBE, LiteBeam…) no van en RADIUS y no cuentan como segundo equipo. */
$esModem = fn (array $a) => stripos((string) $a['articulo'], 'dem') !== false || preg_match('/^(MCS[-_])?(UBB|UAC)[-_]/i', (string) $a['nombre']);
$servicios = [];
foreach ($jam->query("SELECT id_servicio, estado, tecnologia, uisp_service_id FROM servicios") as $s) {
    $servicios[(int) $s['id_servicio']] = $s;
}
$winbox = $jam->query("SELECT id_servicio, tipo_fuente, mac, pppoe_name FROM integracion_winbox
                       WHERE UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL")->fetchAll();
$pppoe = [];
foreach ($radius->query("SELECT LOWER(username) u FROM radcheck WHERE attribute = 'Cleartext-Password'") as $f) $pppoe[$f['u']] = true;
$dhcp = [];
foreach ($radius->query("SELECT UPPER(username) u FROM radcheck WHERE attribute = 'Auth-Type'") as $f) $dhcp[$f['u']] = true;

$enRadius = function (string $nombre, string $mac) use ($pppoe, $dhcp, $hex, $fmt): bool {
    if ($nombre !== '' && isset($pppoe[strtolower($nombre)])) return true;
    $h = $hex($mac);
    if (strlen($h) !== 12) return false;
    foreach ([0, 1, -1, 7, -7] as $d) if (isset($dhcp[$fmt(hexdec($h) + $d)])) return true;
    return false;
};

$problemas = [];   // clave => ['titulo', 'para', casos[]]
$agrega = function (string $clave, string $titulo, string $para, string $caso) use (&$problemas) {
    $problemas[$clave] ??= ['titulo' => $titulo, 'para' => $para, 'casos' => []];
    $problemas[$clave]['casos'][] = $caso;
};

/* ---------- 1. Equipos (inventario) ---------- */
$porMac = $porNombre = [];
foreach ($equipos as $e) {
    $n = $e['nombre'];
    $h = $hex($e['mac']);
    $quien = "equipo #{$e['id_equipo']} " . ($n !== '' ? $n : '(sin nombre)') . ' ' . ($e['mac'] !== '' ? $e['mac'] : '(sin MAC)');
    if ($e['mac'] === '') {
        $agrega('e_sin_mac', 'Equipo sin MAC', 'Jamileth', $quien);
    } elseif (strlen($h) !== 12) {
        $agrega('e_mac_mala', 'MAC mal escrita (no son 12 caracteres hexadecimales)', 'Jamileth', $quien);
    } else {
        $porMac[$h][] = $quien;
    }
    if ($n === '') {
        $agrega('e_sin_nombre', 'Equipo sin nombre de red', 'Jamileth', $quien);
        continue;
    }
    $porNombre[strtolower($n)][] = $quien;
    if (preg_match('/^UBB-TPX?([0-9A-F]{4,6})$/i', $n, $m)) {
        // El nombre trae el final de la MAC: debe cuadrar con la MAC guardada (etiqueta o router, ±1 / ±7).
        if (strlen($h) === 12) {
            $cola = substr(strtoupper($m[1]), -4);   // el primer carácter tras TP/TPX no es de la MAC
            $cuadra = false;
            foreach ([0, 1, -1, 2, -2, 7, -7] as $d) {
                if (substr($hex($fmt(hexdec($h) + $d)), -strlen($cola)) === $cola) { $cuadra = true; break; }
            }
            if (!$cuadra) $agrega('e_nombre_mac', 'El nombre no corresponde a la MAC (MAC revuelta o de otro equipo)', 'Jamileth', $quien);
        }
    } elseif (preg_match('/^UBB[-_ ]/i', $n) && !preg_match('/^UBB-[A-Z0-9]+$/i', $n)) {
        $agrega('e_nombre_raro', 'Nombre con espacio, guion bajo u otro carácter raro', 'Jamileth', $quien);
    }
}
foreach ($porMac as $h => $l) if (count($l) > 1) $agrega('e_mac_rep', 'La misma MAC en varios equipos', 'Jamileth', implode('  |  ', $l));
foreach ($porNombre as $n => $l) if (count($l) > 1) $agrega('e_nombre_rep', 'El mismo nombre en varios equipos', 'Jamileth', implode('  |  ', $l));

/* ---------- 2. Asignaciones vigentes ---------- */
$equiposPorServ = $servPorEquipo = [];
foreach ($asig as $a) {
    $sid = (int) $a['id_servicio'];
    $quien = "servicio $sid ← " . ($a['nombre'] ?: '(sin nombre)') . ' ' . ($a['mac'] ?: '(sin MAC)');
    if ($a['existe'] === null) {
        $agrega('a_equipo_no_existe', 'Asignación a un equipo que no existe', 'Jamileth', "servicio $sid ← equipo #{$a['id_equipo']}");
        continue;
    }
    if (!isset($servicios[$sid])) {
        $agrega('a_serv_no_existe', 'Asignación a un servicio que no existe', 'Jamileth', $quien);
        continue;
    }
    $servPorEquipo[(int) $a['id_equipo']][] = "servicio $sid";
    if (!$esModem($a)) {
        $antenas = ($antenas ?? 0) + 1;
        continue;
    }
    $equiposPorServ[$sid][] = $quien;
    $est = strtoupper((string) $servicios[$sid]['estado']);
    if (!in_array($est, ['ACTIVO', 'SUSPENDIDO'], true)) {
        $agrega('a_serv_baja', 'Módem asignado a un servicio dado de baja (debería retirarse)', 'Jamileth', "$quien  (servicio $est)");
    }
    if (!$enRadius((string) $a['nombre'], (string) $a['mac'])) {
        $agrega('a_no_radius', 'Módem asignado que no está dado de alta en RADIUS', 'Grez (alta) o Jamileth (si el dato está mal)', $quien);
    }
}
foreach ($equiposPorServ as $sid => $l) if (count($l) > 1) $agrega('a_varios', 'Servicio con más de un MÓDEM asignado', 'Jamileth', implode('  |  ', $l));
foreach ($servPorEquipo as $eid => $l) if (count($l) > 1) $agrega('a_equipo_2serv', 'Un equipo asignado a varios servicios a la vez', 'Jamileth', "equipo #$eid → " . implode(', ', $l));

/* ---------- 3. Servicios ---------- */
$estados = [];
foreach ($servicios as $sid => $s) {
    $est = strtoupper((string) $s['estado']);
    $estados[$est] = ($estados[$est] ?? 0) + 1;
    if ($est === 'ACTIVO' && !isset($equiposPorServ[$sid])) {
        $agrega('s_activo_sin_equipo', 'Servicio ACTIVO sin módem asignado', 'Jamileth', "servicio $sid · " . ($s['tecnologia'] ?: 'sin tecnología') . ' · UISP ' . ($s['uisp_service_id'] ?: '—'));
    }
    if (in_array($est, ['ACTIVO', 'SUSPENDIDO'], true) && empty($s['uisp_service_id'])) {
        $agrega('s_sin_uisp', 'Servicio sin número de UISP', 'Jamileth', "servicio $sid · $est");
    }
}

/* ---------- 4. integracion_winbox (tabla vieja, todavía la usa la API) ---------- */
$winPorServ = [];
foreach ($winbox as $w) {
    $sid = (int) $w['id_servicio'];
    $esPppoe = strtoupper((string) $w['tipo_fuente']) !== 'DHCP' && trim((string) $w['pppoe_name']) !== '';
    $winPorServ[$sid][] = $esPppoe ? 'PPPoE ' . trim((string) $w['pppoe_name']) : 'DHCP ' . $w['mac'];
    if ($esPppoe && !isset($pppoe[strtolower(trim((string) $w['pppoe_name']))])) {
        $agrega('w_pppoe_falso', 'winbox: nombre PPPoE que no existe en RADIUS (no migrado, mal escrito o el modelo)', 'Jamileth (sincronización)', "servicio $sid · \"{$w['pppoe_name']}\"");
    }
}
foreach ($winPorServ as $sid => $l) if (count(array_unique($l)) > 1) $agrega('w_varios', 'winbox: servicio con varios equipos relacionados', 'Jamileth', "servicio $sid → " . implode(', ', array_unique($l)));

/* ---------- Salida ---------- */
$orden = ['e_sin_mac', 'e_mac_mala', 'e_mac_rep', 'e_nombre_rep', 'e_nombre_mac', 'e_nombre_raro', 'e_sin_nombre',
          'a_equipo_no_existe', 'a_serv_no_existe', 'a_varios', 'a_equipo_2serv', 'a_serv_baja', 'a_no_radius',
          's_activo_sin_equipo', 's_sin_uisp', 'w_pppoe_falso', 'w_varios'];

if ($csv) {
    $o = fopen('php://stdout', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Problema', 'Quién lo corrige', 'Caso']);
    foreach ($orden as $k) foreach ($problemas[$k]['casos'] ?? [] as $c) fputcsv($o, [$problemas[$k]['titulo'], $problemas[$k]['para'], $c]);
    exit;
}

echo "SOLO LECTURA · " . date('Y-m-d H:i') . "\n\n";
echo "Plataforma: " . count($equipos) . " equipos · " . count($asig) . " asignaciones vigentes · " . count($servicios) . " servicios · " . count($winbox) . " filas winbox RELACIONADO\n";
echo "Asignaciones de antenas u otros equipos (no módem, no se revisan contra RADIUS): " . ($antenas ?? 0) . "\n";
echo "Servicios por estado: ";
arsort($estados);
echo implode(' · ', array_map(fn ($k, $v) => "$k $v", array_keys($estados), $estados)) . "\n\n";

$bloques = ['e_' => 'EQUIPOS (inventario)', 'a_' => 'ASIGNACIONES (equipo ↔ servicio)', 's_' => 'SERVICIOS', 'w_' => 'TABLA VIEJA integracion_winbox'];
foreach ($bloques as $pre => $titulo) {
    echo "== $titulo\n";
    $hay = false;
    foreach ($orden as $k) {
        if (strpos($k, $pre) !== 0 || empty($problemas[$k])) continue;
        $hay = true;
        $p = $problemas[$k];
        printf("  %4d  %s  [corrige: %s]\n", count($p['casos']), $p['titulo'], $p['para']);
        foreach ($todo ? $p['casos'] : array_slice($p['casos'], 0, 5) as $c) echo "          - $c\n";
        if (!$todo && count($p['casos']) > 5) echo "          … y " . (count($p['casos']) - 5) . " más (--todo o --csv)\n";
    }
    if (!$hay) echo "     ✓ sin problemas\n";
    echo "\n";
}
echo "No se cambió nada.\n";
