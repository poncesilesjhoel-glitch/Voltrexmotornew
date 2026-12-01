# VOLTREX MOTORS: sitio web con reservas, tienda, auxilio vial y panel de administración

Sitio en HTML, CSS y JavaScript puros (sin frameworks) con backend PHP y precios en **bolivianos (Bs)**:

- Página principal con hero animado, beneficios, servicios, tienda con carrito, auxilio vial y contacto.
- Reservas en 5 pasos: servicio, síntomas, calendario con horas bloqueadas, datos y pago del adelanto.
- Dos catálogos separados: **Repuestos para vehículos** (filtros, frenos, baterías, llantas, bujías…) y **Tienda de aceites y fluidos** (aceite de motor, líquido de frenos, refrigerante, ATF, etc.), con carrito, checkout y página de pedido (`pedido.html`).
- **Auxilio vial** (`auxilio.html`): el cliente pide grúa, paso de corriente, cambio de llanta o ayuda por una falla, comparte su ubicación GPS o una dirección y la solicitud llega al WhatsApp del taller con enlace al mapa.
- Pagos en línea con **QR de Banco Económico** (pagable desde cualquier banco), **tarjeta con dLocal Go** y, como respaldo, el **QR fijo** de tu cuenta.
- **Panel `admin.html`** con usuario y contraseña propios: reservas, pedidos, catálogo con fotos, servicios y precios, horarios, medios de pago y datos del negocio.
- Páginas legales completas: términos, envíos, reembolsos y privacidad.

Publicado en Render: <https://voltrex.poncesiles.com>

> El dominio `voltrex.poncesiles.com` está agregado en Render (Settings › Custom Domains) y necesita un registro **CNAME** `voltrex` → `torke-taller.onrender.com` en el DNS de `poncesiles.com` (Namecheap / cPanel › Zone Editor). El dominio anterior `automax.poncesiles.com` se quitó de Render. Mientras el DNS no esté listo, el sitio responde en <https://torke-taller.onrender.com>.

---

## 1. Panel de administración

Entra a `https://voltrex.poncesiles.com/admin.html`.

**Ingreso:** usuario `jhoel29` y la contraseña inicial definida en `api/config.php` (o en las variables `ADMIN_USUARIO` y `ADMIN_CLAVE` de Render). Estas credenciales crean la cuenta la primera vez y también **restablecen el acceso** si cambias la contraseña en el panel y la olvidas: quien las conozca puede recuperar el panel, así que guárdalas bien. Puedes cambiar usuario y contraseña cuando quieras en **Mi cuenta**.

| Pestaña | Qué haces ahí |
|---|---|
| **Reservas** | Ver, confirmar, completar o cancelar citas; marcar adelantos pagados; ver comprobantes; exportar a CSV. |
| **Pedidos** | Pedidos de la tienda: estado (pagado, en preparación, enviado, entregado), pagos y comprobantes. |
| **Catálogo** | Agregar, editar y eliminar productos en las secciones **Piezas de automóviles** y **Aceites y fluidos**, cambiar precios, subir fotos, marcar agotados y administrar categorías. |
| **Servicios y agenda** | Servicios reservables y sus precios, horario, duración del turno, pausa, días de atención, feriados, % de adelanto y horas para cancelar. |
| **Pagos** | Conectar el QR de Banco Económico, dLocal Go y el QR fijo. Botón **Probar conexión** para cada uno. |
| **Negocio** | Nombre, titular, NIT, ciudad, dirección, correo, WhatsApp y horario que se muestran en todo el sitio. |

Todo lo que guardas en el panel se ve en el sitio al instante, sin tocar código.

## 2. Pagos

### QR de Banco Económico

1. Pide a Banco Económico el acceso a su **API de Cobros QR Simple**. Necesitas la **URL**, el **usuario**, la **contraseña** de ese usuario y la **llave AES** (32 caracteres), además del **número de cuenta** en bolivianos que recibirá los pagos.
2. En **Panel › Pagos › QR — Banco Económico** complétalos, marca **Activar** y pulsa **Probar conexión** (también guarda los datos).
3. Haz un pago real de monto pequeño y comprueba que se confirme y que llegue a tu cuenta.
4. Opcional: envía al banco la URL de notificación que muestra el panel (`https://voltrex.poncesiles.com/api/webhook-baneco.php`). Así el pago también se confirma si el cliente cierra la página.

Para cada reserva o pedido se genera un QR de un solo uso por el monto exacto, válido hasta el día siguiente. Mientras el cliente lo tiene abierto, el sitio consulta el estado cada 10 segundos. Solo se confirma si el banco informa `statusQrCode = 1` (0 pendiente, 9 anulado) y el monto completo en BOB. Al pedir otro QR para el mismo cobro, primero se comprueba si el anterior se pagó y, si no, se intenta anular.

**Importante:** el banco puede bloquear al usuario por intentos fallidos, y se desbloquea en agencia. Por eso, si rechaza los datos, el sitio no vuelve a intentarlo hasta que los cambies o pulses **Probar conexión**.

