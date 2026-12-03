<?php
/**
 * Orquestador del onboarding y endpoints REST del plugin.
 *
 * Gestiona el flujo completo de onboarding (Pasos 1-5):
 * - Paso 1: Registra tenant en el Backend
 * - Paso 2: Valida y envia credenciales de WooCommerce
 * - Paso 3: Canal — WhatsApp (conexión directa u OAuth de Meta) o Telegram
 * - Paso 4: Personaliza el bot (nombre, mensaje, system_prompt)
 * - Paso 5: Activa el tenant
 *
 * Los pasos 1 y 2 corren solos (maybe_run_pending_provision); del 3 al 5 los dispara el wizard.
 *
 * Toda comunicacion con servicios externos ocurre via Backend Node.js
 * usando Chatbot_Assistant_Backend_Client. El plugin nunca llama al MCP directamente.
 */
if ( ! defined( 'WPINC' ) ) {
    die;
}

class Chatbot_Assistant_Provision {

    const OPTION_KEY = 'chatbot_provision';
    const AUDIT_OPTION_KEY = 'chatbot_provision_audit';
    const AUDIT_LIMIT = 10;
    const WC_RETRY_BASE_SECONDS = 30;
    const WC_RETRY_MAX_SECONDS = 300;
    // Evento de wp-cron de la reparación automática de la clave de WooCommerce (M12, ver repair_wc_keys).
    const REPAIR_WC_HOOK = 'chatbot_assistant_repair_wc';
    // Candado de los cambios de clave de WooCommerce (ver take_wc_key_lock).
    const WC_KEY_LOCK_OPTION  = 'chatbot_wc_key_lock';
    const WC_KEY_LOCK_SECONDS = 120;

