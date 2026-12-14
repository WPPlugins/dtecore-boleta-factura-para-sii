<?php
/**
 * Cliente HTTP de la API de DTECore (X-Api-Key). La llave se guarda cifrada con las sales de WordPress.
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Api {

	public const OPCION_URL   = 'dtecore_api_url';
	public const OPCION_LLAVE = 'dtecore_api_key';
	public const URL_DEFECTO  = 'https://api.siisolutions.cl';

	/**
	 * Respuesta normalizada.
	 *
	 * @param ?string $url_base Dirección a usar en vez de la guardada (prueba de conexión). Nunca se guarda.
	 * @param ?string $llave    API Key a usar en vez de la guardada (prueba de conexión). Nunca se guarda.
	 * @return array{status:int,json:?array,cuerpo:string,error:string}
	 */
	public static function solicitar( string $metodo, string $ruta, ?array $cuerpo = null, int $timeout = 30, ?string $url_base = null, ?string $llave = null ): array {
		$llave = null === $llave || '' === trim( $llave ) ? self::llave() : trim( $llave );
		if ( '' === $llave ) {
			return array( 'status' => 401, 'json' => null, 'cuerpo' => '', 'error' => 'Falta la API Key de DTECore.' );
		}
		$url_base = null === $url_base || '' === trim( $url_base ) ? self::url() : untrailingslashit( trim( $url_base ) );
		if ( ! self::url_valida( $url_base ) ) {
			return array( 'status' => 0, 'json' => null, 'cuerpo' => '', 'error' => 'La URL de la API debe empezar con https://' );
		}
		$args = array(
			'method'  => $metodo,
			'timeout' => $timeout,
			'headers' => array(
				'X-Api-Key'    => $llave,
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json; charset=utf-8',
				'User-Agent'   => 'DTECore-WooCommerce/' . DTECORE_WC_VERSION . '; ' . home_url(),
			),
		);
		if ( null !== $cuerpo ) {
			$args['body'] = wp_json_encode( $cuerpo );
		}
		$respuesta = wp_remote_request( $url_base . $ruta, $args );
		if ( is_wp_error( $respuesta ) ) {
			return array( 'status' => 0, 'json' => null, 'cuerpo' => '', 'error' => $respuesta->get_error_message() );
		}
		$texto = (string) wp_remote_retrieve_body( $respuesta );
		$json  = json_decode( $texto, true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $respuesta ),
			'json'   => is_array( $json ) ? $json : null,
			'cuerpo' => $texto,
			'error'  => '',
		);
	}

	public static function emitir( string $ruta, array $cuerpo ): array {
		return self::solicitar( 'POST', $ruta, $cuerpo, 60 );
	}

	/** ¿Ya se emitió esta operación? (GET /dte/operaciones/{tipo}/{id}). */
	public static function consultar_operacion( int $codigo, string $id_operacion ): array {
		return self::solicitar( 'GET', '/dte/operaciones/' . $codigo . '/' . rawurlencode( $id_operacion ) );
	}

	/**
	 * Prueba de conexión: datos de la empresa, ambiente, módulo y folios. Con $url o $llave prueba esos valores
	 * sin guardarlos ni tocar los guardados.
	 */
	public static function estado( ?string $url = null, ?string $llave = null ): array {
		return self::solicitar( 'GET', '/conector/woocommerce/estado', null, 20, $url, $llave );
	}

	/**
	 * Solo HTTPS: la API Key viaja en cada petición. El filtro `dtecore_wc_permitir_http` (para una API de pruebas en
	 * localhost, por ejemplo) permite http://.
	 */
	public static function url_valida( string $url ): bool {
		$partes = wp_parse_url( trim( $url ) );
		if ( ! is_array( $partes ) || empty( $partes['host'] ) || isset( $partes['user'] ) || isset( $partes['pass'] ) || isset( $partes['query'] ) || isset( $partes['fragment'] ) ) {
			return false;
		}
		$esquema = strtolower( (string) ( $partes['scheme'] ?? '' ) );
		if ( 'https' === $esquema ) {
			return true;
		}
		return 'http' === $esquema && (bool) apply_filters( 'dtecore_wc_permitir_http', false, $url );
	}

	/** PDF del documento (binario). */
	public static function pdf( int $codigo, int $folio ): array {
		return self::solicitar( 'GET', '/dte/documentos/' . $codigo . '/' . $folio . '/pdf', null, 60 );
	}

	public static function url(): string {
		$url = trim( (string) get_option( self::OPCION_URL, self::URL_DEFECTO ) );
		return untrailingslashit( '' !== $url ? $url : self::URL_DEFECTO );
	}

	// ── API Key cifrada ───────────────────────────────────────────────────────────────────────────────────────────

	public static function llave(): string {
		$guardada = (string) get_option( self::OPCION_LLAVE, '' );
		return '' === $guardada ? '' : self::descifrar( $guardada );
	}

	public static function tiene_llave(): bool {
		return '' !== self::llave();
	}

	public static function guardar_llave( string $llave ): void {
		$llave = trim( $llave );
		update_option( self::OPCION_LLAVE, '' === $llave ? '' : self::cifrar( $llave ), false );
	}

	private static function clave(): string {
		// 'dtecore-woocommerce' es el nombre antiguo del plugin: se conserva para que la API Key ya guardada se siga
		// descifrando. No es un identificador de WordPress (slug ni text domain).
		return sodium_crypto_generichash( wp_salt( 'auth' ) . 'dtecore-woocommerce', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	private static function cifrar( string $texto ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $texto, $nonce, self::clave() ) );
	}

	private static function descifrar( string $guardado ): string {
		if ( ! str_starts_with( $guardado, 'v1:' ) ) {
			return '';
		}
		$datos = base64_decode( substr( $guardado, 3 ), true );
		if ( false === $datos || strlen( $datos ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $datos, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$texto = sodium_crypto_secretbox_open( substr( $datos, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::clave() );
		// Si cambiaron las sales de WordPress la llave ya no se puede leer: hay que volver a pegarla.
		return false === $texto ? '' : $texto;
	}
}
