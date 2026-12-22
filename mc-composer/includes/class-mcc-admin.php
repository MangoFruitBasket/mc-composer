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
				'needProvider' => __( 'Choose Mailchimp or Laposta first.', 'mc-composer' ),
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
		register_setting( 'mcc_settings', 'mcc_laposta_on', array( 'sanitize_callback' => function ( $v ) { return $v ? '1' : ''; } ) );
		register_setting( 'mcc_settings', 'mcc_laposta_api_key', array( 'sanitize_callback' => array( $this, 'sanitize_laposta_key' ) ) );
		register_setting( 'mcc_settings', 'mcc_laposta_list_id', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'mcc_settings', 'mcc_laposta_from_name', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'mcc_settings', 'mcc_laposta_from_email', array( 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( 'mcc_settings', 'mcc_laposta_reply_to', array( 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( 'mcc_settings', 'mcc_laposta_address', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'mcc_settings', 'mcc_ai_can_send', array( 'sanitize_callback' => function ( $v ) { return $v ? '1' : ''; } ) );
	}

	public function sanitize_laposta_key( $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return get_option( 'mcc_laposta_api_key', '' );
		}
		delete_transient( 'mcc_laposta_lists' );
		return $value;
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
				<h2>Mailchimp</h2>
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
				</table>

				<?php $this->laposta_settings(); ?>

				<h2><?php esc_html_e( 'Other', 'mc-composer' ); ?></h2>
				<table class="form-table" role="presentation">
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

	/** The Laposta part of the settings form. */
	private function laposta_settings() {
		$on    = '1' === get_option( 'mcc_laposta_on' );
		$lists = MCC_Laposta::from_settings()->is_configured() ? MCC_Service::laposta_lists() : null;
		$list  = get_option( 'mcc_laposta_list_id', '' );
		?>
		<h2 id="mcc-laposta">Laposta</h2>
		<?php if ( is_wp_error( $lists ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $lists->get_error_message() ); ?></p></div>
		<?php elseif ( is_array( $lists ) && $on && ! MCC_Service::laposta_ready() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Connected to Laposta. Choose a list and fill in the from name and address to start using it.', 'mc-composer' ); ?></p></div>
		<?php elseif ( is_array( $lists ) ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Connected to Laposta.', 'mc-composer' ); ?></p></div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Use Laposta', 'mc-composer' ); ?></th>
				<td>
					<label><input type="checkbox" name="mcc_laposta_on" value="1" <?php checked( $on ); ?>> <?php esc_html_e( 'Offer Laposta on the Write page', 'mc-composer' ); ?></label>
					<p class="description"><?php esc_html_e( 'When Mailchimp and Laposta are both set up, you choose one for each newsletter.', 'mc-composer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_api_key"><?php esc_html_e( 'Laposta API key', 'mc-composer' ); ?></label></th>
				<td>
					<?php if ( defined( 'MCC_LAPOSTA_API_KEY' ) ) : ?>
						<p><?php esc_html_e( 'Set in wp-config.php (MCC_LAPOSTA_API_KEY).', 'mc-composer' ); ?></p>
					<?php else : ?>
						<input type="password" id="mcc_laposta_api_key" name="mcc_laposta_api_key" class="regular-text" autocomplete="off"
							placeholder="<?php echo get_option( 'mcc_laposta_api_key' ) ? esc_attr__( 'Saved. Leave empty to keep it.', 'mc-composer' ) : ''; ?>">
						<p class="description"><?php esc_html_e( 'You make this key in your Laposta account. Safer: put define( \'MCC_LAPOSTA_API_KEY\', \'...\' ); in wp-config.php instead.', 'mc-composer' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_list_id"><?php esc_html_e( 'List', 'mc-composer' ); ?></label></th>
				<td>
					<?php if ( is_array( $lists ) && $lists ) : ?>
						<select id="mcc_laposta_list_id" name="mcc_laposta_list_id">
							<option value=""><?php esc_html_e( 'Choose a list', 'mc-composer' ); ?></option>
							<?php foreach ( $lists as $l ) : ?>
								<option value="<?php echo esc_attr( $l['id'] ); ?>" <?php selected( $list, $l['id'] ); ?>><?php echo esc_html( $l['name'] . ' (' . $l['count'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php else : ?>
						<input type="hidden" name="mcc_laposta_list_id" value="<?php echo esc_attr( $list ); ?>">
						<p class="description"><?php is_array( $lists ) ? esc_html_e( 'There are no lists in this Laposta account yet. Make one there first.', 'mc-composer' ) : esc_html_e( 'Save a working API key first, and your lists appear here to pick from.', 'mc-composer' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_from_name"><?php esc_html_e( 'From name', 'mc-composer' ); ?></label></th>
				<td><input type="text" id="mcc_laposta_from_name" name="mcc_laposta_from_name" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_laposta_from_name', get_option( 'mcc_from_name', get_bloginfo( 'name' ) ) ) ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_from_email"><?php esc_html_e( 'From email', 'mc-composer' ); ?></label></th>
				<td>
					<input type="email" id="mcc_laposta_from_email" name="mcc_laposta_from_email" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_laposta_from_email', '' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Must be a sender address that is approved in Laposta.', 'mc-composer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_reply_to"><?php esc_html_e( 'Reply-to email', 'mc-composer' ); ?></label></th>
				<td>
					<input type="email" id="mcc_laposta_reply_to" name="mcc_laposta_reply_to" class="regular-text" value="<?php echo esc_attr( get_option( 'mcc_laposta_reply_to', '' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Optional. Empty = replies go to the from address.', 'mc-composer' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="mcc_laposta_address"><?php esc_html_e( 'Postal address', 'mc-composer' ); ?></label></th>
				<td>
					<input type="text" id="mcc_laposta_address" name="mcc_laposta_address" class="large-text" value="<?php echo esc_attr( get_option( 'mcc_laposta_address', '' ) ); ?>">
					<p class="description"><?php esc_html_e( 'Shown where a template has *|LIST:ADDRESSLINE|*. Mailchimp fills in the address of your audience there; for Laposta it comes from here.', 'mc-composer' ); ?></p>
				</td>
			</tr>
		</table>
		<p class="description"><?php esc_html_e( 'Files behind buttons and links to YouTube videos in emails sent with Laposta run through this website. So keep those files in the media library and this plugin switched on after sending.', 'mc-composer' ); ?></p>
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

		$providers = MCC_Service::ready_providers();
		$ready     = (bool) $providers;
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
				<input type="hidden" name="mcc_laposta_id" value="<?php echo esc_attr( $draft['laposta_id'] ); ?>">
				<input type="hidden" name="mcc_draft_id" value="<?php echo esc_attr( $draft['draft_id'] ); ?>">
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

						<?php $this->render_provider_choice( $draft, $providers ); ?>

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

			<?php $this->render_send_modal( $providers ); ?>

			<?php if ( $preview ) : ?>
				<h2 id="mcc-preview"><?php esc_html_e( 'Preview', 'mc-composer' ); ?></h2>
				<p class="mcc-hint"><?php esc_html_e( 'Feed items are the ones of this moment. Tags like *|UNSUB|* are filled in only in a test or the real email.', 'mc-composer' ); ?></p>
				<iframe class="mcc-preview" sandbox="" srcdoc="<?php echo esc_attr( $preview ); ?>"></iframe>
			<?php endif; ?>

			<?php $this->render_history(); ?>
		</div>
		<?php
	}

	/** Mailchimp or Laposta: only shown when Laposta is switched on. */
	private function render_provider_choice( array $draft, array $providers ) {
		if ( '1' !== get_option( 'mcc_laposta_on' ) ) {
			return;
		}
		$current = MCC_Service::provider( $draft );
		?>
		<div class="mcc-box" id="mcc-provider">
			<h2><?php esc_html_e( 'Send with', 'mc-composer' ); ?> <span class="mcc-required" aria-hidden="true">*</span></h2>
			<?php foreach ( MCC_Service::PROVIDERS as $id => $name ) : ?>
				<?php $ok = in_array( $id, $providers, true ); ?>
				<label class="mcc-provider-option">
					<input type="radio" name="mcc_provider" value="<?php echo esc_attr( $id ); ?>" <?php checked( $ok && $id === $current ); ?> <?php disabled( ! $ok ); ?>>
					<?php echo esc_html( $name ); ?>
					<?php if ( ! $ok ) : ?><span class="mcc-hint">(<a href="<?php echo esc_url( admin_url( 'admin.php?page=mcc-settings' ) ); ?>"><?php esc_html_e( 'not set up yet', 'mc-composer' ); ?></a>)</span><?php endif; ?>
				</label>
			<?php endforeach; ?>
			<p class="mcc-hint"><?php esc_html_e( 'Used for the test email and for the real newsletter.', 'mc-composer' ); ?></p>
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
	private function render_send_modal( array $providers ) {
		?>
		<div id="mcc-modal" class="mcc-modal" hidden>
			<div class="mcc-modal-box" role="dialog" aria-modal="true" aria-labelledby="mcc-modal-title">
				<h2 id="mcc-modal-title"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Send the newsletter now?', 'mc-composer' ); ?></h2>
				<table class="mcc-modal-facts">
					<tr><th><?php esc_html_e( 'Subject', 'mc-composer' ); ?></th><td id="mcc-modal-subject"></td></tr>
					<tr><th><?php esc_html_e( 'Template', 'mc-composer' ); ?></th><td id="mcc-modal-template"></td></tr>
					<?php foreach ( $providers as $id ) : ?>
						<?php
						$to    = MCC_Service::recipients( $id );
						$count = $to ? $to['count'] : null;
						$hide  = count( $providers ) > 1 ? 'hidden' : '';
						?>
						<tr data-provider="<?php echo esc_attr( $id ); ?>" <?php echo esc_attr( $hide ); ?>><th><?php esc_html_e( 'With', 'mc-composer' ); ?></th><td><strong><?php echo esc_html( MCC_Service::PROVIDERS[ $id ] ); ?></strong></td></tr>
						<tr data-provider="<?php echo esc_attr( $id ); ?>" <?php echo esc_attr( $hide ); ?>><th><?php esc_html_e( 'To', 'mc-composer' ); ?></th><td>
							<?php echo esc_html( $to ? $to['name'] : '' ); ?>
							<?php if ( null !== $count ) : ?>
								<?php /* translators: %d: number of contacts */ ?>
								<strong>(<?php echo esc_html( sprintf( _n( '%d contact', '%d contacts', $count, 'mc-composer' ), $count ) ); ?>)</strong>
							<?php endif; ?>
						</td></tr>
					<?php endforeach; ?>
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
			<thead><tr><th><?php esc_html_e( 'Subject', 'mc-composer' ); ?></th><th><?php esc_html_e( 'Sent', 'mc-composer' ); ?></th><th><?php esc_html_e( 'With', 'mc-composer' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( array_reverse( $history ) as $h ) : ?>
				<tr>
					<td><?php echo esc_html( $h['subject'] ); ?></td>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $h['time'] ) ); ?></td>
					<td><?php echo esc_html( MCC_Service::PROVIDERS[ $h['provider'] ?? 'mailchimp' ] ?? '' ); ?></td>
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
			'laposta_id'  => sanitize_text_field( wp_unslash( $_POST['mcc_laposta_id'] ?? '' ) ),
			'provider'    => sanitize_key( $_POST['mcc_provider'] ?? '' ),
			'draft_id'    => sanitize_key( $_POST['mcc_draft_id'] ?? '' ),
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
			/* translators: 1: email addresses, 2: Mailchimp or Laposta */
			$msg = sprintf( __( 'Test sent to %1$s with %2$s. It can take a minute to arrive.', 'mc-composer' ), esc_html( implode( ', ', $emails ) ), MCC_Service::PROVIDERS[ $res['provider'] ] );
			foreach ( $res['warnings'] as $w ) {
				$msg .= '<br>' . esc_html( $w );
			}
			$this->done( $res['warnings'] ? 'warning' : 'success', $msg );
		}

		if ( '1' !== ( $_POST['mcc_confirm'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$this->done( 'warning', __( 'Sending was not confirmed, so nothing was sent.', 'mc-composer' ) );
		}
		$res = MCC_Service::send( $uid, $draft );
		if ( is_wp_error( $res ) ) {
			$this->done( 'error', $res->get_error_message() );
		}
		/* translators: %s: Mailchimp or Laposta */
		$this->done( 'success', sprintf( __( 'Sent! %s is delivering your newsletter now.', 'mc-composer' ), MCC_Service::PROVIDERS[ $res['provider'] ] ) );
	}

	private function done( $type, $msg ) {
		set_transient( 'mcc_notice_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=mcc-compose' ) );
		exit;
	}
}
