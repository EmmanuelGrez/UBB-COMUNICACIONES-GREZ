<?php
/*
 * SOLO LECTURA. Para cada servicio: qué equipos tiene en la plataforma (RELACIONADO / RETIRADO)
 * y qué dice RADIUS de cada uno (existe, IP, plan o suspendido, sesión abierta).
 *   php revisar-servicios.php 127 328 496
 *   php revisar-servicios.php --equipo=UBB-TP5F1F1        (en qué servicios aparece un equipo)
 *   php revisar-servicios.php --cliente="laura hernandez"  (servicios de un cliente por nombre)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function rsBD(): PDO
{
    $host = trim((string) (getenv('DB_HOST') ?: ''));
    $socket = getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock';
    $dsn = $host !== ''
        ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
        : 'mysql:unix_socket=' . $socket . ';dbname=radius;charset=utf8mb4';
    return new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
$radius = rsBD();
$jam = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
    rtrim((string) file_get_contents('/etc/ubb/jamileth.pass'), "\r\n"),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

function rsRadius(PDO $r, string $usuario): string
{
    $st = $r->prepare("SELECT attribute, value FROM radreply WHERE username = ?");
    $st->execute([$usuario]);
    $at = [];
    foreach ($st as $f) $at[$f['attribute']] = $f['value'];
    $st = $r->prepare("SELECT COUNT(*) FROM radcheck WHERE username = ?");
    $st->execute([$usuario]);
    if ((int) $st->fetchColumn() === 0) return 'NO existe en RADIUS';
    $plan = $at['Mikrotik-Address-List'] ?? ($at['Mikrotik-Group'] ?? '-');
    $st = $r->prepare("SELECT COUNT(*) FROM ubb_suspensiones WHERE username = ?");
    $st->execute([$usuario]);
    $susp = (int) $st->fetchColumn() > 0;
    $st = $r->prepare("SELECT acctstarttime FROM radacct WHERE username = ? AND acctstoptime IS NULL ORDER BY acctstarttime DESC LIMIT 1");
    $st->execute([$usuario]);
    $ses = $st->fetchColumn();
    return 'IP ' . ($at['Framed-IP-Address'] ?? '-') . ' · ' . $plan . ($susp ? ' · SUSPENDIDO' : '')
        . ' · ' . ($ses ? "sesión desde $ses" : 'sin sesión');
}
function rsMostrar(PDO $jam, PDO $radius, array $filas): void
{
    foreach ($filas as $f) {
        $tipo = strtoupper((string) $f['tipo_fuente']);
        $usuario = $tipo === 'DHCP' ? strtoupper(trim((string) $f['mac'])) : trim((string) $f['pppoe_name']);
        printf("   %-12s %-5s %-18s %-16s -> %s\n", $f['estado_vinculacion'], $tipo, $usuario !== '' ? $usuario : '(vacío)',
            (string) ($f['hostname'] ?? ''), $usuario !== '' ? rsRadius($radius, $usuario) : '');
    }
}

$equipo = null;
foreach ($argv as $a) if (strpos($a, '--equipo=') === 0) $equipo = substr($a, 9);
$cols = 'w.id_servicio, w.tipo_fuente, w.mac, w.hostname, w.pppoe_name, w.estado_vinculacion';
if ($equipo !== null) {
    $st = $jam->prepare("SELECT $cols FROM integracion_winbox w
        WHERE UPPER(w.pppoe_name) = UPPER(?) OR UPPER(w.hostname) = UPPER(?) OR UPPER(w.mac) = UPPER(?) ORDER BY w.id_servicio");
    $st->execute([$equipo, $equipo, $equipo]);
    echo "Equipo $equipo en la plataforma:\n";
    // 1) Asignación del inventario (lo que se asigna a mano; es lo que usa el panel)
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $equipo));
    $st2 = $jam->prepare("SELECT a.id_servicio, a.fecha_retiro, e.uisp_nombre, e.mac,
                                 CONCAT_WS(' ', c.nombre, c.apellido_paterno, c.apellido_materno) AS cliente
                          FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                          LEFT JOIN servicios s ON s.id_servicio = a.id_servicio LEFT JOIN clientes c ON c.id_cliente = s.id_cliente
                          WHERE UPPER(TRIM(e.uisp_nombre)) = UPPER(?) OR (? <> '' AND UPPER(REPLACE(REPLACE(e.mac, ':', ''), '-', '')) = ?)
                          ORDER BY a.fecha_retiro IS NULL DESC, a.id_servicio");
    $st2->execute([$equipo, strlen($hex) === 12 ? $hex : '', $hex]);
    $asig = $st2->fetchAll();
    echo "  Asignación del inventario:\n";
    if (!$asig) echo "    (sin asignación)\n";
    foreach ($asig as $f) {
        echo '    ' . ($f['fecha_retiro'] === null ? 'VIGENTE ' : 'retirada') . "  servicio {$f['id_servicio']} · " . trim((string) $f['cliente'])
            . ($f['fecha_retiro'] !== null ? " (retirado {$f['fecha_retiro']})" : '') . "\n";
    }
    // 2) integracion_winbox (tabla vieja, de respaldo)
    echo "  integracion_winbox (respaldo):\n";
    $filasW = $st->fetchAll();
    if (!$filasW) echo "    (sin filas)\n";
    foreach ($filasW as $f) { echo "  servicio {$f['id_servicio']}\n"; rsMostrar($jam, $radius, [$f]); }
    exit;
}
$ids = [];
foreach ($argv as $a) {
    if (strpos($a, '--cliente=') !== 0) continue;
    $palabras = array_filter(preg_split('/\s+/', trim(substr($a, 10))));
    if (!$palabras) exit("Escribe un nombre: --cliente=\"laura hernandez\"\n");
    $where = [];
    $par = [];
    foreach ($palabras as $p) { $where[] = "CONCAT_WS(' ', c.nombre, c.apellido_paterno, c.apellido_materno) LIKE ?"; $par[] = '%' . $p . '%'; }
    $st = $jam->prepare('SELECT s.id_servicio FROM clientes c JOIN servicios s ON s.id_cliente = c.id_cliente WHERE '
        . implode(' AND ', $where) . ' ORDER BY s.id_servicio LIMIT 30');
    $st->execute($par);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) exit("No hay clientes con ese nombre en la plataforma.\n");
    echo count($ids) . " servicio(s) de clientes que coinciden con \"" . implode(' ', $palabras) . "\"\n";
}
if (!$ids) $ids = array_values(array_filter(array_map('intval', array_slice($argv, 1))));
if (!$ids) exit("Uso: php revisar-servicios.php 127 328 …  |  --equipo=UBB-…  |  --cliente=\"nombre\"\n");
$sv = $jam->prepare('SELECT id_servicio, estado, tecnologia, uisp_service_id FROM servicios WHERE id_servicio = ?');
$eq = $jam->prepare("SELECT $cols FROM integracion_winbox w WHERE w.id_servicio = ? ORDER BY w.estado_vinculacion");
echo "SOLO LECTURA · " . date('Y-m-d H:i') . "\n";
foreach ($ids as $id) {
    $sv->execute([$id]);
    $s = $sv->fetch();
    if (!$s) { echo "\nServicio $id: no existe en la plataforma\n"; continue; }
    $cliente = '';
    try {
        $c = $jam->prepare('SELECT CONCAT_WS(\' \', c.nombre, c.apellido_paterno, c.apellido_materno) FROM servicios s JOIN clientes c ON c.id_cliente = s.id_cliente WHERE s.id_servicio = ?');
        $c->execute([$id]);
        $cliente = (string) $c->fetchColumn();
    } catch (Throwable $e) {}
    echo "\nServicio $id" . ($cliente !== '' ? " · $cliente" : '') . " · {$s['estado']} · {$s['tecnologia']} · UISP {$s['uisp_service_id']}\n";
    $eq->execute([$id]);
    $filas = $eq->fetchAll();
    if (!$filas) { echo "   (sin equipos en la plataforma)\n"; continue; }
    rsMostrar($jam, $radius, $filas);
}
