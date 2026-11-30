<?php
defined( 'ABSPATH' ) || exit;

/**
 * Avada (Fusion Builder) Forms → Spiral Forms importer. Shown on Spiral Forms → Import.
 *
 * Avada keeps a form as a `fusion_form` post whose content holds the field elements
 * ([fusion_form_text name="…" …], [fusion_form_email …], …), its settings in the `_fusion`
 * post meta (actions, notifications, Mailchimp mapping) and its entries in custom tables:
 *   {prefix}fusion_forms            id, form_id (post id)
 *   {prefix}fusion_form_fields      id, form_id (→ fusion_forms.id), field_name, field_label
 *   {prefix}fusion_form_submissions id, form_id, time (site time), source_url, post_id, user_id, user_agent, ip, is_read, data
 *   {prefix}fusion_form_entries     id, submission_id, form_id, field_id, value
 *
 * Same workflow as the WPForms importer: import (form + entries) → test → swap embeds →
 * import new entries again before retiring the Avada form.
 */
class Spiral_Forms_Importer_Avada {

	const META_SOURCE     = '_spiral_imported_from_avada';   // fusion_forms.id.
	const META_LAST_ENTRY = '_spiral_avada_last_submission';
	const META_MAP        = '_spiral_avada_map';

	public static function init() {
		add_action( 'admin_post_spiral_forms_import_avada', array( __CLASS__, 'handle' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Discovery                                                           */
	/* ------------------------------------------------------------------ */

	private static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'fusion_' . $name;
	}

	public static function available() {
		global $wpdb;
		$t = self::table( 'forms' );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
	}

	/**
	 * Avada forms worth listing: published fusion_form posts, plus deleted forms that still have entries.
	 *
	 * @return array[] { avada_id, post_id, title, deleted, submissions }
	 */
	public static function forms() {
		global $wpdb;
		if ( ! self::available() ) {
			return array();
		}
		$forms = self::table( 'forms' );
		$subs  = self::table( 'form_submissions' );
		$rows  = $wpdb->get_results( "SELECT f.id avada_id, f.form_id post_id, p.post_title, p.post_status, (SELECT COUNT(*) FROM {$subs} s WHERE s.form_id = f.id) submissions FROM {$forms} f LEFT JOIN {$wpdb->posts} p ON p.ID = f.form_id ORDER BY f.id", ARRAY_A ); // phpcs:ignore
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$deleted = empty( $r['post_status'] ) || 'trash' === $r['post_status'];
			if ( $deleted && ! (int) $r['submissions'] ) {
				continue; // Nothing left of it.
			}
			$out[] = array(
				'avada_id'    => (int) $r['avada_id'],
				'post_id'     => (int) $r['post_id'],
				/* translators: %d: Avada form number */
				'title'       => $deleted ? sprintf( __( 'Deleted Avada form #%d (entries only)', 'spiral-forms' ), $r['avada_id'] ) : (string) $r['post_title'],
				'deleted'     => $deleted,
				'submissions' => (int) $r['submissions'],
			);
		}
		return $out;
	}

	public static function find( $avada_id ) {
		foreach ( self::forms() as $f ) {
			if ( $f['avada_id'] === (int) $avada_id ) {
				return $f;
			}
		}
		return null;
	}

	public static function imported_form_for( $avada_id ) {
		$found = get_posts(
			array(
				'post_type'      => Spiral_Forms_Forms::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_key'       => self::META_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => (int) $avada_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'         => 'ids',
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	public static function count_new( $avada_id, $after = 0 ) {
		global $wpdb;
		$subs = self::table( 'form_submissions' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$subs} WHERE form_id = %d AND id > %d", $avada_id, $after ) ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------ */
	/* Embeds                                                              */
	/* ------------------------------------------------------------------ */

	private static function embed_pattern( $post_id ) {
		return '/\[fusion_form\s[^\]]*\bform_post_id\s*=\s*(["\']?)' . (int) $post_id . '\1[^\]]*\](\s*\[\/fusion_form\])?/i';
	}

	public static function find_embeds( $post_id ) {
		global $wpdb;
		if ( ! $post_id ) {
			return array();
		}
		$rows = $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts}
				WHERE post_status IN ('publish','draft','private','future','pending')
				AND post_type NOT IN ('revision','fusion_form') AND post_content LIKE %s",
				'%fusion_form %form_post_id%'
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			if ( preg_match( self::embed_pattern( $post_id ), $r->post_content ) ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/** The Avada element becomes a Text Block holding the Spiral shortcode, so the Avada layout stays editable. */
	public static function replace_embeds( $content, $post_id, $spiral_id ) {
		return preg_replace( self::embed_pattern( $post_id ), '[fusion_text][spiral_form id="' . (int) $spiral_id . '"][/fusion_text]', $content );
	}

	/* ------------------------------------------------------------------ */
	/* Conversion                                                          */
	/* ------------------------------------------------------------------ */

	/** All [fusion_form_*] elements in a form's content, in order. */
	public static function elements( $content ) {
		$out = array();
		if ( preg_match_all( '/\[fusion_form_([a-z_]+)((?:[^\]"\']|"[^"]*"|\'[^\']*\')*)\](?:(.*?)\[\/fusion_form_\1\])?/s', (string) $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $e ) {
				$atts  = shortcode_parse_atts( rtrim( trim( $e[2] ), '/' ) );
				$out[] = array(
					'type'    => $e[1],
					'atts'    => is_array( $atts ) ? $atts : array(),
					'content' => isset( $e[3] ) ? trim( wp_strip_all_tags( $e[3] ) ) : '',
				);
			}
		}
		return $out;
	}

	private static function b64( $s ) {
		$d = base64_decode( (string) $s, true );
		return false === $d ? (string) $s : $d;
	}

	/** Avada choices: base64 JSON [[checked, label, value], …]. */
	private static function choices( $raw ) {
		$list = json_decode( self::b64( $raw ), true );
		$out  = array();
		foreach ( (array) $list as $c ) {
			$label = is_array( $c ) ? (string) ( $c[1] ?? '' ) : (string) $c;
			if ( '' !== trim( $label ) ) {
				$out[] = trim( $label );
			}
		}
		return $out;
	}

	private static function part_of_address( $name ) {
		$name = strtolower( (string) $name );
		$map  = array(
			'addr1' => '/^(address|street|street_address|address_?1|address_line_?1)$/',
			'addr2' => '/^(address_?2|address_line_?2|apt|suite)$/',
			'city'  => '/^(city|town)$/',
			'state' => '/^(state|province|region)$/',
			'zip'   => '/^(zip|zip_?code|zipcode|postal|postal_?code|postcode)$/',
		);
		foreach ( $map as $part => $re ) {
			if ( preg_match( $re, $name ) ) {
				return $part;
			}
		}
		return '';
	}

	/**
	 * Convert one Avada form.
	 *
	 * @return array { title, data: {fields, settings}, map: avada field_name => spiral ref, warnings }
	 */
	public static function convert( array $af ) {
		global $wpdb;
		$warnings = array();
		$fields   = array();
		$map      = array();   // Avada field name → spiral id, or "address.city" etc.
		$used     = array();
		$submit   = '';
		$success  = '';
		$labelled = false;
		$use_cap  = false;

		$uid = static function ( $base ) use ( &$used ) {
			$base = substr( sanitize_key( trim( preg_replace( '/[^A-Za-z0-9_\-]+/', '_', (string) $base ), '_' ) ), 0, 40 );
			$base = $base ? $base : 'field';
			$id   = $base;
			$n    = 2;
			while ( isset( $used[ $id ] ) ) {
				$id = $base . '_' . $n++;
			}
			$used[ $id ] = true;
			return $id;
		};

		if ( $af['deleted'] ) {
			// The form itself is gone: rebuild plain text fields from the names its entries used.
			$t    = self::table( 'form_fields' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT field_name, field_label FROM {$t} WHERE form_id = %d ORDER BY id", $af['avada_id'] ), ARRAY_A ); // phpcs:ignore
			foreach ( (array) $rows as $r ) {
				$id                       = $uid( $r['field_name'] );
				$map[ $r['field_name'] ]  = $id;
				$fields[]                 = array(
					'id'    => $id,
					'type'  => 'textarea' === $r['field_name'] || 'message' === $r['field_name'] ? 'textarea' : 'text',
					'label' => $r['field_label'] ? $r['field_label'] : ucwords( str_replace( array( '_', '-' ), ' ', $r['field_name'] ) ),
				);
			}
			$warnings[] = __( 'The Avada form was deleted, so this is an archive of its entries. Its fields were rebuilt as plain text fields.', 'spiral-forms' );
			return array(
				'title'    => $af['title'],
				'data'     => array(
					'fields'   => $fields,
					'settings' => array(
						'notifications' => array(),
						'store_entries' => 1,
					),
				),
				'map'      => $map,
				'warnings' => $warnings,
			);
		}

		$post     = get_post( $af['post_id'] );
		$elements = self::elements( $post ? $post->post_content : '' );

		// Separate street / city / state / ZIP boxes become one Address field.
		$parts = array();
		foreach ( $elements as $e ) {
			$p = 'text' === $e['type'] ? self::part_of_address( $e['atts']['name'] ?? '' ) : '';
			if ( $p ) {
				$parts[ $p ] = true;
			}
		}
		$combine_address = isset( $parts['addr1'] ) && ( isset( $parts['city'] ) || isset( $parts['zip'] ) );
		$address_id      = '';

		$type_map = array(
			'text'         => 'text',
			'email'        => 'email',
			'phone_number' => 'phone',
			'textarea'     => 'textarea',
			'number'       => 'number',
			'date'         => 'date',
			'select'       => 'select',
			'radio'        => 'radio',
			'checkbox'     => 'checkbox',
			'upload'       => 'file',
			'time'         => 'text',
			'consent'      => 'checkbox',
		);
		$silent = array( 'submit', 'notice', 'recaptcha', 'turnstile', 'hcaptcha', 'html', 'image', 'step', 'honeypot', 'hidden' );

		foreach ( $elements as $e ) {
			$a    = $e['atts'];
			$type = $e['type'];
			if ( 'submit' === $type ) {
				$submit = $e['content'];
				continue;
			}
			if ( 'notice' === $type ) {
				$success = self::b64( $a['success'] ?? '' );
				continue;
			}
			if ( in_array( $type, array( 'recaptcha', 'turnstile', 'hcaptcha' ), true ) ) {
				$use_cap = true;
				continue;
			}
			if ( 'hidden' === $type ) {
				/* translators: %s: field name */
				$warnings[] = sprintf( __( 'Hidden field "%s" was left out (not supported yet).', 'spiral-forms' ), $a['name'] ?? '' );
				continue;
			}
			if ( in_array( $type, $silent, true ) ) {
				continue;
			}
			if ( ! isset( $type_map[ $type ] ) ) {
				/* translators: 1: field name, 2: Avada field type */
				$warnings[] = sprintf( __( 'Skipped field "%1$s": Avada type "%2$s" is not supported yet.', 'spiral-forms' ), $a['name'] ?? '', $type );
				continue;
			}

			$name     = (string) ( $a['name'] ?? $type );
			$label    = trim( (string) ( $a['label'] ?? '' ) );
			$ph       = trim( (string) ( $a['placeholder'] ?? '' ) );
			$required = 'yes' === ( $a['required'] ?? '' ) ? 1 : 0;
			$labelled = $labelled || '' !== $label;

			// Address parts → one Address field (first one wins; duplicates map to the same part).
			$part = 'text' === $type && $combine_address ? self::part_of_address( $name ) : '';
			if ( $part ) {
				if ( ! $address_id ) {
					$address_id = $uid( 'address' );
					$fields[]   = array(
						'id'       => $address_id,
						'type'     => 'address',
						'label'    => __( 'Address', 'spiral-forms' ),
						'required' => $required,
					);
				} elseif ( $required && 'addr2' !== $part ) {
					$fields[ array_search( $address_id, array_column( $fields, 'id' ), true ) ]['required'] = 1;
				}
				if ( ! isset( $map[ $name ] ) ) {
					$map[ $name ] = $address_id . '.' . $part;
				}
				continue;
			}

			$stype = $type_map[ $type ];
			// A single box called "name" becomes a Name field (so Mailchimp gets first/last).
			if ( 'text' === $type && preg_match( '/^(name|full_?name|your_?name)$/i', $name ) ) {
				$stype = 'name';
			}
			$id           = $uid( $name );
			$map[ $name ] = $id;
			$f            = array(
				'id'          => $id,
				'type'        => $stype,
				'label'       => '' !== $label ? $label : ( '' !== $ph ? $ph : ucwords( str_replace( array( '_', '-' ), ' ', $name ) ) ),
				'placeholder' => $ph,
				'required'    => $required,
				'description' => (string) ( $a['description'] ?? '' ),
			);
			if ( in_array( $stype, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$f['options'] = 'consent' === $type ? array( $e['content'] ? $e['content'] : ( $label ? $label : __( 'I agree', 'spiral-forms' ) ) ) : self::choices( $a['options'] ?? '' );
			}
			if ( 'file' === $stype ) {
				$f['extensions'] = str_replace( '.', '', (string) ( $a['extensions'] ?? '' ) );
				$f['max_size']   = is_numeric( $a['upload_size'] ?? '' ) ? $a['upload_size'] : '';
				$f['max_files']  = 'yes' === ( $a['multiple'] ?? '' ) ? 5 : 1;
			}
			if ( 'number' === $stype ) {
				$f['min'] = $a['min'] ?? '';
				$f['max'] = $a['max'] ?? '';
			}
			$fields[] = $f;
		}

		// Settings from the _fusion meta.
		$meta    = (array) get_post_meta( $af['post_id'], '_fusion', true );
		$actions = (array) ( $meta['form_actions'] ?? array() );
		$tags    = static function ( $text ) use ( $map ) {
			$text = str_replace( '[all_fields]', '{all_fields}', (string) $text );
			return preg_replace_callback(
				'/\[([A-Za-z0-9_\-]+)\]/',
				static function ( $m ) use ( $map ) {
					if ( ! isset( $map[ $m[1] ] ) ) {
						return $m[0];
					}
					return '{field:' . strtok( $map[ $m[1] ], '.' ) . '}';
				},
				$text
			);
		};

		$notifs = array();
		$list   = json_decode( (string) ( $meta['notifications'] ?? '' ), true );
		foreach ( (array) $list as $n ) {
			$n  = (array) $n;
			$to = implode( ', ', array_filter( array( $n['email'] ?? '', $n['email_cc'] ?? '', $n['email_bcc'] ?? '' ) ) );
			if ( '' === trim( $to ) ) {
				continue;
			}
			$notifs[] = array(
				'enabled'    => ! isset( $meta['notifications_enabled'] ) || ! empty( $meta['notifications_enabled'] ) ? 1 : 0,
				'label'      => (string) ( $n['label'] ?? __( 'Notification', 'spiral-forms' ) ),
				'to'         => $tags( $to ),
				'subject'    => $tags( ( $n['email_subject'] ?? '' ) ? $n['email_subject'] : __( 'New entry: {form_name}', 'spiral-forms' ) ),
				'message'    => $tags( ( $n['email_message'] ?? '' ) ? $n['email_message'] : '{all_fields}' ),
				'from_name'  => $tags( (string) ( $n['email_from'] ?? '' ) ),
				'from_email' => $tags( (string) ( $n['email_from_id'] ?? '' ) ),
				'reply_to'   => $tags( (string) ( $n['email_reply_to'] ?? '' ) ),
			);
		}

		$settings = array(
			'submit_text'          => $submit ? $submit : __( 'Submit', 'spiral-forms' ),
			'confirmation_type'    => 'message',
			'confirmation_message' => $success ? wpautop( esc_html( $success ) ) : __( 'Thanks! Your message has been sent.', 'spiral-forms' ),
			'store_entries'        => 1,
			'store_spam'           => 1,
			'use_captcha'          => 1,
			'spam_filter'          => 1,
			// Avada forms usually show placeholders instead of labels: keep that look.
			'label_display'        => $labelled ? 'above' : 'hidden',
			'notifications'        => $notifs,
		);
		if ( 'redirect' === ( $meta['form_confirmation_type'] ?? '' ) && ! empty( $meta['redirect_url'] ) ) {
			$settings['confirmation_type'] = 'redirect';
			$settings['redirect_url']      = (string) $meta['redirect_url'];
		}
		if ( in_array( 'url', $actions, true ) ) {
			$warnings[] = __( 'This Avada form also sent its data to another web address ("Send to URL"); that is not carried over.', 'spiral-forms' );
		}
		if ( in_array( 'hubspot', $actions, true ) ) {
			$warnings[] = __( 'The HubSpot connection is not carried over.', 'spiral-forms' );
		}

		// Mailchimp: Avada's field → merge-tag map, with first/last name and full address fixed.
		if ( in_array( 'mailchimp', $actions, true ) ) {
			$mc_map = json_decode( (string) ( $meta['mailchimp_map'] ?? '' ), true );
			$merge  = array();
			$email  = '';
			$have   = array();
			foreach ( (array) $mc_map as $aname => $tag ) {
				$tag = strtoupper( trim( (string) $tag ) );
				if ( '' === $tag || ! isset( $map[ $aname ] ) ) {
					continue;
				}
				$ref = $map[ $aname ];
				if ( 'EMAIL' === $tag ) {
					$email = $ref;
					continue;
				}
				$base  = strtok( $ref, '.' );
				$ftype = (string) ( array_column( $fields, 'type', 'id' )[ $base ] ?? '' );
				$type  = 'PHONE' === $tag ? 'phone' : ( false !== strpos( $tag, 'BIRTH' ) ? 'birthday' : '' );
				if ( 'name' === $ftype && 'FNAME' === $tag ) {
					$ref = $base . '.first';
				}
				if ( 'address' === $ftype && 'ADDRESS' === $tag ) {
					$ref  = $base;
					$type = 'address';
				}
				if ( isset( $have[ $tag ] ) ) {
					continue;
				}
				$have[ $tag ] = true;
				$merge[]      = array( 'tag' => $tag, 'field' => $ref, 'type' => $type );
				if ( 'name' === $ftype && 'FNAME' === $tag && ! isset( $mc_map['LNAME'] ) && ! in_array( 'LNAME', (array) $mc_map, true ) ) {
					$merge[]         = array( 'tag' => 'LNAME', 'field' => $base . '.last', 'type' => '' );
					$have['LNAME']   = true;
				}
			}
			$list_id = (string) ( $meta['mailchimp_lists'] ?? ( $meta['mailchimp_list'] ?? '' ) );
			$settings['mailchimp'] = array(
				'enabled'      => 1,
				'list_id'      => is_array( $list_id ) ? (string) reset( $list_id ) : $list_id,
				'email_field'  => $email,
				'merge'        => $merge,
				'double_optin' => 'yes' === ( $meta['mailchimp_double_opt_in'] ?? '' ) ? 1 : 0,
			);
			$warnings[] = '' === $settings['mailchimp']['list_id']
				? __( 'Mailchimp connection imported: choose the audience on the form\'s Mailchimp tab (Avada didn\'t store it with the form).', 'spiral-forms' )
				: __( 'Mailchimp connection imported: check the form\'s Mailchimp tab.', 'spiral-forms' );
		}
		if ( $use_cap ) {
			$warnings[] = __( 'The Avada form used a CAPTCHA: Spiral Forms uses the site CAPTCHA from Settings (on for this form).', 'spiral-forms' );
		}

		return array(
			'title'    => $af['title'],
			'data'     => array(
				'fields'   => $fields,
				'settings' => $settings,
			),
			'map'      => $map,
			'warnings' => array_values( array_unique( $warnings ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Entries                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Copy Avada submissions newer than the last import.
	 *
	 * @return int Number imported.
	 */
	public static function import_entries( $avada_id, $spiral_id, array $map ) {
		global $wpdb;
		$subs   = self::table( 'form_submissions' );
		$vals   = self::table( 'form_entries' );
		$fdefs  = self::table( 'form_fields' );
		$form   = Spiral_Forms_Forms::get( $spiral_id );
		$byid   = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $f ) {
			$byid[ $f['id'] ] = $f;
		}
		$names = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, field_name FROM {$fdefs} WHERE form_id = %d", $avada_id ), ARRAY_A ) as $r ) { // phpcs:ignore
			$names[ (int) $r['id'] ] = (string) $r['field_name'];
		}

		$last  = (int) get_post_meta( $spiral_id, self::META_LAST_ENTRY, true );
		$count = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$subs} WHERE form_id = %d AND id > %d ORDER BY id ASC LIMIT 300", $avada_id, $last ), ARRAY_A ); // phpcs:ignore
			if ( ! $rows ) {
				break;
			}
			$ids    = array_map( 'intval', array_column( $rows, 'id' ) );
			$ph     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$values = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT submission_id, field_id, value FROM {$vals} WHERE submission_id IN ({$ph})", $ids ), ARRAY_A ) as $v ) { // phpcs:ignore
				$values[ (int) $v['submission_id'] ][ $names[ (int) $v['field_id'] ] ?? 'field_' . $v['field_id'] ] = (string) $v['value'];
			}

			foreach ( $rows as $row ) {
				$sid    = (int) $row['id'];
				$fields = self::entry_fields( (array) ( $values[ $sid ] ?? array() ), $map, $byid );
				$meta   = array();
				$extra  = json_decode( (string) $row['data'], true );
				if ( is_array( $extra ) && ! empty( $extra['mailchimp_response'] ) ) {
					$mc    = json_decode( (string) $extra['mailchimp_response'], true );
					$state = is_array( $mc ) && isset( $mc['status'] ) && is_numeric( $mc['status'] ) && (int) $mc['status'] >= 400 ? 'rejected' : 'sent';
					$meta['avada_mailchimp'] = array(
						'status'  => $state,
						'message' => is_array( $mc ) ? mb_substr( (string) ( $mc['detail'] ?? ( $mc['status'] ?? '' ) ), 0, 200 ) : '',
					);
				}
				$entry_id = Spiral_Forms_Entries::insert(
					$spiral_id,
					$fields,
					array(
						'ip'         => (string) $row['ip'],
						'user_agent' => (string) $row['user_agent'],
						'page_url'   => (string) $row['source_url'],
						'user_id'    => (int) $row['user_id'],
						'created_at' => get_gmt_from_date( (string) $row['time'] ),
					)
				);
				if ( $entry_id ) {
					if ( ! empty( $row['is_read'] ) ) {
						Spiral_Forms_Entries::mark_read( $entry_id );
					}
					if ( $meta ) {
						Spiral_Forms_Entries::set_meta( $entry_id, 'avada_mailchimp', $meta['avada_mailchimp'] );
					}
				}
				$last = $sid;
				++$count;
			}
			update_post_meta( $spiral_id, self::META_LAST_ENTRY, $last );
		} while ( count( $rows ) === 300 );

		return $count;
	}

	/** One submission's Avada values → Spiral entry fields (address parts recombined). */
	private static function entry_fields( array $vals, array $map, array $byid ) {
		$out   = array();
		$addr  = array();
		$order = array();
		foreach ( $vals as $name => $value ) {
			$ref = $map[ $name ] ?? '';
			if ( '' === $ref ) {
				$order[ 'avada_' . $name ] = array(
					'id'    => sanitize_key( 'avada_' . $name ),
					'label' => ucwords( str_replace( array( '_', '-' ), ' ', $name ) ),
					'type'  => 'text',
					'value' => $value,
				);
				continue;
			}
			if ( false !== strpos( $ref, '.' ) ) {
				list( $fid, $part ) = explode( '.', $ref, 2 );
				if ( '' === ( $addr[ $fid ][ $part ] ?? '' ) ) {
					$addr[ $fid ][ $part ] = trim( $value );
				}
				$order[ $fid ] = null; // Placeholder to keep position.
				continue;
			}
			$type = (string) ( $byid[ $ref ]['type'] ?? 'text' );
			if ( 'file' === $type && '' !== trim( $value ) ) {
				$recs = array();
				foreach ( preg_split( '/[\s|,]+/', $value ) as $u ) {
					if ( preg_match( '#^https?://#', $u ) ) {
						$recs[] = array( 'name' => wp_basename( wp_parse_url( $u, PHP_URL_PATH ) ), 'url' => esc_url_raw( $u ) );
					}
				}
				$value = $recs;
			} elseif ( 'checkbox' === $type && '' !== $value ) {
				$value = array_values( array_filter( array_map( 'trim', preg_split( '/\s*(\||,)\s*/', $value ) ) ) );
			}
			$order[ $ref ] = array(
				'id'    => $ref,
				'label' => (string) ( $byid[ $ref ]['label'] ?? $ref ),
				'type'  => $type,
				'value' => $value,
			);
		}
		foreach ( $addr as $fid => $p ) {
			$city_line     = trim( ( $p['city'] ?? '' ) . ( ! empty( $p['city'] ) && ! empty( $p['state'] ) ? ', ' : ' ' ) . ( $p['state'] ?? '' ) . ' ' . ( $p['zip'] ?? '' ) );
			$order[ $fid ] = array(
				'id'    => $fid,
				'label' => (string) ( $byid[ $fid ]['label'] ?? __( 'Address', 'spiral-forms' ) ),
				'type'  => 'address',
				'value' => implode( "\n", array_filter( array( $p['addr1'] ?? '', $p['addr2'] ?? '', $city_line ), 'strlen' ) ),
			);
		}
		// Keep the form's field order, extras last.
		foreach ( array_keys( $byid ) as $fid ) {
			if ( ! empty( $order[ $fid ] ) ) {
				$out[] = $order[ $fid ];
				unset( $order[ $fid ] );
			}
		}
		foreach ( $order as $f ) {
			if ( $f ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Actions + screen                                                    */
	/* ------------------------------------------------------------------ */

	public static function handle() {
		check_admin_referer( 'spiral_forms_import' );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'spiral-forms' ) );
		}
		@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$aid      = isset( $_POST['avada_id'] ) ? absint( $_POST['avada_id'] ) : 0;
		$task     = isset( $_POST['task'] ) ? sanitize_key( $_POST['task'] ) : '';
		$af       = self::find( $aid );
		$messages = array();
		if ( ! $af ) {
			wp_die( esc_html__( 'Avada form not found.', 'spiral-forms' ) );
		}
		$existing = self::imported_form_for( $aid );

		switch ( $task ) {
			case 'import':
				if ( $existing ) {
					$messages[] = __( 'This Avada form was already imported.', 'spiral-forms' );
					break;
				}
				$conv = self::convert( $af );
				$sid  = Spiral_Forms_Forms::save( 0, $conv['title'], $conv['data'] );
				if ( is_wp_error( $sid ) ) {
					wp_die( esc_html( $sid->get_error_message() ) );
				}
				update_post_meta( $sid, self::META_SOURCE, $aid );
				update_post_meta( $sid, self::META_MAP, wp_json_encode( $conv['map'] ) );
				$n = self::import_entries( $aid, $sid, $conv['map'] );
				/* translators: 1: form title, 2: number of entries */
				$messages[] = sprintf( __( 'Imported "%1$s" with %2$d entries.', 'spiral-forms' ), get_the_title( $sid ), $n );
				$messages   = array_merge( $messages, $conv['warnings'] );
				break;

			case 'entries':
				if ( $existing ) {
					$map = json_decode( (string) get_post_meta( $existing, self::META_MAP, true ), true );
					$n   = self::import_entries( $aid, $existing, is_array( $map ) ? $map : array() );
					/* translators: %d: count */
					$messages[] = sprintf( _n( 'Imported %d new entry.', 'Imported %d new entries.', $n, 'spiral-forms' ), $n );
				}
				break;

			case 'swap':
				if ( $existing && ! $af['deleted'] ) {
					$n = 0;
					foreach ( self::find_embeds( $af['post_id'] ) as $row ) {
						$new = self::replace_embeds( $row->post_content, $af['post_id'], $existing );
						if ( $new !== $row->post_content ) {
							wp_update_post( array( 'ID' => (int) $row->ID, 'post_content' => wp_slash( $new ) ) );
							++$n;
						}
					}
					/* translators: %d: count */
					$messages[] = sprintf( _n( 'Swapped the form on %d page. (A revision was saved.)', 'Swapped the form on %d pages. (Revisions were saved.)', $n, 'spiral-forms' ), $n );
					$messages[] = __( 'Clear your page cache (e.g. LiteSpeed) so visitors see the new form.', 'spiral-forms' );
				}
				break;
		}

		set_transient( 'spiral_forms_import_msgs_' . get_current_user_id(), $messages, 300 );
		wp_safe_redirect( admin_url( 'admin.php?page=spiral-forms-import#avada' ) );
		exit;
	}

	private static function button( $aid, $task, $label, $primary = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 6px 0">';
		wp_nonce_field( 'spiral_forms_import' );
		echo '<input type="hidden" name="action" value="spiral_forms_import_avada"><input type="hidden" name="avada_id" value="' . (int) $aid . '"><input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
		$confirm = 'swap' === $task ? ' onclick="return confirm(\'' . esc_js( __( 'Replace the Avada form with the Spiral form on these pages? Revisions are saved so you can undo.', 'spiral-forms' ) ) . '\');"' : '';
		echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . '"' . $confirm . '>' . esc_html( $label ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** "Never reached Mailchimp" status + button for an imported form. */
	private static function backfill_box( $spiral_id ) {
		$form = Spiral_Forms_Forms::get( $spiral_id );
		if ( empty( $form['settings']['mailchimp']['enabled'] ) ) {
			return;
		}
		$left = Spiral_Forms_Mailchimp::backfill_count( $spiral_id );
		if ( ! $left ) {
			return;
		}
		echo '<div class="sf-backfill" style="margin-top:6px;padding:8px;background:#fcf9e8;border-left:3px solid #dba617">';
		/* translators: %d: number of entries */
		echo '<strong>' . esc_html( sprintf( _n( '%d signup never reached Mailchimp', '%d signups never reached Mailchimp', $left, 'spiral-forms' ), $left ) ) . '</strong><br>';
		if ( Spiral_Forms_Mailchimp::backfill_running( $spiral_id ) ) {
			esc_html_e( 'Sending now, 25 a minute. Reload to see progress.', 'spiral-forms' );
		} elseif ( ! Spiral_Forms_Mailchimp::is_ready() || empty( $form['settings']['mailchimp']['list_id'] ) ) {
			esc_html_e( 'Connect Mailchimp and choose the audience on the form\'s Mailchimp tab first.', 'spiral-forms' );
		} else {
			echo '<span class="sf-muted">' . esc_html__( 'Avada\'s Mailchimp connection rejected these. Spiral Forms can send them now (cleaned up; existing contacts keep their status).', 'spiral-forms' ) . '</span><br>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:4px">';
			wp_nonce_field( 'spiral_forms_mc_backfill_' . $spiral_id );
			echo '<input type="hidden" name="action" value="spiral_forms_mc_backfill"><input type="hidden" name="form_id" value="' . (int) $spiral_id . '">';
			echo '<button class="button" onclick="return confirm(\'' . esc_js( __( 'Send these signups to Mailchimp now? New people will be added to the audience (and get any welcome email your Mailchimp automations send).', 'spiral-forms' ) ) . '\');">' . esc_html__( 'Send them to Mailchimp', 'spiral-forms' ) . '</button></form>';
		}
		echo '</div>';
	}

	/** Section on the Import screen. */
	public static function section() {
		if ( ! self::available() ) {
			return;
		}
		$forms = self::forms();
		?>
		<h2 id="avada" style="margin-top:2em"><?php esc_html_e( 'Import from Avada forms', 'spiral-forms' ); ?></h2>
		<p><?php esc_html_e( 'Copies Avada forms, their settings (emails, thank-you message, Mailchimp) and all their entries. Separate street / city / state / ZIP boxes become one Address field. Avada is not changed.', 'spiral-forms' ); ?></p>
		<?php if ( ! $forms ) : ?>
			<p><em><?php esc_html_e( 'No Avada forms found.', 'spiral-forms' ); ?></em></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Avada form', 'spiral-forms' ); ?></th>
				<th><?php esc_html_e( 'Entries', 'spiral-forms' ); ?></th>
				<th><?php esc_html_e( 'Used on', 'spiral-forms' ); ?></th>
				<th><?php esc_html_e( 'Notes', 'spiral-forms' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'spiral-forms' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $forms as $af ) : ?>
				<?php
				$existing = self::imported_form_for( $af['avada_id'] );
				$last     = $existing ? (int) get_post_meta( $existing, self::META_LAST_ENTRY, true ) : 0;
				$embeds   = $af['deleted'] ? array() : self::find_embeds( $af['post_id'] );
				$conv     = $existing ? array( 'warnings' => array() ) : self::convert( $af );
				?>
				<tr>
					<td><strong><?php echo esc_html( $af['title'] ); ?></strong>
						<?php if ( $existing ) : ?>
							<br>→ <a href="<?php echo esc_url( admin_url( 'admin.php?page=spiral-forms-edit&form_id=' . $existing ) ); ?>"><?php echo esc_html( get_the_title( $existing ) ); ?></a> <code>[spiral_form id="<?php echo (int) $existing; ?>"]</code>
						<?php endif; ?>
					</td>
					<td>
						<?php echo (int) $af['submissions']; ?>
						<?php if ( $existing ) : ?>
							<?php $new = self::count_new( $af['avada_id'], $last ); ?>
							<?php if ( $new ) : ?><br><span class="sf-badge"><?php echo (int) $new; ?> <?php esc_html_e( 'not yet imported', 'spiral-forms' ); ?></span><?php endif; ?>
						<?php endif; ?>
					</td>
					<td>
						<?php
						if ( ! $embeds ) {
							echo '<span class="sf-muted">' . esc_html__( 'Not found in posts/pages', 'spiral-forms' ) . '</span>';
						}
						foreach ( $embeds as $e ) {
							echo esc_html( $e->post_title ? $e->post_title : '#' . $e->ID ) . ' <span class="sf-muted">(' . esc_html( $e->post_type ) . ')</span><br>';
						}
						?>
					</td>
					<td><?php echo $conv['warnings'] ? '<ul style="margin:0">' . implode( '', array_map( static function ( $w ) { return '<li>• ' . esc_html( $w ) . '</li>'; }, $conv['warnings'] ) ) . '</ul>' : '<span class="sf-muted">—</span>'; // phpcs:ignore ?></td>
					<td>
						<?php
						if ( ! $existing ) {
							self::button( $af['avada_id'], 'import', __( 'Import form + entries', 'spiral-forms' ), true );
						} else {
							self::button( $af['avada_id'], 'entries', __( 'Import new entries', 'spiral-forms' ) );
							if ( $embeds ) {
								self::button( $af['avada_id'], 'swap', __( 'Swap embeds', 'spiral-forms' ), true );
							}
							self::backfill_box( $existing );
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
