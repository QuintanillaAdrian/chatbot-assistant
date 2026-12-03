=== Chatbot Assistant ===
Contributors: quintanilla
Tags: woocommerce, whatsapp, chatbot, telegram
Requires at least: 6.9
Requires PHP: 8.2
Stable tag: 1.0.8
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Asistente de ventas por WhatsApp (o Telegram) para tiendas WooCommerce.

== Description ==

Conecta la tienda con el Backend del chatbot. El cliente le escribe al bot, el bot consulta el
catálogo real, arma links de compra, revisa pedidos y los puede cancelar.

El plugin:

* Registra la tienda en el Backend y le crea una clave de la API de WooCommerce (onboarding
  automático, pasos 1 y 2, al abrir wp-admin por primera vez).
* Ofrece un panel (wp-admin → Asistente Chatbot) para conectar WhatsApp o Telegram, personalizar
  el bot y activarlo.
* Atiende los links de compra que manda el bot (`/entrar/`, `/carrito/`, `/ir/`).
* Le avisa al Backend cuando se crea un pedido.

== Installation ==

La guía completa (requisitos, HTTPS detrás de NGINX, WhatsApp, problemas comunes) está en
`HOW_IT_WORKS.md`. En resumen:

1. WordPress con WooCommerce activo, en HTTPS y con enlaces permanentes distintos de "Simple".
2. Variable de entorno `CHATBOT_BACKEND_URL` en el servidor (la dirección del Backend) y, si la
   dirección pública de la tienda no es la que tiene WordPress, `SITE_DOMAIN` (ver 4.3 de la guía).
3. Clonar el repositorio en `wp-content/plugins/chatbot-assistant`, correr ahí
   `composer install --no-dev` (PHP con `bcmath` o `gmp`) y activar el plugin.
4. Abrir wp-admin → Asistente Chatbot y seguir los pasos 3 a 5.

== Changelog ==

= 1.0.8 =
* Botón "Rotar claves de WooCommerce" en el panel (y `wp chatbot rotate-wc-keys`): crea una clave nueva, el
  Backend la verifica y empieza a usarla, y recién ahí se borra la anterior. Si algo falla, la clave actual
  sigue funcionando.
* El plugin ya no guarda la consumer key completa en sus opciones, solo el id de la fila de la clave. Las
  tiendas que actualizan lo cambian solas al abrir wp-admin.
* Reparación automática: si WooCommerce le rechaza la clave al bot (por ejemplo, porque alguien la borró), el
  Backend avisa y el plugin crea una nueva con wp-cron, sin esperar a que se abra wp-admin.
* Con Dokan, el bot vuelve a cancelar y a corregir el teléfono o la dirección de una compra de varios vendedores,
  ahora por el plugin (ruta `/orders/{id}/apply-change`), sin que Dokan la vuelva a partir. Cancela cada
  sub-pedido y después el principal. Cambiar productos de esas compras sigue en manos de la tienda.
* El paso 2 usa el mismo orden seguro que la rotación: la clave anterior se borra solo cuando el Backend ya aceptó
  la nueva. Y nunca corren dos cambios de clave a la vez.

= 1.0.7 =
* El link de compra puede sacar productos: si en la misma charla el cliente sacó algo del carrito y compró
  otra cosa, un solo link deja el carrito como quedó (antes llegaba un segundo link de "Sacar"). Un
  producto con cantidad 0 en el link se saca y no se vuelve a agregar.

= 1.0.6 =
* El bot trata al cliente de tú en todas las tiendas, y el panel también habla de tú. Se quita la
  elección de trato del Paso 4 (vos o usted, de la 1.0.5): una sola forma, la más general, que es la
  que se prueba.
* El aviso de link vencido que ve el cliente en la tienda también pasa a tú.
* Si un producto del link de compra no entra al carrito (por ejemplo, un vendedor de Dokan que intenta
  comprar su propio producto), el aviso dice cuál fue y qué hacer, en lugar del genérico de WooCommerce.
* Al abrir el panel se borran de la configuración guardada los campos que ya no existen (instrucciones
  propias y trato), aunque la tienda no vuelva a guardar el Paso 4.

= 1.0.5 =
* El Paso 4 ya no tiene instrucciones propias ("System Prompt"): cómo atiende el bot (tono y reglas)
  es el mismo para todas las tiendas, el que se prueba. Quedan el nombre del bot y la bienvenida, que
  ahora sí recibe quien abre el bot de Telegram, y se suma el trato al cliente: de vos o de usted.

= 1.0.4 =
* Al borrar el plugin (Plugins → Borrar) da de baja la tienda en el Backend antes de borrar su
  clave: suelta el número de WhatsApp y el bot de Telegram y borra los datos de la tienda y de sus
  clientes. Antes la tienda quedaba viva y, al reinstalar, el número seguía tomado por ella.
  Para actualizar el plugin no hay que borrarlo: `git pull` + `composer install --no-dev`.

= 1.0.3 =
* La dirección pública de la tienda que se le informa al Backend (registro y API de WooCommerce) se
  puede fijar con la variable de entorno `SITE_DOMAIN`; sin ella, se usa la de WordPress.

= 1.0.2 =
* Seguridad: los links del bot y las llamadas del Backend a la tienda usan un secreto de links que
  se deriva de la API key (antes el hash de la clave, que el Backend guarda en claro). Los links de
  versiones anteriores dejan de valer.
* Firma de los links de 64 bits (antes 40) y vencimiento de no más de una hora.
* Se quitan los formatos de link viejos (login suelto con `?next=`, carrito suelto).

= 1.0.1 =
* Limpieza: un solo script en el panel (antes "Guardar configuración" y "Activar" mandaban dos
  pedidos al Backend), sin archivos públicos vacíos, sin la ruta anónima `/tenant/register`.
* Formulario "Conexión directa" de WhatsApp.
* Al desinstalar, borra sus opciones y la clave de WooCommerce que creó.
* El log de PHP registra solo las llamadas al Backend que fallan (todas, con `WP_DEBUG`).
* La información técnica del panel (estado y bitácora) solo se ve en modo soporte
  (`CHATBOT_DEBUG` en `wp-config.php`), con las credenciales ocultas. Comando nuevo
  `wp chatbot audit`.
* El paso del onboarding ya no baja al reconectar un canal o guardar la configuración con el bot
  activo.

= 1.0.0 =
* Primera versión.