> Endpoints: `POST /api/authentication/authenticate`, `POST /api/qrsimple/generateQR`, `GET /api/qrsimple/v2/statusQR/{id}` y `DELETE /api/qrsimple/cancelQR`. La contraseña y la cuenta se envían cifradas (AES-256-CBC). El código está en `api/_lib.php` (funciones `baneco…`). La conexión con el BNB se conserva y solo aparece en el panel si ya estaba configurada.

### Binance Pay

1. Necesitas una cuenta **Binance Merchant** aprobada (una cuenta personal no sirve). En [merchant.binance.com](https://merchant.binance.com/en) crea la **API Key** y la **Secret Key** con permiso **Process Payment**. La Secret Key se muestra una sola vez.
2. En **Panel › Pagos › Binance Pay** escríbelas, pon el **tipo de cambio** (cuántos Bs vale 1 USDT), marca **Activar** y pulsa **Probar conexión** (también guarda los datos).
3. Haz un pago real pequeño y comprueba que se confirme y que llegue a tu cuenta.

Se cobra en **USDT**, redondeando hacia arriba al centavo. El cliente ve el monto y el tipo de cambio antes de pagar. Cada orden conserva su monto aunque después cambies el tipo de cambio: **actualízalo con frecuencia**. Solo se confirma si Binance informa `PAID`, en USDT y por el monto completo. Al cambiar de método, primero se revisa si el cobro anterior se pagó y se intenta cerrar; si Binance está procesando un pago, no se crea otro.

La hora del servidor debe ser exacta: Binance solo acepta peticiones con un desfase de hasta 1 segundo. Si en tu portal restringes las IP, agrega la del servidor. El aviso de pago (`api/webhook-binance.php`) se configura solo en cada orden cuando el sitio usa `https`.

> Endpoints: `POST /binancepay/openapi/v3/order`, `/v2/order/query` y `/order/close` en `https://bpay.binanceapi.com` (no se encontró un entorno de pruebas). El código está en `api/_lib.php` (funciones `binance…`).

### Tarjeta con dLocal Go

1. Cuando tu cuenta de dLocal Go esté aprobada, ve a **Integraciones › API** y copia la **API Key** y la **Secret Key**.
2. En **Panel › Pagos › Tarjeta — dLocal Go** pégalas, deja **sandbox** marcado para probar, elige la moneda de cobro (BOB, o USD con conversión según el tipo de cambio) y pulsa **Probar conexión**.
3. Cuando todo funcione, desmarca **sandbox** y pon las llaves de producción.

El cliente paga en el checkout seguro de dLocal Go y vuelve al sitio. dLocal Go avisa a `api/webhook-dlocal.php`; el servidor consulta el pago a la API (no confía en el aviso) y, si el estado es `PAID` y el monto es correcto, lo marca como pagado.

### QR fijo (respaldo)

En **Panel › Pagos › QR fijo** sube la imagen del QR de cobro de tu cuenta. El cliente paga, adjunta su comprobante y tú lo verificas y marcas como pagado en **Reservas** o **Pedidos**.

**El turno se aparta durante 15 minutos desde el inicio del pago.** Generar otro QR conserva la hora de vencimiento. Al cumplirse el plazo, el turno queda libre y el intento impago queda fuera del panel y del historial del cliente. El servidor borra los intentos que ya puede descartar y conserva las referencias que aún necesita para conciliar un cobro. Un pago que llega tarde se confirma si el turno sigue libre. Si el horario ya está ocupado, aparece en el panel como **Por reprogramar**. Los avisos recibidos con QR fijo quedan pendientes de verificación por el taller. Si no hay ningún medio de pago activo, no se puede reservar en línea.

El contenedor revisa las reservas vencidas cada minuto mientras está en marcha. La limpieza también se ejecuta cuando el sitio consulta o recibe reservas y pagos. En un servidor PHP sin Docker, puedes ejecutar `php api/_limpiar-reservas.php` cada minuto con el programador del hosting para limpiar también sin tráfico.

Al confirmarse el pago, el cliente ve un **recibo** con los datos del negocio, el monto y la fecha y hora que informa el banco. **No es una factura fiscal.**

Las llaves secretas se guardan en la base de datos y el panel solo muestra los últimos 4 caracteres.

## 3. Auxilio vial

`auxilio.html` (enlazado desde el menú, la página principal y el pie de todas las páginas) permite pedir grúa, batería, llanta pinchada, falla mecánica o eléctrica, u otro auxilio. El cliente:

1. Elige el tipo de auxilio y describe la falla.
2. Pulsa **Usar mi ubicación actual** (GPS del navegador) o escribe una dirección y referencia.
3. Envía la solicitud: se abre WhatsApp con todos los datos y un enlace de Google Maps con la ubicación exacta.

No guarda datos en el servidor: funciona incluso si la base de datos no está disponible. Si no hay WhatsApp configurado, usa el correo del taller como respaldo.

## 4. Estructura

```
/
├── index.html                      Página principal (inicio)
├── paginas/                        reservar.html  pedido.html  admin.html  auxilio.html  cuenta.html
│                                   terminos.html  envios.html  reembolsos.html  privacidad.html  creditos.html
├── datos-iniciales/
│   ├── productos.json  reservas.json   Valores iniciales (luego se editan en el panel)
├── docs/                           Informes locales (privados, no se publican)
├── Dockerfile                      PHP 8.3 + Apache para Render
├── .htaccess                       Mantiene las URLs de siempre (/admin.html, /reservar.html…)
├── assets/
│   ├── css/styles.css
│   ├── img/                        Logo, fotos reales y productos
│   └── js/
│       ├── config.js               Datos base del negocio, moneda y backend
│       ├── common.js               Datos del sitio, formato Bs, utilidades
│       ├── pagos.js                Pantalla de pago (QR del banco, tarjeta, QR fijo)
│       ├── reservar.js  tienda.js  pedido.js  admin.js  inicio.js  anim.js  auxilio.js  cuenta.js
└── api/
    ├── _lib.php                    Base de datos, ajustes, sesión, Banco Económico, BNB y dLocal
    ├── publico.php                 Datos públicos (negocio, catálogo, servicios, pagos)
    ├── admin.php                   API del panel
    ├── reservas.php  pedidos.php  pago.php  imagen.php  contacto.php
    ├── webhook-baneco.php  webhook-binance.php  webhook-bnb.php  webhook-dlocal.php
    └── config.example.php          Plantilla de configuración (copia como config.php)
```

> Las páginas y los JSON iniciales están en carpetas, pero `.htaccess` reescribe internamente las URLs planas de siempre (`/admin.html`, `/reservar.html`, `/productos.json`…), así que los enlaces publicados, los correos y los regresos de pago no cambian. Requiere `mod_rewrite` (ya activado en el Dockerfile de Render).

## 5. Dónde se guardan los datos

- **En Render:** en PostgreSQL, a través de la variable `DATABASE_URL`. Las tablas son `torke_reservas`, `torke_pedidos`, `torke_clientes`, `torke_ajustes` (panel, catálogo, pagos y cuenta) y `torke_imagenes` (fotos subidas).
- **En un hosting PHP sin base de datos:** en archivos dentro de `api/datos/`, protegidos por `.htaccess`.

> ⚠️ La base `ponceshop-db` del plan gratis de Render vence el **20 de noviembre de 2026**. Antes de esa fecha, pásala a un plan de pago o cambia `DATABASE_URL` por otra base PostgreSQL (por ejemplo Neon, gratis).

**Migración automática:** al publicar esta versión, el backend renombra solo la marca guardada en la base de datos (si era AUTOMAX) y reorganiza el catálogo existente en las 2 secciones nuevas (las categorías creadas a mano se conservan). Se ejecuta una única vez.

## 6. Variables de entorno (Render)

| Variable | Para qué |
|---|---|
| `DATABASE_URL` | Conexión a PostgreSQL. |
| `ADMIN_USUARIO` | Usuario inicial del panel (por defecto `jhoel29`). |
| `ADMIN_CLAVE` | Contraseña inicial del panel; también recupera el acceso si se olvida la contraseña cambiada. |
| `SITIO_URL` | `https://voltrex.poncesiles.com`, usada en correos y para volver de los pagos. |
| `CORREO_REMITENTE`, `CORREO_TALLER` | Correos (opcional; el correo del taller también se edita en el panel). |
| `DLOCAL_API_KEY`, `DLOCAL_SECRET_KEY`, `DLOCAL_SANDBOX` | Opcional; lo recomendado es cargarlas desde el panel. |

## 7. Publicar cambios

Render publica la rama `main` de GitHub. Para subir cambios: `git add -A`, `git commit -m "..."`, `git push` y luego **Manual Deploy** en Render (o conecta GitHub en Render para que se publique solo).

En otro hosting con PHP 8 y Apache, sube todo a `public_html/`, copia `api/config.example.php` como `api/config.php`, complétalo y da permisos de escritura a `api/datos/`.

## 8. Correos

Con un servidor de correo disponible se envían avisos al crear una reserva o pedido, al recibir el pago y al confirmar, cancelar o enviar desde el panel. **Render no incluye servidor de correo**, así que ahí `mail()` no envía nada. Para activarlos, conecta un servicio SMTP o de API (Resend, Brevo) reemplazando `enviarCorreo()` en `api/_lib.php`.

## 9. Seguridad

- La contraseña del panel se guarda con `password_hash`, y las sesiones usan un token firmado que vence a las 12 horas.
- El servidor recalcula precios, totales y disponibilidad: el cliente no puede alterar montos desde el navegador.
- Los pagos solo se marcan como pagados después de consultar al banco o a dLocal Go con tus credenciales.
- `admin.html` y `pedido.html` están excluidos de los buscadores.

## 10. Fotos y créditos

Las fotos son reales, con licencia libre, de Wikimedia Commons; los autores figuran en `creditos.html`. Desde el panel puedes reemplazar las fotos de productos por fotos propias.
