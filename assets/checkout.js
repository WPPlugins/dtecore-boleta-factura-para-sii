/* Checkout clásico: RUT, razón social y giro solo se muestran al elegir "Factura". No hace nada en el checkout de
   bloques (ahí WooCommerce oculta los campos con las reglas del plugin). */
( function () {
	function iniciar() {
		var sel = document.getElementById( 'dtecore_documento' );
		if ( ! sel || sel.dataset.dtecoreListo ) {
			return;
		}
		sel.dataset.dtecoreListo = '1';
		function mostrar() {
			document.querySelectorAll( '.dtecore-solo-factura' ).forEach( function ( f ) {
				f.style.display = 'factura' === sel.value ? '' : 'none';
			} );
		}
		sel.addEventListener( 'change', mostrar );
		if ( window.jQuery ) {
			window.jQuery( sel ).on( 'change', mostrar );
		}
		mostrar();
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', iniciar );
	} else {
		iniciar();
	}
	// WooCommerce vuelve a pintar el formulario al actualizar el checkout.
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout', iniciar );
	}
} )();
