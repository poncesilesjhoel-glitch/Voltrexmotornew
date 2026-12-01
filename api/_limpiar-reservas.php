<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('SIN_JSON', true);
require __DIR__ . '/_lib.php';

depurarReservasVencidas();

// Intenta cerrar los cobros anulables (QR y Binance) en segundo plano sin demorar la agenda.
$ahora = time();
$codigos = conReservas(function (array $l) use ($ahora) {
    $pendientes = [];
    foreach ($l as $r) {
        if (!reservaVencida($r, $ahora)) continue;
        $ultimaRevision = strtotime($r['actualizada'] ?? '') ?: 0;
        if ($ultimaRevision > $ahora - 300) continue;
        foreach ($r['qrIds'] ?? [] as $id) {
            if (!cobroAnulable((string)$id)) continue;
            $pendientes[$r['codigo']] = $ultimaRevision;
            break;
        }
    }
    asort($pendientes, SORT_NUMERIC);
    return array_slice(array_keys($pendientes), 0, 3);
});
foreach ($codigos as $codigo) liberarTurno($codigo);
