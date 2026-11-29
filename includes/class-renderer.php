<?php
defined( 'ABSPATH' ) || exit;

/**
 * Front-end rendering: [spiral_form id="123"] shortcode (also used by the block).
 */
class Spiral_Forms_Renderer {

	public static function init() {
		add_shortcode( 'spiral_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'spiral-forms', SPIRAL_FORMS_URL . 'assets/css/forms.css', array(), SPIRAL_FORMS_VERSION );
		wp_register_script( 'spiral-forms', SPIRAL_FORMS_URL . 'assets/js/forms.js', array(), SPIRAL_FORMS_VERSION, true );
		wp_localize_script(
			'spiral-forms',
			'SpiralForms',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'error'   => __( 'Something went wrong. Please try again.', 'spiral-forms' ),
					'sending' => __( 'Sending…', 'spiral-forms' ),
					'fix'     => __( 'Please correct the errors below.', 'spiral-forms' ),
					/* translators: %d: max number of files */
					'tooMany' => __( 'Please upload no more than %d file(s).', 'spiral-forms' ),
					/* translators: %s: file name */
					'tooBig'  => __( '"%s" is too large.', 'spiral-forms' ),
					'paying'  => __( 'Processing payment…', 'spiral-forms' ),
					'payFail' => __( 'The connection dropped before we heard back, so we can\'t yet tell whether your payment went through. Please check your connection, wait a minute, then press Submit again: we check with the payment service first, so you won\'t be charged twice.', 'spiral-forms' ),
				),
			)
		);
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'spiral_form' );
		return self::render( (int) $atts['id'] );
	}

	public static function render( $form_id ) {
		$form = Spiral_Forms_Forms::get( $form_id );
		if ( ! $form ) {
			return current_user_can( 'edit_posts' ) ? '<p class="sf-notice">' . esc_html__( 'Spiral Forms: form not found.', 'spiral-forms' ) . '</p>' : '';
		}

		if ( Spiral_Forms_Settings::get( 'load_css' ) ) {
			wp_enqueue_style( 'spiral-forms' );
		}
		wp_enqueue_script( 'spiral-forms' );
		$card = Spiral_Forms_Payments::card_field( $form );
		if ( $card && Spiral_Forms_Payments::is_ready() ) {
			wp_enqueue_script( 'stripe-js', 'https://js.stripe.com/v3/', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Stripe requires loading the live file.
			wp_enqueue_script( 'spiral-forms-stripe', SPIRAL_FORMS_URL . 'assets/js/stripe.js', array( 'stripe-js', 'spiral-forms' ), SPIRAL_FORMS_VERSION, true );
		}

		$dom_id  = 'sf-form-' . $form['id'];
		$state   = Spiral_Forms_Submission::state( $form['id'] );
		$success = Spiral_Forms_Submission::success_message( $form );

		if ( null !== $success ) {
			return '<div id="' . esc_attr( $dom_id ) . '" class="sf-wrap"><div class="sf-confirmation" role="status" tabindex="-1">' . wp_kses_post( wpautop( $success ) ) . '</div></div>';
		}

		$errors = $state['errors'] ?? array();
		$values = $state['values'] ?? array();

		ob_start();
		?>
		<?php
		$hide_labels = 'hidden' === $form['settings']['label_display'];
		$style       = self::style_vars( $form['settings'] );
		?>
		<div id="<?php echo esc_attr( $dom_id ); ?>" class="sf-wrap<?php echo $hide_labels ? ' sf-labels-hidden' : ''; ?> <?php echo esc_attr( $form['settings']['css_class'] ); ?>"<?php echo $style ? ' style="' . esc_attr( $style ) . '"' : ''; ?>>
			<?php if ( ! empty( $errors['_form'] ) ) : ?>
				<div class="sf-error-summary" role="alert"><?php echo esc_html( $errors['_form'] ); ?></div>
			<?php elseif ( $errors ) : ?>
				<div class="sf-error-summary" role="alert"><?php esc_html_e( 'Please correct the errors below.', 'spiral-forms' ); ?></div>
			<?php endif; ?>
			<?php $multipart = in_array( 'file', array_column( $form['fields'], 'type' ), true ); ?>
			<form class="sf-form" method="post" action="<?php echo esc_url( '#' . $dom_id ); ?>"<?php echo $multipart ? ' enctype="multipart/form-data"' : ''; ?><?php echo $card ? ' data-sf-payment="1"' : ''; ?> novalidate>
				<input type="hidden" name="spiral_form_id" value="<?php echo esc_attr( $form['id'] ); ?>">
				<?php
				$current = array();
				foreach ( $form['fields'] as $field ) {
					$has                     = array_key_exists( $field['id'], $values );
					$current[ $field['id'] ] = $has ? $values[ $field['id'] ] : self::default_value( $field );
				}
				$flat = array();
				foreach ( $current as $k => $v ) {
					$flat[ $k ] = is_array( $v ) && ! wp_is_numeric_array( $v ) ? trim( implode( ' ', array_filter( $v, 'strlen' ) ) ) : $v;
				}
				foreach ( $form['fields'] as $field ) {
					$visible = Spiral_Forms_Forms::is_visible( $field, $flat );
					echo self::render_field( $form['id'], $field, $current[ $field['id'] ], $errors[ $field['id'] ] ?? '', $visible, $hide_labels ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo Spiral_Forms_Spam::render_fields( $form['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
				<div class="sf-submit-row">
					<button type="submit" class="sf-submit"><?php echo esc_html( $form['settings']['submit_text'] ); ?></button>
				</div>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Mount point for Stripe's card box, plus the total line. */
	private static function render_card( $form_id, array $f, $id ) {
		if ( ! Spiral_Forms_Payments::is_ready() ) {
			return current_user_can( 'manage_options' )
				? '<p class="sf-notice">' . esc_html__( 'Stripe is not set up yet: add the API keys in Spiral Forms → Settings → Payments.', 'spiral-forms' ) . '</p>'
				: '<p class="sf-notice">' . esc_html__( 'Online payments are not available right now. Please contact us to pay.', 'spiral-forms' ) . '</p>';
		}
		$form  = Spiral_Forms_Forms::get( $form_id );
		$items = $form ? array_filter( $form['fields'], static function ( $x ) { return 'payment_single' === $x['type']; } ) : array();
		$html  = '<div class="sf-stripe" id="' . esc_attr( $id ) . '" data-sf-stripe'
			. ' data-pk="' . esc_attr( Spiral_Forms_Payments::publishable_key() ) . '"'
			. ' data-currency="' . esc_attr( Spiral_Forms_Payments::currency() ) . '"'
			. ' data-symbol="' . esc_attr( Spiral_Forms_Payments::symbol() ) . '"'
			. ' aria-labelledby="' . esc_attr( $id . '-label' ) . '"></div>';
		if ( count( $items ) > 1 || ( $items && 'user' === reset( $items )['format'] ) ) {
			$html .= '<div class="sf-total">' . esc_html__( 'Total:', 'spiral-forms' ) . ' <strong data-sf-total></strong></div>';
		}
		if ( 'test' === Spiral_Forms_Payments::mode() ) {
			$html .= '<div class="sf-test-mode">' . esc_html__( 'Test mode: no real charges. Use card 4242 4242 4242 4242, any future date and any CVC.', 'spiral-forms' ) . '</div>';
		}
		$html .= '<noscript><p class="sf-notice">' . esc_html__( 'Please enable JavaScript to pay by card.', 'spiral-forms' ) . '</p></noscript>';
		return $html;
	}

	/**
	 * Per-form colors as CSS custom properties (empty = theme/default look).
	 */
	private static function style_vars( array $s ) {
		$map = array(
			'label_color'  => '--sf-label-color',
			'field_bg'     => '--sf-field-bg',
			'field_text'   => '--sf-field-text',
			'field_border' => '--sf-field-border',
			'button_bg'    => '--sf-button-bg',
			'button_text'  => '--sf-button-text',
		);
		$css = '';
		foreach ( $map as $key => $var ) {
			$color = sanitize_hex_color( $s[ $key ] ?? '' );
			if ( $color ) {
				$css .= $var . ':' . $color . ';';
			}
		}
		return $css;
	}

	private static function default_value( array $field ) {
		$parts = Spiral_Forms_Submission::parts( $field );
		if ( $parts ) {
			return array_fill_keys( $parts, '' );
		}
		if ( 'checkbox' === $field['type'] ) {
			return '' === $field['default'] ? array() : array_map( 'trim', explode( ',', $field['default'] ) );
		}
		return $field['default'];
	}

	private static function render_field( $form_id, array $f, $value, $error, $visible = true, $hide_labels = false ) {
		$id       = 'sf-' . $form_id . '-' . $f['id'];
		$name     = 'sf_fields[' . $f['id'] . ']';
		$required = ! empty( $f['required'] );
		$desc_id  = $id . '-desc';
		$err_id   = $id . '-error';
		$describe = trim( ( $f['description'] ? $desc_id : '' ) . ' ' . ( $error ? $err_id : '' ) );
		$aria     = ( $describe ? ' aria-describedby="' . esc_attr( $describe ) . '"' : '' )
			. ( $error ? ' aria-invalid="true"' : '' )
			. ( $required ? ' required aria-required="true"' : '' );
		$parts    = Spiral_Forms_Submission::parts( $f );
		// "Hidden" labels move inside the box as placeholders. Choices, dates and uploads
		// have no box to put text in, so their labels stay visible.
		$inside   = $hide_labels && ! in_array( $f['type'], array( 'checkbox', 'radio', 'date', 'file' ), true );
		$ph_text  = $f['placeholder'] ? $f['placeholder'] : ( $inside ? $f['label'] : '' );
		$ph       = '' !== $ph_text ? ' placeholder="' . esc_attr( $ph_text ) . '"' : '';
		$lbl_cls  = 'sf-label' . ( $inside ? ' sf-sr-only' : '' );
		$is_group = in_array( $f['type'], array( 'checkbox', 'radio' ), true ) || $parts;
		// Fixed prices and the card box have no input of ours to point a <label> at.
		$no_input = 'stripe_card' === $f['type'] || ( 'payment_single' === $f['type'] && 'user' !== $f['format'] );
		if ( $no_input ) {
			$required = false;
			$aria     = $describe ? ' aria-describedby="' . esc_attr( $describe ) . '"' : '';
			$inside   = false;
			$lbl_cls  = 'sf-label';
		}
		if ( 'stripe_card' === $f['type'] ) {
			$required = true; // Shown with a star; always needed when a payment is due.
		}
		if ( 'captcha' === $f['type'] ) {
			// The question sits beside the box, so the label never moves inside it.
			$required = true;
			$ph_text  = (string) $f['placeholder'];
			$ph       = '' !== $ph_text ? ' placeholder="' . esc_attr( $ph_text ) . '"' : '';
			$lbl_cls  = 'sf-label' . ( $hide_labels ? ' sf-sr-only' : '' );
			$aria     = ( $describe ? ' aria-describedby="' . esc_attr( $describe ) . '"' : '' ) . ( $error ? ' aria-invalid="true"' : '' ) . ' required aria-required="true"';
		}
		if ( ! empty( $f['hide_label'] ) && false === strpos( $lbl_cls, 'sf-sr-only' ) ) {
			$lbl_cls .= ' sf-sr-only'; // Per-field "Hide label": still read by screen readers.
		}

		$classes = 'sf-field sf-field-' . $f['type'] . ( $error ? ' sf-has-error' : '' ) . ( $f['css_class'] ? ' ' . $f['css_class'] : '' )
			. ( 'payment_single' === $f['type'] && 'hidden' === $f['format'] ? ' sf-price-hidden' : '' );
		$star    = $required ? ' <span class="sf-required" aria-hidden="true">*</span>' : '';
		$label   = esc_html( $f['label'] ) . $star;

		$cond  = Spiral_Forms_Forms::normalize_conditional( $f['conditional'] );
		$attrs = ' data-sf-field="' . esc_attr( $f['id'] ) . '"';
		if ( $cond['enabled'] ) {
			$attrs .= ' data-sf-cond="' . esc_attr( wp_json_encode( $cond ) ) . '"';
		}
		if ( ! $visible ) {
			$attrs .= ' hidden';
		}
		$html = '<div class="' . esc_attr( $classes ) . '"' . $attrs . '>';

		if ( $no_input ) {
			$html .= '<div class="' . esc_attr( $lbl_cls ) . '" id="' . esc_attr( $id . '-label' ) . '">' . $label . '</div>';
		} elseif ( $is_group ) {
			$html .= '<fieldset' . ( $describe ? ' aria-describedby="' . esc_attr( $describe ) . '"' : '' ) . '><legend class="' . esc_attr( $lbl_cls ) . '">' . $label . '</legend>';
		} else {
			$html .= '<label class="' . esc_attr( $lbl_cls ) . '" for="' . esc_attr( $id ) . '">' . $label . '</label>';
		}

		$str = is_array( $value ) ? '' : (string) $value;

		if ( $parts ) {
			$value  = is_array( $value ) ? $value : array();
			$labels = array(
				'first'    => array( __( 'First Name', 'spiral-forms' ), 'given-name', 'sf-col-half' ),
				'last'     => array( __( 'Last Name', 'spiral-forms' ), 'family-name', 'sf-col-half' ),
				'address1' => array( __( 'Address Line 1', 'spiral-forms' ), 'address-line1', 'sf-col-full' ),
				'address2' => array( __( 'Address Line 2', 'spiral-forms' ), 'address-line2', 'sf-col-full' ),
				'city'     => array( __( 'City', 'spiral-forms' ), 'address-level2', 'sf-col-half' ),
				'state'    => array( __( 'State', 'spiral-forms' ), 'address-level1', 'sf-col-quarter' ),
				'postal'   => array( __( 'ZIP Code', 'spiral-forms' ), 'postal-code', 'sf-col-quarter' ),
			);
			$html .= '<div class="sf-parts">';
			foreach ( $parts as $p ) {
				$pid   = $id . '-' . $p;
				$req   = $required && 'address2' !== $p;
				$html .= '<div class="sf-part ' . esc_attr( $labels[ $p ][2] ) . '">'
					. '<input type="text" id="' . esc_attr( $pid ) . '" name="' . esc_attr( $name . '[' . $p . ']' ) . '" value="' . esc_attr( $value[ $p ] ?? '' ) . '" autocomplete="' . esc_attr( $labels[ $p ][1] ) . '"'
					. ( 'state' === $p ? ' maxlength="2"' : '' ) . ( 'postal' === $p ? ' inputmode="numeric"' : '' )
					. ( $req ? ' required aria-required="true"' : '' ) . ( $error ? ' aria-invalid="true"' : '' )
					. ( $inside ? ' placeholder="' . esc_attr( $labels[ $p ][0] ) . '"' : '' ) . '>'
					. '<label class="sf-sublabel' . ( $inside ? ' sf-sr-only' : '' ) . '" for="' . esc_attr( $pid ) . '">' . esc_html( $labels[ $p ][0] ) . '</label></div>';
			}
			$html .= '</div>';
		}

		switch ( $parts ? '_parts' : $f['type'] ) {
			case '_parts':
				break;

			case 'payment_single':
				if ( 'user' === $f['format'] ) {
					$html .= '<div class="sf-money"><span class="sf-money-symbol" aria-hidden="true">' . esc_html( Spiral_Forms_Payments::symbol() ) . '</span>'
						. '<input type="text" inputmode="decimal" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $str ) . '" data-sf-price-user' . $ph . $aria . '></div>';
				} else {
					$cents = Spiral_Forms_Payments::item_cents( $f );
					$html .= '<div class="sf-price" data-sf-price="' . (int) $cents . '" aria-labelledby="' . esc_attr( $id . '-label' ) . '">' . esc_html( Spiral_Forms_Payments::format( $cents ) ) . '</div>';
				}
				break;

			case 'stripe_card':
				$html .= self::render_card( $form_id, $f, $id );
				break;

			case 'textarea':
				$html .= '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="5"' . $ph . $aria . '>' . esc_textarea( $str ) . '</textarea>';
				break;

			case 'select':
				$html .= '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $aria . '>';
				$html .= '<option value="">' . esc_html( '' !== $ph_text ? $ph_text : __( '— Select —', 'spiral-forms' ) ) . '</option>';
				foreach ( $f['options'] as $opt ) {
					$html .= '<option value="' . esc_attr( $opt ) . '"' . selected( $str, $opt, false ) . '>' . esc_html( $opt ) . '</option>';
				}
				$html .= '</select>';
				break;

			case 'captcha':
				$ch    = Spiral_Forms_Captcha::challenge( $form_id, $f );
				$html .= '<div class="sf-captcha-row" data-sf-captcha="' . esc_attr( $f['id'] ) . '">'
					. '<span class="sf-captcha-question" aria-live="polite">' . esc_html( $ch['question'] ) . '</span> '
					. '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[answer]' ) . '" value="" autocomplete="off" inputmode="' . ( 'qa' === $f['captcha_type'] ? 'text' : 'numeric' ) . '"' . $ph . $aria . '>'
					. '<input type="hidden" class="sf-captcha-token" name="' . esc_attr( $name . '[token]' ) . '" value="' . esc_attr( $ch['token'] ) . '">'
					. '</div>';
				break;

			case 'file':
				$exts  = Spiral_Forms_Uploads::extensions( $f );
				$max   = Spiral_Forms_Uploads::max_files( $f );
				$bytes = Spiral_Forms_Uploads::max_bytes( $f );
				$html .= '<input type="file" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'sf_files[' . $f['id'] . '][]' ) . '"'
					. ( $max > 1 ? ' multiple' : '' )
					. ' accept="' . esc_attr( implode( ',', array_map( static function ( $e ) { return '.' . $e; }, $exts ) ) ) . '"'
					. ' data-max-files="' . (int) $max . '" data-max-bytes="' . (int) $bytes . '"' . $aria . '>';
				$html .= '<div class="sf-file-hint">' . esc_html(
					sprintf(
						/* translators: 1: file count, 2: size, 3: extensions */
						_n( 'Up to %1$d file, %2$s max. Allowed: %3$s', 'Up to %1$d files, %2$s each. Allowed: %3$s', $max, 'spiral-forms' ),
						$max,
						size_format( $bytes ),
						implode( ', ', $exts )
					)
				) . '</div>';
				break;

			case 'checkbox':
			case 'radio':
				$checked_vals = (array) $value;
				$input_name   = 'checkbox' === $f['type'] ? $name . '[]' : $name;
				$html        .= '<div class="sf-choices">';
				foreach ( $f['options'] as $i => $opt ) {
					$oid   = $id . '-' . $i;
					$html .= '<label class="sf-choice" for="' . esc_attr( $oid ) . '"><input type="' . esc_attr( $f['type'] ) . '" id="' . esc_attr( $oid ) . '" name="' . esc_attr( $input_name ) . '" value="' . esc_attr( $opt ) . '"'
						. ( in_array( $opt, $checked_vals, true ) ? ' checked' : '' )
						. ( 'radio' === $f['type'] && $required ? ' required' : '' ) . '> ' . esc_html( $opt ) . '</label>';
				}
				$html .= '</div>';
				break;

			default:
				$type_map = array(
					'name'   => 'text',
					'email'  => 'email',
					'phone'  => 'tel',
					'text'   => 'text',
					'number' => 'number',
					'date'   => 'date',
				);
				$auto_map = array(
					'name'  => 'name',
					'email' => 'email',
					'phone' => 'tel',
				);
				$type     = $type_map[ $f['type'] ] ?? 'text';
				$extra    = isset( $auto_map[ $f['type'] ] ) ? ' autocomplete="' . $auto_map[ $f['type'] ] . '"' : '';
				if ( 'number' === $f['type'] || 'date' === $f['type'] ) {
					$extra .= '' !== $f['min'] && 'number' === $f['type'] ? ' min="' . esc_attr( $f['min'] ) . '"' : '';
					$extra .= '' !== $f['max'] && 'number' === $f['type'] ? ' max="' . esc_attr( $f['max'] ) . '"' : '';
					$extra .= 'number' === $f['type'] ? ' step="any"' : '';
				}
				$html .= '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $str ) . '"' . $ph . $extra . $aria . '>';
		}

		if ( $is_group ) {
			$html .= '</fieldset>';
		}
		if ( $f['description'] ) {
			$html .= '<div class="sf-description" id="' . esc_attr( $desc_id ) . '">' . wp_kses_post( $f['description'] ) . '</div>';
		}
		if ( $error ) {
			$html .= '<div class="sf-error" id="' . esc_attr( $err_id ) . '">' . esc_html( $error ) . '</div>';
		}
		$html .= '</div>';

		return $html;
	}
}
