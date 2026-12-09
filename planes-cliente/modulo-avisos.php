<?php
/*
 * AVISOS DE EQUIPOS  (?modulo=avisos)
 * Lee los avisos de la plataforma de Jamileth (inventario): equipo asignado / retirado de un servicio,
 * y solicitudes de cambio de paquete.
 * - Asignado: "Dar de alta PPPoE" (abre el alta con el modelo y la MAC ya llenos).
 * - Cambio de paquete: busca el equipo del servicio (misma relación que usa la API), muestra plan actual
 *   y pedido, y "Aplicar cambio" lo cambia en RADIUS + router (con clave de acciones) y marca el aviso.
 *   "Marcar revisado" no se deja mientras el equipo no tenga el plan pedido.
 * "Marcar revisado" avisa a la plataforma (POST notificaciones.php?revisada=ID).
 *
 * Llave: /etc/ubb-panel/jamileth-api.key (X-API-Key). API: http://192.168.100.221:8081/api/v1
 */

require_once __DIR__ . '/avisos-api.php';
require_once __DIR__ . '/radius-dhcp-acciones.php';

const AV_TIPO_CAMBIO = 'SOLICITUD_CAMBIO_PAQUETE';
/* Velocidad comercial (Mbps del plan) -> lista del router (prefijo "NM"). */
const AV_MBPS_A_LISTA = [25 => '20M', 35 => '30M', 60 => '60M', 65 => '60M'];

$csrfAv = $_SESSION['csrf_avisos'] ?? '';
if (!is_string($csrfAv) || $csrfAv === '') {
    $csrfAv = bin2hex(random_bytes(32));
    $_SESSION['csrf_avisos'] = $csrfAv;
}

/** Número de servicio de un aviso (campo id_servicio, "SRV-1398" o el texto del mensaje). 0 si no se encuentra. */
function avIdServicio(array $a): int
{
    $id = (int) ($a['id_servicio'] ?? 0);
    if ($id <= 0 && preg_match('/^\s*SRV-?\s*(\d+)\s*$/i', (string) ($a['codigo_servicio'] ?? ''), $m)) {
        $id = (int) $m[1];
    }
    if ($id <= 0 && preg_match('/servicio\s*(?:#|SRV-?)\s*(\d+)/iu', (string) ($a['mensaje'] ?? ''), $m)) {
        $id = (int) $m[1];
    }
    return $id;
}

/** Datos de una solicitud de cambio: servicio, planes de / a (nombre y Mbps). Null si no se entiende. */
function avDatosCambio(array $a): ?array
{
    $msg = (string) ($a['mensaje'] ?? '');
    $id = (int) ($a['id_servicio'] ?? 0);
    if ($id <= 0 && preg_match('/^\s*SRV-?\s*(\d+)\s*$/i', (string) ($a['codigo_servicio'] ?? ''), $m)) {
        $id = (int) $m[1];
    }
    // "servicio #1339" o "servicio SRV-1347"
    if ($id <= 0 && preg_match('/servicio\s*(?:#|SRV-?)\s*(\d+)/iu', $msg, $m)) {
        $id = (int) $m[1];
    }
    if ($id <= 0 || !preg_match('/\bde\s+(\S+)\s+(\d+)\s*Mbps.*?\ba\s+(\S+)\s+(\d+)\s*Mbps/iu', $msg, $m)) {
        return null;
    }
    return ['id_servicio' => $id, 'de_nombre' => $m[1], 'de_mbps' => (int) $m[2], 'a_nombre' => $m[3], 'a_mbps' => (int) $m[4],
            'a_prefijo' => AV_MBPS_A_LISTA[(int) $m[4]] ?? null];
}

/**
 * Equipo DHCP del servicio, con la misma regla que la API: una sola fila RELACIONADO de tipo DHCP
 * en integracion_winbox, en una VLAN migrada y dada de alta en RADIUS.
 */
