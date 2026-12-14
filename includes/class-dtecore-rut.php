<?php
/**
 * RUT chileno: limpieza, validación del dígito verificador y formato.
 *
 * Lógica pura (sin WordPress) para poder probarla con PHP plano.
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Rut {

	/** RUT genérico del SII para boletas sin receptor identificado. */
	public const GENERICO = '66666666-6';

	/** Deja solo dígitos y K, en mayúscula: "12.345.678-k" → "12345678K". */
	public static function limpiar( string $rut ): string {
		return strtoupper( (string) preg_replace( '/[^0-9kK]/', '', $rut ) );
	}

	/** Dígito verificador (módulo 11) de un cuerpo numérico. */
	public static function dv( string $cuerpo ): string {
		$suma   = 0;
		$factor = 2;
		for ( $i = strlen( $cuerpo ) - 1; $i >= 0; $i-- ) {
			$suma  += (int) $cuerpo[ $i ] * $factor;
			$factor = 7 === $factor ? 2 : $factor + 1;
		}
		$resto = 11 - ( $suma % 11 );
		if ( 11 === $resto ) {
			return '0';
		}
		return 10 === $resto ? 'K' : (string) $resto;
	}

	/** True si el RUT tiene cuerpo numérico de 7 u 8 dígitos y su dígito verificador cuadra. */
	public static function es_valido( string $rut ): bool {
		$limpio = self::limpiar( $rut );
		if ( ! preg_match( '/^(\d{7,8})([0-9K])$/', $limpio, $m ) ) {
			return false;
		}
		return self::dv( $m[1] ) === $m[2];
	}

	/**
	 * Separa en [cuerpo, dv] para la API ("rut" y "digito"). Quita ceros a la izquierda del cuerpo.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function partes( string $rut ): ?array {
		if ( ! self::es_valido( $rut ) ) {
			return null;
		}
		$limpio = self::limpiar( $rut );
		return array( ltrim( substr( $limpio, 0, -1 ), '0' ), substr( $limpio, -1 ) );
	}

	/** "12345678K" → "12.345.678-K" (si es válido; si no, lo devuelve tal cual). */
	public static function formatear( string $rut ): string {
		$p = self::partes( $rut );
		if ( null === $p ) {
			return $rut;
		}
		return number_format( (int) $p[0], 0, ',', '.' ) . '-' . $p[1];
	}
}
