/**
 * Class Bookings with Stripe — Reports: income / profit per class date (Chart.js lines + X-only zoom).
 *
 * Expects window.clasbproProfitChart from wp_localize_script. Each point carries revenue, wage, profit
 * (pounds) and seats; the "subtract wages" checkbox switches the Y key between profit and revenue.
 */
(function () {
	'use strict';

	var cfg = window.clasbproProfitChart;

	// Coach breakdown: click (or Enter / Space) a class-date row to show its customers.
	function toggleSession( row ) {
		var detail = row.nextElementSibling;
		if ( ! detail || ! detail.classList.contains( 'clasbpro-profit-detail' ) ) {
			return;
		}
		var open = detail.hidden;
		detail.hidden = ! open;
		row.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		row.classList.toggle( 'is-open', open );
	}
	document.addEventListener( 'click', function ( e ) {
		var row = e.target.closest && e.target.closest( 'tr.clasbpro-profit-session' );
		if ( row && ! e.target.closest( 'a' ) ) {
			toggleSession( row );
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( ( e.key === 'Enter' || e.key === ' ' ) && e.target.matches && e.target.matches( 'tr.clasbpro-profit-session' ) ) {
			e.preventDefault();
			toggleSession( e.target );
		}
	} );
	var DAY = 24 * 60 * 60 * 1000;

	function gbp( n ) {
		var sign = n < 0 ? '-' : '';
		return sign + '£' + Math.abs( n ).toFixed( 2 );
	}

	function init() {
		if ( ! cfg || ! cfg.hasData || typeof Chart === 'undefined' ) {
			return;
		}
		var canvas = document.getElementById( 'clasbpro-reports-profit-chart' );
		var ctx = canvas && canvas.getContext( '2d' );
		if ( ! ctx ) {
			return;
		}
		var wagesBox = document.getElementById( 'clasbpro-profit-wages' );

		function yKey() {
			return wagesBox && ! wagesBox.checked ? 'revenue' : 'profit';
		}

		var datasets = cfg.datasets.map( function ( ds ) {
			return {
				label: ds.label,
				data: ds.data,
				parsing: { xAxisKey: 'x', yAxisKey: yKey() },
				borderColor: ds.borderColor,
				backgroundColor: ds.borderColor,
				fill: false,
				tension: 0,
				spanGaps: true,
				pointRadius: 3,
				pointHitRadius: 8,
				pointHoverRadius: 5,
				borderWidth: 2,
			};
		} );

		var xMin = new Date( cfg.xMin + 'T00:00:00' ).getTime();
		var xMax = new Date( cfg.xMax + 'T00:00:00' ).getTime();
		var yMin = cfg.yMin;
		var yMax = cfg.yMax;
		var i18n = cfg.i18n;

		var chart = new Chart( ctx, {
			type: 'line',
			data: { datasets: datasets },
			options: {
				responsive: true,
				maintainAspectRatio: false,
				interaction: { mode: 'nearest', axis: 'x', intersect: false },
				plugins: {
					legend: { display: false },
					tooltip: {
						callbacks: {
							title: function ( items ) {
								return items.length ? items[0].dataset.label + ' · ' + items[0].raw.x : '';
							},
							label: function ( c ) {
								var r = c.raw;
								return [
									i18n.students + ': ' + r.seats,
									i18n.revenue + ': ' + gbp( r.revenue ),
									i18n.wage + ': ' + gbp( r.wage ),
									i18n.profit + ': ' + gbp( r.profit ),
								];
							},
						},
					},
					zoom: {
						pan: { enabled: true, mode: 'x' },
						zoom: {
							wheel: { enabled: true, speed: 0.03, modifierKey: 'ctrl' },
							pinch: { enabled: true },
							mode: 'x',
						},
						limits: {
							x: { min: xMin, max: xMax, minRange: 14 * DAY },
							y: { min: yMin, max: yMax, minRange: yMax - yMin },
						},
					},
				},
				scales: {
					x: {
						type: 'time',
						min: xMin,
						max: xMax,
						time: { displayFormats: { day: 'd MMM', week: 'd MMM', month: "MMM ''yy" } },
						title: { display: true, text: i18n.dateAxis },
					},
					y: {
						min: yMin,
						max: yMax,
						title: { display: true, text: i18n.pounds },
						ticks: {
							callback: function ( v ) {
								var n = Number( v );
								return Math.abs( n - Math.round( n ) ) > 1e-6 ? null : '£' + Math.round( n );
							},
						},
					},
				},
			},
		} );

		if ( wagesBox ) {
			wagesBox.addEventListener( 'change', function () {
				chart.data.datasets.forEach( function ( ds ) {
					ds.parsing.yAxisKey = yKey();
				} );
				chart.update();
			} );
		}

		buildToggles( chart );

		function reset() {
			if ( typeof chart.resetZoom === 'function' ) {
				chart.resetZoom();
			}
		}
		var resetBtn = document.getElementById( 'clasbpro-reports-profit-reset' );
		if ( resetBtn ) {
			resetBtn.addEventListener( 'click', reset );
		}
		canvas.addEventListener( 'dblclick', reset );
	}

	// Same markup and classes as the Coupons tab checklist (styled in the admin CSS).
	function buildToggles( chart ) {
		var box = document.getElementById( 'clasbpro-reports-profit-toggles' );
		if ( ! box ) {
			return;
		}
		var i18n = cfg.i18n;
		var items = [];

		function el( tag, cls, text ) {
			var n = document.createElement( tag );
			if ( cls ) {
				n.className = cls;
			}
			if ( text ) {
				n.textContent = text;
			}
			return n;
		}

		function sync() {
			items.forEach( function ( it, i ) {
				var on = chart.isDatasetVisible( i );
				it.cb.checked = on;
				it.li.classList.toggle( 'is-off', ! on );
			} );
		}

		function setVisible( fn ) {
			items.forEach( function ( it, i ) {
				chart.setDatasetVisibility( i, fn( i ) );
			} );
			chart.update();
			sync();
		}

		var head = el( 'div', 'clasbpro-coupon-toggles__head' );
		var title = el( 'h3', 'clasbpro-coupon-toggles__title', i18n.customers );
		title.appendChild( el( 'span', 'clasbpro-coupon-toggles__total', String( cfg.datasets.length ) ) );
		var bar = el( 'div', 'clasbpro-coupon-toggles__bar' );
		var allBtn = el( 'button', 'clasbpro-coupon-toggles__btn', i18n.all );
		var noneBtn = el( 'button', 'clasbpro-coupon-toggles__btn', i18n.none );
		allBtn.type = noneBtn.type = 'button';
		allBtn.addEventListener( 'click', function () { setVisible( function () { return true; } ); } );
		noneBtn.addEventListener( 'click', function () { setVisible( function () { return false; } ); } );
		bar.appendChild( allBtn );
		bar.appendChild( noneBtn );
		head.appendChild( title );
		head.appendChild( bar );
		box.appendChild( head );

		var list = el( 'ul', 'clasbpro-coupon-toggles__list' );
		cfg.datasets.forEach( function ( ds, i ) {
			var li = el( 'li', 'clasbpro-coupon-toggles__item' );
			var label = el( 'label', 'clasbpro-coupon-toggles__label' );
			var cb = document.createElement( 'input' );
			cb.type = 'checkbox';
			cb.className = 'clasbpro-coupon-toggles__cb';
			cb.checked = true;
			cb.addEventListener( 'change', function () {
				chart.setDatasetVisibility( i, cb.checked );
				chart.update();
				sync();
			} );
			var sw = el( 'span', 'clasbpro-coupon-toggles__swatch' );
			sw.style.setProperty( '--lp-swatch', ds.borderColor );
			var text = el( 'span', 'clasbpro-coupon-toggles__text' );
			text.appendChild( el( 'span', 'clasbpro-coupon-toggles__name', ds.label ) );
			label.appendChild( cb );
			label.appendChild( sw );
			label.appendChild( text );
			var count = el( 'span', 'clasbpro-coupon-toggles__count', ds.totalLabel );
			count.title = i18n.profit + ' (' + cfg.year + ')';
			var only = el( 'button', 'clasbpro-coupon-toggles__only', i18n.only );
			only.type = 'button';
			only.addEventListener( 'click', function () {
				setVisible( function ( j ) { return j === i; } );
			} );
			li.appendChild( label );
			li.appendChild( count );
			li.appendChild( only );
			list.appendChild( li );
			items.push( { li: li, cb: cb } );
		} );
		box.appendChild( list );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