function avEquipoServicio(PDO $jam, PDO $radius, int $idServicio): array
{
    $st = $jam->prepare('SELECT id_cliente FROM servicios WHERE id_servicio = ?');
    $st->execute([$idServicio]);
    $idCliente = $st->fetchColumn();
    if ($idCliente === false) {
        throw new RuntimeException("El servicio $idServicio no existe en UBB Pagos.");
    }
    $st = $jam->prepare("SELECT mac, servidor_dhcp FROM integracion_winbox
                         WHERE id_servicio = ? AND id_cliente = ? AND tipo_fuente = 'DHCP'
                           AND UPPER(estado_vinculacion) LIKE 'RELACIONADO%'
                           AND mac IS NOT NULL AND TRIM(mac) <> '' AND servidor_dhcp IS NOT NULL");
    $st->execute([$idServicio, $idCliente]);
    $equipos = [];
    foreach ($st->fetchAll() as $f) {
        $equipos[strtoupper(trim((string) $f['servidor_dhcp'])) . '|' . strtoupper(trim((string) $f['mac']))] = $f;
    }
    if (count($equipos) === 0) {
        // Sin DHCP en integracion_winbox: usar la asignación del inventario (DHCP o PPPoE).
        $porAsig = avEquipoPorAsignacion($jam, $radius, $idServicio);
        if ($porAsig !== null) {
            return $porAsig;
        }
    }
    if (count($equipos) !== 1) {
        throw new RuntimeException(count($equipos) === 0
            ? "El servicio $idServicio no tiene equipo asignado en la plataforma que esté en RADIUS."
            : "El servicio $idServicio tiene varios equipos relacionados; no se toca para no afectar al equivocado.");
    }
    $fila = reset($equipos);
    $cfg = rdVlanPorServidor((string) $fila['servidor_dhcp']);
    if ($cfg === null) {
        throw new RuntimeException('El servidor ' . $fila['servidor_dhcp'] . ' todavía no está migrado a RADIUS.');
    }
    $mac = rdNormalizarMac((string) $fila['mac']);
    $cliente = rdLeerCliente($radius, $mac);
    if (strpos($cliente['ip'], $cfg['prefijo']) !== 0) {
        throw new RuntimeException("El equipo $mac tiene una IP que no es de la VLAN {$cfg['vlan']}.");
    }
    return ['tipo' => 'DHCP', 'mac' => $mac, 'ip' => $cliente['ip'], 'cfg' => $cfg, 'plan' => rdPlanVigente($radius, $mac),
            'suspendido' => $cliente['lista'] === RD_LISTA_DEUDORES];
}

/**
 * Equipo del servicio según la asignación del inventario (asignaciones_equipo, vigente).
 * PPPoE por nombre del módem; DHCP por MAC (exacta, +1, o +7 en TPX) en una VLAN migrada.
 * Solo si queda exactamente uno en RADIUS. Null si no hay ninguno.
 */
function avEquipoPorAsignacion(PDO $jam, PDO $radius, int $idServicio): ?array
{
    $st = $jam->prepare("SELECT e.uisp_nombre, e.mac FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                         WHERE a.id_servicio = ? AND a.fecha_retiro IS NULL");
    $st->execute([$idServicio]);
    $hallados = [];
    foreach ($st->fetchAll() as $f) {
        $nombre = trim((string) $f['uisp_nombre']);
        if ($nombre !== '') {
            $q = $radius->prepare("SELECT c.username,
                       (SELECT value FROM radreply WHERE username = c.username AND attribute = 'Framed-IP-Address' LIMIT 1) ip,
                       (SELECT value FROM radreply WHERE username = c.username AND attribute = 'Mikrotik-Group' LIMIT 1) perfil,
                       (SELECT COUNT(*) FROM radreply WHERE username = c.username AND attribute = 'Mikrotik-Address-List' AND value = ?) susp
                FROM radcheck c WHERE LOWER(c.username) = ? AND c.attribute = 'Cleartext-Password' LIMIT 1");
            $q->execute([RD_LISTA_DEUDORES, strtolower($nombre)]);
            if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
                $hallados['P|' . strtolower($nombre)] = ['tipo' => 'PPPOE', 'usuario' => (string) $r['username'], 'mac' => (string) $r['username'],
                    'ip' => (string) $r['ip'], 'cfg' => ['vlan' => 'PPPoE'], 'plan' => (string) $r['perfil'], 'suspendido' => (int) $r['susp'] > 0];
                continue;
            }
        }
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $f['mac']));
        if (strlen($hex) !== 12) {
            continue;
        }
        foreach (array_unique([0, preg_match('/^UBB[-_]TPX/i', $nombre) ? 7 : 1]) as $d) {
            $mac = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $d)), 12, '0', STR_PAD_LEFT), 2));
            $q = $radius->prepare("SELECT 1 FROM radcheck WHERE username = ? AND attribute = 'Auth-Type' LIMIT 1");
            $q->execute([$mac]);
            if ($q->fetchColumn() === false) {
                continue;
            }
            $cliente = rdLeerCliente($radius, $mac);
            foreach (rdVlans() as $vlan => $cfg) {
                if (strpos((string) $cliente['ip'], $cfg['prefijo']) === 0) {
                    $hallados['D|' . $mac] = ['tipo' => 'DHCP', 'mac' => $mac, 'ip' => $cliente['ip'], 'cfg' => $cfg + ['vlan' => (string) $vlan],
                        'plan' => rdPlanVigente($radius, $mac), 'suspendido' => $cliente['lista'] === RD_LISTA_DEUDORES];
                    break 2;
                }
            }
        }
    }
    if (count($hallados) > 1) {
        throw new RuntimeException("El servicio $idServicio tiene varios equipos asignados en RADIUS; no se toca para no afectar al equivocado.");
    }
    return $hallados ? reset($hallados) : null;
}

/** Revisa una solicitud de cambio: equipo, plan pedido (lista exacta) y si ya está aplicado. */
function avRevisarCambio(array $a, ?PDO $jam, ?PDO $radius): array
{
    $c = avDatosCambio($a);
    if ($c === null) {
        return ['ok' => false, 'error' => 'No se entendió la solicitud (servicio o planes).'];
    }
    if ($c['a_prefijo'] === null) {
        return ['ok' => false, 'error' => "No hay una lista del router para {$c['a_mbps']} Mbps.", 'cambio' => $c];
    }
    if (!$jam || !$radius) {
        return ['ok' => false, 'error' => 'Sin conexión con UBB Pagos o con RADIUS.', 'cambio' => $c];
    }
    try {
        $eq = avEquipoServicio($jam, $radius, $c['id_servicio']);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'cambio' => $c];
    }
    $destino = ($eq['tipo'] ?? 'DHCP') === 'PPPOE'
        ? 'pro-pppoe18-' . $c['a_prefijo']                 // perfil PPPoE del router
        : $c['a_prefijo'] . '_VLAN' . $eq['cfg']['vlan'];
    return ['ok' => true, 'cambio' => $c, 'equipo' => $eq, 'destino' => $destino, 'aplicado' => $eq['plan'] === $destino];
}

