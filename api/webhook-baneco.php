<?php
/* =====================================================================
   Aviso de pago de Banco Económico (opcional).
   Envía esta URL al banco para que la registre:
       https://TU-DOMINIO/api/webhook-baneco.php
   No confiamos en el contenido: solo tomamos el id del QR, comprobamos
   que sea nuestro y consultamos su estado y monto al banco.
   ===================================================================== */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responder(['responseCode' => 1, 'message' => 'Método no permitido.'], 405);
$in = entrada();
$pago = is_array($in['payment'] ?? null) ? $in['payment'] : [];
$qrId = texto($pago['qrId'] ?? '', 80);
if ($qrId === '') responder(['responseCode' => 1, 'message' => 'Falta el id del QR.'], 400);

$id = 'be:' . $qrId;
foreach (['reservas' => 'reserva', 'pedidos' => 'pedido'] as $col => $tipo) {
    $x = conColeccion($col, function (array $l) use ($id) {
        foreach ($l as $r) if (in_array($id, $r['qrIds'] ?? [], true)) return $r;
        return null;
    });
    if (!$x) continue;
    if (empty($x['pagado']) && !confirmarQr($tipo, $x['codigo'], $id, (float)($tipo === 'pedido' ? $x['total'] : $x['adelanto']))) {
        responder(['responseCode' => 1, 'message' => 'Pago aún no confirmado.'], 503); // El banco reintenta el aviso
    }
    break;
}
responder(['responseCode' => 0, 'message' => '']);
