<?php
/**
 * Emisión en segundo plano (Action Scheduler): venta al pagarse el pedido y nota de crédito al reembolsarlo.
 *
 * Un pedido nunca se emite dos veces: el ID de operación woo:<sitio>:<pedido>:venta lo valida la API siempre, y antes de
 * emitir se consulta si ya existe. Errores temporales se reintentan (1, 5, 15, 60 y 240 min); los definitivos dejan el
 * pedido en "Requiere acción" con el motivo, y desde el pedido se puede reintentar.
 *
 * Meta del pedido: _dtecore_estado (en_cola | reintentando | emitido | requiere_accion), _dtecore_codigo, _dtecore_folio,
 * _dtecore_fecha, _dtecore_error, _dtecore_intentos, _dtecore_nc (folios de notas de crédito por reembolso).
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Emision {

	public const GRUPO     = 'dtecore';
	public const ACCION    = 'dtecore_emitir';
	public const ACCION_NC = 'dtecore_nota_credito';

	public const EMITIDO         = 'emitido';
	public const EN_COLA         = 'en_cola';
	public const REINTENTANDO    = 'reintentando';
	public const REQUIERE_ACCION = 'requiere_accion';

	public static function iniciar(): void {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'al_cambiar_estado' ), 20, 3 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'al_pagar' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'al_reembolsar' ), 20, 2 );
		add_action( self::ACCION, array( __CLASS__, 'procesar_venta' ), 10, 1 );
		add_action( self::ACCION_NC, array( __CLASS__, 'procesar_nota_credito' ), 10, 2 );
	}

	// ── Disparadores ──────────────────────────────────────────────────────────────────────────────────────────────

	public static function al_cambiar_estado( $pedido_id, $desde, $hacia ): void {
		if ( in_array( (string) $hacia, DTECore_Ajustes::estados(), true ) ) {
			self::encolar_venta( (int) $pedido_id );
		}
	}

	public static function al_pagar( $pedido_id ): void {
		$pedido = wc_get_order( $pedido_id );
		if ( $pedido && in_array( $pedido->get_status(), DTECore_Ajustes::estados(), true ) ) {
			self::encolar_venta( (int) $pedido_id );
		}
	}

	public static function al_reembolsar( $pedido_id, $reembolso_id ): void {
		if ( ! DTECore_Ajustes::activo() || ! DTECore_Ajustes::emitir_nc() ) {
			return;
		}
		$args = array( (int) $pedido_id, (int) $reembolso_id );
		if ( ! as_has_scheduled_action( self::ACCION_NC, $args, self::GRUPO ) ) {
			as_enqueue_async_action( self::ACCION_NC, $args, self::GRUPO );
		}
	}

	/** Pone la venta en la cola (una sola acción pendiente por pedido). También la usa el botón "Reintentar". */
	public static function encolar_venta( int $pedido_id, bool $manual = false ): void {
		if ( ! DTECore_Ajustes::activo() ) {
			return;
		}
		$pedido = wc_get_order( $pedido_id );
		if ( ! $pedido || $pedido instanceof WC_Order_Refund || self::EMITIDO === $pedido->get_meta( '_dtecore_estado' ) ) {
			return;
		}
		if ( as_has_scheduled_action( self::ACCION, array( $pedido_id ), self::GRUPO ) ) {
			if ( ! $manual ) {
				return;
			}
			as_unschedule_all_actions( self::ACCION, array( $pedido_id ), self::GRUPO );
		}
		if ( $manual ) {
			$pedido->update_meta_data( '_dtecore_intentos', 0 );
		}
		$pedido->update_meta_data( '_dtecore_estado', self::EN_COLA );
		$pedido->save();
		// Sin "unique" de Action Scheduler: compara solo acción y grupo (no los argumentos) y descartaría los demás pedidos.
		as_enqueue_async_action( self::ACCION, array( $pedido_id ), self::GRUPO );
	}

	// ── Venta ─────────────────────────────────────────────────────────────────────────────────────────────────────

	public static function procesar_venta( $pedido_id ): void {
		$pedido = wc_get_order( (int) $pedido_id );
		if ( ! $pedido || self::EMITIDO === $pedido->get_meta( '_dtecore_estado' ) ) {
			return;
		}
		if ( ! self::bloquear( 'venta-' . $pedido->get_id() ) ) {
			return; // Otro proceso lo está emitiendo ahora mismo.
		}
		try {
			$datos = self::normalizar( $pedido );
			$error = DTECore_Documento::validar_venta( $datos );
			if ( null !== $error ) {
				self::requiere_accion( $pedido, $error );
				return;
			}
			$doc = DTECore_Documento::venta( $datos, DTECore_Ajustes::config_documento() );
			$id  = DTECore_Documento::id_venta( $datos['sitio'], $pedido->get_id() );

			// ¿Ya quedó emitido (p. ej. se cortó la conexión justo después de emitir)?
			$previa = DTECore_Api::consultar_operacion( $doc['codigo'], $id );
			if ( 200 === $previa['status'] && ! empty( $previa['json']['emitida'] ) && (int) ( $previa['json']['folio'] ?? 0 ) > 0 ) {
				self::marcar_emitido( $pedido, $doc['codigo'], (int) $previa['json']['folio'], (string) ( $previa['json']['fechaEmision'] ?? '' ) );
				return;
			}

			$r = DTECore_Api::emitir( $doc['ruta'], $doc['cuerpo'] );
			$c = DTECore_Documento::clasificar( $r['status'], $r['json'], $r['error'] );
			switch ( $c['accion'] ) {
				case 'ok':
				case 'duplicado':
					self::marcar_emitido( $pedido, $doc['codigo'], (int) $c['folio'], $doc['cuerpo']['fechaEmision'] );
					break;
				case 'reintentar':
					self::reintentar_o_detener( $pedido, self::ACCION, array( $pedido->get_id() ), $c['mensaje'] );
					break;
				default:
					self::requiere_accion( $pedido, $c['mensaje'] );
			}
		} finally {
			self::liberar( 'venta-' . $pedido->get_id() );
		}
	}

	private static function marcar_emitido( WC_Order $pedido, int $codigo, int $folio, string $fecha ): void {
		$pedido->update_meta_data( '_dtecore_estado', self::EMITIDO );
		$pedido->update_meta_data( '_dtecore_codigo', $codigo );
		$pedido->update_meta_data( '_dtecore_folio', $folio );
		$pedido->update_meta_data( '_dtecore_fecha', '' !== $fecha ? substr( $fecha, 0, 10 ) : wp_date( 'Y-m-d' ) );
		$pedido->delete_meta_data( '_dtecore_error' );
		$pedido->add_order_note( sprintf(
			/* translators: 1: tipo de documento, 2: folio */
			__( 'DTECore: %1$s N° %2$d emitida.', 'dtecore-boleta-factura-para-sii' ),
			DTECore_Documento::NOMBRES[ $codigo ] ?? (string) $codigo,
			$folio
		) );
		$pedido->save();
	}

	// ── Nota de crédito ───────────────────────────────────────────────────────────────────────────────────────────

	public static function procesar_nota_credito( $pedido_id, $reembolso_id ): void {
		$pedido    = wc_get_order( (int) $pedido_id );
		$reembolso = wc_get_order( (int) $reembolso_id );
		if ( ! $pedido || ! $reembolso instanceof WC_Order_Refund ) {
			return;
		}
		$notas = (array) $pedido->get_meta( '_dtecore_nc' );
		if ( isset( $notas[ (int) $reembolso_id ]['folio'] ) ) {
			return; // Ya emitida.
		}
		// La venta aún no tiene documento: se espera a que lo tenga (o queda para revisión).
		if ( self::EMITIDO !== $pedido->get_meta( '_dtecore_estado' ) ) {
			self::reintentar_o_detener( $pedido, self::ACCION_NC, array( (int) $pedido_id, (int) $reembolso_id ),
				__( 'El reembolso espera que la venta tenga su documento.', 'dtecore-boleta-factura-para-sii' ), 'nc-' . (int) $reembolso_id );
			return;
		}
		if ( ! self::bloquear( 'nc-' . (int) $reembolso_id ) ) {
			return;
		}
		try {
			$datos      = self::normalizar( $pedido );
			$monto      = abs( (float) $reembolso->get_amount() );
			$doc        = DTECore_Documento::nota_credito(
				$datos,
				array(
					'id'       => $reembolso->get_id(),
					'monto'    => $monto,
					'lineas'   => self::lineas_reembolso( $reembolso ),
					// Completo = el primer reembolso devuelve todo el pedido.
					'completo' => abs( $monto - (float) $pedido->get_total() ) < 1 && count( $pedido->get_refunds() ) === 1,
					'motivo'   => $reembolso->get_reason(),
				),
				array(
					'codigo' => (int) $pedido->get_meta( '_dtecore_codigo' ),
					'folio'  => (int) $pedido->get_meta( '_dtecore_folio' ),
					'fecha'  => (string) $pedido->get_meta( '_dtecore_fecha' ),
				),
				DTECore_Ajustes::config_documento()
			);
			$id     = DTECore_Documento::id_nota_credito( $datos['sitio'], $pedido->get_id(), $reembolso->get_id() );
			$previa = DTECore_Api::consultar_operacion( DTECore_Documento::NOTA_CREDITO, $id );
			$folio  = ( 200 === $previa['status'] && ! empty( $previa['json']['emitida'] ) ) ? (int) ( $previa['json']['folio'] ?? 0 ) : 0;
			if ( $folio <= 0 ) {
				$r = DTECore_Api::emitir( $doc['ruta'], $doc['cuerpo'] );
				$c = DTECore_Documento::clasificar( $r['status'], $r['json'], $r['error'] );
				if ( 'reintentar' === $c['accion'] ) {
					self::reintentar_o_detener( $pedido, self::ACCION_NC, array( (int) $pedido_id, (int) $reembolso_id ), $c['mensaje'], 'nc-' . (int) $reembolso_id );
					return;
				}
				if ( 'definitivo' === $c['accion'] ) {
					/* translators: %1$d: número del reembolso, %2$s: motivo del error */
					$pedido->add_order_note( sprintf( __( 'DTECore: no se pudo emitir la nota de crédito del reembolso #%1$d: %2$s', 'dtecore-boleta-factura-para-sii' ), $reembolso->get_id(), $c['mensaje'] ) );
					$notas[ $reembolso->get_id() ] = array( 'error' => $c['mensaje'] );
					$pedido->update_meta_data( '_dtecore_nc', $notas );
					$pedido->save();
					return;
				}
				$folio = (int) $c['folio'];
			}
			$notas[ $reembolso->get_id() ] = array( 'folio' => $folio, 'fecha' => $doc['cuerpo']['fechaEmision'] );
			$pedido->update_meta_data( '_dtecore_nc', $notas );
			/* translators: %d: folio de la nota de crédito */
			$pedido->add_order_note( sprintf( __( 'DTECore: nota de crédito N° %d emitida por el reembolso.', 'dtecore-boleta-factura-para-sii' ), $folio ) );
			$pedido->save();
		} finally {
			self::liberar( 'nc-' . (int) $reembolso_id );
		}
	}

	// ── Reintentos ────────────────────────────────────────────────────────────────────────────────────────────────

	private static function reintentar_o_detener( WC_Order $pedido, string $accion, array $args, string $mensaje, string $clave = 'venta' ): void {
		$meta     = '_dtecore_intentos' . ( 'venta' === $clave ? '' : '_' . $clave );
		$intentos = (int) $pedido->get_meta( $meta );
		$esperas  = DTECore_Documento::ESPERAS_MINUTOS;
		if ( $intentos >= count( $esperas ) ) {
			if ( 'venta' === $clave ) {
				self::requiere_accion( $pedido, $mensaje );
			} else {
				$pedido->add_order_note( __( 'DTECore: la nota de crédito no se pudo emitir tras varios intentos: ', 'dtecore-boleta-factura-para-sii' ) . $mensaje );
				$pedido->save();
			}
			return;
		}
		$pedido->update_meta_data( $meta, $intentos + 1 );
		if ( 'venta' === $clave ) {
			$pedido->update_meta_data( '_dtecore_estado', self::REINTENTANDO );
			$pedido->update_meta_data( '_dtecore_error', $mensaje );
		}
		$pedido->save();
		as_schedule_single_action( time() + $esperas[ $intentos ] * MINUTE_IN_SECONDS, $accion, $args, self::GRUPO );
	}

	private static function requiere_accion( WC_Order $pedido, string $mensaje ): void {
		$pedido->update_meta_data( '_dtecore_estado', self::REQUIERE_ACCION );
		$pedido->update_meta_data( '_dtecore_error', $mensaje );
		$pedido->add_order_note( __( 'DTECore: no se emitió el documento. ', 'dtecore-boleta-factura-para-sii' ) . $mensaje );
		$pedido->save();
	}

	private static function bloquear( string $clave ): bool {
		return (bool) add_option( 'dtecore_bloqueo_' . $clave, time(), '', false )
			|| ( (int) get_option( 'dtecore_bloqueo_' . $clave ) < time() - 300 && update_option( 'dtecore_bloqueo_' . $clave, time(), false ) );
	}

	private static function liberar( string $clave ): void {
		delete_option( 'dtecore_bloqueo_' . $clave );
	}

	// ── Pedido → arreglo plano ────────────────────────────────────────────────────────────────────────────────────

	/** Identificador corto y estable del sitio (distingue dos tiendas que usan la misma empresa en DTECore). */
	public static function sitio(): string {
		return substr( md5( (string) get_option( 'siteurl' ) ), 0, 8 );
	}

	public static function normalizar( WC_Order $pedido ): array {
		$documento = DTECore_Checkout::leer( $pedido, 'documento' );
		$lineas    = array();
		foreach ( $pedido->get_items( 'line_item' ) as $item ) {
			/** @var WC_Order_Item_Product $item */
			$producto = $item->get_product();
			$lineas[] = array(
				'sku'      => $producto ? (string) $producto->get_sku() : '',
				'nombre'   => $item->get_name(),
				'cantidad' => (float) $item->get_quantity(),
				'subtotal' => (float) $item->get_subtotal() + (float) $item->get_subtotal_tax(),
				'total'    => (float) $item->get_total() + (float) $item->get_total_tax(),
				'exento'   => self::es_exento( $item, $producto ),
			);
		}
		$cargos = array();
		foreach ( $pedido->get_items( 'fee' ) as $cargo ) {
			$cargos[] = array(
				'sku'      => '',
				'nombre'   => $cargo->get_name(),
				'cantidad' => 1,
				'subtotal' => (float) $cargo->get_total() + (float) $cargo->get_total_tax(),
				'total'    => (float) $cargo->get_total() + (float) $cargo->get_total_tax(),
				'exento'   => self::es_exento( $cargo, null ),
			);
		}
		$envio = array();
		foreach ( $pedido->get_items( 'shipping' ) as $despacho ) {
			$envio[] = array(
				'sku'      => '',
				/* translators: %s: nombre del método de despacho */
				'nombre'   => sprintf( __( 'Despacho: %s', 'dtecore-boleta-factura-para-sii' ), $despacho->get_name() ),
				'cantidad' => 1,
				'subtotal' => (float) $despacho->get_total() + (float) $despacho->get_total_tax(),
				'total'    => (float) $despacho->get_total() + (float) $despacho->get_total_tax(),
				'exento'   => self::es_exento( $despacho, null ),
			);
		}
		$direccion = trim( $pedido->get_billing_address_1() . ' ' . $pedido->get_billing_address_2() );
		return array(
			'id'           => $pedido->get_id(),
			'numero'       => $pedido->get_order_number(),
			'sitio'        => self::sitio(),
			'moneda'       => $pedido->get_currency(),
			'tipo'         => DTECore_Ajustes::permite_factura() && 'factura' === $documento ? 'factura' : 'boleta',
			'rut'          => DTECore_Checkout::leer( $pedido, 'rut' ),
			'razon_social' => DTECore_Checkout::leer( $pedido, 'razon-social' ),
			'giro'         => DTECore_Checkout::leer( $pedido, 'giro' ),
			'nombre'       => trim( $pedido->get_billing_first_name() . ' ' . $pedido->get_billing_last_name() ) ?: $pedido->get_billing_company(),
			'email'        => $pedido->get_billing_email(),
			'telefono'     => $pedido->get_billing_phone(),
			'direccion'    => $direccion,
			'comuna'       => $pedido->get_billing_city(),
			'ciudad'       => $pedido->get_billing_city(),
			'medio_pago'   => $pedido->get_payment_method_title(),
			'lineas'       => $lineas,
			'cargos'       => $cargos,
			'envio'        => $envio,
		);
	}

	/** Líneas del reembolso con montos positivos (WooCommerce los guarda negativos). */
	private static function lineas_reembolso( WC_Order_Refund $reembolso ): array {
		$lineas = array();
		foreach ( $reembolso->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$total = abs( (float) $item->get_total() + (float) $item->get_total_tax() );
			if ( $total <= 0 ) {
				continue;
			}
			$producto = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
			$cantidad = $item instanceof WC_Order_Item_Product ? abs( (float) $item->get_quantity() ) : 1;
			$lineas[] = array(
				'sku'      => $producto ? (string) $producto->get_sku() : '',
				'nombre'   => $item->get_name(),
				'cantidad' => $cantidad > 0 ? $cantidad : 1,
				'subtotal' => $total,
				'total'    => $total,
				'exento'   => self::es_exento( $item, $producto ),
			);
		}
		return $lineas;
	}

	/**
	 * El documento refleja lo que cobró la tienda: si la tienda calcula impuestos y la línea (producto, despacho o cargo)
	 * no lleva IVA, va exenta. Un producto con la meta _dtecore_exento = yes va exento siempre (tiendas sin impuestos).
	 * Sin impuestos activados en WooCommerce, los precios se toman como finales con IVA incluido.
	 */
	private static function es_exento( WC_Order_Item $item, $producto ): bool {
		if ( $producto && 'yes' === $producto->get_meta( '_dtecore_exento' ) ) {
			return true;
		}
		if ( ! wc_tax_enabled() ) {
			return false;
		}
		$total = abs( (float) $item->get_total() );
		$iva   = abs( (float) $item->get_total_tax() );
		return $total > 0 && $iva < 0.005;
	}
}
