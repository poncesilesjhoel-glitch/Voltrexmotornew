<?php
/* =====================================================================
   Pagos de reservas (adelanto) y pedidos de la tienda
   POST {accion:"iniciar", tipo:"reserva"|"pedido", codigo, metodo:"qr"|"binance"|"tarjeta"}
        qr      -> genera un QR del banco por el monto exacto  {qr, qrId, monto}
        binance -> crea una orden de Binance Pay en USDT     {imagen, app, usdt, tasa, monto}
        tarjeta -> crea un checkout de dLocal Go             {url}
   POST {accion:"verificar", tipo, codigo}  -> consulta al banco si el QR se pagó
   POST {accion:"reportar", tipo, codigo, comprobante?}
        -> el cliente avisa que pagó con el QR fijo; el taller lo valida en el panel
   ===================================================================== */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(['ok' => false, 'error' => 'Método no permitido.'], 405);
if (!function_exists('curl_init')) responder(['ok' => false, 'error' => 'El servidor no tiene cURL habilitado.'], 500);

$in = entrada();
$accion = (string)($in['accion'] ?? 'iniciar');
$tipo = ($in['tipo'] ?? 'reserva') === 'pedido' ? 'pedido' : 'reserva';
$col = $tipo === 'pedido' ? 'pedidos' : 'reservas';
$codigo = strtoupper(texto($in['codigo'] ?? '', 12));

if ($tipo === 'reserva') depurarReservasVencidas();
$x = buscarRegistro($col, $codigo);
if (!$x) {
    if ($tipo === 'reserva') responderVencida($codigo);
    responder(['ok' => false, 'error' => 'Pedido no encontrado.'], 404);
}
$monto = $tipo === 'pedido' ? (float)$x['total'] : (float)$x['adelanto'];
$cancelado = in_array($x['estado'], ['cancelada', 'cancelado'], true);
$glosa = $tipo === 'pedido' ? 'Pedido ' . $codigo : 'Adelanto reserva ' . $codigo;
$metodos = metodosPago();

function responderPagado(string $tipo, string $codigo): void {
    $r = buscarRegistro($tipo === 'pedido' ? 'pedidos' : 'reservas', $codigo);
    responder(['ok' => true, 'pagado' => true, 'registro' => $tipo === 'pedido' ? pedidoPublico($r) : publica($r)]);
}

/** Se acabó el tiempo: comprueba por última vez si pagó y libera el turno. */
function responderVencida(string $codigo): void {
    if (liberarTurno($codigo)) responderPagado('reserva', $codigo);
    responder(['ok' => false, 'pagado' => false, 'vencida' => true, 'error' => 'Se terminó el tiempo para pagar. Elige tu horario otra vez.']);
}

/** Comprueba el plazo dentro del bloqueo antes de guardar o mostrar un cobro. */
function guardarCobro(string $tipo, string $codigo, callable $guardar) {
    return actualizarRegistro($tipo === 'pedido' ? 'pedidos' : 'reservas', $codigo, function (array &$r) use ($tipo, $guardar) {
        if ($tipo === 'reserva') {
            if (!empty($r['pagado'])) return 'pagada';
            if ($r['estado'] === 'cancelada') return 'cancelada';
            if (reservaVencida($r, time())) return 'vencida';
        }
        $guardar($r);
        return true;
    });
}

function comprobarCobroGuardado(string $tipo, string $codigo, $guardado): void {
    if ($tipo === 'pedido' || is_array($guardado)) return;
    if ($guardado === 'pagada') responderPagado($tipo, $codigo);
    if ($guardado === 'cancelada') responder(['ok' => false, 'error' => 'La reserva está cancelada.']);
    responderVencida($codigo);
}

/** Antes de otro cobro: revisa si el anterior se pagó, lo cierra y evita cobrar dos veces. */
function cerrarCobrosAnteriores(string $tipo, string $codigo, array $x, float $monto): array {
    $ids = $x['qrIds'] ?? [];
    $anulados = cerrarQrs($tipo, $codigo, $ids, $monto);
    if ($anulados === null) responderPagado($tipo, $codigo);
    foreach (array_diff($ids, $anulados) as $id) {
        if (strncmp((string)$id, 'bp:', 3) !== 0) continue;
        if ((binanceEstado(substr((string)$id, 3))['estado'] ?? '') === 'PENDING') {
            responder(['ok' => false, 'enProceso' => true, 'error' => 'Binance está procesando tu pago. Espera un momento y no pagues con otro medio.']);
        }
    }
    return $anulados;
}

