<?php
/**
 * Pedido en el administrador (panel DTECore, columna en el listado, reintentar) y descarga del PDF
 * para el administrador y para el comprador dueño del pedido (Mi cuenta → Pedidos).
 *
 * El PDF pasa por WordPress: la API Key nunca llega al navegador.
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Admin {

	public static function iniciar(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'registrar_panel' ) );

		// Listado de pedidos: HPOS y tabla clásica de entradas.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columna' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'celda_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columna' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'celda_clasica' ), 10, 2 );

		add_action( 'admin_post_dtecore_pdf', array( __CLASS__, 'descargar_pdf' ) );
		add_action( 'admin_post_nopriv_dtecore_pdf', array( __CLASS__, 'descargar_pdf' ) );
		add_action( 'admin_post_dtecore_reintentar', array( __CLASS__, 'reintentar' ) );
		add_action( 'admin_notices', array( __CLASS__, 'aviso_pendientes' ) );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'accion_mi_cuenta' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'enlace_detalle_pedido' ) );
	}

	// ── Panel en el pedido ────────────────────────────────────────────────────────────────────────────────────────

	public static function registrar_panel(): void {
		$pantalla = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'dtecore-documento', 'DTECore', array( __CLASS__, 'panel' ), $pantalla, 'side', 'high' );
	}

	/** @param WP_Post|WC_Order $objeto */
	public static function panel( $objeto ): void {
		$pedido = $objeto instanceof WC_Order ? $objeto : wc_get_order( $objeto->ID );
		if ( ! $pedido ) {
			return;
		}
		$estado = (string) $pedido->get_meta( '_dtecore_estado' );
		echo '<p>' . wp_kses_post( self::etiqueta( $pedido ) ) . '</p>';

		if ( DTECore_Emision::EMITIDO === $estado ) {
			echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( self::url_pdf( $pedido ) ) . '">' . esc_html__( 'Ver PDF', 'dtecore-boleta-factura-para-sii' ) . '</a></p>';
		}
		foreach ( (array) $pedido->get_meta( '_dtecore_nc' ) as $reembolso_id => $nc ) {
			if ( ! empty( $nc['folio'] ) ) {
				/* translators: %d: folio de la nota de crédito */
				echo '<p>' . esc_html( sprintf( __( 'Nota de crédito N° %d', 'dtecore-boleta-factura-para-sii' ), (int) $nc['folio'] ) )
					. ' · <a target="_blank" rel="noopener" href="' . esc_url( self::url_pdf( $pedido, (int) $reembolso_id ) ) . '">PDF</a></p>';
			} elseif ( ! empty( $nc['error'] ) ) {
				/* translators: %1$d: número del reembolso, %2$s: motivo del error */
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( __( 'Reembolso #%1$d sin nota de crédito: %2$s', 'dtecore-boleta-factura-para-sii' ), (int) $reembolso_id, (string) $nc['error'] ) ) . '</p>';
			}
		}
		$error = (string) $pedido->get_meta( '_dtecore_error' );
		if ( '' !== $error && DTECore_Emision::EMITIDO !== $estado ) {
			echo '<p style="color:#b32d2e">' . esc_html( $error ) . '</p>';
		}
		if ( DTECore_Emision::EMITIDO !== $estado && DTECore_Ajustes::activo() ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=dtecore_reintentar&pedido=' . $pedido->get_id() ),
				'dtecore_reintentar_' . $pedido->get_id()
			);
			$texto = '' === $estado ? __( 'Emitir ahora', 'dtecore-boleta-factura-para-sii' ) : __( 'Reintentar', 'dtecore-boleta-factura-para-sii' );
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $texto ) . '</a></p>';
		}
		if ( ! DTECore_Ajustes::activo() ) {
			echo '<p class="description">' . esc_html__( 'La emisión automática está desactivada en WooCommerce → Ajustes → DTECore.', 'dtecore-boleta-factura-para-sii' ) . '</p>';
		}
	}

	// ── Listado de pedidos ────────────────────────────────────────────────────────────────────────────────────────

	public static function columna( array $columnas ): array {
		$nuevas = array();
		foreach ( $columnas as $clave => $titulo ) {
			$nuevas[ $clave ] = $titulo;
			if ( 'order_status' === $clave ) {
				$nuevas['dtecore'] = __( 'Documento', 'dtecore-boleta-factura-para-sii' );
			}
		}
		if ( ! isset( $nuevas['dtecore'] ) ) {
			$nuevas['dtecore'] = __( 'Documento', 'dtecore-boleta-factura-para-sii' );
		}
		return $nuevas;
	}

	public static function celda_hpos( string $columna, $pedido ): void {
		if ( 'dtecore' === $columna && $pedido instanceof WC_Order ) {
			echo wp_kses_post( self::etiqueta( $pedido ) );
		}
	}

	public static function celda_clasica( string $columna, int $post_id ): void {
		if ( 'dtecore' === $columna ) {
			$pedido = wc_get_order( $post_id );
			if ( $pedido ) {
				echo wp_kses_post( self::etiqueta( $pedido ) );
			}
		}
	}

	private static function etiqueta( WC_Order $pedido ): string {
		$estado = (string) $pedido->get_meta( '_dtecore_estado' );
		switch ( $estado ) {
			case DTECore_Emision::EMITIDO:
				$codigo = (int) $pedido->get_meta( '_dtecore_codigo' );
				$nombre = DTECore_Documento::NOMBRES[ $codigo ] ?? (string) $codigo;
				return '<span style="color:#1a7f37">' . esc_html( $nombre . ' N° ' . (int) $pedido->get_meta( '_dtecore_folio' ) ) . '</span>';
			case DTECore_Emision::EN_COLA:
				return esc_html__( 'En cola', 'dtecore-boleta-factura-para-sii' );
			case DTECore_Emision::REINTENTANDO:
				return '<span style="color:#996800">' . esc_html__( 'Reintentando', 'dtecore-boleta-factura-para-sii' ) . '</span>';
			case DTECore_Emision::REQUIERE_ACCION:
				return '<strong style="color:#b32d2e">' . esc_html__( 'Requiere acción', 'dtecore-boleta-factura-para-sii' ) . '</strong>';
			default:
				return '<span style="color:#888">—</span>';
		}
	}

	/**
	 * Aviso cuando hay pedidos que no se pudieron emitir. Solo en las pantallas de WooCommerce (pedidos, ajustes y
	 * su panel), no en todo el administrador.
	 */
	public static function aviso_pendientes(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! DTECore_Ajustes::activo() ) {
			return;
		}
		$pantalla = get_current_screen();
		$id       = $pantalla ? (string) $pantalla->id : '';
		if ( ! in_array( $id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-admin' ), true ) ) {
			return;
		}
		$cantidad = get_transient( 'dtecore_requieren_accion' );
		if ( false === $cantidad ) {
			$ids      = wc_get_orders( array(
				'limit'      => 50,
				'return'     => 'ids',
				'meta_key'   => '_dtecore_estado', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => DTECore_Emision::REQUIERE_ACCION, // phpcs:ignore WordPress.DB.SlowDBQuery
			) );
			$cantidad = count( $ids );
			set_transient( 'dtecore_requieren_accion', $cantidad, 10 * MINUTE_IN_SECONDS );
		}
		if ( (int) $cantidad > 0 ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( sprintf(
					/* translators: %d: cantidad de pedidos */
					_n( 'DTECore: %d pedido pagado no tiene su boleta o factura. Ábrelo para ver el motivo y reintentar.', 'DTECore: %d pedidos pagados no tienen su boleta o factura. Ábrelos para ver el motivo y reintentar.', (int) $cantidad, 'dtecore-boleta-factura-para-sii' ),
					(int) $cantidad
				) )
			);
		}
	}

	public static function reintentar(): void {
		$pedido_id = isset( $_GET['pedido'] ) ? absint( $_GET['pedido'] ) : 0;
		check_admin_referer( 'dtecore_reintentar_' . $pedido_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Sin permiso.', 'dtecore-boleta-factura-para-sii' ), 403 );
		}
		DTECore_Emision::encolar_venta( $pedido_id, true );
		delete_transient( 'dtecore_requieren_accion' );
		$pedido = wc_get_order( $pedido_id );
		wp_safe_redirect( $pedido ? $pedido->get_edit_order_url() : admin_url() );
		exit;
	}

	// ── PDF ───────────────────────────────────────────────────────────────────────────────────────────────────────

	/** URL del PDF de la venta o, con $reembolso_id, de su nota de crédito. */
	public static function url_pdf( WC_Order $pedido, int $reembolso_id = 0 ): string {
		$args = array(
			'action' => 'dtecore_pdf',
			'pedido' => $pedido->get_id(),
			'clave'  => $pedido->get_order_key(),
		);
		if ( $reembolso_id > 0 ) {
			$args['reembolso'] = $reembolso_id;
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Solo el administrador o el comprador dueño del pedido, siempre con la clave del pedido (la misma que WooCommerce usa
	 * en la página "Pedido recibido"). Un pedido de cliente registrado exige además su sesión; uno de invitado, solo la clave.
	 */
	public static function descargar_pdf(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- enlace de solo lectura; la autorización es la clave del pedido (hash_equals) o la capacidad edit_shop_orders, igual que la página "Pedido recibido" de WooCommerce.
		$pedido = wc_get_order( isset( $_GET['pedido'] ) ? absint( $_GET['pedido'] ) : 0 );
		$clave  = isset( $_GET['clave'] ) ? sanitize_text_field( wp_unslash( $_GET['clave'] ) ) : '';
		if ( ! $pedido || $pedido instanceof WC_Order_Refund ) {
			wp_die( esc_html__( 'Pedido no encontrado.', 'dtecore-boleta-factura-para-sii' ), 404 );
		}
		$es_admin  = current_user_can( 'edit_shop_orders' );
		$cliente   = (int) $pedido->get_customer_id();
		$es_dueno  = '' !== $clave && hash_equals( $pedido->get_order_key(), $clave )
			&& ( 0 === $cliente || $cliente === get_current_user_id() );
		if ( ! $es_admin && ! $es_dueno ) {
			wp_die( esc_html__( 'Sin permiso para ver este documento.', 'dtecore-boleta-factura-para-sii' ), 403 );
		}

		$reembolso_id = isset( $_GET['reembolso'] ) ? absint( $_GET['reembolso'] ) : 0;
		// phpcs:enable
		if ( $reembolso_id > 0 ) {
			$notas  = (array) $pedido->get_meta( '_dtecore_nc' );
			$codigo = DTECore_Documento::NOTA_CREDITO;
			$folio  = (int) ( $notas[ $reembolso_id ]['folio'] ?? 0 );
		} else {
			$codigo = (int) $pedido->get_meta( '_dtecore_codigo' );
			$folio  = DTECore_Emision::EMITIDO === $pedido->get_meta( '_dtecore_estado' ) ? (int) $pedido->get_meta( '_dtecore_folio' ) : 0;
		}
		if ( $folio <= 0 || $codigo <= 0 ) {
			wp_die( esc_html__( 'El documento aún no está emitido.', 'dtecore-boleta-factura-para-sii' ), 404 );
		}

		$r = DTECore_Api::pdf( $codigo, $folio );
		if ( 200 !== $r['status'] || ! str_starts_with( $r['cuerpo'], '%PDF' ) ) {
			wp_die( esc_html__( 'No se pudo obtener el PDF desde DTECore. Intenta de nuevo en unos minutos.', 'dtecore-boleta-factura-para-sii' ), 502 );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="DTE_' . $codigo . '_' . $folio . '.pdf"' );
		header( 'Content-Length: ' . strlen( $r['cuerpo'] ) );
		echo $r['cuerpo']; // phpcs:ignore WordPress.Security.EscapeOutput -- binario PDF.
		exit;
	}

	// ── Mi cuenta ─────────────────────────────────────────────────────────────────────────────────────────────────

	public static function accion_mi_cuenta( array $acciones, WC_Order $pedido ): array {
		if ( DTECore_Emision::EMITIDO === $pedido->get_meta( '_dtecore_estado' ) ) {
			$codigo = (int) $pedido->get_meta( '_dtecore_codigo' );
			$acciones['dtecore_pdf'] = array(
				'url'  => self::url_pdf( $pedido ),
				'name' => DTECore_Documento::es_boleta( $codigo ) ? __( 'Boleta', 'dtecore-boleta-factura-para-sii' ) : __( 'Factura', 'dtecore-boleta-factura-para-sii' ),
			);
		}
		return $acciones;
	}

	/** En "Pedido recibido" y en Mi cuenta → pedido. Si aún no se emite, se avisa que llegará al correo. */
	public static function enlace_detalle_pedido( WC_Order $pedido ): void {
		if ( ! DTECore_Ajustes::activo() ) {
			return;
		}
		if ( DTECore_Emision::EMITIDO !== $pedido->get_meta( '_dtecore_estado' ) ) {
			if ( $pedido->is_paid() ) {
				echo '<p class="dtecore-documento">' . esc_html__( 'Tu boleta o factura electrónica se está emitiendo: la recibirás en tu correo en unos minutos.', 'dtecore-boleta-factura-para-sii' ) . '</p>';
			}
			return;
		}
		$codigo = (int) $pedido->get_meta( '_dtecore_codigo' );
		$nombre = DTECore_Documento::NOMBRES[ $codigo ] ?? '';
		printf(
			'<p class="dtecore-documento"><a class="button" target="_blank" rel="noopener" href="%1$s">%2$s</a></p>',
			esc_url( self::url_pdf( $pedido ) ),
			/* translators: %1$s: tipo de documento, %2$d: folio */
			esc_html( sprintf( __( 'Descargar %1$s N° %2$d', 'dtecore-boleta-factura-para-sii' ), $nombre, (int) $pedido->get_meta( '_dtecore_folio' ) ) )
		);
	}
}
