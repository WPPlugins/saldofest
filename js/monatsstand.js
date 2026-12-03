/**
 * Saldofest: den Monatsstand im Export-Reiter weiterrechnen.
 *
 * Rechnet ein Monat laenger, als eine Anfrage darf, zeigt der Reiter die Zone „rechnen“. Dieses Skript holt dort
 * Schritt um Schritt ueber admin-ajax.php, zeigt nach jedem Schritt, wie weit der Monat ist, und laedt die Seite neu,
 * sobald er fertig ist - dann steht der Endstand, vom Server gezeichnet.
 *
 * Alles, was es braucht, traegt die Zone als data-Attribute: kein eingebettetes Skript (eine strenge CSP verwirft es,
 * und der Reiter haelt die Zahl seiner eingebetteten Skripte klein). Ohne JavaScript tun die Knoepfe der Zone dasselbe
 * ueber einen Seitenaufruf.
 */
( function () {
	'use strict';

	var zone = document.querySelector( '[data-sf-monatsstand]' );
	if ( ! zone || ! window.fetch || ! window.FormData ) {
		return;
	}
	var satz = zone.querySelector( '[data-sf-monatsstand-satz]' );
	var knopf = zone.querySelector( '[data-sf-monatsstand-start]' );
	var laeuft = false;

	function melden( text ) {
		if ( satz && text ) {
			satz.textContent = text;
		}
	}

	function aufgeben( text ) {
		laeuft = false;
		melden( text || zone.getAttribute( 'data-sf-fehler' ) );
		if ( knopf ) {
			knopf.removeAttribute( 'aria-disabled' );
		}
	}

	function schritt() {
		var daten = new window.FormData();
		daten.append( 'action', zone.getAttribute( 'data-sf-aktion' ) );
		daten.append( '_ajax_nonce', zone.getAttribute( 'data-sf-nonce' ) );
		daten.append( 'period', zone.getAttribute( 'data-sf-monat' ) );
		window
			.fetch( zone.getAttribute( 'data-sf-ajax' ), {
				method: 'POST',
				credentials: 'same-origin',
				body: daten,
			} )
			.then( function ( antwort ) {
				return antwort.json();
			} )
			.then( function ( a ) {
				if ( ! a || ! a.data ) {
					aufgeben();
					return;
				}
				if ( ! a.success ) {
					aufgeben( a.data.satz );
					return;
				}
				if ( a.data.fertig ) {
					window.location.assign( zone.getAttribute( 'data-sf-ziel' ) );
					return;
				}
				melden( a.data.satz );
				schritt();
			} )
			[ 'catch' ]( function () {
				aufgeben();
			} );
	}

	function starten( ereignis ) {
		if ( ereignis ) {
			ereignis.preventDefault();
		}
		if ( laeuft ) {
			return;
		}
		laeuft = true;
		if ( knopf ) {
			knopf.setAttribute( 'aria-disabled', 'true' );
		}
		melden( zone.getAttribute( 'data-sf-beginn' ) );
		schritt();
	}

	if ( knopf ) {
		knopf.addEventListener( 'click', starten );
	}
	if ( '1' === zone.getAttribute( 'data-sf-von-selbst' ) ) {
		starten();
	}
}() );
