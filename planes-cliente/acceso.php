<?php
/*
 * Inicio de sesión del panel (usuario y contraseña propios, en lugar de la ventanita del navegador).
 *
 * Usuarios: /etc/ubb-panel/usuarios-panel.json  (se administran con: php usuarios-panel.php)
 * Siempre pide iniciar sesión. Si el archivo no existe, está vacío o no se puede leer, nadie entra (falla cerrado).
 *
 * Cuidados: contraseña guardada con password_hash; token contra envíos falsos; 5 intentos fallidos
 * por IP bloquean 10 minutos; la sesión se renueva al entrar y vence tras 4 h sin uso (12 h máximo).
 */

const ACCESO_USUARIOS = '/etc/ubb-panel/usuarios-panel.json';
const ACCESO_INACTIVO = 4 * 3600;
const ACCESO_MAXIMO = 12 * 3600;
const ACCESO_INTENTOS = 5;
const ACCESO_BLOQUEO = 600;

function accesoUsuarios(): array
{
    if (!is_file(ACCESO_USUARIOS)) {
        return [];
    }
    $d = json_decode((string) file_get_contents(ACCESO_USUARIOS), true);
    return is_array($d) ? $d : [];
}

/** Siempre encendido: sin usuarios (o sin archivo) nadie entra. Se crean con usuarios-panel.php. */
function accesoActivo(): bool
{
    return true;
}

function accesoUsuarioActual(): string
{
    return (string) ($_SESSION['panel_usuario'] ?? '');
}

/** Sesión con cookie protegida. Sustituye a session_start(). */
function accesoIniciarSesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    // PHP borra por defecto las sesiones con 24 min sin uso; se iguala al máximo del panel (12 h).
    ini_set('session.gc_maxlifetime', (string) ACCESO_MAXIMO);
    // Carpeta propia: así otra aplicación con un límite menor no borra las sesiones del panel.
    $dir = sys_get_temp_dir() . '/ubb-sesiones';
    // Solo se usa si el servidor web puede escribir ahí (si la creó root, se usa la carpeta normal de PHP).
    if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
        session_save_path($dir);
    } elseif (is_dir($dir)) {
        error_log('UBB panel: no se puede escribir en ' . $dir . '; se usa la carpeta de sesiones normal');
    }
    // Nombre distinto en http y https: si el navegador ya tiene la cookie "segura" (de https),
    // no deja que http la reemplace, y la sesión nunca se guardaría.
    session_name($https ? 'ubb_panel_s' : 'ubb_panel');
    session_start();
}

/** Archivo de intentos fallidos por IP (fuera de la sesión, para que borrar cookies no lo evite). */
function accesoArchivoIntentos(): string
{
    return sys_get_temp_dir() . '/ubb-acceso-' . hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '?')) . '.json';
}

function accesoIntentos(): array
{
    $f = accesoArchivoIntentos();
    $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($d) ? $d + ['fallos' => 0, 'hasta' => 0] : ['fallos' => 0, 'hasta' => 0];
}

function accesoGuardarIntentos(array $d): void
{
    @file_put_contents(accesoArchivoIntentos(), json_encode($d), LOCK_EX);
}

/** Solo se regresa a direcciones del propio panel (?modulo=...). */
function accesoDestino(string $d): string
{
    return preg_match('/^\?[A-Za-z0-9_=&%\-.:+]*$/', $d) ? $d : '?modulo=inicio';
}

/**
 * Llamar al inicio de index.php, después de accesoIniciarSesion().
 * Si hay usuarios configurados y no hay sesión válida, muestra el inicio de sesión y termina.
 */
