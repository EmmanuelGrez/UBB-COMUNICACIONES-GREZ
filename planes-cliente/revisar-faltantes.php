<?php
/*
 * SOLO LECTURA. Servicios que la plataforma relaciona con un equipo (usuario PPPoE o MAC) que NO está en RADIUS,
 * y por eso Pagos no los puede cortar. Para cada uno dice qué pasa:
 *
 *   A LA ANTIGUA   la cuenta existe en el router (/ppp/secret) pero no en RADIUS  -> pasarla a RADIUS (Grez)
 *   NOMBRE PARECIDO en RADIUS (o en el router) hay una cuenta casi igual        -> corregir el nombre (Jamileth)
 *   DHCP SIN ALTA  la MAC no está en RADIUS                                      -> revisar alta / VLAN (Grez)
 *   NO APARECE     no está en ningún lado                                       -> que el inge revise (Ingeniero)
 *
 *   php revisar-faltantes.php                 todos los ACTIVOS y SUSPENDIDOS que estén así
 *   php revisar-faltantes.php 20 147 189      solo esos servicios
 *   php revisar-faltantes.php --csv           en CSV
 *
 * No cambia nada: en el router solo LEE la lista de cuentas (/ppp/secret, sin contraseñas) y las sesiones activas.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../vendor/autoload.php';         // librería del router (RouterOS)
require_once __DIR__ . '/radius-dhcp-acciones.php';   // rdVlans(), uispConectarRouter()

$csv = in_array('--csv', $argv, true);
$soloIds = array_map('intval', array_filter(array_slice($argv, 1), 'ctype_digit'));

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
// Clave para comparar nombres: minúsculas, sin - _ espacios ni "posiblemente", sin ceros a la izquierda en números.
$clave = function (string $n): string {
    $n = strtolower(trim(str_ireplace('posiblemente', '', $n)));
    $n = preg_replace('/[^a-z0-9]/', '', $n);
    return preg_replace_callback('/\d+/', fn ($m) => (string) (int) $m[0], $n);
};
// Últimos 4 hexadecimales del nombre (UBB-TP5E5B44 -> 5B44), para encontrar parecidos.
$cola = fn (string $n) => preg_match('/([0-9a-f]{4})$/i', trim($n), $m) ? strtolower($m[1]) : '';

/* ---------- RADIUS ---------- */
$ppp = [];            // clave -> usuario real
$pppPorCola = [];     // cola -> [usuarios]
foreach ($radius->query("SELECT username FROM radcheck WHERE attribute = 'Cleartext-Password'") as $f) {
    $u = (string) $f['username'];
    $ppp[$clave($u)] = $u;
    if (($c = $cola($u)) !== '') $pppPorCola[$c][] = $u;
}
$dhcp = [];
foreach ($radius->query("SELECT UPPER(username) u FROM radcheck WHERE attribute = 'Auth-Type'") as $f) $dhcp[$f['u']] = true;
$cortadosPendientes = [];
try {
    foreach ($radius->query("SELECT DISTINCT mac FROM ubb_bitacora WHERE accion = 'pendientes'") as $f) {
        $cortadosPendientes[$clave((string) $f['mac'])] = (string) $f['mac'];
    }
} catch (Throwable $e) {
}

/* ---------- Router PPPoE (solo lectura) ---------- */
$secretos = [];       // clave -> ['name','disabled','profile']
$secPorCola = [];
$activos = [];
$routerError = '';
try {
    $router = uispConectarRouter('10.0.1.6');
    $res = $router->query(new \RouterOS\Query('/ppp/secret/print', ['=.proplist=name,disabled,profile']))->read();
    foreach ($res as $s) {
        if (!isset($s['name'])) continue;
        $secretos[$clave($s['name'])] = $s;
        if (($c = $cola($s['name'])) !== '') $secPorCola[$c][] = $s['name'];
    }
    foreach ($router->query(new \RouterOS\Query('/ppp/active/print', ['=.proplist=name']))->read() as $a) {
        if (isset($a['name'])) $activos[$clave($a['name'])] = true;
    }
} catch (Throwable $e) {
    $routerError = $e->getMessage();
}

