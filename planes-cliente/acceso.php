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
    session_name('ubb_panel');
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
            $error = 'La página estuvo abierta mucho tiempo. Vuelve a escribir tus datos.';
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
    $hora = (int) date('G');
    $saludo = $hora < 12 ? 'Buenos días' : ($hora < 19 ? 'Buenas tardes' : 'Buenas noches');
    ?>
<!doctype html>
<html lang="es" data-tema="oscuro">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Entrar | UBB Comunicaciones</title>
<link rel="icon" href="logo-ubb.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<script>(function(){var t="oscuro";try{t=localStorage.getItem("ubb-tema")||"oscuro";}catch(e){}document.documentElement.setAttribute("data-tema",t);})();</script>
<style>
:root{--bg:#0E0B16;--surface:#16121F;--field:#1D1828;--line:#2E2640;--ink:#EFEBF8;--muted:#A69EB8;
  --accent:#B79CF2;--accent-hover:#C8B3F7;--accent-ink:#1A1030;--focus:#DCCFFF;
  --red:#FCA5A5;--red-bg:rgba(252,165,165,.10);--ok:#86EFAC;--ok-bg:rgba(134,239,172,.10);
  --marca-1:#2A1B47;--marca-2:#5B2F86;--marca-ink:#F6F0FF;--marca-muted:#D6C6F2}
[data-tema="claro"]{--bg:#F4F1FA;--surface:#FFFFFF;--field:#FAF8FD;--line:#E2DCEC;--ink:#251F33;--muted:#6B6480;
  --accent:#6B3FA0;--accent-hover:#5A3389;--accent-ink:#FFFFFF;--focus:#7B4FC0;
  --red:#A83F48;--red-bg:#FFF0F1;--ok:#25815D;--ok-bg:#E9F7EF;--marca-1:#4A2A78;--marca-2:#8A4FC2}
*{box-sizing:border-box}
html,body{min-height:100%}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Inter,"Segoe UI",Arial,sans-serif;-webkit-font-smoothing:antialiased;
  display:grid;place-items:center;min-height:100vh;padding:24px}
.tarjeta{width:100%;max-width:960px;display:grid;grid-template-columns:1.05fr 1fr;background:var(--surface);
  border:1px solid var(--line);border-radius:22px;overflow:hidden;box-shadow:0 24px 60px -24px rgba(0,0,0,.55);
  animation:entra .35s ease-out both}
@keyframes entra{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}

/* Panel de marca */
.marca{position:relative;padding:44px 40px;color:var(--marca-ink);
  background:radial-gradient(120% 90% at 0% 0%,var(--marca-2) 0%,var(--marca-1) 60%,#1A1030 100%);
  display:flex;flex-direction:column;justify-content:space-between;min-height:540px;overflow:hidden}
.red{position:absolute;inset:0;width:100%;height:100%;opacity:.14;pointer-events:none}
.marca > *:not(.red){position:relative}
.logo{width:112px;height:112px;border-radius:50%;background:#fff;object-fit:cover;
  box-shadow:0 0 0 6px rgba(255,255,255,.12),0 14px 34px -10px rgba(0,0,0,.6)}
.marca h2{margin:28px 0 10px;font:700 30px/1.15 "Space Grotesk",Inter,sans-serif;letter-spacing:-.01em}
.marca p{margin:0;color:var(--marca-muted);max-width:34ch}
.puntos{list-style:none;margin:30px 0 0;padding:0;display:grid;gap:12px}
.puntos li{display:flex;align-items:center;gap:12px;font-size:14px;color:var(--marca-ink)}
.puntos span{width:30px;height:30px;flex:none;border-radius:9px;display:grid;place-items:center;
  background:rgba(255,255,255,.12);font-size:14px}
.lema{margin-top:34px;font:600 11.5px "Space Grotesk",Inter,sans-serif;letter-spacing:.18em;text-transform:uppercase;color:var(--marca-muted)}

/* Formulario */
.form{padding:48px 44px;display:flex;flex-direction:column;justify-content:center}
.saludo{margin:0 0 6px;color:var(--accent);font:600 13px "Space Grotesk",Inter,sans-serif;letter-spacing:.06em;text-transform:uppercase}
h1{margin:0 0 6px;font:700 28px/1.2 "Space Grotesk",Inter,sans-serif;letter-spacing:-.01em}
.sub{margin:0 0 28px;color:var(--muted)}
label{display:block;font-weight:600;font-size:13px;margin:0 0 7px}
.campo{margin-bottom:18px}
.caja{position:relative}
.caja .ico{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:var(--muted);pointer-events:none;display:flex}
input{width:100%;height:48px;padding:0 14px 0 42px;border-radius:12px;border:1px solid var(--line);background:var(--field);
  color:var(--ink);font:inherit;transition:border-color .15s,box-shadow .15s}
input:hover{border-color:color-mix(in srgb,var(--accent) 35%,var(--line))}
input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--accent) 25%,transparent)}
.clave input{padding-right:88px}
.ver{position:absolute;right:6px;top:8px;height:32px;padding:0 12px;border:0;border-radius:8px;background:transparent;color:var(--muted);
  font:600 13px Inter,sans-serif;cursor:pointer}
