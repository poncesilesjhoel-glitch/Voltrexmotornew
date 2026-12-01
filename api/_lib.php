<?php
/* =====================================================================
   Funciones comunes del backend. No se accede directamente.
   - Almacenamiento: PostgreSQL (DATABASE_URL) o archivos en api/datos/
   - Ajustes editables desde el panel: negocio, reglas, catálogo, pagos
   - Sesión del panel admin (token firmado)
   - Clientes de las APIs de pago: Banco Económico, BNB, Binance Pay y dLocal Go
   ===================================================================== */
declare(strict_types=1);

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_lib.php') { http_response_code(403); exit; }

$CONFIG = require __DIR__ . (is_file(__DIR__ . '/config.php') ? '/config.php' : '/config.example.php');
date_default_timezone_set($CONFIG['zona_horaria'] ?: 'America/La_Paz');

if (!defined('SIN_JSON')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
}
header('X-Content-Type-Options: nosniff');

const DIR_DATOS = __DIR__ . '/datos';

/* ---------------------------------------------------------------------
   Utilidades
   --------------------------------------------------------------------- */
function responder(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function entrada(): array {
    static $datos = null;
    if ($datos === null) {
        $datos = json_decode(file_get_contents('php://input') ?: '[]', true);
        if (!is_array($datos)) $datos = [];
    }
    return $datos;
}

function texto($v, int $max = 200): string {
    $v = is_scalar($v) ? trim((string)$v) : '';
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
    return mb_substr($v, 0, $max);
}

function textoLargo($v, int $max = 2000): string {
    $v = is_scalar($v) ? trim((string)$v) : '';
    $v = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $v) ?? '';
    return mb_substr($v, 0, $max);
}

function numero($v, float $min = 0, float $max = 1e9): float {
    $n = is_numeric($v) ? (float)$v : 0.0;
    return round(max($min, min($max, $n)), 2);
}

