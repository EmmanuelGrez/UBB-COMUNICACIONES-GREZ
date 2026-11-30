<?php
/*
 * SOLO LECTURA. Compara de dónde sacamos "qué módem es de qué servicio":
 *   A) la ASIGNACIÓN del inventario de la plataforma (lo que Jamileth asigna a mano), y
 *   B) integracion_winbox (lo que usan hoy el panel y la API).
 * Y revisa si el módem asignado existe en RADIUS (PPPoE por nombre; DHCP por MAC, etiqueta +1 / TPX +7).
 *
 *   php comparar-asignaciones.php            busca la tabla de asignaciones y muestra el resumen
 *   php comparar-asignaciones.php --lista    además, los servicios donde A y B no coinciden
 *   php comparar-asignaciones.php --csv      todo para Excel
 * No escribe nada.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opc = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$host = trim((string) (getenv('DB_HOST') ?: ''));
$dsn = $host !== ''
    ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
    : 'mysql:unix_socket=' . (getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock') . ';dbname=radius;charset=utf8mb4';
$radius = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), $opc);
$jam = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
    rtrim((string) file_get_contents('/etc/ubb/jamileth.pass'), "\r\n"), $opc);

$csv = in_array('--csv', $argv, true);
$verLista = in_array('--lista', $argv, true);
$log = function (string $t) use ($csv) { if (!$csv) echo $t; };

/* 1) ¿Qué tabla guarda la asignación equipo -> servicio? (tiene id_equipo e id_servicio) */
$cands = $jam->query("SELECT table_name AS t, GROUP_CONCAT(column_name ORDER BY ordinal_position) AS cols
                      FROM information_schema.columns WHERE table_schema = 'ubb_plataforma'
                      GROUP BY table_name
                      HAVING SUM(column_name = 'id_equipo') > 0 AND SUM(column_name = 'id_servicio') > 0")->fetchAll();
$log("Tablas con id_equipo e id_servicio:\n");
foreach ($cands as $c) $log("  {$c['t']}: {$c['cols']}\n");
$tabla = null;
foreach ($cands as $c) {
    if (stripos($c['t'], 'vw_') === 0) continue;
    if ($tabla === null || preg_match('/asign/i', $c['t'])) $tabla = $c;
}
if ($tabla === null) exit("No encontré la tabla de asignaciones. Pásale la lista de arriba a Grez.\n");
$cols = explode(',', $tabla['cols']);
$log("\nUso: {$tabla['t']}\n");

/* Condición de "asignación vigente" según las columnas que tenga */
$vigente = [];
if (in_array('fecha_retiro', $cols, true)) $vigente[] = 'a.fecha_retiro IS NULL';
if (in_array('fecha_fin', $cols, true)) $vigente[] = 'a.fecha_fin IS NULL';
if (in_array('activo', $cols, true)) $vigente[] = 'a.activo = 1';
if (in_array('estado', $cols, true)) $vigente[] = "UPPER(a.estado) NOT IN ('RETIRADO','DEVUELTO','BAJA','INACTIVO','FINALIZADO')";
$log('Asignación vigente si: ' . ($vigente ? implode(' AND ', $vigente) : '(todas: la tabla no tiene columna de retiro)') . "\n\n");

$sql = "SELECT a.id_servicio, e.uisp_nombre AS nombre, e.mac, ar.nombre AS articulo
        FROM `{$tabla['t']}` a JOIN equipos e ON e.id_equipo = a.id_equipo
        LEFT JOIN articulos_inventario ar ON ar.id_articulo = e.id_articulo"
    . ($vigente ? ' WHERE ' . implode(' AND ', $vigente) : '');
try {
    $asig = $jam->query($sql)->fetchAll();
} catch (Throwable $e) {
    $asig = $jam->query(str_replace(['LEFT JOIN articulos_inventario ar ON ar.id_articulo = e.id_articulo', ', ar.nombre AS articulo'], ['', ', NULL AS articulo'], $sql))->fetchAll();
}

/* Solo módems (no antenas): artículo con "dem" o nombre UBB- */
$porServA = [];
foreach ($asig as $f) {
    $esModem = stripos((string) $f['articulo'], 'dem') !== false || preg_match('/^UBB[-_]/i', (string) $f['nombre']);
    if ($esModem) $porServA[(string) $f['id_servicio']][] = $f;
}

/* 2) integracion_winbox RELACIONADO */
$porServB = [];
foreach ($jam->query("SELECT id_servicio, tipo_fuente, mac, pppoe_name FROM integracion_winbox
                      WHERE UPPER(estado_vinculacion) LIKE 'RELACIONADO%' AND id_servicio IS NOT NULL") as $f) {
    $porServB[(string) $f['id_servicio']][] = $f;
}

/* 3) RADIUS */
$pppoe = [];
foreach ($radius->query("SELECT LOWER(username) u FROM radcheck WHERE attribute = 'Cleartext-Password'") as $f) $pppoe[$f['u']] = true;
$dhcp = [];
foreach ($radius->query("SELECT UPPER(username) u FROM radcheck WHERE attribute = 'Auth-Type'") as $f) $dhcp[$f['u']] = true;
$hexMac = fn ($m) => strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $m));
$fmt = fn ($n) => implode(':', str_split(str_pad(strtoupper(dechex($n)), 12, '0', STR_PAD_LEFT), 2));
$enRadius = function (array $f) use ($pppoe, $dhcp, $hexMac, $fmt): string {
    $n = strtolower(trim((string) $f['nombre']));
    if ($n !== '' && isset($pppoe[$n])) return 'PPPOE ' . $f['nombre'];
    $h = $hexMac($f['mac']);
    if (strlen($h) === 12) {
        foreach ([0, 1, 7, -1, -7] as $d) {
            $m = $fmt(hexdec($h) + $d);
            if (isset($dhcp[$m])) return 'DHCP ' . $m;
        }
    }
    return '';
};