function agregarCobro(array &$r, string $id, array $anulados): void {
    $r['qrIds'] = array_slice(array_merge(array_values(array_diff($r['qrIds'] ?? [], $anulados)), [$id]), -20);
    // Conserva solo los montos de las órdenes de Binance que se siguen revisando
    $r['binance'] = array_filter($r['binance'] ?? [], fn($orden) => in_array('bp:' . $orden, $r['qrIds'], true), ARRAY_FILTER_USE_KEY);
}

switch ($accion) {
    case 'iniciar':
        if ($x['pagado']) responderPagado($tipo, $codigo);
        if ($cancelado) responder(['ok' => false, 'error' => 'Está cancelado.']);
        $metodo = (string)($in['metodo'] ?? '');
        if ($tipo === 'reserva' && reservaVencida($x, time())) responderVencida($codigo);

        if ($metodo === 'qr') {
            if (!in_array('qr', $metodos, true)) responder(['ok' => false, 'error' => 'El pago con QR no está disponible.']);
            $anulados = cerrarCobrosAnteriores($tipo, $codigo, $x, $monto);
            $error = '';
            $qr = generarQr($monto, $glosa, $codigo, $error);
            if (!$qr) {
                error_log('QR ' . $codigo . ': ' . $error);
                responder(['ok' => false, 'error' => 'No se pudo generar el QR en este momento. Inténtalo más tarde o elige otro medio de pago.']);
            }
            $guardado = guardarCobro($tipo, $codigo, function (array &$r) use ($qr, $anulados) {
                agregarCobro($r, $qr['id'], $anulados);
            });
            if ($tipo === 'reserva' && !is_array($guardado) && strncmp($qr['id'], 'be:', 3) === 0) {
                banecoAnularQr(substr($qr['id'], 3));
            }
            comprobarCobroGuardado($tipo, $codigo, $guardado);
            $segundos = $tipo === 'reserva' ? publica($guardado)['segundos'] : null;
            $img = $qr['imagen'];
            if (strpos($img, 'data:') !== 0) $img = 'data:image/png;base64,' . $img;
            responder(['ok' => true, 'qr' => $img, 'qrId' => $qr['id'], 'monto' => $monto, 'segundos' => $segundos]);
        }

        if ($metodo === 'binance') {
            if (!in_array('binance', $metodos, true)) responder(['ok' => false, 'error' => 'El pago con Binance no está disponible.']);
            $anulados = cerrarCobrosAnteriores($tipo, $codigo, $x, $monto);
            $tasa = (float)pagosConfig()['binance']['tasa'];
            $usdt = montoUsdt($monto, $tasa);
            $orden = binanceOrdenNueva($codigo);
            // Se guarda antes de crearla: si se corta la conexión, el pago igual se puede encontrar.
            $guardado = guardarCobro($tipo, $codigo, function (array &$r) use ($orden, $anulados, $usdt, $monto, $tasa) {
                agregarCobro($r, 'bp:' . $orden, $anulados);
                $r['binance'][$orden] = ['usdt' => $usdt, 'bs' => $monto, 'tasa' => $tasa];
            });
            comprobarCobroGuardado($tipo, $codigo, $guardado);
            if (!is_array($guardado)) responder(['ok' => false, 'error' => 'No se pudo preparar el pago. Inténtalo de nuevo.']);
            $error = '';
            $rechazada = false;
            $volver = ($tipo === 'pedido' ? '/pedido.html?codigo=' : '/reservar.html?codigo=') . rawurlencode($codigo);
            $o = binanceCrear($orden, $usdt, $glosa, $volver, $tipo === 'pedido', $error, $rechazada);
            if (!$o) {
                error_log('Binance Pay ' . $codigo . ': ' . $error);
                if ($rechazada || binanceAnular($orden)) {
                    actualizarRegistro($col, $codigo, function (array &$r) use ($orden) {
                        if (!empty($r['pagado'])) return false;
                        $r['qrIds'] = array_values(array_diff($r['qrIds'] ?? [], ['bp:' . $orden]));
                        unset($r['binance'][$orden]);
                        return true;
                    });
                }
                responder(['ok' => false, 'error' => 'No se pudo crear el pago con Binance en este momento. Inténtalo más tarde o elige otro medio de pago.']);
            }
            if ($tipo === 'reserva') { // Pudo vencer mientras Binance respondía
                $guardado = guardarCobro($tipo, $codigo, function (array &$r) {});
                if (!is_array($guardado)) binanceAnular($orden);
                comprobarCobroGuardado($tipo, $codigo, $guardado);
            }
            responder(['ok' => true, 'imagen' => $o['imagen'], 'app' => $o['app'], 'usdt' => $usdt, 'tasa' => $tasa, 'monto' => $monto,
                'segundos' => $tipo === 'reserva' ? publica($guardado)['segundos'] : null]);
        }

        if ($metodo === 'tarjeta') {
            if (!in_array('tarjeta', $metodos, true)) responder(['ok' => false, 'error' => 'El pago con tarjeta no está disponible.']);
            cerrarCobrosAnteriores($tipo, $codigo, $x, $monto);
            [$cobro, $moneda] = montoDlocal($monto);
            $base = urlBase();
            $volver = $tipo === 'pedido' ? '/pedido.html?codigo=' : '/reservar.html?codigo=';
            $pago = dlocalPeticion('POST', '/v1/payments', [
                'amount' => $cobro, 'currency' => $moneda, 'country' => pagosConfig()['dlocal']['pais'] ?: 'BO',
                'order_id' => $codigo . '-' . substr(bin2hex(random_bytes(3)), 0, 6),
                'description' => $glosa,
                'success_url' => $base . $volver . rawurlencode($codigo) . '&pago=ok',
                'back_url' => $base . $volver . rawurlencode($codigo),
                'notification_url' => $base . '/api/webhook-dlocal.php',
            ]);
            if (!$pago || empty($pago['redirect_url']) || ($tipo === 'reserva' && empty($pago['id']))) {
                responder(['ok' => false, 'error' => 'No se pudo crear el pago con tarjeta en dLocal Go.']);
            }
            $guardado = guardarCobro($tipo, $codigo, function (array &$r) use ($pago) { $r['pagoId'] = (string)($pago['id'] ?? ''); });
            comprobarCobroGuardado($tipo, $codigo, $guardado);
            responder(['ok' => true, 'url' => $pago['redirect_url']]);
        }
        responder(['ok' => false, 'error' => 'Método de pago no válido.'], 422);

    case 'verificar':
        if ($x['pagado']) responderPagado($tipo, $codigo); // Con los datos del pago, para el recibo
        if ($tipo === 'reserva' && reservaVencida($x, time())) responderVencida($codigo);
        // Aunque se desactive el QR en el panel, los ya emitidos se siguen comprobando.
        foreach (array_reverse($x['qrIds'] ?? []) as $id) {
            if (confirmarQr($tipo, $codigo, (string)$id, $monto)) responderPagado($tipo, $codigo);
        }
        responder(['ok' => true, 'pagado' => false, 'reportado' => $x['pagoReportado'] ?? false]);

    case 'reportar':
        if ($x['pagado']) responderPagado($tipo, $codigo);
        if (!in_array('qrfijo', $metodos, true)) responder(['ok' => false, 'error' => 'Método no disponible.']);
        if ($tipo === 'reserva' && reservaVencida($x, time())) responderVencida($codigo);
        $comp = '';
        $r = guardarCobro($tipo, $codigo, function (array &$r) use ($in, &$comp) {
            if (!empty($in['comprobante']) && is_string($in['comprobante'])) $comp = guardarImagen($in['comprobante']);
            $r['pagoReportado'] = true;
            // Con el QR fijo, el taller comprueba el pago a mano: pasa al panel para verificarlo.
            if ($r['estado'] === 'en_pago') $r['estado'] = 'pendiente';
            $r['comprobante'] = $comp ?: ($r['comprobante'] ?? '');
            $r['reportadoEn'] = date('c');
        });
        comprobarCobroGuardado($tipo, $codigo, $r);
        $taller = correoTaller();
        if ($taller && is_array($r)) {
            enviarCorreo($taller, 'Pago por QR reportado – ' . $codigo,
                '<p>El cliente indica que pagó ' . dinero($monto) . ' con el QR. Verifica en tu banco y márcalo como pagado en el panel.</p>'
                . ($comp ? '<p><a href="' . htmlspecialchars(urlBase() . '/' . $comp) . '">Ver comprobante</a></p>' : ''));
        }
        responder(['ok' => true, 'reportado' => true]);

    default:
        responder(['ok' => false, 'error' => 'Acción no válida.'], 400);
}
