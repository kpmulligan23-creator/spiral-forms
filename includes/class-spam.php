<?php
defined( 'ABSPATH' ) || exit;

/**
 * Spam protection suite.
 *
 * Bot layers (check(), before validation):
 *   - Honeypot: a hidden field people never see; filled in = bot.
 *   - Time trap: a signed timestamp; sent within MIN_SECONDS of loading = bot. Refreshed by
 *     AJAX on page load so cached pages still carry a fresh time.
 *   - Cloudflare Turnstile / Google reCAPTCHA (per-form switch). A failed check shows an
 *     error so a real person can retry; reCAPTCHA v3 low scores count as spam.
 *
 * Content layer (content_check(), after validation): for people or bots that pass the
 * above, e.g. SEO / web-design solicitations. Keywords, links, throwaway email domains,
 * countries. Caught messages are saved as spam and look like a normal success.
 *
 * Whatever flags a submission sets self::$reason, which is saved with the spam entry.
 */
class Spiral_Forms_Spam {

	const HONEYPOT    = 'sf_website_url';
	const MIN_SECONDS = 3; // Faster than this is a bot.

	/** Why the last check() / content_check() flagged spam. */
	public static $reason = '';

	/** Default blocklist: solicitation spam (SEO, web design, marketing). One per line. */
	const DEFAULT_KEYWORDS = "SEO\nsearch engine optimization\nsearch engine optimisation\nrank on Google\nranking on Google\nfirst page of Google\npage 1 of Google\ntop of Google\nGoogle ranking\nwebsite redesign\nredesign your website\nweb design services\nweb development services\nwebsite development services\nbacklinks\nbacklink\nguest post\nguest posting\nlink building\nlead generation\ngenerate more leads\noutsource\noutsourcing\ndigital marketing agency\ndigital marketing services\nsocial media marketing\nmarketing agency\napp development\nmobile app development\nwhite label\nwhite-label\ndomain authority\norganic traffic\nboost your traffic\nincrease your traffic\nmore traffic to your website\nsales funnel\nvirtual assistant\ntop 3 on Google\ntop three on Google\nGoogle Maps ranking\nGoogle Maps rankings\nuntil you rank\nrank higher on Google\nAI search\nChatGPT ranking\nChatGPT rankings\nshow up on ChatGPT\nshow up in ChatGPT\ncrypto\nbitcoin\ncasino\nsee your number\nqualify for up to\npre-approved\npre-settlement funding\nlitigation funding\ncase funding\nmerchant cash advance\nworking capital\nbusiness funding\nline of credit\nheylending\nsigned case\nsigned cases\nper signed case\nretainer already signed\ncase acquisition\npay per lead\npay-per-lead\nexclusive leads\nqualified leads\npersonal injury leads\nmedical record review\nmedical records review\nmedical chronology\nmedical chronologies\nsettlement demand letters\ncomplimentary case review\nAI visibility\nAI Overviews\ngenerative engine optimization\nanswer engine optimization\nLLM visibility\nshow up more often\ncalendly.com\nhere's my calendar\nbook a call\nwould a quick look\nwould it be okay for us to email";

	/**
	 * Phrases added in later versions. Sites that saved their own list get these merged in
	 * once on upgrade (Spiral_Forms_Install::merge_new_keywords), so updates still reach them.
	 * Key = keyword revision; bump it and add a row when adding defaults.
	 */
	const ADDED_KEYWORDS = array(
		1 => "see your number\nqualify for up to\npre-approved\npre-settlement funding\nlitigation funding\ncase funding\nmerchant cash advance\nworking capital\nbusiness funding\nline of credit\nheylending\nsigned case\nsigned cases\nper signed case\nretainer already signed\ncase acquisition\npay per lead\npay-per-lead\nexclusive leads\nqualified leads\npersonal injury leads\nmedical record review\nmedical records review\nmedical chronology\nmedical chronologies\nsettlement demand letters\ncomplimentary case review\nAI visibility\nAI Overviews\ngenerative engine optimization\nanswer engine optimization\nLLM visibility\nshow up more often\ncalendly.com\nhere's my calendar\nbook a call\nwould a quick look\nwould it be okay for us to email",
	);