function accesoExigir(): void
{
    if (isset($_GET['salir'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: ./?sesion=cerrada');
        exit;
    }
    $ahora = time();
    $usuario = accesoUsuarioActual();
    if ($usuario !== '') {
        $usuarios = accesoUsuarios();
        $vencida = ($ahora - (int) ($_SESSION['panel_ultimo'] ?? 0)) > ACCESO_INACTIVO
            || ($ahora - (int) ($_SESSION['panel_desde'] ?? 0)) > ACCESO_MAXIMO;
        if (!isset($usuarios[$usuario]) || !empty($usuarios[$usuario]['desactivado'])
            || (string) ($_SESSION['panel_huella'] ?? '') !== (string) ($usuarios[$usuario]['hash'] ?? '')) {
            $vencida = true;   // lo borraron, lo desactivaron o le cambiaron la contraseña
        }
        if (!$vencida) {
            $_SESSION['panel_ultimo'] = $ahora;
            return;
        }
        $_SESSION = [];
        session_regenerate_id(true);
        $avisoVencida = true;
    }

    // Consultas internas de la pantalla (JSON): sin sesión responden 401 en vez del formulario.
    if (isset($_GET['buscar_modem']) || ($_GET['estado'] ?? '') === '1'
        || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'mensaje' => 'La sesión terminó. Recarga la página para entrar de nuevo.']);
        exit;
    }

    $error = '';
    $intentos = accesoIntentos();
    $bloqueado = $intentos['hasta'] > $ahora;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acceso_usuario'])) {
        if ($bloqueado) {
            $error = 'Demasiados intentos. Espera ' . (int) ceil(($intentos['hasta'] - $ahora) / 60) . ' min y vuelve a intentarlo.';
        } elseif (!hash_equals((string) ($_SESSION['acceso_token'] ?? ''), (string) ($_POST['acceso_token'] ?? ''))) {
            $error = 'Tu sesión anterior venció. Escribe tu contraseña otra vez y entra.';
        } else {
            $u = strtolower(trim((string) $_POST['acceso_usuario']));
            $usuarios = accesoUsuarios();
            $reg = $usuarios[$u] ?? null;
            // Se verifica siempre una contraseña (aunque el usuario no exista) para no delatar cuáles existen.
            $hash = (string) ($reg['hash'] ?? password_hash('sin-usuario', PASSWORD_DEFAULT));
            $ok = password_verify((string) ($_POST['acceso_clave'] ?? ''), $hash) && $reg !== null && empty($reg['desactivado']);
            if ($ok) {
                accesoGuardarIntentos(['fallos' => 0, 'hasta' => 0]);
                session_regenerate_id(true);
                $_SESSION['panel_usuario'] = $u;
                $_SESSION['panel_nombre'] = (string) ($reg['nombre'] ?? $u);
                $_SESSION['panel_desde'] = $ahora;
                $_SESSION['panel_ultimo'] = $ahora;
                $_SESSION['panel_huella'] = (string) $reg['hash'];
                unset($_SESSION['acceso_token']);
                error_log('UBB panel: entró ' . $u . ' desde ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
                header('Location: ' . accesoDestino((string) ($_POST['acceso_destino'] ?? '')));
                exit;
            }
            $intentos['fallos']++;
            if ($intentos['fallos'] >= ACCESO_INTENTOS) {
                $intentos = ['fallos' => 0, 'hasta' => $ahora + ACCESO_BLOQUEO];
                $error = 'Demasiados intentos. Por seguridad, espera 10 min y vuelve a intentarlo.';
            } else {
                $error = 'El usuario o la contraseña no coinciden. Revisa e inténtalo de nuevo.';
            }
            accesoGuardarIntentos($intentos);
            error_log('UBB panel: intento fallido para "' . substr($u, 0, 40) . '" desde ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        }
    }
    if (empty($_SESSION['acceso_token'])) {
        $_SESSION['acceso_token'] = bin2hex(random_bytes(32));
    }
    $destino = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? accesoDestino((string) ($_POST['acceso_destino'] ?? ''))
        : accesoDestino('?' . (string) ($_SERVER['QUERY_STRING'] ?? ''));
    if (str_contains($destino, 'sesion=cerrada')) {
        $destino = '?modulo=inicio';
    }
    $aviso = isset($_GET['sesion']) ? 'Cerraste sesión.' : (!empty($avisoVencida) ? 'Tu sesión terminó por tiempo. Entra de nuevo.' : '');
    accesoPantalla($error, $aviso, $destino, (string) ($_POST['acceso_usuario'] ?? ''), $bloqueado && $error === '');
    exit;
}

function accesoPantalla(string $error, string $aviso, string $destino, string $usuario, bool $bloqueado): void
{
    http_response_code($error !== '' ? 401 : 200);
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    ?>
<!doctype html>
<html lang="es" data-tema="claro">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Iniciar sesión | UBB Comunicaciones</title>
<link rel="icon" href="logo-ubb.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<script>(function(){var t="oscuro";try{t=localStorage.getItem("ubb-tema")||"oscuro";}catch(e){}document.documentElement.setAttribute("data-tema",t);})();</script>
<style>
:root{--bg:#F3EEF8;--surface:#FFFFFF;--line:#D9D1E6;--line-hover:#B9A8D6;--ink:#231B33;--muted:#6E6683;
  --accent:#7B3FC4;--accent-hover:#6A32AE;--accent-ink:#FFFFFF;--focus:#7B3FC4;
  --red:#B03A48;--red-bg:#FDEEF0;--ok:#1F7A55;--ok-bg:#E8F6EF;--sombra:rgba(60,30,100,.18)}
[data-tema="oscuro"]{--bg:#0E0B16;--surface:#17131F;--line:#342B47;--line-hover:#5A4A78;--ink:#EFEBF8;--muted:#A69EB8;
  --accent:#B79CF2;--accent-hover:#C8B3F7;--accent-ink:#1A1030;--focus:#DCCFFF;
  --red:#FCA5A5;--red-bg:rgba(252,165,165,.10);--ok:#86EFAC;--ok-bg:rgba(134,239,172,.10);--sombra:rgba(0,0,0,.55)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:32px;background:var(--bg);color:var(--ink);
  font:15px/1.55 Poppins,"Segoe UI",Arial,sans-serif;-webkit-font-smoothing:antialiased}
.tarjeta{width:100%;max-width:1040px;min-height:600px;display:grid;grid-template-columns:1.15fr 1fr;
  background:var(--surface);border-radius:28px;overflow:hidden;box-shadow:0 30px 70px -30px var(--sombra)}

/* Ilustración con curva */
.escena{position:relative;overflow:hidden;background:#3A1D63}
.escena > svg.dibujo{position:absolute;inset:0;width:100%;height:100%}
.curva{position:absolute;top:0;right:-1px;height:100%;width:130px}
.curva path,.curva-abajo path{fill:var(--surface)}
.curva-abajo{display:none}
.lema{position:absolute;left:36px;bottom:30px;color:#fff;font-size:12px;font-weight:500;letter-spacing:.22em;text-transform:uppercase;opacity:.85}

/* Formulario */
.form{display:flex;flex-direction:column;justify-content:center;padding:48px 56px 40px 24px}
.marca{display:flex;align-items:center;gap:12px;margin-bottom:34px}
.marca img{width:48px;height:48px;border-radius:50%;object-fit:cover;background:#fff;box-shadow:0 0 0 1px var(--line)}
.marca b{display:block;font-weight:600;font-size:15px;line-height:1.2}
.marca small{color:var(--muted);font-size:12px}
h1{margin:0 0 6px;font-weight:500;font-size:32px;line-height:1.2;letter-spacing:-.01em}
.sub{margin:0 0 28px;color:var(--muted);font-size:14px}
label{display:block;font-size:13px;font-weight:500;margin:0 0 6px}
.campo{margin-bottom:16px}
.caja{position:relative}
input{width:100%;height:50px;padding:0 16px;border-radius:12px;border:1.5px solid var(--line);background:var(--surface);
  color:var(--ink);font:inherit;transition:border-color .15s,box-shadow .15s}
input:hover{border-color:var(--line-hover)}
input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 18%,transparent)}
.clave input{padding-right:52px}
.ver{position:absolute;right:6px;top:7px;width:38px;height:36px;border:0;border-radius:9px;background:transparent;color:var(--muted);
  cursor:pointer;display:grid;place-items:center}
.ver:hover{color:var(--ink);background:color-mix(in srgb,var(--ink) 6%,transparent)}
.ver .no{display:none}.ver[aria-pressed="true"] .si{display:none}.ver[aria-pressed="true"] .no{display:block}
.ver:focus-visible,.entrar:focus-visible{outline:2px solid var(--focus);outline-offset:2px}
.entrar{width:100%;height:52px;margin-top:10px;border:0;border-radius:12px;background:var(--accent);color:var(--accent-ink);
  font:600 15px Poppins,sans-serif;cursor:pointer;transition:background .15s,transform .1s}
.entrar:hover{background:var(--accent-hover)}
.entrar:active{transform:translateY(1px)}
.entrar[disabled]{opacity:.7;cursor:wait}
.msg{padding:11px 14px;border-radius:12px;font-size:14px;margin:0 0 20px}
.msg.mal{background:var(--red-bg);color:var(--red)}
.msg.bien{background:var(--ok-bg);color:var(--ok)}
.mayus{display:none;margin-top:6px;color:var(--red);font-size:13px}
.pie{margin:28px 0 0;text-align:center;color:var(--muted);font-size:12.5px}

@media (max-width:860px){
  body{padding:0;place-items:stretch}
  .tarjeta{grid-template-columns:1fr;max-width:none;min-height:100vh;border-radius:0;box-shadow:none}
  .escena{height:280px}
  .curva{display:none}
  .curva-abajo{display:block;position:absolute;left:0;bottom:-1px;width:100%;height:56px}
  .lema{display:none}
  .form{justify-content:flex-start;padding:8px 24px 32px}
  .marca{margin-bottom:22px}
  h1{font-size:26px}
}
.capa{transition:transform .6s cubic-bezier(.2,.7,.2,1);will-change:transform}
.ventana{opacity:.55;transition:opacity .25s}
.ventana.encendida{opacity:1;filter:drop-shadow(0 0 6px #FFD27A)}
@media (prefers-reduced-motion:no-preference){
  .estrellas circle{animation:brillo 3s ease-in-out infinite}
  .estrellas circle:nth-child(2n){animation-delay:1.1s}.estrellas circle:nth-child(3n){animation-delay:2s}
  @keyframes brillo{0%,100%{opacity:.25}50%{opacity:1}}
  .foco{animation:foco 1.6s ease-in-out infinite}
  @keyframes foco{0%,100%{opacity:1}50%{opacity:.35}}
  .senal{animation:pulso 3.2s ease-out infinite}
  .senal.d2{animation-delay:.5s}.senal.d3{animation-delay:1s}
  @keyframes pulso{0%{opacity:0}30%{opacity:.75}100%{opacity:0}}
}
</style>
</head>
<body>
<main class="tarjeta">
  <div class="escena" aria-hidden="true">
    <svg class="dibujo" viewBox="0 0 600 640" preserveAspectRatio="xMidYMid slice">
      <defs>
        <linearGradient id="cielo" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stop-color="#2A1450"/><stop offset=".45" stop-color="#7A3FB8"/><stop offset=".8" stop-color="#E39AD2"/><stop offset="1" stop-color="#F6C9E4"/>
        </linearGradient>
        <radialGradient id="sol" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#FFF1F8"/><stop offset=".6" stop-color="#FAD3EC" stop-opacity=".9"/><stop offset="1" stop-color="#FAD3EC" stop-opacity="0"/></radialGradient>
      </defs>
      <rect x="-60" y="-40" width="720" height="760" fill="url(#cielo)"/>
      <g class="capa" data-p="3"><g class="estrellas" fill="#fff" opacity=".7"><circle cx="70" cy="60" r="1.6"/><circle cx="150" cy="110" r="1.2"/><circle cx="420" cy="70" r="1.5"/><circle cx="520" cy="130" r="1.1"/><circle cx="330" cy="40" r="1.3"/><circle cx="40" cy="190" r="1"/><circle cx="560" cy="40" r="1.4"/></g></g>
      <g class="capa" data-p="6"><circle cx="430" cy="350" r="120" fill="url(#sol)"/>
      <circle cx="430" cy="350" r="56" fill="#FFF3FA" opacity=".95"/></g>
      <g class="capa" data-p="10"><path d="M-60 430 L0 430 C90 380 170 400 250 420 C340 445 420 380 600 400 V720 H-60Z" fill="#9A5BCB" opacity=".75"/>
      <path d="M-60 480 L0 480 C120 440 210 470 300 470 C400 470 470 430 600 455 V720 H-60Z" fill="#6A3A9E"/></g>
      <g class="capa" data-p="16">
      <g stroke="#fff" stroke-width="2" fill="none" stroke-linecap="round">
        <path class="senal" d="M222 150 A42 42 0 0 1 222 210" opacity=".6"/><path class="senal d2" d="M206 132 A66 66 0 0 1 206 228" opacity=".45"/><path class="senal d3" d="M190 114 A90 90 0 0 1 190 246" opacity=".3"/>
        <path class="senal" d="M278 150 A42 42 0 0 0 278 210" opacity=".6"/><path class="senal d2" d="M294 132 A66 66 0 0 0 294 228" opacity=".45"/><path class="senal d3" d="M310 114 A90 90 0 0 0 310 246" opacity=".3"/>
      </g>
      <g stroke="#2A1450" stroke-width="3.2" fill="none" stroke-linejoin="round">
        <path d="M222 530 L244 190 M278 530 L256 190"/>
        <path d="M225 480 L274 440 M226 440 L271 400 M229 400 L269 360 M231 360 L266 320 M234 320 L264 280 M237 280 L261 240 M240 240 L259 205"/>
        <path d="M275 480 L226 440 M273 440 L228 400 M270 400 L231 360 M268 360 L233 320 M265 320 L236 280 M262 280 L239 240 M259 240 L242 205"/>
        <path d="M223 520 H277 M225 480 H275 M227 440 H273 M229 400 H271 M231 360 H269 M234 320 H266 M236 280 H264 M239 240 H261"/>
      </g>
      <rect x="236" y="182" width="28" height="12" rx="2" fill="#2A1450"/>
      <rect x="228" y="200" width="7" height="22" rx="2" fill="#2A1450"/><rect x="265" y="200" width="7" height="22" rx="2" fill="#2A1450"/>
      <line x1="250" y1="182" x2="250" y2="150" stroke="#2A1450" stroke-width="3"/>
      <circle class="foco" cx="250" cy="148" r="5" fill="#FF5C8A"/><circle cx="250" cy="148" r="11" fill="#FF5C8A" opacity=".25"/>
      <g stroke="#fff" stroke-width="1.6" stroke-dasharray="2 7" stroke-linecap="round" fill="none" opacity=".55">
        <path class="ruta" data-v="v1" d="M250 160 Q140 300 95 505"/><path class="ruta" data-v="v4" d="M250 160 Q195 340 170 528"/>
        <path class="ruta" data-v="v2" d="M250 160 Q360 330 395 515"/><path class="ruta" data-v="v3" d="M250 160 Q470 260 520 495"/>
      </g>
      <path d="M-60 540 L0 540 C110 505 220 530 320 525 C430 520 500 490 600 505 V720 H-60Z" fill="#3A1D63"/>
      <g fill="#24113F">
        <path d="M70 520 L95 498 L120 520 V545 H70Z"/><path d="M370 530 L395 508 L420 530 V556 H370Z"/><path d="M495 512 L520 490 L545 512 V538 H495Z"/>
        <path d="M150 548 L170 530 L190 548 V568 H150Z"/>
      </g>
      <g fill="#FFD27A"><rect class="ventana" id="v1" x="88" y="524" width="10" height="10" rx="1.5"/><rect class="ventana" id="v2" x="388" y="534" width="10" height="10" rx="1.5"/><rect class="ventana" id="v3" x="513" y="516" width="10" height="10" rx="1.5"/><rect class="ventana" id="v4" x="165" y="551" width="9" height="9" rx="1.5"/></g>
      <g id="paquetes"></g>
      <g fill="#2A1450"><circle cx="40" cy="545" r="16"/><rect x="38" y="545" width="4" height="18"/><circle cx="460" cy="540" r="13"/><rect x="458" y="540" width="4" height="16"/><circle cx="575" cy="525" r="18"/></g>
      </g>
    </svg>
    <svg class="curva" viewBox="0 0 130 640" preserveAspectRatio="none"><path d="M130 0 H78 C30 110 22 210 62 320 C102 430 96 530 46 640 H130Z"/></svg>
    <svg class="curva-abajo" viewBox="0 0 400 56" preserveAspectRatio="none"><path d="M0 56 V30 C80 0 150 52 230 32 C300 14 350 6 400 22 V56Z"/></svg>
    <div class="lema">Uniendo tu mundo</div>
  </div>

  <section class="form">
    <div class="marca"><img src="logo-ubb.png" alt="" width="48" height="48"><div><b>UBB Comunicaciones</b><small>Panel de gestión de red</small></div></div>
    <h1>Iniciar sesión</h1>
    <p class="sub">Escribe tu usuario y contraseña para continuar.</p>
    <?php if ($error !== '' || $bloqueado): ?>
      <p class="msg mal" role="alert"><?= $e($error !== '' ? $error : 'Demasiados intentos. Espera unos minutos y vuelve a intentarlo.') ?></p>
    <?php elseif ($aviso !== ''): ?>
      <p class="msg bien" role="status"><?= $e($aviso) ?></p>
    <?php endif; ?>
    <form method="post" action="./" id="f-acceso" novalidate>
      <input type="hidden" name="acceso_token" value="<?= $e($_SESSION['acceso_token']) ?>">
      <input type="hidden" name="acceso_destino" value="<?= $e($destino) ?>">
      <div class="campo">
        <label for="u">Usuario</label>
        <input id="u" name="acceso_usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required
               value="<?= $e($usuario) ?>" <?= $usuario === '' ? 'autofocus' : '' ?>>
      </div>
      <div class="campo">
        <label for="c">Contraseña</label>
        <div class="caja clave">
          <input id="c" name="acceso_clave" type="password" autocomplete="current-password" required <?= $usuario !== '' ? 'autofocus' : '' ?>
                 aria-describedby="mayus">
          <button type="button" class="ver" id="ver" aria-controls="c" aria-pressed="false" aria-label="Mostrar contraseña">
            <svg class="si" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
            <svg class="no" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.6 10.6 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.1M6.6 6.6C3.9 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
          </button>
        </div>
        <div class="mayus" id="mayus" aria-live="polite">Tienes activadas las mayúsculas.</div>
      </div>
      <button class="entrar" type="submit" id="entrar">Entrar</button>
    </form>
    <p class="pie">Acceso solo para personal autorizado.<br>¿Olvidaste tu contraseña? Pídele al administrador que te la cambie.</p>
  </section>
</main>
<script>
(function () {
  var c = document.getElementById('c'), ver = document.getElementById('ver'), may = document.getElementById('mayus'),
      f = document.getElementById('f-acceso'), b = document.getElementById('entrar'), u = document.getElementById('u');
  ver.addEventListener('click', function () {
    var mostrar = c.type === 'password';
    c.type = mostrar ? 'text' : 'password';
    ver.setAttribute('aria-pressed', mostrar ? 'true' : 'false');
    ver.setAttribute('aria-label', mostrar ? 'Ocultar contraseña' : 'Mostrar contraseña');
    c.focus();
  });
  function revisarMayus(e) { if (e.getModifierState) may.style.display = e.getModifierState('CapsLock') ? 'block' : 'none'; }
  c.addEventListener('keyup', revisarMayus);
  c.addEventListener('keydown', revisarMayus);
  // ---- Movimiento de la ilustración ----
  var quieto = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var ns = 'http://www.w3.org/2000/svg', grupo = document.getElementById('paquetes'),
      rutas = [].slice.call(document.querySelectorAll('.ruta')), enVuelo = 0;
  function enviarPaquete(ruta) {
    if (quieto || !grupo || enVuelo > 14) return;
    ruta = ruta || rutas[Math.floor(Math.random() * rutas.length)];
    var largo = ruta.getTotalLength(), dur = 1400 + Math.random() * 700, ini = null;
    var halo = document.createElementNS(ns, 'circle'), p = document.createElementNS(ns, 'circle');
    halo.setAttribute('r', '9'); halo.setAttribute('fill', '#FFD27A'); halo.setAttribute('opacity', '.25');
    p.setAttribute('r', '3.5'); p.setAttribute('fill', '#FFF4D6');
    grupo.appendChild(halo); grupo.appendChild(p); enVuelo++;
    function paso(t) {
      if (ini === null) ini = t;
      var k = Math.min((t - ini) / dur, 1), suave = k < .5 ? 2 * k * k : 1 - Math.pow(-2 * k + 2, 2) / 2;
      var pt = ruta.getPointAtLength(suave * largo);
      p.setAttribute('cx', pt.x); p.setAttribute('cy', pt.y); halo.setAttribute('cx', pt.x); halo.setAttribute('cy', pt.y);
      if (k < 1) { requestAnimationFrame(paso); return; }
      grupo.removeChild(p); grupo.removeChild(halo); enVuelo--;
      var v = document.getElementById(ruta.getAttribute('data-v'));
      if (v) { v.classList.add('encendida'); setTimeout(function () { v.classList.remove('encendida'); }, 700); }
    }
    requestAnimationFrame(paso);
  }
  if (!quieto && rutas.length) {
    setInterval(function () { if (!document.hidden) enviarPaquete(); }, 900);
    // Cada tecla que escribes manda un paquete
    [u, c].forEach(function (el) { el.addEventListener('input', function () { enviarPaquete(); }); });
    // Profundidad: el paisaje sigue un poco al mouse
    var escena = document.querySelector('.escena'), capas = [].slice.call(document.querySelectorAll('.capa'));
    document.addEventListener('pointermove', function (ev) {
      if (ev.pointerType !== 'mouse') return;
      var r = escena.getBoundingClientRect(), x = (ev.clientX - (r.left + r.width / 2)) / window.innerWidth,
          y = (ev.clientY - (r.top + r.height / 2)) / window.innerHeight;
      capas.forEach(function (g) { var d = +g.getAttribute('data-p');
        g.style.transform = 'translate(' + (-x * d).toFixed(1) + 'px,' + (-y * d * .6).toFixed(1) + 'px)'; });
    });
  }

  f.addEventListener('submit', function (e) {
    if (u.value.trim() === '' || c.value === '') { e.preventDefault(); (u.value.trim() === '' ? u : c).focus(); return; }
    b.disabled = true; b.textContent = 'Entrando…';
  });
})();
</script>
</body>
</html>
    <?php
}
