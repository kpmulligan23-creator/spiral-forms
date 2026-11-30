<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings → spam protection and updater token.
 */
class Spiral_Forms_Settings_Page {

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_spiral_forms_check_update', array( __CLASS__, 'check_update' ) );
	}

	public static function register() {
		register_setting(
			'spiral_forms',
			Spiral_Forms_Settings::OPTION,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) )
		);
	}

	public static function sanitize( $input ) {
		// Stored values, without wp-config.php overrides (so constants never get copied into the DB).
		$old   = wp_parse_args( (array) get_option( Spiral_Forms_Settings::OPTION, array() ), Spiral_Forms_Settings::defaults() );
		$input = (array) $input;
		$out   = array(
			'captcha_provider'     => in_array( $input['captcha_provider'] ?? '', array( 'none', 'turnstile', 'recaptcha' ), true ) ? $input['captcha_provider'] : 'none',
			'turnstile_site_key'   => sanitize_text_field( $input['turnstile_site_key'] ?? '' ),
			'turnstile_secret_key' => sanitize_text_field( $input['turnstile_secret_key'] ?? '' ),
			'recaptcha_site_key'   => sanitize_text_field( $input['recaptcha_site_key'] ?? '' ),
			'recaptcha_secret_key' => sanitize_text_field( $input['recaptcha_secret_key'] ?? '' ),
			'recaptcha_type'       => ( $input['recaptcha_type'] ?? '' ) === 'v3' ? 'v3' : 'v2',
			'recaptcha_threshold'  => min( 1, max( 0, (float) ( $input['recaptcha_threshold'] ?? 0.5 ) ) ),
			'github_token'         => sanitize_text_field( $input['github_token'] ?? '' ),
			'load_css'             => empty( $input['load_css'] ) ? 0 : 1,
			'stripe_mode'          => ( $input['stripe_mode'] ?? '' ) === 'live' ? 'live' : 'test',
			'stripe_test_pk'       => sanitize_text_field( $input['stripe_test_pk'] ?? '' ),
			'stripe_test_sk'       => sanitize_text_field( $input['stripe_test_sk'] ?? '' ),
			'stripe_live_pk'       => sanitize_text_field( $input['stripe_live_pk'] ?? '' ),
			'stripe_live_sk'       => sanitize_text_field( $input['stripe_live_sk'] ?? '' ),
			'stripe_webhook_secret' => sanitize_text_field( $input['stripe_webhook_secret'] ?? '' ),
			'stripe_currency'      => isset( Spiral_Forms_Payments::CURRENCIES[ $input['stripe_currency'] ?? '' ] ) ? $input['stripe_currency'] : 'usd',
			'captcha_fail_open'    => empty( $input['captcha_fail_open'] ) ? 0 : 1,
			'bot_spam_action'      => ( $input['bot_spam_action'] ?? '' ) === 'drop' ? 'drop' : 'keep',
			'spam_retention_days'  => min( 365, max( 1, (int) ( $input['spam_retention_days'] ?? 30 ) ) ),
			'filter_enabled'       => empty( $input['filter_enabled'] ) ? 0 : 1,
			'filter_keywords'      => sanitize_textarea_field( $input['filter_keywords'] ?? '' ),
			'filter_max_links'     => min( 50, max( -1, (int) ( $input['filter_max_links'] ?? 2 ) ) ),
			'filter_email_domains' => sanitize_textarea_field( $input['filter_email_domains'] ?? '' ),
			'filter_country_mode'  => in_array( $input['filter_country_mode'] ?? '', array( 'off', 'block', 'allow' ), true ) ? $input['filter_country_mode'] : 'off',
			'mailchimp_api_key'    => sanitize_text_field( $input['mailchimp_api_key'] ?? '' ),
			'filter_countries'     => implode( ', ', array_filter( array_map( static function ( $c ) { return preg_match( '/^[A-Z]{2}$/', $c ) ? $c : ''; }, preg_split( '/[\s,]+/', strtoupper( (string) ( $input['filter_countries'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) ) ) ),
		);
		if ( Spiral_Forms_Settings::turnstile_from_config() ) {
			// The fields aren't shown while wp-config.php sets the keys: keep what's stored.
			$out['turnstile_site_key']   = $old['turnstile_site_key'];
			$input['turnstile_secret_key'] = '';
		}
		// Masked secrets: keep the stored value unless a new one was typed.
		foreach ( array( 'turnstile_secret_key', 'recaptcha_secret_key', 'github_token', 'stripe_test_sk', 'stripe_live_sk', 'stripe_webhook_secret', 'mailchimp_api_key' ) as $k ) {
			if ( '' === $out[ $k ] || self::mask( $old[ $k ] ) === $out[ $k ] ) {
				$out[ $k ] = ! empty( $input[ $k . '_clear' ] ) ? '' : $old[ $k ];
			}
		}
		if ( $out['github_token'] !== $old['github_token'] ) {
			Spiral_Forms_Updater::flush();
		}
		return $out;
	}

	private static function mask( $secret ) {
		$secret = (string) $secret;
		return '' === $secret ? '' : str_repeat( '•', 8 ) . substr( $secret, -4 );
	}

	public static function check_update() {
		check_admin_referer( 'sf_check_update' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'spiral-forms' ) );
		}
		Spiral_Forms_Updater::flush();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'admin.php?page=spiral-forms-settings&sf_checked=1' ) );
		exit;
	}

	private static function secret_field( $key, $value ) {
		$name = Spiral_Forms_Settings::OPTION . '[' . $key . ']';
		echo '<input type="text" class="regular-text code" autocomplete="off" name="' . esc_attr( $name ) . '" value="' . esc_attr( self::mask( $value ) ) . '">';
		if ( $value ) {
			echo ' <label><input type="checkbox" name="' . esc_attr( Spiral_Forms_Settings::OPTION . '[' . $key . '_clear]' ) . '" value="1"> ' . esc_html__( 'Clear', 'spiral-forms' ) . '</label>';
		}
	}

	public static function page() {
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			return;
		}
		$s   = Spiral_Forms_Settings::all();
		$opt = Spiral_Forms_Settings::OPTION;
		?>
		<div class="wrap sf-admin">
			<h1><?php esc_html_e( 'Spiral Forms Settings', 'spiral-forms' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'spiral_forms' ); ?>

				<h2><?php esc_html_e( 'Spam protection', 'spiral-forms' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Always on: a hidden honeypot field and a minimum fill time (under 3 seconds = bot). Add a CAPTCHA for stronger bot protection, and use the content filter below for human-written sales pitches. Each form can switch the CAPTCHA and the content filter off in its own Settings tab.', 'spiral-forms' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'CAPTCHA', 'spiral-forms' ); ?></th>
						<td>
							<?php
							$providers = array(
								'none'      => __( 'None', 'spiral-forms' ),
								'turnstile' => __( 'Cloudflare Turnstile (recommended)', 'spiral-forms' ),
								'recaptcha' => __( 'Google reCAPTCHA', 'spiral-forms' ),
							);
							foreach ( $providers as $k => $label ) {
								echo '<label><input type="radio" name="' . esc_attr( $opt ) . '[captcha_provider]" value="' . esc_attr( $k ) . '" ' . checked( $s['captcha_provider'], $k, false ) . '> ' . esc_html( $label ) . '</label><br>';
							}
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Turnstile site key', 'spiral-forms' ); ?></th>
						<td>
							<?php if ( Spiral_Forms_Settings::turnstile_from_config() ) : ?>
								<em><?php esc_html_e( 'Set in wp-config.php (both keys).', 'spiral-forms' ); ?></em>
							<?php else : ?>
								<input type="text" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[turnstile_site_key]" value="<?php echo esc_attr( $s['turnstile_site_key'] ); ?>">
								<p class="description"><?php esc_html_e( 'Or set both keys for every site by adding to wp-config.php:', 'spiral-forms' ); ?><br><code>define( 'SPIRAL_FORMS_TURNSTILE_SITE_KEY', '0x4AAA…' );</code><br><code>define( 'SPIRAL_FORMS_TURNSTILE_SECRET_KEY', '0x4AAA…' );</code></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Turnstile secret key', 'spiral-forms' ); ?></th>
						<td><?php echo Spiral_Forms_Settings::turnstile_from_config() ? '<em>' . esc_html__( 'Set in wp-config.php.', 'spiral-forms' ) . '</em>' : ''; ?><?php if ( ! Spiral_Forms_Settings::turnstile_from_config() ) { self::secret_field( 'turnstile_secret_key', $s['turnstile_secret_key'] ); } ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'reCAPTCHA version', 'spiral-forms' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[recaptcha_type]" value="v2" <?php checked( $s['recaptcha_type'], 'v2' ); ?>> <?php esc_html_e( 'v2 — "I\'m not a robot" checkbox', 'spiral-forms' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[recaptcha_type]" value="v3" <?php checked( $s['recaptcha_type'], 'v3' ); ?>> <?php esc_html_e( 'v3 — invisible, score based', 'spiral-forms' ); ?></label>
							<p class="description"><?php esc_html_e( 'Keys are specific to a version. v3 submissions scoring below the threshold go to the Spam folder instead of being rejected.', 'spiral-forms' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="sf-rc-threshold"><?php esc_html_e( 'v3 score threshold', 'spiral-forms' ); ?></label></th>
						<td><input type="number" id="sf-rc-threshold" min="0" max="1" step="0.1" class="small-text" name="<?php echo esc_attr( $opt ); ?>[recaptcha_threshold]" value="<?php echo esc_attr( $s['recaptcha_threshold'] ); ?>"> <span class="description"><?php esc_html_e( '0.0–1.0 (default 0.5)', 'spiral-forms' ); ?></span></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'reCAPTCHA site key', 'spiral-forms' ); ?></th>
						<td><input type="text" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[recaptcha_site_key]" value="<?php echo esc_attr( $s['recaptcha_site_key'] ); ?>"></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'reCAPTCHA secret key', 'spiral-forms' ); ?></th>
						<td><?php self::secret_field( 'recaptcha_secret_key', $s['recaptcha_secret_key'] ); ?></td>
					</tr>
				</table>

				<h2 id="spam-filter"><?php esc_html_e( 'Content filter', 'spiral-forms' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Catches sales pitches (SEO, web design, marketing) that get past CAPTCHAs because a person or a solver filled them in. Caught messages go to Entries → Spam with the reason, no email is sent, and the sender sees the normal thank-you message.', 'spiral-forms' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Content filter', 'spiral-forms' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[filter_enabled]" value="1" <?php checked( $s['filter_enabled'] ); ?>> <?php esc_html_e( 'Check messages for the words, links, email domains and countries below', 'spiral-forms' ); ?></label></td>
					</tr>
					<tr>
						<th><label for="sf-filter-keywords"><?php esc_html_e( 'Blocked words & phrases', 'spiral-forms' ); ?></label></th>
						<td>
							<textarea id="sf-filter-keywords" class="large-text code" rows="10" name="<?php echo esc_attr( $opt ); ?>[filter_keywords]"><?php echo esc_textarea( $s['filter_keywords'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line. Capitals don\'t matter, and whole words only ("SEO" won\'t match "Seoul"). Lines starting with # are ignored. Checked in every text field except email addresses.', 'spiral-forms' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="sf-filter-links"><?php esc_html_e( 'Links', 'spiral-forms' ); ?></label></th>
						<td>
							<select id="sf-filter-links" name="<?php echo esc_attr( $opt ); ?>[filter_max_links]">
								<?php
								$link_opts = array(
									-1 => __( 'Allow any number of links', 'spiral-forms' ),
									0  => __( 'Flag any message with a link', 'spiral-forms' ),
									1  => __( 'Flag more than 1 link', 'spiral-forms' ),
									2  => __( 'Flag more than 2 links', 'spiral-forms' ),
									3  => __( 'Flag more than 3 links', 'spiral-forms' ),
									5  => __( 'Flag more than 5 links', 'spiral-forms' ),
								);
								foreach ( $link_opts as $n => $label ) {
									echo '<option value="' . (int) $n . '" ' . selected( (int) $s['filter_max_links'], $n, false ) . '>' . esc_html( $label ) . '</option>';
								}
								?>
							</select>
							<p class="description"><?php esc_html_e( 'Counts http://, https:// and www. links.', 'spiral-forms' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="sf-filter-domains"><?php esc_html_e( 'Blocked email domains', 'spiral-forms' ); ?></label></th>
						<td>
							<textarea id="sf-filter-domains" class="large-text code" rows="5" name="<?php echo esc_attr( $opt ); ?>[filter_email_domains]"><?php echo esc_textarea( $s['filter_email_domains'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line; subdomains are included. Pre-filled with throwaway-email services. Free email like gmail.com is not blocked; add it only if you\'re sure.', 'spiral-forms' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Countries', 'spiral-forms' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( $opt ); ?>[filter_country_mode]">
								<option value="off" <?php selected( $s['filter_country_mode'], 'off' ); ?>><?php esc_html_e( 'Don\'t filter by country', 'spiral-forms' ); ?></option>
								<option value="block" <?php selected( $s['filter_country_mode'], 'block' ); ?>><?php esc_html_e( 'Flag messages from these countries', 'spiral-forms' ); ?></option>
								<option value="allow" <?php selected( $s['filter_country_mode'], 'allow' ); ?>><?php esc_html_e( 'Flag messages from everywhere except these countries', 'spiral-forms' ); ?></option>
							</select>
							<input type="text" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[filter_countries]" value="<?php echo esc_attr( $s['filter_countries'] ); ?>" placeholder="US, CA">
							<p class="description">
								<?php esc_html_e( 'Two-letter country codes, comma separated. Works only when the site runs through Cloudflare\'s proxy (orange cloud), which tells the site the visitor\'s country.', 'spiral-forms' ); ?>
								<?php if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) : // phpcs:ignore WordPress.Security.ValidatedSanitizedInput ?>
									<strong><?php esc_html_e( 'Cloudflare country detected: this will work.', 'spiral-forms' ); ?></strong>
								<?php else : ?>
									<strong><?php esc_html_e( 'No Cloudflare country header on this site right now: country filtering would have no effect.', 'spiral-forms' ); ?></strong>
								<?php endif; ?>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Spam folder', 'spiral-forms' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Obvious bots', 'spiral-forms' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[bot_spam_action]" value="keep" <?php checked( $s['bot_spam_action'], 'keep' ); ?>> <?php esc_html_e( 'Keep in the Spam folder', 'spiral-forms' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[bot_spam_action]" value="drop" <?php checked( $s['bot_spam_action'], 'drop' ); ?>> <?php esc_html_e( 'Throw away (don\'t save)', 'spiral-forms' ); ?></label>
							<p class="description"><?php esc_html_e( 'Honeypot, too-fast and low reCAPTCHA v3 score. Content-filter catches are always kept, since a real person might have written them.', 'spiral-forms' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="sf-spam-days"><?php esc_html_e( 'Delete spam after', 'spiral-forms' ); ?></label></th>
						<td><input id="sf-spam-days" type="number" min="1" max="365" class="small-text" name="<?php echo esc_attr( $opt ); ?>[spam_retention_days]" value="<?php echo (int) $s['spam_retention_days']; ?>"> <?php esc_html_e( 'days', 'spiral-forms' ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'If the CAPTCHA service is down', 'spiral-forms' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[captcha_fail_open]" value="0" <?php checked( (int) $s['captcha_fail_open'], 0 ); ?>> <?php esc_html_e( 'Ask the visitor to try again in a moment (safest)', 'spiral-forms' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[captcha_fail_open]" value="1" <?php checked( (int) $s['captcha_fail_open'], 1 ); ?>> <?php esc_html_e( 'Let the message through (the other spam checks still run)', 'spiral-forms' ); ?></label>
						</td>
					</tr>
				</table>

				<h2 id="mailchimp"><?php esc_html_e( 'Mailchimp', 'spiral-forms' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Add form submitters to a Mailchimp audience. Connect the account here, then turn it on per form (form → Settings → Mailchimp). Get a key in Mailchimp → Profile → Extras → API keys.', 'spiral-forms' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'API key', 'spiral-forms' ); ?></th>
						<td>
							<?php if ( defined( 'SPIRAL_FORMS_MAILCHIMP_API_KEY' ) && SPIRAL_FORMS_MAILCHIMP_API_KEY ) : ?>
								<em><?php esc_html_e( 'Set in wp-config.php.', 'spiral-forms' ); ?></em>
							<?php else : ?>
								<?php self::secret_field( 'mailchimp_api_key', $s['mailchimp_api_key'] ); ?>
								<p class="description"><?php esc_html_e( 'The key ends in your data center code, e.g. …-us21. Or add to wp-config.php:', 'spiral-forms' ); ?> <code>define( 'SPIRAL_FORMS_MAILCHIMP_API_KEY', '…' );</code></p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( Spiral_Forms_Mailchimp::is_ready() ) : ?>
						<tr>
							<th><?php esc_html_e( 'Status', 'spiral-forms' ); ?></th>
							<td>
								<?php
								$ping = Spiral_Forms_Mailchimp::api( 'GET', 'lists', array( 'count' => 100, 'fields' => 'lists.name,total_items' ) );
								if ( is_wp_error( $ping ) ) {
									echo '<strong style="color:#b32d2e">' . esc_html__( 'Could not connect:', 'spiral-forms' ) . '</strong> ' . esc_html( $ping->get_error_message() );
								} else {
									$names = wp_list_pluck( (array) ( $ping['lists'] ?? array() ), 'name' );
									/* translators: %s: audience names */
									echo '<strong style="color:#008a20">' . esc_html__( 'Connected.', 'spiral-forms' ) . '</strong> ' . esc_html( sprintf( __( 'Audiences: %s', 'spiral-forms' ), $names ? implode( ', ', $names ) : '—' ) );
								}
								?>
							</td>
						</tr>
					<?php endif; ?>
				</table>

				<h2 id="payments"><?php esc_html_e( 'Payments (Stripe)', 'spiral-forms' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Used by the Credit Card (Stripe) field. Get the keys in your Stripe Dashboard → Developers → API keys (use the client\'s own Stripe account). Test keys start with pk_test_ / sk_test_, live keys with pk_live_ / sk_live_ (a restricted rk_live_ key with PaymentIntents write access also works).', 'spiral-forms' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Status', 'spiral-forms' ); ?></th>
						<td>
							<?php if ( Spiral_Forms_Payments::is_ready() ) : ?>
								<strong style="color:#008a20"><?php echo 'live' === Spiral_Forms_Payments::mode() ? esc_html__( 'Ready — LIVE mode, cards are really charged.', 'spiral-forms' ) : esc_html__( 'Ready — test mode (no real charges; use card 4242 4242 4242 4242).', 'spiral-forms' ); ?></strong>
							<?php else : ?>
								<strong style="color:#b32d2e"><?php esc_html_e( 'Not set up — add both keys for the selected mode.', 'spiral-forms' ); ?></strong>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Mode', 'spiral-forms' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[stripe_mode]" value="test" <?php checked( $s['stripe_mode'], 'test' ); ?>> <?php esc_html_e( 'Test', 'spiral-forms' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $opt ); ?>[stripe_mode]" value="live" <?php checked( $s['stripe_mode'], 'live' ); ?>> <?php esc_html_e( 'Live', 'spiral-forms' ); ?></label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Test publishable key', 'spiral-forms' ); ?></th>
						<td><input type="text" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[stripe_test_pk]" value="<?php echo esc_attr( $s['stripe_test_pk'] ); ?>" placeholder="pk_test_…"></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Test secret key', 'spiral-forms' ); ?></th>
						<td><?php self::secret_field( 'stripe_test_sk', $s['stripe_test_sk'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Live publishable key', 'spiral-forms' ); ?></th>
						<td><input type="text" class="regular-text code" name="<?php echo esc_attr( $opt ); ?>[stripe_live_pk]" value="<?php echo esc_attr( $s['stripe_live_pk'] ); ?>" placeholder="pk_live_…"></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Live secret key', 'spiral-forms' ); ?></th>
						<td><?php self::secret_field( 'stripe_live_sk', $s['stripe_live_sk'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Currency', 'spiral-forms' ); ?></th>
						<td><select name="<?php echo esc_attr( $opt ); ?>[stripe_currency]">
							<?php foreach ( Spiral_Forms_Payments::CURRENCIES as $code => $sym ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['stripe_currency'], $code ); ?>><?php echo esc_html( strtoupper( $code ) . ' (' . $sym . ')' ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Webhook signing secret', 'spiral-forms' ); ?></th>
						<td>
							<?php self::secret_field( 'stripe_webhook_secret', $s['stripe_webhook_secret'] ); ?>
							<p class="description">
								<?php esc_html_e( 'Optional but recommended. In Stripe → Developers → Webhooks, add this endpoint for the event payment_intent.succeeded, then paste its signing secret (whsec_…). It saves the entry even if a customer closes the page during card verification.', 'spiral-forms' ); ?><br>
								<code><?php echo esc_html( Spiral_Forms_Payments::webhook_url() ); ?></code>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Appearance', 'spiral-forms' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Styles', 'spiral-forms' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[load_css]" value="1" <?php checked( $s['load_css'] ); ?>> <?php esc_html_e( 'Load the default form styles', 'spiral-forms' ); ?></label></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Updates', 'spiral-forms' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Updates come from the private GitHub repository. Paste a fine-grained GitHub token with read-only "Contents" access to that repository. You can instead define SPIRAL_FORMS_GITHUB_TOKEN in wp-config.php.', 'spiral-forms' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'GitHub token', 'spiral-forms' ); ?></th>
						<td>
							<?php if ( defined( 'SPIRAL_FORMS_GITHUB_TOKEN' ) && SPIRAL_FORMS_GITHUB_TOKEN ) : ?>
								<em><?php esc_html_e( 'Set in wp-config.php.', 'spiral-forms' ); ?></em>
							<?php else : ?>
								<?php self::secret_field( 'github_token', $s['github_token'] ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Status', 'spiral-forms' ); ?></th>
						<td>
							<?php
							/* translators: %s: version */
							echo esc_html( sprintf( __( 'Installed: %s', 'spiral-forms' ), SPIRAL_FORMS_VERSION ) );
							if ( Spiral_Forms_Settings::github_token() ) {
								$rel = Spiral_Forms_Updater::latest_release();
								echo ' &middot; ';
								if ( $rel ) {
									/* translators: %s: version */
									echo esc_html( sprintf( __( 'Latest release: %s', 'spiral-forms' ), $rel['version'] ) );
								} else {
									echo '<span style="color:#b32d2e">' . esc_html__( 'Could not read releases — check the token and that a release with spiral-forms.zip exists.', 'spiral-forms' ) . '</span>';
								}
								echo ' &middot; <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=spiral_forms_check_update' ), 'sf_check_update' ) ) . '">' . esc_html__( 'Check now', 'spiral-forms' ) . '</a>';
							}
							?>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
