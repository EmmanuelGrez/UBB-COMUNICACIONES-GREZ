<?php
/*
 * SOLO LECTURA. Averigua cómo buscar un equipo del inventario de la plataforma por su NOMBRE de red
 * (para que el alta tome la MAC de ahí y no se escriba a mano).
 *
 *   php inventario-explorar.php --nombre=UBB-TPX26AF8 [--servicio=123]   (--servicio = ID de UISP)
 *
 * 1) Prueba la API de la plataforma con varios parámetros de nombre.
 * 2) Busca en la base de la plataforma qué tablas tienen nombre de red y MAC, y muestra la fila de ese equipo.
 * No escribe nada.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/avisos-api.php';

$nombre = '';
$servicioUisp = '';
foreach ($argv as $a) {
    if (strpos($a, '--nombre=') === 0) $nombre = trim(substr($a, 9));
    if (strpos($a, '--servicio=') === 0) $servicioUisp = trim(substr($a, 11));
}
if ($nombre === '') exit("Uso: php inventario-explorar.php --nombre=UBB-TPX26AF8\n");

echo "=== 1) API de la plataforma ===\n";
$pruebas = [['codigo', $nombre]];
if ($servicioUisp !== '') $pruebas[] = ['servicio', $servicioUisp];
foreach ($pruebas as [$p, $valor]) {
    $r = avApi('GET', '/equipos.php?' . $p . '=' . rawurlencode($valor), 6);
    echo "  ?$p=$valor -> respuesta completa (sin llaves):\n    " . substr(json_encode($r['datos'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1500) . "\n";
    $eq = $r['datos']['equipo'] ?? ($r['datos']['equipos'][0] ?? null);
    printf("  ?%-11s ok=%s  %s\n", $p, $r['ok'] ? 'sí' : 'no',
        is_array($eq) ? 'equipo: ' . json_encode(array_intersect_key($eq, array_flip(['nombre_red', 'mac', 'mac_wan', 'mac_lan', 'modelo', 'estado_inventario'])), JSON_UNESCAPED_UNICODE)
            : ($r['error'] !== '' ? $r['error'] : 'claves: ' . implode(',', array_keys($r['datos']))));
}

echo "\n=== 2) Base de la plataforma (solo lectura) ===\n";
$jam = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
    rtrim((string) file_get_contents('/etc/ubb/jamileth.pass'), "\r\n"),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$cols = [];
foreach ($jam->query("SELECT table_name AS t, column_name AS c FROM information_schema.columns
                      WHERE table_schema = 'ubb_plataforma'
                        AND (column_name LIKE '%mac%' OR column_name LIKE '%nombre_red%' OR column_name LIKE '%hostname%'
                             OR column_name LIKE '%serie%' OR column_name LIKE '%modelo%')") as $f) {
    $cols[$f['t']][] = $f['c'];
}
foreach ($cols as $t => $cs) {
    echo "  tabla $t: " . implode(', ', $cs) . "\n";
    $buscables = array_values(array_filter($cs, fn ($c) => preg_match('/nombre_red|hostname|pppoe/i', $c)));
    foreach ($buscables as $c) {
        try {
            $st = $jam->prepare("SELECT * FROM `$t` WHERE UPPER(TRIM(`$c`)) = UPPER(?) LIMIT 3");
            $st->execute([$nombre]);
            foreach ($st->fetchAll() as $fila) {
                $ver = array_filter($fila, fn ($v, $k) => preg_match('/id|mac|nombre|host|modelo|estado|serie|tipo/i', $k), ARRAY_FILTER_USE_BOTH);
                echo "     ↳ por $c: " . json_encode($ver, JSON_UNESCAPED_UNICODE) . "\n";
            }
        } catch (Throwable $e) {
            echo "     ↳ por $c: no se pudo leer (" . $e->getMessage() . ")\n";
        }
    }
}
echo "\n=== 3) Tabla equipos: columnas y la fila de ese equipo ===\n";
$colsEq = $jam->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'ubb_plataforma' AND table_name = 'equipos' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
echo '  columnas: ' . implode(', ', $colsEq) . "\n";
$texto = array_values(array_filter($colsEq, fn ($c) => !preg_match('/fecha|created|updated|_at$/i', $c)));
$cond = implode(' OR ', array_map(fn ($c) => "UPPER(TRIM(CAST(`$c` AS CHAR))) = UPPER(?)", $texto));
$st = $jam->prepare("SELECT * FROM equipos WHERE $cond LIMIT 3");
$st->execute(array_fill(0, count($texto), $nombre));
$filas = $st->fetchAll();
if (!$filas) echo "  ninguna columna de equipos es igual a $nombre\n";
foreach ($filas as $f) {
    unset($f['password'], $f['clave'], $f['contrasena'], $f['token']);
    echo '  fila: ' . json_encode($f, JSON_UNESCAPED_UNICODE) . "\n";
}
echo "\nNo se cambió nada.\n";
