<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stripe payments: one-time card payments through PaymentIntents.
 *
 * Flow:
 *   1. The browser collects the card in Stripe's Payment Element (assets/js/stripe.js) and
 *      turns it into a PaymentMethod (pm_…). Card numbers never touch this server.
 *   2. The form posts as usual with sf_payment_method. Spiral_Forms_Submission::process()
 *      validates every field and runs the spam checks first, then calls charge(), which
 *      creates and confirms a PaymentIntent for the amount worked out here, on the server,
 *      from the form definition (never from the browser).
 *   3. If the bank asks for 3-D Secure, the submission is parked in a transient and the
 *      browser shows Stripe's verification step, then calls spiral_forms_payment_complete.
 *      complete() re-reads the PaymentIntent from Stripe and only then saves the entry and
 *      sends the emails. The optional webhook does the same if the visitor closes the tab.
 *
 * Every finalize goes through claim(), keyed on the token stored in the PaymentIntent's
 * metadata, so a payment can never create two entries (double clicks, retries, webhook +
 * browser racing each other). The idempotency key on create means a retried request can
 * never charge twice either.
 */
class Spiral_Forms_Payments {

	const API               = 'https://api.stripe.com/v1/';
	const MIN_CENTS         = 50;
	const MAX_CENTS         = 99999999;
	const ATTEMPTS_PER_HOUR = 10;
	const DECLINES_PER_HOUR = 25; // Per form. Card-testing bots cause bursts of declines.
	const PENDING_TTL       = HOUR_IN_SECONDS;

	/** Supported currencies (all two-decimal) => symbol. */
	const CURRENCIES = array(
		'usd' => '$',
		'cad' => 'CA$',
		'aud' => 'A$',
		'eur' => '€',
		'gbp' => '£',
	);

