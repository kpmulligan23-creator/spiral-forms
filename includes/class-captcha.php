<?php
defined( 'ABSPATH' ) || exit;

/**
 * Custom Captcha field: a math question ("8 + 12 = ?") or an admin-written question & answer.
 *
 * The answer never appears in the page. The form carries a signed token:
 *   base64url( {form, field, exp, nonce} ) . "." . HMAC( payload | normalized answer, wp_salt )
 * so the server can check the visitor's answer without storing anything, and a bot can't
 * work the answer out from the HTML. Tokens expire, and each one works once.
 *
 * Cached pages: the question in the HTML could be hours old, so assets/js/forms.js asks
 * for a fresh one (spiral_forms_captcha) when the page loads and after a failed submit.
 */
class Spiral_Forms_Captcha {

	const TTL = 2 * HOUR_IN_SECONDS;

	public static function init() {
		add_action( 'wp_ajax_spiral_forms_captcha', array( __CLASS__, 'ajax_refresh' ) );
		add_action( 'wp_ajax_nopriv_spiral_forms_captcha', array( __CLASS__, 'ajax_refresh' ) );
	}

	/** Question & answer pairs from the field setting ("Question | Answer" per line). */
	public static function qa_pairs( array $f ) {
		$pairs = array();
		foreach ( (array) ( $f['qa'] ?? array() ) as $p ) {
			$p = (array) $p;
			$q = trim( (string) ( $p['q'] ?? '' ) );
			$a = trim( (string) ( $p['a'] ?? '' ) );
			if ( '' !== $q && '' !== $a ) {
				$pairs[] = array(
					'q' => $q,
					'a' => $a,
				);
			}
		}
		return $pairs;
	}

	/**
	 * A new challenge for a field.
	 *
	 * @return array { question: string, token: string }
	 */
	public static function challenge( $form_id, array $f ) {
		$pairs = self::qa_pairs( $f );
		if ( 'qa' === ( $f['captcha_type'] ?? 'math' ) && $pairs ) {
			$pair     = $pairs[ random_int( 0, count( $pairs ) - 1 ) ];
			$question = $pair['q'];
			$answer   = $pair['a'];
		} else {
			list( $question, $answer ) = self::math();
		}
		$payload = self::b64( wp_json_encode( array( 'f' => (int) $form_id, 'i' => (string) $f['id'], 'e' => time() + self::TTL, 'n' => wp_generate_password( 12, false ) ) ) );
		return array(
			'question' => $question,
			'token'    => $payload . '.' . self::sign( $payload, $answer ),
		);
	}

	/** Random sum: +, − (never negative) or × (small numbers). */
	private static function math() {
		switch ( random_int( 0, 2 ) ) {
			case 0:
				$a = random_int( 1, 20 );
				$b = random_int( 1, 20 );
				return array( "$a + $b =", (string) ( $a + $b ) );
			case 1:
				$a = random_int( 5, 20 );
				$b = random_int( 1, $a - 1 );
				return array( "$a − $b =", (string) ( $a - $b ) );
			default:
				$a = random_int( 2, 9 );
				$b = random_int( 2, 9 );
				return array( "$a × $b =", (string) ( $a * $b ) );
		}
	}

	/**
	 * Check a submitted answer.
	 *
	 * @return string '' when correct, otherwise an error message.
	 */
	public static function verify( $form_id, array $f, $answer, $token ) {
		$wrong = __( 'That answer isn\'t right. Please try the new question.', 'spiral-forms' );
		if ( '' === trim( (string) $answer ) ) {
			return __( 'Please answer the question.', 'spiral-forms' );
		}
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) ) {
			return $wrong;
		}
		$data = json_decode( (string) self::unb64( $parts[0] ), true );
		if ( ! is_array( $data ) || (int) ( $data['f'] ?? 0 ) !== (int) $form_id || ( $data['i'] ?? '' ) !== (string) $f['id'] ) {
			return $wrong;
		}
		if ( (int) ( $data['e'] ?? 0 ) < time() ) {
			return __( 'The question expired. Please answer the new one.', 'spiral-forms' );
		}
		if ( ! hash_equals( self::sign( $parts[0], (string) $answer ), $parts[1] ) ) {
			return $wrong;
		}
		// One use per token: stops a bot replaying one solved question many times.
		$used = 'sf_cap_' . md5( (string) $data['n'] );
		if ( get_transient( $used ) ) {
			return __( 'The question expired. Please answer the new one.', 'spiral-forms' );
		}
		set_transient( $used, 1, self::TTL );
		return '';
	}

	private static function sign( $payload, $answer ) {
		return hash_hmac( 'sha256', $payload . '|' . self::normalize( $answer ), wp_salt( 'nonce' ) . 'spiral-captcha' );
	}

	/** Case, spacing and minus-sign differences don't count ("  Blue " = "blue"). */
	private static function normalize( $s ) {
		$s = str_replace( array( '−', '–', '—' ), '-', (string) $s );
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
		return trim( preg_replace( '/\s+/', ' ', $s ) );
	}

	private static function b64( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	private static function unb64( $s ) {
		return base64_decode( strtr( (string) $s, '-_', '+/' ), true );
	}

	/** GET a fresh question (cached pages, retries). */
	public static function ajax_refresh() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only.
		$form = Spiral_Forms_Forms::get( absint( $_GET['form'] ?? 0 ) );
		$fid  = sanitize_key( wp_unslash( $_GET['field'] ?? '' ) );
		// phpcs:enable
		nocache_headers();
		foreach ( (array) ( $form['fields'] ?? array() ) as $f ) {
			if ( 'captcha' === $f['type'] && $f['id'] === $fid ) {
				wp_send_json_success( self::challenge( $form['id'], $f ) );
			}
		}
		wp_send_json_error( null, 404 );
	}
}
