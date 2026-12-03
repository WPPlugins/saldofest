/**
 * Saldofest admin forms: the few behaviours the plugin's own forms need.
 *
 * Every form works without this file: the server asks for each confirmation itself, and a confirmation box
 * stays open when no script can open it later. With it, a pressed button cannot send a form twice, and a
 * confirmation box appears only when the change it confirms is actually being made.
 *
 * The markup tells the script what to do through data attributes; no form carries its own inline script.
 */
( function () {
	'use strict';

	/**
	 * The current value of a group of fields with the same name: a checkbox reads as '1' or '0', a radio
	 * group as its checked value, anything else as its value. Hidden fields of the same name are skipped.
	 *
	 * @param {NodeListOf<HTMLInputElement|HTMLSelectElement>} felder Fields.
	 * @return {string} Value.
	 */
	function wert( felder ) {
		var i;
		var feld;
		for ( i = 0; i < felder.length; i++ ) {
			feld = felder[ i ];
			if ( 'hidden' === feld.type ) {
				continue;
			}
			if ( 'checkbox' === feld.type ) {
				return feld.checked ? '1' : '0';
			}
			if ( 'radio' === feld.type ) {
				if ( feld.checked ) {
					return feld.value;
				}
				continue;
			}
			return feld.value;
		}
		return '';
	}

	/**
	 * A confirmation box that matters only when a field moves away from its stored value
	 * (`data-sf-feld`, `data-sf-gespeichert`, optionally only for one new value: `data-sf-zeige-bei`).
	 *
	 * @param {HTMLElement} box The box.
	 */
	function zeigeWenn( box ) {
		var name = box.getAttribute( 'data-sf-feld' );
		var gespeichert = box.getAttribute( 'data-sf-gespeichert' );
		var nurBei = box.getAttribute( 'data-sf-zeige-bei' );
		var felder = document.getElementsByName( name );
		var i;
		if ( ! felder.length ) {
			return;
		}
		function abgleichen() {
			var jetzt = wert( felder );
			var zeigen = jetzt !== gespeichert && ( null === nurBei || jetzt === nurBei );
			box.style.display = zeigen ? 'block' : 'none';
		}
		for ( i = 0; i < felder.length; i++ ) {
			felder[ i ].addEventListener( 'change', abgleichen );
		}
		abgleichen();
	}

	/**
	 * A form that needs a ticked box before it may be sent: without the tick the box opens and takes the focus.
	 * The server refuses the same request without the tick; this only saves the round trip.
	 *
	 * @param {HTMLElement} marke Marker inside the form (`data-sf-bestaetigung`, `data-sf-haken`).
	 */
	function bestaetigung( marke ) {
		var form = marke.closest( 'form' );
		var box = document.getElementById( marke.getAttribute( 'data-sf-bestaetigung' ) );
		var haken = document.getElementById( marke.getAttribute( 'data-sf-haken' ) );
		if ( ! form || ! box || ! haken ) {
			return;
		}
		form.addEventListener( 'submit', function ( ereignis ) {
			if ( ! haken.checked ) {
				ereignis.preventDefault();
				box.style.display = 'block';
				haken.focus();
			}
		} );
	}

	/**
	 * The guard against a second click on a form that does real work. The pressed button is disabled and
	 * relabelled while the request runs. A disabled button is not part of the submitted data, so its name and
	 * value move into a hidden field first - the wizard's step buttons depend on that value.
	 *
	 * @param {HTMLElement} marke Marker inside the form (`data-sf-sperre`, optionally `data-sf-nur`).
	 */
	function sperre( marke ) {
		var form = marke.closest( 'form' );
		var text = marke.getAttribute( 'data-sf-sperre' );
		var nur = marke.getAttribute( 'data-sf-nur' ) || '';
		if ( ! form || form.hasAttribute( 'data-sf-gesperrt' ) ) {
			return;
		}
		form.setAttribute( 'data-sf-gesperrt', '' );
		form.addEventListener( 'submit', function ( ereignis ) {
			var knopf = ereignis.submitter || form.querySelector( 'button[type=submit]' );
			var feld;
			if ( ereignis.defaultPrevented || ! knopf ) {
				return;
			}
			if ( nur && knopf.name !== nur ) {
				return;
			}
			if ( knopf.name ) {
				feld = document.createElement( 'input' );
				feld.type = 'hidden';
				feld.name = knopf.name;
				feld.value = knopf.value;
				form.appendChild( feld );
			}
			knopf.disabled = true;
			knopf.textContent = text;
		} );
	}

	function alle( auswahl, tun ) {
		Array.prototype.forEach.call( document.querySelectorAll( auswahl ), tun );
	}

	// Confirmations first: a form they hold back must not have its button disabled by the guard.
	alle( '[data-sf-feld]', zeigeWenn );
	alle( '[data-sf-bestaetigung]', bestaetigung );
	alle( '[data-sf-sperre]', sperre );
}() );