function urlBase(): string {
    global $CONFIG;
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $b = $CONFIG['sitio_url'] ?: (($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return rtrim($b, '/');
}

function codigoNuevo(string $prefijo, array $existentes): string {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $c = $prefijo;
        for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    } while (in_array($c, $existentes, true));
    return $c;
}

/* ---------------------------------------------------------------------
   Base de datos (opcional)
   --------------------------------------------------------------------- */
function bd(): ?PDO {
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $url = getenv('DATABASE_URL') ?: '';
    if ($url === '') return $pdo = null;
    $u = parse_url($url);
    parse_str($u['query'] ?? '', $q);
    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $u['host'], $u['port'] ?? 5432,
        ltrim($u['path'] ?? '', '/'), $q['sslmode'] ?? 'prefer');
    try {
        $pdo = new PDO($dsn, urldecode($u['user'] ?? ''), urldecode($u['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['torke_reservas', 'torke_pedidos', 'torke_clientes'] as $t) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS $t (
                id BIGSERIAL, codigo TEXT PRIMARY KEY, datos JSONB NOT NULL,
                creada TIMESTAMPTZ NOT NULL DEFAULT now(), actualizada TIMESTAMPTZ NOT NULL DEFAULT now())");
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS torke_ajustes (clave TEXT PRIMARY KEY, valor JSONB NOT NULL, actualizada TIMESTAMPTZ NOT NULL DEFAULT now())');
        $pdo->exec('CREATE TABLE IF NOT EXISTS torke_imagenes (id TEXT PRIMARY KEY, tipo TEXT NOT NULL, datos BYTEA NOT NULL, creada TIMESTAMPTZ NOT NULL DEFAULT now())');
    } catch (Throwable $e) {
        error_log('BD: ' . $e->getMessage());
        responder(['ok' => false, 'error' => 'No se pudo conectar con la base de datos.'], 500);
    }
    return $pdo;
}

function asegurarDirDatos(): void {
    if (!is_dir(DIR_DATOS)) mkdir(DIR_DATOS, 0750, true);
}

/* ---------------------------------------------------------------------
   Colecciones: reservas y pedidos
   --------------------------------------------------------------------- */
function conColeccion(string $nombre, callable $fn, bool $escribir = false) {
    if (!in_array($nombre, ['reservas', 'pedidos', 'clientes'], true)) throw new InvalidArgumentException($nombre);
    $tabla = 'torke_' . $nombre;
    $pdo = bd();
    if ($pdo) {
        try {
            $pdo->beginTransaction();
            if ($escribir) $pdo->query('SELECT pg_advisory_xact_lock(' . (['reservas' => 7421001, 'pedidos' => 7421002, 'clientes' => 7421003][$nombre]) . ')');
            $lista = [];
            foreach ($pdo->query("SELECT datos FROM $tabla ORDER BY id") as $f) $lista[] = json_decode($f['datos'], true);
            $antes = array_column($lista, 'codigo');
            $resultado = $fn($lista);
            if ($escribir) {
                $ins = $pdo->prepare("INSERT INTO $tabla (codigo, datos) VALUES (?, ?::jsonb)
                    ON CONFLICT (codigo) DO UPDATE SET datos = EXCLUDED.datos, actualizada = now()
                    WHERE $tabla.datos IS DISTINCT FROM EXCLUDED.datos");
                foreach ($lista as $r) $ins->execute([$r['codigo'], json_encode($r, JSON_UNESCAPED_UNICODE)]);
                $borrar = array_diff($antes, array_column($lista, 'codigo'));
                if ($borrar) {
                    $del = $pdo->prepare("DELETE FROM $tabla WHERE codigo = ?");
                    foreach ($borrar as $c) $del->execute([$c]);
                }
            }
            $pdo->commit();
            return $resultado;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('BD: ' . $e->getMessage());
            responder(['ok' => false, 'error' => 'Error en la base de datos.'], 500);
        }
    }

    asegurarDirDatos();
    $fp = fopen(DIR_DATOS . '/' . $nombre . '.json', 'c+');
    if (!$fp) responder(['ok' => false, 'error' => 'No se puede escribir en api/datos/. Revisa los permisos.'], 500);
    flock($fp, $escribir ? LOCK_EX : LOCK_SH);
    $lista = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
    $resultado = $fn($lista);
    if ($escribir) {
        ftruncate($fp, 0); rewind($fp);
        fwrite($fp, json_encode($lista, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fp);
    }
    flock($fp, LOCK_UN); fclose($fp);
    return $resultado;
}

function conReservas(callable $fn, bool $escribir = false) { return conColeccion('reservas', $fn, $escribir); }
function conPedidos(callable $fn, bool $escribir = false) { return conColeccion('pedidos', $fn, $escribir); }

/** Busca un registro por código; $cambiar lo modifica (devuelve false para no guardar). */
function actualizarRegistro(string $coleccion, string $codigo, callable $cambiar) {
    return conColeccion($coleccion, function (array &$l) use ($codigo, $cambiar) {
        foreach ($l as &$x) {
            if ($x['codigo'] !== $codigo) continue;
            $copia = $x;
            $r = $cambiar($copia);
            if ($r === false) return false;
            if (is_string($r)) return $r;
            $copia['actualizada'] = date('c');
            $x = $copia;
            return $x;
        }
        return null;
    }, true);
}

function buscarRegistro(string $coleccion, string $codigo): ?array {
    return conColeccion($coleccion, function (array $l) use ($codigo) {
        foreach ($l as $x) if ($x['codigo'] === $codigo) return $x;
        return null;
    });
}

/* ---------------------------------------------------------------------
   Ajustes (editables desde el panel)
   --------------------------------------------------------------------- */
$GLOBALS['_ajustes'] = [];

function ajuste(string $clave, $defecto = null) {
    if (array_key_exists($clave, $GLOBALS['_ajustes'])) return $GLOBALS['_ajustes'][$clave] ?? $defecto;
    $pdo = bd();
    $valor = null;
    if ($pdo) {
        $st = $pdo->prepare('SELECT valor FROM torke_ajustes WHERE clave = ?');
        $st->execute([$clave]);
        $v = $st->fetchColumn();
        if ($v !== false) $valor = json_decode($v, true);
    } else {
        $f = DIR_DATOS . '/ajustes.json';
        if (is_file($f)) $valor = (json_decode((string)file_get_contents($f), true) ?: [])[$clave] ?? null;
    }
    $GLOBALS['_ajustes'][$clave] = $valor;
    return $valor ?? $defecto;
}

function guardarAjuste(string $clave, $valor): void {
    $GLOBALS['_ajustes'][$clave] = $valor;
    $pdo = bd();
    if ($pdo) {
        $st = $pdo->prepare('INSERT INTO torke_ajustes (clave, valor) VALUES (?, ?::jsonb)
            ON CONFLICT (clave) DO UPDATE SET valor = EXCLUDED.valor, actualizada = now()');
        $st->execute([$clave, json_encode($valor, JSON_UNESCAPED_UNICODE)]);
        return;
    }
    asegurarDirDatos();
    $fp = fopen(DIR_DATOS . '/ajustes.json', 'c+');
    if (!$fp) responder(['ok' => false, 'error' => 'No se puede escribir en api/datos/.'], 500);
    flock($fp, LOCK_EX);
    $todo = json_decode(stream_get_contents($fp) ?: '{}', true) ?: [];
    $todo[$clave] = $valor;
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($todo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    flock($fp, LOCK_UN); fclose($fp);
}

function archivoJson(string $nombre): array {
    $d = json_decode((string)@file_get_contents(dirname(__DIR__) . '/datos-iniciales/' . $nombre), true);
    if (!is_array($d)) return [];
    unset($d['_instrucciones']);
    return $d;
}

/** Reglas de agenda y servicios (panel › Servicios y agenda, o reservas.json). */
function reglas(): array {
    $r = ajuste('reglas') ?: archivoJson('reservas.json');
    if (!$r || empty($r['servicios'])) responder(['ok' => false, 'error' => 'No hay servicios configurados.'], 500);
    return $r;
}

/** Catálogo de la tienda (panel › Catálogo, o productos.json). */
function catalogo(): array {
    $c = ajuste('catalogo') ?: archivoJson('productos.json');
    return ['categorias' => (object)($c['categorias'] ?? []), 'productos' => array_values($c['productos'] ?? [])];
}

/** Datos del negocio (panel › Negocio). Los vacíos no se envían y el sitio usa los de config.js. */
function negocioGuardado(): array {
    return array_filter((array)ajuste('negocio', []), fn($v) => $v !== '' && $v !== null);
}

function negocio(): array {
    global $CONFIG;
    $base = ['nombre' => $CONFIG['negocio_nombre'] ?: 'VOLTREX MOTORS', 'titular' => '', 'nit' => '', 'pais' => '', 'ciudad' => '',
        'direccion' => '', 'correo' => '', 'whatsapp' => '', 'horarioTexto' => ''];
    return array_merge($base, negocioGuardado());
}

function correoTaller(): string {
    global $CONFIG;
    return negocio()['correo'] ?: (string)$CONFIG['correo_taller'];
}

function servicio(string $id): ?array {
    foreach (reglas()['servicios'] as $s) if ($s['id'] === $id) return $s;
    return null;
}

/** Configuración de pagos. Las variables de entorno sirven de respaldo. */
function pagosConfig(): array {
    global $CONFIG;
    $p = (array)ajuste('pagos', []);
    $bnb = array_merge(['activo' => false, 'entorno' => 'prueba', 'accountId' => '', 'authorizationId' => '',
        'cuentaDestino' => '1', 'urlBase' => '', 'vigenciaHoras' => 24], (array)($p['bnb'] ?? []));
    $be = array_merge(['activo' => false, 'url' => '', 'usuario' => '', 'clave' => '', 'llaveAes' => '', 'cuenta' => ''], (array)($p['baneco'] ?? []));
    $bn = array_merge(['activo' => false, 'apiKey' => '', 'secretKey' => '', 'tasa' => 0, 'tasaFecha' => ''], (array)($p['binance'] ?? []));
    $dl = array_merge(['activo' => false, 'apiKey' => '', 'secretKey' => '', 'sandbox' => true, 'moneda' => 'BOB',
        'tasa' => 6.96, 'pais' => 'BO'], (array)($p['dlocal'] ?? []));
    if ($dl['apiKey'] === '' && !empty($CONFIG['dlocal_api_key'])) {
        $dl['apiKey'] = $CONFIG['dlocal_api_key']; $dl['secretKey'] = $CONFIG['dlocal_secret_key'];
        $dl['sandbox'] = (bool)$CONFIG['dlocal_sandbox']; $dl['activo'] = true;
    }
    $qf = array_merge(['activo' => false, 'imagen' => '', 'titular' => '', 'banco' => ''], (array)($p['qrFijo'] ?? []));
    return ['baneco' => $be, 'binance' => $bn, 'bnb' => $bnb, 'dlocal' => $dl, 'qrFijo' => $qf];
}

/** Métodos de pago disponibles para el público. */
function metodosPago(): array {
    $p = pagosConfig();
    $m = [];
    if (proveedorQr() !== '') $m[] = 'qr';
    if ($p['binance']['activo'] && binanceLista($p['binance'])) $m[] = 'binance';
    if ($p['dlocal']['activo'] && $p['dlocal']['apiKey'] && $p['dlocal']['secretKey']) $m[] = 'tarjeta';
    if ($p['qrFijo']['activo'] && $p['qrFijo']['imagen']) $m[] = 'qrfijo';
    return $m;
}

/* ---------------------------------------------------------------------
   Imágenes subidas desde el panel
   --------------------------------------------------------------------- */
function guardarImagen(string $dataUrl): string {
    if (!preg_match('#^data:(image/(webp|jpeg|png));base64,(.+)$#s', $dataUrl, $m)) responder(['ok' => false, 'error' => 'Formato de imagen no válido (usa JPG, PNG o WebP).'], 422);
    $bin = base64_decode($m[3], true);
    if ($bin === false || strlen($bin) > 2500000) responder(['ok' => false, 'error' => 'La imagen es demasiado grande (máx. 2,5 MB).'], 422);
    if (function_exists('getimagesizefromstring') && !@getimagesizefromstring($bin)) responder(['ok' => false, 'error' => 'El archivo no es una imagen válida.'], 422);
    $id = bin2hex(random_bytes(10)) . '.' . ($m[2] === 'jpeg' ? 'jpg' : $m[2]);
    $pdo = bd();
    if ($pdo) {
        $st = $pdo->prepare('INSERT INTO torke_imagenes (id, tipo, datos) VALUES (?, ?, ?)');
        $st->bindValue(1, $id); $st->bindValue(2, $m[1]); $st->bindValue(3, $bin, PDO::PARAM_LOB);
        $st->execute();
    } else {
        asegurarDirDatos();
        if (!is_dir(DIR_DATOS . '/img')) mkdir(DIR_DATOS . '/img', 0750, true);
        file_put_contents(DIR_DATOS . '/img/' . $id, $bin);
    }
    return 'api/imagen.php?id=' . $id;
}

/* ---------------------------------------------------------------------
   Sesión del panel admin
   Usuario y contraseña se guardan con hash (password_hash). Se entra
   con las credenciales iniciales (ADMIN_USUARIO / ADMIN_CLAVE o
   config.php), que crean la cuenta y también permiten recuperarla.
   --------------------------------------------------------------------- */
function cuentaAdmin(): array {
    $c = (array)ajuste('admin', []);
    if (empty($c['secreto'])) {
        $c['secreto'] = bin2hex(random_bytes(32));
        guardarAjuste('admin', $c);
    }
    return $c;
}

function firmar(array $datos): string {
    $c = cuentaAdmin();
    $cuerpo = rtrim(strtr(base64_encode(json_encode($datos)), '+/', '-_'), '=');
    return $cuerpo . '.' . hash_hmac('sha256', $cuerpo, $c['secreto'] . ($c['hash'] ?? ''));
}

function sesionDesdeToken(string $t): ?array {
    if (strpos($t, '.') === false) return null;
    [$cuerpo, $firma] = explode('.', $t, 2);
    $c = cuentaAdmin();
    if (!hash_equals(hash_hmac('sha256', $cuerpo, $c['secreto'] . ($c['hash'] ?? '')), $firma)) return null;
    $d = json_decode((string)base64_decode(strtr($cuerpo, '-_', '+/')), true);
    if (!is_array($d) || ($d['exp'] ?? 0) < time()) return null;
    return $d;
}

/* ---------------------------------------------------------------------
   Cuentas de clientes (compradores)
   Token propio, firmado con un secreto distinto al del panel admin:
   un token de cliente nunca sirve para entrar al panel.
   --------------------------------------------------------------------- */
function secretoClientes(): string {
    $s = (string)ajuste('secretoClientes', '');
    if ($s === '') { $s = bin2hex(random_bytes(32)); guardarAjuste('secretoClientes', $s); }
    return $s;
}

function tokenCliente(array $c): string {
    $cuerpo = rtrim(strtr(base64_encode(json_encode(['k' => $c['codigo'], 'v' => substr(hash('sha256', (string)$c['hash']), 0, 12), 'exp' => time() + 30 * 86400])), '+/', '-_'), '=');
    return $cuerpo . '.' . hash_hmac('sha256', 'cliente|' . $cuerpo, secretoClientes());
}

/** Cliente con sesión iniciada (cabecera X-Cliente) o null. */
function clienteActual(): ?array {
    $t = (string)($_SERVER['HTTP_X_CLIENTE'] ?? '');
    if ($t === '' || strpos($t, '.') === false) return null;
    [$cuerpo, $firma] = explode('.', $t, 2);
    if (!hash_equals(hash_hmac('sha256', 'cliente|' . $cuerpo, secretoClientes()), $firma)) return null;
    $d = json_decode((string)base64_decode(strtr($cuerpo, '-_', '+/')), true);
    if (!is_array($d) || ($d['exp'] ?? 0) < time()) return null;
    $c = buscarRegistro('clientes', (string)$d['k']);
    if (!$c || empty($c['activo']) || substr(hash('sha256', (string)$c['hash']), 0, 12) !== ($d['v'] ?? '')) return null;
    return $c;
}

function clientePublico(array $c): array {
    return ['codigo' => $c['codigo'], 'nombre' => $c['nombre'], 'correo' => $c['correo'], 'telefono' => $c['telefono'],
        'direccion' => $c['direccion'] ?? '', 'creada' => $c['creada'] ?? ''];
}

function verificarSesion(array $in = []): array {
    $t = (string)($_SERVER['HTTP_X_TOKEN'] ?? ($in['token'] ?? ''));
    $s = $t !== '' ? sesionDesdeToken($t) : null;
    if (!$s) responder(['ok' => false, 'error' => 'Tu sesión expiró. Vuelve a ingresar.', 'sesion' => false], 401);
    return $s;
}

/* ---------------------------------------------------------------------
   Formato y correos
   --------------------------------------------------------------------- */
function dinero(float $v): string {
    return 'Bs ' . number_format($v, 2, ',', '.');
}

function enviarCorreo(string $para, string $asunto, string $html, string $responderA = ''): bool {
    global $CONFIG;
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) return false;
    $N = negocio();
    $de = $CONFIG['correo_remitente'] ?: (correoTaller() ?: 'no-responder@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $nombre = '=?UTF-8?B?' . base64_encode($N['nombre']) . '?=';
    $cab = ['MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8', "From: $nombre <$de>"];
    if ($responderA && filter_var($responderA, FILTER_VALIDATE_EMAIL)) $cab[] = "Reply-To: $responderA";
    $cuerpo = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;color:#1d1a2b">'
        . '<div style="background:#2a1b4d;color:#fff;padding:18px 22px;border-radius:12px 12px 0 0;font-size:20px;font-weight:bold">'
        . htmlspecialchars($N['nombre']) . '</div><div style="border:1px solid #e4e0ef;border-top:0;padding:22px;border-radius:0 0 12px 12px">'
        . $html . '</div></div>';
    return @mail($para, '=?UTF-8?B?' . base64_encode($asunto) . '?=', $cuerpo, implode("\r\n", $cab));
}

function tablaHtml(array $filas): string {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $t = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    foreach ($filas as $k => $v) {
        if ($v === '' || $v === ' ()') continue;
        $t .= '<tr><td style="padding:7px 0;color:#5b5670;border-bottom:1px dashed #e4e0ef">' . $h($k) . '</td><td style="padding:7px 0;text-align:right;font-weight:bold;border-bottom:1px dashed #e4e0ef">' . $h($v) . '</td></tr>';
    }
    return $t . '</table>';
}

function tablaReserva(array $r, bool $comprobante = false): string {
    $identificador = $comprobante ? ['Placa' => $r['vehiculo']['placa']] : ['Código' => $r['codigo']];
    return tablaHtml($identificador + [
        'Servicio' => $r['servicioNombre'], 'Fecha' => $r['fecha'], 'Hora' => $r['hora'],
        'Cliente' => $r['cliente']['nombre'], 'Teléfono' => $r['cliente']['telefono'], 'Correo' => $r['cliente']['correo'],
        'Vehículo' => $r['vehiculo']['marca'] . ' ' . $r['vehiculo']['modelo'] . ' ' . $r['vehiculo']['anio'] . ' · ' . $r['vehiculo']['placa'],
        'Síntomas' => implode(', ', $r['sintomas']) . ($r['otroSintoma'] ? ' (' . $r['otroSintoma'] . ')' : ''),
        'Costo de la revisión' => dinero($r['precio']),
        ($comprobante ? 'Adelanto pagado' : 'Adelanto (' . $r['porcentaje'] . '%)') => dinero($r['adelanto']),
        'Saldo en el taller' => dinero($r['precio'] - $r['adelanto']),
    ]);
}

function tablaPedido(array $p): string {
    $f = ['Pedido' => $p['codigo']];
    foreach ($p['items'] as $i) $f[$i['cantidad'] . ' × ' . $i['nombre']] = dinero($i['precio'] * $i['cantidad']);
    $f['Total'] = dinero($p['total']);
    $f['Entrega'] = $p['entrega'] === 'envio' ? 'Envío a: ' . $p['direccion'] : 'Retiro en el taller';
    $f['Cliente'] = $p['cliente']['nombre'] . ' · ' . $p['cliente']['telefono'];
    return tablaHtml($f);
}

function publica(array $r): array {
    $vence = reservaSinPago($r) ? vencimientoReserva($r) : null;
    return [
        'codigo' => $r['codigo'], 'servicioNombre' => $r['servicioNombre'], 'fecha' => $r['fecha'], 'hora' => $r['hora'],
        'precio' => $r['precio'], 'adelanto' => $r['adelanto'], 'porcentaje' => $r['porcentaje'],
        'estado' => $r['estado'], 'pagado' => $r['pagado'], 'pagoReportado' => $r['pagoReportado'] ?? false,
        'sintomas' => $r['sintomas'], 'otroSintoma' => $r['otroSintoma'],
        'cliente' => ['nombre' => $r['cliente']['nombre'], 'correo' => $r['cliente']['correo'], 'telefono' => ''],
        'vehiculo' => $r['vehiculo'],
        'segundos' => $vence === null ? null : max(0, $vence - time()),
        'pago' => $r['pagado'] ? ($r['pago'] ?? null) : null,
    ];
}

function pedidoPublico(array $p): array {
    return [
        'codigo' => $p['codigo'], 'items' => $p['items'], 'total' => $p['total'], 'entrega' => $p['entrega'],
        'estado' => $p['estado'], 'pagado' => $p['pagado'], 'pagoReportado' => $p['pagoReportado'] ?? false,
        'cliente' => ['nombre' => $p['cliente']['nombre']],
        'pago' => $p['pagado'] ? ($p['pago'] ?? null) : null,
    ];
}

/* ---------------------------------------------------------------------
   Turnos: la reserva se genera solo cuando se paga.
   Mientras el cliente paga existe un registro "en_pago": aparta el turno
   unos minutos, pero no es una reserva (no sale en el panel ni en la
   cuenta del cliente, y no envía correos).
   --------------------------------------------------------------------- */
const SEGUNDOS_RETENCION = 900;

function reservaSinPago(array $r): bool {
    return in_array($r['estado'], ['en_pago', 'pendiente'], true)
        && empty($r['pagado']) && empty($r['pagoReportado']) && empty($r['pago']);
}

function vencimientoReserva(array $r): ?int {
    $creada = strtotime($r['creada'] ?? '');
    $limite = $creada === false ? null : $creada + SEGUNDOS_RETENCION;
    if (!isset($r['venceEn'])) return $limite ?? ($r['estado'] === 'en_pago' ? 0 : null);
    return min($limite ?? PHP_INT_MAX, (int)$r['venceEn']);
}

function reservaVencida(array $r, int $ahora): bool {
    if (!reservaSinPago($r)) return false;
    $limite = vencimientoReserva($r);
    return $limite !== null && $limite <= $ahora;
}

function reservaTieneCobroEmitido(array $r): bool {
    return !empty($r['qrIds']) || !empty($r['pagoId']);
}

function ocupaTurno(array $r): bool {
    if (in_array($r['estado'], ['cancelada', 'por_reprogramar'], true)) return false;
    return !reservaVencida($r, time());
}

function turnoTomado(array $lista, array $r): bool {
    foreach ($lista as $y) {
        if ($y['codigo'] !== $r['codigo'] && $y['fecha'] === $r['fecha'] && $y['hora'] === $r['hora'] && ocupaTurno($y)) return true;
    }
    return false;
}

/** Estado que toma un registro "en_pago" al pagarse. Si el turno se ocupó o ya pasó, hay que reprogramar. */
function estadoAlPagar(array $lista, array $r, string $estado): string {
    $pasado = strtotime($r['fecha'] . ' ' . $r['hora']) < time();
    return $pasado || turnoTomado($lista, $r) ? 'por_reprogramar' : $estado;
}

function listaReservas(): array {
    depurarReservasVencidas();
    $ahora = time();
    return conReservas(function (array $l) use ($ahora) {
        $visibles = [];
        foreach ($l as $r) {
            if ($r['estado'] === 'en_pago' || reservaVencida($r, $ahora)) continue;
            if (reservaSinPago($r)) $r['venceEn'] = vencimientoReserva($r);
            $visibles[] = $r;
        }
        return $visibles;
    });
}

/** Retira los intentos vencidos sin referencia de cobro que pueda llegar del proveedor. */
function depurarReservasVencidas(): void {
    $ahora = time();
    $borrable = fn(array $r) => reservaVencida($r, $ahora) && !reservaTieneCobroEmitido($r);
    if (!conReservas(fn(array $l) => array_filter($l, $borrable))) return;
    conReservas(function (array &$l) use ($borrable) {
        // Se comprueba de nuevo con bloqueo por si el cliente pagó mientras tanto.
        $l = array_values(array_filter($l, fn(array $r) => !$borrable($r)));
    }, true);
}

/** Revisa los cobros ya emitidos (QR u órdenes de Binance): null si alguno se pagó; si no, los que se pudieron anular. */
function cerrarQrs(string $tipo, string $codigo, array $ids, float $monto): ?array {
    $anulados = [];
    foreach (array_reverse($ids) as $id) {
        $id = (string)$id;
        if (confirmarQr($tipo, $codigo, $id, $monto)) return null;
        if (!cobroAnulable($id)) continue;
        if (anularCobro($id)) $anulados[] = $id;
        elseif (confirmarQr($tipo, $codigo, $id, $monto)) return null;
    }
    return $anulados;
}

/** Libera el turno de un pago sin terminar. Devuelve true si resulta que ya estaba pagado. */
function liberarTurno(string $codigo): bool {
    $x = buscarRegistro('reservas', $codigo);
    if (!$x || !empty($x['pagado'])) return $x !== null;
    if (!reservaSinPago($x)) return false;
    $anulados = cerrarQrs('reserva', $codigo, $x['qrIds'] ?? [], (float)$x['adelanto']);
    if ($anulados === null) return true;
    return conReservas(function (array &$l) use ($codigo, $anulados) {
        foreach ($l as $i => $r) {
            if ($r['codigo'] !== $codigo) continue;
            if (!empty($r['pagado'])) return true;
            if (!reservaSinPago($r)) return false;
            $r['venceEn'] = 0;
            $r['qrIds'] = array_values(array_diff($r['qrIds'] ?? [], $anulados));
            if (reservaTieneCobroEmitido($r)) {
                $r['actualizada'] = date('c');
                $l[$i] = $r;
            } else {
                array_splice($l, $i, 1);
            }
            return false;
        }
        return false;
    }, true);
}

function tablaRecibo(string $tipo, array $r): string {
    $n = negocio();
    $p = $r['pago'];
    return '<h3 style="margin:18px 0 6px">Recibo de pago N.º ' . htmlspecialchars($r['codigo']) . '</h3>' . tablaHtml([
        'Emitido por' => $n['nombre'], 'Titular' => $n['titular'], 'NIT' => $n['nit'],
        'Dirección' => implode(', ', array_filter([$n['direccion'], $n['ciudad'], $n['pais']])),
        'Monto pagado' => dinero((float)$p['monto']),
        'Pagado en Binance' => isset($p['cripto']) ? number_format((float)$p['cripto']['monto'], 2, ',', '.') . ' USDT (1 USDT = ' . dinero((float)$p['cripto']['tasa']) . ')' : '',
        'Fecha y hora del pago' => (new DateTime($p['fecha']))->setTimezone(new DateTimeZone('America/La_Paz'))->format('d/m/Y H:i:s'),
        'Medio de pago' => $p['metodo'], 'Referencia' => $p['referencia'],
    ]) . '<p style="font-size:12px;color:#5b5670">Este recibo confirma tu pago y no reemplaza a la factura fiscal. Si necesitas factura, solicítala en el taller.</p>'
       . '<p><a href="' . htmlspecialchars(urlBase() . ($tipo === 'pedido' ? '/pedido.html' : '/reservar.html') . '?codigo=' . $r['codigo']) . '">Ver o imprimir mi recibo</a></p>';
}

/** Marca como pagado una reserva o pedido y avisa por correo. $fecha es la hora que informa el banco. */
function marcarPagado(string $tipo, string $codigo, string $metodo, string $referencia, float $montoBs, string $fecha = '', array $extra = []): ?array {
    $col = $tipo === 'pedido' ? 'pedidos' : 'reservas';
    $r = conColeccion($col, function (array &$l) use ($tipo, $codigo, $metodo, $referencia, $montoBs, $fecha, $extra) {
        foreach ($l as $i => $x) {
            if ($x['codigo'] !== $codigo) continue;
            if ($x['pagado']) return null;
            $esperado = $tipo === 'pedido' ? (float)$x['total'] : (float)$x['adelanto'];
            if ($montoBs + 0.01 < $esperado) return null;
            $eraRetencion = $tipo === 'reserva' && reservaSinPago($x);
            $x['pagado'] = true;
            $x['pago'] = ['metodo' => $metodo, 'referencia' => $referencia, 'monto' => $montoBs, 'fecha' => $fecha ?: date('c')] + $extra;
            if ($eraRetencion || ($tipo === 'reserva' && $x['estado'] === 'en_pago')) $x['estado'] = estadoAlPagar($l, $x, 'confirmada');
            if ($tipo === 'reserva' && $x['estado'] === 'pendiente') $x['estado'] = 'confirmada';
            if ($tipo === 'pedido' && $x['estado'] === 'pendiente') $x['estado'] = 'pagado';
            $x['actualizada'] = date('c');
            $l[$i] = $x;
            return $x;
        }
        return null;
    }, true);
    if (!is_array($r)) return null;
    $taller = correoTaller();
    $hola = '<p>Hola ' . htmlspecialchars($r['cliente']['nombre']) . ', ';
    if ($tipo === 'reserva' && $r['estado'] === 'por_reprogramar') {
        enviarCorreo($r['cliente']['correo'], 'Pago recibido – debemos reprogramar tu turno',
            $hola . 'recibimos tu pago, pero llegó cuando tu horario ya no estaba disponible. Te contactaremos para <b>reprogramar tu turno o devolverte el dinero</b>.</p>' . tablaReserva($r, true) . tablaRecibo($tipo, $r), $taller);
        if ($taller) enviarCorreo($taller, 'URGENTE: reprogramar ' . $r['codigo'], '<p>Llegó un pago (' . htmlspecialchars($metodo) . ') de un horario que ya no está disponible. <b>Contacta al cliente para reprogramar o devolver el dinero.</b></p>' . tablaReserva($r));
    } elseif ($tipo === 'reserva') {
        $R = reglas();
        $horas = (int)$R['horasCancelacion'];
        enviarCorreo($r['cliente']['correo'], 'Comprobante de pago – placa ' . $r['vehiculo']['placa'],
            $hola . 'recibimos el pago de tu adelanto. Tu reserva está <b>confirmada</b>.</p>' . tablaReserva($r, true) . tablaRecibo($tipo, $r)
            . '<p style="font-size:13px;color:#5b5670">Política: si cancelas o reprogramas con al menos ' . $horas
            . ' horas de anticipación, te devolvemos el adelanto o reprogramamos sin costo. Con menos de ' . $horas
            . ' horas el adelanto no es reembolsable, pero puedes usarlo una vez para reprogramar dentro de 30 días.</p>', $taller);
        if ($taller) enviarCorreo($taller, 'Nueva reserva pagada – ' . $r['fecha'] . ' ' . $r['hora'], '<p>Pago confirmado (' . htmlspecialchars($metodo) . ').</p>' . tablaReserva($r), $r['cliente']['correo']);
    } else {
        enviarCorreo($r['cliente']['correo'], 'Pago recibido – pedido ' . $r['codigo'],
            $hola . 'recibimos el pago de tu pedido. Te avisaremos cuando esté listo.</p>' . tablaPedido($r) . tablaRecibo($tipo, $r), $taller);
        if ($taller) enviarCorreo($taller, 'Pedido pagado – ' . $r['codigo'], '<p>Pago confirmado (' . htmlspecialchars($metodo) . ').</p>' . tablaPedido($r));
    }
    return $r;
}

/* ---------------------------------------------------------------------
   Peticiones HTTP
   --------------------------------------------------------------------- */
function peticionJson(string $metodo, string $url, ?array $cuerpo, array $cabeceras = [], ?int &$estado = null): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $cabeceras),
    ]);
    // En Windows, PHP suele venir sin certificados raíz: se usan los del sistema.
    if (PHP_OS_FAMILY === 'Windows' && !ini_get('curl.cainfo') && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    if ($cuerpo !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    $resp = curl_exec($ch);
    $estado = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) { error_log("HTTP $metodo $url: $err"); return null; }
    if ($estado >= 400) error_log("HTTP $metodo $url -> $estado: " . mb_substr((string)$resp, 0, 500));
    $d = json_decode((string)$resp, true);
    if (is_array($d)) return $d;
    return ['_texto' => trim((string)$resp)];
}

/* ---------------------------------------------------------------------
   BNB — API QR Simple (Open Banking)
   Credenciales: accountId y authorizationId que entrega el BNB.
   La URL base se puede cambiar en el panel si el banco indica otra.
   --------------------------------------------------------------------- */
function bnbBase(array $b): string {
    if (!empty($b['urlBase'])) return rtrim($b['urlBase'], '/');
    return $b['entorno'] === 'produccion' ? 'https://marketapi.bnb.com.bo' : 'https://test.bnb.com.bo';
}

function bnbToken(array $b, ?string &$error = null): ?string {
    $d = peticionJson('POST', bnbBase($b) . '/ClientAuthentication.API/api/v1/auth/token',
        ['accountId' => $b['accountId'], 'authorizationId' => $b['authorizationId']], [], $estado);
    if (!$d || $estado >= 400) { $error = 'No se pudo autenticar con el BNB (HTTP ' . $estado . ')' . (!empty($d['message']) && is_string($d['message']) ? ': ' . $d['message'] : '.'); return null; }
    if (isset($d['success']) && !$d['success']) { $error = 'El BNB rechazó las credenciales' . (is_string($d['message'] ?? null) ? ': ' . $d['message'] : '.'); return null; }
    $t = $d['message'] ?? ($d['token'] ?? ($d['_texto'] ?? ''));
    $t = is_string($t) ? trim($t, "\" \n") : '';
    if ($t === '') { $error = 'El BNB no devolvió un token.'; return null; }
    return $t;
}

/** Genera un QR de cobro. Devuelve ['id', 'imagen' (base64)] o null. */
function bnbGenerarQr(float $monto, string $glosa, string $referencia, ?string &$error = null): ?array {
    $b = pagosConfig()['bnb'];
    $t = bnbToken($b, $error);
    if (!$t) return null;
    $vence = date('Y-m-d', time() + max(1, (int)$b['vigenciaHoras']) * 3600);
    $d = peticionJson('POST', bnbBase($b) . '/QRSimple.API/api/v1/main/getQRWithImageAsync', [
        'currency' => 'BOB', 'gloss' => mb_substr($glosa, 0, 60), 'amount' => round($monto, 2),
        'singleUse' => true, 'expirationDate' => $vence, 'additionalData' => $referencia,
        'destinationAccountId' => (string)($b['cuentaDestino'] ?: '1'),
    ], ['Authorization: Bearer ' . $t], $estado);
    if (!$d || empty($d['qr'])) { $error = 'El BNB no generó el QR' . (is_string($d['message'] ?? null) && $d['message'] !== '' ? ': ' . $d['message'] : '.'); return null; }
    if (empty($d['id'])) { $error = 'El BNB no devolvió el identificador del QR. Inténtalo de nuevo.'; return null; }
    return ['id' => (string)$d['id'], 'imagen' => (string)$d['qr']];
}

/** Consulta al BNB si un QR ya fue pagado (statusId: 1 sin usar, 2 pagado, 3 vencido, 4 error). */
function bnbQrPagado(string $qrId): bool {
    if ($qrId === '') return false;
    $b = pagosConfig()['bnb'];
    $t = bnbToken($b);
    if (!$t) return false;
    $d = peticionJson('POST', bnbBase($b) . '/QRSimple.API/api/v1/main/getQRStatusAsync',
        ['qrId' => ctype_digit($qrId) ? (int)$qrId : $qrId], ['Authorization: Bearer ' . $t], $estado);
    if (!$d || $estado >= 400 || empty($d['success'])) return false;
    return in_array($d['statusId'] ?? null, [2, '2'], true);
}

/* ---------------------------------------------------------------------
   Banco Económico — API Market, Cobros QR Simple
   El banco entrega: URL, usuario, contraseña y llave AES de 32 caracteres.
   La contraseña y la cuenta viajan cifradas (AES-256-CBC, IV al inicio,
   Base64). Se cifran aquí: el servicio de cifrado del banco recibe la llave
   en la URL y quedaría en registros. Los QR se guardan como "be:<id>".
   --------------------------------------------------------------------- */
function banecoLista(array $b): bool {
    return $b['url'] !== '' && $b['usuario'] !== '' && $b['clave'] !== '' && strlen($b['llaveAes']) === 32 && $b['cuenta'] !== '';
}

function banecoCifrar(string $texto, string $llave): string {
    $iv = random_bytes(16);
    $cifrado = openssl_encrypt($texto, 'aes-256-cbc', $llave, OPENSSL_RAW_DATA, $iv);
    if ($cifrado === false) throw new RuntimeException('No se pudo cifrar el dato para el banco.');
    return base64_encode($iv . $cifrado);
}

/**
 * Sesión con el banco (dura unos 30 minutos y se reutiliza).
 * El banco bloquea al usuario por intentos fallidos y solo lo desbloquea en
 * agencia: si rechaza los datos, no se reintenta hasta que cambien o hasta
 * que se pulse «Probar conexión» ($manual).
 */
function banecoToken(array $b, ?string &$error = null, bool $renovar = false, bool $manual = false): ?string {
    if (!banecoLista($b)) { $error = 'Faltan datos de Banco Económico.'; return null; }
    $huella = hash('sha256', json_encode([$b['url'], $b['usuario'], $b['clave'], $b['llaveAes']]));
    $s = (array)ajuste('banecoSesion', []);
    if (($s['huella'] ?? '') === $huella && !$manual) {
        if (!empty($s['rechazada'])) {
            $error = 'Banco Económico rechazó los datos de acceso. Corrígelos en el panel y pulsa «Probar conexión».';
            return null;
        }
        if (!$renovar && !empty($s['token']) && (int)($s['vence'] ?? 0) > time()) return (string)$s['token'];
    }
    $d = peticionJson('POST', $b['url'] . '/api/authentication/authenticate',
        ['userName' => $b['usuario'], 'password' => banecoCifrar($b['clave'], $b['llaveAes'])], [], $estado);
    if ($d === null || in_array($estado, [404, 429, 502, 503, 504], true)) {
        $error = $estado === 404 ? 'La URL no es correcta: Banco Económico respondió 404.'
            : 'No se pudo conectar con Banco Económico' . ($estado ? ' (HTTP ' . $estado . ')' : '') . '. Revisa la URL o inténtalo más tarde.';
        return null;
    }
    if ($estado === 200 && !isset($d['responseCode'])) {
        $error = 'La URL respondió, pero no parece la API de Banco Económico. Revísala.';
        return null;
    }
    if ($estado !== 200 || (int)$d['responseCode'] !== 0 || !is_string($d['token'] ?? null) || $d['token'] === '') {
        guardarAjuste('banecoSesion', ['huella' => $huella, 'rechazada' => true]);
        $error = 'Banco Económico rechazó el acceso (HTTP ' . $estado . ', código ' . (int)($d['responseCode'] ?? 0)
            . '). Revisa usuario, contraseña y llave antes de volver a probar: varios intentos fallidos pueden bloquear tu usuario.';
        return null;
    }
    $partes = explode('.', $d['token']);
    $jwt = json_decode((string)base64_decode(strtr($partes[1] ?? '', '-_', '+/')), true);
    $vence = is_array($jwt) && is_numeric($jwt['exp'] ?? null) ? (int)$jwt['exp'] : time() + 1800;
    guardarAjuste('banecoSesion', ['huella' => $huella, 'token' => $d['token'], 'vence' => $vence - 60]);
    return $d['token'];
}

/** Petición con sesión. Devuelve la respuesta solo si el banco la aceptó (responseCode 0). */
function banecoPeticion(string $metodo, string $ruta, ?array $cuerpo = null, ?string &$error = null): ?array {
    $b = pagosConfig()['baneco'];
    $t = banecoToken($b, $error);
    if (!$t) return null;
    $d = peticionJson($metodo, $b['url'] . $ruta, $cuerpo, ['Authorization: Bearer ' . $t], $estado);
    if ($estado === 401) { // La sesión venció: se renueva una sola vez.
        $t = banecoToken($b, $error, true);
        if (!$t) return null;
        $d = peticionJson($metodo, $b['url'] . $ruta, $cuerpo, ['Authorization: Bearer ' . $t], $estado);
    }
    if ($d && $estado === 200 && isset($d['responseCode']) && (int)$d['responseCode'] === 0) return $d;
    $error = 'Banco Económico no aceptó la operación (HTTP ' . (int)$estado . ', código ' . (int)($d['responseCode'] ?? 0) . ').';
    return null;
}

function banecoGenerarQr(float $monto, string $glosa, string $referencia, ?string &$error = null): ?array {
    $b = pagosConfig()['baneco'];
    if (!banecoLista($b)) { $error = 'Faltan datos de Banco Económico.'; return null; }
    $d = banecoPeticion('POST', '/api/qrsimple/generateQR', [
        'transactionId' => substr($referencia, 0, 20) . '-' . bin2hex(random_bytes(4)),
        'accountCredit' => banecoCifrar($b['cuenta'], $b['llaveAes']),
        'currency' => 'BOB', 'amount' => round($monto, 2), 'description' => mb_substr($glosa, 0, 100),
        'dueDate' => date('Y-m-d', time() + 86400), 'singleUse' => true, 'modifyAmount' => false,
    ], $error);
    if (!$d) return null;
    if (empty($d['qrId']) || empty($d['qrImage'])) { $error = 'Banco Económico no devolvió el QR completo.'; return null; }
    return ['id' => 'be:' . $d['qrId'], 'imagen' => (string)$d['qrImage']];
}

/** Estado de un QR: 0 pendiente, 1 pagado, 9 anulado; y lo pagado en Bs. Null si no se pudo consultar. */
function banecoEstadoQr(string $id): ?array {
    $d = banecoPeticion('GET', '/api/qrsimple/v2/statusQR/' . rawurlencode($id));
    $estado = $d['statusQrCode'] ?? ($d['statusQRCode'] ?? null);
    if (!is_numeric($estado)) return null;
    $monto = 0.0;
    $fecha = '';
    foreach ((array)($d['payment'] ?? []) as $p) {
        if (!is_array($p) || (string)($p['qrId'] ?? '') !== $id || ($p['currency'] ?? '') !== 'BOB' || !is_numeric($p['amount'] ?? null)) continue;
        $monto += (float)$p['amount'];
        // El banco informa fecha y hora por separado, en hora de Bolivia.
        $f = substr((string)($p['paymentDate'] ?? ''), 0, 10) . 'T' . (string)($p['paymentTime'] ?? '') . '-04:00';
        $dt = DateTime::createFromFormat('!Y-m-d\TH:i:sP', $f);
        if ($dt && $dt->format('Y-m-d\TH:i:sP') === $f) $fecha = $f;
    }
    return ['estado' => (int)$estado, 'monto' => round($monto, 2), 'fecha' => $fecha];
}

/** Anula un QR pendiente. El banco usa el mismo código si ya estaba anulado o pagado: se confirma con su estado. */
function banecoAnularQr(string $id): bool {
    if (banecoPeticion('DELETE', '/api/qrsimple/cancelQR', ['qrId' => $id])) return true;
    return (banecoEstadoQr($id)['estado'] ?? null) === 9;
}

/* ---------------------------------------------------------------------
   Binance Pay — API para comercios (cuenta Binance Merchant)
   Se cobra en USDT con el tipo de cambio del panel. Cada orden se guarda
   en el registro como "bp:<número>" junto con su monto exacto.
   --------------------------------------------------------------------- */
const BINANCE_PAY_URL = 'https://bpay.binanceapi.com';

function binanceLista(array $b): bool {
    return $b['apiKey'] !== '' && $b['secretKey'] !== '' && (float)$b['tasa'] > 0;
}

/** Bs a USDT, redondeado hacia arriba al centavo para no cobrar de menos. */
function montoUsdt(float $bs, float $tasa): float {
    return max(0.01, ceil(round($bs / $tasa * 100, 6)) / 100);
}

/** Número de orden: código (8) + hora en hexadecimal (8) + azar (12). Solo letras y números. */
function binanceOrdenNueva(string $codigo): string {
    return str_replace('-', '', $codigo) . sprintf('%08x', time()) . bin2hex(random_bytes(6));
}

/** Petición firmada (HMAC-SHA512). Devuelve ['ok', 'codigo', 'data'], o null si no hubo una respuesta válida. */
function binancePeticion(string $ruta, array $cuerpo): ?array {
    $b = pagosConfig()['binance'];
    if ($b['apiKey'] === '' || $b['secretKey'] === '') return null;
    $hora = (string)(int)round(microtime(true) * 1000);
    $azar = bin2hex(random_bytes(16));
    // peticionJson() envía el cuerpo con esta misma codificación: la firma debe coincidir byte a byte.
    $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    $firma = strtoupper(hash_hmac('sha512', $hora . "\n" . $azar . "\n" . $json . "\n", $b['secretKey']));
    $d = peticionJson('POST', BINANCE_PAY_URL . $ruta, $cuerpo, [
        'BinancePay-Timestamp: ' . $hora, 'BinancePay-Nonce: ' . $azar,
        'BinancePay-Certificate-SN: ' . $b['apiKey'], 'BinancePay-Signature: ' . $firma,
    ], $estado);
    if (!$d || !isset($d['status'], $d['code'])) return null;
    return ['ok' => $d['status'] === 'SUCCESS' && (string)$d['code'] === '000000', 'codigo' => (string)$d['code'], 'data' => $d['data'] ?? null];
}

function binanceMensaje(?array $r): string {
    if ($r === null) return 'No se pudo conectar con Binance Pay. Inténtalo más tarde.';
    $m = [
        '400002' => 'Binance rechazó la firma. Revisa la Secret Key.',
        '400003' => 'La hora de este equipo o servidor no es exacta. Sincronízala con internet y vuelve a probar.',
        '400004' => 'Binance no aceptó la API Key o la IP. Revisa la llave y las restricciones de IP en tu portal de comercio.',
        '400005' => 'El formato de la API Key no es correcto.',
        '400203' => 'Tu cuenta de comercio de Binance no está activa.',
        '400606' => 'Tu cuenta no tiene habilitada esta función. Revisa si hay algo pendiente en tu portal de comercio.',
    ];
    return $m[$r['codigo']] ?? 'Binance no aceptó la operación (código ' . preg_replace('/\W/', '', $r['codigo']) . ').';
}

/** Crea la orden. $rechazada indica que Binance respondió que NO la creó. */
function binanceCrear(string $orden, float $usdt, string $glosa, string $volver, bool $fisico, ?string &$error = null, bool &$rechazada = false): ?array {
    $nombre = trim(preg_replace('/[^A-Za-z0-9 ]+/', ' ', $glosa)); // Binance no admite símbolos
    $cuerpo = [
        'env' => ['terminalType' => 'WEB'], 'merchantTradeNo' => $orden,
        'orderAmount' => $usdt, 'currency' => 'USDT', 'description' => $nombre,
        'goodsDetails' => [['goodsType' => $fisico ? '01' : '02', 'goodsCategory' => '5000', 'referenceGoodsId' => $orden, 'goodsName' => $nombre]],
    ];
    // Binance solo puede avisar y volver a una dirección pública, no a localhost.
    $base = urlBase();
    if (strncmp($base, 'https://', 8) === 0) {
        $cuerpo += ['returnUrl' => $base . $volver, 'cancelUrl' => $base . $volver, 'webhookUrl' => $base . '/api/webhook-binance.php'];
    }
    $r = binancePeticion('/binancepay/openapi/v3/order', $cuerpo);
    if (!$r || !$r['ok'] || !is_array($r['data'])) {
        $error = binanceMensaje($r);
        $rechazada = $r !== null && !$r['ok'] && $r['codigo'] !== '400000'; // 400000 = error desconocido
        return null;
    }
    $d = $r['data'];
    $url = fn(string $k) => is_string($d[$k] ?? null) && preg_match('#^https://[^\s"\'<>]+$#', $d[$k]) ? $d[$k] : '';
    $o = ['imagen' => $url('qrcodeLink'), 'app' => $url('universalUrl') ?: $url('checkoutUrl')];
    $montoOk = ($d['currency'] ?? '') === 'USDT' && is_numeric($d['totalFee'] ?? null) && abs((float)$d['totalFee'] - $usdt) < 0.00000001;
    if (!$montoOk || ($o['imagen'] === '' && $o['app'] === '')) {
        $error = 'Binance devolvió una orden incompleta o con otro monto.';
        return null;
    }
    return $o;
}

function binanceConsultar(string $orden): ?array {
    return binancePeticion('/binancepay/openapi/v2/order/query', ['merchantTradeNo' => $orden]);
}

/** Estado de una orden (INITIAL, PENDING, PAID, CANCELED, EXPIRED…) o null si no se pudo consultar. */
function binanceEstado(string $orden): ?array {
    $r = binanceConsultar($orden);
    // Una orden que Binance no conoce y tiene más de 2 minutos nunca llegó a crearse.
    if ($r && $r['codigo'] === '400202' && time() - (int)hexdec(substr($orden, 8, 8)) > 120) return ['estado' => 'NO_EXISTE'];
    $d = $r && $r['ok'] && is_array($r['data']) ? $r['data'] : null;
    if (!$d || ($d['merchantTradeNo'] ?? '') !== $orden) return null;
    $ms = is_numeric($d['transactTime'] ?? null) ? (int)$d['transactTime'] : 0;
    return [
        'estado' => (string)($d['status'] ?? ''), 'moneda' => (string)($d['currency'] ?? ''),
        'monto' => is_numeric($d['orderAmount'] ?? null) ? (float)$d['orderAmount'] : 0.0,
        'transaccion' => texto($d['transactionId'] ?? '', 60),
        'fecha' => $ms > 1600000000000 && $ms < (time() + 86400) * 1000 ? date('c', intdiv($ms, 1000)) : '',
    ];
}

/** Cierra una orden sin pagar. El cierre es diferido: solo es definitivo cuando lo confirma su estado. */
function binanceAnular(string $orden): bool {
    $finales = ['CANCELED', 'EXPIRED', 'NO_EXISTE'];
    if (in_array(binanceEstado($orden)['estado'] ?? '', $finales, true)) return true;
    binancePeticion('/binancepay/openapi/order/close', ['merchantTradeNo' => $orden]);
    return in_array(binanceEstado($orden)['estado'] ?? '', $finales, true);
}

/* ---------------------------------------------------------------------
   Cobros emitidos: "be:" Banco Económico, "bp:" Binance Pay, sin prefijo BNB
   --------------------------------------------------------------------- */
function cobroAnulable(string $id): bool {
    return in_array(substr($id, 0, 3), ['be:', 'bp:'], true);
}

function anularCobro(string $id): bool {
    if (strncmp($id, 'be:', 3) === 0) return banecoAnularQr(substr($id, 3));
    return strncmp($id, 'bp:', 3) === 0 && binanceAnular(substr($id, 3));
}

/* ---------------------------------------------------------------------
   Pago con QR: usa el banco activo en el panel
   --------------------------------------------------------------------- */
function proveedorQr(): string {
    $p = pagosConfig();
    if ($p['baneco']['activo'] && banecoLista($p['baneco'])) return 'baneco';
    if ($p['bnb']['activo'] && $p['bnb']['accountId'] && $p['bnb']['authorizationId']) return 'bnb';
    return '';
}

function generarQr(float $monto, string $glosa, string $referencia, ?string &$error = null): ?array {
    return proveedorQr() === 'baneco' ? banecoGenerarQr($monto, $glosa, $referencia, $error) : bnbGenerarQr($monto, $glosa, $referencia, $error);
}

/** Consulta el cobro a quien lo emitió (banco o Binance) y, si se pagó el monto completo, marca el cobro como pagado. */
function confirmarQr(string $tipo, string $codigo, string $id, float $esperado): bool {
    if (strncmp($id, 'bp:', 3) === 0) {
        $orden = substr($id, 3);
        $m = buscarRegistro($tipo === 'pedido' ? 'pedidos' : 'reservas', $codigo)['binance'][$orden] ?? null;
        if (!$m) return false;
        $e = binanceEstado($orden);
        if (!$e || $e['estado'] !== 'PAID') return false;
        // Se compara con lo guardado al crear la orden, aunque después cambie el tipo de cambio.
        if ($e['moneda'] !== 'USDT' || $e['monto'] + 0.00000001 < (float)$m['usdt'] || (float)$m['bs'] + 0.001 < $esperado) {
            error_log('Binance Pay: orden pagada con otro monto o moneda en ' . $codigo . '. Revisar a mano.');
            return false;
        }
        marcarPagado($tipo, $codigo, 'Binance Pay', $e['transaccion'] ?: $orden, (float)$m['bs'], $e['fecha'],
            ['cripto' => ['monto' => $e['monto'], 'moneda' => 'USDT', 'tasa' => (float)$m['tasa']]]);
    } elseif (strncmp($id, 'be:', 3) === 0) {
        $e = banecoEstadoQr(substr($id, 3));
        if (!$e || $e['estado'] !== 1) return false;
        if ($e['monto'] + 0.001 < $esperado) {
            error_log('Banco Económico: QR pagado con monto distinto en ' . $codigo . '. Revisar a mano.');
            return false;
        }
        marcarPagado($tipo, $codigo, 'QR Banco Económico', substr($id, 3), $e['monto'], $e['fecha']);
    } else {
        $b = pagosConfig()['bnb'];
        if (!$b['accountId'] || !$b['authorizationId'] || !bnbQrPagado($id)) return false;
        marcarPagado($tipo, $codigo, 'QR BNB', $id, $esperado);
    }
    $x = buscarRegistro($tipo === 'pedido' ? 'pedidos' : 'reservas', $codigo);
    return !empty($x['pagado']);
}

/* ---------------------------------------------------------------------
   dLocal Go — pagos con tarjeta
   --------------------------------------------------------------------- */
function dlocalPeticion(string $metodo, string $ruta, ?array $cuerpo = null, ?array $cfg = null): ?array {
    $d = $cfg ?? pagosConfig()['dlocal'];
    $base = $d['sandbox'] ? 'https://api-sbx.dlocalgo.com' : 'https://api.dlocalgo.com';
    $r = peticionJson($metodo, $base . $ruta, $cuerpo, ['Authorization: Bearer ' . $d['apiKey'] . ':' . $d['secretKey']], $estado);
    return ($r && $estado < 400 && !isset($r['_texto'])) ? $r : null;
}

/** Convierte un monto en Bs a la moneda de cobro de dLocal. */
function montoDlocal(float $bs): array {
    $d = pagosConfig()['dlocal'];
    if (strtoupper($d['moneda']) === 'USD') return [round($bs / max(0.01, (float)$d['tasa']), 2), 'USD'];
    return [round($bs, 2), 'BOB'];
}

/** Monto cobrado por dLocal convertido de vuelta a Bs. */
function montoDlocalABs(float $monto, string $moneda): float {
    $d = pagosConfig()['dlocal'];
    return strtoupper($moneda) === 'USD' ? round($monto * (float)$d['tasa'], 2) : $monto;
}

/* ---------------------------------------------------------------------
   Migración única: marca NITROX y tienda en 2 secciones
   (Piezas de automóviles / Aceites y fluidos). Solo reubica las
   categorías antiguas; las categorías creadas a mano se conservan.
   --------------------------------------------------------------------- */
function migrarNitrox(): void {
    if (ajuste('migracion_nitrox')) return;
    global $CONFIG;
    $n = (array)ajuste('negocio', []);
    if (($n['nombre'] ?? '') === 'AUTOMAX') {
        $n['nombre'] = (string)$CONFIG['negocio_nombre'];
        guardarAjuste('negocio', $n);
    }
    $c = ajuste('catalogo');
    if (is_array($c) && !empty($c['categorias'])) {
        $mapa = ['repuestos' => 'piezas', 'filtros' => 'piezas', 'frenos' => 'piezas', 'baterias' => 'piezas',
            'llantas' => 'piezas', 'accesorios' => 'piezas', 'aceites' => 'fluidos'];
        $cats = ['piezas' => 'Piezas de automóviles', 'fluidos' => 'Aceites y fluidos'];
        foreach ((array)$c['categorias'] as $k => $v) {
            if (!isset($mapa[$k]) && !isset($cats[$k])) $cats[$k] = $v;
        }
        $productos = array_values((array)($c['productos'] ?? []));
        foreach ($productos as &$p) {
            if (isset($mapa[$p['categoria'] ?? ''])) $p['categoria'] = $mapa[$p['categoria']];
        }
        unset($p);
        guardarAjuste('catalogo', ['categorias' => $cats, 'productos' => $productos]);
    }
    guardarAjuste('migracion_nitrox', true);
}
migrarNitrox();

/* ---------------------------------------------------------------------
   Migración única: marca VOLTREX MOTORS y 2 catálogos (Repuestos para
   vehículos / Aceites y fluidos). Cambia el nombre guardado si era una
   marca anterior, renombra las 2 categorías si conservan su nombre
   original y agrega al catálogo guardado los productos nuevos de
   productos.json que aún no tiene. No toca lo editado a mano.
   --------------------------------------------------------------------- */
function migrarVoltrex(): void {
    if (ajuste('migracion_voltrex')) return;
    global $CONFIG;
    $n = (array)ajuste('negocio', []);
    if (in_array($n['nombre'] ?? '', ['AUTOMAX', 'NITROX'], true)) {
        $n['nombre'] = (string)$CONFIG['negocio_nombre'];
        guardarAjuste('negocio', $n);
    }
    $c = ajuste('catalogo');
    if (is_array($c)) {
        $cats = (array)($c['categorias'] ?? []);
        if (($cats['piezas'] ?? '') === 'Piezas de automóviles') $cats['piezas'] = 'Repuestos para vehículos';
        if (!isset($cats['fluidos'])) $cats['fluidos'] = 'Aceites y fluidos';
        $productos = array_values((array)($c['productos'] ?? []));
        $ids = array_column($productos, 'id');
        $base = archivoJson('productos.json');
        foreach ((array)($base['productos'] ?? []) as $p) {
            if (($p['categoria'] ?? '') === 'fluidos' && !in_array($p['id'] ?? '', $ids, true)) $productos[] = $p;
        }
        guardarAjuste('catalogo', ['categorias' => $cats, 'productos' => $productos]);
    }
    guardarAjuste('migracion_voltrex', true);
}
migrarVoltrex();

/* ---------------------------------------------------------------------
   Actualización única de un catálogo ya guardado en el panel: pone fotos
   reales donde seguían los dibujos de los líquidos y agrega las piezas
   nuevas. No cambia precios, nombres ni fotos que el taller haya editado.
   --------------------------------------------------------------------- */
function migrarFotosTienda(): void {
    if (ajuste('migracion_fotos_tienda')) return;
    $c = ajuste('catalogo');
    if (is_array($c)) {
        $base = [];
        foreach ((array)(archivoJson('productos.json')['productos'] ?? []) as $p) $base[$p['id']] = $p;
        if (!$base) return; // Sin catálogo base se reintenta en la próxima visita
        $productos = array_values((array)($c['productos'] ?? []));
        foreach ($productos as &$p) {
            $n = $base[$p['id'] ?? ''] ?? null;
            if (!$n || ($p['foto'] ?? '') !== 'assets/img/productos/' . $p['id'] . '.svg' || $n['foto'] === $p['foto']) continue;
            $p['foto'] = $n['foto'];
            $p['descripcion'] = trim(($p['descripcion'] ?? '') . ' Foto referencial: la marca y el envase pueden variar.');
        }
        unset($p);
        $ids = array_column($productos, 'id');
        $nuevas = ['amortiguador-delantero', 'alternador-12v', 'motor-arranque', 'bomba-agua', 'disco-embrague', 'bobina-encendido', 'sensor-oxigeno', 'bomba-combustible', 'filtro-combustible', 'filtro-cabina', 'correa-accesorios', 'foco-h4', 'fusibles-cuchilla', 'espejo-lateral'];
        foreach ($nuevas as $id) if (isset($base[$id]) && !in_array($id, $ids, true)) $productos[] = $base[$id];
        $c['productos'] = $productos;
        guardarAjuste('catalogo', $c);
    }
    guardarAjuste('migracion_fotos_tienda', true);
}
migrarFotosTienda();
