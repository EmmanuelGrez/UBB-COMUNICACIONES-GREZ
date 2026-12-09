<?php
/*
 * sync-planes-uisp.php - Si en UISP le cambian el plan (velocidad) a un cliente, el panel también lo toma.
 *
 * El otro sentido ya existe: "Cambiar plan" del panel también cambia el plan en UISP (rdUispCambiarPlan).
 * Este script cierra el círculo: compara el plan de cada servicio de UISP con el de RADIUS y, si UISP
 * tiene otro, cambia RADIUS (PPPoE: perfil; DHCP: lista de la VLAN) y reconecta al cliente.
 * Nunca le escribe a UISP (así no se forma un ciclo).
 *
 * Cuidados:
 *  - Por defecto SOLO SIMULA: muestra qué cambiaría. Para aplicar hacen falta las dos cosas:
 *    --aplicar  y  el archivo /etc/ubb-panel/uisp-plan-entrada-activo.
 *  - Si el plan se cambió desde el panel o la API hace poco (HORAS_RESPETO), se respeta ese cambio.
 *  - Clientes con más de un servicio de UISP, sin servicio, o con un plan de UISP sin equivalencia: no se tocan.
 *  - Freno: si salen más de MAX_CAMBIOS cambios de golpe, no se aplica ninguno (posible error de datos).
 *
 * Uso (dentro del contenedor):
 *   php sync-planes-uisp.php                   simula (no cambia nada)
 *   php sync-planes-uisp.php --detalle         simula y lista también por qué se saltó a cada cliente
 *   php sync-planes-uisp.php --aplicar         aplica (solo si existe el archivo del interruptor)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/radius-dhcp-acciones.php';   // trae uisp-puente.php

use RouterOS\Client;
use RouterOS\Query;

date_default_timezone_set('America/Mexico_City');
set_time_limit(0);

const SPU_INTERRUPTOR = '/etc/ubb-panel/uisp-plan-entrada-activo';
const SPU_HORAS_RESPETO = 24;   // un cambio de plan hecho en el panel/API en estas horas no se revierte
const SPU_MAX_CAMBIOS = 15;
const SPU_PREFIJO_PPPOE = 'pro-pppoe18-';
/* Planes de UISP -> velocidad del panel. Periodos de --explorar-planes (inverso de UISP_PERIODO_POR_VELOCIDAD)
   y, de respaldo, la velocidad de bajada del plan (25 -> 20M, 35 -> 30M, 60 -> 60M). */
const SPU_MBPS_POR_BAJADA = [25 => 20, 35 => 30, 60 => 60];

$aplicar = in_array('--aplicar', $argv, true);
$detalle = in_array('--detalle', $argv, true);
if ($aplicar && !is_file(SPU_INTERRUPTOR)) {
    echo 'El interruptor está apagado (' . SPU_INTERRUPTOR . " no existe): solo se simula.\n";
    $aplicar = false;
}

function spuSalida(string $m): void
{
    echo date('Y-m-d H:i:s') . ' ' . $m . PHP_EOL;
}

function spuRadius(): PDO
{
    $host = trim((string) (getenv('DB_HOST') ?: ''));
    $dsn = $host !== ''
        ? 'mysql:host=' . $host . ';port=' . ((int) (getenv('DB_PORT') ?: 3306)) . ';dbname=radius;charset=utf8mb4'
        : 'mysql:unix_socket=' . (getenv('DB_SOCKET') ?: '/var/run/mysqld/mysqld.sock') . ';dbname=radius;charset=utf8mb4';
    return new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function spuPlataforma(): ?PDO
{
    $pass = @file_get_contents('/etc/ubb/jamileth.pass');
    if ($pass === false) {
        return null;
    }
    return new PDO('mysql:host=192.168.100.221;port=3306;dbname=ubb_plataforma;charset=utf8mb4', 'equipo_ubb',
        rtrim($pass, "\r\n"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

/** MAC +/- n (el router ve la de la etiqueta +1, o +7 en TPX). */
function spuMacMas(string $mac, int $n): string
{
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    if (strlen($hex) !== 12) {
        return '';
    }
    return implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $n)), 12, '0', STR_PAD_LEFT), 2));
}