.ver:hover{color:var(--ink);background:color-mix(in srgb,var(--ink) 6%,transparent)}
.ver:focus-visible,.entrar:focus-visible{outline:2px solid var(--focus);outline-offset:2px}
.entrar{width:100%;height:50px;margin-top:8px;border:0;border-radius:12px;background:var(--accent);color:var(--accent-ink);
  font:600 15px Inter,sans-serif;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;transition:background .15s}
.entrar:hover{background:var(--accent-hover)}
.entrar[disabled]{opacity:.7;cursor:wait}
.msg{padding:11px 14px;border-radius:12px;font-size:14px;margin:0 0 20px}
.msg.mal{background:var(--red-bg);color:var(--red)}
.msg.bien{background:var(--ok-bg);color:var(--ok)}
.mayus{display:none;margin-top:7px;color:var(--red);font-size:13px}
.pie{margin:26px 0 0;padding-top:18px;border-top:1px solid var(--line);color:var(--muted);font-size:13px;display:flex;gap:8px;align-items:center}

@media (max-width:820px){
  body{padding:16px;place-items:start center}
  .tarjeta{grid-template-columns:1fr;max-width:440px}
  .marca{min-height:0;padding:28px 26px;flex-direction:row;align-items:center;gap:16px}
  .marca h2{margin:0;font-size:20px}
  .marca p,.puntos,.lema{display:none}
  .logo{width:60px;height:60px;flex:none}
  .form{padding:30px 26px 28px}
  h1{font-size:24px}
}
@media (prefers-reduced-motion:reduce){.tarjeta{animation:none}input,.entrar{transition:none}}
</style>
</head>
<body>
<main class="tarjeta">
  <section class="marca" aria-label="UBB Comunicaciones">
    <svg class="red" viewBox="0 0 400 560" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
      <g stroke="#fff" stroke-width="1" fill="none">
        <path d="M40 470 L130 400 L240 430 L330 340 L380 380"/><path d="M130 400 L170 300 L280 250 L330 340"/>
        <path d="M170 300 L90 230 L150 140 L280 250"/><path d="M150 140 L260 90 L360 160 L280 250"/><path d="M360 160 L330 340"/>
      </g>
      <g fill="#fff"><circle cx="40" cy="470" r="3"/><circle cx="130" cy="400" r="4"/><circle cx="240" cy="430" r="3"/>
        <circle cx="330" cy="340" r="5"/><circle cx="380" cy="380" r="3"/><circle cx="170" cy="300" r="4"/><circle cx="280" cy="250" r="5"/>
        <circle cx="90" cy="230" r="3"/><circle cx="150" cy="140" r="4"/><circle cx="260" cy="90" r="3"/><circle cx="360" cy="160" r="4"/></g>
    </svg>
    <img class="logo" src="logo-ubb.png" alt="Logo de UBB Comunicaciones" width="112" height="112">
    <div>
      <h2>Panel de gestión de red</h2>
      <p>Clientes, planes y avisos de la red de UBB Comunicaciones en un solo lugar.</p>
      <ul class="puntos">
        <li><span aria-hidden="true">⇄</span>Clientes DHCP y PPPoE en RADIUS</li>
        <li><span aria-hidden="true">✉</span>Avisos de equipos y cambios de plan</li>
        <li><span aria-hidden="true">☰</span>Bitácora de cortes y reactivaciones</li>
      </ul>
    </div>
    <div class="lema">Uniendo tu mundo</div>
  </section>

  <section class="form">
    <p class="saludo"><?= $e($saludo) ?></p>
    <h1>Entrar al panel</h1>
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
        <div class="caja">
          <span class="ico" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span>
          <input id="u" name="acceso_usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required
                 value="<?= $e($usuario) ?>" <?= $usuario === '' ? 'autofocus' : '' ?>>
        </div>
      </div>
      <div class="campo">
        <label for="c">Contraseña</label>
        <div class="caja clave">
          <span class="ico" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg></span>
          <input id="c" name="acceso_clave" type="password" autocomplete="current-password" required <?= $usuario !== '' ? 'autofocus' : '' ?>
                 aria-describedby="mayus">
          <button type="button" class="ver" id="ver" aria-controls="c" aria-pressed="false">Mostrar</button>
        </div>
        <div class="mayus" id="mayus" aria-live="polite">Tienes activadas las mayúsculas.</div>
      </div>
      <button class="entrar" type="submit" id="entrar">Entrar <span aria-hidden="true">→</span></button>
    </form>
    <p class="pie"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/></svg>
      Acceso solo para personal autorizado.</p>
  </section>
</main>
<script>
(function () {
  var c = document.getElementById('c'), ver = document.getElementById('ver'), may = document.getElementById('mayus'),
      f = document.getElementById('f-acceso'), b = document.getElementById('entrar'), u = document.getElementById('u');
  ver.addEventListener('click', function () {
    var mostrar = c.type === 'password';
    c.type = mostrar ? 'text' : 'password';
    ver.textContent = mostrar ? 'Ocultar' : 'Mostrar';
    ver.setAttribute('aria-pressed', mostrar ? 'true' : 'false');
    c.focus();
  });
  function revisarMayus(e) { if (e.getModifierState) may.style.display = e.getModifierState('CapsLock') ? 'block' : 'none'; }
  c.addEventListener('keyup', revisarMayus);
  c.addEventListener('keydown', revisarMayus);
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