/* 4) Comparar por servicio */
$res = [];
$cuenta = ['coinciden' => 0, 'distinto' => 0, 'solo_asignacion' => 0, 'solo_winbox' => 0, 'varios_modems_asignados' => 0, 'asignado_no_en_radius' => 0];
foreach (array_unique(array_merge(array_keys($porServA), array_keys($porServB))) as $sid) {
    $A = $porServA[$sid] ?? [];
    $B = $porServB[$sid] ?? [];
    $radA = array_map($enRadius, $A);
    $keysA = array_filter(array_map(fn ($r) => strtoupper($r), $radA));
    $keysB = array_map(fn ($b) => strtoupper(trim((string) $b['pppoe_name'])) !== '' && strtoupper($b['tipo_fuente']) !== 'DHCP'
        ? 'PPPOE ' . strtoupper(trim((string) $b['pppoe_name'])) : 'DHCP ' . $fmt(hexdec($hexMac($b['mac']) ?: '0')), $B);
    if (count($A) > 1) $cuenta['varios_modems_asignados']++;
    if ($A && !$keysA) $cuenta['asignado_no_en_radius']++;
    if ($A && !$B) $tipo = 'solo_asignacion';
    elseif (!$A && $B) $tipo = 'solo_winbox';
    elseif ($keysA && array_intersect($keysA, $keysB)) $tipo = 'coinciden';
    else $tipo = 'distinto';
    $cuenta[$tipo]++;
    $res[] = ['servicio' => $sid, 'resultado' => $tipo,
        'asignado' => implode(' | ', array_map(fn ($f, $r) => trim($f['nombre'] . ' ' . $f['mac']) . ($r ? " => $r" : ' => NO EN RADIUS'), $A, $radA)),
        'winbox' => implode(' | ', $keysB)];
}
usort($res, fn ($a, $b) => [$a['resultado'], (int) $a['servicio']] <=> [$b['resultado'], (int) $b['servicio']]);

if ($csv) {
    $o = fopen('php://stdout', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Servicio', 'Resultado', 'Módem asignado en inventario (=> en RADIUS)', 'integracion_winbox (hoy)']);
    foreach ($res as $r) fputcsv($o, array_values($r));
    exit;
}
echo "Servicios con módem asignado en el inventario: " . count($porServA) . "\n";
echo "Servicios con relación en integracion_winbox: " . count($porServB) . "\n\n";
printf("  Coinciden (mismo módem en los dos)          %4d\n", $cuenta['coinciden']);
printf("  Distinto módem                              %4d\n", $cuenta['distinto']);
printf("  Solo en la asignación (winbox no lo tiene)  %4d   <- hoy salen sin relación\n", $cuenta['solo_asignacion']);
printf("  Solo en integracion_winbox                  %4d\n", $cuenta['solo_winbox']);
printf("  Con varios módems asignados                 %4d\n", $cuenta['varios_modems_asignados']);
printf("  Asignado pero no está en RADIUS             %4d\n", $cuenta['asignado_no_en_radius']);
if ($verLista) {
    echo "\n";
    foreach ($res as $r) if ($r['resultado'] !== 'coinciden') printf("%-6s %-16s asignado: %s\n       winbox: %s\n", $r['servicio'], $r['resultado'], $r['asignado'] ?: '—', $r['winbox'] ?: '—');
}
echo "\nNo se cambió nada.\n";
