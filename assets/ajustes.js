/* Botón "Probar conexión" de WooCommerce → Ajustes → DTECore. Los datos (nonce, textos, ids) llegan en dtecoreAjustes
   mediante wp_add_inline_script. Prueba lo escrito en pantalla sin guardarlo. */
( function () {
	var cfg = window.dtecoreAjustes || {};
	var boton = document.getElementById( 'dtecore-probar' );
	if ( ! boton ) {
		return;
	}
	boton.addEventListener( 'click', function () {
		var out = document.getElementById( 'dtecore-resultado' );
		var url = document.getElementById( cfg.campoUrl );
		var llave = document.getElementById( cfg.campoLlave );
		out.textContent = cfg.probando || '';
		out.style.color = '';
		var body = new URLSearchParams( {
			action: 'dtecore_probar_conexion',
			_ajax_nonce: cfg.nonce || '',
			url: url ? url.value : '',
			llave: llave ? llave.value : ''
		} );
		fetch( cfg.ajaxurl || window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				out.textContent = ( j && j.data && j.data.mensaje ) || cfg.fallo || '';
				out.style.color = j && j.success ? '#1a7f37' : '#b32d2e';
			} )
			.catch( function () {
				out.textContent = cfg.fallo || '';
				out.style.color = '#b32d2e';
			} );
	} );
} )();