    /**
     * Registra las rutas REST del plugin (chatbot/v1): las del wizard (solo admin) y las que llama
     * el Backend (con su Bearer). Los pasos 1 y 2 no tienen ruta: corren en el mismo proceso, desde
     * maybe_run_pending_provision. Hasta el 2026-10-08 existía POST /tenant/register, anónima y sin
     * uso, que devolvía la API key (S6 en PLAN_DE_CORRECCIONES.md del Backend): se quitó.
     */
    public static function register_routes() {
        // PASO 3B: Meta OAuth callback
        register_rest_route( 'chatbot/v1', '/webhook/meta-oauth', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_meta_oauth_callback' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // Backend webhook: notificaciones de estado
        register_rest_route( 'chatbot/v1', '/webhook/backend', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_backend_webhook' ),
            'permission_callback' => array( __CLASS__, 'backend_webhook_permission_check' ),
        ) );

        // PASO 3A: Get WhatsApp signup URL from Backend
        register_rest_route( 'chatbot/v1', '/wa/signup-url', array(
            'methods' => 'GET',
            'callback' => array( __CLASS__, 'handle_wa_signup_url' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // PASO 3 sin OAuth: conexión directa de WhatsApp (convive con signup-url)
        register_rest_route( 'chatbot/v1', '/wa/connect-direct', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_wa_connect_direct' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // PASO 3 (canal alternativo): Connect Telegram bot
        register_rest_route( 'chatbot/v1', '/telegram/connect', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_telegram_connect' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // PASO 4: Save bot configuration
        register_rest_route( 'chatbot/v1', '/config', array(
            'methods' => 'PATCH',
            'callback' => array( __CLASS__, 'handle_save_config' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // PASO 5: Activate bot
        register_rest_route( 'chatbot/v1', '/activate', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_activate' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // Rotar las claves de WooCommerce (1.0.8): botón del panel, solo admin. Ver rotate_wc_keys.
        register_rest_route( 'chatbot/v1', '/wc/rotate-keys', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_rotate_wc_keys' ),
            'permission_callback' => array( __CLASS__, 'provision_permission_check' ),
        ) );

        // Lookup de cliente por teléfono — lo llama el Backend (nunca el MCP
        // directo, ver services/plugin.ts en chatbot-backend), mismo
        // mecanismo de auth que /webhook/backend.
        register_rest_route( 'chatbot/v1', '/customers/lookup-by-phone', array(
            'methods' => 'GET',
            'callback' => array( __CLASS__, 'handle_lookup_customer_by_phone' ),
            'permission_callback' => array( __CLASS__, 'backend_webhook_permission_check' ),
        ) );

        // Lookup de PEDIDOS por teléfono de facturación (2026-09-10) —
        // distinto del de arriba (que busca una CUENTA registrada, vía
        // WP_User_Query sobre billing_phone del USUARIO). Este busca sobre
        // el pedido mismo, sin importar si tiene cuenta o fue como
        // invitado (customer_id=0) — necesario porque verEstadoPedidos/
        // editarProductosPedido/actualizarDatosContactoPedido/cancelarPedido
        // filtraban SOLO por customer_id, así que un pedido de invitado
        // quedaba invisible para siempre, sin importar qué tan bien
        // identificado esté el cliente en el chat. Ver comentario largo en
        // handle_lookup_orders_by_phone.
        register_rest_route( 'chatbot/v1', '/orders/lookup-by-phone', array(
            'methods' => 'GET',
            'callback' => array( __CLASS__, 'handle_lookup_orders_by_phone' ),
            'permission_callback' => array( __CLASS__, 'backend_webhook_permission_check' ),
        ) );

        // Cambios del bot a una compra de varios vendedores (Dokan) hechos en PHP y no por la API REST (M10, 1.0.8).
        // Lo llama el Backend, con el mismo permiso que las rutas de arriba. Ver handle_apply_order_change.
        register_rest_route( 'chatbot/v1', '/orders/(?P<id>\d+)/apply-change', array(
            'methods' => 'POST',
            'callback' => array( __CLASS__, 'handle_apply_order_change' ),
            'permission_callback' => array( __CLASS__, 'backend_webhook_permission_check' ),
        ) );
    }

    /**
     * Valida que el llamante sea un admin de WordPress autenticado (nonce REST).
     * Todos los endpoints del wizard se usan desde el panel admin.
     */
    public static function provision_permission_check( $request ) {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }
        return new WP_Error( 'rest_forbidden', 'Unauthorized', array( 'status' => 403 ) );
    }

    /**
     * Secreto compartido con el Backend para firmar los links del bot y para que el Backend se
     * identifique ante esta tienda (S7 del PLAN_DE_CORRECCIONES.md del Backend, 2026-10-11).
     *
     * Se DERIVA de la clave de la tienda con la misma receta que deriveLinkSecret en
     * services/crypto.ts del Backend (HMAC-SHA256 con la clave como llave y una etiqueta fija):
     * los dos lados llegan al mismo secreto sin mandarlo nunca por la red. El Backend lo guarda
     * cifrado la primera vez que esta tienda le hace un pedido autenticado. Hasta S7 era el
     * `api_key_hash`, que el Backend guarda en claro: quien leyera esa tabla podía fabricar links
     * de acceso a las cuentas de los clientes.
     *
     * @return string Secreto en hex, o '' si la tienda todavía no tiene clave.
     */
    public static function link_secret() {
        $api_key = get_option( 'chatbot_api_key_plain', '' );
        return '' === $api_key ? '' : hash_hmac( 'sha256', 'chatbot-link-secret-v1', $api_key );
    }

    /**
     * Permission check for Backend webhook notifications.
     * El Backend envía Authorization: Bearer <secreto de links> (ver link_secret()).
     */
    public static function backend_webhook_permission_check( $request ) {
        $link_secret = self::link_secret();
        if ( '' === $link_secret ) {
            return new WP_Error( 'rest_forbidden', 'Tenant not configured', array( 'status' => 403 ) );
        }

        $auth_header = (string) $request->get_header( 'authorization' );
        $token       = str_replace( 'Bearer ', '', $auth_header );

        if ( hash_equals( $link_secret, $token ) ) {
            return true;
        }

        return new WP_Error( 'rest_forbidden', 'Invalid token', array( 'status' => 403 ) );
    }

    /**
     * PASO 3B: Handle Meta OAuth callback.
     * Recibe oauth_code y state_token desde Meta redirect.
     */
    public static function handle_meta_oauth_callback( $request ) {
        $params      = $request->get_json_params();
        $oauth_code  = sanitize_text_field( $params['oauth_code'] ?? '' );
        $state_token = sanitize_text_field( $params['state_token'] ?? '' );

        if ( empty( $oauth_code ) || empty( $state_token ) ) {
            return new WP_REST_Response( array(
                'error' => 'Missing oauth_code or state_token',
            ), 400 );
        }

        $store = get_option( self::OPTION_KEY, array() );
        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered',
            ), 400 );
        }

        // Completar setup de WhatsApp en Backend
        $result = Chatbot_Assistant_Backend_Client::complete_wa_setup(
            $store['tenant_id'],
            $oauth_code,
            $state_token
        );

        if ( ! $result['success'] ) {
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] );
        }

        // Actualizar estado local
        $store['phone_number']  = $result['phone_number'];
        $store['wa_verified']   = true;
        $store['current_step']  = self::advanced_step( $store, 3 );
        update_option( self::OPTION_KEY, $store, false );

        self::log_event( 'info', 'WhatsApp setup completed', array( 'phone' => $result['phone_number'] ) );

        return new WP_REST_Response( array(
            'success'     => true,
            'wa_verified' => $result['wa_verified'],
            'phone'       => $result['phone_number'],
        ), 200 );
    }

    /**
     * Backend webhook: recibe notificaciones de cambios de estado.
     * Ejemplos: tenant.activated, tenant.suspended, wc.credentials_invalid, etc.
     */
    public static function handle_backend_webhook( $request ) {
        $params = $request->get_json_params();
        $event  = sanitize_text_field( $params['event'] ?? '' );
        $data   = $params['data'] ?? array();

        if ( empty( $event ) ) {
            return new WP_REST_Response( array( 'error' => 'Missing event' ), 400 );
        }

        $store = get_option( self::OPTION_KEY, array() );

        switch ( $event ) {
            case 'tenant.activated':
                $store['status']       = 'active';
                $store['current_step'] = 5;
                update_option( self::OPTION_KEY, $store, false );
                self::log_event( 'success', 'Tenant activated via webhook' );
                break;

            case 'tenant.suspended':
                $store['status'] = 'suspended';
                update_option( self::OPTION_KEY, $store, false );
                self::log_event( 'warning', 'Tenant suspended via webhook' );
                break;

            case 'wc.credentials_invalid':
                // M12 (1.0.8): WooCommerce le rechazó la clave al bot (alguien la borró o la revocó). Con
                // wc_verified en false el paso 2 vuelve a correr; se agenda ya con wp-cron (repair_wc_keys) para
                // no depender de que el dueño abra wp-admin. Se responde enseguida: el Backend espera esta
                // respuesta con un tiempo máximo, y la reparación le hace a su vez un pedido al Backend.
                $store['wc_verified'] = false;
                update_option( self::OPTION_KEY, $store, false );
                if ( ! wp_next_scheduled( self::REPAIR_WC_HOOK ) ) {
                    wp_schedule_single_event( time(), self::REPAIR_WC_HOOK );
                }
                self::log_event( 'error', 'WooCommerce rechazó la clave del bot (aviso del Backend): se agenda la reparación' );
                break;

            case 'wa.token_revoked':
                $store['wa_verified'] = false;
                update_option( self::OPTION_KEY, $store, false );
                self::log_event( 'error', 'WhatsApp token revoked (webhook)' );
                break;

            case 'plan.limit_warning':
                $limit = $data['limit'] ?? 'unknown';
                self::log_event( 'warning', 'Plan limit approaching: ' . $limit );
                break;

            case 'plan.limit_reached':
                $store['status'] = 'suspended';
                update_option( self::OPTION_KEY, $store, false );
                self::log_event( 'error', 'Plan limit reached' );
                break;

            default:
                self::log_event( 'info', 'Webhook event received: ' . $event, $data );
        }

        return new WP_REST_Response( array( 'success' => true ), 200 );
    }

    /**
     * PASO 1 + PASO 2: Orchestrate tenant registration and WC validation.
     * Called automatically on the `init` hook (only in wp-admin) if conditions
     * are met, or explicitly with $force=true from `wp chatbot provision-auto`.
     */
    public static function maybe_run_pending_provision( $force = false ) {
        if ( ! function_exists( 'get_home_url' ) ) {
            return;
        }

        // Evitar llamadas salientes al Backend en cada visita del front-end o en
        // cada comando de WP-CLI suelto: el disparo automático (hook `init`) solo
        // corre en wp-admin. `provision-auto` se salta este check con $force=true
        // porque es una invocación explícita y deliberada.
        if ( ! $force && ! is_admin() ) {
            return;
        }

        $store = get_option( self::OPTION_KEY, array() );

        // Si todavía no hay API key, generarla. Es la credencial de la tienda ante el Backend
        // (Bearer en todos los requests, también después del onboarding).
        if ( empty( get_option( 'chatbot_api_key_plain', '' ) ) ) {
            $api_key = wp_generate_uuid4();
            update_option( 'chatbot_api_key_plain', $api_key, false );
        }

        // Tiendas que vienen de 1.0.7 o anteriores: cambia la consumer key completa guardada por el id de
        // su fila (ver migrate_stored_wc_key). Va antes del `return` de abajo, que corta en toda tienda ya
        // conectada.
        $store = self::migrate_stored_wc_key( $store );

        // Si ya está registrado y validado, no hacer nada — salvo que sea una
        // invocación forzada (wp chatbot provision-auto), que corre sin que
        // nadie abra la pantalla de admin y por lo tanto nunca pasa por
        // sync_status_from_backend(). Ahí sí confirmamos contra el Backend:
        // si la fila ya no existe (ej. se borró en Postgres durante pruebas),
        // sync_status_from_backend() limpia el option y cae a re-registrar
        // en vez de quedar con un tenant_id fantasma para siempre.
        if ( ! empty( $store['tenant_id'] ) && ! empty( $store['wc_verified'] ) ) {
            if ( ! $force ) {
                return;
            }
            self::sync_status_from_backend( $store['tenant_id'] );
            $store = get_option( self::OPTION_KEY, array() );
            if ( ! empty( $store['tenant_id'] ) && ! empty( $store['wc_verified'] ) ) {
                return;
            }
        }

        // PASO 1: Registrar tenant en Backend
        if ( empty( $store['tenant_id'] ) ) {
            $api_key = get_option( 'chatbot_api_key_plain', '' );
            $result  = Chatbot_Assistant_Backend_Client::register_tenant( $api_key );

            if ( ! $result['success'] ) {
                self::log_event( 'error', 'Paso 1 fallido: ' . $result['error'], array( 'code' => $result['code'] ) );
                return;
            }

            // Guardar tenant_id en BD local (sin api_key_plain — se mantiene en opción temporal)
            $store['tenant_id']    = $result['tenant_id'];
            $store['state_token']  = $result['state_token'];
            $store['status']       = $result['status'];
            $store['current_step'] = 1;
            update_option( self::OPTION_KEY, $store, false );
            self::log_event( 'success', 'Paso 1 completado: tenant registrado', array( 'tenant_id' => $result['tenant_id'] ) );
            // OPTIMIZACIÓN: Sin return intermedio - continúa con Paso 2 en el MISMO request
        }

        // PASO 2: Validar WooCommerce
        if ( ! empty( $store['tenant_id'] ) && empty( $store['wc_verified'] ) ) {

            // Evitar ráfagas: respetar backoff exponencial desde el último intento fallido.
            $attempts     = isset( $store['wc_attempt_count'] ) ? (int) $store['wc_attempt_count'] : 0;
            $last_attempt = isset( $store['wc_last_attempt'] ) ? (int) $store['wc_last_attempt'] : 0;
            if ( $last_attempt > 0 ) {
                $backoff   = min( self::WC_RETRY_BASE_SECONDS * ( 2 ** $attempts ), self::WC_RETRY_MAX_SECONDS );
                $remaining = ( $last_attempt + $backoff ) - time();
                if ( $remaining > 0 ) {
                    self::log_event( 'info', "Paso 2 en cooldown, próximo intento en {$remaining}s", array( 'attempts' => $attempts ) );
                    return; // Todavía en cooldown, no reintentar.
                }
            }

            // Un solo cambio de clave a la vez (ver take_wc_key_lock). Si otro pedido ya lo está haciendo, este no
            // hace nada: el otro termina el paso 2.
            if ( ! self::take_wc_key_lock() ) {
                self::log_event( 'info', 'Paso 2: ya hay un cambio de clave en curso' );
                return;
            }
            try {
                // Releer dentro del candado: el que lo tenía antes pudo haber terminado el paso 2 mientras tanto,
                // y escribir el `$store` leído al principio de este pedido pisaría lo que guardó.
                $store = self::fresh_store();
                if ( ! empty( $store['wc_verified'] ) ) {
                    return;
                }

                // Crear la clave, que el Backend la valide y recién ahí borrar la anterior (ver replace_wc_key). El
                // paso 2 corre también para REPARAR una tienda ya conectada cuando el Backend avisa que WooCommerce
                // rechazó su clave (M12, wc.credentials_invalid): si el rechazo vino de un sitio mal configurado y
                // no de una clave borrada, la anterior sigue siendo buena y no se puede tirar antes de tener otra.
                $replaced                 = self::replace_wc_key( $store );
                $store                    = $replaced['store'];
                $store['wc_last_attempt'] = time();

                if ( ! $replaced['ok'] ) {
                    $store['wc_attempt_count'] = $attempts + 1;
                    update_option( self::OPTION_KEY, $store, false );
                    self::log_event( 'error', 'Paso 2 fallido: ' . $replaced['error'], array( 'code' => $replaced['code'] ) );
                    return;
                }

                $store['wc_verified']      = true;
                $store['current_step']     = self::advanced_step( $store, 2 );
                $store['wc_attempt_count'] = 0;
                update_option( self::OPTION_KEY, $store, false );
                // No borramos chatbot_api_key_plain: el Backend espera el Bearer en texto
                // plano en TODOS los requests posteriores (Pasos 3-5, reconexiones, status).
                self::log_event( 'success', 'Paso 2 completado: WooCommerce validado', array( 'mcp_registered' => $replaced['result']['mcp_registered'] ?? null ) );
            } finally {
                self::release_wc_key_lock();
            }
        }
    }

    /**
     * Candado para cambiar la clave de WooCommerce del bot (M12, 2026-11-08): el paso 2 (también como reparación
     * automática, por wp-cron) y la rotación. Sin él, dos cambios a la vez crean cada uno su clave, el Backend se
     * queda con la que validó último y la otra queda viva en WooCommerce sin que nadie la use ni la tenga anotada:
     * una credencial de más. Pasó en la prueba en vivo de M12 (claves #217 y #218).
     *
     * Es una fila de `wp_options` creada con INSERT IGNORE, que es atómico porque `option_name` es único: si dos
     * pedidos lo intentan a la vez, solo uno la crea. `add_option` no sirve para esto: chequea antes de insertar y
     * después usa ON DUPLICATE KEY UPDATE, así que los dos "ganan". Un candado de más de 2 minutos es de un pedido
     * que murió a mitad de camino (el cambio tarda segundos) y se libera.
     */
    private static function take_wc_key_lock() {
        global $wpdb;
        $tomar = function () use ( $wpdb ) {
            return 1 === (int) $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                self::WC_KEY_LOCK_OPTION,
                (string) time()
            ) );
        };
        if ( $tomar() ) {
            return true;
        }
        $desde = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::WC_KEY_LOCK_OPTION ) );
        if ( $desde && time() - $desde < self::WC_KEY_LOCK_SECONDS ) {
            return false;
        }
        self::release_wc_key_lock();
        return $tomar();
    }

    private static function release_wc_key_lock() {
        global $wpdb;
        $wpdb->delete( $wpdb->options, array( 'option_name' => self::WC_KEY_LOCK_OPTION ), array( '%s' ) );
    }

    /**
     * La opción del plugin leída de la base, no de la caché del pedido: WordPress guarda en memoria lo que ya leyó,
     * y otro pedido pudo haberla cambiado mientras este esperaba el candado.
     */
    private static function fresh_store() {
        wp_cache_delete( self::OPTION_KEY, 'options' );
        return get_option( self::OPTION_KEY, array() );
    }



    /**
     * Resincroniza el estado local con la fuente de verdad del Backend.
     * Se llama al abrir el panel admin del plugin para no depender únicamente
     * de los webhooks entrantes (que pueden no llegar si el Backend no
     * alcanza la URL local del sitio).
     */
    public static function sync_status_from_backend( $tenant_id ) {
        if ( empty( $tenant_id ) ) {
            return;
        }

        $store = get_option( self::OPTION_KEY, array() );

        // Se captura ANTES de que el resto de la función pise last_sync_ok,
        // para poder distinguir "se recuperó la conexión" de "seguía OK y
        // no cambió nada" — ambos casos llegan al mismo last_sync_ok=true,
        // pero solo el primero amerita una entrada en la bitácora.
        $was_failing = isset( $store['last_sync_ok'] ) && false === $store['last_sync_ok'];

        $result = Chatbot_Assistant_Backend_Client::get_status( $tenant_id );

        if ( ! $result['success'] ) {
            // Un 401 INVALID_API_KEY no es un fallo de red — es el Backend
            // diciendo explícitamente que ya no reconoce este tenant/API Key
            // (ej. se borró la fila en Postgres). Insistir con el mismo
            // tenant_id nunca se va a resolver solo, así que limpiamos el
            // estado local para que el próximo request lo registre de cero,
            // en vez de quedar atascado para siempre en un estado fantasma.
            $backend_error = $result['body']['error'] ?? '';
            if ( 401 === (int) $result['code'] && 'INVALID_API_KEY' === $backend_error ) {
                delete_option( self::OPTION_KEY );
                self::log_event( 'warning', 'Tenant no reconocido por el Backend (INVALID_API_KEY) — estado local limpiado, se re-registrará automáticamente' );
                return;
            }

            // Cualquier otro fallo (Backend caído, timeout, etc.): se conserva
            // todo el estado local existente — solo se marca que el intento
            // más reciente falló, para que la vista pueda avisar en vez de
            // mostrar el timestamp viejo como si fuera confiable.
            $store['last_sync_ok'] = false;
            update_option( self::OPTION_KEY, $store, false );
            self::log_event( 'warning', 'Sync con Backend fallido: no se pudo consultar /status (se conserva el estado local)' );
            return;
        }

        $status = $result['body'];

        // Compara contra el estado previo para loguear solo lo que realmente
        // cambió — evita llenar la bitácora con un "sync OK, nada cambió" en
        // cada recarga del panel.
        $changes = array();

        if ( isset( $status['status'] ) && $status['status'] !== ( $store['status'] ?? null ) ) {
            $changes[] = sprintf( 'status: %s → %s', $store['status'] ?? '—', $status['status'] );
            $store['status'] = $status['status'];
        }
        if ( isset( $status['current_step'] ) ) {
            $new_step = (int) $status['current_step'];
            if ( $new_step !== (int) ( $store['current_step'] ?? 0 ) ) {
                $changes[] = sprintf( 'current_step: %s → %d', $store['current_step'] ?? '—', $new_step );
            }
            $store['current_step'] = $new_step;
        }
        if ( isset( $status['bot_name'] ) ) {
            $store['bot_name'] = $status['bot_name'];
        }
        // Campos que ya no existen: system_prompt (hasta la 1.0.4) y trato (la 1.0.5). Se borran acá, que
        // corre cada vez que se abre el panel, y no solo al guardar el Paso 4: una tienda que nunca vuelve a
        // guardar la configuración también queda limpia.
        unset( $store['system_prompt'], $store['trato'] );
        if ( isset( $status['phone_number'] ) ) {
            $store['phone_number'] = $status['phone_number'];
        }
        if ( isset( $status['wc_status'] ) ) {
            $new_wc = ( 'ok' === $status['wc_status'] );
            if ( $new_wc !== ! empty( $store['wc_verified'] ) ) {
                $changes[] = 'wc_verified: ' . ( ! empty( $store['wc_verified'] ) ? 'true' : 'false' ) . ' → ' . ( $new_wc ? 'true' : 'false' );
            }
            $store['wc_verified'] = $new_wc;
        }
        if ( isset( $status['wa_status'] ) ) {
            $new_wa = ( 'ok' === $status['wa_status'] );
            if ( $new_wa !== ! empty( $store['wa_verified'] ) ) {
                $changes[] = 'wa_verified: ' . ( ! empty( $store['wa_verified'] ) ? 'true' : 'false' ) . ' → ' . ( $new_wa ? 'true' : 'false' );
            }
            $store['wa_verified'] = $new_wa;
        }
        if ( isset( $status['telegram_status'] ) ) {
            $new_telegram = ( 'ok' === $status['telegram_status'] );
            if ( $new_telegram !== ! empty( $store['telegram_verified'] ) ) {
                $changes[] = 'telegram_verified: ' . ( ! empty( $store['telegram_verified'] ) ? 'true' : 'false' ) . ' → ' . ( $new_telegram ? 'true' : 'false' );
            }
            $store['telegram_verified'] = $new_telegram;
        }
        if ( isset( $status['telegram_bot_username'] ) ) {
            $store['telegram_bot_username'] = $status['telegram_bot_username'];
        }
        if ( isset( $status['telegram_owner_confirmed'] ) ) {
            $new_confirmed = ! empty( $status['telegram_owner_confirmed'] );
            if ( $new_confirmed !== ! empty( $store['telegram_owner_confirmed'] ) ) {
                $changes[] = 'telegram_owner_confirmed: ' . ( ! empty( $store['telegram_owner_confirmed'] ) ? 'true' : 'false' ) . ' → ' . ( $new_confirmed ? 'true' : 'false' );
            }
            $store['telegram_owner_confirmed'] = $new_confirmed;
        }
        if ( isset( $status['plan'] ) ) {
            $store['plan'] = $status['plan'];
        }
        if ( isset( $status['plan_limit'] ) ) {
            $store['plan_limit'] = $status['plan_limit'];
        }
        if ( isset( $status['conversations_this_month'] ) ) {
            $store['conversations_this_month'] = $status['conversations_this_month'];
        }

        $store['last_sync_ok']     = true;
        $store['status_synced_at'] = current_time( 'mysql' );

        update_option( self::OPTION_KEY, $store, false );

        if ( $was_failing ) {
            // La reconexión en sí es la novedad, aunque el estado no haya
            // cambiado nada mientras el Backend estuvo caído — si no se
            // loguea acá, la última entrada visible sigue siendo el warning
            // de la falla anterior y parece que el log "no se actualiza".
            $message = 'Conexión con el Backend restablecida';
            if ( ! empty( $changes ) ) {
                $message .= ' — ' . implode( ', ', $changes );
            }
            self::log_event( 'success', $message );
        } elseif ( ! empty( $changes ) ) {
            self::log_event( 'success', 'Estado sincronizado con el Backend: ' . implode( ', ', $changes ) );
        }
    }

    /**
     * PASO 3A: Get WhatsApp signup URL from Backend.
     * Obtiene la URL de Meta OAuth para que el usuario autorice WhatsApp.
     */
    public static function handle_wa_signup_url( $request ) {
        $store = get_option( self::OPTION_KEY, array() );
        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered. Complete Paso 1 first.',
            ), 400 );
        }

        // Llamar a Backend para obtener URL Meta
        $result = Chatbot_Assistant_Backend_Client::get_wa_signup_url( $store['tenant_id'] );

        if ( ! $result['success'] ) {
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] );
        }

        self::log_event( 'info', 'WhatsApp signup URL requested' );

        return new WP_REST_Response( array(
            'success'           => true,
            'signup_url'        => $result['signup_url'],
            'redirect_uri'      => rest_url( 'chatbot/v1/webhook/meta-oauth' ),
        ), 200 );
    }

    /**
     * PASO 3 sin OAuth: conexión directa de WhatsApp (2026-10-08).
     * El admin pega los tres datos del panel de Meta; el Backend los verifica contra Meta, rechaza un
     * número que ya es de otra tienda, suscribe el webhook y guarda el token cifrado. Acá no se
     * guarda el token: solo el resultado (número y wa_verified), igual que el flujo OAuth.
     */
    public static function handle_wa_connect_direct( $request ) {
        $params          = $request->get_json_params();
        $phone_number_id = sanitize_text_field( $params['phone_number_id'] ?? '' );
        $waba_id         = sanitize_text_field( $params['waba_id'] ?? '' );
        $access_token    = sanitize_text_field( $params['access_token'] ?? '' );

        if ( empty( $phone_number_id ) || empty( $waba_id ) || empty( $access_token ) ) {
            return new WP_REST_Response( array(
                'error' => 'Faltan datos: Phone number ID, WhatsApp Business Account ID y token de acceso',
            ), 400 );
        }

        $store = get_option( self::OPTION_KEY, array() );
        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered',
            ), 400 );
        }

        $result = Chatbot_Assistant_Backend_Client::connect_wa_direct( $store['tenant_id'], $phone_number_id, $waba_id, $access_token );

        if ( ! $result['success'] ) {
            self::log_event( 'error', 'WhatsApp (conexión directa) fallido: ' . $result['error'], array( 'code' => $result['code'] ) );
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] ? $result['code'] : 500 );
        }

        // Mismo criterio que Telegram y que el OAuth: el paso 3 se da por completo con un canal.
        $store['phone_number'] = $result['phone_number'];
        $store['wa_verified']  = true;
        $store['current_step'] = self::advanced_step( $store, 3 );
        update_option( self::OPTION_KEY, $store, false );

        self::log_event( 'success', 'WhatsApp conectado (conexión directa)', array( 'phone' => $result['phone_number'] ) );

        return new WP_REST_Response( array(
            'success' => true,
            'phone'   => $result['phone_number'],
        ), 200 );
    }

    /**
     * PASO 3 (canal alternativo): Handle Telegram bot connection.
     * A diferencia de WhatsApp no hay redirect/callback — el Backend valida
     * el token y registra el webhook en un solo round-trip síncrono.
     */
    public static function handle_telegram_connect( $request ) {
        $params    = $request->get_json_params();
        $bot_token = sanitize_text_field( $params['bot_token'] ?? '' );

        if ( empty( $bot_token ) ) {
            return new WP_REST_Response( array(
                'error' => 'Missing bot_token',
            ), 400 );
        }

        $store = get_option( self::OPTION_KEY, array() );
        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered',
            ), 400 );
        }

        $result = Chatbot_Assistant_Backend_Client::connect_telegram( $store['tenant_id'], $bot_token );

        if ( ! $result['success'] ) {
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] );
        }

        // Igual que WhatsApp: current_step avanza a 3 en cuanto hay UN canal
        // conectado, sea cual sea — el Paso 3 ("Elegí tus canales") se da
        // por completo con cualquiera de los dos, no con ambos.
        $store['telegram_verified']    = true;
        $store['telegram_bot_username'] = $result['bot_username'];
        $store['current_step']         = self::advanced_step( $store, 3 );
        update_option( self::OPTION_KEY, $store, false );

        self::log_event( 'success', 'Telegram conectado', array( 'bot_username' => $result['bot_username'] ) );

        return new WP_REST_Response( array(
            'success'      => true,
            'bot_username' => $result['bot_username'],
        ), 200 );
    }

    /**
     * PASO 4: Save bot configuration (nombre y mensaje de bienvenida).
     * Desde la 1.0.5 no hay instrucciones propias (system_prompt): todas las tiendas usan el mismo prompt.
     * Desde la 1.0.6 tampoco se elige el trato: el bot trata de tú en todas las tiendas (la 1.0.5 dejaba
     * elegir entre vos y usted).
     */
    public static function handle_save_config( $request ) {
        $params = $request->get_json_params();

        $bot_name          = sanitize_text_field( $params['bot_name'] ?? '' );
        $welcome_message   = sanitize_text_field( $params['welcome_message'] ?? '' );

        $store = get_option( self::OPTION_KEY, array() );
        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered',
            ), 400 );
        }

        // Validar que al menos un campo está presente
        if ( empty( $bot_name ) && empty( $welcome_message ) ) {
            return new WP_REST_Response( array(
                'error' => 'At least one field is required',
            ), 400 );
        }

        $config = array();
        if ( ! empty( $bot_name ) ) {
            $config['bot_name'] = $bot_name;
        }
        if ( ! empty( $welcome_message ) ) {
            $config['welcome_message'] = $welcome_message;
        }

        // Enviar al Backend
        $result = Chatbot_Assistant_Backend_Client::save_config( $store['tenant_id'], $config );

        if ( ! $result['success'] ) {
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] );
        }

        // Guardar localmente
        $store['bot_name']        = $bot_name;
        $store['welcome_message'] = $welcome_message;
        $store['current_step']    = self::advanced_step( $store, 4 );
        update_option( self::OPTION_KEY, $store, false );

        self::log_event( 'success', 'Paso 4: Bot configuration saved', array(
            'bot_name' => $bot_name,
        ) );

        return new WP_REST_Response( array(
            'success'          => true,
            'current_step'     => $store['current_step'],
        ), 200 );
    }

    /**
     * PASO 5: Activate bot.
     * Verifica que Paso 2 (WC) y Paso 3 (WhatsApp) estén completados.
     */
    public static function handle_activate( $request ) {
        $store = get_option( self::OPTION_KEY, array() );

        if ( empty( $store['tenant_id'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'Tenant not registered',
            ), 400 );
        }

        // WooCommerce sigue siendo obligatorio; el canal de mensajería ya no
        // exige WhatsApp específicamente — alcanza con al menos uno conectado
        // (mismo criterio que el Backend en POST /activate).
        if ( empty( $store['wc_verified'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'WooCommerce not verified. Complete Paso 2 first.',
            ), 400 );
        }

        if ( empty( $store['wa_verified'] ) && empty( $store['telegram_verified'] ) ) {
            return new WP_REST_Response( array(
                'error' => 'No hay ningún canal conectado. Completa el Paso 3 (WhatsApp o Telegram) primero.',
            ), 400 );
        }

        // Llamar a Backend para activar
        $result = Chatbot_Assistant_Backend_Client::activate_bot( $store['tenant_id'] );

        if ( ! $result['success'] ) {
            return new WP_REST_Response( array(
                'error'   => $result['error'],
                'code'    => $result['code'],
            ), $result['code'] );
        }

        // Actualizar estado local
        $store['status']       = 'active';
        $store['current_step'] = 5;
        update_option( self::OPTION_KEY, $store, false );

        self::log_event( 'success', 'Paso 5 completado: Bot activated', array() );

        return new WP_REST_Response( array(
            'success'       => true,
            'status'        => 'active',
            'current_step'  => 5,
        ), 200 );
    }

    /**
     * Busca un cliente de WooCommerce por billing_phone (meta de usuario).
     * No existe filtro por teléfono en la REST API nativa de WooCommerce
     * (billing.phone no está indexado) — por eso esta consulta se hace acá,
     * con acceso directo a WP_User_Query, en vez de en el MCP.
     *
     * Match exacto contra el valor tal cual está guardado en billing_phone.
     * Pendiente si hace falta normalizar formato (+506, espacios, guiones)
     * una vez que se vea en la práctica qué tan seguido falla por eso.
     */
    public static function handle_lookup_customer_by_phone( $request ) {
        $phone = sanitize_text_field( $request->get_param( 'phone' ) );

        if ( empty( $phone ) ) {
            return new WP_REST_Response( array( 'error' => 'Missing phone' ), 400 );
        }

        $users = get_users( array(
            'meta_key'   => 'billing_phone',
            'meta_value' => $phone,
            'number'     => 1,
            'fields'     => array( 'ID', 'user_email', 'display_name' ),
        ) );

        if ( empty( $users ) ) {
            return new WP_REST_Response( array( 'found' => false ), 200 );
        }

        $user = $users[0];

        return new WP_REST_Response( array(
            'found'        => true,
            'customer_id'  => $user->ID,
            'email'        => $user->user_email,
            'display_name' => $user->display_name,
        ), 200 );
    }

    /**
     * Busca PEDIDOS reales cuyo teléfono de facturación coincida — a
     * diferencia de handle_lookup_customer_by_phone (que busca una CUENTA),
     * esto encuentra un pedido sin importar si tiene cuenta o fue como
     * invitado (customer_id=0). Solo devuelve los ids — el Backend ya sabe
     * traer el detalle completo de cada uno vía la tool getOrder del MCP
     * (mismo formato/moneda/line_items que ya usa para todo lo demás), así
     * que acá no se duplica esa lógica.
     *
     * Soporta las dos formas de guardar pedidos de WooCommerce: HPOS (tablas
     * propias, wp_wc_order_addresses) y la forma clásica (post + postmeta) —
     * se detecta con OrderUtil, la misma API que usa el propio WooCommerce
     * para saber cuál está activa en esta tienda.
     */
    public static function handle_lookup_orders_by_phone( $request ) {
        global $wpdb;

        $phone = sanitize_text_field( $request->get_param( 'phone' ) );
        if ( empty( $phone ) ) {
            return new WP_REST_Response( array( 'error' => 'Missing phone' ), 400 );
        }

        $limit = 20; // de sobra — el Backend arma su propio top-N real después de mezclar con lo de la cuenta.

        $uses_hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        if ( $uses_hpos ) {
            $orders_table    = $wpdb->prefix . 'wc_orders';
            $addresses_table = $wpdb->prefix . 'wc_order_addresses';
            $order_ids       = $wpdb->get_col( $wpdb->prepare(
                "SELECT o.id FROM {$orders_table} o
                 INNER JOIN {$addresses_table} a ON a.order_id = o.id AND a.address_type = 'billing'
                 WHERE a.phone = %s AND o.type = 'shop_order'
                 ORDER BY o.date_created_gmt DESC
                 LIMIT %d",
                $phone,
                $limit
            ) );
        } else {
            // Forma clásica (sin HPOS) — el teléfono vive en postmeta.
            $order_ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_billing_phone'
                 WHERE pm.meta_value = %s AND p.post_type = 'shop_order'
                 ORDER BY p.post_date DESC
                 LIMIT %d",
                $phone,
                $limit
            ) );
        }

        return new WP_REST_Response( array(
            'order_ids' => array_map( 'intval', $order_ids ),
        ), 200 );
    }

    /**
     * POST /chatbot/v1/orders/{id}/apply-change (M10, 1.0.8). Aplica en PHP un cambio que el bot le hace a una compra
     * de varios vendedores (Dokan), en vez de por la API REST de WooCommerce.
     *
     * Por qué: Dokan vuelve a dividir el pedido padre cada vez que se actualiza por la REST (engancha
     * `woocommerce_rest_insert_shop_order_object`). Borra los sub-pedidos, crea otros con número nuevo, manda otra vez
     * el correo de "pedido nuevo" a cada vendedor y deja filas huérfanas en `dokan_orders` y `dokan_vendor_balance`.
     * Hecho con las funciones de WooCommerce en PHP, como desde wp-admin, no pasa (medido en la tienda de Docker,
     * 2026-11-08).
     *
     * Acciones (body JSON `action`):
     * - `check`: no cambia nada; responde 200 si el pedido existe. El Backend lo usa para saber si esta tienda ya
     *   tiene esta ruta (una versión anterior responde 404 rest_no_route) antes de ofrecerle el cambio al cliente.
     * - `cancel`: cancela cada sub-pedido y después el padre. Dokan no pasa "en espera" → "cancelado" del padre a los
     *   sub-pedidos (su lista de transiciones permitidas no la incluye), así que cancelar solo el padre dejaría vivos
     *   los pedidos que ven los vendedores. Solo pedidos que todavía se pueden editar (pendiente / en espera), igual
     *   que cancelarPedido en el Backend.
     * - `contact`: `billing` y/o `shipping` con los campos nuevos (teléfono, dirección). Se aplican al padre y a cada
     *   sub-pedido, porque cada vendedor despacha con los datos de SU sub-pedido.
     *
     * El Backend ya comprobó que el pedido es del cliente del chat (fetchCustomerOrder) antes de llamar acá.
     * Cambiar productos no pasa por acá: los sub-pedidos tendrían que rehacerse con su envío y comisión por vendedor,
     * que es justo lo que Dokan hace mal; esas compras se le piden a la tienda.
     */
    public static function handle_apply_order_change( $request ) {
        $order = wc_get_order( (int) $request['id'] );
        if ( ! $order || $order->get_parent_id() ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'order_not_found' ), 404 );
        }
        $params = (array) $request->get_json_params();
        $action = sanitize_key( $params['action'] ?? '' );
        $hijos  = wc_get_orders( array( 'parent' => $order->get_id(), 'type' => 'shop_order', 'limit' => -1 ) );

        if ( 'check' === $action ) {
            return new WP_REST_Response( array( 'ok' => true, 'sub_orders' => count( $hijos ) ), 200 );
        }

        if ( 'cancel' === $action ) {
            if ( ! $order->is_editable() ) {
                return new WP_REST_Response( array( 'ok' => false, 'error' => 'not_editable', 'status' => $order->get_status() ), 409 );
            }
            $nota = 'Cancelado por el cliente desde el chat del bot.';
            foreach ( $hijos as $hijo ) {
                if ( 'cancelled' !== $hijo->get_status() ) {
                    $hijo->update_status( 'cancelled', $nota );
                }
            }
            $order->update_status( 'cancelled', $nota );
            self::log_event( 'info', 'Pedido cancelado por el bot (varios vendedores)', array( 'order_id' => $order->get_id(), 'sub_orders' => count( $hijos ) ) );
            return new WP_REST_Response( array( 'ok' => true ), 200 );
        }

        if ( 'contact' === $action ) {
            // Solo los campos de contacto que el bot corrige; cualquier otro se ignora.
            $permitidos = array(
                'billing'  => array( 'phone' ),
                'shipping' => array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ),
            );
            $cambios = array();
            foreach ( $permitidos as $tipo => $campos ) {
                foreach ( $campos as $campo ) {
                    if ( isset( $params[ $tipo ][ $campo ] ) && is_scalar( $params[ $tipo ][ $campo ] ) ) {
                        $cambios[ "set_{$tipo}_{$campo}" ] = sanitize_text_field( (string) $params[ $tipo ][ $campo ] );
                    }
                }
            }
            if ( empty( $cambios ) ) {
                return new WP_REST_Response( array( 'ok' => false, 'error' => 'nothing_to_update' ), 400 );
            }
            foreach ( array_merge( array( $order ), $hijos ) as $pedido ) {
                foreach ( $cambios as $setter => $valor ) {
                    $pedido->$setter( $valor );
                }
                $pedido->save();
            }
            $order->add_order_note( 'Datos de contacto corregidos por el cliente desde el chat del bot.' );
            self::log_event( 'info', 'Datos de contacto de un pedido corregidos por el bot (varios vendedores)', array( 'order_id' => $order->get_id(), 'sub_orders' => count( $hijos ) ) );
            return new WP_REST_Response( array( 'ok' => true ), 200 );
        }

        return new WP_REST_Response( array( 'ok' => false, 'error' => 'unknown_action' ), 400 );
    }

    /**
     * Crea un par de credenciales WooCommerce directamente en la tabla `woocommerce_api_keys`
     * (no dependemos del controlador REST de WooCommerce).
     */
    public static function generate_wc_keys() {
        global $wpdb;

        $user = get_user_by( 'login', 'admin' );
        if ( ! $user ) {
            $users = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
            if ( ! empty( $users ) ) {
                $user = $users[0];
            }
        }
        if ( ! $user ) {
            self::log_event( 'error', 'No admin user for key generation', array() );
            return false;
        }

        // Generación de claves compatible con WooCommerce:
        // - consumer_key: 'ck_' . wc_rand_hash()
        // - consumer_secret: 'cs_' . wc_rand_hash()
        // - consumer_key almacenado en BD como wc_api_hash( $consumer_key )
        try {
            if ( function_exists( 'wc_rand_hash' ) ) {
                $consumer_key = 'ck_' . wc_rand_hash();
                $consumer_secret = 'cs_' . wc_rand_hash();
            } else {
                // Fallback si WC no ha definido helpers aún.
                $consumer_key = 'ck_' . bin2hex( random_bytes( 20 ) );
                $consumer_secret = 'cs_' . bin2hex( random_bytes( 20 ) );
            }

            $db_consumer_key = self::wc_db_consumer_key( $consumer_key );

            $truncated_key = substr( $consumer_key, -7 );

            $data = array(
                'user_id'         => (int) $user->ID,
                'description'     => 'provisioning',
                'permissions'     => 'read_write',
                'consumer_key'    => $db_consumer_key,
                'consumer_secret' => $consumer_secret,
                'truncated_key'   => $truncated_key,
            );

            $formats = array( '%d', '%s', '%s', '%s', '%s', '%s' );

            $wpdb->insert( $wpdb->prefix . 'woocommerce_api_keys', $data, $formats );

            if ( 0 === (int) $wpdb->insert_id ) {
                self::log_event( 'error', 'Direct key insert failed', array() );
                return false;
            }

            self::log_event( 'success', 'Direct keys inserted', array() );

            // `key_id` es el id de la fila: es lo único que el plugin guarda de la clave (ver delete_stored_wc_key).
            return array(
                'key'    => $consumer_key,
                'secret' => $consumer_secret,
                'key_id' => (int) $wpdb->insert_id,
            );
        } catch ( Exception $e ) {
            self::log_event( 'error', 'Direct key generation exception', array() );
            return false;
        }
    }

    /**
     * La consumer key tal como WooCommerce la guarda en `woocommerce_api_keys` (hasheada).
     */
    private static function wc_db_consumer_key( $consumer_key ) {
        return function_exists( 'wc_api_hash' )
            ? wc_api_hash( $consumer_key )
            : hash_hmac( 'sha256', $consumer_key, 'wc-api' );
    }

    /**
     * El paso del onboarding solo avanza: reconectar un canal, revalidar WooCommerce o guardar la
     * configuración con el bot ya activo no lo baja. Hasta el 2026-10-10 varios pasos se guardaban
     * con un número fijo y el panel quedaba en 4 con el bot activo hasta recargarlo (M4 en
     * PLAN_DE_CORRECCIONES.md del Backend).
     */
    private static function advanced_step( $store, $step ) {
        return max( (int) ( $store['current_step'] ?? 0 ), $step );
    }

    /**
     * Borra de `woocommerce_api_keys` la clave que el plugin tiene anotada y devuelve `$store` sin esa anotación
     * (no guarda la opción: lo hace quien llama). Se usa al reintentar el paso 2, al rotar y al desinstalar.
     *
     * La clave se anota por el id de su fila (`wc_key_id`, desde 1.0.8). Las tiendas que vienen de 1.0.7 o
     * anteriores pueden tener todavía la consumer key completa (`consumerKey`) si no abrieron el panel desde que
     * actualizaron (ver migrate_stored_wc_key); en ese caso se borra por la clave, como antes.
     */
    public static function delete_stored_wc_key( $store ) {
        global $wpdb;

        if ( ! empty( $store['wc_key_id'] ) ) {
            self::delete_wc_key_by_id( $store['wc_key_id'] );
        } elseif ( ! empty( $store['consumerKey'] ) ) {
            $wpdb->delete(
                $wpdb->prefix . 'woocommerce_api_keys',
                array( 'consumer_key' => self::wc_db_consumer_key( $store['consumerKey'] ) ),
                array( '%s' )
            );
        }
        unset( $store['wc_key_id'], $store['consumerKey'] );
        return $store;
    }

    /**
     * Borra una fila de `woocommerce_api_keys` por su id.
     */
    private static function delete_wc_key_by_id( $key_id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => (int) $key_id ), array( '%d' ) );
    }

    /**
     * Migración de 1.0.8: hasta 1.0.7 el plugin guardaba en sus opciones la consumer key COMPLETA, solo para
     * poder borrar la clave después. Alcanza con el id de su fila, que no sirve para entrar a la API. Busca esa
     * fila por la clave (WooCommerce la guarda hasheada) y cambia una cosa por la otra. Si la fila ya no existe
     * (alguien borró la clave a mano), solo se quita la clave guardada. Devuelve `$store` actualizado.
     */
    public static function migrate_stored_wc_key( $store ) {
        global $wpdb;

        if ( empty( $store['consumerKey'] ) ) {
            return $store;
        }
        $key_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT key_id FROM {$wpdb->prefix}woocommerce_api_keys WHERE consumer_key = %s",
            self::wc_db_consumer_key( $store['consumerKey'] )
        ) );
        unset( $store['consumerKey'] );
        if ( $key_id ) {
            $store['wc_key_id'] = (int) $key_id;
        }
        update_option( self::OPTION_KEY, $store, false );
        self::log_event( 'info', 'Clave de WooCommerce anotada por su id (migración 1.0.8)', array( 'encontrada' => (bool) $key_id ) );
        return $store;
    }

    /**
     * Cambia la clave de WooCommerce del bot por una nueva, sin dejarlo nunca sin una que sirva. Es el corazón
     * común del paso 2 (onboarding y reparación, M12) y de la rotación (1.0.8).
     *
     * Orden: se crea la clave nueva y se la manda al Backend (`/wc/validate`, que la verifica contra la tienda y
     * reemplaza la guardada); recién cuando el Backend la aceptó se borra la anterior. Si algo falla, se borra la
     * NUEVA (que nadie usa) y la anterior queda como estaba. Hasta 1.0.7 el paso 2 hacía lo contrario (borrar y
     * después crear), que solo era seguro mientras la tienda no tuviera una clave en uso.
     *
     * No guarda la opción: devuelve `$store` actualizado (con el id de la clave nueva, si salió bien) y quien
     * llama decide qué más anotar.
     *
     * @return array { ok: bool, store: array, error?: string, code?: mixed, result?: array }
     */
    private static function replace_wc_key( $store ) {
        $wc_keys = self::generate_wc_keys();
        if ( ! $wc_keys ) {
            return array( 'ok' => false, 'store' => $store, 'error' => 'no se pudo crear la clave nueva', 'code' => null );
        }

        $result = Chatbot_Assistant_Backend_Client::validate_wc(
            $store['tenant_id'],
            $wc_keys['key'],
            $wc_keys['secret'],
            Chatbot_Assistant_Backend_Client::get_store_url() . '/wp-json/wc/v3'
        );
        if ( ! $result['success'] ) {
            self::delete_wc_key_by_id( $wc_keys['key_id'] );
            return array( 'ok' => false, 'store' => $store, 'error' => $result['error'], 'code' => $result['code'] );
        }

        // El Backend ya usa la clave nueva: ahora sí se borra la anterior.
        $store              = self::delete_stored_wc_key( $store );
        $store['wc_key_id'] = $wc_keys['key_id'];
        return array( 'ok' => true, 'store' => $store, 'result' => $result );
    }

    /**
     * Rota las claves de WooCommerce del bot (1.0.8, botón del panel y `wp chatbot rotate-wc-keys`). La tienda ya
     * tiene una clave en uso; el cambio lo hace replace_wc_key, que no la borra hasta que el Backend aceptó la nueva.
     *
     * @return array { success: bool, error?: string, rotated_at?: string }
     */
    public static function rotate_wc_keys() {
        // Un solo cambio de clave a la vez (ver take_wc_key_lock): un segundo clic, o la reparación automática
        // corriendo justo ahora.
        if ( ! self::take_wc_key_lock() ) {
            // Textos para el dueño de la tienda (regla 24 del Backend): amables y sin jerga. El detalle técnico va a
            // la bitácora (log_event), no al mensaje.
            return array( 'success' => false, 'error' => 'Ya estamos cambiando la clave en este momento. Espera un minuto y recarga la página para ver cómo quedó.' );
        }
        try {
            $store = self::fresh_store();
            if ( empty( $store['tenant_id'] ) || empty( $store['wc_verified'] ) ) {
                return array( 'success' => false, 'error' => 'Tu tienda todavía se está conectando con el bot. Podrás cambiar la clave cuando el paso 2 aparezca como verificado.' );
            }

            $replaced = self::replace_wc_key( $store );
            if ( ! $replaced['ok'] ) {
                self::log_event( 'error', 'Rotación fallida: ' . $replaced['error'], array( 'code' => $replaced['code'] ) );
                return array( 'success' => false, 'error' => 'No pudimos cambiar la clave en este momento. Tu clave actual sigue funcionando, así que el bot no se ve afectado. Intenta de nuevo en unos minutos.' );
            }

            $store                  = $replaced['store'];
            $store['wc_rotated_at'] = current_time( 'mysql' );
            update_option( self::OPTION_KEY, $store, false );
            self::log_event( 'success', 'Claves de WooCommerce rotadas' );
            return array( 'success' => true, 'rotated_at' => $store['wc_rotated_at'] );
        } finally {
            self::release_wc_key_lock();
        }
    }

    /**
     * Reparación automática (M12, 1.0.8): la agenda el aviso `wc.credentials_invalid` del Backend (WooCommerce le
     * rechazó la clave al bot) y corre con wp-cron, o sea con la próxima visita al sitio, sin esperar a que el
     * dueño abra wp-admin. Es el paso 2 forzado: con `wc_verified` en false, crea una clave nueva por
     * replace_wc_key, con su espera entre intentos si vuelve a fallar.
     */
    public static function repair_wc_keys() {
        self::log_event( 'info', 'Reparación de la clave de WooCommerce (aviso del Backend)' );
        self::maybe_run_pending_provision( true );
    }

    /**
     * POST /chatbot/v1/wc/rotate-keys (botón del panel). Ver rotate_wc_keys.
     */
    public static function handle_rotate_wc_keys( $request ) {
        $result = self::rotate_wc_keys();
        return new WP_REST_Response( $result, $result['success'] ? 200 : 422 );
    }

    /**
     * Registra un evento en la bitácora de auditoría local.
     * Mantiene solo las últimas AUDIT_LIMIT entradas, ordenadas de más reciente a más antigua.
     */
    public static function log_event( $level, $message, $context = array() ) {
        $audit = get_option( self::AUDIT_OPTION_KEY, array() );
        if ( ! is_array( $audit ) ) {
            $audit = array();
        }
        array_unshift( $audit, array(
            'level'      => sanitize_text_field( $level ),
            'message'    => sanitize_text_field( $message ),
            'context'    => $context,
            'created_at' => current_time( 'mysql' ),
        ) );
        $audit = array_slice( $audit, 0, self::AUDIT_LIMIT );
        update_option( self::AUDIT_OPTION_KEY, $audit, false );
    }

    /**
     * Vacía la bitácora de auditoría.
     */
    public static function clear_audit_log() {
        update_option( self::AUDIT_OPTION_KEY, array(), false );
    }

    /**
     * Devuelve las entradas de la bitácora para mostrar en el panel admin.
     */
    public static function get_audit_log() {
        $audit = get_option( self::AUDIT_OPTION_KEY, array() );
        return is_array( $audit ) ? $audit : array();
    }
}
