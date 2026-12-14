<?php
/**
 * Campos del checkout: boleta o factura, RUT, razón social y giro.
 *
 * - Checkout de bloques: Additional Checkout Fields API (WC 8.9+), ubicación "order". Se guardan como
 *   meta "_wc_other/dtecore/<campo>".
 * - Checkout clásico: campos de facturación; se guardan como meta "_dtecore_<campo>".
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Checkout {

	public static function iniciar(): void {
		add_action( 'woocommerce_init', array( __CLASS__, 'registrar_bloques' ) );
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( __CLASS__, 'validar_bloques' ), 10, 3 );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'campos_clasicos' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validar_clasico' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'guardar_clasico' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'script_clasico' ) );
	}

	/** Checkout clásico: los datos de la empresa solo se muestran al elegir factura. Solo se carga en la página del checkout. */
	public static function script_clasico(): void {
		if ( ! DTECore_Ajustes::permite_factura() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		wp_enqueue_script(
			'dtecore-checkout',
			plugins_url( 'assets/checkout.js', DTECORE_WC_ARCHIVO ),
			array(),
			DTECORE_WC_VERSION,
			true
		);
	}

	/** Valor de un campo del pedido, venga del checkout de bloques o del clásico. "documento" devuelve boleta | factura. */
	public static function leer( WC_Order $pedido, string $campo ): string {
		$clasico = $pedido->get_meta( '_dtecore_' . str_replace( '-', '_', $campo ) );
		if ( '' !== (string) $clasico ) {
			return (string) $clasico;
		}
		if ( 'documento' === $campo ) {
			$casilla = $pedido->get_meta( '_wc_other/dtecore/factura' );
			if ( true === $casilla || '1' === (string) $casilla || 'true' === (string) $casilla ) {
				return 'factura';
			}
		}
		return (string) $pedido->get_meta( '_wc_other/dtecore/' . $campo );
	}

	// ── Checkout de bloques ───────────────────────────────────────────────────────────────────────────────────────

	/**
	 * Casilla "Necesito factura" (sin marcar = boleta). Con WooCommerce 9.9+ los datos de la empresa solo aparecen, y son
	 * obligatorios, cuando la casilla está marcada; en versiones anteriores se ven siempre y los exige validar_bloques().
	 */
	public static function registrar_bloques(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! DTECore_Ajustes::permite_factura() ) {
			return;
		}
		$condicional = defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' );
		$con_factura = self::regla_factura( true );
		$sin_factura = self::regla_factura( false );

		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'dtecore/factura',
				'label'         => __( 'Necesito factura (con RUT de empresa)', 'dtecore-boleta-factura-para-sii' ),
				'optionalLabel' => __( 'Necesito factura (con RUT de empresa)', 'dtecore-boleta-factura-para-sii' ),
				'location'      => 'order',
				'type'          => 'checkbox',
			)
		);
		$campos = array(
			'dtecore/rut'          => __( 'RUT de la empresa', 'dtecore-boleta-factura-para-sii' ),
			'dtecore/razon-social' => __( 'Razón social', 'dtecore-boleta-factura-para-sii' ),
			'dtecore/giro'         => __( 'Giro', 'dtecore-boleta-factura-para-sii' ),
		);
		foreach ( $campos as $id => $etiqueta ) {
			$campo = array(
				'id'            => $id,
				'label'         => $etiqueta,
				/* translators: %s: nombre del campo del checkout */
				'optionalLabel' => $condicional ? $etiqueta : sprintf( __( '%s (solo para factura)', 'dtecore-boleta-factura-para-sii' ), $etiqueta ),
				'location'      => 'order',
				'type'          => 'text',
				'required'      => $condicional ? $con_factura : false,
			);
			if ( $condicional ) {
				$campo['hidden'] = $sin_factura;
			}
			if ( 'dtecore/rut' === $id ) {
				// Solo atributos que admite la Additional Checkout Fields API (placeholder no está permitido).
				$campo['attributes']        = array( 'autocomplete' => 'off', 'title' => __( 'Con puntos y guion, por ejemplo 76.123.456-7', 'dtecore-boleta-factura-para-sii' ) );
				$campo['sanitize_callback'] = static fn( $valor ) => DTECore_Rut::formatear( sanitize_text_field( (string) $valor ) );
				$campo['validate_callback'] = static function ( $valor ) {
					if ( '' !== trim( (string) $valor ) && ! DTECore_Rut::es_valido( (string) $valor ) ) {
						return new WP_Error( 'dtecore_rut', __( 'El RUT no es válido: revisa el número y el dígito verificador.', 'dtecore-boleta-factura-para-sii' ) );
					}
					return true;
				};
			}
			woocommerce_register_additional_checkout_field( $campo );
		}
	}

	/** Regla JSON Schema de WooCommerce: la casilla "Necesito factura" está (o no) marcada. */
	private static function regla_factura( bool $marcada ): array {
		$casilla = $marcada ? array( 'const' => true ) : array( 'not' => array( 'const' => true ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'checkout' => array(
					'properties' => array(
						'additional_fields' => array(
							'properties' => array( 'dtecore/factura' => $casilla ),
						),
					),
				),
			),
		);
	}

	/**
	 * Con factura, RUT, razón social y giro son obligatorios (respaldo para WooCommerce sin campos condicionales).
	 *
	 * @param WP_Error $errores Errores acumulados.
	 * @param array    $campos  Valores de la ubicación "order" por id.
	 */
	public static function validar_bloques( $errores, $campos, $grupo = '' ): void {
		if ( empty( $campos['dtecore/factura'] ) ) {
			return;
		}
		foreach ( self::faltantes( (string) ( $campos['dtecore/rut'] ?? '' ), (string) ( $campos['dtecore/razon-social'] ?? '' ), (string) ( $campos['dtecore/giro'] ?? '' ) ) as $codigo => $mensaje ) {
			if ( ! in_array( $codigo, $errores->get_error_codes(), true ) ) {
				$errores->add( $codigo, $mensaje );
			}
		}
	}

	// ── Checkout clásico ──────────────────────────────────────────────────────────────────────────────────────────

	public static function campos_clasicos( array $campos ): array {
		if ( ! DTECore_Ajustes::permite_factura() ) {
			return $campos;
		}
		$campos['billing']['dtecore_documento']    = array(
			'type'     => 'select',
			'label'    => __( 'Documento tributario', 'dtecore-boleta-factura-para-sii' ),
			'options'  => array( 'boleta' => __( 'Boleta', 'dtecore-boleta-factura-para-sii' ), 'factura' => __( 'Factura', 'dtecore-boleta-factura-para-sii' ) ),
			'priority' => 25,
			'class'    => array( 'form-row-wide' ),
		);
		$campos['billing']['dtecore_rut']          = array( 'label' => __( 'RUT (para factura)', 'dtecore-boleta-factura-para-sii' ), 'priority' => 26, 'class' => array( 'form-row-first' ) );
		$campos['billing']['dtecore_razon_social'] = array( 'label' => __( 'Razón social (para factura)', 'dtecore-boleta-factura-para-sii' ), 'priority' => 27, 'class' => array( 'form-row-last' ) );
		$campos['billing']['dtecore_giro']         = array( 'label' => __( 'Giro (para factura)', 'dtecore-boleta-factura-para-sii' ), 'priority' => 28, 'class' => array( 'form-row-wide' ) );
		return $campos;
	}

	public static function validar_clasico( array $datos, WP_Error $errores ): void {
		if ( 'factura' !== ( $datos['dtecore_documento'] ?? '' ) ) {
			return;
		}
		foreach ( self::faltantes( (string) ( $datos['dtecore_rut'] ?? '' ), (string) ( $datos['dtecore_razon_social'] ?? '' ), (string) ( $datos['dtecore_giro'] ?? '' ) ) as $codigo => $mensaje ) {
			$errores->add( $codigo, $mensaje );
		}
	}

	public static function guardar_clasico( WC_Order $pedido, array $datos ): void {
		foreach ( array( 'documento', 'rut', 'razon_social', 'giro' ) as $campo ) {
			$valor = trim( (string) ( $datos[ 'dtecore_' . $campo ] ?? '' ) );
			if ( '' === $valor ) {
				continue;
			}
			$pedido->update_meta_data( '_dtecore_' . $campo, 'rut' === $campo ? DTECore_Rut::formatear( $valor ) : sanitize_text_field( $valor ) );
		}
	}

	/** @return array<string,string> */
	private static function faltantes( string $rut, string $razon, string $giro ): array {
		$errores = array();
		if ( ! DTECore_Rut::es_valido( $rut ) ) {
			$errores['dtecore_rut'] = __( 'Para factura ingresa un RUT válido.', 'dtecore-boleta-factura-para-sii' );
		}
		if ( '' === trim( $razon ) ) {
			$errores['dtecore_razon'] = __( 'Para factura ingresa la razón social.', 'dtecore-boleta-factura-para-sii' );
		}
		if ( '' === trim( $giro ) ) {
			$errores['dtecore_giro'] = __( 'Para factura ingresa el giro.', 'dtecore-boleta-factura-para-sii' );
		}
		return $errores;
	}
}
