<?php
/**
 * Die Mengeneinheit einer Rechnungsposition (Paket 4, LGP-1008-011).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Jede Position trug im XML `unitCode="C62"` („one“, ein Stück) - auch Stoff je Meter oder Kaffee je Kilogramm. Eine
 * Bruchmenge stand damit als „2,5 Stück“ im maßgeblichen Teil der E-Rechnung (BT-130; § 14 Abs. 4 Satz 1 Nr. 5 UStG:
 * Menge und Art der Gegenstände), und das Blatt nannte nur „2,5“.
 *
 * WooCommerce führt keine Mengeneinheit. Die Blaupause (5.9.5) sagt deshalb „C62, sofern WooCommerce keine Einheit
 * führt“ - und der Shop führt jetzt eine: das Feld „Mengeneinheit auf der Rechnung“ am Produkt
 * (`Admin\MengeneinheitFeld`), bei einer Variante das ihres Elternprodukts, und darüber der Filter
 * `saldofest_mengeneinheit` für Erweiterungen, die ihre Einheit selbst kennen. Ohne Angabe bleibt es C62.
 *
 * Bewusst NICHT gelesen: Germanizeds `_unit`. Das ist die Einheit des Grundpreises („1 kg = 19,96 €“ an einer Tüte zu
 * 500 g), nicht die der verkauften Menge - die Tüte bleibt ein Stück. Wer es läse, schriebe „2 kg“ für zwei Tüten.
 */
final class Mengeneinheit {

	/** Das Metafeld am Produkt - derselbe Name wie das Formularfeld, wie WooCommerce es bei seinen eigenen hält. */
	public const META = '_saldofest_mengeneinheit';

	/** Ohne Angabe: C62, wie bisher. */
	public const STUECK = 'C62';

	/**
	 * Die Einheiten zur Auswahl: Code der UN/ECE-Empfehlung 20 => Kurzzeichen hinter der Menge auf dem Blatt.
	 *
	 * Eine geschlossene Liste, auch für den Filter: Jeder Code hier steht in der Codeliste, gegen die KoSIT prüft. Ein
	 * Code von außerhalb gilt nicht - lieber „Stück“ wie bisher als eine Rechnung, die der Prüfer ablehnt. Hinter C62
	 * steht nichts; so sieht eine Rechnung ohne Einheit aus wie immer.
	 */
	public const EINHEITEN = array(
		'C62' => '',
		'KGM' => 'kg',
		'GRM' => 'g',
		'LTR' => 'l',
		'MLT' => 'ml',
		'MTR' => 'm',
		'CMT' => 'cm',
		'MTK' => 'm²',
		'MTQ' => 'm³',
		'HUR' => 'Std.',
		'DAY' => 'Tg.',
		'MON' => 'Mon.',
		'PR'  => 'Paar',
		'SET' => 'Satz',
		'LS'  => 'psch.',
	);

	/**
	 * Die Einheit einer Position: am Produkt, sonst am Elternprodukt, dann der Filter - ohne Angabe C62.
	 *
	 * @param \WC_Order_Item|null    $item    Die Position (für den Filter).
	 * @param \WC_Product|false|null $product Ihr Produkt; false oder null, wenn es gelöscht ist.
	 */
	public static function der_position( $item, $product ): string {
		$code = '';
		if ( $product instanceof \WC_Product ) {
			$code   = (string) $product->get_meta( self::META );
			$eltern = (int) $product->get_parent_id();
			if ( '' === $code && $eltern > 0 && function_exists( 'wc_get_product' ) ) {
				$parent = wc_get_product( $eltern );
				if ( $parent instanceof \WC_Product ) {
					$code = (string) $parent->get_meta( self::META );
				}
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Die Mengeneinheit einer Rechnungsposition, als Code der UN/ECE-Empfehlung 20 (`Mengeneinheit::EINHEITEN`).
			 *
			 * @param string                 $code    Die Einheit am Produkt, oder ''.
			 * @param \WC_Order_Item|null    $item    Die Position.
			 * @param \WC_Product|false|null $product Ihr Produkt.
			 */
			$code = apply_filters( 'saldofest_mengeneinheit', $code, $item, $product );
		}
		return self::gueltig( is_string( $code ) ? $code : '' );
	}

	/**
	 * Ein Code aus der Liste, gross geschrieben - sonst C62.
	 *
	 * @param string $code Der Code, wie er kam.
	 */
	public static function gueltig( string $code ): string {
		$code = strtoupper( trim( $code ) );
		return isset( self::EINHEITEN[ $code ] ) ? $code : self::STUECK;
	}

	/**
	 * Das Kurzzeichen hinter der Menge auf dem Blatt - '' für C62.
	 *
	 * @param string $code Der Code.
	 */
	public static function kurz( string $code ): string {
		return self::EINHEITEN[ self::gueltig( $code ) ];
	}
}
