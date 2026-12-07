<?php
/*
 * SOLO LECTURA. Revisa con qué MAC se conectan de verdad los módems, comparada con la MAC del inventario:
 *
 *   1. REGLA POR TIPO: para TP5, TPX, otros TP y UAC, cuántos se conectan con la MAC del inventario +0, +1, +7…
 *      (la que se suma al dar de alta DHCP; en PPPoE, la que se espera ver al conectarse).
 *   2. DHCP REPETIDOS: el mismo módem dado de alta dos veces (MACs que difieren en 1 o 7).
 *   3. PPPoE CON OTRO EQUIPO: el usuario se conecta con una MAC que no es la de su módem en el inventario.
 *
 *   php revisar-macs.php          resumen y listas (hasta 30 por lista)
 *   php revisar-macs.php --todo   listas completas
 *
 * No cambia nada.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$todo = in_array('--todo', $argv, true);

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
$tipo = function (string $n): string {
    $n = trim($n);
    if (preg_match('/^UBB[-_]TP5[0-9A-F]{4}$/i', $n)) return 'TP5';
    if (preg_match('/^UBB[-_]TPX/i', $n)) return 'TPX';
    if (preg_match('/^UBB[-_]TP/i', $n)) return 'TP otros';
    if (preg_match('/^(UAC[-_]|UBB[-_]UAC)/i', $n)) return 'UAC';
    return 'otro';
};
$delta = function (string $a, string $b) use ($hex): ?int {   // b - a, solo si están cerca
    $ha = $hex($a); $hb = $hex($b);
    if (strlen($ha) !== 12 || strlen($hb) !== 12) return null;
    $d = hexdec($hb) - hexdec($ha);
    if (abs($d) === 0x10000) return $d > 0 ? 1000 : -1000;   // Ubiquiti (UAC): cambia el 4.º byte, mismo equipo
    return abs($d) <= 16 ? $d : null;
};

/* ---------- Inventario (con su servicio vigente) ---------- */
$servDe = [];
foreach ($jam->query("SELECT id_equipo, id_servicio FROM asignaciones_equipo WHERE fecha_retiro IS NULL") as $a) {
    $servDe[(int) $a['id_equipo']][] = (int) $a['id_servicio'];
}
$inv = [];          // por MAC hex
$invNombre = [];    // por nombre en minúsculas
foreach ($jam->query("SELECT id_equipo, TRIM(COALESCE(uisp_nombre,'')) nombre, mac FROM equipos") as $e) {
    $h = $hex($e['mac']);
    if ($e['nombre'] === '' || !preg_match('/^(MCS[-_])?(UBB|UAC)[-_]/i', $e['nombre'])) continue;   // solo módems
    $e['servicios'] = $servDe[(int) $e['id_equipo']] ?? [];
    if (strlen($h) === 12) $inv[$h] = $e;
    $invNombre[strtolower($e['nombre'])] = $e;
}

