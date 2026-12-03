<?php
/*
 * Usuarios del inicio de sesión del panel. Solo se usa desde la terminal del servidor:
 *
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php ver
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php crear <usuario> "<Nombre visible>"
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php clave <usuario>
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php desactivar <usuario>
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php activar <usuario>
 *   docker exec -it servidor-aviso php /var/www/html/planes-cliente/usuarios-panel.php borrar <usuario>
 *
 * La contraseña se escribe oculta (no aparece en pantalla ni queda en el historial).
 * Al crear el primer usuario se enciende el inicio de sesión del panel.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const ARCHIVO = '/etc/ubb-panel/usuarios-panel.json';

function leer(): array
{
    if (!is_file(ARCHIVO)) {
        return [];
    }
    $d = json_decode((string) file_get_contents(ARCHIVO), true);
    if (!is_array($d)) {
        fwrite(STDERR, "El archivo de usuarios está dañado: " . ARCHIVO . "\n");
        exit(1);
    }
    return $d;
}

function guardar(array $d): void
{
    $dir = dirname(ARCHIVO);
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        fwrite(STDERR, "No se pudo crear la carpeta $dir\n");
        exit(1);
    }
    ksort($d);
    $tmp = ARCHIVO . '.tmp';
    if (file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false) {
        fwrite(STDERR, "No se pudo guardar el archivo de usuarios.\n");
        exit(1);
    }
    @chmod($tmp, 0640);
    // Que el servidor web pueda leerlo (pero nadie más).
    @chgrp($tmp, 'www-data');
    rename($tmp, ARCHIVO);
}

function preguntarOculto(string $texto): string
{
    fwrite(STDOUT, $texto);
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    if ($tty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $v = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo 2>/dev/null');
    }
    fwrite(STDOUT, "\n");
    return $v;
}

function pedirClave(): string
{
    for ($i = 0; $i < 3; $i++) {
        $a = preguntarOculto('Contraseña nueva (mínimo 10 caracteres): ');
        if (strlen($a) < 10) {
            echo "Muy corta. Usa al menos 10 caracteres (puede ser una frase).\n";
            continue;
        }
        $b = preguntarOculto('Escríbela otra vez: ');
        if (!hash_equals($a, $b)) {
            echo "No coinciden. Intenta de nuevo.\n";
            continue;
        }
        return password_hash($a, PASSWORD_DEFAULT);
    }
    fwrite(STDERR, "No se cambió nada.\n");
    exit(1);
}

function validarUsuario(?string $u): string
{
    $u = strtolower(trim((string) $u));
    if (!preg_match('/^[a-z0-9._-]{3,32}$/', $u)) {
        fwrite(STDERR, "Usuario no válido. Usa de 3 a 32 letras minúsculas, números, punto, guion o guion bajo (ej. grez, oficina1).\n");
        exit(1);
    }
    return $u;
}

$accion = $argv[1] ?? 'ayuda';
$usuarios = leer();

switch ($accion) {
    case 'ver':
        if (!is_file(ARCHIVO)) {
            echo "No hay usuarios. El inicio de sesión está APAGADO (el panel usa el acceso de antes).\n";
            break;
        }
        if ($usuarios === []) {
            echo "Inicio de sesión ENCENDIDO pero sin usuarios: nadie puede entrar. Crea uno con: crear <usuario>\n";
            break;
        }
        echo "Inicio de sesión ENCENDIDO. Usuarios:\n";
        foreach ($usuarios as $u => $r) {
            printf("  %-20s %-28s %s  (creado %s)\n", $u, $r['nombre'] ?? '', empty($r['desactivado']) ? 'activo' : 'DESACTIVADO', $r['creado'] ?? '?');
        }
        break;

    case 'crear':
        $u = validarUsuario($argv[2] ?? null);
        if (isset($usuarios[$u])) {
            fwrite(STDERR, "Ese usuario ya existe. Para cambiarle la contraseña usa: clave $u\n");
            exit(1);
        }
        $nombre = trim((string) ($argv[3] ?? $u));
        $nombre = mb_substr($nombre !== '' ? $nombre : $u, 0, 40);
        $primero = $usuarios === [];
        $usuarios[$u] = ['nombre' => $nombre, 'hash' => pedirClave(), 'creado' => date('Y-m-d H:i')];
        guardar($usuarios);
        echo "Listo: usuario \"$u\" creado.\n";
        if ($primero) {
            echo "Este es el primer usuario: el panel ya pide iniciar sesión.\n";
        }
        break;

    case 'clave':
        $u = validarUsuario($argv[2] ?? null);
        if (!isset($usuarios[$u])) {
            fwrite(STDERR, "No existe el usuario \"$u\".\n");
            exit(1);
        }
        $usuarios[$u]['hash'] = pedirClave();
        guardar($usuarios);
        echo "Listo: contraseña cambiada. Las sesiones abiertas de \"$u\" se cierran solas.\n";
        break;

    case 'desactivar':
    case 'activar':
        $u = validarUsuario($argv[2] ?? null);
        if (!isset($usuarios[$u])) {
            fwrite(STDERR, "No existe el usuario \"$u\".\n");
            exit(1);
        }
        if ($accion === 'desactivar') {
            $usuarios[$u]['desactivado'] = true;
        } else {
            unset($usuarios[$u]['desactivado']);
        }
        guardar($usuarios);
        echo "Listo: \"$u\" " . ($accion === 'desactivar' ? 'ya no puede entrar.' : 'puede entrar de nuevo.') . "\n";
        break;

    case 'borrar':
        $u = validarUsuario($argv[2] ?? null);
        if (!isset($usuarios[$u])) {
            fwrite(STDERR, "No existe el usuario \"$u\".\n");
            exit(1);
        }
        if (count($usuarios) === 1) {
            echo "Es el último usuario: si lo borras, NADIE podrá entrar al panel hasta crear otro.\n";
            echo "Escribe BORRAR para confirmar: ";
            if (trim((string) fgets(STDIN)) !== 'BORRAR') {
                echo "No se borró nada.\n";
                exit(0);
            }
        }
        unset($usuarios[$u]);
        guardar($usuarios);
        echo "Listo: \"$u\" borrado.\n";
        break;

    default:
        echo "Uso: php usuarios-panel.php ver | crear <usuario> \"<Nombre>\" | clave <usuario> | desactivar <usuario> | activar <usuario> | borrar <usuario>\n";
}