/** Velocidad (Mbps) del plan de un servicio de UISP, o null si no hay equivalencia. */
function spuMbpsUisp(array $sv): ?int
{
    $porPeriodo = array_flip(UISP_PERIODO_POR_VELOCIDAD);
    $periodo = (int) ($sv['servicePlanPeriodId'] ?? 0);
    if (isset($porPeriodo[$periodo])) {
        return (int) $porPeriodo[$periodo];
    }
    $bajada = (int) round((float) ($sv['downloadSpeed'] ?? 0));
    return SPU_MBPS_POR_BAJADA[$bajada] ?? null;
}

try {
    $pdo = spuRadius();
    $jam = spuPlataforma();
    $router = uispConectarRouter();
    spuSalida(($aplicar ? 'APLICANDO' : 'SIMULACIÓN') . ': planes de UISP -> RADIUS');

    /* 1. Planes de todos los servicios de UISP (solo lectura) */
    $uisp = [];
    $offset = 0;
    $lote = 10;
    while (true) {
        $r = uispPorRouter($router, 'GET', "/clients/services?limit=$lote&offset=$offset");
        if ($r['ok'] && strlen($r['datos']) >= 64000 && $lote > 2) {
            $lote = max(2, intdiv($lote, 2));
            continue;
        }
        if (!$r['ok']) {
            throw new RuntimeException("UISP no devolvió servicios (offset $offset): {$r['error']}");
        }
        $lista = json_decode($r['datos'], true);
        if (!is_array($lista)) {
            throw new RuntimeException("Respuesta no válida de UISP en offset $offset.");
        }
        foreach ($lista as $sv) {
            $uisp[(int) $sv['id']] = ['mbps' => spuMbpsUisp($sv), 'plan' => (string) ($sv['servicePlanName'] ?? ''),
                'estado' => (int) ($sv['status'] ?? -1)];
        }
        if (count($lista) < $lote) {
            break;
        }
        $offset += count($lista);
    }
    if ($uisp === []) {
        throw new RuntimeException('UISP no devolvió ningún servicio; por seguridad no se hace nada.');
    }

    /* 2. Servicio de UISP de cada equipo: inventario de la plataforma, registro viejo y mapa de UISP */
    $porNombre = [];   // usuario PPPoE (minúsculas) => [servicio_id => true]
    $porMac = [];      // MAC => [servicio_id => true]
    if ($jam instanceof PDO) {
        foreach ($jam->query("SELECT LOWER(TRIM(e.uisp_nombre)) AS nombre, UPPER(REPLACE(TRIM(e.mac), '-', ':')) AS mac, s.uisp_service_id AS sid
                              FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                              JOIN servicios s ON s.id_servicio = a.id_servicio
                              WHERE a.fecha_retiro IS NULL AND s.uisp_service_id IS NOT NULL") as $f) {
            if ((string) $f['nombre'] !== '') $porNombre[(string) $f['nombre']][(int) $f['sid']] = true;
            if ((string) $f['mac'] !== '') $porMac[(string) $f['mac']][(int) $f['sid']] = true;
        }
    }
    $viejoNombre = [];
    $viejoMac = [];
    if ($jam instanceof PDO) {
        foreach ($jam->query("SELECT LOWER(TRIM(w.pppoe_name)) AS nombre, UPPER(TRIM(w.mac)) AS mac, s.uisp_service_id AS sid
                              FROM integracion_winbox w JOIN servicios s ON s.id_servicio = w.id_servicio
                              WHERE UPPER(w.estado_vinculacion) LIKE 'RELACIONADO%' AND s.uisp_service_id IS NOT NULL") as $f) {
            if ((string) $f['nombre'] !== '') $viejoNombre[$f['nombre']][(int) $f['sid']] = true;
            if ((string) $f['mac'] !== '') $viejoMac[$f['mac']][(int) $f['sid']] = true;
        }
    }
    $mapaMac = [];
    $mapaIp = [];
    foreach ($pdo->query("SELECT servicio_id, mac, ip FROM ubb_uisp_mapa WHERE estado IN (1, 3)") as $f) {
        if ($f['mac'] !== '') $mapaMac[strtoupper($f['mac'])][(int) $f['servicio_id']] = true;
        if ($f['ip'] !== '') $mapaIp[$f['ip']][(int) $f['servicio_id']] = true;
    }

    /* 3. Cambios recientes desde el panel o la API (se respetan) */
    $recientes = [];
    $st = $pdo->prepare("SELECT DISTINCT mac FROM ubb_bitacora WHERE accion = 'cambiar_plan' AND origen <> 'UISP'
                         AND fecha > NOW() - INTERVAL " . (int) SPU_HORAS_RESPETO . ' HOUR');
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $recientes[strtolower((string) $u)] = true;
    }

    /* 4. Estado del router: perfiles PPPoE y cuentas locales activas (no migradas) */
    $perfiles = [];
    foreach (rdRouter($router, new Query('/ppp/profile/print', ['=.proplist=name'])) as $p) {
        $perfiles[(string) ($p['name'] ?? '')] = true;
    }
    $localActiva = [];
    foreach (rdRouter($router, new Query('/ppp/secret/print', ['=.proplist=name,disabled'])) as $s) {
        if (!in_array(strtolower((string) ($s['disabled'] ?? 'false')), ['true', 'yes'], true)) {
            $localActiva[strtolower((string) ($s['name'] ?? ''))] = true;
        }
    }

    /* 5. Clientes en RADIUS */
    $clientes = [];
    foreach ($pdo->query("SELECT c.username AS u, g.value AS grupo, ip.value AS ip
                          FROM radcheck c
                          JOIN radreply g ON g.username = c.username AND g.attribute = 'Mikrotik-Group'
                          LEFT JOIN radreply ip ON ip.username = c.username AND ip.attribute = 'Framed-IP-Address'
                          WHERE c.attribute = 'Cleartext-Password'") as $f) {
        $clientes[] = ['tipo' => 'PPPOE', 'u' => (string) $f['u'], 'plan' => (string) $f['grupo'], 'ip' => (string) $f['ip']];
    }
    $originales = [];
    foreach ($pdo->query("SELECT username, lista_original FROM ubb_suspensiones") as $f) {
        $originales[$f['username']] = (string) $f['lista_original'];
    }
    foreach ($pdo->query("SELECT ip.username AS u, ip.value AS ip, li.value AS lista
                          FROM radreply ip JOIN radreply li ON li.username = ip.username AND li.attribute = 'Mikrotik-Address-List'
                          JOIN radcheck c ON c.username = ip.username AND c.attribute = 'Auth-Type'
                          WHERE ip.attribute = 'Framed-IP-Address'") as $f) {
        $lista = (string) $f['lista'];
        if ($lista === RD_LISTA_DEUDORES) {
            $lista = $originales[$f['u']] ?? '';   // suspendido: se compara con el plan que tendrá al reactivarse
        }
        $clientes[] = ['tipo' => 'DHCP', 'u' => (string) $f['u'], 'plan' => $lista, 'ip' => (string) $f['ip']];
    }

    /* 6. Comparar */
    $cuenta = ['iguales' => 0, 'sin servicio' => 0, 'varios servicios' => 0, 'plan UISP sin equivalencia' => 0,
        'servicio UISP no activo' => 0, 'cambio reciente en el panel' => 0, 'no migrado' => 0, 'plan no existe en el router' => 0];
    $cambios = [];
    foreach ($clientes as $c) {
        $u = $c['u'];
        $salto = function (string $motivo) use (&$cuenta, $detalle, $c) {
            $cuenta[$motivo]++;
            if ($detalle) spuSalida("  salto ({$motivo}): {$c['tipo']} {$c['u']} {$c['ip']}");
        };
        if (!preg_match('/^(\d+)M/i', preg_replace('/^' . preg_quote(SPU_PREFIJO_PPPOE, '/') . '/', '', $c['plan']), $m)) {
            continue;   // plan que no es de velocidad (no debería pasar)
        }
        $actual = (int) $m[1];
        if ($c['tipo'] === 'PPPOE') {
            if (isset($localActiva[strtolower($u)])) { $salto('no migrado'); continue; }
            $sids = $porNombre[strtolower($u)] ?? $viejoNombre[strtolower($u)] ?? ($c['ip'] !== '' ? ($mapaIp[$c['ip']] ?? []) : []);
        } else {
            $sids = [];
            foreach ([0, -1, -7] as $d) {
                $sids += $porMac[spuMacMas($u, $d)] ?? [];
            }
            if ($sids === []) $sids = $mapaMac[strtoupper($u)] ?? $viejoMac[strtoupper($u)] ?? ($mapaIp[$c['ip']] ?? []);
        }
        if (count($sids) === 0) { $salto('sin servicio'); continue; }
        if (count($sids) > 1) { $salto('varios servicios'); continue; }
        $sid = (int) array_key_first($sids);
        $sv = $uisp[$sid] ?? null;
        if ($sv === null || !in_array($sv['estado'], [1, 3], true)) { $salto('servicio UISP no activo'); continue; }
        if ($sv['mbps'] === null) { $salto('plan UISP sin equivalencia'); continue; }
        if ($sv['mbps'] === $actual) { $cuenta['iguales']++; continue; }
        if (isset($recientes[strtolower($u)])) { $salto('cambio reciente en el panel'); continue; }
        $nuevo = $c['tipo'] === 'PPPOE'
            ? SPU_PREFIJO_PPPOE . $sv['mbps'] . 'M'
            : preg_replace('/^\d+M_/', $sv['mbps'] . 'M_', $c['plan']);
        if ($c['tipo'] === 'PPPOE' && !isset($perfiles[$nuevo])) { $salto('plan no existe en el router'); continue; }
        $cambios[] = $c + ['nuevo' => $nuevo, 'sid' => $sid, 'plan_uisp' => $sv['plan']];
    }

    foreach ($cuenta as $k => $v) {
        if ($v > 0) spuSalida("  $k: $v");
    }
    spuSalida('Clientes revisados: ' . count($clientes) . ' | con otro plan en UISP: ' . count($cambios));
    if ($cambios === []) {
        exit(0);
    }
    if (count($cambios) > SPU_MAX_CAMBIOS) {
        spuSalida('AVISO: ' . count($cambios) . ' cambios de golpe (límite ' . SPU_MAX_CAMBIOS . '). No se aplica ninguno; revisar a mano.');
        $aplicar = false;
    }

    /* 7. Aplicar */
    $routers = ['10.0.1.6' => $router];
    foreach ($cambios as $c) {
        $u = $c['u'];
        $texto = "{$c['tipo']} $u {$c['ip']}: {$c['plan']} -> {$c['nuevo']} (UISP #{$c['sid']} tiene {$c['plan_uisp']})";
        spuSalida(($aplicar ? '' : '[SIMULADO] ') . $texto);
        if (!$aplicar) continue;
        try {
            if ($c['tipo'] === 'PPPOE') {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM radreply WHERE username = ? AND attribute = 'Mikrotik-Group'")->execute([$u]);
                $pdo->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Group', ':=', ?)")->execute([$u, $c['nuevo']]);
                $pdo->commit();
                foreach (rdRouter($router, (new Query('/ppp/active/print', ['=.proplist=.id']))->where('name', $u)) as $a) {
                    rdRouter($router, (new Query('/ppp/active/remove'))->equal('.id', (string) $a['.id']));
                }
                rdBitacora($pdo, $u, $c['ip'], 'cambiar_plan', "PPPoE, {$c['plan']} -> {$c['nuevo']} (cambiado en UISP #{$c['sid']})", 'UISP');
                rdAvisarMonitoreo($pdo, 'CAMBIO_PLAN', ['usuario' => $u], 'Cambio de plan desde UISP', 'UISP', $c['ip']);
            } else {
                $cfg = null;
                foreach (rdVlans() as $vlan => $v) {
                    if (strpos($c['ip'], $v['prefijo']) === 0) { $cfg = $v + ['vlan' => (string) $vlan]; break; }
                }
                if ($cfg === null) {
                    throw new RuntimeException('su IP no pertenece a ninguna VLAN migrada');
                }
                $host = (string) ($cfg['router'] ?? '10.0.1.6');
                $routers[$host] ??= uispConectarRouter($host);
                rdCambiarPlan($pdo, $routers[$host], $cfg, $u, $c['nuevo'], 'UISP', "(cambiado en UISP #{$c['sid']})");
            }
            spuSalida('  listo');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            spuSalida("  ERROR con $u: " . $e->getMessage() . ' (no se cambió)');
        }
    }
} catch (Throwable $e) {
    spuSalida('ERROR: ' . $e->getMessage());
    exit(1);
}
