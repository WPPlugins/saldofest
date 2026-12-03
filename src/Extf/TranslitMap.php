<?php
/**
 * GENERATED FILE - do not edit by hand.
 *
 * Source of truth: fixtures/encoding/translit-map.json (shared by both writers)
 * Generator:       scripts/generate-shared-constants.mjs
 * A unit test re-derives these values from the fixture and fails on drift.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Shared transliteration tables (DECISIONS.md #3).
 */
final class TranslitMap {

	/**
	 * Applied during Belegfeld-1 cleaning (Blaupause 5.2 step 1).
	 *
	 * @var array<string, string>
	 */
	public const BELEGFELD = array(
		'ä' => 'ae',
		'ö' => 'oe',
		'ü' => 'ue',
		'Ä' => 'Ae',
		'Ö' => 'Oe',
		'Ü' => 'Ue',
		'ß' => 'ss',
	);

	/**
	 * Applied during Belegfeld-1 cleaning after BELEGFELD, together with
	 * CP1252_FALLBACK: every other Latin letter becomes its ASCII base
	 * (LGP-6004-011).
	 *
	 * @var array<string, string>
	 */
	public const BELEGFELD_LATIN = array(
		'À' => 'A',
		'Á' => 'A',
		'Â' => 'A',
		'Ã' => 'A',
		'Å' => 'A',
		'Æ' => 'AE',
		'Ç' => 'C',
		'È' => 'E',
		'É' => 'E',
		'Ê' => 'E',
		'Ë' => 'E',
		'Ì' => 'I',
		'Í' => 'I',
		'Î' => 'I',
		'Ï' => 'I',
		'Ð' => 'D',
		'Ñ' => 'N',
		'Ò' => 'O',
		'Ó' => 'O',
		'Ô' => 'O',
		'Õ' => 'O',
		'Ø' => 'O',
		'Ù' => 'U',
		'Ú' => 'U',
		'Û' => 'U',
		'Ý' => 'Y',
		'Þ' => 'TH',
		'à' => 'a',
		'á' => 'a',
		'â' => 'a',
		'ã' => 'a',
		'å' => 'a',
		'æ' => 'ae',
		'ç' => 'c',
		'è' => 'e',
		'é' => 'e',
		'ê' => 'e',
		'ë' => 'e',
		'ì' => 'i',
		'í' => 'i',
		'î' => 'i',
		'ï' => 'i',
		'ð' => 'd',
		'ñ' => 'n',
		'ò' => 'o',
		'ó' => 'o',
		'ô' => 'o',
		'õ' => 'o',
		'ø' => 'o',
		'ù' => 'u',
		'ú' => 'u',
		'û' => 'u',
		'ý' => 'y',
		'þ' => 'th',
		'ÿ' => 'y',
		'Š' => 'S',
		'š' => 's',
		'Ž' => 'Z',
		'ž' => 'z',
		'Œ' => 'OE',
		'œ' => 'oe',
		'Ÿ' => 'Y',
		'ƒ' => 'f',
	);

	/**
	 * Applied only to characters without a CP1252 byte (Blaupause 5.1);
	 * anything absent maps to '?' and is reported as a warning.
	 *
	 * @var array<string, string>
	 */
	public const CP1252_FALLBACK = array(
		'ā' => 'a',
		'Ā' => 'A',
		'ă' => 'a',
		'Ă' => 'A',
		'ą' => 'a',
		'Ą' => 'A',
		'ć' => 'c',
		'Ć' => 'C',
		'č' => 'c',
		'Č' => 'C',
		'ď' => 'd',
		'Ď' => 'D',
		'đ' => 'd',
		'Đ' => 'D',
		'ē' => 'e',
		'Ē' => 'E',
		'ė' => 'e',
		'Ė' => 'E',
		'ę' => 'e',
		'Ę' => 'E',
		'ě' => 'e',
		'Ě' => 'E',
		'ğ' => 'g',
		'Ğ' => 'G',
		'ģ' => 'g',
		'Ģ' => 'G',
		'ī' => 'i',
		'Ī' => 'I',
		'į' => 'i',
		'Į' => 'I',
		'ı' => 'i',
		'İ' => 'I',
		'ķ' => 'k',
		'Ķ' => 'K',
		'ĺ' => 'l',
		'Ĺ' => 'L',
		'ļ' => 'l',
		'Ļ' => 'L',
		'ľ' => 'l',
		'Ľ' => 'L',
		'ł' => 'l',
		'Ł' => 'L',
		'ń' => 'n',
		'Ń' => 'N',
		'ņ' => 'n',
		'Ņ' => 'N',
		'ň' => 'n',
		'Ň' => 'N',
		'ō' => 'o',
		'Ō' => 'O',
		'ő' => 'o',
		'Ő' => 'O',
		'ŕ' => 'r',
		'Ŕ' => 'R',
		'ř' => 'r',
		'Ř' => 'R',
		'ś' => 's',
		'Ś' => 'S',
		'ş' => 's',
		'Ş' => 'S',
		'ș' => 's',
		'Ș' => 'S',
		'ť' => 't',
		'Ť' => 'T',
		'ț' => 't',
		'Ț' => 'T',
		'ū' => 'u',
		'Ū' => 'U',
		'ů' => 'u',
		'Ů' => 'U',
		'ű' => 'u',
		'Ű' => 'U',
		'ų' => 'u',
		'Ų' => 'U',
		'ź' => 'z',
		'Ź' => 'Z',
		'ż' => 'z',
		'Ż' => 'Z',
		'ẞ' => 'SS',
		'Ţ' => 'T',
		'ţ' => 't',
		'Ċ' => 'C',
		'ċ' => 'c',
		'Ġ' => 'G',
		'ġ' => 'g',
		'Ħ' => 'H',
		'ħ' => 'h',
		'‐' => '-',
		'‑' => '-',
		'−' => '-',
	);
}
