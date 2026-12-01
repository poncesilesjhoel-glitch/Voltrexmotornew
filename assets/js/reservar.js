/* =====================================================================
   Sistema de reservas (reservar.html)
   El turno se aparta unos minutos mientras el cliente paga. La reserva
   se genera solo cuando el pago se confirma. Sin el backend PHP (api/)
   no se puede pagar y, por lo tanto, tampoco reservar.
   ===================================================================== */
(function () {
  "use strict";

  var CLAVE_LOCAL = "automax_reservas";
  var SINTOMAS = [
    "Ruidos al frenar", "Vibración al manejar", "Luz de check engine encendida", "Humo",
    "Pérdida de aceite o líquido", "No enciende", "Sobrecalentamiento",
    "Aire acondicionado no enfría", "Dirección dura", "Falla eléctrica (luces, tablero, arranque)", "Otro"
  ];
  var MESES = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"];
  var DIAS = ["Do", "Lu", "Ma", "Mi", "Ju", "Vi", "Sá"];

  var R = null;          // configuración de reservas.json
  var hayApi = false;
  var paso = 1;
  var estado = { servicio: null, sintomas: [], otroSintoma: "", fecha: null, hora: null };
  var mesVista = null;   // Date del primer día del mes visible

  var $ = function (id) { return document.getElementById(id); };

  /* ---------- Utilidades de fecha ---------- */
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function iso(d) { return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()); }
  function aMin(h) { var p = h.split(":"); return +p[0] * 60 + +p[1]; }
  function aHora(m) { return pad(Math.floor(m / 60)) + ":" + pad(m % 60); }
  function hoy() { var d = new Date(); d.setHours(0, 0, 0, 0); return d; }
  function limite() { var d = hoy(); d.setDate(d.getDate() + (R.diasMaximosAnticipacion || 45)); return d; }
  function fechaLarga(s) {
    var p = s.split("-"); var d = new Date(+p[0], +p[1] - 1, +p[2]);
    return d.toLocaleDateString("es", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
  }

  function diaHabil(d) {
    return R.diasLaborables.indexOf(d.getDay()) > -1 && R.feriados.indexOf(iso(d)) === -1 && d >= hoy() && d <= limite();
  }

  function turnosDelDia(fechaIso) {
    var lista = [];
    var ini = aMin(R.horaApertura), fin = aMin(R.horaCierre), dur = R.duracionMinutos;
    var esHoy = fechaIso === iso(new Date());
    var ahora = new Date(); var minAhora = ahora.getHours() * 60 + ahora.getMinutes() + 60; // 1 h de margen
    for (var m = ini; m + dur <= fin; m += dur) {
      var choca = (R.pausas || []).some(function (p) { return m < aMin(p.hasta) && m + dur > aMin(p.desde); });
      if (choca) continue;
      if (esHoy && m < minAhora) continue;
      lista.push(aHora(m));
    }
    return lista;
  }

  /* ---------- Almacenamiento local (modo sin backend) ---------- */
  function locales() { try { return JSON.parse(localStorage.getItem(CLAVE_LOCAL)) || []; } catch (e) { return []; } }

  function ocupados(fechaIso) {
    if (hayApi) {
      return TY.api("reservas.php", { accion: "ocupados", fecha: fechaIso }, "GET")
        .then(function (r) { return r.ok ? r.horas : []; })
        .catch(function () { return []; });
    }
    return Promise.resolve(locales().filter(function (x) { return x.fecha === fechaIso && x.estado !== "cancelada"; }).map(function (x) { return x.hora; }));
  }


  /* ---------- Pintado de pasos ---------- */
  function pintarServicios() {
    var params = new URLSearchParams(location.search);
    var pre = params.get("servicio");
    $("servicios").innerHTML = R.servicios.map(function (s) {
      return '<div class="opcion"><input type="radio" name="servicio" id="s-' + s.id + '" value="' + s.id + '"' + (pre === s.id ? " checked" : "") + '>' +
        '<label for="s-' + s.id + '"><b>' + TY.escapar(s.nombre) + "<span>" + TY.moneda(s.precio) + "</span></b><small>" + TY.escapar(s.descripcion) + "</small></label></div>";
    }).join("");
    if (pre) estado.servicio = servicioPorId(pre);
    $("servicios").addEventListener("change", function (e) {
      estado.servicio = servicioPorId(e.target.value);
      limpiarMsg(); pintarResumen();
    });
  }

  function servicioPorId(id) { return R.servicios.filter(function (s) { return s.id === id; })[0] || null; }

  function pintarSintomas() {
    $("sintomas").innerHTML = SINTOMAS.map(function (t, i) {
      return '<label class="sintoma"><input type="checkbox" value="' + TY.escapar(t) + '" id="sin-' + i + '"> <span>' + TY.escapar(t) + "</span></label>";
    }).join("");
    $("sintomas").addEventListener("change", function () {
      estado.sintomas = Array.prototype.map.call($("sintomas").querySelectorAll("input:checked"), function (c) { return c.value; });
      $("otro-sintoma-campo").hidden = estado.sintomas.indexOf("Otro") === -1;
      pintarResumen();
    });
    $("otro-sintoma").addEventListener("input", function (e) { estado.otroSintoma = e.target.value; });
  }

  function primerDiaHabil() {
    var d = hoy();
    for (var i = 0; i < 60; i++) {
      if (diaHabil(d) && turnosDelDia(iso(d)).length) return d;
      d.setDate(d.getDate() + 1);
    }
    return hoy();
  }

  function pintarCalendario() {
    var y = mesVista.getFullYear(), m = mesVista.getMonth();
    $("mes-titulo").textContent = MESES[m] + " " + y;
    var primero = new Date(y, m, 1);
    var desplaz = (primero.getDay() + 6) % 7; // semana inicia en lunes
    var diasMes = new Date(y, m + 1, 0).getDate();
    var html = [1, 2, 3, 4, 5, 6, 0].map(function (d) { return '<div class="calendario__dia-sem" aria-hidden="true">' + DIAS[d] + "</div>"; }).join("");
    for (var i = 0; i < desplaz; i++) html += '<span class="dia vacio-dia" aria-hidden="true"></span>';
    var hoyIso = iso(new Date());
    for (var d = 1; d <= diasMes; d++) {
      var f = new Date(y, m, d);
      var fi = iso(f);
      var hab = diaHabil(f) && turnosDelDia(fi).length > 0;
      html += '<button type="button" class="dia' + (fi === hoyIso ? " hoy" : "") + '" data-fecha="' + fi + '"' +
        (hab ? "" : " disabled") + ' aria-pressed="' + (estado.fecha === fi) + '" aria-label="' + fechaLarga(fi) + (hab ? "" : " (no disponible)") + '">' + d + "</button>";
    }
    $("calendario").innerHTML = html;
    var mesHoy = new Date(hoy().getFullYear(), hoy().getMonth(), 1);
    var lim = limite();
    $("mes-ant").disabled = mesVista <= mesHoy;
    $("mes-sig").disabled = new Date(y, m + 1, 1) > lim;
  }

  function activarBrujula() {
    var brujula = document.querySelector(".calendario__brujula");
    if (!brujula) return;
    var calendario = brujula.closest(".calendario");
    var sinMovimiento = window.matchMedia("(prefers-reduced-motion: reduce)");
    var rumbo = 0;

    function orientar(direccion) {
      var giro = ((direccion - rumbo + 180) % 360 + 360) % 360 - 180;
      rumbo += giro;
      brujula.style.setProperty("--rumbo", rumbo + "deg");
    }

    calendario.addEventListener("pointermove", function (ev) {
      if (ev.pointerType !== "mouse" || sinMovimiento.matches) return;
      var caja = brujula.getBoundingClientRect();
      var x = ev.clientX - (caja.left + caja.width / 2);
      var y = ev.clientY - (caja.top + caja.height / 2);
      if (Math.hypot(x, y) > 8) orientar(Math.atan2(x, -y) * 180 / Math.PI);
    });
    calendario.addEventListener("pointerleave", function () { orientar(0); });
    sinMovimiento.addEventListener("change", function () { orientar(0); });
  }

  function pintarHoras() {
    var cont = $("horas");
    if (!estado.fecha) { $("horas-titulo").textContent = "Selecciona un día"; cont.innerHTML = ""; return; }
    $("horas-titulo").textContent = fechaLarga(estado.fecha);
    cont.innerHTML = '<p class="vacio" style="grid-column:1/-1;padding:10px">Cargando horarios…</p>';
    var fechaPedida = estado.fecha;
    ocupados(fechaPedida).then(function (tomadas) {
      if (fechaPedida !== estado.fecha) return;
      var turnos = turnosDelDia(fechaPedida);
      if (estado.hora && tomadas.indexOf(estado.hora) > -1) estado.hora = null;
      if (!turnos.length) { cont.innerHTML = '<p class="vacio" style="grid-column:1/-1">No quedan horarios para este día.</p>'; return; }
      cont.innerHTML = turnos.map(function (h) {
        var ocupado = tomadas.indexOf(h) > -1;
        return '<button type="button" class="hora" data-hora="' + h + '"' + (ocupado ? " disabled" : "") +
          ' aria-pressed="' + (estado.hora === h) + '" aria-label="' + h + (ocupado ? " ocupado" : " disponible") + '">' + h + "</button>";
      }).join("");
      pintarResumen();
    });
  }

  function pintarResumen() {
    var s = estado.servicio;
    var filas = [];
    filas.push(["Servicio", s ? TY.escapar(s.nombre) : "—"]);
    if (estado.sintomas.length) filas.push(["Síntomas", TY.escapar(estado.sintomas.join(", "))]);
    filas.push(["Fecha", estado.fecha ? fechaLarga(estado.fecha) : "—"]);
    filas.push(["Hora", estado.hora ? estado.hora + " (" + R.duracionMinutos + " min)" : "—"]);
    var form = $("form-reserva");
    if (form.marca.value || form.modelo.value) filas.push(["Vehículo", TY.escapar([form.marca.value, form.modelo.value, form.anio.value].filter(Boolean).join(" ")) + (form.placa.value ? " · " + TY.escapar(form.placa.value.toUpperCase()) : "")]);
    var html = filas.map(function (f) { return "<div><dt>" + f[0] + "</dt><dd>" + f[1] + "</dd></div>"; }).join("");
    if (s) {
      var adelanto = calcAdelanto(s.precio);
      html += "<div><dt>Costo de la revisión</dt><dd>" + TY.moneda(s.precio) + "</dd></div>" +
        '<div class="total"><dt>Adelanto (' + R.porcentajeAdelanto + "%)</dt><dd>" + TY.moneda(adelanto) + "</dd></div>" +
        "<div><dt>Saldo a pagar en el taller</dt><dd>" + TY.moneda(Math.round((s.precio - adelanto) * 100) / 100) + "</dd></div>";
    }
    $("resumen").innerHTML = html;
  }

  function calcAdelanto(precio) { return Math.round(precio * R.porcentajeAdelanto) / 100; }

  /* ---------- Navegación entre pasos ---------- */
  function msg(texto, tipo) { $("reserva-msg").innerHTML = '<p class="mensaje mensaje--' + (tipo || "error") + '">' + TY.escapar(texto) + "</p>"; }
  function limpiarMsg() { $("reserva-msg").innerHTML = ""; }

  function validarPaso(n) {
    if (n === 1 && !estado.servicio) { msg("Elige un servicio para continuar."); return false; }
    if (n === 2 && estado.sintomas.indexOf("Otro") > -1 && !estado.otroSintoma.trim()) { msg("Describe el síntoma que marcaste como «Otro»."); $("otro-sintoma").focus(); return false; }
    if (n === 3 && (!estado.fecha || !estado.hora)) { msg("Selecciona un día y una hora disponibles."); return false; }
    if (n === 4) {
      var f = $("form-reserva"), malo = null;
      var reglas = {
        nombre: function (v) { return v.length >= 3; },
        telefono: function (v) { return v.replace(/\D/g, "").length >= 7; },
        correo: function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v); },
        marca: function (v) { return v.length >= 2; },
        modelo: function (v) { return v.length >= 1; },
        anio: function (v) { var a = +v; return a >= 1950 && a <= new Date().getFullYear() + 1; },
        placa: function (v) { return v.replace(/[^a-z0-9]/gi, "").length >= 4; }
      };
      Object.keys(reglas).forEach(function (k) {
        var ok = reglas[k](f[k].value.trim());
        f[k].setAttribute("aria-invalid", ok ? "false" : "true");
        if (!ok && !malo) malo = f[k];
      });
      if (malo) { msg("Revisa los campos marcados en rojo."); malo.focus(); return false; }
    }
    return true;
  }

  function irA(n) {
    paso = n;
    document.querySelectorAll(".paso").forEach(function (p) { p.classList.toggle("activo", +p.getAttribute("data-paso") === n); });
    document.querySelectorAll("#indicador li").forEach(function (li, i) {
      li.classList.toggle("activo", i + 1 === n);
      li.classList.toggle("hecho", i + 1 < n);
      if (i + 1 === n) li.setAttribute("aria-current", "step"); else li.removeAttribute("aria-current");
    });
    $("btn-atras").hidden = n === 1;
    $("btn-siguiente").hidden = n === 5;
    $("btn-pagar").hidden = n !== 5;
    limpiarMsg();
    pintarResumen();
    if (n === 3) { pintarCalendario(); pintarHoras(); }
    var t = document.querySelector('.paso[data-paso="' + n + '"] .paso__titulo');
    if (t) { t.setAttribute("tabindex", "-1"); t.focus({ preventScroll: true }); }
    document.getElementById("indicador").scrollIntoView({ behavior: "smooth", block: "start" });
  }

  /* ---------- Vehículos de las reservas del cliente con sesión ---------- */
  var CAMPOS_VEHICULO = ["marca", "modelo", "anio", "placa"];

  function cargarVehiculos() {
    if (!hayApi || !TY.cliente || !TY.cliente.token()) return;
    // El servidor solo devuelve las reservas de la cuenta que inició sesión.
    TY.api("clientes.php", { accion: "perfil" }).then(function (r) {
      if (!r.ok) return;
      var vistas = {};
      var vehiculos = (r.reservas || []).map(function (x) { return x.vehiculo; }).filter(function (v) {
        var placa = String((v && v.placa) || "").replace(/[^a-z0-9]/gi, "").toUpperCase();
        if (!placa || vistas[placa]) return false;
        vistas[placa] = true; // Llegan de la más reciente a la más antigua.
        return true;
      });
      if (!vehiculos.length) return;
      var lista = $("r-vehiculo"), f = $("form-reserva");
      lista.innerHTML = '<option value="">Otro vehículo (escribir los datos)</option>' + vehiculos.map(function (v, i) {
        return '<option value="' + i + '">' + TY.escapar([v.marca, v.modelo, v.anio].filter(Boolean).join(" ") + " · " + v.placa) + "</option>";
      }).join("");
      lista.addEventListener("change", function () {
        var v = lista.value === "" ? {} : vehiculos[+lista.value];
        CAMPOS_VEHICULO.forEach(function (k) {
          f[k].value = v[k] || "";
          f[k].removeAttribute("aria-invalid");
        });
        limpiarMsg();
        pintarResumen();
      });
      // Si corrige un dato a mano, la lista deja de indicar el vehículo guardado.
      CAMPOS_VEHICULO.forEach(function (k) {
        f[k].addEventListener("input", function () { lista.value = ""; });
      });
      $("campo-vehiculo").hidden = false;
    }).catch(function () { /* Sin la lista, los datos se escriben a mano. */ });
  }

  /* ---------- Crear la reserva y pagar ---------- */
  function datosReserva() {
    var f = $("form-reserva");
    return {
      servicio: estado.servicio.id,
      sintomas: estado.sintomas,
      otroSintoma: estado.otroSintoma.trim(),
      fecha: estado.fecha,
      hora: estado.hora,
      cliente: { nombre: f.nombre.value.trim(), telefono: f.telefono.value.trim(), correo: f.correo.value.trim() },
      vehiculo: { marca: f.marca.value.trim(), modelo: f.modelo.value.trim(), anio: f.anio.value.trim(), placa: f.placa.value.trim().toUpperCase() }
    };
  }

  function pagar() {
    if (!hayApi) { msg("El pago en línea no está disponible en este momento. Escríbenos por WhatsApp para reservar."); return; }
    if (!$("acepto-politica").checked) { msg("Debes aceptar la política de cancelación y los términos para continuar."); return; }
    var boton = $("btn-pagar");
    boton.disabled = true;
    var textoOriginal = boton.innerHTML;
    boton.textContent = "Procesando…";
    var datos = datosReserva();

    // Si en esta pestaña quedó un pago a medias, el servidor libera ese turno primero.
    var anterior = null;
    try { anterior = JSON.parse(sessionStorage.getItem("automax_ultima")); } catch (e) { /* nada */ }

    TY.api("reservas.php", Object.assign({ accion: "crear", reemplaza: anterior ? anterior.codigo : "" }, datos)).then(function (r) {
      if (!r.ok) {
        if (r.codigo === "ocupado") { estado.hora = null; irA(3); msg((r.error || "Esa hora ya no está disponible.") + " Elige otra, por favor."); }
        else msg(r.error || "No pudimos registrar la reserva. Inténtalo de nuevo.");
        return;
      }
      var reserva = r.reserva;
      try { sessionStorage.setItem("automax_ultima", JSON.stringify(reserva)); } catch (e) { /* nada */ }
      try { history.replaceState(null, "", "reservar.html?codigo=" + encodeURIComponent(reserva.codigo)); } catch (e) { /* nada */ }
      mostrarConfirmacion(reserva, r.metodos || []);
    }).catch(function () {
      msg("Error de conexión. Revisa tu internet e inténtalo de nuevo.");
    }).then(function () {
      boton.disabled = false; boton.innerHTML = textoOriginal;
    });
  }

  /* Vuelve a elegir horario conservando lo que el cliente ya escribió */
  function olvidarIntento(codigo) {
    try {
      var guardada = JSON.parse(sessionStorage.getItem("automax_ultima"));
      if (guardada && guardada.codigo === codigo) sessionStorage.removeItem("automax_ultima");
    } catch (e) { /* El navegador no permite el almacenamiento. */ }
  }

  function elegirOtroHorario(texto) {
    if (!estado.servicio) { location.href = "reservar.html"; return; }
    try { history.replaceState(null, "", "reservar.html"); } catch (e) { /* nada */ }
    $("confirmada").hidden = true;
    $("flujo").hidden = false;
    estado.hora = null;
    irA(3);
    if (texto) msg(texto, "info");
  }

  function filasConfirmacion(x, pagado) {
    var pago = x.pago || {};
    var filas = [
      ["Servicio", x.servicioNombre],
      ["Fecha", fechaLarga(x.fecha)],
      ["Hora", x.hora],
      ["Cliente", x.cliente.nombre],
      ["Vehículo", [x.vehiculo.marca, x.vehiculo.modelo, x.vehiculo.anio].filter(Boolean).join(" ")],
      ["Costo de la revisión", TY.moneda(x.precio)],
      [pagado ? "Adelanto pagado" : "Adelanto (" + x.porcentaje + "%)", TY.moneda(pagado && pago.monto != null ? pago.monto : x.adelanto)],
      ["Saldo en el taller", TY.moneda(Math.round((x.precio - x.adelanto) * 100) / 100)]
    ];
    if (pagado && pago.fecha) filas.push(["Fecha y hora del pago", TY.pagos.horaPago(pago.fecha)]);
    if (!pagado && x.sintomas && x.sintomas.length) filas.splice(1, 0, ["Síntomas", x.sintomas.join(", ") + (x.otroSintoma ? " (" + x.otroSintoma + ")" : "")]);
    return filas;
  }

  function mostrarConfirmacion(x, metodos) {
    $("flujo").hidden = true;
    var c = $("confirmada");
    c.hidden = false;
    var placa = x.vehiculo.placa;
    $("conf-placa").textContent = placa;
    var enPago = x.estado === "en_pago" || x.segundos != null;
    $("conf-titulo").textContent = enPago ? "Paga para generar tu reserva" : "Reserva registrada";
    $("conf-texto").textContent = enPago
      ? "Todavía no tienes una reserva: se generará cuando se confirme tu pago. Mientras tanto, apartamos tu horario."
      : "Al llegar al taller, presenta la placa de tu vehículo.";
    $("conf-imprimir").hidden = true;
    $("conf-recibo").innerHTML = "";
    $("conf-correo").textContent = "";
    c.classList.remove("es-comprobante");
    c.classList.toggle("en-pago", enPago);

    function mostrarResumen(pagado) {
      var filas = filasConfirmacion(x, pagado);
      $("conf-resumen").innerHTML = filas.map(function (f) {
        return "<div><dt>" + TY.escapar(f[0]) + "</dt><dd>" + TY.escapar(f[1]) + "</dd></div>";
      }).join("");
      var texto = "Hola " + TY.negocio.nombre + ", " + (pagado ? "envío mi comprobante de pago." : "hice una reserva.") + "\nPlaca: " + placa + "\n" +
        filas.map(function (f) { return f[0] + ": " + f[1]; }).join("\n") +
        "\nTeléfono: " + x.cliente.telefono + "\nCorreo: " + x.cliente.correo;
      var wa = TY.enlaceWhatsApp(texto);
      var enlace = $("conf-wa");
      enlace.hidden = !wa || (!pagado && enPago);
      enlace.textContent = pagado ? "Enviar comprobante por WhatsApp" : "Enviar reserva por WhatsApp";
      if (wa) { enlace.href = wa; enlace.target = "_blank"; enlace.rel = "noopener"; }
    }

    var cont = $("conf-pago");
    var otro = $("conf-liberar");
    otro.hidden = !enPago;
    otro.disabled = false;
    otro.onclick = function () {
      otro.disabled = true;
      TY.api("reservas.php", { accion: "liberar", codigo: x.codigo }).then(function (r) {
        if (r.pagado) { detenerPago(); confirmadaOk(r.registro); return; } // Pagó justo antes de salir
        if (!r.ok) throw new Error();
        detenerPago();
        olvidarIntento(x.codigo);
        elegirOtroHorario("");
      }).catch(function () { otro.disabled = false; TY.aviso("Error de conexión. Inténtalo de nuevo."); });
    };
    function detenerPago() {
      var caja = $("conf-pago-caja");
      if (caja && caja._detener) caja._detener();
    }
    function vencio() {
      olvidarIntento(x.codigo);
      otro.hidden = true;
      $("conf-titulo").textContent = "Se terminó el tiempo para pagar";
      $("conf-texto").textContent = "Tu horario quedó libre. Elige otro horario para continuar.";
      cont.innerHTML = '<p class="mensaje mensaje--info">No pagues el QR anterior. Si ya lo pagaste, vuelve a abrir esta página en unos minutos: el sitio lo comprobará. Si no aparece, escríbenos antes de pagar otra vez.</p>' +
        '<p><button type="button" class="btn btn--primario" id="conf-reintentar">Elegir horario otra vez</button></p>';
      $("conf-reintentar").onclick = function () { elegirOtroHorario(""); };
    }
    function confirmadaOk(registro) {
      if (registro) x = registro;
      var reprogramar = x.estado === "por_reprogramar";
      otro.hidden = true;
      c.classList.remove("en-pago");
      c.classList.add("es-comprobante");
      $("conf-titulo").textContent = reprogramar ? "Pago recibido" : "¡Reserva confirmada!";
      $("conf-texto").textContent = reprogramar ? "" : "Al llegar al taller, presenta la placa de tu vehículo.";
      cont.innerHTML = reprogramar
        ? '<p class="mensaje mensaje--info">Tu pago llegó cuando tu horario ya no estaba disponible. Te contactaremos para reprogramar tu turno o devolverte el dinero.</p>'
        : '<p class="mensaje mensaje--ok">Recibimos tu pago y generamos tu reserva.</p>';
      $("conf-recibo").innerHTML = TY.pagos.recibo("reserva", x);
      $("conf-imprimir").hidden = false;
      $("conf-correo").textContent = "Imprime o guarda tu recibo en PDF. También puedes volver a verlo con el enlace de esta página.";
      mostrarResumen(true);
      c.focus({ preventScroll: true });
    }
    if (!x.pagado || x.estado === "cancelada" || x.estado === "cancelado") mostrarResumen(false);
    if (x.estado === "cancelada" || x.estado === "cancelado") {
      $("conf-titulo").textContent = "Reserva cancelada";
      $("conf-texto").textContent = "";
      cont.innerHTML = '<p class="mensaje mensaje--error">Esta reserva fue cancelada. Si necesitas ayuda, escríbenos.</p>';
    } else if (x.pagado) {
      confirmadaOk();
    } else if (x.pagoReportado) {
      cont.innerHTML = '<p class="mensaje mensaje--info">Recibimos tu aviso de pago. Lo estamos verificando y te confirmaremos pronto.</p>';
    } else if (hayApi && enPago && !x.segundos) {
      // Volvió después del plazo: quizá pagó antes de cerrar la página.
      cont.innerHTML = '<p class="mensaje mensaje--info"><span class="giro"></span> Comprobando tu pago…</p>';
      TY.api("pago.php", { accion: "verificar", tipo: "reserva", codigo: x.codigo }).then(function (r) {
        if (r.pagado) confirmadaOk(r.registro); else vencio();
      }).catch(function () { cont.innerHTML = '<p class="mensaje mensaje--error">Error de conexión. Recarga la página para comprobar tu pago.</p>'; });
    } else if (hayApi) {
      cont.innerHTML = '<p class="conf-pago__titulo"><strong>' + (enPago ? "Paga el adelanto:" : "Paga el adelanto para confirmar tu reserva:") + '</strong></p><div id="conf-pago-caja"></div>';
      var caja = $("conf-pago-caja");
      TY.cargarDatos().then(function (d) {
        if (!caja.isConnected) return;
        TY.pagos.mostrar(caja, {
          tipo: "reserva", codigo: x.codigo, monto: x.adelanto, metodos: metodos, qrFijo: d.pagos && d.pagos.qrFijo,
          segundos: x.segundos, alPagar: confirmadaOk, alVencer: vencio,
          alReportar: function () {
            otro.hidden = true;
            c.classList.remove("en-pago");
            $("conf-titulo").textContent = "Pago en revisión";
            $("conf-texto").textContent = "El taller comprobará tu pago y confirmará tu reserva.";
          }
        });
      });
    } else {
      var fija = TY.cfg.DLOCAL_PAYMENT_URL || "";
      cont.innerHTML = fija
        ? '<p class="mensaje mensaje--info">Para confirmar tu turno, paga el adelanto de <strong>' + TY.moneda(x.adelanto) + "</strong> e indica tu código <strong>" + TY.escapar(x.codigo) + '</strong>.</p><p><a class="btn btn--primario" href="' + TY.escapar(fija) + '" target="_blank" rel="noopener">Pagar adelanto</a></p>'
        : '<p class="mensaje mensaje--info">Tu turno queda apartado. Te contactaremos para coordinar el pago del adelanto de <strong>' + TY.moneda(x.adelanto) + "</strong>.</p>";
    }

    c.focus();
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  /* Ver una reserva o volver del pago: reservar.html?codigo=AM-XXXXXX[&pago=ok] */
  function revisarRetorno() {
    var p = new URLSearchParams(location.search);
    var codigo = p.get("codigo");
    if (!codigo) return false;
    var guardada = null;
    try { guardada = JSON.parse(sessionStorage.getItem("automax_ultima")); } catch (e) { /* nada */ }
    var obtener = hayApi
      ? TY.api("reservas.php", { accion: "consultar", codigo: codigo }, "GET")
      : Promise.resolve(guardada && guardada.codigo === codigo ? { reserva: guardada, metodos: [] } : null);
    obtener.then(function (r) {
      if (!r) return;
      if (r.ok === false) {
        if (!r.noEncontrada) { msg(r.error || "No pudimos consultar este turno."); return; }
        olvidarIntento(codigo);
        msg("El turno de este enlace ya no está disponible. Si ya pagaste, consulta al taller con tu código antes de hacer otro pago.", "info");
        return;
      }
      var x = r.reserva;
      if (!x.pagado && p.get("pago") === "ok") {
        mostrarConfirmacion(x, []);
        $("conf-liberar").hidden = true;
        $("conf-pago").innerHTML = '<p class="mensaje mensaje--info"><span class="giro"></span> Estamos confirmando tu pago con la tarjeta. Esto tarda unos segundos…</p>';
        var n = 0, t = setInterval(function () {
          TY.api("reservas.php", { accion: "consultar", codigo: codigo }, "GET").then(function (q) {
            if (q.ok && q.reserva.pagado) { clearInterval(t); mostrarConfirmacion(q.reserva, []); }
            else if (++n > 20) { clearInterval(t); $("conf-pago").innerHTML = '<p class="mensaje mensaje--info">Tu pago está en verificación. Te enviaremos la confirmación por correo.</p>'; }
          });
        }, 3000);
        return;
      }
      mostrarConfirmacion(x, r.metodos || []);
    }).catch(function () { msg("No pudimos consultar este turno. Revisa tu conexión."); });
    return true;
  }

  /* ---------- Inicio ---------- */
  document.addEventListener("DOMContentLoaded", function () {
    Promise.all([TY.cargarReservas(), TY.apiDisponible()]).then(function (res) {
      R = res[0]; hayApi = res[1];
      if (revisarRetorno()) { /* se muestra la reserva al volver del pago */ }
      pintarServicios();
      pintarSintomas();
      var dc = TY.cliente && TY.cliente.token() ? TY.cliente.datos() : null;
      if (dc) {
        var fr = $("form-reserva");
        fr.nombre.value = dc.nombre || ""; fr.telefono.value = dc.telefono || ""; fr.correo.value = dc.correo || "";
      }
      cargarVehiculos();
      mesVista = primerDiaHabil(); mesVista = new Date(mesVista.getFullYear(), mesVista.getMonth(), 1);
      pintarResumen();

      $("btn-siguiente").addEventListener("click", function () { if (validarPaso(paso)) irA(paso + 1); });
      $("btn-atras").addEventListener("click", function () { irA(paso - 1); });
      $("btn-pagar").addEventListener("click", pagar);
      $("form-reserva").addEventListener("input", function (e) {
        if (e.target.name) { e.target.removeAttribute("aria-invalid"); if (paso === 4) pintarResumen(); }
      });
      $("form-reserva").addEventListener("submit", function (e) { e.preventDefault(); });

      activarBrujula();
      $("mes-ant").addEventListener("click", function () { mesVista = new Date(mesVista.getFullYear(), mesVista.getMonth() - 1, 1); pintarCalendario(); });
      $("mes-sig").addEventListener("click", function () { mesVista = new Date(mesVista.getFullYear(), mesVista.getMonth() + 1, 1); pintarCalendario(); });
      $("calendario").addEventListener("click", function (e) {
        var b = e.target.closest(".dia"); if (!b || b.disabled) return;
        estado.fecha = b.getAttribute("data-fecha"); estado.hora = null;
        $("calendario").querySelectorAll(".dia").forEach(function (d) { d.setAttribute("aria-pressed", d === b ? "true" : "false"); });
        limpiarMsg(); pintarHoras(); pintarResumen();
      });
      $("horas").addEventListener("click", function (e) {
        var b = e.target.closest(".hora"); if (!b || b.disabled) return;
        estado.hora = b.getAttribute("data-hora");
        $("horas").querySelectorAll(".hora").forEach(function (h) { h.setAttribute("aria-pressed", h === b ? "true" : "false"); });
        limpiarMsg(); pintarResumen();
      });
    });
  });
})();
