<?php
defined( 'ABSPATH' ) || exit;

/**
 * Mailchimp: add form submitters to an audience (list).
 *
 * Per form (Settings → Mailchimp): audience, which field is the email, field → merge-field
 * mapping (FNAME, LNAME, BIRTHDAY, MMERGE5, …), tags, double opt-in, and an optional
 * consent checkbox that must be ticked. Runs only for real (non-spam) submissions, after
 * the entry is saved and emails are sent, so a Mailchimp problem never affects the visitor.
 * If Mailchimp can't be reached it retries once, 10 minutes later, from WP-Cron.
 * The outcome is stored on the entry and shown on the entry screen.
 *
 * API key: Spiral Forms → Settings, or SPIRAL_FORMS_MAILCHIMP_API_KEY in wp-config.php.
 */
class Spiral_Forms_Mailchimp {

	const RETRY_HOOK    = 'spiral_forms_mailchimp_retry';
	const BACKFILL_HOOK = 'spiral_forms_mailchimp_backfill';
	const BACKFILL_SIZE = 25; // Entries per minute.

	public static function init() {
		add_action( 'spiral_forms_submission_complete', array( __CLASS__, 'on_submission' ), 10, 4 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 10, 2 );
		add_action( 'wp_ajax_spiral_forms_mc_lists', array( __CLASS__, 'ajax_lists' ) );
		add_action( 'wp_ajax_spiral_forms_mc_fields', array( __CLASS__, 'ajax_fields' ) );
		add_action( self::BACKFILL_HOOK, array( __CLASS__, 'backfill_run' ) );
		add_action( 'admin_post_spiral_forms_mc_backfill', array( __CLASS__, 'backfill_start' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Backfill: imported entries whose old form never reached Mailchimp   */
	/* ------------------------------------------------------------------ */

	/** SQL condition (with %s placeholders) + its values: imported entries Avada failed to send, not yet sent by us. */
	private static function backfill_where() {
		return array(
			"status = '' AND meta LIKE %s AND meta NOT LIKE %s",
			array( '%"avada_mailchimp":{"status":"rejected"%', '%"mailchimp":%' ),
		);
	}

	public static function backfill_count( $form_id ) {
		global $wpdb;
		$table           = Spiral_Forms_Install::table();
		list( $w, $args ) = self::backfill_where();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND {$w}", array_merge( array( (int) $form_id ), $args ) ) ); // phpcs:ignore
	}

	public static function backfill_running( $form_id ) {
		return (bool) wp_next_scheduled( self::BACKFILL_HOOK, array( (int) $form_id ) );
	}

	public static function backfill_start() {
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		check_admin_referer( 'spiral_forms_mc_backfill_' . $form_id );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'spiral-forms' ) );
		}
		if ( ! self::backfill_running( $form_id ) ) {
			wp_schedule_single_event( time(), self::BACKFILL_HOOK, array( $form_id ) );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=spiral-forms-import#avada' ) );
		exit;
	}

	/** WP-Cron: send the next batch, then come back in a minute until none are left. */
	public static function backfill_run( $form_id ) {
		global $wpdb;
		$form = Spiral_Forms_Forms::get( $form_id );
		$mc   = self::sanitize( $form['settings']['mailchimp'] ?? array() );
		if ( ! $form || ! $mc['enabled'] || ! $mc['list_id'] || ! self::is_ready() ) {
			return;
		}
		$table = Spiral_Forms_Install::table();
		list( $w, $args ) = self::backfill_where();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE form_id = %d AND {$w} ORDER BY id LIMIT %d", array_merge( array( (int) $form_id ), $args, array( self::BACKFILL_SIZE ) ) ) ); // phpcs:ignore
		foreach ( (array) $ids as $id ) {
			$entry = Spiral_Forms_Entries::get( $id );
			$data  = array();
			foreach ( (array) ( $entry['fields'] ?? array() ) as $f ) {
				if ( isset( $f['id'] ) ) {
					$data[ $f['id'] ] = $f;
				}
			}
			$payload = self::build( $mc, $data );
			$result  = is_string( $payload ) ? array( 'status' => 'skipped', 'message' => $payload ) : self::send( $mc, $payload );
			if ( 'retry' === $result['status'] ) {
				break; // Mailchimp is having trouble: try this batch again next minute.
			}
			self::record( $id, $result );
		}
		if ( self::backfill_count( $form_id ) > 0 ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BACKFILL_HOOK, array( (int) $form_id ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function api_key() {
		if ( defined( 'SPIRAL_FORMS_MAILCHIMP_API_KEY' ) && SPIRAL_FORMS_MAILCHIMP_API_KEY ) {
			return (string) SPIRAL_FORMS_MAILCHIMP_API_KEY;
		}
		return (string) Spiral_Forms_Settings::get( 'mailchimp_api_key' );
	}

	public static function is_ready() {
		return (bool) self::datacenter();
	}

	/** Mailchimp keys end in the datacenter, e.g. "…-us21". */
	private static function datacenter() {
		return preg_match( '/-([a-z]{2,3}[0-9]{1,3})$/', self::api_key(), $m ) ? $m[1] : '';
	}

	public static function defaults() {
		return array(
			'enabled'       => 0,
			'list_id'       => '',
			'list_name'     => '',
			'email_field'   => '',
			'merge'         => array(), // [ { tag: FNAME, field: name } ].
			'tags'          => '',      // Comma separated.
			'double_optin'  => 0,
			'consent_field' => '',      // Only subscribe when this checkbox field has a value.
		);
	}

	/** Normalize a form's Mailchimp settings (also used to sanitize the builder's input). */
	public static function sanitize( $mc ) {
		$mc    = wp_parse_args( is_array( $mc ) ? $mc : array(), self::defaults() );
		$merge = array();
		foreach ( (array) $mc['merge'] as $row ) {
			$row   = (array) $row;
			$tag   = strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $row['tag'] ?? '' ) ) );
			$field = preg_replace( '/[^a-z0-9_\-.]/', '', strtolower( (string) ( $row['field'] ?? '' ) ) ); // "name.first" keeps its dot.
			if ( '' !== $tag && '' !== $field && 'EMAIL' !== $tag ) {
				$merge[] = array(
					'tag'   => substr( $tag, 0, 40 ),
					'field' => $field,
					'type'  => sanitize_key( (string) ( $row['type'] ?? '' ) ),
				);
			}
		}
		return array(
			'enabled'       => empty( $mc['enabled'] ) ? 0 : 1,
			'list_id'       => preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $mc['list_id'] ) ),
			'list_name'     => sanitize_text_field( (string) $mc['list_name'] ),
			'email_field'   => sanitize_key( (string) $mc['email_field'] ),
			'merge'         => array_slice( $merge, 0, 30 ),
			'tags'          => implode( ', ', array_slice( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) $mc['tags'] ) ) ) ), 0, 20 ) ),
			'double_optin'  => empty( $mc['double_optin'] ) ? 0 : 1,
			'consent_field' => sanitize_key( (string) $mc['consent_field'] ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Subscribing                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * After a real submission (never spam: spam doesn't reach finalize()).
	 */
	public static function on_submission( $form, $data, $entry_id, $context = array() ) {
		$mc = self::sanitize( $form['settings']['mailchimp'] ?? array() );
		if ( ! $mc['enabled'] || ! $mc['list_id'] || ! self::is_ready() ) {
			return;
		}
		$payload = self::build( $mc, (array) $data );
		if ( is_string( $payload ) ) {
			self::record( $entry_id, array( 'status' => 'skipped', 'message' => $payload ) );
			return;
		}
		$result = self::send( $mc, $payload );
		if ( 'retry' === $result['status'] && $entry_id ) {
			// Mailchimp unreachable: one more try from WP-Cron in 10 minutes.
			wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::RETRY_HOOK, array( (int) $entry_id, (int) $form['id'] ) );
			$result['message'] .= ' ' . __( '(will retry in 10 minutes)', 'spiral-forms' );
		}
		self::record( $entry_id, $result );
	}

	public static function retry( $entry_id, $form_id ) {
		$entry = Spiral_Forms_Entries::get( $entry_id );
		$form  = Spiral_Forms_Forms::get( $form_id );
		if ( ! $entry || ! $form || '' !== $entry['status'] ) {
			return;
		}
		$mc   = self::sanitize( $form['settings']['mailchimp'] ?? array() );
		$data = array();
		foreach ( $entry['fields'] as $f ) {
			if ( isset( $f['id'] ) ) {
				$data[ $f['id'] ] = $f;
			}
		}
		$payload = self::build( $mc, $data );
		$result  = is_string( $payload ) ? array( 'status' => 'skipped', 'message' => $payload ) : self::send( $mc, $payload );
		if ( 'retry' === $result['status'] ) {
			$result['status'] = 'error';
		}
		self::record( $entry_id, $result );
	}

	/**
	 * Build the subscriber from submitted data.
	 *
	 * @return array|string Payload { email, merge_fields, tags }, or a reason not to subscribe.
	 */
	public static function build( array $mc, array $data ) {
		$email = '';
		if ( $mc['email_field'] && isset( $data[ $mc['email_field'] ] ) ) {
			$email = (string) $data[ $mc['email_field'] ]['value'];
		} else {
			foreach ( $data as $d ) { // Default: the first Email field.
				if ( 'email' === ( $d['type'] ?? '' ) ) {
					$email = (string) $d['value'];
					break;
				}
			}
		}
		if ( ! is_email( $email ) ) {
			return __( 'No valid email address in the submission.', 'spiral-forms' );
		}
		if ( $mc['consent_field'] ) {
			$consent = $data[ $mc['consent_field'] ]['value'] ?? '';
			if ( ( is_array( $consent ) && ! array_filter( $consent ) ) || ( ! is_array( $consent ) && '' === trim( (string) $consent ) ) ) {
				return __( 'Not subscribed: the consent box was not ticked.', 'spiral-forms' );
			}
		}

		$merge = array();
		foreach ( $mc['merge'] as $row ) {
			$field = $row['field'];
			$value = self::field_value( $data, $field, $row['tag'], $row['type'] );
			if ( null !== $value && '' !== $value && array() !== $value ) {
				$merge[ $row['tag'] ] = $value;
			}
		}
		return array(
			'email'        => strtolower( trim( $email ) ),
			'merge_fields' => $merge,
			'tags'         => array_values( array_filter( array_map( 'trim', explode( ',', $mc['tags'] ) ) ) ),
		);
	}

	/**
	 * A submitted value converted for a merge field.
	 * Field ids may carry a part: "name.first", "name.last", "address.city" …
	 */
	private static function field_value( array $data, $field, $tag, $type ) {
		$part = '';
		if ( false !== strpos( $field, '.' ) ) {
			list( $field, $part ) = explode( '.', $field, 2 );
		}
		if ( ! isset( $data[ $field ] ) ) {
			return null;
		}
		$d     = $data[ $field ];
		$value = $d['value'];
		$ftype = (string) ( $d['type'] ?? '' );

		// Split a full name when the mapping asks for a part ("name.first"), whatever the field
		// type: imported entries may have stored the name as plain text.
		if ( is_string( $value ) && ( 'name' === $ftype || in_array( $part, array( 'first', 'last' ), true ) ) ) {
			$bits = preg_split( '/\s+/', trim( $value ), 2 );
			if ( 'first' === $part || ( '' === $part && 'FNAME' === $tag ) ) {
				return $bits[0] ?? '';
			}
			if ( 'last' === $part || ( '' === $part && 'LNAME' === $tag ) ) {
				return $bits[1] ?? '';
			}
		}
		if ( 'address' === $ftype && is_string( $value ) ) {
			$a = self::parse_address( $value );
			if ( $part ) {
				return $a[ $part ] ?? '';
			}
			if ( 'address' === $type ) {
				// Mailchimp rejects the whole signup over an incomplete address, so leave it out instead.
				return $a['addr1'] && $a['city'] && $a['state'] && $a['zip'] ? $a + array( 'country' => 'US' ) : null;
			}
			return str_replace( "\n", ', ', $value );
		}
		if ( Spiral_Forms_Uploads::is_file_value( $value ) ) {
			return null; // Files don't go to Mailchimp.
		}
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}
		$value = trim( (string) $value );

		// Birthday fields take MM/DD only. Accept a date field (YYYY-MM-DD) or typed text like
		// "7/4", "07-04", "7.4.1990"; anything unreadable is left out rather than failing the signup.
		if ( 'birthday' === $type || ( '' === $type && false !== strpos( $tag, 'BIRTH' ) ) ) {
			if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
				return $m[2] . '/' . $m[3];
			}
			if ( preg_match( '/^(\d{1,2})\s*[\/\-.]\s*(\d{1,2})(?:\s*[\/\-.]\s*\d{2,4})?$/', $value, $m ) && (int) $m[1] >= 1 && (int) $m[1] <= 12 && (int) $m[2] >= 1 && (int) $m[2] <= 31 ) {
				return sprintf( '%02d/%02d', $m[1], $m[2] );
			}
			return null;
		}
		// US phone fields: Mailchimp's US format is (###) ###-####.
		if ( 'phone' === $type ) {
			$digits = preg_replace( '/\D/', '', $value );
			if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
				$digits = substr( $digits, 1 );
			}
			return 10 === strlen( $digits ) ? sprintf( '(%s) %s-%s', substr( $digits, 0, 3 ), substr( $digits, 3, 3 ), substr( $digits, 6 ) ) : $value;
		}
		return mb_substr( $value, 0, 255 );
	}

	/** "1 Main St\nApt 2\nStuart, FL 34994" → parts. */
	private static function parse_address( $text ) {
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) $text ) ) ) );
		$last  = (string) array_pop( $lines );
		$out   = array(
			'addr1' => $lines[0] ?? '',
			'addr2' => $lines[1] ?? '',
			'city'  => '',
			'state' => '',
			'zip'   => '',
		);
		if ( preg_match( '/^(.*?),?\s+([A-Za-z]{2})\s+(\d{5}(?:-?\d{4})?)$/', $last, $m ) ) {
			$out['city']  = trim( $m[1], ' ,' );
			$out['state'] = strtoupper( $m[2] );
			$out['zip']   = $m[3];
		} elseif ( ! $out['addr1'] ) {
			$out['addr1'] = $last;
		}
		return $out;
	}

	/**
	 * Add or update the member, then apply tags.
	 *
	 * @return array { status: subscribed|pending|updated|error|retry, message }
	 */
	public static function send( array $mc, array $payload ) {
		$hash = md5( $payload['email'] );
		$path = 'lists/' . rawurlencode( $mc['list_id'] ) . '/members/' . $hash;
		$body = array(
			'email_address' => $payload['email'],
			// New people: subscribed, or pending (Mailchimp emails them to confirm).
			// Existing people keep their status (we never resubscribe someone who opted out).
			'status_if_new' => $mc['double_optin'] ? 'pending' : 'subscribed',
		);
		if ( $payload['merge_fields'] ) {
			$body['merge_fields'] = $payload['merge_fields'];
		}

		$res = self::api( 'PUT', $path . '?skip_merge_validation=true', $body );
		if ( is_wp_error( $res ) ) {
			$code = (int) ( $res->get_error_data()['status'] ?? 0 );
			if ( 0 === $code || $code >= 500 || 429 === $code ) {
				return array( 'status' => 'retry', 'message' => $res->get_error_message() );
			}
			return array( 'status' => 'error', 'message' => $res->get_error_message() );
		}

		if ( $payload['tags'] ) {
			$tags = array_map(
				static function ( $t ) {
					return array( 'name' => $t, 'status' => 'active' );
				},
				$payload['tags']
			);
			$t = self::api( 'POST', $path . '/tags', array( 'tags' => $tags ) );
			if ( is_wp_error( $t ) ) {
				return array( 'status' => 'error', 'message' => __( 'Added, but tags failed: ', 'spiral-forms' ) . $t->get_error_message() );
			}
		}

		$status = (string) ( $res['status'] ?? '' );
		$labels = array(
			'subscribed'   => __( 'Subscribed', 'spiral-forms' ),
			'pending'      => __( 'Pending: Mailchimp sent a confirmation email', 'spiral-forms' ),
			'unsubscribed' => __( 'Already on the audience but unsubscribed: left as is', 'spiral-forms' ),
			'cleaned'      => __( 'Address is marked as bouncing in Mailchimp', 'spiral-forms' ),
		);
		return array(
			'status'  => $status ? $status : 'subscribed',
			'message' => ( $labels[ $status ] ?? ucfirst( $status ) ) . ' · ' . ( $mc['list_name'] ? $mc['list_name'] : $mc['list_id'] ),
		);
	}

	/** Store the outcome on the entry (meta column). */
	private static function record( $entry_id, array $result ) {
		if ( $entry_id ) {
			Spiral_Forms_Entries::set_meta(
				$entry_id,
				'mailchimp',
				array(
					'status'  => $result['status'],
					'message' => mb_substr( (string) $result['message'], 0, 300 ),
					'time'    => time(),
				)
			);
		}
		if ( in_array( $result['status'], array( 'error', 'retry' ), true ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[Spiral Forms] Mailchimp: ' . $result['message'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/* ------------------------------------------------------------------ */
	/* Builder helpers (admin AJAX)                                        */
	/* ------------------------------------------------------------------ */

	public static function ajax_lists() {
		check_ajax_referer( 'spiral_forms_mc', 'nonce' );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! self::is_ready() ) {
			wp_send_json_error( array( 'message' => __( 'Add your Mailchimp API key in Spiral Forms → Settings first.', 'spiral-forms' ) ) );
		}
		$res = self::api( 'GET', 'lists', array( 'count' => 100, 'fields' => 'lists.id,lists.name,lists.stats.member_count' ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$out = array();
		foreach ( (array) ( $res['lists'] ?? array() ) as $l ) {
			$out[] = array(
				'id'    => (string) $l['id'],
				'name'  => (string) $l['name'],
				'count' => (int) ( $l['stats']['member_count'] ?? 0 ),
			);
		}
		wp_send_json_success( $out );
	}

	public static function ajax_fields() {
		check_ajax_referer( 'spiral_forms_mc', 'nonce' );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$list = preg_replace( '/[^a-z0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_GET['list'] ?? '' ) ) ) );
		$res  = self::api( 'GET', 'lists/' . rawurlencode( $list ) . '/merge-fields', array( 'count' => 100, 'fields' => 'merge_fields.tag,merge_fields.name,merge_fields.type,merge_fields.required' ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$out = array();
		foreach ( (array) ( $res['merge_fields'] ?? array() ) as $m ) {
			$out[] = array(
				'tag'      => (string) $m['tag'],
				'name'     => (string) $m['name'],
				'type'     => (string) $m['type'],
				'required' => ! empty( $m['required'] ),
			);
		}
		wp_send_json_success( $out );
	}

	/* ------------------------------------------------------------------ */
	/* API                                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error Decoded body, or WP_Error with data { status }.
	 */
	public static function api( $method, $path, array $params = array() ) {
		$dc = self::datacenter();
		if ( ! $dc ) {
			return new WP_Error( 'sf_mc_key', __( 'Mailchimp API key missing or invalid.', 'spiral-forms' ), array( 'status' => 401 ) );
		}
		$url  = 'https://' . $dc . '.api.mailchimp.com/3.0/' . ltrim( $path, '/' );
		$args = array(
			'method'  => $method,
			'timeout' => 10,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( 'spiralforms:' . self::api_key() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'Content-Type'  => 'application/json',
			),
		);
		if ( 'GET' === $method ) {
			$url = $params ? add_query_arg( $params, $url ) : $url;
		} else {
			$args['body'] = wp_json_encode( $params );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'sf_mc_http', $res->get_error_message(), array( 'status' => 0 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 ) {
			$msg = is_array( $body ) ? trim( ( $body['title'] ?? '' ) . ': ' . ( $body['detail'] ?? '' ), ': ' ) : 'HTTP ' . $code;
			if ( ! empty( $body['errors'] ) && is_array( $body['errors'] ) ) {
				foreach ( $body['errors'] as $e ) {
					$msg .= ' [' . ( $e['field'] ?? '' ) . ': ' . ( $e['message'] ?? '' ) . ']';
				}
			}
			return new WP_Error( 'sf_mc', $msg ? $msg : 'HTTP ' . $code, array( 'status' => $code ) );
		}
		return is_array( $body ) ? $body : array();
	}
}
