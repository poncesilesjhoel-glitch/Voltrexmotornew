/* Movimiento y lectura de las páginas públicas. */
(function () {
  "use strict";

  var movimiento = window.matchMedia("(prefers-reduced-motion: reduce)");
  var body = document.body;
  var header = document.querySelector(".header");
  var conHero = !!document.querySelector(".hero");
  var barra = document.createElement("div");
  barra.className = "progreso-lectura";
  barra.setAttribute("aria-hidden", "true");
  body.appendChild(barra);

  var arriba = document.createElement("button");
  arriba.type = "button";
  arriba.className = "arriba";
  arriba.setAttribute("aria-label", "Volver arriba");
  arriba.innerHTML = '<svg class="anillo" viewBox="0 0 50 50" aria-hidden="true"><circle cx="25" cy="25" r="23"/></svg>' +
    '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7"/></svg>';
  body.appendChild(arriba);
  var anillo = arriba.querySelector("circle");
  arriba.addEventListener("click", function () {
    window.scrollTo({ top: 0, behavior: movimiento.matches ? "auto" : "smooth" });
  });

  // Inclinación hacia el cursor y reflejo que lo sigue en las tarjetas (solo con mouse).
  var conMouse = window.matchMedia("(hover: hover) and (pointer: fine)");
  var TARJETAS = ".tarjeta, .servicio-card, .producto, .elec__item, .banda__item";
  var tarjetaActiva = null;
  var cuadroTarjeta = 0;
  var ultimoPuntero = null;

  function soltarTarjeta() {
    if (!tarjetaActiva) return;
    tarjetaActiva.classList.remove("inclinando");
    ["--rx", "--ry"].forEach(function (p) { tarjetaActiva.style.removeProperty(p); });
    tarjetaActiva = null;
  }
  function inclinar() {
    cuadroTarjeta = 0;
    var e = ultimoPuntero;
    var tarjeta = e && e.target.closest && e.target.closest(TARJETAS);
    if (tarjeta !== tarjetaActiva) soltarTarjeta();
    if (!tarjeta || movimiento.matches || !conMouse.matches) return;
    var r = tarjeta.getBoundingClientRect();
    var x = (e.clientX - r.left) / r.width;
    var y = (e.clientY - r.top) / r.height;
    tarjetaActiva = tarjeta;
    tarjeta.classList.add("inclinando");
    tarjeta.style.setProperty("--ry", ((x - .5) * 9).toFixed(2) + "deg");
    tarjeta.style.setProperty("--rx", ((.5 - y) * 7).toFixed(2) + "deg");
    tarjeta.style.setProperty("--mx", (x * 100).toFixed(1) + "%");
    tarjeta.style.setProperty("--my", (y * 100).toFixed(1) + "%");
  }
  document.addEventListener("pointermove", function (e) {
    if (e.pointerType !== "mouse") return;
    ultimoPuntero = e;
    if (!cuadroTarjeta) cuadroTarjeta = requestAnimationFrame(inclinar);
  }, { passive: true });
  document.addEventListener("pointerleave", soltarTarjeta);

  var fotograma = 0;
  function actualizarLectura() {
    fotograma = 0;
    var y = window.scrollY;
    var alto = document.documentElement.scrollHeight - window.innerHeight;
    var progreso = alto > 0 ? Math.max(0, Math.min(1, y / alto)) : 0;
    barra.style.transform = "scaleX(" + progreso + ")";
    anillo.style.strokeDashoffset = String(145 * (1 - progreso));
    arriba.classList.toggle("ver", y > 600);
    if (header) {
      header.classList.toggle("header--scroll", y > 30);
      if (conHero) header.classList.toggle("header--transparente", y <= 30);
    }
  }
  function programarLectura() {
    if (!fotograma) fotograma = requestAnimationFrame(actualizarLectura);
  }
  window.addEventListener("scroll", programarLectura, { passive: true });
  window.addEventListener("resize", programarLectura, { passive: true });
  if ("ResizeObserver" in window) new ResizeObserver(programarLectura).observe(body);
  actualizarLectura();

  document.querySelectorAll(".footer__grid > *, .footer__base, .contacto__datos .dato").forEach(function (el) {
    el.setAttribute("data-anim", "arriba");
  });

  // Separa los títulos en palabras sin alterar sus espacios ni sus etiquetas.
  function separarPalabras(titulo) {
    var textos = document.createTreeWalker(titulo, NodeFilter.SHOW_TEXT);
    var nodos = [];
    var turno = 0;
    while (textos.nextNode()) nodos.push(textos.currentNode);
    nodos.forEach(function (nodo) {
      var partes = document.createDocumentFragment();
      nodo.data.split(/(\s+)/).forEach(function (parte) {
        if (!parte.trim()) {
          partes.append(parte);
          return;
        }
        var palabra = document.createElement("span");
        palabra.className = "w";
        palabra.style.setProperty("--wi", turno++);
        palabra.textContent = parte;
        partes.append(palabra);
      });
      nodo.replaceWith(partes);
    });
  }

  // Cuenta desde cero al ritmo de la aguja (.85s y la misma demora escalonada).
  function contar(el) {
    var meta = Number(el.textContent);
    if (!(meta > 0)) return;
    var medidor = el.closest(".medidor");
    var turno = medidor ? Number(medidor.style.getPropertyValue("--d")) || 0 : 0;
    var inicio = performance.now() + Math.min(turno * 55, 220);
    var escrito = el.textContent = "0";
    requestAnimationFrame(function avanzar(ahora) {
      // Las reglas del taller pueden llegar a mitad del conteo: manda el dato nuevo.
      if (el.textContent !== escrito) {
        meta = Number(el.textContent);
        if (!(meta > 0)) return;
      }
      var t = movimiento.matches ? 1 : Math.max(0, Math.min(1, (ahora - inicio) / 850));
      escrito = el.textContent = String(t < 1 ? Math.round(meta * (1 - Math.pow(1 - t, 3))) : meta);
      if (t < 1) requestAnimationFrame(avanzar);
    });
  }

  var selector = "[data-anim], .pasos-proceso, .medidor, .producto.entra, .legal > h2";
  var animables = document.querySelectorAll(selector);
  if ("IntersectionObserver" in window && !movimiento.matches) {
    function mostrar(el, inmediato) {
      if (inmediato) el.classList.add("visible-inmediato");
      if (el.classList.contains("visible")) return;
      el.classList.add("visible");
      observador.unobserve(el);
      if (!inmediato && el.matches(".medidor")) el.querySelectorAll("[data-contar]").forEach(contar);
    }

    document.querySelectorAll(".titulo-anim").forEach(separarPalabras);

    var observador = new IntersectionObserver(function (entradas) {
      entradas.forEach(function (entrada) {
        if (entrada.isIntersecting) mostrar(entrada.target);
      });
    }, { rootMargin: "0px 0px -18px 0px" });

    animables.forEach(function (el) { observador.observe(el); });
    document.documentElement.classList.add("movimiento-listo");

    if ("MutationObserver" in window) {
      var catalogos = new MutationObserver(function (cambios) {
        cambios.forEach(function (cambio) {
          cambio.removedNodes.forEach(function (el) {
            if (el.nodeType === 1 && el.matches(".producto.entra")) observador.unobserve(el);
          });
          cambio.addedNodes.forEach(function (el) {
            if (el.nodeType === 1 && el.matches(".producto.entra")) observador.observe(el);
          });
        });
      });
      document.querySelectorAll("[data-catalogo]").forEach(function (catalogo) {
        catalogos.observe(catalogo, { childList: true });
      });
    }

    document.addEventListener("focusin", function (e) {
      for (var el = e.target.closest(selector); el; el = el.parentElement.closest(selector)) {
        mostrar(el, true);
      }
    });
  } else {
    animables.forEach(function (el) { el.classList.add("visible"); });
  }

  var enlaces = document.querySelectorAll('.nav a[href^="#"]');
  if (enlaces.length && "IntersectionObserver" in window) {
    var porId = new Map();
    var navegar = new IntersectionObserver(function (entradas) {
      entradas.forEach(function (entrada) {
        if (entrada.isIntersecting) {
          enlaces.forEach(function (el) { el.classList.remove("activo"); });
          porId.get(entrada.target.id).classList.add("activo");
        }
      });
    }, { rootMargin: "-40% 0px -50% 0px" });
    enlaces.forEach(function (enlace) {
      var seccion = document.getElementById(enlace.hash.slice(1));
      if (seccion) {
        porId.set(seccion.id, enlace);
        navegar.observe(seccion);
      }
    });
  }

  var especialidades = document.querySelectorAll(".hero__rotador span");
  if (especialidades.length > 1 && !movimiento.matches) {
    var indice = 0;
    var rotador = especialidades[0].parentElement;
    setInterval(function () {
      if (document.hidden || movimiento.matches || rotador.getBoundingClientRect().bottom < 0) return;
      var anterior = especialidades[indice];
      indice = (indice + 1) % especialidades.length;
      anterior.classList.replace("activo", "sale");
      especialidades[indice].classList.add("activo");
      setTimeout(function () { anterior.classList.remove("sale"); }, 500);
    }, 3600);
  }
})();