	/** Default throwaway-email domains. Free mail (gmail, etc.) is NOT blocked by default. */
	const DEFAULT_EMAIL_DOMAINS = "mailinator.com\nguerrillamail.com\nguerrillamail.net\nsharklasers.com\ngrr.la\n10minutemail.com\ntempmail.com\ntemp-mail.org\nthrowawaymail.com\nyopmail.com\ntrashmail.com\ngetnada.com\nmaildrop.cc\ndispostable.com\nfakeinbox.com\nmohmal.com\nemailondeck.com\nmintemail.com\nspamgourmet.com\ntempr.email";

	public static function init() {
		add_action( 'wp_ajax_spiral_forms_token', array( __CLASS__, 'ajax_token' ) );
		add_action( 'wp_ajax_nopriv_spiral_forms_token', array( __CLASS__, 'ajax_token' ) );
	}

	/* ------------------------------------------------------------------ */
	/* CAPTCHA provider                                                    */
	/* ------------------------------------------------------------------ */

	public static function provider() {
		$s = Spiral_Forms_Settings::all();
		$p = $s['captcha_provider'];
		if ( 'turnstile' === $p && $s['turnstile_site_key'] && $s['turnstile_secret_key'] ) {
			return 'turnstile';
		}
		if ( 'recaptcha' === $p && $s['recaptcha_site_key'] && $s['recaptcha_secret_key'] ) {
			return 'recaptcha';
		}
		return 'none';
	}

	/** The site CAPTCHA, if this form uses it (per-form switch, on by default). */
	public static function form_provider( $form ) {
		if ( is_array( $form ) && isset( $form['settings']['use_captcha'] ) && empty( $form['settings']['use_captcha'] ) ) {
			return 'none';
		}
		return self::provider();
	}

