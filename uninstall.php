<?php
/**
 * Al desinstalar: borra los ajustes, la API Key y la cola pendiente. Los datos de los pedidos (folio emitido)
 * se conservan: son el respaldo de qué documento tiene cada venta.
 *
 * @package DTECore_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array(
	'dtecore_api_url',
	'dtecore_api_key',
	'dtecore_activo',
	'dtecore_estados',
	'dtecore_permitir_factura',
	'dtecore_emitir_nc',
	'dtecore_enviar_correo',
	'dtecore_sucursal',
) as $dtecore_wc_opcion ) {
	delete_option( $dtecore_wc_opcion );
}
delete_transient( 'dtecore_requieren_accion' );
delete_site_transient( 'dtecore_wc_manifiesto' ); // caché del manifiesto de actualizaciones (versión de dtecore.cl)

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dtecore\\_bloqueo\\_%'" );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'dtecore' );
}
