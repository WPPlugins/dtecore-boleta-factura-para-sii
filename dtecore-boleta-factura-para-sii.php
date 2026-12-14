<?php
/**
 * Plugin Name:          DTECore – Boleta y Factura Electrónica para el SII
 * Plugin URI:           https://dtecore.cl/woocommerce
 * Description:          Emite automáticamente la boleta o factura electrónica de cada pedido pagado y la nota de crédito al reembolsar, con DTECore. Para contribuyentes del SII (Chile); no es un servicio del SII.
 * Version:              0.4.1
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               PC Reballing SpA
 * Author URI:           https://dtecore.cl
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          dtecore-boleta-factura-para-sii
 * WC requires at least: 8.6
 * WC tested up to:      10.3
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DTECORE_WC_VERSION', '0.4.1' );
define( 'DTECORE_WC_ARCHIVO', __FILE__ );

// Compatible con pedidos en tablas propias (HPOS) y con el checkout de bloques.
add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

/**
 * Aviso de requisito faltante, solo en Escritorio y Plugins (no en todo el administrador) y solo a quien puede
 * activar plugins.
 */
function dtecore_wc_aviso_requisito( string $mensaje ): void {
	add_action( 'admin_notices', static function () use ( $mensaje ) {
		$pantalla = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $pantalla || ! in_array( $pantalla->id, array( 'dashboard', 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $mensaje ) . '</p></div>';
	} );
}

add_action( 'plugins_loaded', static function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		dtecore_wc_aviso_requisito( __( 'DTECore – Boleta y Factura Electrónica para el SII necesita WooCommerce activo.', 'dtecore-boleta-factura-para-sii' ) );
		return;
	}
	if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
		dtecore_wc_aviso_requisito( __( 'DTECore – Boleta y Factura Electrónica para el SII necesita la extensión sodium de PHP para guardar la API Key cifrada.', 'dtecore-boleta-factura-para-sii' ) );
		return;
	}

	$dir = plugin_dir_path( __FILE__ ) . 'includes/';
	require_once $dir . 'class-dtecore-rut.php';
	require_once $dir . 'class-dtecore-documento.php';
	require_once $dir . 'class-dtecore-api.php';
	require_once $dir . 'class-dtecore-ajustes.php';
	require_once $dir . 'class-dtecore-checkout.php';
	require_once $dir . 'class-dtecore-emision.php';
	require_once $dir . 'class-dtecore-admin.php';

	DTECore_Ajustes::iniciar();
	DTECore_Checkout::iniciar();
	DTECore_Emision::iniciar();
	DTECore_Admin::iniciar();
} );