function avConexiones(array $dbConfig): array
{
    $jam = $radius = null;
    try {
        $jam = obtenerPDOJamileth();
    } catch (Throwable $e) {
        error_log('UBB avisos: sin UBB Pagos: ' . $e->getMessage());
    }
    try {
        $cfg = $dbConfig;
        $cfg['database'] = 'radius';
        $radius = obtenerPDO($cfg);
    } catch (Throwable $e) {
        error_log('UBB avisos: sin radius: ' . $e->getMessage());
    }
    return [$jam, $radius];
}

/** ¿El equipo del aviso ya está dado de alta en RADIUS? PPPoE por nombre; DHCP por MAC (±1, ±7 TPX). Devuelve qué encontró o null. */
function avYaEnRadius(?PDO $radius, string $nombre, string $mac): ?string
{
    if (!$radius) {
        return null;
    }
    if ($nombre !== '') {
        $st = $radius->prepare("SELECT username FROM radcheck WHERE LOWER(username) = ? AND attribute = 'Cleartext-Password' LIMIT 1");
        $st->execute([strtolower($nombre)]);
        if (($u = $st->fetchColumn()) !== false) {
            return (string) $u;
        }
    }
    $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    if (strlen($hex) === 12) {
        $st = $radius->prepare("SELECT username FROM radcheck WHERE username = ? AND attribute = 'Auth-Type' LIMIT 1");
        // ±7 solo en los TPX (su MAC del router es la etiqueta +7); en otros sería otro equipo.
        foreach (preg_match('/^UBB[-_]TPX/i', $nombre) ? [0, 1, -1, 7, -7] : [0, 1, -1] as $d) {
            $m = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $d)), 12, '0', STR_PAD_LEFT), 2));
            $st->execute([$m]);
            if (($u = $st->fetchColumn()) !== false) {
                return (string) $u;
            }
        }
    }
    return null;
}

/**
 * Servicios a los que está asignado HOY (asignación vigente) el equipo: por nombre, o por MAC (exacta, ±1, ±7).
 * Se revisan tanto los datos del aviso como la cuenta de RADIUS que se va a borrar.
 */