/* ---------- RADIUS ---------- */
$enLinea = [];
foreach ($radius->query("SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL") as $f) $enLinea[strtoupper((string) $f['username'])] = true;
$dhcp = [];   // hex => ['mac','ip','linea']
foreach ($radius->query("SELECT c.username, (SELECT value FROM radreply r WHERE r.username = c.username AND r.attribute = 'Framed-IP-Address' LIMIT 1) ip
                         FROM radcheck c WHERE c.attribute = 'Auth-Type'") as $f) {
    $dhcp[$hex($f['username'])] = ['mac' => $f['username'], 'ip' => (string) $f['ip'], 'linea' => isset($enLinea[strtoupper($f['username'])])];
}
$ppp = [];
foreach ($radius->query("SELECT c.username,
        (SELECT a.callingstationid FROM radacct a WHERE a.username = c.username AND a.callingstationid <> '' ORDER BY a.radacctid DESC LIMIT 1) ultima
        FROM radcheck c WHERE c.attribute = 'Cleartext-Password'") as $f) {
    $ppp[] = ['usuario' => $f['username'], 'mac' => strtoupper(str_replace('-', ':', trim((string) $f['ultima']))), 'linea' => isset($enLinea[strtoupper($f['username'])])];
}

/* ---------- 1. Regla por tipo ---------- */
$regla = [];   // [DHCP|PPPoE][tipo][delta] => n
// DHCP: módem del inventario conectado por RADIUS con su MAC + d
foreach ($inv as $h => $e) {
    foreach ([0, 1, -1, 7, -7, 2, -2, 3, -3] as $d) {
        $k = $hex($fmt(hexdec($h) + $d));
        if (isset($dhcp[$k]) && $dhcp[$k]['linea']) { $regla['DHCP'][$tipo($e['nombre'])][$d] = ($regla['DHCP'][$tipo($e['nombre'])][$d] ?? 0) + 1; break; }
    }
}
// PPPoE: usuario = nombre del módem; MAC con la que se conectó vs MAC del inventario
$otroEquipo = [];
$sinMacInv = 0;
foreach ($ppp as $p) {
    $e = $invNombre[strtolower($p['usuario'])] ?? null;
    if ($e === null || $p['mac'] === '') continue;
    if (strlen($hex($e['mac'])) !== 12) { $sinMacInv++; continue; }
    $d = $delta((string) $e['mac'], $p['mac']);
    $t = $tipo($e['nombre']);
    $regla['PPPoE'][$t][$d === null ? 'otro equipo' : $d] = ($regla['PPPoE'][$t][$d === null ? 'otro equipo' : $d] ?? 0) + 1;
    if ($d === null || !in_array($d, [0, 1, -1, 7, -7, 1000, -1000], true)) {
        $otroEquipo[] = [$p['usuario'], $fmt(hexdec($hex($e['mac']))), $p['mac'], $e['servicios'], $p['linea'], $d];
    }
}

/* ---------- 2. DHCP repetidos ---------- */
$repetidos = [];
$visto = [];
foreach ($dhcp as $h => $r) {
    foreach ([1, 7] as $d) {
        $k = $hex($fmt(hexdec($h) + $d));
        if (isset($dhcp[$k]) && !isset($visto[$h . $k])) {
            $visto[$h . $k] = true;
            $repetidos[] = [$r, $dhcp[$k], $d];
        }
    }
}

/* ---------- Salida ---------- */
echo "SOLO LECTURA · " . date('Y-m-d H:i') . "\n\n";
echo "== 1. ¿Con qué MAC se conectan? (respecto a la MAC del inventario)\n";
foreach (['DHCP', 'PPPoE'] as $via) {
    echo "  $via:\n";
    foreach (['TP5', 'TPX', 'TP otros', 'UAC', 'otro'] as $t) {
        $c = $regla[$via][$t] ?? [];
        if (!$c) continue;
        arsort($c);
        $total = array_sum($c);
        $partes = [];
        foreach ($c as $d => $n) $partes[] = (abs((int) $d) === 1000 ? '4.º byte +1 (Ubiquiti, mismo equipo)' : (is_int($d) ? ($d >= 0 ? "+$d" : "$d") : $d)) . ": $n (" . round($n * 100 / $total) . '%)';
        printf("    %-9s %4d módems   %s\n", $t, $total, implode(' · ', $partes));
    }
}
echo "  (PPPoE sin MAC en el inventario, no se pudieron comparar: $sinMacInv)\n\n";

echo "== 2. DHCP repetidos (el mismo módem dado de alta dos veces): " . count($repetidos) . "\n";
foreach ($todo ? $repetidos : array_slice($repetidos, 0, 30) as [$a, $b, $d]) {
    printf("    %s %-12s %-10s  y  %s %-12s %-10s  (difieren en %d)\n",
        $a['mac'], $a['ip'], $a['linea'] ? 'EN LÍNEA' : 'sin sesión', $b['mac'], $b['ip'], $b['linea'] ? 'EN LÍNEA' : 'sin sesión', $d);
}
if (!$todo && count($repetidos) > 30) echo "    … y " . (count($repetidos) - 30) . " más (--todo)\n";
echo "    → Los que tienen uno EN LÍNEA y otro sin sesión se borran con 'Borrar repetido' en el panel.\n\n";

echo "== 3. PPPoE que se conectan con una MAC que no es la de su módem: " . count($otroEquipo) . "\n";
foreach ($todo ? $otroEquipo : array_slice($otroEquipo, 0, 30) as [$u, $mInv, $mCon, $servs, $linea, $d]) {
    printf("    %-16s inventario %s  se conectó con %s %s  servicio %s%s\n", $u, $mInv, $mCon,
        $d === null ? '(otro equipo)' : '(difiere en ' . $d . ')', $servs ? implode(',', $servs) : '—', $linea ? ' · EN LÍNEA' : '');
}
if (!$todo && count($otroEquipo) > 30) echo "    … y " . (count($otroEquipo) - 30) . " más (--todo)\n";
echo "\nNo se cambió nada.\n";
