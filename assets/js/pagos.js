/* =====================================================================
   Pagos en línea (reservas y pedidos)
   - QR del banco: genera un QR por el monto exacto (cualquier app bancaria
     de Bolivia lo puede pagar) y detecta el pago automáticamente.
   - Binance Pay: orden en USDT que se paga con la app de Binance.
   - Tarjeta: checkout seguro de dLocal Go.
   - QR del taller: QR fijo; el cliente avisa que pagó y adjunta su
     comprobante; el taller lo valida en el panel.
   Uso: TY.pagos.mostrar(elemento, { tipo, codigo, monto, metodos, qrFijo, alPagar })
   ===================================================================== */
(function () {
  "use strict";

  var NOMBRES = {
    qr: { t: "QR (cualquier banco)", d: "Escanea con la app de tu banco. Se confirma solo.", i: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 17h4v4h-4"/>' },
    binance: { t: "Binance Pay", d: "Paga en USDT desde tu app de Binance. Se confirma solo.", i: '<path d="M12 3l3 3-3 3-3-3zM12 15l3 3-3 3-3-3zM6 9l3 3-3 3-3-3zM18 9l3 3-3 3-3-3z"/>' },
    tarjeta: { t: "Tarjeta de débito o crédito", d: "Pago seguro con dLocal Go.", i: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>' },
    qrfijo: { t: "QR del taller", d: "Paga con el QR de nuestra cuenta y envía tu comprobante.", i: '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 7h3v3H7zM14 7h3v3h-3zM7 14h3v3H7zM14 14h3v3h-3z"/>' }
  };

  function icono(p) {
    return '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + "</svg>";
  }

  /* ---------- Recibo de pago (no es una factura fiscal) ---------- */
  function horaPago(iso) {
    var d = new Date(iso);
    if (!iso || isNaN(d)) return "";
    // Siempre en hora de Bolivia, aunque el celular tenga otra zona.
    return d.toLocaleString("es-BO", { timeZone: "America/La_Paz", day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23" });
  }

  function fechaTurno(s) {
    var p = String(s).split("-");
    return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString("es", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
  }

  function recibo(tipo, x) {
    var e = TY.escapar, N = TY.negocio, p = x.pago || {};
    var esPedido = tipo === "pedido";
    var total = esPedido ? x.total : x.precio;
    var monto = p.monto != null ? p.monto : (esPedido ? x.total : x.adelanto);
    var datos = [
      ["Fecha y hora del pago", horaPago(p.fecha)],
      ["Medio de pago", p.metodo === "manual" ? "Registrado por el taller" : p.metodo],
      ["Pagado en Binance", p.cripto ? TY.usdt(p.cripto.monto) + " (1 USDT = " + TY.moneda(p.cripto.tasa) + ")" : ""],
      ["Referencia", p.metodo === "manual" ? "" : p.referencia],
      ["Cliente", x.cliente.nombre]
    ];
    var detalle;
    if (esPedido) {
      datos.push(["Entrega", x.entrega === "envio" ? "Envío a domicilio" : "Retiro en el taller"]);
      detalle = x.items.map(function (i) { return [i.cantidad + " × " + i.nombre, i.precio * i.cantidad]; });
    } else {
      datos.push(["Vehículo", [x.vehiculo.marca, x.vehiculo.modelo, x.vehiculo.anio].filter(Boolean).join(" ")]);
      datos.push(["Placa", x.vehiculo.placa]);
      if (x.estado !== "por_reprogramar") datos.push(["Turno", fechaTurno(x.fecha) + ", " + x.hora]);
      detalle = [["Adelanto del " + x.porcentaje + "% · " + x.servicioNombre, monto]];
    }
    var pie = [["Total pagado", monto, "recibo__total"]];
    if (!esPedido) {
      pie.push(["Costo del servicio", total, ""]);
      pie.push(["Saldo por pagar en el taller", Math.max(0, Math.round((total - monto) * 100) / 100), ""]);
    }
    var fila = function (f) { return '<tr class="' + (f[2] || "") + '"><th scope="row">' + e(f[0]) + "</th><td>" + e(TY.moneda(f[1])) + "</td></tr>"; };
    var linea = function (t) { return t ? "<span>" + e(t) + "</span>" : ""; };
    return '<article class="recibo" aria-label="Recibo de pago">' +
      '<header class="recibo__cab"><img src="assets/img/logo-automax-icono.svg" alt="" width="56" height="56"><div>' +
        "<strong>" + e(N.nombre) + "</strong>" +
        linea([N.titular, N.nit ? "NIT " + N.nit : ""].filter(Boolean).join(" · ")) +
        linea([N.direccion, TY.ubicacion()].filter(Boolean).join(", ")) +
        linea([N.whatsapp ? "WhatsApp +" + String(N.whatsapp).replace(/\D/g, "") : "", N.correo].filter(Boolean).join(" · ")) +
      "</div></header>" +
      '<div class="recibo__titulo"><div><h3>Recibo de pago</h3><span>N.º ' + e(x.codigo) + '</span></div><span class="recibo__sello">Pagado</span></div>' +
      '<p class="recibo__monto"><span>Monto pagado</span><strong>' + e(TY.moneda(monto)) + "</strong></p>" +
      '<dl class="recibo__datos">' + datos.filter(function (f) { return f[1]; }).map(function (f) {
        return "<div><dt>" + e(f[0]) + "</dt><dd>" + e(f[1]) + "</dd></div>";
      }).join("") + "</dl>" +
      '<table class="recibo__detalle"><thead><tr><th scope="col">Detalle</th><th scope="col">Importe</th></tr></thead>' +
        "<tbody>" + detalle.map(fila).join("") + "</tbody><tfoot>" + pie.map(fila).join("") + "</tfoot></table>" +
      '<p class="recibo__nota">Este recibo confirma tu pago y no reemplaza a la factura fiscal. Si necesitas factura, solicítala en el taller.</p>' +
      "</article>";
  }

  /* Animación mientras el banco genera el QR: los cuadros se van armando. */
  function armandoQr(texto) {
    var celdas = "";
    for (var f = 0; f < 9; f++) for (var c = 0; c < 9; c++) {
      var esquina = (f < 3 && c < 3) || (f < 3 && c > 5) || (f > 5 && c < 3);
      celdas += '<i' + (esquina ? ' class="fija"' : "") + ' style="--t:' + ((f * 7 + c * 11 + f * c) % 17) + '"></i>';
    }
    return '<div class="qr-armado" aria-hidden="true">' + celdas + '<span class="qr-armado__linea"></span></div>' +
      '<p class="pago__cargando">' + (texto || "Generando tu QR…") + "</p>";
  }

  function mostrar(cont, op) {
    var e = TY.escapar;
    var metodos = (op.metodos || []).filter(function (m) { return NOMBRES[m]; });
    var sondeo = null, reloj = null, finEn = 0, comprobandoFin = false, terminado = false;
    var sinMovimiento = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

    function detener() { if (sondeo) { clearInterval(sondeo); sondeo = null; } }
    function detenerTodo() { detener(); if (reloj) { clearInterval(reloj); reloj = null; } }

    /* Cuenta regresiva del turno apartado (solo reservas en pago) */
    function ponerTiempo(segundos) {
      if (segundos == null || terminado) return;
      var nuevoFin = Date.now() + segundos * 1000;
      finEn = finEn ? Math.min(finEn, nuevoFin) : nuevoFin;
      if (!reloj) reloj = setInterval(pintarTiempo, 1000);
      pintarTiempo();
    }
    function pintarTiempo() {
      var caja = cont.querySelector(".pago__tiempo");
      if (!caja) return;
      var q = Math.max(0, Math.ceil((finEn - Date.now()) / 1000));
      caja.hidden = false;
      caja.classList.toggle("pago__tiempo--poco", q <= 120);
      caja.querySelector("strong").textContent = Math.floor(q / 60) + ":" + ("0" + q % 60).slice(-2);
      if (q === 0 && !comprobandoFin) {
        comprobandoFin = true; // El servidor decide: confirma el pago o libera el turno.
        verificar(false).then(function () { setTimeout(function () { comprobandoFin = false; }, 5000); });
      }
    }
    function vencida() {
      if (terminado) return;
      terminado = true;
      detenerTodo();
      if (op.alVencer) op.alVencer();
    }
    function msg(texto, tipo) { cont.querySelector(".pago__msg").innerHTML = texto ? '<p class="mensaje mensaje--' + (tipo || "info") + '">' + texto + "</p>" : ""; }

    if (!metodos.length) {
      cont.innerHTML = '<div class="pago"><p class="mensaje mensaje--info">Te contactaremos para coordinar el pago de <strong>' + TY.moneda(op.monto) + "</strong>.</p></div>";
      return;
    }

    cont.innerHTML = '<div class="pago">' +
      '<p class="pago__monto">Monto a pagar <strong>' + TY.moneda(op.monto) + "</strong></p>" +
      '<p class="pago__tiempo" hidden><span>Tu horario está apartado por</span><strong></strong></p>' +
      '<div class="pago__metodos" role="group" aria-label="Elige cómo pagar">' +
        metodos.map(function (m) {
          return '<button type="button" class="pago__metodo" data-metodo="' + m + '">' + icono(NOMBRES[m].i) +
            "<span><b>" + NOMBRES[m].t + "</b><small>" + NOMBRES[m].d + "</small></span></button>";
        }).join("") +
      "</div>" +
      '<div class="pago__detalle" aria-live="polite"></div>' +
      '<div class="pago__msg" role="status"></div>' +
      "</div>";

    var detalle = cont.querySelector(".pago__detalle");

    function marcar(boton) {
      cont.querySelectorAll(".pago__metodo").forEach(function (b) { b.setAttribute("aria-pressed", b === boton ? "true" : "false"); });
    }

    function pagado(r) {
      if (terminado) return;
      terminado = true;
      detenerTodo();
      cont.innerHTML = '<div class="pago-listo" role="status"><svg viewBox="0 0 52 52" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="26" cy="26" r="23"/><path d="M15 27l8 8 15-17"/></svg>' +
        "<strong>¡Pago recibido!</strong><span>Preparando tu recibo…</span></div>";
      setTimeout(function () { if (op.alPagar) op.alPagar(r && r.registro); }, sinMovimiento ? 0 : 2000);
    }

    /* Mientras se crea un cobro no se puede empezar otro */
    function bloquear(si) {
      cont.querySelectorAll(".pago__metodo").forEach(function (b) { b.disabled = si; });
    }
    function sondear() {
      var intentos = 0;
      detener();
      sondeo = setInterval(function () {
        if (++intentos > 180) { detener(); msg("Seguimos esperando. Si ya pagaste, recarga la página para comprobarlo."); return; }
        verificar(false);
      }, 10000); // Banco Económico admite una consulta cada 10 s como mínimo.
    }
    function fallo(r, texto) {
      detalle.innerHTML = "";
      msg(e(r.error || texto), r.enProceso ? "info" : "error");
      sondear(); // Puede haber un pago anterior por confirmar
    }

    function qrBnb() {
      detener();
      detalle.innerHTML = armandoQr();
      msg("");
      bloquear(true);
      Promise.all([
        TY.api("pago.php", { accion: "iniciar", tipo: op.tipo, codigo: op.codigo, metodo: "qr" }),
        new Promise(function (ok) { setTimeout(ok, sinMovimiento ? 0 : 1400); }) // Deja ver la animación
      ]).then(function (res) {
        var r = res[0];
        if (terminado) return;
        bloquear(false);
        if (r.pagado) return pagado(r);
        if (r.vencida) return vencida();
        ponerTiempo(r.segundos);
        if (!r.ok) { fallo(r, "No se pudo generar el QR."); return; }
        detalle.innerHTML = '<div class="pago__qr">' +
          '<div class="qr-marco"><img src="' + e(r.qr) + '" alt="Código QR para pagar ' + e(TY.moneda(r.monto)) + '" width="260" height="260"><span class="qr-marco__linea" aria-hidden="true"></span></div>' +
          "<p><strong>" + TY.moneda(r.monto) + "</strong> · " + e(op.codigo) + "</p>" +
          '<a class="btn btn--borde btn--sm" href="' + e(r.qr) + '" download="QR-' + e(op.codigo) + '.png">Descargar QR</a>' +
          '<p class="pago__espera"><span class="giro"></span> Esperando el pago… esta pantalla se actualiza sola.</p>' +
          '<button type="button" class="btn btn--sm btn--borde" data-verificar>Ya pagué, verificar</button>' +
          "</div>";
        sondear();
      }).catch(function () { bloquear(false); sondear(); detalle.innerHTML = ""; msg("Error de conexión. Inténtalo de nuevo.", "error"); });
    }

    function binance() {
      detener();
      detalle.innerHTML = armandoQr("Creando tu pago en Binance…");
      msg("");
      bloquear(true);
      Promise.all([
        TY.api("pago.php", { accion: "iniciar", tipo: op.tipo, codigo: op.codigo, metodo: "binance" }),
        new Promise(function (ok) { setTimeout(ok, sinMovimiento ? 0 : 1400); })
      ]).then(function (res) {
        var r = res[0];
        if (terminado) return;
        bloquear(false);
        if (r.pagado) return pagado(r);
        if (r.vencida) return vencida();
        ponerTiempo(r.segundos);
        if (!r.ok) { fallo(r, "No se pudo crear el pago con Binance."); return; }
        var usdt = TY.usdt(r.usdt);
        detalle.innerHTML = '<div class="pago__qr">' +
          (r.imagen ? '<div class="qr-marco"><img src="' + e(r.imagen) + '" alt="Código QR de Binance Pay para pagar ' + e(usdt) + '" width="260" height="260" referrerpolicy="no-referrer"><span class="qr-marco__linea" aria-hidden="true"></span></div>' : "") +
          "<p><strong>" + e(usdt) + "</strong> · " + e(TY.moneda(r.monto)) + "</p>" +
          "<p>Tipo de cambio: 1 USDT = " + e(TY.moneda(r.tasa)) + "</p>" +
          "<p data-binance-ayuda>" + (r.imagen ? "Escanea el código con la app de <strong>Binance</strong>" + (r.app ? " o ábrela desde aquí." : ".") : "Abre Binance para completar el pago.") + "</p>" +
          (r.app ? '<a class="btn btn--primario" href="' + e(r.app) + '" target="_blank" rel="noopener noreferrer">Abrir Binance</a>' : "") +
          '<p class="pago__espera"><span class="giro"></span> Esperando el pago… esta pantalla se actualiza sola.</p>' +
          '<button type="button" class="btn btn--sm btn--borde" data-verificar>Ya pagué, verificar</button>' +
          "</div>";
        var img = detalle.querySelector(".qr-marco img");
        if (img) img.addEventListener("error", function () {
          detalle.querySelector(".qr-marco").remove();
          detalle.querySelector("[data-binance-ayuda]").textContent = r.app ? "No se pudo mostrar el código. Usa el botón para abrir Binance." : "No se pudo mostrar el código. Vuelve a elegir Binance Pay.";
        });
        sondear();
      }).catch(function () { bloquear(false); sondear(); detalle.innerHTML = ""; msg("Error de conexión. Inténtalo de nuevo.", "error"); });
    }

    function verificar(manual) {
      return TY.api("pago.php", { accion: "verificar", tipo: op.tipo, codigo: op.codigo }).then(function (r) {
        if (r.pagado) pagado(r);
        else if (r.vencida) vencida();
        else if (manual) msg("Aún no vemos el pago. Puede tardar unos segundos; volvemos a revisar automáticamente.");
      }).catch(function () { if (manual) msg("Error de conexión.", "error"); });
    }

    function tarjeta() {
      detener();
      detalle.innerHTML = '<div class="pago__cargando"><span class="giro"></span> Abriendo el pago seguro…</div>';
      msg("");
      bloquear(true);
      TY.api("pago.php", { accion: "iniciar", tipo: op.tipo, codigo: op.codigo, metodo: "tarjeta" }).then(function (r) {
        if (r.pagado) return pagado(r);
        if (r.vencida) return vencida();
        if (r.ok && r.url) { location.href = r.url; return; }
        bloquear(false);
        fallo(r, "No se pudo iniciar el pago con tarjeta.");
      }).catch(function () { bloquear(false); sondear(); detalle.innerHTML = ""; msg("Error de conexión.", "error"); });
    }

    function qrFijo() {
      detener();
      var q = op.qrFijo || {};
      detalle.innerHTML = '<div class="pago__qr">' +
        '<img src="' + e(q.imagen) + '" alt="QR de pago del taller" width="260" height="260">' +
        "<p>Paga exactamente <strong>" + TY.moneda(op.monto) + "</strong> e indica <strong>" + e(op.codigo) + "</strong> en la glosa." +
        (q.titular ? "<br>Titular: " + e(q.titular) : "") + (q.banco ? " · " + e(q.banco) : "") + "</p>" +
        '<div class="campo" style="text-align:left"><label for="comprobante-' + e(op.codigo) + '">Comprobante (foto o captura, opcional)</label>' +
        '<input type="file" id="comprobante-' + e(op.codigo) + '" accept="image/*" data-comprobante></div>' +
        '<button type="button" class="btn btn--primario" data-reportar>Ya pagué</button>' +
        "</div>";
    }

    function reportar(boton) {
      var input = cont.querySelector("[data-comprobante]");
      var archivo = input && input.files && input.files[0];
      boton.disabled = true; boton.textContent = "Enviando…";
      var prep = archivo ? TY.comprimirImagen(archivo, 1400, 0.82) : Promise.resolve("");
      prep.then(function (img) {
        return TY.api("pago.php", { accion: "reportar", tipo: op.tipo, codigo: op.codigo, comprobante: img });
      }).then(function (r) {
        if (r.pagado) return pagado(r);
        if (r.vencida) return vencida();
        if (!r.ok) throw new Error(r.error || "No se pudo enviar.");
        detenerTodo();
        terminado = true;
        detalle.innerHTML = "";
        cont.querySelector(".pago__tiempo").hidden = true;
        cont.querySelector(".pago__metodos").hidden = true;
        if (op.alReportar) op.alReportar();
        msg("✓ Recibimos tu aviso. Verificaremos el pago en nuestra cuenta y te confirmaremos por correo o WhatsApp.", "ok");
      }).catch(function (err) {
        boton.disabled = false; boton.textContent = "Ya pagué";
        msg(e(err.message || "Error de conexión."), "error");
      });
    }

    if (cont._alClic) cont.removeEventListener("click", cont._alClic);
    if (cont._detener) cont._detener();
    cont._detener = function () { terminado = true; detenerTodo(); };
    cont._alClic = function (ev) {
      var b = ev.target.closest(".pago__metodo");
      if (b) {
        marcar(b);
        var m = b.getAttribute("data-metodo");
        if (m === "qr") qrBnb();
        else if (m === "binance") binance();
        else if (m === "tarjeta") tarjeta();
        else qrFijo();
        return;
      }
      if (ev.target.closest("[data-verificar]")) verificar(true);
      var r = ev.target.closest("[data-reportar]");
      if (r) reportar(r);
    };
    cont.addEventListener("click", cont._alClic);

    ponerTiempo(op.segundos);
    if (metodos.length === 1) cont.querySelector(".pago__metodo").click();
    else { verificar(false); sondear(); } // Al volver de Binance, detecta el pago sin tener que elegir otra vez
  }

  window.TY = window.TY || {};
  TY.pagos = { mostrar: mostrar, recibo: recibo, horaPago: horaPago };
})();
