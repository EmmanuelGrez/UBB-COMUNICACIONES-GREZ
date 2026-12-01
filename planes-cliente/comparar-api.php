<?php
/*
 * SOLO LECTURA. Compara, servicio por servicio, qué equipo encuentra el API:
 *   ANTES (tabla vieja integracion_winbox primero) contra AHORA (asignación del inventario primero).
 * Sirve para ver qué cambia antes de que Pagos corte con la regla nueva. No corta ni cambia nada.
 *
 *   php comparar-api.php                 resumen y lista de los que cambian
 *   php comparar-api.php 6 7 9 10 11     solo esos servicios (p. ej. el grupo piloto)
 *   php comparar-api.php --csv           todo en CSV
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('API_SOLO_FUNCIONES', true);
require __DIR__ . '/../api-radius/index.php';

$csv = in_array('--csv', $argv, true);
$ids = array_map('intval', array_filter(array_slice($argv, 1), 'ctype_digit'));
$radius = apiPdoRadius();
$jam = apiPdoJamileth();
if (!$ids) {
    $ids = array_map('intval', $jam->query("SELECT id_servicio FROM servicios WHERE UPPER(estado) IN ('ACTIVO','SUSPENDIDO') ORDER BY id_servicio")->fetchAll(PDO::FETCH_COLUMN));
}
$quien = fn (array $q) => ($q['tipo'] ?? '') === 'PPPOE' ? 'PPPoE ' . $q['usuario'] : 'DHCP ' . $q['mac'];
$prueba = function (callable $f) use ($quien) {
    try {
        return $quien($f());
    } catch (ApiError $e) {
        return $e->resultado;
    } catch (Throwable $e) {
        return 'ERROR';
    }
};
$filas = [];
$cuenta = [];
foreach ($ids as $id) {
    $antes = $prueba(fn () => apiBuscarEquipoTablaVieja($radius, $id));
    $ahora = $prueba(fn () => apiBuscarEquipoPorAsignacion($radius, $id));
    if ($antes === $ahora) {
        $tipo = $ahora === 'SIN_RELACION' ? 'igual: sin relación' : ($ahora === 'NO_EXISTE' ? 'no existe' : 'igual: mismo equipo');
    } elseif ($antes === 'SIN_RELACION') {
        $tipo = 'GANA: ahora sí se puede cortar';
    } elseif ($ahora === 'SIN_RELACION') {
        $tipo = 'PIERDE: ahora no se corta (equipos distintos)';
    } else {
        $tipo = 'CAMBIA DE EQUIPO';
    }
    $cuenta[$tipo] = ($cuenta[$tipo] ?? 0) + 1;
    $filas[] = [$id, $tipo, $antes, $ahora];
}
if ($csv) {
    $o = fopen('php://stdout', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Servicio', 'Resultado', 'Antes (tabla vieja)', 'Ahora (asignación)']);
    foreach ($filas as $f) fputcsv($o, $f);
    exit;
}
echo "SOLO LECTURA · " . date('Y-m-d H:i') . " · " . count($ids) . " servicios · regla nueva en el API: " . (is_file(API_FLAG_ASIGNACION) ? "ENCENDIDA" : "apagada") . "\n\n";
ksort($cuenta);
foreach ($cuenta as $t => $n) printf("  %4d  %s\n", $n, $t);
echo "\n";
foreach ($filas as $f) {
    if (strpos($f[1], 'igual') === 0 && count($ids) > 20) continue;
    printf("%-6s %-44s antes: %-28s ahora: %s\n", $f[0], $f[1], $f[2], $f[3]);
}
echo "\nNo se cambió nada.\n";