	public static function init() {
		add_action( 'wp_ajax_spiral_forms_payment_complete', array( __CLASS__, 'ajax_complete' ) );
		add_action( 'wp_ajax_nopriv_spiral_forms_payment_complete', array( __CLASS__, 'ajax_complete' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_webhook' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function mode() {
		return 'live' === Spiral_Forms_Settings::get( 'stripe_mode' ) ? 'live' : 'test';
	}

	public static function publishable_key() {
		return (string) Spiral_Forms_Settings::get( 'stripe_' . self::mode() . '_pk' );
	}

	private static function secret_key() {
		return (string) Spiral_Forms_Settings::get( 'stripe_' . self::mode() . '_sk' );
	}

	public static function is_ready() {
		return '' !== self::publishable_key() && '' !== self::secret_key();
	}

	public static function currency() {
		$c = strtolower( (string) Spiral_Forms_Settings::get( 'stripe_currency' ) );
		return isset( self::CURRENCIES[ $c ] ) ? $c : 'usd';
	}

	public static function symbol( $currency = '' ) {
		$currency = $currency ? strtolower( $currency ) : self::currency();
		return self::CURRENCIES[ $currency ] ?? strtoupper( $currency ) . ' ';
	}

	public static function format( $cents, $currency = '' ) {
		return self::symbol( $currency ) . number_format_i18n( (int) $cents / 100, 2 );
	}

	/** "100", "$100.00", "1,250.5" → cents. Returns -1 when it isn't a number. */
	public static function to_cents( $amount ) {
		$clean = preg_replace( '/[^0-9.]/', '', (string) $amount );
		if ( '' === $clean || ! is_numeric( $clean ) ) {
			return -1;
		}
		return (int) round( (float) $clean * 100 );
	}

	public static function webhook_url() {
		return rest_url( 'spiral-forms/v1/stripe' );
	}

	/* ------------------------------------------------------------------ */
	/* Form helpers                                                        */
	/* ------------------------------------------------------------------ */

	/** The form's card field, or null. Only the first one counts. */
	public static function card_field( array $form ) {
		foreach ( $form['fields'] as $f ) {
			if ( 'stripe_card' === $f['type'] ) {
				return $f;
			}
		}
		return null;
	}

	/** Price of one Payment Item field in cents (fixed price; user amounts use their value). */
	public static function item_cents( array $f, $value = '' ) {
		if ( 'user' === $f['format'] ) {
			return max( 0, self::to_cents( $value ) );
		}
		return max( 0, self::to_cents( $f['price'] ) );
	}

	/**
	 * Total due, in cents, from the visible Payment Items.
	 *
	 * @param array $values  field id => sanitized value.
	 * @param array $visible field ids that passed the show/hide rules.
	 */
	public static function total( array $form, array $values, array $visible ) {
		$total = 0;
		foreach ( $form['fields'] as $f ) {
			if ( 'payment_single' === $f['type'] && in_array( $f['id'], $visible, true ) ) {
				$total += self::item_cents( $f, $values[ $f['id'] ] ?? '' );
			}
		}
		return $total;
	}

	/* ------------------------------------------------------------------ */
	/* Charging                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Create + confirm a PaymentIntent.
	 *
	 * @param array $data  Submission data (id => {id,label,type,value}) — visible fields only.
	 * @return array { status: paid|action|error, message?, field?, intent?, token? }
	 */
	public static function charge( array $form, array $data, array $post, $total, array $meta ) {
		$card = self::card_field( $form );
		$fid  = $card ? $card['id'] : '_form';

		if ( ! self::is_ready() ) {
			return self::error( __( 'Online payments are not available right now. Please contact us to pay.', 'spiral-forms' ) );
		}
		if ( $total < self::MIN_CENTS || $total > self::MAX_CENTS ) {
			/* translators: %s: minimum amount */
			return self::error( sprintf( __( 'The amount must be at least %s.', 'spiral-forms' ), self::format( self::MIN_CENTS ) ), $fid );
		}
		$pm = isset( $post['sf_payment_method'] ) ? sanitize_text_field( (string) $post['sf_payment_method'] ) : '';
		if ( ! preg_match( '/^pm_[A-Za-z0-9_]{6,}$/', $pm ) ) {
			return self::error( __( 'Please enter your card details.', 'spiral-forms' ), $fid );
		}
		// One ID per form visit (made in the browser), so a retry after a lost connection is
		// recognised: we ask Stripe what happened to the earlier attempt instead of charging again.
		// (The idempotency key alone can't do this: every retry brings a new PaymentMethod.)
		$attempt = isset( $post['sf_attempt'] ) ? strtolower( preg_replace( '/[^A-Za-z0-9]/', '', (string) $post['sf_attempt'] ) ) : '';
		if ( strlen( $attempt ) < 16 || strlen( $attempt ) > 64 ) {
			return self::error( __( 'Please reload the page and try again. You have not been charged.', 'spiral-forms' ), $fid );
		}
		$akey = 'sf_pay_att_' . md5( $form['id'] . '|' . $attempt );
		$prev = self::previous_attempt( $akey, $attempt, $fid );
		if ( null !== $prev ) {
			return $prev;
		}

		if ( ! self::allow_attempt( $meta['ip'] ?? '' ) ) {
			return self::error( __( 'Too many payment attempts. Please wait a while and try again.', 'spiral-forms' ), $fid );
		}
		if ( ! self::declines_ok( $form['id'] ) ) {
			return self::error( __( 'Online payments on this form are paused for a little while because of unusual activity. Please try again later or contact us.', 'spiral-forms' ), $fid );
		}

		$token = strtolower( wp_generate_password( 24, false ) );
		$body  = array(
			'amount'                 => (int) $total,
			'currency'               => self::currency(),
			'payment_method'         => $pm,
			'payment_method_types'   => array( 'card' ),
			'confirm'                => 'true',
			'description'            => self::description( $form ),
			'expand'                 => array( 'payment_method' ),
			'metadata'               => array(
				'sf_token'   => $token,
				'sf_attempt' => $attempt,
				'sf_form_id' => (string) $form['id'],
				'sf_form'    => mb_substr( (string) $form['title'], 0, 400 ),
				'sf_site'    => home_url( '/' ),
			),
		);
		foreach ( $data as $d ) {
			if ( 'name' === $d['type'] && empty( $body['metadata']['name'] ) && is_string( $d['value'] ) && '' !== $d['value'] ) {
				$body['metadata']['name'] = mb_substr( $d['value'], 0, 400 );
			}
			if ( 'email' === $d['type'] && empty( $body['metadata']['email'] ) && is_email( $d['value'] ) ) {
				$body['metadata']['email'] = $d['value'];
			}
		}
		$receipt = (string) ( $form['settings']['payment_receipt_field'] ?? '' );
		if ( $receipt && isset( $data[ $receipt ] ) && is_email( $data[ $receipt ]['value'] ) ) {
			$body['receipt_email'] = $data[ $receipt ]['value'];
		}

		// Same card details + same amount on the same form = same request, so a retried or
		// double-sent submission returns the original PaymentIntent instead of charging again.
		$idem = 'sf_' . md5( $pm . '|' . $total . '|' . $form['id'] );

		// Mark the attempt as in flight *before* calling Stripe: if this request dies mid-way,
		// a retry knows to check first.
		set_transient( $akey, array( 't' => time(), 'intent' => '' ), DAY_IN_SECONDS );
		$res = self::api( 'POST', 'payment_intents', $body, $idem );

		if ( is_wp_error( $res ) ) {
			$data = (array) $res->get_error_data();
			if ( 'card_error' === ( $data['type'] ?? '' ) ) {
				delete_transient( $akey ); // Definitely declined: nothing was charged.
				self::count_decline( $form['id'] );
			}
			// Any other error: outcome unknown, so the in-flight marker stays and a retry checks Stripe.
			return self::api_error( $res, $fid );
		}
		set_transient( $akey, array( 't' => time(), 'intent' => (string) ( $res['id'] ?? '' ) ), DAY_IN_SECONDS );
		$out = self::result( $res, $fid );
		if ( 'error' === $out['status'] ) {
			delete_transient( $akey );
			self::count_decline( $form['id'] );
		}
		return $out;
	}

	/**
	 * If this form visit already sent a payment, return its outcome instead of charging again.
	 *
	 * @return array|null A charge() result, or null when it's safe to charge.
	 */
	private static function previous_attempt( $akey, $attempt, $fid ) {
		$prev = get_transient( $akey );
		if ( ! is_array( $prev ) ) {
			return null;
		}
		$intent = (string) ( $prev['intent'] ?? '' );
		if ( '' === $intent ) {
			// The earlier request never told us its result. Stripe's search can lag ~1 minute.
			if ( time() - (int) ( $prev['t'] ?? 0 ) < 60 ) {
				return self::error( __( 'Your previous payment attempt is still being checked. Please wait a minute and press Submit again. You will not be charged twice.', 'spiral-forms' ), $fid );
			}
			$found = self::api( 'GET', 'payment_intents/search', array( 'query' => "metadata['sf_attempt']:'" . $attempt . "'", 'limit' => 5 ) );
			if ( is_wp_error( $found ) ) {
				self::log( 'Stripe search failed: ' . $found->get_error_message() );
				return self::error( __( 'We could not confirm your earlier payment attempt. Please contact us before trying again.', 'spiral-forms' ), $fid );
			}
			foreach ( (array) ( $found['data'] ?? array() ) as $pi ) {
				if ( in_array( $pi['status'] ?? '', array( 'succeeded', 'processing', 'requires_action' ), true ) ) {
					$intent = (string) $pi['id'];
					break;
				}
			}
			if ( '' === $intent ) {
				return null; // Nothing went through: charge normally.
			}
		}
		$pi = self::api( 'GET', 'payment_intents/' . rawurlencode( $intent ), array( 'expand' => array( 'payment_method' ) ) );
		if ( is_wp_error( $pi ) ) {
			self::log( 'Stripe error checking earlier attempt: ' . $pi->get_error_message() );
			return self::error( __( 'We could not confirm your earlier payment attempt yet. Please wait a moment and try again. You will not be charged twice.', 'spiral-forms' ), $fid );
		}
		if ( in_array( $pi['status'] ?? '', array( 'succeeded', 'processing', 'requires_action' ), true ) ) {
			return self::result( $pi, $fid ); // Same token as before, so the caller won't save it twice.
		}
		return null; // Earlier attempt failed (declined/cancelled): a new charge is fine.
	}

	private static function count_decline( $form_id ) {
		$key = 'sf_pay_dec_' . (int) $form_id;
		set_transient( $key, (int) get_transient( $key ) + 1, HOUR_IN_SECONDS );
	}

	private static function declines_ok( $form_id ) {
		$limit = (int) apply_filters( 'spiral_forms_payment_declines_per_hour', self::DECLINES_PER_HOUR, $form_id );
		return (int) get_transient( 'sf_pay_dec_' . (int) $form_id ) < $limit;
	}

	/** Turn a PaymentIntent into a charge() result. */
	private static function result( array $pi, $fid ) {
		$status = (string) ( $pi['status'] ?? '' );
		$token  = (string) ( $pi['metadata']['sf_token'] ?? '' );
		if ( in_array( $status, array( 'succeeded', 'processing' ), true ) ) {
			return array( 'status' => 'paid', 'intent' => $pi, 'token' => $token );
		}
		if ( 'requires_action' === $status && ! empty( $pi['client_secret'] ) ) {
			return array( 'status' => 'action', 'intent' => $pi, 'token' => $token );
		}
		$msg = $pi['last_payment_error']['message'] ?? __( 'Your card was declined. Please try another card.', 'spiral-forms' );
		return self::error( $msg, $fid );
	}

	private static function api_error( WP_Error $err, $fid ) {
		$data = (array) $err->get_error_data();
		if ( 'card_error' === ( $data['type'] ?? '' ) ) {
			return self::error( $err->get_error_message(), $fid ); // Stripe's card messages are written for customers.
		}
		self::log( 'Stripe error: ' . $err->get_error_message() );
		return self::error( __( 'We could not process your payment. You have not been charged. Please try again in a moment.', 'spiral-forms' ), $fid );
	}

	private static function error( $message, $field = '_form' ) {
		return array(
			'status'  => 'error',
			'message' => (string) $message,
			'field'   => $field,
		);
	}

	private static function description( array $form ) {
		$d = trim( (string) ( $form['settings']['payment_description'] ?? '' ) );
		return mb_substr( $d ? $d : $form['title'], 0, 500 );
	}

	/** Basic card-testing guard: limit charge attempts per IP. */
	private static function allow_attempt( $ip ) {
		$key = 'sf_pay_rl_' . md5( (string) $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= (int) apply_filters( 'spiral_forms_payment_attempts_per_hour', self::ATTEMPTS_PER_HOUR ) ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return true;
	}

	/** Compact record of a PaymentIntent kept with the entry. */
	public static function summary( array $pi ) {
		$pm   = is_array( $pi['payment_method'] ?? null ) ? $pi['payment_method'] : array();
		$card = (array) ( $pm['card'] ?? array() );
		return array(
			'gateway'  => 'stripe',
			'id'       => (string) ( $pi['id'] ?? '' ),
			'amount'   => (int) ( $pi['amount'] ?? 0 ),
			'currency' => (string) ( $pi['currency'] ?? self::currency() ),
			'status'   => (string) ( $pi['status'] ?? '' ),
			'mode'     => empty( $pi['livemode'] ) ? 'test' : 'live',
			'brand'    => (string) ( $card['brand'] ?? '' ),
			'last4'    => (string) ( $card['last4'] ?? '' ),
		);
	}

	/** One readable line for entries, emails and CSV: "Paid $100.00 · Visa •••• 4242 · pi_… (test)". */
	public static function describe( array $p ) {
		$parts   = array();
		$labels  = array(
			'succeeded'  => __( 'Paid', 'spiral-forms' ),
			'processing' => __( 'Processing', 'spiral-forms' ),
		);
		$label   = $labels[ $p['status'] ] ?? ucfirst( str_replace( '_', ' ', (string) $p['status'] ) );
		$parts[] = $label . ' ' . self::format( $p['amount'], $p['currency'] );
		if ( $p['last4'] ) {
			$parts[] = trim( ucfirst( $p['brand'] ) . ' •••• ' . $p['last4'] );
		}
		if ( $p['id'] ) {
			$parts[] = $p['id'] . ( 'test' === $p['mode'] ? ' (' . __( 'test mode', 'spiral-forms' ) . ')' : '' );
		}
		return implode( ' · ', $parts );
	}

	public static function dashboard_url( array $p ) {
		if ( empty( $p['id'] ) || 0 !== strpos( $p['id'], 'pi_' ) ) {
			return '';
		}
		return 'https://dashboard.stripe.com/' . ( 'test' === ( $p['mode'] ?? '' ) ? 'test/' : '' ) . 'payments/' . rawurlencode( $p['id'] );
	}

	/** Put the payment onto the card field's row. */
	public static function apply( array $data, $card_id, array $summary ) {
		if ( isset( $data[ $card_id ] ) ) {
			$data[ $card_id ]['value']   = self::describe( $summary );
			$data[ $card_id ]['payment'] = $summary;
		}
		return $data;
	}

	/* ------------------------------------------------------------------ */
	/* 3-D Secure: park, then complete                                     */
	/* ------------------------------------------------------------------ */

	public static function park( $token, array $pending ) {
		set_transient( 'sf_pay_' . $token, $pending, self::PENDING_TTL );
	}

	/**
	 * Finish a parked submission once Stripe says it's paid.
	 *
	 * @return array { success: bool, form?: array, message?: string, error?: string, field?: string }
	 */
	public static function complete( $token ) {
		$token = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $token ) );
		$done  = $token ? get_transient( 'sf_pay_done_' . $token ) : false;
		if ( is_array( $done ) ) {
			return array( 'success' => true ) + $done;
		}
		$p = $token ? get_transient( 'sf_pay_' . $token ) : false;
		if ( ! is_array( $p ) ) {
			return array(
				'success' => false,
				'error'   => __( 'This payment session expired. Please submit the form again.', 'spiral-forms' ),
			);
		}
		$form = Spiral_Forms_Forms::get( $p['form_id'] );
		$fid  = $p['card_id'] ?? '_form';
		$pi   = self::api( 'GET', 'payment_intents/' . rawurlencode( $p['intent_id'] ), array( 'expand' => array( 'payment_method' ) ) );
		if ( ! $form || is_wp_error( $pi ) ) {
			if ( is_wp_error( $pi ) ) {
				self::log( 'Stripe error on complete: ' . $pi->get_error_message() );
			}
			return array(
				'success' => false,
				'field'   => $fid,
				'error'   => __( 'We could not confirm your payment yet. Please wait a moment and try again — you will not be charged twice.', 'spiral-forms' ),
			);
		}
		// Must be the PaymentIntent we created for this submission, for the amount we set.
		if ( ( $pi['metadata']['sf_token'] ?? '' ) !== $token || (int) $pi['amount'] !== (int) $p['amount'] || strtolower( (string) $pi['currency'] ) !== $p['currency'] ) {
			self::log( 'PaymentIntent did not match parked submission ' . $token );
			return array(
				'success' => false,
				'field'   => $fid,
				'error'   => __( 'We could not confirm your payment. Please contact us.', 'spiral-forms' ),
			);
		}

		$status = (string) $pi['status'];
		if ( 'requires_action' === $status ) {
			return array(
				'success' => false,
				'field'   => $fid,
				'error'   => __( 'Please complete the card verification to finish your payment.', 'spiral-forms' ),
			);
		}
		if ( ! in_array( $status, array( 'succeeded', 'processing' ), true ) ) {
			// Verification failed or the card was declined after it: nothing was charged.
			delete_transient( 'sf_pay_' . $token );
			Spiral_Forms_Uploads::delete_entry_files( array( 'fields' => $p['data'] ) );
			return array(
				'success' => false,
				'field'   => $fid,
				'error'   => $pi['last_payment_error']['message'] ?? __( 'Your card could not be verified. You have not been charged. Please try again or use another card.', 'spiral-forms' ),
			);
		}

		if ( ! self::claim( $token ) ) {
			// The webhook (or another tab) is saving it right now.
			return array(
				'success' => true,
				'form'    => $form,
				'message' => $form['settings']['confirmation_message'],
			);
		}
		$summary = self::summary( $pi );
		$data    = self::apply( $p['data'], $fid, $summary );
		$message = Spiral_Forms_Submission::finalize( $form, $data, $p['meta'], $summary );
		delete_transient( 'sf_pay_' . $token );
		self::mark_done( $token, $form, $message );

		return array(
			'success' => true,
			'form'    => $form,
			'message' => $message,
		);
	}

	public static function ajax_complete() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public form on a cached page; the token is unguessable and the payment is re-checked with Stripe.
		$res = self::complete( isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '' );
		if ( ! $res['success'] ) {
			$field = $res['field'] ?? '_form';
			wp_send_json_error(
				array(
					'errors'  => array( $field => $res['error'] ),
					'message' => $res['error'],
				)
			);
		}
		if ( empty( $res['form'] ) ) {
			// Already finished earlier (e.g. by the webhook): show the stored outcome.
			wp_send_json_success( array_intersect_key( $res, array_flip( array( 'message', 'redirect' ) ) ) );
		}
		Spiral_Forms_Submission::send_success( $res['form'], $res['message'] );
	}