	/**
	 * Markup injected into every form.
	 *
	 * @param array|int $form Form array (or ID, for older callers).
	 */
	public static function render_fields( $form ) {
		if ( ! is_array( $form ) ) {
			$form = Spiral_Forms_Forms::get( (int) $form );
		}
		$html  = '<div class="sf-hp" aria-hidden="true"><label>' . esc_html__( 'Leave this field empty', 'spiral-forms' )
			. '<input type="text" name="' . esc_attr( self::HONEYPOT ) . '" value="" tabindex="-1" autocomplete="off"></label></div>';
		$html .= '<input type="hidden" name="sf_ts" class="sf-ts" value="' . esc_attr( self::sign_time( time() ) ) . '">';

		$s = Spiral_Forms_Settings::all();
		switch ( self::form_provider( $form ) ) {
			case 'turnstile':
				wp_enqueue_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
				$html .= '<div class="sf-captcha cf-turnstile" data-sitekey="' . esc_attr( $s['turnstile_site_key'] ) . '"></div>';
				break;
			case 'recaptcha':
				if ( 'v3' === $s['recaptcha_type'] ) {
					wp_enqueue_script( 'google-recaptcha', 'https://www.google.com/recaptcha/api.js?render=' . rawurlencode( $s['recaptcha_site_key'] ), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
					$html .= '<input type="hidden" name="g-recaptcha-response" class="sf-recaptcha-v3" data-sitekey="' . esc_attr( $s['recaptcha_site_key'] ) . '" value="">';
				} else {
					wp_enqueue_script( 'google-recaptcha', 'https://www.google.com/recaptcha/api.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
					$html .= '<div class="sf-captcha g-recaptcha" data-sitekey="' . esc_attr( $s['recaptcha_site_key'] ) . '"></div>';
				}
				break;
		}
		return $html;
	}

	/**
	 * Timestamp signed with the site salt so bots can't forge it. Avoids nonces,
	 * which break on cached pages after 12–24h.
	 */
	private static function sign_time( $ts ) {
		return $ts . '.' . substr( hash_hmac( 'sha256', (string) $ts, wp_salt( 'nonce' ) ), 0, 16 );
	}

	/** Fresh signed timestamp (assets/js/forms.js swaps it in on page load). */
	public static function ajax_token() {
		nocache_headers();
		wp_send_json_success( array( 'ts' => self::sign_time( time() ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Bot checks                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array      $post Submitted data.
	 * @param array|null $form The form (for its CAPTCHA switch).
	 * @return true|string True when OK, 'spam' (see self::$reason), or an error message to show.
	 */
	public static function check( array $post, $form = null ) {
		self::$reason = '';

		if ( ! empty( $post[ self::HONEYPOT ] ) ) {
			return self::flag( __( 'Hidden honeypot field was filled in', 'spiral-forms' ) );
		}

		$ts_raw = isset( $post['sf_ts'] ) ? (string) $post['sf_ts'] : '';
		$parts  = explode( '.', $ts_raw );
		if ( 2 !== count( $parts ) || ! hash_equals( self::sign_time( (int) $parts[0] ), $ts_raw ) ) {
			return self::flag( __( 'Missing or forged form timestamp', 'spiral-forms' ) );
		}
		$elapsed = time() - (int) $parts[0];
		if ( $elapsed < self::MIN_SECONDS ) {
			/* translators: %d: seconds */
			return self::flag( sprintf( __( 'Sent too fast (%d s after the page loaded)', 'spiral-forms' ), max( 0, $elapsed ) ) );
		}

		$s = Spiral_Forms_Settings::all();
		switch ( self::form_provider( $form ) ) {
			case 'turnstile':
				$res = self::verify_remote(
					'https://challenges.cloudflare.com/turnstile/v0/siteverify',
					$s['turnstile_secret_key'],
					$post['cf-turnstile-response'] ?? ''
				);
				break;
			case 'recaptcha':
				$res = self::verify_remote(
					'https://www.google.com/recaptcha/api/siteverify',
					$s['recaptcha_secret_key'],
					$post['g-recaptcha-response'] ?? ''
				);
				// v3: a valid token with a low score is a probable bot. Keep it as spam
				// (reviewable) rather than showing a real person an error they can't fix.
				if ( ! empty( $res['success'] ) && 'v3' === $s['recaptcha_type'] && isset( $res['score'] ) && (float) $res['score'] < (float) $s['recaptcha_threshold'] ) {
					/* translators: %s: score */
					return self::flag( sprintf( __( 'Low reCAPTCHA v3 score (%s)', 'spiral-forms' ), $res['score'] ) );
				}
				break;
			default:
				return true;
		}

		if ( ! empty( $res['_unreachable'] ) ) {
			// Cloudflare/Google didn't answer. Don't punish visitors for an outage if the site
			// chose "allow"; otherwise ask them to retry. Either way, note it in the log.
			self::log( 'CAPTCHA service unreachable: ' . $res['_unreachable'] );
			if ( ! empty( $s['captcha_fail_open'] ) ) {
				return true;
			}
			return __( 'Our spam check is temporarily unavailable. Please wait a moment and try again.', 'spiral-forms' );
		}
		return ! empty( $res['success'] ) ? true : __( 'Please complete the anti-spam check and try again.', 'spiral-forms' );
	}

	private static function flag( $reason ) {
		self::$reason = (string) $reason;
		return 'spam';
	}

	/** Hard bot failures (honeypot, time trap, low v3 score): keep as spam or drop? */
	public static function keep_bot_spam() {
		return 'drop' !== Spiral_Forms_Settings::get( 'bot_spam_action' );
	}

	/**
	 * @return array Response body, or array( '_unreachable' => reason ) when the service failed.
	 */
	private static function verify_remote( $url, $secret, $token ) {
		if ( '' === (string) $token ) {
			return array();
		}
		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => $secret,
					'response' => sanitize_text_field( $token ),
					'remoteip' => Spiral_Forms_Submission::client_ip(),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( '_unreachable' => $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 500 || ! is_array( $body ) ) {
			return array( '_unreachable' => 'HTTP ' . $code );
		}
		return $body;
	}

	/* ------------------------------------------------------------------ */
	/* Content filter                                                      */
	/* ------------------------------------------------------------------ */

	/** Lines of a textarea setting (trimmed, lower-case, no blanks or # comments). */
	public static function lines( $text ) {
		$out = array();
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$line = trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( $line ) : strtolower( $line ) );
			if ( '' !== $line && '#' !== $line[0] ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Check a valid submission's content.
	 *
	 * @param array $data Field id => { id, label, type, value } (visible fields).
	 * @return string Reason when it's spam, '' when it's fine.
	 */
	public static function content_check( array $form, array $data ) {
		self::$reason = '';
		$s            = Spiral_Forms_Settings::all();
		if ( empty( $s['filter_enabled'] ) || ( isset( $form['settings']['spam_filter'] ) && empty( $form['settings']['spam_filter'] ) ) ) {
			return '';
		}

		$text   = array();
		$emails = array();
		foreach ( $data as $d ) {
			$type = (string) ( $d['type'] ?? '' );
			if ( in_array( $type, array( 'file', 'stripe_card', 'payment_single', 'captcha' ), true ) ) {
				continue;
			}
			$value = is_array( $d['value'] ?? '' ) ? implode( ' ', array_filter( (array) $d['value'], 'is_scalar' ) ) : (string) ( $d['value'] ?? '' );
			if ( 'email' === $type ) {
				$emails[] = $value;
				continue;
			}
			$text[] = $value;
		}
		$body = implode( "\n", $text );

		// 1. Keywords / phrases (case-insensitive, whole words: "SEO" doesn't match "seoul").
		foreach ( self::lines( $s['filter_keywords'] ) as $phrase ) {
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $phrase, '/' ) . '(?![\p{L}\p{N}])/iu';
			if ( preg_match( $pattern, $body ) ) {
				/* translators: %s: blocked word or phrase */
				return self::$reason = sprintf( __( 'Blocked word or phrase: "%s"', 'spiral-forms' ), $phrase );
			}
		}

		// 2. Links.
		$limit = (int) $s['filter_max_links'];
		if ( $limit >= 0 ) {
			$links = preg_match_all( '~(?:https?://|\bwww\.)\S+~i', $body );
			if ( $links > $limit ) {
				/* translators: %d: number of links */
				return self::$reason = sprintf( _n( 'Contains %d link', 'Contains %d links', $links, 'spiral-forms' ), $links );
			}
		}

		// 3. Throwaway email domains (the domain or any subdomain of it).
		$blocked = self::lines( $s['filter_email_domains'] );
		foreach ( $emails as $e ) {
			$domain = strtolower( (string) substr( strrchr( $e, '@' ), 1 ) );
			foreach ( $blocked as $b ) {
				$b = ltrim( $b, '@.' );
				if ( '' !== $domain && ( $domain === $b || substr( $domain, -strlen( '.' . $b ) ) === '.' . $b ) ) {
					/* translators: %s: email domain */
					return self::$reason = sprintf( __( 'Blocked email domain: %s', 'spiral-forms' ), $domain );
				}
			}
		}

		// 4. Country, from Cloudflare's CF-IPCountry header (only when the site is behind Cloudflare).
		$mode = (string) $s['filter_country_mode'];
		if ( 'off' !== $mode && ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$country = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) );
			$codes   = array_map( 'strtoupper', preg_split( '/[\s,]+/', (string) $s['filter_countries'], -1, PREG_SPLIT_NO_EMPTY ) );
			if ( $codes && preg_match( '/^[A-Z]{2}$/', $country ) ) {
				$listed = in_array( $country, $codes, true );
				if ( ( 'block' === $mode && $listed ) || ( 'allow' === $mode && ! $listed ) ) {
					/* translators: %s: two-letter country code */
					return self::$reason = sprintf( __( 'Sent from a blocked country (%s)', 'spiral-forms' ), $country );
				}
			}
		}

		return '';
	}

	private static function log( $msg ) {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[Spiral Forms] ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
