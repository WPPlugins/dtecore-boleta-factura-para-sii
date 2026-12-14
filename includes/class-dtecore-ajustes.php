<?php
/**
 * Pestaña WooCommerce → Ajustes → DTECore: conexión, cuándo emitir y prueba de conexión.
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Ajustes {

	public const TAB = 'dtecore';

	public static function iniciar(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( __CLASS__, 'pestana' ), 60 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( __CLASS__, 'mostrar' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( __CLASS__, 'guardar' ) );
		add_action( 'wp_ajax_dtecore_probar_conexion', array( __CLASS__, 'probar_conexion' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'scripts' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DTECORE_WC_ARCHIVO ), array( __CLASS__, 'enlace_ajustes' ) );
	}

	// ── Valores ───────────────────────────────────────────────────────────────────────────────────────────────────

	public static function activo(): bool {
		return 'yes' === get_option( 'dtecore_activo', 'no' ) && DTECore_Api::tiene_llave();
	}

	/** Estados del pedido (sin "wc-") que disparan la emisión. */
	public static function estados(): array {
		$estados = (array) get_option( 'dtecore_estados', array( 'wc-processing', 'wc-completed' ) );
		return array_map( static fn( $e ) => preg_replace( '/^wc-/', '', (string) $e ), $estados );
	}

	public static function permite_factura(): bool {
		return 'yes' === get_option( 'dtecore_permitir_factura', 'yes' );
	}

	public static function emitir_nc(): bool {
		return 'yes' === get_option( 'dtecore_emitir_nc', 'yes' );
	}

	public static function config_documento(): array {
		return array(
			'enviar_correo'   => 'yes' === get_option( 'dtecore_enviar_correo', 'yes' ),
			'sucursal_codigo' => (string) get_option( 'dtecore_sucursal', '' ),
			'fecha'           => wp_date( 'Y-m-d', null, new DateTimeZone( 'America/Santiago' ) ),
		);
	}

	// ── Pantalla ──────────────────────────────────────────────────────────────────────────────────────────────────

	public static function pestana( array $tabs ): array {
		$tabs[ self::TAB ] = 'DTECore';
		return $tabs;
	}

	public static function enlace_ajustes( array $enlaces ): array {
		$url = admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB );
		array_unshift( $enlaces, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Ajustes', 'dtecore-boleta-factura-para-sii' ) . '</a>' );
		return $enlaces;
	}

	private static function campos(): array {
		$estados = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		return array(
			array(
				'title' => __( 'Conexión con DTECore', 'dtecore-boleta-factura-para-sii' ),
				'type'  => 'title',
				'desc'  => __( 'Copia la API Key desde tu portal DTECore (Opciones Generales → API Key de Integración). Cada pedido pagado se emite una sola vez, aunque WooCommerce reintente.', 'dtecore-boleta-factura-para-sii' ),
				'id'    => 'dtecore_conexion',
			),
			array(
				'title'   => __( 'URL de la API', 'dtecore-boleta-factura-para-sii' ),
				'id'      => DTECore_Api::OPCION_URL,
				'type'    => 'text',
				'default' => DTECore_Api::URL_DEFECTO,
				'css'     => 'min-width:360px;',
			),
			array(
				'title'       => __( 'API Key', 'dtecore-boleta-factura-para-sii' ),
				'id'          => 'dtecore_api_key_entrada',
				'type'        => 'password',
				'placeholder' => DTECore_Api::tiene_llave() ? __( 'Guardada (déjala vacía para no cambiarla)', 'dtecore-boleta-factura-para-sii' ) : '',
				'desc'        => '<button type="button" class="button" id="dtecore-probar">' . esc_html__( 'Probar conexión', 'dtecore-boleta-factura-para-sii' ) . '</button> <span id="dtecore-resultado"></span>',
				'css'         => 'min-width:360px;',
			),
			array(
				'title'   => __( 'Emitir documentos', 'dtecore-boleta-factura-para-sii' ),
				'id'      => 'dtecore_activo',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Activar la emisión automática (pruébala primero con tu empresa en certificación).', 'dtecore-boleta-factura-para-sii' ),
			),
			array( 'type' => 'sectionend', 'id' => 'dtecore_conexion' ),
			array(
				'title' => __( 'Cuándo y qué emitir', 'dtecore-boleta-factura-para-sii' ),
				'type'  => 'title',
				'id'    => 'dtecore_emision',
			),
			array(
				'title'   => __( 'Estados que emiten', 'dtecore-boleta-factura-para-sii' ),
				'id'      => 'dtecore_estados',
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => $estados,
				'default' => array( 'wc-processing', 'wc-completed' ),
				'desc_tip' => __( 'Una transferencia marcada como pagada a mano no pasa por "pago completo": incluye el estado al que la mueves.', 'dtecore-boleta-factura-para-sii' ),
			),
			array(
				'title'   => __( 'Factura en el checkout', 'dtecore-boleta-factura-para-sii' ),
				'id'      => 'dtecore_permitir_factura',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'Permitir que el comprador pida factura (RUT, razón social y giro). Si no, siempre boleta.', 'dtecore-boleta-factura-para-sii' ),
			),
			array(
				'title'   => __( 'Notas de crédito', 'dtecore-boleta-factura-para-sii' ),
				'id'      => 'dtecore_emitir_nc',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'Emitir la nota de crédito automáticamente al reembolsar (total o parcial).', 'dtecore-boleta-factura-para-sii' ),
			),
			array(
				'title'   => __( 'Enviar el documento por correo', 'dtecore-boleta-factura-para-sii' ),
				'id'      => 'dtecore_enviar_correo',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'DTECore envía el PDF al correo del comprador (entregar la boleta es obligatorio).', 'dtecore-boleta-factura-para-sii' ),
			),
			array(
				'title'    => __( 'Código de sucursal SII', 'dtecore-boleta-factura-para-sii' ),
				'id'       => 'dtecore_sucursal',
				'type'     => 'text',
				'default'  => '',
				'desc_tip' => __( 'Opcional. Vacío = sucursal principal de tu empresa en DTECore.', 'dtecore-boleta-factura-para-sii' ),
			),
			array( 'type' => 'sectionend', 'id' => 'dtecore_emision' ),
		);
	}

	public static function mostrar(): void {
		woocommerce_admin_fields( self::campos() );
	}

	/** Script del botón "Probar conexión": solo en WooCommerce → Ajustes → pestaña DTECore. */
	public static function scripts( string $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo decide si cargar el script de la pestaña.
		if ( 'woocommerce_page_wc-settings' !== $hook || self::TAB !== ( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' ) ) {
			return;
		}
		wp_enqueue_script( 'dtecore-ajustes', plugins_url( 'assets/ajustes.js', DTECORE_WC_ARCHIVO ), array(), DTECORE_WC_VERSION, true );
		wp_add_inline_script(
			'dtecore-ajustes',
			'window.dtecoreAjustes = ' . wp_json_encode( array(
				'ajaxurl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'dtecore_probar' ),
				'campoUrl'   => DTECore_Api::OPCION_URL,
				'campoLlave' => 'dtecore_api_key_entrada',
				'probando'   => __( 'Probando…', 'dtecore-boleta-factura-para-sii' ),
				'fallo'      => __( 'No se pudo probar.', 'dtecore-boleta-factura-para-sii' ),
			) ) . ';',
			'before'
		);
	}

	public static function guardar(): void {
		$campos = array_filter( self::campos(), static fn( $c ) => ( $c['id'] ?? '' ) !== 'dtecore_api_key_entrada' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce ya verificó el nonce de la pantalla de ajustes.
		$url = isset( $_POST[ DTECore_Api::OPCION_URL ] ) ? trim( esc_url_raw( wp_unslash( $_POST[ DTECore_Api::OPCION_URL ] ) ) ) : '';
		if ( '' !== $url && ! DTECore_Api::url_valida( $url ) ) {
			// La URL inválida no se guarda (queda la anterior); el resto de los ajustes sí.
			$campos = array_filter( $campos, static fn( $c ) => ( $c['id'] ?? '' ) !== DTECore_Api::OPCION_URL );
			WC_Admin_Settings::add_error( __( 'La URL de la API debe empezar con https:// (la API Key viaja en cada petición). No se guardó.', 'dtecore-boleta-factura-para-sii' ) );
		}
		woocommerce_update_options( $campos );
		$llave = isset( $_POST['dtecore_api_key_entrada'] ) ? sanitize_text_field( wp_unslash( $_POST['dtecore_api_key_entrada'] ) ) : '';
		// phpcs:enable
		if ( '' !== $llave ) {
			DTECore_Api::guardar_llave( $llave );
		}
	}

	/**
	 * Prueba con lo escrito en pantalla o, si está vacío, con lo guardado. No guarda ni modifica nada: los valores
	 * de prueba van directo a la petición, así una emisión en curso nunca usa una URL o llave de prueba.
	 */
	public static function probar_conexion(): void {
		check_ajax_referer( 'dtecore_probar' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'mensaje' => __( 'Sin permiso.', 'dtecore-boleta-factura-para-sii' ) ), 403 );
		}
		$url   = isset( $_POST['url'] ) ? trim( esc_url_raw( wp_unslash( $_POST['url'] ) ) ) : '';
		$llave = isset( $_POST['llave'] ) ? sanitize_text_field( wp_unslash( $_POST['llave'] ) ) : '';
		if ( '' !== $url && ! DTECore_Api::url_valida( $url ) ) {
			wp_send_json_error( array( 'mensaje' => __( 'La URL de la API debe empezar con https://', 'dtecore-boleta-factura-para-sii' ) ) );
		}
		$r = DTECore_Api::estado( '' !== $url ? $url : null, '' !== $llave ? $llave : null );

		$j = $r['json'] ?? array();
		if ( 200 !== $r['status'] ) {
			$mensaje = 401 === $r['status'] ? __( 'API Key inválida.', 'dtecore-boleta-factura-para-sii' ) : ( $j['error'] ?? $r['error'] ?: sprintf( 'HTTP %d', $r['status'] ) );
			wp_send_json_error( array( 'mensaje' => $mensaje ) );
		}
		$texto = sprintf(
			/* translators: 1: razón social, 2: ambiente */
			__( 'Conectado a %1$s (%2$s).', 'dtecore-boleta-factura-para-sii' ),
			$j['razonSocial'] ?? '?',
			$j['ambiente'] ?? '?'
		);
		if ( isset( $j['moduloActivo'] ) && ! $j['moduloActivo'] ) {
			$texto .= ' ' . __( 'El conector WooCommerce aún no está contratado en tu plan: actívalo en DTECore → Mi plan.', 'dtecore-boleta-factura-para-sii' );
			wp_send_json_error( array( 'mensaje' => $texto ) );
		}
		wp_send_json_success( array( 'mensaje' => $texto ) );
	}
}
