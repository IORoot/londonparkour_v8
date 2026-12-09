/**
 * Class Bookings with Stripe — Reports: checkouts per week (stacked bars).
 *
 * Expects window.clasbproCheckoutsChart { points: [{x, completed, abandoned, progress}], i18n } from wp_localize_script.
 */
(function () {
	'use strict';

	var cfg = window.clasbproCheckoutsChart;

	function init() {
		if ( ! cfg || ! cfg.hasData || typeof Chart === 'undefined' ) {
			return;
		}
		var canvas = document.getElementById( 'clasbpro-reports-checkouts-chart' );
		var ctx = canvas && canvas.getContext( '2d' );
		if ( ! ctx ) {
			return;
		}
		var i18n = cfg.i18n;

		function series( key, label, colour ) {
			return {
				label: label,
				data: cfg.points.map( function ( p ) {
					return { x: p.x, y: p[ key ] };
				} ),
				backgroundColor: colour,
				borderWidth: 0,
				borderRadius: 2,
			};
		}

		new Chart( ctx, {
			type: 'bar',
			data: {
				datasets: [
					series( 'completed', i18n.completed, '#0e7490' ),
					series( 'abandoned', i18n.abandoned, '#e11d48' ),
					series( 'progress', i18n.progress, '#94a3b8' ),
				],
			},
			options: {
				responsive: true,
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 12 } },
					tooltip: {
						callbacks: {
							title: function ( items ) {
								return items.length ? i18n.weekOf + ' ' + items[ 0 ].raw.x : '';
							},
						},
					},
				},
				scales: {
					x: {
						type: 'time',
						stacked: true,
						offset: true,
						time: { unit: 'week', displayFormats: { week: 'd MMM' } },
					},
					y: {
						stacked: true,
						beginAtZero: true,
						title: { display: true, text: i18n.checkouts },
						ticks: {
							callback: function ( v ) {
								return Math.abs( v - Math.round( v ) ) > 1e-6 ? null : Math.round( v );
							},
						},
					},
				},
			},
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
