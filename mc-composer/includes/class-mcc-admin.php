<?php
/**
 * wp-admin screens: Newsletter → Write (compose + history) and Settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Admin {

	const CAP = 'manage_options';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_mcc_compose', array( $this, 'handle_compose' ) );
	}

	/* =========================================================
	 * Menu and assets
	 * ======================================================= */

	public function menu() {
		add_menu_page( __( 'Newsletter', 'mc-composer' ), __( 'Newsletter', 'mc-composer' ), self::CAP, 'mcc-compose', array( $this, 'page_compose' ), 'dashicons-email-alt', 26 );
		add_submenu_page( 'mcc-compose', __( 'Write newsletter', 'mc-composer' ), __( 'Write', 'mc-composer' ), self::CAP, 'mcc-compose', array( $this, 'page_compose' ) );
		add_submenu_page( 'mcc-compose', __( 'Newsletter settings', 'mc-composer' ), __( 'Settings', 'mc-composer' ), self::CAP, 'mcc-settings', array( $this, 'page_settings' ) );
	}

	public function assets( $hook ) {
		if ( false === strpos( $hook, 'mcc-' ) ) {
			return;
		}
		wp_enqueue_style( 'mcc-admin', MCC_URL . 'assets/admin.css', array(), MCC_VERSION );

		if ( false !== strpos( $hook, 'mcc-compose' ) ) {
			wp_enqueue_media();
			wp_enqueue_editor();
			wp_enqueue_script( 'mcc-admin', MCC_URL . 'assets/admin.js', array( 'jquery', 'jquery-ui-sortable' ), MCC_VERSION, true );
			wp_localize_script( 'mcc-admin', 'MCC', array(
				'pickImage'    => __( 'Choose a photo', 'mc-composer' ),
				'pickFile'     => __( 'Choose a file for the button', 'mc-composer' ),
				'useThis'      => __( 'Use this', 'mc-composer' ),
				'confirmItem'  => __( 'Remove this item?', 'mc-composer' ),
				'untitled'     => __( '(no heading yet)', 'mc-composer' ),
				'needTitles'   => __( 'Fill in all title fields first. The empty ones are marked in red.', 'mc-composer' ),
			) );
		}
	}

	/* =========================================================
	 * Settings
	 * ======================================================= */

	public function register_settings() {
		register_setting( 'mcc_settings', 'mcc_api_key', array( 'sanitize_callback' => array( $this, 'sanitize_key_field' ) ) );
		register_setting( 'mcc_settings', 'mcc_list_id', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'mcc_settings', 'mcc_from_name', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'mcc_settings', 'mcc_reply_to', array( 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( 'mcc_settings', 'mcc_ai_can_send', array( 'sanitize_callback' => function ( $v ) { return $v ? '1' : ''; } ) );
	}

	/** An empty field keeps the saved key, so it never has to be printed back into the page. */
	public function sanitize_key_field( $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return get_option( 'mcc_api_key', '' );
		}
		delete_transient( 'mcc_lists' );
		return $value;
	}

	public function page_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$api        = MCC_Api::from_settings();
		$from_const = defined( 'MCC_API_KEY' );
		$lists      = null;
		$conn_error = null;

		if ( $api->is_configured() ) {
			$lists = get_transient( 'mcc_lists' );
			if ( false === $lists ) {
				$res = $api->lists();
				if ( is_wp_error( $res ) ) {
					$conn_error = $res->get_error_message();
					$lists      = null;
				} else {
					$lists = $res['lists'] ?? array();
					set_transient( 'mcc_lists', $lists, 10 * MINUTE_IN_SECONDS );
				}
			}
		}
		?>
		<div class="wrap mcc-wrap">
			<h1><?php esc_html_e( 'Newsletter settings', 'mc-composer' ); ?></h1>

			<?php if ( $conn_error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $conn_error ); ?></p></div>
			<?php elseif ( is_array( $lists ) ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Connected to Mailchimp.', 'mc-composer' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'mcc_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mcc_api_key"><?php esc_html_e( 'Mailchimp API key', 'mc-composer' ); ?></label></th>
						<td>
							<?php if ( $from_const ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php (MCC_API_KEY).', 'mc-composer' ); ?></p>
							<?php else : ?>
								<input type="password" id="mcc_api_key" name="mcc_api_key" class="regular-text" autocomplete="off"
									placeholder="<?php echo get_option( 'mcc_api_key' ) ? esc_attr__( 'Saved. Leave empty to keep it.', 'mc-composer' ) : 'xxxxxxxxxxxxxxxx-us21'; ?>">
								<p class="description"><?php esc_html_e( 'In Mailchimp: Profile, Extras, API keys. Safer: put define( \'MCC_API_KEY\', \'...\' ); in wp-config.php instead.', 'mc-composer' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mcc_list_id"><?php esc_html_e( 'Audience', 'mc-composer' ); ?></label></th>
						<td>
							<?php if ( is_array( $lists ) && $lists ) : ?>
								<select id="mcc_list_id" name="mcc_list_id">
									<?php foreach ( $lists as $l ) : ?>
										<option value="<?php echo esc_attr( $l['id'] ); ?>" <?php selected( get_option( 'mcc_list_id' ), $l['id'] ); ?>>
											<?php echo esc_html( $l['name'] . ' (' . (int) ( $l['stats']['member_count'] ?? 0 ) . ')' ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<input type="text" id="mcc_list_id" name="mcc_list_id" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_list_id' ) ); ?>">
								<p class="description"><?php esc_html_e( 'Save a working API key first, and your audiences appear here to pick from.', 'mc-composer' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mcc_from_name"><?php esc_html_e( 'From name', 'mc-composer' ); ?></label></th>
						<td><input type="text" id="mcc_from_name" name="mcc_from_name" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_from_name', get_bloginfo( 'name' ) ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="mcc_reply_to"><?php esc_html_e( 'From / reply-to email', 'mc-composer' ); ?></label></th>
						<td>
							<input type="email" id="mcc_reply_to" name="mcc_reply_to" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_reply_to', get_option( 'admin_email' ) ) ); ?>">
							<p class="description"><?php esc_html_e( 'Must be an address or domain you verified in Mailchimp.', 'mc-composer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'AI assistants', 'mc-composer' ); ?></th>
						<td>
							<p><?php esc_html_e( 'With the MCP Adapter plugin, an AI assistant like Claude can write drafts, add photos, pick templates and send test emails as your user.', 'mc-composer' ); ?></p>
							<label><input type="checkbox" name="mcc_ai_can_send" value="1" <?php checked( get_option( 'mcc_ai_can_send' ), '1' ); ?>> <?php esc_html_e( 'Also allow AI assistants to send the newsletter to the whole audience', 'mc-composer' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default: then only a person can press Send to audience on the Write page.', 'mc-composer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Templates', 'mc-composer' ); ?></th>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=mcc-templates' ) ); ?>"><?php esc_html_e( 'Manage templates', 'mc-composer' ); ?> &rarr;</a></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<p class="description"><?php
				/* translators: %s: version number */
				printf( esc_html__( 'Mailchimp Composer version %s', 'mc-composer' ), esc_html( MCC_VERSION ) );
			?></p>
		</div>
		<?php
	}

	/* =========================================================
	 * Compose page
	 * ======================================================= */

	private function get_draft() {
		return MCC_Service::get_draft( get_current_user_id() );
	}

	public function page_compose() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$uid     = get_current_user_id();
		$draft   = $this->get_draft();
		$notice  = get_transient( 'mcc_notice_' . $uid );
		$preview = isset( $_GET['preview'] ) ? get_transient( 'mcc_preview_' . $uid ) : false; // phpcs:ignore WordPress.Security.NonceVerification
		delete_transient( 'mcc_notice_' . $uid );

		$ready = MCC_Service::is_ready();
		?>
		<div class="wrap mcc-wrap">
			<h1><?php esc_html_e( 'Write newsletter', 'mc-composer' ); ?></h1>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo wp_kses_post( $notice['msg'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $ready ) : ?>
				<div class="notice notice-warning"><p>
					<?php
					printf(
						/* translators: %s: settings link */
						wp_kses_post( __( 'Finish the <a href="%s">settings</a> first: API key, audience and from address.', 'mc-composer' ) ),
						esc_url( admin_url( 'admin.php?page=mcc-settings' ) )
					);
					?>
				</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="mcc-form">
				<input type="hidden" name="action" value="mcc_compose">
				<input type="hidden" name="mcc_confirm" id="mcc_confirm" value="0">
				<input type="hidden" name="mcc_campaign_id" value="<?php echo esc_attr( $draft['campaign_id'] ); ?>">
				<?php wp_nonce_field( 'mcc_compose' ); ?>

				<div class="mcc-grid">
					<div class="mcc-main">
						<p>
							<label for="mcc_subject" class="mcc-label"><?php esc_html_e( 'Subject', 'mc-composer' ); ?> <span class="mcc-required" aria-hidden="true">*</span></label>
							<input type="text" id="mcc_subject" name="mcc_subject" class="widefat mcc-subject" maxlength="150" value="<?php echo esc_attr( $draft['subject'] ); ?>" required>
						</p>
						<p>
							<label for="mcc_preheader" class="mcc-label"><?php esc_html_e( 'Preview text', 'mc-composer' ); ?> <span class="mcc-hint"><?php esc_html_e( '(shown after the subject in the inbox)', 'mc-composer' ); ?></span></label>
							<input type="text" id="mcc_preheader" name="mcc_preheader" class="widefat" maxlength="150" value="<?php echo esc_attr( $draft['preheader'] ); ?>">
						</p>

						<h2 class="mcc-items-title"><?php esc_html_e( 'Items', 'mc-composer' ); ?></h2>
						<p class="mcc-hint"><?php esc_html_e( 'Each item appears in the newsletter as: heading, photo (full width), text, buttons. Every item needs a heading before you can send a test or the newsletter. Drag an item by its title bar to change the order.', 'mc-composer' ); ?></p>
						<div id="mcc-items">
							<?php
							$items = $draft['items'] ? $draft['items'] : array( array() );
							foreach ( array_values( $items ) as $i => $it ) {
								$this->render_item( 'i' . $i, $it );
							}
							?>
						</div>
						<p><button type="button" class="button button-secondary mcc-add-item"><span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Add item', 'mc-composer' ); ?></button></p>
						<script type="text/html" id="tmpl-mcc-item"><?php $this->render_item( '__ID__', array() ); ?></script>
						<script type="text/html" id="tmpl-mcc-button"><?php $this->render_button( '__ID__', '__B__', array() ); ?></script>
					</div>

					<div class="mcc-side">
						<div class="mcc-box">
							<h2><label for="mcc_template"><?php esc_html_e( 'Template', 'mc-composer' ); ?></label></h2>
							<select id="mcc_template" name="mcc_template" class="widefat">
								<?php foreach ( mcc_get_templates() as $tid => $t ) : ?>
									<option value="<?php echo esc_attr( $tid ); ?>" data-standalone="<?php echo mcc_template_is_standalone( $tid ) ? '1' : '0'; ?>" <?php selected( $draft['template'], $tid ); ?>><?php echo esc_html( $t['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="mcc-hint mcc-standalone-hint" <?php echo mcc_template_is_standalone( $draft['template'] ) ? '' : 'hidden'; ?>><strong><?php esc_html_e( 'This template is a complete email with its own text. The items are not used; only the subject is needed.', 'mc-composer' ); ?></strong></p>
							<p class="mcc-hint"><a href="<?php echo esc_url( admin_url( 'admin.php?page=mcc-templates' ) ); ?>"><?php esc_html_e( 'Manage templates', 'mc-composer' ); ?></a></p>
						</div>

						<div class="mcc-box">
							<h2><?php esc_html_e( 'Check it', 'mc-composer' ); ?></h2>
							<button type="submit" name="mcc_do" value="preview" class="button widefat" formnovalidate><?php esc_html_e( 'Preview', 'mc-composer' ); ?></button>
							<p>
								<label for="mcc_test_emails" class="mcc-label"><?php esc_html_e( 'Send a test to', 'mc-composer' ); ?></label>
								<input type="text" id="mcc_test_emails" name="mcc_test_emails" class="widefat" value="<?php echo esc_attr( $draft['test_emails'] ); ?>" placeholder="you@example.com, other@example.com">
							</p>
							<button type="submit" name="mcc_do" value="test" class="button widefat" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Send test email', 'mc-composer' ); ?></button>
						</div>

						<div class="mcc-box mcc-send">
							<h2><?php esc_html_e( 'Send', 'mc-composer' ); ?></h2>
							<button type="submit" name="mcc_do" value="send" class="button button-primary button-large widefat" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Send to audience', 'mc-composer' ); ?></button>
							<p><button type="submit" name="mcc_do" value="save" class="button-link" formnovalidate><?php esc_html_e( 'Save draft', 'mc-composer' ); ?></button>
							&nbsp;|&nbsp; <button type="submit" name="mcc_do" value="clear" class="button-link mcc-danger" formnovalidate><?php esc_html_e( 'Start over', 'mc-composer' ); ?></button></p>
						</div>
					</div>
				</div>
			</form>

			<?php $this->render_send_modal( $draft ); ?>

			<?php if ( $preview ) : ?>
				<h2 id="mcc-preview"><?php esc_html_e( 'Preview', 'mc-composer' ); ?></h2>
				<p class="mcc-hint"><?php esc_html_e( 'Mailchimp tags like *|UNSUB|* and the feed blocks (agenda, news, videos) are filled in only in a test or the real email.', 'mc-composer' ); ?></p>
				<iframe class="mcc-preview" sandbox="" srcdoc="<?php echo esc_attr( $preview ); ?>"></iframe>
			<?php endif; ?>

			<?php $this->render_history(); ?>
		</div>
		<?php
	}

	/** One item card on the Write page. */
	private function render_item( $key, array $it ) {
		$it      = wp_parse_args( $it, array( 'heading' => '', 'text' => '', 'image' => 0, 'buttons' => array() ) );
		$name    = 'mcc_items[' . $key . ']';
		$img_url = $it['image'] ? wp_get_attachment_image_url( (int) $it['image'], 'medium' ) : '';
		?>
		<div class="mcc-item" data-key="<?php echo esc_attr( $key ); ?>">
			<div class="mcc-item-bar">
				<span class="dashicons dashicons-menu mcc-handle" title="<?php esc_attr_e( 'Drag to move', 'mc-composer' ); ?>"></span>
				<span class="mcc-item-num"></span>
				<span class="mcc-item-title"><?php echo '' !== $it['heading'] ? esc_html( $it['heading'] ) : esc_html__( '(no heading yet)', 'mc-composer' ); ?></span>
				<span class="mcc-item-tools">
					<button type="button" class="button-link mcc-up" title="<?php esc_attr_e( 'Move up', 'mc-composer' ); ?>"><span class="dashicons dashicons-arrow-up-alt2"></span></button>
					<button type="button" class="button-link mcc-down" title="<?php esc_attr_e( 'Move down', 'mc-composer' ); ?>"><span class="dashicons dashicons-arrow-down-alt2"></span></button>
					<button type="button" class="button-link mcc-toggle" title="<?php esc_attr_e( 'Fold / unfold', 'mc-composer' ); ?>"><span class="dashicons dashicons-arrow-up"></span></button>
					<button type="button" class="button-link mcc-remove-item mcc-danger" title="<?php esc_attr_e( 'Remove item', 'mc-composer' ); ?>"><span class="dashicons dashicons-trash"></span></button>
				</span>
			</div>
			<div class="mcc-item-body">
				<p>
					<label class="mcc-label"><?php esc_html_e( 'Heading', 'mc-composer' ); ?> <span class="mcc-required" aria-hidden="true">*</span></label>
					<input type="text" class="widefat mcc-heading" aria-required="true" name="<?php echo esc_attr( $name ); ?>[heading]" value="<?php echo esc_attr( $it['heading'] ); ?>">
				</p>

				<div class="mcc-photo">
					<label class="mcc-label"><?php esc_html_e( 'Photo', 'mc-composer' ); ?> <span class="mcc-hint"><?php esc_html_e( '(optional, shown full width)', 'mc-composer' ); ?></span></label>
					<input type="hidden" class="mcc-image-id" name="<?php echo esc_attr( $name ); ?>[image]" value="<?php echo (int) $it['image']; ?>">
					<div class="mcc-photo-preview"><?php if ( $img_url ) : ?><img src="<?php echo esc_url( $img_url ); ?>" alt=""><?php endif; ?></div>
					<button type="button" class="button mcc-pick-image"><?php echo $img_url ? esc_html__( 'Change photo', 'mc-composer' ) : esc_html__( 'Choose photo', 'mc-composer' ); ?></button>
					<button type="button" class="button-link mcc-danger mcc-remove-image" <?php echo $img_url ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove photo', 'mc-composer' ); ?></button>
				</div>

				<label class="mcc-label" for="mcc_text_<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Text', 'mc-composer' ); ?></label>
				<textarea id="mcc_text_<?php echo esc_attr( $key ); ?>" class="mcc-text" name="<?php echo esc_attr( $name ); ?>[text]" rows="8"><?php echo esc_textarea( $it['text'] ); ?></textarea>

				<div class="mcc-buttons">
					<label class="mcc-label"><?php esc_html_e( 'Buttons', 'mc-composer' ); ?> <span class="mcc-hint"><?php esc_html_e( '(a link to a web page, or choose a file to download)', 'mc-composer' ); ?></span></label>
					<div class="mcc-button-rows">
						<?php
						foreach ( array_values( (array) $it['buttons'] ) as $j => $b ) {
							$this->render_button( $key, 'b' . $j, (array) $b );
						}
						?>
					</div>
					<button type="button" class="button mcc-add-button"><span class="dashicons dashicons-plus"></span> <?php esc_html_e( 'Add button', 'mc-composer' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/** One button row inside an item. */
	private function render_button( $key, $bkey, array $b ) {
		$name = 'mcc_items[' . $key . '][buttons][' . $bkey . ']';
		?>
		<div class="mcc-button-row">
			<input type="text" class="mcc-btn-label" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $b['label'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Button text', 'mc-composer' ); ?>">
			<input type="text" class="mcc-btn-url" name="<?php echo esc_attr( $name ); ?>[url]" value="<?php echo esc_attr( $b['url'] ?? '' ); ?>" placeholder="https://… or choose a file">
			<button type="button" class="button mcc-pick-file" title="<?php esc_attr_e( 'Choose a file from the media library', 'mc-composer' ); ?>"><span class="dashicons dashicons-media-document"></span> <?php esc_html_e( 'File', 'mc-composer' ); ?></button>
			<button type="button" class="button-link mcc-danger mcc-remove-button" title="<?php esc_attr_e( 'Remove button', 'mc-composer' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
		</div>
		<?php
	}

	/** The "are you sure?" pop-up for sending to the whole audience. */
	private function render_send_modal( array $draft ) {
		$aud      = MCC_Service::audience();
		$audience = $aud ? $aud['name'] : '';
		$count    = $aud ? $aud['count'] : null;
		?>
		<div id="mcc-modal" class="mcc-modal" hidden>
			<div class="mcc-modal-box" role="dialog" aria-modal="true" aria-labelledby="mcc-modal-title">
				<h2 id="mcc-modal-title"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Send the newsletter now?', 'mc-composer' ); ?></h2>
				<table class="mcc-modal-facts">
					<tr><th><?php esc_html_e( 'Subject', 'mc-composer' ); ?></th><td id="mcc-modal-subject"></td></tr>
					<tr><th><?php esc_html_e( 'Template', 'mc-composer' ); ?></th><td id="mcc-modal-template"></td></tr>
					<tr><th><?php esc_html_e( 'To', 'mc-composer' ); ?></th><td>
						<?php echo esc_html( $audience ); ?>
						<?php if ( null !== $count ) : ?>
							<?php /* translators: %d: number of contacts */ ?>
							<strong>(<?php echo esc_html( sprintf( _n( '%d contact', '%d contacts', $count, 'mc-composer' ), $count ) ); ?>)</strong>
						<?php endif; ?>
					</td></tr>
				</table>
				<p><?php esc_html_e( 'Everyone in this audience will receive it straight away. A sent newsletter cannot be changed or called back. Did you check a test email first?', 'mc-composer' ); ?></p>
				<p class="mcc-modal-actions">
					<button type="button" class="button button-large mcc-modal-cancel"><?php esc_html_e( 'Cancel', 'mc-composer' ); ?></button>
					<button type="button" class="button button-primary button-large mcc-modal-send"><?php esc_html_e( 'Yes, send it now', 'mc-composer' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	private function render_history() {
		$history = get_option( 'mcc_history', array() );
		if ( ! $history ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Sent', 'mc-composer' ); ?></h2>
		<table class="widefat striped mcc-history">
			<thead><tr><th><?php esc_html_e( 'Subject', 'mc-composer' ); ?></th><th><?php esc_html_e( 'Sent', 'mc-composer' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( array_reverse( $history ) as $h ) : ?>
				<tr>
					<td><?php echo esc_html( $h['subject'] ); ?></td>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $h['time'] ) ); ?></td>
					<td><?php if ( ! empty( $h['archive_url'] ) ) : ?><a href="<?php echo esc_url( $h['archive_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View online', 'mc-composer' ); ?></a><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/* =========================================================
	 * Form handler
	 * ======================================================= */

	public function handle_compose() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mc-composer' ) );
		}
		check_admin_referer( 'mcc_compose' );

		$uid = get_current_user_id();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$draft = array(
			'subject'     => sanitize_text_field( wp_unslash( $_POST['mcc_subject'] ?? '' ) ),
			'preheader'   => sanitize_text_field( wp_unslash( $_POST['mcc_preheader'] ?? '' ) ),
			'items'       => MCC_Service::sanitize_items( $_POST['mcc_items'] ?? array() ),
			'template'    => sanitize_key( wp_unslash( $_POST['mcc_template'] ?? '' ) ),
			'test_emails' => sanitize_text_field( wp_unslash( $_POST['mcc_test_emails'] ?? '' ) ),
			'campaign_id' => sanitize_text_field( wp_unslash( $_POST['mcc_campaign_id'] ?? '' ) ),
		);
		// phpcs:enable
		$do = sanitize_key( $_POST['mcc_do'] ?? 'save' );

		if ( 'clear' === $do ) {
			MCC_Service::clear_draft( $uid );
			$this->done( 'info', __( 'Cleared. Starting a new newsletter.', 'mc-composer' ) );
		}

		MCC_Service::save_draft( $uid, $draft );

		if ( 'save' === $do ) {
			$this->done( 'success', __( 'Draft saved.', 'mc-composer' ) );
		}

		if ( 'preview' === $do ) {
			set_transient( 'mcc_preview_' . $uid, MCC_Service::preview_html( $draft ), HOUR_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=mcc-compose&preview=1#mcc-preview' ) );
			exit;
		}

		if ( ! in_array( $do, array( 'test', 'send' ), true ) ) {
			$this->done( 'error', __( 'Unknown action.', 'mc-composer' ) );
		}

		// Subject and every item heading are required before a test or a real send.
		$ok = MCC_Service::validate( $draft );
		if ( is_wp_error( $ok ) ) {
			$this->done( 'error', $ok->get_error_message() );
		}

		if ( 'test' === $do ) {
			$emails = MCC_Service::parse_emails( $draft['test_emails'] );
			$res    = MCC_Service::send_test( $uid, $draft, $emails );
			if ( is_wp_error( $res ) ) {
				$this->done( 'error', $res->get_error_message() );
			}
			/* translators: %s: email addresses */
			$this->done( 'success', sprintf( __( 'Test sent to %s. It can take a minute to arrive.', 'mc-composer' ), esc_html( implode( ', ', $emails ) ) ) );
		}

		if ( '1' !== ( $_POST['mcc_confirm'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$this->done( 'warning', __( 'Sending was not confirmed, so nothing was sent.', 'mc-composer' ) );
		}
		$res = MCC_Service::send( $uid, $draft );
		if ( is_wp_error( $res ) ) {
			$this->done( 'error', $res->get_error_message() );
		}
		$this->done( 'success', __( 'Sent! Mailchimp is delivering your newsletter now.', 'mc-composer' ) );
	}

	private function done( $type, $msg ) {
		set_transient( 'mcc_notice_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=mcc-compose' ) );
		exit;
	}
}
