/**
 * Class Bookings with Stripe — Reports: lapsed-customer CSV download.
 *
 * Expects window.clasbproRetention { headers, rows, filename } from wp_localize_script.
 */
(function () {
	'use strict';

	var cfg = window.clasbproRetention;
	var btn = document.getElementById( 'clasbpro-reports-lapsed-csv' );
	if ( ! cfg || ! btn ) {
		return;
	}

	function cell( v ) {
		var t = String( v === null || v === undefined ? '' : v );
		// Neutralise spreadsheet formula injection, then quote.
		if ( /^[=+\-@\t\r]/.test( t ) ) {
			t = "'" + t;
		}
		return '"' + t.replace( /"/g, '""' ) + '"';
	}

	btn.addEventListener( 'click', function () {
		var lines = [ cfg.headers.map( cell ).join( ',' ) ];
		cfg.rows.forEach( function ( row ) {
			lines.push( row.map( cell ).join( ',' ) );
		} );
		var blob = new Blob( [ '﻿' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8;' } );
		var url = URL.createObjectURL( blob );
		var a = document.createElement( 'a' );
		a.href = url;
		a.download = cfg.filename || 'lapsed-customers.csv';
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		URL.revokeObjectURL( url );
	} );
})();
