<?php
/* =====================================================================
   Aviso de pago de Binance Pay. La dirección se envía sola en cada orden:
       https://TU-DOMINIO/api/webhook-binance.php
   No confiamos en el contenido: solo tomamos el número de orden,
   comprobamos que sea nuestro y consultamos a Binance su estado, moneda
   y monto con nuestras llaves.
   ===================================================================== */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

function respuestaBinance(bool $ok): void {
    responder(['returnCode' => $ok ? 'SUCCESS' : 'FAIL', 'returnMessage' => null]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(['returnCode' => 'FAIL', 'returnMessage' => null], 405);
$in = entrada();
$datos = $in['data'] ?? null;
if (is_string($datos)) $datos = json_decode($datos, true); // Binance envía "data" como texto JSON
$orden = is_array($datos) ? texto($datos['merchantTradeNo'] ?? '', 40) : '';
if (!preg_match('/^[A-Za-z0-9]{28}$/', $orden)) responder(['returnCode' => 'FAIL', 'returnMessage' => null], 400);
if (($in['bizType'] ?? '') !== 'PAY' || ($in['bizStatus'] ?? '') !== 'PAY_SUCCESS') respuestaBinance(true);

$id = 'bp:' . $orden;
foreach (['reservas' => 'reserva', 'pedidos' => 'pedido'] as $col => $tipo) {
    $x = conColeccion($col, function (array $l) use ($id) {
        foreach ($l as $r) if (in_array($id, $r['qrIds'] ?? [], true)) return $r;
        return null;
    });
    if (!$x) continue;
    // Si aún no se puede confirmar, se responde FAIL para que Binance reintente.
    if (empty($x['pagado']) && !confirmarQr($tipo, $x['codigo'], $id, (float)($tipo === 'pedido' ? $x['total'] : $x['adelanto']))) respuestaBinance(false);
    break;
}
respuestaBinance(true);