/* ---------- Plataforma ---------- */
$servicios = [];
foreach ($jam->query("SELECT s.id_servicio, s.estado, CONCAT_WS(' ', c.nombre, c.apellido_paterno, c.apellido_materno) cliente
                      FROM servicios s JOIN clientes c ON c.id_cliente = s.id_cliente") as $s) {
    $servicios[(int) $s['id_servicio']] = $s;
}
$nombres = $macs = [];
foreach ($jam->query("SELECT id_servicio, tipo_fuente, mac, pppoe_name FROM integracion_winbox
                      WHERE UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL") as $w) {
    $sid = (int) $w['id_servicio'];
    if (trim((string) $w['pppoe_name']) !== '' && strtoupper((string) $w['tipo_fuente']) !== 'DHCP') $nombres[$sid][trim($w['pppoe_name'])] = true;
    elseif (strlen($hex($w['mac'])) === 12) $macs[$sid][$hex($w['mac'])] = true;
}
foreach ($jam->query("SELECT a.id_servicio, e.uisp_nombre, e.mac FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                      WHERE a.fecha_retiro IS NULL") as $a) {
    $sid = (int) $a['id_servicio'];
    $n = trim((string) $a['uisp_nombre']);
    if (!preg_match('/^(MCS[-_])?(UBB|UAC)[-_]/i', $n)) continue;          // antenas no
    $nombres[$sid][$n] = true;
    if (strlen($hex($a['mac'])) === 12) $macs[$sid][$hex($a['mac'])] = true;
}

/* ---------- Revisión ---------- */
$ids = $soloIds ?: array_keys($servicios);
sort($ids);
$filas = [];
foreach ($ids as $sid) {
    if (!isset($servicios[$sid])) { $filas[] = [$sid, '', '', 'NO EXISTE', 'El servicio no existe en la plataforma', '-']; continue; }
    $s = $servicios[$sid];
    $est = strtoupper((string) $s['estado']);
    if (!$soloIds && !in_array($est, ['ACTIVO', 'SUSPENDIDO'], true)) continue;
    $ns = array_keys($nombres[$sid] ?? []);
    $ms = array_keys($macs[$sid] ?? []);
    if (!$ns && !$ms) {
        if ($soloIds) $filas[] = [$sid, $est, $s['cliente'], 'SIN DATOS', 'La plataforma no tiene usuario ni MAC', 'Jamileth / Ingeniero'];
        continue;
    }
    // ¿Alguno ya está en RADIUS? Entonces no es de este reporte.
    $enRadius = [];
    foreach ($ns as $n) if (isset($ppp[$clave($n)]) && strcasecmp($ppp[$clave($n)], $n) === 0) $enRadius[] = $n;
    foreach ($ms as $m) foreach ([0, 1, -1, 7, -7] as $d) if (isset($dhcp[$fmt(hexdec($m) + $d)])) { $enRadius[] = $fmt(hexdec($m) + $d); break; }
    if ($enRadius) {
        if ($soloIds) $filas[] = [$sid, $est, $s['cliente'], 'YA EN RADIUS', implode(', ', array_unique($enRadius)) . (count($ns) + count($ms) > 1 ? ' (la plataforma tiene más de un equipo)' : ''), count($ns) + count($ms) > 1 ? 'Jamileth (dejar uno)' : '-'];
        continue;
    }
    $det = [];
    $tipo = '';
    $quien = '';
    foreach ($ns as $n) {
        $k = $clave($n);
        if (isset($ppp[$k])) {
            $tipo = $tipo ?: 'NOMBRE PARECIDO';
            $quien = $quien ?: 'Jamileth (corregir nombre)';
            $det[] = "\"$n\" en RADIUS se llama {$ppp[$k]}" . (isset($activos[$k]) ? ' · CONECTADA' : '');
            continue;
        }
        if (isset($secretos[$k])) {
            $sec = $secretos[$k];
            $tipo = 'A LA ANTIGUA';
            $quien = 'Grez (pasar a RADIUS)';
            $det[] = "\"$n\" está en el router como {$sec['name']}" . (($sec['disabled'] ?? '') === 'true' ? ' (DESHABILITADA)' : '')
                . ' · perfil ' . ($sec['profile'] ?? '?') . (isset($activos[$k]) ? ' · CONECTADA' : ' · no conectada');
            continue;
        }

        $c = $cola($n);
        $pares = array_values(array_unique(array_merge($pppPorCola[$c] ?? [], $secPorCola[$c] ?? [])));
        if ($c !== '' && $pares && count($pares) <= 3) {
            $tipo = $tipo ?: 'NOMBRE PARECIDO';
            $quien = $quien ?: 'Jamileth (confirmar nombre)';
            $det[] = "\"$n\" no existe; parecidos: " . implode(', ', $pares);
            continue;
        }
        $det[] = "\"$n\" no existe en RADIUS" . ($routerError === '' ? ' ni en el router' : ' (router sin revisar)') . "";
    }
    foreach ($ms as $m) {
        $det[] = 'MAC ' . $fmt(hexdec($m)) . ' no está en RADIUS';
        $tipo = $tipo ?: 'DHCP SIN ALTA';
        $quien = $quien ?: 'Grez (revisar alta / VLAN)';
    }
    foreach (array_merge($ns, array_map(fn ($m) => $fmt(hexdec($m)), $ms)) as $x) {
        if (isset($cortadosPendientes[$clave($x)])) $det[] = "OJO: $x se cortó en Pendientes";
    }
    if ($tipo === '' && $routerError !== '' && $ns) { $tipo = 'SIN REVISAR'; $quien = 'Volver a correr (no se leyó el router)'; }
    if ($tipo === '') { $tipo = 'NO APARECE'; $quien = 'Ingeniero (ver qué equipo tiene)'; }
    $filas[] = [$sid, $est, $s['cliente'], $tipo, implode(' | ', $det), $quien];
}

if ($csv) {
    $o = fopen('php://stdout', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Servicio', 'Estado plataforma', 'Cliente', 'Qué pasa', 'Detalle', 'Quién lo arregla']);
    foreach ($filas as $f) fputcsv($o, $f);
    exit;
}
echo "SOLO LECTURA · " . date('Y-m-d H:i') . "\n";
echo $routerError !== '' ? "⚠ No se pudo leer el router 10.0.1.6 ($routerError): no se sabe cuáles están a la antigua.\n" : "Router 10.0.1.6 leído: " . count($secretos) . " cuentas locales, " . count($activos) . " conectadas.\n";
$cuenta = [];
foreach ($filas as $f) $cuenta[$f[3]] = ($cuenta[$f[3]] ?? 0) + 1;
echo "\n";
foreach ($cuenta as $t => $n) printf("  %4d  %s\n", $n, $t);
echo "\n";
foreach ($filas as $f) {
    printf("%-5s %-10s %-15s %s\n      %s  [%s]\n", $f[0], $f[1], $f[3], $f[2], $f[4], $f[5]);
}
echo "\nNo se cambió nada.\n";
