/**
 * Class Bookings with Stripe — Reports yearly line chart (Chart.js + zoom).
 *
 * Expects window.clasbproReportsChart from wp_localize_script.
 */
(function () {
	'use strict';

	var cfg = window.clasbproReportsChart;

	var yearSelect = document.getElementById( 'clasbpro-reports-year' );
	if ( yearSelect && yearSelect.form ) {
		yearSelect.addEventListener( 'change', function () {
			yearSelect.form.submit();
		} );
	}

	function init() {
		if ( ! cfg || ! cfg.hasData || typeof Chart === 'undefined' ) {
			return;
		}

		var canvas = document.getElementById( 'clasbpro-reports-year-chart' );
		if ( ! canvas ) {
			return;
		}

		var ctx = canvas.getContext( '2d' );
		if ( ! ctx ) {
			return;
		}

		var datasets = ( cfg.datasets || [] ).map( function ( ds ) {
			return {
				label: ds.label,
				data: ds.data,
				borderColor: ds.borderColor,
				backgroundColor: 'transparent',
				fill: false,
				tension: 0,
				spanGaps: true,
				pointRadius: 3,
				pointHitRadius: 8,
				pointHoverRadius: 4,
				borderWidth: 2,
			};
		} );

		var yMax = 0;
		datasets.forEach( function ( ds ) {
			( ds.data || [] ).forEach( function ( pt ) {
				if ( pt.y > yMax ) {
					yMax = pt.y;
				}
			} );
		} );

		var yTop = Math.max( 2, Math.ceil( yMax * 1.1 ) );

		var chart = new Chart( ctx, {
			type: 'line',
			data: { datasets: datasets },
			options: {
				responsive: true,
				maintainAspectRatio: false,
				interaction: {
					mode: 'nearest',
					axis: 'x',
					intersect: false,
				},
				plugins: {
					legend: {
						position: 'bottom',
						labels: {
							boxWidth: 14,
							boxHeight: 14,
							padding: 12,
							usePointStyle: true,
						},
					},
					tooltip: {
						mode: 'nearest',
						axis: 'x',
						intersect: false,
						callbacks: {
							label: function ( context ) {
								var label = context.dataset.label || '';
								if ( label ) {
									label += ': ';
								}
								var y = context.parsed.y;
								if ( y !== null && y !== undefined && Number.isFinite( y ) ) {
									label += String( Math.round( y ) );
								}
								return label;
							},
						},
					},
					zoom: {
						// X-axis only; the Y-axis is fixed (see scales.y).
						pan: {
							enabled: true,
							mode: 'x',
						},
						zoom: {
							// Ctrl + wheel (also trackpad pinch) so plain scrolling never zooms the chart.
							wheel: { enabled: true, speed: 0.03, modifierKey: 'ctrl' },
							pinch: { enabled: true },
							mode: 'x',
						},
						limits: {
							x: { min: cfg.xMin, max: cfg.xMax, minRange: 14 * 24 * 60 * 60 * 1000 },
							// Pin Y to its full range so it can never be dragged or zoomed.
							y: { min: 0, max: yTop, minRange: yTop },
						},
					},
				},
				scales: {
					x: {
						type: 'time',
						min: cfg.xMin,
						max: cfg.xMax,
						time: {
							displayFormats: {
								day: 'd MMM',
								week: 'd MMM',
								month: "MMM ''yy",
							},
						},
						title: {
							display: true,
							text: cfg.i18n.dateAxis,
						},
					},
					y: {
						min: 0,
						max: yTop,
						title: {
							display: true,
							text: cfg.i18n.studentsBooked,
						},
						ticks: {
							// Return null for non-integer ticks so Chart.js hides the label *and* grid line
							// (rounding the label alone still drew multiple lines at 0.2, 0.4, … all reading "0").
							callback: function ( tickValue ) {
								var n = Number( tickValue );
								if ( ! Number.isFinite( n ) ) {
									return tickValue;
								}
								if ( Math.abs( n - Math.round( n ) ) > 1e-6 ) {
									return null;
								}
								return Math.round( n );
							},
						},
					},
				},
			},
		} );

		var resetBtn = document.getElementById( 'clasbpro-reports-chart-reset' );
		if ( resetBtn ) {
			resetBtn.addEventListener( 'click', function () {
				if ( typeof chart.resetZoom === 'function' ) {
					chart.resetZoom();
				}
			} );
		}

		canvas.addEventListener( 'dblclick', function () {
			if ( typeof chart.resetZoom === 'function' ) {
				chart.resetZoom();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
