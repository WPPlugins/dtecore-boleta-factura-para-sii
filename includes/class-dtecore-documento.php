<?php
/**
 * Arma lo que se envía a la API de DTECore a partir de un pedido ya normalizado (arreglo plano, sin objetos de
 * WooCommerce) y clasifica las respuestas. Lógica pura: se prueba con PHP plano (tests/run.php).
 *
 * Montos: CLP enteros con IVA incluido (valoresConIva = true). En cada línea manda el subtotal (precioSubtotal); la API
 * deduce el descuento como precio × cantidad − subtotal, así los cupones y redondeos de WooCommerce cuadran solos.
 *
 * @package DTECore_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DTECore_Documento {

	public const BOLETA         = 39;
	public const BOLETA_EXENTA  = 41;
	public const FACTURA        = 33;
	public const FACTURA_EXENTA = 34;
	public const NOTA_CREDITO   = 61;

	/** Ruta de emisión de la API por tipo de documento. */
	public const RUTAS = array(
		self::BOLETA         => '/dte/boletas/emitir',
		self::BOLETA_EXENTA  => '/dte/boletas-exentas/emitir',
		self::FACTURA        => '/dte/facturas/emitir',
		self::FACTURA_EXENTA => '/dte/facturas-no-afectas/emitir',
		self::NOTA_CREDITO   => '/dte/notas-credito/emitir',
	);

	public const NOMBRES = array(
		self::BOLETA         => 'Boleta electrónica',
		self::BOLETA_EXENTA  => 'Boleta exenta electrónica',
		self::FACTURA        => 'Factura electrónica',
		self::FACTURA_EXENTA => 'Factura exenta electrónica',
		self::NOTA_CREDITO   => 'Nota de crédito electrónica',
	);

	private const LARGO_NOMBRE_ITEM = 80;
	private const LARGO_CODIGO_ITEM = 35;

	/** ID de operación de la venta: la API no emite dos documentos con el mismo (prefijo woo: = validación siempre activa). */
	public static function id_venta( string $sitio, int $pedido ): string {
		return "woo:{$sitio}:{$pedido}:venta";
	}

	/** ID de operación de la nota de crédito de un reembolso. */
	public static function id_nota_credito( string $sitio, int $pedido, int $reembolso ): string {
		return "woo:{$sitio}:{$pedido}:nc:{$reembolso}";
	}

	/** Tipo de documento de la venta: boleta o factura, exenta si todas las líneas lo son. */
	public static function tipo_venta( array $pedido ): int {
		$lineas  = self::lineas_con_monto( $pedido );
		$exento  = count( $lineas ) > 0 && count( array_filter( $lineas, static fn( $l ) => empty( $l['exento'] ) ) ) === 0;
		$factura = 'factura' === ( $pedido['tipo'] ?? 'boleta' );
		if ( $factura ) {
			return $exento ? self::FACTURA_EXENTA : self::FACTURA;
		}
		return $exento ? self::BOLETA_EXENTA : self::BOLETA;
	}

	/**
	 * Valida lo mínimo antes de llamar a la API. Devuelve el mensaje de error o null.
	 */
	public static function validar_venta( array $pedido ): ?string {
		if ( 'CLP' !== strtoupper( (string) ( $pedido['moneda'] ?? 'CLP' ) ) ) {
			return 'El pedido no está en pesos chilenos (CLP): no se emite documento.';
		}
		if ( count( self::lineas_con_monto( $pedido ) ) === 0 ) {
			return 'El pedido no tiene montos que facturar.';
		}
		if ( 'factura' === ( $pedido['tipo'] ?? 'boleta' ) ) {
			if ( ! DTECore_Rut::es_valido( (string) ( $pedido['rut'] ?? '' ) ) ) {
				return 'La factura necesita un RUT válido del cliente.';
			}
			foreach ( array( 'razon_social' => 'la razón social', 'giro' => 'el giro', 'direccion' => 'la dirección', 'comuna' => 'la comuna' ) as $campo => $nombre ) {
				if ( '' === trim( (string) ( $pedido[ $campo ] ?? '' ) ) ) {
					return "La factura necesita {$nombre} del cliente.";
				}
			}
		}
		return null;
	}

	/**
	 * Cuerpo de la emisión de la venta.
	 *
	 * @param array $pedido Pedido normalizado (ver tests/run.php).
	 * @param array $config enviar_correo (bool), sucursal_codigo (string), nombre_envio (string), fecha (Y-m-d).
	 * @return array{codigo:int,ruta:string,cuerpo:array}
	 */
	public static function venta( array $pedido, array $config ): array {
		$codigo  = self::tipo_venta( $pedido );
		$id      = self::id_venta( (string) $pedido['sitio'], (int) $pedido['id'] );
		$cuerpo  = self::base( $pedido, $config, $codigo );
		$cuerpo += self::es_boleta( $codigo ) ? array( 'idBoletaOperacion' => $id ) : array( 'idOperacion' => $id, 'codigoDte' => $codigo );
		$cuerpo['detalles'] = self::detalles( self::lineas_con_monto( $pedido ) );
		$cuerpo['total']    = self::suma( $cuerpo['detalles'] );
		$cuerpo['observaciones'] = self::observacion( $pedido );
		return array( 'codigo' => $codigo, 'ruta' => self::RUTAS[ $codigo ], 'cuerpo' => $cuerpo );
	}

	/**
	 * Cuerpo de la nota de crédito de un reembolso.
	 *
	 * @param array $pedido    Pedido normalizado (receptor igual al de la venta).
	 * @param array $reembolso id, monto (positivo, con IVA), lineas (como las del pedido, montos positivos), completo (bool), motivo.
	 * @param array $original  codigo (39/41/33/34), folio, fecha (Y-m-d) del documento de la venta.
	 * @return array{codigo:int,ruta:string,cuerpo:array}
	 */
	public static function nota_credito( array $pedido, array $reembolso, array $original, array $config ): array {
		$codigo = self::NOTA_CREDITO;
		$cuerpo = self::base( $pedido, $config, (int) $original['codigo'] );
		$cuerpo['idOperacion'] = self::id_nota_credito( (string) $pedido['sitio'], (int) $pedido['id'], (int) $reembolso['id'] );
		$cuerpo['codigoDte']   = $codigo;

		$lineas = self::lineas_con_monto( array( 'lineas' => $reembolso['lineas'] ?? array() ) );
		$monto  = (int) round( (float) ( $reembolso['monto'] ?? 0 ) );
		$suma   = (int) array_sum( array_map( static fn( $l ) => (int) round( (float) $l['total'] ), $lineas ) );
		// Reembolso por monto sin líneas (o con diferencia): se agrega una línea con lo que falta.
		if ( $monto > $suma ) {
			$lineas[] = array(
				'sku'      => '',
				'nombre'   => 'Devolución pedido ' . ( $pedido['numero'] ?? $pedido['id'] ),
				'cantidad' => 1,
				'subtotal' => $monto - $suma,
				'total'    => $monto - $suma,
				'exento'   => in_array( (int) $original['codigo'], array( self::BOLETA_EXENTA, self::FACTURA_EXENTA ), true ),
			);
		}
		$cuerpo['detalles'] = self::detalles( $lineas );
		$cuerpo['total']    = self::suma( $cuerpo['detalles'] );
		$completo           = ! empty( $reembolso['completo'] );
		$cuerpo['referencias'] = array(
			array(
				'nroLinRef' => 1,
				'tpoDocRef' => (string) $original['codigo'],
				'folioRef'  => (string) $original['folio'],
				'fchRef'    => (string) $original['fecha'],
				// 1 = anula el documento; 3 = corrige montos (devolución parcial).
				'codRef'    => $completo ? '1' : '3',
				'razonRef'  => self::recortar( trim( (string) ( $reembolso['motivo'] ?? '' ) ) ?: ( $completo ? 'Anula venta por devolución' : 'Devolución parcial' ), 90 ),
			),
		);
		$cuerpo['observaciones'] = self::observacion( $pedido );
		return array( 'codigo' => $codigo, 'ruta' => self::RUTAS[ $codigo ], 'cuerpo' => $cuerpo );
	}

	/**
	 * Qué hacer con la respuesta de la API.
	 *
	 * @return array{accion:string,folio:?int,mensaje:string}  accion: ok | duplicado | reintentar | definitivo
	 */
	public static function clasificar( int $status, ?array $json, string $error_red = '' ): array {
		$json    = $json ?? array();
		$mensaje = (string) ( $json['error'] ?? $json['mensaje'] ?? $json['title'] ?? $error_red );
		if ( $status >= 200 && $status < 300 && isset( $json['folio'] ) && (int) $json['folio'] > 0 ) {
			return array( 'accion' => 'ok', 'folio' => (int) $json['folio'], 'mensaje' => '' );
		}
		if ( 409 === $status && 'OPERACION_DUPLICADA' === ( $json['code'] ?? '' ) && (int) ( $json['folioExistente'] ?? 0 ) > 0 ) {
			return array( 'accion' => 'duplicado', 'folio' => (int) $json['folioExistente'], 'mensaje' => $mensaje );
		}
		// Sin respuesta, timeout, demasiadas solicitudes o falla del servidor: vale la pena reintentar.
		if ( 0 === $status || 408 === $status || 429 === $status || $status >= 500 ) {
			return array( 'accion' => 'reintentar', 'folio' => null, 'mensaje' => '' !== $mensaje ? $mensaje : "Error temporal ({$status})." );
		}
		if ( 401 === $status ) {
			$mensaje = 'La API Key no es válida o fue regenerada: revísala en WooCommerce → Ajustes → DTECore.';
		} elseif ( 'CONECTOR_NO_CONTRATADO' === ( $json['code'] ?? '' ) ) {
			$mensaje = 'El conector WooCommerce no está contratado en tu plan de DTECore.';
		}
		return array( 'accion' => 'definitivo', 'folio' => null, 'mensaje' => '' !== $mensaje ? $mensaje : "La API respondió {$status}." );
	}

	/** Minutos de espera antes de cada reintento; después del último, el pedido queda "requiere acción". */
	public const ESPERAS_MINUTOS = array( 1, 5, 15, 60, 240 );

	public static function es_boleta( int $codigo ): bool {
		return in_array( $codigo, array( self::BOLETA, self::BOLETA_EXENTA ), true );
	}

	// ── Internos ────────────────────────────────────────────────────────────────────────────────────────────────────

	private static function base( array $pedido, array $config, int $codigo_receptor ): array {
		$sucursal = trim( (string) ( $config['sucursal_codigo'] ?? '' ) );
		$cuerpo   = array(
			'fechaEmision'   => (string) ( $config['fecha'] ?? gmdate( 'Y-m-d' ) ),
			'valoresConIva'  => true,
			'enviarCorreo'   => ! empty( $config['enviar_correo'] ) && '' !== trim( (string) ( $pedido['email'] ?? '' ) ),
			'retornarPdf'    => false,
			'retornarXml'    => false,
			'FmaPago'        => '1',
			'medioPago'      => self::recortar( (string) ( $pedido['medio_pago'] ?? '' ), 40 ),
			'descuentoGlobal' => 0,
			'cliente'        => self::cliente( $pedido, $codigo_receptor ),
		);
		if ( '' !== $sucursal ) {
			$cuerpo['sucursalCodigo'] = $sucursal;
		}
		return $cuerpo;
	}

	private static function cliente( array $pedido, int $codigo ): array {
		$factura = in_array( $codigo, array( self::FACTURA, self::FACTURA_EXENTA ), true );
		$partes  = DTECore_Rut::partes( (string) ( $pedido['rut'] ?? '' ) );
		// Boleta sin RUT (o con uno inválido): receptor genérico del SII.
		if ( null === $partes ) {
			$partes = DTECore_Rut::partes( DTECore_Rut::GENERICO );
		}
		$nombre = $factura
			? (string) ( $pedido['razon_social'] ?? '' )
			: (string) ( ( $pedido['razon_social'] ?? '' ) ?: ( $pedido['nombre'] ?? '' ) );
		return array(
			'rut'         => $partes[0],
			'digito'      => $partes[1],
			'razonSocial' => self::recortar( '' !== trim( $nombre ) ? trim( $nombre ) : 'Cliente', 100 ),
			'giro'        => self::recortar( trim( (string) ( $pedido['giro'] ?? '' ) ), 40 ),
			'direccion'   => self::recortar( trim( (string) ( $pedido['direccion'] ?? '' ) ), 70 ),
			'comuna'      => self::recortar( trim( (string) ( $pedido['comuna'] ?? '' ) ), 20 ),
			'ciudad'      => self::recortar( trim( (string) ( ( $pedido['ciudad'] ?? '' ) ?: ( $pedido['comuna'] ?? '' ) ) ), 20 ),
			'email'       => self::recortar( trim( (string) ( $pedido['email'] ?? '' ) ), 80 ),
			'fono'        => self::recortar( trim( (string) ( $pedido['telefono'] ?? '' ) ), 20 ),
			'contacto'    => '',
		);
	}

	/** Productos, cargos y despacho con monto (las líneas en $0 no van: el SII no acepta ítems sin valor en boletas). */
	private static function lineas_con_monto( array $pedido ): array {
		$todas = array_merge( $pedido['lineas'] ?? array(), $pedido['cargos'] ?? array(), $pedido['envio'] ?? array() );
		return array_values( array_filter( $todas, static fn( $l ) => (int) round( (float) ( $l['total'] ?? 0 ) ) > 0 ) );
	}

	private static function detalles( array $lineas ): array {
		$detalles = array();
		foreach ( $lineas as $i => $l ) {
			$cantidad = (float) ( $l['cantidad'] ?? 1 );
			if ( $cantidad <= 0 ) {
				$cantidad = 1;
			}
			$total    = (int) round( (float) $l['total'] );
			// Precio unitario antes de descuentos; nunca bajo el total (un recargo raro no debe dar descuento negativo).
			$bruto    = max( (float) ( $l['subtotal'] ?? $l['total'] ), (float) $total );
			$precio   = round( $bruto / $cantidad, 4 );
			$nombre   = trim( dtecore_wc_quitar_etiquetas( (string) ( $l['nombre'] ?? 'Producto' ) ) );
			$detalles[] = array(
				'linea'            => $i + 1,
				'codigo'           => self::recortar( (string) ( $l['sku'] ?? '' ), self::LARGO_CODIGO_ITEM ),
				'descripcion'      => self::recortar( '' !== $nombre ? $nombre : 'Producto', self::LARGO_NOMBRE_ITEM ),
				'DscItem'          => mb_strlen( $nombre ) > self::LARGO_NOMBRE_ITEM ? self::recortar( $nombre, 1000 ) : '',
				'precio'           => $precio,
				'cantidad'         => $cantidad,
				'precioSubtotal'   => $total,
				'esExento'         => ! empty( $l['exento'] ),
				'unidadMedida'     => '',
			);
		}
		return $detalles;
	}

	private static function suma( array $detalles ): int {
		return (int) array_sum( array_column( $detalles, 'precioSubtotal' ) );
	}

	private static function observacion( array $pedido ): string {
		return 'Pedido web N° ' . ( $pedido['numero'] ?? $pedido['id'] );
	}

	private static function recortar( string $texto, int $largo ): string {
		return mb_strlen( $texto ) > $largo ? rtrim( mb_substr( $texto, 0, $largo ) ) : $texto;
	}
}

/** wp_strip_all_tags sin depender de WordPress (las pruebas corren con PHP plano). */
function dtecore_wc_quitar_etiquetas( string $texto ): string {
	return wp_strip_all_tags( $texto );
}
