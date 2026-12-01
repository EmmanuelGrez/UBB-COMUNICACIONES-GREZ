<?php
/*
 * Revisa la contraseña PPPoE de una cuenta contra la contraseña WiFi que registró la plataforma
 * (decisión del ingeniero: deben ser la misma). NUNCA muestra las contraseñas.
 *
 *   php revisar-contrasena.php --usuario=UBB-TP5E6C40
 *        dice si la plataforma la tiene, si RADIUS la tiene y si coinciden (solo lectura)
 *   php revisar-contrasena.php --usuario=UBB-TP5E6C40 --tarjeta
 *        además te pide escribir la de la tarjeta (no se ve al escribir) y la compara con las dos
 *   php revisar-contrasena.php --usuario=UBB-TP5E6C40 --igualar [--aplicar]
 *        pone en RADIUS la misma contraseña que la WiFi de la plataforma (sin --aplicar solo simula)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$usuario = '';
foreach ($argv as $a) if (strpos($a, '--usuario=') === 0) $usuario = trim(substr($a, 10));
if (!preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $usuario)) exit("Uso: php revisar-contrasena.php --usuario=UBB-TP5E6C40 [--tarjeta] [--igualar [--aplicar]]\n");

$opc = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$host = trim((string) (getenv('DB_HOST') ?: ''));
$dsn = $host !== ''
    ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
    : 'mysql:unix_socket=' . (getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock') . ';dbname=radius;charset=utf8mb4';
$radius = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), $opc);
$jam = new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
    rtrim((string) file_get_contents('/etc/ubb/jamileth.pass'), "\r\n"), $opc);

$st = $radius->prepare("SELECT username, value FROM radcheck WHERE LOWER(username) = ? AND attribute = 'Cleartext-Password'");
$st->execute([strtolower($usuario)]);
$rad = $st->fetch();
$st = $jam->prepare("SELECT id_equipo, contrasena_wifi FROM equipos WHERE UPPER(TRIM(uisp_nombre)) = UPPER(?)");
$st->execute([$usuario]);
$eqs = $st->fetchAll();

echo "Cuenta $usuario\n";
echo '  RADIUS (PPPoE):        ' . ($rad ? 'tiene contraseña (' . strlen((string) $rad['value']) . ' caracteres)' : 'NO existe la cuenta') . "\n";
if (count($eqs) !== 1) {
    echo '  Plataforma (WiFi):     ' . (count($eqs) === 0 ? 'no encontré el equipo con ese nombre' : 'el nombre aparece ' . count($eqs) . ' veces') . "\n";
    $wifi = null;
} else {
    $wifi = trim((string) $eqs[0]['contrasena_wifi']);
    echo '  Plataforma (WiFi):     ' . ($wifi !== '' ? 'tiene contraseña (' . strlen($wifi) . ' caracteres), equipo #' . $eqs[0]['id_equipo'] : 'equipo #' . $eqs[0]['id_equipo'] . ' SIN contraseña WiFi') . "\n";
}
$iguales = $rad && $wifi !== null && $wifi !== '' && hash_equals((string) $rad['value'], $wifi);
if ($rad && $wifi) echo '  ¿PPPoE = WiFi?         ' . ($iguales ? 'SÍ, coinciden' : 'NO coinciden') . "\n";

if (in_array('--tarjeta', $argv, true)) {
    echo "\nEscribe la contraseña de la tarjeta (no se ve al escribir) y Enter: ";
    system('stty -echo');
    $tarjeta = trim((string) fgets(STDIN));
    system('stty echo');
    echo "\n";
    if ($wifi) echo '  Tarjeta = plataforma:  ' . (hash_equals($wifi, $tarjeta) ? 'SÍ' : 'NO') . "\n";
    if ($rad) echo '  Tarjeta = PPPoE:       ' . (hash_equals((string) $rad['value'], $tarjeta) ? 'SÍ' : 'NO') . "\n";
}

if (in_array('--igualar', $argv, true)) {
    echo "\n";
    if (!$rad) exit("No se puede igualar: la cuenta no existe en RADIUS.\n");
    if (!$wifi) exit("No se puede igualar: la plataforma no tiene contraseña WiFi para este equipo.\n");
    if ($iguales) exit("Ya son iguales; no hay nada que cambiar.\n");
    if (!preg_match('/^[A-Za-z0-9._@#*+=!?-]{6,64}$/', $wifi)) exit("La contraseña WiFi tiene espacios, acentos o caracteres que PPPoE no acepta. No se cambió nada.\n");
    if (!in_array('--aplicar', $argv, true)) exit("SIMULACIÓN: pondría en RADIUS la contraseña WiFi de la plataforma. Agrega --aplicar para hacerlo.\n"
        . "Después hay que poner esa misma contraseña en el módem (o reiniciarlo si ya la tiene).\n");
    $radius->prepare("UPDATE radcheck SET value = ? WHERE username = ? AND attribute = 'Cleartext-Password'")->execute([$wifi, $rad['username']]);
    try {
        $radius->prepare("INSERT INTO ubb_bitacora (mac, ip, accion, detalle, origen) VALUES (?, '', 'contrasena-pppoe', 'PPPoE igualada a la WiFi de la plataforma', 'PANEL')")
            ->execute([$rad['username']]);
    } catch (Throwable $e) {
    }
    echo "Listo: la contraseña PPPoE de {$rad['username']} ahora es la misma que la WiFi de la plataforma.\n"
        . "El módem debe tener esa misma contraseña en Internet -> PPPoE.\n";
}
