(function () {
  "use strict";

  const escena = document.querySelector(".portada__escena");
  if (!escena) return;

  const movimiento = window.matchMedia("(prefers-reduced-motion: reduce)");
  const boton = escena.querySelector(".portada__control-vehiculo");
  const etiqueta = boton.querySelector("span");
  const icono = boton.querySelector("path");
  let visible = false;
  let pausaManual = false;

  if (!movimiento.matches) escena.classList.add("vehiculo-preparando");

  function actualizarEstado() {
    const puedeAvanzar = visible && !document.hidden && !movimiento.matches;
    if (puedeAvanzar) {
      escena.classList.remove("vehiculo-preparando");
      escena.classList.add("vehiculo-listo");
    }
    escena.classList.toggle("vehiculo-en-pausa", pausaManual || !puedeAvanzar);
    boton.hidden = movimiento.matches || !escena.classList.contains("vehiculo-listo");
  }

  /* La mano es un render 3D de 20 cuadros, de abierta a cerrada, en dos capas:
     el cuerpo va detrás del emblema, y las yemas y el pulgar, delante. */
  const CAPAS_MANO = [
    { destino: ".portada__mano--cuerpo", archivo: "mano-cuerpo.webp", x: 340, y: 72, ancho: 332, alto: 488, columnas: 5, filas: 4 },
    { destino: ".portada__mano--cuerpo", archivo: "mano-gotas.webp", x: 340, y: 72, ancho: 332, alto: 488, columnas: 1, filas: 1, clase: "portada__gotas" },
    { destino: ".portada__mano--dedos", archivo: "mano-frente.webp", x: 404, y: 80, ancho: 268, alto: 268, columnas: 5, filas: 4 }
  ];

  function decodificarImagen(ruta) {
    const imagen = new Image();
    imagen.src = ruta;
    return imagen.decode();
  }

  async function cargarMano() {
    const svg = "http://www.w3.org/2000/svg";
    const capas = await Promise.all(CAPAS_MANO.map(async function (capa) {
      const ruta = "assets/img/fotos/" + capa.archivo;
      await decodificarImagen(ruta);

      // Ventana que muestra un solo cuadro de la hoja
      const ventana = document.createElementNS(svg, "svg");
      const hoja = document.createElementNS(svg, "image");
      const medidas = { x: capa.x, y: capa.y, width: capa.ancho, height: capa.alto, viewBox: "0 0 " + capa.ancho + " " + capa.alto };
      Object.keys(medidas).forEach((k) => ventana.setAttribute(k, medidas[k]));
      hoja.setAttribute("href", ruta);
      hoja.setAttribute("width", capa.ancho * capa.columnas);
      hoja.setAttribute("height", capa.alto * capa.filas);
      hoja.setAttribute("class", capa.clase || "portada__cuadros");
      hoja.style.setProperty("--cuadro-x", -capa.ancho + "px");
      hoja.style.setProperty("--cuadro-y", -capa.alto + "px");
      ventana.append(hoja);
      return ventana;
    }));
    capas.forEach((ventana, i) => escena.querySelector(CAPAS_MANO[i].destino).append(ventana));
  }

  async function preparar() {
    const imagenes = escena.querySelectorAll(".portada__auto, .portada__foto-chasis, .portada__corona-imagen");
    await Promise.all([cargarMano(), ...Array.from(imagenes, (imagen) => decodificarImagen(imagen.getAttribute("href")))]);

    boton.addEventListener("click", function () {
      pausaManual = !pausaManual;
      const accion = pausaManual ? "Reanudar animación" : "Pausar animación";
      etiqueta.textContent = accion;
      boton.setAttribute("aria-label", accion);
      icono.setAttribute("d", pausaManual ? "m8 5 12 7-12 7z" : "M9 5v14m6-14v14");
      actualizarEstado();
    });
    movimiento.addEventListener("change", actualizarEstado);
    document.addEventListener("visibilitychange", actualizarEstado);

    const intro = document.querySelector(".intro-activa #intro");
    const salida = intro && intro.getAnimations().find(
      (animacion) => animacion.animationName === "introSalida"
    );
    if (salida) await salida.finished.catch(() => { /* Se saltó la presentación. */ });

    if (!("IntersectionObserver" in window)) {
      visible = true;
      actualizarEstado();
      return;
    }
    const observador = new IntersectionObserver(function ([entrada]) {
      visible = entrada.isIntersecting && entrada.intersectionRatio >= .35;
      actualizarEstado();
    }, { threshold: .35 });
    observador.observe(escena);
  }

  preparar().catch(() => escena.classList.remove("vehiculo-preparando"));
})();
