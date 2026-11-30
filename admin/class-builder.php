<?php
defined( 'ABSPATH' ) || exit;

/**
 * Form builder screen. The UI is rendered by assets/js/builder.js from a JSON
 * definition; on save, the JSON is posted back and sanitized server-side.
 */
class Spiral_Forms_Builder {

	public static function init() {
		add_action( 'admin_post_spiral_forms_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'spiral-forms-edit' ) ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'spiral-forms-builder', SPIRAL_FORMS_URL . 'assets/js/builder.js', array( 'jquery', 'jquery-ui-sortable', 'wp-color-picker' ), SPIRAL_FORMS_VERSION, true );

		$types = array();
		foreach ( Spiral_Forms_Forms::field_types() as $key => $t ) {
			$types[] = array(
				'type'    => $key,
				'label'   => $t['label'],
				'options' => (bool) $t['options'],
			);
		}
		wp_localize_script(
			'spiral-forms-builder',
			'SpiralFormsBuilder',
			array(
				'types'     => $types,
				'smartTags' => Spiral_Forms_Smart_Tags::available(),
				'defaultExtensions' => Spiral_Forms_Uploads::DEFAULT_EXTENSIONS,
				'mc'        => array(
					'ready'    => Spiral_Forms_Mailchimp::is_ready(),
					'nonce'    => wp_create_nonce( 'spiral_forms_mc' ),
					'ajax'     => admin_url( 'admin-ajax.php' ),
					'settings' => admin_url( 'admin.php?page=spiral-forms-settings#mailchimp' ),
				),
				'i18n'      => array(
					'label'        => __( 'Label', 'spiral-forms' ),
					'fieldId'      => __( 'Field ID (used in smart tags)', 'spiral-forms' ),
					'required'     => __( 'Required', 'spiral-forms' ),
					'placeholder'  => __( 'Placeholder', 'spiral-forms' ),
					'description'  => __( 'Description', 'spiral-forms' ),
					'default'      => __( 'Default value', 'spiral-forms' ),
					'options'      => __( 'Choices (one per line)', 'spiral-forms' ),
					'min'          => __( 'Minimum', 'spiral-forms' ),
					'max'          => __( 'Maximum', 'spiral-forms' ),
					'cssClass'     => __( 'CSS classes', 'spiral-forms' ),
					'remove'       => __( 'Remove', 'spiral-forms' ),
					'duplicate'    => __( 'Duplicate', 'spiral-forms' ),
					'moveUp'       => __( 'Move up', 'spiral-forms' ),
					'moveDown'     => __( 'Move down', 'spiral-forms' ),
					'confirmDel'   => __( 'Remove this field?', 'spiral-forms' ),
					'noFields'     => __( 'Add fields using the buttons on the left.', 'spiral-forms' ),
					'enabled'      => __( 'Enabled', 'spiral-forms' ),
					'name'         => __( 'Name', 'spiral-forms' ),
					'sendTo'       => __( 'Send to', 'spiral-forms' ),
					'subject'      => __( 'Subject', 'spiral-forms' ),
					'message'      => __( 'Message', 'spiral-forms' ),
					'fromName'     => __( 'From name', 'spiral-forms' ),
					'fromEmail'    => __( 'From email (blank = site default / SMTP plugin)', 'spiral-forms' ),
					'replyTo'      => __( 'Reply-to', 'spiral-forms' ),
					'notification' => __( 'Notification', 'spiral-forms' ),
					'newChoice'    => __( 'First choice', 'spiral-forms' ),
					'insertTag'    => __( 'Insert field tag…', 'spiral-forms' ),
					'nameFormat'   => __( 'Format', 'spiral-forms' ),
					'mcNoKey'      => __( 'Mailchimp isn\'t connected yet. Add the API key under', 'spiral-forms' ),
					'mcSettings'   => __( 'Spiral Forms → Settings → Mailchimp', 'spiral-forms' ),
					'mcEnable'     => __( 'Mailchimp', 'spiral-forms' ),
					'mcEnableLabel' => __( 'Add people who submit this form to a Mailchimp audience', 'spiral-forms' ),
					'mcAudience'   => __( 'Audience', 'spiral-forms' ),
					'mcChoose'     => __( '— Choose an audience —', 'spiral-forms' ),
					'mcEmail'      => __( 'Email field', 'spiral-forms' ),
					'mcFirstEmail' => __( 'First Email field (default)', 'spiral-forms' ),
					'mcMap'        => __( 'Other fields', 'spiral-forms' ),
					'mcMcField'    => __( 'Mailchimp field', 'spiral-forms' ),
					'mcFormField'  => __( 'Form field', 'spiral-forms' ),
					'mcAddRow'     => __( '+ Add field', 'spiral-forms' ),
					'mcAuto'       => __( 'Auto-match', 'spiral-forms' ),
					'mcMapNote'    => __( 'Send form answers into Mailchimp fields (first/last name, phone, birthday, custom fields). Dates go into Mailchimp birthday fields as MM/DD automatically.', 'spiral-forms' ),
					'mcFirst'      => __( 'first', 'spiral-forms' ),
					'mcLast'       => __( 'last', 'spiral-forms' ),
					'mcTags'       => __( 'Tags', 'spiral-forms' ),
					'mcTagsNote'   => __( 'Comma separated. Added to everyone who submits this form.', 'spiral-forms' ),
					'mcOptin'      => __( 'Double opt-in', 'spiral-forms' ),
					'mcOptinLabel' => __( 'Mailchimp emails new people to confirm before they\'re subscribed', 'spiral-forms' ),
					'mcConsent'    => __( 'Only if ticked', 'spiral-forms' ),
					'mcAlways'     => __( 'Always subscribe', 'spiral-forms' ),
					'mcConsentNote' => __( 'Pick a checkbox field (e.g. "Yes, send me news & offers") to subscribe only people who tick it.', 'spiral-forms' ),
					'mcError'      => __( 'Could not load audiences from Mailchimp.', 'spiral-forms' ),
					'hideLabel'    => __( 'Hide label (still read by screen readers)', 'spiral-forms' ),
					'captchaType'  => __( 'Type', 'spiral-forms' ),
					'captchaMath'  => __( 'Math (random sum, e.g. 8 + 12)', 'spiral-forms' ),
					'captchaQa'    => __( 'Question & Answer', 'spiral-forms' ),
					'captchaPairs' => __( 'Questions, one per line: Question | Answer (one is picked at random; answers ignore capitals)', 'spiral-forms' ),
					'captchaNote'  => __( 'Always required, and always shown (no show/hide rules). A new question appears on every page load and after a wrong answer. Nothing from this field is saved or emailed.', 'spiral-forms' ),
					'extensions'   => __( 'Allowed file types (comma separated)', 'spiral-forms' ),
					/* translators: %s: server upload limit */
					'maxSize'      => sprintf( __( 'Max size per file, MB (server limit %s)', 'spiral-forms' ), size_format( wp_max_upload_size() ) ),
					'maxFiles'     => __( 'Max number of files', 'spiral-forms' ),
					'attachFiles'  => __( 'Attach uploaded files to this email (up to 20 MB total; links are always included)', 'spiral-forms' ),
					'nameSimple'   => __( 'Single box', 'spiral-forms' ),
					'nameFirstLast' => __( 'First and last name', 'spiral-forms' ),
					'condEnable'   => __( 'Only show this field in some cases', 'spiral-forms' ),
					'condShow'     => __( 'Show', 'spiral-forms' ),
					'condHide'     => __( 'Hide', 'spiral-forms' ),
					'condWhen'     => __( 'this field when', 'spiral-forms' ),
					'condAll'      => __( 'all', 'spiral-forms' ),
					'condAny'      => __( 'any', 'spiral-forms' ),
					'condOfThese'  => __( 'of these match:', 'spiral-forms' ),
					'condAddRule'  => __( '+ Add rule', 'spiral-forms' ),
					'opIs'         => __( 'is', 'spiral-forms' ),
					'opIsNot'      => __( 'is not', 'spiral-forms' ),
					'opContains'   => __( 'contains', 'spiral-forms' ),
					'opEmpty'      => __( 'is empty', 'spiral-forms' ),
					'opNotEmpty'   => __( 'is not empty', 'spiral-forms' ),
					'price'        => __( 'Price', 'spiral-forms' ),
					'minAmount'    => __( 'Minimum amount (optional)', 'spiral-forms' ),
					'priceFormat'  => __( 'Amount', 'spiral-forms' ),
					'priceSingle'  => __( 'Fixed price, shown on the form', 'spiral-forms' ),
					'priceHidden'  => __( 'Fixed price, hidden (still charged)', 'spiral-forms' ),
					'priceUser'    => __( 'Customer enters the amount', 'spiral-forms' ),
					'cardNote'     => __( 'Stripe collects the card details securely; they never touch this site. The amount charged is the total of the visible Payment Items. Set up the Stripe keys in Spiral Forms → Settings.', 'spiral-forms' ),
					'oneCard'      => __( 'A form can only have one Credit Card field.', 'spiral-forms' ),
					'noReceipt'    => __( '— No Stripe receipt —', 'spiral-forms' ),
				),
			)
		);
	}

	public static function page() {
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			return;
		}
		$form_id = isset( $_GET['form_id'] ) ? absint( $_GET['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$form    = $form_id ? Spiral_Forms_Forms::get( $form_id ) : null;

		if ( $form_id && ! $form ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Form not found.', 'spiral-forms' ) . '</p></div>';
			return;
		}
		if ( ! $form ) {
			$form = array(
				'id'       => 0,
				'title'    => '',
				'fields'   => Spiral_Forms_Forms::default_fields(),
				'settings' => Spiral_Forms_Forms::default_settings(),
			);
			$form['fields'] = array_map( array( 'Spiral_Forms_Forms', 'normalize_field' ), $form['fields'] );
		}
		$json = wp_json_encode(
			array(
				'fields'   => $form['fields'],
				'settings' => $form['settings'],
			)
		);
		?>
		<div class="wrap sf-admin sf-builder-wrap">
			<h1 class="wp-heading-inline"><?php echo $form['id'] ? esc_html__( 'Edit Form', 'spiral-forms' ) : esc_html__( 'Add New Form', 'spiral-forms' ); ?></h1>
			<?php if ( $form['id'] ) : ?>
				<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=spiral-forms-entries&form_id=' . $form['id'] ) ); ?>"><?php esc_html_e( 'View Entries', 'spiral-forms' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">
			<?php Spiral_Forms_Admin::notices(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="sf-builder-form">
				<input type="hidden" name="action" value="spiral_forms_save">
				<input type="hidden" name="form_id" value="<?php echo (int) $form['id']; ?>">
				<?php wp_nonce_field( 'spiral_forms_save' ); ?>
				<textarea name="form_data" id="sf-form-data" hidden><?php echo esc_textarea( $json ); ?></textarea>

				<div class="sf-builder-top">
					<input type="text" name="form_title" class="sf-title" value="<?php echo esc_attr( $form['title'] ); ?>" placeholder="<?php esc_attr_e( 'Form name', 'spiral-forms' ); ?>" required>
					<?php if ( $form['id'] ) : ?>
						<input type="text" readonly class="sf-shortcode" value="<?php echo esc_attr( '[spiral_form id="' . $form['id'] . '"]' ); ?>" onclick="this.select()">
					<?php endif; ?>
					<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save Form', 'spiral-forms' ); ?></button>
				</div>

				<nav class="nav-tab-wrapper sf-tabs">
					<a href="#fields" class="nav-tab nav-tab-active" data-tab="fields"><?php esc_html_e( 'Fields', 'spiral-forms' ); ?></a>
					<a href="#settings" class="nav-tab" data-tab="settings"><?php esc_html_e( 'Settings', 'spiral-forms' ); ?></a>
					<a href="#notifications" class="nav-tab" data-tab="notifications"><?php esc_html_e( 'Notifications', 'spiral-forms' ); ?></a>
					<a href="#mailchimp" class="nav-tab" data-tab="mailchimp"><?php esc_html_e( 'Mailchimp', 'spiral-forms' ); ?></a>
				</nav>

				<div class="sf-tab-panel" data-panel="fields">
					<div class="sf-builder">
						<aside class="sf-palette">
							<h3><?php esc_html_e( 'Add Field', 'spiral-forms' ); ?></h3>
							<div id="sf-palette-buttons"></div>
						</aside>
						<div class="sf-canvas">
							<ul id="sf-fields"></ul>
						</div>
					</div>
				</div>

				<div class="sf-tab-panel" data-panel="settings" hidden>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="sf-s-submit_text"><?php esc_html_e( 'Submit button text', 'spiral-forms' ); ?></label></th>
							<td><input type="text" class="regular-text" id="sf-s-submit_text" data-setting="submit_text"></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'After submission', 'spiral-forms' ); ?></th>
							<td>
								<label><input type="radio" name="sf_confirm_type" value="message" data-setting="confirmation_type"> <?php esc_html_e( 'Show a message', 'spiral-forms' ); ?></label><br>
								<label><input type="radio" name="sf_confirm_type" value="redirect" data-setting="confirmation_type"> <?php esc_html_e( 'Redirect to a URL', 'spiral-forms' ); ?></label>
							</td>
						</tr>
						<tr class="sf-when-message">
							<th><label for="sf-s-confirmation_message"><?php esc_html_e( 'Confirmation message', 'spiral-forms' ); ?></label></th>
							<td><textarea class="large-text" rows="4" id="sf-s-confirmation_message" data-setting="confirmation_message"></textarea>
								<p class="description"><?php esc_html_e( 'Smart tags like {field:name} work here.', 'spiral-forms' ); ?></p></td>
						</tr>
						<tr class="sf-when-redirect">
							<th><label for="sf-s-redirect_url"><?php esc_html_e( 'Redirect URL', 'spiral-forms' ); ?></label></th>
							<td><input type="url" class="regular-text" id="sf-s-redirect_url" data-setting="redirect_url" placeholder="https://"></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Entries', 'spiral-forms' ); ?></th>
							<td>
								<label><input type="checkbox" data-setting="store_entries"> <?php esc_html_e( 'Save entries in the database', 'spiral-forms' ); ?></label><br>
								<label><input type="checkbox" data-setting="store_spam"> <?php esc_html_e( 'Keep blocked spam in Entries → Spam (so a real lead flagged by mistake isn\'t lost)', 'spiral-forms' ); ?></label>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Spam protection', 'spiral-forms' ); ?></th>
							<td>
								<label><input type="checkbox" data-setting="use_captcha"> <?php esc_html_e( 'Use the site\'s CAPTCHA (Turnstile or reCAPTCHA, from Spiral Forms → Settings)', 'spiral-forms' ); ?></label><br>
								<label><input type="checkbox" data-setting="spam_filter"> <?php esc_html_e( 'Use the content filter (blocked words, links, email domains, countries)', 'spiral-forms' ); ?></label>
								<p class="description"><?php esc_html_e( 'The hidden honeypot and the too-fast check are always on. Add a Custom Captcha field for a math or question check.', 'spiral-forms' ); ?></p>
							</td>
						</tr>
						<tr>
							<th><label for="sf-s-retention_days"><?php esc_html_e( 'Delete entries after', 'spiral-forms' ); ?></label></th>
							<td><input type="number" min="0" step="1" class="small-text" id="sf-s-retention_days" data-setting="retention_days"> <?php esc_html_e( 'days (0 = keep forever)', 'spiral-forms' ); ?></td>
						</tr>
						<tr class="sf-when-payment">
							<th><label for="sf-s-payment_description"><?php esc_html_e( 'Payment description', 'spiral-forms' ); ?></label></th>
							<td><input type="text" class="regular-text" id="sf-s-payment_description" data-setting="payment_description">
								<p class="description"><?php esc_html_e( 'Shown in Stripe and on the customer\'s card statement details. Blank = form name.', 'spiral-forms' ); ?></p></td>
						</tr>
						<tr class="sf-when-payment">
							<th><label for="sf-s-payment_receipt_field"><?php esc_html_e( 'Stripe receipt email', 'spiral-forms' ); ?></label></th>
							<td><select id="sf-s-payment_receipt_field" data-setting="payment_receipt_field"></select>
								<p class="description"><?php esc_html_e( 'Stripe emails its receipt to this address (if receipts are turned on in the Stripe account).', 'spiral-forms' ); ?></p></td>
						</tr>
						<tr>
							<th><label for="sf-s-css_class"><?php esc_html_e( 'Form CSS classes', 'spiral-forms' ); ?></label></th>
							<td><input type="text" class="regular-text" id="sf-s-css_class" data-setting="css_class"></td>
						</tr>
					</table>

					<h2 class="sf-section-title"><?php esc_html_e( 'Appearance', 'spiral-forms' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><?php esc_html_e( 'Labels', 'spiral-forms' ); ?></th>
							<td>
								<label><input type="radio" name="sf_label_display" value="above" data-setting="label_display"> <?php esc_html_e( 'Above each field', 'spiral-forms' ); ?></label><br>
								<label><input type="radio" name="sf_label_display" value="hidden" data-setting="label_display"> <?php esc_html_e( 'Hidden: show the label inside the box (as placeholder text)', 'spiral-forms' ); ?></label>
								<p class="description"><?php esc_html_e( 'A field\'s own Placeholder is used if it has one, otherwise its label. Name fields show "First Name" / "Last Name". Labels stay readable to screen readers. Checkboxes, multiple choice, dates and file uploads keep their labels, since they have no box to put text in.', 'spiral-forms' ); ?></p>
							</td>
						</tr>
						<?php
						$colors = array(
							'label_color'  => __( 'Label color', 'spiral-forms' ),
							'field_bg'     => __( 'Field background', 'spiral-forms' ),
							'field_text'   => __( 'Field text (and placeholder) color', 'spiral-forms' ),
							'field_border' => __( 'Field border', 'spiral-forms' ),
							'button_bg'    => __( 'Button color', 'spiral-forms' ),
							'button_text'  => __( 'Button text color', 'spiral-forms' ),
						);
						foreach ( $colors as $key => $text ) :
							?>
							<tr>
								<th><label for="sf-s-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $text ); ?></label></th>
								<td><input type="text" class="sf-color" id="sf-s-<?php echo esc_attr( $key ); ?>" data-setting="<?php echo esc_attr( $key ); ?>" placeholder="#ffffff"></td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<th></th>
							<td><p class="description"><?php esc_html_e( 'Leave a color empty (Clear) to keep the default look.', 'spiral-forms' ); ?></p></td>
						</tr>
					</table>
				</div>

				<div class="sf-tab-panel" data-panel="mailchimp" hidden>
					<div id="sf-mailchimp"></div>
				</div>

				<div class="sf-tab-panel" data-panel="notifications" hidden>
					<div class="sf-tags-help">
						<strong><?php esc_html_e( 'Smart tags:', 'spiral-forms' ); ?></strong>
						<span id="sf-tag-list"></span>
					</div>
					<div id="sf-notifications"></div>
					<p><button type="button" class="button" id="sf-add-notification"><?php esc_html_e( '+ Add notification', 'spiral-forms' ); ?></button></p>
				</div>

				<p class="sf-builder-bottom"><button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save Form', 'spiral-forms' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function save() {
		check_admin_referer( 'spiral_forms_save' );
		if ( ! current_user_can( Spiral_Forms_Admin::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'spiral-forms' ) );
		}
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$title   = isset( $_POST['form_title'] ) ? sanitize_text_field( wp_unslash( $_POST['form_title'] ) ) : '';
		$data    = isset( $_POST['form_data'] ) ? json_decode( wp_unslash( $_POST['form_data'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Spiral_Forms_Forms::sanitize().

		if ( $form_id && ! Spiral_Forms_Forms::get( $form_id ) ) {
			wp_die( esc_html__( 'Form not found.', 'spiral-forms' ) );
		}

		$result = Spiral_Forms_Forms::save( $form_id, $title, is_array( $data ) ? $data : array() );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=spiral-forms-edit&form_id=' . $result . '&sf_msg=saved' ) );
		exit;
	}
}
