<?php
/**
 * Admin reports for Class Bookings with Stripe.
 *
 * @package IOROOT_STRIPE_BOOKINGS_PRO
 */

namespace IOROOT_STRIPE_BOOKINGS_PRO;

defined( 'ABSPATH' ) || exit;

abstract class Reports {

	private const VIEW_SUMMARY  = 'summary';
	private const VIEW_CLASSES  = 'classes';
	private const VIEW_BOOKINGS = 'bookings';
	private const VIEW_COUPONS  = 'coupons';
	private const VIEW_PROFIT   = 'profit';
	private const VIEW_RETENTION = 'retention';
	private const VIEW_CHECKOUTS = 'checkouts';

	private const PROFIT_RATES_OPTION = 'clasbpro_profit_rates';
	private const PROFIT_RATES_ACTION = 'clasbpro_save_profit_rates';
	private const CACHE_KEY     = 'clasbpro_reports_paid_bookings_v2';
	private const CACHE_TTL     = 600;
	private const CHART_MONTHS  = 12;

	/**
	 * @var string
	 */
	private static string $page_hook = '';

	/**
	 * Cached yearly chart payload per year (same request: enqueue + render).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $yearly_chart_cache = [];

	public static function init(): void {
		add_action( 'admin_menu', [ self::class, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_filter( 'admin_body_class', [ self::class, 'filter_body_class' ] );
		add_action( 'save_post_' . CPT::BOOKING_PT, [ self::class, 'invalidate_cache' ] );
		add_action( 'admin_post_' . self::PROFIT_RATES_ACTION, [ self::class, 'handle_save_profit_rates' ] );
	}

	public static function invalidate_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * @param string $classes Space-prefixed body classes.
	 */
	public static function filter_body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->id === CPT::CLASS_PT . '_page_clasbpro-reports' ) {
			return $classes . ' clasbpro-reports';
		}
		return $classes;
	}

	public static function register_menu(): void {
		self::$page_hook = (string) add_submenu_page(
			'edit.php?post_type=' . CPT::CLASS_PT,
			__( 'Reports', 'class-bookings-with-stripe-pro' ),
			__( 'Reports', 'class-bookings-with-stripe-pro' ),
			'manage_options',
			'clasbpro-reports',
			[ self::class, 'render_page' ]
		);
	}

	/**
	 * Cache-buster for the Reports screen assets. Uses the newest file mtime so a
	 * deploy always changes the URLs; a constant version let caches serve stale CSS/JS.
	 */
	private static function assets_version(): string {
		static $version = null;
		if ( null === $version ) {
			$mtime = 0;
			foreach ( glob( CLASBOWPRO_DIR . 'assets/cbfs-booking-reports-*' ) ?: [] as $file ) {
				$mtime = max( $mtime, (int) filemtime( $file ) );
			}
			$version = $mtime ? CLASBOWPRO_VERSION . '.' . $mtime : CLASBOWPRO_VERSION;
		}
		return $version;
	}

	public static function enqueue_assets( string $hook ): void {
		if ( '' === self::$page_hook || $hook !== self::$page_hook ) {
			return;
		}

		wp_enqueue_style(
			'clasbpro-reports',
			CLASBOWPRO_URL . 'assets/cbfs-booking-reports-admin.css',
			[],
			self::assets_version()
		);

		wp_enqueue_script(
			'clasbpro-chart',
			CLASBOWPRO_URL . 'assets/vendor/chart.umd.min.js',
			[],
			'4.5.1',
			true
		);

		$view = self::reports_view();

		if ( self::VIEW_SUMMARY === $view ) {
			wp_enqueue_script(
				'clasbpro-chart-adapter-date-fns',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-adapter-date-fns.bundle.min.js',
				[ 'clasbpro-chart' ],
				'3.0.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-hammer',
				CLASBOWPRO_URL . 'assets/vendor/hammer.min.js',
				[],
				'2.0.8',
				true
			);
			wp_enqueue_script(
				'clasbpro-chartjs-zoom',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-plugin-zoom.min.js',
				[ 'clasbpro-chart', 'clasbpro-hammer' ],
				'2.2.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-reports-chart',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-chart.js',
				[ 'clasbpro-chart', 'clasbpro-chart-adapter-date-fns', 'clasbpro-chartjs-zoom' ],
				self::assets_version(),
				true
			);
			wp_localize_script(
				'clasbpro-reports-chart',
				'clasbproReportsChart',
				self::yearly_bookings_chart_data( self::reports_year() )
			);
		}

		if ( self::VIEW_CLASSES === $view ) {
			wp_enqueue_script(
				'clasbpro-chart-adapter-date-fns',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-adapter-date-fns.bundle.min.js',
				[ 'clasbpro-chart' ],
				'3.0.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-reports-class-charts',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-class-charts.js',
				[ 'clasbpro-chart', 'clasbpro-chart-adapter-date-fns' ],
				self::assets_version(),
				true
			);
			wp_localize_script(
				'clasbpro-reports-class-charts',
				'clasbproClassCharts',
				self::class_charts_payload( self::selected_class_id() )
			);
		}

		if ( self::VIEW_COUPONS === $view ) {
			wp_enqueue_script(
				'clasbpro-chart-adapter-date-fns',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-adapter-date-fns.bundle.min.js',
				[ 'clasbpro-chart' ],
				'3.0.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-hammer',
				CLASBOWPRO_URL . 'assets/vendor/hammer.min.js',
				[],
				'2.0.8',
				true
			);
			wp_enqueue_script(
				'clasbpro-chartjs-zoom',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-plugin-zoom.min.js',
				[ 'clasbpro-chart', 'clasbpro-hammer' ],
				'2.2.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-reports-coupons-chart',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-coupons-chart.js',
				[ 'clasbpro-chart', 'clasbpro-chart-adapter-date-fns', 'clasbpro-chartjs-zoom' ],
				self::assets_version(),
				true
			);
			wp_localize_script(
				'clasbpro-reports-coupons-chart',
				'clasbproCouponsChart',
				self::coupon_uses_chart_data()
			);
		}

		if ( self::VIEW_PROFIT === $view ) {
			wp_enqueue_script(
				'clasbpro-chart-adapter-date-fns',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-adapter-date-fns.bundle.min.js',
				[ 'clasbpro-chart' ],
				'3.0.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-hammer',
				CLASBOWPRO_URL . 'assets/vendor/hammer.min.js',
				[],
				'2.0.8',
				true
			);
			wp_enqueue_script(
				'clasbpro-chartjs-zoom',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-plugin-zoom.min.js',
				[ 'clasbpro-chart', 'clasbpro-hammer' ],
				'2.2.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-reports-profit-chart',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-profit-chart.js',
				[ 'clasbpro-chart', 'clasbpro-chart-adapter-date-fns', 'clasbpro-chartjs-zoom' ],
				self::assets_version(),
				true
			);
			wp_localize_script(
				'clasbpro-reports-profit-chart',
				'clasbproProfitChart',
				self::profit_report( self::reports_year() )['chart']
			);
		}

		if ( self::VIEW_RETENTION === $view ) {
			wp_enqueue_script(
				'clasbpro-reports-retention',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-retention.js',
				[],
				self::assets_version(),
				true
			);
			wp_localize_script( 'clasbpro-reports-retention', 'clasbproRetention', self::retention_csv_payload() );
		}

		if ( self::VIEW_CHECKOUTS === $view ) {
			wp_enqueue_script(
				'clasbpro-chart-adapter-date-fns',
				CLASBOWPRO_URL . 'assets/vendor/chartjs-adapter-date-fns.bundle.min.js',
				[ 'clasbpro-chart' ],
				'3.0.0',
				true
			);
			wp_enqueue_script(
				'clasbpro-reports-checkouts-chart',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-checkouts-chart.js',
				[ 'clasbpro-chart', 'clasbpro-chart-adapter-date-fns' ],
				self::assets_version(),
				true
			);
			wp_localize_script( 'clasbpro-reports-checkouts-chart', 'clasbproCheckoutsChart', self::checkouts_report( self::reports_year() )['chart'] );
		}

		if ( self::VIEW_BOOKINGS === $view ) {
			wp_enqueue_script(
				'clasbpro-reports-customers',
				CLASBOWPRO_URL . 'assets/cbfs-booking-reports-customers.js',
				[],
				self::assets_version(),
				true
			);
			wp_localize_script(
				'clasbpro-reports-customers',
				'clasbproCustomerReport',
				self::customer_report_payload()
			);
		}
	}

	public static function render_page(): void {
		$view = self::reports_view();
		?>
		<div class="wrap clasbpro-reports-wrap">
			<?php
			if ( self::VIEW_SUMMARY === $view ) {
				self::render_hero();
			} else {
				self::render_compact_header( $view );
			}
			?>
			<div class="clasbpro-reports-layout">
				<?php self::render_sidebar( $view ); ?>
				<div class="clasbpro-reports-main">
					<?php
					if ( self::VIEW_CLASSES === $view ) {
						self::render_classes_view();
					} elseif ( self::VIEW_BOOKINGS === $view ) {
						self::render_bookings_view();
					} elseif ( self::VIEW_COUPONS === $view ) {
						self::render_coupons_view();
					} elseif ( self::VIEW_PROFIT === $view ) {
						self::render_profit_view();
					} elseif ( self::VIEW_RETENTION === $view ) {
						self::render_retention_view();
					} elseif ( self::VIEW_CHECKOUTS === $view ) {
						self::render_checkouts_view();
					} else {
						self::render_summary_view();
					}
					?>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_hero(): void {
		?>
		<header class="clasbpro-reports-hero">
			<div class="clasbpro-reports-hero__bg" aria-hidden="true">
				<span class="clasbpro-reports-hero__blob clasbpro-reports-hero__blob--1"></span>
				<span class="clasbpro-reports-hero__blob clasbpro-reports-hero__blob--2"></span>
				<span class="clasbpro-reports-hero__blob clasbpro-reports-hero__blob--3"></span>
				<span class="clasbpro-reports-hero__dots"></span>
			</div>
			<div class="clasbpro-reports-hero__inner">
				<div class="clasbpro-reports-hero__title-row">
					<div class="clasbpro-reports-hero__logo-wrap">
						<img
							class="clasbpro-reports-hero__logo"
							src="<?php echo esc_url( CLASBOWPRO_URL . 'assets/logo_plugin.svg' ); ?>"
							width="80"
							height="67"
							alt=""
							decoding="async"
							loading="lazy"
						/>
					</div>
					<div class="clasbpro-reports-hero__text">
						<h1 class="clasbpro-reports-hero__title"><?php esc_html_e( 'Class Bookings with Stripe — Reports', 'class-bookings-with-stripe-pro' ); ?></h1>
						<p class="clasbpro-reports-hero__lead">
							<?php esc_html_e( 'Historic trends, upcoming occupancy, and per-class guest lists in one place.', 'class-bookings-with-stripe-pro' ); ?>
						</p>
					</div>
				</div>
			</div>
		</header>
		<?php
	}

	private static function render_compact_header( string $view ): void {
		$titles = [
			self::VIEW_CLASSES  => __( 'Class reports', 'class-bookings-with-stripe-pro' ),
			self::VIEW_BOOKINGS => __( 'Customer reports', 'class-bookings-with-stripe-pro' ),
			self::VIEW_COUPONS  => __( 'Coupon reports', 'class-bookings-with-stripe-pro' ),
			self::VIEW_PROFIT   => __( 'Profit reports', 'class-bookings-with-stripe-pro' ),
			self::VIEW_RETENTION => __( 'Retention reports', 'class-bookings-with-stripe-pro' ),
			self::VIEW_CHECKOUTS => __( 'Checkout reports', 'class-bookings-with-stripe-pro' ),
		];
		$leads = [
			self::VIEW_CLASSES  => __( 'Per-class metrics and charts for the last 12 months.', 'class-bookings-with-stripe-pro' ),
			self::VIEW_BOOKINGS => __( 'Lifetime value, repeat bookings, and customer tenure.', 'class-bookings-with-stripe-pro' ),
			self::VIEW_COUPONS  => __( 'Remaining coupon uses for customers with an active coupon.', 'class-bookings-with-stripe-pro' ),
			self::VIEW_PROFIT   => __( 'What each class earns per date, after coach wages, and what each coach earns.', 'class-bookings-with-stripe-pro' ),
			self::VIEW_RETENTION => __( 'Who has stopped coming, and how many new customers book again.', 'class-bookings-with-stripe-pro' ),
			self::VIEW_CHECKOUTS => __( 'Checkouts started versus completed, and the revenue left on the table.', 'class-bookings-with-stripe-pro' ),
		];
		?>
		<header class="clasbpro-reports-compact-header">
			<h1 class="clasbpro-reports-compact-header__title"><?php echo esc_html( $titles[ $view ] ?? '' ); ?></h1>
			<p class="clasbpro-reports-compact-header__lead"><?php echo esc_html( $leads[ $view ] ?? '' ); ?></p>
		</header>
		<?php
	}

	private static function render_sidebar( string $active_view ): void {
		$items = [
			self::VIEW_SUMMARY  => __( 'Summary', 'class-bookings-with-stripe-pro' ),
			self::VIEW_CLASSES  => __( 'Classes', 'class-bookings-with-stripe-pro' ),
			self::VIEW_BOOKINGS => __( 'Customers', 'class-bookings-with-stripe-pro' ),
			self::VIEW_COUPONS  => __( 'Coupons', 'class-bookings-with-stripe-pro' ),
			self::VIEW_PROFIT   => __( 'Profit', 'class-bookings-with-stripe-pro' ),
			self::VIEW_RETENTION => __( 'Retention', 'class-bookings-with-stripe-pro' ),
			self::VIEW_CHECKOUTS => __( 'Checkouts', 'class-bookings-with-stripe-pro' ),
		];
		?>
		<nav class="clasbpro-reports-sidebar" aria-label="<?php esc_attr_e( 'Report sections', 'class-bookings-with-stripe-pro' ); ?>">
			<ul class="clasbpro-reports-sidebar__list">
				<?php foreach ( $items as $view => $label ) : ?>
					<li class="clasbpro-reports-sidebar__item">
						<a
							class="clasbpro-reports-sidebar__link<?php echo $active_view === $view ? ' is-active' : ''; ?>"
							href="<?php echo esc_url( self::reports_url( $view ) ); ?>"
							<?php echo $active_view === $view ? ' aria-current="page"' : ''; ?>
						><?php echo esc_html( $label ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php
	}

	private static function render_summary_view(): void {
		$year             = self::reports_year();
		$chart            = self::yearly_bookings_chart_data( $year );
		$upcoming_sessions = self::next_sessions( 12 );
		$by_class         = self::next_sessions_by_class( 3 );
		$current_year     = (int) wp_date( 'Y' );
		$year_min         = max( 2018, $current_year - 12 );
		$year_max         = $current_year + 1;
		?>
		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-historic-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-historic-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Bookings by class (year view)', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc">
						<?php
						printf(
							/* translators: %s: calendar year (e.g. 2026) */
							esc_html__( 'One line per Class with paid bookings. Each point is a day with bookings (students booked that day), from 1 Jan to 31 Dec %s. Hold Ctrl and scroll (or pinch) to zoom the dates; click-drag to pan. Double-click the chart to reset zoom.', 'class-bookings-with-stripe-pro' ),
							esc_html( (string) $year )
						);
						?>
					</p>
				</div>
				<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
					<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
					<input type="hidden" name="page" value="clasbpro-reports" />
					<input type="hidden" name="view" value="summary" />
					<label class="clasbpro-reports-year-form__label" for="clasbpro-reports-year"><?php esc_html_e( 'Year', 'class-bookings-with-stripe-pro' ); ?></label>
					<select class="clasbpro-reports-year-form__select" id="clasbpro-reports-year" name="clasbpro_year">
						<?php for ( $y = $year_min; $y <= $year_max; $y++ ) : ?>
							<option value="<?php echo esc_attr( (string) $y ); ?>"<?php selected( $year, $y ); ?>><?php echo esc_html( (string) $y ); ?></option>
						<?php endfor; ?>
					</select>
				</form>
			</div>

			<?php if ( empty( $chart['hasData'] ) ) : ?>
				<div class="clasbpro-reports-empty">
					<p>
						<?php
						printf(
							/* translators: %d: calendar year */
							esc_html__( 'No paid bookings with class dates in %d yet. Choose another year or complete a checkout to see data here.', 'class-bookings-with-stripe-pro' ),
							(int) $year
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<div class="clasbpro-reports-chartjs" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: year */ __( 'Students booked per day in %d, by class', 'class-bookings-with-stripe-pro' ), $year ) ); ?>">
					<canvas id="clasbpro-reports-year-chart"></canvas>
				</div>
				<p class="clasbpro-reports-actions">
					<button type="button" class="button button-secondary clasbpro-reports-btn" id="clasbpro-reports-chart-reset"><?php esc_html_e( 'Reset zoom', 'class-bookings-with-stripe-pro' ); ?></button>
				</p>
			<?php endif; ?>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-upcoming-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-upcoming-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Booked people for upcoming classes', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Next sessions across all active Classes, ordered by date.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<div class="clasbpro-reports-table-scroll">
				<table class="widefat striped clasbpro-reports-table">
					<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Date', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Time', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'People booked', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Capacity', 'class-bookings-with-stripe-pro' ); ?></th>
					</tr>
					</thead>
					<tbody>
					<?php if ( empty( $upcoming_sessions ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No upcoming classes found.', 'class-bookings-with-stripe-pro' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $upcoming_sessions as $session ) : ?>
							<?php
							$people = self::people_booked_count( (int) $session['class_id'], (string) $session['date'] );
							$cap    = (int) $session['capacity'];
							$pct    = $cap > 0 ? min( 100, round( 100 * $people / $cap ) ) : 0;
							?>
							<tr>
								<td data-label="<?php esc_attr_e( 'Class', 'class-bookings-with-stripe-pro' ); ?>"><?php echo esc_html( (string) $session['class_name'] ); ?></td>
								<td data-label="<?php esc_attr_e( 'Date', 'class-bookings-with-stripe-pro' ); ?>"><?php echo esc_html( Helpers::format_date( (string) $session['date'] ) ); ?></td>
								<td data-label="<?php esc_attr_e( 'Time', 'class-bookings-with-stripe-pro' ); ?>"><?php echo esc_html( Helpers::format_time( (string) $session['start_time'] ) ); ?></td>
								<td data-label="<?php esc_attr_e( 'People booked', 'class-bookings-with-stripe-pro' ); ?>">
									<span class="clasbpro-reports-meter">
										<span class="clasbpro-reports-meter__text"><?php echo esc_html( (string) $people ); ?></span>
										<span class="clasbpro-reports-meter__bar" style="--clasbpro-meter: <?php echo esc_attr( (string) $pct ); ?>%;"></span>
									</span>
								</td>
								<td data-label="<?php esc_attr_e( 'Capacity', 'class-bookings-with-stripe-pro' ); ?>"><?php echo esc_html( (string) $cap ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-by-class-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-by-class-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Next three sessions per Class', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Guest names and emails for each upcoming date.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $by_class ) ) : ?>
				<div class="clasbpro-reports-empty">
					<p><?php esc_html_e( 'No upcoming classes found.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
			<?php else : ?>
				<div class="clasbpro-reports-table-scroll clasbpro-reports-table-scroll--wide">
					<table class="widefat striped clasbpro-reports-table clasbpro-reports-table--nested">
						<thead>
						<tr>
							<th scope="col" class="clasbpro-reports-table__class-col"><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Upcoming #1', 'class-bookings-with-stripe-pro' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Upcoming #2', 'class-bookings-with-stripe-pro' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Upcoming #3', 'class-bookings-with-stripe-pro' ); ?></th>
						</tr>
						</thead>
						<tbody>
						<?php foreach ( $by_class as $class_row ) : ?>
							<tr>
								<td class="clasbpro-reports-table__class-name" data-label="<?php esc_attr_e( 'Class', 'class-bookings-with-stripe-pro' ); ?>">
									<strong><?php echo esc_html( (string) $class_row['class_name'] ); ?></strong>
								</td>
								<?php for ( $i = 0; $i < 3; $i++ ) : ?>
									<?php $session = $class_row['sessions'][ $i ] ?? null; ?>
									<td class="clasbpro-reports-session" data-label="<?php echo esc_attr( sprintf( /* translators: %d: slot number 1–3 */ __( 'Upcoming #%d', 'class-bookings-with-stripe-pro' ), $i + 1 ) ); ?>">
										<?php if ( ! $session ) : ?>
											<span class="clasbpro-reports-session__empty"><?php esc_html_e( 'No session', 'class-bookings-with-stripe-pro' ); ?></span>
										<?php else : ?>
											<?php $rows = self::bookings_for_session( (int) $session['class_id'], (string) $session['date'] ); ?>
											<div class="clasbpro-reports-session__when">
												<?php
												printf(
													/* translators: 1: date, 2: time */
													esc_html__( '%1$s · %2$s', 'class-bookings-with-stripe-pro' ),
													esc_html( Helpers::format_date( (string) $session['date'] ) ),
													esc_html( Helpers::format_time( (string) $session['start_time'] ) )
												);
												?>
											</div>
											<table class="clasbpro-reports-mini">
												<thead>
												<tr>
													<th scope="col"><?php esc_html_e( 'Name', 'class-bookings-with-stripe-pro' ); ?></th>
													<th scope="col"><?php esc_html_e( 'Email', 'class-bookings-with-stripe-pro' ); ?></th>
													<th scope="col" class="clasbpro-reports-mini__seats"><?php esc_html_e( 'Seats', 'class-bookings-with-stripe-pro' ); ?></th>
												</tr>
												</thead>
												<tbody>
												<?php if ( empty( $rows ) ) : ?>
													<tr><td colspan="3" class="clasbpro-reports-mini__empty"><?php esc_html_e( 'No bookings yet.', 'class-bookings-with-stripe-pro' ); ?></td></tr>
												<?php else : ?>
													<?php foreach ( $rows as $row ) : ?>
														<tr>
															<td><?php echo esc_html( (string) $row['name'] ); ?></td>
															<td>
																<?php if ( (string) $row['email'] !== '' ) : ?>
																	<a href="<?php echo esc_url( 'mailto:' . sanitize_email( (string) $row['email'] ) ); ?>"><?php echo esc_html( (string) $row['email'] ); ?></a>
																<?php endif; ?>
															</td>
															<td class="clasbpro-reports-mini__seats"><?php echo esc_html( (string) (int) $row['seats'] ); ?></td>
														</tr>
													<?php endforeach; ?>
												<?php endif; ?>
												</tbody>
											</table>
										<?php endif; ?>
									</td>
								<?php endfor; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_classes_view(): void {
		$class_ids = self::published_class_ids();
		$class_id  = self::selected_class_id();
		$period    = self::selected_period();
		?>
		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-class-picker-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-class-picker-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Class overview', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'All-time headline metrics with charts for the last 12 months (by class date).', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
				<?php if ( ! empty( $class_ids ) ) : ?>
					<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
						<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
						<input type="hidden" name="page" value="clasbpro-reports" />
						<input type="hidden" name="view" value="classes" />
						<label class="clasbpro-reports-year-form__label" for="clasbpro-reports-class-id"><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></label>
						<select class="clasbpro-reports-year-form__select" id="clasbpro-reports-class-id" name="class_id">
							<?php foreach ( $class_ids as $cid ) : ?>
								<option value="<?php echo esc_attr( (string) $cid ); ?>"<?php selected( $class_id, $cid ); ?>><?php echo esc_html( get_the_title( $cid ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<label class="clasbpro-reports-year-form__label" for="clasbpro-reports-period"><?php esc_html_e( 'View by', 'class-bookings-with-stripe-pro' ); ?></label>
						<select class="clasbpro-reports-year-form__select" id="clasbpro-reports-period" name="period" onchange="this.form.submit()">
							<option value="month"<?php selected( $period, 'month' ); ?>><?php esc_html_e( 'Monthly', 'class-bookings-with-stripe-pro' ); ?></option>
							<option value="week"<?php selected( $period, 'week' ); ?>><?php esc_html_e( 'Weekly', 'class-bookings-with-stripe-pro' ); ?></option>
						</select>
					</form>
				<?php endif; ?>
			</div>

			<?php if ( empty( $class_ids ) ) : ?>
				<div class="clasbpro-reports-empty">
					<p><?php esc_html_e( 'No published classes found.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
			<?php else : ?>
				<?php $metrics = self::class_metrics( $class_id ); ?>
				<div class="clasbpro-reports-metrics">
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Total revenue', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['total_revenue_display'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Students booked', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['total_students'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Bookings', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['total_bookings'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Unique customers', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['unique_customers'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Avg occupancy', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['avg_occupancy_display'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Current price', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['price_display'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'First booking', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['first_booking_display'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Most recent booking', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['last_booking_display'] ); ?></span>
					</div>
					<div class="clasbpro-reports-metric">
						<span class="clasbpro-reports-metric__label"><?php esc_html_e( 'Upcoming sessions booked', 'class-bookings-with-stripe-pro' ); ?></span>
						<span class="clasbpro-reports-metric__value"><?php echo esc_html( (string) $metrics['upcoming_sessions'] ); ?></span>
					</div>
				</div>

				<div class="clasbpro-reports-charts-grid">
					<div class="clasbpro-reports-chart-card">
						<h3 class="clasbpro-reports-chart-card__title"><?php echo 'week' === $period ? esc_html__( 'Students per week', 'class-bookings-with-stripe-pro' ) : esc_html__( 'Students per month', 'class-bookings-with-stripe-pro' ); ?></h3>
						<div class="clasbpro-reports-chartjs clasbpro-reports-chartjs--compact"><canvas id="clasbpro-class-chart-students"></canvas></div>
					</div>
					<div class="clasbpro-reports-chart-card">
						<h3 class="clasbpro-reports-chart-card__title"><?php echo 'week' === $period ? esc_html__( 'Revenue per week', 'class-bookings-with-stripe-pro' ) : esc_html__( 'Revenue per month', 'class-bookings-with-stripe-pro' ); ?></h3>
						<div class="clasbpro-reports-chartjs clasbpro-reports-chartjs--compact"><canvas id="clasbpro-class-chart-revenue"></canvas></div>
					</div>
					<div class="clasbpro-reports-chart-card">
						<h3 class="clasbpro-reports-chart-card__title"><?php esc_html_e( 'Occupancy per session', 'class-bookings-with-stripe-pro' ); ?></h3>
						<div class="clasbpro-reports-chartjs clasbpro-reports-chartjs--compact"><canvas id="clasbpro-class-chart-occupancy"></canvas></div>
					</div>
					<div class="clasbpro-reports-chart-card">
						<h3 class="clasbpro-reports-chart-card__title"><?php esc_html_e( 'Cumulative revenue', 'class-bookings-with-stripe-pro' ); ?></h3>
						<div class="clasbpro-reports-chartjs clasbpro-reports-chartjs--compact"><canvas id="clasbpro-class-chart-cumulative"></canvas></div>
					</div>
					<div class="clasbpro-reports-chart-card clasbpro-reports-chart-card--wide">
						<h3 class="clasbpro-reports-chart-card__title"><?php esc_html_e( 'Bookings by day of week', 'class-bookings-with-stripe-pro' ); ?></h3>
						<div class="clasbpro-reports-chartjs clasbpro-reports-chartjs--compact"><canvas id="clasbpro-class-chart-dow"></canvas></div>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_bookings_view(): void {
		$filter_class = self::selected_customer_class_id();
		$customers    = self::customer_report_rows( $filter_class );
		$kpis         = self::customer_kpis( $customers );
		?>
		<section class="clasbpro-reports-kpis" aria-label="<?php esc_attr_e( 'Customer summary', 'class-bookings-with-stripe-pro' ); ?>">
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Total customers', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $kpis['total_customers'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Total revenue', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $kpis['total_revenue_display'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Average lifetime value', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $kpis['avg_ltv_display'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Repeat customer rate', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $kpis['repeat_rate_display'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'New customers (30 days)', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $kpis['new_30d'] ); ?></span>
			</div>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-customers-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-customers-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Customers', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Paid bookings grouped by email. Filter by class; then classes booked, total spent and last booking count that class only. Click a column header to sort; search by name or email. Use “View bookings” to open that customer’s bookings.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
				<div class="clasbpro-reports-customers-toolbar">
					<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
						<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
						<input type="hidden" name="page" value="clasbpro-reports" />
						<input type="hidden" name="view" value="bookings" />
						<label class="clasbpro-reports-year-form__label" for="clasbpro-reports-customers-class"><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></label>
						<select class="clasbpro-reports-year-form__select" id="clasbpro-reports-customers-class" name="class_id" onchange="this.form.submit()">
							<option value="0"><?php esc_html_e( 'All classes', 'class-bookings-with-stripe-pro' ); ?></option>
							<?php foreach ( self::published_class_ids() as $cid ) : ?>
								<option value="<?php echo esc_attr( (string) $cid ); ?>"<?php selected( $filter_class, $cid ); ?>><?php echo esc_html( get_the_title( $cid ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</form>
					<label class="screen-reader-text" for="clasbpro-reports-customers-search"><?php esc_html_e( 'Search customers', 'class-bookings-with-stripe-pro' ); ?></label>
					<input type="search" class="clasbpro-reports-customers-search" id="clasbpro-reports-customers-search" placeholder="<?php esc_attr_e( 'Search name or email…', 'class-bookings-with-stripe-pro' ); ?>" />
					<button type="button" class="button button-secondary clasbpro-reports-btn" id="clasbpro-reports-customers-csv"><?php esc_html_e( 'Download CSV', 'class-bookings-with-stripe-pro' ); ?></button>
				</div>
			</div>
			<div class="clasbpro-reports-table-scroll">
				<table class="widefat striped clasbpro-reports-table clasbpro-reports-customers-table">
					<thead>
					<tr>
						<th scope="col" data-sort-key="email"><?php esc_html_e( 'Email', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="name"><?php esc_html_e( 'Name', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="sessions"><?php esc_html_e( 'Classes booked', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="total_spent"><?php esc_html_e( 'Total spent', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="customer_since"><?php esc_html_e( 'Customer since', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="tenure"><?php esc_html_e( 'Tenure', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" data-sort-key="last_booking"><?php esc_html_e( 'Last booking', 'class-bookings-with-stripe-pro' ); ?></th>
						<th scope="col" class="clasbpro-reports-customers-table__actions"><?php esc_html_e( 'Bookings', 'class-bookings-with-stripe-pro' ); ?></th>
					</tr>
					</thead>
					<tbody id="clasbpro-reports-customers-body"></tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private static function reports_url( string $view, array $extra = [] ): string {
		$args = array_merge(
			[
				'post_type' => CPT::CLASS_PT,
				'page'      => 'clasbpro-reports',
				'view'      => $view,
			],
			$extra
		);
		if ( self::VIEW_SUMMARY === $view ) {
			unset( $args['view'] );
		}
		return admin_url( 'edit.php?' . http_build_query( $args ) );
	}

	private static function reports_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$requested = isset( $_GET['view'] ) ? sanitize_key( (string) wp_unslash( $_GET['view'] ) ) : self::VIEW_SUMMARY;
		$allowed   = [ self::VIEW_SUMMARY, self::VIEW_CLASSES, self::VIEW_BOOKINGS, self::VIEW_COUPONS, self::VIEW_PROFIT, self::VIEW_RETENTION, self::VIEW_CHECKOUTS ];
		return in_array( $requested, $allowed, true ) ? $requested : self::VIEW_SUMMARY;
	}

	/**
	 * @return array<int, int>
	 */
	private static function published_class_ids(): array {
		$ids = get_posts(
			[
				'post_type'      => CPT::CLASS_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Time bucket for the per-class charts: 'month' (default) or 'week' (Monday-start).
	 */
	private static function selected_period(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$requested = isset( $_GET['period'] ) ? sanitize_key( (string) wp_unslash( $_GET['period'] ) ) : 'month';
		return 'week' === $requested ? 'week' : 'month';
	}

	/**
	 * Monday (Y-m-d) of the week containing $ymd.
	 */
	private static function week_start( string $ymd ): string {
		$ts = strtotime( $ymd . ' 12:00:00 UTC' );
		if ( false === $ts ) {
			return $ymd;
		}
		return gmdate( 'Y-m-d', strtotime( 'monday this week', $ts ) ?: $ts );
	}

	/**
	 * Class filter for the Customers tab: a published class ID, or 0 for all classes.
	 */
	private static function selected_customer_class_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$requested = isset( $_GET['class_id'] ) ? absint( (string) wp_unslash( $_GET['class_id'] ) ) : 0;
		return $requested > 0 && in_array( $requested, self::published_class_ids(), true ) ? $requested : 0;
	}

	private static function selected_class_id(): int {
		$ids = self::published_class_ids();
		if ( empty( $ids ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$requested = isset( $_GET['class_id'] ) ? absint( (string) wp_unslash( $_GET['class_id'] ) ) : 0;
		if ( $requested > 0 && in_array( $requested, $ids, true ) ) {
			return $requested;
		}
		return (int) $ids[0];
	}

	/**
	 * @return array<int, array{class_id:int,class_date:string,email:string,name:string,seats:int,amount:int,created_gmt:string}>
	 */
	private static function paid_bookings_rows(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['rows'] ) && is_array( $cached['rows'] ) ) {
			return $cached['rows'];
		}

		$query = new \WP_Query(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only; bounded meta keys on booking CPT.
				'meta_query'     => [
					[
						'key'   => '_clasbpro_status',
						'value' => Bookings::STATUS_PAID,
					],
				],
			]
		);

		$rows = [];
		foreach ( $query->posts as $booking_id ) {
			$booking_id = (int) $booking_id;
			$class_id   = (int) get_post_meta( $booking_id, '_clasbpro_class_id', true );
			$class_date = (string) get_post_meta( $booking_id, '_clasbpro_class_date', true );
			$email      = strtolower( trim( (string) get_post_meta( $booking_id, '_clasbpro_customer_email', true ) ) );
			$name       = (string) get_post_meta( $booking_id, '_clasbpro_customer_name', true );
			$seats      = max( 1, (int) get_post_meta( $booking_id, '_clasbpro_seats', true ) );
			$amount     = (int) get_post_meta( $booking_id, '_clasbpro_amount_total', true );
			$created    = (string) get_post_meta( $booking_id, '_clasbpro_created_gmt', true );
			if ( '' === $created ) {
				$post    = get_post( $booking_id );
				$created = $post ? (string) $post->post_date_gmt : '';
			}
			if ( $class_id <= 0 ) {
				continue;
			}
			$rows[] = [
				'class_id'    => $class_id,
				'class_date'  => $class_date,
				'email'       => $email,
				'name'        => $name,
				'seats'       => $seats,
				'amount'      => $amount,
				'income'      => self::booking_income_pence( $booking_id, $amount ),
				'created_gmt' => $created,
			];
		}

		set_transient(
			self::CACHE_KEY,
			[
				'rows'  => $rows,
				'built' => time(),
			],
			self::CACHE_TTL
		);

		return $rows;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function class_metrics( int $class_id ): array {
		$class    = Helpers::get_class_data( $class_id );
		$capacity = (int) ( $class['capacity'] ?? 0 );
		$price    = (float) ( $class['price'] ?? 0.0 );
		$rows     = array_values(
			array_filter(
				self::paid_bookings_rows(),
				static fn( array $row ): bool => (int) $row['class_id'] === $class_id
			)
		);

		$total_students    = 0;
		$total_revenue     = 0;
		$unique_emails     = [];
		$session_seats     = [];
		$class_dates       = [];
		$today             = wp_date( 'Y-m-d' );
		$upcoming_sessions = 0;

		foreach ( $rows as $row ) {
			$total_students += (int) $row['seats'];
			$total_revenue  += (int) $row['income'];
			if ( (string) $row['email'] !== '' && is_email( (string) $row['email'] ) ) {
				$unique_emails[ (string) $row['email'] ] = true;
			}
			$date = (string) $row['class_date'];
			if ( '' !== $date ) {
				$class_dates[] = $date;
				if ( ! isset( $session_seats[ $date ] ) ) {
					$session_seats[ $date ] = 0;
				}
				$session_seats[ $date ] += (int) $row['seats'];
			}
		}

		$occupancies = [];
		foreach ( $session_seats as $seats ) {
			if ( $capacity > 0 ) {
				$occupancies[] = min( 100, ( 100 * $seats ) / $capacity );
			}
		}
		$avg_occupancy = count( $occupancies ) > 0 ? round( array_sum( $occupancies ) / count( $occupancies ), 1 ) : 0.0;

		$class_dates = array_values( array_unique( array_filter( $class_dates ) ) );
		sort( $class_dates );
		$first_date = $class_dates[0] ?? '';
		$last_date  = $class_dates ? $class_dates[ count( $class_dates ) - 1 ] : '';

		foreach ( array_keys( $session_seats ) as $date ) {
			if ( $date >= $today ) {
				++$upcoming_sessions;
			}
		}

		return [
			'total_revenue'         => $total_revenue,
			'total_revenue_display' => Helpers::format_stripe_amount( $total_revenue ),
			'total_students'        => $total_students,
			'total_bookings'        => count( $rows ),
			'unique_customers'      => count( $unique_emails ),
			'avg_occupancy'         => $avg_occupancy,
			'avg_occupancy_display' => $capacity > 0 ? $avg_occupancy . '%' : '—',
			'price_display'         => Helpers::format_price( $price ),
			'first_booking_display' => '' !== $first_date ? Helpers::format_date( $first_date ) : '—',
			'last_booking_display'  => '' !== $last_date ? Helpers::format_date( $last_date ) : '—',
			'upcoming_sessions'     => $upcoming_sessions,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function class_charts_payload( int $class_id ): array {
		$class       = Helpers::get_class_data( $class_id );
		$capacity    = (int) ( $class['capacity'] ?? 0 );
		$period      = self::selected_period();
		$months      = self::last_n_month_keys( self::CHART_MONTHS );
		$range_start = $months[0] . '-01';
		$range_end   = wp_date( 'Y-m-t' );

		// Buckets: months (Y-m) or Monday-start weeks (Y-m-d) covering the same 12-month range.
		if ( 'week' === $period ) {
			$buckets = [];
			$cursor  = self::week_start( $range_start );
			$last    = self::week_start( wp_date( 'Y-m-d' ) );
			while ( $cursor <= $last ) {
				$buckets[] = $cursor;
				$cursor    = gmdate( 'Y-m-d', strtotime( $cursor . ' 12:00:00 UTC +7 days' ) );
			}
			$labels = array_map(
				static function ( string $monday ): string {
					return wp_date( 'j M', (int) strtotime( $monday . ' 12:00:00 UTC' ) );
				},
				$buckets
			);
		} else {
			$buckets = $months;
			$labels  = array_map(
				static function ( string $ym ): string {
					return wp_date( "M 'y", (int) strtotime( $ym . '-01 12:00:00 UTC' ) );
				},
				$buckets
			);
		}

		$rows = array_values(
			array_filter(
				self::paid_bookings_rows(),
				static function ( array $row ) use ( $class_id, $range_start, $range_end ): bool {
					if ( (int) $row['class_id'] !== $class_id ) {
						return false;
					}
					$date = (string) $row['class_date'];
					return '' !== $date && $date >= $range_start && $date <= $range_end;
				}
			)
		);

		$students_monthly = array_fill_keys( $buckets, 0 );
		$revenue_monthly  = array_fill_keys( $buckets, 0 );
		$session_seats    = [];
		$dow_counts       = array_fill( 0, 7, 0 );
		$dow_labels       = [
			__( 'Mon', 'class-bookings-with-stripe-pro' ),
			__( 'Tue', 'class-bookings-with-stripe-pro' ),
			__( 'Wed', 'class-bookings-with-stripe-pro' ),
			__( 'Thu', 'class-bookings-with-stripe-pro' ),
			__( 'Fri', 'class-bookings-with-stripe-pro' ),
			__( 'Sat', 'class-bookings-with-stripe-pro' ),
			__( 'Sun', 'class-bookings-with-stripe-pro' ),
		];

		foreach ( $rows as $row ) {
			$date  = (string) $row['class_date'];
			$month = 'week' === $period ? self::week_start( $date ) : substr( $date, 0, 7 );
			if ( isset( $students_monthly[ $month ] ) ) {
				$students_monthly[ $month ] += (int) $row['seats'];
				$revenue_monthly[ $month ]  += Helpers::from_stripe_amount( (int) $row['income'] );
			}
			if ( ! isset( $session_seats[ $date ] ) ) {
				$session_seats[ $date ] = 0;
			}
			$session_seats[ $date ] += (int) $row['seats'];

			$dow_dt    = Helpers::session_datetime( $date, '12:00' );
			$dow_index = $dow_dt ? ( (int) $dow_dt->format( 'N' ) - 1 ) : -1;
			if ( $dow_index >= 0 && $dow_index < 7 ) {
				++$dow_counts[ $dow_index ];
			}
		}

		$cumulative = [];
		$running    = 0.0;
		foreach ( $buckets as $month ) {
			$running      += (float) $revenue_monthly[ $month ];
			$cumulative[]  = round( $running, 2 );
		}

		$occupancy = [];
		ksort( $session_seats );
		foreach ( $session_seats as $date => $seats ) {
			if ( $capacity <= 0 ) {
				continue;
			}
			$occupancy[] = [
				'x' => $date,
				'y' => round( min( 100, ( 100 * $seats ) / $capacity ), 1 ),
			];
		}

		return [
			'period'            => $period,
			'months'            => $buckets,
			'labels'            => $labels,
			'studentsMonthly'   => array_values( $students_monthly ),
			'revenueMonthly'    => array_values( $revenue_monthly ),
			'cumulativeRevenue' => $cumulative,
			'occupancy'         => $occupancy,
			'dowLabels'         => $dow_labels,
			'dowCounts'         => $dow_counts,
			'currency'          => Helpers::currency_format_config(),
			'i18n'              => [
				'students'          => __( 'Students', 'class-bookings-with-stripe-pro' ),
				'revenue'           => __( 'Revenue', 'class-bookings-with-stripe-pro' ),
				'cumulativeRevenue' => __( 'Cumulative revenue', 'class-bookings-with-stripe-pro' ),
				'occupancy'         => __( 'Occupancy', 'class-bookings-with-stripe-pro' ),
				'bookings'          => __( 'Bookings', 'class-bookings-with-stripe-pro' ),
				'dateAxis'          => __( 'Session date', 'class-bookings-with-stripe-pro' ),
			],
		];
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function customer_report_rows( int $class_id = 0 ): array {
		$by_email = [];

		foreach ( self::paid_bookings_rows() as $row ) {
			$email = (string) $row['email'];
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}
			if ( ! isset( $by_email[ $email ] ) ) {
				$by_email[ $email ] = [
					'email'         => $email,
					'name'          => '',
					'sessions'      => 0,
					'total_spent'   => 0,
					'first_booking' => '',
					'last_booking'  => '',
					'name_ts'       => 0,
				];
			}

			$created = (string) $row['created_gmt'];
			// Customer since / name are about the person, so they always use every class.
			if ( '' !== $created ) {
				if ( '' === $by_email[ $email ]['first_booking'] || $created < $by_email[ $email ]['first_booking'] ) {
					$by_email[ $email ]['first_booking'] = $created;
				}
				$ts = strtotime( $created . ' UTC' );
				if ( false !== $ts && $ts >= $by_email[ $email ]['name_ts'] ) {
					$by_email[ $email ]['name_ts'] = $ts;
					$by_email[ $email ]['name']    = (string) $row['name'];
				}
			}

			// Bookings count, spend and last booking follow the class filter (0 = all classes).
			if ( $class_id > 0 && (int) $row['class_id'] !== $class_id ) {
				continue;
			}
			$by_email[ $email ]['sessions']++;
			$by_email[ $email ]['total_spent'] += (int) $row['amount'];
			if ( '' !== $created && ( '' === $by_email[ $email ]['last_booking'] || $created > $by_email[ $email ]['last_booking'] ) ) {
				$by_email[ $email ]['last_booking'] = $created;
			}
		}

		if ( $class_id > 0 ) {
			$by_email = array_filter(
				$by_email,
				static fn( array $customer ): bool => (int) $customer['sessions'] > 0
			);
		}

		$out = [];
		foreach ( $by_email as $customer ) {
			unset( $customer['name_ts'] );
			$first_date = '' !== $customer['first_booking'] ? substr( $customer['first_booking'], 0, 10 ) : '';
			$last_date  = '' !== $customer['last_booking'] ? substr( $customer['last_booking'], 0, 10 ) : '';
			$customer['tenure']                 = self::humanize_duration( $customer['first_booking'] );
			$customer['customer_since_display'] = '' !== $first_date ? Helpers::format_date( $first_date ) : '—';
			$customer['last_booking_display']   = '' !== $last_date ? Helpers::format_date( $last_date ) : '—';
			$customer['total_spent_display']    = Helpers::format_stripe_amount( (int) $customer['total_spent'] );
			$out[]                              = $customer;
		}

		usort(
			$out,
			static fn( array $a, array $b ): int => (int) $b['total_spent'] <=> (int) $a['total_spent']
		);

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<string, mixed>
	 */
	private static function customer_kpis( array $rows ): array {
		$total_customers = count( $rows );
		$total_revenue   = 0;
		$repeat          = 0;
		$cutoff          = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );
		$new_30d         = 0;

		foreach ( $rows as $row ) {
			$total_revenue += (int) $row['total_spent'];
			if ( (int) $row['sessions'] >= 2 ) {
				++$repeat;
			}
			if ( (string) $row['first_booking'] >= $cutoff ) {
				++$new_30d;
			}
		}

		$avg_ltv     = $total_customers > 0 ? (int) round( $total_revenue / $total_customers ) : 0;
		$repeat_rate = $total_customers > 0 ? round( ( 100 * $repeat ) / $total_customers, 1 ) : 0.0;

		return [
			'total_customers'       => $total_customers,
			'total_revenue_display' => Helpers::format_stripe_amount( $total_revenue ),
			'avg_ltv_display'       => Helpers::format_stripe_amount( $avg_ltv ),
			'repeat_rate_display'   => $repeat_rate . '%',
			'new_30d'               => $new_30d,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function customer_report_payload(): array {
		return [
			'rows' => self::customer_report_rows( self::selected_customer_class_id() ),
			'bookingsListUrl' => CPT::bookings_list_url(),
			'i18n' => [
				'noResults'    => __( 'No customers match your search.', 'class-bookings-with-stripe-pro' ),
				'viewBookings' => __( 'View bookings', 'class-bookings-with-stripe-pro' ),
			],
			'csvHeaders' => [
				__( 'Email', 'class-bookings-with-stripe-pro' ),
				__( 'Name', 'class-bookings-with-stripe-pro' ),
				__( 'Classes booked', 'class-bookings-with-stripe-pro' ),
				__( 'Total spent', 'class-bookings-with-stripe-pro' ),
				__( 'Customer since', 'class-bookings-with-stripe-pro' ),
				__( 'Tenure', 'class-bookings-with-stripe-pro' ),
				__( 'Last booking', 'class-bookings-with-stripe-pro' ),
			],
			'csvFilename' => 'clasbpro-customers-' . ( self::selected_customer_class_id() > 0 ? sanitize_title( get_the_title( self::selected_customer_class_id() ) ) . '-' : '' ) . wp_date( 'Y-m-d' ) . '.csv',
		];
	}

	/**
	 * @return array<int, string> Y-m keys, oldest first.
	 */
	private static function last_n_month_keys( int $count ): array {
		$months = [];
		for ( $i = $count - 1; $i >= 0; $i-- ) {
			$months[] = Helpers::now()->modify( '-' . $i . ' months' )->format( 'Y-m' );
		}
		return $months;
	}

	private static function humanize_duration( string $from_gmt ): string {
		if ( '' === $from_gmt ) {
			return '—';
		}
		$from = strtotime( $from_gmt . ' UTC' );
		if ( false === $from ) {
			return '—';
		}
		$now  = time();
		$days = (int) floor( max( 0, $now - $from ) / DAY_IN_SECONDS );
		if ( $days < 30 ) {
			return sprintf(
				/* translators: %d: number of days */
				_n( '%d day', '%d days', $days, 'class-bookings-with-stripe-pro' ),
				$days
			);
		}
		$months = (int) floor( $days / 30 );
		if ( $months < 12 ) {
			return sprintf(
				/* translators: %d: number of months */
				_n( '%d mo', '%d mo', $months, 'class-bookings-with-stripe-pro' ),
				$months
			);
		}
		$years      = (int) floor( $months / 12 );
		$rem_months = $months % 12;
		if ( 0 === $rem_months ) {
			return sprintf(
				/* translators: %d: number of years */
				_n( '%d yr', '%d yr', $years, 'class-bookings-with-stripe-pro' ),
				$years
			);
		}
		return sprintf(
			/* translators: 1: years, 2: months */
			__( '%1$d yr %2$d mo', 'class-bookings-with-stripe-pro' ),
			$years,
			$rem_months
		);
	}
	private static function next_sessions( int $limit ): array {
		$classes = get_posts(
			[
				'post_type'      => CPT::CLASS_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);
		$sessions = [];
		foreach ( $classes as $class_id ) {
			$class = Helpers::get_class_data( (int) $class_id );
			if ( ! $class || empty( $class['class_active'] ) ) {
				continue;
			}
			$dates = self::upcoming_dates_for_class( $class, 3 );
			foreach ( $dates as $date ) {
				if ( '' === $date ) {
					continue;
				}
				$ts = Helpers::session_timestamp( $date, (string) $class['start_time'] );
				$sessions[] = [
					'class_id'    => (int) $class['id'],
					'class_name'  => (string) $class['name'],
					'date'        => $date,
					'start_time'  => (string) $class['start_time'],
					'capacity'    => (int) $class['capacity'],
					'ts'          => (int) ( $ts ?: 0 ),
				];
			}
		}

		usort(
			$sessions,
			static fn( array $a, array $b ): int => (int) $a['ts'] <=> (int) $b['ts']
		);
		return array_slice( $sessions, 0, max( 1, $limit ) );
	}

	private static function people_booked_count( int $class_id, string $date ): int {
		$total = 0;
		foreach ( self::bookings_for_session( $class_id, $date ) as $row ) {
			$total += (int) $row['seats'];
		}
		return $total;
	}

	/**
	 * @return array<int, array{class_id:int,class_name:string,sessions:array<int, array{class_id:int,class_name:string,date:string,start_time:string,capacity:int,ts:int}>}>
	 */
	private static function next_sessions_by_class( int $count_per_class ): array {
		$classes = get_posts(
			[
				'post_type'      => CPT::CLASS_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);
		$out = [];
		foreach ( $classes as $class_id ) {
			$class = Helpers::get_class_data( (int) $class_id );
			if ( ! $class || empty( $class['class_active'] ) ) {
				continue;
			}
			$sessions = [];
			foreach ( self::upcoming_dates_for_class( $class, $count_per_class ) as $date ) {
				if ( '' === $date ) {
					continue;
				}
				$ts = Helpers::session_timestamp( $date, (string) $class['start_time'] );
				$sessions[] = [
					'class_id'    => (int) $class['id'],
					'class_name'  => (string) $class['name'],
					'date'        => $date,
					'start_time'  => (string) $class['start_time'],
					'capacity'    => (int) $class['capacity'],
					'ts'          => (int) ( $ts ?: 0 ),
				];
			}
			$out[] = [
				'class_id'   => (int) $class['id'],
				'class_name' => (string) $class['name'],
				'sessions'   => $sessions,
			];
		}
		return $out;
	}

	/**
	 * Build upcoming session dates by combining:
	 * - next available dates, and
	 * - future dates that already have paid bookings.
	 *
	 * @param array<string,mixed> $class
	 * @return array<int,string> Y-m-d
	 */
	private static function upcoming_dates_for_class( array $class, int $limit ): array {
		$class_id = (int) ( $class['id'] ?? 0 );
		if ( $class_id <= 0 ) {
			return [];
		}

		$available = array_map(
			static fn( array $row ): string => (string) ( $row['date'] ?? '' ),
			Bookings::next_available_dates( $class, max( 3, $limit ) )
		);
		$booked = self::future_booked_dates_for_class( $class_id );
		$dates = array_values( array_unique( array_filter( array_merge( $available, $booked ) ) ) );
		usort(
			$dates,
			static fn( string $a, string $b ): int => strcmp( $a, $b )
		);
		return array_slice( $dates, 0, max( 1, $limit ) );
	}

	/**
	 * Future class dates with at least one paid booking.
	 *
	 * @return array<int,string> Y-m-d
	 */
	private static function future_booked_dates_for_class( int $class_id ): array {
		$today = wp_date( 'Y-m-d' );
		$query = new \WP_Query(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only; bounded meta keys on booking CPT.
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => '_clasbpro_class_id',
						'value' => $class_id,
					],
					[
						'key'   => '_clasbpro_status',
						'value' => Bookings::STATUS_PAID,
					],
					[
						'key'     => '_clasbpro_class_date',
						'value'   => $today,
						'compare' => '>=',
						'type'    => 'DATE',
					],
				],
			]
		);
		$dates = [];
		foreach ( $query->posts as $booking_id ) {
			$date = (string) get_post_meta( (int) $booking_id, '_clasbpro_class_date', true );
			if ( '' !== $date ) {
				$dates[] = $date;
			}
		}
		return array_values( array_unique( $dates ) );
	}

	/**
	 * @return array<int,array{name:string,email:string,seats:int}>
	 */
	private static function bookings_for_session( int $class_id, string $date ): array {
		$query = new \WP_Query(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only; bounded meta keys on booking CPT.
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => '_clasbpro_class_id',
						'value' => $class_id,
					],
					[
						'key'   => '_clasbpro_class_date',
						'value' => $date,
					],
					[
						'key'   => '_clasbpro_status',
						'value' => Bookings::STATUS_PAID,
					],
				],
			]
		);

		$rows = [];
		foreach ( $query->posts as $booking_id ) {
			$rows[] = [
				'name'  => (string) get_post_meta( (int) $booking_id, '_clasbpro_customer_name', true ),
				'email' => (string) get_post_meta( (int) $booking_id, '_clasbpro_customer_email', true ),
				'seats' => (int) get_post_meta( (int) $booking_id, '_clasbpro_seats', true ),
			];
		}
		return $rows;
	}

	/**
	 * Calendar year for the reports chart (GET `clasbowi_year`, clamped).
	 */
	private static function reports_year(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$requested = isset( $_GET['clasbpro_year'] ) ? absint( (string) wp_unslash( $_GET['clasbpro_year'] ) ) : ( isset( $_GET['clasbowi_year'] ) ? absint( (string) wp_unslash( $_GET['clasbowi_year'] ) ) : 0 );
		$current   = (int) wp_date( 'Y' );
		if ( $requested < 2000 || $requested > 2100 ) {
			$requested = $current;
		}
		if ( $requested > $current + 1 ) {
			$requested = $current + 1;
		}
		return $requested;
	}

	/**
	 * Every calendar day in a year (Y-m-d), inclusive.
	 *
	 * @return array<int, string>
	 */
	private static function dates_in_calendar_year( int $year ): array {
		$tz  = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$out = [];
		$d   = new \DateTimeImmutable( sprintf( '%d-01-01', $year ), $tz );
		$end = new \DateTimeImmutable( sprintf( '%d-12-31', $year ), $tz );
		while ( $d <= $end ) {
			$out[] = $d->format( 'Y-m-d' );
			$d     = $d->modify( '+1 day' );
		}
		return $out;
	}

	private static function chart_line_color( int $index, int $total ): string {
		if ( $total < 1 ) {
			return '#0e7490';
		}
		$hue = (int) round( ( $index * 360 / $total ) % 360 );
		return sprintf( 'hsl(%d, 58%%, 40%%)', $hue );
	}

	/**
	 * Chart.js payload: one line per Class with paid bookings in the year; points for each day Jan–Dec.
	 *
	 * @return array<string, mixed>
	 */
	private static function yearly_bookings_chart_data( int $year ): array {
		if ( isset( self::$yearly_chart_cache[ $year ] ) ) {
			return self::$yearly_chart_cache[ $year ];
		}

		$start = sprintf( '%d-01-01', $year );
		$end   = sprintf( '%d-12-31', $year );
		$dates = self::dates_in_calendar_year( $year );

		$i18n = [
			'studentsBooked' => __( 'Students booked', 'class-bookings-with-stripe-pro' ),
			'dateAxis'       => __( 'Date', 'class-bookings-with-stripe-pro' ),
			'resetZoom'      => __( 'Reset zoom', 'class-bookings-with-stripe-pro' ),
		];

		$query = new \WP_Query(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only; bounded meta keys on booking CPT.
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => '_clasbpro_status',
						'value' => Bookings::STATUS_PAID,
					],
					[
						'key'     => '_clasbpro_class_date',
						'value'   => $start,
						'compare' => '>=',
						'type'    => 'DATE',
					],
					[
						'key'     => '_clasbpro_class_date',
						'value'   => $end,
						'compare' => '<=',
						'type'    => 'DATE',
					],
				],
			]
		);

		/** @var array<int, array<string, int>> $counts class_id => Y-m-d => seat sum */
		$counts = [];
		foreach ( $query->posts as $booking_id ) {
			$booking_id = (int) $booking_id;
			$class_id   = (int) get_post_meta( $booking_id, '_clasbpro_class_id', true );
			$class_date = (string) get_post_meta( $booking_id, '_clasbpro_class_date', true );
			$seats      = (int) get_post_meta( $booking_id, '_clasbpro_seats', true );
			if ( $class_id <= 0 || '' === $class_date ) {
				continue;
			}
			if ( ! isset( $counts[ $class_id ] ) ) {
				$counts[ $class_id ] = [];
			}
			if ( ! isset( $counts[ $class_id ][ $class_date ] ) ) {
				$counts[ $class_id ][ $class_date ] = 0;
			}
			$counts[ $class_id ][ $class_date ] += max( 1, $seats );
		}

		if ( empty( $counts ) ) {
			$payload = [
				'year'     => $year,
				'hasData'  => false,
				'xMin'     => $start,
				'xMax'     => $end,
				'datasets' => [],
				'i18n'     => $i18n,
			];
			self::$yearly_chart_cache[ $year ] = $payload;
			return $payload;
		}

		$class_ids = array_keys( $counts );
		usort(
			$class_ids,
			static function ( int $a, int $b ): int {
				return strcasecmp( get_the_title( $a ), get_the_title( $b ) );
			}
		);

		$total    = count( $class_ids );
		$datasets = [];
		$i        = 0;
		foreach ( $class_ids as $class_id ) {
			$title = get_the_title( $class_id );
			if ( '' === $title ) {
				$title = sprintf(
					/* translators: %d: Class post ID */
					__( 'Class #%d', 'class-bookings-with-stripe-pro' ),
					$class_id
				);
			}
			$points = [];
			// Only days with bookings: the line joins real points instead of dropping to 0 between class days.
			foreach ( $dates as $d ) {
				$seats_on_day = (int) ( $counts[ $class_id ][ $d ] ?? 0 );
				if ( $seats_on_day > 0 ) {
					$points[] = [
						'x' => $d,
						'y' => $seats_on_day,
					];
				}
			}
			$datasets[] = [
				'label'       => $title,
				'data'        => $points,
				'borderColor' => self::chart_line_color( $i, $total ),
			];
			++$i;
		}

		$payload = [
			'year'     => $year,
			'hasData'  => true,
			'xMin'     => $start,
			'xMax'     => $end,
			'datasets' => $datasets,
			'i18n'     => $i18n,
		];
		self::$yearly_chart_cache[ $year ] = $payload;
		return $payload;
	}
	/**
	 * Chart payload: one stepped line per customer with an active coupon (paid pack purchase, uses left, not expired).
	 * Y = remaining uses (sum across that customer's active purchases); a use drops the line on the day it was booked.
	 *
	 * @return array<string, mixed>
	 */
	private static function coupon_uses_chart_data(): array {
		$today = wp_date( 'Y-m-d' );
		$now   = time();
		$i18n  = [
			'usesRemaining' => __( 'Coupon uses remaining', 'class-bookings-with-stripe-pro' ),
			'dateAxis'      => __( 'Date', 'class-bookings-with-stripe-pro' ),
			'all'           => __( 'All', 'class-bookings-with-stripe-pro' ),
			'none'          => __( 'None', 'class-bookings-with-stripe-pro' ),
			'only'          => __( 'only', 'class-bookings-with-stripe-pro' ),
			'left'          => __( 'uses left', 'class-bookings-with-stripe-pro' ),
			'customers'     => __( 'Customers', 'class-bookings-with-stripe-pro' ),
		];

		$purchase_ids = get_posts(
			[
				'post_type'      => CPT::PACK_PURCHASE_PT,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only.
				'meta_query'     => [
					[
						'key'   => '_clasbpro_status',
						'value' => Packs::STATUS_PAID,
					],
				],
			]
		);

		/** @var array<string, array{name: string, remaining: int, events: list<array{0: string, 1: int, 2: int, 3: string}>}> $customers */
		$customers = [];
		foreach ( $purchase_ids as $purchase_id ) {
			$purchase_id = (int) $purchase_id;
			$total       = Packs::get_purchase_uses_total( $purchase_id );
			$consumed    = Packs::count_consumed_uses( $purchase_id );
			$expires_at  = (int) get_post_meta( $purchase_id, '_clasbpro_pack_expires_at', true );
			if ( $total - $consumed <= 0 || ( $expires_at > 0 && $expires_at <= $now ) ) {
				continue;
			}

			$email = strtolower( trim( (string) get_post_meta( $purchase_id, '_clasbpro_customer_email', true ) ) );
			$name  = trim( (string) get_post_meta( $purchase_id, '_clasbpro_customer_name', true ) );
			$key   = '' !== $email ? $email : 'purchase-' . $purchase_id;
			if ( ! isset( $customers[ $key ] ) ) {
				$customers[ $key ] = [
					'name'      => '' !== $name ? $name : ( '' !== $email ? $email : $key ),
					'remaining' => 0,
					'events'    => [],
				];
			}
			$customers[ $key ]['remaining'] += $total - $consumed;

			$created = (string) get_post_meta( $purchase_id, '_clasbpro_created_gmt', true );
			if ( '' === $created ) {
				$created = (string) get_post_field( 'post_date_gmt', $purchase_id );
			}
			$bought = $created ? wp_date( 'Y-m-d', strtotime( $created . ' UTC' ) ) : $today;
			// Order 0 = purchase (+uses), 1 = use (-1) so a same-day buy-and-use never dips below the real balance.
			$customers[ $key ]['events'][] = [ $bought, 0, $total, get_the_title( (int) get_post_meta( $purchase_id, '_clasbpro_pack_id', true ) ) ];

			$promo_id = (string) get_post_meta( $purchase_id, '_clasbpro_stripe_promo_id', true );
			if ( '' === $promo_id ) {
				continue;
			}
			$booking_ids = get_posts(
				[
					'post_type'      => CPT::BOOKING_PT,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only.
					'meta_query'     => [
						'relation' => 'AND',
						[
							'key'   => '_clasbpro_pack_promo_id',
							'value' => $promo_id,
						],
						[
							'key'     => '_clasbpro_status',
							'value'   => [ Bookings::STATUS_PAID, Bookings::STATUS_REFUNDED ],
							'compare' => 'IN',
						],
					],
				]
			);
			foreach ( $booking_ids as $booking_id ) {
				$booking_id = (int) $booking_id;
				$made       = (string) get_post_meta( $booking_id, '_clasbpro_created_gmt', true );
				if ( '' === $made ) {
					$made = (string) get_post_field( 'post_date_gmt', $booking_id );
				}
				$used_on  = $made ? wp_date( 'Y-m-d', strtotime( $made . ' UTC' ) ) : $today;
				$class_id = (int) get_post_meta( $booking_id, '_clasbpro_class_id', true );
				$class_on = (string) get_post_meta( $booking_id, '_clasbpro_class_date', true );
				$detail   = trim( get_the_title( $class_id ) . ( '' !== $class_on ? ' · ' . $class_on : '' ), ' ·' );
				$customers[ $key ]['events'][] = [ $used_on, 1, -1, $detail ];
			}
		}

		if ( empty( $customers ) ) {
			return [
				'hasData'  => false,
				'datasets' => [],
				'i18n'     => $i18n,
			];
		}

		uasort(
			$customers,
			static function ( array $a, array $b ): int {
				// Fewest uses left first; ties alphabetical.
				return [ $a['remaining'], strtolower( $a['name'] ) ] <=> [ $b['remaining'], strtolower( $b['name'] ) ];
			}
		);

		$total_c  = count( $customers );
		$datasets = [];
		$index    = 0;
		$x_min    = $today;
		$y_max    = 0;
		foreach ( $customers as $customer ) {
			usort(
				$customer['events'],
				static function ( array $a, array $b ): int {
					return [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ];
				}
			);
			$level  = 0;
			$points = [];
			foreach ( $customer['events'] as $event ) {
				$level   += $event[2];
				$points[] = [
					'x'      => $event[0],
					'y'      => max( 0, $level ),
					'detail' => $event[3],
					'kind'   => 0 === $event[1] ? 'purchase' : 'use',
				];
				$y_max    = max( $y_max, $level );
				if ( $event[0] < $x_min ) {
					$x_min = $event[0];
				}
			}
			$last = end( $points );
			if ( $last && $last['x'] < $today ) {
				$points[] = [
					'x'      => $today,
					'y'      => $last['y'],
					'detail' => '',
					'kind'   => 'today',
				];
			}
			$datasets[] = [
				'label'       => $customer['name'],
				'remaining'   => $customer['remaining'],
				'data'        => $points,
				'borderColor' => self::chart_line_color( $index, $total_c ),
			];
			++$index;
		}

		return [
			'hasData'  => true,
			'xMin'     => $x_min,
			'xMax'     => $today,
			'yMax'     => $y_max,
			'datasets' => $datasets,
			'i18n'     => $i18n,
		];
	}

	private static function render_coupons_view(): void {
		$chart = self::coupon_uses_chart_data();
		?>
		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-coupons-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-coupons-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Remaining coupon uses by customer', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'One line per customer with an active coupon (paid, uses left, not expired). Each line steps down on the day a use was booked. Use the list to show or hide customers. Hold Ctrl and scroll (or pinch) to zoom the dates; click-drag to pan. Double-click the chart to reset zoom.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $chart['hasData'] ) ) : ?>
				<div class="clasbpro-reports-empty">
					<p><?php esc_html_e( 'No customers have an active coupon with uses remaining.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
			<?php else : ?>
				<div class="clasbpro-reports-coupons-layout">
					<div class="clasbpro-reports-chartjs" role="img" aria-label="<?php esc_attr_e( 'Remaining coupon uses over time, one line per customer', 'class-bookings-with-stripe-pro' ); ?>">
						<canvas id="clasbpro-reports-coupons-chart"></canvas>
					</div>
					<aside class="clasbpro-reports-coupon-toggles" id="clasbpro-reports-coupon-toggles" aria-label="<?php esc_attr_e( 'Show or hide customers', 'class-bookings-with-stripe-pro' ); ?>"></aside>
				</div>
				<p class="clasbpro-reports-actions">
					<button type="button" class="button button-secondary clasbpro-reports-btn" id="clasbpro-reports-coupons-reset"><?php esc_html_e( 'Reset zoom', 'class-bookings-with-stripe-pro' ); ?></button>
				</p>
			<?php endif; ?>
		</section>
		<?php
		self::render_pack_liability_panel();
	}

	/**
	 * Income to credit for a paid booking, in minor units.
	 *
	 * A card booking counts what was charged. A coupon-pack booking is charged £0, so it counts the pack's
	 * price ÷ its uses (the money was taken when the pack was bought).
	 */
	private static function booking_income_pence( int $booking_id, int $amount ): int {
		static $purchase_value = [];
		if ( $amount > 0 ) {
			return $amount;
		}
		$purchase_id = (int) get_post_meta( $booking_id, '_clasbpro_coupon_purchase_id', true );
		if ( $purchase_id <= 0 ) {
			$promo_id = (string) get_post_meta( $booking_id, '_clasbpro_pack_promo_id', true );
			if ( '' !== $promo_id ) {
				$found       = get_posts(
					[
						'post_type'      => CPT::PACK_PURCHASE_PT,
						'post_status'    => 'any',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin reports only.
						'meta_key'       => '_clasbpro_stripe_promo_id',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin reports only.
						'meta_value'     => $promo_id,
					]
				);
				$purchase_id = $found ? (int) $found[0] : 0;
			}
		}
		if ( $purchase_id <= 0 ) {
			return 0;
		}
		if ( ! isset( $purchase_value[ $purchase_id ] ) ) {
			$uses                           = Packs::get_purchase_uses_total( $purchase_id );
			$pack_paid                      = (int) get_post_meta( $purchase_id, '_clasbpro_amount_total', true );
			$purchase_value[ $purchase_id ] = $uses > 0 ? (int) round( $pack_paid / $uses ) : 0;
		}
		return $purchase_value[ $purchase_id ];
	}

	/**
	 * Coach wage rates (major units): wage per class date = min( students x per_student, cap ).
	 *
	 * @return array{per_student: float, cap: float}
	 */
	private static function profit_rates(): array {
		$opt = get_option( self::PROFIT_RATES_OPTION, [] );
		$opt = is_array( $opt ) ? $opt : [];
		return [
			'per_student' => isset( $opt['per_student'] ) ? max( 0.0, (float) $opt['per_student'] ) : 15.0,
			'cap'         => isset( $opt['cap'] ) ? max( 0.0, (float) $opt['cap'] ) : 40.0,
		];
	}

	public static function handle_save_profit_rates(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'class-bookings-with-stripe-pro' ), 403 );
		}
		check_admin_referer( self::PROFIT_RATES_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$per = isset( $_POST['per_student'] ) ? max( 0.0, (float) wp_unslash( $_POST['per_student'] ) ) : 15.0;
		$cap = isset( $_POST['cap'] ) ? max( 0.0, (float) wp_unslash( $_POST['cap'] ) ) : 40.0;
		$year = isset( $_POST['clasbpro_year'] ) ? absint( wp_unslash( $_POST['clasbpro_year'] ) ) : 0;
		// phpcs:enable
		update_option(
			self::PROFIT_RATES_OPTION,
			[
				'per_student' => round( $per, 2 ),
				'cap'         => round( $cap, 2 ),
			],
			false
		);
		$extra = [ 'rates_saved' => 1 ];
		if ( $year >= 2000 ) {
			$extra['clasbpro_year'] = $year;
		}
		wp_safe_redirect( self::reports_url( self::VIEW_PROFIT, $extra ) );
		exit;
	}

	/**
	 * Per-class-date income, coach wages and profit for one calendar year.
	 *
	 * Revenue: paid booking amount; a pack-redeemed booking (£0 charge) counts at pack price / pack uses.
	 * Students: seats on paid bookings (no check-in data exists). Appointment (1:1) classes are excluded.
	 * Wage per class date: min( students x per_student, cap ). One coach per class (first in acf_coaches).
	 *
	 * @return array{chart: array<string, mixed>, coaches: list<array<string, mixed>>, hasData: bool, rates: array<string, float>}
	 */
	private static function profit_report( int $year ): array {
		static $cache = [];
		if ( isset( $cache[ $year ] ) ) {
			return $cache[ $year ];
		}

		$rates      = self::profit_rates();
		$per_pence  = (int) round( $rates['per_student'] * 100 );
		$cap_pence  = (int) round( $rates['cap'] * 100 );
		$start      = sprintf( '%d-01-01', $year );
		$end        = sprintf( '%d-12-31', $year );

		$booking_ids = get_posts(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only.
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => '_clasbpro_status',
						'value' => Bookings::STATUS_PAID,
					],
					[
						'key'     => '_clasbpro_class_date',
						'value'   => [ $start, $end ],
						'compare' => 'BETWEEN',
						'type'    => 'DATE',
					],
				],
			]
		);

		$class_info = [];
		$sessions   = [];

		$class_lookup = static function ( int $class_id ) use ( &$class_info ): array {
			if ( ! isset( $class_info[ $class_id ] ) ) {
				$is_group = ! function_exists( 'get_field' ) || 'appointments' !== (string) get_field( 'schedule_type', $class_id );
				$coach_id = 0;
				if ( function_exists( 'get_field' ) ) {
					$raw      = (array) get_field( 'acf_coaches', $class_id );
					$first    = reset( $raw );
					$coach_id = is_object( $first ) ? (int) $first->ID : (int) $first;
				}
				$title = get_the_title( $class_id );
				$class_info[ $class_id ] = [
					'group'      => $is_group && '' !== $title,
					'title'      => '' !== $title ? $title : sprintf( '#%d', $class_id ),
					'coach_id'   => $coach_id,
					'coach_name' => $coach_id > 0 && '' !== get_the_title( $coach_id )
						? get_the_title( $coach_id )
						: __( 'Unassigned', 'class-bookings-with-stripe-pro' ),
				];
			}
			return $class_info[ $class_id ];
		};

		foreach ( $booking_ids as $booking_id ) {
			$booking_id = (int) $booking_id;
			if ( 'custom_payment' === (string) get_post_meta( $booking_id, '_clasbpro_type', true ) ) {
				continue;
			}
			$class_id = (int) get_post_meta( $booking_id, '_clasbpro_class_id', true );
			$date     = (string) get_post_meta( $booking_id, '_clasbpro_class_date', true );
			if ( $class_id <= 0 || '' === $date ) {
				continue;
			}
			$info = $class_lookup( $class_id );
			if ( ! $info['group'] ) {
				continue;
			}

			$seats     = max( 1, (int) get_post_meta( $booking_id, '_clasbpro_seats', true ) );
			$paid      = (int) get_post_meta( $booking_id, '_clasbpro_amount_total', true );
			$revenue   = self::booking_income_pence( $booking_id, $paid );
			$is_coupon = '' !== (string) get_post_meta( $booking_id, '_clasbpro_pack_promo_id', true )
				|| (int) get_post_meta( $booking_id, '_clasbpro_coupon_purchase_id', true ) > 0;

			$key = $class_id . '|' . $date;
			if ( ! isset( $sessions[ $key ] ) ) {
				$sessions[ $key ] = [
					'class_id'   => $class_id,
					'class'      => $info['title'],
					'date'       => $date,
					'coach_id'   => $info['coach_id'],
					'coach_name' => $info['coach_name'],
					'seats'      => 0,
					'revenue'    => 0,
					'bookings'   => [],
				];
			}
			$sessions[ $key ]['seats']      += $seats;
			$sessions[ $key ]['revenue']    += $revenue;
			$sessions[ $key ]['bookings'][] = [
				'name'    => trim( (string) get_post_meta( $booking_id, '_clasbpro_customer_name', true ) ),
				'email'   => (string) get_post_meta( $booking_id, '_clasbpro_customer_email', true ),
				'seats'   => $seats,
				'paid'    => $paid,
				'counted' => $revenue,
				'coupon'  => $is_coupon,
				'url'     => (string) get_edit_post_link( $booking_id, 'raw' ),
			];
		}

		$by_class = [];
		$by_coach = [];
		foreach ( $sessions as $row ) {
			$wage            = min( $row['seats'] * $per_pence, $cap_pence );
			$row['wage']     = $wage;
			$row['profit']   = $row['revenue'] - $wage;

			$cid = $row['class_id'];
			if ( ! isset( $by_class[ $cid ] ) ) {
				$by_class[ $cid ] = [
					'label'  => $row['class'],
					'total'  => 0,
					'points' => [],
				];
			}
			$by_class[ $cid ]['total']   += $row['profit'];
			$by_class[ $cid ]['points'][] = $row;

			$coach = $row['coach_id'];
			if ( ! isset( $by_coach[ $coach ] ) ) {
				$by_coach[ $coach ] = [
					'name'     => $row['coach_name'],
					'sessions' => [],
					'seats'    => 0,
					'revenue'  => 0,
					'wage'     => 0,
					'profit'   => 0,
				];
			}
			$by_coach[ $coach ]['sessions'][] = $row;
			$by_coach[ $coach ]['seats']     += $row['seats'];
			$by_coach[ $coach ]['revenue']   += $row['revenue'];
			$by_coach[ $coach ]['wage']      += $wage;
			$by_coach[ $coach ]['profit']    += $row['profit'];
		}

		uasort(
			$by_class,
			static function ( array $a, array $b ): int {
				return $b['total'] <=> $a['total'];
			}
		);
		uasort(
			$by_coach,
			static function ( array $a, array $b ): int {
				return $b['profit'] <=> $a['profit'];
			}
		);

		$datasets = [];
		$index    = 0;
		$total_c  = count( $by_class );
		$y_min    = 0.0;
		$y_max    = 0.0;
		$x_min    = $end;
		foreach ( $by_class as $class ) {
			usort(
				$class['points'],
				static function ( array $a, array $b ): int {
					return strcmp( $a['date'], $b['date'] );
				}
			);
			$points = [];
			foreach ( $class['points'] as $pt ) {
				$points[] = [
					'x'       => $pt['date'],
					'revenue' => $pt['revenue'] / 100,
					'wage'    => $pt['wage'] / 100,
					'profit'  => $pt['profit'] / 100,
					'seats'   => $pt['seats'],
				];
				$y_max = max( $y_max, $pt['revenue'] / 100 );
				$y_min = min( $y_min, $pt['profit'] / 100 );
			}
			$datasets[] = [
				'label'       => $class['label'],
				'totalLabel'  => Helpers::format_stripe_amount( (int) $class['total'] ),
				'data'        => $points,
				'borderColor' => self::chart_line_color( $index, $total_c ),
			];
			++$index;
		}

		$report = [
			'hasData' => ! empty( $by_class ),
			'rates'   => $rates,
			'coaches' => array_values( $by_coach ),
			'chart'   => [
				'hasData'  => ! empty( $by_class ),
				'year'     => $year,
				'xMin'     => $start,
				'xMax'     => $end,
				'yMin'     => floor( $y_min ),
				'yMax'     => max( 15.0, ceil( $y_max * 1.1 ) ),
				'datasets' => $datasets,
				'i18n'     => [
					'pounds'    => __( 'Pounds (£) per class date', 'class-bookings-with-stripe-pro' ),
					'dateAxis'  => __( 'Date', 'class-bookings-with-stripe-pro' ),
					'customers' => __( 'Classes', 'class-bookings-with-stripe-pro' ),
					'all'       => __( 'All', 'class-bookings-with-stripe-pro' ),
					'none'      => __( 'None', 'class-bookings-with-stripe-pro' ),
					'only'      => __( 'only', 'class-bookings-with-stripe-pro' ),
					'students'  => __( 'Students', 'class-bookings-with-stripe-pro' ),
					'revenue'   => __( 'Revenue', 'class-bookings-with-stripe-pro' ),
					'wage'      => __( 'Coach wage', 'class-bookings-with-stripe-pro' ),
					'profit'    => __( 'Profit', 'class-bookings-with-stripe-pro' ),
				],
			],
		];
		$cache[ $year ] = $report;
		return $report;
	}

	private static function render_profit_view(): void {
		$year        = self::reports_year();
		$report      = self::profit_report( $year );
		$rates       = $report['rates'];
		$current     = (int) wp_date( 'Y' );
		$year_min    = max( 2018, $current - 12 );
		$year_max    = $current + 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
		$rates_saved = isset( $_GET['rates_saved'] );
		$money       = static function ( int $pence ): string {
			return Helpers::format_stripe_amount( $pence );
		};
		?>
		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-profit-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-profit-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Class income by date', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'One line per class; each point is one class date. Coupon-pack bookings count at pack price ÷ uses. Students are paid seats (no check-in data). Group classes only. Hold Ctrl and scroll (or pinch) to zoom the dates; click-drag to pan; double-click to reset.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
				<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
					<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
					<input type="hidden" name="page" value="clasbpro-reports" />
					<input type="hidden" name="view" value="profit" />
					<label class="clasbpro-reports-year-form__label" for="clasbpro-profit-year"><?php esc_html_e( 'Year', 'class-bookings-with-stripe-pro' ); ?></label>
					<select class="clasbpro-reports-year-form__select" id="clasbpro-profit-year" name="clasbpro_year" onchange="this.form.submit()">
						<?php for ( $y = $year_min; $y <= $year_max; $y++ ) : ?>
							<option value="<?php echo esc_attr( (string) $y ); ?>"<?php selected( $year, $y ); ?>><?php echo esc_html( (string) $y ); ?></option>
						<?php endfor; ?>
					</select>
				</form>
			</div>

			<?php if ( $rates_saved ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'Coach wage rates saved.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php endif; ?>

			<details class="clasbpro-profit-rates">
				<summary><?php esc_html_e( 'Coach wage rules', 'class-bookings-with-stripe-pro' ); ?>
					<span class="clasbpro-profit-rates__now">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: per-student pay, 2: cap */
								__( '%1$s per student, max %2$s per class', 'class-bookings-with-stripe-pro' ),
								Helpers::format_price( $rates['per_student'] ),
								Helpers::format_price( $rates['cap'] )
							)
						);
						?>
					</span>
				</summary>
				<form class="clasbpro-profit-rates__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::PROFIT_RATES_ACTION ); ?>" />
					<input type="hidden" name="clasbpro_year" value="<?php echo esc_attr( (string) $year ); ?>" />
					<?php wp_nonce_field( self::PROFIT_RATES_ACTION ); ?>
					<label>
						<span><?php esc_html_e( 'Pay per student (£)', 'class-bookings-with-stripe-pro' ); ?></span>
						<input type="number" step="0.01" min="0" name="per_student" value="<?php echo esc_attr( (string) $rates['per_student'] ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( 'Maximum per class (£)', 'class-bookings-with-stripe-pro' ); ?></span>
						<input type="number" step="0.01" min="0" name="cap" value="<?php echo esc_attr( (string) $rates['cap'] ); ?>" />
					</label>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save rates', 'class-bookings-with-stripe-pro' ); ?></button>
					<p class="description"><?php esc_html_e( 'Wage per class date = students × pay per student, capped at the maximum. Applies to every date, past and future.', 'class-bookings-with-stripe-pro' ); ?></p>
				</form>
			</details>

			<?php if ( empty( $report['hasData'] ) ) : ?>
				<div class="clasbpro-reports-empty">
					<p>
						<?php
						printf(
							/* translators: %d: calendar year */
							esc_html__( 'No paid group-class bookings with class dates in %d.', 'class-bookings-with-stripe-pro' ),
							(int) $year
						);
						?>
					</p>
				</div>
			<?php else : ?>
				<p class="clasbpro-profit-toggle">
					<label>
						<input type="checkbox" id="clasbpro-profit-wages" checked />
						<?php esc_html_e( 'Subtract coach wages (show profit; untick for revenue)', 'class-bookings-with-stripe-pro' ); ?>
					</label>
				</p>
				<div class="clasbpro-reports-coupons-layout">
					<div class="clasbpro-reports-chartjs" role="img" aria-label="<?php esc_attr_e( 'Income or profit per class date, one line per class', 'class-bookings-with-stripe-pro' ); ?>">
						<canvas id="clasbpro-reports-profit-chart"></canvas>
					</div>
					<aside class="clasbpro-reports-coupon-toggles" id="clasbpro-reports-profit-toggles" aria-label="<?php esc_attr_e( 'Show or hide classes', 'class-bookings-with-stripe-pro' ); ?>"></aside>
				</div>
				<p class="clasbpro-reports-actions">
					<button type="button" class="button button-secondary clasbpro-reports-btn" id="clasbpro-reports-profit-reset"><?php esc_html_e( 'Reset zoom', 'class-bookings-with-stripe-pro' ); ?></button>
				</p>
			<?php endif; ?>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-coaches-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-coaches-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Coach earnings', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Click a coach to see every class date: students, income, wage and profit. Always shows wages, whatever the chart toggle says.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $report['coaches'] ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No data for this year.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-profit-coaches">
					<div class="clasbpro-profit-row clasbpro-profit-row--head" aria-hidden="true">
						<span><?php esc_html_e( 'Coach', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php esc_html_e( 'Classes', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php esc_html_e( 'Students', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php esc_html_e( 'Income', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php esc_html_e( 'Wages', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php esc_html_e( 'Profit', 'class-bookings-with-stripe-pro' ); ?></span>
					</div>
					<?php
					$tot = [ 'n' => 0, 'seats' => 0, 'revenue' => 0, 'wage' => 0, 'profit' => 0 ];
					foreach ( $report['coaches'] as $coach ) :
						$tot['n']      += count( $coach['sessions'] );
						$tot['seats']  += $coach['seats'];
						$tot['revenue'] += $coach['revenue'];
						$tot['wage']   += $coach['wage'];
						$tot['profit'] += $coach['profit'];
						$sessions = $coach['sessions'];
						usort(
							$sessions,
							static function ( array $a, array $b ): int {
								return strcmp( $b['date'], $a['date'] );
							}
						);
						?>
						<details class="clasbpro-profit-coach">
							<summary class="clasbpro-profit-row">
								<span class="clasbpro-profit-row__name"><?php echo esc_html( $coach['name'] ); ?></span>
								<span><?php echo esc_html( (string) count( $coach['sessions'] ) ); ?></span>
								<span><?php echo esc_html( (string) $coach['seats'] ); ?></span>
								<span><?php echo esc_html( $money( (int) $coach['revenue'] ) ); ?></span>
								<span><?php echo esc_html( $money( (int) $coach['wage'] ) ); ?></span>
								<span class="clasbpro-profit-row__profit"><?php echo esc_html( $money( (int) $coach['profit'] ) ); ?></span>
							</summary>
							<div class="clasbpro-reports-table-scroll">
								<table class="widefat striped clasbpro-reports-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Date', 'class-bookings-with-stripe-pro' ); ?></th>
											<th><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></th>
											<th><?php esc_html_e( 'Students (seats)', 'class-bookings-with-stripe-pro' ); ?></th>
											<th><?php esc_html_e( 'Income', 'class-bookings-with-stripe-pro' ); ?></th>
											<th><?php esc_html_e( 'Wage', 'class-bookings-with-stripe-pro' ); ?></th>
											<th><?php esc_html_e( 'Profit', 'class-bookings-with-stripe-pro' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $sessions as $row ) : ?>
											<tr class="clasbpro-profit-session" tabindex="0" role="button" aria-expanded="false" title="<?php esc_attr_e( 'Show customers', 'class-bookings-with-stripe-pro' ); ?>">
												<td><span class="clasbpro-profit-session__caret" aria-hidden="true">▸</span> <?php echo esc_html( Helpers::format_date( $row['date'] ) ); ?></td>
												<td><?php echo esc_html( $row['class'] ); ?></td>
												<td><?php echo esc_html( (string) $row['seats'] ); ?></td>
												<td><?php echo esc_html( $money( (int) $row['revenue'] ) ); ?></td>
												<td><?php echo esc_html( $money( (int) $row['wage'] ) ); ?></td>
												<td><?php echo esc_html( $money( (int) $row['profit'] ) ); ?></td>
											</tr>
											<tr class="clasbpro-profit-detail" hidden>
												<td colspan="6">
													<table class="clasbpro-profit-customers">
														<thead>
															<tr>
																<th><?php esc_html_e( 'Customer', 'class-bookings-with-stripe-pro' ); ?></th>
																<th><?php esc_html_e( 'Seats', 'class-bookings-with-stripe-pro' ); ?></th>
																<th><?php esc_html_e( 'Paid', 'class-bookings-with-stripe-pro' ); ?></th>
																<th><?php esc_html_e( 'Payment', 'class-bookings-with-stripe-pro' ); ?></th>
																<th><?php esc_html_e( 'Counted as income', 'class-bookings-with-stripe-pro' ); ?></th>
															</tr>
														</thead>
														<tbody>
															<?php foreach ( $row['bookings'] as $b ) : ?>
																<tr>
																	<td>
																		<?php
																		$who = '' !== $b['name'] ? $b['name'] : $b['email'];
																		if ( '' !== $b['url'] ) {
																			printf( '<a href="%s">%s</a>', esc_url( $b['url'] ), esc_html( $who ) );
																		} else {
																			echo esc_html( $who );
																		}
																		if ( '' !== $b['name'] && '' !== $b['email'] ) {
																			echo ' <span class="clasbpro-profit-customers__email">' . esc_html( $b['email'] ) . '</span>';
																		}
																		?>
																	</td>
																	<td><?php echo esc_html( (string) $b['seats'] ); ?></td>
																	<td><?php echo esc_html( $money( (int) $b['paid'] ) ); ?></td>
																	<td>
																		<span class="clasbpro-profit-pill<?php echo $b['coupon'] ? ' clasbpro-profit-pill--coupon' : ''; ?>">
																			<?php echo $b['coupon'] ? esc_html__( 'Coupon', 'class-bookings-with-stripe-pro' ) : esc_html__( 'Card', 'class-bookings-with-stripe-pro' ); ?>
																		</span>
																	</td>
																	<td><?php echo esc_html( $money( (int) $b['counted'] ) ); ?></td>
																</tr>
															<?php endforeach; ?>
														</tbody>
													</table>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</details>
					<?php endforeach; ?>
					<div class="clasbpro-profit-row clasbpro-profit-row--total">
						<span><?php esc_html_e( 'Total', 'class-bookings-with-stripe-pro' ); ?></span>
						<span><?php echo esc_html( (string) $tot['n'] ); ?></span>
						<span><?php echo esc_html( (string) $tot['seats'] ); ?></span>
						<span><?php echo esc_html( $money( $tot['revenue'] ) ); ?></span>
						<span><?php echo esc_html( $money( $tot['wage'] ) ); ?></span>
						<span class="clasbpro-profit-row__profit"><?php echo esc_html( $money( $tot['profit'] ) ); ?></span>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Every paid pack purchase with its remaining uses and value, in minor units.
	 * Unit value = pack price / pack uses (the same figure the class and profit reports credit per use).
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function pack_purchases(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$now = time();
		$ids = get_posts(
			[
				'post_type'      => CPT::PACK_PURCHASE_PT,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only.
				'meta_query'     => [
					[
						'key'   => '_clasbpro_status',
						'value' => Packs::STATUS_PAID,
					],
				],
			]
		);
		$out = [];
		foreach ( $ids as $purchase_id ) {
			$purchase_id = (int) $purchase_id;
			$total       = Packs::get_purchase_uses_total( $purchase_id );
			if ( $total <= 0 ) {
				continue;
			}
			$used    = min( $total, Packs::count_consumed_uses( $purchase_id ) );
			$left    = $total - $used;
			$price   = (int) get_post_meta( $purchase_id, '_clasbpro_amount_total', true );
			$unit    = (int) round( $price / $total );
			$expires = (int) get_post_meta( $purchase_id, '_clasbpro_pack_expires_at', true );
			$created = (string) get_post_meta( $purchase_id, '_clasbpro_created_gmt', true );
			if ( '' === $created ) {
				$created = (string) get_post_field( 'post_date_gmt', $purchase_id );
			}
			$email = strtolower( trim( (string) get_post_meta( $purchase_id, '_clasbpro_customer_email', true ) ) );
			$name  = trim( (string) get_post_meta( $purchase_id, '_clasbpro_customer_name', true ) );
			$out[] = [
				'id'         => $purchase_id,
				'email'      => $email,
				'name'       => '' !== $name ? $name : $email,
				'pack'       => get_the_title( (int) get_post_meta( $purchase_id, '_clasbpro_pack_id', true ) ),
				'bought'     => $created ? wp_date( 'Y-m-d', (int) strtotime( $created . ' UTC' ) ) : '',
				'total'      => $total,
				'used'       => $used,
				'left'       => $left,
				'price'      => $price,
				'unit'       => $unit,
				'value_left' => $left * $unit,
				'expires'    => $expires,
				'expired'    => $expires > 0 && $expires <= $now,
				'active'     => $left > 0 && ! ( $expires > 0 && $expires <= $now ),
			];
		}
		$cache = $out;
		return $out;
	}

	/**
	 * Unused coupon uses per customer email, across their active packs.
	 *
	 * @return array<string, int>
	 */
	private static function active_pack_uses_by_email(): array {
		$by = [];
		foreach ( self::pack_purchases() as $pp ) {
			if ( $pp['active'] && '' !== $pp['email'] ) {
				$by[ $pp['email'] ] = ( $by[ $pp['email'] ] ?? 0 ) + $pp['left'];
			}
		}
		return $by;
	}

	private static function render_pack_liability_panel(): void {
		$packs   = self::pack_purchases();
		$money   = static function ( int $pence ): string {
			return Helpers::format_stripe_amount( $pence );
		};
		$soon_ts = time() + 30 * DAY_IN_SECONDS;

		$owed = 0;
		$uses = 0;
		$exp_n = 0;
		$exp_v = 0;
		$brk_n = 0;
		$brk_v = 0;
		$brk_uses = 0;
		$exp_total_uses = 0;
		$active = [];
		foreach ( $packs as $pp ) {
			if ( $pp['active'] ) {
				$owed += $pp['value_left'];
				$uses += $pp['left'];
				$active[] = $pp;
				if ( $pp['expires'] > 0 && $pp['expires'] <= $soon_ts ) {
					++$exp_n;
					$exp_v += $pp['value_left'];
				}
			} elseif ( $pp['expired'] ) {
				$exp_total_uses += $pp['total'];
				if ( $pp['left'] > 0 ) {
					++$brk_n;
					$brk_v    += $pp['value_left'];
					$brk_uses += $pp['left'];
				}
			}
		}
		usort(
			$active,
			static function ( array $a, array $b ): int {
				$ae = $a['expires'] > 0 ? $a['expires'] : PHP_INT_MAX;
				$be = $b['expires'] > 0 ? $b['expires'] : PHP_INT_MAX;
				return $ae <=> $be ?: $b['value_left'] <=> $a['value_left'];
			}
		);
		$breakage_pct = $exp_total_uses > 0 ? round( 100 * $brk_uses / $exp_total_uses, 1 ) : 0.0;
		?>
		<section class="clasbpro-reports-kpis" aria-label="<?php esc_attr_e( 'Pack liability summary', 'class-bookings-with-stripe-pro' ); ?>">
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Owed in classes', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( $money( $owed ) ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Unused uses outstanding', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $uses ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Expiring in 30 days', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( sprintf( '%d (%s)', $exp_n, $money( $exp_v ) ) ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Breakage (expired unused)', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( sprintf( '%s · %s%%', $money( $brk_v ), $breakage_pct ) ); ?></span>
			</div>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-liability-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-liability-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Pack liability and expiry', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Money already taken for classes not yet delivered: unused uses × pack price ÷ pack uses. Soonest-expiring first. Breakage is the value of uses left unused on packs that have expired (the percentage is of all uses on expired packs) — it has become revenue you kept.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $active ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No active packs with uses remaining.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-reports-table-scroll">
					<table class="widefat striped clasbpro-reports-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Pack', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Bought', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Uses left', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Value left', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Expires', 'class-bookings-with-stripe-pro' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $active as $pp ) : ?>
								<?php
								$days = $pp['expires'] > 0 ? (int) ceil( ( $pp['expires'] - time() ) / DAY_IN_SECONDS ) : null;
								$soon = null !== $days && $days <= 30;
								?>
								<tr<?php echo $soon ? ' class="clasbpro-pack-soon"' : ''; ?>>
									<td><?php echo esc_html( $pp['name'] ); ?></td>
									<td><?php echo esc_html( $pp['pack'] ); ?></td>
									<td><?php echo esc_html( '' !== $pp['bought'] ? Helpers::format_date( $pp['bought'] ) : '—' ); ?></td>
									<td><?php echo esc_html( sprintf( '%d of %d', $pp['left'], $pp['total'] ) ); ?></td>
									<td><?php echo esc_html( $money( (int) $pp['value_left'] ) ); ?></td>
									<td>
										<?php
										if ( null === $days ) {
											esc_html_e( 'No expiry', 'class-bookings-with-stripe-pro' );
										} else {
											echo esc_html( Helpers::format_date( wp_date( 'Y-m-d', $pp['expires'] ) ) . ' · ' . sprintf( /* translators: %d: days */ _n( '%d day', '%d days', max( 0, $days ), 'class-bookings-with-stripe-pro' ), max( 0, $days ) ) );
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Per-customer booking history for retention: from paid bookings only.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function retention_customers(): array {
		$today = wp_date( 'Y-m-d' );
		$by    = [];
		foreach ( self::paid_bookings_rows() as $row ) {
			$email = (string) $row['email'];
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}
			if ( ! isset( $by[ $email ] ) ) {
				$by[ $email ] = [
					'email'         => $email,
					'name'          => '',
					'name_ts'       => 0,
					'bookings'      => 0,
					'ltv'           => 0,
					'last_class'    => '',
					'has_upcoming'  => false,
					'first_ts'      => 0,
					'created_days'  => [],
					'created_stamps' => [],
				];
			}
			$c = &$by[ $email ];
			++$c['bookings'];
			$c['ltv'] += (int) $row['income'];

			$date = (string) $row['class_date'];
			if ( '' !== $date ) {
				if ( $date >= $today ) {
					$c['has_upcoming'] = true;
				} elseif ( $date > $c['last_class'] ) {
					$c['last_class'] = $date;
				}
			}
			$ts = '' !== (string) $row['created_gmt'] ? (int) strtotime( (string) $row['created_gmt'] . ' UTC' ) : 0;
			if ( $ts > 0 ) {
				if ( 0 === $c['first_ts'] || $ts < $c['first_ts'] ) {
					$c['first_ts'] = $ts;
				}
				$c['created_stamps'][] = $ts;
				if ( $ts >= $c['name_ts'] ) {
					$c['name_ts'] = $ts;
					$c['name']    = (string) $row['name'];
				}
			}
			unset( $c );
		}
		return $by;
	}

	/**
	 * Customers with at least $min_bookings paid bookings, nothing upcoming, and no class in the last $days days.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function lapsed_customers( int $min_bookings, int $days ): array {
		$uses_left = self::active_pack_uses_by_email();
		$today     = wp_date( 'Y-m-d' );
		$cutoff    = wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		$out       = [];
		foreach ( self::retention_customers() as $c ) {
			if ( $c['bookings'] < $min_bookings || $c['has_upcoming'] || '' === $c['last_class'] || $c['last_class'] > $cutoff ) {
				continue;
			}
			$since = (int) floor( ( strtotime( $today . ' 12:00:00 UTC' ) - strtotime( $c['last_class'] . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );
			$out[] = [
				'name'       => '' !== $c['name'] ? $c['name'] : $c['email'],
				'email'      => $c['email'],
				'bookings'   => $c['bookings'],
				'ltv'        => $c['ltv'],
				'last_class' => $c['last_class'],
				'days_since' => $since,
				'uses_left'  => $uses_left[ $c['email'] ] ?? 0,
			];
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return $b['uses_left'] <=> $a['uses_left'] ?: $b['ltv'] <=> $a['ltv'];
			}
		);
		return $out;
	}

	/**
	 * Share of each month's first-time customers who booked again (on a different day) within 30 / 60 / 90 days.
	 * Only customers whose window has fully elapsed are counted for that window.
	 *
	 * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>}
	 */
	private static function retention_cohorts(): array {
		$now     = time();
		$windows = [ 30, 60, 90 ];
		$cohorts = [];
		$blank   = static function () use ( $windows ): array {
			$r = [ 'customers' => 0 ];
			foreach ( $windows as $w ) {
				$r[ 'eligible_' . $w ] = 0;
				$r[ 'returned_' . $w ] = 0;
			}
			return $r;
		};
		$total = $blank();
		foreach ( self::retention_customers() as $c ) {
			if ( $c['first_ts'] <= 0 ) {
				continue;
			}
			$month = wp_date( 'Y-m', $c['first_ts'] );
			if ( ! isset( $cohorts[ $month ] ) ) {
				$cohorts[ $month ] = $blank();
			}
			++$cohorts[ $month ]['customers'];
			++$total['customers'];
			$first_day = wp_date( 'Y-m-d', $c['first_ts'] );
			foreach ( $windows as $w ) {
				if ( $c['first_ts'] + $w * DAY_IN_SECONDS > $now ) {
					continue;
				}
				++$cohorts[ $month ][ 'eligible_' . $w ];
				++$total[ 'eligible_' . $w ];
				foreach ( $c['created_stamps'] as $ts ) {
					if ( $ts <= $c['first_ts'] + $w * DAY_IN_SECONDS && wp_date( 'Y-m-d', $ts ) > $first_day ) {
						++$cohorts[ $month ][ 'returned_' . $w ];
						++$total[ 'returned_' . $w ];
						break;
					}
				}
			}
		}
		krsort( $cohorts );
		$rows = [];
		foreach ( $cohorts as $month => $r ) {
			$r['month'] = $month;
			$rows[]     = $r;
		}
		return [
			'rows'  => $rows,
			'total' => $total,
		];
	}

	private static function retention_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter UI.
		$min  = isset( $_GET['min_bookings'] ) ? absint( (string) wp_unslash( $_GET['min_bookings'] ) ) : 2;
		$days = isset( $_GET['lapsed_days'] ) ? absint( (string) wp_unslash( $_GET['lapsed_days'] ) ) : 30;
		// phpcs:enable
		return [
			'min'  => in_array( $min, [ 1, 2, 3, 5, 10 ], true ) ? $min : 2,
			'days' => in_array( $days, [ 14, 30, 60, 90 ], true ) ? $days : 30,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function retention_csv_payload(): array {
		$f    = self::retention_filters();
		$rows = [];
		foreach ( self::lapsed_customers( $f['min'], $f['days'] ) as $r ) {
			$rows[] = [
				$r['email'],
				$r['name'],
				$r['bookings'],
				number_format( $r['ltv'] / 100, 2, '.', '' ),
				$r['last_class'],
				$r['days_since'],
				$r['uses_left'],
			];
		}
		return [
			'headers'  => [ 'Email', 'Name', 'Bookings', 'Lifetime value', 'Last class', 'Days since', 'Coupon uses left' ],
			'rows'     => $rows,
			'filename' => 'clasbpro-lapsed-customers-' . wp_date( 'Y-m-d' ) . '.csv',
		];
	}

	private static function render_retention_view(): void {
		$f       = self::retention_filters();
		$lapsed  = self::lapsed_customers( $f['min'], $f['days'] );
		$cohorts = self::retention_cohorts();
		$money   = static function ( int $pence ): string {
			return Helpers::format_stripe_amount( $pence );
		};
		$pct     = static function ( array $r, int $w ): string {
			$e = (int) $r[ 'eligible_' . $w ];
			if ( $e <= 0 ) {
				return '—';
			}
			return sprintf( '%s%% (%d/%d)', round( 100 * (int) $r[ 'returned_' . $w ] / $e, 1 ), (int) $r[ 'returned_' . $w ], $e );
		};
		$with_uses = count( array_filter( $lapsed, static fn( array $r ): bool => $r['uses_left'] > 0 ) );
		?>
		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-lapsed-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-lapsed-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Lapsed customers (win-back list)', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc">
						<?php
						printf(
							/* translators: 1: number of customers, 2: number with unused coupon uses */
							esc_html__( 'Regulars with nothing booked ahead and no class recently. %1$d customers match, %2$d of them still hold unused coupon uses (listed first). Lifetime value counts coupon bookings at pack price ÷ uses.', 'class-bookings-with-stripe-pro' ),
							count( $lapsed ),
							$with_uses
						);
						?>
					</p>
				</div>
				<div class="clasbpro-reports-customers-toolbar">
					<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
						<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
						<input type="hidden" name="page" value="clasbpro-reports" />
						<input type="hidden" name="view" value="retention" />
						<label class="clasbpro-reports-year-form__label" for="clasbpro-lapsed-min"><?php esc_html_e( 'At least', 'class-bookings-with-stripe-pro' ); ?></label>
						<select class="clasbpro-reports-year-form__select" id="clasbpro-lapsed-min" name="min_bookings" onchange="this.form.submit()">
							<?php foreach ( [ 1, 2, 3, 5, 10 ] as $n ) : ?>
								<option value="<?php echo esc_attr( (string) $n ); ?>"<?php selected( $f['min'], $n ); ?>><?php echo esc_html( sprintf( /* translators: %d: bookings */ _n( '%d booking', '%d bookings', $n, 'class-bookings-with-stripe-pro' ), $n ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<label class="clasbpro-reports-year-form__label" for="clasbpro-lapsed-days"><?php esc_html_e( 'None for', 'class-bookings-with-stripe-pro' ); ?></label>
						<select class="clasbpro-reports-year-form__select" id="clasbpro-lapsed-days" name="lapsed_days" onchange="this.form.submit()">
							<?php foreach ( [ 14, 30, 60, 90 ] as $d ) : ?>
								<option value="<?php echo esc_attr( (string) $d ); ?>"<?php selected( $f['days'], $d ); ?>><?php echo esc_html( sprintf( /* translators: %d: days */ __( '%d days', 'class-bookings-with-stripe-pro' ), $d ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</form>
					<button type="button" class="button button-secondary clasbpro-reports-btn" id="clasbpro-reports-lapsed-csv"><?php esc_html_e( 'Download CSV', 'class-bookings-with-stripe-pro' ); ?></button>
				</div>
			</div>
			<?php if ( empty( $lapsed ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No lapsed customers match these settings.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-reports-table-scroll">
					<table class="widefat striped clasbpro-reports-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Email', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Bookings', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Lifetime value', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Last class', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Days since', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Coupon uses left', 'class-bookings-with-stripe-pro' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $lapsed as $r ) : ?>
								<tr>
									<td><?php echo esc_html( $r['name'] ); ?></td>
									<td><?php echo esc_html( $r['email'] ); ?></td>
									<td><?php echo esc_html( (string) $r['bookings'] ); ?></td>
									<td><?php echo esc_html( $money( (int) $r['ltv'] ) ); ?></td>
									<td><?php echo esc_html( Helpers::format_date( $r['last_class'] ) ); ?></td>
									<td><?php echo esc_html( (string) $r['days_since'] ); ?></td>
									<td><?php echo esc_html( $r['uses_left'] > 0 ? (string) $r['uses_left'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-cohorts-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-cohorts-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'New customers who book again', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Customers grouped by the month of their first paid booking. “Booked again” means another paid booking made on a later day within 30, 60 or 90 days. A column only counts customers whose window has fully passed, shown as returned/eligible.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $cohorts['rows'] ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No bookings yet.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-reports-table-scroll">
					<table class="widefat striped clasbpro-reports-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'First booked', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'New customers', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Booked again within 30 days', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'within 60 days', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'within 90 days', 'class-bookings-with-stripe-pro' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $cohorts['rows'] as $r ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( 'F Y', (int) strtotime( $r['month'] . '-01 12:00:00 UTC' ) ) ); ?></td>
									<td><?php echo esc_html( (string) $r['customers'] ); ?></td>
									<td><?php echo esc_html( $pct( $r, 30 ) ); ?></td>
									<td><?php echo esc_html( $pct( $r, 60 ) ); ?></td>
									<td><?php echo esc_html( $pct( $r, 90 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr>
								<th><?php esc_html_e( 'All', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php echo esc_html( (string) $cohorts['total']['customers'] ); ?></th>
								<th><?php echo esc_html( $pct( $cohorts['total'], 30 ) ); ?></th>
								<th><?php echo esc_html( $pct( $cohorts['total'], 60 ) ); ?></th>
								<th><?php echo esc_html( $pct( $cohorts['total'], 90 ) ); ?></th>
							</tr>
						</tfoot>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Checkouts for one calendar year (by the day the booking was started):
	 * completed (paid/refunded), abandoned (expired, or pending past its hold), in progress (hold still open).
	 *
	 * @return array<string, mixed>
	 */
	private static function checkouts_report( int $year ): array {
		static $cache = [];
		if ( isset( $cache[ $year ] ) ) {
			return $cache[ $year ];
		}
		$now   = time();
		$start = sprintf( '%d-01-01 00:00:00', $year );
		$end   = sprintf( '%d-12-31 23:59:59', $year );

		$ids = get_posts(
			[
				'post_type'      => CPT::BOOKING_PT,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin reports only.
				'meta_query'     => [
					[
						'key'     => '_clasbpro_created_gmt',
						'value'   => [ $start, $end ],
						'compare' => 'BETWEEN',
					],
				],
			]
		);

		$weeks    = [];
		$by_class = [];
		$recent   = [];
		$tot      = [ 'started' => 0, 'completed' => 0, 'abandoned' => 0, 'progress' => 0, 'lost' => 0 ];
		foreach ( $ids as $booking_id ) {
			$booking_id = (int) $booking_id;
			if ( 'custom_payment' === (string) get_post_meta( $booking_id, '_clasbpro_type', true ) ) {
				continue;
			}
			$status = (string) get_post_meta( $booking_id, '_clasbpro_status', true );
			$expiry = (int) get_post_meta( $booking_id, '_clasbpro_expires_at', true );
			if ( Bookings::STATUS_PAID === $status || Bookings::STATUS_REFUNDED === $status ) {
				$kind = 'completed';
			} elseif ( Bookings::STATUS_EXPIRED === $status || ( Bookings::STATUS_PENDING === $status && $expiry > 0 && $expiry <= $now ) ) {
				$kind = 'abandoned';
			} elseif ( Bookings::STATUS_PENDING === $status ) {
				$kind = 'progress';
			} else {
				continue;
			}

			$created = (string) get_post_meta( $booking_id, '_clasbpro_created_gmt', true );
			$week    = self::week_start( substr( $created, 0, 10 ) );
			$amount  = (int) get_post_meta( $booking_id, '_clasbpro_amount_total', true );
			$class   = (int) get_post_meta( $booking_id, '_clasbpro_class_id', true );

			if ( ! isset( $weeks[ $week ] ) ) {
				$weeks[ $week ] = [ 'completed' => 0, 'abandoned' => 0, 'progress' => 0 ];
			}
			++$weeks[ $week ][ $kind ];
			++$tot['started'];
			++$tot[ $kind ];
			if ( 'abandoned' === $kind ) {
				$tot['lost'] += $amount;
			}

			if ( ! isset( $by_class[ $class ] ) ) {
				$title = $class > 0 ? get_the_title( $class ) : '';
				$by_class[ $class ] = [
					'class'     => '' !== $title ? $title : __( '(unknown class)', 'class-bookings-with-stripe-pro' ),
					'started'   => 0,
					'completed' => 0,
					'abandoned' => 0,
					'progress'  => 0,
					'lost'      => 0,
				];
			}
			++$by_class[ $class ]['started'];
			++$by_class[ $class ][ $kind ];
			if ( 'abandoned' === $kind ) {
				$by_class[ $class ]['lost'] += $amount;
				$recent[] = [
					'created'    => $created,
					'class'      => $by_class[ $class ]['class'],
					'class_date' => (string) get_post_meta( $booking_id, '_clasbpro_class_date', true ),
					'name'       => trim( (string) get_post_meta( $booking_id, '_clasbpro_customer_name', true ) ),
					'email'      => (string) get_post_meta( $booking_id, '_clasbpro_customer_email', true ),
					'amount'     => $amount,
					'url'        => (string) get_edit_post_link( $booking_id, 'raw' ),
				];
			}
		}

		ksort( $weeks );
		uasort(
			$by_class,
			static function ( array $a, array $b ): int {
				return $b['abandoned'] <=> $a['abandoned'] ?: $b['started'] <=> $a['started'];
			}
		);
		usort(
			$recent,
			static function ( array $a, array $b ): int {
				return strcmp( $b['created'], $a['created'] );
			}
		);

		$points = [];
		foreach ( $weeks as $week => $w ) {
			$points[] = [
				'x'         => $week,
				'completed' => $w['completed'],
				'abandoned' => $w['abandoned'],
				'progress'  => $w['progress'],
			];
		}

		$cache[ $year ] = [
			'totals'   => $tot,
			'by_class' => array_values( $by_class ),
			'recent'   => array_slice( $recent, 0, 30 ),
			'chart'    => [
				'hasData' => ! empty( $points ),
				'points'  => $points,
				'i18n'    => [
					'completed' => __( 'Completed', 'class-bookings-with-stripe-pro' ),
					'abandoned' => __( 'Abandoned', 'class-bookings-with-stripe-pro' ),
					'progress'  => __( 'In progress', 'class-bookings-with-stripe-pro' ),
					'weekOf'    => __( 'Week of', 'class-bookings-with-stripe-pro' ),
					'checkouts' => __( 'Checkouts', 'class-bookings-with-stripe-pro' ),
				],
			],
		];
		return $cache[ $year ];
	}

	private static function render_checkouts_view(): void {
		$year     = self::reports_year();
		$r        = self::checkouts_report( $year );
		$t        = $r['totals'];
		$current  = (int) wp_date( 'Y' );
		$year_min = max( 2018, $current - 12 );
		$year_max = $current + 1;
		$money    = static function ( int $pence ): string {
			return Helpers::format_stripe_amount( $pence );
		};
		$decided  = $t['completed'] + $t['abandoned'];
		$conv     = $decided > 0 ? round( 100 * $t['completed'] / $decided, 1 ) : 0.0;
		?>
		<section class="clasbpro-reports-kpis" aria-label="<?php esc_attr_e( 'Checkout summary', 'class-bookings-with-stripe-pro' ); ?>">
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Checkouts started', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $t['started'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Completed', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $t['completed'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Abandoned', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( (string) $t['abandoned'] ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Completion rate', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( $conv . '%' ); ?></span>
			</div>
			<div class="clasbpro-reports-kpi">
				<span class="clasbpro-reports-kpi__label"><?php esc_html_e( 'Revenue left on the table', 'class-bookings-with-stripe-pro' ); ?></span>
				<span class="clasbpro-reports-kpi__value"><?php echo esc_html( $money( (int) $t['lost'] ) ); ?></span>
			</div>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-checkouts-heading">
			<div class="clasbpro-reports-panel__head clasbpro-reports-panel__head--split">
				<div class="clasbpro-reports-panel__head-main">
					<h2 id="clasbpro-reports-checkouts-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Checkouts per week', 'class-bookings-with-stripe-pro' ); ?></h2>
					<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'By the week the checkout was started. Abandoned = the hold expired without payment. In progress = a hold that is still open. Completion rate = completed ÷ (completed + abandoned). Revenue left on the table is the price of the abandoned checkouts; it is an upper bound, since some people retry and pay.', 'class-bookings-with-stripe-pro' ); ?></p>
				</div>
				<form class="clasbpro-reports-year-form" method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
					<input type="hidden" name="post_type" value="<?php echo esc_attr( CPT::CLASS_PT ); ?>" />
					<input type="hidden" name="page" value="clasbpro-reports" />
					<input type="hidden" name="view" value="checkouts" />
					<label class="clasbpro-reports-year-form__label" for="clasbpro-checkouts-year"><?php esc_html_e( 'Year', 'class-bookings-with-stripe-pro' ); ?></label>
					<select class="clasbpro-reports-year-form__select" id="clasbpro-checkouts-year" name="clasbpro_year" onchange="this.form.submit()">
						<?php for ( $y = $year_min; $y <= $year_max; $y++ ) : ?>
							<option value="<?php echo esc_attr( (string) $y ); ?>"<?php selected( $year, $y ); ?>><?php echo esc_html( (string) $y ); ?></option>
						<?php endfor; ?>
					</select>
				</form>
			</div>
			<?php if ( empty( $r['chart']['hasData'] ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No checkouts started in this year.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-reports-chartjs" role="img" aria-label="<?php esc_attr_e( 'Completed and abandoned checkouts per week', 'class-bookings-with-stripe-pro' ); ?>">
					<canvas id="clasbpro-reports-checkouts-chart"></canvas>
				</div>
			<?php endif; ?>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-checkouts-class-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-checkouts-class-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'By class', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Most abandoned first.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<div class="clasbpro-reports-table-scroll">
				<table class="widefat striped clasbpro-reports-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></th>
							<th><?php esc_html_e( 'Started', 'class-bookings-with-stripe-pro' ); ?></th>
							<th><?php esc_html_e( 'Completed', 'class-bookings-with-stripe-pro' ); ?></th>
							<th><?php esc_html_e( 'Abandoned', 'class-bookings-with-stripe-pro' ); ?></th>
							<th><?php esc_html_e( 'Completion', 'class-bookings-with-stripe-pro' ); ?></th>
							<th><?php esc_html_e( 'Left on the table', 'class-bookings-with-stripe-pro' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $r['by_class'] as $c ) : ?>
							<?php $d = $c['completed'] + $c['abandoned']; ?>
							<tr>
								<td><?php echo esc_html( $c['class'] ); ?></td>
								<td><?php echo esc_html( (string) $c['started'] ); ?></td>
								<td><?php echo esc_html( (string) $c['completed'] ); ?></td>
								<td><?php echo esc_html( (string) $c['abandoned'] ); ?></td>
								<td><?php echo esc_html( $d > 0 ? round( 100 * $c['completed'] / $d, 1 ) . '%' : '—' ); ?></td>
								<td><?php echo esc_html( $money( (int) $c['lost'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>

		<section class="clasbpro-reports-panel" aria-labelledby="clasbpro-reports-abandoned-heading">
			<div class="clasbpro-reports-panel__head">
				<h2 id="clasbpro-reports-abandoned-heading" class="clasbpro-reports-panel__title"><?php esc_html_e( 'Recent abandoned checkouts', 'class-bookings-with-stripe-pro' ); ?></h2>
				<p class="clasbpro-reports-panel__desc"><?php esc_html_e( 'Latest 30, newest first. Click a name to open the booking.', 'class-bookings-with-stripe-pro' ); ?></p>
			</div>
			<?php if ( empty( $r['recent'] ) ) : ?>
				<div class="clasbpro-reports-empty"><p><?php esc_html_e( 'No abandoned checkouts.', 'class-bookings-with-stripe-pro' ); ?></p></div>
			<?php else : ?>
				<div class="clasbpro-reports-table-scroll">
					<table class="widefat striped clasbpro-reports-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Started', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Customer', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Class', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Class date', 'class-bookings-with-stripe-pro' ); ?></th>
								<th><?php esc_html_e( 'Amount', 'class-bookings-with-stripe-pro' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $r['recent'] as $a ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( 'j M Y, H:i', (int) strtotime( $a['created'] . ' UTC' ) ) ); ?></td>
									<td>
										<?php
										$who = '' !== $a['name'] ? $a['name'] : ( '' !== $a['email'] ? $a['email'] : '—' );
										if ( '' !== $a['url'] ) {
											printf( '<a href="%s">%s</a>', esc_url( $a['url'] ), esc_html( $who ) );
										} else {
											echo esc_html( $who );
										}
										if ( '' !== $a['name'] && '' !== $a['email'] ) {
											echo ' <span class="clasbpro-profit-customers__email">' . esc_html( $a['email'] ) . '</span>';
										}
										?>
									</td>
									<td><?php echo esc_html( $a['class'] ); ?></td>
									<td><?php echo esc_html( '' !== $a['class_date'] ? Helpers::format_date( $a['class_date'] ) : '—' ); ?></td>
									<td><?php echo esc_html( $money( (int) $a['amount'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

}
