<?php
defined( 'ABSPATH' ) || exit;

/**
 * Global plugin settings (stored in one option).
 */
class Spiral_Forms_Settings {

	const OPTION = 'spiral_forms_settings';

	public static function defaults() {
		return array(
			'captcha_provider'     => 'none', // none | turnstile | recaptcha.
			'turnstile_site_key'   => '',
			'turnstile_secret_key' => '',
			'recaptcha_site_key'   => '',
			'recaptcha_secret_key' => '',
			'recaptcha_type'       => 'v2', // v2 (checkbox) | v3 (invisible, score).
			'recaptcha_threshold'  => 0.5,
			'github_token'         => '',
			'load_css'             => 1,
			'stripe_mode'          => 'test', // test | live.
			'stripe_test_pk'       => '',
			'stripe_test_sk'       => '',
			'stripe_live_pk'       => '',
			'stripe_live_sk'       => '',
			'stripe_webhook_secret' => '',
			'stripe_currency'      => 'usd',
			// Spam suite.
			'captcha_fail_open'    => 0,      // CAPTCHA service down: 0 = ask to retry, 1 = let it through.
			'bot_spam_action'      => 'keep', // Honeypot / time trap / low v3 score: keep (Spam folder) | drop.
			'spam_retention_days'  => 30,
			'filter_enabled'       => 1,
			'filter_keywords'      => Spiral_Forms_Spam::DEFAULT_KEYWORDS,
			'filter_max_links'     => 2,      // Flag messages with more links than this. -1 = off, 0 = any link.
			'filter_email_domains' => Spiral_Forms_Spam::DEFAULT_EMAIL_DOMAINS,
			'filter_country_mode'  => 'off',  // off | block (listed countries) | allow (only listed countries).
			'filter_countries'     => '',
			'mailchimp_api_key'    => '',
		);
	}

	public static function all() {
		$all = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		// Turnstile keys in wp-config.php override the settings page (copy-paste rollout).
		if ( self::turnstile_from_config() ) {
			$all['turnstile_site_key']   = (string) SPIRAL_FORMS_TURNSTILE_SITE_KEY;
			$all['turnstile_secret_key'] = (string) SPIRAL_FORMS_TURNSTILE_SECRET_KEY;
			if ( 'recaptcha' !== $all['captcha_provider'] ) {
				$all['captcha_provider'] = 'turnstile';
			}
		}
		return $all;
	}

	/** True when both Turnstile keys are defined in wp-config.php. */
	public static function turnstile_from_config() {
		return defined( 'SPIRAL_FORMS_TURNSTILE_SITE_KEY' ) && SPIRAL_FORMS_TURNSTILE_SITE_KEY
			&& defined( 'SPIRAL_FORMS_TURNSTILE_SECRET_KEY' ) && SPIRAL_FORMS_TURNSTILE_SECRET_KEY;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * The GitHub token can also be defined in wp-config.php so it never lives in the DB.
	 */
	public static function github_token() {
		if ( defined( 'SPIRAL_FORMS_GITHUB_TOKEN' ) && SPIRAL_FORMS_GITHUB_TOKEN ) {
			return SPIRAL_FORMS_GITHUB_TOKEN;
		}
		return (string) self::get( 'github_token' );
	}
}