	/**
	 * Only one request may finalize a given payment. Returns false if another already did/is.
	 */
	public static function claim( $token ) {
		if ( ! $token || false !== get_transient( 'sf_pay_done_' . $token ) ) {
			return false;
		}
		// add_option() is a single INSERT on a unique key: atomic, unlike transients with an object cache.
		return add_option( 'sf_pay_lock_' . $token, time(), '', 'no' );
	}

	public static function mark_done( $token, array $form, $message ) {
		$s    = $form['settings'];
		$done = 'redirect' === $s['confirmation_type'] && $s['redirect_url']
			? array( 'redirect' => $s['redirect_url'] )
			: array( 'message' => wp_kses_post( wpautop( $message ) ) );
		set_transient( 'sf_pay_done_' . $token, $done, DAY_IN_SECONDS );
		delete_option( 'sf_pay_lock_' . $token );
	}

	/** The stored outcome for a payment that was already finalized, or null. */
	public static function done( $token ) {
		$d = $token ? get_transient( 'sf_pay_done_' . $token ) : false;
		return is_array( $d ) ? $d : null;
	}

	/* ------------------------------------------------------------------ */
	/* Webhook (backup for visitors who close the tab during 3-D Secure)   */
	/* ------------------------------------------------------------------ */

	public static function register_webhook() {
		register_rest_route(
			'spiral-forms/v1',
			'/stripe',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true', // Authenticated by the Stripe signature below.
			)
		);
	}

	public static function webhook( WP_REST_Request $req ) {
		$secret = (string) Spiral_Forms_Settings::get( 'stripe_webhook_secret' );
		if ( '' === $secret ) {
			return new WP_REST_Response( array( 'error' => 'not configured' ), 400 );
		}
		$payload = (string) $req->get_body();
		if ( ! self::verify_signature( $payload, (string) $req->get_header( 'stripe_signature' ), $secret ) ) {
			return new WP_REST_Response( array( 'error' => 'bad signature' ), 400 );
		}
		$event = json_decode( $payload, true );
		$obj   = (array) ( $event['data']['object'] ?? array() );
		if ( 'payment_intent.succeeded' === ( $event['type'] ?? '' ) && ! empty( $obj['metadata']['sf_token'] ) ) {
			$token = (string) $obj['metadata']['sf_token'];
			if ( get_transient( 'sf_pay_' . $token ) ) {
				self::complete( $token );
			}
		}
		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/** Stripe-Signature: t=TIMESTAMP,v1=HMAC_SHA256("TIMESTAMP.PAYLOAD") */
	public static function verify_signature( $payload, $header, $secret, $tolerance = 300 ) {
		$t   = 0;
		$sig = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$sig[] = $kv[1];
			}
		}
		if ( ! $t || ! $sig || abs( time() - $t ) > $tolerance ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $sig as $s ) {
			if ( hash_equals( $expected, $s ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Stripe API                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error Decoded response, or WP_Error with data { status, type, code }.
	 */
	public static function api( $method, $path, array $params = array(), $idempotency_key = '' ) {
		$headers = array(
			'Authorization' => 'Bearer ' . self::secret_key(),
			'Stripe-Version' => '2024-06-20',
		);
		$url  = self::API . ltrim( $path, '/' );
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => $headers,
		);
		if ( 'GET' === $method ) {
			$url = $params ? $url . '?' . self::encode( $params ) : $url;
		} else {
			$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
			$args['body']                    = self::encode( $params );
			if ( $idempotency_key ) {
				$args['headers']['Idempotency-Key'] = $idempotency_key;
			}
		}

		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sf_stripe_http', $res->get_error_message(), array( 'status' => 0, 'type' => 'http' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'sf_stripe_parse', 'Unexpected response from Stripe (HTTP ' . $code . ').', array( 'status' => $code, 'type' => 'api_error' ) );
		}
		if ( $code >= 400 || isset( $body['error'] ) ) {
			$e = (array) ( $body['error'] ?? array() );
			return new WP_Error(
				'sf_stripe',
				(string) ( $e['message'] ?? 'Stripe error (HTTP ' . $code . ').' ),
				array(
					'status' => $code,
					'type'   => (string) ( $e['type'] ?? '' ),
					'code'   => (string) ( $e['code'] ?? '' ),
				)
			);
		}
		return $body;
	}

	/** Stripe's form encoding: arrays as a[]=x (lists) and a[k]=v (maps). */
	private static function encode( array $params ) {
		return preg_replace( '/%5B\d+%5D=/', '%5B%5D=', http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) );
	}

	private static function log( $msg ) {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[Spiral Forms] ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