function avAsignadoAhora(PDO $jam, array $nombres, array $macs): array
{
    $cands = [];
    foreach ($macs as $mac) {
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $mac));
        if (strlen($hex) !== 12) {
            continue;
        }
        foreach ([0, 1, -1, 7, -7] as $d) {
            $cands[] = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hex) + $d)), 12, '0', STR_PAD_LEFT), 2));
        }
    }
    $nombres = array_values(array_unique(array_filter(array_map(fn ($n) => strtolower(trim((string) $n)), $nombres))));
    $cands = array_values(array_unique($cands));
    if (!$nombres && !$cands) {
        return [];
    }
    $cond = [];
    if ($nombres) $cond[] = 'LOWER(TRIM(e.uisp_nombre)) IN (' . implode(',', array_fill(0, count($nombres), '?')) . ')';
    if ($cands) $cond[] = "UPPER(REPLACE(TRIM(e.mac), '-', ':')) IN (" . implode(',', array_fill(0, count($cands), '?')) . ')';
    $st = $jam->prepare('SELECT DISTINCT a.id_servicio FROM asignaciones_equipo a JOIN equipos e ON e.id_equipo = a.id_equipo
                         WHERE a.fecha_retiro IS NULL AND (' . implode(' OR ', $cond) . ')');
    $st->execute(array_merge($nombres, $cands));
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Busca un aviso pendiente por id en la plataforma (no se confía en lo que manda el navegador). */
function avAvisoPorId(int $id): ?array
{
    $r = avApi('GET', '/notificaciones.php');
    foreach ($r['ok'] ? (array) ($r['datos']['avisos'] ?? []) : [] as $a) {
        if ((int) ($a['id'] ?? 0) === $id) {
            return $a;
        }
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['accion'] ?? '', ['revisado', 'aplicar_cambio', 'quitar_radius'], true)) {
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if (!hash_equals($csrfAv, (string) ($_POST['csrf_avisos'] ?? '')) || $id <= 0) {
            throw new RuntimeException('La sesión del formulario venció. Recarga la pantalla.');
        }
        $aviso = avAvisoPorId($id);
        if ($aviso === null) {
            throw new RuntimeException("El aviso #$id ya no está pendiente en la plataforma.");
        }
        $esCambio = ($aviso['tipo'] ?? '') === AV_TIPO_CAMBIO;
        $mensajeOk = '';

        if ($_POST['accion'] === 'quitar_radius') {
            if (($aviso['tipo'] ?? '') !== 'EQUIPO_RETIRADO') {
                throw new RuntimeException("El aviso #$id no es de un equipo retirado.");
            }
            rdExigirClave((string) ($_POST['clave'] ?? ''));
            [$jam, $radius] = avConexiones($dbConfig);
            if (!$jam || !$radius) {
                throw new RuntimeException('Sin conexión con la plataforma o con RADIUS. No se borró nada.');
            }
            $d = avDatosEquipo($aviso);
            $u = avYaEnRadius($radius, $d['nombre'], $d['mac']);
            if ($u === null) {
                throw new RuntimeException('Ese equipo ya no está en RADIUS. Puedes marcar el aviso como revisado.');
            }
            // Nunca borrar un equipo que la plataforma tiene asignado a un servicio (p. ej. ya se reinstaló).
            $asignado = avAsignadoAhora($jam, [$d['nombre'], $u], [$d['mac'], $u]);
            if ($asignado) {
                throw new RuntimeException("No se borró: ese equipo está asignado ahora al servicio " . implode(', ', $asignado)
                    . ' en la plataforma. Si ya se instaló con otro cliente, hay que revisar su alta, no borrarlo.');
            }
            // Respaldo completo antes de borrar (queda en la bitácora para poder regresarlo).
            $st = $radius->prepare('SELECT attribute, op, value FROM radcheck WHERE username = ?');
            $st->execute([$u]);
            $check = $st->fetchAll(PDO::FETCH_ASSOC);
            $st = $radius->prepare('SELECT attribute, op, value FROM radreply WHERE username = ?');
            $st->execute([$u]);
            $reply = $st->fetchAll(PDO::FETCH_ASSOC);
            $ip = '';
            foreach ($reply as $f) if ($f['attribute'] === 'Framed-IP-Address') $ip = (string) $f['value'];
            $esPppoe = (bool) array_filter($check, fn ($f) => $f['attribute'] === 'Cleartext-Password');
            $respaldo = rdRespaldoCorto($check, $reply);

            // El respaldo se guarda en la bitácora dentro de la misma transacción; si no quedó completo, no se borra nada.
            $detalleB = "Retirado de {$aviso['codigo_servicio']} (aviso #$id). Respaldo: $respaldo";
            $radius->beginTransaction();
            $radius->prepare("INSERT INTO ubb_bitacora (mac, ip, accion, detalle, origen) VALUES (?, ?, 'quitar_radius', ?, 'PANEL')")
                ->execute([$u, $ip, $detalleB]);
            $st = $radius->prepare("SELECT detalle FROM ubb_bitacora WHERE mac = ? AND accion = 'quitar_radius' ORDER BY fecha DESC LIMIT 1");
            $st->execute([$u]);
            if ((string) $st->fetchColumn() !== $detalleB) {
                $radius->rollBack();
                throw new RuntimeException('No se pudo guardar el respaldo completo en la Bitácora. No se borró nada.');
            }
            $radius->prepare('DELETE FROM radcheck WHERE username = ?')->execute([$u]);
            $radius->prepare('DELETE FROM radreply WHERE username = ?')->execute([$u]);
            $radius->prepare('DELETE FROM ubb_suspensiones WHERE username = ?')->execute([$u]);
            $radius->commit();

            // Desconectarlo del router para que no se quede con la sesión. Si falla, ya no podrá volver a entrar.
            $avisoRouter = '';
            try {
                $cfgR = $mikrotikConfig;
                if ($esPppoe) {
                    $cfgR['host'] = '10.0.1.6';   // router PPPoE (MKR-FSL02)
                    $rt = crearClienteMikrotik($cfgR);
                    foreach ($rt->query((new \RouterOS\Query('/ppp/active/print', ['=.proplist=.id']))->where('name', $u))->read() as $act) {
                        if (isset($act['.id'])) $rt->query((new \RouterOS\Query('/ppp/active/remove'))->equal('.id', (string) $act['.id']))->read();
                    }
                } else {
                    foreach (rdVlans() as $cfgV) {
                        if ($ip !== '' && strpos($ip, $cfgV['prefijo']) === 0) {
                            $cfgR['host'] = $cfgV['router'];
                            $rt = crearClienteMikrotik($cfgR);
                            rdQuitarConcesion($rt, $u);
                            foreach (rdIdsLista($rt, $ip) as $idL) {
                                rdRouter($rt, (new \RouterOS\Query('/ip/firewall/address-list/remove'))->equal('.id', $idL));
                            }
                            rdCortarConexiones($rt, $ip);
                            break;
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('UBB avisos quitar_radius router: ' . $e->getMessage());
                $avisoRouter = 'No se pudo desconectar en el router (' . $e->getMessage() . '); ya no podrá volver a conectarse. ';
            }
            $mensajeOk = "Quitado de RADIUS: $u" . ($ip !== '' ? " ($ip)" : '') . '. Sus datos quedaron en la Bitácora. ' . $avisoRouter;
        } elseif ($_POST['accion'] === 'aplicar_cambio') {
            if (!$esCambio) {
                throw new RuntimeException("El aviso #$id no es una solicitud de cambio de paquete.");
            }
            rdExigirClave((string) ($_POST['clave'] ?? ''));
            [$jam, $radius] = avConexiones($dbConfig);
            $rev = avRevisarCambio($aviso, $jam, $radius);
            if (!$rev['ok']) {
                throw new RuntimeException($rev['error'] . ' No se cambió nada.');
            }
            if (!$rev['aplicado'] && ($rev['equipo']['tipo'] ?? 'DHCP') === 'PPPOE') {
                $eq = $rev['equipo'];
                $u = $eq['usuario'];
                $perfil = $rev['destino'];
                $radius->beginTransaction();
                $radius->prepare("DELETE FROM radreply WHERE username = ? AND attribute = 'Mikrotik-Group'")->execute([$u]);
                $radius->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Group', ':=', ?)")->execute([$u, $perfil]);
                $radius->commit();
                $conectado = false;
                if (!$eq['suspendido']) {
                    $configPp = $mikrotikConfig;
                    $configPp['host'] = '10.0.1.6';   // router PPPoE (MKR-FSL02)
                    $routerPp = crearClienteMikrotik($configPp);
                    foreach ($routerPp->query((new \RouterOS\Query('/ppp/active/print', ['=.proplist=.id']))->where('name', $u))->read() as $act) {
                        if (isset($act['.id'])) {
                            $routerPp->query((new \RouterOS\Query('/ppp/active/remove'))->equal('.id', (string) $act['.id']))->read();
                            $conectado = true;
                        }
                    }
                }
                rdBitacora($radius, $u, $eq['ip'], 'cambiar_plan', "PPPoE, {$eq['plan']} -> $perfil (aviso #$id, servicio {$rev['cambio']['id_servicio']})", 'PANEL');
                rdAvisarMonitoreo($radius, 'CAMBIO_PLAN', ['usuario' => $u], "Cambio de {$eq['plan']} a $perfil", 'PANEL', $eq['ip']);
                $mensajeOk = "Plan cambiado: $u ahora tiene $perfil. "
                    . ($eq['suspendido'] ? 'Sigue suspendido; al reactivarlo tendrá el nuevo plan. ' : ($conectado ? 'Se reconectó con la nueva velocidad. ' : 'Tomará la nueva velocidad al conectarse. '));
            } elseif (!$rev['aplicado']) {
                $eq = $rev['equipo'];
                $configRouter = $mikrotikConfig;
                $configRouter['host'] = $eq['cfg']['router'];
                $router = crearClienteMikrotik($configRouter);
                $mensajeOk = rdCambiarPlan($radius, $router, $eq['cfg'], $eq['mac'], $rev['destino'], 'PANEL',
                    "(aviso #$id, servicio {$rev['cambio']['id_servicio']})") . ' ';
            }
        } elseif ($esCambio) {
            // No se marca revisado un cambio de paquete que se pudo revisar y todavía no está aplicado.
            [$jam, $radius] = avConexiones($dbConfig);
            $rev = avRevisarCambio($aviso, $jam, $radius);
            if ($rev['ok'] && !$rev['aplicado']) {
                throw new RuntimeException("Falta aplicar el cambio: el equipo sigue en {$rev['equipo']['plan']} y se pidió {$rev['destino']}.");
            }
            if (!$rev['ok'] && ($_POST['sin_aplicar'] ?? '') !== '1') {
                throw new RuntimeException("El cambio de paquete del aviso #$id no se ha aplicado ({$rev['error']}). No se marcó.");
            }
            if (!$rev['ok'] && $radius instanceof PDO) {
                rdBitacora($radius, '', '', 'aviso_sin_aplicar', "Aviso #$id de cambio de paquete marcado revisado SIN aplicar: {$rev['error']}", 'PANEL');
            }
        }

        $r = avApi('POST', '/notificaciones.php?revisada=' . $id);
        $_SESSION['flash_avisos'] = $r['ok']
            ? ['ok', $mensajeOk . "Aviso #$id marcado como revisado."]
            : [$mensajeOk !== '' ? 'ok' : 'error', $mensajeOk . "No se pudo marcar el aviso #$id: {$r['error']}"];
    } catch (Throwable $e) {
        if (isset($radius) && $radius instanceof PDO && $radius->inTransaction()) {
            $radius->rollBack();
        }
        error_log('UBB avisos: ' . $e->getMessage());
        $_SESSION['flash_avisos'] = ['error', $e instanceof PDOException ? 'La base rechazó el cambio. No se marcó el aviso.' : $e->getMessage()];
    }
    header('Location: ?modulo=avisos');
    exit;
}
$flashAv = $_SESSION['flash_avisos'] ?? null;
unset($_SESSION['flash_avisos']);

$respAv = avApi('GET', '/notificaciones.php');
$avisos = $respAv['ok'] ? (array) ($respAv['datos']['avisos'] ?? []) : [];
// Los más recientes primero (por fecha; si empatan, por id).
usort($avisos, fn ($x, $y) => [strtotime((string) ($y['fecha_creacion'] ?? '')) ?: 0, (int) ($y['id'] ?? 0)]
    <=> [strtotime((string) ($x['fecha_creacion'] ?? '')) ?: 0, (int) ($x['id'] ?? 0)]);
$revisionAv = [];
if (array_filter($avisos, fn ($a) => ($a['tipo'] ?? '') === AV_TIPO_CAMBIO)) {
    [$jamAv, $radiusAv] = avConexiones($dbConfig);
    foreach ($avisos as $a) {
        if (($a['tipo'] ?? '') === AV_TIPO_CAMBIO) {
            $revisionAv[(int) ($a['id'] ?? 0)] = avRevisarCambio($a, $jamAv, $radiusAv);
        }
    }
}

// Retirados: ¿el módem sigue dado de alta en RADIUS? (seguiría teniendo internet)
$sigueAv = [];
$reasignadoAv = [];
if (array_filter($avisos, fn ($a) => ($a['tipo'] ?? '') === 'EQUIPO_RETIRADO')) {
    if (!isset($radiusAv)) {
        [$jamAv, $radiusAv] = avConexiones($dbConfig);
    }
    foreach ($avisos as $a) {
        if (($a['tipo'] ?? '') === 'EQUIPO_RETIRADO') {
            $d = avDatosEquipo($a);
            try {
                if ($d['nombre'] === '' && $jamAv instanceof PDO) {
                    // El aviso de retiro solo trae la MAC: el nombre (usuario PPPoE) se busca en el inventario.
                    $hx = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $d['mac']));
                    if (strlen($hx) === 12) {
                        $cands = [];
                        foreach ([0, 1, -1, 7, -7] as $dd) $cands[] = implode(':', str_split(str_pad(strtoupper(dechex(hexdec($hx) + $dd)), 12, '0', STR_PAD_LEFT), 2));
                        $stN = $jamAv->prepare("SELECT TRIM(uisp_nombre) FROM equipos WHERE UPPER(REPLACE(TRIM(mac), '-', ':')) IN (" . implode(',', array_fill(0, count($cands), '?')) . ") AND TRIM(COALESCE(uisp_nombre,'')) <> '' LIMIT 1");
                        $stN->execute($cands);
                        $d['nombre'] = (string) ($stN->fetchColumn() ?: '');
                    }
                }
                if ($jamAv instanceof PDO && ($ahora = avAsignadoAhora($jamAv, [$d['nombre']], [$d['mac']]))) {
                    $reasignadoAv[(int) ($a['id'] ?? 0)] = $ahora;   // ya está en otro servicio: no se quita
                    continue;
                }
                $sigueAv[(int) ($a['id'] ?? 0)] = avYaEnRadius($radiusAv, $d['nombre'], $d['mac']);
            } catch (Throwable $e) {
                error_log('UBB avisos: no se pudo revisar el retiro: ' . $e->getMessage());
            }
        }
    }
}

// Asignados que ya se dieron de alta en RADIUS: el botón cambia a "Listo".
$listoAv = [];
$extraAv = [];   // equipos extra (ONT) de servicios que ya tienen su módem en RADIUS
if (array_filter($avisos, fn ($a) => in_array($a['tipo'] ?? '', ['EQUIPO_ASIGNADO', 'EQUIPO_CAMBIADO'], true))) {
    if (!isset($radiusAv)) {
        [$jamAv, $radiusAv] = avConexiones($dbConfig);
    }
    foreach ($avisos as $a) {
        if (in_array($a['tipo'] ?? '', ['EQUIPO_ASIGNADO', 'EQUIPO_CAMBIADO'], true)) {
            $d = avDatosEquipo($a);
            try {
                $listoAv[(int) ($a['id'] ?? 0)] = avYaEnRadius($radiusAv, $d['nombre'], $d['mac']);
                // Equipo sin nombre de módem UBB (ej. ONT de fibra) en un servicio que YA tiene su módem en RADIUS:
                // es un equipo extra, no necesita cuenta. (El ingeniero confirmó: con el módem es suficiente.)
                if (empty($listoAv[(int) ($a['id'] ?? 0)]) && !preg_match('/^(MCS[-_])?(UBB|UAC)[-_]/i', $d['nombre'])
                    && $jamAv instanceof PDO && ($idS = avIdServicio($a)) > 0) {
                    try {
                        $modem = avEquipoPorAsignacion($jamAv, $radiusAv, $idS);
                        if ($modem !== null) {
                            $extraAv[(int) ($a['id'] ?? 0)] = (string) ($modem['usuario'] ?? $modem['mac']);
                        }
                    } catch (Throwable $e) {
                        // Varios equipos en RADIUS u otro problema: no se supone nada, queda el botón normal.
                    }
                }
            } catch (Throwable $e) {
                error_log('UBB avisos: no se pudo revisar el alta: ' . $e->getMessage());
            }
        }
    }
}

require_once __DIR__ . '/layout-portal.php';
portalInicio('Avisos de equipos', 'Equipos que la plataforma asignó o retiró de un servicio. Da de alta en RADIUS solo MACs que estén aquí.', 'avisos');
?>

    <?php if ($flashAv): ?><div class="<?= $flashAv[0] === 'ok' ? 'ok' : 'error' ?>"><?= escapar($flashAv[1]) ?></div><?php endif; ?>
    <?php if (!$respAv['ok']): ?><div class="error"><?= escapar($respAv['error']) ?></div><?php endif; ?>

    <section class="general">
        <div class="g-total"><b><?= count($avisos) ?></b><span>avisos pendientes<br>de revisar</span></div>
        <div><b><?= count(array_filter($avisos, fn ($a) => in_array($a['tipo'] ?? '', ['EQUIPO_ASIGNADO', 'EQUIPO_CAMBIADO'], true))) ?></b><span>asignados o cambiados</span></div>
        <div><b><?= count(array_filter($avisos, fn ($a) => ($a['tipo'] ?? '') === 'EQUIPO_RETIRADO')) ?></b><span>retirados</span></div>
        <div><b><?= count($revisionAv) ?></b><span>cambios de paquete</span></div>
    </section>

    <section class="caja">
        <div class="tabla">
        <table>
            <thead><tr><th>Fecha</th><th>Aviso</th><th>Servicio</th><th>Equipo</th><th></th></tr></thead>
            <tbody>
            <?php if ($avisos === [] && $respAv['ok']): ?><tr><td colspan="5">No hay avisos pendientes.</td></tr><?php endif; ?>
            <?php foreach ($avisos as $a):
                $eq = avDatosEquipo($a);
                $tipo = (string) ($a['tipo'] ?? '');
                $asignado = $tipo === 'EQUIPO_ASIGNADO' || $tipo === 'EQUIPO_CAMBIADO';   // cambiado = se asignó otro módem
                // Antenas (LBE, LiteBeam…) y otros equipos que no son módem: no van en RADIUS.
                $esAntena = $asignado && $eq['nombre'] !== '' && !preg_match('/^(MCS[-_])?(UBB|UAC)[-_]/i', $eq['nombre']);
                $rev = $revisionAv[(int) ($a['id'] ?? 0)] ?? null;
                $bloqueado = $rev && $rev['ok'] && !$rev['aplicado'];
            ?>
                <tr>
                    <td data-t="Fecha" class="mono"><?= escapar(date('d/m H:i', strtotime((string) ($a['fecha_creacion'] ?? 'now')))) ?></td>
                    <td data-t="Aviso">
                        <span class="pill <?= $tipo === 'EQUIPO_CAMBIADO' ? 'rad' : ($asignado ? 'ok' : ($tipo === 'EQUIPO_RETIRADO' ? 'susp' : 'gris')) ?>"><?= escapar($tipo === 'EQUIPO_CAMBIADO' ? 'Cambio de equipo' : ($asignado ? 'Asignado' : ($tipo === 'EQUIPO_RETIRADO' ? 'Retirado' : str_replace('_', ' ', $tipo)))) ?></span>
                        <br><small><?= escapar((string) ($a['mensaje'] ?? '')) ?></small>
                    </td>
                    <td data-t="Servicio"><b><?= escapar((string) ($a['codigo_servicio'] ?? '')) ?></b>
                        <?php if (!empty($a['uisp_service_id'])): ?><br><small>UISP #<?= escapar((string) $a['uisp_service_id']) ?></small><?php endif; ?>
                        <br><small><?= escapar((string) ($a['cliente'] ?? '')) ?></small></td>
                    <?php if ($rev && $rev['ok']): $e = $rev['equipo']; ?>
                        <td data-t="Equipo"><span class="mono"><?= escapar($e['mac']) ?></span><br><small class="mono"><?= escapar($e['ip']) ?> · <?= ($e['tipo'] ?? 'DHCP') === 'PPPOE' ? 'PPPoE' : 'VLAN ' . escapar($e['cfg']['vlan']) ?></small>
                            <br><small><?= escapar($e['plan']) ?> → <b><?= escapar($rev['destino']) ?></b><?= $e['suspendido'] ? ' (suspendido)' : '' ?></small>
                            <br><a class="tenue" href="<?= ($e['tipo'] ?? 'DHCP') === 'PPPOE' ? '?modulo=radius-dhcp&q=' . escapar(rawurlencode($e['mac'])) : '?modulo=radius-dhcp&vlan=' . escapar(rawurlencode($e['cfg']['vlan'])) . '&buscar=' . escapar(rawurlencode(strtolower($e['mac']))) ?>">Ver equipo</a></td>
                    <?php elseif ($rev): ?>
                        <td data-t="Equipo"><span class="pill susp">No se pudo revisar</span><br><small><?= escapar($rev['error']) ?></small></td>
                    <?php else: ?>
                        <td data-t="Equipo" class="mono"><?= escapar($eq['nombre'] ?: '—') ?><br><small><?= escapar($eq['mac'] ?: '—') ?></small></td>
                    <?php endif; ?>
                    <td><div class="acciones">
                        <?php if ($esAntena): ?>
                            <span class="pill gris" title="Las antenas son solo el enlace de radio; en RADIUS va el módem del cliente.">Antena · no va en RADIUS</span>
                        <?php elseif ($asignado && !empty($listoAv[(int) ($a['id'] ?? 0)])): ?>
                            <a class="boton b-listo" href="?modulo=radius-dhcp&<?= escapar(http_build_query(['q' => $listoAv[(int) ($a['id'] ?? 0)]])) ?>" title="Ya está dado de alta en RADIUS como <?= escapar($listoAv[(int) ($a['id'] ?? 0)]) ?>">Listo →</a>
                        <?php elseif ($asignado && !empty($extraAv[(int) ($a['id'] ?? 0)])): ?>
                            <span class="pill gris" title="Las ONT de fibra solo pasan la señal: la cuenta PPPoE la tiene el módem WiFi. Solo marca revisado.">Equipo extra (ONT) · el servicio ya tiene su módem <?= escapar($extraAv[(int) ($a['id'] ?? 0)]) ?> en RADIUS</span>
                        <?php elseif ($asignado && $eq['mac'] !== ''): ?>
                            <a class="boton b-alta" href="?modulo=radius-pppoe&<?= escapar(http_build_query(['alta_modem' => $eq['nombre'] !== '' ? $eq['nombre'] : $eq['mac']])) ?>#pp-alta">Dar de alta PPPoE</a>
                        <?php elseif ($bloqueado): ?>
                            <form method="post" action="?modulo=avisos" style="display:inline"
                                  data-confirmar="¿Aplicar el cambio de paquete del servicio #<?= (int) $rev['cambio']['id_servicio'] ?>?"
                                  data-detalle="Equipo <?= escapar($rev['equipo']['mac']) ?> (<?= escapar($rev['equipo']['ip']) ?>): de <?= escapar($rev['equipo']['plan']) ?> a <?= escapar($rev['destino']) ?> (<?= escapar($rev['cambio']['a_nombre'] . ' ' . $rev['cambio']['a_mbps']) ?> Mbps). Se aplica en el router y el aviso queda revisado."
                                  data-verbo="Aplicar cambio" data-pedir-clave="1">
                                <input type="hidden" name="csrf_avisos" value="<?= escapar($csrfAv) ?>">
                                <input type="hidden" name="accion" value="aplicar_cambio">
                                <input type="hidden" name="id" value="<?= (int) ($a['id'] ?? 0) ?>">
                                <input type="hidden" name="clave" value="">
                                <button class="b-plan" type="submit">Aplicar cambio a <?= escapar((string) $rev['cambio']['a_prefijo']) ?></button>
                            </form>
                        <?php elseif ($rev && $rev['ok']): ?>
                            <span class="pill ok">Cambio aplicado</span>
                        <?php elseif ($tipo === 'EQUIPO_RETIRADO' && !empty($reasignadoAv[(int) ($a['id'] ?? 0)])): ?>
                            <span class="pill ok" title="El mismo módem ya está asignado a otro servicio: se queda en RADIUS.">Pasó a SRV-<?= escapar(implode(', SRV-', $reasignadoAv[(int) ($a['id'] ?? 0)])) ?> · no se quita</span>
                        <?php elseif ($tipo === 'EQUIPO_RETIRADO' && !empty($sigueAv[(int) ($a['id'] ?? 0)])): $uR = $sigueAv[(int) ($a['id'] ?? 0)]; ?>
                            <form method="post" action="?modulo=avisos" style="display:inline"
                                  data-confirmar="¿Quitar <?= escapar($uR) ?> de RADIUS?"
                                  data-detalle="Se retiró de <?= escapar((string) ($a['codigo_servicio'] ?? '')) ?>. Se borra de RADIUS y se desconecta, así ya no puede entrar a internet con los datos de ese cliente. En la plataforma no cambia nada. Sus datos quedan en la Bitácora y el aviso queda revisado."
                                  data-verbo="Quitar de RADIUS" data-tono="peligro" data-pedir-clave="1">
                                <input type="hidden" name="csrf_avisos" value="<?= escapar($csrfAv) ?>">
                                <input type="hidden" name="accion" value="quitar_radius">
                                <input type="hidden" name="id" value="<?= (int) ($a['id'] ?? 0) ?>">
                                <input type="hidden" name="clave" value="">
                                <button class="b-susp" type="submit" title="Sigue dado de alta en RADIUS como <?= escapar($uR) ?>">Quitar de RADIUS</button>
                            </form>
                            <br><a class="tenue" href="?modulo=radius-dhcp&<?= escapar(http_build_query(['q' => $uR])) ?>">Ver equipo</a>
                        <?php elseif ($tipo === 'EQUIPO_RETIRADO'): ?>
                            <span class="pill ok">Ya no está en RADIUS</span>
                        <?php endif; ?>
                        <?php
                        // Marcar revisado quita el aviso para siempre: pedir confirmación cuando quedaría algo pendiente.
                        $idA = (int) ($a['id'] ?? 0);
                        $riesgo = '';
                        if ($rev && !$rev['ok']) {
                            $riesgo = 'El cambio de paquete NO se ha aplicado (' . $rev['error'] . '). Si lo marcas, el aviso desaparece y el cliente se queda con su velocidad actual.';
                        } elseif ($asignado && !$esAntena && empty($listoAv[$idA]) && empty($extraAv[$idA])) {
                            $riesgo = 'Este equipo todavía no está dado de alta en RADIUS. Si lo marcas, el aviso desaparece y el cliente no tendrá servicio hasta que alguien lo dé de alta.';
                        } elseif ($tipo === 'EQUIPO_RETIRADO' && !empty($sigueAv[$idA])) {
                            $riesgo = 'El equipo retirado sigue dado de alta en RADIUS (' . $sigueAv[$idA] . '), así que todavía puede conectarse. Revísalo antes de marcar.';
                        }
                        ?>
                        <form method="post" action="?modulo=avisos" style="display:inline"<?php if ($riesgo !== ''): ?>
                              data-confirmar="¿Marcar revisado el aviso de <?= escapar((string) ($a['codigo_servicio'] ?? '#' . $idA)) ?>?"
                              data-detalle="<?= escapar($riesgo) ?>" data-verbo="Marcar de todos modos" data-tono="peligro"<?php endif; ?>>
                            <?php if ($rev && !$rev['ok']): ?><input type="hidden" name="sin_aplicar" value="1"><?php endif; ?>
                            <input type="hidden" name="csrf_avisos" value="<?= escapar($csrfAv) ?>">
                            <input type="hidden" name="accion" value="revisado">
                            <input type="hidden" name="id" value="<?= (int) ($a['id'] ?? 0) ?>">
                            <button class="b-sec" type="submit"<?= $bloqueado ? ' disabled title="Falta aplicar: sigue en ' . escapar($rev['equipo']['plan']) . '"' : '' ?>>Marcar revisado</button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>

    <style>a.boton.b-listo{display:inline-block;padding:8px 14px;border-radius:9px;font-weight:600;font-size:13px;text-decoration:none;margin-right:6px;background:#1f8a57;color:#fff}[data-tema="oscuro"] a.boton.b-listo{background:#86EFAC;color:#0F2A19}a.boton.b-alerta{display:inline-block;padding:8px 14px;border-radius:9px;font-weight:600;font-size:13px;text-decoration:none;margin-right:6px;background:#b42318;color:#fff}[data-tema="oscuro"] a.boton.b-alerta{background:#FCA5A5;color:#3B0A0A}a.boton.b-alta{display:inline-block;padding:8px 14px;border-radius:9px;font-weight:600;font-size:13px;text-decoration:none;margin-right:6px}</style>
<?php portalFin(); ?>
