<?php
/*
 * Inicio de sesión del panel (usuario y contraseña propios, en lugar de la ventanita del navegador).
 *
 * Usuarios: /etc/ubb-panel/usuarios-panel.json  (se administran con: php usuarios-panel.php)
 * Mientras ese archivo no exista, el inicio de sesión queda apagado y el panel sigue igual que antes.
 * Si existe pero está vacío o no se puede leer, nadie entra (falla cerrado).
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

/** Encendido en cuanto existe el archivo de usuarios (si queda vacío o no se puede leer, nadie entra). */
function accesoActivo(): bool
{
    return is_file(ACCESO_USUARIOS);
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
    if (!accesoActivo()) {
        return;   // aún no se configuró: sigue el acceso de antes
    }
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
    ?>
<!doctype html>
<html lang="es" data-tema="oscuro">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Entrar | UBB Comunicaciones</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Space+Grotesk:wght@500;600&display=swap" rel="stylesheet">
<script>(function(){var t="oscuro";try{t=localStorage.getItem("ubb-tema")||"oscuro";}catch(e){}document.documentElement.setAttribute("data-tema",t);})();</script>
<style>
:root{--bg:#0E0B16;--surface:#17131F;--surface-2:#1E1929;--line:#2C2539;--ink:#EDE9F6;--muted:#A49DB5;
  --accent:#B9A9EF;--accent-ink:#1B1430;--focus:#D9CFFF;--red:#FCA5A5;--red-bg:rgba(252,165,165,.10);--ok:#86EFAC;--ok-bg:rgba(134,239,172,.10)}
[data-tema="claro"]{--bg:#F5F4FA;--surface:#FFFFFF;--surface-2:#FAF9FD;--line:#E3DEEC;--ink:#292435;--muted:#6E6880;
  --accent:#4B3B68;--accent-ink:#FFFFFF;--focus:#7054C7;--red:#A83F48;--red-bg:#FFF0F1;--ok:#25815D;--ok-bg:#E9F7EF}
*{box-sizing:border-box}
html,body{height:100%}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Inter,"Segoe UI",Arial,sans-serif;-webkit-font-smoothing:antialiased;
  display:grid;place-items:center;padding:24px}
.caja{width:100%;max-width:400px;background:var(--surface);border:1px solid var(--line);border-radius:16px;padding:32px 28px 26px;
  animation:entra .28s ease-out both}
@keyframes entra{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.caja{animation:none}}
.marca{display:flex;align-items:center;gap:12px;margin-bottom:24px}
.mono{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;background:var(--accent);color:var(--accent-ink);
  font:600 14px "Space Grotesk",Inter,sans-serif;letter-spacing:.02em}
.marca b{display:block;font:600 15px "Space Grotesk",Inter,sans-serif;letter-spacing:.02em}
.marca small{color:var(--muted);font-size:12px;text-transform:uppercase;letter-spacing:.08em}
h1{margin:0 0 4px;font:600 22px/1.25 "Space Grotesk",Inter,sans-serif}
.sub{margin:0 0 22px;color:var(--muted);font-size:14px}
label{display:block;font-weight:600;font-size:13px;margin:0 0 6px}
.campo{margin-bottom:16px}
input{width:100%;height:44px;padding:0 12px;border-radius:10px;border:1px solid var(--line);background:var(--surface-2);color:var(--ink);font:inherit}
input:focus-visible,button:focus-visible{outline:2px solid var(--focus);outline-offset:2px}
.clave{position:relative}
.clave input{padding-right:84px}
.ver{position:absolute;right:6px;top:6px;height:32px;padding:0 10px;border:0;border-radius:8px;background:transparent;color:var(--muted);
  font:600 13px Inter,sans-serif;cursor:pointer}
.ver:hover{color:var(--ink)}
.entrar{width:100%;height:46px;margin-top:6px;border:0;border-radius:10px;background:var(--accent);color:var(--accent-ink);
  font:600 15px Inter,sans-serif;cursor:pointer}
.entrar[disabled]{opacity:.6;cursor:wait}
.msg{display:flex;gap:8px;align-items:flex-start;padding:10px 12px;border-radius:10px;font-size:14px;margin:0 0 18px}
.msg.mal{background:var(--red-bg);color:var(--red)}
.msg.bien{background:var(--ok-bg);color:var(--ok)}
.mayus{display:none;margin-top:6px;color:var(--red);font-size:13px}
.pie{margin:20px 0 0;color:var(--muted);font-size:12.5px;text-align:center}
</style>
</head>
<body>
<main class="caja">
  <div class="marca"><div class="mono" aria-hidden="true">UBB</div><div><b>UBB COMUNICACIONES</b><small>Gestión de red</small></div></div>
  <h1>Entrar al panel</h1>
  <p class="sub">Usa el usuario y la contraseña que te dieron.</p>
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
      <div class="clave">
        <input id="c" name="acceso_clave" type="password" autocomplete="current-password" required <?= $usuario !== '' ? 'autofocus' : '' ?>
               aria-describedby="mayus">
        <button type="button" class="ver" id="ver" aria-controls="c" aria-pressed="false">Mostrar</button>
      </div>
      <div class="mayus" id="mayus" aria-live="polite">Tienes activadas las mayúsculas.</div>
    </div>
    <button class="entrar" type="submit" id="entrar">Entrar</button>
  </form>
  <p class="pie">¿Olvidaste tu contraseña? Pídele al administrador del panel que te la cambie.</p>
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
