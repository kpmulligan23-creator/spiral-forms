<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Spiral Forms" widget on the WordPress Dashboard: entries chart, totals and a per-form list.
 */
class Spiral_Forms_Dashboard_Widget {

	const RANGES   = array( 7, 30, 90 );
	const USER_KEY = 'spiral_forms_dash_range';

	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_spiral_forms_dashboard', array( __CLASS__, 'ajax' ) );
	}

	public static function register() {
		if ( current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_add_dashboard_widget( 'spiral_forms_dashboard', __( 'Spiral Forms', 'spiral-forms' ), array( __CLASS__, 'render' ) );
		}
	}

	public static function assets( $hook ) {
		if ( 'index.php' !== $hook || ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			return;
		}
		wp_enqueue_style( 'spiral-forms-admin', SPIRAL_FORMS_URL . 'assets/css/admin.css', array(), SPIRAL_FORMS_VERSION );
		wp_enqueue_script( 'spiral-forms-dashboard', SPIRAL_FORMS_URL . 'assets/js/dashboard.js', array(), SPIRAL_FORMS_VERSION, true );
		wp_localize_script(
			'spiral-forms-dashboard',
			'spiralFormsDash',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'spiral_forms_dashboard' ),
			)
		);
	}

	private static function range() {
		$days = (int) get_user_meta( get_current_user_id(), self::USER_KEY, true );
		return in_array( $days, self::RANGES, true ) ? $days : 7;
	}

	public static function ajax() {
		check_ajax_referer( 'spiral_forms_dashboard', 'nonce' );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 7;
		if ( in_array( $days, self::RANGES, true ) ) {
			update_user_meta( get_current_user_id(), self::USER_KEY, $days );
		}
		ob_start();
		self::body( self::range() );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	public static function render() {
		echo '<div class="sf-dash" id="sf-dash">';
		self::body( self::range() );
		echo '</div>';
	}

	/**
	 * Daily counts for the last $days days (site's local dates), oldest first.
	 *
	 * @return array{days: array<string,int>, forms: array<int,int>, spam: int}
	 */
	private static function stats( $days ) {
		global $wpdb;
		$table  = Spiral_Forms_Install::table();
		$tz     = wp_timezone();
		$today  = new DateTime( 'now', $tz );
		$start  = ( clone $today )->setTime( 0, 0 )->modify( '-' . ( $days - 1 ) . ' days' );
		$since  = ( clone $start )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$offset = $tz->getOffset( $today ); // Seconds; close enough across a DST change.

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) d, COUNT(*) n FROM {$table} WHERE status = '' AND created_at >= %s GROUP BY d", $offset, $since ), ARRAY_A ); // phpcs:ignore
		$by_day = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$by_day[ ( clone $start )->modify( "+{$i} days" )->format( 'Y-m-d' ) ] = 0;
		}
		foreach ( (array) $rows as $r ) {
			if ( isset( $by_day[ $r['d'] ] ) ) {
				$by_day[ $r['d'] ] = (int) $r['n'];
			}
		}

		$forms = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT form_id, COUNT(*) n FROM {$table} WHERE status = '' AND created_at >= %s GROUP BY form_id", $since ), ARRAY_A ) as $r ) { // phpcs:ignore
			$forms[ (int) $r['form_id'] ] = (int) $r['n'];
		}
		$spam = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'spam' AND created_at >= %s", $since ) ); // phpcs:ignore

		return array( 'days' => $by_day, 'forms' => $forms, 'spam' => $spam );
	}

	private static function body( $days ) {
		$s      = self::stats( $days );
		$total  = array_sum( $s['days'] );
		$unread = Spiral_Forms_Entries::count_unread();
		$forms  = Spiral_Forms_Forms::all();
		$base   = admin_url( 'admin.php?page=spiral-forms-entries' );
		?>
		<div class="sf-dash-top">
			<label class="screen-reader-text" for="sf-dash-range"><?php esc_html_e( 'Date range', 'spiral-forms' ); ?></label>
			<select id="sf-dash-range">
				<?php foreach ( self::RANGES as $r ) : ?>
					<?php /* translators: %d: number of days */ ?>
					<option value="<?php echo (int) $r; ?>" <?php selected( $days, $r ); ?>><?php echo esc_html( sprintf( __( 'Last %d days', 'spiral-forms' ), $r ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="sf-dash-stats">
			<div><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong><span><?php esc_html_e( 'Entries', 'spiral-forms' ); ?></span></div>
			<div><a href="<?php echo esc_url( $base ); ?>"><strong><?php echo esc_html( number_format_i18n( $unread ) ); ?></strong></a><span><?php esc_html_e( 'Unread', 'spiral-forms' ); ?></span></div>
			<div><strong><?php echo esc_html( number_format_i18n( $s['spam'] ) ); ?></strong><span><?php esc_html_e( 'Spam blocked', 'spiral-forms' ); ?></span></div>
		</div>

		<?php self::chart( $s['days'] ); ?>

		<?php if ( $forms ) : ?>
			<table class="sf-dash-forms">
				<thead><tr>
					<th><?php esc_html_e( 'Form', 'spiral-forms' ); ?></th>
					<?php /* translators: %d: number of days */ ?>
					<th class="num"><?php echo esc_html( sprintf( __( '%d days', 'spiral-forms' ), $days ) ); ?></th>
					<th class="num"><?php esc_html_e( 'All time', 'spiral-forms' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $forms as $p ) : ?>
					<?php $u = Spiral_Forms_Entries::count_unread( $p->ID ); ?>
					<tr>
						<td>
							<a href="<?php echo esc_url( $base . '&form_id=' . $p->ID ); ?>"><?php echo esc_html( $p->post_title ); ?></a>
							<?php if ( $u ) : ?>
								<?php /* translators: %d: unread entries */ ?>
								<span class="sf-badge"><?php echo esc_html( sprintf( __( '%d new', 'spiral-forms' ), $u ) ); ?></span>
							<?php endif; ?>
							<?php if ( class_exists( 'Spiral_Forms_Mailchimp' ) && Spiral_Forms_Mailchimp::backfill_running( $p->ID ) ) : ?>
								<?php /* translators: %s: number of entries */ ?>
								<div class="sf-muted"><?php echo esc_html( sprintf( __( 'Sending %s older signups to Mailchimp…', 'spiral-forms' ), number_format_i18n( Spiral_Forms_Mailchimp::backfill_count( $p->ID ) ) ) ); ?></div>
							<?php endif; ?>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( $s['forms'][ $p->ID ] ?? 0 ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( Spiral_Forms_Entries::count_for_form( $p->ID ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="sf-muted"><?php esc_html_e( 'No forms yet.', 'spiral-forms' ); ?></p>
		<?php endif; ?>

		<p class="sf-dash-links">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=spiral-forms' ) ); ?>"><?php esc_html_e( 'All forms', 'spiral-forms' ); ?></a> |
			<a href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Entries', 'spiral-forms' ); ?></a> |
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=spiral-forms-edit' ) ); ?>"><?php esc_html_e( 'Add new form', 'spiral-forms' ); ?></a>
		</p>
		<?php
	}

	/** Bar chart as inline SVG (no chart library needed). */
	private static function chart( array $days ) {
		$n     = count( $days );
		$max   = max( 1, max( $days ) );
		$w     = 300;
		$h     = 90;
		$gap   = $n > 31 ? 0.5 : 2;
		$bar   = ( $w - $gap * ( $n - 1 ) ) / $n;
		$keys  = array_keys( $days );
		$every = $n <= 7 ? 1 : ( $n <= 30 ? 7 : 15 );
		$fmt   = get_option( 'date_format' );
		?>
		<figure class="sf-dash-chart">
			<svg viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) ( $h + 16 ); ?>" role="img" aria-label="<?php esc_attr_e( 'Entries per day', 'spiral-forms' ); ?>">
				<line x1="0" y1="<?php echo (int) $h; ?>" x2="<?php echo (int) $w; ?>" y2="<?php echo (int) $h; ?>" class="sf-axis" />
				<?php
				foreach ( $keys as $i => $d ) :
					$v  = $days[ $d ];
					$bh = $v ? max( 2, round( $v / $max * ( $h - 14 ), 1 ) ) : 0;
					$x  = round( $i * ( $bar + $gap ), 2 );
					$ts = strtotime( $d );
					/* translators: 1: date, 2: number of entries */
					$tip = sprintf( _n( '%1$s: %2$s entry', '%1$s: %2$s entries', $v, 'spiral-forms' ), date_i18n( $fmt, $ts ), number_format_i18n( $v ) );
					?>
					<g>
						<title><?php echo esc_html( $tip ); ?></title>
						<rect x="<?php echo esc_attr( $x ); ?>" y="0" width="<?php echo esc_attr( round( $bar, 2 ) ); ?>" height="<?php echo (int) $h; ?>" class="sf-hit" />
						<?php if ( $bh ) : ?>
							<rect x="<?php echo esc_attr( $x ); ?>" y="<?php echo esc_attr( $h - $bh ); ?>" width="<?php echo esc_attr( round( $bar, 2 ) ); ?>" height="<?php echo esc_attr( $bh ); ?>" rx="1" class="sf-bar" />
						<?php endif; ?>
						<?php if ( 0 === ( $n - 1 - $i ) % $every ) : ?>
							<?php
							// Keep the edge labels inside the chart.
							$anchor = 'middle';
							$tx     = $x + $bar / 2;
							if ( $tx < 20 ) {
								$anchor = 'start';
								$tx     = $x;
							} elseif ( $tx > $w - 20 ) {
								$anchor = 'end';
								$tx     = $x + $bar;
							}
							?>
							<text x="<?php echo esc_attr( round( $tx, 2 ) ); ?>" y="<?php echo (int) ( $h + 12 ); ?>" text-anchor="<?php echo esc_attr( $anchor ); ?>"><?php echo esc_html( date_i18n( 'M j', $ts ) ); ?></text>
						<?php endif; ?>
					</g>
				<?php endforeach; ?>
			</svg>
			<?php /* translators: %s: highest daily count */ ?>
			<figcaption class="sf-muted"><?php echo esc_html( sprintf( __( 'Busiest day: %s', 'spiral-forms' ), number_format_i18n( max( $days ) ) ) ); ?></figcaption>
		</figure>
		<?php
	}
}
