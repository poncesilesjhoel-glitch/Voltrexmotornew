<?php
/* =====================================================================
   API de reservas
   GET  ?accion=ping                      -> comprueba que el backend funciona
   GET  ?accion=ocupados&fecha=AAAA-MM-DD -> horas ya reservadas
   GET  ?accion=consultar&codigo=AM-XXX   -> estado público de una reserva
   POST {accion:"crear", ...}             -> aparta el turno para pagarlo; la
                                             reserva se genera al confirmarse el pago
   POST {accion:"liberar", codigo}        -> deja el pago y libera el turno
   POST {accion:"estado", codigo, estado} -> (panel) confirmar/cancelar
   POST {accion:"pagado", codigo, pagado} -> (panel) marcar adelanto pagado
   ===================================================================== */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $metodo === 'POST' ? entrada() : $_GET;
$accion = (string)($in['accion'] ?? '');

/** Turnos válidos de una fecha (vacío si el día no es hábil). */
function aMin(string $h): int { [$a, $b] = array_map('intval', explode(':', $h . ':0')); return $a * 60 + $b; }
function aHora(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function turnos(string $fecha): array {
    $R = reglas();
    $d = DateTime::createFromFormat('!Y-m-d', $fecha);
    if (!$d || $d->format('Y-m-d') !== $fecha) return [];
    $hoy = new DateTime('today');
    $limite = (clone $hoy)->modify('+' . (int)($R['diasMaximosAnticipacion'] ?? 45) . ' days');
    if ($d < $hoy || $d > $limite) return [];
    if (!in_array((int)$d->format('w'), array_map('intval', $R['diasLaborables']), true)) return [];
    if (in_array($fecha, $R['feriados'] ?? [], true)) return [];
    $dur = max(15, (int)$R['duracionMinutos']);
    $ini = aMin($R['horaApertura']); $fin = aMin($R['horaCierre']);
    $esHoy = $fecha === $hoy->format('Y-m-d');
    $ahora = (int)date('G') * 60 + (int)date('i') + 60;
    $lista = [];
    for ($m = $ini; $m + $dur <= $fin; $m += $dur) {
        foreach ($R['pausas'] ?? [] as $p) {
            if ($m < aMin($p['hasta']) && $m + $dur > aMin($p['desde'])) continue 2;
        }
        if ($esHoy && $m < $ahora) continue;
        $lista[] = aHora($m);
    }
    return $lista;
}

switch ($accion) {

    case 'ping':
        responder(['ok' => true, 'almacen' => bd() ? 'base de datos' : 'archivo']);

    case 'ocupados':
        depurarReservasVencidas();
        $fecha = texto($in['fecha'] ?? '', 10);
        $horas = conReservas(function (array $l) use ($fecha) {
            $h = [];
            foreach ($l as $r) if ($r['fecha'] === $fecha && ocupaTurno($r)) $h[] = $r['hora'];
            return $h;
        });
        responder(['ok' => true, 'horas' => array_values(array_unique($horas))]);

    case 'consultar':
        depurarReservasVencidas();
        $r = buscarRegistro('reservas', strtoupper(texto($in['codigo'] ?? '', 12)));
        if (!$r) responder(['ok' => false, 'noEncontrada' => true, 'error' => 'Reserva no encontrada.'], 404);
        responder(['ok' => true, 'reserva' => publica($r), 'metodos' => metodosPago()]);

    case 'crear':
        if ($metodo !== 'POST') responder(['ok' => false, 'error' => 'Método no permitido.'], 405);
        if (!metodosPago()) responder(['ok' => false, 'error' => 'El pago en línea no está disponible en este momento. Escríbenos por WhatsApp para reservar.'], 503);
        // Si esta persona dejó un pago a medias, se libera ese turno antes de apartar otro.
        $anterior = strtoupper(texto($in['reemplaza'] ?? '', 12));
        if ($anterior !== '') liberarTurno($anterior);
        $R = reglas();
        $s = servicio(texto($in['servicio'] ?? '', 40));
        if (!$s) responder(['ok' => false, 'error' => 'Servicio no válido.'], 422);

        $fecha = texto($in['fecha'] ?? '', 10);
        $hora = texto($in['hora'] ?? '', 5);
        if (!in_array($hora, turnos($fecha), true)) {
            responder(['ok' => false, 'codigo' => 'ocupado', 'error' => 'La fecha u hora elegida no está disponible.'], 409);
        }

        $c = is_array($in['cliente'] ?? null) ? $in['cliente'] : [];
        $v = is_array($in['vehiculo'] ?? null) ? $in['vehiculo'] : [];
        $cliente = ['nombre' => texto($c['nombre'] ?? '', 80), 'telefono' => texto($c['telefono'] ?? '', 20), 'correo' => texto($c['correo'] ?? '', 120)];
        $vehiculo = ['marca' => texto($v['marca'] ?? '', 40), 'modelo' => texto($v['modelo'] ?? '', 40), 'anio' => texto($v['anio'] ?? '', 4), 'placa' => strtoupper(texto($v['placa'] ?? '', 12))];
        if (mb_strlen($cliente['nombre']) < 3 || strlen(preg_replace('/\D/', '', $cliente['telefono'])) < 7
            || !filter_var($cliente['correo'], FILTER_VALIDATE_EMAIL) || $vehiculo['marca'] === '' || $vehiculo['modelo'] === ''
            || !preg_match('/^\d{4}$/', $vehiculo['anio']) || strlen($vehiculo['placa']) < 4) {
            responder(['ok' => false, 'error' => 'Revisa tus datos: hay campos incompletos o no válidos.'], 422);
        }

        $sintomas = [];
        foreach ((array)($in['sintomas'] ?? []) as $x) { $t = texto($x, 60); if ($t !== '') $sintomas[] = $t; }
        $sintomas = array_slice(array_unique($sintomas), 0, 12);

        $precio = (float)$s['precio'];
        $porcentaje = (float)$R['porcentajeAdelanto'];
        $reserva = [
            'codigo' => '', 'servicio' => $s['id'], 'servicioNombre' => $s['nombre'],
            'sintomas' => $sintomas, 'otroSintoma' => texto($in['otroSintoma'] ?? '', 500),
            'fecha' => $fecha, 'hora' => $hora, 'cliente' => $cliente, 'vehiculo' => $vehiculo,
            'precio' => $precio, 'porcentaje' => $porcentaje, 'adelanto' => round($precio * $porcentaje / 100, 2),
            'estado' => 'en_pago', 'pagado' => false, 'pagoReportado' => false,
        ];
        $cli = clienteActual();
        if ($cli) $reserva['clienteId'] = $cli['codigo'];

        // Pagos vencidos de este mismo turno: se confirma si alguno se pagó y se anulan sus QR.
        depurarReservasVencidas();
        $vencidos = conReservas(fn(array $l) => array_column(array_filter($l, fn($x) => reservaVencida($x, time())
            && $x['fecha'] === $fecha && $x['hora'] === $hora && !empty($x['qrIds'])), 'codigo'));
        foreach ($vencidos as $v) liberarTurno($v);

        $resultado = conReservas(function (array &$l) use (&$reserva) {
            if (turnoTomado($l, $reserva)) return false;
            $creada = time();
            $reserva['creada'] = date('c', $creada);
            $reserva['venceEn'] = $creada + SEGUNDOS_RETENCION;
            $reserva['codigo'] = codigoNuevo('AM-', array_column($l, 'codigo'));
            $l[] = $reserva;
            return true;
        }, true);
        if (!$resultado) responder(['ok' => false, 'codigo' => 'ocupado', 'error' => 'Esa hora ya está reservada o alguien la está pagando ahora.'], 409);
        // Sin correos todavía: se envían cuando el pago se confirma (marcarPagado).
        responder(['ok' => true, 'reserva' => publica($reserva), 'metodos' => metodosPago()]);

    case 'liberar': // El cliente deja el pago para elegir otro horario
        if ($metodo !== 'POST') responder(['ok' => false, 'error' => 'Método no permitido.'], 405);
        $codigo = strtoupper(texto($in['codigo'] ?? '', 12));
        if (liberarTurno($codigo)) responder(['ok' => true, 'pagado' => true, 'registro' => publica(buscarRegistro('reservas', $codigo))]);
        responder(['ok' => true, 'pagado' => false]);

    case 'estado':
    case 'pagado':
        verificarSesion($in);
        depurarReservasVencidas();
        $codigo = texto($in['codigo'] ?? '', 12);
        $nuevo = texto($in['estado'] ?? '', 12);
        if ($accion === 'estado' && !in_array($nuevo, ['pendiente', 'confirmada', 'cancelada', 'completada'], true)) {
            responder(['ok' => false, 'error' => 'Estado no válido.'], 422);
        }
        $r = conReservas(function (array &$l) use ($codigo, $accion, $nuevo, $in) {
            foreach ($l as &$x) {
                if ($x['codigo'] !== $codigo || $x['estado'] === 'en_pago' || reservaVencida($x, time())) continue;
                if ($accion === 'estado') {
                    if ($nuevo !== 'cancelada' && !ocupaTurno($x) && turnoTomado($l, $x)) return 'ocupada';
                    $x['estado'] = $nuevo;
                } else {
                    $x['pagado'] = (bool)($in['pagado'] ?? false);
                    if ($x['pagado'] && empty($x['pago'])) $x['pago'] = ['metodo' => 'manual', 'referencia' => 'Marcado en el panel', 'monto' => $x['adelanto'], 'fecha' => date('c')];
                    if ($x['pagado'] && $x['estado'] === 'pendiente') $x['estado'] = 'confirmada';
                }
                $x['actualizada'] = date('c');
                return $x;
            }
            return null;
        }, true);
        if ($r === 'ocupada') responder(['ok' => false, 'error' => 'Esa hora ya fue tomada por otra reserva.'], 409);
        if (!$r) responder(['ok' => false, 'error' => 'Reserva no encontrada.'], 404);

        $correo = false;
        $taller = correoTaller();
        if ($accion === 'estado' && $nuevo === 'confirmada') {
            $correo = enviarCorreo($r['cliente']['correo'], 'Reserva ' . $r['codigo'] . ' confirmada',
                '<p>Hola ' . htmlspecialchars($r['cliente']['nombre']) . ', tu reserva está <b>confirmada</b>. ¡Te esperamos!</p>' . tablaReserva($r), $taller);
        } elseif ($accion === 'estado' && $nuevo === 'cancelada') {
            $correo = enviarCorreo($r['cliente']['correo'], 'Reserva ' . $r['codigo'] . ' cancelada',
                '<p>Hola ' . htmlspecialchars($r['cliente']['nombre']) . ', tu reserva fue <b>cancelada</b>. Si pagaste un adelanto, te contactaremos para la devolución o reprogramación según nuestra política.</p>' . tablaReserva($r), $taller);
        }
        responder(['ok' => true, 'correoEnviado' => $correo]);

    default:
        responder(['ok' => false, 'error' => 'Acción no válida.'], 400);
}
